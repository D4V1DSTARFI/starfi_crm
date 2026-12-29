<?php
// modules/bandeja/back_bandeja.php
@ini_set('display_errors', '0');
require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/audit.php';
require_once __DIR__ . '/../../core/IaConnector.php';
require_once __DIR__ . '/../../core/services/CommercialAgendaService.php';
require_once __DIR__ . '/../../core/services/QuickQuotePdfService.php';
require_once __DIR__ . '/../../core/services/WabaBillingGuardService.php';
requireAuth();
requirePermission('bandeja');
header('Content-Type: application/json; charset=utf-8');

$con = getDbConnection();
$agente_info_global = getAgenteInfo();
$agente_id = intval($_SESSION['agente_id'] ?? ($agente_info_global['id'] ?? 0));
// Liberar bloqueo de sesión inmediatamente para que load_chats, get_agents y sse_updates corran en paralelo sin bloquearse
session_write_close();

// Endpoint integrado SSE (Server-Sent Events) con aislamiento Multi-Sede y 100% mysqli_prepare
if (($_GET['action'] ?? '') === 'sse_updates') {
    header('Content-Type: text/event-stream; charset=utf-8');
    header('Cache-Control: no-cache');
    header('Connection: keep-alive');
    header('X-Accel-Buffering: no');

    $rol_sse = strtoupper(trim((string)($agente_info_global['rol'] ?? '')));
    $is_master_sse = ($agente_id === 1 || $rol_sse === 'MASTER');
    $is_admin_sse = (!$is_master_sse && in_array($rol_sse, ['ADMINISTRADOR', 'ADMIN', 'GERENTE'], true));
    $user_sede_sse = intval($agente_info_global['id_sede'] ?? 0);

    if (!$con || (!$is_master_sse && $user_sede_sse <= 0)) {
        echo "data: {\"type\": \"reconnect\"}\n\n";
        @ob_flush();
        @flush();
        exit;
    }

    $fetchGlobalMaxMsgId = function () use ($con) {
        $stmtMax = $con->prepare("SELECT IFNULL(MAX(id), 0) AS max_id FROM mensajes_y_eventos");
        $maxVal = 0;
        if ($stmtMax && $stmtMax->execute()) {
            $rMax = $stmtMax->get_result();
            if ($rMax && ($rowMax = $rMax->fetch_assoc())) {
                $maxVal = intval($rowMax['max_id']);
            }
        }
        if ($stmtMax) {
            $stmtMax->close();
        }
        return $maxVal;
    };

    $last_msg_id = $fetchGlobalMaxMsgId();
    $status_floor_id = max(0, $last_msg_id - 400);

    $computeStatusSignature = function () use ($con, $status_floor_id, $is_master_sse, $is_admin_sse, $user_sede_sse, $agente_id) {
        $base_select = "
            SELECT COUNT(*) AS cnt,
                   COALESCE(BIT_XOR(CRC32(CONCAT_WS('|', m.id, IFNULL(m.estado_envio, ''), IFNULL(m.error_detalle, ''), IFNULL(c.estado, ''), IFNULL(c.id_agente, 0)))), 0) AS sig_xor,
                   COALESCE(SUM(CRC32(CONCAT_WS('|', m.id, IFNULL(m.estado_envio, ''), IFNULL(m.error_detalle, ''), IFNULL(c.estado, ''), IFNULL(c.id_agente, 0)))), 0) AS sig_sum
            FROM mensajes_y_eventos m
            JOIN conversaciones c ON m.id_conversacion = c.id
            JOIN lineas_whatsapp l ON c.id_linea = l.id
        ";
        if ($is_master_sse) {
            $stmt_sig = $con->prepare($base_select . " WHERE m.id > ?");
            if ($stmt_sig) {
                $stmt_sig->bind_param("i", $status_floor_id);
            }
        } elseif ($is_admin_sse) {
            $stmt_sig = $con->prepare($base_select . " WHERE m.id > ? AND l.id_sede = ?");
            if ($stmt_sig) {
                $stmt_sig->bind_param("ii", $status_floor_id, $user_sede_sse);
            }
        } else {
            $stmt_sig = $con->prepare($base_select . " WHERE m.id > ? AND l.id_sede = ? AND (c.id_agente = ? OR c.estado = 'ESPERA_ASIGNACION')");
            if ($stmt_sig) {
                $stmt_sig->bind_param("iii", $status_floor_id, $user_sede_sse, $agente_id);
            }
        }

        if (isset($stmt_sig) && $stmt_sig && $stmt_sig->execute()) {
            $res_sig = $stmt_sig->get_result();
            if ($res_sig && ($row_sig = $res_sig->fetch_assoc())) {
                $stmt_sig->close();
                return $row_sig['cnt'] . ':' . $row_sig['sig_xor'] . ':' . $row_sig['sig_sum'];
            }
            $stmt_sig->close();
        }
        return '0:0:0';
    };

    $last_status_sig = $computeStatusSignature();
    $max_loops = 20;

    for ($i = 0; $i < $max_loops; $i++) {
        if (connection_aborted()) {
            break;
        }

        if (($i === 0 || $i === 10) && $agente_id > 1) {
            starfi_touch_agent_presence($con, $agente_id, true);
        }

        $has_new_msg = false;
        $base_new = "
            SELECT MAX(m.id) AS nuevo_max_id
            FROM mensajes_y_eventos m
            JOIN conversaciones c ON m.id_conversacion = c.id
            JOIN lineas_whatsapp l ON c.id_linea = l.id
        ";
        if ($is_master_sse) {
            $stmt_new = $con->prepare($base_new . " WHERE m.id > ?");
            if ($stmt_new) {
                $stmt_new->bind_param("i", $last_msg_id);
            }
        } elseif ($is_admin_sse) {
            $stmt_new = $con->prepare($base_new . " WHERE m.id > ? AND l.id_sede = ?");
            if ($stmt_new) {
                $stmt_new->bind_param("ii", $last_msg_id, $user_sede_sse);
            }
        } else {
            $stmt_new = $con->prepare($base_new . " WHERE m.id > ? AND l.id_sede = ? AND (c.id_agente = ? OR c.estado = 'ESPERA_ASIGNACION')");
            if ($stmt_new) {
                $stmt_new->bind_param("iii", $last_msg_id, $user_sede_sse, $agente_id);
            }
        }

        $row_new = null;
        if (isset($stmt_new) && $stmt_new && $stmt_new->execute()) {
            $res_n = $stmt_new->get_result();
            $row_new = $res_n ? $res_n->fetch_assoc() : null;
            $stmt_new->close();
        }

        if ($row_new && !empty($row_new['nuevo_max_id'])) {
            $last_msg_id = intval($row_new['nuevo_max_id']);
            $has_new_msg = true;
        } else {
            $last_msg_id = max($last_msg_id, $fetchGlobalMaxMsgId());
        }

        $current_status_sig = $computeStatusSignature();

        if ($has_new_msg) {
            $last_status_sig = $current_status_sig;
            echo "data: {\"type\": \"update\", \"reason\": \"new_message\"}\n\n";
            @ob_flush();
            @flush();
        } elseif ($current_status_sig !== $last_status_sig) {
            $last_status_sig = $current_status_sig;
            echo "data: {\"type\": \"update\", \"reason\": \"status_change\"}\n\n";
            @ob_flush();
            @flush();
        }

        echo ": ping\n\n";
        @ob_flush();
        @flush();

        sleep(3);
    }

    echo "data: {\"type\": \"reconnect\"}\n\n";
    @ob_flush();
    @flush();
    exit;
}

starfi_ensure_sprint2_schema($con);

// Ejecutar migraciones ligeras, indexación y TRIGGER de sincronización una sola vez por esquema de BD (fuera de transacciones activas)
$bandeja_db_hash = starfi_db_schema_hash($con);
$migration_flag = rtrim(sys_get_temp_dir(), '/\\') . '/starfi_bandeja_migrated_v5_' . $bandeja_db_hash . '.flag';
if (!file_exists($migration_flag) && !(function_exists('starfi_tx_is_active') && starfi_tx_is_active($con))) {
    $colsConv = [];
    $rColsConv = @$con->query("SHOW COLUMNS FROM conversaciones");
    if ($rColsConv) {
        while ($cc = $rColsConv->fetch_assoc()) {
            $colsConv[$cc['Field']] = true;
        }
        if (!isset($colsConv['resultado_comercial'])) {
            @$con->query("ALTER TABLE conversaciones ADD COLUMN resultado_comercial VARCHAR(100) DEFAULT NULL");
        }
        if (!isset($colsConv['fecha_cierre_venta'])) {
            @$con->query("ALTER TABLE conversaciones ADD COLUMN fecha_cierre_venta DATETIME DEFAULT NULL");
        }
        if (!isset($colsConv['ultimo_msg_id'])) {
            @$con->query("ALTER TABLE conversaciones ADD COLUMN ultimo_msg_id INT NOT NULL DEFAULT 0");
            @$con->query("ALTER TABLE conversaciones ADD INDEX idx_ultimo_msg (ultimo_msg_id, id)");
        }
    }
    $colsMsg = [];
    $rColsMsg = @$con->query("SHOW COLUMNS FROM mensajes_y_eventos");
    if ($rColsMsg) {
        while ($cm = $rColsMsg->fetch_assoc()) {
            $colsMsg[$cm['Field']] = true;
        }
        if (!isset($colsMsg['error_detalle'])) {
            @$con->query("ALTER TABLE mensajes_y_eventos ADD COLUMN error_detalle TEXT DEFAULT NULL");
        }
        if (!isset($colsMsg['categoria_meta'])) {
            @$con->query("ALTER TABLE mensajes_y_eventos ADD COLUMN categoria_meta VARCHAR(50) DEFAULT NULL");
        }
    }
    @file_put_contents($migration_flag, date('Y-m-d H:i:s'));
}

function sync_ultimo_msg_conversacion($con, $id_conversacion, $msg_id) {
    $cid = intval($id_conversacion);
    $mid = intval($msg_id);
    if ($cid > 0 && $mid > 0) {
        $stmtSync = $con->prepare("UPDATE conversaciones SET ultimo_msg_id = GREATEST(IFNULL(ultimo_msg_id, 0), ?) WHERE id = ? AND ultimo_msg_id < ?");
        if ($stmtSync) {
            $stmtSync->bind_param("iii", $mid, $cid, $mid);
            $stmtSync->execute();
            $stmtSync->close();
        }
    }
}

function bandeja_fetch_one($con, $sql, $types = '', $params = []) {
    if (!$con) return null;
    $stmt = $con->prepare($sql);
    if (!$stmt) {
        starfi_log_exception('bandeja', 'Error preparando consulta SELECT', ['sql_error' => $con->error]);
        return null;
    }
    if ($types !== '' && !empty($params)) {
        $stmt->bind_param($types, ...$params);
    }
    if (!$stmt->execute()) {
        starfi_log_exception('bandeja', 'Error ejecutando consulta SELECT', ['sql_error' => $stmt->error]);
        $stmt->close();
        return null;
    }
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();
    return $row ?: null;
}

function bandeja_fetch_in_ints($con, $sql_with_in_tokens, $int_groups) {
    if (!$con || empty($int_groups)) return [];
    $all_params = [];
    $sql = $sql_with_in_tokens;
    foreach ($int_groups as $grp) {
        $clean_ids = array_values(array_unique(array_map('intval', $grp)));
        if (empty($clean_ids)) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($clean_ids), '?'));
        $pos = strpos($sql, '{{IN_IDS}}');
        if ($pos !== false) {
            $sql = substr_replace($sql, $ph, $pos, 10);
        }
        foreach ($clean_ids as $idv) {
            $all_params[] = $idv;
        }
    }
    $stmt = @$con->prepare($sql);
    if (!$stmt) {
        return [];
    }
    $types = str_repeat('i', count($all_params));
    $stmt->bind_param($types, ...$all_params);
    $rows = [];
    if ($stmt->execute()) {
        $res = $stmt->get_result();
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $rows[] = $r;
            }
        }
    }
    $stmt->close();
    return $rows;
}

/**
 * [COM-01] Calcula en tiempo real el estado de la Ventana Gratuita de 24h de Meta (basada en el último mensaje entrante del CLIENTE).
 */
function get_conversacion_window_24h($con, $conversacion_id) {
    $cid = intval($conversacion_id);
    $now_epoch = time();
    $stmt_now = $con->prepare("SELECT UNIX_TIMESTAMP(NOW()) AS now_ep");
    if ($stmt_now && $stmt_now->execute()) {
        $res_now = $stmt_now->get_result();
        if ($res_now && ($rn = $res_now->fetch_assoc())) {
            $now_epoch = intval($rn['now_ep']);
        }
        $stmt_now->close();
    }
    $last_cli_epoch = 0;
    if ($cid > 0) {
        $stmt_w = $con->prepare("SELECT MAX(UNIX_TIMESTAMP(timestamp)) AS last_cli FROM mensajes_y_eventos WHERE id_conversacion = ? AND origen = 'CLIENTE'");
        if ($stmt_w) {
            $stmt_w->bind_param("i", $cid);
            $stmt_w->execute();
            $rw = $stmt_w->get_result()->fetch_assoc();
            $stmt_w->close();
            if ($rw && !empty($rw['last_cli'])) {
                $last_cli_epoch = intval($rw['last_cli']);
            }
        }
    }
    $expires_at = ($last_cli_epoch > 0) ? ($last_cli_epoch + 86400) : 0;
    $remaining = ($expires_at > $now_epoch) ? ($expires_at - $now_epoch) : 0;
    return [
        'server_now_epoch' => $now_epoch,
        'last_client_epoch' => $last_cli_epoch,
        'expires_at_epoch' => $expires_at,
        'remaining_sec' => $remaining,
        'is_open' => ($remaining > 0)
    ];
}

/**
 * [COM-02] Obtiene la oportunidad del Embudo Kanban vinculada estrictamente a la misma id_sede de la conversación.
 */
