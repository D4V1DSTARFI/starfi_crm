<?php
/**
 * core/services/WabaBillingGuardService.php
 * Motor Centralizado de Ciclo Dual de Facturación WABA, Escudo ante Fallo de Pago Meta (Error 131042)
 * y Control Preventivo de Mora por Sede (`SUSPENDIDA_POR_MORA`) — STARFI CRM (OT Desglosada 1/5).
 *
 * Cumplimiento estricto QA-STD-GLOBAL-2.1:
 * - 100% mysqli_prepare() + bind_param(), 0 interpolaciones de variables en SQL.
 * - Candados pesimistas SELECT ... FOR UPDATE compatibles con transacciones anidadas (SAVEPOINT estático).
 * - Cero DDL durante transacciones activas (starfi_tx_is_active()).
 * - Trazabilidad completa vía registrar_auditoria().
 */

require_once __DIR__ . '/../crm_sprint2_helper.php';
require_once __DIR__ . '/../audit.php';
require_once __DIR__ . '/MailerService.php';
require_once __DIR__ . '/CommercialAgendaService.php';

class WabaBillingGuardService {

    /**
     * Garantiza las columnas de facturación periódica, vencimientos, alertas y mora
     * en `waba_tarifas_sede`, `waba_ordenes_cobro` y `sedes` (MySQL 8.0 / MariaDB safe).
     */
    public static function ensureSchema(mysqli $con): void {
        if (function_exists('starfi_tx_is_active') && starfi_tx_is_active($con)) {
            return;
        }
        $dbHash = function_exists('starfi_db_schema_hash') ? starfi_db_schema_hash($con) : 'default';
        $safeHash = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$dbHash) ?: 'default';
        $flag = rtrim(sys_get_temp_dir(), '/\\') . '/starfi_waba_billing_guard_v2_' . $safeHash . '.flag';
        if (@file_exists($flag) && (time() - @filemtime($flag)) < 86400) {
            $colsTChk = self::getTableColumns($con, 'SHOW COLUMNS FROM `waba_tarifas_sede`');
            $colsOChk = self::getTableColumns($con, 'SHOW COLUMNS FROM `waba_ordenes_cobro`');
            $colsSChk = self::getTableColumns($con, 'SHOW COLUMNS FROM `sedes`');
            if (
                isset($colsTChk['ciclo_corte'], $colsTChk['modo_facturacion'], $colsTChk['dias_gracia'], $colsTChk['bloqueo_mora_activo']) &&
                isset($colsOChk['fecha_vencimiento'], $colsOChk['aviso_por_vencer_enviado']) &&
                isset($colsSChk['estado_facturacion_waba'])
            ) {
                return;
            }
        }

