<?php
// modules/waba_ordenes/back_waba_ordenes.php
// Motor Financiero y Controlador de Órdenes de Cobro WABA — STARFI CRM (QA-STD-GLOBAL-2.1)
// Blindado con finfo(FILEINFO_MIME_TYPE) <= 5 MB, bloqueo FOR UPDATE anti-duplicidad de referencias y periodos,
// 100% mysqli_prepare(), timeouts HTTP <= 8s, cero fugas SQL y auditoría formal registrar_auditoria().

@ini_set('display_errors', '0');
if (!defined('WABA_BILLING_LIB_ONLY') || WABA_BILLING_LIB_ONLY !== true) {
    header('Content-Type: application/json; charset=utf-8');
}
date_default_timezone_set('America/Caracas');

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../core/crm_sprint2_helper.php';
require_once __DIR__ . '/../../core/audit.php';
require_once __DIR__ . '/../../core/services/WabaBillingGuardService.php';

/**
 * Devuelve mapa de columnas existentes para tablas conocidas de facturación WABA
 * usando consultas SHOW COLUMNS estáticas preparadas (cero interpolación de variables).
 */
function starfi_waba_table_columns(mysqli $con, string $table, bool $forceRefresh = false): array {
    static $cache = [];
    $oid = function_exists('spl_object_id') ? spl_object_id($con) : 0;
    $key = $oid . ':' . $table;
    if (!$forceRefresh && isset($cache[$key])) {
        return $cache[$key];
    }

    $staticShowQueries = [
        'waba_ordenes_cobro'              => "SHOW COLUMNS FROM `waba_ordenes_cobro`",
        'waba_ordenes_detalles'           => "SHOW COLUMNS FROM `waba_ordenes_detalles`",
        'waba_ordenes_pagos'              => "SHOW COLUMNS FROM `waba_ordenes_pagos`",
        'waba_ordenes_pagos_items'        => "SHOW COLUMNS FROM `waba_ordenes_pagos_items`",
        'waba_tasas_bcv'                  => "SHOW COLUMNS FROM `waba_tasas_bcv`",
        'waba_tarifas_sede'               => "SHOW COLUMNS FROM `waba_tarifas_sede`",
        'sedes'                           => "SHOW COLUMNS FROM `sedes`",
        'lineas_whatsapp'                 => "SHOW COLUMNS FROM `lineas_whatsapp`",
        'campanas_difusion'               => "SHOW COLUMNS FROM `campanas_difusion`",
        'campanas_difusion_destinatarios' => "SHOW COLUMNS FROM `campanas_difusion_destinatarios`",
        'campanas_cuotas_sede'            => "SHOW COLUMNS FROM `campanas_cuotas_sede`",
        'mensajes_y_eventos'              => "SHOW COLUMNS FROM `mensajes_y_eventos`",
        'conversaciones'                  => "SHOW COLUMNS FROM `conversaciones`",
    ];

    if (!isset($staticShowQueries[$table])) {
        return [];
    }

    $cols = [];
    $stmtShow = @$con->prepare($staticShowQueries[$table]);
    if ($stmtShow && $stmtShow->execute()) {
        $res = $stmtShow->get_result();
        while ($res && ($row = $res->fetch_assoc())) {
            if (!empty($row['Field'])) {
                $cols[$row['Field']] = $row;
            }
        }
        $stmtShow->close();
    }
    $cache[$key] = $cols;
    return $cols;
}

function starfi_waba_has_column(mysqli $con, string $table, string $column): bool {
    $cols = starfi_waba_table_columns($con, $table);
    return isset($cols[$column]);
}

function starfi_waba_table_exists(mysqli $con, string $table): bool {
    $staticChecks = [
        'campanas_cuotas_sede'            => "SHOW TABLES LIKE 'campanas_cuotas_sede'",
        'campanas_difusion_destinatarios' => "SHOW TABLES LIKE 'campanas_difusion_destinatarios'",
        'campanas_difusion'               => "SHOW TABLES LIKE 'campanas_difusion'",
        'cola_correos'                    => "SHOW TABLES LIKE 'cola_correos'",
        'mensajes_y_eventos'              => "SHOW TABLES LIKE 'mensajes_y_eventos'",
        'conversaciones'                  => "SHOW TABLES LIKE 'conversaciones'",
    ];
    if (!isset($staticChecks[$table])) {
        return false;
    }
    $stmtChk = @$con->prepare($staticChecks[$table]);
    if (!$stmtChk || !$stmtChk->execute()) {
        return false;
    }
    $res = $stmtChk->get_result();
    $exists = ($res && $res->num_rows > 0);
    $stmtChk->close();
    return $exists;
}

/**
 * Construye la URL autenticada de visualización/descarga de comprobante WABA vía ver_documento.php.
 */
function starfi_waba_receipt_secure_url(?string $storedPath): ?string {
    $clean = trim((string)$storedPath);
    if ($clean === '') {
        return null;
    }
    $base = basename(str_replace('\\', '/', $clean));
    if ($base === '' || $base === '.' || $base === '..') {
        return null;
    }
    return '../../ver_documento.php?tipo=comprobante_waba&file=' . rawurlencode($base);
}

/**
 * [CHK-SEC-07] Validación estricta de comprobante WABA:
 * - Tamaño > 0 y <= 5 MB (5 * 1024 * 1024 bytes)
 * - MIME real verificado con finfo(FILEINFO_MIME_TYPE)
 * - Extensión derivada exclusivamente del mapa MIME permitido (jamás del nombre original del cliente)
 */
function starfi_validate_waba_receipt_file(string $filePath, int $fileSize): array {
    $maxBytes = 5 * 1024 * 1024;
    if ($fileSize <= 0) {
        return [
            'ok'      => false,
            'mime'    => '',
            'ext'     => '',
            'message' => 'El archivo del comprobante está vacío o es inválido.',
        ];
    }
    if ($fileSize > $maxBytes) {
        return [
            'ok'      => false,
            'mime'    => '',
            'ext'     => '',
            'message' => 'El comprobante supera el tamaño máximo permitido de 5 MB.',
        ];
    }
    if ($filePath === '' || !is_file($filePath)) {
        return [
            'ok'      => false,
            'mime'    => '',
            'ext'     => '',
            'message' => 'No se pudo acceder al archivo temporal del comprobante.',
        ];
    }

    $allowedMimes = [
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png',
        'image/webp'      => 'webp',
        'application/pdf' => 'pdf',
    ];

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $detected = @$finfo->file($filePath);
    if ($detected === false) {
        return [
            'ok'      => false,
            'mime'    => '',
            'ext'     => '',
            'message' => 'No se pudo inspeccionar el contenido binario del comprobante.',
        ];
    }
    $realMime = strtolower(trim((string)$detected));

    if (!isset($allowedMimes[$realMime])) {
        return [
            'ok'      => false,
            'mime'    => $realMime,
            'ext'     => '',
            'message' => 'Formato real de archivo no permitido por seguridad. Adjunte únicamente JPG, PNG, WEBP o PDF válido (máx. 5 MB).',
        ];
    }

    return [
        'ok'      => true,
        'mime'    => $realMime,
        'ext'     => $allowedMimes[$realMime],
        'message' => 'Comprobante válido.',
    ];
}

/**
 * [CHK-SEC-09] Verificación transaccional con bloqueo pesimista (FOR UPDATE) contra duplicidad
 * de referencias de pago tanto en `waba_ordenes_pagos` (REPORTADO, EN_REVISION, VERIFICADO)
 * como en `waba_ordenes_cobro` (EN_REVISION, PAGADO), excluyendo Efectivo y permitiendo
 * subsanar intentos previamente marcados como OBSERVADO_RECHAZADO.
 */
function starfi_check_duplicate_waba_reference(
    mysqli $con,
    int $idOrden,
    string $metodoPago,
    string $referenciaPago,
    int $excludePagoId = 0,
    array $excludeOrderIds = []
): ?array {
    $metodoClean = trim($metodoPago);
    $refClean    = trim($referenciaPago);

    if ($metodoClean === '' || $refClean === '' || strcasecmp($metodoClean, 'Efectivo') === 0) {
        return null;
    }

    if ($idOrden > 0 && !in_array($idOrden, $excludeOrderIds, true)) {
        $excludeOrderIds[] = $idOrden;
    }

    // 1. Verificar en la tabla transaccional waba_ordenes_pagos con candado FOR UPDATE
    $colsPagos = starfi_waba_table_columns($con, 'waba_ordenes_pagos');
    if (!empty($colsPagos)) {
        $sqlPag = "SELECT id, codigo_pago, id_orden_principal, estado
                   FROM waba_ordenes_pagos
                   WHERE id != ?
                     AND estado IN ('REPORTADO', 'EN_REVISION', 'VERIFICADO')
                     AND UPPER(TRIM(metodo_pago)) = UPPER(TRIM(?))
                     AND UPPER(TRIM(referencia_pago)) = UPPER(TRIM(?))
                   LIMIT 1 FOR UPDATE";
        $stPag = $con->prepare($sqlPag);
        if (!$stPag) {
            starfi_log_exception('waba_ordenes', 'No se pudo preparar validación anti-duplicidad en waba_ordenes_pagos', ['errno' => $con->errno]);
            throw new RuntimeException('Error interno al validar unicidad de referencia en pagos.');
        }
        $stPag->bind_param("iss", $excludePagoId, $metodoClean, $refClean);
        if (!$stPag->execute()) {
            $errno = $stPag->errno;
            $stPag->close();
            starfi_log_exception('waba_ordenes', 'Error ejecutando validación anti-duplicidad en waba_ordenes_pagos', ['errno' => $errno]);
            throw new RuntimeException('Error interno al consultar referencias de pago.');
        }
        $resPag = $stPag->get_result();
        $dupPag = ($resPag && $resPag->num_rows > 0) ? $resPag->fetch_assoc() : null;
        $stPag->close();

        if ($dupPag) {
            $ordPrincipal = intval($dupPag['id_orden_principal'] ?? 0);
            if ($excludePagoId <= 0 && count($excludeOrderIds) === 1 && $ordPrincipal > 0 && $ordPrincipal === intval($excludeOrderIds[0])) {
                // Mismo registro 1:1 en edición antes de verificación final
            } else {
                return [
                    'id'           => $ordPrincipal > 0 ? $ordPrincipal : intval($dupPag['id']),
                    'id_pago'      => intval($dupPag['id']),
                    'codigo_orden' => !empty($dupPag['codigo_pago']) ? $dupPag['codigo_pago'] : ('PAG-' . intval($dupPag['id'])),
                    'codigo_pago'  => $dupPag['codigo_pago'] ?? null,
                ];
            }
        }
    }

    // 2. Verificar también contra órdenes activas legacy en waba_ordenes_cobro con candado FOR UPDATE
    $hasCodigo = starfi_waba_has_column($con, 'waba_ordenes_cobro', 'codigo_orden');
    $sql = $hasCodigo
        ? "SELECT id, codigo_orden FROM waba_ordenes_cobro WHERE id != ? AND estado IN ('EN_REVISION', 'PAGADO') AND UPPER(TRIM(metodo_pago)) = UPPER(TRIM(?)) AND UPPER(TRIM(referencia_pago)) = UPPER(TRIM(?)) LIMIT 5 FOR UPDATE"
        : "SELECT id, CONCAT('NC-', id) AS codigo_orden FROM waba_ordenes_cobro WHERE id != ? AND estado IN ('EN_REVISION', 'PAGADO') AND UPPER(TRIM(metodo_pago)) = UPPER(TRIM(?)) AND UPPER(TRIM(referencia_pago)) = UPPER(TRIM(?)) LIMIT 5 FOR UPDATE";

    $stmt = $con->prepare($sql);
    if (!$stmt) {
        starfi_log_exception('waba_ordenes', 'No se pudo preparar validación anti-duplicidad de referencia', ['errno' => $con->errno]);
        throw new RuntimeException('Error interno al validar unicidad de la referencia de pago.');
    }
    $stmt->bind_param("iss", $idOrden, $metodoClean, $refClean);
    if (!$stmt->execute()) {
        $errno = $stmt->errno;
        $stmt->close();
        starfi_log_exception('waba_ordenes', 'Error ejecutando validación anti-duplicidad de referencia', ['errno' => $errno]);
        throw new RuntimeException('Error interno al consultar referencias de pago.');
    }
    $res = $stmt->get_result();
    $dup = null;
    while ($res && ($rowCand = $res->fetch_assoc())) {
        $cid = intval($rowCand['id'] ?? 0);
        if (!in_array($cid, $excludeOrderIds, true)) {
            $dup = $rowCand;
            break;
        }
    }
    $stmt->close();

    return $dup ?: null;
}

/**
 * Resuelve en servidor la Tasa Oficial BCV (USD -> VES) siguiendo el protocolo VES-First y CHK-FIS-02.
 * Orden de resolución:
 * 1) Override oficial manual vigente del día actual en `starfi_crm.waba_tasas_bcv` (fecha_valor = CURDATE() AND es_manual = 1).
 * 2) Comparación objetiva de `fecha_valor` MÁS RECIENTE entre TODAS las fuentes locales disponibles:
 *    - `starfi_caja.tasa_conversion` (`BCV_STARFI_CAJA`, prioridad 1 ante empate de fecha)
 *    - `starfi.thor_tasas` (`BCV_STARFI_CORE`, prioridad 2 ante empate de fecha)
 *    - `starfi_crm.waba_tasas_bcv` histórico (`BCV_MANUAL_MASTER`, prioridad 3 ante empate de fecha)
 *    - `starfi_thor.thor_tasas` (`BCV_STARFI_THOR`, prioridad 4 ante empate de fecha)
 */
function starfi_get_waba_bcv_rate(mysqli $con): array {
    $hoy = date('Y-m-d');
    $colsTasa = starfi_waba_table_columns($con, 'waba_tasas_bcv');

    if (!empty($colsTasa)) {
        $stMan = @$con->prepare("SELECT tasa_usd_ves, tasa_eur_ves, fecha_valor, fuente FROM waba_tasas_bcv WHERE fecha_valor = ? AND es_manual = 1 AND tasa_usd_ves > 0 LIMIT 1");
        if ($stMan) {
            $stMan->bind_param("s", $hoy);
            if (@$stMan->execute()) {
                $rM = $stMan->get_result();
                if ($rM && ($rowM = $rM->fetch_assoc())) {
                    $stMan->close();
                    return [
                        'tasa_bcv'    => round(floatval($rowM['tasa_usd_ves']), 4),
                        'tasa_eur'    => ($rowM['tasa_eur_ves'] !== null && floatval($rowM['tasa_eur_ves']) > 0) ? round(floatval($rowM['tasa_eur_ves']), 4) : null,
                        'fecha_valor' => substr((string)$rowM['fecha_valor'], 0, 10) ?: $hoy,
                        'fuente'      => (string)($rowM['fuente'] ?: 'BCV_MANUAL_MASTER'),
                    ];
                }
            }
            $stMan->close();
        }
    }

    $candidates = [];
    $candidateSources = [
        [
            'fuente'   => 'BCV_STARFI_CAJA',
            'priority' => 1,
            'sql'      => "SELECT tc.tasa AS tasa_usd, NULL AS tasa_eur, tc.fecha AS fecha_valor FROM `starfi_caja`.`tasa_conversion` tc INNER JOIN `starfi_caja`.`cat_moneda` cm ON cm.id = tc.id_moneda WHERE UPPER(TRIM(cm.codigo)) IN ('USD', 'DOLAR') AND tc.tasa > 0 ORDER BY tc.fecha DESC, tc.id DESC LIMIT 1",
        ],
        [
            'fuente'   => 'BCV_STARFI_CORE',
            'priority' => 2,
            'sql'      => "SELECT tasa_dolar AS tasa_usd, tasa_euro AS tasa_eur, fecha_valor FROM `starfi`.`thor_tasas` WHERE tasa_dolar > 0 ORDER BY fecha_valor DESC, id DESC LIMIT 1",
        ],
        [
            'fuente'   => 'BCV_STARFI_THOR',
            'priority' => 4,
            'sql'      => "SELECT tasa_dolar AS tasa_usd, tasa_euro AS tasa_eur, fecha_valor FROM `starfi_thor`.`thor_tasas` WHERE tasa_dolar > 0 ORDER BY fecha_valor DESC, id DESC LIMIT 1",
        ],
    ];

    foreach ($candidateSources as $srcCfg) {
        $stExt = @$con->prepare($srcCfg['sql']);
        if ($stExt) {
            if (@$stExt->execute()) {
                $rExt = $stExt->get_result();
                if ($rExt && ($rowExt = $rExt->fetch_assoc())) {
                    $tUsd = round(floatval($rowExt['tasa_usd'] ?? 0), 4);
                    $tEur = ($rowExt['tasa_eur'] !== null && floatval($rowExt['tasa_eur']) > 0) ? round(floatval($rowExt['tasa_eur']), 4) : null;
                    $fRaw = substr(trim((string)($rowExt['fecha_valor'] ?? '')), 0, 10);
                    $fVal = (preg_match('/^\d{4}-\d{2}-\d{2}$/', $fRaw)) ? $fRaw : '1970-01-01';
                    if ($tUsd > 0) {
                        $candidates[] = [
                            'tasa_bcv'    => $tUsd,
                            'tasa_eur'    => $tEur,
                            'fecha_valor' => $fVal,
                            'fuente'      => $srcCfg['fuente'],
                            'priority'    => $srcCfg['priority'],
                        ];
                    }
                }
            }
            @$stExt->close();
        }
    }

    if (!empty($colsTasa)) {
        $stLoc = @$con->prepare("SELECT tasa_usd_ves, tasa_eur_ves, fecha_valor, fuente FROM waba_tasas_bcv WHERE tasa_usd_ves > 0 ORDER BY fecha_valor DESC, id DESC LIMIT 1");
        if ($stLoc) {
            if (@$stLoc->execute()) {
                $rL = $stLoc->get_result();
                if ($rL && ($rowL = $rL->fetch_assoc())) {
                    $tUsdL = round(floatval($rowL['tasa_usd_ves']), 4);
                    $tEurL = ($rowL['tasa_eur_ves'] !== null && floatval($rowL['tasa_eur_ves']) > 0) ? round(floatval($rowL['tasa_eur_ves']), 4) : null;
                    $fRawL = substr(trim((string)($rowL['fecha_valor'] ?? '')), 0, 10);
                    $fValL = (preg_match('/^\d{4}-\d{2}-\d{2}$/', $fRawL)) ? $fRawL : '1970-01-01';
                    if ($tUsdL > 0) {
                        $candidates[] = [
                            'tasa_bcv'    => $tUsdL,
                            'tasa_eur'    => $tEurL,
                            'fecha_valor' => $fValL,
                            'fuente'      => (string)($rowL['fuente'] ?: 'BCV_MANUAL_MASTER'),
                            'priority'    => 3,
                        ];
                    }
                }
            }
            $stLoc->close();
        }
    }

    if (!empty($candidates)) {
        usort($candidates, static function (array $a, array $b): int {
            $cmpDate = strcmp($b['fecha_valor'], $a['fecha_valor']);
            if ($cmpDate !== 0) {
                return $cmpDate;
            }
            return ($a['priority'] <=> $b['priority']);
        });

        $best = $candidates[0];
        if ($best['tasa_eur'] === null) {
            foreach ($candidates as $cEur) {
                if ($cEur['tasa_eur'] !== null && $cEur['fecha_valor'] === $best['fecha_valor']) {
                    $best['tasa_eur'] = $cEur['tasa_eur'];
                    break;
                }
            }
        }
        return [
            'tasa_bcv'    => $best['tasa_bcv'],
            'tasa_eur'    => $best['tasa_eur'],
            'fecha_valor' => $best['fecha_valor'] !== '1970-01-01' ? $best['fecha_valor'] : $hoy,
            'fuente'      => $best['fuente'],
        ];
    }

    return [
        'tasa_bcv'    => 1.0000,
        'tasa_eur'    => null,
        'fecha_valor' => $hoy,
        'fuente'      => 'BCV_REFERENCIAL_LOCAL',
    ];
}

/**
 * Convierte texto de monto en Bolívares (ej. "1.450,50 Bs" o "1450.50") a float limpio con 2 decimales.
 */
function starfi_parse_ves_amount($raw): ?float {
    $str = trim((string)$raw);
    if ($str === '') {
        return null;
    }
    $clean = preg_replace('/[^0-9.,-]/', '', $str);
    if ($clean === '' || $clean === '-') {
        return null;
    }
    $lastComma = strrpos($clean, ',');
    $lastDot   = strrpos($clean, '.');
    if ($lastComma !== false && $lastDot !== false) {
        if ($lastComma > $lastDot) {
            $clean = str_replace('.', '', $clean);
            $clean = str_replace(',', '.', $clean);
        } else {
            $clean = str_replace(',', '', $clean);
        }
    } elseif ($lastComma !== false) {
        $clean = str_replace(',', '.', $clean);
    }
    if (!is_numeric($clean)) {
        return null;
    }
    $val = round(floatval($clean), 2);
    return $val >= 0 ? $val : null;
}

/**
 * Protocolo Fiscal "VES-First" (docs/CUADRE_FISCAL_VES_FIRST.md):
 * Calcula el monto en Bolívares redondeando a 2 decimales CADA factura/ítem individual
 * y obtiene el total en Bs como la suma exacta de los renglones en Bs (cero desfase de céntimos).
 */
function starfi_compute_ves_first_items(array $items, float $tasaBcv): array {
    $tasa = round(max(0.0001, $tasaBcv), 4);
    $normalizedItems = [];
    $totalUsd = 0.00;
    $totalVes = 0.00;

    foreach ($items as $it) {
        $montoOrdenUsd   = round(max(0.0, floatval($it['monto_orden_usd'] ?? 0)), 2);
        $montoAplicadoUsd = round(max(0.0, floatval($it['monto_aplicado_usd'] ?? 0)), 2);
        $montoAplicadoVes = round($montoAplicadoUsd * $tasa, 2);

        $totalUsd = round($totalUsd + $montoAplicadoUsd, 2);
        $totalVes = round($totalVes + $montoAplicadoVes, 2);

        $normalizedItems[] = [
            'id_orden'           => intval($it['id_orden'] ?? 0),
            'codigo_orden'       => (string)($it['codigo_orden'] ?? ''),
            'fecha_desde'        => (string)($it['fecha_desde'] ?? ''),
            'fecha_hasta'        => (string)($it['fecha_hasta'] ?? ''),
            'monto_orden_usd'    => $montoOrdenUsd,
            'monto_aplicado_usd' => $montoAplicadoUsd,
            'tasa_bcv'           => $tasa,
            'monto_aplicado_ves' => $montoAplicadoVes,
        ];
    }

    return [
        'tasa_bcv'              => $tasa,
        'monto_total_usd'       => $totalUsd,
        'monto_equivalente_ves' => $totalVes,
        'items'                 => $normalizedItems,
    ];
}

/**
 * Auto-migración defensiva e idempotente para garantizar columnas de pagos y trazabilidad.
 * Respeta starfi_tx_is_active($con) para jamás disparar DDL implícito dentro de transacciones activas.
 */
