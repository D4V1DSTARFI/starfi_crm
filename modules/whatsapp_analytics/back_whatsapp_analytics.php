<?php
// modules/whatsapp_analytics/back_whatsapp_analytics.php
// Controlador de Métricas Meta WhatsApp API y Auditoría Híbrida — STARFI CRM (QA-STD-GLOBAL-2.1)
// 100% mysqli_prepare(), CURLOPT_TIMEOUT <= 8s, aislamiento por sede, cero fugas SQL y bitácora starfi_log_exception().

@ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
date_default_timezone_set('America/Caracas');

require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/audit.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../core/services/WabaBillingGuardService.php';

requireAuth();
requirePermission('whatsapp_analytics');

$agente = getAgenteInfo();
$es_master = (strtoupper(trim((string)($agente['rol'] ?? ''))) === 'MASTER' || intval($agente['id'] ?? 0) === 1);
$id_sede_agente = intval($agente['id_sede'] ?? 0);

function wa_analytics_table_cols(mysqli $con, string $sqlStatic): array {
    $cols = [];
    $stmt = @$con->prepare($sqlStatic);
    if ($stmt && $stmt->execute()) {
        $res = $stmt->get_result();
        while ($res && ($rw = $res->fetch_assoc())) {
            if (!empty($rw['Field'])) {
                $cols[$rw['Field']] = true;
            }
        }
        $stmt->close();
    }
    return $cols;
}

function wa_analytics_check_exists(mysqli $con, string $sqlStatic): bool {
    $stmt = @$con->prepare($sqlStatic);
    if (!$stmt || !$stmt->execute()) {
        return false;
    }
    $res = $stmt->get_result();
    $ok = ($res && $res->num_rows > 0);
    $stmt->close();
    return $ok;
}

function wa_analytics_apply_sede_tariff(array $catCosts, int $enviadosCount, array $tarifaCfg): array {
    $cats = ['MARKETING', 'UTILITY', 'AUTHENTICATION', 'SERVICE'];
    $cleanBase = [];
    $totalBase = 0.0;
    foreach ($cats as $k) {
        $c = max(0.0, floatval($catCosts[$k] ?? 0.0));
        $cleanBase[$k] = $c;
        $totalBase += $c;
    }
    $tipo = strtoupper(trim((string)($tarifaCfg['tipo_tarifa'] ?? 'PORCENTAJE')));
    $valor = max(0.0, floatval($tarifaCfg['valor'] ?? 10.0));

    $factor = 1.10;
    if ($tipo === 'PORCENTAJE') {
        $factor = 1.0 + ($valor / 100.0);
    } elseif ($tipo === 'PORCENTAJE_VOLUMEN') {
        $p = $enviadosCount > 1000 ? ($valor / 2.0) : $valor;
        $factor = 1.0 + ($p / 100.0);
    }

    $cargosCat = [];
    $totalFinal = 0.0;
    if ($tipo === 'FIJA' && $enviadosCount > 0) {
        $margenFijo = $enviadosCount * $valor;
        $totalFinal = $totalBase + $margenFijo;
        $ratio = $totalBase > 0 ? ($totalFinal / $totalBase) : 1.0;
        foreach ($cats as $k) {
            $cargosCat[$k] = round($cleanBase[$k] * $ratio, 4);
        }
        if ($totalBase <= 0 && $totalFinal > 0) {
            $cargosCat['MARKETING'] = round($totalFinal, 4);
        }
    } else {
        foreach ($cats as $k) {
            $cargosCat[$k] = round($cleanBase[$k] * $factor, 4);
            $totalFinal += $cargosCat[$k];
        }
    }
    return [
        'total_base_usd'  => round($totalBase, 4),
        'total_final_usd' => round(max($totalBase, $totalFinal), 2),
        'por_categoria'   => [
            'MARKETING'      => round($cargosCat['MARKETING'] ?? 0.0, 2),
            'UTILITY'        => round($cargosCat['UTILITY'] ?? 0.0, 2),
            'AUTHENTICATION' => round($cargosCat['AUTHENTICATION'] ?? 0.0, 2),
            'SERVICE'        => round($cargosCat['SERVICE'] ?? 0.0, 2),
        ],
    ];
}

$action = trim((string)($_POST['action'] ?? ''));