        // 1. Tabla waba_tarifas_sede
        @$con->query("CREATE TABLE IF NOT EXISTS `waba_tarifas_sede` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `id_sede` INT NOT NULL,
            `tipo_tarifa` VARCHAR(30) DEFAULT 'PORCENTAJE',
            `valor` DECIMAL(10,4) DEFAULT 10.0000,
            `limite_facturacion` DECIMAL(10,2) DEFAULT 0.00,
            `modo_facturacion` VARCHAR(30) NOT NULL DEFAULT 'MENSUAL_Y_UMBRAL',
            `ciclo_corte` VARCHAR(20) NOT NULL DEFAULT 'MENSUAL',
            `dia_corte` INT NOT NULL DEFAULT 1,
            `dias_gracia` INT NOT NULL DEFAULT 5,
            `dias_aviso_previo` INT NOT NULL DEFAULT 2,
            `bloqueo_mora_activo` TINYINT(1) NOT NULL DEFAULT 1,
            `notas_negociacion` TEXT DEFAULT NULL,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY `idx_waba_tarifa_sede` (`id_sede`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $colsTarifa = self::getTableColumns($con, 'SHOW COLUMNS FROM `waba_tarifas_sede`');
        if (!empty($colsTarifa)) {
            if (!isset($colsTarifa['modo_facturacion'])) {
                @$con->query("ALTER TABLE `waba_tarifas_sede` ADD COLUMN `modo_facturacion` VARCHAR(30) NOT NULL DEFAULT 'MENSUAL_Y_UMBRAL'");
            }
            if (!isset($colsTarifa['ciclo_corte'])) {
                @$con->query("ALTER TABLE `waba_tarifas_sede` ADD COLUMN `ciclo_corte` VARCHAR(20) NOT NULL DEFAULT 'MENSUAL'");
            }
            if (!isset($colsTarifa['dia_corte'])) {
                @$con->query("ALTER TABLE `waba_tarifas_sede` ADD COLUMN `dia_corte` INT NOT NULL DEFAULT 1");
            }
            if (!isset($colsTarifa['dias_gracia'])) {
                @$con->query("ALTER TABLE `waba_tarifas_sede` ADD COLUMN `dias_gracia` INT NOT NULL DEFAULT 5");
            }
            if (!isset($colsTarifa['dias_aviso_previo'])) {
                @$con->query("ALTER TABLE `waba_tarifas_sede` ADD COLUMN `dias_aviso_previo` INT NOT NULL DEFAULT 2");
            }
            if (!isset($colsTarifa['bloqueo_mora_activo'])) {
                @$con->query("ALTER TABLE `waba_tarifas_sede` ADD COLUMN `bloqueo_mora_activo` TINYINT(1) NOT NULL DEFAULT 1");
            }
        }

        // 2. Tabla waba_ordenes_cobro
        $colsOrd = self::getTableColumns($con, 'SHOW COLUMNS FROM `waba_ordenes_cobro`');
        if (!empty($colsOrd)) {
            if (!isset($colsOrd['fecha_emision'])) {
                @$con->query("ALTER TABLE `waba_ordenes_cobro` ADD COLUMN `fecha_emision` DATE DEFAULT NULL");
            }
            if (!isset($colsOrd['fecha_vencimiento'])) {
                @$con->query("ALTER TABLE `waba_ordenes_cobro` ADD COLUMN `fecha_vencimiento` DATE DEFAULT NULL");
            }
            if (!isset($colsOrd['tipo_corte'])) {
                @$con->query("ALTER TABLE `waba_ordenes_cobro` ADD COLUMN `tipo_corte` VARCHAR(30) DEFAULT 'MANUAL'");
            }
            if (!isset($colsOrd['aviso_por_vencer_enviado'])) {
                @$con->query("ALTER TABLE `waba_ordenes_cobro` ADD COLUMN `aviso_por_vencer_enviado` TINYINT(1) NOT NULL DEFAULT 0");
            }
            if (!isset($colsOrd['fecha_aviso_por_vencer'])) {
                @$con->query("ALTER TABLE `waba_ordenes_cobro` ADD COLUMN `fecha_aviso_por_vencer` DATETIME DEFAULT NULL");
            }
            $rIdx = @$con->query("SHOW INDEX FROM `waba_ordenes_cobro` WHERE Key_name = 'idx_waba_ord_mora'");
            if ($rIdx && $rIdx->num_rows === 0) {
                @$con->query("ALTER TABLE `waba_ordenes_cobro` ADD INDEX `idx_waba_ord_mora` (`id_sede`, `estado`, `fecha_vencimiento`)");
            }
        }

        // 3. Tabla sedes
        $colsSedes = self::getTableColumns($con, 'SHOW COLUMNS FROM `sedes`');
        if (!empty($colsSedes)) {
            if (!isset($colsSedes['estado_facturacion_waba'])) {
                @$con->query("ALTER TABLE `sedes` ADD COLUMN `estado_facturacion_waba` VARCHAR(30) NOT NULL DEFAULT 'AL_DIA'");
            }
            if (!isset($colsSedes['motivo_suspension_waba'])) {
                @$con->query("ALTER TABLE `sedes` ADD COLUMN `motivo_suspension_waba` VARCHAR(255) DEFAULT NULL");
            }
            if (!isset($colsSedes['fecha_suspension_waba'])) {
                @$con->query("ALTER TABLE `sedes` ADD COLUMN `fecha_suspension_waba` DATETIME DEFAULT NULL");
            }
            if (!isset($colsSedes['ultima_alerta_pago_meta'])) {
                @$con->query("ALTER TABLE `sedes` ADD COLUMN `ultima_alerta_pago_meta` DATETIME DEFAULT NULL");
            }
        }

        // Asegurar esquema de Agenda Comercial fuera de transacción para alertas críticas en topbar
        CommercialAgendaService::ensureSchema($con);

        @file_put_contents($flag, (string)time());
    }

    private static function getTableColumns(mysqli $con, string $staticShowSql): array {
        $cols = [];
        $stmt = @$con->prepare($staticShowSql);
        if ($stmt && @$stmt->execute()) {
            $res = $stmt->get_result();
            while ($res && ($r = $res->fetch_assoc())) {
                if (!empty($r['Field'])) {
                    $cols[$r['Field']] = true;
                }
            }
            $stmt->close();
        } elseif ($stmt) {
            $stmt->close();
        }
        return $cols;
    }

    /**
     * Obtiene la configuración normalizada de facturación y mora para una sede.
     */
    public static function getSedeBillingConfig(mysqli $con, int $idSede): array {
        self::ensureSchema($con);
        $defaults = [
            'id_sede'             => $idSede,
            'tipo_tarifa'         => 'PORCENTAJE',
            'valor'               => 10.00,
            'limite_facturacion'  => 0.00,
            'ciclo_corte'         => 'MENSUAL',
            'dia_corte'           => 1,
            'dias_gracia'         => 5,
            'dias_aviso_previo'   => 2,
            'bloqueo_mora_activo' => 1,
            'notas_negociacion'   => '',
        ];
        if ($idSede <= 0) {
            return $defaults;
        }

        $stmt = $con->prepare('SELECT * FROM waba_tarifas_sede WHERE id_sede = ? LIMIT 1');
        if (!$stmt) {
            return $defaults;
        }
        $stmt->bind_param('i', $idSede);
        $row = null;
        if (@$stmt->execute()) {
            $res = $stmt->get_result();
            $row = ($res && $res->num_rows > 0) ? $res->fetch_assoc() : null;
        }
        $stmt->close();

        if (!$row) {
            return $defaults;
        }

        $ciclo = strtoupper(trim((string)($row['ciclo_corte'] ?? 'MENSUAL')));
        if (!in_array($ciclo, ['MENSUAL', 'QUINCENAL', 'SOLO_UMBRAL'], true)) {
            $ciclo = 'MENSUAL';
        }
        $diaCorte = max(1, min(28, intval($row['dia_corte'] ?? 1)));
        $diasGracia = max(0, min(90, intval($row['dias_gracia'] ?? 5)));
        $diasAviso = max(1, min(30, intval($row['dias_aviso_previo'] ?? 2)));
        $bloqMora = isset($row['bloqueo_mora_activo']) ? (intval($row['bloqueo_mora_activo']) === 1 ? 1 : 0) : 1;

        $tipoNorm = strtoupper(trim((string)($row['tipo_tarifa'] ?? 'PORCENTAJE')));
        if (!in_array($tipoNorm, ['PORCENTAJE', 'FIJA', 'PORCENTAJE_VOLUMEN'], true)) {
            $tipoNorm = 'PORCENTAJE';
        }

        return [
            'id_sede'             => $idSede,
            'tipo_tarifa'         => $tipoNorm,
            'valor'               => max(0.0, floatval($row['valor'] ?? 10.00)),
            'limite_facturacion'  => max(0.0, floatval($row['limite_facturacion'] ?? 0.00)),
            'ciclo_corte'         => $ciclo,
            'dia_corte'           => $diaCorte,
            'dias_gracia'         => $diasGracia,
            'dias_aviso_previo'   => $diasAviso,
            'bloqueo_mora_activo' => $bloqMora,
            'notas_negociacion'   => (string)($row['notas_negociacion'] ?? ''),
        ];
    }

    /**
     * Calcula los periodos cerrados pendientes de evaluar según el ciclo programado (`MENSUAL` o `QUINCENAL`)
     * para una fecha dada `$todayYmd` (YYYY-MM-DD).
     */
    public static function computeClosedPeriodicWindows(array $config, string $todayYmd = ''): array {
        $todayTs = ($todayYmd !== '' && strtotime($todayYmd)) ? strtotime($todayYmd) : time();
        $year  = intval(date('Y', $todayTs));
        $month = intval(date('n', $todayTs));
        $day   = intval(date('j', $todayTs));
        $ciclo = strtoupper(trim((string)($config['ciclo_corte'] ?? 'MENSUAL')));
        $diaCorte = max(1, min(28, intval($config['dia_corte'] ?? 1)));

        $windows = [];

        if ($ciclo === 'MENSUAL') {
            if ($diaCorte === 1) {
                // Cierre del mes calendario inmediatamente anterior: [YYYY-MM-01 .. YYYY-MM-t]
                $prevTs = mktime(0, 0, 0, $month - 1, 1, $year);
                $windows[] = [
                    'desde'      => date('Y-m-01', $prevTs),
                    'hasta'      => date('Y-m-t', $prevTs),
                    'tipo_corte' => 'MENSUAL',
                ];
            } else {
                // Día de corte personalizado D (2..28):
                // Si hoy >= D, el ciclo cerrado más reciente es [mes_anterior-D .. mes_actual-(D-1)].
                // Si hoy < D, el ciclo cerrado más reciente es [hace_2_meses-D .. mes_anterior-(D-1)].
                if ($day >= $diaCorte) {
                    $startTs = mktime(0, 0, 0, $month - 1, $diaCorte, $year);
                    $endTs   = mktime(0, 0, 0, $month, $diaCorte - 1, $year);
                } else {
                    $startTs = mktime(0, 0, 0, $month - 2, $diaCorte, $year);
                    $endTs   = mktime(0, 0, 0, $month - 1, $diaCorte - 1, $year);
                }
                $windows[] = [
                    'desde'      => date('Y-m-d', $startTs),
                    'hasta'      => date('Y-m-d', $endTs),
                    'tipo_corte' => 'MENSUAL',
                ];
            }
        } elseif ($ciclo === 'QUINCENAL') {
            // Siempre verificar segunda quincena del mes anterior: [prev_month-16 .. prev_month-fin]
            $prevStartTs = mktime(0, 0, 0, $month - 1, 16, $year);
            $prevEndTs   = mktime(0, 0, 0, $month, 0, $year);
            $windows[] = [
                'desde'      => date('Y-m-d', $prevStartTs),
                'hasta'      => date('Y-m-d', $prevEndTs),
                'tipo_corte' => 'QUINCENAL',
            ];
            // Si hoy >= 16, la primera quincena del mes actual [YYYY-MM-01 .. YYYY-MM-15] ya cerró
            if ($day >= 16) {
                $q1Start = sprintf('%04d-%02d-01', $year, $month);
                $q1End   = sprintf('%04d-%02d-15', $year, $month);
                $windows[] = [
                    'desde'      => $q1Start,
                    'hasta'      => $q1End,
                    'tipo_corte' => 'QUINCENAL',
                ];
            }
        }

        return $windows;
    }

    /**
     * Resta todos los intervalos `[fecha_desde, fecha_hasta]` de órdenes activas (`estado NOT IN ('FUSIONADO','FUSIONADA','ANULADO','ANULADA')`)
     * que se solapen con `[$desde, $hasta]` y devuelve TODAS las sub-tajadas contiguas pendientes en orden cronológico.
     */
    public static function resolveUnbilledSlices(mysqli $con, int $idSede, string $desde, string $hasta): array {
        $dStart = strtotime($desde) ? date('Y-m-d', strtotime($desde)) : '';
        $dEnd   = strtotime($hasta) ? date('Y-m-d', strtotime($hasta)) : '';
        if ($idSede <= 0 || $dStart === '' || $dEnd === '' || $dStart > $dEnd) {
            return [];
        }

        $covered = [];
        $stmt = $con->prepare(
            "SELECT DATE(fecha_desde) AS f_desde, DATE(fecha_hasta) AS f_hasta
             FROM waba_ordenes_cobro
             WHERE id_sede = ?
               AND UPPER(TRIM(COALESCE(estado, ''))) NOT IN ('FUSIONADO', 'FUSIONADA', 'ANULADO', 'ANULADA')
               AND DATE(fecha_desde) <= ?
               AND DATE(fecha_hasta) >= ?
             ORDER BY f_desde ASC, f_hasta ASC"
        );
        if ($stmt) {
            $stmt->bind_param('iss', $idSede, $dEnd, $dStart);
            if (@$stmt->execute()) {
                $res = $stmt->get_result();
                while ($res && ($row = $res->fetch_assoc())) {
                    if (!empty($row['f_desde']) && !empty($row['f_hasta'])) {
                        $covered[] = [
                            'desde' => substr((string)$row['f_desde'], 0, 10),
                            'hasta' => substr((string)$row['f_hasta'], 0, 10),
                        ];
                    }
                }
            }
            $stmt->close();
        }

        $remaining = [['desde' => $dStart, 'hasta' => $dEnd]];
        foreach ($covered as $cov) {
            $covDesde = $cov['desde'];
            $covHasta = $cov['hasta'];
            if ($covDesde === '' || $covHasta === '' || $covDesde > $covHasta) {
                continue;
            }
            $nextRemaining = [];
            foreach ($remaining as $seg) {
                if ($covHasta < $seg['desde'] || $covDesde > $seg['hasta']) {
                    $nextRemaining[] = $seg;
                    continue;
                }
                if ($covDesde > $seg['desde']) {
                    $leftEnd = date('Y-m-d', strtotime($covDesde . ' - 1 day'));
                    if ($seg['desde'] <= $leftEnd) {
                        $nextRemaining[] = ['desde' => $seg['desde'], 'hasta' => $leftEnd];
                    }
                }
                if ($covHasta < $seg['hasta']) {
                    $rightStart = date('Y-m-d', strtotime($covHasta . ' + 1 day'));
                    if ($rightStart <= $seg['hasta']) {
                        $nextRemaining[] = ['desde' => $rightStart, 'hasta' => $seg['hasta']];
                    }
                }
            }
            $remaining = $nextRemaining;
            if (empty($remaining)) {
                break;
            }
        }

        return array_values($remaining);
    }

    /**
     * Retrocompatibilidad: devuelve la primera sub-tajada pendiente o `null` si todo el rango ya está cubierto.
     */
    public static function resolveUnbilledSlice(mysqli $con, int $idSede, string $desde, string $hasta): ?array {
        $slices = self::resolveUnbilledSlices($con, $idSede, $desde, $hasta);
        return $slices[0] ?? null;
    }

    /**
     * Calcula la fecha mínima real (YYYY-MM-DD) de mensajes salientes facturables de las líneas o campañas de una sede.
     */
    public static function getEarliestBillableDate(mysqli $con, int $idSede, string $fallbackYmd = ''): string {
        $fallback = ($fallbackYmd !== '' && strtotime($fallbackYmd)) ? date('Y-m-d', strtotime($fallbackYmd)) : date('Y-m-d');
        if ($idSede <= 0) {
            return $fallback;
        }
        $candidates = [];

        $colsMsg = self::getTableColumns($con, 'SHOW COLUMNS FROM `mensajes_y_eventos`');
        $dateColM = isset($colsMsg['timestamp']) ? 'm.timestamp' : (isset($colsMsg['fecha_hora']) ? 'm.fecha_hora' : '');
        if ($dateColM !== '') {
            $costCondParts = [];
            if (isset($colsMsg['es_pagado'])) {
                $costCondParts[] = 'm.es_pagado = 1';
            }
            if (isset($colsMsg['costo_meta_estimado'])) {
                $costCondParts[] = 'm.costo_meta_estimado > 0';
            }
            if (isset($colsMsg['costo_estimado'])) {
                $costCondParts[] = 'm.costo_estimado > 0';
            }
            $costSql = !empty($costCondParts) ? ('AND (' . implode(' OR ', $costCondParts) . ')') : '';
            $dirSql = isset($colsMsg['origen']) ? "AND m.origen != 'CLIENTE'" : (isset($colsMsg['direccion']) ? "AND m.direccion = 'SALIENTE'" : '');
            $stmtM = @$con->prepare(
                "SELECT DATE_FORMAT(MIN(DATE({$dateColM})), '%Y-%m-%d') AS min_d
                 FROM mensajes_y_eventos m
                 INNER JOIN conversaciones conv ON m.id_conversacion = conv.id
                 INNER JOIN lineas_whatsapp l ON conv.id_linea = l.id
                 WHERE l.id_sede = ?
                   {$dirSql}
                   AND COALESCE(m.estado_envio, '') != 'FALLIDO'
                   {$costSql}"
            );
            if ($stmtM) {
                $stmtM->bind_param('i', $idSede);
                if (@$stmtM->execute()) {
                    $rM = $stmtM->get_result();
                    $rwM = $rM ? $rM->fetch_assoc() : null;
                    if (!empty($rwM['min_d'])) {
                        $candidates[] = substr((string)$rwM['min_d'], 0, 10);
                    }
                }
                $stmtM->close();
            }
        }

        $colsDest = self::getTableColumns($con, 'SHOW COLUMNS FROM `campanas_difusion_destinatarios`');
        $colsCamp = self::getTableColumns($con, 'SHOW COLUMNS FROM `campanas_difusion`');
        if (!empty($colsDest) && !empty($colsCamp)) {
            $dateCamp = isset($colsCamp['fecha_creacion']) ? 'c.fecha_creacion' : 'c.created_at';
            $sedeWhere = isset($colsDest['id_sede']) ? '(d.id_sede = ? OR (d.id_sede = 0 AND c.id_sede = ?))' : 'c.id_sede = ?';
            $stmtC = @$con->prepare(
                "SELECT DATE_FORMAT(MIN(DATE(COALESCE(d.fecha_envio, {$dateCamp}))), '%Y-%m-%d') AS min_c
                 FROM campanas_difusion_destinatarios d
                 LEFT JOIN campanas_difusion c ON d.id_campana = c.id
                 WHERE {$sedeWhere}
                   AND d.estado_envio IN ('ENVIADO', 'ENTREGADO', 'LEIDO', 'RESPONDIDO')"
            );
            if ($stmtC) {
                if (isset($colsDest['id_sede'])) {
                    $stmtC->bind_param('ii', $idSede, $idSede);
                } else {
                    $stmtC->bind_param('i', $idSede);
                }
                if (@$stmtC->execute()) {
                    $rC = $stmtC->get_result();
                    $rwC = $rC ? $rC->fetch_assoc() : null;
                    if (!empty($rwC['min_c'])) {
                        $candidates[] = substr((string)$rwC['min_c'], 0, 10);
                    }
                }
                $stmtC->close();
            }
        }

        if (empty($candidates)) {
            return $fallback;
        }
        sort($candidates);
        return $candidates[0];
    }

    /**
     * Detecta si un error devuelto por Meta Cloud API (webhook asíncrono o respuesta HTTP síncrona)
     * corresponde a falta de pago o elegibilidad financiera de la cuenta WABA (Error 131042).
     */
    public static function isMetaPaymentError($errorCode, string $errorText = '', ?array $metaResponse = null): bool {
        $codeInt = intval($errorCode);
        if ($codeInt === 131042) {
            return true;
        }

        if (is_array($metaResponse)) {
            $topCode = intval($metaResponse['error']['code'] ?? 0);
            $subCode = intval($metaResponse['error']['error_subcode'] ?? 0);
            if ($topCode === 131042 || $subCode === 131042) {
                return true;
            }
            if (!empty($metaResponse['errors']) && is_array($metaResponse['errors'])) {
                foreach ($metaResponse['errors'] as $errItem) {
                    if (intval($errItem['code'] ?? 0) === 131042) {
                        return true;
                    }
                    $itemTxt = (string)($errItem['title'] ?? '') . ' ' . (string)($errItem['message'] ?? '') . ' ' . (string)($errItem['error_data']['details'] ?? '');
                    if (stripos($itemTxt, '131042') !== false || stripos($itemTxt, 'payment issue') !== false || stripos($itemTxt, 'eligibility payment') !== false) {
                        return true;
                    }
                }
            }
            $respTxt = (string)($metaResponse['error']['message'] ?? '')
                . ' ' . (string)($metaResponse['error']['error_user_title'] ?? '')
                . ' ' . (string)($metaResponse['error']['error_user_msg'] ?? '')
                . ' ' . (string)($metaResponse['error']['error_data']['details'] ?? '');
            $errorText .= ' ' . $respTxt;
        }

        if ($errorText !== '') {
            if (
                stripos($errorText, '131042') !== false
                || stripos($errorText, 'business eligibility payment issue') !== false
                || stripos($errorText, 'payment issue') !== false
                || stripos($errorText, 'insufficient funds') !== false
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Escudo ante Fallo Financiero en Meta Cloud API (Error 131042):
     * 1. Pausa inmediatamente todas las colas de difusión activas de la sede (`PAUSADA_FALLO_PAGO`).
     * 2. Libera destinatarios en `PROCESANDO` sin `id_mensaje_meta` de vuelta a `PENDIENTE` con `costo_usd = 0.0000`.
     * 3. Dispara alerta crítica inmediata a MASTER y al Gerente/Admin de la Sede (Agenda Topbar + Correo + Auditoría).
     */
    public static function handleMetaPaymentFailure(
        mysqli $con,
        int $idSede,
        int $idCampana = 0,
        string $origen = 'webhook',
        string $errorDetail = '',
        ?int $actorUserId = null,
        bool $allowExternalIo = true
    ): array {
        self::ensureSchema($con);
        if ($idSede <= 0 && $idCampana > 0) {
            $stmtCs = $con->prepare('SELECT id_sede FROM campanas_difusion WHERE id = ? LIMIT 1');
            if ($stmtCs) {
                $stmtCs->bind_param('i', $idCampana);
                if (@$stmtCs->execute()) {
                    $rCs = $stmtCs->get_result();
                    if ($rCs && ($rowCs = $rCs->fetch_assoc())) {
                        $idSede = intval($rowCs['id_sede']);
                    }
                }
                $stmtCs->close();
            }
        }

        if ($idSede <= 0) {
            return ['ok' => false, 'paused_campaigns' => 0, 'alerted' => false];
        }

        $ownTx = !(function_exists('starfi_tx_is_active') && starfi_tx_is_active($con));
        if ($ownTx) {
            $con->begin_transaction();
            starfi_tx_set_active($con, true);
        } else {
            @$con->query('SAVEPOINT sp_meta_pay_fail');
        }

        $pausedIds = [];
        $nombreSede = 'Sede #' . $idSede;
        $sedeRow = null;
        $shouldSendAlert = true;

        try {
            $stmtSede = $con->prepare('SELECT * FROM sedes WHERE id = ? LIMIT 1 FOR UPDATE');
            if ($stmtSede) {
                $stmtSede->bind_param('i', $idSede);
                if (@$stmtSede->execute()) {
                    $resS = $stmtSede->get_result();
                    $sedeRow = ($resS && $resS->num_rows > 0) ? $resS->fetch_assoc() : null;
                }
                $stmtSede->close();
            }

            if ($sedeRow) {
                $nombreSede = trim((string)($sedeRow['nombre_sede'] ?? $nombreSede)) ?: $nombreSede;
                $ultimaAlerta = trim((string)($sedeRow['ultima_alerta_pago_meta'] ?? ''));
                if ($ultimaAlerta !== '' && strtotime($ultimaAlerta) && (time() - strtotime($ultimaAlerta)) < 14400) {
                    // Evitar tormenta de correos/alertas si llegan decenas de webhooks 131042 seguidos en < 4h
                    $shouldSendAlert = false;
                }
            }

            // Buscar todas las campañas activas / con cola pendiente en la sede
            $stmtCamps = $con->prepare(
                "SELECT id, nombre_campana, estado, pendientes
                 FROM campanas_difusion
                 WHERE id_sede = ?
                   AND (
                       id = ?
                       OR (
                           pendientes > 0
                           AND estado IN ('PILOTO_AUTOMATICO', 'EN_COLA_DIARIA', 'APROBADA_EN_PROCESO', 'EN_PROCESO', 'PAUSADA_CUOTA_DIARIA', 'ACTIVA', 'PROGRAMADA')
                       )
                   )
                 FOR UPDATE"
            );
            if ($stmtCamps) {
                $stmtCamps->bind_param('ii', $idSede, $idCampana);
                if (@$stmtCamps->execute()) {
                    $rC = $stmtCamps->get_result();
                    while ($rC && ($rc = $rC->fetch_assoc())) {
                        $cid = intval($rc['id']);
                        $estActual = strtoupper(trim((string)($rc['estado'] ?? '')));
                        if (!in_array($estActual, ['ANULADA', 'CANCELADA', 'PAUSADA_MANUAL', 'COMPLETADA', 'PENDIENTE_APROBACION'], true)) {
                            $pausedIds[] = $cid;
                        }
                    }
                }
                $stmtCamps->close();
            }

            if (!empty($pausedIds)) {
                foreach ($pausedIds as $cidPause) {
                    // Liberar destinatarios en PROCESANDO sin wamid y forzar costo_usd = 0.0000
                    $stmtUnstick = $con->prepare(
                        "UPDATE campanas_difusion_destinatarios
                         SET estado_envio = 'PENDIENTE',
                             costo_usd = 0.0000
                         WHERE id_campana = ?
                           AND estado_envio = 'PROCESANDO'
                           AND (id_mensaje_meta IS NULL OR id_mensaje_meta = '')"
                    );
                    if ($stmtUnstick) {
                        $stmtUnstick->bind_param('i', $cidPause);
                        @$stmtUnstick->execute();
                        $stmtUnstick->close();
                    }

                    // Forzar costo_usd = 0.0000 en cualquier destinatario FALLIDO de la campaña
                    $stmtZero = $con->prepare(
                        "UPDATE campanas_difusion_destinatarios
                         SET costo_usd = 0.0000
                         WHERE id_campana = ?
                           AND estado_envio = 'FALLIDO'"
                    );
                    if ($stmtZero) {
                        $stmtZero->bind_param('i', $cidPause);
                        @$stmtZero->execute();
                        $stmtZero->close();
                    }

                    $stmtPause = $con->prepare(
                        "UPDATE campanas_difusion
                         SET estado = 'PAUSADA_FALLO_PAGO'
                         WHERE id = ?"
                    );
                    if ($stmtPause) {
                        $stmtPause->bind_param('i', $cidPause);
                        @$stmtPause->execute();
                        $stmtPause->close();
                    }
                }
            }

            // Registrar incidente en la sede (sin sobrescribir SUSPENDIDA_POR_MORA si ya estaba en mora)
            $motivoMeta = 'Fallo de pago en Meta Cloud API (Error 131042: Business eligibility payment issue)';
            if ($shouldSendAlert) {
                $stmtUpSede = $con->prepare(
                    "UPDATE sedes
                     SET ultima_alerta_pago_meta = NOW(),
                         motivo_suspension_waba = CASE WHEN estado_facturacion_waba = 'SUSPENDIDA_POR_MORA' THEN motivo_suspension_waba ELSE ? END
                     WHERE id = ?"
                );
                if ($stmtUpSede) {
                    $stmtUpSede->bind_param('si', $motivoMeta, $idSede);
                    @$stmtUpSede->execute();
                    $stmtUpSede->close();
                }
            }

            $alertedUsers = [];
            if ($shouldSendAlert) {
                $alertedUsers = self::createInAppCriticalPaymentAlerts($con, $idSede, $nombreSede, $pausedIds, $origen, $errorDetail);
            }

            registrar_auditoria(
                'waba_ordenes',
                'PAUSA_FALLO_PAGO_META_131042',
                "Escudo Financiero Meta (Error 131042) activado en {$nombreSede} vía {$origen}. Campañas pausadas: " . count($pausedIds),
                ['id_sede' => $idSede, 'id_campana_origen' => $idCampana],
                [
                    'id_sede'             => $idSede,
                    'estado_campanas'     => 'PAUSADA_FALLO_PAGO',
                    'campanas_pausadas'   => $pausedIds,
                    'usuarios_alertados'  => $alertedUsers,
                    'origen_deteccion'    => $origen,
                    'detalle_meta'        => mb_substr($errorDetail, 0, 220),
                ],
                $con,
                $actorUserId,
                $idSede
            );

            if ($ownTx) {
                $con->commit();
                starfi_tx_set_active($con, false);
            } else {
                @$con->query('RELEASE SAVEPOINT sp_meta_pay_fail');
            }
        } catch (Throwable $e) {
            if ($ownTx) {
                @$con->rollback();
                starfi_tx_set_active($con, false);
            } else {
                @$con->query('ROLLBACK TO SAVEPOINT sp_meta_pay_fail');
            }
            starfi_log_exception('waba_ordenes', 'Error en handleMetaPaymentFailure', [
                'id_sede' => $idSede,
                'detail'  => $e->getMessage(),
            ]);
            return ['ok' => false, 'paused_campaigns' => 0, 'alerted' => false];
        }

        // Notificación externa por correo a MASTER y Sede (fuera del bloque FOR UPDATE)
        if ($shouldSendAlert && $allowExternalIo && !(function_exists('starfi_tx_is_active') && starfi_tx_is_active($con))) {
            self::dispatchCriticalPaymentEmails($con, $idSede, $nombreSede, $sedeRow ?? [], $pausedIds, $errorDetail);
        }

        return [
            'ok'               => true,
            'id_sede'          => $idSede,
            'nombre_sede'      => $nombreSede,
            'paused_campaigns' => count($pausedIds),
            'paused_ids'       => $pausedIds,
            'alerted'          => $shouldSendAlert,
        ];
    }

    /**
     * Inserta alertas urgentes inmediatas en la barra superior (`tareas_agenda_comercial`)
     * tanto para usuarios MASTER como para los Administradores/Supervisores de la Sede afectada.
     */
    private static function createInAppCriticalPaymentAlerts(
        mysqli $con,
        int $idSede,
        string $nombreSede,
        array $pausedIds,
        string $origen,
        string $errorDetail
    ): array {
        $colsAgenda = self::getTableColumns($con, 'SHOW COLUMNS FROM `tareas_agenda_comercial`');
        if (empty($colsAgenda)) {
            return [];
        }

        $targetUsers = [];
        $stmtU = $con->prepare(
            "SELECT DISTINCT u.id, COALESCE(u.id_sede, ?) AS sede_usr
             FROM usuario u
             LEFT JOIN roles r ON CAST(u.rol AS UNSIGNED) = r.id
             WHERE u.estado = 'ACTIVO'
               AND (
                   u.id = 1
                   OR UPPER(IFNULL(r.nombre, '')) IN ('MASTER', 'MASTER CI')
                   OR (u.id_sede = ? AND UPPER(IFNULL(r.nombre, '')) IN ('ADMIN', 'ADMINISTRADOR', 'GERENTE', 'SUPERVISOR'))
               )
             LIMIT 15"
        );
        if ($stmtU) {
            $stmtU->bind_param('ii', $idSede, $idSede);
            if (@$stmtU->execute()) {
                $rU = $stmtU->get_result();
                while ($rU && ($ru = $rU->fetch_assoc())) {
                    $uid = intval($ru['id']);
                    if ($uid > 0) {
                        $targetUsers[$uid] = $idSede;
                    }
                }
            }
            $stmtU->close();
        }
        if (empty($targetUsers)) {
            $targetUsers[1] = $idSede;
        }

        $titulo = "🚨 FALLO DE PAGO META (131042) — {$nombreSede}";
        $campTxt = !empty($pausedIds) ? ('Campañas pausadas automáticamente: #' . implode(', #', $pausedIds) . '. ') : '';
        $notas = "Meta Cloud API rechazó envíos por falta de pago en el método de facturación de Meta (Error 131042 - {$origen}). "
               . $campTxt
               . "Costo forzado a \$0.0000 USD. Verifique la tarjeta asociada en Meta Business Suite antes de reanudar."
               . ($errorDetail !== '' ? " Detalle: " . mb_substr($errorDetail, 0, 140) : '');

        $stmtIns = $con->prepare(
            "INSERT INTO tareas_agenda_comercial
                (id_sede, id_cliente, id_conversacion, id_agente_asignado, creado_por, titulo, descripcion, tipo, prioridad, fecha_vencimiento, estado)
             VALUES (?, 0, NULL, ?, 1, ?, ?, 'COBRO', 'URGENTE', NOW(), 'PENDIENTE')"
        );
        $notified = [];
        if ($stmtIns) {
            foreach ($targetUsers as $uid => $sid) {
                $stmtIns->bind_param('iiss', $sid, $uid, $titulo, $notas);
                if (@$stmtIns->execute()) {
                    $notified[] = $uid;
                }
            }
            $stmtIns->close();
        }
        return $notified;
    }

    /**
     * Encola/envía correos críticos a MASTER y al Gerente de Sede ante Error 131042.
     */
    private static function dispatchCriticalPaymentEmails(
        mysqli $con,
        int $idSede,
        string $nombreSede,
        array $sedeRow,
        array $pausedIds,
        string $errorDetail
    ): void {
        $emails = [];
        $gerenteMail = trim((string)($sedeRow['gerente_email'] ?? ($sedeRow['correo_notificaciones'] ?? ($sedeRow['email'] ?? ''))));
        if ($gerenteMail !== '' && filter_var($gerenteMail, FILTER_VALIDATE_EMAIL)) {
            $emails[strtolower($gerenteMail)] = $gerenteMail;
        }

        // Correos de usuarios MASTER activos
        $colsUp = self::getTableColumns($con, 'SHOW COLUMNS FROM `usuario_perfil`');
        if (isset($colsUp['correo']) || isset($colsUp['email'])) {
            $mailCol = isset($colsUp['correo']) ? 'up.correo' : 'up.email';
            $stmtM = $con->prepare(
                "SELECT {$mailCol} AS mail_master
                 FROM usuario u
                 LEFT JOIN usuario_perfil up ON up.id_usuario = u.id
                 LEFT JOIN roles r ON CAST(u.rol AS UNSIGNED) = r.id
                 WHERE u.estado = 'ACTIVO'
                   AND (u.id = 1 OR UPPER(IFNULL(r.nombre, '')) IN ('MASTER', 'MASTER CI'))
                 LIMIT 5"
            );
            if ($stmtM) {
                if (@$stmtM->execute()) {
                    $rM = $stmtM->get_result();
                    while ($rM && ($rm = $rM->fetch_assoc())) {
                        $m = trim((string)($rm['mail_master'] ?? ''));
                        if ($m !== '' && filter_var($m, FILTER_VALIDATE_EMAIL)) {
                            $emails[strtolower($m)] = $m;
                        }
                    }
                }
                $stmtM->close();
            }
        }

        $envAlertMail = getenv('SMTP_USER') ?: '';
        if ($envAlertMail !== '' && filter_var($envAlertMail, FILTER_VALIDATE_EMAIL)) {
            $emails[strtolower($envAlertMail)] = $envAlertMail;
        }

        if (empty($emails)) {
            return;
        }

        $safeSede = htmlspecialchars($nombreSede, ENT_QUOTES, 'UTF-8');
        $safeCamps = !empty($pausedIds) ? ('#' . implode(', #', array_map('intval', $pausedIds))) : 'Sin colas activas en este instante';
        $safeDet = htmlspecialchars(mb_substr($errorDetail, 0, 240), ENT_QUOTES, 'UTF-8');
        $subject = "[CRITICO] Fallo de Pago en Meta WhatsApp API (Error 131042) - {$nombreSede}";
        $body = "<div style='font-family:Segoe UI,Arial,sans-serif;max-width:620px;margin:0 auto;border:1px solid #fecaca;border-radius:10px;overflow:hidden;'>"
              . "<div style='background:#dc2626;color:#fff;padding:16px 20px;'><h3 style='margin:0;'>Alerta Crítica: Fallo de Pago en Meta Cloud API</h3></div>"
              . "<div style='padding:20px;color:#1e293b;line-height:1.5;'>"
              . "<p>El motor financiero de <strong>STARFI CRM</strong> interceptó un rechazo por falta de pago en Meta (<strong>Error 131042: Business eligibility payment issue</strong>) en la sucursal <strong>{$safeSede}</strong>.</p>"
              . "<ul>"
              . "<li><strong>Protección de Facturación:</strong> Los mensajes rechazados fueron fijados en <code>\$0.0000 USD</code> (cero cargos a la sede).</li>"
              . "<li><strong>Colas Pausadas Automáticamente (<code>PAUSADA_FALLO_PAGO</code>):</strong> {$safeCamps}</li>"
              . ($safeDet !== '' ? "<li><strong>Detalle Técnico Meta:</strong> {$safeDet}</li>" : "")
              . "</ul>"
              . "<p style='margin-bottom:0;'>Por favor regularice el método de pago en <strong>Meta Business Suite</strong> antes de reanudar las campañas desde el módulo de Difusión.</p>"
              . "</div></div>";

        try {
            $mailer = new MailerService($con);
            foreach ($emails as $destMail) {
                $mailer->queueEmail($destMail, $nombreSede, $subject, $body);
            }
        } catch (Throwable $e) {
            starfi_log_exception('waba_ordenes', 'No se pudo encolar alerta de fallo Meta 131042', ['detail' => $e->getMessage()]);
        }
    }

    /**
     * Evalúa y sincroniza bajo candado transaccional el estado de mora de una sede (`SUSPENDIDA_POR_MORA` vs `AL_DIA`):
     * - Si `bloqueo_mora_activo == 1` y existen órdenes impagas (`estado IN ('PENDIENTE', 'EN_REVISION')`) cuya
     *   `fecha_vencimiento < $todayYmd` (superados los días de gracia), marca la sede como `SUSPENDIDA_POR_MORA`
     *   y pausa preventivamente cualquier campaña saliente con pendientes.
     * - Si el pago fue conciliado/aprobado (`PAGADO`) o ya no quedan órdenes vencidas impagas (o se desactivó
     *   `bloqueo_mora_activo`), reactiva automáticamente la sede a `AL_DIA` y desbloquea campañas pausadas por mora.
     */
    public static function evaluateAndSyncSedeMoraStatus(
        mysqli $con,
        int $idSede,
        ?int $actorUserId = null,
        string $todayYmd = ''
    ): array {
        self::ensureSchema($con);
        if ($idSede <= 0) {
            return [
                'id_sede'             => 0,
                'estado_facturacion'  => 'AL_DIA',
                'suspendida_por_mora' => false,
                'reactivada'          => false,
                'ordenes_vencidas'    => [],
                'deuda_vencida_usd'   => 0.0,
                'motivo'              => '',
            ];
        }

        $hoy = ($todayYmd !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $todayYmd)) ? $todayYmd : date('Y-m-d');
        $cfg = self::getSedeBillingConfig($con, $idSede);
        $diasGracia = intval($cfg['dias_gracia']);
        $bloqueoActivo = intval($cfg['bloqueo_mora_activo']) === 1;

        $ownTx = !(function_exists('starfi_tx_is_active') && starfi_tx_is_active($con));
        if ($ownTx) {
            $con->begin_transaction();
            starfi_tx_set_active($con, true);
        } else {
            @$con->query('SAVEPOINT sp_eval_mora_sede');
        }

        try {
            $stmtS = $con->prepare('SELECT id, nombre_sede, estado_facturacion_waba, motivo_suspension_waba, fecha_suspension_waba FROM sedes WHERE id = ? LIMIT 1 FOR UPDATE');
            $sedeRow = null;
            if ($stmtS) {
                $stmtS->bind_param('i', $idSede);
                if (@$stmtS->execute()) {
                    $rS = $stmtS->get_result();
                    $sedeRow = ($rS && $rS->num_rows > 0) ? $rS->fetch_assoc() : null;
                }
                $stmtS->close();
            }

            if (!$sedeRow) {
                if ($ownTx) {
                    $con->commit();
                    starfi_tx_set_active($con, false);
                } else {
                    @$con->query('RELEASE SAVEPOINT sp_eval_mora_sede');
                }
                return [
                    'id_sede'             => $idSede,
                    'estado_facturacion'  => 'AL_DIA',
                    'suspendida_por_mora' => false,
                    'reactivada'          => false,
                    'ordenes_vencidas'    => [],
                    'deuda_vencida_usd'   => 0.0,
                    'motivo'              => '',
                ];
            }

            $colsOrd = self::getTableColumns($con, 'SHOW COLUMNS FROM `waba_ordenes_cobro`');
            $montoBaseExpr = isset($colsOrd['monto_total'])
                ? 'COALESCE(monto_total, 0)'
                : (isset($colsOrd['monto_total_usd']) ? 'COALESCE(monto_total_usd, 0)' : '0');
            $montoExpr = isset($colsOrd['monto_abonado_usd'])
                ? "GREATEST(0, ({$montoBaseExpr}) - COALESCE(monto_abonado_usd, 0))"
                : $montoBaseExpr;
            $codExpr = isset($colsOrd['codigo_orden'])
                ? "COALESCE(NULLIF(codigo_orden, ''), CONCAT('#', id))"
                : "CONCAT('#', id)";
            if (isset($colsOrd['fecha_emision']) && isset($colsOrd['created_at'])) {
                $emisionExpr = 'COALESCE(DATE(fecha_emision), DATE(created_at), DATE(fecha_hasta))';
            } elseif (isset($colsOrd['fecha_emision'])) {
                $emisionExpr = 'COALESCE(DATE(fecha_emision), DATE(fecha_hasta))';
            } elseif (isset($colsOrd['created_at'])) {
                $emisionExpr = 'COALESCE(DATE(created_at), DATE(fecha_hasta))';
            } else {
                $emisionExpr = 'DATE(fecha_hasta)';
            }
            $vencExpr = isset($colsOrd['fecha_vencimiento'])
                ? "DATE_FORMAT(COALESCE(DATE(fecha_vencimiento), DATE_ADD({$emisionExpr}, INTERVAL ? DAY)), '%Y-%m-%d')"
                : "DATE_FORMAT(DATE_ADD({$emisionExpr}, INTERVAL ? DAY), '%Y-%m-%d')";

            $stmtO = $con->prepare(
                "SELECT id, {$codExpr} AS ref_orden, estado, {$montoExpr} AS monto_ord, {$vencExpr} AS venc_efectivo
                 FROM waba_ordenes_cobro
                 WHERE id_sede = ?
                   AND estado IN ('PENDIENTE', 'EN_REVISION')
                   AND ({$vencExpr}) < ?
                 ORDER BY id ASC"
            );

            $vencidas = [];
            $deudaVencida = 0.0;
            if ($stmtO) {
                $stmtO->bind_param('iiis', $diasGracia, $idSede, $diasGracia, $hoy);
                if (@$stmtO->execute()) {
                    $rO = $stmtO->get_result();
                    while ($rO && ($ro = $rO->fetch_assoc())) {
                        $mOrd = round(floatval($ro['monto_ord'] ?? 0), 2);
                        $deudaVencida += $mOrd;
                        $vencidas[] = [
                            'id'                => intval($ro['id']),
                            'codigo'            => (string)$ro['ref_orden'],
                            'estado'            => (string)$ro['estado'],
                            'monto_usd'         => $mOrd,
                            'fecha_vencimiento' => substr((string)$ro['venc_efectivo'], 0, 10),
                        ];
                    }
                }
                $stmtO->close();
            }

            $deudaVencida = round($deudaVencida, 2);
            $prevEstado = strtoupper(trim((string)($sedeRow['estado_facturacion_waba'] ?? 'AL_DIA'))) ?: 'AL_DIA';
            $nombreSede = (string)($sedeRow['nombre_sede'] ?? ('Sede #' . $idSede));

            $debeSuspender = ($bloqueoActivo && !empty($vencidas) && $deudaVencida > 0);
            $reactivada = false;
            $nuevoEstado = $debeSuspender ? 'SUSPENDIDA_POR_MORA' : 'AL_DIA';
            $motivo = '';

            if ($debeSuspender) {
                $refs = array_map(static function ($v) {
                    return $v['codigo'] . ' (vence ' . $v['fecha_vencimiento'] . ')';
                }, array_slice($vencidas, 0, 3));
                $motivo = 'Sede suspendida por mora (' . count($vencidas) . ' orden(es) vencida(s): '
                        . implode(', ', $refs) . ' — Total vencido: $' . number_format($deudaVencida, 2, '.', '') . ' USD)';

                if ($prevEstado !== 'SUSPENDIDA_POR_MORA' || (string)($sedeRow['motivo_suspension_waba'] ?? '') !== $motivo) {
                    $stmtUp = $con->prepare(
                        "UPDATE sedes
                         SET estado_facturacion_waba = 'SUSPENDIDA_POR_MORA',
                             motivo_suspension_waba = ?,
                             fecha_suspension_waba = COALESCE(fecha_suspension_waba, NOW())
                         WHERE id = ?"
                    );
                    if ($stmtUp) {
                        $stmtUp->bind_param('si', $motivo, $idSede);
                        @$stmtUp->execute();
                        $stmtUp->close();
                    }
                }

                // Pausar campañas salientes activas con pendientes a SUSPENDIDA_POR_MORA
                $stmtPauseMora = $con->prepare(
                    "UPDATE campanas_difusion
                     SET estado = 'SUSPENDIDA_POR_MORA'
                     WHERE id_sede = ?
                       AND pendientes > 0
                       AND estado IN ('PILOTO_AUTOMATICO', 'EN_COLA_DIARIA', 'APROBADA_EN_PROCESO', 'EN_PROCESO', 'PAUSADA_CUOTA_DIARIA')"
                );
                $campanasPausadasMora = 0;
                if ($stmtPauseMora) {
                    $stmtPauseMora->bind_param('i', $idSede);
                    if (@$stmtPauseMora->execute()) {
                        $campanasPausadasMora = max(0, intval($stmtPauseMora->affected_rows));
                    }
                    $stmtPauseMora->close();
                }

                if ($prevEstado !== 'SUSPENDIDA_POR_MORA') {
                    registrar_auditoria(
                        'waba_ordenes',
                        'SUSPENDER_SEDE_POR_MORA',
                        "Bloqueo preventivo SUSPENDIDA_POR_MORA activado en {$nombreSede}: {$motivo}",
                        ['estado_facturacion_waba' => $prevEstado],
                        [
                            'estado_facturacion_waba' => 'SUSPENDIDA_POR_MORA',
                            'deuda_vencida_usd'       => $deudaVencida,
                            'ordenes_vencidas'        => $vencidas,
                            'campanas_pausadas'       => $campanasPausadasMora,
                        ],
                        $con,
                        $actorUserId,
                        $idSede
                    );
                }
            } else {
                // Sin órdenes vencidas impagas (o bloqueo desactivado): reactivar automáticamente si estaba suspendida
                if ($prevEstado === 'SUSPENDIDA_POR_MORA') {
                    $reactivada = true;
                    $stmtUp = $con->prepare(
                        "UPDATE sedes
                         SET estado_facturacion_waba = 'AL_DIA',
                             motivo_suspension_waba = NULL,
                             fecha_suspension_waba = NULL
                         WHERE id = ?"
                    );
                    if ($stmtUp) {
                        $stmtUp->bind_param('i', $idSede);
                        @$stmtUp->execute();
                        $stmtUp->close();
                    }

                    // Reactivar automáticamente las campañas que habían sido retenidas por SUSPENDIDA_POR_MORA
                    $stmtResume = $con->prepare(
                        "UPDATE campanas_difusion
                         SET estado = CASE WHEN IFNULL(piloto_automatico, 1) = 1 THEN 'PILOTO_AUTOMATICO' ELSE 'EN_COLA_DIARIA' END
                         WHERE id_sede = ?
                           AND estado = 'SUSPENDIDA_POR_MORA'
                           AND pendientes > 0"
                    );
                    $campanasReactivadas = 0;
                    if ($stmtResume) {
                        $stmtResume->bind_param('i', $idSede);
                        if (@$stmtResume->execute()) {
                            $campanasReactivadas = max(0, intval($stmtResume->affected_rows));
                        }
                        $stmtResume->close();
                    }

                    registrar_auditoria(
                        'waba_ordenes',
                        'REACTIVAR_SEDE_PAGO_CONCILIADO',
                        "Sede {$nombreSede} reactivada automáticamente a AL_DIA tras conciliación de pago / regularización de mora",
                        ['estado_facturacion_waba' => $prevEstado, 'motivo_anterior' => $sedeRow['motivo_suspension_waba'] ?? null],
                        ['estado_facturacion_waba' => 'AL_DIA', 'campanas_reactivadas' => $campanasReactivadas],
                        $con,
                        $actorUserId,
                        $idSede
                    );
                }
            }

            if ($ownTx) {
                $con->commit();
                starfi_tx_set_active($con, false);
            } else {
                @$con->query('RELEASE SAVEPOINT sp_eval_mora_sede');
            }

            return [
                'id_sede'             => $idSede,
                'nombre_sede'         => $nombreSede,
                'estado_facturacion'  => $nuevoEstado,
                'suspendida_por_mora' => $debeSuspender,
                'reactivada'          => $reactivada,
                'bloqueo_mora_activo' => $bloqueoActivo ? 1 : 0,
                'dias_gracia'         => $diasGracia,
                'ordenes_vencidas'    => $vencidas,
                'deuda_vencida_usd'   => $deudaVencida,
                'motivo'              => $motivo,
            ];
        } catch (Throwable $e) {
            if ($ownTx) {
                @$con->rollback();
                starfi_tx_set_active($con, false);
            } else {
                @$con->query('ROLLBACK TO SAVEPOINT sp_eval_mora_sede');
            }
            starfi_log_exception('waba_ordenes', 'Error evaluando estado de mora de sede', [
                'id_sede' => $idSede,
                'detail'  => $e->getMessage(),
            ]);
            return [
                'id_sede'             => $idSede,
                'estado_facturacion'  => 'AL_DIA',
                'suspendida_por_mora' => false,
                'reactivada'          => false,
                'ordenes_vencidas'    => [],
                'deuda_vencida_usd'   => 0.0,
                'motivo'              => '',
            ];
        }
    }

    /**
     * Guardián en vivo antes de disparar nuevas difusiones o plantillas oficiales pagas.
     */
    public static function checkSedeCanDispatchPaidWaba(mysqli $con, int $idSede, string $todayYmd = ''): array {
        $eval = self::evaluateAndSyncSedeMoraStatus($con, $idSede, null, $todayYmd);
        if (!empty($eval['suspendida_por_mora'])) {
            $montoStr = number_format(floatval($eval['deuda_vencida_usd'] ?? 0), 2, '.', '');
            $cant = count($eval['ordenes_vencidas'] ?? []);
            $cods = implode(', ', array_map(static function ($o) {
                return $o['codigo'];
            }, array_slice($eval['ordenes_vencidas'] ?? [], 0, 3)));
            $msg = "🚫 Envío bloqueado preventivamente (SUSPENDIDA_POR_MORA): La sede presenta {$cant} orden(es) de cobro WABA vencida(s) pendiente(s) de conciliación ({$cods} por \${$montoStr} USD). Registre y apruebe el pago en el módulo Órdenes WABA para reactivar los envíos automáticamente.";
            return [
                'allowed'            => false,
                'code'               => 'SUSPENDIDA_POR_MORA',
                'estado_facturacion' => 'SUSPENDIDA_POR_MORA',
                'message'            => $msg,
                'deuda_vencida_usd'  => floatval($eval['deuda_vencida_usd'] ?? 0),
                'ordenes_vencidas'   => $eval['ordenes_vencidas'] ?? [],
            ];
        }

        return [
            'allowed'            => true,
            'code'               => 'AL_DIA',
            'estado_facturacion' => 'AL_DIA',
            'message'            => '',
            'deuda_vencida_usd'  => 0.0,
            'ordenes_vencidas'   => [],
        ];
    }
}