function ensureWabaBillingSchema($con) {
    if (!($con instanceof mysqli)) {
        return;
    }
    if (function_exists('starfi_tx_is_active') && starfi_tx_is_active($con)) {
        return;
    }
    if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['waba_schema_v6_ready'])) {
        return;
    }

    $dbHash = function_exists('starfi_db_schema_hash') ? starfi_db_schema_hash($con) : 'default';
    if (function_exists('starfi_ensure_sprint2_schema')) {
        starfi_ensure_sprint2_schema($con);
    }
    $flag = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'starfi_waba_schema_v6_' . $dbHash . '.flag';
    if (@file_exists($flag) && (time() - @filemtime($flag)) < 86400) {
        $colsChk    = starfi_waba_table_columns($con, 'waba_ordenes_cobro');
        $colsPagChk = starfi_waba_table_columns($con, 'waba_ordenes_pagos');
        $colsItmChk = starfi_waba_table_columns($con, 'waba_ordenes_pagos_items');
        $colsBcvChk = starfi_waba_table_columns($con, 'waba_tasas_bcv');
        if (
            isset($colsChk['comprobante_ruta'], $colsChk['codigo_orden'], $colsChk['fecha_vencimiento'], $colsChk['monto_abonado_usd'], $colsChk['ultimo_pago_id']) &&
            isset($colsPagChk['codigo_pago'], $colsPagChk['id_pago_origen'], $colsPagChk['tasa_bcv'], $colsPagChk['motivo_observacion']) &&
            isset($colsItmChk['id_pago'], $colsItmChk['monto_aplicado_ves']) &&
            isset($colsBcvChk['tasa_usd_ves'])
        ) {
            if (session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION['waba_schema_v6_ready'] = true;
            }
            return;
        }
    }

    WabaBillingGuardService::ensureSchema($con);

    $colsOrd = starfi_waba_table_columns($con, 'waba_ordenes_cobro', true);
    if (isset($colsOrd['estado'])) {
        $typeLower = strtolower((string)($colsOrd['estado']['Type'] ?? ''));
        if (strpos($typeLower, 'enum') !== false && (strpos($typeLower, 'en_revision') === false || strpos($typeLower, 'fusionado') === false)) {
            $stModEst = @$con->prepare("ALTER TABLE `waba_ordenes_cobro` MODIFY COLUMN `estado` VARCHAR(30) NOT NULL DEFAULT 'PENDIENTE'");
            if ($stModEst) { @$stModEst->execute(); $stModEst->close(); }
        }
    }

    $alterOrdenes = [
        'codigo_orden'         => "ALTER TABLE `waba_ordenes_cobro` ADD COLUMN `codigo_orden` VARCHAR(50) DEFAULT NULL AFTER `id`",
        'mensajes_totales'     => "ALTER TABLE `waba_ordenes_cobro` ADD COLUMN `mensajes_totales` INT NOT NULL DEFAULT 0",
        'costo_meta'           => "ALTER TABLE `waba_ordenes_cobro` ADD COLUMN `costo_meta` DECIMAL(12,4) NOT NULL DEFAULT 0.0000",
        'margen_ganancia'      => "ALTER TABLE `waba_ordenes_cobro` ADD COLUMN `margen_ganancia` DECIMAL(12,4) NOT NULL DEFAULT 0.0000",
        'monto_total'          => "ALTER TABLE `waba_ordenes_cobro` ADD COLUMN `monto_total` DECIMAL(12,4) NOT NULL DEFAULT 0.0000",
        'metodo_pago'          => "ALTER TABLE `waba_ordenes_cobro` ADD COLUMN `metodo_pago` VARCHAR(80) DEFAULT NULL",
        'referencia_pago'      => "ALTER TABLE `waba_ordenes_cobro` ADD COLUMN `referencia_pago` VARCHAR(120) DEFAULT NULL",
        'fecha_pago'           => "ALTER TABLE `waba_ordenes_cobro` ADD COLUMN `fecha_pago` DATETIME DEFAULT NULL",
        'notas_pago'           => "ALTER TABLE `waba_ordenes_cobro` ADD COLUMN `notas_pago` TEXT DEFAULT NULL",
        'comprobante_ruta'     => "ALTER TABLE `waba_ordenes_cobro` ADD COLUMN `comprobante_ruta` VARCHAR(500) DEFAULT NULL",
        'comprobante_path'     => "ALTER TABLE `waba_ordenes_cobro` ADD COLUMN `comprobante_path` VARCHAR(255) DEFAULT NULL",
        'reportado_por'        => "ALTER TABLE `waba_ordenes_cobro` ADD COLUMN `reportado_por` INT DEFAULT NULL",
        'verificado_por'       => "ALTER TABLE `waba_ordenes_cobro` ADD COLUMN `verificado_por` INT DEFAULT NULL",
        'fecha_verificacion'   => "ALTER TABLE `waba_ordenes_cobro` ADD COLUMN `fecha_verificacion` DATETIME DEFAULT NULL",
        'notificacion_enviada'     => "ALTER TABLE `waba_ordenes_cobro` ADD COLUMN `notificacion_enviada` INT NOT NULL DEFAULT 0",
        'orden_padre_id'           => "ALTER TABLE `waba_ordenes_cobro` ADD COLUMN `orden_padre_id` INT DEFAULT NULL",
        'fecha_emision'            => "ALTER TABLE `waba_ordenes_cobro` ADD COLUMN `fecha_emision` DATE DEFAULT NULL",
        'fecha_vencimiento'        => "ALTER TABLE `waba_ordenes_cobro` ADD COLUMN `fecha_vencimiento` DATE DEFAULT NULL",
        'tipo_corte'               => "ALTER TABLE `waba_ordenes_cobro` ADD COLUMN `tipo_corte` VARCHAR(30) DEFAULT 'MANUAL'",
        'aviso_por_vencer_enviado' => "ALTER TABLE `waba_ordenes_cobro` ADD COLUMN `aviso_por_vencer_enviado` TINYINT(1) NOT NULL DEFAULT 0",
        'fecha_aviso_por_vencer'   => "ALTER TABLE `waba_ordenes_cobro` ADD COLUMN `fecha_aviso_por_vencer` DATETIME DEFAULT NULL",
        'monto_abonado_usd'        => "ALTER TABLE `waba_ordenes_cobro` ADD COLUMN `monto_abonado_usd` DECIMAL(12,2) NOT NULL DEFAULT 0.00",
        'ultimo_pago_id'           => "ALTER TABLE `waba_ordenes_cobro` ADD COLUMN `ultimo_pago_id` INT DEFAULT NULL",
    ];
    foreach ($alterOrdenes as $colName => $sqlAlter) {
        if (!empty($colsOrd) && !isset($colsOrd[$colName])) {
            $stAlt = @$con->prepare($sqlAlter);
            if ($stAlt) { @$stAlt->execute(); $stAlt->close(); }
        }
    }

    $colsDet = starfi_waba_table_columns($con, 'waba_ordenes_detalles', true);
    $alterDetalles = [
        'categoria'          => "ALTER TABLE `waba_ordenes_detalles` ADD COLUMN `categoria` VARCHAR(50) DEFAULT 'MARKETING'",
        'costo_base'         => "ALTER TABLE `waba_ordenes_detalles` ADD COLUMN `costo_base` DECIMAL(12,4) NOT NULL DEFAULT 0.0000",
        'mensajes_gratuitos' => "ALTER TABLE `waba_ordenes_detalles` ADD COLUMN `mensajes_gratuitos` INT NOT NULL DEFAULT 0",
        'mensajes_pagados'   => "ALTER TABLE `waba_ordenes_detalles` ADD COLUMN `mensajes_pagados` INT NOT NULL DEFAULT 0",
    ];
    foreach ($alterDetalles as $colName => $sqlAlter) {
        if (!empty($colsDet) && !isset($colsDet[$colName])) {
            $stAlt = @$con->prepare($sqlAlter);
            if ($stAlt) { @$stAlt->execute(); $stAlt->close(); }
        }
    }

    $colsTar = starfi_waba_table_columns($con, 'waba_tarifas_sede', true);
    $alterTarifas = [
        'tipo_tarifa'         => "ALTER TABLE `waba_tarifas_sede` ADD COLUMN `tipo_tarifa` VARCHAR(40) NOT NULL DEFAULT 'PORCENTAJE'",
        'valor'               => "ALTER TABLE `waba_tarifas_sede` ADD COLUMN `valor` DECIMAL(10,4) NOT NULL DEFAULT 10.0000",
        'notas_negociacion'   => "ALTER TABLE `waba_tarifas_sede` ADD COLUMN `notas_negociacion` TEXT DEFAULT NULL",
        'limite_facturacion'  => "ALTER TABLE `waba_tarifas_sede` ADD COLUMN `limite_facturacion` DECIMAL(12,2) NOT NULL DEFAULT 0.00",
        'ciclo_corte'         => "ALTER TABLE `waba_tarifas_sede` ADD COLUMN `ciclo_corte` VARCHAR(20) NOT NULL DEFAULT 'MENSUAL'",
        'dia_corte'           => "ALTER TABLE `waba_tarifas_sede` ADD COLUMN `dia_corte` INT NOT NULL DEFAULT 1",
        'dias_gracia'         => "ALTER TABLE `waba_tarifas_sede` ADD COLUMN `dias_gracia` INT NOT NULL DEFAULT 5",
        'dias_aviso_previo'   => "ALTER TABLE `waba_tarifas_sede` ADD COLUMN `dias_aviso_previo` INT NOT NULL DEFAULT 2",
        'bloqueo_mora_activo' => "ALTER TABLE `waba_tarifas_sede` ADD COLUMN `bloqueo_mora_activo` TINYINT(1) NOT NULL DEFAULT 1",
    ];
    foreach ($alterTarifas as $colName => $sqlAlter) {
        if (!empty($colsTar) && !isset($colsTar[$colName])) {
            $stAlt = @$con->prepare($sqlAlter);
            if ($stAlt) { @$stAlt->execute(); $stAlt->close(); }
        }
    }

    $colsSede = starfi_waba_table_columns($con, 'sedes', true);
    $alterSedes = [
        'gerente_nombre'          => "ALTER TABLE `sedes` ADD COLUMN `gerente_nombre` VARCHAR(150) DEFAULT NULL",
        'gerente_telefono'        => "ALTER TABLE `sedes` ADD COLUMN `gerente_telefono` VARCHAR(50) DEFAULT NULL",
        'gerente_email'           => "ALTER TABLE `sedes` ADD COLUMN `gerente_email` VARCHAR(150) DEFAULT NULL",
        'pref_not_cobro'          => "ALTER TABLE `sedes` ADD COLUMN `pref_not_cobro` VARCHAR(30) DEFAULT 'WHATSAPP'",
        'estado_facturacion_waba' => "ALTER TABLE `sedes` ADD COLUMN `estado_facturacion_waba` VARCHAR(30) NOT NULL DEFAULT 'AL_DIA'",
        'motivo_suspension_waba'  => "ALTER TABLE `sedes` ADD COLUMN `motivo_suspension_waba` VARCHAR(255) DEFAULT NULL",
        'fecha_suspension_waba'   => "ALTER TABLE `sedes` ADD COLUMN `fecha_suspension_waba` DATETIME DEFAULT NULL",
        'ultima_alerta_pago_meta' => "ALTER TABLE `sedes` ADD COLUMN `ultima_alerta_pago_meta` DATETIME DEFAULT NULL",
    ];
    foreach ($alterSedes as $colName => $sqlAlter) {
        if (!empty($colsSede) && !isset($colsSede[$colName])) {
            $stAlt = @$con->prepare($sqlAlter);
            if ($stAlt) { @$stAlt->execute(); $stAlt->close(); }
        }
    }

    // Tablas transaccionales OT 2/5: waba_tasas_bcv, waba_ordenes_pagos y waba_ordenes_pagos_items
    $ddlBcv = "CREATE TABLE IF NOT EXISTS `waba_tasas_bcv` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `fecha_valor` DATE NOT NULL,
        `tasa_usd_ves` DECIMAL(14,4) NOT NULL DEFAULT 1.0000,
        `tasa_eur_ves` DECIMAL(14,4) DEFAULT NULL,
        `fuente` VARCHAR(60) NOT NULL DEFAULT 'BCV_OFICIAL',
        `es_manual` TINYINT(1) NOT NULL DEFAULT 0,
        `registrado_por` INT DEFAULT NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY `uk_waba_tasa_fecha` (`fecha_valor`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    $stDdlBcv = @$con->prepare($ddlBcv);
    if ($stDdlBcv) { @$stDdlBcv->execute(); $stDdlBcv->close(); }

    $ddlPagos = "CREATE TABLE IF NOT EXISTS `waba_ordenes_pagos` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `codigo_pago` VARCHAR(50) NOT NULL,
        `id_sede` INT NOT NULL,
        `id_orden_principal` INT DEFAULT NULL,
        `id_pago_origen` INT DEFAULT NULL,
        `subsanado_por_pago_id` INT DEFAULT NULL,
        `intento_nro` INT NOT NULL DEFAULT 1,
        `es_consolidado` TINYINT(1) NOT NULL DEFAULT 0,
        `cantidad_ordenes` INT NOT NULL DEFAULT 1,
        `metodo_pago` VARCHAR(80) NOT NULL,
        `referencia_pago` VARCHAR(120) NOT NULL,
        `banco_emisor` VARCHAR(120) DEFAULT NULL,
        `titular_emisor` VARCHAR(180) DEFAULT NULL,
        `telefono_emisor` VARCHAR(80) DEFAULT NULL,
        `fecha_pago` DATETIME NOT NULL,
        `tasa_bcv` DECIMAL(14,4) NOT NULL DEFAULT 1.0000,
        `fuente_tasa` VARCHAR(60) NOT NULL DEFAULT 'BCV_OFICIAL',
        `monto_total_usd` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        `monto_equivalente_ves` DECIMAL(16,2) NOT NULL DEFAULT 0.00,
        `monto_declarado_ves` DECIMAL(16,2) DEFAULT NULL,
        `comprobante_ruta` VARCHAR(500) DEFAULT NULL,
        `comprobante_mime` VARCHAR(80) DEFAULT NULL,
        `comprobante_tamano` INT DEFAULT NULL,
        `notas_reporte` TEXT DEFAULT NULL,
        `estado` VARCHAR(30) NOT NULL DEFAULT 'REPORTADO',
        `motivo_observacion` TEXT DEFAULT NULL,
        `notas_verificacion` TEXT DEFAULT NULL,
        `reportado_por` INT DEFAULT NULL,
        `verificado_por` INT DEFAULT NULL,
        `fecha_verificacion` DATETIME DEFAULT NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY `uk_waba_codigo_pago` (`codigo_pago`),
        INDEX `idx_wop_sede_estado` (`id_sede`, `estado`),
        INDEX `idx_wop_metodo_ref` (`metodo_pago`, `referencia_pago`),
        INDEX `idx_wop_fecha` (`fecha_pago`),
        INDEX `idx_wop_origen` (`id_pago_origen`),
        INDEX `idx_wop_orden_prin` (`id_orden_principal`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    $stDdlPag = @$con->prepare($ddlPagos);
    if ($stDdlPag) { @$stDdlPag->execute(); $stDdlPag->close(); }

    $ddlItems = "CREATE TABLE IF NOT EXISTS `waba_ordenes_pagos_items` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `id_pago` INT NOT NULL,
        `id_orden` INT NOT NULL,
        `codigo_orden` VARCHAR(50) DEFAULT NULL,
        `monto_orden_usd` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        `monto_aplicado_usd` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        `tasa_bcv` DECIMAL(14,4) NOT NULL DEFAULT 1.0000,
        `monto_aplicado_ves` DECIMAL(16,2) NOT NULL DEFAULT 0.00,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_wopi_pago` (`id_pago`),
        INDEX `idx_wopi_orden` (`id_orden`),
        CONSTRAINT `fk_wopi_pago` FOREIGN KEY (`id_pago`) REFERENCES `waba_ordenes_pagos`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    $stDdlItm = @$con->prepare($ddlItems);
    if ($stDdlItm) { @$stDdlItm->execute(); $stDdlItm->close(); }

    starfi_waba_table_columns($con, 'waba_ordenes_cobro', true);
    starfi_waba_table_columns($con, 'waba_ordenes_detalles', true);
    starfi_waba_table_columns($con, 'waba_ordenes_pagos', true);
    starfi_waba_table_columns($con, 'waba_ordenes_pagos_items', true);
    starfi_waba_table_columns($con, 'waba_tasas_bcv', true);
    starfi_waba_table_columns($con, 'waba_tarifas_sede', true);
    starfi_waba_table_columns($con, 'sedes', true);

    // Sincronización idempotente de pagos históricos existentes en waba_ordenes_cobro hacia waba_ordenes_pagos (0 mutaciones en waba_ordenes_cobro)
    starfi_backfill_legacy_waba_payments($con);

    @file_put_contents($flag, date('Y-m-d H:i:s'));
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['waba_schema_v6_ready'] = true;
    }
}

/**
 * Espeja de forma idempotente en `waba_ordenes_pagos` + `waba_ordenes_pagos_items`
 * cualquier orden histórica en estado EN_REVISION o PAGADO que aún no posea registro en la bandeja de pagos,
 * y alinea filas `PAG-HIST-*` que hubiesen quedado con una tasa BCV vencida de `BCV_STARFI_THOR`,
 * sin alterar filas existentes de `waba_ordenes_cobro` ni generar entradas en `auditoria_sistema`.
 */
function starfi_backfill_legacy_waba_payments(mysqli $con): void {
    if (function_exists('starfi_tx_is_active') && starfi_tx_is_active($con)) {
        return;
    }
    $colsPag = starfi_waba_table_columns($con, 'waba_ordenes_pagos');
    $colsItm = starfi_waba_table_columns($con, 'waba_ordenes_pagos_items');
    if (empty($colsPag) || empty($colsItm)) {
        return;
    }

    $bcvInfo = starfi_get_waba_bcv_rate($con);
    $tasaRef = floatval($bcvInfo['tasa_bcv'] ?? 1.0);
    $fuenteRef = (string)($bcvInfo['fuente'] ?? 'BCV_HISTORICO');

    // Alinear filas espejo PAG-HIST-* previas que hubieran tomado tasa obsoleta (sin monto Bs declarado explícito)
    if ($tasaRef > 0) {
        $stUpHistP = @$con->prepare(
            "UPDATE waba_ordenes_pagos
             SET tasa_bcv = ?, fuente_tasa = ?, monto_equivalente_ves = ROUND(monto_total_usd * ?, 2)
             WHERE codigo_pago LIKE 'PAG-HIST-%'
               AND monto_declarado_ves IS NULL
               AND ABS(tasa_bcv - ?) > 0.0001"
        );
        if ($stUpHistP) {
            $stUpHistP->bind_param("dsdd", $tasaRef, $fuenteRef, $tasaRef, $tasaRef);
            @$stUpHistP->execute();
            $stUpHistP->close();
        }
        $stUpHistIt = @$con->prepare(
            "UPDATE waba_ordenes_pagos_items pi
             INNER JOIN waba_ordenes_pagos p ON p.id = pi.id_pago
             SET pi.tasa_bcv = ?, pi.monto_aplicado_ves = ROUND(pi.monto_aplicado_usd * ?, 2)
             WHERE p.codigo_pago LIKE 'PAG-HIST-%'
               AND p.monto_declarado_ves IS NULL
               AND ABS(pi.tasa_bcv - ?) > 0.0001"
        );
        if ($stUpHistIt) {
            $stUpHistIt->bind_param("ddd", $tasaRef, $tasaRef, $tasaRef);
            @$stUpHistIt->execute();
            $stUpHistIt->close();
        }
    }

    $sqlMissing = "SELECT o.*
                   FROM waba_ordenes_cobro o
                   LEFT JOIN waba_ordenes_pagos_items pi ON pi.id_orden = o.id
                   WHERE o.estado IN ('EN_REVISION', 'PAGADO')
                     AND pi.id IS NULL
                   ORDER BY o.id ASC";
    $stMiss = @$con->prepare($sqlMissing);
    if (!$stMiss || !@$stMiss->execute()) {
        if ($stMiss) @$stMiss->close();
        return;
    }
    $resMiss = $stMiss->get_result();
    $legacyRows = [];
    while ($resMiss && ($r = $resMiss->fetch_assoc())) {
        $legacyRows[] = $r;
    }
    $stMiss->close();

    if (empty($legacyRows)) {
        return;
    }

    $stInsPag = @$con->prepare(
        "INSERT IGNORE INTO waba_ordenes_pagos
            (codigo_pago, id_sede, id_orden_principal, intento_nro, es_consolidado, cantidad_ordenes,
             metodo_pago, referencia_pago, fecha_pago, tasa_bcv, fuente_tasa,
             monto_total_usd, monto_equivalente_ves, monto_declarado_ves, comprobante_ruta,
             notas_reporte, estado, reportado_por, verificado_por, fecha_verificacion)
         VALUES (?, ?, ?, 1, 0, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $stInsItm = @$con->prepare(
        "INSERT INTO waba_ordenes_pagos_items
            (id_pago, id_orden, codigo_orden, monto_orden_usd, monto_aplicado_usd, tasa_bcv, monto_aplicado_ves)
         VALUES (?, ?, ?, ?, ?, ?, ?)"
    );
    if (!$stInsPag || !$stInsItm) {
        if ($stInsPag) @$stInsPag->close();
        if ($stInsItm) @$stInsItm->close();
        return;
    }

    foreach ($legacyRows as $lr) {
        $oid     = intval($lr['id']);
        $sid     = intval($lr['id_sede'] ?? 0);
        $normLr  = starfi_normalize_waba_order_row($lr, $con);
        $codOrd  = !empty($normLr['codigo_orden']) ? (string)$normLr['codigo_orden'] : ('NC-' . date('Y') . '-' . str_pad((string)$oid, 4, '0', STR_PAD_LEFT));
        $codPag  = 'PAG-HIST-' . str_pad((string)$oid, 5, '0', STR_PAD_LEFT);
        $metodo  = trim((string)($normLr['metodo_pago'] ?? '')) ?: 'Transferencia';
        $ref     = trim((string)($normLr['referencia_pago'] ?? '')) ?: ('REF-ORD-' . $oid);
        $fPagRaw = !empty($normLr['fecha_pago']) ? (string)$normLr['fecha_pago'] : ((string)($normLr['created_at'] ?? date('Y-m-d H:i:s')));
        $fPagDt  = strtotime($fPagRaw) ? date('Y-m-d H:i:s', strtotime($fPagRaw)) : date('Y-m-d H:i:s');
        $mUsd    = round(max(0.0, floatval($normLr['monto_total'] ?? 0)), 2);
        $mDeclBs = starfi_parse_ves_amount($normLr['monto_pagado_bs'] ?? '');
        $mVes    = $mDeclBs !== null && $mDeclBs > 0 ? $mDeclBs : round($mUsd * $tasaRef, 2);
        $compR   = $normLr['comprobante_ruta'] ?? null;
        $notasR  = (string)($normLr['notas_pago'] ?? '');
        $estPag  = (strtoupper((string)$normLr['estado']) === 'PAGADO') ? 'VERIFICADO' : 'EN_REVISION';
        $repPor  = !empty($normLr['reportado_por']) ? intval($normLr['reportado_por']) : null;
        $verPor  = ($estPag === 'VERIFICADO' && !empty($normLr['verificado_por'])) ? intval($normLr['verificado_por']) : null;
        $fVer    = ($estPag === 'VERIFICADO' && !empty($normLr['fecha_verificacion'])) ? (string)$normLr['fecha_verificacion'] : null;

        $stInsPag->bind_param(
            "siisssdsdddsssiis",
            $codPag, $sid, $oid, $metodo, $ref, $fPagDt, $tasaRef, $fuenteRef,
            $mUsd, $mVes, $mDeclBs, $compR, $notasR, $estPag, $repPor, $verPor, $fVer
        );
        if (@$stInsPag->execute() && $stInsPag->insert_id > 0) {
            $newPid = intval($stInsPag->insert_id);
            $stInsItm->bind_param("iisdddd", $newPid, $oid, $codOrd, $mUsd, $mUsd, $tasaRef, $mVes);
            @$stInsItm->execute();
        }
    }
    $stInsPag->close();
    $stInsItm->close();
}

/**
 * Helper cURL con timeouts estrictos (CURLOPT_CONNECTTIMEOUT = 4s, CURLOPT_TIMEOUT = 8s).
 */
function starfi_waba_http_request(string $url, array $headers = [], ?array $postPayload = null): ?array {
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    if (!empty($headers)) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    }
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
    curl_setopt($ch, CURLOPT_TIMEOUT, 8);
    if ($postPayload !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($postPayload, JSON_UNESCAPED_UNICODE));
    }
    $raw = curl_exec($ch);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($raw === false || $raw === '') {
        if ($curlErr !== '') {
            starfi_log_exception('waba_ordenes', 'Error de transporte HTTP Meta API', ['detail' => $curlErr]);
        }
        return null;
    }
    $decoded = json_decode((string)$raw, true);
    return is_array($decoded) ? $decoded : null;
}

/**
 * Normaliza los campos de una fila de waba_ordenes_cobro entre variantes de esquema.
 */
function starfi_normalize_waba_order_row(array $row, ?mysqli $con = null, ?array $sedeCfg = null): array {
    static $sedeCfgCache = [];
    if ($con === null && isset($GLOBALS['con']) && ($GLOBALS['con'] instanceof mysqli)) {
        $con = $GLOBALS['con'];
    }
    $idSedeNorm = intval($row['id_sede'] ?? 0);
    if ($sedeCfg === null && $idSedeNorm > 0 && ($con instanceof mysqli) && class_exists('WabaBillingGuardService')) {
        $cacheKey = spl_object_id($con) . ':' . $idSedeNorm;
        if (!isset($sedeCfgCache[$cacheKey])) {
            $sedeCfgCache[$cacheKey] = WabaBillingGuardService::getSedeBillingConfig($con, $idSedeNorm);
        }
        $sedeCfg = $sedeCfgCache[$cacheKey];
    }
    $diasGraciaNorm = isset($sedeCfg['dias_gracia']) ? max(0, intval($sedeCfg['dias_gracia'])) : 5;
    $diasAvisoNorm  = isset($sedeCfg['dias_aviso_previo']) ? max(1, intval($sedeCfg['dias_aviso_previo'])) : 2;

    if (!isset($row['mensajes_totales']) && isset($row['total_mensajes'])) {
        $row['mensajes_totales'] = intval($row['total_mensajes']);
    }
    $oidForMsg = intval($row['id'] ?? 0);
    $msgTotBase = intval($row['mensajes_totales'] ?? 0);
    if ($oidForMsg > 0 && ($con instanceof mysqli)) {
        $stMsgDet = @$con->prepare(
            "SELECT COALESCE(SUM(volumen), 0) AS sum_vol,
                    COALESCE(SUM(mensajes_gratuitos), 0) AS sum_gra,
                    COALESCE(SUM(mensajes_pagados), 0) AS sum_pag
             FROM waba_ordenes_detalles
             WHERE id_orden = ?
               AND UPPER(TRIM(COALESCE(categoria, ''))) != 'ADMIN'"
        );
        if ($stMsgDet) {
            $stMsgDet->bind_param("i", $oidForMsg);
            if (@$stMsgDet->execute()) {
                $rMd = $stMsgDet->get_result();
                if ($rMd && ($md = $rMd->fetch_assoc())) {
                    $detVol     = intval($md['sum_vol'] ?? 0);
                    $detGra     = intval($md['sum_gra'] ?? 0);
                    $detPag     = intval($md['sum_pag'] ?? 0);
                    $detPagNorm = ($detPag > 0) ? $detPag : max(0, $msgTotBase - $detGra);
                    $detComb    = max($detVol, $detGra + $detPagNorm);
                    $row['mensajes_totales']     = max($msgTotBase, $detComb);
                    $row['mensajes_gratuitos']   = $detGra;
                    $row['mensajes_facturables'] = $detPagNorm;
                }
            }
            $stMsgDet->close();
        }
    }
    if (!isset($row['costo_meta']) && isset($row['costo_meta_usd'])) {
        $row['costo_meta'] = floatval($row['costo_meta_usd']);
    }
    if (!isset($row['monto_total']) && isset($row['monto_total_usd'])) {
        $row['monto_total'] = floatval($row['monto_total_usd']);
    }
    if (!isset($row['margen_ganancia'])) {
        $row['margen_ganancia'] = max(0.0, floatval($row['monto_total'] ?? 0) - floatval($row['costo_meta'] ?? 0));
    }
    if (empty($row['notas_pago']) && !empty($row['observaciones_pago'])) {
        $row['notas_pago'] = $row['observaciones_pago'];
    }
    $compRel = !empty($row['comprobante_ruta'])
        ? (string)$row['comprobante_ruta']
        : (!empty($row['comprobante_path']) ? (string)$row['comprobante_path'] : null);
    $row['comprobante_ruta'] = $compRel;
    $row['comprobante_path'] = $compRel;
    $row['comprobante_url']  = starfi_waba_receipt_secure_url($compRel);

    $emisionRaw = !empty($row['fecha_emision'])
        ? substr((string)$row['fecha_emision'], 0, 10)
        : (!empty($row['created_at']) ? substr((string)$row['created_at'], 0, 10) : date('Y-m-d'));
    $emisionYmd = strtotime($emisionRaw) ? date('Y-m-d', strtotime($emisionRaw)) : date('Y-m-d');
    $vencYmd = (!empty($row['fecha_vencimiento']) && strtotime((string)$row['fecha_vencimiento']))
        ? date('Y-m-d', strtotime((string)$row['fecha_vencimiento']))
        : date('Y-m-d', strtotime($emisionYmd . ' + ' . $diasGraciaNorm . ' days'));

    $row['fecha_emision']     = $emisionYmd;
    $row['fecha_vencimiento'] = $vencYmd;
    $row['tipo_corte']        = !empty($row['tipo_corte']) ? strtoupper(trim((string)$row['tipo_corte'])) : 'MANUAL';

    $estUpper = strtoupper(trim((string)($row['estado'] ?? 'PENDIENTE')));
    $hoyYmd   = date('Y-m-d');
    $row['es_vencida'] = (in_array($estUpper, ['PENDIENTE', 'EN_REVISION'], true) && $vencYmd < $hoyYmd) ? 1 : 0;
    $row['por_vencer'] = ($estUpper === 'PENDIENTE' && $vencYmd >= $hoyYmd && $vencYmd <= date('Y-m-d', strtotime($hoyYmd . ' + ' . $diasAvisoNorm . ' days'))) ? 1 : 0;

    $montoTotalNorm = round(max(0.0, floatval($row['monto_total'] ?? 0)), 2);
    $abonadoRaw = isset($row['monto_abonado_usd']) ? floatval($row['monto_abonado_usd']) : 0.0;
    if ($estUpper === 'PAGADO' && $abonadoRaw < $montoTotalNorm) {
        $abonadoRaw = $montoTotalNorm;
    }
    $row['monto_abonado_usd']   = round(max(0.0, min($montoTotalNorm, $abonadoRaw)), 2);
    $row['saldo_pendiente_usd'] = ($estUpper === 'PAGADO') ? 0.00 : round(max(0.0, $montoTotalNorm - $row['monto_abonado_usd']), 2);
    $row['ultimo_pago_id']      = !empty($row['ultimo_pago_id']) ? intval($row['ultimo_pago_id']) : null;

    return $row;
}

/**
 * Genera el correlativo único `PAG-YYYY-00001` bajo bloqueo transaccional FOR UPDATE (MAX(id) + 1).
 */
function starfi_next_waba_payment_code(mysqli $con, string $year): string {
    $nextSeq = 1;
    $stMax = $con->prepare("SELECT COALESCE(MAX(id), 0) + 1 AS next_seq FROM waba_ordenes_pagos FOR UPDATE");
    if ($stMax) {
        if ($stMax->execute()) {
            $rM = $stMax->get_result();
            if ($rM && ($rowM = $rM->fetch_assoc())) {
                $nextSeq = max(1, intval($rowM['next_seq'] ?? 1));
            }
        }
        $stMax->close();
    }
    $yr = preg_match('/^\d{4}$/', $year) ? $year : date('Y');
    return 'PAG-' . $yr . '-' . str_pad((string)$nextSeq, 5, '0', STR_PAD_LEFT);
}

/**
 * Recalcula el saldo verificado (`monto_abonado_usd`) y estado resultante de una orden en base a
 * todos sus ítems en `waba_ordenes_pagos` (VERIFICADO vs REPORTADO/EN_REVISION vs OBSERVADO_RECHAZADO).
 */
function starfi_sync_order_from_payments(mysqli $con, int $idOrden, ?int $preferredPagoId = null): array {
    $stOrd = $con->prepare("SELECT * FROM waba_ordenes_cobro WHERE id = ? LIMIT 1 FOR UPDATE");
    if (!$stOrd) {
        throw new RuntimeException('No se pudo bloquear la orden para sincronización de saldo.');
    }
    $stOrd->bind_param("i", $idOrden);
    $stOrd->execute();
    $resOrd = $stOrd->get_result();
    $ordRaw = ($resOrd && $resOrd->num_rows > 0) ? $resOrd->fetch_assoc() : null;
    $stOrd->close();

    if (!$ordRaw) {
        return ['estado' => 'PENDIENTE', 'monto_abonado_usd' => 0.0, 'saldo_pendiente_usd' => 0.0];
    }

    $ordNorm = starfi_normalize_waba_order_row($ordRaw, $con);
    $montoOrden = round(max(0.0, floatval($ordNorm['monto_total'] ?? 0)), 2);

    $verificadoUsd = 0.0;
    $verificadoCnt = 0;
    $openPagoRow   = null;
    $lastVerifRow  = null;
    $lastAnyPagoId = $preferredPagoId;

    $sqlAgg = "SELECT p.id, p.estado, p.metodo_pago, p.referencia_pago, p.fecha_pago, p.comprobante_ruta,
                      p.notas_reporte, p.motivo_observacion, p.notas_verificacion, p.verificado_por, p.fecha_verificacion,
                      pi.monto_aplicado_usd
               FROM waba_ordenes_pagos_items pi
               INNER JOIN waba_ordenes_pagos p ON p.id = pi.id_pago
               WHERE pi.id_orden = ?
               ORDER BY p.id ASC";
    $stAgg = $con->prepare($sqlAgg);
    if ($stAgg) {
        $stAgg->bind_param("i", $idOrden);
        $stAgg->execute();
        $rAgg = $stAgg->get_result();
        while ($rAgg && ($rp = $rAgg->fetch_assoc())) {
            $lastAnyPagoId = intval($rp['id']);
            $estP = strtoupper(trim((string)($rp['estado'] ?? '')));
            if ($estP === 'VERIFICADO') {
                $verificadoUsd = round($verificadoUsd + floatval($rp['monto_aplicado_usd'] ?? 0), 2);
                $verificadoCnt++;
                $lastVerifRow = $rp;
            } elseif (in_array($estP, ['REPORTADO', 'EN_REVISION'], true)) {
                $openPagoRow = $rp;
            }
        }
        $stAgg->close();
    }

    $abonadoFinal = round(min($montoOrden, max(0.0, $verificadoUsd)), 2);
    $cubiertaTotal = ($montoOrden > 0) ? (($verificadoUsd + 0.009) >= $montoOrden) : ($verificadoCnt > 0);

    if ($cubiertaTotal) {
        $nuevoEstado = 'PAGADO';
        $activeMeta = $lastVerifRow;
    } elseif ($openPagoRow !== null) {
        $nuevoEstado = 'EN_REVISION';
        $activeMeta = $openPagoRow;
    } elseif ($abonadoFinal > 0.001 && $lastVerifRow !== null) {
        // Orden PENDIENTE con abono parcial ya VERIFICADO: reflejar metadatos del último abono conciliado
        $nuevoEstado = 'PENDIENTE';
        $activeMeta = $lastVerifRow;
    } else {
        $nuevoEstado = 'PENDIENTE';
        $activeMeta = null;
    }

    $colsOrd = starfi_waba_table_columns($con, 'waba_ordenes_cobro');
    $setParts = ["`estado` = ?"];
    $types    = "s";
    $params   = [$nuevoEstado];

    if (isset($colsOrd['monto_abonado_usd'])) {
        $setParts[] = "`monto_abonado_usd` = ?";
        $types     .= "d";
        $params[]   = $abonadoFinal;
    }
    if (isset($colsOrd['ultimo_pago_id'])) {
        $setParts[] = "`ultimo_pago_id` = ?";
        $types     .= "i";
        $params[]   = $preferredPagoId ?? $lastAnyPagoId;
    }

    if ($activeMeta !== null) {
        $fechaPagoType = strtolower((string)($colsOrd['fecha_pago']['Type'] ?? 'datetime'));
        $tsP = strtotime((string)($activeMeta['fecha_pago'] ?? 'now'));
        $fPagCol = ($fechaPagoType === 'date')
            ? ($tsP ? date('Y-m-d', $tsP) : date('Y-m-d'))
            : ($tsP ? date('Y-m-d H:i:s', $tsP) : date('Y-m-d H:i:s'));

        $setParts[] = "`metodo_pago` = ?";
        $setParts[] = "`referencia_pago` = ?";
        $setParts[] = "`fecha_pago` = ?";
        $types     .= "sss";
        $params[]   = (string)($activeMeta['metodo_pago'] ?? '');
        $params[]   = (string)($activeMeta['referencia_pago'] ?? '');
        $params[]   = $fPagCol;

        $compActive = $activeMeta['comprobante_ruta'] ?? null;
        if (isset($colsOrd['comprobante_ruta'])) {
            $setParts[] = "`comprobante_ruta` = ?";
            $types     .= "s";
            $params[]   = $compActive;
        }
        if (isset($colsOrd['comprobante_path'])) {
            $setParts[] = "`comprobante_path` = ?";
            $types     .= "s";
            $params[]   = $compActive;
        }
        $notasComb = trim((string)($activeMeta['notas_reporte'] ?? ''));
        if (!empty($activeMeta['notas_verificacion'])) {
            $notasComb = trim($notasComb . "\n[Verificado MASTER]: " . trim((string)$activeMeta['notas_verificacion']));
        }
        if (isset($colsOrd['notas_pago'])) {
            $setParts[] = "`notas_pago` = ?";
            $types     .= "s";
            $params[]   = $notasComb;
        }
        if (isset($colsOrd['observaciones_pago'])) {
            $setParts[] = "`observaciones_pago` = ?";
            $types     .= "s";
            $params[]   = $notasComb;
        }
        if ($nuevoEstado === 'PAGADO') {
            if (isset($colsOrd['verificado_por'])) {
                $setParts[] = "`verificado_por` = ?";
                $types     .= "i";
                $params[]   = !empty($activeMeta['verificado_por']) ? intval($activeMeta['verificado_por']) : null;
            }
            if (isset($colsOrd['fecha_verificacion'])) {
                $setParts[] = "`fecha_verificacion` = ?";
                $types     .= "s";
                $params[]   = !empty($activeMeta['fecha_verificacion']) ? (string)$activeMeta['fecha_verificacion'] : date('Y-m-d H:i:s');
            }
        }
    } else {
        // Sin pago abierto ni abono verificado (ej. intento observado/rechazado con $0.00 verificado): limpiar metadatos transitorios en waba_ordenes_cobro sin borrar historial en waba_ordenes_pagos
        if ($abonadoFinal <= 0.001) {
            $setParts[] = "`metodo_pago` = NULL";
            $setParts[] = "`referencia_pago` = NULL";
            $setParts[] = "`fecha_pago` = NULL";
            if (isset($colsOrd['comprobante_ruta'])) {
                $setParts[] = "`comprobante_ruta` = NULL";
            }
            if (isset($colsOrd['comprobante_path'])) {
                $setParts[] = "`comprobante_path` = NULL";
            }
            if (isset($colsOrd['notas_pago'])) {
                $setParts[] = "`notas_pago` = NULL";
            }
            if (isset($colsOrd['observaciones_pago'])) {
                $setParts[] = "`observaciones_pago` = NULL";
            }
        }
        if (isset($colsOrd['verificado_por'])) {
            $setParts[] = "`verificado_por` = NULL";
        }
        if (isset($colsOrd['fecha_verificacion'])) {
            $setParts[] = "`fecha_verificacion` = NULL";
        }
    }

    $types   .= "i";
    $params[] = $idOrden;
    $stUp = $con->prepare("UPDATE `waba_ordenes_cobro` SET " . implode(", ", $setParts) . " WHERE `id` = ?");
    if (!$stUp) {
        throw new RuntimeException('No se pudo actualizar el estado consolidado de la orden.');
    }
    $stUp->bind_param($types, ...$params);
    if (!$stUp->execute()) {
        $stUp->close();
        throw new RuntimeException('Fallo al sincronizar saldo de la orden.');
    }
    $stUp->close();

    return [
        'estado'              => $nuevoEstado,
        'monto_abonado_usd'   => $abonadoFinal,
        'saldo_pendiente_usd' => ($nuevoEstado === 'PAGADO') ? 0.00 : round(max(0.0, $montoOrden - $abonadoFinal), 2),
    ];
}

/**
 * Motor Transaccional Unificado OT 2/5:
 * Registra un pago individual, un abono parcial, un Pago Consolidado Multi-Factura (1 -> N órdenes)
 * o una Subsanación Trazable (`id_pago_origen` en estado OBSERVADO_RECHAZADO -> nuevo intento sin sobrescribir historial).
 * Cumple CHK-SEC-07 (finfo <= 5 MB), CHK-SEC-09 (FOR UPDATE anti-duplicidad), VES-First (tasa oficial BCV) y registrar_auditoria().
 */
function starfi_register_waba_payment_tx(
    mysqli $con,
    array $orderSpecs,
    array $input,
    ?array $uploadedFile = null,
    int $idUsuario = 0,
    bool $esMaster = false,
    int $idSedeAgente = 0
): array {
    $idPagoOrigen   = intval($input['id_pago_origen'] ?? 0);
    $metodoPago     = trim((string)($input['metodo_pago'] ?? ''));
    $referenciaPago = trim((string)($input['referencia_pago'] ?? ''));
    $fechaPagoIn    = trim((string)($input['fecha_pago'] ?? date('Y-m-d H:i:s')));
    $notasUsuario   = trim((string)($input['notas_pago'] ?? ($input['notas_reporte'] ?? '')));
    $bancoEmisor    = trim((string)($input['banco_emisor'] ?? ''));
    $titularEmisor  = trim((string)($input['titular_emisor'] ?? ''));
    $telefonoEmisor = trim((string)($input['telefono_emisor'] ?? ''));
    $montoBsRaw     = trim((string)($input['monto_bs'] ?? ($input['monto_declarado_ves'] ?? '')));
    $montoDeclVes   = starfi_parse_ves_amount($montoBsRaw);

    if ($metodoPago === '') {
        return ['status' => 'error', 'message' => 'Debe seleccionar el Método de Pago.'];
    }
    if (strcasecmp($metodoPago, 'Efectivo') === 0 && $referenciaPago === '') {
        $referenciaPago = 'Entrega en Efectivo';
    }
    if ($referenciaPago === '') {
        return ['status' => 'error', 'message' => 'El número de Referencia / TxID / Confirmación es obligatorio para ' . $metodoPago . '.'];
    }

    $validatedReceipt = null;
    if (is_array($uploadedFile) && ($uploadedFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if (($uploadedFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return ['status' => 'error', 'message' => 'Error al recibir el archivo del comprobante.'];
        }
        $tmpFile  = (string)($uploadedFile['tmp_name'] ?? '');
        $fileSize = intval($uploadedFile['size'] ?? 0);
        if (PHP_SAPI !== 'cli' && ($tmpFile === '' || !is_uploaded_file($tmpFile))) {
            return ['status' => 'error', 'message' => 'Origen de carga de comprobante no válido.'];
        }
        $val = starfi_validate_waba_receipt_file($tmpFile, $fileSize);
        if (!$val['ok']) {
            return ['status' => 'error', 'message' => $val['message']];
        }
        $validatedReceipt = [
            'tmp_name' => $tmpFile,
            'ext'      => $val['ext'],
            'mime'     => $val['mime'],
            'size'     => $fileSize > 0 ? $fileSize : (int)@filesize($tmpFile),
        ];
    }

    $detallesMetodo = [];
    if ($bancoEmisor !== '') {
        $detallesMetodo[] = "Banco: $bancoEmisor";
    }
    if ($titularEmisor !== '') {
        $lblTit = (strcasecmp($metodoPago, 'Efectivo') === 0)
            ? 'Entregado/Recibido'
            : ((strcasecmp($metodoPago, 'Binance') === 0) ? 'Cuenta Binance' : 'Titular');
        $detallesMetodo[] = "$lblTit: $titularEmisor";
    }
    if ($telefonoEmisor !== '') {
        $detallesMetodo[] = "Tel/CI: $telefonoEmisor";
    }
    if ($montoBsRaw !== '') {
        $detallesMetodo[] = "Monto Bs: $montoBsRaw";
    }
    $prefijoDetalles = !empty($detallesMetodo) ? implode(' | ', $detallesMetodo) : '';
    if ($prefijoDetalles !== '' && $notasUsuario !== '') {
        $notasReporte = (strpos($notasUsuario, $prefijoDetalles) === false)
            ? ($prefijoDetalles . " — " . $notasUsuario)
            : $notasUsuario;
    } elseif ($prefijoDetalles !== '') {
        $notasReporte = $prefijoDetalles;
    } else {
        $notasReporte = $notasUsuario;
    }

    $tsPago = strtotime($fechaPagoIn);
    $fechaPagoDt = $tsPago ? date('Y-m-d H:i:s', $tsPago) : date('Y-m-d H:i:s');
    $bcvInfo     = starfi_get_waba_bcv_rate($con);
    $tasaBcv     = floatval($bcvInfo['tasa_bcv'] ?? 1.0);
    $fuenteTasa  = (string)($bcvInfo['fuente'] ?? 'BCV_OFICIAL');

    $own_tx = !(function_exists('starfi_tx_is_active') && starfi_tx_is_active($con));
    if ($own_tx) {
        $con->begin_transaction();
        if (function_exists('starfi_tx_set_active')) {
            starfi_tx_set_active($con, true);
        }
    } else {
        @$con->query("SAVEPOINT sp_waba_reg_payment_tx");
    }

    $rollbackTx = function () use ($con, $own_tx): void {
        if ($own_tx) {
            @$con->rollback();
            if (function_exists('starfi_tx_set_active')) starfi_tx_set_active($con, false);
        } else {
            @$con->query("ROLLBACK TO SAVEPOINT sp_waba_reg_payment_tx");
        }
    };

    $movedDestPath = null;
    try {
        $origenRow  = null;
        $intentoNro = 1;

        // 1. Si es subsanación de un pago OBSERVADO_RECHAZADO, bloquear registro origen FOR UPDATE sin modificar sus datos previos
        if ($idPagoOrigen > 0) {
            $stOrig = $con->prepare("SELECT * FROM waba_ordenes_pagos WHERE id = ? LIMIT 1 FOR UPDATE");
            if (!$stOrig) {
                throw new RuntimeException('No se pudo bloquear el pago origen para subsanación.');
            }
            $stOrig->bind_param("i", $idPagoOrigen);
            $stOrig->execute();
            $rOrig = $stOrig->get_result();
            $origenRow = ($rOrig && $rOrig->num_rows > 0) ? $rOrig->fetch_assoc() : null;
            $stOrig->close();

            if (!$origenRow) {
                $rollbackTx();
                return ['status' => 'error', 'message' => 'El pago observado que intenta subsanar no existe.'];
            }
            if (!$esMaster && intval($origenRow['id_sede'] ?? 0) !== $idSedeAgente) {
                $rollbackTx();
                return ['status' => 'error', 'message' => 'No tiene permiso para subsanar pagos de otra sede.'];
            }
            if (strtoupper(trim((string)($origenRow['estado'] ?? ''))) !== 'OBSERVADO_RECHAZADO') {
                $rollbackTx();
                return ['status' => 'error', 'message' => 'Solo se pueden subsanar pagos en estado OBSERVADO / RECHAZADO.'];
            }
            if (!empty($origenRow['subsanado_por_pago_id'])) {
                $rollbackTx();
                return ['status' => 'error', 'message' => 'Este pago observado ya fue subsanado en un intento posterior.'];
            }
            $intentoNro = max(1, intval($origenRow['intento_nro'] ?? 1)) + 1;

            // Si no se re-especificaron órdenes, heredar las órdenes cubiertas por el intento observado
            if (empty($orderSpecs)) {
                $stOrigItems = $con->prepare("SELECT id_orden, monto_aplicado_usd FROM waba_ordenes_pagos_items WHERE id_pago = ? ORDER BY id ASC");
                if ($stOrigItems) {
                    $stOrigItems->bind_param("i", $idPagoOrigen);
                    $stOrigItems->execute();
                    $rOi = $stOrigItems->get_result();
                    while ($rOi && ($oi = $rOi->fetch_assoc())) {
                        $orderSpecs[] = [
                            'id_orden'           => intval($oi['id_orden']),
                            'monto_aplicado_usd' => floatval($oi['monto_aplicado_usd']),
                        ];
                    }
                    $stOrigItems->close();
                }
            }
        }

        if (empty($orderSpecs)) {
            $rollbackTx();
            return ['status' => 'error', 'message' => 'Debe seleccionar al menos una orden pendiente para asociar el pago.'];
        }

        // Normalizar y ordenar IDs de órdenes para evitar deadlocks al bloquear FOR UPDATE
        $specsById = [];
        foreach ($orderSpecs as $sp) {
            $oid = is_array($sp) ? intval($sp['id_orden'] ?? ($sp['id'] ?? 0)) : intval($sp);
            if ($oid <= 0) {
                continue;
            }
            $customUsd = (is_array($sp) && array_key_exists('monto_aplicado_usd', $sp) && $sp['monto_aplicado_usd'] !== null && $sp['monto_aplicado_usd'] !== '')
                ? floatval($sp['monto_aplicado_usd'])
                : null;
            $specsById[$oid] = $customUsd;
        }
        if (empty($specsById)) {
            $rollbackTx();
            return ['status' => 'error', 'message' => 'ID de orden no válido.'];
        }
        ksort($specsById);

        $lockedOrders = [];
        $sedePago     = 0;
        $rawVesItems  = [];
        $stLockOrd    = $con->prepare("SELECT * FROM waba_ordenes_cobro WHERE id = ? LIMIT 1 FOR UPDATE");
        if (!$stLockOrd) {
            throw new RuntimeException('No se pudo preparar bloqueo de órdenes.');
        }

        $stLockItemsAct = $con->prepare(
            "SELECT p.id, p.estado, pi.monto_aplicado_usd
             FROM waba_ordenes_pagos_items pi
             INNER JOIN waba_ordenes_pagos p ON p.id = pi.id_pago
             WHERE pi.id_orden = ?
               AND p.id != ?
               AND p.estado IN ('REPORTADO', 'EN_REVISION', 'VERIFICADO')
             FOR UPDATE"
        );
        if (!$stLockItemsAct) {
            $stLockOrd->close();
            throw new RuntimeException('No se pudo preparar bloqueo de saldos comprometidos.');
        }

        $allowZeroSingle = (count($specsById) === 1);
        foreach ($specsById as $oid => $reqUsd) {
            $stLockOrd->bind_param("i", $oid);
            $stLockOrd->execute();
            $rLo = $stLockOrd->get_result();
            $ordRow = ($rLo && $rLo->num_rows > 0) ? $rLo->fetch_assoc() : null;
            if (!$ordRow) {
                $stLockItemsAct->close();
                $stLockOrd->close();
                $rollbackTx();
                return ['status' => 'error', 'message' => "La orden #$oid especificada no existe."];
            }
            $normOrd = starfi_normalize_waba_order_row($ordRow, $con);
            $ordSede = intval($normOrd['id_sede'] ?? 0);

            if (!$esMaster && $ordSede !== $idSedeAgente) {
                $stLockItemsAct->close();
                $stLockOrd->close();
                $rollbackTx();
                return ['status' => 'error', 'message' => 'No tiene permiso para reportar pagos de otra sede.'];
            }
            if ($sedePago === 0) {
                $sedePago = $ordSede;
            } elseif ($sedePago !== $ordSede) {
                $stLockItemsAct->close();
                $stLockOrd->close();
                $rollbackTx();
                return ['status' => 'error', 'message' => 'Todas las facturas de un pago consolidado deben pertenecer a la misma sede.'];
            }

            $estOrd = strtoupper(trim((string)($normOrd['estado'] ?? 'PENDIENTE')));
            if (in_array($estOrd, ['PAGADO', 'ANULADA', 'ANULADO', 'FUSIONADO', 'FUSIONADA'], true)) {
                $stLockItemsAct->close();
                $stLockOrd->close();
                $rollbackTx();
                return ['status' => 'error', 'message' => "La orden #$oid ya se encuentra en estado $estOrd y no admite nuevos cargos."];
            }

            // Bloquear y sumar todo el saldo ya comprometido en pagos activos (REPORTADO, EN_REVISION, VERIFICADO) excluyendo $idPagoOrigen
            $comprometidoUsd = 0.0;
            $comprometidoCnt = 0;
            $stLockItemsAct->bind_param("ii", $oid, $idPagoOrigen);
            $stLockItemsAct->execute();
            $rAct = $stLockItemsAct->get_result();
            while ($rAct && ($rowAct = $rAct->fetch_assoc())) {
                $comprometidoCnt++;
                $comprometidoUsd = round($comprometidoUsd + max(0.0, floatval($rowAct['monto_aplicado_usd'] ?? 0)), 2);
            }

            $montoOrdUsd = round(max(0.0, floatval($normOrd['monto_total'] ?? 0)), 2);
            $saldoLibre  = round(max(0.0, $montoOrdUsd - $comprometidoUsd), 2);

            if ($montoOrdUsd > 0) {
                if ($saldoLibre <= 0.009) {
                    $stLockItemsAct->close();
                    $stLockOrd->close();
                    $rollbackTx();
                    return [
                        'status'  => 'error',
                        'code'    => 'SOBREPAGO_BLOQUEADO',
                        'message' => "La orden #$oid ya tiene el 100% de su saldo comprometido ($" . number_format($comprometidoUsd, 2) . " USD en pagos verificados o en revisión) y no admite pagos duplicados.",
                    ];
                }
                if ($reqUsd !== null) {
                    if ($reqUsd <= 0) {
                        $stLockItemsAct->close();
                        $stLockOrd->close();
                        $rollbackTx();
                        return ['status' => 'error', 'message' => "El monto a abonar en la orden #$oid debe ser mayor a $0.00 USD."];
                    }
                    if (($reqUsd - $saldoLibre) > 0.009) {
                        $stLockItemsAct->close();
                        $stLockOrd->close();
                        $rollbackTx();
                        return [
                            'status'  => 'error',
                            'code'    => 'SOBREPAGO_BLOQUEADO',
                            'message' => "El monto aplicado ($" . number_format($reqUsd, 2) . ") supera el saldo libre disponible ($" . number_format($saldoLibre, 2) . ") de la orden #$oid.",
                        ];
                    }
                    $aplicarUsd = round($reqUsd, 2);
                } else {
                    $aplicarUsd = $saldoLibre;
                }
            } else {
                // Órdenes de monto $0.00 (fixtures unitarios): solo admiten un único reporte 1:1 cuando no están ya en revisión
                if (!$allowZeroSingle || $comprometidoCnt > 0 || $estOrd === 'EN_REVISION') {
                    $stLockItemsAct->close();
                    $stLockOrd->close();
                    $rollbackTx();
                    return [
                        'status'  => 'error',
                        'code'    => 'SOBREPAGO_BLOQUEADO',
                        'message' => "La orden #$oid ya posee un reporte activo en revisión o no posee saldo pendiente.",
                    ];
                }
                $aplicarUsd = 0.00;
            }

            $codOrd = !empty($normOrd['codigo_orden'])
                ? (string)$normOrd['codigo_orden']
                : ('NC-' . date('Y', strtotime((string)$normOrd['fecha_emision'])) . '-' . str_pad((string)$oid, 4, '0', STR_PAD_LEFT));

            $lockedOrders[$oid] = $normOrd;
            $rawVesItems[] = [
                'id_orden'           => $oid,
                'codigo_orden'       => $codOrd,
                'fecha_desde'        => (string)($normOrd['fecha_desde'] ?? ''),
                'fecha_hasta'        => (string)($normOrd['fecha_hasta'] ?? ''),
                'monto_orden_usd'    => $montoOrdUsd,
                'monto_aplicado_usd' => $aplicarUsd,
            ];
        }
        $stLockItemsAct->close();
        $stLockOrd->close();

        $allOrderIds  = array_keys($lockedOrders);
        $firstOrderId = intval($allOrderIds[0]);

        // 2. Validación transaccional FOR UPDATE anti-duplicidad de referencias (CHK-SEC-09)
        $dup = starfi_check_duplicate_waba_reference($con, $firstOrderId, $metodoPago, $referenciaPago, $idPagoOrigen, $allOrderIds);
        if ($dup !== null) {
            $rollbackTx();
            $dupLabel = !empty($dup['codigo_orden']) ? $dup['codigo_orden'] : ('#' . intval($dup['id']));
            return [
                'status'             => 'error',
                'duplicate'          => true,
                'duplicate_order_id' => intval($dup['id']),
                'message'            => "La referencia de pago '$referenciaPago' ($metodoPago) ya fue registrada en $dupLabel.",
            ];
        }

        // 3. Almacenamiento seguro de comprobante validado con finfo <= 5 MB (CHK-SEC-07)
        $comprobanteRelPath = null;
        $comprobanteMime    = null;
        $comprobanteSize    = null;
        if ($validatedReceipt !== null) {
            $uploadDir = __DIR__ . '/../../assets/uploads/comprobantes_waba';
            if (!is_dir($uploadDir)) {
                @mkdir($uploadDir, 0755, true);
            }
            $prefixFile = count($allOrderIds) > 1 ? ('pago_consolidado_s' . $sedePago) : ('pago_orden_' . $firstOrderId);
            $filename   = $prefixFile . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $validatedReceipt['ext'];
            $destPath   = $uploadDir . '/' . $filename;
            $moved      = false;
            if (is_uploaded_file($validatedReceipt['tmp_name'])) {
                $moved = @move_uploaded_file($validatedReceipt['tmp_name'], $destPath);
            } elseif (PHP_SAPI === 'cli' && is_file($validatedReceipt['tmp_name'])) {
                $moved = @copy($validatedReceipt['tmp_name'], $destPath);
            }
            if (!$moved) {
                throw new RuntimeException('No se pudo almacenar el comprobante en el servidor.');
            }
            $movedDestPath      = $destPath;
            $comprobanteRelPath = 'assets/uploads/comprobantes_waba/' . $filename;
            $comprobanteMime    = $validatedReceipt['mime'];
            $comprobanteSize    = $validatedReceipt['size'];
        } elseif ($origenRow !== null && !empty($origenRow['comprobante_ruta'])) {
            $comprobanteRelPath = (string)$origenRow['comprobante_ruta'];
            $comprobanteMime    = $origenRow['comprobante_mime'] ?? null;
            $comprobanteSize    = !empty($origenRow['comprobante_tamano']) ? intval($origenRow['comprobante_tamano']) : null;
        } elseif (count($allOrderIds) === 1 && !empty($lockedOrders[$firstOrderId]['comprobante_ruta'])) {
            $comprobanteRelPath = (string)$lockedOrders[$firstOrderId]['comprobante_ruta'];
        }

        // 4. Cálculo VES-First con tasa oficial BCV en servidor
        $vesFirst = starfi_compute_ves_first_items($rawVesItems, $tasaBcv);
        $totalUsd = floatval($vesFirst['monto_total_usd']);
        $totalVes = floatval($vesFirst['monto_equivalente_ves']);

        $estadoPago = 'REPORTADO';
        if ($esMaster && !empty($input['estado_destino'])) {
            $estDest = strtoupper(trim((string)$input['estado_destino']));
            if ($estDest === 'PAGADO' || $estDest === 'VERIFICADO') {
                $estadoPago = 'VERIFICADO';
            } elseif ($estDest === 'EN_REVISION') {
                $estadoPago = 'EN_REVISION';
            }
        }

        // T5 (QA-BUG-CRM9-05): Insertar código temporal único y derivar PAG-YYYY-NNNNN atómicamente desde $insert_id (0 saltos y 0 carrera en tabla vacía)
        $yearPago     = date('Y', strtotime($fechaPagoDt));
        $codigoTmp    = 'PAG-TMP-' . strtoupper(bin2hex(random_bytes(5)));
        $esConsol     = count($allOrderIds) > 1 ? 1 : 0;
        $cantOrdenes  = count($allOrderIds);
        $uidParam     = ($idUsuario > 0) ? $idUsuario : null;
        $origParam    = ($idPagoOrigen > 0) ? $idPagoOrigen : null;
        $verPorParam  = ($estadoPago === 'VERIFICADO' && $esMaster) ? $uidParam : null;
        $fVerifParam  = ($estadoPago === 'VERIFICADO' && $esMaster) ? date('Y-m-d H:i:s') : null;

        $stInsP = $con->prepare(
            "INSERT INTO waba_ordenes_pagos
                (codigo_pago, id_sede, id_orden_principal, id_pago_origen, intento_nro, es_consolidado, cantidad_ordenes,
                 metodo_pago, referencia_pago, banco_emisor, titular_emisor, telefono_emisor, fecha_pago,
                 tasa_bcv, fuente_tasa, monto_total_usd, monto_equivalente_ves, monto_declarado_ves,
                 comprobante_ruta, comprobante_mime, comprobante_tamano, notas_reporte, estado,
                 reportado_por, verificado_por, fecha_verificacion)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        if (!$stInsP) {
            throw new RuntimeException('No se pudo preparar el registro transaccional del pago.');
        }
        $stInsP->bind_param(
            "siiiiiissssssdsdddssissiis",
            $codigoTmp, $sedePago, $firstOrderId, $origParam, $intentoNro, $esConsol, $cantOrdenes,
            $metodoPago, $referenciaPago, $bancoEmisor, $titularEmisor, $telefonoEmisor, $fechaPagoDt,
            $tasaBcv, $fuenteTasa, $totalUsd, $totalVes, $montoDeclVes,
            $comprobanteRelPath, $comprobanteMime, $comprobanteSize, $notasReporte, $estadoPago,
            $uidParam, $verPorParam, $fVerifParam
        );
        if (!$stInsP->execute()) {
            $stInsP->close();
            throw new RuntimeException('No se pudo insertar el registro de pago.');
        }
        $idPagoNuevo = intval($stInsP->insert_id);
        $stInsP->close();

        $codigoPago = 'PAG-' . $yearPago . '-' . str_pad((string)$idPagoNuevo, 5, '0', STR_PAD_LEFT);
        $stUpCod = $con->prepare("UPDATE waba_ordenes_pagos SET codigo_pago = ? WHERE id = ?");
        if (!$stUpCod) {
            throw new RuntimeException('No se pudo fijar el correlativo definitivo del pago.');
        }
        $stUpCod->bind_param("si", $codigoPago, $idPagoNuevo);
        if (!$stUpCod->execute()) {
            $stUpCod->close();
            throw new RuntimeException('Error actualizando correlativo definitivo del pago.');
        }
        $stUpCod->close();

        $stInsIt = $con->prepare(
            "INSERT INTO waba_ordenes_pagos_items
                (id_pago, id_orden, codigo_orden, monto_orden_usd, monto_aplicado_usd, tasa_bcv, monto_aplicado_ves)
             VALUES (?, ?, ?, ?, ?, ?, ?)"
        );
        if (!$stInsIt) {
            throw new RuntimeException('No se pudo preparar el desglose de facturas del pago.');
        }
        foreach ($vesFirst['items'] as $vIt) {
            $vOid  = intval($vIt['id_orden']);
            $vCod  = (string)$vIt['codigo_orden'];
            $vMOrd = floatval($vIt['monto_orden_usd']);
            $vMApl = floatval($vIt['monto_aplicado_usd']);
            $vTasa = floatval($vIt['tasa_bcv']);
            $vMVes = floatval($vIt['monto_aplicado_ves']);
            $stInsIt->bind_param("iisdddd", $idPagoNuevo, $vOid, $vCod, $vMOrd, $vMApl, $vTasa, $vMVes);
            if (!$stInsIt->execute()) {
                $stInsIt->close();
                throw new RuntimeException('Error al guardar factura asociada al pago.');
            }
        }
        $stInsIt->close();

        // 5. Enlazar el intento previo OBSERVADO_RECHAZADO apuntando a este nuevo intento sin borrar ni alterar sus datos
        if ($idPagoOrigen > 0) {
            $stLink = $con->prepare("UPDATE waba_ordenes_pagos SET subsanado_por_pago_id = ? WHERE id = ?");
            if ($stLink) {
                $stLink->bind_param("ii", $idPagoNuevo, $idPagoOrigen);
                $stLink->execute();
                $stLink->close();
            }
        }

        // 6. Sincronizar estado y saldo de cada orden cubierta
        $estadosOrdenes = [];
        foreach ($allOrderIds as $oidSync) {
            $syncRes = starfi_sync_order_from_payments($con, intval($oidSync), $idPagoNuevo);
            $estadosOrdenes[$oidSync] = $syncRes['estado'];
        }
        $primerNuevoEstado = $estadosOrdenes[$firstOrderId] ?? 'EN_REVISION';

        $accionAudit = $idPagoOrigen > 0
            ? 'SUBSANAR_PAGO_OBSERVADO'
            : ($esConsol ? 'REGISTRAR_PAGO_CONSOLIDADO' : 'REPORTAR_PAGO');
        $descAudit = $idPagoOrigen > 0
            ? "Subsanación de pago observado #$idPagoOrigen -> nuevo intento #$intentoNro ($codigoPago, Ref: $referenciaPago)"
            : ($esConsol
                ? "Pago consolidado $codigoPago aplicado a $cantOrdenes órdenes ($metodoPago / Ref: $referenciaPago / $$totalUsd USD = Bs. $totalVes)"
                : "Pago reportado $codigoPago en orden #$firstOrderId ($metodoPago / Ref: $referenciaPago)");

        registrar_auditoria(
            'waba_ordenes',
            $accionAudit,
            $descAudit,
            $origenRow ? ['id_pago_origen' => $idPagoOrigen, 'estado_origen' => $origenRow['estado'], 'motivo_observacion' => $origenRow['motivo_observacion']] : ['ordenes' => $allOrderIds],
            [
                'id_pago'               => $idPagoNuevo,
                'codigo_pago'           => $codigoPago,
                'intento_nro'           => $intentoNro,
                'ordenes'               => $allOrderIds,
                'metodo_pago'           => $metodoPago,
                'referencia_pago'       => $referenciaPago,
                'monto_total_usd'       => $totalUsd,
                'tasa_bcv'              => $tasaBcv,
                'monto_equivalente_ves' => $totalVes,
                'estado_pago'           => $estadoPago,
                'comprobante_ruta'      => $comprobanteRelPath,
            ],
            $con,
            $uidParam,
            $sedePago
        );

        if ($own_tx) {
            $con->commit();
            if (function_exists('starfi_tx_set_active')) {
                starfi_tx_set_active($con, false);
            }
        } else {
            @$con->query("RELEASE SAVEPOINT sp_waba_reg_payment_tx");
        }

        $moraSync = WabaBillingGuardService::evaluateAndSyncSedeMoraStatus($con, $sedePago, $uidParam);
        $sedeReactivada = !empty($moraSync['reactivada']);

        if ($idPagoOrigen > 0) {
            $msgOk = "Subsanación registrada correctamente como $codigoPago (Intento #$intentoNro). El historial previo se conservó íntegro y el nuevo soporte pasó a revisión MASTER.";
        } elseif ($esConsol) {
            $msgOk = "Pago Consolidado $codigoPago registrado exitosamente sobre $cantOrdenes facturas por $" . number_format($totalUsd, 2) . " USD (Equiv. VES-First: Bs. " . number_format($totalVes, 2, ',', '.') . " a tasa BCV " . number_format($tasaBcv, 4, ',', '.') . ").";
        } elseif ($primerNuevoEstado === 'PAGADO') {
            $msgOk = "El pago $codigoPago de la orden #$firstOrderId ha sido registrado y verificado como PAGADO." . ($sedeReactivada ? " La sede fue reactivada automáticamente (AL_DIA)." : "");
        } else {
            $msgOk = "El pago $codigoPago de la orden #$firstOrderId fue reportado exitosamente y quedó pendiente por revisión del administrador MASTER.";
        }

        return [
            'status'                => 'success',
            'message'               => $msgOk,
            'id_pago'               => $idPagoNuevo,
            'codigo_pago'           => $codigoPago,
            'intento_nro'           => $intentoNro,
            'estado_pago'           => $estadoPago,
            'nuevo_estado'          => $primerNuevoEstado,
            'cantidad_ordenes'      => $cantOrdenes,
            'monto_total_usd'       => $totalUsd,
            'tasa_bcv'              => $tasaBcv,
            'monto_equivalente_ves' => $totalVes,
            'sede_reactivada'       => $sedeReactivada,
            'estado_sede_mora'      => $moraSync['estado_facturacion'] ?? 'AL_DIA',
            'comprobante_ruta'      => $comprobanteRelPath,
            'comprobante_path'      => $comprobanteRelPath,
            'comprobante_url'         => starfi_waba_receipt_secure_url($comprobanteRelPath),
            'recibo_pdf_url'          => '../../imprimir_orden_waba.php?id_pago=' . $idPagoNuevo,
            'recibo_pdf_download_url' => '../../imprimir_orden_waba.php?id_pago=' . $idPagoNuevo . '&download=1',
        ];
    } catch (Throwable $e) {
        if ($movedDestPath !== null && is_file($movedDestPath)) {
            @unlink($movedDestPath);
        }
        $rollbackTx();
        starfi_log_exception('waba_ordenes', 'Excepción en starfi_register_waba_payment_tx', [
            'detail' => $e->getMessage(),
        ]);
        return ['status' => 'error', 'message' => 'No se pudo procesar el registro del pago en este momento.'];
    }
}

/**
 * Verificación / Observación / Rechazo Transaccional sobre `waba_ordenes_pagos` (MASTER):
 * - VERIFICADO (o APROBAR): valida unicidad FOR UPDATE, acredita abonos/facturas y reactiva sede en mora si corresponde.
 * - EN_REVISION: marca el pago en revisión activa de administración.
 * - OBSERVADO_RECHAZADO (o RECHAZAR / OBSERVAR): EXIGE motivo obligatorio, conserva intacto el intento fallido
 *   (comprobante, referencia y motivo) y libera las órdenes pendientes para permitir subsanación trazable.
 */
function starfi_verify_waba_payment_tx(
    mysqli $con,
    int $idPago,
    string $decision,
    string $motivoONotas = '',
    int $idUsuario = 0
): array {
    if ($idPago <= 0) {
        return ['status' => 'error', 'message' => 'ID de pago inválido.'];
    }

    $decRaw = strtoupper(trim($decision ?: 'VERIFICADO'));
    if (in_array($decRaw, ['APROBAR', 'VERIFICADO', 'VERIFICAR'], true)) {
        $nuevoEstadoPago = 'VERIFICADO';
    } elseif ($decRaw === 'EN_REVISION') {
        $nuevoEstadoPago = 'EN_REVISION';
    } else {
        $nuevoEstadoPago = 'OBSERVADO_RECHAZADO';
    }

    $textoLimpio = trim($motivoONotas);
    if ($nuevoEstadoPago === 'OBSERVADO_RECHAZADO' && mb_strlen($textoLimpio, 'UTF-8') < 4) {
        return [
            'status'  => 'error',
            'code'    => 'MOTIVO_OBLIGATORIO',
            'message' => 'Debe indicar obligatoriamente el motivo de observación o rechazo (mínimo 4 caracteres) para que la sede pueda subsanar el pago.',
        ];
    }

    $own_tx = !(function_exists('starfi_tx_is_active') && starfi_tx_is_active($con));
    if ($own_tx) {
        $con->begin_transaction();
        if (function_exists('starfi_tx_set_active')) {
            starfi_tx_set_active($con, true);
        }
    } else {
        @$con->query("SAVEPOINT sp_waba_verify_pay_tx");
    }

    $rollbackTx = function () use ($con, $own_tx): void {
        if ($own_tx) {
            @$con->rollback();
            if (function_exists('starfi_tx_set_active')) starfi_tx_set_active($con, false);
        } else {
            @$con->query("ROLLBACK TO SAVEPOINT sp_waba_verify_pay_tx");
        }
    };

    try {
        $stPag = $con->prepare("SELECT * FROM waba_ordenes_pagos WHERE id = ? LIMIT 1 FOR UPDATE");
        if (!$stPag) {
            throw new RuntimeException('No se pudo bloquear el registro de pago.');
        }
        $stPag->bind_param("i", $idPago);
        $stPag->execute();
        $rPag = $stPag->get_result();
        $pago = ($rPag && $rPag->num_rows > 0) ? $rPag->fetch_assoc() : null;
        $stPag->close();

        if (!$pago) {
            $rollbackTx();
            return ['status' => 'error', 'message' => 'Registro de pago no encontrado.'];
        }

        // T1 (QA-BUG-CRM9-01): Un intento histórico que ya fue subsanado es estrictamente inmutable
        if (!empty($pago['subsanado_por_pago_id'])) {
            $rollbackTx();
            return [
                'status'    => 'error',
                'code'      => 'PAGO_YA_SUBSANADO',
                'http_code' => 409,
                'message'   => 'Este intento histórico ya fue subsanado por un intento posterior (#' . intval($pago['subsanado_por_pago_id']) . ') y permanece bloqueado contra cambios para evitar doble acreditación.',
            ];
        }

        $sedePago   = intval($pago['id_sede'] ?? 0);
        $codigoPago = (string)($pago['codigo_pago'] ?? ('PAG-' . $idPago));

        $orderIds       = [];
        $appliedByOrder = [];
        $stIt = $con->prepare("SELECT id_orden, monto_aplicado_usd FROM waba_ordenes_pagos_items WHERE id_pago = ? ORDER BY id_orden ASC");
        if ($stIt) {
            $stIt->bind_param("i", $idPago);
            $stIt->execute();
            $rIt = $stIt->get_result();
            while ($rIt && ($ri = $rIt->fetch_assoc())) {
                $oidItem = intval($ri['id_orden']);
                $orderIds[] = $oidItem;
                $appliedByOrder[$oidItem] = round(floatval($appliedByOrder[$oidItem] ?? 0) + max(0.0, floatval($ri['monto_aplicado_usd'] ?? 0)), 2);
            }
            $stIt->close();
        }
        if (empty($orderIds) && !empty($pago['id_orden_principal'])) {
            $oidPrin = intval($pago['id_orden_principal']);
            $orderIds[] = $oidPrin;
            $appliedByOrder[$oidPrin] = round(max(0.0, floatval($pago['monto_total_usd'] ?? 0)), 2);
        }

        if (in_array($nuevoEstadoPago, ['VERIFICADO', 'EN_REVISION'], true)) {
            $firstOrd = !empty($orderIds) ? intval($orderIds[0]) : 0;
            $dup = starfi_check_duplicate_waba_reference(
                $con,
                $firstOrd,
                (string)($pago['metodo_pago'] ?? ''),
                (string)($pago['referencia_pago'] ?? ''),
                $idPago,
                $orderIds
            );
            if ($dup !== null) {
                $rollbackTx();
                $dupLabel = !empty($dup['codigo_orden']) ? $dup['codigo_orden'] : ('#' . intval($dup['id']));
                return [
                    'status'             => 'error',
                    'duplicate'          => true,
                    'duplicate_order_id' => intval($dup['id']),
                    'message'            => "No se puede verificar: la referencia ya está asociada a $dupLabel.",
                ];
            }

            // Candado anti-sobrepago al verificar (QA-BUG-CRM9-01): bloquear cada orden FOR UPDATE y validar saldo pendiente contra otros pagos VERIFICADO
            $stLockOrdV = $con->prepare("SELECT * FROM waba_ordenes_cobro WHERE id = ? LIMIT 1 FOR UPDATE");
            $stOtherVer = $con->prepare(
                "SELECT COUNT(*) AS cnt_ver, COALESCE(SUM(pi.monto_aplicado_usd), 0) AS sum_ver
                 FROM waba_ordenes_pagos_items pi
                 INNER JOIN waba_ordenes_pagos p ON p.id = pi.id_pago
                 WHERE pi.id_orden = ?
                   AND p.id != ?
                   AND p.estado = 'VERIFICADO'
                 FOR UPDATE"
            );
            if (!$stLockOrdV || !$stOtherVer) {
                if ($stLockOrdV) $stLockOrdV->close();
                if ($stOtherVer) $stOtherVer->close();
                throw new RuntimeException('No se pudo preparar validación anti-sobrepago en verificación.');
            }
            foreach ($orderIds as $oidChk) {
                $stLockOrdV->bind_param("i", $oidChk);
                $stLockOrdV->execute();
                $rOrdV = $stLockOrdV->get_result();
                $ordRowV = ($rOrdV && $rOrdV->num_rows > 0) ? $rOrdV->fetch_assoc() : null;
                if (!$ordRowV) {
                    $stOtherVer->close();
                    $stLockOrdV->close();
                    $rollbackTx();
                    return ['status' => 'error', 'message' => "La orden #$oidChk asociada al pago ya no existe."];
                }
                $normOrdV     = starfi_normalize_waba_order_row($ordRowV, $con);
                $montoOrdTotal = round(max(0.0, floatval($normOrdV['monto_total'] ?? 0)), 2);
                $esteAplicado  = round(max(0.0, floatval($appliedByOrder[$oidChk] ?? 0)), 2);

                $stOtherVer->bind_param("ii", $oidChk, $idPago);
                $stOtherVer->execute();
                $rOv = $stOtherVer->get_result();
                $rowOv = $rOv ? $rOv->fetch_assoc() : null;
                $otrosVerCnt = intval($rowOv['cnt_ver'] ?? 0);
                $otrosVerUsd = round(max(0.0, floatval($rowOv['sum_ver'] ?? 0)), 2);

                if (($montoOrdTotal > 0 && (($otrosVerUsd + $esteAplicado) > ($montoOrdTotal + 0.009))) || ($montoOrdTotal <= 0 && $otrosVerCnt > 0)) {
                    $stOtherVer->close();
                    $stLockOrdV->close();
                    $rollbackTx();
                    return [
                        'status'    => 'error',
                        'code'      => 'SOBREPAGO_BLOQUEADO',
                        'http_code' => 409,
                        'message'   => "No se puede aprobar $codigoPago: la orden #$oidChk ya posee $" . number_format($otrosVerUsd, 2) . " USD verificados y aplicar $" . number_format($esteAplicado, 2) . " USD excedería su total ($" . number_format($montoOrdTotal, 2) . " USD).",
                    ];
                }
            }
            $stOtherVer->close();
            $stLockOrdV->close();
        }

        $uidParam = ($idUsuario > 0) ? $idUsuario : null;
        $motivoObs = ($nuevoEstadoPago === 'OBSERVADO_RECHAZADO') ? $textoLimpio : ($pago['motivo_observacion'] ?? null);
        $notasVer  = ($nuevoEstadoPago !== 'OBSERVADO_RECHAZADO' && $textoLimpio !== '') ? $textoLimpio : ($pago['notas_verificacion'] ?? null);

        $stUpP = $con->prepare(
            "UPDATE waba_ordenes_pagos
             SET estado = ?, motivo_observacion = ?, notas_verificacion = ?, verificado_por = ?, fecha_verificacion = NOW()
             WHERE id = ?"
        );
        if (!$stUpP) {
            throw new RuntimeException('No se pudo preparar actualización del pago.');
        }
        $stUpP->bind_param("sssii", $nuevoEstadoPago, $motivoObs, $notasVer, $uidParam, $idPago);
        if (!$stUpP->execute()) {
            $stUpP->close();
            throw new RuntimeException('No se pudo actualizar el estado del pago.');
        }
        $stUpP->close();

        $estadosOrdenes = [];
        foreach ($orderIds as $oidS) {
            $resSync = starfi_sync_order_from_payments($con, intval($oidS), $idPago);
            $estadosOrdenes[$oidS] = $resSync['estado'];
        }
        $firstOrdEstado = !empty($orderIds) ? ($estadosOrdenes[$orderIds[0]] ?? 'PENDIENTE') : 'PENDIENTE';

        $accionAudit = ($nuevoEstadoPago === 'VERIFICADO')
            ? 'VERIFICAR_PAGO_APROBAR'
            : (($nuevoEstadoPago === 'EN_REVISION') ? 'VERIFICAR_PAGO_EN_REVISION' : 'OBSERVAR_RECHAZAR_PAGO');

        registrar_auditoria(
            'waba_ordenes',
            $accionAudit,
            "Auditoría MASTER sobre pago $codigoPago: {$pago['estado']} -> $nuevoEstadoPago",
            [
                'id_pago'         => $idPago,
                'codigo_pago'     => $codigoPago,
                'estado'          => $pago['estado'],
                'referencia_pago' => $pago['referencia_pago'],
                'ordenes'         => $orderIds,
            ],
            [
                'id_pago'            => $idPago,
                'codigo_pago'        => $codigoPago,
                'estado'             => $nuevoEstadoPago,
                'motivo_observacion' => $motivoObs,
                'notas_verificacion' => $notasVer,
                'estados_ordenes'    => $estadosOrdenes,
            ],
            $con,
            $uidParam,
            $sedePago
        );

        if ($own_tx) {
            $con->commit();
            if (function_exists('starfi_tx_set_active')) {
                starfi_tx_set_active($con, false);
            }
        } else {
            @$con->query("RELEASE SAVEPOINT sp_waba_verify_pay_tx");
        }

        $moraSync = WabaBillingGuardService::evaluateAndSyncSedeMoraStatus($con, $sedePago, $uidParam);
        $sedeReactivada = !empty($moraSync['reactivada']);

        if ($nuevoEstadoPago === 'VERIFICADO') {
            $msg = "Pago $codigoPago verificado exitosamente (" . count($orderIds) . " factura(s) acreditada(s)).";
            if ($sedeReactivada) {
                $msg .= " La sucursal fue reactivada automáticamente (AL_DIA).";
            }
        } elseif ($nuevoEstadoPago === 'EN_REVISION') {
            $msg = "El pago $codigoPago fue marcado EN REVISIÓN administrativa.";
        } else {
            $msg = "El pago $codigoPago fue marcado como OBSERVADO / RECHAZADO conservando su historial. La sede ya puede enviar una subsanación.";
        }

        return [
            'status'           => 'success',
            'message'          => $msg,
            'id_pago'          => $idPago,
            'codigo_pago'      => $codigoPago,
            'estado_pago'      => $nuevoEstadoPago,
            'nuevo_estado'     => $firstOrdEstado,
            'estados_ordenes'  => $estadosOrdenes,
            'sede_reactivada'  => $sedeReactivada,
            'estado_sede_mora' => $moraSync['estado_facturacion'] ?? 'AL_DIA',
        ];
    } catch (Throwable $e) {
        $rollbackTx();
        starfi_log_exception('waba_ordenes', 'Excepción en starfi_verify_waba_payment_tx', [
            'id_pago' => $idPago,
            'detail'  => $e->getMessage(),
        ]);
        return ['status' => 'error', 'message' => 'No se pudo actualizar el estado del pago.'];
    }
}

/**
 * Registro/Reporte transaccional de pago de orden WABA con bloqueo FOR UPDATE,
 * validación anti-duplicidad de referencias y validación finfo <= 5 MB.
 */
function starfi_report_waba_payment(
    mysqli $con,
    int $idOrden,
    array $input,
    ?array $uploadedFile = null,
    int $idUsuario = 0,
    bool $esMaster = false,
    int $idSedeAgente = 0
): array {
    if ($idOrden <= 0) {
        return ['status' => 'error', 'message' => 'ID de orden no válido.'];
    }
    $colsPag = starfi_waba_table_columns($con, 'waba_ordenes_pagos');
    if (!empty($colsPag)) {
        $abonoCustom = (isset($input['monto_abono_usd']) && $input['monto_abono_usd'] !== '')
            ? floatval($input['monto_abono_usd'])
            : null;
        return starfi_register_waba_payment_tx(
            $con,
            [['id_orden' => $idOrden, 'monto_aplicado_usd' => $abonoCustom]],
            $input,
            $uploadedFile,
            $idUsuario,
            $esMaster,
            $idSedeAgente
        );
    }

    $metodoPago     = trim((string)($input['metodo_pago'] ?? ''));
    $referenciaPago = trim((string)($input['referencia_pago'] ?? ''));
    $fechaPagoIn    = trim((string)($input['fecha_pago'] ?? date('Y-m-d H:i:s')));
    $notasUsuario   = trim((string)($input['notas_pago'] ?? ''));
    $bancoEmisor    = trim((string)($input['banco_emisor'] ?? ''));
    $titularEmisor  = trim((string)($input['titular_emisor'] ?? ''));
    $telefonoEmisor = trim((string)($input['telefono_emisor'] ?? ''));
    $montoBs        = trim((string)($input['monto_bs'] ?? ''));

    if ($metodoPago === '') {
        return ['status' => 'error', 'message' => 'Debe seleccionar el Método de Pago.'];
    }
    if (strcasecmp($metodoPago, 'Efectivo') === 0 && $referenciaPago === '') {
        $referenciaPago = 'Entrega en Efectivo';
    }
    if ($referenciaPago === '') {
        return ['status' => 'error', 'message' => 'El número de Referencia / TxID / Confirmación es obligatorio para ' . $metodoPago . '.'];
    }

    $validatedReceipt = null;
    if (is_array($uploadedFile) && ($uploadedFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if (($uploadedFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return ['status' => 'error', 'message' => 'Error al recibir el archivo del comprobante.'];
        }
        $tmpFile  = (string)($uploadedFile['tmp_name'] ?? '');
        $fileSize = intval($uploadedFile['size'] ?? 0);
        if (PHP_SAPI !== 'cli' && ($tmpFile === '' || !is_uploaded_file($tmpFile))) {
            return ['status' => 'error', 'message' => 'Origen de carga de comprobante no válido.'];
        }
        $val = starfi_validate_waba_receipt_file($tmpFile, $fileSize);
        if (!$val['ok']) {
            return ['status' => 'error', 'message' => $val['message']];
        }
        $validatedReceipt = [
            'tmp_name' => $tmpFile,
            'ext'      => $val['ext'],
            'mime'     => $val['mime'],
        ];
    }

    $detallesMetodo = [];
    if ($bancoEmisor !== '') {
        $detallesMetodo[] = "Banco: $bancoEmisor";
    }
    if ($titularEmisor !== '') {
        $lblTit = (strcasecmp($metodoPago, 'Efectivo') === 0)
            ? 'Entregado/Recibido'
            : ((strcasecmp($metodoPago, 'Binance') === 0) ? 'Cuenta Binance' : 'Titular');
        $detallesMetodo[] = "$lblTit: $titularEmisor";
    }
    if ($telefonoEmisor !== '') {
        $detallesMetodo[] = "Tel/CI: $telefonoEmisor";
    }
    if ($montoBs !== '') {
        $detallesMetodo[] = "Monto Bs: $montoBs";
    }

    $prefijoDetalles = !empty($detallesMetodo) ? implode(' | ', $detallesMetodo) : '';
    if ($prefijoDetalles !== '' && $notasUsuario !== '') {
        $notasPago = (strpos($notasUsuario, $prefijoDetalles) === false)
            ? ($prefijoDetalles . " — " . $notasUsuario)
            : $notasUsuario;
    } elseif ($prefijoDetalles !== '') {
        $notasPago = $prefijoDetalles;
    } else {
        $notasPago = $notasUsuario;
    }

    $tsPago = strtotime($fechaPagoIn);
    $colsOrd = starfi_waba_table_columns($con, 'waba_ordenes_cobro');
    $fechaPagoType = strtolower((string)($colsOrd['fecha_pago']['Type'] ?? 'datetime'));
    $fechaPago = ($fechaPagoType === 'date')
        ? ($tsPago ? date('Y-m-d', $tsPago) : date('Y-m-d'))
        : ($tsPago ? date('Y-m-d H:i:s', $tsPago) : date('Y-m-d H:i:s'));

    $own_tx = !(function_exists('starfi_tx_is_active') && starfi_tx_is_active($con));
    if ($own_tx) {
        $con->begin_transaction();
        if (function_exists('starfi_tx_set_active')) {
            starfi_tx_set_active($con, true);
        }
    } else {
        @$con->query("SAVEPOINT sp_waba_report_payment");
    }

    $movedDestPath = null;
    try {
        $stmtOrd = $con->prepare("SELECT * FROM waba_ordenes_cobro WHERE id = ? LIMIT 1 FOR UPDATE");
        if (!$stmtOrd) {
            throw new RuntimeException('No se pudo bloquear la orden de cobro.');
        }
        $stmtOrd->bind_param("i", $idOrden);
        $stmtOrd->execute();
        $resOrd = $stmtOrd->get_result();
        $ordenRaw = ($resOrd && $resOrd->num_rows > 0) ? $resOrd->fetch_assoc() : null;
        $stmtOrd->close();

        if (!$ordenRaw) {
            if ($own_tx) {
                $con->rollback();
                if (function_exists('starfi_tx_set_active')) starfi_tx_set_active($con, false);
            } else {
                @$con->query("ROLLBACK TO SAVEPOINT sp_waba_report_payment");
            }
            return ['status' => 'error', 'message' => 'La orden especificada no existe.'];
        }

        $orden = starfi_normalize_waba_order_row($ordenRaw);
        $ordenSede = intval($orden['id_sede'] ?? 0);

        if (!$esMaster && $ordenSede !== $idSedeAgente) {
            if ($own_tx) {
                $con->rollback();
                if (function_exists('starfi_tx_set_active')) starfi_tx_set_active($con, false);
            } else {
                @$con->query("ROLLBACK TO SAVEPOINT sp_waba_report_payment");
            }
            return ['status' => 'error', 'message' => 'No tiene permiso para reportar pagos de otra sede.'];
        }

        $dup = starfi_check_duplicate_waba_reference($con, $idOrden, $metodoPago, $referenciaPago);
        if ($dup !== null) {
            if ($own_tx) {
                $con->rollback();
                if (function_exists('starfi_tx_set_active')) starfi_tx_set_active($con, false);
            } else {
                @$con->query("ROLLBACK TO SAVEPOINT sp_waba_report_payment");
            }
            $dupLabel = !empty($dup['codigo_orden']) ? $dup['codigo_orden'] : ('#' . intval($dup['id']));
            return [
                'status'             => 'error',
                'duplicate'          => true,
                'duplicate_order_id' => intval($dup['id']),
                'message'            => "La referencia de pago '$referenciaPago' ($metodoPago) ya fue registrada en la orden $dupLabel.",
            ];
        }

        $comprobanteRelPath = $orden['comprobante_ruta'] ?? null;
        if ($validatedReceipt !== null) {
            $uploadDir = __DIR__ . '/../../assets/uploads/comprobantes_waba';
            if (!is_dir($uploadDir)) {
                @mkdir($uploadDir, 0755, true);
            }
            $filename = 'pago_orden_' . $idOrden . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $validatedReceipt['ext'];
            $destPath = $uploadDir . '/' . $filename;
            $moved = false;
            if (is_uploaded_file($validatedReceipt['tmp_name'])) {
                $moved = @move_uploaded_file($validatedReceipt['tmp_name'], $destPath);
            } elseif (PHP_SAPI === 'cli' && is_file($validatedReceipt['tmp_name'])) {
                $moved = @copy($validatedReceipt['tmp_name'], $destPath);
            }
            if (!$moved) {
                throw new RuntimeException('No se pudo almacenar el comprobante en el servidor.');
            }
            $movedDestPath = $destPath;
            $comprobanteRelPath = 'assets/uploads/comprobantes_waba/' . $filename;
        }

        $nuevoEstado = 'EN_REVISION';
        if ($esMaster && !empty($input['estado_destino'])) {
            $estadoSolicitado = strtoupper(trim((string)$input['estado_destino']));
            if (in_array($estadoSolicitado, ['EN_REVISION', 'PAGADO'], true)) {
                $nuevoEstado = $estadoSolicitado;
            }
        }

        $setParts = ["`estado` = ?", "`metodo_pago` = ?", "`referencia_pago` = ?", "`fecha_pago` = ?"];
        $typesUp  = "ssss";
        $paramsUp = [$nuevoEstado, $metodoPago, $referenciaPago, $fechaPago];

        if (isset($colsOrd['notas_pago'])) {
            $setParts[] = "`notas_pago` = ?";
            $typesUp   .= "s";
            $paramsUp[] = $notasPago;
        }
        if (isset($colsOrd['observaciones_pago'])) {
            $setParts[] = "`observaciones_pago` = ?";
            $typesUp   .= "s";
            $paramsUp[] = $notasPago;
        }
        if (isset($colsOrd['monto_pagado_bs']) && $montoBs !== '') {
            $setParts[] = "`monto_pagado_bs` = ?";
            $typesUp   .= "s";
            $paramsUp[] = $montoBs;
        }
        if (isset($colsOrd['comprobante_ruta'])) {
            $setParts[] = "`comprobante_ruta` = ?";
            $typesUp   .= "s";
            $paramsUp[] = $comprobanteRelPath;
        }
        if (isset($colsOrd['comprobante_path'])) {
            $setParts[] = "`comprobante_path` = ?";
            $typesUp   .= "s";
            $paramsUp[] = $comprobanteRelPath;
        }
        $uidParam = ($idUsuario > 0) ? $idUsuario : null;
        if (isset($colsOrd['reportado_por'])) {
            $setParts[] = "`reportado_por` = COALESCE(`reportado_por`, ?)";
            $typesUp   .= "i";
            $paramsUp[] = $uidParam;
        }
        if ($nuevoEstado === 'PAGADO' && $esMaster) {
            if (isset($colsOrd['verificado_por'])) {
                $setParts[] = "`verificado_por` = ?";
                $typesUp   .= "i";
                $paramsUp[] = $uidParam;
            }
            if (isset($colsOrd['fecha_verificacion'])) {
                $setParts[] = "`fecha_verificacion` = NOW()";
            }
        }

        $typesUp   .= "i";
        $paramsUp[] = $idOrden;

        $sqlUp = "UPDATE `waba_ordenes_cobro` SET " . implode(", ", $setParts) . " WHERE `id` = ?";
        $stmtUp = $con->prepare($sqlUp);
        if (!$stmtUp) {
            starfi_log_exception('waba_ordenes', 'Error preparando UPDATE en starfi_report_waba_payment', ['errno' => $con->errno]);
            throw new RuntimeException('Error interno al preparar actualización de pago.');
        }
        $stmtUp->bind_param($typesUp, ...$paramsUp);
        if (!$stmtUp->execute()) {
            $sqlErrno = $stmtUp->errno;
            $stmtUp->close();
            starfi_log_exception('waba_ordenes', 'Error ejecutando UPDATE en starfi_report_waba_payment', ['id_orden' => $idOrden, 'errno' => $sqlErrno]);
            throw new RuntimeException('No se pudo guardar el registro de pago.');
        }
        $stmtUp->close();

        $datosAnteriores = [
            'id_orden'         => $idOrden,
            'estado'           => $orden['estado'] ?? null,
            'metodo_pago'      => $orden['metodo_pago'] ?? null,
            'referencia_pago'  => $orden['referencia_pago'] ?? null,
            'comprobante_ruta' => $orden['comprobante_ruta'] ?? null,
        ];
        $datosNuevos = [
            'id_orden'         => $idOrden,
            'estado'           => $nuevoEstado,
            'metodo_pago'      => $metodoPago,
            'referencia_pago'  => $referenciaPago,
            'fecha_pago'       => $fechaPago,
            'comprobante_ruta' => $comprobanteRelPath,
        ];
        registrar_auditoria(
            'waba_ordenes',
            'REPORTAR_PAGO',
            "Pago reportado en orden #$idOrden ($metodoPago / Ref: $referenciaPago)",
            $datosAnteriores,
            $datosNuevos,
            $con,
            $uidParam,
            $ordenSede
        );

        if ($own_tx) {
            $con->commit();
            if (function_exists('starfi_tx_set_active')) {
                starfi_tx_set_active($con, false);
            }
        } else {
            @$con->query("RELEASE SAVEPOINT sp_waba_report_payment");
        }

        $moraSync = WabaBillingGuardService::evaluateAndSyncSedeMoraStatus($con, $ordenSede, $uidParam);
        $sedeReactivada = !empty($moraSync['reactivada']);

        $msgOk = ($nuevoEstado === 'PAGADO')
            ? "El pago de la orden #$idOrden ha sido registrado y verificado como PAGADO." . ($sedeReactivada ? " La sede fue reactivada automáticamente (AL_DIA)." : "")
            : "El pago de la orden #$idOrden fue reportado exitosamente y quedó PENDIENTE POR REVISIÓN del administrador MASTER.";

        return [
            'status'           => 'success',
            'message'          => $msgOk,
            'nuevo_estado'     => $nuevoEstado,
            'sede_reactivada'  => $sedeReactivada,
            'estado_sede_mora' => $moraSync['estado_facturacion'] ?? 'AL_DIA',
            'comprobante_ruta' => $comprobanteRelPath,
            'comprobante_path' => $comprobanteRelPath,
            'comprobante_url'  => starfi_waba_receipt_secure_url($comprobanteRelPath),
        ];
    } catch (Throwable $e) {
        if ($movedDestPath !== null && is_file($movedDestPath)) {
            @unlink($movedDestPath);
        }
        if ($own_tx) {
            @$con->rollback();
            if (function_exists('starfi_tx_set_active')) {
                starfi_tx_set_active($con, false);
            }
        } else {
            @$con->query("ROLLBACK TO SAVEPOINT sp_waba_report_payment");
        }
        starfi_log_exception('waba_ordenes', 'Excepción en starfi_report_waba_payment', [
            'id_orden' => $idOrden,
            'detail'   => $e->getMessage(),
        ]);
        return ['status' => 'error', 'message' => 'No se pudo procesar el reporte de pago en este momento.'];
    }
}

/**
 * Verificación / Auditoría transaccional de Pago por MASTER con bloqueo FOR UPDATE
 * y validación anti-duplicidad de referencias al aprobar o pasar a revisión.
 */
function starfi_verify_waba_payment(
    mysqli $con,
    int $idOrden,
    string $decision,
    string $notasVerificacion = '',
    int $idUsuario = 0
): array {
    if ($idOrden <= 0) {
        return ['status' => 'error', 'message' => 'ID de orden inválido.'];
    }

    $decisionNorm = strtoupper(trim($decision ?: 'APROBAR'));
    if (!in_array($decisionNorm, ['APROBAR', 'EN_REVISION', 'RECHAZAR', 'OBSERVAR', 'OBSERVADO_RECHAZADO'], true)) {
        $decisionNorm = 'RECHAZAR';
    }
    if (in_array($decisionNorm, ['RECHAZAR', 'OBSERVAR', 'OBSERVADO_RECHAZADO'], true) && mb_strlen(trim($notasVerificacion), 'UTF-8') < 4) {
        return [
            'status'  => 'error',
            'code'    => 'MOTIVO_OBLIGATORIO',
            'message' => 'Debe indicar obligatoriamente el motivo de observación o rechazo (mínimo 4 caracteres).',
        ];
    }

    // Si existe registro transaccional en waba_ordenes_pagos vinculado a esta orden, delegar al motor trazable OT 2/5
    $colsPag = starfi_waba_table_columns($con, 'waba_ordenes_pagos');
    if (!empty($colsPag)) {
        $stFindP = @$con->prepare(
            "SELECT p.id
             FROM waba_ordenes_pagos p
             INNER JOIN waba_ordenes_pagos_items pi ON pi.id_pago = p.id
             WHERE pi.id_orden = ?
             ORDER BY FIELD(p.estado, 'REPORTADO', 'EN_REVISION', 'VERIFICADO', 'OBSERVADO_RECHAZADO'), p.id DESC
             LIMIT 1"
        );
        if ($stFindP) {
            $stFindP->bind_param("i", $idOrden);
            if (@$stFindP->execute()) {
                $rFp = $stFindP->get_result();
                if ($rFp && ($rowFp = $rFp->fetch_assoc())) {
                    $idPagoVinc = intval($rowFp['id']);
                    $stFindP->close();
                    return starfi_verify_waba_payment_tx($con, $idPagoVinc, $decisionNorm, $notasVerificacion, $idUsuario);
                }
            }
            $stFindP->close();
        }
    }

    $colsOrd = starfi_waba_table_columns($con, 'waba_ordenes_cobro');
    $own_tx = !(function_exists('starfi_tx_is_active') && starfi_tx_is_active($con));
    if ($own_tx) {
        $con->begin_transaction();
        if (function_exists('starfi_tx_set_active')) {
            starfi_tx_set_active($con, true);
        }
    } else {
        @$con->query("SAVEPOINT sp_waba_verify_payment");
    }

    try {
        $stmtOrd = $con->prepare("SELECT * FROM waba_ordenes_cobro WHERE id = ? LIMIT 1 FOR UPDATE");
        if (!$stmtOrd) {
            throw new RuntimeException('No se pudo bloquear la orden para verificación.');
        }
        $stmtOrd->bind_param("i", $idOrden);
        $stmtOrd->execute();
        $resOrd = $stmtOrd->get_result();
        $ordRaw = ($resOrd && $resOrd->num_rows > 0) ? $resOrd->fetch_assoc() : null;
        $stmtOrd->close();

        if (!$ordRaw) {
            if ($own_tx) {
                $con->rollback();
                if (function_exists('starfi_tx_set_active')) starfi_tx_set_active($con, false);
            } else {
                @$con->query("ROLLBACK TO SAVEPOINT sp_waba_verify_payment");
            }
            return ['status' => 'error', 'message' => 'Orden no encontrada.'];
        }

        $ord = starfi_normalize_waba_order_row($ordRaw);
        $ordenSede = intval($ord['id_sede'] ?? 0);

        if (in_array($decisionNorm, ['APROBAR', 'EN_REVISION'], true)) {
            $dup = starfi_check_duplicate_waba_reference(
                $con,
                $idOrden,
                (string)($ord['metodo_pago'] ?? ''),
                (string)($ord['referencia_pago'] ?? '')
            );
            if ($dup !== null) {
                if ($own_tx) {
                    $con->rollback();
                    if (function_exists('starfi_tx_set_active')) starfi_tx_set_active($con, false);
                } else {
                    @$con->query("ROLLBACK TO SAVEPOINT sp_waba_verify_payment");
                }
                $dupLabel = !empty($dup['codigo_orden']) ? $dup['codigo_orden'] : ('#' . intval($dup['id']));
                return [
                    'status'             => 'error',
                    'duplicate'          => true,
                    'duplicate_order_id' => intval($dup['id']),
                    'message'            => "No se puede aprobar: la referencia de pago ya está asociada a la orden $dupLabel.",
                ];
            }
        }

        $notasFinal = (string)($ord['notas_pago'] ?? '');
        $notasVerifClean = trim($notasVerificacion);
        if ($notasVerifClean !== '') {
            if ($decisionNorm === 'APROBAR') {
                $prefix = '[Verificado MASTER]: ';
            } elseif ($decisionNorm === 'EN_REVISION') {
                $prefix = '[En Revisión MASTER]: ';
            } else {
                $prefix = '[Observación Rechazo MASTER]: ';
            }
            $notasFinal = trim($notasFinal . "\n" . $prefix . $notasVerifClean);
        }

        if ($decisionNorm === 'APROBAR') {
            $nuevoEstado = 'PAGADO';
            $msg = "Pago verificado correctamente. La orden #$idOrden ahora está marcada como PAGADO.";
        } elseif ($decisionNorm === 'EN_REVISION') {
            $nuevoEstado = 'EN_REVISION';
            $msg = "La orden #$idOrden fue colocada en estado PAGADA (PENDIENTE POR REVISIÓN).";
        } else {
            $nuevoEstado = 'PENDIENTE';
            $msg = "El reporte de pago fue rechazado y la orden #$idOrden regresó a estado PENDIENTE.";
        }

        $setParts = ["`estado` = ?"];
        $typesUp  = "s";
        $paramsUp = [$nuevoEstado];

        if (isset($colsOrd['notas_pago'])) {
            $setParts[] = "`notas_pago` = ?";
            $typesUp   .= "s";
            $paramsUp[] = $notasFinal;
        }
        if (isset($colsOrd['observaciones_pago'])) {
            $setParts[] = "`observaciones_pago` = ?";
            $typesUp   .= "s";
            $paramsUp[] = $notasFinal;
        }
        $uidParam = ($idUsuario > 0) ? $idUsuario : null;
        if (isset($colsOrd['verificado_por'])) {
            if ($decisionNorm === 'APROBAR') {
                $setParts[] = "`verificado_por` = ?";
                $typesUp   .= "i";
                $paramsUp[] = $uidParam;
            } else {
                $setParts[] = "`verificado_por` = NULL";
            }
        }
        if (isset($colsOrd['fecha_verificacion'])) {
            $setParts[] = ($decisionNorm === 'APROBAR') ? "`fecha_verificacion` = NOW()" : "`fecha_verificacion` = NULL";
        }

        $typesUp   .= "i";
        $paramsUp[] = $idOrden;

        $stmt = $con->prepare("UPDATE `waba_ordenes_cobro` SET " . implode(", ", $setParts) . " WHERE `id` = ?");
        if (!$stmt) {
            throw new RuntimeException('No se pudo preparar la actualización de verificación.');
        }
        $stmt->bind_param($typesUp, ...$paramsUp);
        if (!$stmt->execute()) {
            $sqlErrno = $stmt->errno;
            $stmt->close();
            starfi_log_exception('waba_ordenes', 'Error ejecutando verify_payment', ['id_orden' => $idOrden, 'errno' => $sqlErrno]);
            throw new RuntimeException('No se pudo actualizar el estado de verificación.');
        }
        $stmt->close();

        registrar_auditoria(
            'waba_ordenes',
            'VERIFICAR_PAGO_' . $decisionNorm,
            "Verificación MASTER sobre orden #$idOrden: $decisionNorm -> $nuevoEstado",
            [
                'id_orden'        => $idOrden,
                'estado'          => $ord['estado'] ?? null,
                'metodo_pago'     => $ord['metodo_pago'] ?? null,
                'referencia_pago' => $ord['referencia_pago'] ?? null,
            ],
            [
                'id_orden'           => $idOrden,
                'estado'             => $nuevoEstado,
                'decision'           => $decisionNorm,
                'notas_verificacion' => $notasVerifClean,
            ],
            $con,
            $uidParam,
            $ordenSede
        );

        if ($own_tx) {
            $con->commit();
            if (function_exists('starfi_tx_set_active')) {
                starfi_tx_set_active($con, false);
            }
        } else {
            @$con->query("RELEASE SAVEPOINT sp_waba_verify_payment");
        }

        $moraSync = WabaBillingGuardService::evaluateAndSyncSedeMoraStatus($con, $ordenSede, $uidParam);
        $sedeReactivada = !empty($moraSync['reactivada']);
        if ($sedeReactivada && $decisionNorm === 'APROBAR') {
            $msg .= ' La sucursal fue reactivada automáticamente (AL_DIA) para envíos de WhatsApp API.';
        }

        return [
            'status'           => 'success',
            'message'          => $msg,
            'nuevo_estado'     => $nuevoEstado,
            'sede_reactivada'  => $sedeReactivada,
            'estado_sede_mora' => $moraSync['estado_facturacion'] ?? 'AL_DIA',
        ];
    } catch (Throwable $e) {
        if ($own_tx) {
            @$con->rollback();
            if (function_exists('starfi_tx_set_active')) {
                starfi_tx_set_active($con, false);
            }
        } else {
            @$con->query("ROLLBACK TO SAVEPOINT sp_waba_verify_payment");
        }
        starfi_log_exception('waba_ordenes', 'Excepción en starfi_verify_waba_payment', [
            'id_orden' => $idOrden,
            'detail'   => $e->getMessage(),
        ]);
        return ['status' => 'error', 'message' => 'No se pudo actualizar el estado de verificación.'];
    }
}

/**
 * Motor Unificado de Conciliación Híbrida por Sede (100% mysqli_prepare()).
 */
function conciliar_consumo_sede($con, $id_sede, $fecha_desde, $fecha_hasta) {
    $id_sede = intval($id_sede);
    if ($id_sede <= 0 || empty($fecha_desde) || empty($fecha_hasta)) {
        return ['status' => 'error', 'message' => 'Parámetros de conciliación inválidos'];
    }

    $hoy_ymd = date('Y-m-d');
    $fecha_hasta_meta = ($fecha_hasta > $hoy_ymd) ? $hoy_ymd : $fecha_hasta;
    $start_ts = strtotime($fecha_desde . " 00:00:00");
    $end_ts   = strtotime($fecha_hasta_meta . " 23:59:59");
    if ($start_ts > $end_ts) {
        $start_ts = strtotime('-7 days', $end_ts);
    }
    $desde_dt = date('Y-m-d', strtotime($fecha_desde)) . " 00:00:00";
    $hasta_dt = date('Y-m-d', strtotime($fecha_hasta)) . " 23:59:59";

    $lineas = [];
    $waba_ids = [];
    $phone_numbers_clean = [];
    $phone_ids = [];

    $colsLin = starfi_waba_table_columns($con, 'lineas_whatsapp');
    $hasMetaTelId = isset($colsLin['meta_telefono_id']);

    $sqlLin = $hasMetaTelId
        ? "SELECT id, numero_telefono, meta_app_id, meta_telefono_id, meta_token, id_negocio, estado FROM lineas_whatsapp WHERE id_sede = ? ORDER BY (estado = 'ACTIVO') DESC, id ASC"
        : "SELECT id, numero_telefono, meta_app_id, '' AS meta_telefono_id, meta_token, id_negocio, estado FROM lineas_whatsapp WHERE id_sede = ? ORDER BY (estado = 'ACTIVO') DESC, id ASC";

    $stmtLin = $con->prepare($sqlLin);
    if ($stmtLin) {
        $stmtLin->bind_param("i", $id_sede);
        $stmtLin->execute();
        $resLin = $stmtLin->get_result();
        while ($resLin && ($l = $resLin->fetch_assoc())) {
            $lineas[] = $l;
            if (!empty($l['id_negocio'])) {
                $waba_ids[$l['id_negocio']] = starfi_resolve_meta_oauth_token($l['meta_token'] ?? '');
            }
            if (!empty($l['numero_telefono'])) {
                $clean_num = preg_replace('/\D+/', '', (string)$l['numero_telefono']);
                if ($clean_num !== '') {
                    $phone_numbers_clean[$clean_num] = true;
                }
            }
            if (!empty($l['meta_telefono_id'])) {
                $phone_ids[$l['meta_telefono_id']] = true;
            }
            if (!empty($l['meta_app_id'])) {
                $phone_ids[$l['meta_app_id']] = true;
            }
        }
        $stmtLin->close();
    }

    if (empty($waba_ids)) {
        return ['status' => 'error', 'message' => 'Sede sin cuenta WABA (id_negocio) configurada en líneas de WhatsApp'];
    }

    $primary_waba_id = array_key_first($waba_ids);

    $tipo_tarifa  = 'PORCENTAJE';
    $valor_tarifa = 10.00;
    $limite_fact  = 0.00;
    $colsTar = starfi_waba_table_columns($con, 'waba_tarifas_sede');
    if (isset($colsTar['tipo_tarifa']) && isset($colsTar['valor'])) {
        $stmtTar = $con->prepare("SELECT tipo_tarifa, valor, limite_facturacion FROM waba_tarifas_sede WHERE id_sede = ? LIMIT 1");
        if ($stmtTar) {
            $stmtTar->bind_param("i", $id_sede);
            $stmtTar->execute();
            $resTar = $stmtTar->get_result();
            if ($resTar && ($rowT = $resTar->fetch_assoc())) {
                $tipo_tarifa  = $rowT['tipo_tarifa'] ?: 'PORCENTAJE';
                $valor_tarifa = floatval($rowT['valor']);
                $limite_fact  = floatval($rowT['limite_facturacion'] ?? 0);
            }
            $stmtTar->close();
        }
    } elseif (isset($colsTar['limite_facturacion'])) {
        $stmtTar = $con->prepare("SELECT limite_facturacion FROM waba_tarifas_sede WHERE id_sede = ? LIMIT 1");
        if ($stmtTar) {
            $stmtTar->bind_param("i", $id_sede);
            $stmtTar->execute();
            $resTar = $stmtTar->get_result();
            if ($resTar && ($rowT = $resTar->fetch_assoc())) {
                $limite_fact = floatval($rowT['limite_facturacion'] ?? 0);
            }
            $stmtTar->close();
        }
    }

    $costo_unit_mkt_ref  = 0.0700;
    $costo_unit_util_ref = 0.0150;
    if (starfi_waba_table_exists($con, 'campanas_cuotas_sede')) {
        $stmtCuota = $con->prepare("SELECT costo_marketing_usd, costo_utility_usd FROM campanas_cuotas_sede WHERE id_sede = ? LIMIT 1");
        if ($stmtCuota) {
            $stmtCuota->bind_param("i", $id_sede);
            $stmtCuota->execute();
            $resCuota = $stmtCuota->get_result();
            if ($resCuota && ($rc = $resCuota->fetch_assoc())) {
                if (floatval($rc['costo_marketing_usd']) > 0) $costo_unit_mkt_ref = floatval($rc['costo_marketing_usd']);
                if (floatval($rc['costo_utility_usd']) > 0)   $costo_unit_util_ref = floatval($rc['costo_utility_usd']);
            }
            $stmtCuota->close();
        }
    }

    $costo_meta_api_por_cat = [
        'MARKETING'      => 0.0,
        'UTILITY'        => 0.0,
        'AUTHENTICATION' => 0.0,
        'SERVICE'        => 0.0,
    ];
    $mensajes_meta_api = 0;
    static $meta_api_mem_cache = [];

    $stmtShared = $con->prepare("SELECT COUNT(DISTINCT id_sede) AS total_sedes FROM lineas_whatsapp WHERE id_negocio = ? AND estado = 'ACTIVO'");

    foreach ($waba_ids as $waba_id => $line_token) {
        $token_to_use = starfi_resolve_meta_oauth_token($line_token);
        $total_sedes_waba = 1;
        if ($stmtShared) {
            $wabaStr = (string)$waba_id;
            $stmtShared->bind_param("s", $wabaStr);
            $stmtShared->execute();
            $resSh = $stmtShared->get_result();
            if ($resSh && ($rs = $resSh->fetch_assoc())) {
                $total_sedes_waba = max(1, intval($rs['total_sedes']));
            }
        }

        $wabaEnc = rawurlencode((string)$waba_id);
        $fields_req = ($total_sedes_waba > 1)
            ? "pricing_analytics.start($start_ts).end($end_ts).granularity(DAILY).dimensions(PRICING_CATEGORY,PHONE),analytics.start($start_ts).end($end_ts).granularity(DAY)"
            : "pricing_analytics.start($start_ts).end($end_ts).granularity(DAILY).dimensions(PRICING_CATEGORY),analytics.start($start_ts).end($end_ts).granularity(DAY)";

        $cache_key_waba = $waba_id . '_' . $start_ts . '_' . $end_ts . '_' . $total_sedes_waba;
        if (isset($meta_api_mem_cache[$cache_key_waba])) {
            $resp = $meta_api_mem_cache[$cache_key_waba];
        } else {
            $inTxConc = (function_exists('starfi_tx_is_active') && starfi_tx_is_active($con));
            $headers = ["Authorization: Bearer " . $token_to_use, "Content-Type: application/json"];
            $resp = (!$inTxConc && $token_to_use !== '' && $token_to_use !== 'temp_token')
                ? starfi_waba_http_request("https://graph.facebook.com/v23.0/$wabaEnc?fields=$fields_req", $headers)
                : null;

            if (!$inTxConc && is_array($resp) && isset($resp['error']) && $total_sedes_waba > 1 && $token_to_use !== '' && $token_to_use !== 'temp_token') {
                $fields_basic = "pricing_analytics.start($start_ts).end($end_ts).granularity(DAILY).dimensions(PRICING_CATEGORY),analytics.start($start_ts).end($end_ts).granularity(DAY)";
                $resp = starfi_waba_http_request("https://graph.facebook.com/v23.0/$wabaEnc?fields=$fields_basic", $headers);
            }
            $meta_api_mem_cache[$cache_key_waba] = $resp;
        }

        if (is_array($resp) && !isset($resp['error'])) {
            $points = $resp['pricing_analytics']['data'][0]['data_points'] ?? [];
            foreach ($points as $dp) {
                if (!empty($dp['phone'])) {
                    $dp_phone = preg_replace('/\D+/', '', strval($dp['phone']));
                    if (!empty($phone_numbers_clean) && !isset($phone_numbers_clean[$dp_phone]) && !isset($phone_ids[$dp['phone']])) {
                        $matched_phone = false;
                        foreach (array_keys($phone_numbers_clean) as $sede_num) {
                            if (strlen($sede_num) >= 8 && strlen($dp_phone) >= 8 && substr($sede_num, -8) === substr($dp_phone, -8)) {
                                $matched_phone = true;
                                break;
                            }
                        }
                        if (!$matched_phone) {
                            continue;
                        }
                    }
                } elseif ($total_sedes_waba > 1) {
                    continue;
                }

                $cat = strtoupper($dp['pricing_category'] ?? ($dp['category'] ?? 'MARKETING'));
                $c   = floatval($dp['cost'] ?? 0);
                if (!isset($costo_meta_api_por_cat[$cat])) {
                    $costo_meta_api_por_cat[$cat] = 0.0;
                }
                $costo_meta_api_por_cat[$cat] += $c;
            }

            if ($total_sedes_waba <= 1) {
                $analytics_pts = $resp['analytics']['data_points'] ?? ($resp['analytics']['data'][0]['data_points'] ?? []);
                foreach ($analytics_pts as $dp) {
                    if (isset($dp['sent'])) {
                        $mensajes_meta_api += intval($dp['sent']);
                    }
                }
            }
        }
    }
    if ($stmtShared) {
        $stmtShared->close();
    }

    $cat_details = [
        'MARKETING'      => ['nombre' => 'Mensajes de Marketing (Campañas y Difusión)',   'volumen' => 0, 'costo' => 0.0, 'pagados' => 0, 'gratuitos' => 0],
        'UTILITY'        => ['nombre' => 'Mensajes de Utilidad (Notificaciones)',         'volumen' => 0, 'costo' => 0.0, 'pagados' => 0, 'gratuitos' => 0],
        'AUTHENTICATION' => ['nombre' => 'Mensajes de Autenticación',                     'volumen' => 0, 'costo' => 0.0, 'pagados' => 0, 'gratuitos' => 0],
        'SERVICE'        => ['nombre' => 'Mensajes de Servicio y Atención (Bandeja/Bot)', 'volumen' => 0, 'costo' => 0.0, 'pagados' => 0, 'gratuitos' => 0],
    ];
    $costo_local_por_cat = [
        'MARKETING'      => 0.0,
        'UTILITY'        => 0.0,
        'AUTHENTICATION' => 0.0,
        'SERVICE'        => 0.0,
    ];

    $camp_ids_active = [];
    $hasCampDest = starfi_waba_table_exists($con, 'campanas_difusion_destinatarios');
    $colsCamp    = $hasCampDest ? starfi_waba_table_columns($con, 'campanas_difusion') : [];
    $colsDest    = $hasCampDest ? starfi_waba_table_columns($con, 'campanas_difusion_destinatarios') : [];

    if ($hasCampDest && !empty($colsDest)) {
        $catExpr   = isset($colsCamp['template_category']) ? "c.template_category" : (isset($colsCamp['categoria_meta']) ? "c.categoria_meta" : "''");
        $dateCamp  = isset($colsCamp['fecha_creacion']) ? "c.fecha_creacion" : "c.created_at";
        $costExpr  = isset($colsDest['costo_usd'])
            ? "CASE WHEN d.costo_usd > 0 THEN d.costo_usd WHEN c.costo_unitario_usd > 0 THEN c.costo_unitario_usd ELSE ? END"
            : "CASE WHEN c.costo_unitario_usd > 0 THEN c.costo_unitario_usd ELSE ? END";
        $sedeWhere = isset($colsDest['id_sede'])
            ? "(d.id_sede = ? OR (d.id_sede = 0 AND c.id_sede = ?))"
            : "c.id_sede = ?";

        $sqlCamp = "SELECT 
                        UPPER(COALESCE(NULLIF($catExpr, ''), 'MARKETING')) AS cat,
                        COUNT(d.id) AS vol,
                        SUM($costExpr) AS costo_camp,
                        GROUP_CONCAT(DISTINCT d.id_campana) AS camp_ids
                    FROM campanas_difusion_destinatarios d
                    LEFT JOIN campanas_difusion c ON d.id_campana = c.id
                    WHERE $sedeWhere
                      AND d.estado_envio IN ('ENVIADO', 'ENTREGADO', 'LEIDO', 'RESPONDIDO')
                      AND (
                          (d.fecha_envio >= ? AND d.fecha_envio <= ?)
                          OR (d.fecha_envio IS NULL AND $dateCamp >= ? AND $dateCamp <= ?)
                      )
                    GROUP BY cat";

        $stmtCamp = $con->prepare($sqlCamp);
        if ($stmtCamp) {
            if (isset($colsDest['id_sede'])) {
                $stmtCamp->bind_param("diissss", $costo_unit_mkt_ref, $id_sede, $id_sede, $desde_dt, $hasta_dt, $desde_dt, $hasta_dt);
            } else {
                $stmtCamp->bind_param("dissss", $costo_unit_mkt_ref, $id_sede, $desde_dt, $hasta_dt, $desde_dt, $hasta_dt);
            }
            $stmtCamp->execute();
            $resCamp = $stmtCamp->get_result();
            while ($resCamp && ($rc = $resCamp->fetch_assoc())) {
                $cat = $rc['cat'] ?: 'MARKETING';
                if (!empty($rc['camp_ids'])) {
                    foreach (explode(',', (string)$rc['camp_ids']) as $cid) {
                        $cid_int = intval($cid);
                        if ($cid_int > 0) {
                            $camp_ids_active[$cid_int] = $cid_int;
                        }
                    }
                }
                if (!isset($cat_details[$cat])) {
                    $cat_details[$cat] = ['nombre' => 'Mensajes ' . ucfirst(strtolower($cat)), 'volumen' => 0, 'costo' => 0.0, 'pagados' => 0, 'gratuitos' => 0];
                    $costo_local_por_cat[$cat] = 0.0;
                }
                $vol_c   = intval($rc['vol']);
                $costo_c = floatval($rc['costo_camp']);
                $cat_details[$cat]['volumen'] += $vol_c;
                $cat_details[$cat]['pagados'] += $vol_c;
                $costo_local_por_cat[$cat]    += $costo_c;
            }
            $stmtCamp->close();
        }
    }

    $exclude_camp_wamid_sql = "";
    $msgTypes  = "iss";
    $msgParams = [$id_sede, $desde_dt, $hasta_dt];

    if ($hasCampDest && !empty($camp_ids_active)) {
        $placeholders = implode(',', array_fill(0, count($camp_ids_active), '?'));
        $convJoinCond = isset($colsDest['id_conversacion'])
            ? "AND (d2.id_conversacion = m.id_conversacion OR d2.id_conversacion = 0)"
            : "";
        $exclude_camp_wamid_sql = " AND (
            m.origen != 'API_TRANSACCIONAL'
            OR m.id_mensaje_meta IS NULL
            OR m.id_mensaje_meta = ''
            OR NOT EXISTS (
                SELECT 1 FROM campanas_difusion_destinatarios d2
                WHERE d2.id_campana IN ($placeholders)
                  $convJoinCond
                  AND d2.id_mensaje_meta COLLATE utf8mb4_unicode_ci = m.id_mensaje_meta COLLATE utf8mb4_unicode_ci
            )
        )";
        foreach ($camp_ids_active as $cidInt) {
            $msgTypes   .= "i";
            $msgParams[] = intval($cidInt);
        }
    }

    $q_msg = "SELECT 
                UPPER(COALESCE(NULLIF(m.categoria_meta, ''), 
                    CASE WHEN m.origen = 'API_TRANSACCIONAL' THEN 'UTILITY' ELSE 'SERVICE' END
                )) AS cat,
                COUNT(m.id) AS vol,
                SUM(CASE WHEN m.es_pagado = 1 THEN 1 ELSE 0 END) AS pag,
                SUM(CASE WHEN m.es_pagado = 0 OR m.es_pagado IS NULL THEN 1 ELSE 0 END) AS grat,
                SUM(COALESCE(m.costo_meta_estimado, 0)) AS costo_est
              FROM mensajes_y_eventos m
              JOIN conversaciones conv ON m.id_conversacion = conv.id
              JOIN lineas_whatsapp l ON conv.id_linea = l.id
              WHERE l.id_sede = ?
                AND m.origen != 'CLIENTE'
                AND COALESCE(m.estado_envio, '') != 'FALLIDO'
                AND m.timestamp >= ?
                AND m.timestamp <= ?
                $exclude_camp_wamid_sql
              GROUP BY cat";

    $stmtMsg = $con->prepare($q_msg);
    if ($stmtMsg) {
        $stmtMsg->bind_param($msgTypes, ...$msgParams);
        $stmtMsg->execute();
        $resMsg = $stmtMsg->get_result();
        while ($resMsg && ($rm = $resMsg->fetch_assoc())) {
            $cat = $rm['cat'] ?: 'SERVICE';
            if (!isset($cat_details[$cat])) {
                $cat_details[$cat] = ['nombre' => 'Mensajes ' . ucfirst(strtolower($cat)), 'volumen' => 0, 'costo' => 0.0, 'pagados' => 0, 'gratuitos' => 0];
                $costo_local_por_cat[$cat] = 0.0;
            }
            $vol_m  = intval($rm['vol']);
            $pag_m  = intval($rm['pag']);
            $grat_m = intval($rm['grat']);
            $c_est  = floatval($rm['costo_est']);

            if ($c_est <= 0 && $pag_m > 0) {
                $unit_fallback = ($cat === 'MARKETING') ? $costo_unit_mkt_ref : (($cat === 'UTILITY' || $cat === 'AUTHENTICATION') ? $costo_unit_util_ref : 0.0);
                $c_est = $pag_m * $unit_fallback;
            }

            $cat_details[$cat]['volumen']   += $vol_m;
            $cat_details[$cat]['pagados']   += $pag_m;
            $cat_details[$cat]['gratuitos'] += $grat_m;
            $costo_local_por_cat[$cat]      += $c_est;
        }
        $stmtMsg->close();
    }

    $costo_meta_total    = 0.0;
    $volumen_local_total = 0;

    foreach ($cat_details as $cat => &$cd) {
        $c_api = floatval($costo_meta_api_por_cat[$cat] ?? 0.0);
        $c_loc = floatval($costo_local_por_cat[$cat] ?? 0.0);
        $costo_cat = ($c_api > 0 && $c_api >= $c_loc) ? $c_api : $c_loc;
        $cd['costo'] = round($costo_cat, 4);
        $costo_meta_total    += $cd['costo'];
        $volumen_local_total += $cd['volumen'];
    }
    unset($cd);

    $mensajes_totales = max($volumen_local_total, $mensajes_meta_api);
    if ($volumen_local_total === 0 && ($mensajes_totales > 0 || $costo_meta_total > 0)) {
        $cat_details['MARKETING']['volumen'] = $mensajes_totales;
        $cat_details['MARKETING']['pagados'] = $mensajes_totales;
    }

    $valor_tarifa = max(0.0, floatval($valor_tarifa));
    if ($tipo_tarifa === 'PORCENTAJE') {
        $costo_final = $costo_meta_total * (1 + ($valor_tarifa / 100));
        $margen      = $costo_final - $costo_meta_total;
    } elseif ($tipo_tarifa === 'FIJA') {
        $margen      = $mensajes_totales * $valor_tarifa;
        $costo_final = $costo_meta_total + $margen;
    } elseif ($tipo_tarifa === 'PORCENTAJE_VOLUMEN') {
        $p           = $mensajes_totales > 1000 ? ($valor_tarifa / 2) : $valor_tarifa;
        $costo_final = $costo_meta_total * (1 + ($p / 100));
        $margen      = $costo_final - $costo_meta_total;
    } else {
        $costo_final = $costo_meta_total * 1.10;
        $margen      = $costo_final - $costo_meta_total;
    }
    $margen      = max(0.0, $margen);
    $costo_final = max($costo_meta_total, $costo_final);

    return [
        'status'           => 'success',
        'waba_id'          => $primary_waba_id,
        'mensajes_totales' => $mensajes_totales,
        'costo_meta'       => round($costo_meta_total, 4),
        'margen'           => round($margen, 4),
        'costo_final'      => round($costo_final, 2),
        'tipo_tarifa'      => $tipo_tarifa,
        'valor_tarifa'     => $valor_tarifa,
        'limite_fact'      => $limite_fact,
        'cat_details'      => $cat_details,
    ];
}

/**
 * Envía notificaciones de orden de cobro (WhatsApp + Email) usando mysqli_prepare() y timeouts <= 8s.
 */
function starfi_notify_waba_order(
    mysqli $con,
    int $id_orden,
    int $id_sede,
    string $fecha_desde,
    string $fecha_hasta,
    float $costo_final,
    string $waba_id = '',
    bool $is_reminder = false,
    string $fecha_vencimiento = '',
    string $modo_aviso = ''
): int {
    $notificado = 0;
    $stmtS = $con->prepare("SELECT * FROM sedes WHERE id = ? LIMIT 1");
    $s = null;
    if ($stmtS) {
        $stmtS->bind_param("i", $id_sede);
        $stmtS->execute();
        $resS = $stmtS->get_result();
        $s = ($resS && $resS->num_rows > 0) ? $resS->fetch_assoc() : null;
        $stmtS->close();
    }
    if (!$s) {
        return 0;
    }

    if ($fecha_vencimiento === '') {
        $stmtOv = $con->prepare("SELECT fecha_vencimiento, fecha_emision, created_at FROM waba_ordenes_cobro WHERE id = ? LIMIT 1");
        if ($stmtOv) {
            $stmtOv->bind_param("i", $id_orden);
            if (@$stmtOv->execute()) {
                $rOv = $stmtOv->get_result();
                $rowOv = ($rOv && $rOv->num_rows > 0) ? $rOv->fetch_assoc() : null;
                if ($rowOv) {
                    if (!empty($rowOv['fecha_vencimiento'])) {
                        $fecha_vencimiento = date('Y-m-d', strtotime((string)$rowOv['fecha_vencimiento']));
                    } else {
                        $baseEm = !empty($rowOv['fecha_emision']) ? (string)$rowOv['fecha_emision'] : substr((string)($rowOv['created_at'] ?? date('Y-m-d')), 0, 10);
                        $cfgNot = WabaBillingGuardService::getSedeBillingConfig($con, $id_sede);
                        $fecha_vencimiento = date('Y-m-d', strtotime($baseEm . ' + ' . intval($cfgNot['dias_gracia']) . ' days'));
                    }
                }
            }
            $stmtOv->close();
        }
    }
    if ($fecha_vencimiento === '') {
        $fecha_vencimiento = date('Y-m-d', strtotime('+5 days'));
    }

    $modoNorm = strtoupper(trim($modo_aviso));
    if ($modoNorm === '') {
        $modoNorm = $is_reminder ? 'RECORDATORIO' : 'EMISION';
    }
    $esRecordatorioOAviso = ($is_reminder || in_array($modoNorm, ['RECORDATORIO', 'POR_VENCER'], true));

    $gerenteNombre = trim((string)($s['gerente_nombre'] ?? '')) ?: 'Administración';
    $gerenteTel    = trim((string)($s['gerente_telefono'] ?? ($s['telefono_notificaciones'] ?? '')));
    $emailDestino  = trim((string)($s['gerente_email'] ?? ($s['correo_notificaciones'] ?? ($s['email'] ?? ''))));
    $prefNotif     = strtoupper(trim((string)($s['pref_not_cobro'] ?? 'AMBOS')));
    if (!in_array($prefNotif, ['WHATSAPP', 'EMAIL', 'AMBOS'], true)) {
        $prefNotif = 'AMBOS';
    }
    $nombreSede    = (string)($s['nombre_sede'] ?? ('Sede #' . $id_sede));
    $montoFmt      = number_format($costo_final, 2, '.', '');
    $inActiveTx    = (function_exists('starfi_tx_is_active') && starfi_tx_is_active($con));

    if ($modoNorm === 'POR_VENCER') {
        $msg = "⚠️ Hola $gerenteNombre, le informamos que la orden de cobro *#$id_orden* para *$nombreSede* está próxima a vencer.\n\n*Periodo:* $fecha_desde al $fecha_hasta\n*Fecha de Vencimiento:* $fecha_vencimiento\n*Monto Total:* $montoFmt USD\n\nPor favor registre su pago antes del vencimiento en Órdenes WABA (modules/waba_ordenes/waba_ordenes.php) para evitar suspensión preventiva por mora.";
    } elseif ($esRecordatorioOAviso) {
        $msg = "Hola $gerenteNombre, le recordamos la orden de cobro *#$id_orden* para *$nombreSede* por el consumo de WhatsApp API.\n\n*Periodo:* $fecha_desde al $fecha_hasta\n*Fecha de Vencimiento:* $fecha_vencimiento\n*Monto Total:* $montoFmt USD\n\nPor favor coordine el pago en el módulo Órdenes WABA (modules/waba_ordenes/waba_ordenes.php).";
    } else {
        $msg = "Hola $gerenteNombre, se ha generado la orden de cobro *#$id_orden* para *$nombreSede* por el consumo de WhatsApp API.\n\n*Periodo:* $fecha_desde al $fecha_hasta\n*Fecha de Vencimiento:* $fecha_vencimiento\n*Monto Total:* $montoFmt USD\n\nPor favor coordine el pago en el módulo Órdenes WABA (modules/waba_ordenes/waba_ordenes.php).";
    }

    if (!$inActiveTx && in_array($prefNotif, ['WHATSAPP', 'AMBOS'], true) && $gerenteTel !== '') {
        $stmtL = $con->prepare("SELECT meta_app_id, meta_token, id_negocio FROM lineas_whatsapp WHERE id_sede = ? AND estado = 'ACTIVO' LIMIT 1");
        $l = null;
        if ($stmtL) {
            $stmtL->bind_param("i", $id_sede);
            $stmtL->execute();
            $resL = $stmtL->get_result();
            $l = ($resL && $resL->num_rows > 0) ? $resL->fetch_assoc() : null;
            $stmtL->close();
        }
        $resolvedNotifToken = $l ? starfi_resolve_meta_oauth_token($l['meta_token'] ?? '') : '';
        if ($l && $resolvedNotifToken !== '' && $resolvedNotifToken !== 'temp_token' && !empty($l['meta_app_id'])) {
            $wabaToken  = $resolvedNotifToken;
            $wabaTarget = $waba_id !== '' ? $waba_id : (string)($l['id_negocio'] ?? '');
            $headersJson = ["Authorization: Bearer $wabaToken", "Content-Type: application/json"];

            if (!$esRecordatorioOAviso && $wabaTarget !== '') {
                $checkUrl = "https://graph.facebook.com/v23.0/" . rawurlencode($wabaTarget) . "/message_templates?name=notificacion_orden_cobro";
                $resCk = starfi_waba_http_request($checkUrl, ["Authorization: Bearer $wabaToken"]);
                if (!isset($resCk['data']) || count($resCk['data']) === 0) {
                    $payloadCreate = [
                        "name"                  => "notificacion_orden_cobro",
                        "category"              => "UTILITY",
                        "allow_category_change" => true,
                        "language"              => "es",
                        "components"            => [[
                            "type"    => "BODY",
                            "text"    => "Hola {{1}}, se ha generado la orden de cobro *#{{2}}* para *{{3}}* por el consumo de WhatsApp API.\n\n*Periodo:* {{4}} al {{5}}\n*Monto Total:* {{6}} USD\n\nPor favor coordine el pago correspondiente.",
                            "example" => ["body_text" => [[$gerenteNombre, strval($id_orden), $nombreSede, $fecha_desde, $fecha_hasta, $montoFmt]]],
                        ]],
                    ];
                    starfi_waba_http_request("https://graph.facebook.com/v23.0/" . rawurlencode($wabaTarget) . "/message_templates", $headersJson, $payloadCreate);
                }
            }

            $urlW = "https://graph.facebook.com/v23.0/" . rawurlencode((string)$l['meta_app_id']) . "/messages";
            $metaPaymentBlocked = false;
            if ($modoNorm === 'POR_VENCER') {
                // En POR_VENCER priorizamos mensaje preventivo explícito con $fecha_vencimiento sin invocar plantilla de emisión
                $payloadTextPre = [
                    'messaging_product' => 'whatsapp',
                    'to'                => $gerenteTel,
                    'type'              => 'text',
                    'text'              => ['body' => $msg],
                ];
                $respPre = starfi_waba_http_request($urlW, $headersJson, $payloadTextPre);
                if (is_array($respPre) && isset($respPre['messages'])) {
                    $notificado = 1;
                } elseif (is_array($respPre) && WabaBillingGuardService::isMetaPaymentError(0, '', $respPre)) {
                    $metaPaymentBlocked = true;
                    WabaBillingGuardService::handleMetaPaymentFailure($con, $id_sede, 0, 'waba_ordenes_notify', 'Error Meta 131042 en aviso POR_VENCER', null, false);
                }
            } else {
                $hastaConVenc = $fecha_hasta . ' (Vence: ' . $fecha_vencimiento . ')';
                $payloadW = [
                    'messaging_product' => 'whatsapp',
                    'to'                => $gerenteTel,
                    'type'              => 'template',
                    'template'          => [
                        'name'       => 'notificacion_orden_cobro',
                        'language'   => ['code' => 'es'],
                        'components' => [[
                            'type'       => 'body',
                            'parameters' => [
                                ['type' => 'text', 'text' => $gerenteNombre],
                                ['type' => 'text', 'text' => strval($id_orden)],
                                ['type' => 'text', 'text' => $nombreSede],
                                ['type' => 'text', 'text' => $fecha_desde],
                                ['type' => 'text', 'text' => $hastaConVenc],
                                ['type' => 'text', 'text' => $montoFmt],
                            ],
                        ]],
                    ],
                ];

                $respDec = starfi_waba_http_request($urlW, $headersJson, $payloadW);
                if (is_array($respDec) && isset($respDec['messages'])) {
                    $notificado = 1;
                } elseif (is_array($respDec) && WabaBillingGuardService::isMetaPaymentError(0, '', $respDec)) {
                    $metaPaymentBlocked = true;
                    WabaBillingGuardService::handleMetaPaymentFailure($con, $id_sede, 0, 'waba_ordenes_notify', 'Error Meta 131042 al notificar orden WABA', null, false);
                }

                if ($notificado === 0 && !$metaPaymentBlocked) {
                    $payloadText = [
                        'messaging_product' => 'whatsapp',
                        'to'                => $gerenteTel,
                        'type'              => 'text',
                        'text'              => ['body' => $msg],
                    ];
                    $respDec2 = starfi_waba_http_request($urlW, $headersJson, $payloadText);
                    if (is_array($respDec2) && isset($respDec2['messages'])) {
                        $notificado = 1;
                    } elseif (is_array($respDec2) && WabaBillingGuardService::isMetaPaymentError(0, '', $respDec2)) {
                        WabaBillingGuardService::handleMetaPaymentFailure($con, $id_sede, 0, 'waba_ordenes_notify', 'Error Meta 131042 en fallback texto orden WABA', null, false);
                    }
                }
            }
        }
    }

    $debeEnviarCorreo = ($emailDestino !== '' && (in_array($prefNotif, ['EMAIL', 'AMBOS'], true) || $notificado === 0 || $gerenteTel === ''));
    if ($debeEnviarCorreo && filter_var($emailDestino, FILTER_VALIDATE_EMAIL)) {
        require_once __DIR__ . '/../../core/services/MailerService.php';
        $mailer = new MailerService($con);
        if ($modoNorm === 'POR_VENCER') {
            $tituloEmail = 'Aviso Preventivo de Vencimiento WABA';
            $asunto = '[AVISO] Orden WABA por Vencer (' . $fecha_vencimiento . ') - ' . $nombreSede;
            $bannerBg = '#d97706';
        } elseif ($esRecordatorioOAviso) {
            $tituloEmail = 'Recordatorio de Cobro WABA';
            $asunto = 'Recordatorio de Estado de Cuenta WhatsApp API - ' . $nombreSede;
            $bannerBg = '#2b6cb0';
        } else {
            $tituloEmail = 'Nueva Orden de Cobro WABA';
            $asunto = 'Estado de Cuenta WhatsApp API - ' . $nombreSede;
            $bannerBg = '#2b6cb0';
        }
        $codigoDoc = "NC-" . date('Y') . "-" . str_pad((string)$id_orden, 4, '0', STR_PAD_LEFT);
        $introEmailHtml = ($modoNorm === 'POR_VENCER')
            ? "Recordatorio preventivo: la siguiente orden de cobro de la sede <strong>" . htmlspecialchars($nombreSede, ENT_QUOTES, 'UTF-8') . "</strong> está próxima a vencer el <strong>" . htmlspecialchars($fecha_vencimiento, ENT_QUOTES, 'UTF-8') . "</strong>:"
            : "Detalle de la orden de cobro para la sede <strong>" . htmlspecialchars($nombreSede, ENT_QUOTES, 'UTF-8') . "</strong> correspondiente al servicio oficial de mensajería WhatsApp Cloud API:";
        $htmlMsg = "
        <div style='font-family: Segoe UI, Arial, sans-serif; max-width: 600px; margin: 0 auto; border: 1px solid #e2e8f0; border-radius: 8px; overflow: hidden;'>
            <div style='background-color: {$bannerBg}; color: white; padding: 20px; text-align: center;'>
                <h2 style='margin: 0;'>" . htmlspecialchars($tituloEmail, ENT_QUOTES, 'UTF-8') . "</h2>
                <p style='margin: 5px 0 0 0; font-size: 14px; opacity: 0.9;'>Infraestructura API WhatsApp</p>
            </div>
            <div style='padding: 30px; background-color: #ffffff;'>
                <p style='font-size: 16px; color: #333;'>Hola <strong>" . htmlspecialchars($gerenteNombre, ENT_QUOTES, 'UTF-8') . "</strong>,</p>
                <p style='color: #4a5568; line-height: 1.6;'>{$introEmailHtml}</p>
                <div style='background-color: #f7fafc; border-left: 4px solid {$bannerBg}; padding: 15px; margin: 20px 0;'>
                    <p style='margin: 0 0 8px 0;'><strong>Orden #:</strong> " . htmlspecialchars($codigoDoc, ENT_QUOTES, 'UTF-8') . "</p>
                    <p style='margin: 0 0 8px 0;'><strong>Periodo Facturado:</strong> " . htmlspecialchars($fecha_desde, ENT_QUOTES, 'UTF-8') . " al " . htmlspecialchars($fecha_hasta, ENT_QUOTES, 'UTF-8') . "</p>
                    <p style='margin: 0 0 8px 0;'><strong>Fecha de Vencimiento:</strong> <span style='color: #b45309; font-weight: bold;'>" . htmlspecialchars($fecha_vencimiento, ENT_QUOTES, 'UTF-8') . "</span></p>
                    <p style='margin: 0; font-size: 18px;'><strong>Monto a Pagar: <span style='color: #c53030;'>\$" . htmlspecialchars($montoFmt, ENT_QUOTES, 'UTF-8') . " USD</span></strong></p>
                </div>
                <p style='color: #4a5568; font-size: 14px; line-height: 1.5;'>Por favor coordine el pago antes de la fecha de vencimiento y registre su comprobante en el módulo de Órdenes WABA (<code>modules/waba_ordenes/waba_ordenes.php</code>) para mantener activo el despacho de campañas y plantillas.</p>
            </div>
        </div>";

        $sentDirect = false;
        if (!$inActiveTx) {
            $mailRes = $mailer->sendDirectEmail($emailDestino, $gerenteNombre, $asunto, $htmlMsg);
            if (isset($mailRes['status']) && $mailRes['status'] === 'success') {
                $sentDirect = true;
                $notificado = 1;
            }
        }
        if (!$sentDirect) {
            $hasCola = starfi_waba_table_exists($con, 'cola_correos');
            if ($hasCola && $mailer->queueEmail($emailDestino, $gerenteNombre, $asunto, $htmlMsg)) {
                $notificado = 1;
            }
        }
    }

    return $notificado;
}

/**
 * [QA-BUG-CRM3-05 / CHK-SEC-05]
 * Emisión centralizada de Orden de Cobro por Sede con bloqueo transaccional SELECT ... FOR UPDATE
 * contra duplicidad/solapamiento de periodos (100% mysqli_prepare() + registrar_auditoria()).
 */
function emitir_orden_sede($con, $id_sede, $fecha_desde, $fecha_hasta, $orden_pendiente_id = null, string $tipo_corte = 'MANUAL', ?string $fecha_emision_override = null) {
    ensureWabaBillingSchema($con);

    $id_sede = intval($id_sede);
    $fecha_desde_clean = trim((string)$fecha_desde);
    $fecha_hasta_clean = trim((string)$fecha_hasta);

    if ($id_sede <= 0 || $fecha_desde_clean === '' || $fecha_hasta_clean === '') {
        return ['status' => 'error', 'message' => 'Faltan parámetros para emitir la orden'];
    }
    $tsDesde = strtotime($fecha_desde_clean);
    $tsHasta = strtotime($fecha_hasta_clean);
    if (!$tsDesde || !$tsHasta || $tsDesde > $tsHasta) {
        return ['status' => 'error', 'message' => 'Rango de fechas inválido para la emisión de la orden'];
    }
    $fecha_desde = date('Y-m-d', $tsDesde);
    $fecha_hasta = date('Y-m-d', $tsHasta);

    $cfgBilling       = WabaBillingGuardService::getSedeBillingConfig($con, $id_sede);
    $diasGraciaSede   = max(0, intval($cfgBilling['dias_gracia'] ?? 5));
    $fechaEmisionOrd  = ($fecha_emision_override !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha_emision_override))
        ? $fecha_emision_override
        : date('Y-m-d');
    $fechaVencOrd     = date('Y-m-d', strtotime($fechaEmisionOrd . ' + ' . $diasGraciaSede . ' days'));
    $tipoCorteNorm    = strtoupper(trim($tipo_corte)) ?: 'MANUAL';

    $colsOrd = starfi_waba_table_columns($con, 'waba_ordenes_cobro');
    $colsDet = starfi_waba_table_columns($con, 'waba_ordenes_detalles');

    $own_tx = !(function_exists('starfi_tx_is_active') && starfi_tx_is_active($con));
    if ($own_tx) {
        $con->begin_transaction();
        if (function_exists('starfi_tx_set_active')) {
            starfi_tx_set_active($con, true);
        }
    } else {
        @$con->query("SAVEPOINT sp_emitir_orden");
    }

    $rollbackCurrentScope = static function () use ($con, $own_tx): void {
        if ($own_tx) {
            @$con->rollback();
            if (function_exists('starfi_tx_set_active')) {
                starfi_tx_set_active($con, false);
            }
        } else {
            @$con->query("ROLLBACK TO SAVEPOINT sp_emitir_orden");
        }
    };

    try {
        // 1. Bloqueo pesimista SELECT ... FOR UPDATE para impedir órdenes duplicadas o solapadas en la misma sede
        if ($orden_pendiente_id === null || intval($orden_pendiente_id) <= 0) {
            $sqlOverlap = isset($colsOrd['codigo_orden'])
                ? "SELECT id, codigo_orden FROM waba_ordenes_cobro WHERE id_sede = ? AND estado NOT IN ('FUSIONADO', 'ANULADA') AND fecha_desde <= ? AND fecha_hasta >= ? LIMIT 1 FOR UPDATE"
                : "SELECT id, CONCAT('NC-', id) AS codigo_orden FROM waba_ordenes_cobro WHERE id_sede = ? AND estado NOT IN ('FUSIONADO', 'ANULADA') AND fecha_desde <= ? AND fecha_hasta >= ? LIMIT 1 FOR UPDATE";
            $stmtLockOverlap = $con->prepare($sqlOverlap);
            if (!$stmtLockOverlap) {
                throw new RuntimeException('No se pudo preparar validación anti-solapamiento de periodo.');
            }
            $stmtLockOverlap->bind_param("iss", $id_sede, $fecha_hasta, $fecha_desde);
            $stmtLockOverlap->execute();
            $resOverlap = $stmtLockOverlap->get_result();
            $dupRow = ($resOverlap && $resOverlap->num_rows > 0) ? $resOverlap->fetch_assoc() : null;
            $stmtLockOverlap->close();

            if ($dupRow) {
                $rollbackCurrentScope();
                $dupCode = !empty($dupRow['codigo_orden']) ? $dupRow['codigo_orden'] : ('#' . intval($dupRow['id']));
                return [
                    'status'               => 'error',
                    'code'                 => 'DUPLICATE_PERIOD_ORDER',
                    'duplicate'            => true,
                    'overlapping_order_id' => intval($dupRow['id']),
                    'message'              => 'Ya existe una orden de cobro activa (' . $dupCode . ') que solapa el periodo seleccionado para esta sede.',
                ];
            }
        }

        // 2. Conciliar consumo híbrido de la sede
        $conciliacion = conciliar_consumo_sede($con, $id_sede, $fecha_desde, $fecha_hasta);
        if (($conciliacion['status'] ?? '') !== 'success') {
            $rollbackCurrentScope();
            return $conciliacion;
        }

        $waba_id          = (string)$conciliacion['waba_id'];
        $mensajes_totales = intval($conciliacion['mensajes_totales']);
        $costo_meta       = floatval($conciliacion['costo_meta']);
        $margen           = floatval($conciliacion['margen']);
        $costo_final      = floatval($conciliacion['costo_final']);
        $cat_details      = $conciliacion['cat_details'];

        $id_padre = ($orden_pendiente_id !== null && intval($orden_pendiente_id) > 0) ? intval($orden_pendiente_id) : 0;
        $padreAnterior = null;
        if ($id_padre > 0) {
            $stmtPrev = $con->prepare("SELECT id, estado, monto_total FROM waba_ordenes_cobro WHERE id = ? AND id_sede = ? LIMIT 1 FOR UPDATE");
            if ($stmtPrev) {
                $stmtPrev->bind_param("ii", $id_padre, $id_sede);
                $stmtPrev->execute();
                $resPrev = $stmtPrev->get_result();
                $padreAnterior = ($resPrev && $resPrev->num_rows > 0) ? $resPrev->fetch_assoc() : null;
                $stmtPrev->close();
            }

            if ($padreAnterior) {
                $stmtFus = $con->prepare("UPDATE waba_ordenes_cobro SET estado = 'FUSIONADO' WHERE id = ?");
                if ($stmtFus) {
                    $stmtFus->bind_param("i", $id_padre);
                    $stmtFus->execute();
                    $stmtFus->close();
                }
            }

            // Verificar que no exista otra orden activa distinta a la fusionada que solape el nuevo rango
            $sqlOverlapFus = isset($colsOrd['codigo_orden'])
                ? "SELECT id, codigo_orden FROM waba_ordenes_cobro WHERE id_sede = ? AND id != ? AND estado NOT IN ('FUSIONADO', 'ANULADA') AND fecha_desde <= ? AND fecha_hasta >= ? LIMIT 1 FOR UPDATE"
                : "SELECT id, CONCAT('NC-', id) AS codigo_orden FROM waba_ordenes_cobro WHERE id_sede = ? AND id != ? AND estado NOT IN ('FUSIONADO', 'ANULADA') AND fecha_desde <= ? AND fecha_hasta >= ? LIMIT 1 FOR UPDATE";
            $stmtLockFus = $con->prepare($sqlOverlapFus);
            if ($stmtLockFus) {
                $stmtLockFus->bind_param("iiss", $id_sede, $id_padre, $fecha_hasta, $fecha_desde);
                $stmtLockFus->execute();
                $resDupFus = $stmtLockFus->get_result();
                $dupFusRow = ($resDupFus && $resDupFus->num_rows > 0) ? $resDupFus->fetch_assoc() : null;
                $stmtLockFus->close();
                if ($dupFusRow) {
                    $rollbackCurrentScope();
                    $dupCode = !empty($dupFusRow['codigo_orden']) ? $dupFusRow['codigo_orden'] : ('#' . intval($dupFusRow['id']));
                    return [
                        'status'               => 'error',
                        'code'                 => 'DUPLICATE_PERIOD_ORDER',
                        'duplicate'            => true,
                        'overlapping_order_id' => intval($dupFusRow['id']),
                        'message'              => 'Ya existe una orden de cobro activa (' . $dupCode . ') que solapa el periodo seleccionado para esta sede.',
                    ];
                }
            }
        }

        $codigoTemp = 'NC-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(4)));
        $insCols    = ['id_sede', 'fecha_desde', 'fecha_hasta'];
        $insTypes   = 'iss';
        $insParams  = [$id_sede, $fecha_desde, $fecha_hasta];

        if (isset($colsOrd['codigo_orden'])) {
            $insCols[]   = 'codigo_orden';
            $insTypes   .= 's';
            $insParams[] = $codigoTemp;
        }
        if (isset($colsOrd['mensajes_totales'])) {
            $insCols[]   = 'mensajes_totales';
            $insTypes   .= 'i';
            $insParams[] = $mensajes_totales;
        }
        if (isset($colsOrd['total_mensajes'])) {
            $insCols[]   = 'total_mensajes';
            $insTypes   .= 'i';
            $insParams[] = $mensajes_totales;
        }
        if (isset($colsOrd['costo_meta'])) {
            $insCols[]   = 'costo_meta';
            $insTypes   .= 'd';
            $insParams[] = $costo_meta;
        }
        if (isset($colsOrd['costo_meta_usd'])) {
            $insCols[]   = 'costo_meta_usd';
            $insTypes   .= 'd';
            $insParams[] = $costo_meta;
        }
        if (isset($colsOrd['margen_ganancia'])) {
            $insCols[]   = 'margen_ganancia';
            $insTypes   .= 'd';
            $insParams[] = $margen;
        }
        if (isset($colsOrd['monto_total'])) {
            $insCols[]   = 'monto_total';
            $insTypes   .= 'd';
            $insParams[] = $costo_final;
        }
        if (isset($colsOrd['monto_total_usd'])) {
            $insCols[]   = 'monto_total_usd';
            $insTypes   .= 'd';
            $insParams[] = $costo_final;
        }
        if ($id_padre > 0 && isset($colsOrd['orden_padre_id'])) {
            $insCols[]   = 'orden_padre_id';
            $insTypes   .= 'i';
            $insParams[] = $id_padre;
        }
        if (isset($colsOrd['fecha_emision'])) {
            $insCols[]   = 'fecha_emision';
            $insTypes   .= 's';
            $insParams[] = $fechaEmisionOrd;
        }
        if (isset($colsOrd['fecha_vencimiento'])) {
            $insCols[]   = 'fecha_vencimiento';
            $insTypes   .= 's';
            $insParams[] = $fechaVencOrd;
        }
        if (isset($colsOrd['tipo_corte'])) {
            $insCols[]   = 'tipo_corte';
            $insTypes   .= 's';
            $insParams[] = $tipoCorteNorm;
        }

        $placeholders = implode(', ', array_fill(0, count($insCols), '?'));
        $colsSql      = '`' . implode('`, `', $insCols) . '`';
        $stmt = $con->prepare("INSERT INTO `waba_ordenes_cobro` ($colsSql) VALUES ($placeholders)");
        if (!$stmt) {
            starfi_log_exception('waba_ordenes', 'Error preparando INSERT waba_ordenes_cobro', ['errno' => $con->errno]);
            throw new RuntimeException('No se pudo preparar el registro de la orden.');
        }
        $stmt->bind_param($insTypes, ...$insParams);
        if (!$stmt->execute()) {
            $sqlErrno = $stmt->errno;
            $stmt->close();
            starfi_log_exception('waba_ordenes', 'Error insertando orden en emitir_orden_sede', ['id_sede' => $id_sede, 'errno' => $sqlErrno]);
            throw new RuntimeException('No se pudo registrar la orden en base de datos.');
        }
        $new_order_id = intval($stmt->insert_id);
        $stmt->close();

        $codigoFinal = 'NC-' . date('Y') . '-' . str_pad((string)$new_order_id, 4, '0', STR_PAD_LEFT);
        if (isset($colsOrd['codigo_orden'])) {
            $stmtCod = $con->prepare("UPDATE `waba_ordenes_cobro` SET `codigo_orden` = ? WHERE `id` = ?");
            if ($stmtCod) {
                $stmtCod->bind_param("si", $codigoFinal, $new_order_id);
                $stmtCod->execute();
                $stmtCod->close();
            }
        }

        $hasCostoBase = isset($colsDet['costo_base']);
        $hasSubtotal  = isset($colsDet['subtotal_usd']);
        if ($hasCostoBase && $hasSubtotal) {
            $sqlDet = "INSERT INTO `waba_ordenes_detalles` (`id_orden`, `nombre_plantilla`, `categoria`, `costo_base`, `subtotal_usd`, `volumen`, `mensajes_gratuitos`, `mensajes_pagados`) VALUES (?, ?, ?, ?, ?, ?, ?, ?)";
        } elseif ($hasCostoBase) {
            $sqlDet = "INSERT INTO `waba_ordenes_detalles` (`id_orden`, `nombre_plantilla`, `categoria`, `costo_base`, `volumen`, `mensajes_gratuitos`, `mensajes_pagados`) VALUES (?, ?, ?, ?, ?, ?, ?)";
        } else {
            $sqlDet = "INSERT INTO `waba_ordenes_detalles` (`id_orden`, `nombre_plantilla`, `categoria`, `subtotal_usd`, `volumen`, `mensajes_gratuitos`, `mensajes_pagados`) VALUES (?, ?, ?, ?, ?, ?, ?)";
        }
        $stmtDet = $con->prepare($sqlDet);

        if ($stmtDet) {
            foreach ($cat_details as $cname => $cd) {
                if ($cd['volumen'] > 0 || $cd['costo'] > 0) {
                    $nomPl  = (string)$cd['nombre'];
                    $catStr = (string)$cname;
                    $vol    = intval($cd['volumen']);
                    $cBase  = floatval($cd['costo']);
                    $grat   = intval($cd['gratuitos']);
                    $pag    = intval($cd['pagados']);
                    if ($hasCostoBase && $hasSubtotal) {
                        $stmtDet->bind_param("issddiii", $new_order_id, $nomPl, $catStr, $cBase, $cBase, $vol, $grat, $pag);
                    } else {
                        $stmtDet->bind_param("issdiii", $new_order_id, $nomPl, $catStr, $cBase, $vol, $grat, $pag);
                    }
                    $stmtDet->execute();
                }
            }

            if ($margen > 0) {
                $adminLabel = 'Margen Administrativo (CRM)';
                $adminCat   = 'ADMIN';
                $uno = 1;
                $cero = 0;
                if ($hasCostoBase && $hasSubtotal) {
                    $stmtDet->bind_param("issddiii", $new_order_id, $adminLabel, $adminCat, $margen, $margen, $uno, $cero, $cero);
                } else {
                    $stmtDet->bind_param("issdiii", $new_order_id, $adminLabel, $adminCat, $margen, $uno, $cero, $cero);
                }
                $stmtDet->execute();
            }
            $stmtDet->close();
        }

        registrar_auditoria(
            'waba_ordenes',
            'EMITIR_ORDEN_COBRO',
            "Orden de cobro #$new_order_id ($codigoFinal) emitida para sede #$id_sede ($tipoCorteNorm, vence $fechaVencOrd)",
            $padreAnterior ? ['orden_padre_fusionada' => $padreAnterior] : null,
            [
                'id_orden'          => $new_order_id,
                'codigo_orden'      => $codigoFinal,
                'id_sede'           => $id_sede,
                'fecha_desde'       => $fecha_desde,
                'fecha_hasta'       => $fecha_hasta,
                'fecha_emision'     => $fechaEmisionOrd,
                'fecha_vencimiento' => $fechaVencOrd,
                'tipo_corte'        => $tipoCorteNorm,
                'mensajes_totales'  => $mensajes_totales,
                'costo_meta'        => round($costo_meta, 4),
                'margen_ganancia'   => round($margen, 4),
                'monto_total'       => round($costo_final, 2),
                'orden_padre_id'    => $id_padre > 0 ? $id_padre : null,
            ],
            $con,
            null,
            $id_sede
        );

        if ($own_tx) {
            $con->commit();
            if (function_exists('starfi_tx_set_active')) {
                starfi_tx_set_active($con, false);
            }
        } else {
            @$con->query("RELEASE SAVEPOINT sp_emitir_orden");
        }

        $notificado = starfi_notify_waba_order($con, $new_order_id, $id_sede, $fecha_desde, $fecha_hasta, $costo_final, $waba_id, false, $fechaVencOrd, 'EMISION');
        if ($notificado === 1 && isset($colsOrd['notificacion_enviada'])) {
            $stmtNot = $con->prepare("UPDATE `waba_ordenes_cobro` SET `notificacion_enviada` = 1 WHERE `id` = ?");
            if ($stmtNot) {
                $stmtNot->bind_param("i", $new_order_id);
                $stmtNot->execute();
                $stmtNot->close();
            }
        }

        WabaBillingGuardService::evaluateAndSyncSedeMoraStatus($con, $id_sede, null, $fechaEmisionOrd);

        return [
            'status'               => 'success',
            'id_orden'             => $new_order_id,
            'codigo_orden'         => $codigoFinal,
            'monto_total'          => round($costo_final, 2),
            'fecha_emision'        => $fechaEmisionOrd,
            'fecha_vencimiento'    => $fechaVencOrd,
            'tipo_corte'           => $tipoCorteNorm,
            'notificacion_enviada' => $notificado,
        ];
    } catch (Throwable $e) {
        $rollbackCurrentScope();
        starfi_log_exception('waba_ordenes', 'Excepción en emitir_orden_sede', [
            'id_sede' => $id_sede,
            'detail'  => $e->getMessage(),
        ]);
        return ['status' => 'error', 'message' => 'No se pudo generar la orden de cobro en base de datos.'];
    }
}

/**
 * Eliminación transaccional segura de una orden WABA (T5 / QA-BUG-CRM9-05):
 * - Bloquea `FOR UPDATE` la orden y sus pagos asociados.
 * - Impide eliminar órdenes que posean pagos conciliados en estado `VERIFICADO` (o estado `PAGADO`).
 * - Elimina `waba_ordenes_pagos_items` de pagos no verificados, purga cabeceras huérfanas con `0` ítems restantes
 *   en `waba_ordenes_pagos` (liberando su referencia bancaria y comprobante físico exclusivo) o recalcula
 *   `VES-First` sobre pagos consolidados que aún conserven otras órdenes.
 */
function starfi_delete_waba_order_tx(mysqli $con, int $id_orden, int $id_usuario_actual = 0, int $id_sede_agente = 0): array {
    if ($id_orden <= 0) {
        return ['status' => 'error', 'message' => 'ID de orden inválido.'];
    }

    $own_tx = !(function_exists('starfi_tx_is_active') && starfi_tx_is_active($con));
    if ($own_tx) {
        $con->begin_transaction();
        if (function_exists('starfi_tx_set_active')) {
            starfi_tx_set_active($con, true);
        }
    } else {
        @$con->query("SAVEPOINT sp_waba_delete_order_tx");
    }

    $rollbackTx = static function () use ($con, $own_tx): void {
        if ($own_tx) {
            @$con->rollback();
            if (function_exists('starfi_tx_set_active')) {
                starfi_tx_set_active($con, false);
            }
        } else {
            @$con->query("ROLLBACK TO SAVEPOINT sp_waba_delete_order_tx");
        }
    };

    try {
        $stmtPrev = $con->prepare("SELECT * FROM waba_ordenes_cobro WHERE id = ? LIMIT 1 FOR UPDATE");
        $ordPrev = null;
        if ($stmtPrev) {
            $stmtPrev->bind_param("i", $id_orden);
            $stmtPrev->execute();
            $ordPrev = $stmtPrev->get_result()->fetch_assoc();
            $stmtPrev->close();
        }
        if (!$ordPrev) {
            $rollbackTx();
            return ['status' => 'error', 'message' => 'La orden indicada no existe.'];
        }

        if (strtoupper(trim((string)($ordPrev['estado'] ?? ''))) === 'PAGADO') {
            $rollbackTx();
            return [
                'status'    => 'error',
                'code'      => 'ORDEN_CON_PAGO_VERIFICADO',
                'http_code' => 409,
                'message'   => "No se puede eliminar la orden #$id_orden porque ya se encuentra conciliada como PAGADO.",
            ];
        }

        $affectedPayments = [];
        $colsPag = starfi_waba_table_columns($con, 'waba_ordenes_pagos');
        if (!empty($colsPag)) {
            $stLockP = $con->prepare(
                "SELECT DISTINCT p.id, p.codigo_pago, p.estado, p.tasa_bcv, p.comprobante_ruta, p.id_orden_principal
                 FROM waba_ordenes_pagos p
                 LEFT JOIN waba_ordenes_pagos_items pi ON pi.id_pago = p.id
                 WHERE pi.id_orden = ? OR p.id_orden_principal = ?
                 ORDER BY p.id ASC
                 FOR UPDATE"
            );
            if ($stLockP) {
                $stLockP->bind_param("ii", $id_orden, $id_orden);
                $stLockP->execute();
                $rLp = $stLockP->get_result();
                while ($rLp && ($rp = $rLp->fetch_assoc())) {
                    $affectedPayments[intval($rp['id'])] = $rp;
                }
                $stLockP->close();
            }

            foreach ($affectedPayments as $ap) {
                if (strtoupper(trim((string)($ap['estado'] ?? ''))) === 'VERIFICADO') {
                    $rollbackTx();
                    $codVer = !empty($ap['codigo_pago']) ? $ap['codigo_pago'] : ('#' . intval($ap['id']));
                    return [
                        'status'    => 'error',
                        'code'      => 'ORDEN_CON_PAGO_VERIFICADO',
                        'http_code' => 409,
                        'message'   => "No se puede eliminar la orden #$id_orden porque posee soporte contable conciliado en estado VERIFICADO ($codVer).",
                    ];
                }
            }
        }

        $stmtDelItm = @$con->prepare("DELETE FROM waba_ordenes_pagos_items WHERE id_orden = ?");
        if ($stmtDelItm) {
            $stmtDelItm->bind_param("i", $id_orden);
            @$stmtDelItm->execute();
            $stmtDelItm->close();
        }

        $filesToUnlink = [];
        $purgedPaymentIds = [];
        if (!empty($affectedPayments)) {
            $stRem = $con->prepare(
                "SELECT id_orden, monto_aplicado_usd, monto_aplicado_ves
                 FROM waba_ordenes_pagos_items
                 WHERE id_pago = ?
                 ORDER BY id ASC
                 FOR UPDATE"
            );
            foreach ($affectedPayments as $pidAff => $apRow) {
                $remItems = [];
                if ($stRem) {
                    $stRem->bind_param("i", $pidAff);
                    $stRem->execute();
                    $rRem = $stRem->get_result();
                    while ($rRem && ($ri = $rRem->fetch_assoc())) {
                        $remItems[] = $ri;
                    }
                }

                if (empty($remItems)) {
                    // Cero ítems restantes: desacoplar enlaces de cadena y eliminar cabecera huérfana de waba_ordenes_pagos
                    $stUnlinkSub = $con->prepare("UPDATE waba_ordenes_pagos SET subsanado_por_pago_id = NULL WHERE subsanado_por_pago_id = ?");
                    if ($stUnlinkSub) {
                        $stUnlinkSub->bind_param("i", $pidAff);
                        $stUnlinkSub->execute();
                        $stUnlinkSub->close();
                    }
                    $stUnlinkOrig = $con->prepare("UPDATE waba_ordenes_pagos SET id_pago_origen = NULL WHERE id_pago_origen = ?");
                    if ($stUnlinkOrig) {
                        $stUnlinkOrig->bind_param("i", $pidAff);
                        $stUnlinkOrig->execute();
                        $stUnlinkOrig->close();
                    }
                    $stDelPag = $con->prepare("DELETE FROM waba_ordenes_pagos WHERE id = ?");
                    if ($stDelPag) {
                        $stDelPag->bind_param("i", $pidAff);
                        $stDelPag->execute();
                        $stDelPag->close();
                    }
                    $purgedPaymentIds[] = $pidAff;

                    $compRel = trim((string)($apRow['comprobante_ruta'] ?? ''));
                    if ($compRel !== '') {
                        $stillUsed = 0;
                        $stUsedP = $con->prepare("SELECT COUNT(*) AS c FROM waba_ordenes_pagos WHERE comprobante_ruta = ?");
                        if ($stUsedP) {
                            $stUsedP->bind_param("s", $compRel);
                            $stUsedP->execute();
                            $rUp = $stUsedP->get_result();
                            $stillUsed += intval(($rUp ? $rUp->fetch_assoc()['c'] : 0) ?? 0);
                            $stUsedP->close();
                        }
                        $stUsedO = $con->prepare("SELECT COUNT(*) AS c FROM waba_ordenes_cobro WHERE id != ? AND comprobante_ruta = ?");
                        if ($stUsedO) {
                            $stUsedO->bind_param("is", $id_orden, $compRel);
                            $stUsedO->execute();
                            $rUo = $stUsedO->get_result();
                            $stillUsed += intval(($rUo ? $rUo->fetch_assoc()['c'] : 0) ?? 0);
                            $stUsedO->close();
                        }
                        if ($stillUsed === 0) {
                            $baseCompDir = realpath(__DIR__ . '/../../assets/uploads/comprobantes_waba');
                            $candAbs = $baseCompDir ? realpath(__DIR__ . '/../../' . ltrim(str_replace('\\', '/', $compRel), './')) : false;
                            if ($candAbs && $baseCompDir && strpos($candAbs, $baseCompDir) === 0 && is_file($candAbs)) {
                                $filesToUnlink[] = $candAbs;
                            }
                        }
                    }
                } else {
                    // Pago consolidado que conserva otras órdenes: recalcular totales VES-First y metadatos
                    $newCant = count($remItems);
                    $newCons = $newCant > 1 ? 1 : 0;
                    $newPrin = intval($remItems[0]['id_orden']);
                    $sumUsdR = 0.00;
                    $sumVesR = 0.00;
                    $tasaPag = floatval($apRow['tasa_bcv'] ?? 1.0);
                    foreach ($remItems as $rIt) {
                        $uIt = round(max(0.0, floatval($rIt['monto_aplicado_usd'] ?? 0)), 2);
                        $vIt = isset($rIt['monto_aplicado_ves']) && floatval($rIt['monto_aplicado_ves']) > 0
                            ? round(floatval($rIt['monto_aplicado_ves']), 2)
                            : round($uIt * $tasaPag, 2);
                        $sumUsdR = round($sumUsdR + $uIt, 2);
                        $sumVesR = round($sumVesR + $vIt, 2);
                    }
                    $stUpRem = $con->prepare(
                        "UPDATE waba_ordenes_pagos
                         SET id_orden_principal = ?, es_consolidado = ?, cantidad_ordenes = ?, monto_total_usd = ?, monto_equivalente_ves = ?
                         WHERE id = ?"
                    );
                    if ($stUpRem) {
                        $stUpRem->bind_param("iiiddi", $newPrin, $newCons, $newCant, $sumUsdR, $sumVesR, $pidAff);
                        $stUpRem->execute();
                        $stUpRem->close();
                    }
                }
            }
            if ($stRem) {
                $stRem->close();
            }
        }

        $stmtDelDet = $con->prepare("DELETE FROM waba_ordenes_detalles WHERE id_orden = ?");
        if ($stmtDelDet) {
            $stmtDelDet->bind_param("i", $id_orden);
            $stmtDelDet->execute();
            $stmtDelDet->close();
        }

        $stmtDelOrd = $con->prepare("DELETE FROM waba_ordenes_cobro WHERE id = ?");
        if ($stmtDelOrd) {
            $stmtDelOrd->bind_param("i", $id_orden);
            $stmtDelOrd->execute();
            $stmtDelOrd->close();
        }

        registrar_auditoria(
            'waba_ordenes',
            'ELIMINAR_ORDEN_COBRO',
            "Orden de cobro #$id_orden eliminada permanentemente",
            starfi_normalize_waba_order_row($ordPrev, $con),
            ['eliminado' => true, 'id_orden' => $id_orden, 'pagos_huerfanos_purgados' => $purgedPaymentIds],
            $con,
            $id_usuario_actual > 0 ? $id_usuario_actual : null,
            intval($ordPrev['id_sede'] ?? $id_sede_agente)
        );

        if ($own_tx) {
            $con->commit();
            if (function_exists('starfi_tx_set_active')) {
                starfi_tx_set_active($con, false);
            }
            foreach ($filesToUnlink as $fUn) {
                if (is_file($fUn)) {
                    @unlink($fUn);
                }
            }
        } else {
            @$con->query("RELEASE SAVEPOINT sp_waba_delete_order_tx");
        }

        $idSedeDel = intval($ordPrev['id_sede'] ?? 0);
        if ($idSedeDel > 0) {
            WabaBillingGuardService::evaluateAndSyncSedeMoraStatus($con, $idSedeDel, $id_usuario_actual > 0 ? $id_usuario_actual : null);
        }

        return [
            'status'                   => 'success',
            'message'                  => 'Orden eliminada correctamente.',
            'pagos_huerfanos_purgados' => $purgedPaymentIds,
        ];
    } catch (Throwable $e) {
        $rollbackTx();
        starfi_log_exception('waba_ordenes', 'Error eliminando orden WABA', ['id_orden' => $id_orden, 'detail' => $e->getMessage()]);
        return ['status' => 'error', 'message' => 'No se pudo eliminar la orden de cobro.'];
    }
}

/**
 * [OT 4/5 - Subtarea 5 / CHK-SEC] Blindaje Absoluto de Privacidad Financiera:
 * Elimina recursivamente cualquier clave o renglón mayorista/margen administrativo
 * (`costo_meta`, `costo_meta_usd`, `costo_base`, `margen_ganancia`, `margen_neto`, `margen_cobrado`,
 * `tipo_tarifa`, `valor`, `valor_tarifa`, `notas_negociacion` y filas de categoría `ADMIN`)
 * de toda estructura de respuesta cuando el perfil NO es MASTER (`!$esMaster`).
 */
function starfi_sanitize_waba_payload_for_role(array $payload, bool $esMaster): array {
    if ($esMaster) {
        return $payload;
    }

    static $forbiddenKeys = [
        'costo_meta'          => true,
        'costo_meta_usd'      => true,
        'costo_base'          => true,
        '_costo_base'         => true,
        '_costo_base_norm'    => true,
        'costo_meta_estimado' => true,
        'margen'              => true,
        'margen_ganancia'     => true,
        'margen_neto'         => true,
        'margen_cobrado'      => true,
        'tipo_tarifa'         => true,
        'valor'               => true,
        'valor_tarifa'        => true,
        'notas_negociacion'   => true,
    ];

    $isList = array_keys($payload) === range(0, count($payload) - 1);
    $clean = [];

    foreach ($payload as $k => $v) {
        if (is_string($k) && isset($forbiddenKeys[strtolower(trim($k))])) {
            continue;
        }
        if (is_array($v)) {
            if (isset($v['categoria']) && strtoupper(trim((string)$v['categoria'])) === 'ADMIN') {
                continue;
            }
            $v = starfi_sanitize_waba_payload_for_role($v, false);
        }
        if ($isList) {
            $clean[] = $v;
        } else {
            $clean[$k] = $v;
        }
    }

    return $clean;
}

/**
 * Construye el payload de detalle de orden (`get_order_details`) integrando el margen administrativo
 * en el precio unitario final del cliente y garantizando 0 exposición de `costo_meta` / `margen_ganancia` a no-MASTER.
 */
function starfi_build_waba_order_details_payload(
    mysqli $con,
    int $id_orden,
    bool $es_master,
    int $id_sede_agente = 0
): array {
    if ($id_orden <= 0) {
        return ['status' => 'error', 'http_code' => 400, 'message' => 'ID de orden inválido'];
    }

    $stmtOrd = $con->prepare("SELECT o.*, s.nombre_sede FROM waba_ordenes_cobro o JOIN sedes s ON o.id_sede = s.id WHERE o.id = ? LIMIT 1");
    $ordenRaw = null;
    if ($stmtOrd) {
        $stmtOrd->bind_param("i", $id_orden);
        $stmtOrd->execute();
        $ordenRaw = $stmtOrd->get_result()->fetch_assoc();
        $stmtOrd->close();
    }

    if (!$ordenRaw) {
        return ['status' => 'error', 'http_code' => 404, 'message' => 'Orden no encontrada'];
    }

    $orden = starfi_normalize_waba_order_row($ordenRaw, $con);
    if (!$es_master && intval($orden['id_sede']) !== $id_sede_agente) {
        return ['status' => 'error', 'http_code' => 403, 'message' => 'Acceso denegado a esta orden'];
    }

    $raw_rows = [];
    $costo_meta_sum = 0.0;
    $margen_sum = 0.0;

    $stmtDet = $con->prepare("SELECT * FROM waba_ordenes_detalles WHERE id_orden = ? ORDER BY id ASC");
    if ($stmtDet) {
        $stmtDet->bind_param("i", $id_orden);
        $stmtDet->execute();
        $res = $stmtDet->get_result();
        while ($res && ($row = $res->fetch_assoc())) {
            $cBaseRow = isset($row['costo_base']) ? floatval($row['costo_base']) : floatval($row['subtotal_usd'] ?? 0);
            $row['_costo_base_norm'] = $cBaseRow;
            if (strtoupper(trim((string)($row['categoria'] ?? ''))) === 'ADMIN') {
                $margen_sum += $cBaseRow;
            } else {
                $costo_meta_sum += $cBaseRow;
                $raw_rows[] = $row;
            }
        }
        $stmtDet->close();
    }

    $monto_total_orden = round(max(0.0, floatval($orden['monto_total'] ?? 0)), 2);
    if ($margen_sum <= 0 && floatval($orden['margen_ganancia'] ?? 0) > 0) {
        $margen_sum = floatval($orden['margen_ganancia']);
    }
    if ($costo_meta_sum <= 0 && floatval($orden['costo_meta'] ?? 0) > 0) {
        $costo_meta_sum = floatval($orden['costo_meta']);
    }

    $detPlusMargenOrd = $costo_meta_sum + $margen_sum;
    $hasDivergentOrd  = ($monto_total_orden > 0 && abs($detPlusMargenOrd - $monto_total_orden) > 0.05);
    if ($hasDivergentOrd && function_exists('starfi_log_exception')) {
        starfi_log_exception('waba_ordenes', 'Divergencia > $0.05 entre cabecera monto_total y detalles WABA (UI); aplicando reescalado proporcional', [
            'id_orden'        => $id_orden,
            'id_sede'         => intval($orden['id_sede'] ?? 0),
            'monto_total'     => $monto_total_orden,
            'det_plus_margen' => round($detPlusMargenOrd, 4),
        ]);
    }
    $targetNumOrd     = $hasDivergentOrd ? $monto_total_orden : $detPlusMargenOrd;
    $factor           = ($costo_meta_sum > 0) ? ($targetNumOrd / $costo_meta_sum) : 1.0;

    $items_response = [];
    $is_first = true;
    $sumSubtotals = 0.0;
    $totVolDet  = 0;
    $totGratDet = 0;
    $totPagDet  = 0;
    foreach ($raw_rows as $r) {
        $c_base = floatval($r['_costo_base_norm']);
        $vol    = intval($r['volumen']);
        $grat   = intval($r['mensajes_gratuitos'] ?? 0);
        $pag    = intval($r['mensajes_pagados'] ?? 0);
        if ($pag <= 0 && $vol > 0 && $grat === 0) {
            $pag = $vol;
        }
        $totVolDet  += $vol;
        $totGratDet += $grat;
        $totPagDet  += $pag;

        $subtotal_final = $c_base * $factor;
        if ($costo_meta_sum == 0 && $is_first) {
            $subtotal_final = $monto_total_orden;
        }
        $is_first = false;

        $subRounded = round($subtotal_final, 2);
        $sumSubtotals = round($sumSubtotals + $subRounded, 2);

        if ($pag > 0) {
            $cant_facturable = $pag;
        } elseif ($vol > $grat) {
            $cant_facturable = $vol - $grat;
        } else {
            $cant_facturable = 0;
        }
        $divisor_unit = ($cant_facturable > 0) ? $cant_facturable : 1;
        $precio_unitario_final = $subRounded / $divisor_unit;

        $item = [
            'nombre_plantilla'      => (string)($r['nombre_plantilla'] ?? ''),
            'categoria'             => strtoupper(trim((string)($r['categoria'] ?? 'MARKETING'))),
            'volumen'               => $vol,
            'mensajes_gratuitos'    => $grat,
            'mensajes_pagados'      => $pag,
            'precio_unitario_final' => round($precio_unitario_final, 4),
            'subtotal_final'        => $subRounded,
        ];
        if ($es_master) {
            $item['costo_base'] = round($c_base, 4);
        }
        $items_response[] = $item;
    }

    // [QA-BUG-WABA4-01] Reconciliar diferencia de centavos únicamente sobre el último renglón facturable (subtotal_final > 0),
    // protegiendo al 100% las filas gratuitas de ventana 24h (mensajes_pagados == 0 && subtotal_final == 0.00).
    if (!empty($items_response) && $monto_total_orden > 0) {
        $diffCent = round($monto_total_orden - $sumSubtotals, 2);
        if (abs($diffCent) >= 0.01 && abs($diffCent) <= 0.05) {
            $targetIdx = -1;
            for ($idx = count($items_response) - 1; $idx >= 0; $idx--) {
                if (floatval($items_response[$idx]['subtotal_final']) > 0 && (floatval($items_response[$idx]['subtotal_final']) + $diffCent) >= 0.0) {
                    $targetIdx = $idx;
                    break;
                }
            }
            if ($targetIdx < 0) {
                for ($idx = count($items_response) - 1; $idx >= 0; $idx--) {
                    if (intval($items_response[$idx]['mensajes_pagados']) > 0 && (floatval($items_response[$idx]['subtotal_final']) + $diffCent) >= 0.0) {
                        $targetIdx = $idx;
                        break;
                    }
                }
            }
            if ($targetIdx >= 0) {
                $adjSub     = round(floatval($items_response[$targetIdx]['subtotal_final']) + $diffCent, 2);
                $pagTarget  = intval($items_response[$targetIdx]['mensajes_pagados']);
                $volTarget  = intval($items_response[$targetIdx]['volumen']);
                $gratTarget = intval($items_response[$targetIdx]['mensajes_gratuitos']);
                $cantFactT  = $pagTarget > 0 ? $pagTarget : ($volTarget > $gratTarget ? ($volTarget - $gratTarget) : 0);
                $divLast    = ($cantFactT > 0) ? $cantFactT : 1;
                $items_response[$targetIdx]['subtotal_final']        = $adjSub;
                $items_response[$targetIdx]['precio_unitario_final'] = round($adjSub / $divLast, 4);
            }
        }
    }

    if (empty($items_response)) {
        $vol_tot = intval($orden['mensajes_totales'] ?? 0);
        $unit_f  = $vol_tot > 0 ? ($monto_total_orden / $vol_tot) : $monto_total_orden;
        $item = [
            'nombre_plantilla'      => 'Servicios de Mensajería Consolidada Meta (API)',
            'categoria'             => 'CONSOLIDADO',
            'volumen'               => $vol_tot,
            'mensajes_gratuitos'    => 0,
            'mensajes_pagados'      => $vol_tot,
            'precio_unitario_final' => round($unit_f, 4),
            'subtotal_final'        => round($monto_total_orden, 2),
        ];
        if ($es_master) {
            $item['costo_base'] = round(floatval($orden['costo_meta'] ?? 0), 4);
        }
        $items_response[] = $item;
    }

    $msgTotOrdRaw  = intval($orden['mensajes_totales'] ?? 0);
    $totPagDetNorm = ($totPagDet > 0) ? $totPagDet : max(0, $msgTotOrdRaw - $totGratDet);
    $totCombDet    = max($totVolDet, $totGratDet + $totPagDetNorm);
    $msgTotOrdNorm = max($msgTotOrdRaw, $totCombDet);

    $summary = [
        'id_orden'             => $id_orden,
        'codigo_orden'         => $orden['codigo_orden'] ?? null,
        'nombre_sede'          => $orden['nombre_sede'],
        'estado'               => $orden['estado'],
        'fecha_desde'          => $orden['fecha_desde'] ?? null,
        'fecha_hasta'          => $orden['fecha_hasta'] ?? null,
        'fecha_vencimiento'    => $orden['fecha_vencimiento'] ?? null,
        'mensajes_totales'     => $msgTotOrdNorm,
        'mensajes_entregados'  => ($totCombDet > 0 ? $totCombDet : $msgTotOrdNorm),
        'mensajes_gratuitos'   => $totGratDet,
        'mensajes_facturables' => $totPagDetNorm,
        'monto_total'       => $monto_total_orden,
        'monto_abonado_usd' => floatval($orden['monto_abonado_usd'] ?? 0),
        'saldo_pendiente_usd' => floatval($orden['saldo_pendiente_usd'] ?? $monto_total_orden),
        'metodo_pago'       => $orden['metodo_pago'] ?? null,
        'referencia_pago'   => $orden['referencia_pago'] ?? null,
        'fecha_pago'        => $orden['fecha_pago'] ?? null,
        'notas_pago'        => $orden['notas_pago'] ?? null,
        'comprobante_ruta'  => $orden['comprobante_ruta'] ?? null,
        'comprobante_path'  => $orden['comprobante_path'] ?? null,
        'comprobante_url'   => $orden['comprobante_url'] ?? null,
        'pdf_view_url'      => '../../imprimir_orden_waba.php?id=' . $id_orden,
        'pdf_download_url'  => '../../imprimir_orden_waba.php?id=' . $id_orden . '&download=1',
    ];

    if ($es_master) {
        $summary['costo_meta']      = round(floatval($orden['costo_meta'] ?? 0), 2);
        $summary['margen_ganancia'] = round(floatval($orden['margen_ganancia'] ?? 0), 2);
    }

    $payload = [
        'status'    => 'success',
        'is_master' => $es_master,
        'summary'   => $summary,
        'data'      => $items_response,
    ];

    return starfi_sanitize_waba_payload_for_role($payload, $es_master);
}

/**
 * Calcula las fechas de inicio del ciclo abierto actual y la próxima fecha programada de corte
 * según la configuración de la sede (`MENSUAL`, `QUINCENAL` o `SOLO_UMBRAL`).
 */
function starfi_compute_open_cycle_window(array $cfg, string $todayYmd): array {
    $ts = strtotime($todayYmd) ?: time();
    $year  = intval(date('Y', $ts));
    $month = intval(date('n', $ts));
    $day   = intval(date('j', $ts));
    $ciclo = strtoupper(trim((string)($cfg['ciclo_corte'] ?? 'MENSUAL')));
    $diaCorte = max(1, min(28, intval($cfg['dia_corte'] ?? 1)));

    if ($ciclo === 'QUINCENAL') {
        if ($day <= 15) {
            $inicio = sprintf('%04d-%02d-01', $year, $month);
            $prox   = sprintf('%04d-%02d-16', $year, $month);
        } else {
            $inicio = sprintf('%04d-%02d-16', $year, $month);
            $prox   = date('Y-m-d', mktime(0, 0, 0, $month + 1, 1, $year));
        }
        return [
            'ciclo_corte'            => 'QUINCENAL',
            'inicio_ciclo'           => $inicio,
            'proximo_corte_fecha'    => $prox,
            'proximo_corte_etiqueta' => 'Corte Quincenal (' . $prox . ')',
        ];
    }

    if ($ciclo === 'SOLO_UMBRAL') {
        return [
            'ciclo_corte'            => 'SOLO_UMBRAL',
            'inicio_ciclo'           => sprintf('%04d-%02d-01', $year, $month),
            'proximo_corte_fecha'    => null,
            'proximo_corte_etiqueta' => 'Corte automático al alcanzar umbral USD',
        ];
    }

    // MENSUAL (por defecto)
    if ($diaCorte === 1) {
        $inicio = sprintf('%04d-%02d-01', $year, $month);
        $prox   = date('Y-m-d', mktime(0, 0, 0, $month + 1, 1, $year));
    } elseif ($day >= $diaCorte) {
        $inicio = sprintf('%04d-%02d-%02d', $year, $month, $diaCorte);
        $prox   = date('Y-m-d', mktime(0, 0, 0, $month + 1, $diaCorte, $year));
    } else {
        $inicio = date('Y-m-d', mktime(0, 0, 0, $month - 1, $diaCorte, $year));
        $prox   = sprintf('%04d-%02d-%02d', $year, $month, $diaCorte);
    }

    return [
        'ciclo_corte'            => 'MENSUAL',
        'inicio_ciclo'           => $inicio,
        'proximo_corte_fecha'    => $prox,
        'proximo_corte_etiqueta' => 'Corte Mensual (' . $prox . ')',
    ];
}

/**
 * [OT 4/5 - Subtarea 1 y Subtarea 5]
 * Proyecta en tiempo real desde la BD local (`100% mysqli_prepare()`, 0 latencia cURL externa)
 * el Consumo Acumulado en Curso (no facturado aún) antes del próximo corte programado o por umbral,
 * devolviendo ÚNICAMENTE el monto final proyectado al cliente (0 exposición de costo_meta ni margen_ganancia a no-MASTER).
 */
function starfi_compute_local_unbilled_consumption(
    mysqli $con,
    int $idSede,
    array $sedeCfg,
    float $tasaBcv,
    string $todayYmd = '',
    bool $esMaster = false
): array {
    $hoy = ($todayYmd !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $todayYmd)) ? $todayYmd : date('Y-m-d');
    $win = starfi_compute_open_cycle_window($sedeCfg, $hoy);

    // Determinar punto inicial de búsqueda no facturado: día siguiente a la última orden activa o inicio del ciclo abierto
    $searchStart = $win['inicio_ciclo'];
    $stLastOrd = $con->prepare(
        "SELECT DATE_FORMAT(MAX(DATE(fecha_hasta)), '%Y-%m-%d') AS max_hasta
         FROM waba_ordenes_cobro
         WHERE id_sede = ?
           AND UPPER(TRIM(COALESCE(estado, ''))) NOT IN ('FUSIONADO', 'FUSIONADA', 'ANULADO', 'ANULADA')"
    );
    if ($stLastOrd) {
        $stLastOrd->bind_param("i", $idSede);
        if (@$stLastOrd->execute()) {
            $rLo = $stLastOrd->get_result();
            $rwLo = $rLo ? $rLo->fetch_assoc() : null;
            if (!empty($rwLo['max_hasta']) && strtotime((string)$rwLo['max_hasta'])) {
                $dayAfterLast = date('Y-m-d', strtotime((string)$rwLo['max_hasta'] . ' + 1 day'));
                if ($dayAfterLast < $searchStart) {
                    $searchStart = $dayAfterLast;
                }
            } else {
                $earliest = WabaBillingGuardService::getEarliestBillableDate($con, $idSede, $win['inicio_ciclo']);
                if ($earliest !== '' && $earliest < $searchStart) {
                    $searchStart = $earliest;
                }
            }
        }
        $stLastOrd->close();
    }

    if ($searchStart > $hoy) {
        $slices = [];
    } else {
        $slices = WabaBillingGuardService::resolveUnbilledSlices($con, $idSede, $searchStart, $hoy);
    }

    $costoUnitMktRef  = 0.0700;
    $costoUnitUtilRef = 0.0150;
    if (starfi_waba_table_exists($con, 'campanas_cuotas_sede')) {
        $stCuota = $con->prepare("SELECT costo_marketing_usd, costo_utility_usd FROM campanas_cuotas_sede WHERE id_sede = ? LIMIT 1");
        if ($stCuota) {
            $stCuota->bind_param("i", $idSede);
            if (@$stCuota->execute()) {
                $rCu = $stCuota->get_result();
                if ($rCu && ($rc = $rCu->fetch_assoc())) {
                    if (floatval($rc['costo_marketing_usd']) > 0) {
                        $costoUnitMktRef = floatval($rc['costo_marketing_usd']);
                    }
                    if (floatval($rc['costo_utility_usd']) > 0) {
                        $costoUnitUtilRef = floatval($rc['costo_utility_usd']);
                    }
                }
            }
            $stCuota->close();
        }
    }

    $hasCampDest = starfi_waba_table_exists($con, 'campanas_difusion_destinatarios');
    $colsCamp    = $hasCampDest ? starfi_waba_table_columns($con, 'campanas_difusion') : [];
    $colsDest    = $hasCampDest ? starfi_waba_table_columns($con, 'campanas_difusion_destinatarios') : [];
    $hasMsgTable = starfi_waba_table_exists($con, 'mensajes_y_eventos') && starfi_waba_table_exists($con, 'conversaciones');
    $colsMsg     = $hasMsgTable ? starfi_waba_table_columns($con, 'mensajes_y_eventos') : [];

    $mensajesTotales     = 0;
    $mensajesFacturables = 0;
    $mensajesGratuitos   = 0;
    $costoBaseInterno    = 0.0;

    foreach ($slices as $sl) {
        $desdeDt = $sl['desde'] . ' 00:00:00';
        $hastaDt = $sl['hasta'] . ' 23:59:59';
        $campIdsSlice = [];

        if ($hasCampDest && !empty($colsDest)) {
            $catExpr   = isset($colsCamp['template_category']) ? "c.template_category" : (isset($colsCamp['categoria_meta']) ? "c.categoria_meta" : "''");
            $dateCamp  = isset($colsCamp['fecha_creacion']) ? "c.fecha_creacion" : "c.created_at";
            $costExpr  = isset($colsDest['costo_usd'])
                ? "CASE WHEN d.costo_usd > 0 THEN d.costo_usd WHEN c.costo_unitario_usd > 0 THEN c.costo_unitario_usd ELSE ? END"
                : "CASE WHEN c.costo_unitario_usd > 0 THEN c.costo_unitario_usd ELSE ? END";
            $sedeWhere = isset($colsDest['id_sede'])
                ? "(d.id_sede = ? OR (d.id_sede = 0 AND c.id_sede = ?))"
                : "c.id_sede = ?";

            $sqlCampSl = "SELECT
                            UPPER(COALESCE(NULLIF($catExpr, ''), 'MARKETING')) AS cat,
                            COUNT(d.id) AS vol,
                            COALESCE(SUM($costExpr), 0) AS costo_camp,
                            GROUP_CONCAT(DISTINCT d.id_campana) AS camp_ids
                          FROM campanas_difusion_destinatarios d
                          LEFT JOIN campanas_difusion c ON d.id_campana = c.id
                          WHERE $sedeWhere
                            AND d.estado_envio IN ('ENVIADO', 'ENTREGADO', 'LEIDO', 'RESPONDIDO')
                            AND (
                                (d.fecha_envio >= ? AND d.fecha_envio <= ?)
                                OR (d.fecha_envio IS NULL AND $dateCamp >= ? AND $dateCamp <= ?)
                            )
                          GROUP BY cat";
            $stCampSl = $con->prepare($sqlCampSl);
            if ($stCampSl) {
                if (isset($colsDest['id_sede'])) {
                    $stCampSl->bind_param("diissss", $costoUnitMktRef, $idSede, $idSede, $desdeDt, $hastaDt, $desdeDt, $hastaDt);
                } else {
                    $stCampSl->bind_param("dissss", $costoUnitMktRef, $idSede, $desdeDt, $hastaDt, $desdeDt, $hastaDt);
                }
                if (@$stCampSl->execute()) {
                    $rCs = $stCampSl->get_result();
                    while ($rCs && ($rc = $rCs->fetch_assoc())) {
                        if (!empty($rc['camp_ids'])) {
                            foreach (explode(',', (string)$rc['camp_ids']) as $cidRaw) {
                                $cidInt = intval($cidRaw);
                                if ($cidInt > 0) {
                                    $campIdsSlice[$cidInt] = $cidInt;
                                }
                            }
                        }
                        $volC = intval($rc['vol'] ?? 0);
                        $mensajesTotales     += $volC;
                        $mensajesFacturables += $volC;
                        $costoBaseInterno    += max(0.0, floatval($rc['costo_camp'] ?? 0));
                    }
                }
                $stCampSl->close();
            }
        }

        if ($hasMsgTable && !empty($colsMsg)) {
            $excludeCampSql = "";
            $msgTypes       = "iss";
            $msgParams      = [$idSede, $desdeDt, $hastaDt];

            if ($hasCampDest && !empty($campIdsSlice) && isset($colsMsg['id_mensaje_meta'])) {
                $ph = implode(',', array_fill(0, count($campIdsSlice), '?'));
                $convJoinCond = isset($colsDest['id_conversacion'])
                    ? "AND (d2.id_conversacion = m.id_conversacion OR d2.id_conversacion = 0)"
                    : "";
                $excludeCampSql = " AND (
                    m.origen != 'API_TRANSACCIONAL'
                    OR m.id_mensaje_meta IS NULL
                    OR m.id_mensaje_meta = ''
                    OR NOT EXISTS (
                        SELECT 1 FROM campanas_difusion_destinatarios d2
                        WHERE d2.id_campana IN ($ph)
                          $convJoinCond
                          AND d2.id_mensaje_meta COLLATE utf8mb4_unicode_ci = m.id_mensaje_meta COLLATE utf8mb4_unicode_ci
                    )
                )";
                foreach ($campIdsSlice as $cidParam) {
                    $msgTypes   .= "i";
                    $msgParams[] = intval($cidParam);
                }
            }

            $dateColMsg = isset($colsMsg['timestamp']) ? 'm.timestamp' : 'm.fecha_hora';
            $catColExpr = isset($colsMsg['categoria_meta'])
                ? "UPPER(COALESCE(NULLIF(m.categoria_meta, ''), CASE WHEN m.origen = 'API_TRANSACCIONAL' THEN 'UTILITY' ELSE 'SERVICE' END))"
                : "'SERVICE'";
            $pagExpr    = isset($colsMsg['es_pagado']) ? "SUM(CASE WHEN m.es_pagado = 1 THEN 1 ELSE 0 END)" : "0";
            $gratExpr   = isset($colsMsg['es_pagado']) ? "SUM(CASE WHEN m.es_pagado = 0 OR m.es_pagado IS NULL THEN 1 ELSE 0 END)" : "COUNT(m.id)";
            $costColM   = isset($colsMsg['costo_meta_estimado']) ? "COALESCE(SUM(COALESCE(m.costo_meta_estimado, 0)), 0)" : "0";

            $sqlMsgSl = "SELECT
                            $catColExpr AS cat,
                            COUNT(m.id) AS vol,
                            $pagExpr AS pag,
                            $gratExpr AS grat,
                            $costColM AS costo_est
                         FROM mensajes_y_eventos m
                         INNER JOIN conversaciones conv ON m.id_conversacion = conv.id
                         INNER JOIN lineas_whatsapp l ON conv.id_linea = l.id
                         WHERE l.id_sede = ?
                           AND m.origen != 'CLIENTE'
                           AND COALESCE(m.estado_envio, '') != 'FALLIDO'
                           AND $dateColMsg >= ?
                           AND $dateColMsg <= ?
                           $excludeCampSql
                         GROUP BY cat";
            $stMsgSl = $con->prepare($sqlMsgSl);
            if ($stMsgSl) {
                $stMsgSl->bind_param($msgTypes, ...$msgParams);
                if (@$stMsgSl->execute()) {
                    $rMs = $stMsgSl->get_result();
                    while ($rMs && ($rm = $rMs->fetch_assoc())) {
                        $catM  = (string)($rm['cat'] ?: 'SERVICE');
                        $volM  = intval($rm['vol'] ?? 0);
                        $pagM  = intval($rm['pag'] ?? 0);
                        $gratM = intval($rm['grat'] ?? 0);
                        $cEst  = max(0.0, floatval($rm['costo_est'] ?? 0));

                        if ($cEst <= 0 && $pagM > 0) {
                            $uFallback = ($catM === 'MARKETING')
                                ? $costoUnitMktRef
                                : (($catM === 'UTILITY' || $catM === 'AUTHENTICATION') ? $costoUnitUtilRef : 0.0);
                            $cEst = $pagM * $uFallback;
                        }

                        $mensajesTotales     += $volM;
                        $mensajesFacturables += $pagM;
                        $mensajesGratuitos   += $gratM;
                        $costoBaseInterno    += $cEst;
                    }
                }
                $stMsgSl->close();
            }
        }
    }

    // Aplicar esquema comercial de la sede para proyectar ÚNICAMENTE el precio final cliente
    $tipoTarifa  = strtoupper(trim((string)($sedeCfg['tipo_tarifa'] ?? 'PORCENTAJE')));
    $valorTarifa = max(0.0, floatval($sedeCfg['valor'] ?? 10.0));
    $limiteFact  = round(max(0.0, floatval($sedeCfg['limite_facturacion'] ?? 0.0)), 2);

    if ($mensajesTotales === 0 && $costoBaseInterno <= 0.0) {
        $costoClienteFinal = 0.00;
    } elseif ($tipoTarifa === 'PORCENTAJE') {
        $costoClienteFinal = $costoBaseInterno * (1 + ($valorTarifa / 100));
    } elseif ($tipoTarifa === 'FIJA') {
        $costoClienteFinal = $costoBaseInterno + ($mensajesTotales * $valorTarifa);
    } elseif ($tipoTarifa === 'PORCENTAJE_VOLUMEN') {
        $p = $mensajesTotales > 1000 ? ($valorTarifa / 2) : $valorTarifa;
        $costoClienteFinal = $costoBaseInterno * (1 + ($p / 100));
    } else {
        $costoClienteFinal = $costoBaseInterno * 1.10;
    }
    $costoClienteFinal = round(max($costoBaseInterno, $costoClienteFinal), 2);
    $proyectadoVes     = round($costoClienteFinal * max(0.0001, $tasaBcv), 2);
    $pctUmbral         = ($limiteFact > 0) ? round(min(100.0, ($costoClienteFinal / $limiteFact) * 100), 1) : 0.0;

    $periodoDesdeVisible = !empty($slices) ? (string)$slices[0]['desde'] : $win['inicio_ciclo'];

    $resConsumo = [
        'periodo_desde'          => $periodoDesdeVisible,
        'periodo_hasta'          => $hoy,
        'ciclo_corte'            => $win['ciclo_corte'],
        'proximo_corte_fecha'    => $win['proximo_corte_fecha'],
        'proximo_corte_etiqueta' => $win['proximo_corte_etiqueta'],
        'mensajes_totales'       => $mensajesTotales,
        'mensajes_facturables'   => $mensajesFacturables,
        'mensajes_gratuitos'     => $mensajesGratuitos,
        'monto_proyectado_usd'   => $costoClienteFinal,
        'monto_proyectado_ves'   => $proyectadoVes,
        'limite_facturacion_usd' => $limiteFact,
        'porcentaje_umbral'      => $pctUmbral,
    ];

    if ($esMaster) {
        $resConsumo['costo_meta']      = round($costoBaseInterno, 4);
        $resConsumo['margen_ganancia'] = round(max(0.0, $costoClienteFinal - $costoBaseInterno), 4);
    }

    return starfi_sanitize_waba_payload_for_role($resConsumo, $esMaster);
}

/**
 * [OT 4/5 - Subtareas 1, 2, 3, 4 y 5]
 * Construye el Estado de Cuenta Ejecutivo y Panel de Autogestión para el Cliente / Gerente de Sede:
 * 1) Saldo Total Por Pagar (USD + VES-First BCV + desglose Pendiente vs En Revisión).
 * 2) Facturas Vencidas / Próximo Vencimiento.
 * 3) Consumo Acumulado en Curso (proyección en vivo antes del próximo corte).
 * 4) Semáforo de Estatus de la Línea WABA (VERDE / AMARILLO / ROJO).
 * 5) Alertas Claras de Observaciones de Tesorería (`OBSERVADO_RECHAZADO` pendientes por subsanar).
 * 6) Blindaje Absoluto de Privacidad (`0` exposición de `costo_meta` ni `margen_ganancia` a no-MASTER).
 */
function starfi_get_client_account_statement(
    mysqli $con,
    int $idSede,
    bool $esMaster = false,
    string $todayYmd = ''
): array {
    if ($idSede <= 0) {
        return ['status' => 'error', 'http_code' => 400, 'message' => 'Sede no válida para consultar Estado de Cuenta.'];
    }

    $hoyYmd = ($todayYmd !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $todayYmd)) ? $todayYmd : date('Y-m-d');

    $stSede = $con->prepare("SELECT * FROM sedes WHERE id = ? LIMIT 1");
    $sedeRow = null;
    if ($stSede) {
        $stSede->bind_param("i", $idSede);
        $stSede->execute();
        $rS = $stSede->get_result();
        $sedeRow = ($rS && $rS->num_rows > 0) ? $rS->fetch_assoc() : null;
        $stSede->close();
    }
    if (!$sedeRow) {
        return ['status' => 'error', 'http_code' => 404, 'message' => 'Sucursal no encontrada.'];
    }

    $moraEval = WabaBillingGuardService::evaluateAndSyncSedeMoraStatus($con, $idSede, null, $hoyYmd);
    $estadoFactWaba = !empty($moraEval['estado_facturacion'])
        ? strtoupper(trim((string)$moraEval['estado_facturacion']))
        : strtoupper(trim((string)($sedeRow['estado_facturacion_waba'] ?? 'AL_DIA')));
    $motivoSuspWaba = trim((string)($moraEval['motivo'] ?? ($sedeRow['motivo_suspension_waba'] ?? '')));

    $bcv     = starfi_get_waba_bcv_rate($con);
    $tasaBcv = max(0.0001, floatval($bcv['tasa_bcv'] ?? 1.0));
    $sedeCfg = WabaBillingGuardService::getSedeBillingConfig($con, $idSede);
    $diasAviso = max(1, intval($sedeCfg['dias_aviso_previo'] ?? 2));
    $avisoHorizonYmd = date('Y-m-d', strtotime($hoyYmd . ' + ' . $diasAviso . ' days'));

    // 1. Facturas / Órdenes de la Sede (KPI 1 Saldo Pendiente + KPI 2 Vencidas / Próximo Vencimiento)
    $saldoTotalUsd        = 0.00;
    $saldoTotalVes        = 0.00;
    $saldoReportableUsd   = 0.00;
    $saldoReportableVes   = 0.00;
    $enRevisionUsd        = 0.00;
    $enRevisionVes        = 0.00;
    $totalPagadoVerifUsd  = 0.00;
    $facturasAbiertasCnt  = 0;
    $facturasPendCnt      = 0;
    $facturasRevisionCnt  = 0;
    $facturasPagadasCnt   = 0;

    $vencidasCnt          = 0;
    $montoVencidoUsd      = 0.00;
    $montoVencidoVes      = 0.00;
    $vencidaMasAntigua    = null;
    $porVencerCnt         = 0;
    $proximoVencimiento   = null;
    $facturasPendientesQuick = [];

    $stOrds = $con->prepare(
        "SELECT o.*, s.nombre_sede
         FROM waba_ordenes_cobro o
         INNER JOIN sedes s ON s.id = o.id_sede
         WHERE o.id_sede = ?
           AND UPPER(TRIM(COALESCE(o.estado, ''))) NOT IN ('FUSIONADO', 'FUSIONADA', 'ANULADO', 'ANULADA')
         ORDER BY COALESCE(o.fecha_vencimiento, o.fecha_hasta) ASC, o.id ASC"
    );
    if ($stOrds) {
        $stOrds->bind_param("i", $idSede);
        $stOrds->execute();
        $rOrds = $stOrds->get_result();
        while ($rOrds && ($ro = $rOrds->fetch_assoc())) {
            $norm = starfi_normalize_waba_order_row($ro, $con, $sedeCfg);
            $oid  = intval($norm['id'] ?? 0);
            $est  = strtoupper(trim((string)($norm['estado'] ?? 'PENDIENTE')));
            $mTot = round(max(0.0, floatval($norm['monto_total'] ?? 0)), 2);
            $mAbo = round(max(0.0, floatval($norm['monto_abonado_usd'] ?? 0)), 2);
            $sUsd = ($est === 'PAGADO') ? 0.00 : round(max(0.0, $mTot - $mAbo), 2);
            $sVes = round($sUsd * $tasaBcv, 2);
            $venc = (string)($norm['fecha_vencimiento'] ?? $hoyYmd);
            $codVis = !empty($norm['codigo_orden'])
                ? (string)$norm['codigo_orden']
                : ('NC-' . date('Y', strtotime((string)$norm['fecha_emision'])) . '-' . str_pad((string)$oid, 4, '0', STR_PAD_LEFT));

            if ($est === 'PAGADO') {
                $facturasPagadasCnt++;
                $totalPagadoVerifUsd = round($totalPagadoVerifUsd + $mTot, 2);
                continue;
            }

            if (!in_array($est, ['PENDIENTE', 'EN_REVISION'], true)) {
                continue;
            }

            $totalPagadoVerifUsd = round($totalPagadoVerifUsd + $mAbo, 2);
            $facturasAbiertasCnt++;
            $saldoTotalUsd = round($saldoTotalUsd + $sUsd, 2);
            $saldoTotalVes = round($saldoTotalVes + $sVes, 2);

            if ($est === 'PENDIENTE') {
                $facturasPendCnt++;
                $saldoReportableUsd = round($saldoReportableUsd + $sUsd, 2);
                $saldoReportableVes = round($saldoReportableVes + $sVes, 2);
            } else {
                $facturasRevisionCnt++;
                $enRevisionUsd = round($enRevisionUsd + $sUsd, 2);
                $enRevisionVes = round($enRevisionVes + $sVes, 2);
            }

            $esVencidaHoy = ($venc < $hoyYmd && ($sUsd > 0.001 || $mTot <= 0.0));
            $esPorVencerHoy = (!$esVencidaHoy && $est === 'PENDIENTE' && $venc >= $hoyYmd && $venc <= $avisoHorizonYmd);

            if ($esVencidaHoy) {
                $vencidasCnt++;
                $montoVencidoUsd = round($montoVencidoUsd + $sUsd, 2);
                $montoVencidoVes = round($montoVencidoVes + $sVes, 2);
                if ($vencidaMasAntigua === null || $venc < $vencidaMasAntigua) {
                    $vencidaMasAntigua = $venc;
                }
            } else {
                if ($esPorVencerHoy) {
                    $porVencerCnt++;
                }
                if ($proximoVencimiento === null || $venc < $proximoVencimiento['fecha_vencimiento']) {
                    $diasRest = (int)round((strtotime($venc) - strtotime($hoyYmd)) / 86400);
                    $proximoVencimiento = [
                        'id_orden'          => $oid,
                        'codigo_orden'      => $codVis,
                        'fecha_vencimiento' => $venc,
                        'dias_restantes'    => max(0, $diasRest),
                        'saldo_usd'         => $sUsd,
                        'saldo_ves'         => $sVes,
                        'estado'            => $est,
                    ];
                }
            }

            $facturasPendientesQuick[] = [
                'id'                  => $oid,
                'codigo_orden'        => $codVis,
                'fecha_desde'         => (string)($norm['fecha_desde'] ?? ''),
                'fecha_hasta'         => (string)($norm['fecha_hasta'] ?? ''),
                'fecha_emision'       => (string)($norm['fecha_emision'] ?? ''),
                'fecha_vencimiento'   => $venc,
                'mensajes_totales'    => intval($norm['mensajes_totales'] ?? 0),
                'monto_total'         => $mTot,
                'monto_abonado_usd'   => $mAbo,
                'saldo_pendiente_usd' => $sUsd,
                'saldo_pendiente_ves' => $sVes,
                'estado'              => $est,
                'es_vencida'          => $esVencidaHoy ? 1 : 0,
                'por_vencer'          => $esPorVencerHoy ? 1 : 0,
                'pdf_view_url'        => '../../imprimir_orden_waba.php?id=' . $oid,
                'pdf_download_url'    => '../../imprimir_orden_waba.php?id=' . $oid . '&download=1',
            ];
        }
        $stOrds->close();
    }

    // 2. KPI 3: Consumo Acumulado en Curso (no facturado aún)
    $consumoEnCurso = starfi_compute_local_unbilled_consumption($con, $idSede, $sedeCfg, $tasaBcv, $hoyYmd, $esMaster);

    // 3. Seguimiento en Vivo de Pagos Generados y Alertas de Observaciones de Tesorería (Subtarea 3)
    $resumenPagos = [
        'total_pagos'                 => 0,
        'reportados_count'            => 0,
        'en_revision_count'           => 0,
        'verificados_count'           => 0,
        'observados_pendientes_count' => 0,
        'verificado_usd'              => 0.00,
        'verificado_ves'              => 0.00,
    ];
    $observacionesTesoreria = [];
    $ultimosPagos = [];

    $colsPag = starfi_waba_table_columns($con, 'waba_ordenes_pagos');
    if (!empty($colsPag)) {
        $stSumP = $con->prepare(
            "SELECT
                COUNT(*) AS total_pagos,
                COALESCE(SUM(CASE WHEN estado = 'REPORTADO' THEN 1 ELSE 0 END), 0) AS reportados_cnt,
                COALESCE(SUM(CASE WHEN estado = 'EN_REVISION' THEN 1 ELSE 0 END), 0) AS en_revision_cnt,
                COALESCE(SUM(CASE WHEN estado = 'VERIFICADO' THEN 1 ELSE 0 END), 0) AS verificados_cnt,
                COALESCE(SUM(CASE WHEN estado = 'OBSERVADO_RECHAZADO' AND COALESCE(subsanado_por_pago_id, 0) = 0 THEN 1 ELSE 0 END), 0) AS obs_pend_cnt,
                COALESCE(SUM(CASE WHEN estado = 'VERIFICADO' THEN monto_total_usd ELSE 0 END), 0) AS verif_usd,
                COALESCE(SUM(CASE WHEN estado = 'VERIFICADO' THEN monto_equivalente_ves ELSE 0 END), 0) AS verif_ves
             FROM waba_ordenes_pagos
             WHERE id_sede = ?"
        );
        if ($stSumP) {
            $stSumP->bind_param("i", $idSede);
            $stSumP->execute();
            $rSp = $stSumP->get_result();
            if ($rSp && ($rowSp = $rSp->fetch_assoc())) {
                $resumenPagos = [
                    'total_pagos'                 => intval($rowSp['total_pagos']),
                    'reportados_count'            => intval($rowSp['reportados_cnt']),
                    'en_revision_count'           => intval($rowSp['en_revision_cnt']),
                    'verificados_count'           => intval($rowSp['verificados_cnt']),
                    'observados_pendientes_count' => intval($rowSp['obs_pend_cnt']),
                    'verificado_usd'              => round(floatval($rowSp['verif_usd']), 2),
                    'verificado_ves'              => round(floatval($rowSp['verif_ves']), 2),
                ];
            }
            $stSumP->close();
        }

        // Pagos observados por Tesorería pendientes por subsanar
        $stObs = $con->prepare(
            "SELECT id, codigo_pago, id_sede, id_orden_principal, intento_nro, es_consolidado, cantidad_ordenes,
                    metodo_pago, referencia_pago, banco_emisor, titular_emisor, telefono_emisor,
                    fecha_pago, tasa_bcv, monto_total_usd, monto_equivalente_ves, comprobante_ruta,
                    estado, motivo_observacion, fecha_verificacion
             FROM waba_ordenes_pagos
             WHERE id_sede = ?
               AND estado = 'OBSERVADO_RECHAZADO'
               AND COALESCE(subsanado_por_pago_id, 0) = 0
             ORDER BY id DESC"
        );
        if ($stObs) {
            $stObs->bind_param("i", $idSede);
            $stObs->execute();
            $rObs = $stObs->get_result();
            while ($rObs && ($po = $rObs->fetch_assoc())) {
                $pidObs = intval($po['id']);
                $po['comprobante_url']         = starfi_waba_receipt_secure_url($po['comprobante_ruta'] ?? null);
                $po['recibo_pdf_url']          = '../../imprimir_orden_waba.php?id_pago=' . $pidObs;
                $po['recibo_pdf_download_url'] = '../../imprimir_orden_waba.php?id_pago=' . $pidObs . '&download=1';
                $po['ordenes_items']           = [];
                $observacionesTesoreria[$pidObs] = $po;
            }
            $stObs->close();
        }

        if (!empty($observacionesTesoreria)) {
            $stObsIt = $con->prepare(
                "SELECT id_pago, id_orden, codigo_orden, monto_orden_usd, monto_aplicado_usd, tasa_bcv, monto_aplicado_ves
                 FROM waba_ordenes_pagos_items
                 WHERE id_pago = ?
                 ORDER BY id_orden ASC"
            );
            if ($stObsIt) {
                foreach (array_keys($observacionesTesoreria) as $pidK) {
                    $stObsIt->bind_param("i", $pidK);
                    $stObsIt->execute();
                    $rOi = $stObsIt->get_result();
                    while ($rOi && ($oiRow = $rOi->fetch_assoc())) {
                        $observacionesTesoreria[$pidK]['ordenes_items'][] = $oiRow;
                    }
                }
                $stObsIt->close();
            }
        }

        // Últimos 5 pagos generados por la sede para seguimiento rápido
        $stRec = $con->prepare(
            "SELECT id, codigo_pago, intento_nro, es_consolidado, cantidad_ordenes, metodo_pago, referencia_pago,
                    fecha_pago, tasa_bcv, monto_total_usd, monto_equivalente_ves, estado, motivo_observacion,
                    subsanado_por_pago_id, fecha_verificacion
             FROM waba_ordenes_pagos
             WHERE id_sede = ?
             ORDER BY id DESC
             LIMIT 5"
        );
        if ($stRec) {
            $stRec->bind_param("i", $idSede);
            $stRec->execute();
            $rRec = $stRec->get_result();
            while ($rRec && ($pr = $rRec->fetch_assoc())) {
                $pidR = intval($pr['id']);
                $pr['recibo_pdf_url']          = '../../imprimir_orden_waba.php?id_pago=' . $pidR;
                $pr['recibo_pdf_download_url'] = '../../imprimir_orden_waba.php?id_pago=' . $pidR . '&download=1';
                $ultimosPagos[] = $pr;
            }
            $stRec->close();
        }
    }

    // 4. KPI 4: Semáforo de Estatus de la Línea WABA
    $lineasTotalCnt   = 0;
    $lineasActivasCnt = 0;
    $numeroPrincipal  = '';
    $lineasDetalle    = [];
    $colsLin = starfi_waba_table_columns($con, 'lineas_whatsapp');
    if (!empty($colsLin)) {
        $stLinS = $con->prepare("SELECT id, numero_telefono, estado FROM lineas_whatsapp WHERE id_sede = ? ORDER BY (estado = 'ACTIVO') DESC, id ASC");
        if ($stLinS) {
            $stLinS->bind_param("i", $idSede);
            $stLinS->execute();
            $rLs = $stLinS->get_result();
            while ($rLs && ($rl = $rLs->fetch_assoc())) {
                $lineasTotalCnt++;
                $estL = strtoupper(trim((string)($rl['estado'] ?? 'INACTIVO')));
                if ($estL === 'ACTIVO') {
                    $lineasActivasCnt++;
                }
                if ($numeroPrincipal === '' && !empty($rl['numero_telefono'])) {
                    $numeroPrincipal = trim((string)$rl['numero_telefono']);
                }
                $lineasDetalle[] = [
                    'id'              => intval($rl['id']),
                    'numero_telefono' => trim((string)($rl['numero_telefono'] ?? '')),
                    'estado'          => $estL,
                ];
            }
            $stLinS->close();
        }
    }

    $campanasFalloPagoCnt = 0;
    if (starfi_waba_table_exists($con, 'campanas_difusion')) {
        $stCf = $con->prepare("SELECT COUNT(*) AS c FROM campanas_difusion WHERE id_sede = ? AND estado = 'PAUSADA_FALLO_PAGO'");
        if ($stCf) {
            $stCf->bind_param("i", $idSede);
            if (@$stCf->execute()) {
                $rCf = $stCf->get_result();
                $campanasFalloPagoCnt = intval(($rCf ? $rCf->fetch_assoc()['c'] : 0) ?? 0);
            }
            $stCf->close();
        }
    }

    $obsPendCnt = intval($resumenPagos['observados_pendientes_count']);
    $pagEnRevCnt = intval($resumenPagos['reportados_count']) + intval($resumenPagos['en_revision_count']);

    if ($estadoFactWaba === 'SUSPENDIDA_POR_MORA') {
        $semaforoColor  = 'ROJO';
        $semaforoCodigo = 'SUSPENDIDA_POR_MORA';
        $semaforoTitulo = 'SUSPENDIDA POR MORA';
        $semaforoDesc   = $motivoSuspWaba !== ''
            ? $motivoSuspWaba
            : 'Envíos de difusión y plantillas pagas bloqueados preventivamente por facturas vencidas.';
    } elseif ($campanasFalloPagoCnt > 0) {
        $semaforoColor  = 'ROJO';
        $semaforoCodigo = 'PAUSADA_FALLO_PAGO_META';
        $semaforoTitulo = 'PAUSADA · INCIDENCIA META';
        $semaforoDesc   = 'Se detectó pausa preventiva en ' . $campanasFalloPagoCnt . ' campaña(s) por elegibilidad financiera en Meta Cloud API.';
    } elseif ($lineasTotalCnt > 0 && $lineasActivasCnt === 0) {
        $semaforoColor  = 'ROJO';
        $semaforoCodigo = 'LINEA_INACTIVA';
        $semaforoTitulo = 'LÍNEA WABA INACTIVA';
        $semaforoDesc   = 'La línea oficial de WhatsApp de esta sede se encuentra desactivada en configuración.';
    } elseif ($obsPendCnt > 0) {
        $semaforoColor  = 'AMARILLO';
        $semaforoCodigo = 'OBSERVACION_TESORERIA';
        $semaforoTitulo = 'ATENCIÓN · PAGO OBSERVADO';
        $semaforoDesc   = 'Tesorería dejó observaciones en ' . $obsPendCnt . ' pago(s). Subsane el comprobante para completar su conciliación.';
    } elseif ($vencidasCnt > 0) {
        $semaforoColor  = 'AMARILLO';
        $semaforoCodigo = 'FACTURAS_VENCIDAS';
        $semaforoTitulo = 'ATENCIÓN · FACTURA VENCIDA';
        $semaforoDesc   = 'Posee ' . $vencidasCnt . ' factura(s) vencida(s) por $' . number_format($montoVencidoUsd, 2) . ' USD. Reporte su pago para evitar suspensión.';
    } elseif ($porVencerCnt > 0) {
        $semaforoColor  = 'AMARILLO';
        $semaforoCodigo = 'FACTURA_POR_VENCER';
        $semaforoTitulo = 'OPERATIVA · POR VENCER';
        $semaforoDesc   = 'Línea activa. Posee ' . $porVencerCnt . ' factura(s) próxima(s) a vencer en los próximos ' . $diasAviso . ' día(s).';
    } elseif ($pagEnRevCnt > 0 || $facturasRevisionCnt > 0) {
        $semaforoColor  = 'AMARILLO';
        $semaforoCodigo = 'PAGO_EN_REVISION';
        $semaforoTitulo = 'OPERATIVA · PAGO EN REVISIÓN';
        $semaforoDesc   = 'Línea activa. Su soporte de pago se encuentra en verificación administrativa por Tesorería.';
    } else {
        $semaforoColor  = 'VERDE';
        $semaforoCodigo = 'OPERATIVA_AL_DIA';
        $semaforoTitulo = 'LÍNEA OPERATIVA · AL DÍA';
        $semaforoDesc   = 'Envíos de campañas, plantillas y mensajería oficial WhatsApp API 100% habilitados.';
    }

    $result = [
        'status'    => 'success',
        'is_master' => $esMaster,
        'sede'      => [
            'id'                      => $idSede,
            'nombre_sede'             => (string)($sedeRow['nombre_sede'] ?? ('Sede #' . $idSede)),
            'estado_facturacion_waba' => $estadoFactWaba,
        ],
        'bcv' => $bcv,
        'kpis_estado_cuenta' => [
            'saldo_pendiente' => [
                'saldo_total_usd'            => $saldoTotalUsd,
                'saldo_total_ves'            => $saldoTotalVes,
                'saldo_libre_reportable_usd' => $saldoReportableUsd,
                'saldo_libre_reportable_ves' => $saldoReportableVes,
                'en_revision_usd'            => $enRevisionUsd,
                'en_revision_ves'            => $enRevisionVes,
                'total_pagado_verificado_usd'=> $totalPagadoVerifUsd,
                'facturas_abiertas_count'    => $facturasAbiertasCnt,
                'facturas_pendientes_count'  => $facturasPendCnt,
                'facturas_en_revision_count' => $facturasRevisionCnt,
                'facturas_pagadas_count'     => $facturasPagadasCnt,
            ],
            'vencimiento' => [
                'vencidas_count'            => $vencidasCnt,
                'monto_vencido_usd'         => $montoVencidoUsd,
                'monto_vencido_ves'         => $montoVencidoVes,
                'vencida_mas_antigua_fecha' => $vencidaMasAntigua,
                'por_vencer_count'          => $porVencerCnt,
                'proximo_vencimiento'       => $proximoVencimiento,
            ],
            'consumo_en_curso' => $consumoEnCurso,
            'estado_linea'     => [
                'semaforo'                => $semaforoColor,
                'codigo_estatus'          => $semaforoCodigo,
                'etiqueta'                => $semaforoTitulo,
                'descripcion'             => $semaforoDesc,
                'numero_principal'        => $numeroPrincipal,
                'lineas_activas_count'    => $lineasActivasCnt,
                'lineas_total_count'      => $lineasTotalCnt,
                'lineas'                  => $lineasDetalle,
                'estado_facturacion_waba' => $estadoFactWaba,
                'campanas_pausadas_meta'  => $campanasFalloPagoCnt,
            ],
        ],
        'observaciones_tesoreria' => array_values($observacionesTesoreria),
        'resumen_pagos'           => $resumenPagos,
        'ultimos_pagos'           => $ultimosPagos,
        'facturas_pendientes'     => $facturasPendientesQuick,
    ];

    return starfi_sanitize_waba_payload_for_role($result, $esMaster);
}

// Modo librería para cron_waba_billing.php y suites QA
if (defined('WABA_BILLING_LIB_ONLY') && WABA_BILLING_LIB_ONLY === true) {
    return;
}

// =========================================================================
// CONTROLADOR HTTP / AJAX
// =========================================================================
require_once __DIR__ . '/../../core/auth.php';
requireAuth();

if (!hasPermission('waba_ordenes') && !hasPermission('whatsapp_analytics')) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Acceso denegado.']);
    exit;
}

$agente = getAgenteInfo();
$es_master = (strtoupper(trim((string)($agente['rol'] ?? ''))) === 'MASTER' || intval($agente['id'] ?? 0) === 1);
$id_sede_agente = intval($agente['id_sede'] ?? 0);
$id_usuario_actual = intval($agente['id'] ?? 0);

session_write_close();

$con = getDbConnection();
if (!$con) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Error de conexión a la base de datos']);
    exit;
}

ensureWabaBillingSchema($con);

$action = trim((string)($_POST['action'] ?? ''));

// Bloqueo explícito de instalación de cron vía HTTP (QA-BUG-CRM3-01)
if ($action === 'install_cron') {
    http_response_code(403);
    registrar_auditoria(
        'waba_ordenes',
        'BLOQUEO_INSTALL_CRON_HTTP',
        'Intento bloqueado de instalar tarea programada vía HTTP; restringido exclusivamente a CLI.',
        null,
        ['action' => 'install_cron', 'cli_script' => 'modules/waba_ordenes/test_ia/install_cron_waba.php'],
        $con,
        $id_usuario_actual,
        $id_sede_agente > 0 ? $id_sede_agente : null
    );
    echo json_encode([
        'status'  => 'error',
        'code'    => 'CLI_ONLY',
        'message' => 'Por seguridad, el registro de tareas programadas está deshabilitado vía HTTP. Ejecute por consola del servidor: php modules/waba_ordenes/test_ia/install_cron_waba.php',
    ]);
    exit;
}

// Acciones de gestión directa de órdenes requieren permiso waba_ordenes
$ordenes_module_actions = [
    'get_account_statement',
    'get_orders',
    'get_order_details',
    'report_payment',
    'register_payment',
    'mark_paid',
    'verify_payment',
    'resend_notification',
    'delete_order',
    'get_bcv_rate',
    'save_bcv_rate',
    'get_pending_orders_sede',
    'register_consolidated_payment',
    'subsanar_payment',
    'get_payments',
    'get_payment_detail',
    'verify_payment_tx',
];
if (in_array($action, $ordenes_module_actions, true) && !hasPermission('waba_ordenes')) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Acceso denegado: su rol no posee autorización para el módulo waba_ordenes.']);
    exit;
}

$master_only_actions = [
    'get_sede_config',
    'save_sede_config',
    'save_tarifa',
    'check_last_order',
    'generate_order',
    'emitir_orden',
    'generate_massive_orders',
    'resend_notification',
    'delete_order',
    'verify_payment',
    'verify_payment_tx',
    'save_bcv_rate',
];

if (in_array($action, $master_only_actions, true) && !$es_master) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Acceso denegado. Esta acción es exclusiva del rol MASTER.']);
    exit;
}

if ($action === 'get_sede_config') {
    $id_sede = intval($_POST['id_sede'] ?? 0);

    $stmt = $con->prepare("SELECT gerente_nombre, gerente_telefono, gerente_email, pref_not_cobro, estado_facturacion_waba, motivo_suspension_waba FROM sedes WHERE id = ? LIMIT 1");
    $sede_info = null;
    if ($stmt) {
        $stmt->bind_param("i", $id_sede);
        $stmt->execute();
        $sede_info = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }

    $tarifa_info = WabaBillingGuardService::getSedeBillingConfig($con, $id_sede);

    echo json_encode(['status' => 'success', 'sede' => $sede_info, 'tarifa' => $tarifa_info]);
    exit;
}

if ($action === 'save_sede_config' || $action === 'save_tarifa') {
    $id_sede = intval($_POST['id_sede'] ?? 0);
    if ($id_sede <= 0) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Sede no válida.']);
        exit;
    }
    $gerente_nombre      = trim((string)($_POST['gerente_nombre'] ?? ''));
    $gerente_telefono    = trim((string)($_POST['gerente_telefono'] ?? ''));
    $gerente_email       = trim((string)($_POST['gerente_email'] ?? ''));
    $pref_not_cobro      = strtoupper(trim((string)($_POST['pref_not_cobro'] ?? 'WHATSAPP')));
    if (!in_array($pref_not_cobro, ['WHATSAPP', 'EMAIL', 'AMBOS'], true)) {
        $pref_not_cobro = 'WHATSAPP';
    }
    $tipo_tarifa         = strtoupper(trim((string)($_POST['tipo_tarifa'] ?? 'PORCENTAJE')));
    if (!in_array($tipo_tarifa, ['PORCENTAJE', 'FIJA', 'PORCENTAJE_VOLUMEN'], true)) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'success' => false, 'message' => 'El tipo de tarifa indicado no es válido.']);
        exit;
    }
    $raw_valor           = $_POST['valor'] ?? 10.00;
    if (!is_numeric($raw_valor) || floatval($raw_valor) < 0) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'success' => false, 'message' => 'El valor de la tarifa no puede ser negativo.']);
        exit;
    }
    $valor               = floatval($raw_valor);
    $raw_limite          = $_POST['limite_facturacion'] ?? 0.00;
    if (!is_numeric($raw_limite) || floatval($raw_limite) < 0) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'success' => false, 'message' => 'El límite de facturación no puede ser negativo.']);
        exit;
    }
    $limite_facturacion  = floatval($raw_limite);
    $notas               = trim((string)($_POST['notas'] ?? ''));

    $prevCfg = WabaBillingGuardService::getSedeBillingConfig($con, $id_sede);
    $ciclo_corte = isset($_POST['ciclo_corte'])
        ? strtoupper(trim((string)$_POST['ciclo_corte']))
        : (string)$prevCfg['ciclo_corte'];
    if (!in_array($ciclo_corte, ['MENSUAL', 'QUINCENAL', 'SOLO_UMBRAL'], true)) {
        $ciclo_corte = 'MENSUAL';
    }
    $dia_corte = isset($_POST['dia_corte'])
        ? max(1, min(28, intval($_POST['dia_corte'])))
        : intval($prevCfg['dia_corte']);
    $dias_gracia = isset($_POST['dias_gracia'])
        ? max(0, min(90, intval($_POST['dias_gracia'])))
        : intval($prevCfg['dias_gracia']);
    $dias_aviso_previo = isset($_POST['dias_aviso_previo'])
        ? max(1, min(30, intval($_POST['dias_aviso_previo'])))
        : intval($prevCfg['dias_aviso_previo']);
    $bloqueo_mora_activo = isset($_POST['bloqueo_mora_activo'])
        ? (intval($_POST['bloqueo_mora_activo']) === 1 ? 1 : 0)
        : intval($prevCfg['bloqueo_mora_activo']);

    $prevSede = null;
    $stmtPs = $con->prepare("SELECT gerente_nombre, gerente_telefono, gerente_email, pref_not_cobro FROM sedes WHERE id = ? LIMIT 1");
    if ($stmtPs) {
        $stmtPs->bind_param("i", $id_sede);
        $stmtPs->execute();
        $prevSede = $stmtPs->get_result()->fetch_assoc();
        $stmtPs->close();
    }

    $prevTarifa = null;
    $stmtPt = $con->prepare("SELECT * FROM waba_tarifas_sede WHERE id_sede = ? LIMIT 1");
    if ($stmtPt) {
        $stmtPt->bind_param("i", $id_sede);
        $stmtPt->execute();
        $prevTarifa = $stmtPt->get_result()->fetch_assoc();
        $stmtPt->close();
    }

    $stmt = $con->prepare("UPDATE sedes SET gerente_nombre = ?, gerente_telefono = ?, gerente_email = ?, pref_not_cobro = ? WHERE id = ?");
    if ($stmt) {
        $stmt->bind_param("ssssi", $gerente_nombre, $gerente_telefono, $gerente_email, $pref_not_cobro, $id_sede);
        $stmt->execute();
        $stmt->close();
    }

    if ($prevTarifa) {
        $stmt = $con->prepare(
            "UPDATE waba_tarifas_sede
             SET tipo_tarifa = ?, valor = ?, notas_negociacion = ?, limite_facturacion = ?,
                 ciclo_corte = ?, dia_corte = ?, dias_gracia = ?, dias_aviso_previo = ?, bloqueo_mora_activo = ?
             WHERE id_sede = ?"
        );
        if ($stmt) {
            $stmt->bind_param(
                "sdsdsiiiii",
                $tipo_tarifa,
                $valor,
                $notas,
                $limite_facturacion,
                $ciclo_corte,
                $dia_corte,
                $dias_gracia,
                $dias_aviso_previo,
                $bloqueo_mora_activo,
                $id_sede
            );
            $stmt->execute();
            $stmt->close();
        }
    } else {
        $stmt = $con->prepare(
            "INSERT INTO waba_tarifas_sede
                (id_sede, tipo_tarifa, valor, notas_negociacion, limite_facturacion, ciclo_corte, dia_corte, dias_gracia, dias_aviso_previo, bloqueo_mora_activo)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        if ($stmt) {
            $stmt->bind_param(
                "isdsdsiiii",
                $id_sede,
                $tipo_tarifa,
                $valor,
                $notas,
                $limite_facturacion,
                $ciclo_corte,
                $dia_corte,
                $dias_gracia,
                $dias_aviso_previo,
                $bloqueo_mora_activo
            );
            $stmt->execute();
            $stmt->close();
        }
    }

    $moraSync = WabaBillingGuardService::evaluateAndSyncSedeMoraStatus($con, $id_sede, $id_usuario_actual);

    registrar_auditoria(
        'waba_ordenes',
        'ACTUALIZAR_TARIFA_SEDE',
        "Configuración de tarifa, ciclo ($ciclo_corte) y mora actualizada para sede #$id_sede",
        ['sede' => $prevSede, 'tarifa' => $prevTarifa],
        [
            'sede' => [
                'gerente_nombre'   => $gerente_nombre,
                'gerente_telefono' => $gerente_telefono,
                'gerente_email'    => $gerente_email,
                'pref_not_cobro'   => $pref_not_cobro,
            ],
            'tarifa' => [
                'tipo_tarifa'         => $tipo_tarifa,
                'valor'               => $valor,
                'limite_facturacion'  => $limite_facturacion,
                'ciclo_corte'         => $ciclo_corte,
                'dia_corte'           => $dia_corte,
                'dias_gracia'         => $dias_gracia,
                'dias_aviso_previo'   => $dias_aviso_previo,
                'bloqueo_mora_activo' => $bloqueo_mora_activo,
                'notas_negociacion'   => $notas,
            ],
            'estado_sede_mora' => $moraSync['estado_facturacion'] ?? 'AL_DIA',
        ],
        $con,
        $id_usuario_actual,
        $id_sede
    );

    echo json_encode([
        'status'           => 'success',
        'message'          => 'Configuración de facturación, vencimiento y control de mora guardada exitosamente.',
        'estado_sede_mora' => $moraSync['estado_facturacion'] ?? 'AL_DIA',
    ]);
    exit;
}

if ($action === 'check_last_order') {
    $id_sede = intval($_POST['id_sede'] ?? 0);
    $fecha_hasta = trim((string)($_POST['fecha_hasta'] ?? date('Y-m-d')));
    $fecha_desde = date('Y-m-01');
    $tiene_pendiente = false;
    $pendiente_id = null;

    $stmt = $con->prepare("SELECT id, estado, fecha_desde, fecha_hasta FROM waba_ordenes_cobro WHERE id_sede = ? AND estado NOT IN ('FUSIONADO', 'ANULADA') ORDER BY id DESC LIMIT 1");
    if ($stmt) {
        $stmt->bind_param("i", $id_sede);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($row = $res->fetch_assoc()) {
            if ($row['estado'] === 'PENDIENTE') {
                $tiene_pendiente = true;
                $pendiente_id = intval($row['id']);
                $fecha_desde = $row['fecha_desde'];
            } else {
                $fecha_desde = date('Y-m-d', strtotime($row['fecha_hasta'] . ' + 1 day'));
            }
        }
        $stmt->close();
    }

    echo json_encode([
        'status'          => 'success',
        'fecha_desde'     => $fecha_desde,
        'fecha_hasta'     => $fecha_hasta,
        'tiene_pendiente' => $tiene_pendiente,
        'pendiente_id'    => $pendiente_id,
    ]);
    exit;
}

if ($action === 'generate_order' || $action === 'emitir_orden') {
    $id_sede = intval($_POST['id_sede'] ?? 0);
    $fecha_desde = trim((string)($_POST['fecha_desde'] ?? ''));
    $fecha_hasta = trim((string)($_POST['fecha_hasta'] ?? ''));
    $orden_pendiente_id = !empty($_POST['orden_pendiente_id']) ? intval($_POST['orden_pendiente_id']) : null;

    if ($orden_pendiente_id === null && $id_sede > 0 && $fecha_desde !== '' && $fecha_hasta !== '') {
        $slicesGen = WabaBillingGuardService::resolveUnbilledSlices($con, $id_sede, $fecha_desde, $fecha_hasta);
        if (count($slicesGen) === 1) {
            $res = emitir_orden_sede($con, $id_sede, $slicesGen[0]['desde'], $slicesGen[0]['hasta'], null);
            echo json_encode($res);
            exit;
        } elseif (count($slicesGen) > 1) {
            $emitidas = [];
            $lastErr = null;
            foreach ($slicesGen as $slG) {
                $rSl = emitir_orden_sede($con, $id_sede, $slG['desde'], $slG['hasta'], null);
                if (($rSl['status'] ?? '') === 'success') {
                    $emitidas[] = $rSl;
                } else {
                    $lastErr = $rSl;
                }
            }
            if (!empty($emitidas)) {
                $first = $emitidas[0];
                $first['ordenes_emitidas'] = $emitidas;
                $first['total_tajadas'] = count($emitidas);
                echo json_encode($first);
                exit;
            }
            echo json_encode($lastErr ?: ['status' => 'error', 'message' => 'No se encontró consumo facturable en las tajadas pendientes.']);
            exit;
        }
    }

    $res = emitir_orden_sede($con, $id_sede, $fecha_desde, $fecha_hasta, $orden_pendiente_id);
    echo json_encode($res);
    exit;
}

if ($action === 'generate_massive_orders') {
    $sedes = is_array($_POST['sedes'] ?? null) ? $_POST['sedes'] : [];
    $fecha_desde = trim((string)($_POST['fecha_desde'] ?? ''));
    $fecha_hasta = trim((string)($_POST['fecha_hasta'] ?? ''));

    if (empty($sedes) || !$fecha_desde || !$fecha_hasta) {
        echo json_encode(['status' => 'error', 'message' => 'Faltan parámetros para la emisión masiva.']);
        exit;
    }

    $exitos = 0;
    $errores = 0;
    $mensajes_error = [];

    foreach ($sedes as $id_sede) {
        $id = intval($id_sede);
        $slicesMass = WabaBillingGuardService::resolveUnbilledSlices($con, $id, $fecha_desde, $fecha_hasta);
        if (empty($slicesMass)) {
            $errores++;
            $mensajes_error[] = "Sede $id: El periodo solicitado ya se encuentra facturado.";
            continue;
        }
        $emitioAlguna = false;
        $ultimoMsjErr = 'Sin consumo facturable.';
        foreach ($slicesMass as $slM) {
            $res = emitir_orden_sede($con, $id, $slM['desde'], $slM['hasta'], null);
            if (($res['status'] ?? '') === 'success') {
                $emitioAlguna = true;
            } else {
                $ultimoMsjErr = (string)($res['message'] ?? 'Error');
            }
        }
        if ($emitioAlguna) {
            $exitos++;
        } else {
            $errores++;
            $mensajes_error[] = "Sede $id: " . $ultimoMsjErr;
        }
    }

    registrar_auditoria(
        'waba_ordenes',
        'EMISION_MASIVA_ORDENES',
        "Emisión masiva ejecutada ($exitos exitosas, $errores fallidas)",
        null,
        ['fecha_desde' => $fecha_desde, 'fecha_hasta' => $fecha_hasta, 'exitos' => $exitos, 'errores' => $errores],
        $con,
        $id_usuario_actual,
        $id_sede_agente > 0 ? $id_sede_agente : null
    );

    if ($exitos > 0 && $errores === 0) {
        echo json_encode(['status' => 'success', 'message' => "Se generaron $exitos órdenes exitosamente.", 'warnings' => []]);
    } elseif ($exitos > 0 && $errores > 0) {
        echo json_encode([
            'status'   => 'success',
            'message'  => "Se generaron $exitos órdenes con $errores observaciones.",
            'warnings' => $mensajes_error,
        ]);
    } else {
        echo json_encode([
            'status'   => 'error',
            'message'  => "No se pudieron generar las órdenes solicitadas.",
            'warnings' => $mensajes_error,
        ]);
    }
    exit;
}

if ($action === 'get_orders') {
    $page   = max(1, intval($_POST['page'] ?? 1));
    $limit  = 10;
    $offset = ($page - 1) * $limit;

    $id_sede = intval($_POST['id_sede'] ?? 0);
    if (!$es_master) {
        if ($id_sede_agente <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'Usuario sin sede asignada']);
            exit;
        }
        $id_sede = $id_sede_agente;
    }

    $estado      = trim((string)($_POST['estado'] ?? ''));
    $fecha_desde = trim((string)($_POST['fecha_desde'] ?? ''));
    $fecha_hasta = trim((string)($_POST['fecha_hasta'] ?? ''));

    $where  = ["1=1"];
    $types  = "";
    $params = [];

    if ($id_sede > 0) {
        $where[]  = "o.id_sede = ?";
        $types   .= "i";
        $params[] = $id_sede;
    }
    if ($estado !== '') {
        $where[]  = "o.estado = ?";
        $types   .= "s";
        $params[] = $estado;
    }
    if ($fecha_desde !== '') {
        $where[]  = "o.fecha_desde >= ?";
        $types   .= "s";
        $params[] = $fecha_desde;
    }
    if ($fecha_hasta !== '') {
        $where[]  = "o.fecha_hasta <= ?";
        $types   .= "s";
        $params[] = $fecha_hasta;
    }

    $whereClause = implode(" AND ", $where);
    $colsOrd = starfi_waba_table_columns($con, 'waba_ordenes_cobro');
    $montoCol  = isset($colsOrd['monto_total']) ? 'o.monto_total' : 'o.monto_total_usd';
    $margenCol = isset($colsOrd['margen_ganancia']) ? 'o.margen_ganancia' : "($montoCol - o.costo_meta_usd)";
    $abonadoExpr = isset($colsOrd['monto_abonado_usd'])
        ? "LEAST($montoCol, GREATEST(0, COALESCE(o.monto_abonado_usd, 0)))"
        : "0";

    $qKpi = "SELECT 
                COALESCE(SUM(CASE WHEN o.estado NOT IN ('FUSIONADO', 'ANULADA') THEN $montoCol ELSE 0 END), 0) AS total_facturado,
                COALESCE(SUM(CASE WHEN o.estado = 'PAGADO' THEN $montoCol WHEN o.estado NOT IN ('FUSIONADO', 'ANULADA') THEN $abonadoExpr ELSE 0 END), 0) AS total_cobrado,
                COALESCE(SUM(CASE WHEN o.estado IN ('PENDIENTE', 'EN_REVISION') THEN GREATEST(0, $montoCol - $abonadoExpr) ELSE 0 END), 0) AS por_cobrar,
                COALESCE(SUM(CASE WHEN o.estado = 'EN_REVISION' THEN GREATEST(0, $montoCol - $abonadoExpr) ELSE 0 END), 0) AS en_revision,
                COALESCE(SUM(CASE WHEN o.estado NOT IN ('FUSIONADO', 'ANULADA') THEN $margenCol ELSE 0 END), 0) AS margen_neto,
                COALESCE(SUM(CASE WHEN o.estado = 'PAGADO' THEN $margenCol WHEN o.estado NOT IN ('FUSIONADO', 'ANULADA') AND $montoCol > 0 THEN ($margenCol * ($abonadoExpr / $montoCol)) ELSE 0 END), 0) AS margen_cobrado
             FROM waba_ordenes_cobro o
             WHERE $whereClause";
    $stmtKpi = $con->prepare($qKpi);
    $kpiRow = [];
    if ($stmtKpi) {
        if (!empty($params)) {
            $stmtKpi->bind_param($types, ...$params);
        }
        $stmtKpi->execute();
        $kpiRow = $stmtKpi->get_result()->fetch_assoc() ?: [];
        $stmtKpi->close();
    }

    $kpis = [
        'total_facturado' => round(floatval($kpiRow['total_facturado'] ?? 0), 2),
        'total_cobrado'   => round(floatval($kpiRow['total_cobrado'] ?? 0), 2),
        'por_cobrar'      => round(floatval($kpiRow['por_cobrar'] ?? 0), 2),
        'en_revision'     => round(floatval($kpiRow['en_revision'] ?? 0), 2),
    ];
    if ($es_master) {
        $kpis['margen_neto']    = round(floatval($kpiRow['margen_neto'] ?? 0), 2);
        $kpis['margen_cobrado'] = round(floatval($kpiRow['margen_cobrado'] ?? 0), 2);
    }

    $stmtTotal = $con->prepare("SELECT COUNT(*) AS total FROM waba_ordenes_cobro o WHERE $whereClause");
    $total_records = 0;
    if ($stmtTotal) {
        if (!empty($params)) {
            $stmtTotal->bind_param($types, ...$params);
        }
        $stmtTotal->execute();
        $total_records = intval($stmtTotal->get_result()->fetch_assoc()['total'] ?? 0);
        $stmtTotal->close();
    }
    $total_pages = (int)ceil($total_records / $limit);

    $qData = "SELECT o.*, s.nombre_sede 
              FROM waba_ordenes_cobro o 
              JOIN sedes s ON o.id_sede = s.id 
              WHERE $whereClause 
              ORDER BY o.id DESC 
              LIMIT ? OFFSET ?";
    $stmtData = $con->prepare($qData);
    $data = [];
    if ($stmtData) {
        $typesData    = $types . "ii";
        $paramsData   = $params;
        $paramsData[] = $limit;
        $paramsData[] = $offset;
        $stmtData->bind_param($typesData, ...$paramsData);
        $stmtData->execute();
        $res = $stmtData->get_result();
        while ($row = $res->fetch_assoc()) {
            $norm = starfi_normalize_waba_order_row($row, $con);
            $oidNorm = intval($norm['id'] ?? 0);
            $norm['pdf_view_url']     = '../../imprimir_orden_waba.php?id=' . $oidNorm;
            $norm['pdf_download_url'] = '../../imprimir_orden_waba.php?id=' . $oidNorm . '&download=1';
            if (!empty($norm['ultimo_pago_id'])) {
                $norm['recibo_verificado_download_url'] = '../../imprimir_orden_waba.php?id_pago=' . intval($norm['ultimo_pago_id']) . '&download=1';
            }
            if (!$es_master) {
                unset($norm['costo_meta'], $norm['costo_meta_usd'], $norm['margen_ganancia']);
            }
            $data[] = $norm;
        }
        $stmtData->close();
    }

    $sedesEnMora = [];
    if ($id_sede > 0) {
        $evalSede = WabaBillingGuardService::evaluateAndSyncSedeMoraStatus($con, $id_sede);
        if (!empty($evalSede['suspendida_por_mora'])) {
            $sedesEnMora[] = [
                'id_sede'           => $id_sede,
                'nombre_sede'       => $evalSede['nombre_sede'] ?? '',
                'deuda_vencida_usd' => $evalSede['deuda_vencida_usd'] ?? 0,
                'motivo'            => $evalSede['motivo'] ?? '',
            ];
        }
    } elseif ($es_master) {
        // Sincronizar previamente todas las sedes activas con órdenes abiertas o estado en mora para mostrar #bannerSedesMoraWaba desde la primera carga
        $stmtSync = $con->prepare(
            "SELECT DISTINCT s.id, s.nombre_sede
             FROM sedes s
             LEFT JOIN waba_ordenes_cobro o ON o.id_sede = s.id AND o.estado IN ('PENDIENTE', 'EN_REVISION')
             WHERE s.estado = 'ACTIVO'
               AND (o.id IS NOT NULL OR s.estado_facturacion_waba = 'SUSPENDIDA_POR_MORA')
             ORDER BY s.id ASC"
        );
        if ($stmtSync) {
            if (@$stmtSync->execute()) {
                $rSm = $stmtSync->get_result();
                $candSedesMora = [];
                while ($rSm && ($rMora = $rSm->fetch_assoc())) {
                    $candSedesMora[] = $rMora;
                }
                $stmtSync->close();
                foreach ($candSedesMora as $rMora) {
                    $sidM = intval($rMora['id']);
                    $evM = WabaBillingGuardService::evaluateAndSyncSedeMoraStatus($con, $sidM);
                    if (!empty($evM['suspendida_por_mora'])) {
                        $sedesEnMora[] = [
                            'id_sede'           => $sidM,
                            'nombre_sede'       => $rMora['nombre_sede'],
                            'deuda_vencida_usd' => $evM['deuda_vencida_usd'] ?? 0,
                            'motivo'            => $evM['motivo'] ?? '',
                        ];
                    }
                }
            } else {
                $stmtSync->close();
            }
        }
    }

    $ordersPayload = starfi_sanitize_waba_payload_for_role([
        'status'        => 'success',
        'is_master'     => $es_master,
        'kpis'          => $kpis,
        'sedes_en_mora' => $sedesEnMora,
        'data'          => $data,
        'total_pages'   => $total_pages,
        'current_page'  => $page,
        'total_records' => $total_records,
    ], $es_master);
    echo json_encode($ordersPayload);
    exit;
}

if ($action === 'get_account_statement') {
    $reqSede = intval($_POST['id_sede'] ?? 0);
    if (!$es_master) {
        if ($id_sede_agente <= 0) {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => 'Usuario sin sede asignada.']);
            exit;
        }
        if ($reqSede > 0 && $reqSede !== $id_sede_agente) {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => 'Acceso denegado: no puede consultar el estado de cuenta de otra sucursal.']);
            exit;
        }
        $targetSede = $id_sede_agente;
    } else {
        $targetSede = $reqSede > 0 ? $reqSede : $id_sede_agente;
    }

    if ($targetSede <= 0) {
        echo json_encode(['status' => 'error', 'message' => 'Seleccione una sede válida para consultar su Estado de Cuenta.']);
        exit;
    }

    $stmtRes = starfi_get_client_account_statement($con, $targetSede, $es_master);
    if (($stmtRes['status'] ?? '') !== 'success' && !empty($stmtRes['http_code'])) {
        http_response_code(intval($stmtRes['http_code']));
        unset($stmtRes['http_code']);
    }
    echo json_encode($stmtRes);
    exit;
}

if ($action === 'get_order_details') {
    $id_orden = intval($_POST['id_orden'] ?? 0);
    $detRes = starfi_build_waba_order_details_payload($con, $id_orden, $es_master, $id_sede_agente);
    if (($detRes['status'] ?? '') !== 'success' && !empty($detRes['http_code'])) {
        http_response_code(intval($detRes['http_code']));
        unset($detRes['http_code']);
    }
    echo json_encode($detRes);
    exit;
}

if (in_array($action, ['report_payment', 'register_payment', 'mark_paid'], true)) {
    $id_orden = intval($_POST['id_orden'] ?? 0);
    $filePayload = isset($_FILES['comprobante']) ? $_FILES['comprobante'] : null;

    $result = starfi_report_waba_payment(
        $con,
        $id_orden,
        $_POST,
        $filePayload,
        $id_usuario_actual,
        $es_master,
        $id_sede_agente
    );
    echo json_encode($result);
    exit;
}

if ($action === 'verify_payment') {
    $id_orden = intval($_POST['id_orden'] ?? 0);
    $decision = trim((string)($_POST['decision'] ?? 'APROBAR'));
    $notas_verificacion = trim((string)($_POST['notas_verificacion'] ?? ''));

    $result = starfi_verify_waba_payment(
        $con,
        $id_orden,
        $decision,
        $notas_verificacion,
        $id_usuario_actual
    );
    echo json_encode($result);
    exit;
}

if ($action === 'resend_notification') {
    $id_orden = intval($_POST['id_orden'] ?? 0);
    if ($id_orden <= 0) {
        echo json_encode(['status' => 'error', 'message' => 'ID de orden inválido']);
        exit;
    }

    $stmtO = $con->prepare("SELECT * FROM waba_ordenes_cobro WHERE id = ? LIMIT 1");
    $oRaw = null;
    if ($stmtO) {
        $stmtO->bind_param("i", $id_orden);
        $stmtO->execute();
        $oRaw = $stmtO->get_result()->fetch_assoc();
        $stmtO->close();
    }

    if (!$oRaw) {
        echo json_encode(['status' => 'error', 'message' => 'Orden no encontrada']);
        exit;
    }

    $o = starfi_normalize_waba_order_row($oRaw, $con);
    $id_sede     = intval($o['id_sede']);
    $fecha_desde = (string)$o['fecha_desde'];
    $fecha_hasta = (string)$o['fecha_hasta'];
    $costo_final = floatval($o['monto_total'] ?? 0);
    $prevNotif   = intval($o['notificacion_enviada'] ?? 0);

    $notificado = starfi_notify_waba_order($con, $id_orden, $id_sede, $fecha_desde, $fecha_hasta, $costo_final, '', true);

    if ($notificado === 1) {
        if (starfi_waba_has_column($con, 'waba_ordenes_cobro', 'notificacion_enviada')) {
            $stmtUpN = $con->prepare("UPDATE waba_ordenes_cobro SET notificacion_enviada = COALESCE(notificacion_enviada, 0) + 1 WHERE id = ?");
            if ($stmtUpN) {
                $stmtUpN->bind_param("i", $id_orden);
                $stmtUpN->execute();
                $stmtUpN->close();
            }
        }
        registrar_auditoria(
            'waba_ordenes',
            'REENVIAR_NOTIFICACION_ORDEN',
            "Notificación de cobro reenviada para orden #$id_orden",
            ['id_orden' => $id_orden, 'notificacion_enviada' => $prevNotif],
            ['id_orden' => $id_orden, 'notificacion_enviada' => $prevNotif + 1],
            $con,
            $id_usuario_actual,
            $id_sede
        );
        echo json_encode(['status' => 'success', 'message' => 'Notificación reenviada exitosamente.']);
    } else {
        echo json_encode(['status' => 'error', 'message' => 'No se pudo enviar la notificación. Revise si la sede tiene teléfono o correo válido configurado.']);
    }
    exit;
}

if ($action === 'delete_order') {
    $id_orden = intval($_POST['id_orden'] ?? 0);
    $resDel = starfi_delete_waba_order_tx($con, $id_orden, $id_usuario_actual, $id_sede_agente);
    if (($resDel['status'] ?? '') !== 'success' && !empty($resDel['http_code'])) {
        http_response_code(intval($resDel['http_code']));
    }
    echo json_encode($resDel);
    exit;
}

if ($action === 'get_bcv_rate') {
    $bcv = starfi_get_waba_bcv_rate($con);
    echo json_encode([
        'status'      => 'success',
        'tasa_bcv'    => $bcv['tasa_bcv'],
        'tasa_eur'    => $bcv['tasa_eur'],
        'fecha_valor' => $bcv['fecha_valor'],
        'fuente'      => $bcv['fuente'],
    ]);
    exit;
}

if ($action === 'save_bcv_rate') {
    $rawUsd = $_POST['tasa_bcv'] ?? ($_POST['tasa_usd_ves'] ?? '');
    if (!is_numeric($rawUsd) || floatval($rawUsd) <= 0) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'La tasa oficial BCV (Bs/USD) debe ser un valor numérico mayor a cero.']);
        exit;
    }
    $tasaUsd = round(floatval($rawUsd), 4);
    $rawEur  = $_POST['tasa_eur'] ?? '';
    $tasaEur = (is_numeric($rawEur) && floatval($rawEur) > 0) ? round(floatval($rawEur), 4) : null;
    $hoy     = date('Y-m-d');

    $prevRate = starfi_get_waba_bcv_rate($con);
    $stUpRate = $con->prepare(
        "INSERT INTO waba_tasas_bcv (fecha_valor, tasa_usd_ves, tasa_eur_ves, fuente, es_manual, registrado_por)
         VALUES (?, ?, ?, 'BCV_MANUAL_MASTER', 1, ?)
         ON DUPLICATE KEY UPDATE tasa_usd_ves = VALUES(tasa_usd_ves), tasa_eur_ves = VALUES(tasa_eur_ves), fuente = 'BCV_MANUAL_MASTER', es_manual = 1, registrado_por = VALUES(registrado_por)"
    );
    if (!$stUpRate) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'No se pudo guardar la tasa BCV local.']);
        exit;
    }
    $uidRate = $id_usuario_actual > 0 ? $id_usuario_actual : null;
    $stUpRate->bind_param("sddi", $hoy, $tasaUsd, $tasaEur, $uidRate);
    $stUpRate->execute();
    $stUpRate->close();

    registrar_auditoria(
        'waba_ordenes',
        'ACTUALIZAR_TASA_BCV_WABA',
        "Tasa oficial referencial BCV actualizada en módulo WABA a Bs. $tasaUsd / USD",
        $prevRate,
        ['fecha_valor' => $hoy, 'tasa_bcv' => $tasaUsd, 'tasa_eur' => $tasaEur, 'fuente' => 'BCV_MANUAL_MASTER'],
        $con,
        $uidRate,
        null
    );

    echo json_encode([
        'status'      => 'success',
        'message'     => 'Tasa referencial BCV actualizada correctamente a Bs. ' . number_format($tasaUsd, 4, ',', '.') . ' / USD.',
        'tasa_bcv'    => $tasaUsd,
        'tasa_eur'    => $tasaEur,
        'fecha_valor' => $hoy,
        'fuente'      => 'BCV_MANUAL_MASTER',
    ]);
    exit;
}

if ($action === 'get_pending_orders_sede') {
    $id_sede = intval($_POST['id_sede'] ?? 0);
    if (!$es_master) {
        $id_sede = $id_sede_agente;
    }
    if ($id_sede <= 0) {
        echo json_encode(['status' => 'error', 'message' => 'Seleccione una sucursal válida para consultar facturas pendientes.']);
        exit;
    }

    $bcv = starfi_get_waba_bcv_rate($con);
    $tasaBcv = floatval($bcv['tasa_bcv']);

    $stPend = $con->prepare(
        "SELECT o.*, s.nombre_sede
         FROM waba_ordenes_cobro o
         INNER JOIN sedes s ON s.id = o.id_sede
         WHERE o.id_sede = ? AND o.estado = 'PENDIENTE'
         ORDER BY COALESCE(o.fecha_vencimiento, o.fecha_hasta) ASC, o.id ASC"
    );
    $ordenesPend = [];
    if ($stPend) {
        $stPend->bind_param("i", $id_sede);
        $stPend->execute();
        $rP = $stPend->get_result();
        while ($rP && ($rp = $rP->fetch_assoc())) {
            $norm = starfi_normalize_waba_order_row($rp, $con);
            if (!$es_master) {
                unset($norm['costo_meta'], $norm['costo_meta_usd'], $norm['margen_ganancia']);
            }
            $saldoUsd = floatval($norm['saldo_pendiente_usd']);
            $norm['saldo_pendiente_ves'] = round($saldoUsd * $tasaBcv, 2);
            $norm['codigo_visible'] = !empty($norm['codigo_orden'])
                ? (string)$norm['codigo_orden']
                : ('NC-' . date('Y', strtotime((string)$norm['fecha_emision'])) . '-' . str_pad((string)$norm['id'], 4, '0', STR_PAD_LEFT));
            $norm['pdf_view_url']     = '../../imprimir_orden_waba.php?id=' . intval($norm['id']);
            $norm['pdf_download_url'] = '../../imprimir_orden_waba.php?id=' . intval($norm['id']) . '&download=1';
            $ordenesPend[] = $norm;
        }
        $stPend->close();
    }

    echo json_encode(starfi_sanitize_waba_payload_for_role([
        'status' => 'success',
        'bcv'    => $bcv,
        'data'   => $ordenesPend,
    ], $es_master));
    exit;
}

if (in_array($action, ['register_consolidated_payment', 'subsanar_payment'], true)) {
    $specs = [];
    if (!empty($_POST['ordenes_json'])) {
        $decodedSpecs = json_decode((string)$_POST['ordenes_json'], true);
        if (is_array($decodedSpecs)) {
            $specs = $decodedSpecs;
        }
    } elseif (!empty($_POST['id_ordenes']) && is_array($_POST['id_ordenes'])) {
        foreach ($_POST['id_ordenes'] as $oidPost) {
            $specs[] = ['id_orden' => intval($oidPost), 'monto_aplicado_usd' => null];
        }
    } elseif (!empty($_POST['id_orden'])) {
        $abono = (isset($_POST['monto_abono_usd']) && $_POST['monto_abono_usd'] !== '') ? floatval($_POST['monto_abono_usd']) : null;
        $specs[] = ['id_orden' => intval($_POST['id_orden']), 'monto_aplicado_usd' => $abono];
    }

    $filePayload = isset($_FILES['comprobante']) ? $_FILES['comprobante'] : null;
    $resTx = starfi_register_waba_payment_tx(
        $con,
        $specs,
        $_POST,
        $filePayload,
        $id_usuario_actual,
        $es_master,
        $id_sede_agente
    );
    if (($resTx['status'] ?? '') !== 'success' && !empty($resTx['duplicate'])) {
        http_response_code(409);
    }
    echo json_encode($resTx);
    exit;
}

if ($action === 'get_payments') {
    $page   = max(1, intval($_POST['page'] ?? 1));
    $limit  = 10;
    $offset = ($page - 1) * $limit;

    $id_sede = intval($_POST['id_sede'] ?? 0);
    if (!$es_master) {
        if ($id_sede_agente <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'Usuario sin sede asignada.']);
            exit;
        }
        $id_sede = $id_sede_agente;
    }

    $metodo      = trim((string)($_POST['metodo_pago'] ?? ''));
    $estado      = strtoupper(trim((string)($_POST['estado'] ?? '')));
    $fecha_desde = trim((string)($_POST['fecha_desde'] ?? ''));
    $fecha_hasta = trim((string)($_POST['fecha_hasta'] ?? ''));
    $busqueda    = trim((string)($_POST['q'] ?? ''));

    $where  = ["1=1"];
    $types  = "";
    $params = [];

    if ($id_sede > 0) {
        $where[]  = "p.id_sede = ?";
        $types   .= "i";
        $params[] = $id_sede;
    }
    if ($metodo !== '') {
        $where[]  = "UPPER(TRIM(p.metodo_pago)) = UPPER(TRIM(?))";
        $types   .= "s";
        $params[] = $metodo;
    }
    if ($estado !== '' && in_array($estado, ['REPORTADO', 'EN_REVISION', 'VERIFICADO', 'OBSERVADO_RECHAZADO'], true)) {
        $where[]  = "p.estado = ?";
        $types   .= "s";
        $params[] = $estado;
    }
    if ($fecha_desde !== '') {
        $where[]  = "DATE(p.fecha_pago) >= ?";
        $types   .= "s";
        $params[] = $fecha_desde;
    }
    if ($fecha_hasta !== '') {
        $where[]  = "DATE(p.fecha_pago) <= ?";
        $types   .= "s";
        $params[] = $fecha_hasta;
    }
    if ($busqueda !== '') {
        $likeQ    = '%' . $busqueda . '%';
        $where[]  = "(p.codigo_pago LIKE ? OR p.referencia_pago LIKE ?)";
        $types   .= "ss";
        $params[] = $likeQ;
        $params[] = $likeQ;
    }

    $whereClause = implode(" AND ", $where);

    $qSummary = "SELECT
                    COUNT(*) AS total_pagos,
                    COALESCE(SUM(CASE WHEN p.estado IN ('REPORTADO', 'EN_REVISION') THEN 1 ELSE 0 END), 0) AS pendientes_revision,
                    COALESCE(SUM(CASE WHEN p.estado = 'OBSERVADO_RECHAZADO' AND p.subsanado_por_pago_id IS NULL THEN 1 ELSE 0 END), 0) AS observados_sin_subsanar,
                    COALESCE(SUM(CASE WHEN p.estado = 'VERIFICADO' THEN p.monto_total_usd ELSE 0 END), 0) AS verificado_usd,
                    COALESCE(SUM(CASE WHEN p.estado = 'VERIFICADO' THEN p.monto_equivalente_ves ELSE 0 END), 0) AS verificado_ves
                 FROM waba_ordenes_pagos p
                 WHERE $whereClause";
    $summaryPagos = [
        'total_pagos'             => 0,
        'pendientes_revision'     => 0,
        'observados_sin_subsanar' => 0,
        'verificado_usd'          => 0.0,
        'verificado_ves'          => 0.0,
    ];
    $stSum = $con->prepare($qSummary);
    if ($stSum) {
        if ($types !== '') {
            $stSum->bind_param($types, ...$params);
        }
        $stSum->execute();
        $rS = $stSum->get_result();
        if ($rS && ($rowS = $rS->fetch_assoc())) {
            $summaryPagos = [
                'total_pagos'             => intval($rowS['total_pagos']),
                'pendientes_revision'     => intval($rowS['pendientes_revision']),
                'observados_sin_subsanar' => intval($rowS['observados_sin_subsanar']),
                'verificado_usd'          => round(floatval($rowS['verificado_usd']), 2),
                'verificado_ves'          => round(floatval($rowS['verificado_ves']), 2),
            ];
        }
        $stSum->close();
    }

    $total_records = intval($summaryPagos['total_pagos']);
    $total_pages   = max(1, (int)ceil($total_records / $limit));

    $qList = "SELECT p.*, s.nombre_sede
              FROM waba_ordenes_pagos p
              LEFT JOIN sedes s ON s.id = p.id_sede
              WHERE $whereClause
              ORDER BY p.id DESC
              LIMIT ? OFFSET ?";
    $stList = $con->prepare($qList);
    $rowsPagos = [];
    $pagoIdsPage = [];
    if ($stList) {
        $typesList    = $types . "ii";
        $paramsList   = $params;
        $paramsList[] = $limit;
        $paramsList[] = $offset;
        $stList->bind_param($typesList, ...$paramsList);
        $stList->execute();
        $rL = $stList->get_result();
        while ($rL && ($rp = $rL->fetch_assoc())) {
            $pid = intval($rp['id']);
            $pagoIdsPage[] = $pid;
            $rp['comprobante_url']         = starfi_waba_receipt_secure_url($rp['comprobante_ruta'] ?? null);
            $rp['recibo_pdf_url']          = '../../imprimir_orden_waba.php?id_pago=' . $pid;
            $rp['recibo_pdf_download_url'] = '../../imprimir_orden_waba.php?id_pago=' . $pid . '&download=1';
            $rp['ordenes_items']           = [];
            $rowsPagos[$pid]               = $rp;
        }
        $stList->close();
    }

    if (!empty($pagoIdsPage)) {
        $stItms = $con->prepare(
            "SELECT pi.*, o.fecha_desde, o.fecha_hasta, o.estado AS estado_orden
             FROM waba_ordenes_pagos_items pi
             LEFT JOIN waba_ordenes_cobro o ON o.id = pi.id_orden
             WHERE pi.id_pago = ?
             ORDER BY pi.id_orden ASC"
        );
        if ($stItms) {
            foreach ($pagoIdsPage as $pidFetch) {
                $stItms->bind_param("i", $pidFetch);
                $stItms->execute();
                $rIt = $stItms->get_result();
                while ($rIt && ($itRow = $rIt->fetch_assoc())) {
                    $rowsPagos[$pidFetch]['ordenes_items'][] = $itRow;
                }
            }
            $stItms->close();
        }
    }

    $bcv = starfi_get_waba_bcv_rate($con);
    echo json_encode(starfi_sanitize_waba_payload_for_role([
        'status'        => 'success',
        'is_master'     => $es_master,
        'bcv'           => $bcv,
        'summary'       => $summaryPagos,
        'data'          => array_values($rowsPagos),
        'total_pages'   => $total_pages,
        'current_page'  => $page,
        'total_records' => $total_records,
    ], $es_master));
    exit;
}

if ($action === 'get_payment_detail') {
    $id_pago = intval($_POST['id_pago'] ?? 0);
    $id_orden_lookup = intval($_POST['id_orden'] ?? 0);

    if ($id_pago <= 0 && $id_orden_lookup > 0) {
        $stLk = $con->prepare(
            "SELECT p.id
             FROM waba_ordenes_pagos p
             INNER JOIN waba_ordenes_pagos_items pi ON pi.id_pago = p.id
             WHERE pi.id_orden = ?
             ORDER BY p.id DESC
             LIMIT 1"
        );
        if ($stLk) {
            $stLk->bind_param("i", $id_orden_lookup);
            $stLk->execute();
            $rLk = $stLk->get_result();
            if ($rLk && ($rowLk = $rLk->fetch_assoc())) {
                $id_pago = intval($rowLk['id']);
            }
            $stLk->close();
        }
    }

    if ($id_pago <= 0) {
        echo json_encode(['status' => 'error', 'message' => 'Pago no encontrado.']);
        exit;
    }

    $stP = $con->prepare(
        "SELECT p.*, s.nombre_sede
         FROM waba_ordenes_pagos p
         LEFT JOIN sedes s ON s.id = p.id_sede
         WHERE p.id = ?
         LIMIT 1"
    );
    $pagoRow = null;
    if ($stP) {
        $stP->bind_param("i", $id_pago);
        $stP->execute();
        $rP = $stP->get_result();
        $pagoRow = ($rP && $rP->num_rows > 0) ? $rP->fetch_assoc() : null;
        $stP->close();
    }
    if (!$pagoRow) {
        echo json_encode(['status' => 'error', 'message' => 'Registro de pago no encontrado.']);
        exit;
    }

    if (!$es_master && intval($pagoRow['id_sede'] ?? 0) !== $id_sede_agente) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Acceso denegado a pagos de otra sede.']);
        exit;
    }

    $pagoRow['comprobante_url']         = starfi_waba_receipt_secure_url($pagoRow['comprobante_ruta'] ?? null);
    $pagoRow['recibo_pdf_url']          = '../../imprimir_orden_waba.php?id_pago=' . intval($pagoRow['id']);
    $pagoRow['recibo_pdf_download_url'] = '../../imprimir_orden_waba.php?id_pago=' . intval($pagoRow['id']) . '&download=1';

    $items = [];
    $stIt = $con->prepare(
        "SELECT pi.*, o.fecha_desde, o.fecha_hasta, o.estado AS estado_orden, o.monto_abonado_usd
         FROM waba_ordenes_pagos_items pi
         LEFT JOIN waba_ordenes_cobro o ON o.id = pi.id_orden
         WHERE pi.id_pago = ?
         ORDER BY pi.id_orden ASC"
    );
    if ($stIt) {
        $stIt->bind_param("i", $id_pago);
        $stIt->execute();
        $rIt = $stIt->get_result();
        while ($rIt && ($ri = $rIt->fetch_assoc())) {
            $items[] = $ri;
        }
        $stIt->close();
    }

    // Reconstruir línea de tiempo completa de intentos (hacia atrás por id_pago_origen y hacia adelante por subsanado_por_pago_id)
    $rootId = intval($pagoRow['id']);
    $guardHops = 0;
    $curOrigin = !empty($pagoRow['id_pago_origen']) ? intval($pagoRow['id_pago_origen']) : 0;
    $stHopBack = $con->prepare("SELECT id, id_pago_origen FROM waba_ordenes_pagos WHERE id = ? LIMIT 1");
    while ($curOrigin > 0 && $stHopBack && $guardHops < 25) {
        $guardHops++;
        $stHopBack->bind_param("i", $curOrigin);
        $stHopBack->execute();
        $rHb = $stHopBack->get_result();
        if ($rHb && ($hb = $rHb->fetch_assoc())) {
            $rootId = intval($hb['id']);
            $curOrigin = !empty($hb['id_pago_origen']) ? intval($hb['id_pago_origen']) : 0;
        } else {
            break;
        }
    }
    if ($stHopBack) $stHopBack->close();

    $historialIntentos = [];
    $walkId = $rootId;
    $guardFwd = 0;
    $stWalk = $con->prepare(
        "SELECT id, codigo_pago, intento_nro, metodo_pago, referencia_pago, fecha_pago,
                monto_total_usd, tasa_bcv, monto_equivalente_ves, estado, motivo_observacion,
                notas_verificacion, comprobante_ruta, subsanado_por_pago_id, created_at, fecha_verificacion
         FROM waba_ordenes_pagos
         WHERE id = ?
         LIMIT 1"
    );
    while ($walkId > 0 && $stWalk && $guardFwd < 25) {
        $guardFwd++;
        $stWalk->bind_param("i", $walkId);
        $stWalk->execute();
        $rW = $stWalk->get_result();
        if ($rW && ($wRow = $rW->fetch_assoc())) {
            $wRow['comprobante_url']         = starfi_waba_receipt_secure_url($wRow['comprobante_ruta'] ?? null);
            $wRow['recibo_pdf_url']          = '../../imprimir_orden_waba.php?id_pago=' . intval($wRow['id']);
            $wRow['recibo_pdf_download_url'] = '../../imprimir_orden_waba.php?id_pago=' . intval($wRow['id']) . '&download=1';
            $historialIntentos[] = $wRow;
            $walkId = !empty($wRow['subsanado_por_pago_id']) ? intval($wRow['subsanado_por_pago_id']) : 0;
        } else {
            break;
        }
    }
    if ($stWalk) $stWalk->close();

    echo json_encode(starfi_sanitize_waba_payload_for_role([
        'status'             => 'success',
        'is_master'          => $es_master,
        'pago'               => $pagoRow,
        'items'              => $items,
        'historial_intentos' => $historialIntentos,
    ], $es_master));
    exit;
}

if ($action === 'verify_payment_tx') {
    $id_pago  = intval($_POST['id_pago'] ?? 0);
    $decision = trim((string)($_POST['decision'] ?? 'VERIFICADO'));
    $motivo   = trim((string)($_POST['motivo_observacion'] ?? ($_POST['notas_verificacion'] ?? '')));

    $resVer = starfi_verify_waba_payment_tx($con, $id_pago, $decision, $motivo, $id_usuario_actual);
    if (($resVer['status'] ?? '') !== 'success') {
        if (($resVer['code'] ?? '') === 'MOTIVO_OBLIGATORIO') {
            http_response_code(400);
        } elseif (in_array(($resVer['code'] ?? ''), ['PAGO_YA_SUBSANADO', 'SOBREPAGO_BLOQUEADO'], true) || !empty($resVer['duplicate'])) {
            http_response_code(409);
        }
    }
    echo json_encode($resVer);
    exit;
}

echo json_encode(['status' => 'error', 'message' => 'Acción no reconocida.']);
exit;