function get_conversacion_deal_info($con, $conversacion_id, $cliente_id = 0, $id_sede = 0) {
    $cid = intval($conversacion_id);
    $clid = intval($cliente_id);
    $sede = intval($id_sede);
    if ($cid <= 0 && $clid <= 0) {
        return null;
    }

    if ($cid > 0 && ($sede <= 0 || $clid <= 0)) {
        $stmtS = $con->prepare("SELECT c.id_cliente, l.id_sede FROM conversaciones c LEFT JOIN lineas_whatsapp l ON c.id_linea = l.id WHERE c.id = ? LIMIT 1");
        if ($stmtS) {
            $stmtS->bind_param("i", $cid);
            $stmtS->execute();
            if ($rs = $stmtS->get_result()->fetch_assoc()) {
                if ($sede <= 0) $sede = intval($rs['id_sede'] ?? 0);
                if ($clid <= 0) $clid = intval($rs['id_cliente'] ?? 0);
            }
            $stmtS->close();
        }
    }

    if ($cid > 0 && $clid > 0 && $sede > 0) {
        $stmt = $con->prepare("
            SELECT id, id_sede, id_cliente, id_conversacion, etapa, monto_estimado_usd, titulo, probabilidad
            FROM pipeline_oportunidades
            WHERE (id_conversacion = ? AND id_sede = ?)
               OR (id_cliente = ? AND id_sede = ? AND etapa NOT IN ('GANADO', 'PERDIDO'))
            ORDER BY (id_conversacion = ?) DESC, id DESC
            LIMIT 1
        ");
        if ($stmt) {
            $stmt->bind_param("iiiii", $cid, $sede, $clid, $sede, $cid);
        }
    } elseif ($cid > 0) {
        $stmt = $con->prepare("SELECT id, id_sede, id_cliente, id_conversacion, etapa, monto_estimado_usd, titulo, probabilidad FROM pipeline_oportunidades WHERE id_conversacion = ? ORDER BY id DESC LIMIT 1");
        if ($stmt) {
            $stmt->bind_param("i", $cid);
        }
    } else {
        $stmt = $con->prepare("SELECT id, id_sede, id_cliente, id_conversacion, etapa, monto_estimado_usd, titulo, probabilidad FROM pipeline_oportunidades WHERE id_cliente = ? AND id_sede = ? AND etapa NOT IN ('GANADO', 'PERDIDO') ORDER BY id DESC LIMIT 1");
        if ($stmt) {
            $stmt->bind_param("ii", $clid, $sede);
        }
    }

    if (isset($stmt) && $stmt && $stmt->execute()) {
        $res = $stmt->get_result();
        if ($res && ($row = $res->fetch_assoc())) {
            $stmt->close();
            $monto = round(floatval($row['monto_estimado_usd']), 2);
            if ($monto <= 0 && function_exists('starfi_extract_deal_enrichment')) {
                $enr = starfi_extract_deal_enrichment($con, intval($row['id_sede']), intval($row['id_cliente'] ?: $clid), intval($row['id_conversacion'] ?: $cid));
                if ($enr['monto_usd'] > 0) {
                    $monto = $enr['monto_usd'];
                    $did = intval($row['id']);
                    $stmtUpM = $con->prepare("UPDATE pipeline_oportunidades SET monto_estimado_usd = ?, fecha_actualizacion = fecha_actualizacion WHERE id = ? AND monto_estimado_usd <= 0");
                    if ($stmtUpM) {
                        $stmtUpM->bind_param("di", $monto, $did);
                        $stmtUpM->execute();
                        $stmtUpM->close();
                    }
                }
            }
            return [
                'id' => intval($row['id']),
                'etapa' => $row['etapa'],
                'monto_estimado_usd' => $monto,
                'titulo' => $row['titulo'],
                'probabilidad' => intval($row['probabilidad'])
            ];
        }
        $stmt->close();
    }

    // Pre-cargar desde enriquecimiento estrictamente de la misma sede si aún no existe tarjeta en BD
    if ($sede > 0 && function_exists('starfi_extract_deal_enrichment')) {
        $enr = starfi_extract_deal_enrichment($con, $sede, $clid, $cid);
        if ($enr['monto_usd'] > 0) {
            return [
                'id' => 0,
                'etapa' => 'NUEVO_LEAD',
                'monto_estimado_usd' => $enr['monto_usd'],
                'titulo' => $enr['correlativo'] !== '' ? ('Oportunidad · ' . $enr['correlativo']) : '',
                'probabilidad' => 20
            ];
        }
    }
    return null;
}

function sanitize_bandeja_tpl_param($text) {
    $clean = str_replace(["\r\n", "\r", "\n", "\t"], ' ', (string)$text);
    $clean = preg_replace('/\s{2,}/', ' ', $clean);
    $clean = trim($clean);
    return $clean !== '' ? $clean : 'Cliente';
}

/**
 * Valida que el usuario actual tenga autorización por Sede y Rol sobre una conversación específica.
 */
function authorize_conversacion_access($con, $conversacion_id, $agente_info, $allow_waiting_for_operador = false) {
    $cid = intval($conversacion_id);
    if ($cid <= 0) {
        return false;
    }
    $ag_id = intval($agente_info['id'] ?? 0);
    $rol_raw = strtoupper(trim($agente_info['rol'] ?? ''));
    $is_master = ($ag_id === 1 || $rol_raw === 'MASTER' || $rol_raw === 'MASTER CI');
    if ($is_master) {
        return true;
    }
    $is_admin = ($rol_raw === 'ADMINISTRADOR' || $rol_raw === 'ADMIN' || $rol_raw === 'GERENTE');
    $user_sede = intval($agente_info['id_sede'] ?? 0);
    if ($user_sede <= 0) {
        return false;
    }

    $stmt = $con->prepare("
        SELECT c.id_agente, c.estado, l.id_sede
        FROM conversaciones c
        JOIN lineas_whatsapp l ON c.id_linea = l.id
        WHERE c.id = ?
        LIMIT 1
    ");
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param("i", $cid);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();

    if (!$row) {
        return false;
    }
    if (intval($row['id_sede']) !== $user_sede) {
        return false;
    }
    if ($is_admin) {
        return true;
    }
    $conv_agente = intval($row['id_agente'] ?? 0);
    if ($conv_agente === $ag_id) {
        return true;
    }
    if ($allow_waiting_for_operador && ($conv_agente === 0 || $row['estado'] === 'ESPERA_ASIGNACION')) {
        return true;
    }
    return false;
}

function authorize_cliente_access($con, $cliente_id, $agente_info) {
    $cid = intval($cliente_id);
    if ($cid <= 0) {
        return false;
    }
    $ag_id = intval($agente_info['id'] ?? 0);
    $rol_raw = strtoupper(trim($agente_info['rol'] ?? ''));
    $is_master = ($ag_id === 1 || $rol_raw === 'MASTER');
    if ($is_master) {
        return true;
    }
    $user_sede = intval($agente_info['id_sede'] ?? 0);
    if ($user_sede <= 0) {
        return false;
    }

    $stmt = $con->prepare("
        SELECT 1
        FROM clientes_contactos cl
        WHERE cl.id = ?
          AND (
              cl.id_sede = ?
              OR EXISTS (
                  SELECT 1
                  FROM conversaciones c
                  JOIN lineas_whatsapp l ON c.id_linea = l.id
                  WHERE c.id_cliente = cl.id AND l.id_sede = ?
              )
          )
        LIMIT 1
    ");
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param("iii", $cid, $user_sede, $user_sede);
    $stmt->execute();
    $res = $stmt->get_result();
    $ok = ($res && $res->num_rows > 0);
    $stmt->close();
    return $ok;
}

function parse_meta_error_detail($res_meta, $status_code = 0) {
    if (isset($res_meta['error'])) {
        $code = $res_meta['error']['code'] ?? '';
        $msg = $res_meta['error']['message'] ?? '';
        $details = $res_meta['error']['error_data']['details'] ?? '';
        
        if ($code == 131047) {
            return "Ventana de 24 horas excedida (Error Meta 131047). El cliente debe enviar un mensaje primero o utilizar una plantilla aprobada.";
        } elseif ($code == 131026) {
            return "Mensaje no entregable (Error Meta 131026). El número de teléfono no posee WhatsApp activo o fue rechazado.";
        } elseif ($code == 131049) {
            return "Mensaje no entregado (Error Meta 131049). Restricción por salud de ecosistema o políticas de Meta.";
        } elseif ($code == 130472) {
            return "Restricción de Meta (Error 130472). El número forma parte de una prueba o restricción.";
        } else {
            return "Rechazado por Meta (Error $code): " . ($details ? $details : $msg);
        }
    }
    return "Fallo de conexión o HTTP $status_code con Meta WhatsApp Cloud API.";
}

$action = $_POST['action'] ?? '';

switch ($action) {
    case 'get_respuestas_rapidas':
        $rol_qr = strtoupper(trim((string)($agente_info_global['rol'] ?? '')));
        $is_master_qr = (intval($agente_info_global['id'] ?? 0) === 1 || $rol_qr === 'MASTER');
        $user_sede_qr = intval($agente_info_global['id_sede'] ?? 0);
        $data = [];
        if ($is_master_qr) {
            $stmtQr = $con->prepare("SELECT titulo, mensaje FROM respuestas_rapidas WHERE estado = ? ORDER BY id DESC");
            if ($stmtQr) {
                $stAct = 'ACTIVO';
                $stmtQr->bind_param("s", $stAct);
                if ($stmtQr->execute()) {
                    $resQr = $stmtQr->get_result();
                    while ($resQr && ($row = $resQr->fetch_assoc())) {
                        $data[] = $row;
                    }
                }
                $stmtQr->close();
            }
        } elseif ($user_sede_qr > 0) {
            $stmtQr = $con->prepare("SELECT titulo, mensaje FROM respuestas_rapidas WHERE estado = ? AND id_sede = ? ORDER BY id DESC");
            if ($stmtQr) {
                $stAct = 'ACTIVO';
                $stmtQr->bind_param("si", $stAct, $user_sede_qr);
                if ($stmtQr->execute()) {
                    $resQr = $stmtQr->get_result();
                    while ($resQr && ($row = $resQr->fetch_assoc())) {
                        $data[] = $row;
                    }
                }
                $stmtQr->close();
            }
        }
        echo json_encode(['status' => 'success', 'data' => $data]);
        break;

    case 'get_bot_respuestas':
        $agente = $agente_info_global;
        $rol = $agente['rol'] ?? 'AGENTE';
        $user_sede = isset($agente['id_sede']) ? intval($agente['id_sede']) : 0;
        
        $id_sede = 2; // Default to Sede 2 (SUPERFORMICA) if MASTER or Sede 1 referenced
        if ($rol !== 'MASTER' && $user_sede > 0) {
            $id_sede = $user_sede;
        }
        
        $stmt = $con->prepare("SELECT disparador, mensaje FROM bot_respuestas WHERE id_sede = ? AND estado = 'ACTIVO' ORDER BY disparador ASC");
        $data = [];
        if ($stmt) {
            $stmt->bind_param("i", $id_sede);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $data[] = $row;
            }
            $stmt->close();
        }
        echo json_encode(['status' => 'success', 'data' => $data]);
        break;

    case 'create_quick_reply':
        $titulo = trim($_POST['titulo'] ?? '');
        $mensaje = trim($_POST['mensaje'] ?? '');
        if (!empty($titulo) && !empty($mensaje)) {
            $agente = $agente_info_global;
            $id_sede = intval($agente['id_sede'] ?? 1);

            $stmt = $con->prepare("INSERT INTO respuestas_rapidas (id_sede, titulo, mensaje, estado) VALUES (?, ?, ?, 'ACTIVO')");
            if ($stmt) {
                $stmt->bind_param("iss", $id_sede, $titulo, $mensaje);
                if ($stmt->execute()) {
                    $new_qr_id = intval($stmt->insert_id);
                    $stmt->close();
                    registrar_auditoria(
                        'bandeja',
                        'CREAR_RESPUESTA_RAPIDA',
                        "Respuesta rápida '$titulo' creada desde bandeja (#$new_qr_id)",
                        null,
                        ['id' => $new_qr_id, 'id_sede' => $id_sede, 'titulo' => $titulo, 'mensaje' => $mensaje],
                        $con,
                        $agente_id,
                        $id_sede
                    );
                    echo json_encode(['status' => 'success']);
                } else {
                    starfi_log_exception('bandeja', 'Error ejecutando create_quick_reply', ['sql_error' => $stmt->error]);
                    $stmt->close();
                    echo json_encode(['status' => 'error', 'message' => 'Error al guardar la respuesta']);
                }
            } else {
                starfi_log_exception('bandeja', 'Error preparando create_quick_reply', ['sql_error' => $con->error]);
                echo json_encode(['status' => 'error', 'message' => 'Error de base de datos']);
            }
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Título y mensaje son obligatorios']);
        }
        break;

    case 'load_chats':
        $filter = $_POST['filter'] ?? 'mis-chats';
        
        $join_condition = "AND c.estado != 'CERRADO'";
        if ($filter === 'cerrados') {
            $join_condition = "AND c.estado = 'CERRADO'";
        } elseif ($filter === 'ventas' || $filter === 'campanas' || $filter === 'todos') {
            $join_condition = ""; // Permite listar conversaciones tanto abiertas como cerradas
        }

        // FASE 1: Paginación indexada ligera (sin escanear textos de mensajes_y_eventos en toda la tabla)
        // Nota: En InnoDB, KEY(id_conversacion) incluye implícitamente el PRIMARY KEY(id) -> (id_conversacion, id),
        // por lo que (SELECT MAX(id) FROM mensajes_y_eventos WHERE id_conversacion = c.id) es un lookup O(1) "Using index".
        $where_clauses = "WHERE cl.id_empresa = 1";
        
        $agente = $agente_info_global;
        $agente_id_actual = intval($agente['id'] ?? $agente_id);
        $rol_raw = strtoupper(trim($agente['rol'] ?? ''));
        $is_master = ($agente_id_actual === 1 || $rol_raw === 'MASTER' || $rol_raw === 'MASTER CI');
        $is_admin = (!$is_master && ($rol_raw === 'ADMINISTRADOR' || $rol_raw === 'ADMIN' || $rol_raw === 'GERENTE'));
        $is_operador = (!$is_master && !$is_admin);
        $user_sede = isset($agente['id_sede']) ? intval($agente['id_sede']) : 0;
        $sede_sla_eff = (!$is_master && $user_sede > 0) ? $user_sede : intval($_POST['id_sede'] ?? 0);
        $sla_cfg_active = starfi_get_sla_config($con, $sede_sla_eff);
        $sla_crit_min = max(2, intval($sla_cfg_active['amarillo_max_min'] ?? 15));

        $bind_types = '';
        $bind_params = [];

        if ($filter === 'mis-chats') {
            $where_clauses .= " AND c.id_agente = ?";
            $bind_types .= 'i';
            $bind_params[] = $agente_id;
        } elseif ($filter === 'clientes') {
            $where_clauses .= " AND EXISTS (SELECT 1 FROM mensajes_y_eventos me WHERE me.id_conversacion = c.id AND me.origen = 'CLIENTE')";
        } elseif ($filter === 'campanas') {
            $where_clauses .= " AND EXISTS (SELECT 1 FROM mensajes_y_eventos me_camp WHERE me_camp.id_conversacion = c.id AND me_camp.origen = 'API_TRANSACCIONAL' AND me_camp.contenido NOT LIKE '%send_confirmacion_compra%' AND (me_camp.contenido LIKE '%starfi_difusion_directa%' OR me_camp.contenido LIKE '%[DIFUSIÓN:%' OR me_camp.contenido LIKE '%| Texto:%' OR IFNULL(me_camp.categoria_meta, '') = 'MARKETING'))";
        } elseif ($filter === 'ventas') {
            $where_clauses .= " AND (
                c.resultado_comercial = 'VENTA_CERRADA' 
                OR c.resultado_comercial LIKE '%VENTA%'
                OR c.fecha_cierre_venta IS NOT NULL
                OR EXISTS (SELECT 1 FROM mensajes_y_eventos me WHERE me.id_conversacion = c.id AND me.origen = 'API_TRANSACCIONAL' AND (me.contenido LIKE '%send_confirmacion_compra%' OR (me.contenido NOT LIKE '%starfi_difusion_directa%' AND me.contenido NOT LIKE '%[DIFUSIÓN:%' AND me.contenido NOT LIKE '%| Texto:%' AND IFNULL(me.categoria_meta, '') != 'MARKETING')))
            )";
        } elseif ($filter === 'no-leido') {
            $where_clauses .= " AND c.mensajes_no_leidos > 0";
        } elseif ($filter === 'sla-critico') {
            $where_clauses .= " AND c.estado NOT IN ('CERRADO', 'RESUELTO') AND EXISTS (
                SELECT 1 FROM mensajes_y_eventos mc
                WHERE mc.id_conversacion = c.id
                  AND mc.origen = 'CLIENTE'
                  AND mc.timestamp <= (NOW() - INTERVAL ? MINUTE)
                  AND NOT EXISTS (
                      SELECT 1 FROM mensajes_y_eventos ma
                      WHERE ma.id_conversacion = c.id
                        AND ma.origen = 'AGENTE'
                        AND ma.timestamp >= mc.timestamp
                  )
            )";
            $bind_types .= 'i';
            $bind_params[] = $sla_crit_min;
        } elseif ($filter === 'urgentes') {
            $where_clauses .= " AND c.sentimiento_cliente = 'URGENTE_MOLESTO' AND c.estado NOT IN ('CERRADO', 'RESUELTO')";
        } elseif ($filter === 'cerrados') {
            $where_clauses .= " AND c.estado = 'CERRADO'";
        }
        
        // RESTRICCIÓN PARA OPERADOR: No puede ver Ventas ni Clientes, y sólo puede ver mensajes asignados a él
        if ($is_operador) {
            if ($filter === 'ventas' || $filter === 'clientes') {
                echo json_encode(['status' => 'success', 'data' => [], 'page' => 1, 'limit' => 20, 'has_more' => false]);
                break;
            }
            $where_clauses .= " AND c.id_agente = ?";
            $bind_types .= 'i';
            $bind_params[] = $agente_id_actual;
        } else {
            $selected_agente = intval($_POST['id_agente'] ?? 0);
            if ($selected_agente > 0) {
                $where_clauses .= " AND c.id_agente = ?";
                $bind_types .= 'i';
                $bind_params[] = $selected_agente;
            }
        }

        if (!$is_master && $user_sede > 0) {
            $where_clauses .= " AND l.id_sede = ?";
            $bind_types .= 'i';
            $bind_params[] = $user_sede;
        } else {
            $id_sede = isset($_POST['id_sede']) ? intval($_POST['id_sede']) : 0;
            if ($id_sede > 0) {
                $where_clauses .= " AND l.id_sede = ?";
                $bind_types .= 'i';
                $bind_params[] = $id_sede;
            }
        }

        $search_query = trim($_POST['search_query'] ?? '');
        $search_phone = preg_replace('/[^0-9]/', '', trim($_POST['search_phone'] ?? ''));
        $target_conv_id = intval($_POST['target_conv_id'] ?? 0);

        if ($target_conv_id > 0) {
            $where_clauses .= " AND c.id = ?";
            $bind_types .= 'i';
            $bind_params[] = $target_conv_id;
        } elseif ($search_query !== '') {
            $sq_like = '%' . $search_query . '%';
            $sq_digits = preg_replace('/[^0-9]/', '', $search_query);
            $where_clauses .= " AND (cl.nombre LIKE ? OR cl.numero_whatsapp LIKE ?)";
            $bind_types .= 'ss';
            $bind_params[] = $sq_like;
            $bind_params[] = ($sq_digits !== '') ? ('%' . $sq_digits . '%') : $sq_like;
        } elseif ($search_phone !== '') {
            $where_clauses .= " AND cl.numero_whatsapp LIKE ?";
            $bind_types .= 's';
            $bind_params[] = '%' . $search_phone . '%';
        }

        $page = max(1, intval($_POST['page'] ?? 1));
        $limit = max(1, min(50, intval($_POST['limit'] ?? 20)));
        $offset = ($page - 1) * $limit;
        $fetch_limit = $limit + 1;

        $query = "
            SELECT 
                c.id, 
                cl.id AS id_cliente, 
                IFNULL(l.id_sede, IFNULL(cl.id_sede, 0)) AS id_sede,
                cl.nombre AS cliente_nombre, 
                cl.numero_whatsapp, 
                IFNULL(c.estado, 'SIN INICIAR') AS estado, 
                IFNULL(c.fecha_inicio, cl.fecha_registro) AS fecha_inicio,
                IFNULL(c.mensajes_no_leidos, 0) AS no_leidos,
                IFNULL(s.nombre_sede, 'Sede Principal') AS nombre_sede,
                up.nombre AS nombre_asesor,
                IFNULL(cl.calificacion_calidad, 0) AS calificacion_calidad,
                IFNULL(c.sentimiento_cliente, 'NEUTRO') AS sentimiento_cliente,
                c.resumen_ia,
                c.resultado_comercial,
                c.fecha_cierre_venta,
                c.ultimo_msg_id
            FROM conversaciones c
            JOIN clientes_contactos cl ON cl.id = c.id_cliente $join_condition
            LEFT JOIN lineas_whatsapp l ON c.id_linea = l.id
            LEFT JOIN sedes s ON l.id_sede = s.id
            LEFT JOIN usuario_perfil up ON c.id_agente = up.id_usuario
            $where_clauses
            ORDER BY c.ultimo_msg_id DESC, c.id DESC
            LIMIT ? OFFSET ?
        ";
        $bind_types .= 'ii';
        $bind_params[] = $fetch_limit;
        $bind_params[] = $offset;

        $chats = [];
        $stmtChats = $con->prepare($query);
        if ($stmtChats) {
            $stmtChats->bind_param($bind_types, ...$bind_params);
            if ($stmtChats->execute()) {
                $res = $stmtChats->get_result();
                while ($res && ($row = $res->fetch_assoc())) {
                    $chats[] = $row;
                }
            } else {
                starfi_log_exception('bandeja', 'Error ejecutando load_chats', ['sql_error' => $stmtChats->error]);
            }
            $stmtChats->close();
        } else {
            starfi_log_exception('bandeja', 'Error preparando load_chats', ['sql_error' => $con->error]);
        }

        $has_more = false;
        if (count($chats) > $limit) {
            $has_more = true;
            array_pop($chats);
        }

        // Reloj del servidor en epoch para sincronización exacta de Ventana Meta 24h ([COM-01]) y Semáforo SLA ([COM-04])
        $server_now_epoch = time();
        $stmtNowEp = $con->prepare("SELECT UNIX_TIMESTAMP(NOW()) AS now_ep");
        if ($stmtNowEp && $stmtNowEp->execute()) {
            $resNow = $stmtNowEp->get_result();
            if ($resNow && ($rn = $resNow->fetch_assoc())) {
                $server_now_epoch = intval($rn['now_ep']);
            }
            $stmtNowEp->close();
        }

        // FASE 2: Enriquecer ÚNICAMENTE las 20 conversaciones de la página actual (evita escanear miles de filas)
        if (!empty($chats)) {
            $conv_ids = [];
            $cli_ids_page = [];
            $last_msg_ids = [];
            foreach ($chats as $ch) {
                $cid = intval($ch['id']);
                if ($cid > 0) $conv_ids[] = $cid;
                $clid_p = intval($ch['id_cliente'] ?? 0);
                if ($clid_p > 0) $cli_ids_page[] = $clid_p;
                $mid = intval($ch['ultimo_msg_id'] ?? 0);
                if ($mid > 0) $last_msg_ids[] = $mid;
            }

            // 2A. Obtener texto, timestamp y origen del último mensaje por PRIMARY KEY (instantáneo)
            $last_msgs_map = [];
            if (!empty($last_msg_ids)) {
                $rows_last = bandeja_fetch_in_ints(
                    $con,
                    "SELECT id, id_conversacion, timestamp, contenido, origen FROM mensajes_y_eventos WHERE id IN ({{IN_IDS}})",
                    [$last_msg_ids]
                );
                foreach ($rows_last as $rm) {
                    $last_msgs_map[intval($rm['id'])] = $rm;
                }
            }

            // 2B. Detectar banderas es_campana y es_venta solo para las 20 conversaciones visibles
            $flags_map = [];
            // 2C. [COM-01] Ventana Meta 24h y [COM-04] Semáforo SLA sin respuesta humana
            $win_sla_map = [];
            $sla_wait_map = [];
            // 2D. [COM-02] Etapa y Monto USD del Embudo de Ventas
            $deals_map = [];
            $deals_by_client_map = [];

            if (!empty($conv_ids)) {
                $rows_flags = bandeja_fetch_in_ints(
                    $con,
                    "SELECT 
                        id_conversacion,
                        MAX(CASE WHEN contenido NOT LIKE '%send_confirmacion_compra%' AND (contenido LIKE '%starfi_difusion_directa%' OR contenido LIKE '%[DIFUSIÓN:%' OR contenido LIKE '%| Texto:%' OR IFNULL(categoria_meta, '') = 'MARKETING') THEN 1 ELSE 0 END) AS flag_campana,
                        MAX(CASE WHEN contenido LIKE '%send_confirmacion_compra%' OR (contenido NOT LIKE '%starfi_difusion_directa%' AND contenido NOT LIKE '%[DIFUSIÓN:%' AND contenido NOT LIKE '%| Texto:%' AND IFNULL(categoria_meta, '') != 'MARKETING') THEN 1 ELSE 0 END) AS flag_venta
                    FROM mensajes_y_eventos
                    WHERE id_conversacion IN ({{IN_IDS}})
                      AND origen = 'API_TRANSACCIONAL'
                    GROUP BY id_conversacion",
                    [$conv_ids]
                );
                foreach ($rows_flags as $rf) {
                    $flags_map[intval($rf['id_conversacion'])] = $rf;
                }

                $rows_win_sla = bandeja_fetch_in_ints(
                    $con,
                    "SELECT 
                        id_conversacion,
                        MAX(CASE WHEN origen = 'CLIENTE' THEN UNIX_TIMESTAMP(timestamp) ELSE NULL END) AS last_cli_ep,
                        MAX(CASE WHEN origen = 'AGENTE' THEN UNIX_TIMESTAMP(timestamp) ELSE NULL END) AS last_ag_ep
                    FROM mensajes_y_eventos
                    WHERE id_conversacion IN ({{IN_IDS}})
                      AND origen IN ('CLIENTE', 'AGENTE')
                    GROUP BY id_conversacion",
                    [$conv_ids]
                );
                foreach ($rows_win_sla as $rw) {
                    $win_sla_map[intval($rw['id_conversacion'])] = $rw;
                }

                $rows_sla_wait = bandeja_fetch_in_ints(
                    $con,
                    "SELECT m.id_conversacion,
                           MIN(UNIX_TIMESTAMP(m.timestamp)) AS wait_since_ep
                    FROM mensajes_y_eventos m
                    LEFT JOIN (
                        SELECT id_conversacion, MAX(timestamp) AS max_ag_ts
                        FROM mensajes_y_eventos
                        WHERE id_conversacion IN ({{IN_IDS}})
                          AND origen = 'AGENTE'
                        GROUP BY id_conversacion
                    ) ag ON ag.id_conversacion = m.id_conversacion
                    WHERE m.id_conversacion IN ({{IN_IDS}})
                      AND m.origen = 'CLIENTE'
                      AND (ag.max_ag_ts IS NULL OR m.timestamp > ag.max_ag_ts)
                    GROUP BY m.id_conversacion",
                    [$conv_ids, $conv_ids]
                );
                foreach ($rows_sla_wait as $rsw) {
                    $sla_wait_map[intval($rsw['id_conversacion'])] = intval($rsw['wait_since_ep']);
                }

                $rows_deals = bandeja_fetch_in_ints(
                    $con,
                    "SELECT p.id, p.id_sede, p.id_conversacion, p.id_cliente, p.etapa, p.monto_estimado_usd
                    FROM pipeline_oportunidades p
                    INNER JOIN (
                        SELECT id_conversacion, MAX(id) AS max_pid
                        FROM pipeline_oportunidades
                        WHERE id_conversacion IN ({{IN_IDS}})
                        GROUP BY id_conversacion
                    ) pm ON pm.max_pid = p.id",
                    [$conv_ids]
                );
                foreach ($rows_deals as $rd) {
                    $deals_map[intval($rd['id_conversacion'])] = $rd;
                }

                if (!empty($cli_ids_page)) {
                    $rows_deals_cli = bandeja_fetch_in_ints(
                        $con,
                        "SELECT p.id, p.id_sede, p.id_conversacion, p.id_cliente, p.etapa, p.monto_estimado_usd
                        FROM pipeline_oportunidades p
                        INNER JOIN (
                            SELECT id_sede, id_cliente, MAX(id) AS max_pid
                            FROM pipeline_oportunidades
                            WHERE id_cliente IN ({{IN_IDS}})
                              AND id_sede > 0
                              AND etapa NOT IN ('GANADO', 'PERDIDO')
                            GROUP BY id_sede, id_cliente
                        ) pmc ON pmc.max_pid = p.id",
                        [$cli_ids_page]
                    );
                    foreach ($rows_deals_cli as $rdc) {
                        $key_sc = intval($rdc['id_sede']) . '_' . intval($rdc['id_cliente']);
                        $deals_by_client_map[$key_sc] = $rdc;
                    }
                }
            }

            foreach ($chats as &$ch) {
                $cid = intval($ch['id']);
                $clid_cur = intval($ch['id_cliente'] ?? 0);
                $sede_cur = intval($ch['id_sede'] ?? 0);
                $mid = intval($ch['ultimo_msg_id'] ?? 0);
                $lm = ($mid > 0 && isset($last_msgs_map[$mid])) ? $last_msgs_map[$mid] : null;
                $fl = isset($flags_map[$cid]) ? $flags_map[$cid] : null;
                $ws = isset($win_sla_map[$cid]) ? $win_sla_map[$cid] : null;
                $direct_dl = isset($deals_map[$cid]) ? $deals_map[$cid] : null;
                if ($direct_dl && $sede_cur > 0 && intval($direct_dl['id_sede'] ?? 0) > 0 && intval($direct_dl['id_sede']) !== $sede_cur) {
                    $direct_dl = null;
                }
                $dl = $direct_dl ?: (($sede_cur > 0 && isset($deals_by_client_map[$sede_cur . '_' . $clid_cur])) ? $deals_by_client_map[$sede_cur . '_' . $clid_cur] : null);

                $ch['ultimo_mensaje_ts']     = $lm ? $lm['timestamp'] : $ch['fecha_inicio'];
                $ch['ultimo_mensaje_texto']  = $lm ? $lm['contenido'] : null;
                $ch['ultimo_mensaje_origen'] = $lm ? $lm['origen'] : null;

                $es_venta_comercial = ($ch['resultado_comercial'] === 'VENTA_CERRADA' || !empty($ch['fecha_cierre_venta']));
                $ch['es_campana'] = ($fl && intval($fl['flag_campana']) === 1) ? 1 : 0;
                $ch['es_venta']   = ($es_venta_comercial || ($fl && intval($fl['flag_venta']) === 1)) ? 1 : 0;

                // [COM-01] Ventana Meta 24h
                $last_cli_ep = ($ws && !empty($ws['last_cli_ep'])) ? intval($ws['last_cli_ep']) : 0;
                $last_ag_ep  = ($ws && !empty($ws['last_ag_ep'])) ? intval($ws['last_ag_ep']) : 0;
                $exp_ep      = ($last_cli_ep > 0) ? ($last_cli_ep + 86400) : 0;
                $rem_sec     = ($exp_ep > $server_now_epoch) ? ($exp_ep - $server_now_epoch) : 0;
                $ch['last_client_epoch']        = $last_cli_ep;
                $ch['window_24h_open']          = ($rem_sec > 0) ? 1 : 0;
                $ch['window_24h_remaining_sec'] = $rem_sec;

                // [COM-04] Semáforo SLA en vivo (solo conversaciones abiertas)
                $is_closed = in_array(strtoupper((string)$ch['estado']), ['CERRADO', 'RESUELTO'], true);
                $wait_since_ep = (!$is_closed && isset($sla_wait_map[$cid])) ? intval($sla_wait_map[$cid]) : 0;
                $ch['sla_wait_since_epoch'] = $wait_since_ep;
                $ch['sla_human_replied']    = (!$is_closed && $last_cli_ep > 0 && $wait_since_ep === 0 && $last_ag_ep >= $last_cli_ep) ? 1 : 0;

                // [COM-02] Embudo Kanban
                $ch['deal_id']        = $dl ? intval($dl['id']) : 0;
                $ch['deal_etapa']     = $dl ? $dl['etapa'] : null;
                $ch['deal_monto_usd'] = $dl ? round(floatval($dl['monto_estimado_usd']), 2) : null;

                // [IA-02] Sentimiento automático e [IA-01] Resumen IA en caché
                $sent_code = IaConnector::normalizarSentimiento($ch['sentimiento_cliente'] ?? 'NEUTRO');
                if ($sent_code === 'NEUTRO' && $ch['ultimo_mensaje_origen'] === 'CLIENTE' && !empty($ch['ultimo_mensaje_texto'])) {
                    $sent_code = IaConnector::clasificarSentimientoTexto((string)$ch['ultimo_mensaje_texto']);
                }
                $ch['sentimiento_cliente'] = $sent_code;
                $ch['sentimiento_label']   = IaConnector::etiquetaHumanaSentimiento($sent_code);

                $res_bullets = [];
                if (!empty($ch['resumen_ia'])) {
                    $dec_b = json_decode((string)$ch['resumen_ia'], true);
                    if (is_array($dec_b)) {
                        $res_bullets = array_slice(array_values(array_map('strval', $dec_b)), 0, 3);
                    }
                }
                $ch['resumen_ia_bullets'] = $res_bullets;

                unset($ch['ultimo_msg_id'], $ch['resultado_comercial'], $ch['fecha_cierre_venta'], $ch['resumen_ia']);
            }
            unset($ch);
        }

        echo json_encode([
            'status' => 'success', 
            'data' => $chats,
            'page' => $page,
            'limit' => $limit,
            'has_more' => $has_more,
            'server_now_epoch' => $server_now_epoch,
            'sla_config' => $sla_cfg_active
        ]);
        break;

    case 'load_messages':
        $conversacion_id = intval($_POST['conversacion_id'] ?? 0);
        $agente = $agente_info_global;
        $agente_id_actual = intval($agente['id'] ?? $agente_id);
        $rol_raw = strtoupper(trim($agente['rol'] ?? ''));
        $is_master = ($agente_id_actual === 1 || $rol_raw === 'MASTER' || $rol_raw === 'MASTER CI');
        $is_admin = (!$is_master && ($rol_raw === 'ADMINISTRADOR' || $rol_raw === 'ADMIN' || $rol_raw === 'GERENTE'));
        $is_operador = (!$is_master && !$is_admin);

        if ($conversacion_id > 0 && !authorize_conversacion_access($con, $conversacion_id, $agente_info_global, false)) {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => 'Acceso denegado. No tienes autorización para esta conversación o sede.']);
            break;
        }
        
        $query = "
            SELECT m.id, m.tipo, m.origen, m.contenido, m.timestamp, m.estado_envio, m.url_archivo, m.reply_to_text, m.id_mensaje_meta, m.error_detalle, up.nombre as nombre_agente 
            FROM mensajes_y_eventos m
            LEFT JOIN usuario_perfil up ON m.id_agente = up.id_usuario
            WHERE m.id_conversacion = ? 
            ORDER BY m.timestamp ASC
        ";
        $stmt = $con->prepare($query);
        if ($stmt) {
            $stmt->bind_param("i", $conversacion_id);
            $stmt->execute();
            $res = $stmt->get_result();
            
            // Marcar mensajes como leídos solo si es OPERADOR al abrir.
            // Para Administrador/Master se mantiene sin leer a menos que respondan.
            if ($is_operador) {
                $stmtReadOp = $con->prepare("UPDATE conversaciones SET mensajes_no_leidos = 0 WHERE id = ? AND mensajes_no_leidos > 0");
                if ($stmtReadOp) {
                    $stmtReadOp->bind_param("i", $conversacion_id);
                    $stmtReadOp->execute();
                    $stmtReadOp->close();
                }
            }
            
            $messages = [];
            while ($row = $res->fetch_assoc()) {
                // Formatting contact strings sent by BOT
                if ($row['origen'] == 'BOT' && strpos($row['contenido'], 'Contacto enviado:') === 0) {
                    $row['tipo'] = 'CONTACTO'; // New type to help UI identify
                }
                $messages[] = $row;
            }
            $win24 = get_conversacion_window_24h($con, $conversacion_id);
            $deal_info = get_conversacion_deal_info($con, $conversacion_id, intval($_POST['cliente_id'] ?? 0));

            $sent_conv = 'NEUTRO';
            $res_ia_bullets = [];
            $res_ia_ts = null;
            if ($conversacion_id > 0) {
                $rowConvIa = bandeja_fetch_one(
                    $con,
                    "SELECT sentimiento_cliente, sentimiento_actualizado, resumen_ia, resumen_ia_actualizado FROM conversaciones WHERE id = ? LIMIT 1",
                    "i",
                    [$conversacion_id]
                );
                if ($rowConvIa) {
                    $sent_conv = IaConnector::normalizarSentimiento($rowConvIa['sentimiento_cliente'] ?? 'NEUTRO');
                    if (empty($rowConvIa['sentimiento_actualizado']) && !empty($messages) && !(function_exists('starfi_tx_is_active') && starfi_tx_is_active($con))) {
                        $autoSent = IaConnector::actualizarSentimientoConversacion($con, $conversacion_id, null);
                        if (is_string($autoSent) && $autoSent !== '') {
                            $sent_conv = $autoSent;
                        }
                    }
                    if (!empty($rowConvIa['resumen_ia'])) {
                        $decRes = json_decode((string)$rowConvIa['resumen_ia'], true);
                        if (is_array($decRes)) {
                            $res_ia_bullets = array_slice(array_values(array_map('strval', $decRes)), 0, 3);
                        }
                    }
                    $res_ia_ts = $rowConvIa['resumen_ia_actualizado'] ?? null;
                }
            }

            echo json_encode([
                'status' => 'success',
                'data' => $messages,
                'window_24h' => $win24,
                'deal' => $deal_info,
                'sentimiento' => $sent_conv,
                'sentimiento_label' => IaConnector::etiquetaHumanaSentimiento($sent_conv),
                'resumen_ia_bullets' => $res_ia_bullets,
                'resumen_ia_actualizado' => $res_ia_ts
            ]);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Error preparando consulta.']);
        }
        break;
        
    case 'send_message':
        $conversacion_id = intval($_POST['conversacion_id'] ?? 0);
        $cliente_id = intval($_POST['cliente_id'] ?? 0);
        $contenido = trim($_POST['contenido'] ?? '');
        $is_internal = intval($_POST['is_internal'] ?? 0);
        
        if (empty($contenido) || ($conversacion_id <= 0 && $cliente_id <= 0)) {
            echo json_encode(['status' => 'error', 'message' => 'Datos incompletos.']);
            exit;
        }

        // [COM-01] Bloqueo automático estricto si la Ventana Meta 24h está cerrada (salvo Notas Internas privadas)
        if ($is_internal !== 1) {
            if ($conversacion_id > 0) {
                if (!authorize_conversacion_access($con, $conversacion_id, $agente_info_global, true)) {
                    http_response_code(403);
                    echo json_encode(['status' => 'error', 'message' => 'No tienes autorización para responder en esta conversación o sede.']);
                    exit;
                }
                $win_chk = get_conversacion_window_24h($con, $conversacion_id);
                if (!$win_chk['is_open']) {
                    echo json_encode([
                        'status' => 'error',
                        'code' => 'WINDOW_24H_EXPIRED',
                        'message' => 'La ventana gratuita de 24h de Meta ha expirado. Usa el botón "Reactivar con Plantilla Oficial Meta" para volver a escribirle al cliente.'
                    ]);
                    exit;
                }
            } else {
                echo json_encode([
                    'status' => 'error',
                    'code' => 'WINDOW_24H_EXPIRED',
                    'message' => 'Este contacto aún no tiene ventana activa de 24h. Inicia o reactiva la conversación con una Plantilla Oficial Meta.'
                ]);
                exit;
            }
        }

        $is_new_chat = false;
        $conv_antes = null;
        $sede_conv = 0;
        // Si no hay conversación activa, la creamos respetando la sede del agente / cliente
        if ($conversacion_id <= 0 && $cliente_id > 0) {
            if (!authorize_cliente_access($con, $cliente_id, $agente_info_global)) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'No tienes autorización sobre este cliente o sede.']);
                exit;
            }
            $agente_info = $agente_info_global;
            $ag_id_chk = intval($agente_info['id'] ?? 0);
            $rol_chk = strtoupper(trim($agente_info['rol'] ?? ''));
            $is_master_chk = ($ag_id_chk === 1 || $rol_chk === 'MASTER' || $rol_chk === 'MASTER CI' || ($rol_chk === 'ADMIN' && intval($agente_info['id_sede'] ?? 0) === 0));
            $user_sede = isset($agente_info['id_sede']) ? intval($agente_info['id_sede']) : 0;
            
            $id_linea = null;
            if ($user_sede > 0) {
                $rowLin = bandeja_fetch_one($con, "SELECT id, id_sede FROM lineas_whatsapp WHERE id_sede = ? AND (estado = 'ACTIVO' OR estado_conexion = 'CONECTADO' OR estado = 'CONECTADO') LIMIT 1", "i", [$user_sede]);
                if ($rowLin) {
                    $id_linea = intval($rowLin['id']);
                    $sede_conv = intval($rowLin['id_sede']);
                }
            }
            if (!$id_linea && $is_master_chk) {
                $rowCliSede = bandeja_fetch_one($con, "SELECT id_sede FROM clientes_contactos WHERE id = ? LIMIT 1", "i", [$cliente_id]);
                $cli_sede = $rowCliSede ? intval($rowCliSede['id_sede'] ?? 0) : 0;
                if ($cli_sede > 0) {
                    $rowLin = bandeja_fetch_one($con, "SELECT id, id_sede FROM lineas_whatsapp WHERE id_sede = ? AND (estado = 'ACTIVO' OR estado_conexion = 'CONECTADO' OR estado = 'CONECTADO') LIMIT 1", "i", [$cli_sede]);
                    if ($rowLin) {
                        $id_linea = intval($rowLin['id']);
                        $sede_conv = intval($rowLin['id_sede']);
                    }
                }
            }
            if (!$id_linea) {
                echo json_encode(['status' => 'error', 'message' => 'No hay una línea de WhatsApp configurada y activa exclusivamente para esta sede. No se puede iniciar el chat cruzando líneas de otra sede.']);
                exit;
            }
            
            $stmt = $con->prepare("INSERT INTO conversaciones (id_linea, id_cliente, id_agente, estado) VALUES (?, ?, ?, 'ATENDIENDO')");
            $stmt->bind_param("iii", $id_linea, $cliente_id, $agente_id);
            $stmt->execute();
            $conversacion_id = intval($stmt->insert_id);
            $stmt->close();
            $is_new_chat = true;
        } else {
            if (!authorize_conversacion_access($con, $conversacion_id, $agente_info_global, true)) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'No tienes autorización para responder en esta conversación o sede.']);
                exit;
            }
            $conv_antes = bandeja_fetch_one($con, "SELECT c.id, c.id_agente, c.estado, l.id_sede FROM conversaciones c LEFT JOIN lineas_whatsapp l ON c.id_linea = l.id WHERE c.id = ? LIMIT 1", "i", [$conversacion_id]);
            $sede_conv = intval($conv_antes['id_sede'] ?? 0);
            // Auto-assign to agent if replying to a waiting chat
            $stmtTake = $con->prepare("UPDATE conversaciones SET estado = 'ATENDIENDO', id_agente = ?, fecha_primera_respuesta = IFNULL(fecha_primera_respuesta, NOW()) WHERE id = ? AND (id_agente IS NULL OR estado = 'ESPERA_ASIGNACION')");
            if ($stmtTake) {
                $stmtTake->bind_param("ii", $agente_id, $conversacion_id);
                $stmtTake->execute();
                $stmtTake->close();
            }
        }
        
        $is_internal = intval($_POST['is_internal'] ?? 0);
        $id_mensaje_meta = null;
        $origen = 'AGENTE';
        $tipo = 'TEXTO';
        $estado_envio = ($is_internal === 1) ? 'ENVIADO' : 'PENDIENTE';
        $error_detalle = null;
        
        if ($is_internal === 1) {
            $origen = 'NOTA_INTERNA';
        } else {
            $chat_data = bandeja_fetch_one(
                $con,
                "SELECT c.id_cliente, cl.numero_whatsapp, l.id_sede, l.meta_token, l.meta_app_id AS phone_number_id
                 FROM conversaciones c
                 JOIN clientes_contactos cl ON c.id_cliente = cl.id
                 JOIN lineas_whatsapp l ON c.id_linea = l.id
                 WHERE c.id = ? LIMIT 1",
                "i",
                [$conversacion_id]
            );
            if ($chat_data && $sede_conv <= 0) {
                $sede_conv = intval($chat_data['id_sede'] ?? 0);
            }

            $resolved_send_tok = $chat_data ? starfi_resolve_meta_oauth_token($chat_data['meta_token'] ?? '') : '';
            if ($chat_data && $resolved_send_tok !== '' && $resolved_send_tok !== 'temp_token') {
                $numero_destino = preg_replace('/[^0-9]/', '', $chat_data['numero_whatsapp']);
                $meta_token = $resolved_send_tok;
                $phone_number_id = $chat_data['phone_number_id'];

                $url = "https://graph.facebook.com/" . (defined('META_API_VERSION') ? META_API_VERSION : 'v23.0') . "/{$phone_number_id}/messages";
                
                $post_data = [
                    'messaging_product' => 'whatsapp',
                    'recipient_type' => 'individual',
                    'to' => $numero_destino,
                    'type' => 'text',
                    'text' => [
                        'preview_url' => false,
                        'body' => $contenido
                    ]
                ];
                
                $reply_meta_id = $_POST['reply_to_meta_id'] ?? '';
                if (!empty($reply_meta_id)) {
                    $post_data['context'] = [
                        'message_id' => $reply_meta_id
                    ];
                }

                $ch = curl_init($url);
                curl_setopt($ch, CURLOPT_POST, 1);
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($post_data));
                curl_setopt($ch, CURLOPT_HTTPHEADER, [
                    'Authorization: Bearer ' . $meta_token,
                    'Content-Type: application/json'
                ]);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
                curl_setopt($ch, CURLOPT_TIMEOUT, 5);
                $response = curl_exec($ch);
                $status_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                
                $res_meta = json_decode((string)$response, true);
                if (isset($res_meta['messages'][0]['id'])) {
                    $id_mensaje_meta = $res_meta['messages'][0]['id'];
                    $estado_envio = 'ENVIADO';
                } else {
                    $estado_envio = 'FALLIDO';
                    $error_detalle = parse_meta_error_detail($res_meta, $status_code);
                }
            }
        }
        
        $reply_to_meta_id = $_POST['reply_to_meta_id'] ?? null;
        $reply_to_text = $_POST['reply_to_text'] ?? null;
        if(empty($reply_to_meta_id)) $reply_to_meta_id = null;
        if(empty($reply_to_text)) $reply_to_text = null;
        
        $query = "INSERT INTO mensajes_y_eventos (id_conversacion, tipo, origen, id_agente, contenido, id_mensaje_meta, reply_to_meta_id, reply_to_text, estado_envio, error_detalle) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $stmt = $con->prepare($query);
        if ($stmt) {
            $stmt->bind_param("ississssss", $conversacion_id, $tipo, $origen, $agente_id, $contenido, $id_mensaje_meta, $reply_to_meta_id, $reply_to_text, $estado_envio, $error_detalle);
            if ($stmt->execute()) {
                $new_msg_id = intval($stmt->insert_id);
                $stmt->close();
                $stmtUpC = $con->prepare("UPDATE conversaciones SET mensajes_no_leidos = 0, ultimo_msg_id = GREATEST(IFNULL(ultimo_msg_id, 0), ?) WHERE id = ?");
                if ($stmtUpC) {
                    $stmtUpC->bind_param("ii", $new_msg_id, $conversacion_id);
                    $stmtUpC->execute();
                    $stmtUpC->close();
                }
                registrar_auditoria(
                    'bandeja',
                    $is_internal === 1 ? 'CREAR_NOTA_INTERNA' : 'ENVIAR_MENSAJE',
                    ($is_internal === 1 ? 'Nota interna registrada' : 'Mensaje enviado') . " en conversación #$conversacion_id",
                    $conv_antes,
                    ['conversacion_id' => $conversacion_id, 'message_id' => $new_msg_id, 'origen' => $origen, 'estado_envio' => $estado_envio],
                    $con,
                    $agente_id,
                    $sede_conv ?: null
                );
                echo json_encode(['status' => 'success', 'message_id' => $new_msg_id, 'new_chat_id' => ($is_new_chat ? $conversacion_id : null)]);
            } else {
                starfi_log_exception('bandeja', 'Error ejecutando INSERT mensajes_y_eventos en send_message', ['conversacion_id' => $conversacion_id, 'sql_error' => $stmt->error]);
                $stmt->close();
                echo json_encode(['status' => 'error', 'message' => 'Fallo al guardar mensaje en BD.']);
            }
        } else {
            starfi_log_exception('bandeja', 'Error preparando INSERT mensajes_y_eventos en send_message', ['sql_error' => $con->error]);
            echo json_encode(['status' => 'error', 'message' => 'Fallo al guardar mensaje en BD.']);
        }
        break;

    case 'upload_media':
        $conversacion_id = intval($_POST['conversacion_id'] ?? 0);
        $cliente_id = intval($_POST['cliente_id'] ?? 0);

        if ($conversacion_id <= 0 && $cliente_id <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'Datos de destinatario incompletos.']);
            exit;
        }
        if ($conversacion_id > 0 && !authorize_conversacion_access($con, $conversacion_id, $agente_info_global, true)) {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => 'No tienes autorización sobre esta conversación o sede.']);
            exit;
        }
        // [COM-01] Bloquear adjuntos fuera de la ventana de 24h de Meta
        if ($conversacion_id <= 0 || !get_conversacion_window_24h($con, $conversacion_id)['is_open']) {
            echo json_encode([
                'status' => 'error',
                'code' => 'WINDOW_24H_EXPIRED',
                'message' => 'La ventana gratuita de 24h de Meta ha expirado. Reactiva primero la conversación con una Plantilla Oficial Meta.'
            ]);
            exit;
        }
        $id_linea_upload = null;
        if ($conversacion_id <= 0 && $cliente_id > 0) {
            if (!authorize_cliente_access($con, $cliente_id, $agente_info_global)) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'No tienes autorización sobre este cliente o sede.']);
                exit;
            }
            $agente_info = $agente_info_global;
            $ag_id_chk = intval($agente_info['id'] ?? 0);
            $rol_chk = strtoupper(trim($agente_info['rol'] ?? ''));
            $is_master_chk = ($ag_id_chk === 1 || $rol_chk === 'MASTER' || $rol_chk === 'MASTER CI' || ($rol_chk === 'ADMIN' && intval($agente_info['id_sede'] ?? 0) === 0));
            $user_sede = isset($agente_info['id_sede']) ? intval($agente_info['id_sede']) : 0;

            if ($user_sede > 0) {
                $rowLin = bandeja_fetch_one($con, "SELECT id FROM lineas_whatsapp WHERE id_sede = ? AND (estado = 'ACTIVO' OR estado_conexion = 'CONECTADO' OR estado = 'CONECTADO') LIMIT 1", "i", [$user_sede]);
                if ($rowLin) {
                    $id_linea_upload = intval($rowLin['id']);
                }
            }
            if (!$id_linea_upload && $is_master_chk) {
                $rowCliSede = bandeja_fetch_one($con, "SELECT id_sede FROM clientes_contactos WHERE id = ? LIMIT 1", "i", [$cliente_id]);
                $cli_sede = $rowCliSede ? intval($rowCliSede['id_sede'] ?? 0) : 0;
                if ($cli_sede > 0) {
                    $rowLin = bandeja_fetch_one($con, "SELECT id FROM lineas_whatsapp WHERE id_sede = ? AND (estado = 'ACTIVO' OR estado_conexion = 'CONECTADO' OR estado = 'CONECTADO') LIMIT 1", "i", [$cli_sede]);
                    if ($rowLin) {
                        $id_linea_upload = intval($rowLin['id']);
                    }
                }
            }
            if (!$id_linea_upload) {
                echo json_encode(['status' => 'error', 'message' => 'No hay una línea de WhatsApp configurada y activa exclusivamente para esta sede. No se puede enviar multimedia cruzando líneas de otra sede.']);
                exit;
            }
        }
        
        if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            echo json_encode(['status' => 'error', 'message' => 'Error al subir archivo.']);
            exit;
        }
        
        $file = $_FILES['file'];
        if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            echo json_encode(['status' => 'error', 'message' => 'Carga de archivo inválida.']);
            exit;
        }
        if (intval($file['size'] ?? 0) <= 0 || intval($file['size'] ?? 0) > 5 * 1024 * 1024) {
            echo json_encode(['status' => 'error', 'message' => 'El archivo excede el tamaño máximo permitido (5 MB).']);
            exit;
        }

        $is_voice_note = (intval($_POST['is_voice_note'] ?? 0) === 1);
        $voice_duration_sec = max(0, min(900, intval($_POST['voice_duration_sec'] ?? 0)));
        $media_spec = starfi_detect_safe_chat_media($file['tmp_name'], $is_voice_note);
        if (!$media_spec) {
            echo json_encode(['status' => 'error', 'message' => $is_voice_note ? 'Formato de nota de voz no válido o vacío.' : 'Tipo de archivo no permitido.']);
            exit;
        }

        // QA-BUG-CRM6-04: Verificar si la línea destino posee token productivo Meta activo antes de aceptar audio/webm o audio/wav
        $line_has_live_meta = false;
        if ($is_voice_note) {
            if ($conversacion_id > 0) {
                $rowTokChk = bandeja_fetch_one(
                    $con,
                    "SELECT l.meta_token, l.meta_app_id FROM conversaciones c JOIN lineas_whatsapp l ON c.id_linea = l.id WHERE c.id = ? LIMIT 1",
                    "i",
                    [$conversacion_id]
                );
            } elseif ($id_linea_upload > 0) {
                $rowTokChk = bandeja_fetch_one(
                    $con,
                    "SELECT meta_token, meta_app_id FROM lineas_whatsapp WHERE id = ? LIMIT 1",
                    "i",
                    [$id_linea_upload]
                );
            } else {
                $rowTokChk = null;
            }
            $tokCandidate = starfi_resolve_meta_oauth_token($rowTokChk['meta_token'] ?? '');
            $appCandidate = trim((string)($rowTokChk['meta_app_id'] ?? ''));
            $line_has_live_meta = ($tokCandidate !== '' && $tokCandidate !== 'temp_token' && $appCandidate !== '');

            $voice_prep = starfi_prepare_meta_compatible_voice_audio($file['tmp_name'], $media_spec, $line_has_live_meta);
            if (empty($voice_prep['ok'])) {
                echo json_encode([
                    'status'  => 'error',
                    'code'    => $voice_prep['code'] ?? 'UNSUPPORTED_VOICE_CODEC',
                    'message' => $voice_prep['message'] ?? 'Formato de nota de voz no compatible con WhatsApp Cloud API.'
                ]);
                exit;
            }
            $media_spec = $voice_prep['spec'];
        } else {
            $voice_prep = ['transcoded' => false, 'temp_file' => null, 'source' => $file['tmp_name']];
        }

        $ext = $media_spec['ext'];
        $mime = $media_spec['mime'];
        $tipo_bd = $media_spec['tipo_bd'];
        $meta_type = $media_spec['meta_type'];
        $prefix_media = $is_voice_note ? 'media_voice_' : 'media_';
        $filename = $prefix_media . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        $upload_dir_abs = __DIR__ . '/../../assets/uploads';
        if (!is_dir($upload_dir_abs)) {
            @mkdir($upload_dir_abs, 0775, true);
        }
        $dest_path = $upload_dir_abs . '/' . $filename;

        $moved_ok = false;
        if (!empty($voice_prep['transcoded']) && !empty($voice_prep['temp_file']) && is_file($voice_prep['temp_file'])) {
            $moved_ok = @rename($voice_prep['temp_file'], $dest_path);
            if (!$moved_ok) {
                $moved_ok = @copy($voice_prep['temp_file'], $dest_path);
                @unlink($voice_prep['temp_file']);
            }
        } else {
            $moved_ok = @move_uploaded_file($file['tmp_name'], $dest_path);
        }

        if ($moved_ok) {
            $url_archivo = '../../assets/uploads/' . $filename;
            if ($is_voice_note) {
                $dur_fmt = $voice_duration_sec > 0
                    ? (' (' . sprintf('%02d:%02d', intdiv($voice_duration_sec, 60), $voice_duration_sec % 60) . ')')
                    : '';
                $contenido = '🎤 Nota de voz' . $dur_fmt;
            } else {
                $contenido = basename((string)($file['name'] ?? $filename));
            }
            $id_mensaje_meta = null;
            $estado_envio_media = 'ENVIADO';
            $error_detalle_media = null;
            $conv_antes = null;
            
            $is_new_chat = false;
            if ($conversacion_id <= 0 && $cliente_id > 0) {
                $stmt = $con->prepare("INSERT INTO conversaciones (id_linea, id_cliente, id_agente, estado) VALUES (?, ?, ?, 'ATENDIENDO')");
                $stmt->bind_param("iii", $id_linea_upload, $cliente_id, $agente_id);
                $stmt->execute();
                $conversacion_id = intval($stmt->insert_id);
                $stmt->close();
                $is_new_chat = true;
            } else {
                $conv_antes = bandeja_fetch_one($con, "SELECT c.id, c.id_agente, c.estado, l.id_sede FROM conversaciones c LEFT JOIN lineas_whatsapp l ON c.id_linea = l.id WHERE c.id = ? LIMIT 1", "i", [$conversacion_id]);
                $stmtTake = $con->prepare("UPDATE conversaciones SET estado = 'ATENDIENDO', id_agente = ?, fecha_primera_respuesta = IFNULL(fecha_primera_respuesta, NOW()) WHERE id = ? AND (id_agente IS NULL OR estado = 'ESPERA_ASIGNACION')");
                if ($stmtTake) {
                    $stmtTake->bind_param("ii", $agente_id, $conversacion_id);
                    $stmtTake->execute();
                    $stmtTake->close();
                }
            }
            
            $chat_data = bandeja_fetch_one(
                $con,
                "SELECT c.id_cliente, cl.numero_whatsapp, l.id_sede, l.meta_token, l.meta_app_id AS phone_number_id
                 FROM conversaciones c
                 JOIN clientes_contactos cl ON c.id_cliente = cl.id
                 JOIN lineas_whatsapp l ON c.id_linea = l.id
                 WHERE c.id = ? LIMIT 1",
                "i",
                [$conversacion_id]
            );

            $resolved_media_tok = $chat_data ? starfi_resolve_meta_oauth_token($chat_data['meta_token'] ?? '') : '';
            if ($chat_data && $resolved_media_tok !== '' && $resolved_media_tok !== 'temp_token' && !empty($chat_data['phone_number_id'])) {
                $numero_destino = preg_replace('/[^0-9]/', '', $chat_data['numero_whatsapp']);
                $meta_token = $resolved_media_tok;
                $phone_number_id = $chat_data['phone_number_id'];

                $media_url = "https://graph.facebook.com/" . (defined('META_API_VERSION') ? META_API_VERSION : 'v23.0') . "/{$phone_number_id}/media";
                $cfile = new CURLFile($dest_path, $mime, $filename);
                $post_media = [
                    'messaging_product' => 'whatsapp',
                    'type' => $mime,
                    'file' => $cfile
                ];

                $ch = curl_init($media_url);
                curl_setopt($ch, CURLOPT_POST, 1);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $post_media);
                curl_setopt($ch, CURLOPT_HTTPHEADER, [
                    'Authorization: Bearer ' . $meta_token
                ]);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
                curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
                curl_setopt($ch, CURLOPT_TIMEOUT, 10);
                $media_response = curl_exec($ch);
                $media_http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                
                $media_data = json_decode((string)$media_response, true);
                
                if (isset($media_data['id'])) {
                    $media_id = $media_data['id'];
                    $msg_url = "https://graph.facebook.com/" . (defined('META_API_VERSION') ? META_API_VERSION : 'v23.0') . "/{$phone_number_id}/messages";
                    
                    $media_payload_node = ['id' => $media_id];
                    if ($meta_type === 'document') {
                        $media_payload_node['filename'] = $contenido;
                    } elseif ($meta_type === 'audio' && $is_voice_note && $mime === 'audio/ogg') {
                        $media_payload_node['voice'] = true;
                    }

                    $post_msg = [
                        'messaging_product' => 'whatsapp',
                        'recipient_type' => 'individual',
                        'to' => $numero_destino,
                        'type' => $meta_type,
                        $meta_type => $media_payload_node
                    ];

                    $ch2 = curl_init($msg_url);
                    curl_setopt($ch2, CURLOPT_POST, 1);
                    curl_setopt($ch2, CURLOPT_POSTFIELDS, json_encode($post_msg));
                    curl_setopt($ch2, CURLOPT_HTTPHEADER, [
                        'Authorization: Bearer ' . $meta_token,
                        'Content-Type: application/json'
                    ]);
                    curl_setopt($ch2, CURLOPT_RETURNTRANSFER, true);
                    curl_setopt($ch2, CURLOPT_SSL_VERIFYPEER, true);
                    curl_setopt($ch2, CURLOPT_CONNECTTIMEOUT, 4);
                    curl_setopt($ch2, CURLOPT_TIMEOUT, 10);
                    $response2 = curl_exec($ch2);
                    $msg_http_code = curl_getinfo($ch2, CURLINFO_HTTP_CODE);
                    curl_close($ch2);
                    
                    $res_meta2 = json_decode((string)$response2, true);
                    if (isset($res_meta2['messages'][0]['id'])) {
                        $id_mensaje_meta = $res_meta2['messages'][0]['id'];
                        $estado_envio_media = 'ENVIADO';
                    } else {
                        $estado_envio_media = 'FALLIDO';
                        $error_detalle_media = parse_meta_error_detail($res_meta2, $msg_http_code);
                    }
                } else {
                    $estado_envio_media = 'FALLIDO';
                    $error_detalle_media = parse_meta_error_detail($media_data, $media_http_code);
                }
            }

            $reply_to_meta_id = $_POST['reply_to_meta_id'] ?? null;
            $reply_to_text = $_POST['reply_to_text'] ?? null;
            
            $stmt_msg = $con->prepare("
                INSERT INTO mensajes_y_eventos (
                    id_conversacion, id_mensaje_meta, id_agente, tipo, origen, 
                    contenido, url_archivo, mime_type, estado_envio, error_detalle, reply_to_meta_id, reply_to_text
                ) VALUES (?, ?, ?, ?, 'AGENTE', ?, ?, ?, ?, ?, ?, ?)
            ");
            if ($stmt_msg) {
                $stmt_msg->bind_param(
                    "isissssssss",
                    $conversacion_id,
                    $id_mensaje_meta,
                    $agente_id,
                    $tipo_bd,
                    $contenido,
                    $url_archivo,
                    $mime,
                    $estado_envio_media,
                    $error_detalle_media,
                    $reply_to_meta_id,
                    $reply_to_text
                );
                if ($stmt_msg->execute()) {
                    $new_media_msg_id = intval($stmt_msg->insert_id);
                    $stmt_msg->close();
                    $stmtUpM = $con->prepare("UPDATE conversaciones SET mensajes_no_leidos = 0, ultimo_msg_id = GREATEST(IFNULL(ultimo_msg_id, 0), ?) WHERE id = ?");
                    if ($stmtUpM) {
                        $stmtUpM->bind_param("ii", $new_media_msg_id, $conversacion_id);
                        $stmtUpM->execute();
                        $stmtUpM->close();
                    }
                    $audit_action = $is_voice_note ? 'ENVIAR_NOTA_VOZ' : 'ENVIAR_MULTIMEDIA';
                    $audit_desc = $is_voice_note
                        ? "Nota de voz enviada en conversación #$conversacion_id ($estado_envio_media)"
                        : "Archivo multimedia ($tipo_bd) enviado en conversación #$conversacion_id ($estado_envio_media)";
                    registrar_auditoria(
                        'bandeja',
                        $audit_action,
                        $audit_desc,
                        $conv_antes,
                        [
                            'conversacion_id' => $conversacion_id,
                            'message_id' => $new_media_msg_id,
                            'tipo' => $tipo_bd,
                            'mime_type' => $mime,
                            'archivo' => $filename,
                            'is_voice_note' => $is_voice_note ? 1 : 0,
                            'duracion_seg' => $voice_duration_sec,
                            'estado_envio' => $estado_envio_media
                        ],
                        $con,
                        $agente_id,
                        intval($chat_data['id_sede'] ?? 0) ?: null
                    );
                    echo json_encode([
                        'status' => 'success',
                        'message_id' => $new_media_msg_id,
                        'estado_envio' => $estado_envio_media,
                        'warning' => ($estado_envio_media === 'FALLIDO' ? $error_detalle_media : null),
                        'new_chat_id' => ($is_new_chat ? $conversacion_id : null)
                    ]);
                } else {
                    starfi_log_exception('bandeja', 'Error ejecutando upload_media INSERT', ['conversacion_id' => $conversacion_id, 'sql_error' => $stmt_msg->error]);
                    $stmt_msg->close();
                    echo json_encode(['status' => 'error', 'message' => 'Fallo al guardar en BD.']);
                }
            } else {
                starfi_log_exception('bandeja', 'Error preparando upload_media INSERT', ['sql_error' => $con->error]);
                echo json_encode(['status' => 'error', 'message' => 'Fallo al guardar en BD.']);
            }
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Fallo al mover el archivo al servidor.']);
        }
        break;

    case 'retry_message':
        $msg_id = intval($_POST['msg_id'] ?? 0);
        if ($msg_id <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'ID inválido']);
            exit;
        }
        
        $stmtMsg = $con->prepare("SELECT m.*, c.id_cliente, cl.numero_whatsapp, l.meta_token, l.meta_app_id as phone_number_id 
                                  FROM mensajes_y_eventos m
                                  JOIN conversaciones c ON m.id_conversacion = c.id
                                  JOIN clientes_contactos cl ON c.id_cliente = cl.id
                                  JOIN lineas_whatsapp l ON c.id_linea = l.id
                                  WHERE m.id = ?");
        $stmtMsg->bind_param("i", $msg_id);
        $stmtMsg->execute();
        $res = $stmtMsg->get_result();
                            
        if (!$res || $res->num_rows == 0) {
            $stmtMsg->close();
            echo json_encode(['status' => 'error', 'message' => 'Mensaje no encontrado']);
            exit;
        }
        
        $msg = $res->fetch_assoc();
        $stmtMsg->close();

        if (!authorize_conversacion_access($con, intval($msg['id_conversacion']), $agente_info_global, false)) {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => 'No tienes autorización para reintentar mensajes de otra sede o conversación.']);
            exit;
        }
        
        if ($msg['origen'] !== 'AGENTE' && $msg['origen'] !== 'API_TRANSACCIONAL') {
             echo json_encode(['status' => 'error', 'message' => 'Solo se pueden reintentar mensajes salientes']);
             exit;
        }
        
        $numero_destino = preg_replace('/[^0-9]/', '', $msg['numero_whatsapp']);
        $meta_token = starfi_resolve_meta_oauth_token($msg['meta_token'] ?? '');
        $phone_number_id = $msg['phone_number_id'];
        
        if (empty($meta_token) || $meta_token === 'temp_token') {
            echo json_encode(['status' => 'error', 'message' => 'Línea de WhatsApp no configurada']);
            exit;
        }
        
        $id_mensaje_meta = null;
        
        if ($msg['tipo'] === 'TEXTO') {
            $url = "https://graph.facebook.com/" . (defined('META_API_VERSION') ? META_API_VERSION : 'v23.0') . "/{$phone_number_id}/messages";
            $post_data = [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => $numero_destino,
                'type' => 'text',
                'text' => [
                    'preview_url' => false,
                    'body' => $msg['contenido']
                ]
            ];
            
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_POST, 1);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($post_data));
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Authorization: Bearer ' . $meta_token,
                'Content-Type: application/json'
            ]);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
            curl_setopt($ch, CURLOPT_TIMEOUT, 8);
            $response = curl_exec($ch);
            curl_close($ch);
            
            $res_meta = json_decode((string)$response, true);
            if (isset($res_meta['messages'][0]['id'])) {
                $id_mensaje_meta = $res_meta['messages'][0]['id'];
            }
        } else if (($msg['tipo'] === 'IMAGEN' || $msg['tipo'] === 'DOCUMENTO' || $msg['tipo'] === 'AUDIO') && !empty($msg['url_archivo'])) {
            $rel_upload = preg_replace('#^.*?(/assets/uploads/)#', '$1', str_replace('\\', '/', (string)$msg['url_archivo']));
            $dest_path = __DIR__ . '/../..' . (strpos($rel_upload, '/') === 0 ? $rel_upload : ('/' . $rel_upload));
            
            if (file_exists($dest_path)) {
                $mime = $msg['mime_type'] ?: 'application/octet-stream';
                $filename = basename($dest_path);
                
                $media_url = "https://graph.facebook.com/" . (defined('META_API_VERSION') ? META_API_VERSION : 'v23.0') . "/{$phone_number_id}/media";
                $cfile = new CURLFile($dest_path, $mime, $filename);
                $post_media = ['messaging_product' => 'whatsapp', 'type' => $mime, 'file' => $cfile];
                
                $ch = curl_init($media_url);
                curl_setopt($ch, CURLOPT_POST, 1);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $post_media);
                curl_setopt($ch, CURLOPT_HTTPHEADER, ['Authorization: Bearer ' . $meta_token]);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
                curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
                curl_setopt($ch, CURLOPT_TIMEOUT, 10);
                $media_response = curl_exec($ch);
                curl_close($ch);
                
                $media_data = json_decode((string)$media_response, true);
                if (isset($media_data['id'])) {
                    $media_id = $media_data['id'];
                    $msg_url = "https://graph.facebook.com/" . (defined('META_API_VERSION') ? META_API_VERSION : 'v23.0') . "/{$phone_number_id}/messages";
                    
                    $meta_type = 'document';
                    if ($msg['tipo'] === 'AUDIO' || strpos($mime, 'audio') === 0) {
                        $meta_type = 'audio';
                    } elseif (strpos($mime, 'image') !== false) {
                        $meta_type = 'image';
                        if ($mime === 'image/webp') $meta_type = 'sticker';
                    }
                    
                    $media_obj_retry = ['id' => $media_id];
                    if ($meta_type === 'audio' && $mime === 'audio/ogg') {
                        $media_obj_retry['voice'] = true;
                    }
                    $post_msg = [
                        'messaging_product' => 'whatsapp',
                        'recipient_type' => 'individual',
                        'to' => $numero_destino,
                        'type' => $meta_type,
                        $meta_type => $media_obj_retry
                    ];
                    
                    $ch2 = curl_init($msg_url);
                    curl_setopt($ch2, CURLOPT_POST, 1);
                    curl_setopt($ch2, CURLOPT_POSTFIELDS, json_encode($post_msg));
                    curl_setopt($ch2, CURLOPT_HTTPHEADER, ['Authorization: Bearer ' . $meta_token, 'Content-Type: application/json']);
                    curl_setopt($ch2, CURLOPT_RETURNTRANSFER, true);
                    curl_setopt($ch2, CURLOPT_SSL_VERIFYPEER, true);
                    curl_setopt($ch2, CURLOPT_CONNECTTIMEOUT, 4);
                    curl_setopt($ch2, CURLOPT_TIMEOUT, 10);
                    $response2 = curl_exec($ch2);
                    curl_close($ch2);
                    
                    $res_meta2 = json_decode((string)$response2, true);
                    if (isset($res_meta2['messages'][0]['id'])) {
                        $id_mensaje_meta = $res_meta2['messages'][0]['id'];
                    }
                }
            }
        }
        
        if ($id_mensaje_meta) {
            $stmt = $con->prepare("UPDATE mensajes_y_eventos SET estado_envio = 'ENVIADO', error_detalle = NULL, id_mensaje_meta = ? WHERE id = ?");
            if ($stmt) {
                $stmt->bind_param("si", $id_mensaje_meta, $msg_id);
                $stmt->execute();
                $stmt->close();
            }
            registrar_auditoria(
                'bandeja',
                'REINTENTAR_MENSAJE',
                "Reintento exitoso de mensaje #$msg_id",
                ['id' => $msg_id, 'estado_envio' => $msg['estado_envio'] ?? null],
                ['id' => $msg_id, 'estado_envio' => 'ENVIADO', 'id_mensaje_meta' => $id_mensaje_meta],
                $con,
                $agente_id
            );
            echo json_encode(['status' => 'success']);
        } else {
            $err_reason = parse_meta_error_detail($res_meta ?? ($res_meta2 ?? []), 0);
            $stmtFail = $con->prepare("UPDATE mensajes_y_eventos SET estado_envio = 'FALLIDO', error_detalle = ? WHERE id = ?");
            if ($stmtFail) {
                $stmtFail->bind_param("si", $err_reason, $msg_id);
                $stmtFail->execute();
                $stmtFail->close();
            }
            registrar_auditoria(
                'bandeja',
                'REINTENTAR_MENSAJE',
                "Reintento fallido de mensaje #$msg_id",
                ['id' => $msg_id, 'estado_envio' => $msg['estado_envio'] ?? null],
                ['id' => $msg_id, 'estado_envio' => 'FALLIDO'],
                $con,
                $agente_id
            );
            echo json_encode(['status' => 'error', 'message' => $err_reason]);
        }
        break;

    case 'close_chat':
        $conversacion_id = intval($_POST['conversacion_id'] ?? 0);
        $motivo = trim((string)($_POST['motivo_cierre'] ?? 'NO_ESPECIFICADO'));
        $calidad = intval($_POST['calificacion_calidad'] ?? 0);
        $observacion = trim($_POST['observacion'] ?? '');
        $cliente_id = intval($_POST['cliente_id'] ?? 0);
        
        if ($conversacion_id > 0) {
            if (!authorize_conversacion_access($con, $conversacion_id, $agente_info_global, false)) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'No tienes autorización para cerrar conversaciones de otra sede o agente.']);
                exit;
            }
            $datos_anteriores = bandeja_fetch_one($con, "SELECT c.id, c.id_agente, c.estado, c.resultado_comercial, l.id_sede FROM conversaciones c LEFT JOIN lineas_whatsapp l ON c.id_linea = l.id WHERE c.id = ? LIMIT 1", "i", [$conversacion_id]);
            $sede_close = intval($datos_anteriores['id_sede'] ?? 0);

            $update_conv = "UPDATE conversaciones SET estado = 'CERRADO', fecha_resolucion = NOW(), resultado_comercial = ?";
            if ($motivo === 'VENTA_CERRADA') {
                $update_conv .= ", fecha_cierre_venta = NOW()";
            }
            $update_conv .= " WHERE id = ?";
            
            $stmt = $con->prepare($update_conv);
            if ($stmt) {
                $stmt->bind_param("si", $motivo, $conversacion_id);
                $stmt->execute();
                $stmt->close();
            }

            if ($motivo === 'VENTA_CERRADA') {
                $stmtPipe = @$con->prepare("UPDATE pipeline_oportunidades SET etapa = 'GANADO', probabilidad = 100, fecha_cierre = NOW() WHERE (id_conversacion = ? OR (id_cliente = ? AND ? > 0)) AND etapa NOT IN ('GANADO','PERDIDO')");
                if ($stmtPipe) {
                    $stmtPipe->bind_param("iii", $conversacion_id, $cliente_id, $cliente_id);
                    $stmtPipe->execute();
                    $stmtPipe->close();
                }
            } elseif ($motivo === 'NO_INTERESADO') {
                $stmtPipe = @$con->prepare("UPDATE pipeline_oportunidades SET etapa = 'PERDIDO', probabilidad = 0, motivo_perdida = 'Cerrado como No Interesado en Bandeja', fecha_cierre = NOW() WHERE (id_conversacion = ? OR (id_cliente = ? AND ? > 0)) AND etapa NOT IN ('GANADO','PERDIDO')");
                if ($stmtPipe) {
                    $stmtPipe->bind_param("iii", $conversacion_id, $cliente_id, $cliente_id);
                    $stmtPipe->execute();
                    $stmtPipe->close();
                }
            }
            
            if ($calidad > 0) {
                $stmt_cli = $con->prepare("UPDATE clientes_contactos cl JOIN conversaciones c ON c.id_cliente = cl.id SET cl.calificacion_calidad = ? WHERE c.id = ?");
                if ($stmt_cli) {
                    $stmt_cli->bind_param("ii", $calidad, $conversacion_id);
                    $stmt_cli->execute();
                    $stmt_cli->close();
                }
            }

            $evento_texto = "Conversación cerrada por el operador. Motivo: $motivo | Lead Scoring: $calidad estrellas";
            $stmtEvClose = $con->prepare("INSERT INTO mensajes_y_eventos (id_conversacion, origen, contenido, es_pagado, costo_meta_estimado) VALUES (?, 'EVENTO_SISTEMA', ?, 0, 0.0000)");
            if ($stmtEvClose) {
                $stmtEvClose->bind_param("is", $conversacion_id, $evento_texto);
                $stmtEvClose->execute();
                sync_ultimo_msg_conversacion($con, $conversacion_id, $stmtEvClose->insert_id);
                $stmtEvClose->close();
            }
            
            if (!empty($observacion)) {
                $agente_id_actual = $agente_id;
                $stmt_obs = $con->prepare("INSERT INTO mensajes_y_eventos (id_conversacion, origen, id_agente, tipo, contenido, es_pagado, costo_meta_estimado) VALUES (?, 'NOTA_INTERNA', ?, 'TEXTO', ?, 0, 0.0000)");
                if ($stmt_obs) {
                    $stmt_obs->bind_param("iis", $conversacion_id, $agente_id_actual, $observacion);
                    $stmt_obs->execute();
                    sync_ultimo_msg_conversacion($con, $conversacion_id, $stmt_obs->insert_id);
                    $stmt_obs->close();
                }
            }
            
            $enviar_csat = intval($_POST['enviar_csat'] ?? 1);
            $csat_estado_auditoria = 'NO_SOLICITADO';
            if ($enviar_csat === 1) {
                $rowChat = bandeja_fetch_one(
                    $con,
                    "SELECT cl.numero_whatsapp, l.id AS id_linea, l.id_sede, l.meta_token, l.meta_app_id AS phone_number_id
                     FROM conversaciones c
                     JOIN clientes_contactos cl ON c.id_cliente = cl.id
                     JOIN lineas_whatsapp l ON c.id_linea = l.id
                     WHERE c.id = ? LIMIT 1",
                    "i",
                    [$conversacion_id]
                );
                if ($rowChat) {
                    $id_sede_csat = intval($rowChat['id_sede'] ?? $sede_close);
                    $numero_destino = preg_replace('/[^0-9]/', '', (string)($rowChat['numero_whatsapp'] ?? ''));
                    $meta_token = starfi_resolve_meta_oauth_token($rowChat['meta_token'] ?? '');
                    $phone_number_id = trim((string)($rowChat['phone_number_id'] ?? ''));

                    $guardCsat = ($id_sede_csat > 0)
                        ? WabaBillingGuardService::checkSedeCanDispatchPaidWaba($con, $id_sede_csat)
                        : ['allowed' => true];

                    if (!$guardCsat['allowed']) {
                        $csat_estado_auditoria = 'OMITIDO_SUSPENDIDA_POR_MORA';
                        $csat_ev = 'Encuesta CSAT (starfi_csat_survey) omitida preventivamente: sede bloqueada por mora WABA (SUSPENDIDA_POR_MORA).';
                        starfi_log_modulo('bandeja', "CSAT omitido en conversación #{$conversacion_id} (sede #{$id_sede_csat}): SUSPENDIDA_POR_MORA", 'WARN');
                    } elseif ($meta_token === '' || $meta_token === 'temp_token' || $phone_number_id === '' || $numero_destino === '') {
                        $csat_estado_auditoria = 'OMITIDO_SIN_TOKEN';
                        $csat_ev = 'Encuesta CSAT (starfi_csat_survey) omitida: línea sin credenciales activas de Meta API.';
                    } else {
                        $msg_url = "https://graph.facebook.com/" . (defined('META_API_VERSION') ? META_API_VERSION : 'v23.0') . "/{$phone_number_id}/messages";
                        $post_csat = [
                            'messaging_product' => 'whatsapp',
                            'to' => $numero_destino,
                            'type' => 'template',
                            'template' => [
                                'name' => 'starfi_csat_survey',
                                'language' => [
                                    'code' => 'es'
                                ]
                            ]
                        ];

                        $ch_csat = curl_init($msg_url);
                        curl_setopt($ch_csat, CURLOPT_POST, 1);
                        curl_setopt($ch_csat, CURLOPT_POSTFIELDS, json_encode($post_csat));
                        curl_setopt($ch_csat, CURLOPT_HTTPHEADER, ['Authorization: Bearer ' . $meta_token, 'Content-Type: application/json']);
                        curl_setopt($ch_csat, CURLOPT_RETURNTRANSFER, true);
                        curl_setopt($ch_csat, CURLOPT_SSL_VERIFYPEER, true);
                        curl_setopt($ch_csat, CURLOPT_CONNECTTIMEOUT, 4);
                        curl_setopt($ch_csat, CURLOPT_TIMEOUT, 8);
                        $resp_csat_raw = curl_exec($ch_csat);
                        $http_csat = intval(curl_getinfo($ch_csat, CURLINFO_HTTP_CODE));
                        curl_close($ch_csat);

                        $resp_csat_data = json_decode((string)$resp_csat_raw, true);
                        if ($http_csat >= 200 && $http_csat < 300 && !empty($resp_csat_data['messages'][0]['id'])) {
                            $csat_estado_auditoria = 'ENVIADO';
                            $csat_ev = 'Encuesta CSAT (starfi_csat_survey) enviada al cliente automáticamente.';
                        } else {
                            $err_csat_code = intval($resp_csat_data['error']['code'] ?? $http_csat);
                            $err_csat_detail = parse_meta_error_detail(is_array($resp_csat_data) ? $resp_csat_data : [], $http_csat);
                            if ($id_sede_csat > 0 && WabaBillingGuardService::isMetaPaymentError($err_csat_code, $err_csat_detail, is_array($resp_csat_data) ? $resp_csat_data : null)) {
                                WabaBillingGuardService::handleMetaPaymentFailure(
                                    $con,
                                    $id_sede_csat,
                                    0,
                                    'bandeja_close_chat_csat',
                                    $err_csat_detail,
                                    $agente_id
                                );
                                $csat_estado_auditoria = 'FALLO_PAGO_META_131042';
                                $csat_ev = 'Encuesta CSAT (starfi_csat_survey) rechazada por fallo de pago en Meta API (Error 131042). Costo fijado en $0.0000 USD.';
                            } else {
                                $csat_estado_auditoria = 'FALLIDO_META';
                                $csat_ev = 'Encuesta CSAT (starfi_csat_survey) no pudo enviarse vía Meta API.';
                                starfi_log_modulo('bandeja', "Fallo enviando CSAT en conversación #{$conversacion_id}: {$err_csat_detail}", 'WARN');
                            }
                        }
                    }

                    $stmtEvCsat = $con->prepare("INSERT INTO mensajes_y_eventos (id_conversacion, origen, contenido, es_pagado, costo_meta_estimado) VALUES (?, 'EVENTO_SISTEMA', ?, 0, 0.0000)");
                    if ($stmtEvCsat) {
                        $stmtEvCsat->bind_param("is", $conversacion_id, $csat_ev);
                        $stmtEvCsat->execute();
                        sync_ultimo_msg_conversacion($con, $conversacion_id, $stmtEvCsat->insert_id);
                        $stmtEvCsat->close();
                    }
                }
            }

            registrar_auditoria(
                'bandeja',
                'CERRAR_CONVERSACION',
                "Conversación #$conversacion_id cerrada ($motivo)",
                $datos_anteriores,
                [
                    'id' => $conversacion_id,
                    'estado' => 'CERRADO',
                    'motivo_cierre' => $motivo,
                    'calificacion_calidad' => $calidad,
                    'enviar_csat' => $enviar_csat,
                    'csat_resultado' => $csat_estado_auditoria,
                    'es_pagado' => 0,
                    'costo_meta_estimado' => 0.0000
                ],
                $con,
                $agente_id,
                $sede_close ?: null
            );
            
            echo json_encode(['status' => 'success']);
        }
        break;

    case 'mark_as_read':
        $conversacion_id = intval($_POST['conversacion_id'] ?? 0);
        if ($conversacion_id > 0) {
            if (!authorize_conversacion_access($con, $conversacion_id, $agente_info_global, false)) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'No tienes autorización sobre esta conversación o sede.']);
                exit;
            }
            $datos_anteriores = bandeja_fetch_one($con, "SELECT c.id, c.mensajes_no_leidos, l.id_sede FROM conversaciones c LEFT JOIN lineas_whatsapp l ON c.id_linea = l.id WHERE c.id = ? LIMIT 1", "i", [$conversacion_id]);
            $stmtRead = $con->prepare("UPDATE conversaciones SET mensajes_no_leidos = 0 WHERE id = ?");
            if ($stmtRead) {
                $stmtRead->bind_param("i", $conversacion_id);
                $stmtRead->execute();
                $stmtRead->close();
            }
            registrar_auditoria(
                'bandeja',
                'MARCAR_COMO_LEIDO',
                "Conversación #$conversacion_id marcada como leída",
                $datos_anteriores,
                ['id' => $conversacion_id, 'mensajes_no_leidos' => 0],
                $con,
                $agente_id,
                intval($datos_anteriores['id_sede'] ?? 0) ?: null
            );
            echo json_encode(['status' => 'success']);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'ID inválido']);
        }
        break;

    case 'reassign_chat':
        $conversacion_id = intval($_POST['conversacion_id'] ?? 0);
        $nuevo_agente_id = intval($_POST['nuevo_agente_id'] ?? 0);
        if($conversacion_id > 0 && $nuevo_agente_id > 0) {
            if (!authorize_conversacion_access($con, $conversacion_id, $agente_info_global, true)) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'No tienes autorización para reasignar conversaciones de otra sede.']);
                exit;
            }

            $datos_anteriores = bandeja_fetch_one($con, "SELECT c.id, c.id_agente, c.estado, l.id_sede FROM conversaciones c LEFT JOIN lineas_whatsapp l ON c.id_linea = l.id WHERE c.id = ? LIMIT 1", "i", [$conversacion_id]);

            $rol_reass = strtoupper(trim($agente_info_global['rol'] ?? ''));
            $is_master_reass = (intval($agente_info_global['id'] ?? 0) === 1 || $rol_reass === 'MASTER' || $rol_reass === 'MASTER CI');

            $rowAgente = bandeja_fetch_one($con, "SELECT u.id_sede, COALESCE(up.nombre, u.usuario) AS nombre_completo, up.telefono FROM usuario u LEFT JOIN usuario_perfil up ON u.id = up.id_usuario WHERE u.id = ? LIMIT 1", "i", [$nuevo_agente_id]);
            if (!$rowAgente) {
                echo json_encode(['status' => 'error', 'message' => 'El agente seleccionado no existe.']);
                exit;
            }

            if (!$is_master_reass) {
                $user_sede_reass = intval($agente_info_global['id_sede'] ?? 0);
                if (intval($rowAgente['id_sede'] ?? 0) !== $user_sede_reass) {
                    http_response_code(403);
                    echo json_encode(['status' => 'error', 'message' => 'No puedes reasignar la conversación a un agente de otra sede.']);
                    exit;
                }
            }

            $stmtUpdConv = $con->prepare("UPDATE conversaciones SET id_agente = ?, estado = 'ESPERA_ASIGNACION' WHERE id = ?");
            if ($stmtUpdConv) {
                $stmtUpdConv->bind_param("ii", $nuevo_agente_id, $conversacion_id);
                $stmtUpdConv->execute();
                $stmtUpdConv->close();
            }

            $nombre_agente = $rowAgente['nombre_completo'] ?? 'Agente';
            $telefono_agente = trim($rowAgente['telefono'] ?? '');

            $contenido_ev = 'Conversación reasignada a ' . $nombre_agente;
            $stmtEv = $con->prepare("INSERT INTO mensajes_y_eventos (id_conversacion, origen, contenido, es_pagado, costo_meta_estimado) VALUES (?, 'EVENTO_SISTEMA', ?, 0, 0.0000)");
            if ($stmtEv) {
                $stmtEv->bind_param("is", $conversacion_id, $contenido_ev);
                $stmtEv->execute();
                $ev_id = $stmtEv->insert_id;
                $stmtEv->close();
                sync_ultimo_msg_conversacion($con, $conversacion_id, $ev_id);
            }

            $rowLinea = bandeja_fetch_one($con, "SELECT l.id AS id_linea, l.meta_token, l.meta_app_id, l.id_sede FROM conversaciones c JOIN lineas_whatsapp l ON c.id_linea = l.id WHERE c.id = ? LIMIT 1", "i", [$conversacion_id]);
            $id_sede_notif = intval($rowLinea['id_sede'] ?? ($datos_anteriores['id_sede'] ?? 0));
            $notif_waba_resultado = 'SIN_DESTINATARIO_WABA';
            if ($rowLinea) {
                $meta_token = starfi_resolve_meta_oauth_token($rowLinea['meta_token'] ?? '');
                $phone_number_id = trim((string)($rowLinea['meta_app_id'] ?? ''));
                
                $rowAsig = bandeja_fetch_one($con, "SELECT COALESCE(up.nombre, u.usuario) AS nombre_asignador FROM usuario u LEFT JOIN usuario_perfil up ON u.id = up.id_usuario WHERE u.id = ? LIMIT 1", "i", [$agente_id]);
                $nombre_asignador = $rowAsig ? $rowAsig['nombre_asignador'] : 'Administrador';
                
                $rowCli = bandeja_fetch_one($con, "SELECT cl.nombre, cl.numero_whatsapp FROM conversaciones c JOIN clientes_contactos cl ON c.id_cliente = cl.id WHERE c.id = ? LIMIT 1", "i", [$conversacion_id]);
                $infoCliente = $rowCli ? ($rowCli['nombre'] ? $rowCli['nombre'] . ' (' . $rowCli['numero_whatsapp'] . ')' : $rowCli['numero_whatsapp']) : 'Cliente';
                
                $texto_notif = "Hola $nombre_agente, tienes una conversación asignada por $nombre_asignador de $infoCliente. ¡Ingresa para atenderla!";

                $telefonos_destinatarios = [];
                if (!empty($telefono_agente) && $telefono_agente !== '-') {
                    $tel_clean = preg_replace('/[^0-9]/', '', $telefono_agente);
                    if (!empty($tel_clean)) {
                        $telefonos_destinatarios[] = $tel_clean;
                    }
                }

                if (!empty($telefonos_destinatarios)) {
                    $guardNotif = ($id_sede_notif > 0)
                        ? WabaBillingGuardService::checkSedeCanDispatchPaidWaba($con, $id_sede_notif)
                        : ['allowed' => true];

                    if (!$guardNotif['allowed']) {
                        $notif_waba_resultado = 'OMITIDA_SUSPENDIDA_POR_MORA';
                        starfi_log_modulo('bandeja', "Notificación WABA de reasignación omitida en conversación #{$conversacion_id} (sede #{$id_sede_notif}): SUSPENDIDA_POR_MORA", 'WARN');
                    } elseif ($meta_token === '' || $meta_token === 'temp_token' || $phone_number_id === '') {
                        $notif_waba_resultado = 'OMITIDA_SIN_TOKEN';
                    } else {
                        $msg_url = "https://graph.facebook.com/" . (defined('META_API_VERSION') ? META_API_VERSION : 'v23.0') . "/{$phone_number_id}/messages";
                        foreach ($telefonos_destinatarios as $tel_dest) {
                            $post_payload = [
                                'messaging_product' => 'whatsapp',
                                'to' => $tel_dest,
                                'type' => 'template',
                                'template' => [
                                    'name' => 'starfi_notificacion_interna',
                                    'language' => ['code' => 'es'],
                                    'components' => [
                                        [
                                            'type' => 'body',
                                            'parameters' => [
                                                ['type' => 'text', 'text' => $texto_notif]
                                            ]
                                        ]
                                    ]
                                ]
                            ];

                            $ch_notif = curl_init($msg_url);
                            curl_setopt($ch_notif, CURLOPT_POST, 1);
                            curl_setopt($ch_notif, CURLOPT_POSTFIELDS, json_encode($post_payload));
                            curl_setopt($ch_notif, CURLOPT_HTTPHEADER, ['Authorization: Bearer ' . $meta_token, 'Content-Type: application/json']);
                            curl_setopt($ch_notif, CURLOPT_RETURNTRANSFER, true);
                            curl_setopt($ch_notif, CURLOPT_SSL_VERIFYPEER, true);
                            curl_setopt($ch_notif, CURLOPT_CONNECTTIMEOUT, 4);
                            curl_setopt($ch_notif, CURLOPT_TIMEOUT, 8);
                            $resp_notif_raw = curl_exec($ch_notif);
                            $http_notif = intval(curl_getinfo($ch_notif, CURLINFO_HTTP_CODE));
                            curl_close($ch_notif);

                            $resp_notif_data = json_decode((string)$resp_notif_raw, true);
                            if ($http_notif >= 200 && $http_notif < 300 && !empty($resp_notif_data['messages'][0]['id'])) {
                                $notif_waba_resultado = 'ENVIADA';
                            } else {
                                $err_notif_code = intval($resp_notif_data['error']['code'] ?? $http_notif);
                                $err_notif_detail = parse_meta_error_detail(is_array($resp_notif_data) ? $resp_notif_data : [], $http_notif);
                                if ($id_sede_notif > 0 && WabaBillingGuardService::isMetaPaymentError($err_notif_code, $err_notif_detail, is_array($resp_notif_data) ? $resp_notif_data : null)) {
                                    WabaBillingGuardService::handleMetaPaymentFailure(
                                        $con,
                                        $id_sede_notif,
                                        0,
                                        'bandeja_reassign_chat_notif',
                                        $err_notif_detail,
                                        $agente_id
                                    );
                                    $notif_waba_resultado = 'FALLO_PAGO_META_131042';
                                    break;
                                }
                                $notif_waba_resultado = 'FALLIDA_META';
                                starfi_log_modulo('bandeja', "Fallo enviando starfi_notificacion_interna en reasignación #{$conversacion_id}: {$err_notif_detail}", 'WARN');
                            }
                        }
                    }
                }
            }

            registrar_auditoria(
                'bandeja',
                'REASIGNAR_CONVERSACION',
                "Conversación #$conversacion_id reasignada al agente #$nuevo_agente_id ($nombre_agente)",
                $datos_anteriores,
                [
                    'id' => $conversacion_id,
                    'id_agente' => $nuevo_agente_id,
                    'nombre_agente' => $nombre_agente,
                    'estado' => 'ESPERA_ASIGNACION',
                    'notificacion_waba' => $notif_waba_resultado,
                    'es_pagado' => 0,
                    'costo_meta_estimado' => 0.0000
                ],
                $con,
                $agente_id,
                $id_sede_notif ?: null
            );

            echo json_encode(['status' => 'success']);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Datos inválidos']);
        }
        break;

    case 'load_profile':
        $cliente_id = intval($_POST['cliente_id'] ?? 0);
        if($cliente_id > 0) {
            if (!authorize_cliente_access($con, $cliente_id, $agente_info_global)) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'No tienes autorización sobre este cliente o sede.']);
                exit;
            }
            $stmtProf = $con->prepare("SELECT * FROM clientes_contactos WHERE id = ? LIMIT 1");
            $row = null;
            if ($stmtProf) {
                $stmtProf->bind_param("i", $cliente_id);
                $stmtProf->execute();
                $resProf = $stmtProf->get_result();
                $row = $resProf ? $resProf->fetch_assoc() : null;
                $stmtProf->close();
            }
            if($row) {
                echo json_encode(['status' => 'success', 'data' => $row]);
            } else {
                echo json_encode(['status' => 'error', 'message' => 'Cliente no encontrado']);
            }
        }
        break;

    case 'get_all_tags':
        $rol_tags = strtoupper(trim($agente_info_global['rol'] ?? ''));
        $is_master_tags = (intval($agente_info_global['id'] ?? 0) === 1 || $rol_tags === 'MASTER' || $rol_tags === 'MASTER CI');
        $user_sede_tags = intval($agente_info_global['id_sede'] ?? 0);
        if ($is_master_tags) {
            $stmtTags = $con->prepare("SELECT etiquetas FROM clientes_contactos WHERE etiquetas IS NOT NULL AND etiquetas != ''");
            $res = false;
            if ($stmtTags && $stmtTags->execute()) {
                $res = $stmtTags->get_result();
            }
        } else {
            $stmtTags = $con->prepare("
                SELECT DISTINCT cl.etiquetas
                FROM clientes_contactos cl
                JOIN conversaciones c ON c.id_cliente = cl.id
                JOIN lineas_whatsapp l ON c.id_linea = l.id
                WHERE l.id_sede = ? AND cl.etiquetas IS NOT NULL AND cl.etiquetas != ''
            ");
            $res = false;
            if ($stmtTags) {
                $stmtTags->bind_param("i", $user_sede_tags);
                $stmtTags->execute();
                $res = $stmtTags->get_result();
            }
        }
        $all_tags = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $tags = !empty($row['etiquetas']) ? json_decode($row['etiquetas'], true) : [];
                if (is_array($tags)) {
                    foreach ($tags as $t) {
                        $t_trim = trim($t);
                        if (!empty($t_trim) && !in_array($t_trim, $all_tags)) {
                            $all_tags[] = $t_trim;
                        }
                    }
                }
            }
        }
        if (isset($stmtTags) && $stmtTags) {
            $stmtTags->close();
        }
        sort($all_tags);
        echo json_encode(['status' => 'success', 'data' => $all_tags]);
        break;

    case 'save_profile':
        $cliente_id = intval($_POST['cliente_id'] ?? 0);
        $nombre = trim((string)($_POST['nombre'] ?? ''));
        $email = trim((string)($_POST['email'] ?? ''));
        if ($cliente_id > 0) {
            if (!authorize_cliente_access($con, $cliente_id, $agente_info_global)) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'No tienes autorización sobre este cliente o sede.']);
                exit;
            }
            $datos_anteriores = bandeja_fetch_one($con, "SELECT id, nombre, email, id_sede FROM clientes_contactos WHERE id = ? LIMIT 1", "i", [$cliente_id]);
            $stmt = $con->prepare("UPDATE clientes_contactos SET nombre = ?, email = ? WHERE id = ?");
            if ($stmt) {
                $stmt->bind_param("ssi", $nombre, $email, $cliente_id);
                if ($stmt->execute()) {
                    $stmt->close();
                    registrar_auditoria(
                        'bandeja',
                        'ACTUALIZAR_PERFIL_CLIENTE',
                        "Perfil del cliente #$cliente_id actualizado",
                        $datos_anteriores,
                        ['id' => $cliente_id, 'nombre' => $nombre, 'email' => $email],
                        $con,
                        $agente_id,
                        intval($datos_anteriores['id_sede'] ?? 0) ?: null
                    );
                    echo json_encode(['status' => 'success', 'message' => 'Perfil actualizado']);
                } else {
                    starfi_log_exception('bandeja', 'Error ejecutando save_profile', ['cliente_id' => $cliente_id, 'sql_error' => $stmt->error]);
                    $stmt->close();
                    echo json_encode(['status' => 'error', 'message' => 'Error al guardar el perfil del cliente.']);
                }
            } else {
                starfi_log_exception('bandeja', 'Error preparando save_profile', ['cliente_id' => $cliente_id, 'sql_error' => $con->error]);
                echo json_encode(['status' => 'error', 'message' => 'Error interno al procesar la solicitud.']);
            }
        } else {
            echo json_encode(['status' => 'error', 'message' => 'ID de cliente inválido.']);
        }
        break;

    case 'add_tag':
        $cliente_id = intval($_POST['cliente_id'] ?? 0);
        $new_tag = trim($_POST['tag'] ?? '');
        if ($cliente_id > 0 && !empty($new_tag)) {
            if (!authorize_cliente_access($con, $cliente_id, $agente_info_global)) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'No tienes autorización sobre este cliente o sede.']);
                exit;
            }
            $row = bandeja_fetch_one($con, "SELECT etiquetas, id_sede FROM clientes_contactos WHERE id = ? LIMIT 1", "i", [$cliente_id]);
            if ($row) {
                $tags = !empty($row['etiquetas']) ? json_decode($row['etiquetas'], true) : [];
                if (!is_array($tags)) $tags = [];
                $tags_antes = array_values($tags);
                
                if (!in_array($new_tag, $tags)) {
                    $tags[] = $new_tag;
                    $tags_nuevas = array_values($tags);
                    $tags_json = json_encode($tags_nuevas, JSON_UNESCAPED_UNICODE);
                    $stmt = $con->prepare("UPDATE clientes_contactos SET etiquetas = ? WHERE id = ?");
                    if ($stmt) {
                        $stmt->bind_param("si", $tags_json, $cliente_id);
                        if ($stmt->execute()) {
                            $stmt->close();
                            registrar_auditoria(
                                'bandeja',
                                'AGREGAR_ETIQUETA_CLIENTE',
                                "Etiqueta '$new_tag' añadida al cliente #$cliente_id",
                                ['id_cliente' => $cliente_id, 'etiquetas' => $tags_antes],
                                ['id_cliente' => $cliente_id, 'etiquetas' => $tags_nuevas],
                                $con,
                                $agente_id,
                                intval($row['id_sede'] ?? 0) ?: null
                            );
                            echo json_encode(['status' => 'success']);
                            exit;
                        }
                        starfi_log_exception('bandeja', 'Error ejecutando add_tag', ['cliente_id' => $cliente_id, 'sql_error' => $stmt->error]);
                        $stmt->close();
                    }
                } else {
                    echo json_encode(['status' => 'error', 'message' => 'La etiqueta ya existe.']);
                    exit;
                }
            }
        }
        echo json_encode(['status' => 'error', 'message' => 'Error al añadir la etiqueta.']);
        break;

    case 'remove_tag':
        $cliente_id = intval($_POST['cliente_id'] ?? 0);
        $tag_to_remove = trim($_POST['tag'] ?? '');
        if ($cliente_id > 0 && !empty($tag_to_remove)) {
            if (!authorize_cliente_access($con, $cliente_id, $agente_info_global)) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'No tienes autorización sobre este cliente o sede.']);
                exit;
            }
            $row = bandeja_fetch_one($con, "SELECT etiquetas, id_sede FROM clientes_contactos WHERE id = ? LIMIT 1", "i", [$cliente_id]);
            if ($row) {
                $tags = !empty($row['etiquetas']) ? json_decode($row['etiquetas'], true) : [];
                if (!is_array($tags)) $tags = [];
                $tags_antes = array_values($tags);
                
                $new_tags = array_values(array_filter($tags, function($t) use ($tag_to_remove) {
                    return $t !== $tag_to_remove;
                }));
                $tags_json = json_encode($new_tags, JSON_UNESCAPED_UNICODE);
                $stmt = $con->prepare("UPDATE clientes_contactos SET etiquetas = ? WHERE id = ?");
                if ($stmt) {
                    $stmt->bind_param("si", $tags_json, $cliente_id);
                    if ($stmt->execute()) {
                        $stmt->close();
                        registrar_auditoria(
                            'bandeja',
                            'ELIMINAR_ETIQUETA_CLIENTE',
                            "Etiqueta '$tag_to_remove' eliminada del cliente #$cliente_id",
                            ['id_cliente' => $cliente_id, 'etiquetas' => $tags_antes],
                            ['id_cliente' => $cliente_id, 'etiquetas' => $new_tags],
                            $con,
                            $agente_id,
                            intval($row['id_sede'] ?? 0) ?: null
                        );
                        echo json_encode(['status' => 'success']);
                        exit;
                    }
                    starfi_log_exception('bandeja', 'Error ejecutando remove_tag', ['cliente_id' => $cliente_id, 'sql_error' => $stmt->error]);
                    $stmt->close();
                }
            }
        }
        echo json_encode(['status' => 'error', 'message' => 'Error al quitar la etiqueta.']);
        break;

    case 'get_agents':
        $conversacion_id = intval($_POST['conversacion_id'] ?? $_GET['conversacion_id'] ?? 0);
        $posted_sede = intval($_POST['id_sede'] ?? $_GET['id_sede'] ?? 0);
        $agente = $agente_info_global;
        $user_sede = isset($agente['id_sede']) ? intval($agente['id_sede']) : 0;
        $rol_ga = strtoupper(trim($agente['rol'] ?? ''));
        $is_master_ga = (intval($agente['id'] ?? 0) === 1 || $rol_ga === 'MASTER' || $rol_ga === 'MASTER CI');
        
        $target_sede = 0;
        if (!$is_master_ga) {
            $target_sede = $user_sede;
            if ($target_sede <= 0) {
                echo json_encode(['status' => 'success', 'data' => []]);
                exit;
            }
        } elseif ($posted_sede > 0) {
            $target_sede = $posted_sede;
        } elseif ($conversacion_id > 0) {
            $stmt_s = $con->prepare("
                SELECT l.id_sede 
                FROM conversaciones c 
                JOIN lineas_whatsapp l ON c.id_linea = l.id 
                WHERE c.id = ? 
                LIMIT 1
            ");
            if ($stmt_s) {
                $stmt_s->bind_param("i", $conversacion_id);
                $stmt_s->execute();
                $res_s = $stmt_s->get_result();
                if ($row_s = $res_s->fetch_assoc()) {
                    $target_sede = intval($row_s['id_sede'] ?? 0);
                }
                $stmt_s->close();
            }
        }

        if ($target_sede <= 0 && $user_sede > 0) {
            $target_sede = $user_sede;
        }

        $sla_rr_cfg = starfi_get_sla_config($con, $target_sede);
        $rr_win_ag = max(1, intval($sla_rr_cfg['round_robin_online_min'] ?? 5));

        $query = "
            SELECT u.id,
                   u.usuario,
                   up.nombre AS up_nombre,
                   (CASE WHEN IFNULL(u.disponible_chat, 1) = 1 AND u.ultima_actividad IS NOT NULL AND u.ultima_actividad >= (NOW() - INTERVAL ? MINUTE) THEN 1 ELSE 0 END) AS en_linea
            FROM usuario u 
            LEFT JOIN usuario_perfil up ON u.id = up.id_usuario 
            LEFT JOIN roles r ON CAST(u.rol AS UNSIGNED) = r.id
            WHERE (u.estado = 'ACTIVO' OR CAST(u.estado AS CHAR) = '1')
              AND u.id != 1
              AND u.usuario != 'master'
              AND (UPPER(TRIM(IFNULL(r.nombre, ''))) = 'OPERADOR' OR UPPER(TRIM(IFNULL(CAST(u.rol AS CHAR), ''))) IN ('3', 'OPERADOR'))
        ";

        if ($target_sede > 0) {
            $query .= " AND u.id_sede = ?";
        }
        $query .= " ORDER BY en_linea DESC, up.nombre ASC, u.usuario ASC";

        $agents = [];
        $stmtAgList = $con->prepare($query);
        if ($stmtAgList) {
            if ($target_sede > 0) {
                $stmtAgList->bind_param("ii", $rr_win_ag, $target_sede);
            } else {
                $stmtAgList->bind_param("i", $rr_win_ag);
            }
            if ($stmtAgList->execute()) {
                $res = $stmtAgList->get_result();
                while ($res && ($row = $res->fetch_assoc())) {
                    $nom = trim((string)($row['up_nombre'] ?? ''));
                    $agents[] = [
                        'id' => $row['id'],
                        'nombre_completo' => ($nom !== '') ? $nom : $row['usuario'],
                        'en_linea' => intval($row['en_linea'] ?? 0),
                    ];
                }
            }
            $stmtAgList->close();
        }
        echo json_encode(['status' => 'success', 'data' => $agents]);
        break;

    case 'heartbeat':
        if ($agente_id > 1) {
            starfi_touch_agent_presence($con, $agente_id, true);
        }
        $disp = 1;
        if ($agente_id > 1) {
            $rd = bandeja_fetch_one($con, "SELECT IFNULL(disponible_chat, 1) AS disp FROM usuario WHERE id = ? LIMIT 1", "i", [$agente_id]);
            if ($rd) {
                $disp = intval($rd['disp']);
            }
        }
        echo json_encode(['status' => 'success', 'disponible_chat' => $disp, 'server_now_epoch' => time()]);
        break;

    case 'toggle_availability':
        if ($agente_id <= 1) {
            echo json_encode(['status' => 'success', 'disponible_chat' => 1]);
            break;
        }
        $datos_anteriores = bandeja_fetch_one($con, "SELECT id, disponible_chat, id_sede FROM usuario WHERE id = ? LIMIT 1", "i", [$agente_id]);
        $nuevo_disp = isset($_POST['disponible']) ? (intval($_POST['disponible']) === 1 ? 1 : 0) : 1;
        $stmtAv = $con->prepare("UPDATE usuario SET disponible_chat = ?, ultima_actividad = NOW() WHERE id = ?");
        if ($stmtAv) {
            $stmtAv->bind_param("ii", $nuevo_disp, $agente_id);
            $stmtAv->execute();
            $stmtAv->close();
        }
        registrar_auditoria(
            'bandeja',
            'CAMBIAR_DISPONIBILIDAD_CHAT',
            "Disponibilidad Round-Robin cambiada a " . ($nuevo_disp === 1 ? 'EN_LINEA' : 'PAUSADO'),
            $datos_anteriores,
            ['id' => $agente_id, 'disponible_chat' => $nuevo_disp],
            $con,
            $agente_id,
            intval($datos_anteriores['id_sede'] ?? 0) ?: null
        );
        echo json_encode(['status' => 'success', 'disponible_chat' => $nuevo_disp]);
        break;

    case 'get_meta_templates_bandeja':
        $conversacion_id = intval($_POST['conversacion_id'] ?? $_GET['conversacion_id'] ?? 0);
        $cliente_id = intval($_POST['cliente_id'] ?? $_GET['cliente_id'] ?? 0);
        $force_sync = intval($_POST['force_sync'] ?? 0) === 1;

        if ($conversacion_id > 0 && !authorize_conversacion_access($con, $conversacion_id, $agente_info_global, true)) {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => 'No tienes autorización sobre esta conversación o sede.']);
            exit;
        }
        if ($conversacion_id <= 0 && $cliente_id > 0 && !authorize_cliente_access($con, $cliente_id, $agente_info_global)) {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => 'No tienes autorización sobre este cliente o sede.']);
            exit;
        }

        $sede_tpl = intval($agente_info_global['id_sede'] ?? 0);
        if ($conversacion_id > 0) {
            $lin = bandeja_fetch_one($con, "SELECT l.id_sede, l.id_negocio, l.meta_token, s.nombre_sede FROM conversaciones c JOIN lineas_whatsapp l ON c.id_linea = l.id LEFT JOIN sedes s ON l.id_sede = s.id WHERE c.id = ? LIMIT 1", "i", [$conversacion_id]);
        } else {
            if ($sede_tpl <= 0 && $cliente_id > 0) {
                $rcs = bandeja_fetch_one($con, "SELECT id_sede FROM clientes_contactos WHERE id = ? LIMIT 1", "i", [$cliente_id]);
                if ($rcs) {
                    $sede_tpl = intval($rcs['id_sede'] ?? 0);
                }
            }
            $lin = ($sede_tpl > 0) ? bandeja_fetch_one($con, "SELECT l.id_sede, l.id_negocio, l.meta_token, s.nombre_sede FROM lineas_whatsapp l LEFT JOIN sedes s ON l.id_sede = s.id WHERE l.id_sede = ? AND l.estado = 'ACTIVO' LIMIT 1", "i", [$sede_tpl]) : null;
        }

        $sede_id_eff = intval($lin['id_sede'] ?? $sede_tpl);
        $nombre_sede_eff = trim((string)($lin['nombre_sede'] ?? 'Nuestra Sede'));
        $waba_id = trim((string)($lin['id_negocio'] ?? ''));
        $token = starfi_resolve_meta_oauth_token($lin['meta_token'] ?? '');

        $cache_file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "starfi_bandeja_tpls_sede_{$sede_id_eff}.json";
        $templates = [];

        if (!$force_sync && $sede_id_eff > 0 && @file_exists($cache_file) && (time() - @filemtime($cache_file)) < 300) {
            $cached = json_decode((string)@file_get_contents($cache_file), true);
            if (is_array($cached) && !empty($cached)) {
                $templates = $cached;
            }
        }

        if (empty($templates) && $waba_id !== '' && $token !== '' && $token !== 'temp_token') {
            $api_ver = defined('META_API_VERSION') ? META_API_VERSION : 'v23.0';
            $url = "https://graph.facebook.com/{$api_ver}/{$waba_id}/message_templates?fields=name,status,language,category,components&limit=100";
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ["Authorization: Bearer $token"]);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
            curl_setopt($ch, CURLOPT_TIMEOUT, 8);
            $resp = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($code >= 200 && $code < 300 && $resp) {
                $json = json_decode((string)$resp, true);
                foreach (($json['data'] ?? []) as $tpl) {
                    $st = strtoupper($tpl['status'] ?? '');
                    if ($st !== 'APPROVED' && $st !== 'ACTIVE') {
                        continue;
                    }
                    $body_txt = '';
                    $header_fmt = 'NONE';
                    $header_txt = '';
                    $footer_txt = '';
                    $body_examples = [];
                    foreach (($tpl['components'] ?? []) as $comp) {
                        $c_type = strtoupper($comp['type'] ?? '');
                        if ($c_type === 'BODY') {
                            $body_txt = $comp['text'] ?? '';
                            if (!empty($comp['example']['body_text'][0]) && is_array($comp['example']['body_text'][0])) {
                                $body_examples = array_values(array_map('strval', $comp['example']['body_text'][0]));
                            }
                        } elseif ($c_type === 'HEADER') {
                            $header_fmt = strtoupper($comp['format'] ?? 'TEXT');
                            if ($header_fmt === 'TEXT') {
                                $header_txt = $comp['text'] ?? '';
                            }
                        } elseif ($c_type === 'FOOTER') {
                            $footer_txt = $comp['text'] ?? '';
                        }
                    }
                    $templates[] = [
                        'name' => $tpl['name'],
                        'language' => $tpl['language'] ?? 'es',
                        'category' => strtoupper($tpl['category'] ?? 'UTILITY'),
                        'header_format' => $header_fmt,
                        'header_text' => $header_txt,
                        'body' => $body_txt,
                        'body_examples' => $body_examples,
                        'footer' => $footer_txt
                    ];
                }
                if (!empty($templates) && $sede_id_eff > 0) {
                    @file_put_contents($cache_file, json_encode($templates, JSON_UNESCAPED_UNICODE));
                }
            }
        }

        if (empty($templates)) {
            if ($sede_id_eff > 0) {
                $chk_pt = $con->query("SHOW TABLES LIKE 'plantillas_whatsapp'");
                if ($chk_pt && $chk_pt->num_rows > 0) {
                    $stmtDbTpl = @$con->prepare("SELECT name, category, language, status FROM plantillas_whatsapp WHERE id_sede = ? AND UPPER(status) IN ('APPROVED','ACTIVE') ORDER BY name ASC LIMIT 40");
                    if ($stmtDbTpl) {
                        $stmtDbTpl->bind_param("i", $sede_id_eff);
                        if ($stmtDbTpl->execute()) {
                            $rDbTpl = $stmtDbTpl->get_result();
                            while ($rDbTpl && ($rt = $rDbTpl->fetch_assoc())) {
                                $tName = $rt['name'];
                                $defBody = "Hola {{1}}, nos comunicamos desde {$nombre_sede_eff} respecto a {{2}}.";
                                if ($tName === 'starfi_difusion_directa') {
                                    $defBody = "👋¡Hola {{1}}!\nHoy queremos {{2}}.\nRecuerda que en {{3}}.\n📲 Responde a este mensaje para obtener más información👇";
                                } elseif ($tName === 'starfi_csat_survey') {
                                    $defBody = "¡Hola! Califícanos del 1 al 5 para mejorar nuestra atención en {$nombre_sede_eff}.";
                                } elseif ($tName === 'starfi_notificacion_interna') {
                                    $defBody = "{{1}}";
                                }
                                $templates[] = [
                                    'name' => $tName,
                                    'language' => $rt['language'] ?: 'es',
                                    'category' => strtoupper($rt['category'] ?: 'MARKETING'),
                                    'header_format' => 'NONE',
                                    'header_text' => '',
                                    'body' => $defBody,
                                    'body_examples' => [],
                                    'footer' => ''
                                ];
                            }
                        }
                        $stmtDbTpl->close();
                    }
                }
            }
            if (empty($templates)) {
                $templates[] = [
                    'name' => 'starfi_difusion_directa',
                    'language' => 'es',
                    'category' => 'MARKETING',
                    'header_format' => 'NONE',
                    'header_text' => '',
                    'body' => "👋¡Hola {{1}}!\nHoy queremos {{2}}.\nRecuerda que en {{3}}.\n📲 Responde a este mensaje para obtener más información👇",
                    'body_examples' => ['Cliente', 'retomar tu solicitud de cotización y brindarte atención inmediata', $nombre_sede_eff . ' estamos listos para ayudarte'],
                    'footer' => 'Servicio de mensajería inteligente de STARFI CRM'
                ];
            }
        }

        echo json_encode([
            'status' => 'success',
            'nombre_sede' => $nombre_sede_eff,
            'templates' => $templates
        ]);
        break;

    case 'send_meta_template_reactivate':
        $conversacion_id = intval($_POST['conversacion_id'] ?? 0);
        $cliente_id = intval($_POST['cliente_id'] ?? 0);
        $tpl_name = preg_replace('/[^a-zA-Z0-9_]/', '', trim((string)($_POST['template_name'] ?? '')));
        $tpl_lang = preg_replace('/[^a-zA-Z0-9_]/', '', trim((string)($_POST['template_language'] ?? 'es')));
        $tpl_cat = strtoupper(trim((string)($_POST['template_category'] ?? 'UTILITY')));
        $header_fmt = strtoupper(trim((string)($_POST['header_format'] ?? 'NONE')));
        $header_text_param = trim((string)($_POST['header_param_text'] ?? ''));
        $body_params_raw = $_POST['body_params'] ?? '[]';
        $rendered_preview = trim((string)($_POST['rendered_preview'] ?? ''));

        if ($tpl_name === '' || ($conversacion_id <= 0 && $cliente_id <= 0)) {
            echo json_encode(['status' => 'error', 'message' => 'Selecciona una plantilla oficial válida.']);
            exit;
        }

        $body_params = is_array($body_params_raw) ? $body_params_raw : json_decode((string)$body_params_raw, true);
        if (!is_array($body_params)) {
            $body_params = [];
        }
        $clean_params = array_values(array_map('sanitize_bandeja_tpl_param', $body_params));

        $is_new_chat = false;
        $conv_antes = null;
        if ($conversacion_id <= 0 && $cliente_id > 0) {
            if (!authorize_cliente_access($con, $cliente_id, $agente_info_global)) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'No tienes autorización sobre este cliente o sede.']);
                exit;
            }
            $user_sede_r = intval($agente_info_global['id_sede'] ?? 0);
            if ($user_sede_r <= 0) {
                $rcs = bandeja_fetch_one($con, "SELECT id_sede FROM clientes_contactos WHERE id = ? LIMIT 1", "i", [$cliente_id]);
                if ($rcs) {
                    $user_sede_r = intval($rcs['id_sede'] ?? 0);
                }
            }
            $rowLinNew = ($user_sede_r > 0) ? bandeja_fetch_one($con, "SELECT id FROM lineas_whatsapp WHERE id_sede = ? AND (estado = 'ACTIVO' OR estado_conexion = 'CONECTADO') LIMIT 1", "i", [$user_sede_r]) : null;
            if (!$rowLinNew) {
                echo json_encode(['status' => 'error', 'message' => 'No hay línea activa configurada para esta sede.']);
                exit;
            }
            $id_linea_new = intval($rowLinNew['id']);
            $stmtIns = $con->prepare("INSERT INTO conversaciones (id_linea, id_cliente, id_agente, estado) VALUES (?, ?, ?, 'ATENDIENDO')");
            $stmtIns->bind_param("iii", $id_linea_new, $cliente_id, $agente_id);
            $stmtIns->execute();
            $conversacion_id = intval($stmtIns->insert_id);
            $stmtIns->close();
            $is_new_chat = true;
        } else {
            if (!authorize_conversacion_access($con, $conversacion_id, $agente_info_global, true)) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'No tienes autorización para reactivar esta conversación o sede.']);
                exit;
            }
            $conv_antes = bandeja_fetch_one($con, "SELECT id, id_agente, estado FROM conversaciones WHERE id = ? LIMIT 1", "i", [$conversacion_id]);
        }

        $chat_data = bandeja_fetch_one(
            $con,
            "SELECT c.id_cliente, cl.numero_whatsapp, l.id_sede, l.meta_token, l.meta_app_id AS phone_number_id
             FROM conversaciones c
             JOIN clientes_contactos cl ON c.id_cliente = cl.id
             JOIN lineas_whatsapp l ON c.id_linea = l.id
             WHERE c.id = ? LIMIT 1",
            "i",
            [$conversacion_id]
        );
        if (!$chat_data) {
            echo json_encode(['status' => 'error', 'message' => 'Datos de línea o conversación no encontrados.']);
            exit;
        }

        $sede_guard_tpl = intval($chat_data['id_sede'] ?? 0);
        if ($sede_guard_tpl > 0) {
            $moraGuardTpl = WabaBillingGuardService::checkSedeCanDispatchPaidWaba($con, $sede_guard_tpl);
            if (!$moraGuardTpl['allowed']) {
                echo json_encode([
                    'status'  => 'error',
                    'code'    => 'SUSPENDIDA_POR_MORA',
                    'message' => $moraGuardTpl['message'],
                ]);
                exit;
            }
        }

        $numero_destino = preg_replace('/[^0-9]/', '', (string)$chat_data['numero_whatsapp']);
        $meta_token = starfi_resolve_meta_oauth_token($chat_data['meta_token'] ?? '');
        $phone_number_id = trim((string)($chat_data['phone_number_id'] ?? ''));

        $components = [];
        if ($header_fmt === 'TEXT' && $header_text_param !== '') {
            $components[] = [
                'type' => 'header',
                'parameters' => [
                    ['type' => 'text', 'text' => sanitize_bandeja_tpl_param($header_text_param)]
                ]
            ];
        } elseif ($header_fmt === 'IMAGE' && !empty($meta_token) && $meta_token !== 'temp_token' && !empty($phone_number_id)) {
            $logo_candidates = [
                realpath(__DIR__ . '/../../docs/identidad_visual/logos/logo_starfi_pdf.png'),
                realpath(__DIR__ . '/../../docs/identidad_visual/logos/isologo_ni.png')
            ];
            $img_path = null;
            foreach ($logo_candidates as $cand) {
                if ($cand && file_exists($cand)) {
                    $img_path = $cand;
                    break;
                }
            }
            if ($img_path) {
                $api_ver = defined('META_API_VERSION') ? META_API_VERSION : 'v23.0';
                $ch_m = curl_init("https://graph.facebook.com/{$api_ver}/{$phone_number_id}/media");
                curl_setopt($ch_m, CURLOPT_POST, true);
                curl_setopt($ch_m, CURLOPT_POSTFIELDS, [
                    'messaging_product' => 'whatsapp',
                    'type' => 'image/png',
                    'file' => new CURLFile($img_path, 'image/png', basename($img_path))
                ]);
                curl_setopt($ch_m, CURLOPT_HTTPHEADER, ["Authorization: Bearer $meta_token"]);
                curl_setopt($ch_m, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch_m, CURLOPT_SSL_VERIFYPEER, true);
                curl_setopt($ch_m, CURLOPT_CONNECTTIMEOUT, 4);
                curl_setopt($ch_m, CURLOPT_TIMEOUT, 8);
                $m_resp = json_decode((string)curl_exec($ch_m), true);
                curl_close($ch_m);
                if (!empty($m_resp['id'])) {
                    $components[] = [
                        'type' => 'header',
                        'parameters' => [
                            ['type' => 'image', 'image' => ['id' => $m_resp['id']]]
                        ]
                    ];
                }
            }
        }

        if (!empty($clean_params)) {
            $body_param_objs = [];
            foreach ($clean_params as $cp) {
                $body_param_objs[] = ['type' => 'text', 'text' => $cp];
            }
            $components[] = [
                'type' => 'body',
                'parameters' => $body_param_objs
            ];
        }

        $tpl_payload = [
            'name' => $tpl_name,
            'language' => ['code' => $tpl_lang ?: 'es']
        ];
        if (!empty($components)) {
            $tpl_payload['components'] = $components;
        }

        $post_data = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $numero_destino,
            'type' => 'template',
            'template' => $tpl_payload
        ];

        $id_mensaje_meta = null;
        $estado_envio = 'PENDIENTE';
        $error_detalle = null;

        if (!empty($meta_token) && $meta_token !== 'temp_token' && !empty($phone_number_id)) {
            $api_ver = defined('META_API_VERSION') ? META_API_VERSION : 'v23.0';
            $url = "https://graph.facebook.com/{$api_ver}/{$phone_number_id}/messages";
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_POST, 1);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($post_data, JSON_UNESCAPED_UNICODE));
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Authorization: Bearer ' . $meta_token,
                'Content-Type: application/json'
            ]);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
            curl_setopt($ch, CURLOPT_TIMEOUT, 8);
            $response = curl_exec($ch);
            $status_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            $res_meta = json_decode((string)$response, true);
            if (!empty($res_meta['messages'][0]['id'])) {
                $id_mensaje_meta = $res_meta['messages'][0]['id'];
                $estado_envio = 'ENVIADO';
            } else {
                $estado_envio = 'FALLIDO';
                $error_detalle = parse_meta_error_detail($res_meta, $status_code);
                if ($sede_guard_tpl > 0 && WabaBillingGuardService::isMetaPaymentError(intval($res_meta['error']['code'] ?? 0), (string)$error_detalle, is_array($res_meta) ? $res_meta : null)) {
                    WabaBillingGuardService::handleMetaPaymentFailure($con, $sede_guard_tpl, 0, 'bandeja_reactivate_template', (string)$error_detalle, $agente_id);
                }
            }
        } else {
            $estado_envio = 'FALLIDO';
            $error_detalle = 'Línea WhatsApp sin token Meta configurado en el servidor.';
        }

        $contenido_log = "Envío dinámico de plantilla: {$tpl_name}. Params: " . json_encode($clean_params, JSON_UNESCAPED_UNICODE);
        if ($rendered_preview !== '') {
            $contenido_log .= " | Texto: " . $rendered_preview;
        }

        $es_pagado_tpl = ($estado_envio === 'FALLIDO') ? 0 : 1;
        $costo_tpl_est = ($estado_envio === 'FALLIDO') ? 0.0000 : (($tpl_cat === 'UTILITY' || $tpl_cat === 'AUTHENTICATION') ? 0.0150 : 0.0700);
        $stmt_log = $con->prepare("INSERT INTO mensajes_y_eventos (id_conversacion, tipo, origen, id_agente, contenido, id_mensaje_meta, estado_envio, error_detalle, categoria_meta, es_pagado, costo_meta_estimado) VALUES (?, 'TEXTO', 'API_TRANSACCIONAL', ?, ?, ?, ?, ?, ?, ?, ?)");
        $new_msg_id = 0;
        if ($stmt_log) {
            $stmt_log->bind_param("iisssssid", $conversacion_id, $agente_id, $contenido_log, $id_mensaje_meta, $estado_envio, $error_detalle, $tpl_cat, $es_pagado_tpl, $costo_tpl_est);
            $stmt_log->execute();
            $new_msg_id = intval($stmt_log->insert_id);
            $stmt_log->close();
        }

        $stmtUpR = $con->prepare("UPDATE conversaciones SET estado = CASE WHEN estado IN ('CERRADO','RESUELTO','ESPERA_ASIGNACION') THEN 'ATENDIENDO' ELSE estado END, id_agente = IFNULL(id_agente, ?), mensajes_no_leidos = 0, ultimo_msg_id = GREATEST(IFNULL(ultimo_msg_id, 0), ?) WHERE id = ?");
        if ($stmtUpR) {
            $stmtUpR->bind_param("iii", $agente_id, $new_msg_id, $conversacion_id);
            $stmtUpR->execute();
            $stmtUpR->close();
        }

        $sede_react = intval($chat_data['id_sede'] ?? 0);
        starfi_ensure_pipeline_lead($con, $sede_react, intval($chat_data['id_cliente'] ?? 0), $conversacion_id, $agente_id);

        registrar_auditoria(
            'bandeja',
            'REACTIVAR_PLANTILLA_META',
            "Plantilla oficial '$tpl_name' enviada en conversación #$conversacion_id ($estado_envio)",
            $conv_antes,
            ['conversacion_id' => $conversacion_id, 'template_name' => $tpl_name, 'estado_envio' => $estado_envio, 'wamid' => $id_mensaje_meta],
            $con,
            $agente_id,
            $sede_react ?: null
        );

        if ($estado_envio === 'FALLIDO') {
            echo json_encode([
                'status' => 'error',
                'message' => $error_detalle ?: 'Meta rechazó el envío de la plantilla.',
                'new_chat_id' => ($is_new_chat ? $conversacion_id : null)
            ]);
        } else {
            echo json_encode([
                'status' => 'success',
                'message' => 'Plantilla Oficial enviada con éxito. Cuando el cliente responda se abrirá nuevamente la ventana gratuita de 24h.',
                'message_id' => $new_msg_id,
                'wamid' => $id_mensaje_meta,
                'new_chat_id' => ($is_new_chat ? $conversacion_id : null)
            ]);
        }
        break;

    case 'quick_save_deal':
        $conversacion_id = intval($_POST['conversacion_id'] ?? 0);
        $cliente_id = intval($_POST['cliente_id'] ?? 0);
        $etapa = strtoupper(trim((string)($_POST['etapa'] ?? 'NUEVO_LEAD')));
        $monto = max(0, round(floatval($_POST['monto_estimado_usd'] ?? 0), 2));
        $titulo = trim((string)($_POST['titulo'] ?? ''));

        $etapas_validas = ['NUEVO_LEAD', 'COTIZADO', 'EN_NEGOCIACION', 'PAGO_PENDIENTE', 'GANADO', 'PERDIDO'];
        if (!in_array($etapa, $etapas_validas, true)) {
            echo json_encode(['status' => 'error', 'message' => 'Etapa inválida.']);
            exit;
        }
        if ($conversacion_id > 0 && !authorize_conversacion_access($con, $conversacion_id, $agente_info_global, true)) {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => 'Sin autorización para esta conversación o sede.']);
            exit;
        }
        if ($conversacion_id <= 0 && $cliente_id > 0 && !authorize_cliente_access($con, $cliente_id, $agente_info_global)) {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => 'Sin autorización para este cliente o sede.']);
            exit;
        }

        $sede_deal = intval($agente_info_global['id_sede'] ?? 0);
        if ($conversacion_id > 0) {
            $rc = bandeja_fetch_one($con, "SELECT c.id_cliente, c.id_agente, l.id_sede FROM conversaciones c JOIN lineas_whatsapp l ON c.id_linea = l.id WHERE c.id = ? LIMIT 1", "i", [$conversacion_id]);
            if ($rc) {
                $sede_deal = intval($rc['id_sede'] ?? $sede_deal);
                if ($cliente_id <= 0) $cliente_id = intval($rc['id_cliente']);
            }
        }

        $prob_map = [
            'NUEVO_LEAD' => 20,
            'COTIZADO' => 45,
            'EN_NEGOCIACION' => 70,
            'PAGO_PENDIENTE' => 90,
            'GANADO' => 100,
            'PERDIDO' => 0
        ];
        $prob = $prob_map[$etapa] ?? 20;

        $datos_anteriores_deal = get_conversacion_deal_info($con, $conversacion_id, $cliente_id, $sede_deal);

        $deal_id = starfi_ensure_pipeline_lead($con, $sede_deal, $cliente_id, $conversacion_id, $agente_id, $titulo);
        if ($deal_id <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'No se pudo crear o localizar la oportunidad.']);
            exit;
        }

        $fecha_cierre_q = in_array($etapa, ['GANADO', 'PERDIDO'], true) ? date('Y-m-d H:i:s') : null;
        if ($titulo !== '') {
            $tit_q = mb_substr($titulo, 0, 195);
            $stmtQ = $con->prepare("UPDATE pipeline_oportunidades SET etapa = ?, monto_estimado_usd = ?, probabilidad = ?, titulo = ?, fecha_cierre = ? WHERE id = ?");
            if ($stmtQ) {
                $stmtQ->bind_param("sdissi", $etapa, $monto, $prob, $tit_q, $fecha_cierre_q, $deal_id);
                $stmtQ->execute();
                $stmtQ->close();
            }
        } else {
            $stmtQ = $con->prepare("UPDATE pipeline_oportunidades SET etapa = ?, monto_estimado_usd = ?, probabilidad = ?, fecha_cierre = ? WHERE id = ?");
            if ($stmtQ) {
                $stmtQ->bind_param("sdisi", $etapa, $monto, $prob, $fecha_cierre_q, $deal_id);
                $stmtQ->execute();
                $stmtQ->close();
            }
        }

        if ($conversacion_id > 0) {
            if ($etapa === 'GANADO') {
                $stmtCG = $con->prepare("UPDATE conversaciones SET resultado_comercial = 'VENTA_CERRADA', fecha_cierre_venta = IFNULL(fecha_cierre_venta, NOW()) WHERE id = ?");
                if ($stmtCG) {
                    $stmtCG->bind_param("i", $conversacion_id);
                    $stmtCG->execute();
                    $stmtCG->close();
                }
            }
            $etapa_pretty = str_replace('_', ' ', $etapa);
            $monto_fmt = number_format($monto, 2);
            $ev_msg = "💼 Embudo actualizado a [$etapa_pretty] · Monto estimado: \$$monto_fmt USD.";
            $stmtEvQ = $con->prepare("INSERT INTO mensajes_y_eventos (id_conversacion, origen, tipo, contenido) VALUES (?, 'EVENTO_SISTEMA', 'EVENTO_SISTEMA', ?)");
            if ($stmtEvQ) {
                $stmtEvQ->bind_param("is", $conversacion_id, $ev_msg);
                $stmtEvQ->execute();
                sync_ultimo_msg_conversacion($con, $conversacion_id, $stmtEvQ->insert_id);
                $stmtEvQ->close();
            }
        }

        $nuevo_deal = get_conversacion_deal_info($con, $conversacion_id, $cliente_id, $sede_deal);
        registrar_auditoria(
            'bandeja',
            'QUICK_SAVE_DEAL',
            "Oportunidad #$deal_id actualizada desde bandeja ($etapa · \$$monto USD)",
            $datos_anteriores_deal,
            $nuevo_deal,
            $con,
            $agente_id,
            $sede_deal ?: null
        );

        echo json_encode([
            'status' => 'success',
            'deal' => $nuevo_deal
        ]);
        break;

    case 'save_sla_quick':
        $ag_chk = $agente_info_global;
        $ag_id_c = intval($ag_chk['id'] ?? 0);
        $rol_c = strtoupper(trim((string)($ag_chk['rol'] ?? '')));
        $is_master_c = ($ag_id_c === 1 || $rol_c === 'MASTER' || $rol_c === 'MASTER CI');
        $is_admin_c = (!$is_master_c && in_array($rol_c, ['ADMINISTRADOR', 'ADMIN', 'GERENTE'], true));
        if (!$is_master_c && !$is_admin_c) {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => 'Solo Master o Administradores pueden modificar los tiempos SLA.']);
            exit;
        }
        $target_sede_sla = $is_master_c ? max(0, intval($_POST['id_sede'] ?? 0)) : intval($ag_chk['id_sede'] ?? 0);
        if (!$is_master_c && $target_sede_sla <= 0) {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => 'Tu usuario no tiene sede asignada.']);
            exit;
        }
        $cur_sla = starfi_get_sla_config($con, $target_sede_sla);
        $v_in = intval($_POST['verde_max_min'] ?? 5);
        $a_in = intval($_POST['amarillo_max_min'] ?? 15);
        $saved_sla = starfi_save_sla_config($con, $target_sede_sla, $v_in, $a_in, intval($cur_sla['round_robin_online_min'] ?? 5), intval($cur_sla['alerta_sonora_activa'] ?? 1));
        if (!$saved_sla['ok']) {
            echo json_encode(['status' => 'error', 'message' => $saved_sla['message']]);
            exit;
        }
        registrar_auditoria(
            'bandeja',
            'GUARDAR_SLA_RAPIDO',
            "Tiempos SLA actualizados desde bandeja para ámbito sede #$target_sede_sla",
            $cur_sla,
            $saved_sla['config'],
            $con,
            $ag_id_c,
            $target_sede_sla
        );
        echo json_encode([
            'status' => 'success',
            'message' => 'Tiempos del Semáforo SLA actualizados correctamente.',
            'sla_config' => $saved_sla['config']
        ]);
        break;

    case 'ia_summarize_chat':
        $conversacion_id = intval($_POST['conversacion_id'] ?? 0);
        if ($conversacion_id <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'Selecciona una conversación activa para resumir.']);
            exit;
        }
        if (!authorize_conversacion_access($con, $conversacion_id, $agente_info_global, true)) {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => 'Acceso denegado a esta conversación o sede.']);
            exit;
        }
        $rowMetaIa = bandeja_fetch_one(
            $con,
            "SELECT c.id_cliente, cl.nombre AS cliente_nombre, IFNULL(l.id_sede, IFNULL(cl.id_sede, 0)) AS id_sede
             FROM conversaciones c
             LEFT JOIN clientes_contactos cl ON c.id_cliente = cl.id
             LEFT JOIN lineas_whatsapp l ON c.id_linea = l.id
             WHERE c.id = ? LIMIT 1",
            "i",
            [$conversacion_id]
        );
        $sede_ia = intval($rowMetaIa['id_sede'] ?? ($agente_info_global['id_sede'] ?? 0));
        $nombre_cli_ia = trim((string)($rowMetaIa['cliente_nombre'] ?? ''));

        $resSummary = IaConnector::resumirConversacionEjecutiva($con, $sede_ia, $conversacion_id, $nombre_cli_ia);
        if (empty($resSummary['ok'])) {
            echo json_encode(['status' => 'error', 'message' => $resSummary['message'] ?? 'No se pudo generar el resumen IA.']);
            exit;
        }

        registrar_auditoria(
            'bandeja',
            'IA_RESUMIR_CONVERSACION',
            "Resumen ejecutivo IA (3 viñetas) generado para conversación #$conversacion_id",
            null,
            [
                'conversacion_id' => $conversacion_id,
                'source' => $resSummary['source'] ?? 'LOCAL_SMART',
                'sentimiento' => $resSummary['sentimiento'] ?? 'NEUTRO',
                'bullets_count' => count($resSummary['bullets'] ?? [])
            ],
            $con,
            $agente_id,
            $sede_ia ?: null
        );

        echo json_encode([
            'status' => 'success',
            'bullets' => $resSummary['bullets'],
            'sentimiento' => $resSummary['sentimiento'],
            'sentimiento_label' => $resSummary['sentimiento_label'],
            'source' => $resSummary['source'],
            'updated_at' => date('Y-m-d H:i:s')
        ]);
        break;

    case 'ia_suggest_or_improve':
        $conversacion_id = intval($_POST['conversacion_id'] ?? 0);
        $draft = trim((string)($_POST['draft'] ?? ''));
        $tone = strtolower(trim((string)($_POST['tone'] ?? 'profesional')));
        if ($conversacion_id <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'Selecciona una conversación activa primero.']);
            exit;
        }
        if (!authorize_conversacion_access($con, $conversacion_id, $agente_info_global, true)) {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => 'Acceso denegado a esta conversación o sede.']);
            exit;
        }
        $rowMetaSug = bandeja_fetch_one(
            $con,
            "SELECT c.id_cliente, cl.nombre AS cliente_nombre, IFNULL(l.id_sede, IFNULL(cl.id_sede, 0)) AS id_sede
             FROM conversaciones c
             LEFT JOIN clientes_contactos cl ON c.id_cliente = cl.id
             LEFT JOIN lineas_whatsapp l ON c.id_linea = l.id
             WHERE c.id = ? LIMIT 1",
            "i",
            [$conversacion_id]
        );
        $sede_sug = intval($rowMetaSug['id_sede'] ?? ($agente_info_global['id_sede'] ?? 0));
        $nombre_cli_sug = trim((string)($rowMetaSug['cliente_nombre'] ?? ''));

        $resAssist = IaConnector::asistirRespuestaAsesor($con, $sede_sug, $conversacion_id, $draft, $tone, $nombre_cli_sug);
        if (empty($resAssist['ok'])) {
            echo json_encode(['status' => 'error', 'message' => $resAssist['message'] ?? 'No se pudo generar la sugerencia IA.']);
            exit;
        }

        registrar_auditoria(
            'bandeja',
            'IA_ASISTIR_RESPUESTA',
            "Copiloto IA ({$resAssist['mode']}) ejecutado en conversación #$conversacion_id (tono: {$resAssist['tone']})",
            ['draft_length' => mb_strlen($draft, 'UTF-8'), 'tone' => $tone],
            [
                'conversacion_id' => $conversacion_id,
                'mode' => $resAssist['mode'],
                'tone' => $resAssist['tone'],
                'source' => $resAssist['source'],
                'sentimiento' => $resAssist['sentimiento']
            ],
            $con,
            $agente_id,
            $sede_sug ?: null
        );

        echo json_encode([
            'status' => 'success',
            'suggestion' => $resAssist['suggestion'],
            'mode' => $resAssist['mode'],
            'tone' => $resAssist['tone'],
            'sentimiento' => $resAssist['sentimiento'],
            'sentimiento_label' => $resAssist['sentimiento_label'],
            'source' => $resAssist['source']
        ]);
        break;

    case 'ia_set_sentiment':
        $conversacion_id = intval($_POST['conversacion_id'] ?? 0);
        $sent_input = strtoupper(trim((string)($_POST['sentimiento'] ?? 'AUTO')));
        if ($conversacion_id <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'Conversación inválida.']);
            exit;
        }
        if (!authorize_conversacion_access($con, $conversacion_id, $agente_info_global, true)) {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => 'Acceso denegado a esta conversación o sede.']);
            exit;
        }
        $rowPrevSent = bandeja_fetch_one(
            $con,
            "SELECT c.sentimiento_cliente, IFNULL(l.id_sede, 0) AS id_sede
             FROM conversaciones c
             LEFT JOIN lineas_whatsapp l ON c.id_linea = l.id
             WHERE c.id = ? LIMIT 1",
            "i",
            [$conversacion_id]
        );
        $forzar = ($sent_input === '' || $sent_input === 'AUTO') ? null : IaConnector::normalizarSentimiento($sent_input);
        $sentNuevo = IaConnector::actualizarSentimientoConversacion($con, $conversacion_id, $forzar);
        if (!is_string($sentNuevo) || $sentNuevo === '') {
            echo json_encode(['status' => 'error', 'message' => 'No se pudo actualizar el sentimiento.']);
            exit;
        }
        $sentLabel = IaConnector::etiquetaHumanaSentimiento($sentNuevo);
        $sede_st = intval($rowPrevSent['id_sede'] ?? ($agente_info_global['id_sede'] ?? 0));
        registrar_auditoria(
            'bandeja',
            'ACTUALIZAR_SENTIMIENTO_CHAT',
            "Sentimiento de conversación #$conversacion_id etiquetado como $sentNuevo",
            ['sentimiento_anterior' => $rowPrevSent['sentimiento_cliente'] ?? 'NEUTRO'],
            ['conversacion_id' => $conversacion_id, 'sentimiento' => $sentNuevo, 'modo' => ($forzar === null ? 'AUTO_IA' : 'MANUAL')],
            $con,
            $agente_id,
            $sede_st ?: null
        );
        echo json_encode([
            'status' => 'success',
            'sentimiento' => $sentNuevo,
            'sentimiento_label' => $sentLabel
        ]);
        break;

    // =========================================================================
    // [SPRINT 4: OMN-02] AGENDA COMERCIAL, TAREAS Y RECORDATORIOS POR CLIENTE
    // =========================================================================
    case 'agenda_list_client':
        $cliente_id = intval($_POST['cliente_id'] ?? $_GET['cliente_id'] ?? 0);
        $conversacion_id = intval($_POST['conversacion_id'] ?? $_GET['conversacion_id'] ?? 0);
        $resList = CommercialAgendaService::listClientTasks($con, $agente_info_global, $cliente_id, $conversacion_id);
        if (empty($resList['ok'])) {
            http_response_code(intval($resList['http_code'] ?? 400));
            echo json_encode(['status' => 'error', 'message' => $resList['message'] ?? 'No se pudo cargar la agenda del cliente.']);
            exit;
        }
        echo json_encode([
            'status'        => 'success',
            'tasks'         => $resList['tasks'],
            'pending_count' => $resList['pending_count'],
            'overdue_count' => $resList['overdue_count'] ?? 0,
        ]);
        break;

    case 'agenda_create_task':
        $resCreate = CommercialAgendaService::createTask($con, $agente_info_global, $_POST, 'bandeja');
        if (empty($resCreate['ok'])) {
            http_response_code(intval($resCreate['http_code'] ?? 400));
            echo json_encode(['status' => 'error', 'message' => $resCreate['message'] ?? 'No se pudo agendar la tarea.']);
            exit;
        }
        $resCreate['status'] = 'success';
        echo json_encode($resCreate);
        break;

    case 'agenda_update_task':
        $task_id = intval($_POST['task_id'] ?? 0);
        $operacion = strtoupper(trim((string)($_POST['operacion'] ?? 'COMPLETAR')));
        $resUpd = CommercialAgendaService::updateTaskStatus($con, $agente_info_global, $task_id, $operacion, [
            'snooze_min'  => intval($_POST['snooze_min'] ?? 30),
            'nueva_fecha' => (string)($_POST['nueva_fecha'] ?? ''),
        ], 'bandeja');
        if (empty($resUpd['ok'])) {
            http_response_code(intval($resUpd['http_code'] ?? 400));
            echo json_encode(['status' => 'error', 'message' => $resUpd['message'] ?? 'No se pudo actualizar la tarea.']);
            exit;
        }
        $resUpd['status'] = 'success';
        echo json_encode($resUpd);
        break;

    // =========================================================================
    // [SPRINT 4: OMN-03] COTIZADOR RÁPIDO PDF MEMBRETADO POR SEDE + WHATSAPP + PIPELINE
    // =========================================================================
    case 'emit_quick_quote_pdf':
        $send_wa = (!isset($_POST['send_whatsapp']) || intval($_POST['send_whatsapp']) === 1);
        $resQuote = QuickQuotePdfService::createAndDispatchQuickQuote($con, $agente_info_global, $_POST, $send_wa);
        if (empty($resQuote['ok'])) {
            $httpCode = intval($resQuote['http_code'] ?? 400);
            if ($httpCode !== 200) {
                http_response_code($httpCode);
            }
            echo json_encode([
                'status'  => 'error',
                'code'    => $resQuote['code'] ?? null,
                'message' => $resQuote['message'] ?? 'No se pudo generar la cotización PDF.',
            ]);
            exit;
        }
        $resQuote['status'] = 'success';
        echo json_encode($resQuote);
        break;

    default:
        echo json_encode(['status' => 'error', 'message' => 'Acción no válida.']);
        break;
}
?>