if ($action === 'get_analytics') {
    $id_sede = intval($_POST['id_sede'] ?? 0);
    if (!$es_master) {
        if ($id_sede_agente <= 0) {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => 'Su usuario no posee una sede activa asignada.']);
            exit;
        }
        $id_sede = $id_sede_agente;
    }

    $fecha_desde_in = trim((string)($_POST['fecha_desde'] ?? date('Y-m-01')));
    $fecha_hasta_in = trim((string)($_POST['fecha_hasta'] ?? date('Y-m-t')));
    $fecha_desde = strtotime($fecha_desde_in) ? date('Y-m-d', strtotime($fecha_desde_in)) : date('Y-m-01');
    $fecha_hasta = strtotime($fecha_hasta_in) ? date('Y-m-d', strtotime($fecha_hasta_in)) : date('Y-m-t');

    $hoy_ymd = date('Y-m-d');
    $fecha_hasta_meta = ($fecha_hasta > $hoy_ymd) ? $hoy_ymd : $fecha_hasta;
    $start_ts = strtotime($fecha_desde . " 00:00:00");
    $end_ts   = strtotime($fecha_hasta_meta . " 23:59:59");
    if ($start_ts > $end_ts) {
        $start_ts = strtotime('-7 days', $end_ts);
    }

    $id_plantilla = preg_replace('/[^0-9A-Za-z_-]/', '', trim((string)($_POST['id_plantilla'] ?? '')));

    $session_cache_snapshot = $_SESSION ?? [];
    session_write_close();

    $con = getDbConnection();
    if (!$con) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Error de conexión a la base de datos']);
        exit;
    }

    $rowLinea = null;
    if ($id_sede > 0) {
        $stmtLin = $con->prepare("SELECT id_negocio, meta_token FROM lineas_whatsapp WHERE id_sede = ? AND id_negocio IS NOT NULL AND id_negocio != '' ORDER BY (estado = 'ACTIVO') DESC LIMIT 1");
        if ($stmtLin) {
            $stmtLin->bind_param("i", $id_sede);
            $stmtLin->execute();
            $resLin = $stmtLin->get_result();
            $rowLinea = ($resLin && $resLin->num_rows > 0) ? $resLin->fetch_assoc() : null;
            $stmtLin->close();
        }
    } else {
        $stmtLin = $con->prepare("SELECT id_negocio, meta_token FROM lineas_whatsapp WHERE id_negocio IS NOT NULL AND id_negocio != '' ORDER BY (estado = 'ACTIVO') DESC LIMIT 1");
        if ($stmtLin) {
            $stmtLin->execute();
            $resLin = $stmtLin->get_result();
            $rowLinea = ($resLin && $resLin->num_rows > 0) ? $resLin->fetch_assoc() : null;
            $stmtLin->close();
        }
    }

    if (!$rowLinea) {
        echo json_encode(['status' => 'error', 'message' => 'No hay líneas de WhatsApp configuradas para la sede seleccionada']);
        exit;
    }

    $waba_id = trim((string)($rowLinea['id_negocio'] ?? ''));
    if ($waba_id === '') {
        echo json_encode(['status' => 'error', 'message' => 'WABA ID no configurado']);
        exit;
    }

    $tokenToUse = (defined('META_GLOBAL_TOKEN') && META_GLOBAL_TOKEN !== '') ? META_GLOBAL_TOKEN : trim((string)($rowLinea['meta_token'] ?? ''));
    $fecha_hasta_mas_uno = date('Y-m-d', strtotime($fecha_hasta . ' +1 day'));

    $fields = "pricing_analytics.start($start_ts).end($end_ts).granularity(DAILY),conversation_analytics.start($start_ts).end($end_ts).granularity(DAILY),analytics.start($start_ts).end($end_ts).granularity(DAY),message_templates";
    if ($id_plantilla !== '') {
        $fields .= ",template_analytics.start($fecha_desde).end($fecha_hasta_mas_uno).granularity(DAILY).template_ids(['$id_plantilla'])";
    }

    $url = "https://graph.facebook.com/v23.0/" . rawurlencode($waba_id) . "?fields=$fields";

    $cache_key = 'waba_analytics_' . md5($url . '|sede=' . $id_sede);
    if (isset($session_cache_snapshot[$cache_key]) && (time() - ($session_cache_snapshot[$cache_key]['ts'] ?? 0) < 180)) {
        $resp = $session_cache_snapshot[$cache_key]['resp'];
    } else {
        $resp = [];
        if ($tokenToUse !== '') {
            $curl = curl_init();
            curl_setopt($curl, CURLOPT_URL, $url);
            curl_setopt($curl, CURLOPT_HTTPHEADER, ["Authorization: Bearer " . $tokenToUse, "Content-Type: application/json"]);
            curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($curl, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
            curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 4);
            curl_setopt($curl, CURLOPT_TIMEOUT, 8);
            $raw_exec = curl_exec($curl);
            $curl_err = curl_error($curl);
            curl_close($curl);

            if ($raw_exec === false && $curl_err !== '') {
                starfi_log_exception('whatsapp_analytics', 'Error cURL consultando Meta Analytics', ['detail' => $curl_err]);
            } else {
                $decoded = json_decode((string)$raw_exec, true);
                if (is_array($decoded)) {
                    $resp = $decoded;
                }
            }
        }

        $metaHasErr = is_array($resp) && array_key_exists('error', $resp);
        if (is_array($resp) && !empty($resp) && !$metaHasErr) {
            @session_start();
            foreach (array_keys($_SESSION) as $k) {
                if (strpos($k, 'waba_analytics_') === 0 && $k !== $cache_key) {
                    unset($_SESSION[$k]);
                }
            }
            $_SESSION[$cache_key] = ['ts' => time(), 'resp' => $resp];
            session_write_close();
        } elseif ($metaHasErr) {
            starfi_log_exception('whatsapp_analytics', 'Respuesta de error Meta Graph API', ['meta_code' => $resp['error']['code'] ?? null]);
            if (!$es_master) {
                $resp = [];
            }
        }
    }

    // Auditoría híbrida local con 100% mysqli_prepare()
    $local_audit = [
        'enviados'   => 0,
        'entregados' => 0,
        'leidos'     => 0,
        'recibidos'  => 0,
        'por_categoria' => [
            'MARKETING'      => 0,
            'UTILITY'        => 0,
            'AUTHENTICATION' => 0,
            'SERVICE'        => 0,
        ],
        'costo_local_por_categoria' => [
            'MARKETING'      => 0.0,
            'UTILITY'        => 0.0,
            'AUTHENTICATION' => 0.0,
            'SERVICE'        => 0.0,
        ],
        'gratuitos' => 0,
        'pagados'   => 0,
    ];

    $desde_dt = $fecha_desde . " 00:00:00";
    $hasta_dt = $fecha_hasta . " 23:59:59";

    $camp_ids_active = [];
    $has_camp_table = wa_analytics_check_exists($con, "SHOW TABLES LIKE 'campanas_difusion_destinatarios'");
    $destCols = [];
    $campCols = [];

    if ($has_camp_table) {
        $destCols = wa_analytics_table_cols($con, "SHOW COLUMNS FROM `campanas_difusion_destinatarios`");
        $campCols = wa_analytics_table_cols($con, "SHOW COLUMNS FROM `campanas_difusion`");

        $catExpr  = isset($campCols['template_category']) ? "c.template_category" : (isset($campCols['categoria_meta']) ? "c.categoria_meta" : "''");
        $dateCamp = isset($campCols['fecha_creacion']) ? "c.fecha_creacion" : "c.created_at";
        $costExpr = isset($destCols['costo_usd'])
            ? "CASE WHEN d.costo_usd > 0 THEN d.costo_usd WHEN c.costo_unitario_usd > 0 THEN c.costo_unitario_usd ELSE 0.0700 END"
            : "CASE WHEN c.costo_unitario_usd > 0 THEN c.costo_unitario_usd ELSE 0.0700 END";

        $where_camp_sede = "";
        $caTypes  = "ssss";
        $caParams = [$desde_dt, $hasta_dt, $desde_dt, $hasta_dt];
        if ($id_sede > 0) {
            if (isset($destCols['id_sede'])) {
                $where_camp_sede = " AND (d.id_sede = ? OR (d.id_sede = 0 AND c.id_sede = ?)) ";
                $caTypes   .= "ii";
                $caParams[] = $id_sede;
                $caParams[] = $id_sede;
            } else {
                $where_camp_sede = " AND c.id_sede = ? ";
                $caTypes   .= "i";
                $caParams[] = $id_sede;
            }
        }

        $q_camp_audit = "SELECT 
                            UPPER(COALESCE(NULLIF($catExpr, ''), 'MARKETING')) AS cat,
                            d.estado_envio,
                            COUNT(d.id) AS total,
                            SUM($costExpr) AS costo_sum,
                            GROUP_CONCAT(DISTINCT d.id_campana) AS camp_ids
                         FROM campanas_difusion_destinatarios d
                         LEFT JOIN campanas_difusion c ON d.id_campana = c.id
                         WHERE d.estado_envio IN ('ENVIADO', 'ENTREGADO', 'LEIDO', 'RESPONDIDO')
                           AND (
                               (d.fecha_envio >= ? AND d.fecha_envio <= ?)
                               OR (d.fecha_envio IS NULL AND $dateCamp >= ? AND $dateCamp <= ?)
                           )
                           $where_camp_sede
                         GROUP BY cat, d.estado_envio";

        $stmtCa = $con->prepare($q_camp_audit);
        if ($stmtCa) {
            $stmtCa->bind_param($caTypes, ...$caParams);
            $stmtCa->execute();
            $res_ca = $stmtCa->get_result();
            while ($res_ca && ($rca = $res_ca->fetch_assoc())) {
                $tot = intval($rca['total']);
                $cat = $rca['cat'] ?: 'MARKETING';
                $est = strtoupper($rca['estado_envio'] ?? 'ENVIADO');

                if (!empty($rca['camp_ids'])) {
                    foreach (explode(',', (string)$rca['camp_ids']) as $cid) {
                        $cid_int = intval($cid);
                        if ($cid_int > 0) {
                            $camp_ids_active[$cid_int] = $cid_int;
                        }
                    }
                }

                $local_audit['enviados'] += $tot;
                if (in_array($est, ['ENTREGADO', 'LEIDO', 'RESPONDIDO'], true)) {
                    $local_audit['entregados'] += $tot;
                }
                if (in_array($est, ['LEIDO', 'RESPONDIDO'], true)) {
                    $local_audit['leidos'] += $tot;
                }
                $local_audit['pagados'] += $tot;

                if (!isset($local_audit['por_categoria'][$cat])) {
                    $local_audit['por_categoria'][$cat] = 0;
                    $local_audit['costo_local_por_categoria'][$cat] = 0.0;
                }
                $local_audit['por_categoria'][$cat] += $tot;
                $local_audit['costo_local_por_categoria'][$cat] += floatval($rca['costo_sum']);
            }
            $stmtCa->close();
        }
    }

    // 2. Cruzar mensajes_y_eventos con mysqli_prepare()
    $audTypes  = "ss";
    $audParams = [$desde_dt, $hasta_dt];
    $where_sede = "";
    if ($id_sede > 0) {
        $where_sede = " AND c.id_linea IN (SELECT id FROM lineas_whatsapp WHERE id_sede = ?) ";
        $audTypes   .= "i";
        $audParams[] = $id_sede;
    }

    $exclude_wamid = "";
    if ($has_camp_table && !empty($camp_ids_active)) {
        $placeholders = implode(',', array_fill(0, count($camp_ids_active), '?'));
        $convCond = isset($destCols['id_conversacion'])
            ? "AND (d2.id_conversacion = m.id_conversacion OR d2.id_conversacion = 0)"
            : "";
        $exclude_wamid = " AND (
            m.origen != 'API_TRANSACCIONAL'
            OR m.id_mensaje_meta IS NULL
            OR m.id_mensaje_meta = ''
            OR NOT EXISTS (
                SELECT 1 FROM campanas_difusion_destinatarios d2 
                WHERE d2.id_campana IN ($placeholders)
                  $convCond
                  AND d2.id_mensaje_meta COLLATE utf8mb4_unicode_ci = m.id_mensaje_meta COLLATE utf8mb4_unicode_ci
            )
        ) ";
        foreach ($camp_ids_active as $cidInt) {
            $audTypes   .= "i";
            $audParams[] = intval($cidInt);
        }
    }

    $query_audit = "SELECT 
        m.origen, m.estado_envio, m.categoria_meta, m.es_pagado, COUNT(*) AS total,
        SUM(COALESCE(m.costo_meta_estimado, 0)) AS costo_est
        FROM mensajes_y_eventos m 
        JOIN conversaciones c ON m.id_conversacion = c.id 
        WHERE m.timestamp >= ? AND m.timestamp <= ? $where_sede $exclude_wamid
        GROUP BY m.origen, m.estado_envio, m.categoria_meta, m.es_pagado";

    $stmtAud = $con->prepare($query_audit);
    if ($stmtAud) {
        $stmtAud->bind_param($audTypes, ...$audParams);
        $stmtAud->execute();
        $res_audit = $stmtAud->get_result();
        while ($res_audit && ($r = $res_audit->fetch_assoc())) {
            $tot = intval($r['total']);
            if ($r['origen'] === 'CLIENTE') {
                $local_audit['recibidos'] += $tot;
            } elseif (strtoupper(trim((string)($r['estado_envio'] ?? ''))) !== 'FALLIDO') {
                $local_audit['enviados'] += $tot;
                if ($r['estado_envio'] === 'ENTREGADO' || $r['estado_envio'] === 'LEIDO') {
                    $local_audit['entregados'] += $tot;
                }
                if ($r['estado_envio'] === 'LEIDO') {
                    $local_audit['leidos'] += $tot;
                }

                $cat = strtoupper($r['categoria_meta'] ?? '');
                if (array_key_exists($cat, $local_audit['por_categoria'])) {
                    $local_audit['por_categoria'][$cat] += $tot;
                    $local_audit['costo_local_por_categoria'][$cat] += floatval($r['costo_est'] ?? 0);
                }

                if ($r['es_pagado'] == 1) {
                    $local_audit['pagados'] += $tot;
                } elseif ($r['es_pagado'] === '0' || $r['es_pagado'] === 0) {
                    $local_audit['gratuitos'] += $tot;
                }
            }
        }
        $stmtAud->close();
    }

    // Extraer costos reportados por Meta pricing_analytics (si existen) para reconciliar en servidor
    $meta_api_cost_cat = ['MARKETING' => 0.0, 'UTILITY' => 0.0, 'AUTHENTICATION' => 0.0, 'SERVICE' => 0.0];
    if (isset($resp['pricing_analytics']['data'][0]['data_points']) && is_array($resp['pricing_analytics']['data'][0]['data_points'])) {
        foreach ($resp['pricing_analytics']['data'][0]['data_points'] as $dpMeta) {
            $volDp  = floatval($dpMeta['volume'] ?? 0);
            $costDp = isset($dpMeta['cost']) ? floatval($dpMeta['cost']) : ($volDp * floatval($dpMeta['rate'] ?? 0));
            if ($costDp > 0) {
                $catDp = strtoupper((string)($dpMeta['pricing_category'] ?? ($dpMeta['conversation_category'] ?? 'MARKETING')));
                if (!isset($meta_api_cost_cat[$catDp])) {
                    $catDp = 'MARKETING';
                }
                $meta_api_cost_cat[$catDp] += $costDp;
            }
        }
    }

    $tarifa_config = ['tipo_tarifa' => 'PORCENTAJE', 'valor' => 10.00];
    if ($id_sede > 0) {
        $cfgSede = WabaBillingGuardService::getSedeBillingConfig($con, $id_sede);
        $tarifa_config = [
            'tipo_tarifa' => $cfgSede['tipo_tarifa'],
            'valor'       => $cfgSede['valor'],
        ];
        $mergedCatBase = [];
        foreach (['MARKETING', 'UTILITY', 'AUTHENTICATION', 'SERVICE'] as $ck) {
            $mergedCatBase[$ck] = max(
                floatval($meta_api_cost_cat[$ck] ?? 0.0),
                floatval($local_audit['costo_local_por_categoria'][$ck] ?? 0.0)
            );
        }
        $commercial_summary = wa_analytics_apply_sede_tariff($mergedCatBase, intval($local_audit['enviados']), $tarifa_config);
    } else {
        // Vista Global (id_sede === 0): sumar el monto comercial calculado con la tarifa REAL configurada de cada sede activa
        $totFinalGlobal = 0.0;
        $totBaseGlobal  = 0.0;
        $catFinalGlobal = ['MARKETING' => 0.0, 'UTILITY' => 0.0, 'AUTHENTICATION' => 0.0, 'SERVICE' => 0.0];

        $sedesIds = [];
        $stSedes = $con->prepare("SELECT id FROM sedes WHERE estado = 'ACTIVO' ORDER BY id ASC");
        if ($stSedes && $stSedes->execute()) {
            $rSd = $stSedes->get_result();
            while ($rSd && ($rwSd = $rSd->fetch_assoc())) {
                $sedesIds[] = intval($rwSd['id']);
            }
            $stSedes->close();
        }
        foreach ($sedesIds as $sidItem) {
            $concSede = function_exists('conciliar_consumo_sede') ? null : null;
            $cfgItem = WabaBillingGuardService::getSedeBillingConfig($con, $sidItem);
            // Calcular consumo local por categoría de esta sede en el rango
            $catBaseSede = ['MARKETING' => 0.0, 'UTILITY' => 0.0, 'AUTHENTICATION' => 0.0, 'SERVICE' => 0.0];
            $envSede = 0;

            if ($has_camp_table) {
                $catExprS  = isset($campCols['template_category']) ? "c.template_category" : (isset($campCols['categoria_meta']) ? "c.categoria_meta" : "''");
                $dateCampS = isset($campCols['fecha_creacion']) ? "c.fecha_creacion" : "c.created_at";
                $costExprS = isset($destCols['costo_usd'])
                    ? "CASE WHEN d.costo_usd > 0 THEN d.costo_usd WHEN c.costo_unitario_usd > 0 THEN c.costo_unitario_usd ELSE 0.0700 END"
                    : "CASE WHEN c.costo_unitario_usd > 0 THEN c.costo_unitario_usd ELSE 0.0700 END";
                $sedeCondS = isset($destCols['id_sede']) ? "(d.id_sede = ? OR (d.id_sede = 0 AND c.id_sede = ?))" : "c.id_sede = ?";
                $stCaS = $con->prepare(
                    "SELECT UPPER(COALESCE(NULLIF($catExprS, ''), 'MARKETING')) AS cat, COUNT(d.id) AS total, SUM($costExprS) AS costo_sum
                     FROM campanas_difusion_destinatarios d
                     LEFT JOIN campanas_difusion c ON d.id_campana = c.id
                     WHERE d.estado_envio IN ('ENVIADO', 'ENTREGADO', 'LEIDO', 'RESPONDIDO')
                       AND ((d.fecha_envio >= ? AND d.fecha_envio <= ?) OR (d.fecha_envio IS NULL AND $dateCampS >= ? AND $dateCampS <= ?))
                       AND $sedeCondS
                     GROUP BY cat"
                );
                if ($stCaS) {
                    if (isset($destCols['id_sede'])) {
                        $stCaS->bind_param("ssssii", $desde_dt, $hasta_dt, $desde_dt, $hasta_dt, $sidItem, $sidItem);
                    } else {
                        $stCaS->bind_param("ssssi", $desde_dt, $hasta_dt, $desde_dt, $hasta_dt, $sidItem);
                    }
                    $stCaS->execute();
                    $rCaS = $stCaS->get_result();
                    while ($rCaS && ($rwCaS = $rCaS->fetch_assoc())) {
                        $ckS = $rwCaS['cat'] ?: 'MARKETING';
                        if (!isset($catBaseSede[$ckS])) $ckS = 'MARKETING';
                        $envSede += intval($rwCaS['total']);
                        $catBaseSede[$ckS] += floatval($rwCaS['costo_sum']);
                    }
                    $stCaS->close();
                }
            }

            $stMs = $con->prepare(
                "SELECT UPPER(COALESCE(NULLIF(m.categoria_meta, ''), 'SERVICE')) AS cat, COUNT(*) AS total, SUM(COALESCE(m.costo_meta_estimado, 0)) AS costo_est
                 FROM mensajes_y_eventos m
                 JOIN conversaciones c ON m.id_conversacion = c.id
                 JOIN lineas_whatsapp l ON c.id_linea = l.id
                 WHERE m.timestamp >= ? AND m.timestamp <= ? AND l.id_sede = ? AND m.origen != 'CLIENTE' AND COALESCE(m.estado_envio, '') != 'FALLIDO' $exclude_wamid
                 GROUP BY cat"
            );
            if ($stMs) {
                $msTypes = "ssi";
                $msParams = [$desde_dt, $hasta_dt, $sidItem];
                if ($has_camp_table && !empty($camp_ids_active)) {
                    foreach ($camp_ids_active as $cidInt) {
                        $msTypes .= "i";
                        $msParams[] = intval($cidInt);
                    }
                }
                $stMs->bind_param($msTypes, ...$msParams);
                $stMs->execute();
                $rMs = $stMs->get_result();
                while ($rMs && ($rwMs = $rMs->fetch_assoc())) {
                    $ckM = $rwMs['cat'] ?: 'SERVICE';
                    if (!isset($catBaseSede[$ckM])) $ckM = 'SERVICE';
                    $envSede += intval($rwMs['total']);
                    $catBaseSede[$ckM] += floatval($rwMs['costo_est']);
                }
                $stMs->close();
            }

            if ($envSede > 0 || array_sum($catBaseSede) > 0) {
                $calcItem = wa_analytics_apply_sede_tariff($catBaseSede, $envSede, $cfgItem);
                $totBaseGlobal  += $calcItem['total_base_usd'];
                $totFinalGlobal += $calcItem['total_final_usd'];
                foreach ($catFinalGlobal as $ckG => $_) {
                    $catFinalGlobal[$ckG] += $calcItem['por_categoria'][$ckG];
                }
            }
        }

        // Si Meta API reportó consumo mayor al consolidado local, aplicar margen promedio/por defecto al remanente
        $metaApiTotalSum = array_sum($meta_api_cost_cat);
        if ($metaApiTotalSum > $totBaseGlobal) {
            $effFactor = $totBaseGlobal > 0 ? ($totFinalGlobal / $totBaseGlobal) : 1.10;
            foreach (['MARKETING', 'UTILITY', 'AUTHENTICATION', 'SERVICE'] as $ckG) {
                $locCat = floatval($local_audit['costo_local_por_categoria'][$ckG] ?? 0.0);
                if ($meta_api_cost_cat[$ckG] > $locCat) {
                    $delta = ($meta_api_cost_cat[$ckG] - $locCat) * $effFactor;
                    $catFinalGlobal[$ckG] += $delta;
                    $totFinalGlobal       += $delta;
                }
            }
            $totBaseGlobal = $metaApiTotalSum;
        }

        $commercial_summary = [
            'total_base_usd'  => round($totBaseGlobal, 4),
            'total_final_usd' => round($totFinalGlobal, 2),
            'por_categoria'   => [
                'MARKETING'      => round($catFinalGlobal['MARKETING'], 2),
                'UTILITY'        => round($catFinalGlobal['UTILITY'], 2),
                'AUTHENTICATION' => round($catFinalGlobal['AUTHENTICATION'], 2),
                'SERVICE'        => round($catFinalGlobal['SERVICE'], 2),
            ],
        ];
    }

    if (!$es_master) {
        unset($local_audit['costo_local_por_categoria']);
        if (is_array($resp)) {
            unset($resp['pricing_analytics']);
        }
        unset($commercial_summary['total_base_usd']);
    }

    $payloadOut = [
        'status'             => 'success',
        'is_master'          => $es_master,
        'data'               => $resp,
        'local_audit'        => $local_audit,
        'commercial_summary' => $commercial_summary,
    ];
    if ($es_master) {
        $payloadOut['tarifa_config'] = $tarifa_config;
    }

    echo json_encode($payloadOut);
    exit;
}

$con_inv = getDbConnection();
if ($con_inv) {
    registrar_auditoria(
        'whatsapp_analytics',
        'ACCION_NO_VALIDA',
        'Intento de acción no soportada en analítica WhatsApp',
        null,
        ['action' => $action],
        $con_inv,
        intval($agente['id'] ?? 0),
        $id_sede_agente > 0 ? $id_sede_agente : null
    );
    $con_inv->close();
}
echo json_encode(['status' => 'error', 'message' => 'Acción no válida']);
exit;
