<?php
// modules/campanas/back_campanas.php
// Ecosistema Independiente de Campañas de Difusión Masiva | STARFI CRM (QA-STD-GLOBAL-2.1)
date_default_timezone_set('America/Caracas');
@ini_set('display_errors', '0');
@error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING & ~E_DEPRECATED);
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../core/crm_sprint2_helper.php';
require_once __DIR__ . '/../../core/audit.php';
require_once __DIR__ . '/../../core/IaConnector.php';
require_once __DIR__ . '/../../core/services/MetaTemplateService.php';
require_once __DIR__ . '/../../core/services/DripRemarketingService.php';
require_once __DIR__ . '/../../core/services/WabaBillingGuardService.php';

if (!defined('CAMPANAS_LIB_ONLY')) {
    require_once __DIR__ . '/../../core/auth.php';
    requireAuth();
    requirePermission('campanas');

    // Liberar el candado del archivo de sesión de PHP tras leer los datos del operador
    $agente = getAgenteInfo();
    $id_usuario = intval($agente['id'] ?? 1);
    $rol_usuario = strtoupper(trim((string)($agente['rol'] ?? 'AGENTE')));
    $id_sede_usuario = intval($agente['id_sede'] ?? 0);
    $waba_sub_cache = $_SESSION ?? [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    header('Content-Type: application/json; charset=utf-8');

    $con = getDbConnection();
    if (!($con instanceof mysqli)) {
        starfi_log_exception('campanas', 'Error de conexión a la base de datos en back_campanas.php');
        echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Error de conexión a la base de datos.']);
        exit;
    }

    // Solo MASTER y MASTER CI (o usuario sin sede asignada con rol MASTER/ADMIN) tienen visión global multi-sede.
    $es_global = ($id_usuario === 1 || $rol_usuario === 'MASTER' || $rol_usuario === 'MASTER CI' || ($rol_usuario === 'ADMIN' && $id_sede_usuario === 0));
} else {
    $id_usuario = 1;
    $rol_usuario = 'MASTER';
    $id_sede_usuario = 0;
    $es_global = true;
}

if (!defined('STARFI_CAMPANAS_MAX_UPLOAD_BYTES')) {
    define('STARFI_CAMPANAS_MAX_UPLOAD_BYTES', 5 * 1024 * 1024); // 5 MB estricto (QA-BUG-CRM2-04 / CHK-SEC-07)
}

/**
 * Validación estricta de cargas de archivos (<= 5 MB + inspección real finfo(FILEINFO_MIME_TYPE)).
 * Jamás confía en $_FILES[...]['type'] ni en la extensión de $_FILES[...]['name'].
 */
function starfi_validar_y_guardar_imagen_campana(array $fileInfo, int $id_sede, mysqli $con, int $id_usuario): array {
    $errCode = intval($fileInfo['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($errCode === UPLOAD_ERR_INI_SIZE || $errCode === UPLOAD_ERR_FORM_SIZE) {
        return ['ok' => false, 'message' => 'El archivo excede el límite máximo permitido de 5 MB.'];
    }
    if ($errCode !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'message' => 'Error al recibir el archivo subido.'];
    }

    $tmpPath = (string)($fileInfo['tmp_name'] ?? '');
    if ($tmpPath === '' || !file_exists($tmpPath) || !is_file($tmpPath)) {
        return ['ok' => false, 'message' => 'No se encontró el archivo temporal de subida.'];
    }
    if (PHP_SAPI !== 'cli' && !is_uploaded_file($tmpPath)) {
        return ['ok' => false, 'message' => 'Origen de archivo temporal no válido.'];
    }

    $declaredSize = intval($fileInfo['size'] ?? 0);
    $actualSize = @filesize($tmpPath);
    if ($actualSize === false) {
        return ['ok' => false, 'message' => 'No fue posible verificar el tamaño del archivo.'];
    }
    $actualSize = intval($actualSize);
    if ($declaredSize <= 0 || $actualSize <= 0) {
        return ['ok' => false, 'message' => 'El archivo subido está vacío (0 bytes).'];
    }
    if ($declaredSize > STARFI_CAMPANAS_MAX_UPLOAD_BYTES || $actualSize > STARFI_CAMPANAS_MAX_UPLOAD_BYTES) {
        return ['ok' => false, 'message' => 'El archivo supera el tamaño máximo permitido de 5 MB.'];
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $realMime = strtolower(trim((string)$finfo->file($tmpPath)));

    $allowedImageMimes = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];

    if (!isset($allowedImageMimes[$realMime])) {
        starfi_log_exception('campanas', 'Archivo rechazado por inspección finfo MIME', [
            'mime_detectado' => $realMime,
            'size' => $actualSize,
            'id_usuario' => $id_usuario,
            'id_sede' => $id_sede
        ]);
        registrar_auditoria(
            'campanas',
            'UPLOAD_RECHAZADO_SEGURIDAD',
            'Rechazo de archivo por MIME no permitido en campañas',
            null,
            ['mime_detectado' => $realMime, 'bytes' => $actualSize],
            $con,
            $id_usuario,
            $id_sede > 0 ? $id_sede : null
        );
        return ['ok' => false, 'message' => 'Tipo de archivo no permitido por seguridad. Solo se admiten imágenes reales JPG, PNG o WEBP de hasta 5 MB.'];
    }

    $extFromMime = $allowedImageMimes[$realMime];
    $dirUpload = __DIR__ . '/../../uploads/campanas';
    if (!is_dir($dirUpload)) {
        @mkdir($dirUpload, 0755, true);
    }

    $safeSede = max(0, intval($id_sede));
    $uniqueToken = bin2hex(random_bytes(6));

    if ($extFromMime === 'webp') {
        if (!function_exists('imagecreatefromstring')) {
            return ['ok' => false, 'message' => 'El servidor no dispone de soporte gráfico para convertir WEBP. Use JPG o PNG.'];
        }
        $rawBytes = @file_get_contents($tmpPath);
        $gdImg = ($rawBytes !== false && $rawBytes !== '') ? @imagecreatefromstring($rawBytes) : false;
        if ($gdImg === false) {
            return ['ok' => false, 'message' => 'El contenido binario de la imagen WEBP no es válido.'];
        }
        $fname = "camp_{$safeSede}_" . time() . "_{$uniqueToken}.png";
        $destAbs = $dirUpload . DIRECTORY_SEPARATOR . $fname;
        $savedOk = @imagepng($gdImg, $destAbs, 8);
        @imagedestroy($gdImg);
        if (!$savedOk) {
            return ['ok' => false, 'message' => 'No se pudo almacenar la imagen procesada.'];
        }
        return ['ok' => true, 'rel_path' => 'uploads/campanas/' . $fname, 'mime' => 'image/png'];
    }

    // Verificar integridad de imagen real con getimagesize además de finfo
    $imgInfo = @getimagesize($tmpPath);
    if ($imgInfo === false) {
        return ['ok' => false, 'message' => 'El archivo no contiene una estructura de imagen válida.'];
    }

    $fname = "camp_{$safeSede}_" . time() . "_{$uniqueToken}.{$extFromMime}";
    $destAbs = $dirUpload . DIRECTORY_SEPARATOR . $fname;
    $moved = @move_uploaded_file($tmpPath, $destAbs);
    if (!$moved && PHP_SAPI === 'cli') {
        $moved = @copy($tmpPath, $destAbs);
    }
    if (!$moved) {
        return ['ok' => false, 'message' => 'No se pudo guardar la imagen de cabecera en el servidor.'];
    }

    return ['ok' => true, 'rel_path' => 'uploads/campanas/' . $fname, 'mime' => $realMime];
}

// Guardia global temprana sobre cualquier archivo en $_FILES (QA-BUG-CRM2-04 / CHK-SEC-07)
if (!empty($_FILES) && is_array($_FILES)) {
    $globalAllowedMimes = [
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png',
        'image/webp'      => 'webp',
        'application/pdf' => 'pdf',
    ];
    foreach ($_FILES as $fieldKey => $fEntry) {
        if (!is_array($fEntry) || is_array($fEntry['error'] ?? null)) {
            continue;
        }
        $fErr = intval($fEntry['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($fErr === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($fErr === UPLOAD_ERR_INI_SIZE || $fErr === UPLOAD_ERR_FORM_SIZE) {
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'El archivo subido excede el límite máximo de 5 MB.']);
            exit;
        }
        if ($fErr !== UPLOAD_ERR_OK) {
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Error durante la carga del archivo.']);
            exit;
        }
        $fTmp = (string)($fEntry['tmp_name'] ?? '');
        $fSize = intval($fEntry['size'] ?? 0);
        $fRealSize = ($fTmp !== '' && is_file($fTmp)) ? intval(@filesize($fTmp)) : 0;
        if ($fSize <= 0 || $fRealSize <= 0 || $fSize > STARFI_CAMPANAS_MAX_UPLOAD_BYTES || $fRealSize > STARFI_CAMPANAS_MAX_UPLOAD_BYTES) {
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'El tamaño del archivo debe ser mayor a 0 bytes y menor o igual a 5 MB.']);
            exit;
        }
        $finfoGuard = new finfo(FILEINFO_MIME_TYPE);
        $detectedMime = strtolower(trim((string)$finfoGuard->file($fTmp)));
        if (!isset($globalAllowedMimes[$detectedMime]) || ($fieldKey === 'header_imagen' && $detectedMime === 'application/pdf')) {
            starfi_log_exception('campanas', 'Bloqueo preventivo de subida por finfo MIME', [
                'campo' => (string)$fieldKey,
                'mime_real' => $detectedMime,
                'bytes' => $fRealSize
            ]);
            registrar_auditoria(
                'campanas',
                'BLOQUEO_UPLOAD_MIME',
                'Intento de subida bloqueado por validación estricta finfo MIME',
                null,
                ['campo' => (string)$fieldKey, 'mime_detectado' => $detectedMime, 'bytes' => $fRealSize],
                $con,
                $id_usuario,
                $id_sede_usuario > 0 ? $id_sede_usuario : null
            );
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Archivo rechazado: el contenido real del archivo no corresponde a un formato permitido.']);
            exit;
        }
    }
}

// =========================================================================
// 0. AUTO-MIGRACIÓN DEL ECOSISTEMA DE CAMPAÑAS DE DIFUSIÓN (SIN INTERPOLACIÓN)
// =========================================================================
function ensureCampaignTables(mysqli $con) {
    if (function_exists('starfi_tx_is_active') && starfi_tx_is_active($con)) {
        return;
    }
    MetaTemplateService::ensureTable($con);
    $dbName = 'starfi_crm';
    $resDb = @$con->query('SELECT DATABASE() AS db');
    if ($resDb && ($rwDb = $resDb->fetch_assoc()) && !empty($rwDb['db'])) {
        $dbName = (string)$rwDb['db'];
    }
    $dbHash = substr(md5($dbName), 0, 8);
    $lock_file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'starfi_crm_camp_schema_v7_' . $dbHash . '.ok';
    if (@file_exists($lock_file) && (time() - @filemtime($lock_file)) < 86400) {
        $colsFast = [];
        $rFast = @$con->query('SHOW COLUMNS FROM campanas_difusion');
        if ($rFast) {
            while ($cf = $rFast->fetch_assoc()) {
                $colsFast[$cf['Field']] = true;
            }
        }
        if (
            isset($colsFast['cancelados']) &&
            isset($colsFast['pausado_por']) &&
            isset($colsFast['fecha_pausa']) &&
            isset($colsFast['motivo_anulacion']) &&
            isset($colsFast['anulado_por']) &&
            isset($colsFast['fecha_anulacion'])
        ) {
            DripRemarketingService::ensureSchema($con);
            return;
        }
    }

    @$con->query('CREATE TABLE IF NOT EXISTS campanas_difusion (
        id INT AUTO_INCREMENT PRIMARY KEY,
        id_sede INT NOT NULL DEFAULT 0,
        id_usuario INT NOT NULL DEFAULT 1,
        nombre_campana VARCHAR(160) NOT NULL,
        template_name VARCHAR(120) NOT NULL DEFAULT \'starfi_difusion_directa\',
        template_language VARCHAR(20) NOT NULL DEFAULT \'es\',
        template_category VARCHAR(30) NOT NULL DEFAULT \'MARKETING\',
        categoria_meta VARCHAR(30) NOT NULL DEFAULT \'MARKETING\',
        header_format VARCHAR(30) NOT NULL DEFAULT \'IMAGE\',
        param_cuerpo TEXT NULL,
        param_eslogan TEXT NULL,
        template_params_json TEXT NULL,
        header_imagen_path VARCHAR(255) NULL,
        header_media_id VARCHAR(120) NULL,
        costo_unitario_usd DECIMAL(10,4) NOT NULL DEFAULT 0.0700,
        presupuesto_max_usd DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        costo_estimado_usd DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
        costo_real_usd DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
        cuota_diaria_programada INT NOT NULL DEFAULT 250,
        total_tandas INT NOT NULL DEFAULT 1,
        hora_programada TIME NOT NULL DEFAULT \'09:00:00\',
        piloto_automatico TINYINT(1) NOT NULL DEFAULT 1,
        aprobado_por INT NULL,
        fecha_aprobacion DATETIME NULL,
        total_destinatarios INT NOT NULL DEFAULT 0,
        pendientes INT NOT NULL DEFAULT 0,
        enviados INT NOT NULL DEFAULT 0,
        entregados INT NOT NULL DEFAULT 0,
        leidos INT NOT NULL DEFAULT 0,
        respondidos INT NOT NULL DEFAULT 0,
        fallidos INT NOT NULL DEFAULT 0,
        cancelados INT NOT NULL DEFAULT 0,
        estado VARCHAR(40) NOT NULL DEFAULT \'PENDIENTE_APROBACION\',
        pausado_por INT NULL,
        fecha_pausa DATETIME NULL,
        motivo_anulacion TEXT NULL,
        anulado_por INT NULL,
        fecha_anulacion DATETIME NULL,
        fecha_creacion DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        fecha_fin DATETIME NULL,
        INDEX idx_sede_id (id_sede, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

    $existing_cols = [];
    $existing_col_types = [];
    $res_cols = @$con->query('SHOW COLUMNS FROM campanas_difusion');
    if ($res_cols) {
        while ($rc = $res_cols->fetch_assoc()) {
            $existing_cols[$rc['Field']] = true;
            $existing_col_types[$rc['Field']] = strtolower((string)($rc['Type'] ?? ''));
        }
    }

    if (!isset($existing_cols['template_language'])) {
        @$con->query('ALTER TABLE campanas_difusion ADD COLUMN template_language VARCHAR(20) NOT NULL DEFAULT \'es\' AFTER template_name');
    }
    if (!isset($existing_cols['template_category'])) {
        @$con->query('ALTER TABLE campanas_difusion ADD COLUMN template_category VARCHAR(30) NOT NULL DEFAULT \'MARKETING\' AFTER template_language');
    }
    if (!isset($existing_cols['categoria_meta'])) {
        @$con->query('ALTER TABLE campanas_difusion ADD COLUMN categoria_meta VARCHAR(30) NOT NULL DEFAULT \'MARKETING\' AFTER template_category');
    }
    if (!isset($existing_cols['header_format'])) {
        @$con->query('ALTER TABLE campanas_difusion ADD COLUMN header_format VARCHAR(30) NOT NULL DEFAULT \'IMAGE\' AFTER template_category');
    }
    if (!isset($existing_cols['template_params_json'])) {
        @$con->query('ALTER TABLE campanas_difusion ADD COLUMN template_params_json TEXT NULL AFTER param_eslogan');
    }
    if (!isset($existing_cols['header_imagen_path'])) {
        @$con->query('ALTER TABLE campanas_difusion ADD COLUMN header_imagen_path VARCHAR(255) NULL AFTER param_eslogan');
    }
    if (!isset($existing_cols['header_media_id'])) {
        @$con->query('ALTER TABLE campanas_difusion ADD COLUMN header_media_id VARCHAR(120) NULL AFTER header_imagen_path');
    }
    if (!isset($existing_cols['costo_unitario_usd'])) {
        @$con->query('ALTER TABLE campanas_difusion ADD COLUMN costo_unitario_usd DECIMAL(10,4) NOT NULL DEFAULT 0.0700 AFTER param_eslogan');
    }
    if (!isset($existing_cols['presupuesto_max_usd'])) {
        @$con->query('ALTER TABLE campanas_difusion ADD COLUMN presupuesto_max_usd DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER costo_unitario_usd');
    }
    if (!isset($existing_cols['costo_estimado_usd'])) {
        @$con->query('ALTER TABLE campanas_difusion ADD COLUMN costo_estimado_usd DECIMAL(10,4) NOT NULL DEFAULT 0.0000 AFTER presupuesto_max_usd');
    }
    if (!isset($existing_cols['costo_real_usd'])) {
        @$con->query('ALTER TABLE campanas_difusion ADD COLUMN costo_real_usd DECIMAL(10,4) NOT NULL DEFAULT 0.0000 AFTER costo_estimado_usd');
    }
    if (!isset($existing_cols['cuota_diaria_programada'])) {
        @$con->query('ALTER TABLE campanas_difusion ADD COLUMN cuota_diaria_programada INT NOT NULL DEFAULT 250 AFTER costo_real_usd');
    }
    if (!isset($existing_cols['total_tandas'])) {
        @$con->query('ALTER TABLE campanas_difusion ADD COLUMN total_tandas INT NOT NULL DEFAULT 1 AFTER cuota_diaria_programada');
    }
    if (!isset($existing_cols['hora_programada'])) {
        @$con->query('ALTER TABLE campanas_difusion ADD COLUMN hora_programada TIME NOT NULL DEFAULT \'09:00:00\' AFTER total_tandas');
    }
    if (!isset($existing_cols['piloto_automatico'])) {
        @$con->query('ALTER TABLE campanas_difusion ADD COLUMN piloto_automatico TINYINT(1) NOT NULL DEFAULT 1 AFTER total_tandas');
    }
    if (!isset($existing_cols['aprobado_por'])) {
        @$con->query('ALTER TABLE campanas_difusion ADD COLUMN aprobado_por INT NULL AFTER piloto_automatico');
    }
    if (!isset($existing_cols['fecha_aprobacion'])) {
        @$con->query('ALTER TABLE campanas_difusion ADD COLUMN fecha_aprobacion DATETIME NULL AFTER aprobado_por');
    }
    if (!isset($existing_cols['pendientes'])) {
        @$con->query('ALTER TABLE campanas_difusion ADD COLUMN pendientes INT NOT NULL DEFAULT 0 AFTER total_destinatarios');
    }
    if (!isset($existing_cols['entregados'])) {
        @$con->query('ALTER TABLE campanas_difusion ADD COLUMN entregados INT NOT NULL DEFAULT 0 AFTER enviados');
    }
    if (!isset($existing_cols['leidos'])) {
        @$con->query('ALTER TABLE campanas_difusion ADD COLUMN leidos INT NOT NULL DEFAULT 0 AFTER entregados');
    }
    if (!isset($existing_cols['respondidos'])) {
        @$con->query('ALTER TABLE campanas_difusion ADD COLUMN respondidos INT NOT NULL DEFAULT 0 AFTER leidos');
    }
    if (!isset($existing_cols['cancelados'])) {
        @$con->query('ALTER TABLE campanas_difusion ADD COLUMN cancelados INT NOT NULL DEFAULT 0 AFTER fallidos');
    }
    if (isset($existing_col_types['estado']) && strpos($existing_col_types['estado'], 'enum(') === 0) {
        @$con->query('ALTER TABLE campanas_difusion MODIFY COLUMN estado VARCHAR(40) NOT NULL DEFAULT \'PENDIENTE_APROBACION\'');
    }
    if (!isset($existing_cols['pausado_por'])) {
        @$con->query('ALTER TABLE campanas_difusion ADD COLUMN pausado_por INT NULL DEFAULT NULL AFTER estado');
    }
    if (!isset($existing_cols['fecha_pausa'])) {
        @$con->query('ALTER TABLE campanas_difusion ADD COLUMN fecha_pausa DATETIME NULL DEFAULT NULL AFTER pausado_por');
    }
    if (!isset($existing_cols['motivo_anulacion'])) {
        @$con->query('ALTER TABLE campanas_difusion ADD COLUMN motivo_anulacion TEXT NULL DEFAULT NULL AFTER fecha_pausa');
    }
    if (!isset($existing_cols['anulado_por'])) {
        @$con->query('ALTER TABLE campanas_difusion ADD COLUMN anulado_por INT NULL DEFAULT NULL AFTER motivo_anulacion');
    }
    if (!isset($existing_cols['fecha_anulacion'])) {
        @$con->query('ALTER TABLE campanas_difusion ADD COLUMN fecha_anulacion DATETIME NULL DEFAULT NULL AFTER anulado_por');
    }

    @$con->query('CREATE TABLE IF NOT EXISTS campanas_difusion_destinatarios (
        id INT AUTO_INCREMENT PRIMARY KEY,
        id_campana INT NOT NULL,
        id_sede INT NOT NULL DEFAULT 0,
        id_cliente INT NOT NULL DEFAULT 0,
        id_conversacion INT NOT NULL DEFAULT 0,
        nombre VARCHAR(150) NOT NULL DEFAULT \'Cliente\',
        telefono VARCHAR(40) NOT NULL,
        numero_tanda INT NOT NULL DEFAULT 1,
        fecha_programada DATE NULL,
        id_mensaje_meta VARCHAR(150) NULL,
        estado_envio VARCHAR(30) NOT NULL DEFAULT \'PENDIENTE\',
        respondido TINYINT(1) NOT NULL DEFAULT 0,
        respuesta_texto VARCHAR(255) NULL,
        costo_usd DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
        error_detalle TEXT NULL,
        fecha_envio DATETIME NULL,
        fecha_entrega DATETIME NULL,
        fecha_lectura DATETIME NULL,
        fecha_respuesta DATETIME NULL,
        INDEX idx_campana (id_campana),
        INDEX idx_campana_estado (id_campana, estado_envio),
        INDEX idx_sede_fecha (id_sede, fecha_envio),
        INDEX idx_meta_msg (id_mensaje_meta),
        INDEX idx_telefono (telefono),
        INDEX idx_conversacion (id_conversacion)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

    $existing_dest_cols = [];
    $existing_dest_types = [];
    $res_dcols = @$con->query('SHOW COLUMNS FROM campanas_difusion_destinatarios');
    if ($res_dcols) {
        while ($rdc = $res_dcols->fetch_assoc()) {
            $existing_dest_cols[$rdc['Field']] = true;
            $existing_dest_types[$rdc['Field']] = strtolower((string)($rdc['Type'] ?? ''));
        }
    }
    if (isset($existing_dest_types['estado_envio']) && strpos($existing_dest_types['estado_envio'], 'enum(') === 0) {
        @$con->query('ALTER TABLE campanas_difusion_destinatarios MODIFY COLUMN estado_envio VARCHAR(30) NOT NULL DEFAULT \'PENDIENTE\'');
    }
    if (!isset($existing_dest_cols['numero_tanda'])) {
        @$con->query('ALTER TABLE campanas_difusion_destinatarios ADD COLUMN numero_tanda INT NOT NULL DEFAULT 1 AFTER telefono');
    }
    if (!isset($existing_dest_cols['fecha_programada'])) {
        @$con->query('ALTER TABLE campanas_difusion_destinatarios ADD COLUMN fecha_programada DATE NULL AFTER numero_tanda');
    }

    $rIdx1 = @$con->query('SHOW INDEX FROM `campanas_difusion_destinatarios` WHERE Key_name = \'idx_campana_estado\'');
    if ($rIdx1 && $rIdx1->num_rows === 0) {
        @$con->query('ALTER TABLE `campanas_difusion_destinatarios` ADD INDEX `idx_campana_estado` (id_campana, estado_envio)');
    }
    $rIdx2 = @$con->query('SHOW INDEX FROM `campanas_difusion_destinatarios` WHERE Key_name = \'idx_conversacion\'');
    if ($rIdx2 && $rIdx2->num_rows === 0) {
        @$con->query('ALTER TABLE `campanas_difusion_destinatarios` ADD INDEX `idx_conversacion` (id_conversacion)');
    }
    $rIdx3 = @$con->query('SHOW INDEX FROM `mensajes_y_eventos` WHERE Key_name = \'idx_meta_wamid\'');
    if ($rIdx3 && $rIdx3->num_rows === 0) {
        @$con->query('ALTER TABLE `mensajes_y_eventos` ADD INDEX `idx_meta_wamid` (id_mensaje_meta(100))');
    }
    $rIdx4 = @$con->query('SHOW INDEX FROM `mensajes_y_eventos` WHERE Key_name = \'idx_conv_origen_ts\'');
    if ($rIdx4 && $rIdx4->num_rows === 0) {
        @$con->query('ALTER TABLE `mensajes_y_eventos` ADD INDEX `idx_conv_origen_ts` (id_conversacion, origen, timestamp)');
    }
    $rIdx5 = @$con->query('SHOW INDEX FROM `conversaciones` WHERE Key_name = \'idx_cliente_linea\'');
    if ($rIdx5 && $rIdx5->num_rows === 0) {
        @$con->query('ALTER TABLE `conversaciones` ADD INDEX `idx_cliente_linea` (id_cliente, id_linea, fecha_inicio)');
    }

    @$con->query('CREATE TABLE IF NOT EXISTS campanas_cuotas_sede (
        id_sede INT PRIMARY KEY,
        limite_diario_mensajes INT NOT NULL DEFAULT 250,
        cadencia_ms INT NOT NULL DEFAULT 1000,
        costo_marketing_usd DECIMAL(10,4) NOT NULL DEFAULT 0.0700,
        costo_utility_usd DECIMAL(10,4) NOT NULL DEFAULT 0.0150,
        actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

    DripRemarketingService::ensureSchema($con);

    @file_put_contents($lock_file, (string)time());
}

$action_init = $_POST['action'] ?? $_GET['action'] ?? '';
if (!defined('CAMPANAS_LIB_ONLY') && $action_init !== 'dispatch_queue_item' && $action_init !== 'check_autopilot_due') {
    ensureCampaignTables($con);
}

function normalizeVenezuelanPhone($rawPhone) {
    $tel = preg_replace('/[^0-9]/', '', (string)$rawPhone);
    if (strlen($tel) === 11 && strpos($tel, '0') === 0) {
        $tel = '58' . substr($tel, 1);
    } elseif (strlen($tel) === 13 && strpos($tel, '580') === 0) {
        $tel = '58' . substr($tel, 3);
    } elseif (strlen($tel) === 10 && preg_match('/^(414|424|412|416|426|2[0-9]{2})[0-9]{7}$/', $tel)) {
        $tel = '58' . $tel;
    }
    return $tel;
}

if (!function_exists('starfi_marketing_category_sql_expr')) {
    function starfi_marketing_category_sql_expr(mysqli $con): string {
        static $cache = [];
        $cid = spl_object_id($con);
        if (isset($cache[$cid])) {
            return $cache[$cid];
        }
        $hasCatMeta = false;
        $hasTplCat = false;
        $resCols = @$con->query('SHOW COLUMNS FROM `campanas_difusion`');
        if ($resCols) {
            while ($col = $resCols->fetch_assoc()) {
                $field = (string)($col['Field'] ?? '');
                if ($field === 'categoria_meta') {
                    $hasCatMeta = true;
                } elseif ($field === 'template_category') {
                    $hasTplCat = true;
                }
            }
        }
        if ($hasCatMeta && $hasTplCat) {
            $expr = 'UPPER(COALESCE(NULLIF(c.categoria_meta, \'\'), NULLIF(c.template_category, \'\'), \'MARKETING\')) = \'MARKETING\'';
        } elseif ($hasCatMeta) {
            $expr = 'UPPER(IFNULL(NULLIF(c.categoria_meta, \'\'), \'MARKETING\')) = \'MARKETING\'';
        } elseif ($hasTplCat) {
            $expr = 'UPPER(IFNULL(NULLIF(c.template_category, \'\'), \'MARKETING\')) = \'MARKETING\'';
        } else {
            $expr = '1 = 1';
        }
        $cache[$cid] = $expr;
        return $expr;
    }
}

if (!function_exists('starfi_has_categoria_meta_col')) {
    function starfi_has_categoria_meta_col(mysqli $con): bool {
        static $cache = [];
        $cid = spl_object_id($con);
        if (isset($cache[$cid])) {
            return $cache[$cid];
        }
        $r = @$con->query('SHOW COLUMNS FROM `campanas_difusion` LIKE \'categoria_meta\'');
        $cache[$cid] = ($r && $r->num_rows > 0);
        return $cache[$cid];
    }
}

if (!function_exists('starfi_check_marketing_antifatigue_24h')) {
    /**
     * Escudo Anti-Fatiga 24h en Backend (QA-BUG-CRM2-08 / CHK-CLD-02 S1):
     * Verifica en todas las campañas MARKETING si el número (o variantes con/sin + o formato local)
     * tuvo un envío en las últimas 24 horas en estado PROCESANDO/ENVIADO/ENTREGADO/LEIDO con respondido = 0.
     */
    function starfi_check_marketing_antifatigue_24h(mysqli $con, string $telefono, int $excludeDestId = 0): bool {
        $norm = normalizeVenezuelanPhone($telefono);
        if ($norm === '') {
            return false;
        }
        $v1 = $norm;
        $v2 = '+' . $norm;
        $v3 = (strlen($norm) === 12 && strpos($norm, '58') === 0) ? ('0' . substr($norm, 2)) : $norm;
        $rawClean = preg_replace('/[^0-9+]/', '', trim($telefono));
        $v4 = ($rawClean !== '') ? $rawClean : $norm;
        $excl = max(0, intval($excludeDestId));
        $catExpr = starfi_marketing_category_sql_expr($con);

        $sql = 'SELECT d.id
                FROM campanas_difusion_destinatarios d
                INNER JOIN campanas_difusion c ON c.id = d.id_campana
                WHERE ' . $catExpr . '
                  AND d.telefono IN (?, ?, ?, ?)
                  AND d.fecha_envio >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
                  AND d.estado_envio IN (\'PROCESANDO\', \'ENVIADO\', \'ENTREGADO\', \'LEIDO\')
                  AND IFNULL(d.respondido, 0) = 0
                  AND d.id != ?
                LIMIT 1';

        $stmt = $con->prepare($sql);
        if (!$stmt) {
            starfi_log_exception('campanas', 'Error preparando consulta starfi_check_marketing_antifatigue_24h', ['error' => $con->error]);
            return false;
        }
        $stmt->bind_param('ssssi', $v1, $v2, $v3, $v4, $excl);
        $fatigued = false;
        if (@$stmt->execute()) {
            $stmt->store_result();
            $fatigued = ($stmt->num_rows > 0);
        }
        $stmt->close();
        return $fatigued;
    }
}

if (!function_exists('starfi_has_cancelados_col')) {
    function starfi_has_cancelados_col(mysqli $con): bool {
        static $cache = [];
        $cid = spl_object_id($con);
        if (isset($cache[$cid])) {
            return $cache[$cid];
        }
        $r = @$con->query('SHOW COLUMNS FROM `campanas_difusion` LIKE \'cancelados\'');
        $cache[$cid] = ($r && $r->num_rows > 0);
        return $cache[$cid];
    }
}

/**
 * Actualización rápida de contadores de campaña en 1 sola pasada agregada (100% mysqli_prepare).
 */
function actualizarContadoresRapidosCampana(mysqli $con, $id_campana) {
    $id_campana = intval($id_campana);
    if ($id_campana <= 0) {
        return;
    }
    $hasCancelCol = starfi_has_cancelados_col($con);
    $setCancelSql = $hasCancelCol ? ",\n             c.cancelados = agg.canc" : '';
    $stmt = $con->prepare(
        'UPDATE campanas_difusion c
         INNER JOIN (
             SELECT id_campana,
                    COALESCE(SUM(estado_envio = \'PENDIENTE\'), 0) AS pend,
                    COALESCE(SUM(estado_envio IN (\'ENVIADO\',\'ENTREGADO\',\'LEIDO\',\'RESPONDIDO\')), 0) AS env,
                    COALESCE(SUM(estado_envio = \'FALLIDO\'), 0) AS fall,
                    COALESCE(SUM(estado_envio = \'CANCELADO\'), 0) AS canc,
                    IFNULL(SUM(CASE WHEN estado_envio IN (\'ENVIADO\',\'ENTREGADO\',\'LEIDO\',\'RESPONDIDO\') THEN costo_usd ELSE 0 END), 0) AS costo_real
             FROM campanas_difusion_destinatarios
             WHERE id_campana = ?
             GROUP BY id_campana
         ) agg ON agg.id_campana = c.id
         SET c.pendientes = agg.pend,
             c.enviados = agg.env,
             c.fallidos = agg.fall' . $setCancelSql . ',
             c.costo_real_usd = agg.costo_real
         WHERE c.id = ?'
    );
    if ($stmt) {
        $stmt->bind_param('ii', $id_campana, $id_campana);
        if (!@$stmt->execute()) {
            starfi_log_exception('campanas', 'Error en actualizarContadoresRapidosCampana', ['id_campana' => $id_campana, 'error' => $stmt->error]);
        }
        $stmt->close();
    }
}

function recalcularMetricasCampana(mysqli $con, $id_campana) {
    $id_campana = intval($id_campana);
    if ($id_campana <= 0) {
        return;
    }

    // 1. Sincronizar estados reales desde mensajes_y_eventos
    $stmt1 = $con->prepare(
        'UPDATE campanas_difusion_destinatarios d
         INNER JOIN campanas_difusion c ON c.id = d.id_campana
         INNER JOIN mensajes_y_eventos m ON m.id_mensaje_meta = CONVERT(d.id_mensaje_meta USING utf8mb4)
         SET d.estado_envio = CASE
                 WHEN m.estado_envio = \'FALLIDO\' THEN \'FALLIDO\'
                 WHEN d.respondido = 1 THEN \'RESPONDIDO\'
                 WHEN m.estado_envio = \'LEIDO\' THEN \'LEIDO\'
                 WHEN m.estado_envio = \'ENTREGADO\' AND d.estado_envio NOT IN (\'LEIDO\', \'RESPONDIDO\') THEN \'ENTREGADO\'
                 ELSE d.estado_envio
             END,
             d.fecha_entrega = CASE
                 WHEN m.estado_envio IN (\'ENTREGADO\', \'LEIDO\') THEN IFNULL(d.fecha_entrega, IFNULL(m.timestamp, NOW()))
                 ELSE d.fecha_entrega
             END,
             d.fecha_lectura = CASE
                 WHEN m.estado_envio = \'LEIDO\' THEN IFNULL(d.fecha_lectura, IFNULL(m.timestamp, NOW()))
                 ELSE d.fecha_lectura
             END,
             d.error_detalle = CASE
                 WHEN m.estado_envio = \'FALLIDO\' AND m.error_detalle IS NOT NULL AND m.error_detalle != \'\' THEN m.error_detalle
                 ELSE d.error_detalle
             END,
             d.costo_usd = CASE
                 WHEN m.estado_envio = \'FALLIDO\' THEN 0.0000
                 WHEN d.costo_usd <= 0 AND c.costo_unitario_usd > 0 THEN c.costo_unitario_usd
                 ELSE d.costo_usd
             END
         WHERE d.id_campana = ?
           AND d.id_mensaje_meta IS NOT NULL
           AND d.id_mensaje_meta != \'\'
           AND d.estado_envio IN (\'ENVIADO\', \'ENTREGADO\', \'LEIDO\')'
    );
    if ($stmt1) {
        $stmt1->bind_param('i', $id_campana);
        @$stmt1->execute();
        $stmt1->close();
    }

    // 2a. Asegurar id_conversacion
    $stmt2a = $con->prepare(
        'UPDATE campanas_difusion_destinatarios d
         INNER JOIN conversaciones conv ON conv.id_cliente = d.id_cliente
         SET d.id_conversacion = conv.id
         WHERE d.id_campana = ?
           AND d.id_conversacion = 0
           AND d.id_cliente > 0
           AND d.estado_envio IN (\'ENVIADO\',\'ENTREGADO\',\'LEIDO\')'
    );
    if ($stmt2a) {
        $stmt2a->bind_param('i', $id_campana);
        @$stmt2a->execute();
        $stmt2a->close();
    }

    // 2b. Cruzar mensajes entrantes del cliente posteriores a fecha_envio
    $stmt2b = $con->prepare(
        'UPDATE campanas_difusion_destinatarios d
         INNER JOIN mensajes_y_eventos m
            ON m.id_conversacion = d.id_conversacion
           AND m.origen = \'CLIENTE\'
           AND m.timestamp >= d.fecha_envio
         SET d.respondido = 1,
             d.estado_envio = \'RESPONDIDO\',
             d.respuesta_texto = LEFT(IFNULL(m.contenido, \'\'), 250),
             d.fecha_entrega = IFNULL(d.fecha_entrega, m.timestamp),
             d.fecha_lectura = IFNULL(d.fecha_lectura, m.timestamp),
             d.fecha_respuesta = IFNULL(d.fecha_respuesta, m.timestamp)
         WHERE d.id_campana = ?
           AND d.respondido = 0
           AND d.id_conversacion > 0
           AND d.estado_envio IN (\'ENVIADO\',\'ENTREGADO\',\'LEIDO\')
           AND d.fecha_envio IS NOT NULL'
    );
    if ($stmt2b) {
        $stmt2b->bind_param('i', $id_campana);
        @$stmt2b->execute();
        $stmt2b->close();
    }

    // 3. Recalcular embudo consolidado en campanas_difusion
    $hasCancelCol = starfi_has_cancelados_col($con);
    $setCancelSql = $hasCancelCol ? ",\n             c.cancelados = agg.canc" : '';
    $stmt3 = $con->prepare(
        'UPDATE campanas_difusion c
         INNER JOIN (
             SELECT id_campana,
                    COUNT(*) AS tot,
                    COALESCE(SUM(estado_envio = \'PENDIENTE\'), 0) AS pend,
                    COALESCE(SUM(estado_envio IN (\'ENVIADO\',\'ENTREGADO\',\'LEIDO\',\'RESPONDIDO\')), 0) AS env,
                    COALESCE(SUM(fecha_entrega IS NOT NULL OR estado_envio IN (\'ENTREGADO\',\'LEIDO\',\'RESPONDIDO\')), 0) AS ent,
                    COALESCE(SUM(fecha_lectura IS NOT NULL OR estado_envio IN (\'LEIDO\',\'RESPONDIDO\')), 0) AS lei,
                    COALESCE(SUM(respondido = 1), 0) AS resp,
                    COALESCE(SUM(estado_envio = \'FALLIDO\'), 0) AS fall,
                    COALESCE(SUM(estado_envio = \'CANCELADO\'), 0) AS canc,
                    IFNULL(SUM(CASE WHEN estado_envio IN (\'ENVIADO\',\'ENTREGADO\',\'LEIDO\',\'RESPONDIDO\') THEN costo_usd ELSE 0 END), 0) AS costo_real
             FROM campanas_difusion_destinatarios
             WHERE id_campana = ?
             GROUP BY id_campana
         ) agg ON agg.id_campana = c.id
         SET c.total_destinatarios = agg.tot,
             c.pendientes = agg.pend,
             c.enviados = agg.env,
             c.entregados = agg.ent,
             c.leidos = agg.lei,
             c.respondidos = agg.resp,
             c.fallidos = agg.fall' . $setCancelSql . ',
             c.costo_real_usd = agg.costo_real
         WHERE c.id = ?'
    );
    if ($stmt3) {
        $stmt3->bind_param('ii', $id_campana, $id_campana);
        if (!@$stmt3->execute()) {
            starfi_log_exception('campanas', 'Error recalculando métricas consolidadas', ['id_campana' => $id_campana, 'error' => $stmt3->error]);
        }
        $stmt3->close();
    }
}

function sanitizeMetaTemplateParam($text, $stripTrailingDot = false) {
    $clean = str_replace(["\r\n", "\r", "\n", "\t"], ' ', (string)$text);
    $clean = preg_replace('/\s{2,}/', ' ', $clean);
    $clean = trim($clean);
    if ($stripTrailingDot) {
        $clean = rtrim($clean, '.');
        $clean = trim($clean);
    }
    return $clean !== '' ? $clean : 'N/A';
}

function stripLeadingAppSubpath($path) {
    $norm = ltrim(str_replace('\\', '/', trim((string)$path)), '/');
    if (strpos($norm, 'starfi_crm/') === 0) {
        $norm = substr($norm, strlen('starfi_crm/'));
    }
    return ltrim($norm, '/');
}

/**
 * Resuelve la ruta absoluta del archivo de imagen a enviar en el HEADER de una campaña:
 * 1) Si la campaña tiene una imagen personalizada subida (header_imagen_path), usa esa.
 * 2) Si no, consulta el logo oficial configurado en empresa_perfil con sentencia preparada.
 */
function resolveCampaignHeaderImagePath(mysqli $con, array $camp): ?string {
    $baseDir = realpath(__DIR__ . '/../..') ?: dirname(__DIR__, 2);
    if (!empty($camp['header_imagen_path'])) {
        $rel = stripLeadingAppSubpath($camp['header_imagen_path']);
        if ($rel !== '') {
            $candidate = $baseDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            if (file_exists($candidate) && is_file($candidate)) {
                return $candidate;
            }
        }
    }

    // Buscar logo configurado en empresa_perfil sin rutas fijas quemadas
    $stmtEmp = $con->prepare('SELECT logo_url FROM empresa_perfil WHERE logo_url IS NOT NULL AND logo_url != \'\' ORDER BY id ASC LIMIT 1');
    if ($stmtEmp) {
        if (@$stmtEmp->execute()) {
            $resEmp = $stmtEmp->get_result();
            if ($resEmp && ($rowEmp = $resEmp->fetch_assoc())) {
                $logoRel = stripLeadingAppSubpath($rowEmp['logo_url'] ?? '');
                if ($logoRel !== '') {
                    $candidate = $baseDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $logoRel);
                    if (file_exists($candidate) && is_file($candidate)) {
                        $stmtEmp->close();
                        return $candidate;
                    }
                }
            }
        }
        $stmtEmp->close();
    }

    return null;
}

/**
 * Obtiene o sube a Meta Cloud API el Media ID de la imagen de cabecera (usando finfo y CURLOPT_TIMEOUT <= 8s).
 */
function getOrUploadCampaignHeaderMediaId(mysqli $con, array &$camp, string $phone_id, string $token): ?string {
    $existing_id = trim((string)($camp['header_media_id'] ?? ''));
    if ($existing_id !== '') {
        return $existing_id;
    }

    $img_path = resolveCampaignHeaderImagePath($con, $camp);
    if (!$img_path || !file_exists($img_path) || !is_file($img_path)) {
        return null;
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = strtolower(trim((string)$finfo->file($img_path)));
    if (!in_array($mime, ['image/jpeg', 'image/png'], true)) {
        return null;
    }
    $filename = basename($img_path);
    $apiVer = defined('META_API_VERSION') ? META_API_VERSION : 'v23.0';

    $media_url = "https://graph.facebook.com/{$apiVer}/{$phone_id}/media";
    $cfile = new CURLFile($img_path, $mime, $filename);
    $post_media = [
        'messaging_product' => 'whatsapp',
        'type' => $mime,
        'file' => $cfile
    ];

    $ch = curl_init($media_url);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $post_media);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ["Authorization: Bearer {$token}"]);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
    curl_setopt($ch, CURLOPT_TIMEOUT, 8);
    $resp = curl_exec($ch);
    curl_close($ch);

    $data = json_decode((string)$resp, true);
    if (!empty($data['id'])) {
        $media_id = trim((string)$data['id']);
        $camp['header_media_id'] = $media_id;
        $id_camp = intval($camp['id'] ?? 0);
        if ($id_camp > 0) {
            $stmtUpd = $con->prepare('UPDATE campanas_difusion SET header_media_id = ? WHERE id = ?');
            if ($stmtUpd) {
                $stmtUpd->bind_param('si', $media_id, $id_camp);
                @$stmtUpd->execute();
                $stmtUpd->close();
            }
        }
        return $media_id;
    }
    return null;
}

function calcularPrecioFinalUnitarioSede(float $costoBaseMeta, string $tipoTarifa = 'PORCENTAJE', float $valorTarifa = 10.00): float {
    $tipo = strtoupper(trim($tipoTarifa ?: 'PORCENTAJE'));
    if ($tipo === 'FIJA') {
        return round($costoBaseMeta + max(0, $valorTarifa), 4);
    }
    return round($costoBaseMeta * (1 + (max(0, $valorTarifa) / 100)), 4);
}

/**
 * Helper para consultar una campaña completa por ID con mysqli_prepare.
 */
function obtenerCampanaPorId(mysqli $con, int $id_campana): ?array {
    if ($id_campana <= 0) {
        return null;
    }
    $row = null;
    $stmt = $con->prepare('SELECT * FROM campanas_difusion WHERE id = ? LIMIT 1');
    if ($stmt) {
        $stmt->bind_param('i', $id_campana);
        if (@$stmt->execute()) {
            $res = $stmt->get_result();
            if ($res && $res->num_rows > 0) {
                $row = $res->fetch_assoc();
            }
        }
        $stmt->close();
    }
    return $row;
}

/**
 * Calcula en tiempo real el límite diario, la cadencia configurada de la sede y el cupo disponible hoy
 * tanto a nivel de sucursal como de campaña (contabilizando únicamente mensajes realmente enviados:
 * ENVIADO, ENTREGADO, LEIDO, RESPONDIDO; los destinatarios CANCELADO o FALLIDO liberan el cupo diario).
 */
function starfi_compute_sede_and_campaign_daily_quota(mysqli $con, int $id_sede, int $id_campana = 0, int $cuota_campana_raw = 0): array {
    $limite_diario_sede = 250;
    $cadencia_ms = 1000;
    $has_explicit_quota = false;

    $stmtQ = $con->prepare('SELECT limite_diario_mensajes, cadencia_ms FROM campanas_cuotas_sede WHERE id_sede = ? LIMIT 1');
    if ($stmtQ) {
        $stmtQ->bind_param('i', $id_sede);
        if (@$stmtQ->execute()) {
            $resQ = $stmtQ->get_result();
            if ($resQ && ($rq = $resQ->fetch_assoc())) {
                $limite_diario_sede = max(1, intval($rq['limite_diario_mensajes']));
                $cadencia_ms = max(250, intval($rq['cadencia_ms']));
                $has_explicit_quota = true;
            }
        }
        $stmtQ->close();
    }

    if (!$has_explicit_quota && $id_sede > 0) {
        $stmtL = $con->prepare('SELECT limite_solicitudes FROM lineas_whatsapp WHERE id_sede = ? AND estado = \'ACTIVO\' LIMIT 1');
        if ($stmtL) {
            $stmtL->bind_param('i', $id_sede);
            if (@$stmtL->execute()) {
                $resL = $stmtL->get_result();
                if ($resL && ($rl = $resL->fetch_assoc()) && intval($rl['limite_solicitudes'] ?? 0) > 0) {
                    $limite_diario_sede = max(1, intval($rl['limite_solicitudes']));
                }
            }
            $stmtL->close();
        }
    }

    $cuota_campana = $cuota_campana_raw > 0 ? $cuota_campana_raw : $limite_diario_sede;
    $tope_efectivo = min($limite_diario_sede, $cuota_campana);

    $enviados_hoy_sede = 0;
    if ($id_sede > 0) {
        $stmtHs = $con->prepare(
            'SELECT COUNT(*) AS c
             FROM campanas_difusion_destinatarios d
             LEFT JOIN campanas_difusion c ON c.id = d.id_campana
             WHERE (d.id_sede = ? OR (d.id_sede = 0 AND c.id_sede = ?))
               AND d.estado_envio IN (\'ENVIADO\',\'ENTREGADO\',\'LEIDO\',\'RESPONDIDO\')
               AND DATE(d.fecha_envio) = CURDATE()'
        );
        if ($stmtHs) {
            $stmtHs->bind_param('ii', $id_sede, $id_sede);
            if (@$stmtHs->execute()) {
                $rHs = $stmtHs->get_result();
                if ($rHs && ($rh = $rHs->fetch_assoc())) {
                    $enviados_hoy_sede = intval($rh['c']);
                }
            }
            $stmtHs->close();
        }
    }

    $enviados_hoy_camp = 0;
    if ($id_campana > 0) {
        $stmtHc = $con->prepare(
            'SELECT COUNT(*) AS c
             FROM campanas_difusion_destinatarios
             WHERE id_campana = ?
               AND estado_envio IN (\'ENVIADO\',\'ENTREGADO\',\'LEIDO\',\'RESPONDIDO\')
               AND DATE(fecha_envio) = CURDATE()'
        );
        if ($stmtHc) {
            $stmtHc->bind_param('i', $id_campana);
            if (@$stmtHc->execute()) {
                $rHc = $stmtHc->get_result();
                if ($rHc && ($rhc = $rHc->fetch_assoc())) {
                    $enviados_hoy_camp = intval($rhc['c']);
                }
            }
            $stmtHc->close();
        }
    }

    $disponibles_hoy_sede = max(0, $limite_diario_sede - $enviados_hoy_sede);
    $disponibles_hoy_camp = max(0, $tope_efectivo - $enviados_hoy_camp);
    $disponibles_hoy = ($id_campana > 0) ? min($disponibles_hoy_sede, $disponibles_hoy_camp) : $disponibles_hoy_sede;

    return [
        'limite_diario_sede'   => $limite_diario_sede,
        'cadencia_ms'          => $cadencia_ms,
        'cuota_campana'        => $cuota_campana,
        'tope_efectivo'        => $tope_efectivo,
        'enviados_hoy_sede'    => $enviados_hoy_sede,
        'enviados_hoy_camp'    => $enviados_hoy_camp,
        'disponibles_hoy_sede' => $disponibles_hoy_sede,
        'disponibles_hoy_camp' => $disponibles_hoy_camp,
        'disponibles_hoy'      => $disponibles_hoy,
    ];
}

/**
 * Validación en caliente del estado de una campaña justo antes de cada despacho individual
 * (tanto en dispatch_queue_item como en cron_campanas_autopilot.php).
 */
function starfi_check_campaign_hot_dispatch_allowed(mysqli $con, int $id_campana): array {
    if ($id_campana <= 0) {
        return [
            'allowed'   => false,
            'status'    => 'error',
            'code'      => 'CAMPANA_INVALIDA',
            'costo_usd' => 0.0000,
            'message'   => 'ID de campaña inválido.',
        ];
    }

    $row = null;
    $stmt = $con->prepare('SELECT id, id_sede, estado, aprobado_por, motivo_anulacion FROM campanas_difusion WHERE id = ? LIMIT 1');
    if ($stmt) {
        $stmt->bind_param('i', $id_campana);
        if (@$stmt->execute()) {
            $res = $stmt->get_result();
            if ($res && $res->num_rows > 0) {
                $row = $res->fetch_assoc();
            }
        }
        $stmt->close();
    }

    if (!$row) {
        return [
            'allowed'   => false,
            'status'    => 'error',
            'code'      => 'CAMPANA_NO_ENCONTRADA',
            'costo_usd' => 0.0000,
            'message'   => 'No se encontró la campaña solicitada.',
        ];
    }

    $est = strtoupper(trim((string)($row['estado'] ?? '')));

    if ($est === 'PAUSADA_MANUAL') {
        return [
            'allowed'         => false,
            'status'          => 'paused_manual',
            'code'            => 'PAUSADA_MANUAL',
            'paused_campaign' => true,
            'costo_usd'       => 0.0000,
            'estado'          => $est,
            'message'         => 'Envío detenido en caliente: la campaña fue pausada manualmente (PAUSADA_MANUAL). La cola PENDIENTE permanece intacta.',
        ];
    }

    if ($est === 'ANULADA' || $est === 'CANCELADA') {
        $motTxt = trim((string)($row['motivo_anulacion'] ?? ''));
        return [
            'allowed'            => false,
            'status'             => 'cancelled',
            'code'               => 'CAMPANA_ANULADA',
            'cancelled_campaign' => true,
            'costo_usd'          => 0.0000,
            'estado'             => $est,
            'message'            => 'Envío detenido en caliente: la campaña fue anulada (' . $est . ')' . ($motTxt !== '' ? ' — Motivo: ' . $motTxt : '') . '.',
        ];
    }

    if ($est === 'PAUSADA_FALLO_PAGO') {
        return [
            'allowed'         => false,
            'status'          => 'payment_failed',
            'code'            => 'META_PAYMENT_ISSUE_131042',
            'paused_campaign' => true,
            'costo_usd'       => 0.0000,
            'estado'          => $est,
            'message'         => 'Campaña pausada automáticamente por fallo de pago en Meta Cloud API (PAUSADA_FALLO_PAGO). Regularice el método de pago en Meta Business Suite y pulse Reanudar.',
        ];
    }

    if ($est === 'SUSPENDIDA_POR_MORA') {
        return [
            'allowed'   => false,
            'status'    => 'mora_blocked',
            'code'      => 'SUSPENDIDA_POR_MORA',
            'costo_usd' => 0.0000,
            'estado'    => $est,
            'message'   => 'Campaña retenida preventivamente por mora vencida en la sede (SUSPENDIDA_POR_MORA).',
        ];
    }

    if ($est === 'PENDIENTE_APROBACION' || empty($row['aprobado_por'])) {
        return [
            'allowed'   => false,
            'status'    => 'error',
            'code'      => 'PENDIENTE_APROBACION',
            'costo_usd' => 0.0000,
            'estado'    => $est,
            'message'   => 'Esta campaña aún se encuentra PENDIENTE DE APROBACIÓN. Debe ser aprobada antes de iniciar el envío.',
        ];
    }

    if ($est === 'COMPLETADA') {
        return [
            'allowed'   => false,
            'status'    => 'already_completed',
            'code'      => 'CAMPANA_COMPLETADA',
            'costo_usd' => 0.0000,
            'estado'    => $est,
            'message'   => 'Esta campaña ya finalizó su despacho (COMPLETADA).',
        ];
    }

    return [
        'allowed' => true,
        'estado'  => $est,
        'id_sede' => intval($row['id_sede']),
    ];
}

/**
 * [OT Desglosada 3/5] Pausa en caliente una campaña de difusión activa bajo bloqueo pesimista FOR UPDATE:
 * - Cambia estado a PAUSADA_MANUAL.
 * - Revierte cualquier fila en PROCESANDO sin wamid de vuelta a PENDIENTE (costo_usd = 0.0000).
 * - Conserva intacta toda la cola PENDIENTE para reanudar posteriormente.
 * - Registra auditoría completa en registrar_auditoria().
 */
function starfi_pause_active_campaign_tx(
    mysqli $con,
    int $id_campana,
    int $id_usuario,
    bool $es_global,
    int $id_sede_usuario,
    string $motivo_opcional = ''
): array {
    if ($id_campana <= 0) {
        return ['status' => 'error', 'http_code' => 400, 'code' => 'ID_INVALIDO', 'message' => 'ID de campaña inválido.'];
    }

    $ownTx = !(function_exists('starfi_tx_is_active') && starfi_tx_is_active($con));
    if ($ownTx) {
        $con->begin_transaction();
        starfi_tx_set_active($con, true);
    } else {
        @$con->query('SAVEPOINT sp_ot3_pause_camp');
    }

    $rollbackFn = static function () use ($con, $ownTx): void {
        if ($ownTx) {
            @$con->rollback();
            starfi_tx_set_active($con, false);
        } else {
            @$con->query('ROLLBACK TO SAVEPOINT sp_ot3_pause_camp');
        }
    };
    $commitFn = static function () use ($con, $ownTx): void {
        if ($ownTx) {
            $con->commit();
            starfi_tx_set_active($con, false);
        } else {
            @$con->query('RELEASE SAVEPOINT sp_ot3_pause_camp');
        }
    };

    try {
        $camp = null;
        $stmtLock = $con->prepare('SELECT * FROM campanas_difusion WHERE id = ? LIMIT 1 FOR UPDATE');
        if (!$stmtLock) {
            $rollbackFn();
            return ['status' => 'error', 'http_code' => 500, 'code' => 'DB_ERROR', 'message' => 'No fue posible bloquear la campaña para pausa segura.'];
        }
        $stmtLock->bind_param('i', $id_campana);
        if (@$stmtLock->execute()) {
            $resLk = $stmtLock->get_result();
            $camp = ($resLk && $resLk->num_rows > 0) ? $resLk->fetch_assoc() : null;
        }
        $stmtLock->close();

        if (!$camp) {
            $rollbackFn();
            return ['status' => 'error', 'http_code' => 404, 'code' => 'CAMPANA_NO_ENCONTRADA', 'message' => 'Campaña no encontrada.'];
        }

        $id_sede = intval($camp['id_sede']);
        if (!$es_global && ($id_sede_usuario <= 0 || $id_sede !== $id_sede_usuario)) {
            $rollbackFn();
            return ['status' => 'error', 'http_code' => 403, 'code' => 'FORBIDDEN_SEDE', 'message' => 'Acceso denegado: no puede pausar campañas de otra sede.'];
        }

        $estActual = strtoupper(trim((string)($camp['estado'] ?? '')));
        if (in_array($estActual, ['PENDIENTE_APROBACION', 'COMPLETADA', 'ANULADA', 'CANCELADA'], true)) {
            $rollbackFn();
            return [
                'status'    => 'error',
                'http_code' => 409,
                'code'      => 'ESTADO_NO_PAUSABLE',
                'message'   => "No es posible pausar una campaña en estado {$estActual}.",
            ];
        }

        // Revertir destinatarios en PROCESANDO que aún no tengan wamid de vuelta a PENDIENTE (costo $0.0000)
        $revertidos = 0;
        $stmtRev = $con->prepare(
            'UPDATE campanas_difusion_destinatarios
             SET estado_envio = \'PENDIENTE\',
                 costo_usd = 0.0000,
                 fecha_envio = NULL
             WHERE id_campana = ?
               AND estado_envio = \'PROCESANDO\'
               AND (id_mensaje_meta IS NULL OR id_mensaje_meta = \'\')'
        );
        if ($stmtRev) {
            $stmtRev->bind_param('i', $id_campana);
            if (@$stmtRev->execute()) {
                $revertidos = max(0, intval($stmtRev->affected_rows));
            }
            $stmtRev->close();
        }

        $colsCampPause = [];
        $rColsP = @$con->query('SHOW COLUMNS FROM campanas_difusion');
        if ($rColsP) {
            while ($cp = $rColsP->fetch_assoc()) {
                $colsCampPause[$cp['Field']] = true;
            }
        }

        if (isset($colsCampPause['pausado_por']) && isset($colsCampPause['fecha_pausa'])) {
            $stmtUpd = $con->prepare('UPDATE campanas_difusion SET estado = \'PAUSADA_MANUAL\', pausado_por = ?, fecha_pausa = NOW() WHERE id = ?');
            if ($stmtUpd) {
                $stmtUpd->bind_param('ii', $id_usuario, $id_campana);
                @$stmtUpd->execute();
                $stmtUpd->close();
            }
        } else {
            $stmtUpd = $con->prepare('UPDATE campanas_difusion SET estado = \'PAUSADA_MANUAL\' WHERE id = ?');
            if ($stmtUpd) {
                $stmtUpd->bind_param('i', $id_campana);
                @$stmtUpd->execute();
                $stmtUpd->close();
            }
        }

        recalcularMetricasCampana($con, $id_campana);
        $campDespues = obtenerCampanaPorId($con, $id_campana) ?? array_merge($camp, ['estado' => 'PAUSADA_MANUAL']);
        $pendConservados = intval($campDespues['pendientes'] ?? 0);
        $envActuales     = intval($campDespues['enviados'] ?? 0);
        $quotaInfo       = starfi_compute_sede_and_campaign_daily_quota($con, $id_sede, $id_campana, intval($camp['cuota_diaria_programada'] ?? 250));

        $notaClean = trim(preg_replace('/\s+/', ' ', $motivo_opcional));
        registrar_auditoria(
            'campanas',
            'PAUSAR_CAMPANA_ACTIVA',
            "Pausa manual en caliente de campaña #{$id_campana} ({$camp['nombre_campana']}). Pendientes conservados: {$pendConservados}, enviados previos: {$envActuales}" . ($notaClean !== '' ? " — Nota: {$notaClean}" : ''),
            [
                'id_campana' => $id_campana,
                'estado'     => $estActual,
                'pendientes' => intval($camp['pendientes'] ?? 0),
                'enviados'   => intval($camp['enviados'] ?? 0),
            ],
            [
                'id_campana'            => $id_campana,
                'estado'                => 'PAUSADA_MANUAL',
                'pendientes'            => $pendConservados,
                'enviados'              => $envActuales,
                'procesando_revertidos' => $revertidos,
                'nota_operador'         => $notaClean !== '' ? $notaClean : null,
            ],
            $con,
            $id_usuario,
            $id_sede
        );

        $commitFn();

        return [
            'status'                => 'success',
            'id_campana'            => $id_campana,
            'nombre_campana'        => (string)($camp['nombre_campana'] ?? ''),
            'estado_anterior'       => $estActual,
            'nuevo_estado'          => 'PAUSADA_MANUAL',
            'pendientes'            => $pendConservados,
            'enviados'              => $envActuales,
            'procesando_revertidos' => $revertidos,
            'disponibles_hoy_sede'  => $quotaInfo['disponibles_hoy_sede'],
            'message'               => "Campaña \"{$camp['nombre_campana']}\" pausada en caliente (PAUSADA_MANUAL). Se conservaron intactos {$pendConservados} destinatario(s) PENDIENTE.",
        ];
    } catch (Throwable $e) {
        $rollbackFn();
        starfi_log_exception('campanas', 'Excepción en starfi_pause_active_campaign_tx', [
            'id_campana' => $id_campana,
            'error'      => $e->getMessage(),
        ]);
        return ['status' => 'error', 'http_code' => 500, 'code' => 'PAUSE_EXCEPTION', 'message' => 'Error interno al pausar la campaña.'];
    }
}

/**
 * [OT Desglosada 3/5] Reanuda una campaña pausada (PAUSADA_MANUAL, PAUSADA_CUOTA_DIARIA o PAUSADA_FALLO_PAGO)
 * bajo bloqueo pesimista FOR UPDATE, conservando intacta la cola PENDIENTE y calculando el lote exacto
 * según el límite diario disponible y la cadencia de la sede.
 */
function starfi_resume_paused_campaign_tx(
    mysqli $con,
    int $id_campana,
    int $id_usuario,
    bool $es_global,
    int $id_sede_usuario
): array {
    if ($id_campana <= 0) {
        return ['status' => 'error', 'http_code' => 400, 'code' => 'ID_INVALIDO', 'message' => 'ID de campaña inválido.'];
    }

    $ownTx = !(function_exists('starfi_tx_is_active') && starfi_tx_is_active($con));
    if ($ownTx) {
        $con->begin_transaction();
        starfi_tx_set_active($con, true);
    } else {
        @$con->query('SAVEPOINT sp_ot3_resume_camp');
    }

    $rollbackFn = static function () use ($con, $ownTx): void {
        if ($ownTx) {
            @$con->rollback();
            starfi_tx_set_active($con, false);
        } else {
            @$con->query('ROLLBACK TO SAVEPOINT sp_ot3_resume_camp');
        }
    };
    $commitFn = static function () use ($con, $ownTx): void {
        if ($ownTx) {
            $con->commit();
            starfi_tx_set_active($con, false);
        } else {
            @$con->query('RELEASE SAVEPOINT sp_ot3_resume_camp');
        }
    };

    try {
        $camp = null;
        $stmtLock = $con->prepare('SELECT * FROM campanas_difusion WHERE id = ? LIMIT 1 FOR UPDATE');
        if (!$stmtLock) {
            $rollbackFn();
            return ['status' => 'error', 'http_code' => 500, 'code' => 'DB_ERROR', 'message' => 'No fue posible bloquear la campaña para reanudar.'];
        }
        $stmtLock->bind_param('i', $id_campana);
        if (@$stmtLock->execute()) {
            $resLk = $stmtLock->get_result();
            $camp = ($resLk && $resLk->num_rows > 0) ? $resLk->fetch_assoc() : null;
        }
        $stmtLock->close();

        if (!$camp) {
            $rollbackFn();
            return ['status' => 'error', 'http_code' => 404, 'code' => 'CAMPANA_NO_ENCONTRADA', 'message' => 'Campaña no encontrada.'];
        }

        $id_sede = intval($camp['id_sede']);
        if (!$es_global && ($id_sede_usuario <= 0 || $id_sede !== $id_sede_usuario)) {
            $rollbackFn();
            return ['status' => 'error', 'http_code' => 403, 'code' => 'FORBIDDEN_SEDE', 'message' => 'Acceso denegado: no puede reanudar campañas de otra sede.'];
        }

        $estActual = strtoupper(trim((string)($camp['estado'] ?? '')));
        if (in_array($estActual, ['ANULADA', 'CANCELADA', 'COMPLETADA', 'PENDIENTE_APROBACION'], true)) {
            $rollbackFn();
            return [
                'status'    => 'error',
                'http_code' => 409,
                'code'      => 'ESTADO_NO_REANUDABLE',
                'message'   => "No es posible reanudar una campaña en estado {$estActual}.",
            ];
        }

        $guardMora = WabaBillingGuardService::checkSedeCanDispatchPaidWaba($con, $id_sede);
        if (!$guardMora['allowed']) {
            $rollbackFn();
            return [
                'status'            => 'error',
                'http_code'         => 402,
                'code'              => 'SUSPENDIDA_POR_MORA',
                'message'           => $guardMora['message'],
                'deuda_vencida_usd' => $guardMora['deuda_vencida_usd'],
                'ordenes_vencidas'  => $guardMora['ordenes_vencidas'],
            ];
        }

        // Liberar cualquier PROCESANDO huérfano sin wamid de vuelta a PENDIENTE
        $stmtUnstick = $con->prepare(
            'UPDATE campanas_difusion_destinatarios
             SET estado_envio = \'PENDIENTE\',
                 costo_usd = 0.0000,
                 fecha_envio = NULL
             WHERE id_campana = ?
               AND estado_envio = \'PROCESANDO\'
               AND (id_mensaje_meta IS NULL OR id_mensaje_meta = \'\')'
        );
        if ($stmtUnstick) {
            $stmtUnstick->bind_param('i', $id_campana);
            @$stmtUnstick->execute();
            $stmtUnstick->close();
        }

        recalcularMetricasCampana($con, $id_campana);
        $campRefrescada = obtenerCampanaPorId($con, $id_campana) ?? $camp;
        $pendientesTotales = intval($campRefrescada['pendientes'] ?? 0);

        if ($pendientesTotales <= 0) {
            $stmtComp = $con->prepare('UPDATE campanas_difusion SET estado = \'COMPLETADA\', fecha_fin = COALESCE(fecha_fin, NOW()) WHERE id = ?');
            if ($stmtComp) {
                $stmtComp->bind_param('i', $id_campana);
                @$stmtComp->execute();
                $stmtComp->close();
            }
            $commitFn();
            return [
                'status'    => 'error',
                'http_code' => 409,
                'code'      => 'SIN_PENDIENTES',
                'message'   => 'Esta campaña ya no posee destinatarios en estado PENDIENTE.',
            ];
        }

        // Verificar tope de presupuesto si fue configurado
        $presMax = floatval($campRefrescada['presupuesto_max_usd'] ?? 0);
        $costoUnit = floatval($campRefrescada['costo_unitario_usd'] ?? 0);
        $costoReal = floatval($campRefrescada['costo_real_usd'] ?? 0);
        if ($presMax > 0 && ($costoReal + $costoUnit) > ($presMax + 0.0001)) {
            $rollbackFn();
            return [
                'status'    => 'error',
                'http_code' => 409,
                'code'      => 'TOPE_PRESUPUESTO',
                'message'   => 'La campaña alcanzó su presupuesto máximo asignado ($' . number_format($presMax, 2) . ' USD). Amplíe el presupuesto antes de reanudar.',
            ];
        }

        $quotaInfo = starfi_compute_sede_and_campaign_daily_quota(
            $con,
            $id_sede,
            $id_campana,
            intval($campRefrescada['cuota_diaria_programada'] ?? 0)
        );
        $disponibles_hoy = intval($quotaInfo['disponibles_hoy']);
        $cadencia_ms     = intval($quotaInfo['cadencia_ms']);
        $piloto          = intval($campRefrescada['piloto_automatico'] ?? 1) === 1;

        $nuevo_estado = ($disponibles_hoy > 0)
            ? 'APROBADA_EN_PROCESO'
            : ($piloto ? 'PILOTO_AUTOMATICO' : 'EN_COLA_DIARIA');

        if (empty($campRefrescada['aprobado_por'])) {
            $stmtUpd = $con->prepare('UPDATE campanas_difusion SET estado = ?, aprobado_por = ?, fecha_aprobacion = COALESCE(fecha_aprobacion, NOW()) WHERE id = ?');
            if ($stmtUpd) {
                $stmtUpd->bind_param('sii', $nuevo_estado, $id_usuario, $id_campana);
                @$stmtUpd->execute();
                $stmtUpd->close();
            }
        } else {
            $stmtUpd = $con->prepare('UPDATE campanas_difusion SET estado = ? WHERE id = ?');
            if ($stmtUpd) {
                $stmtUpd->bind_param('si', $nuevo_estado, $id_campana);
                @$stmtUpd->execute();
                $stmtUpd->close();
            }
        }

        $cola = [];
        if ($disponibles_hoy > 0) {
            $stmtPend = $con->prepare(
                'SELECT id AS id_destinatario, id_cliente, nombre, telefono, numero_tanda, fecha_programada
                 FROM campanas_difusion_destinatarios
                 WHERE id_campana = ? AND estado_envio = \'PENDIENTE\'
                 ORDER BY numero_tanda ASC, id ASC
                 LIMIT ?'
            );
            if ($stmtPend) {
                $stmtPend->bind_param('ii', $id_campana, $disponibles_hoy);
                if (@$stmtPend->execute()) {
                    $resPend = $stmtPend->get_result();
                    if ($resPend) {
                        while ($rp = $resPend->fetch_assoc()) {
                            $cola[] = $rp;
                        }
                    }
                }
                $stmtPend->close();
            }
        }

        registrar_auditoria(
            'campanas',
            'REANUDAR_CAMPANA_PAUSADA',
            "Reanudación de campaña #{$id_campana} ({$campRefrescada['nombre_campana']}) desde {$estActual} a {$nuevo_estado} (Lote hoy: " . count($cola) . " de {$pendientesTotales} pendientes, cadencia {$cadencia_ms}ms)",
            [
                'id_campana' => $id_campana,
                'estado'     => $estActual,
                'pendientes' => $pendientesTotales,
            ],
            [
                'id_campana'           => $id_campana,
                'estado'               => $nuevo_estado,
                'pendientes_totales'   => $pendientesTotales,
                'lote_despacho_hoy'    => count($cola),
                'disponibles_hoy'      => $disponibles_hoy,
                'limite_diario_sede'   => $quotaInfo['limite_diario_sede'],
                'enviados_hoy_sede'    => $quotaInfo['enviados_hoy_sede'],
                'cadencia_ms'          => $cadencia_ms,
            ],
            $con,
            $id_usuario,
            $id_sede
        );

        $commitFn();

        $msgResume = count($cola) > 0
            ? "Campaña \"{$campRefrescada['nombre_campana']}\" reanudada: despachando tanda disponible de " . count($cola) . " destinatario(s) con cadencia de {$cadencia_ms} ms."
            : "Campaña \"{$campRefrescada['nombre_campana']}\" reactivada en Piloto Automático. El cupo diario de hoy ({$quotaInfo['tope_efectivo']} msgs) ya se completó, por lo que continuará automáticamente en la siguiente jornada.";

        return [
            'status'               => 'success',
            'id_campana'           => $id_campana,
            'nombre_campana'       => (string)($campRefrescada['nombre_campana'] ?? ''),
            'template_language'    => (string)($campRefrescada['template_language'] ?? 'es'),
            'estado_anterior'      => $estActual,
            'nuevo_estado'         => $nuevo_estado,
            'pendientes_totales'   => $pendientesTotales,
            'disponibles_hoy'      => $disponibles_hoy,
            'disponibles_hoy_sede' => $quotaInfo['disponibles_hoy_sede'],
            'limite_diario_sede'   => $quotaInfo['limite_diario_sede'],
            'enviados_hoy_sede'    => $quotaInfo['enviados_hoy_sede'],
            'cadencia_ms'          => $cadencia_ms,
            'cupo_agotado_hoy'     => ($disponibles_hoy <= 0),
            'cola_envio'           => $cola,
            'message'              => $msgResume,
        ];
    } catch (Throwable $e) {
        $rollbackFn();
        starfi_log_exception('campanas', 'Excepción en starfi_resume_paused_campaign_tx', [
            'id_campana' => $id_campana,
            'error'      => $e->getMessage(),
        ]);
        return ['status' => 'error', 'http_code' => 500, 'code' => 'RESUME_EXCEPTION', 'message' => 'Error interno al reanudar la campaña.'];
    }
}

/**
 * [OT Desglosada 3/5] Anula definitivamente una campaña activa o pausada bajo bloqueo pesimista FOR UPDATE:
 * - Exige motivo obligatorio (>= 4 caracteres).
 * - Pasa la campaña a estado ANULADA persistiendo motivo_anulacion, anulado_por y fecha_anulacion.
 * - Actualiza todos los destinatarios en PENDIENTE o PROCESANDO (sin wamid) a CANCELADO con costo_usd = 0.0000.
 * - Recalcula las métricas reales únicamente de lo ya enviado (recalcularMetricasCampana).
 * - Libera la cuota diaria restante de la sede y registra en auditoría (registrar_auditoria).
 */
function starfi_cancel_active_campaign_tx(
    mysqli $con,
    int $id_campana,
    string $motivo_raw,
    int $id_usuario,
    bool $es_global,
    int $id_sede_usuario
): array {
    if ($id_campana <= 0) {
        return ['status' => 'error', 'http_code' => 400, 'code' => 'ID_INVALIDO', 'message' => 'ID de campaña inválido.'];
    }

    $motivo = trim(preg_replace('/\s+/', ' ', $motivo_raw));
    if (mb_strlen($motivo, 'UTF-8') < 4) {
        return [
            'status'    => 'error',
            'http_code' => 400,
            'code'      => 'MOTIVO_OBLIGATORIO',
            'message'   => 'Debe especificar un motivo obligatorio (mínimo 4 caracteres) para anular la campaña de difusión.',
        ];
    }

    $ownTx = !(function_exists('starfi_tx_is_active') && starfi_tx_is_active($con));
    if ($ownTx) {
        $con->begin_transaction();
        starfi_tx_set_active($con, true);
    } else {
        @$con->query('SAVEPOINT sp_ot3_cancel_camp');
    }

    $rollbackFn = static function () use ($con, $ownTx): void {
        if ($ownTx) {
            @$con->rollback();
            starfi_tx_set_active($con, false);
        } else {
            @$con->query('ROLLBACK TO SAVEPOINT sp_ot3_cancel_camp');
        }
    };
    $commitFn = static function () use ($con, $ownTx): void {
        if ($ownTx) {
            $con->commit();
            starfi_tx_set_active($con, false);
        } else {
            @$con->query('RELEASE SAVEPOINT sp_ot3_cancel_camp');
        }
    };

    try {
        $camp = null;
        $stmtLock = $con->prepare('SELECT * FROM campanas_difusion WHERE id = ? LIMIT 1 FOR UPDATE');
        if (!$stmtLock) {
            $rollbackFn();
            return ['status' => 'error', 'http_code' => 500, 'code' => 'DB_ERROR', 'message' => 'No fue posible bloquear la campaña para anulación segura.'];
        }
        $stmtLock->bind_param('i', $id_campana);
        if (@$stmtLock->execute()) {
            $resLk = $stmtLock->get_result();
            $camp = ($resLk && $resLk->num_rows > 0) ? $resLk->fetch_assoc() : null;
        }
        $stmtLock->close();

        if (!$camp) {
            $rollbackFn();
            return ['status' => 'error', 'http_code' => 404, 'code' => 'CAMPANA_NO_ENCONTRADA', 'message' => 'Campaña no encontrada.'];
        }

        $id_sede = intval($camp['id_sede']);
        if (!$es_global && ($id_sede_usuario <= 0 || $id_sede !== $id_sede_usuario)) {
            $rollbackFn();
            return ['status' => 'error', 'http_code' => 403, 'code' => 'FORBIDDEN_SEDE', 'message' => 'Acceso denegado: no puede anular campañas de otra sede.'];
        }

        $estActual = strtoupper(trim((string)($camp['estado'] ?? '')));
        if (in_array($estActual, ['ANULADA', 'CANCELADA', 'COMPLETADA'], true)) {
            $rollbackFn();
            return [
                'status'    => 'error',
                'http_code' => 409,
                'code'      => 'ESTADO_NO_ANULABLE',
                'message'   => "No es posible anular una campaña que ya se encuentra en estado {$estActual}.",
            ];
        }

        // Bloquear filas PENDIENTE / PROCESANDO sin wamid para evitar condición de carrera con trabajadores activos
        $stmtLockDest = $con->prepare(
            'SELECT id FROM campanas_difusion_destinatarios
             WHERE id_campana = ?
               AND estado_envio IN (\'PENDIENTE\', \'PROCESANDO\')
               AND (id_mensaje_meta IS NULL OR id_mensaje_meta = \'\')
             FOR UPDATE'
        );
        if ($stmtLockDest) {
            $stmtLockDest->bind_param('i', $id_campana);
            @$stmtLockDest->execute();
            $stmtLockDest->store_result();
            $stmtLockDest->close();
        }

        $detalleCancelacion = 'Anulada manualmente: ' . mb_substr($motivo, 0, 220, 'UTF-8');
        $canceladosCount = 0;
        $stmtCancelDest = $con->prepare(
            'UPDATE campanas_difusion_destinatarios
             SET estado_envio = \'CANCELADO\',
                 costo_usd = 0.0000,
                 error_detalle = ?
             WHERE id_campana = ?
               AND estado_envio IN (\'PENDIENTE\', \'PROCESANDO\')
               AND (id_mensaje_meta IS NULL OR id_mensaje_meta = \'\')'
        );
        if ($stmtCancelDest) {
            $stmtCancelDest->bind_param('si', $detalleCancelacion, $id_campana);
            if (@$stmtCancelDest->execute()) {
                $canceladosCount = max(0, intval($stmtCancelDest->affected_rows));
            }
            $stmtCancelDest->close();
        }

        // Recalcular métricas reales de lo ya enviado (enviados, entregados, leidos, respondidos, fallidos, cancelados, costo_real_usd)
        recalcularMetricasCampana($con, $id_campana);

        $colsCampAnul = [];
        $rColsA = @$con->query('SHOW COLUMNS FROM campanas_difusion');
        if ($rColsA) {
            while ($ca = $rColsA->fetch_assoc()) {
                $colsCampAnul[$ca['Field']] = true;
            }
        }

        $dripZeroSql = isset($colsCampAnul['drip_activo']) ? ",\n                     drip_activo = 0" : '';
        if (isset($colsCampAnul['motivo_anulacion']) && isset($colsCampAnul['anulado_por']) && isset($colsCampAnul['fecha_anulacion'])) {
            $stmtUpdCamp = $con->prepare(
                'UPDATE campanas_difusion
                 SET estado = \'ANULADA\',
                     motivo_anulacion = ?,
                     anulado_por = ?,
                     fecha_anulacion = NOW(),
                     fecha_fin = NOW(),
                     pendientes = 0,
                     piloto_automatico = 0' . $dripZeroSql . '
                 WHERE id = ?'
            );
            if ($stmtUpdCamp) {
                $stmtUpdCamp->bind_param('sii', $motivo, $id_usuario, $id_campana);
                @$stmtUpdCamp->execute();
                $stmtUpdCamp->close();
            }
        } else {
            $stmtUpdCamp = $con->prepare(
                'UPDATE campanas_difusion
                 SET estado = \'ANULADA\',
                     fecha_fin = NOW(),
                     pendientes = 0,
                     piloto_automatico = 0' . $dripZeroSql . '
                 WHERE id = ?'
            );
            if ($stmtUpdCamp) {
                $stmtUpdCamp->bind_param('i', $id_campana);
                @$stmtUpdCamp->execute();
                $stmtUpdCamp->close();
            }
        }

        $campFinal = obtenerCampanaPorId($con, $id_campana) ?? array_merge($camp, ['estado' => 'ANULADA', 'pendientes' => 0]);
        $quotaPost = starfi_compute_sede_and_campaign_daily_quota(
            $con,
            $id_sede,
            $id_campana,
            intval($camp['cuota_diaria_programada'] ?? 250)
        );

        $enviadosReales = intval($campFinal['enviados'] ?? 0);
        $costoRealFinal = round(floatval($campFinal['costo_real_usd'] ?? 0), 4);

        registrar_auditoria(
            'campanas',
            'ANULAR_CAMPANA_ACTIVA',
            "Anulación definitiva de campaña #{$id_campana} ({$camp['nombre_campana']}). Motivo: {$motivo}. Destinatarios cancelados a \$0.0000: {$canceladosCount}. Enviados reales conservados: {$enviadosReales} (\$" . number_format($costoRealFinal, 4, '.', '') . " USD). Cuota diaria libre en sede: {$quotaPost['disponibles_hoy_sede']}/{$quotaPost['limite_diario_sede']}.",
            [
                'id_campana'     => $id_campana,
                'estado'         => $estActual,
                'pendientes'     => intval($camp['pendientes'] ?? 0),
                'enviados'       => intval($camp['enviados'] ?? 0),
                'costo_real_usd' => round(floatval($camp['costo_real_usd'] ?? 0), 4),
            ],
            [
                'id_campana'                   => $id_campana,
                'estado'                       => 'ANULADA',
                'motivo_anulacion'             => $motivo,
                'anulado_por'                  => $id_usuario,
                'destinatarios_cancelados'     => $canceladosCount,
                'pendientes'                   => 0,
                'enviados_reales'              => $enviadosReales,
                'costo_real_usd'               => $costoRealFinal,
                'cuota_diaria_disponible_sede' => $quotaPost['disponibles_hoy_sede'],
                'limite_diario_sede'           => $quotaPost['limite_diario_sede'],
            ],
            $con,
            $id_usuario,
            $id_sede
        );

        $commitFn();

        return [
            'status'                       => 'success',
            'id_campana'                   => $id_campana,
            'nombre_campana'               => (string)($camp['nombre_campana'] ?? ''),
            'estado_anterior'              => $estActual,
            'nuevo_estado'                 => 'ANULADA',
            'motivo_anulacion'             => $motivo,
            'destinatarios_cancelados'     => $canceladosCount,
            'pendientes'                   => 0,
            'enviados_reales'              => $enviadosReales,
            'costo_real_usd'               => $costoRealFinal,
            'cuota_diaria_disponible_sede' => $quotaPost['disponibles_hoy_sede'],
            'limite_diario_sede'           => $quotaPost['limite_diario_sede'],
            'enviados_hoy_sede'            => $quotaPost['enviados_hoy_sede'],
            'message'                      => "Campaña \"{$camp['nombre_campana']}\" anulada correctamente. {$canceladosCount} destinatario(s) pasaron a CANCELADO (\$0.0000 USD) y la sede conserva {$quotaPost['disponibles_hoy_sede']} mensajes disponibles hoy.",
        ];
    } catch (Throwable $e) {
        $rollbackFn();
        starfi_log_exception('campanas', 'Excepción en starfi_cancel_active_campaign_tx', [
            'id_campana' => $id_campana,
            'error'      => $e->getMessage(),
        ]);
        return ['status' => 'error', 'http_code' => 500, 'code' => 'CANCEL_EXCEPTION', 'message' => 'Error interno al anular la campaña.'];
    }
}

/**
 * [T2 · QA-BUG-CAMP3-02] Finaliza de forma atómica un destinatario en vuelo cuyo cURL obtuvo HTTP 2xx + wamid real,
 * incluso si mientras el cURL estaba en vuelo el operador pausó (PAUSADA_MANUAL) o anuló (ANULADA) la campaña:
 * - Registra el wamid real cobrado por Meta (WHERE id = ? AND id_campana = ? AND sin wamid previo).
 * - Recalcula métricas reales y preserva intacto el estado PAUSADA_MANUAL o ANULADA (con pendientes = 0).
 */
function starfi_finalize_inflight_recipient_success(
    mysqli $con,
    int $id_campana,
    int $id_destinatario,
    int $id_cliente,
    int $id_conversacion,
    string $telefono_limpio,
    string $wamid,
    float $costo_unit
): array {
    $updated = false;
    $stmtUpdDestOk = $con->prepare(
        'UPDATE campanas_difusion_destinatarios
         SET id_cliente = ?,
             id_conversacion = ?,
             telefono = ?,
             id_mensaje_meta = ?,
             estado_envio = \'ENVIADO\',
             costo_usd = ?,
             fecha_envio = NOW(),
             error_detalle = NULL
         WHERE id = ?
           AND id_campana = ?
           AND (id_mensaje_meta IS NULL OR id_mensaje_meta = \'\')'
    );
    if ($stmtUpdDestOk) {
        $stmtUpdDestOk->bind_param('iissdii', $id_cliente, $id_conversacion, $telefono_limpio, $wamid, $costo_unit, $id_destinatario, $id_campana);
        if (@$stmtUpdDestOk->execute()) {
            $updated = ($stmtUpdDestOk->affected_rows > 0);
        }
        $stmtUpdDestOk->close();
    }

    recalcularMetricasCampana($con, $id_campana);

    $estNow = '';
    $stmtEst = $con->prepare('SELECT estado FROM campanas_difusion WHERE id = ? LIMIT 1');
    if ($stmtEst) {
        $stmtEst->bind_param('i', $id_campana);
        if (@$stmtEst->execute()) {
            $rEst = $stmtEst->get_result();
            if ($rEst && ($rwE = $rEst->fetch_assoc())) {
                $estNow = strtoupper(trim((string)($rwE['estado'] ?? '')));
            }
        }
        $stmtEst->close();
    }

    if (in_array($estNow, ['ANULADA', 'CANCELADA'], true)) {
        $stmtZeroPend = $con->prepare('UPDATE campanas_difusion SET pendientes = 0 WHERE id = ? AND estado IN (\'ANULADA\', \'CANCELADA\')');
        if ($stmtZeroPend) {
            $stmtZeroPend->bind_param('i', $id_campana);
            @$stmtZeroPend->execute();
            $stmtZeroPend->close();
        }
    }

    return [
        'updated'         => $updated,
        'campaign_estado' => $estNow,
    ];
}

/**
 * [T2 · QA-BUG-CAMP3-02] Finaliza sin condición de carrera (*In-Flight Overwrite*) un destinatario cuyo cURL falló o no obtuvo wamid:
 * - Restringe el UPDATE estrictamente a `WHERE id = ? AND id_campana = ? AND estado_envio = 'PROCESANDO'`.
 * - Si `affected_rows === 0` (porque `cancel_active_campaign` ya pasó la fila a `CANCELADO` o `pause_active_campaign` la revirtió a `PENDIENTE`),
 *   NO sobrescribe `estado_envio` ni `error_detalle`, recalcula métricas preservando `PAUSADA_MANUAL`/`ANULADA` y retorna la respuesta en caliente.
 */
function starfi_finalize_inflight_recipient_failure(
    mysqli $con,
    int $id_campana,
    int $id_destinatario,
    string $estado_fallo,
    string $err_full
): array {
    $affected = 0;
    $stmtUpdErr = $con->prepare(
        'UPDATE campanas_difusion_destinatarios
         SET estado_envio = ?,
             costo_usd = 0.0000,
             error_detalle = ?,
             fecha_envio = NOW()
         WHERE id = ?
           AND id_campana = ?
           AND estado_envio = \'PROCESANDO\''
    );
    if ($stmtUpdErr) {
        $stmtUpdErr->bind_param('ssii', $estado_fallo, $err_full, $id_destinatario, $id_campana);
        if (@$stmtUpdErr->execute()) {
            $affected = max(0, intval($stmtUpdErr->affected_rows));
        }
        $stmtUpdErr->close();
    }

    if ($affected === 0) {
        recalcularMetricasCampana($con, $id_campana);
        $stmtZeroPend = $con->prepare('UPDATE campanas_difusion SET pendientes = 0 WHERE id = ? AND estado IN (\'ANULADA\', \'CANCELADA\')');
        if ($stmtZeroPend) {
            $stmtZeroPend->bind_param('i', $id_campana);
            @$stmtZeroPend->execute();
            $stmtZeroPend->close();
        }
        $hot = starfi_check_campaign_hot_dispatch_allowed($con, $id_campana);
        if (!empty($hot['allowed'])) {
            $hot = [
                'allowed'   => false,
                'status'    => 'already_processed',
                'skipped'   => true,
                'costo_usd' => 0.0000,
                'message'   => 'El destinatario en vuelo fue actualizado concurrentemente por una pausa o anulación.',
            ];
        }
        return [
            'updated'         => false,
            'hot_interrupted' => true,
            'hot_response'    => $hot,
        ];
    }

    actualizarContadoresRapidosCampana($con, $id_campana);
    $stmtZeroPend2 = $con->prepare('UPDATE campanas_difusion SET pendientes = 0 WHERE id = ? AND estado IN (\'ANULADA\', \'CANCELADA\')');
    if ($stmtZeroPend2) {
        $stmtZeroPend2->bind_param('i', $id_campana);
        @$stmtZeroPend2->execute();
        $stmtZeroPend2->close();
    }

    return [
        'updated'         => true,
        'hot_interrupted' => false,
        'hot_response'    => null,
    ];
}

/**
 * [T3 · QA-BUG-CAMP3-03] Rechaza bajo bloqueo FOR UPDATE únicamente campañas en estado PENDIENTE_APROBACION,
 * pasando sus destinatarios PENDIENTE a CANCELADO ($0.0000 USD) e impidiendo anular campañas activas/pausadas sin motivo obligatorio.
 */
function starfi_reject_pending_campaign_tx(
    mysqli $con,
    int $id_campana,
    int $id_usuario,
    bool $es_global,
    int $id_sede_usuario
): array {
    if ($id_campana <= 0) {
        return ['status' => 'error', 'http_code' => 400, 'code' => 'ID_INVALIDO', 'message' => 'ID de campaña inválido.'];
    }

    $ownTx = !(function_exists('starfi_tx_is_active') && starfi_tx_is_active($con));
    if ($ownTx) {
        $con->begin_transaction();
        starfi_tx_set_active($con, true);
    } else {
        @$con->query('SAVEPOINT sp_ot3_reject_camp');
    }

    $rollbackFn = static function () use ($con, $ownTx): void {
        if ($ownTx) {
            @$con->rollback();
            starfi_tx_set_active($con, false);
        } else {
            @$con->query('ROLLBACK TO SAVEPOINT sp_ot3_reject_camp');
        }
    };
    $commitFn = static function () use ($con, $ownTx): void {
        if ($ownTx) {
            $con->commit();
            starfi_tx_set_active($con, false);
        } else {
            @$con->query('RELEASE SAVEPOINT sp_ot3_reject_camp');
        }
    };

    try {
        $camp = null;
        $stmtLock = $con->prepare('SELECT * FROM campanas_difusion WHERE id = ? LIMIT 1 FOR UPDATE');
        if (!$stmtLock) {
            $rollbackFn();
            return ['status' => 'error', 'http_code' => 500, 'code' => 'DB_ERROR', 'message' => 'Error bloqueando campaña para rechazo seguro.'];
        }
        $stmtLock->bind_param('i', $id_campana);
        if (@$stmtLock->execute()) {
            $resLk = $stmtLock->get_result();
            $camp = ($resLk && $resLk->num_rows > 0) ? $resLk->fetch_assoc() : null;
        }
        $stmtLock->close();

        if (!$camp) {
            $rollbackFn();
            return ['status' => 'error', 'http_code' => 404, 'code' => 'CAMPANA_NO_ENCONTRADA', 'message' => 'Campaña no encontrada.'];
        }

        $id_sede = intval($camp['id_sede']);
        if (!$es_global && ($id_sede_usuario <= 0 || $id_sede !== $id_sede_usuario)) {
            $rollbackFn();
            return ['status' => 'error', 'http_code' => 403, 'code' => 'FORBIDDEN_SEDE', 'message' => 'Acceso denegado a campaña de otra sede.'];
        }

        $estActual = strtoupper(trim((string)($camp['estado'] ?? '')));
        if ($estActual !== 'PENDIENTE_APROBACION') {
            $rollbackFn();
            return [
                'status'    => 'error',
                'http_code' => 409,
                'code'      => 'ESTADO_NO_RECHAZABLE',
                'message'   => "Solo las campañas en PENDIENTE_APROBACION pueden rechazarse directamente. Para campañas en estado {$estActual} utilice Anular (cancel_active_campaign) con motivo obligatorio.",
            ];
        }

        $detCancel = 'Campaña rechazada antes de aprobación';
        $canceladosCount = 0;
        $stmtCanc = $con->prepare(
            'UPDATE campanas_difusion_destinatarios
             SET estado_envio = \'CANCELADO\',
                 costo_usd = 0.0000,
                 error_detalle = ?
             WHERE id_campana = ?
               AND estado_envio IN (\'PENDIENTE\', \'PROCESANDO\')
               AND (id_mensaje_meta IS NULL OR id_mensaje_meta = \'\')'
        );
        if ($stmtCanc) {
            $stmtCanc->bind_param('si', $detCancel, $id_campana);
            if (@$stmtCanc->execute()) {
                $canceladosCount = max(0, intval($stmtCanc->affected_rows));
            }
            $stmtCanc->close();
        }

        recalcularMetricasCampana($con, $id_campana);

        $colsRej = [];
        $rCr = @$con->query('SHOW COLUMNS FROM campanas_difusion');
        if ($rCr) {
            while ($cr = $rCr->fetch_assoc()) {
                $colsRej[$cr['Field']] = true;
            }
        }
        $dripZeroSql = isset($colsRej['drip_activo']) ? ', drip_activo = 0' : '';
        $stmtRej = $con->prepare('UPDATE campanas_difusion SET estado = \'CANCELADA\', pendientes = 0, piloto_automatico = 0' . $dripZeroSql . ', fecha_fin = NOW() WHERE id = ?');
        if ($stmtRej) {
            $stmtRej->bind_param('i', $id_campana);
            @$stmtRej->execute();
            $stmtRej->close();
        }

        $campNue = obtenerCampanaPorId($con, $id_campana) ?? array_merge($camp, ['estado' => 'CANCELADA', 'pendientes' => 0]);
        registrar_auditoria(
            'campanas',
            'CANCELAR_CAMPANA',
            "Rechazo de campaña pendiente #{$id_campana}: {$camp['nombre_campana']} ({$canceladosCount} destinatarios pasados a CANCELADO a \$0.0000 USD)",
            $camp,
            $campNue,
            $con,
            $id_usuario,
            $id_sede
        );

        $commitFn();
        return [
            'status'                   => 'success',
            'id_campana'               => $id_campana,
            'nuevo_estado'             => 'CANCELADA',
            'destinatarios_cancelados' => $canceladosCount,
            'pendientes'               => 0,
            'message'                  => 'Campaña pendiente rechazada correctamente.',
        ];
    } catch (Throwable $e) {
        $rollbackFn();
        starfi_log_exception('campanas', 'Excepción en starfi_reject_pending_campaign_tx', ['id_campana' => $id_campana, 'error' => $e->getMessage()]);
        return ['status' => 'error', 'http_code' => 500, 'code' => 'REJECT_EXCEPTION', 'message' => 'Error interno al rechazar la campaña.'];
    }
}

/**
 * [T3 · QA-BUG-CAMP3-03] Elimina físicamente una campaña bajo bloqueo FOR UPDATE ÚNICAMENTE cuando sigue en
 * PENDIENTE_APROBACION (o BORRADOR) y posee 0 envíos reales / 0 wamid / $0.0000 de costo real,
 * impidiendo destruir trazabilidad contable WABA o reiniciar enviados_hoy_sede.
 */
function starfi_delete_campaign_tx(
    mysqli $con,
    int $id_campana,
    int $id_usuario,
    bool $es_global,
    int $id_sede_usuario
): array {
    if ($id_campana <= 0) {
        return ['status' => 'error', 'http_code' => 400, 'code' => 'ID_INVALIDO', 'message' => 'ID de campaña inválido.'];
    }

    $ownTx = !(function_exists('starfi_tx_is_active') && starfi_tx_is_active($con));
    if ($ownTx) {
        $con->begin_transaction();
        starfi_tx_set_active($con, true);
    } else {
        @$con->query('SAVEPOINT sp_ot3_delete_camp');
    }

    $rollbackFn = static function () use ($con, $ownTx): void {
        if ($ownTx) {
            @$con->rollback();
            starfi_tx_set_active($con, false);
        } else {
            @$con->query('ROLLBACK TO SAVEPOINT sp_ot3_delete_camp');
        }
    };
    $commitFn = static function () use ($con, $ownTx): void {
        if ($ownTx) {
            $con->commit();
            starfi_tx_set_active($con, false);
        } else {
            @$con->query('RELEASE SAVEPOINT sp_ot3_delete_camp');
        }
    };

    try {
        $camp = null;
        $stmtLock = $con->prepare('SELECT * FROM campanas_difusion WHERE id = ? LIMIT 1 FOR UPDATE');
        if (!$stmtLock) {
            $rollbackFn();
            return ['status' => 'error', 'http_code' => 500, 'code' => 'DB_ERROR', 'message' => 'Error bloqueando campaña para eliminación segura.'];
        }
        $stmtLock->bind_param('i', $id_campana);
        if (@$stmtLock->execute()) {
            $resLk = $stmtLock->get_result();
            $camp = ($resLk && $resLk->num_rows > 0) ? $resLk->fetch_assoc() : null;
        }
        $stmtLock->close();

        if (!$camp) {
            $rollbackFn();
            return ['status' => 'error', 'http_code' => 404, 'code' => 'CAMPANA_NO_ENCONTRADA', 'message' => 'Campaña no encontrada.'];
        }

        $id_sede = intval($camp['id_sede']);
        if (!$es_global && ($id_sede_usuario <= 0 || $id_sede !== $id_sede_usuario)) {
            $rollbackFn();
            return ['status' => 'error', 'http_code' => 403, 'code' => 'FORBIDDEN_SEDE', 'message' => 'Acceso denegado a campaña de otra sede.'];
        }

        $estActual = strtoupper(trim((string)($camp['estado'] ?? '')));
        $cntInmutables = 0;
        $stmtChkInm = $con->prepare(
            'SELECT COUNT(*) AS c
             FROM campanas_difusion_destinatarios
             WHERE id_campana = ?
               AND (
                   (id_mensaje_meta IS NOT NULL AND id_mensaje_meta != \'\')
                   OR estado_envio IN (\'ENVIADO\', \'ENTREGADO\', \'LEIDO\', \'RESPONDIDO\')
                   OR costo_usd > 0
               )
             FOR UPDATE'
        );
        if ($stmtChkInm) {
            $stmtChkInm->bind_param('i', $id_campana);
            if (@$stmtChkInm->execute()) {
                $rInm = $stmtChkInm->get_result();
                if ($rInm && ($rwInm = $rInm->fetch_assoc())) {
                    $cntInmutables = intval($rwInm['c']);
                }
            }
            $stmtChkInm->close();
        }

        if (
            !in_array($estActual, ['PENDIENTE_APROBACION', 'BORRADOR'], true)
            || $cntInmutables > 0
            || intval($camp['enviados'] ?? 0) > 0
            || floatval($camp['costo_real_usd'] ?? 0) > 0.00001
        ) {
            $rollbackFn();
            return [
                'status'    => 'error',
                'http_code' => 409,
                'code'      => 'CAMPANA_CON_HISTORIAL_INMUTABLE',
                'message'   => "No se permite eliminar físicamente una campaña en estado {$estActual} o con historial despachado, para preservar la contabilidad WABA y el límite diario Anti-Bloqueo de la sede.",
            ];
        }

        $stmtDelDest = $con->prepare('DELETE FROM campanas_difusion_destinatarios WHERE id_campana = ?');
        if ($stmtDelDest) {
            $stmtDelDest->bind_param('i', $id_campana);
            @$stmtDelDest->execute();
            $stmtDelDest->close();
        }
        $stmtDelCamp = $con->prepare('DELETE FROM campanas_difusion WHERE id = ?');
        if ($stmtDelCamp) {
            $stmtDelCamp->bind_param('i', $id_campana);
            @$stmtDelCamp->execute();
            $stmtDelCamp->close();
        }

        registrar_auditoria(
            'campanas',
            'ELIMINAR_CAMPANA',
            "Eliminación de campaña sin despacho previo #{$id_campana}: {$camp['nombre_campana']}",
            $camp,
            null,
            $con,
            $id_usuario,
            $id_sede
        );

        $commitFn();
        return ['status' => 'success', 'id_campana' => $id_campana, 'message' => 'Campaña eliminada correctamente.'];
    } catch (Throwable $e) {
        $rollbackFn();
        starfi_log_exception('campanas', 'Excepción en starfi_delete_campaign_tx', ['id_campana' => $id_campana, 'error' => $e->getMessage()]);
        return ['status' => 'error', 'http_code' => 500, 'code' => 'DELETE_EXCEPTION', 'message' => 'Error interno al eliminar la campaña.'];
    }
}

if (defined('CAMPANAS_LIB_ONLY')) {
    return;
}

$action = $_POST['action'] ?? $_GET['action'] ?? '';
$apiVerGlobal = defined('META_API_VERSION') ? META_API_VERSION : 'v23.0';

switch ($action) {

    // =========================================================================
    // 1. OBTENER ECOSISTEMA COMPLETO (SEDES, LÍNEAS, CUOTA DIARIA, CONTACTOS, CAMPAÑAS, KPIs)
    // =========================================================================
    case 'get_ecosystem_data':
        $filtro_sede = intval($_GET['id_sede'] ?? $_POST['id_sede'] ?? $_REQUEST['id_sede'] ?? 0);
        if (!$es_global && $id_sede_usuario > 0) {
            $filtro_sede = $id_sede_usuario;
        }

        $inicio_hoy = date('Y-m-d 00:00:00');
        $fin_hoy = date('Y-m-d 23:59:59');

        if (!$es_global && $id_sede_usuario > 0) {
            $sql_sedes = 'SELECT s.id, s.nombre_sede, s.ciudad, s.bot_activo, s.estado AS estado_sede,
                                 l.id AS id_linea, l.descripcion AS descripcion_linea, l.numero_telefono, l.meta_app_id, l.id_negocio, l.meta_token, l.estado AS estado_linea, l.limite_solicitudes,
                                 IFNULL(q.limite_diario_mensajes, IFNULL(l.limite_solicitudes, 250)) AS limite_diario_mensajes,
                                 IFNULL(q.cadencia_ms, 1000) AS cadencia_ms,
                                 IFNULL(q.costo_marketing_usd, 0.0700) AS costo_marketing_base_usd,
                                 IFNULL(q.costo_utility_usd, 0.0150) AS costo_utility_base_usd,
                                 IFNULL(wt.tipo_tarifa, \'PORCENTAJE\') AS waba_tipo_tarifa,
                                 IFNULL(wt.valor, 10.00) AS waba_valor_tarifa,
                                 IFNULL(dh.enviados_hoy, 0) AS enviados_hoy,
                                 IFNULL(dh.gasto_hoy_usd, 0) AS gasto_hoy_usd
                          FROM sedes s
                          LEFT JOIN lineas_whatsapp l ON l.id_sede = s.id AND l.estado = \'ACTIVO\'
                          LEFT JOIN campanas_cuotas_sede q ON q.id_sede = s.id
                          LEFT JOIN waba_tarifas_sede wt ON wt.id_sede = s.id
                          LEFT JOIN (
                              SELECT id_sede,
                                     COUNT(*) AS enviados_hoy,
                                     IFNULL(SUM(costo_usd), 0) AS gasto_hoy_usd
                              FROM campanas_difusion_destinatarios
                              WHERE fecha_envio >= ? AND fecha_envio <= ?
                                AND estado_envio IN (\'ENVIADO\',\'ENTREGADO\',\'LEIDO\',\'RESPONDIDO\')
                              GROUP BY id_sede
                          ) dh ON dh.id_sede = s.id
                          WHERE s.id = ?
                          ORDER BY (l.id IS NULL) ASC, s.nombre_sede ASC';
            $stmtSedes = $con->prepare($sql_sedes);
            if ($stmtSedes) {
                $stmtSedes->bind_param('ssi', $inicio_hoy, $fin_hoy, $id_sede_usuario);
            }
        } else {
            $sql_sedes = 'SELECT s.id, s.nombre_sede, s.ciudad, s.bot_activo, s.estado AS estado_sede,
                                 l.id AS id_linea, l.descripcion AS descripcion_linea, l.numero_telefono, l.meta_app_id, l.id_negocio, l.meta_token, l.estado AS estado_linea, l.limite_solicitudes,
                                 IFNULL(q.limite_diario_mensajes, IFNULL(l.limite_solicitudes, 250)) AS limite_diario_mensajes,
                                 IFNULL(q.cadencia_ms, 1000) AS cadencia_ms,
                                 IFNULL(q.costo_marketing_usd, 0.0700) AS costo_marketing_base_usd,
                                 IFNULL(q.costo_utility_usd, 0.0150) AS costo_utility_base_usd,
                                 IFNULL(wt.tipo_tarifa, \'PORCENTAJE\') AS waba_tipo_tarifa,
                                 IFNULL(wt.valor, 10.00) AS waba_valor_tarifa,
                                 IFNULL(dh.enviados_hoy, 0) AS enviados_hoy,
                                 IFNULL(dh.gasto_hoy_usd, 0) AS gasto_hoy_usd
                          FROM sedes s
                          LEFT JOIN lineas_whatsapp l ON l.id_sede = s.id AND l.estado = \'ACTIVO\'
                          LEFT JOIN campanas_cuotas_sede q ON q.id_sede = s.id
                          LEFT JOIN waba_tarifas_sede wt ON wt.id_sede = s.id
                          LEFT JOIN (
                              SELECT id_sede,
                                     COUNT(*) AS enviados_hoy,
                                     IFNULL(SUM(costo_usd), 0) AS gasto_hoy_usd
                              FROM campanas_difusion_destinatarios
                              WHERE fecha_envio >= ? AND fecha_envio <= ?
                                AND estado_envio IN (\'ENVIADO\',\'ENTREGADO\',\'LEIDO\',\'RESPONDIDO\')
                              GROUP BY id_sede
                          ) dh ON dh.id_sede = s.id
                          ORDER BY (l.id IS NULL) ASC, s.nombre_sede ASC';
            $stmtSedes = $con->prepare($sql_sedes);
            if ($stmtSedes) {
                $stmtSedes->bind_param('ss', $inicio_hoy, $fin_hoy);
            }
        }

        $sedes = [];
        if ($stmtSedes) {
            if (@$stmtSedes->execute()) {
                $res_sedes = $stmtSedes->get_result();
                if ($res_sedes) {
                    while ($row = $res_sedes->fetch_assoc()) {
                        $lim = max(1, intval($row['limite_diario_mensajes']));
                        $hoy = intval($row['enviados_hoy']);
                        $disp = max(0, $lim - $hoy);
                        $pct = min(100, round(($hoy / $lim) * 100, 1));
                        $token_efectivo = starfi_resolve_meta_oauth_token($row['meta_token'] ?? '');

                        $base_mkt = floatval($row['costo_marketing_base_usd']);
                        $base_util = floatval($row['costo_utility_base_usd']);
                        $waba_tipo = $row['waba_tipo_tarifa'] ?: 'PORCENTAJE';
                        $waba_val = floatval($row['waba_valor_tarifa'] ?? 10.00);

                        $precio_final_mkt = calcularPrecioFinalUnitarioSede($base_mkt, $waba_tipo, $waba_val);
                        $precio_final_util = calcularPrecioFinalUnitarioSede($base_util, $waba_tipo, $waba_val);

                        $sede_item = [
                            'id' => intval($row['id']),
                            'nombre_sede' => $row['nombre_sede'],
                            'ciudad' => $row['ciudad'] ?? '',
                            'bot_activo' => intval($row['bot_activo'] ?? 0) === 1,
                            'id_linea' => intval($row['id_linea'] ?? 0),
                            'descripcion_linea' => $row['descripcion_linea'] ?? '',
                            'numero_telefono' => !empty($row['numero_telefono']) ? $row['numero_telefono'] : 'Sin número asignado',
                            'tiene_linea_activa' => (!empty($row['id_linea']) && !empty($row['meta_app_id']) && $token_efectivo !== '' && $token_efectivo !== 'temp_token'),
                            'tiene_waba' => !empty($row['id_negocio']),
                            'limite_diario_mensajes' => $lim,
                            'cadencia_ms' => intval($row['cadencia_ms']),
                            'costo_marketing_usd' => $precio_final_mkt,
                            'costo_utility_usd' => $precio_final_util,
                            'enviados_hoy' => $hoy,
                            'disponibles_hoy' => $disp,
                            'porcentaje_cuota_hoy' => $pct,
                            'gasto_hoy_usd' => round(floatval($row['gasto_hoy_usd']), 4)
                        ];
                        if ($es_global) {
                            $sede_item['costo_marketing_base_usd'] = $base_mkt;
                            $sede_item['costo_utility_base_usd'] = $base_util;
                        }
                        $sedes[] = $sede_item;
                    }
                }
            }
            $stmtSedes->close();
        }

        if (!$es_global && $id_sede_usuario > 0) {
            $filtro_sede = $id_sede_usuario;
        }

        $contactos = [];
        $etiquetas = [];
        $campanas = [];
        $kpis = [
            'total_campanas' => 0,
            'total_destinatarios' => 0,
            'total_pendientes' => 0,
            'total_enviados' => 0,
            'total_entregados' => 0,
            'total_leidos' => 0,
            'total_respondidos' => 0,
            'total_fallidos' => 0,
            'costo_total_usd' => 0.0,
            'tasa_entrega_pct' => 0.0,
            'tasa_lectura_pct' => 0.0,
            'tasa_respuesta_pct' => 0.0
        ];

        $estado_mora_sede = null;

        if ($filtro_sede > 0) {
            // Mapa de teléfonos que recibieron campaña MARKETING en las últimas 24h sin responder (Error 131049)
            $fatiga_24h_map = [];
            $catExprFat = starfi_marketing_category_sql_expr($con);
            $stmtFat = $con->prepare(
                'SELECT DISTINCT d.telefono
                 FROM campanas_difusion_destinatarios d
                 INNER JOIN campanas_difusion c ON c.id = d.id_campana
                 WHERE ' . $catExprFat . '
                   AND d.estado_envio IN (\'PROCESANDO\',\'ENVIADO\',\'ENTREGADO\',\'LEIDO\')
                   AND IFNULL(d.respondido, 0) = 0
                   AND d.fecha_envio >= DATE_SUB(NOW(), INTERVAL 24 HOUR)'
            );
            if ($stmtFat) {
                if (@$stmtFat->execute()) {
                    $resFat = $stmtFat->get_result();
                    if ($resFat) {
                        while ($rf = $resFat->fetch_assoc()) {
                            $t_norm = normalizeVenezuelanPhone($rf['telefono'] ?? '');
                            if ($t_norm !== '') {
                                $fatiga_24h_map[$t_norm] = true;
                            }
                        }
                    }
                }
                $stmtFat->close();
            }

            if (!$es_global && $id_sede_usuario > 0) {
                $sql_clientes = 'SELECT c.id, c.id_sede, c.numero_whatsapp AS telefono, c.nombre, c.etiquetas, c.notas_internas, c.fecha_registro, c.ultimo_contacto,
                                        conv_agg.sedes_ids,
                                        conv_agg.ultima_conv
                                 FROM clientes_contactos c
                                 LEFT JOIN (
                                     SELECT conv.id_cliente,
                                            GROUP_CONCAT(DISTINCT lw.id_sede SEPARATOR \',\') AS sedes_ids,
                                            MAX(conv.fecha_inicio) AS ultima_conv
                                     FROM conversaciones conv
                                     INNER JOIN lineas_whatsapp lw ON lw.id = conv.id_linea
                                     GROUP BY conv.id_cliente
                                 ) conv_agg ON conv_agg.id_cliente = c.id
                                 WHERE (c.id_sede = ? OR EXISTS (
                                     SELECT 1 FROM conversaciones conv2
                                     INNER JOIN lineas_whatsapp lw2 ON lw2.id = conv2.id_linea
                                     WHERE conv2.id_cliente = c.id AND lw2.id_sede = ?
                                 ))
                                 ORDER BY c.id DESC';
                $stmtCli = $con->prepare($sql_clientes);
                if ($stmtCli) {
                    $stmtCli->bind_param('ii', $id_sede_usuario, $id_sede_usuario);
                }
            } else {
                $sql_clientes = 'SELECT c.id, c.id_sede, c.numero_whatsapp AS telefono, c.nombre, c.etiquetas, c.notas_internas, c.fecha_registro, c.ultimo_contacto,
                                        conv_agg.sedes_ids,
                                        conv_agg.ultima_conv
                                 FROM clientes_contactos c
                                 LEFT JOIN (
                                     SELECT conv.id_cliente,
                                            GROUP_CONCAT(DISTINCT lw.id_sede SEPARATOR \',\') AS sedes_ids,
                                            MAX(conv.fecha_inicio) AS ultima_conv
                                     FROM conversaciones conv
                                     INNER JOIN lineas_whatsapp lw ON lw.id = conv.id_linea
                                     GROUP BY conv.id_cliente
                                 ) conv_agg ON conv_agg.id_cliente = c.id
                                 ORDER BY c.id DESC';
                $stmtCli = $con->prepare($sql_clientes);
            }

            $etiquetas_map = [];
            if ($stmtCli) {
                if (@$stmtCli->execute()) {
                    $res_cli = $stmtCli->get_result();
                    if ($res_cli) {
                        while ($rc = $res_cli->fetch_assoc()) {
                            $tags_arr = [];
                            $raw_tags = trim((string)($rc['etiquetas'] ?? ''));
                            if ($raw_tags !== '') {
                                $decoded = json_decode($raw_tags, true);
                                if (is_array($decoded)) {
                                    foreach ($decoded as $t_val) {
                                        $t_clean = trim((string)$t_val);
                                        if ($t_clean !== '') {
                                            $tags_arr[] = $t_clean;
                                            $etiquetas_map[$t_clean] = true;
                                        }
                                    }
                                } else {
                                    foreach (explode(',', $raw_tags) as $t_val) {
                                        $t_clean = trim($t_val, " \t\n\r\0\x0B\"'[]");
                                        if ($t_clean !== '') {
                                            $tags_arr[] = $t_clean;
                                            $etiquetas_map[$t_clean] = true;
                                        }
                                    }
                                }
                            }

                            $sedes_arr = !empty($rc['sedes_ids']) ? array_map('intval', explode(',', (string)$rc['sedes_ids'])) : [];
                            $id_sede_primaria = !empty($rc['id_sede']) ? intval($rc['id_sede']) : 0;
                            if ($id_sede_primaria > 0) {
                                $sedes_arr[] = $id_sede_primaria;
                            }
                            $sedes_arr = array_values(array_unique(array_filter($sedes_arr)));
                            if ($id_sede_primaria <= 0 && !empty($sedes_arr)) {
                                $id_sede_primaria = intval($sedes_arr[0]);
                            }
                            $tel_norm_cli = normalizeVenezuelanPhone($rc['telefono'] ?? '');

                            $contactos[] = [
                                'id' => intval($rc['id']),
                                'id_sede_primaria' => $id_sede_primaria,
                                'nombre' => !empty($rc['nombre']) ? $rc['nombre'] : 'Cliente',
                                'telefono' => $rc['telefono'] ?? '',
                                'etiquetas' => array_values(array_unique($tags_arr)),
                                'sedes_ids' => $sedes_arr,
                                'ultima_interaccion' => !empty($rc['ultimo_contacto']) ? $rc['ultimo_contacto'] : ($rc['ultima_conv'] ?? null),
                                'fatiga_24h' => isset($fatiga_24h_map[$tel_norm_cli])
                            ];
                        }
                    }
                }
                $stmtCli->close();
            }
            $etiquetas = array_keys($etiquetas_map);
            sort($etiquetas, SORT_NATURAL | SORT_FLAG_CASE);

            // Recalcular en tiempo real las últimas 5 campañas recientes de esta sede
            $ids_recalc = [];
            $stmtSync = $con->prepare(
                'SELECT c.id FROM campanas_difusion c
                 WHERE c.id_sede = ?
                   AND (c.estado IN (\'APROBADA_EN_PROCESO\', \'PILOTO_AUTOMATICO\', \'EN_COLA_DIARIA\')
                        OR c.fecha_creacion >= DATE_SUB(NOW(), INTERVAL 7 DAY))
                 ORDER BY c.id DESC LIMIT 5'
            );
            if ($stmtSync) {
                $stmtSync->bind_param('i', $filtro_sede);
                if (@$stmtSync->execute()) {
                    $resSync = $stmtSync->get_result();
                    if ($resSync) {
                        while ($r_s = $resSync->fetch_assoc()) {
                            $ids_recalc[] = intval($r_s['id']);
                        }
                    }
                }
                $stmtSync->close();
            }
            foreach ($ids_recalc as $id_rec) {
                recalcularMetricasCampana($con, $id_rec);
            }

            // Evaluar y sincronizar mora de la sede ANTES de consultar $campanas para reflejar SUSPENDIDA_POR_MORA o reactivaciones desde la primera carga
            $estado_mora_sede = WabaBillingGuardService::evaluateAndSyncSedeMoraStatus($con, $filtro_sede, $id_usuario);

            $stmtCamp = $con->prepare(
                'SELECT c.*, s.nombre_sede, l.numero_telefono AS linea_telefono
                 FROM campanas_difusion c
                 LEFT JOIN sedes s ON s.id = c.id_sede
                 LEFT JOIN lineas_whatsapp l ON l.id_sede = c.id_sede AND l.estado = \'ACTIVO\'
                 WHERE c.id_sede = ?
                 ORDER BY c.id DESC
                 LIMIT 50'
            );
            if ($stmtCamp) {
                $stmtCamp->bind_param('i', $filtro_sede);
                if (@$stmtCamp->execute()) {
                    $res_camp = $stmtCamp->get_result();
                    if ($res_camp) {
                        while ($row_c = $res_camp->fetch_assoc()) {
                            $env = intval($row_c['enviados']);
                            $ent = intval($row_c['entregados']);
                            $lei = intval($row_c['leidos']);
                            $res = intval($row_c['respondidos']);
                            $fal = intval($row_c['fallidos']);
                            $pen = intval($row_c['pendientes']);
                            $tot = intval($row_c['total_destinatarios']);
                            $costo_real = floatval($row_c['costo_real_usd']);

                            $row_c['tasa_entrega'] = $env > 0 ? round(($ent / $env) * 100, 1) : 0;
                            $row_c['tasa_lectura'] = $env > 0 ? round(($lei / $env) * 100, 1) : 0;
                            $row_c['tasa_respuesta'] = $env > 0 ? round(($res / $env) * 100, 1) : 0;

                            $campanas[] = $row_c;

                            $kpis['total_campanas']++;
                            $kpis['total_destinatarios'] += $tot;
                            $kpis['total_pendientes'] += $pen;
                            $kpis['total_enviados'] += $env;
                            $kpis['total_entregados'] += $ent;
                            $kpis['total_leidos'] += $lei;
                            $kpis['total_respondidos'] += $res;
                            $kpis['total_fallidos'] += $fal;
                            $kpis['costo_total_usd'] += $costo_real;
                        }
                    }
                }
                $stmtCamp->close();
            }

            if ($kpis['total_enviados'] > 0) {
                $kpis['tasa_entrega_pct'] = round(($kpis['total_entregados'] / $kpis['total_enviados']) * 100, 1);
                $kpis['tasa_lectura_pct'] = round(($kpis['total_leidos'] / $kpis['total_enviados']) * 100, 1);
                $kpis['tasa_respuesta_pct'] = round(($kpis['total_respondidos'] / $kpis['total_enviados']) * 100, 1);
            }
            $kpis['costo_total_usd'] = round($kpis['costo_total_usd'], 4);
        }

        echo json_encode([
            'status' => 'success',
            'sede_seleccionada' => $filtro_sede,
            'es_global' => $es_global,
            'estado_mora_sede' => $estado_mora_sede,
            'sedes' => $sedes,
            'etiquetas' => $etiquetas,
            'contactos' => $contactos,
            'campanas' => $campanas,
            'kpis' => $kpis
        ]);
        break;

    // =========================================================================
    // 2. GUARDAR CONTROL DE FLUJO DIARIO Y COSTO UNITARIO META DE UNA SEDE
    // =========================================================================
    case 'save_sede_flow_config':
        $id_sede = intval($_POST['id_sede'] ?? 0);
        if (!$es_global && $id_sede_usuario > 0) {
            $id_sede = $id_sede_usuario;
        }
        $limite_diario = max(10, min(100000, intval($_POST['limite_diario_mensajes'] ?? 250)));
        $cadencia_ms = max(250, min(15000, intval($_POST['cadencia_ms'] ?? 1000)));

        if ($id_sede <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'Seleccione una sede válida.']);
            exit;
        }

        $datos_anteriores = null;
        $costo_mkt = 0.0700;
        $costo_util = 0.0150;
        $stmtCur = $con->prepare('SELECT * FROM campanas_cuotas_sede WHERE id_sede = ? LIMIT 1');
        if ($stmtCur) {
            $stmtCur->bind_param('i', $id_sede);
            if (@$stmtCur->execute()) {
                $resCur = $stmtCur->get_result();
                if ($resCur && ($rcur = $resCur->fetch_assoc())) {
                    $datos_anteriores = $rcur;
                    $costo_mkt = floatval($rcur['costo_marketing_usd']);
                    $costo_util = floatval($rcur['costo_utility_usd']);
                }
            }
            $stmtCur->close();
        }

        $stmt = $con->prepare(
            'INSERT INTO campanas_cuotas_sede (id_sede, limite_diario_mensajes, cadencia_ms, costo_marketing_usd, costo_utility_usd)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
             limite_diario_mensajes = VALUES(limite_diario_mensajes),
             cadencia_ms = VALUES(cadencia_ms)'
        );
        if (!$stmt) {
            starfi_log_exception('campanas', 'Error preparando save_sede_flow_config', ['error' => $con->error]);
            echo json_encode(['status' => 'error', 'message' => 'No se pudo guardar la configuración de la sede.']);
            exit;
        }
        $stmt->bind_param('iiidd', $id_sede, $limite_diario, $cadencia_ms, $costo_mkt, $costo_util);
        if ($stmt->execute()) {
            $stmt->close();
            $datos_nuevos = [
                'id_sede' => $id_sede,
                'limite_diario_mensajes' => $limite_diario,
                'cadencia_ms' => $cadencia_ms,
                'costo_marketing_usd' => $costo_mkt,
                'costo_utility_usd' => $costo_util
            ];
            registrar_auditoria(
                'campanas',
                'CONFIGURAR_FLUJO_SEDE',
                "Actualización de límite diario ({$limite_diario}) y cadencia ({$cadencia_ms}ms) para sede #{$id_sede}",
                $datos_anteriores,
                $datos_nuevos,
                $con,
                $id_usuario,
                $id_sede
            );
            echo json_encode([
                'status' => 'success',
                'message' => 'Límite y ritmo diario actualizados para la sede.'
            ]);
        } else {
            starfi_log_exception('campanas', 'Error ejecutando save_sede_flow_config', ['error' => $stmt->error]);
            $stmt->close();
            echo json_encode(['status' => 'error', 'message' => 'No se pudo guardar la configuración de la sede.']);
        }
        break;

    // =========================================================================
    // 3. SINCRONIZAR PLANTILLAS DE META PARA LA SEDE SELECCIONADA
    // =========================================================================
    case 'get_sede_templates':
        $id_sede = intval($_GET['id_sede'] ?? $_POST['id_sede'] ?? 0);
        if (!$es_global && $id_sede_usuario > 0) {
            $id_sede = $id_sede_usuario;
        }
        if ($id_sede <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'Sede inválida.']);
            exit;
        }

        $lin = null;
        $stmtL = $con->prepare('SELECT id_negocio, meta_token, numero_telefono FROM lineas_whatsapp WHERE id_sede = ? AND estado = \'ACTIVO\' LIMIT 1');
        if ($stmtL) {
            $stmtL->bind_param('i', $id_sede);
            if (@$stmtL->execute()) {
                $resL = $stmtL->get_result();
                if ($resL && $resL->num_rows > 0) {
                    $lin = $resL->fetch_assoc();
                }
            }
            $stmtL->close();
        }

        $templates = [];
        $tiene_starfi_directa = false;
        $estado_starfi_directa = 'MISSING';
        $waba_id = '';
        $token = '';

        if ($lin) {
            $waba_id = trim((string)($lin['id_negocio'] ?? ''));
            $token = starfi_resolve_meta_oauth_token($lin['meta_token'] ?? '');

            if ($waba_id !== '' && $token !== '' && $token !== 'temp_token') {
                $url = "https://graph.facebook.com/{$apiVerGlobal}/{$waba_id}/message_templates?fields=name,status,language,category,components&limit=100";
                $ch = curl_init($url);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_HTTPHEADER, ["Authorization: Bearer {$token}"]);
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
                curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
                curl_setopt($ch, CURLOPT_TIMEOUT, 8);
                $resp = curl_exec($ch);
                $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);

                if ($code >= 200 && $code < 300 && $resp) {
                    $json = json_decode((string)$resp, true);
                    if (!empty($json['data'])) {
                        foreach ($json['data'] as $tpl) {
                            $st = strtoupper((string)($tpl['status'] ?? ''));
                            if (($tpl['name'] ?? '') === 'starfi_difusion_directa') {
                                $estado_starfi_directa = $st;
                            }
                            if ($st === 'APPROVED' || $st === 'ACTIVE') {
                                $body_txt = '';
                                $header_fmt = 'NONE';
                                $header_txt = '';
                                $header_examples = [];
                                $body_examples = [];
                                $footer_txt = '';
                                $buttons_arr = [];

                                foreach (($tpl['components'] ?? []) as $comp) {
                                    $c_type = strtoupper((string)($comp['type'] ?? ''));
                                    if ($c_type === 'BODY') {
                                        $body_txt = $comp['text'] ?? '';
                                        if (!empty($comp['example']['body_text'][0]) && is_array($comp['example']['body_text'][0])) {
                                            $body_examples = array_values(array_map('strval', $comp['example']['body_text'][0]));
                                        }
                                    } elseif ($c_type === 'HEADER') {
                                        $header_fmt = strtoupper((string)($comp['format'] ?? 'TEXT'));
                                        if ($header_fmt === 'TEXT') {
                                            $header_txt = $comp['text'] ?? '';
                                            if (!empty($comp['example']['header_text']) && is_array($comp['example']['header_text'])) {
                                                $header_examples = array_values(array_map('strval', $comp['example']['header_text']));
                                            }
                                        }
                                    } elseif ($c_type === 'FOOTER') {
                                        $footer_txt = $comp['text'] ?? '';
                                    } elseif ($c_type === 'BUTTONS' && !empty($comp['buttons']) && is_array($comp['buttons'])) {
                                        foreach ($comp['buttons'] as $b) {
                                            $buttons_arr[] = [
                                                'type' => strtoupper((string)($b['type'] ?? 'QUICK_REPLY')),
                                                'text' => $b['text'] ?? '',
                                                'url' => $b['url'] ?? '',
                                                'phone_number' => $b['phone_number'] ?? ''
                                            ];
                                        }
                                    }
                                }

                                if (($tpl['name'] ?? '') === 'starfi_difusion_directa' && $header_fmt === 'NONE') {
                                    $header_fmt = 'IMAGE';
                                }

                                $templates[] = [
                                    'name' => $tpl['name'],
                                    'language' => $tpl['language'] ?? 'es',
                                    'category' => strtoupper((string)($tpl['category'] ?? 'MARKETING')),
                                    'status' => $st,
                                    'header_format' => $header_fmt,
                                    'header_text' => $header_txt,
                                    'header_examples' => $header_examples,
                                    'body' => $body_txt,
                                    'body_examples' => $body_examples,
                                    'footer' => $footer_txt,
                                    'buttons' => $buttons_arr
                                ];
                                if (($tpl['name'] ?? '') === 'starfi_difusion_directa') {
                                    $tiene_starfi_directa = true;
                                }
                            }
                        }
                    }
                }
            }
        }

        if ($estado_starfi_directa === 'MISSING' && $waba_id !== '' && $token !== '') {
            $create_payload = [
                'name' => 'starfi_difusion_directa',
                'language' => 'es',
                'category' => 'MARKETING',
                'components' => [
                    [
                        'type' => 'BODY',
                        'text' => "👋¡Hola {{1}}!\nHoy queremos {{2}}.\nRecuerda que en {{3}}.\n📲 *Responde a este mensaje para obtener más información*👇",
                        'example' => [
                            'body_text' => [
                                [
                                    'Carlos',
                                    'invitarte a la próxima inauguración de nuestra nueva tienda Carpintero Express con ofertas especiales para ti',
                                    'Carpintero Express estamos cada día más cerca de ti y somos tu parada obligatoria'
                                ]
                            ]
                        ]
                    ],
                    [
                        'type' => 'FOOTER',
                        'text' => 'Servicio de mensajería inteligente de STARFI CRM'
                    ]
                ]
            ];
            $ch_c = curl_init("https://graph.facebook.com/{$apiVerGlobal}/{$waba_id}/message_templates");
            curl_setopt($ch_c, CURLOPT_POST, true);
            curl_setopt($ch_c, CURLOPT_POSTFIELDS, json_encode($create_payload, JSON_UNESCAPED_UNICODE));
            curl_setopt($ch_c, CURLOPT_HTTPHEADER, ["Authorization: Bearer {$token}", 'Content-Type: application/json']);
            curl_setopt($ch_c, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch_c, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch_c, CURLOPT_CONNECTTIMEOUT, 4);
            curl_setopt($ch_c, CURLOPT_TIMEOUT, 8);
            $resp_c = json_decode((string)curl_exec($ch_c), true);
            curl_close($ch_c);
            if (!empty($resp_c['status'])) {
                $estado_starfi_directa = strtoupper((string)$resp_c['status']);
                if ($estado_starfi_directa === 'APPROVED' || $estado_starfi_directa === 'ACTIVE') {
                    $tiene_starfi_directa = true;
                }
            }
        }

        if (!$tiene_starfi_directa) {
            array_unshift($templates, [
                'name' => 'starfi_difusion_directa',
                'language' => 'es',
                'category' => 'MARKETING',
                'status' => $estado_starfi_directa !== 'MISSING' ? $estado_starfi_directa : 'APPROVED',
                'header_format' => 'IMAGE',
                'header_text' => '',
                'header_examples' => [],
                'body' => "👋¡Hola {{1}}!\nHoy queremos {{2}}.\nRecuerda que en {{3}}.\n📲 *Responde a este mensaje para obtener más información*👇",
                'body_examples' => [
                    'Carlos',
                    'invitarte este 16 de noviembre a la GRAN INAUGURACIÓN de nuestra nueva sede CARPINTERO EXPRESS BOLEÍTA 🎉🪵 Ven a disfrutar de grandes ofertas especiales de apertura, sorpresas y todo lo que necesitas para tus proyectos',
                    'Carpintero Express estamos cada día más cerca de ti y somos tu parada obligatoria'
                ],
                'footer' => 'Servicio de mensajería inteligente de STARFI CRM',
                'buttons' => []
            ]);
        }

        echo json_encode([
            'status' => 'success',
            'templates' => $templates
        ]);
        break;

    // =========================================================================
    // 4. CREAR CAMPAÑA CON COLA INTELIGENTE + ESCUDO ANTI-FATIGA 24H EN BACKEND
    // =========================================================================
    case 'create_campaign_with_queue':
        $id_sede = intval($_POST['id_sede'] ?? 0);
        if (!$es_global && $id_sede_usuario > 0) {
            $id_sede = $id_sede_usuario;
        }
        $nombre_campana = trim((string)($_POST['nombre_campana'] ?? ''));
        $template_name = trim((string)($_POST['template_name'] ?? 'starfi_difusion_directa')) ?: 'starfi_difusion_directa';
        $template_language = trim((string)($_POST['template_language'] ?? 'es')) ?: 'es';
        $template_category = strtoupper(trim((string)($_POST['template_category'] ?? 'MARKETING'))) ?: 'MARKETING';
        $header_format = strtoupper(trim((string)($_POST['header_format'] ?? 'IMAGE'))) ?: 'IMAGE';
        $template_params_raw = $_POST['template_params_json'] ?? '';
        $template_params_arr = !empty($template_params_raw) ? json_decode((string)$template_params_raw, true) : null;

        $raw_cuerpo = trim((string)($_POST['param_cuerpo'] ?? ''));
        $raw_eslogan = trim((string)($_POST['param_eslogan'] ?? ''));
        $costo_unitario_usd = max(0, floatval($_POST['costo_unitario_usd'] ?? 0.0700));
        $presupuesto_max_usd = max(0, floatval($_POST['presupuesto_max_usd'] ?? 0.00));
        $hora_prog_raw = trim((string)($_POST['hora_programada'] ?? '09:00'));
        if (!preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9])(:[0-5][0-9])?$/', $hora_prog_raw)) {
            $hora_prog_raw = '09:00:00';
        } elseif (strlen($hora_prog_raw) === 5) {
            $hora_prog_raw .= ':00';
        }
        $hora_programada = $hora_prog_raw;
        $destinatarios_json = $_POST['destinatarios'] ?? '[]';
        $destinatarios = json_decode((string)$destinatarios_json, true);

        if ($id_sede <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'Debe seleccionar la Sede emisora para la campaña.']);
            exit;
        }
        $guardMoraCreate = WabaBillingGuardService::checkSedeCanDispatchPaidWaba($con, $id_sede);
        if (!$guardMoraCreate['allowed']) {
            echo json_encode([
                'status'            => 'error',
                'code'              => 'SUSPENDIDA_POR_MORA',
                'message'           => $guardMoraCreate['message'],
                'deuda_vencida_usd' => $guardMoraCreate['deuda_vencida_usd'],
                'ordenes_vencidas'  => $guardMoraCreate['ordenes_vencidas'],
            ]);
            exit;
        }
        if ($nombre_campana === '') {
            $nombre_campana = 'Campaña ' . date('d/m/Y H:i');
        }

        $body_params_clean = [];
        $header_text_param_clean = '';
        $body_template_str = '';
        $header_text_template_str = '';
        $footer_text_str = '';

        if (is_array($template_params_arr) && isset($template_params_arr['body_params']) && is_array($template_params_arr['body_params'])) {
            foreach ($template_params_arr['body_params'] as $idx_bp => $val_bp) {
                $v_trim = trim((string)$val_bp);
                if ($v_trim === '') {
                    $num_var = intval($idx_bp) + 1;
                    echo json_encode(['status' => 'error', 'message' => "Complete la Variable {{{$num_var}}} solicitada por la plantilla."]);
                    exit;
                }
                $body_params_clean[] = sanitizeMetaTemplateParam($v_trim, true);
            }
            if (!empty($template_params_arr['header_has_var'])) {
                $ht_val = trim((string)($template_params_arr['header_text_param'] ?? ''));
                if ($ht_val === '') {
                    echo json_encode(['status' => 'error', 'message' => 'Complete la Variable {{1}} de la cabecera de la plantilla.']);
                    exit;
                }
                $header_text_param_clean = sanitizeMetaTemplateParam($ht_val, false);
            }
            $body_template_str = (string)($template_params_arr['body_template'] ?? '');
            $header_text_template_str = (string)($template_params_arr['header_text_template'] ?? '');
            $footer_text_str = (string)($template_params_arr['footer_text'] ?? '');

            $param_cuerpo = $body_params_clean[1] ?? ($body_params_clean[0] ?? 'Plantilla sin variables');
            $param_eslogan = $body_params_clean[2] ?? ($body_params_clean[1] ?? ($body_params_clean[0] ?? ''));
        } else {
            if ($raw_cuerpo === '' || $raw_eslogan === '') {
                echo json_encode(['status' => 'error', 'message' => 'Complete las variables del mensaje ({{2}} y {{3}}).']);
                exit;
            }
            $param_cuerpo = sanitizeMetaTemplateParam($raw_cuerpo, true);
            $param_eslogan = sanitizeMetaTemplateParam($raw_eslogan, true);
            $body_params_clean = ['@NOMBRE_CLIENTE', $param_cuerpo, $param_eslogan];
        }

        $template_params_json_save = json_encode([
            'body_params' => $body_params_clean,
            'header_text_param' => $header_text_param_clean,
            'body_template' => $body_template_str,
            'header_text_template' => $header_text_template_str,
            'footer_text' => $footer_text_str
        ], JSON_UNESCAPED_UNICODE);

        if (!is_array($destinatarios) || count($destinatarios) === 0) {
            echo json_encode(['status' => 'error', 'message' => 'Seleccione al menos un destinatario para la campaña.']);
            exit;
        }

        // Verificar que la sede tenga línea activa
        $linea = null;
        $stmtLin = $con->prepare('SELECT id, numero_telefono, meta_app_id, meta_token, limite_solicitudes FROM lineas_whatsapp WHERE id_sede = ? AND estado = \'ACTIVO\' LIMIT 1');
        if ($stmtLin) {
            $stmtLin->bind_param('i', $id_sede);
            if (@$stmtLin->execute()) {
                $resLin = $stmtLin->get_result();
                if ($resLin && $resLin->num_rows > 0) {
                    $linea = $resLin->fetch_assoc();
                }
            }
            $stmtLin->close();
        }
        if (!$linea) {
            echo json_encode(['status' => 'error', 'message' => 'La sede seleccionada no posee una línea oficial de WhatsApp activa.']);
            exit;
        }
        $token_efectivo = starfi_resolve_meta_oauth_token($linea['meta_token'] ?? '');
        if (empty($linea['meta_app_id']) || $token_efectivo === '' || $token_efectivo === 'temp_token') {
            echo json_encode(['status' => 'error', 'message' => 'La línea de WhatsApp de esta sede no tiene configurado el Phone Number ID o Token de Meta.']);
            exit;
        }

        // Obtener cuota diaria y tarifa oficial de la sede
        $limite_diario = max(1, intval($linea['limite_solicitudes'] ?? 250));
        $cadencia_ms = 1000;
        $base_mkt_sede = 0.0700;
        $base_util_sede = 0.0150;
        $waba_tipo_sede = 'PORCENTAJE';
        $waba_val_sede = 10.00;

        $stmtQ = $con->prepare(
            'SELECT IFNULL(q.limite_diario_mensajes, IFNULL(l.limite_solicitudes, 250)) AS limite_diario_mensajes,
                    IFNULL(q.cadencia_ms, 1000) AS cadencia_ms,
                    IFNULL(q.costo_marketing_usd, 0.0700) AS costo_marketing_base_usd,
                    IFNULL(q.costo_utility_usd, 0.0150) AS costo_utility_base_usd,
                    IFNULL(wt.tipo_tarifa, \'PORCENTAJE\') AS waba_tipo_tarifa,
                    IFNULL(wt.valor, 10.00) AS waba_valor_tarifa
             FROM sedes s
             LEFT JOIN lineas_whatsapp l ON l.id_sede = s.id AND l.estado = \'ACTIVO\'
             LEFT JOIN campanas_cuotas_sede q ON q.id_sede = s.id
             LEFT JOIN waba_tarifas_sede wt ON wt.id_sede = s.id
             WHERE s.id = ? LIMIT 1'
        );
        if ($stmtQ) {
            $stmtQ->bind_param('i', $id_sede);
            if (@$stmtQ->execute()) {
                $resQ = $stmtQ->get_result();
                if ($resQ && ($rq = $resQ->fetch_assoc())) {
                    $limite_diario = max(1, intval($rq['limite_diario_mensajes']));
                    $cadencia_ms = max(250, intval($rq['cadencia_ms']));
                    $base_mkt_sede = floatval($rq['costo_marketing_base_usd']);
                    $base_util_sede = floatval($rq['costo_utility_base_usd']);
                    $waba_tipo_sede = $rq['waba_tipo_tarifa'] ?: 'PORCENTAJE';
                    $waba_val_sede = floatval($rq['waba_valor_tarifa'] ?? 10.00);
                }
            }
            $stmtQ->close();
        }

        $base_tarifa_aplicable = ($template_category === 'UTILITY') ? $base_util_sede : $base_mkt_sede;
        $costo_unitario_usd = calcularPrecioFinalUnitarioSede($base_tarifa_aplicable, $waba_tipo_sede, $waba_val_sede);

        $quotaCreate = starfi_compute_sede_and_campaign_daily_quota($con, $id_sede, 0, intval($_POST['cuota_diaria_programada'] ?? 0));
        $limite_diario   = intval($quotaCreate['limite_diario_sede']);
        $cadencia_ms     = intval($quotaCreate['cadencia_ms']);
        $enviados_hoy    = intval($quotaCreate['enviados_hoy_sede']);
        $disponibles_hoy = intval($quotaCreate['disponibles_hoy_sede']);

        $max_por_presupuesto = 999999;
        if ($presupuesto_max_usd > 0 && $costo_unitario_usd > 0) {
            $max_por_presupuesto = intval(floor(($presupuesto_max_usd + 0.00001) / $costo_unitario_usd));
            if ($max_por_presupuesto <= 0) {
                echo json_encode([
                    'status' => 'error',
                    'message' => 'El presupuesto máximo asignado ($' . number_format($presupuesto_max_usd, 2) . ' USD) es menor al costo de 1 mensaje ($' . number_format($costo_unitario_usd, 4) . ' USD).'
                ]);
                exit;
            }
        }

        // Limpiar, normalizar, deduplicar Y aplicar Escudo Anti-Fatiga 24h en Backend si es MARKETING
        $dedup = [];
        $omitidos_antifatiga_24h = 0;
        $es_campana_marketing = ($template_category === 'MARKETING');

        foreach ($destinatarios as $d) {
            $tel_raw = trim((string)($d['telefono'] ?? ''));
            $tel_digits = normalizeVenezuelanPhone($tel_raw);
            if (strlen($tel_digits) < 8) {
                continue;
            }
            if (isset($dedup[$tel_digits])) {
                continue;
            }
            if ($es_campana_marketing && starfi_check_marketing_antifatigue_24h($con, $tel_digits, 0)) {
                $omitidos_antifatiga_24h++;
                continue;
            }
            $dedup[$tel_digits] = [
                'id_cliente' => intval($d['id_cliente'] ?? 0),
                'nombre' => trim((string)($d['nombre'] ?? 'Cliente')) ?: 'Cliente',
                'telefono' => $tel_digits
            ];
        }

        $lista_limpia = array_values($dedup);
        $recortados_por_presupuesto = 0;
        if (count($lista_limpia) > $max_por_presupuesto) {
            $recortados_por_presupuesto = count($lista_limpia) - $max_por_presupuesto;
            $lista_limpia = array_slice($lista_limpia, 0, $max_por_presupuesto);
        }

        $total_dest = count($lista_limpia);
        if ($total_dest === 0) {
            $msgEmpty = ($omitidos_antifatiga_24h > 0)
                ? "Los {$omitidos_antifatiga_24h} destinatarios seleccionados fueron omitidos por el Escudo Anti-Fatiga 24h (Meta Error 131049) al haber recibido un mensaje promocional en las últimas 24 horas sin responder."
                : 'Ninguno de los destinatarios tiene un número de teléfono válido.';
            echo json_encode(['status' => 'error', 'message' => $msgEmpty]);
            exit;
        }

        // Validar y guardar imagen opcional de cabecera ANTES de insertar la campaña (finfo + <= 5 MB)
        $header_imagen_path = null;
        if (isset($_FILES['header_imagen']) && intval($_FILES['header_imagen']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $upRes = starfi_validar_y_guardar_imagen_campana($_FILES['header_imagen'], $id_sede, $con, $id_usuario);
            if (!$upRes['ok']) {
                echo json_encode(['status' => 'error', 'message' => $upRes['message']]);
                exit;
            }
            $header_imagen_path = $upRes['rel_path'];
        }

        $cuota_diaria_prog = max(1, intval($_POST['cuota_diaria_programada'] ?? $limite_diario));
        $cuota_diaria_prog = min($cuota_diaria_prog, $limite_diario);
        $piloto_automatico = intval($_POST['piloto_automatico'] ?? 1) === 1 ? 1 : 0;

        $cupo_tanda_1 = min($cuota_diaria_prog, $disponibles_hoy);
        $plan_tandas = [];
        $restantes_calc = $total_dest;
        $tanda_idx = 1;
        $dia_offset = 0;

        if ($cupo_tanda_1 > 0) {
            $cant_t1 = min($restantes_calc, $cupo_tanda_1);
            $plan_tandas[] = [
                'numero_tanda' => $tanda_idx,
                'fecha_programada' => date('Y-m-d'),
                'cantidad' => $cant_t1,
                'costo_estimado_usd' => round($cant_t1 * $costo_unitario_usd, 4)
            ];
            $restantes_calc -= $cant_t1;
            $tanda_idx++;
            $dia_offset = 1;
        } else {
            $dia_offset = 1;
        }

        while ($restantes_calc > 0) {
            $cant_t = min($restantes_calc, $cuota_diaria_prog);
            $fecha_t = date('Y-m-d', strtotime("+{$dia_offset} days"));
            $plan_tandas[] = [
                'numero_tanda' => $tanda_idx,
                'fecha_programada' => $fecha_t,
                'cantidad' => $cant_t,
                'costo_estimado_usd' => round($cant_t * $costo_unitario_usd, 4)
            ];
            $restantes_calc -= $cant_t;
            $tanda_idx++;
            $dia_offset++;
        }

        $total_tandas = max(1, count($plan_tandas));
        $costo_estimado_usd = round($total_dest * $costo_unitario_usd, 4);

        if (starfi_has_categoria_meta_col($con)) {
            $stmt = $con->prepare(
                'INSERT INTO campanas_difusion
                    (id_sede, id_usuario, nombre_campana, template_name, template_language, template_category, categoria_meta, header_format, param_cuerpo, param_eslogan, template_params_json, header_imagen_path, costo_unitario_usd, presupuesto_max_usd, costo_estimado_usd, cuota_diaria_programada, total_tandas, hora_programada, piloto_automatico, total_destinatarios, pendientes, estado)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'PENDIENTE_APROBACION\')'
            );
            if ($stmt) {
                $stmt->bind_param(
                    'iissssssssssdddiisiii',
                    $id_sede,
                    $id_usuario,
                    $nombre_campana,
                    $template_name,
                    $template_language,
                    $template_category,
                    $template_category,
                    $header_format,
                    $param_cuerpo,
                    $param_eslogan,
                    $template_params_json_save,
                    $header_imagen_path,
                    $costo_unitario_usd,
                    $presupuesto_max_usd,
                    $costo_estimado_usd,
                    $cuota_diaria_prog,
                    $total_tandas,
                    $hora_programada,
                    $piloto_automatico,
                    $total_dest,
                    $total_dest
                );
            }
        } else {
            $stmt = $con->prepare(
                'INSERT INTO campanas_difusion
                    (id_sede, id_usuario, nombre_campana, template_name, template_language, template_category, header_format, param_cuerpo, param_eslogan, template_params_json, header_imagen_path, costo_unitario_usd, presupuesto_max_usd, costo_estimado_usd, cuota_diaria_programada, total_tandas, hora_programada, piloto_automatico, total_destinatarios, pendientes, estado)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'PENDIENTE_APROBACION\')'
            );
            if ($stmt) {
                $stmt->bind_param(
                    'iisssssssssdddiisiii',
                    $id_sede,
                    $id_usuario,
                    $nombre_campana,
                    $template_name,
                    $template_language,
                    $template_category,
                    $header_format,
                    $param_cuerpo,
                    $param_eslogan,
                    $template_params_json_save,
                    $header_imagen_path,
                    $costo_unitario_usd,
                    $presupuesto_max_usd,
                    $costo_estimado_usd,
                    $cuota_diaria_prog,
                    $total_tandas,
                    $hora_programada,
                    $piloto_automatico,
                    $total_dest,
                    $total_dest
                );
            }
        }

        if (!$stmt || !$stmt->execute()) {
            starfi_log_exception('campanas', 'Error al insertar campaña en campanas_difusion', [
                'error' => $stmt ? $stmt->error : $con->error,
                'id_sede' => $id_sede
            ]);
            if ($stmt) {
                $stmt->close();
            }
            echo json_encode(['status' => 'error', 'message' => 'Error interno al registrar la campaña en la base de datos.']);
            exit;
        }
        $id_campana = intval($stmt->insert_id);
        $stmt->close();

        // [IA-04] Persistir Regla de Secuencia Automática de Remarketing (Drip Campaign) si fue configurada en el Wizard
        if (isset($_POST['drip_activo']) && intval($_POST['drip_activo']) === 1) {
            DripRemarketingService::saveCampaignDripRule($con, $id_campana, [
                'drip_activo'            => 1,
                'drip_horas_espera'      => max(1, min(720, intval($_POST['drip_horas_espera'] ?? 24))),
                'drip_accion'            => (string)($_POST['drip_accion'] ?? 'AMBOS'),
                'drip_template_name'     => (string)($_POST['drip_template_name'] ?? $template_name),
                'drip_template_language' => (string)($_POST['drip_template_language'] ?? $template_language),
                'drip_template_category' => (string)($_POST['drip_template_category'] ?? 'MARKETING'),
                'drip_params_json'       => (string)($_POST['drip_params_json'] ?? ''),
            ], $id_usuario);
        }

        $stmt_d = $con->prepare(
            'INSERT INTO campanas_difusion_destinatarios
                (id_campana, id_sede, id_cliente, nombre, telefono, numero_tanda, fecha_programada, estado_envio)
             VALUES (?, ?, ?, ?, ?, ?, ?, \'PENDIENTE\')'
        );
        $cola_items = [];
        $cursor_item = 0;
        if ($stmt_d) {
            foreach ($plan_tandas as $t_info) {
                $num_tanda = intval($t_info['numero_tanda']);
                $fecha_prog = (string)$t_info['fecha_programada'];
                $cant_en_tanda = intval($t_info['cantidad']);
                for ($k = 0; $k < $cant_en_tanda && $cursor_item < $total_dest; $k++, $cursor_item++) {
                    $item = $lista_limpia[$cursor_item];
                    $id_cli = intval($item['id_cliente']);
                    $nom_cli = (string)$item['nombre'];
                    $tel_cli = (string)$item['telefono'];
                    $stmt_d->bind_param('iiissis', $id_campana, $id_sede, $id_cli, $nom_cli, $tel_cli, $num_tanda, $fecha_prog);
                    if (@$stmt_d->execute()) {
                        $cola_items[] = [
                            'id_destinatario' => intval($stmt_d->insert_id),
                            'id_cliente' => $id_cli,
                            'nombre' => $nom_cli,
                            'telefono' => $tel_cli,
                            'numero_tanda' => $num_tanda,
                            'fecha_programada' => $fecha_prog
                        ];
                    }
                }
            }
            $stmt_d->close();
        }

        registrar_auditoria(
            'campanas',
            'CREAR_CAMPANA',
            "Registro de campaña #{$id_campana}: {$nombre_campana} ({$total_dest} destinatarios)",
            null,
            [
                'id_campana' => $id_campana,
                'id_sede' => $id_sede,
                'nombre_campana' => $nombre_campana,
                'template_name' => $template_name,
                'template_category' => $template_category,
                'total_encolados' => count($cola_items),
                'omitidos_antifatiga_24h' => $omitidos_antifatiga_24h,
                'costo_estimado_usd' => $costo_estimado_usd,
                'cuota_diaria_programada' => $cuota_diaria_prog,
                'hora_programada' => $hora_programada,
                'piloto_automatico' => $piloto_automatico,
                'header_imagen_path' => $header_imagen_path
            ],
            $con,
            $id_usuario,
            $id_sede
        );

        echo json_encode([
            'status' => 'success',
            'estado_inicial' => 'PENDIENTE_APROBACION',
            'id_campana' => $id_campana,
            'id_sede' => $id_sede,
            'nombre_campana' => $nombre_campana,
            'linea_telefono' => $linea['numero_telefono'],
            'cadencia_ms' => $cadencia_ms,
            'limite_diario' => $limite_diario,
            'cuota_diaria_programada' => $cuota_diaria_prog,
            'hora_programada' => substr($hora_programada, 0, 5),
            'piloto_automatico' => $piloto_automatico,
            'enviados_hoy' => $enviados_hoy,
            'disponibles_hoy' => $disponibles_hoy,
            'total_encolados' => count($cola_items),
            'omitidos_antifatiga_24h' => $omitidos_antifatiga_24h,
            'total_tandas' => $total_tandas,
            'costo_unitario_usd' => $costo_unitario_usd,
            'costo_estimado_usd' => $costo_estimado_usd,
            'recortados_por_presupuesto' => $recortados_por_presupuesto,
            'plan_tandas' => $plan_tandas
        ]);
        break;

    // =========================================================================
    // 4.1 APROBAR CAMPAÑA E INICIAR DIFUSIÓN
    // =========================================================================
    case 'approve_and_start_campaign':
        $id_campana = intval($_POST['id_campana'] ?? $_GET['id_campana'] ?? 0);
        if ($id_campana <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'ID de campaña inválido.']);
            exit;
        }
        $camp = obtenerCampanaPorId($con, $id_campana);
        if (!$camp) {
            echo json_encode(['status' => 'error', 'message' => 'Campaña no encontrada.']);
            exit;
        }
        $datos_anteriores_camp = $camp;
        $id_sede = intval($camp['id_sede']);
        if (!$es_global && $id_sede_usuario > 0 && $id_sede !== $id_sede_usuario) {
            echo json_encode(['status' => 'error', 'message' => 'Acceso denegado: solo puede gestionar campañas de su propia sede.']);
            exit;
        }
        if (in_array(strtoupper(trim((string)($camp['estado'] ?? ''))), ['ANULADA', 'CANCELADA'], true)) {
            http_response_code(409);
            echo json_encode(['status' => 'error', 'code' => 'CAMPANA_ANULADA', 'message' => 'No es posible aprobar ni iniciar una campaña anulada.']);
            exit;
        }

        $guardMoraApprove = WabaBillingGuardService::checkSedeCanDispatchPaidWaba($con, $id_sede);
        if (!$guardMoraApprove['allowed']) {
            echo json_encode([
                'status'            => 'error',
                'code'              => 'SUSPENDIDA_POR_MORA',
                'message'           => $guardMoraApprove['message'],
                'deuda_vencida_usd' => $guardMoraApprove['deuda_vencida_usd'],
                'ordenes_vencidas'  => $guardMoraApprove['ordenes_vencidas'],
            ]);
            exit;
        }

        if (!empty($_POST['hora_programada'])) {
            $hp_raw = trim((string)$_POST['hora_programada']);
            if (preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9])(:[0-5][0-9])?$/', $hp_raw)) {
                if (strlen($hp_raw) === 5) {
                    $hp_raw .= ':00';
                }
                $stmtHp = $con->prepare('UPDATE campanas_difusion SET hora_programada = ? WHERE id = ?');
                if ($stmtHp) {
                    $stmtHp->bind_param('si', $hp_raw, $id_campana);
                    @$stmtHp->execute();
                    $stmtHp->close();
                }
                $camp['hora_programada'] = $hp_raw;
            }
        }

        if (isset($_FILES['header_imagen']) && intval($_FILES['header_imagen']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $upRes = starfi_validar_y_guardar_imagen_campana($_FILES['header_imagen'], $id_sede, $con, $id_usuario);
            if (!$upRes['ok']) {
                echo json_encode(['status' => 'error', 'message' => $upRes['message']]);
                exit;
            }
            $new_rel_path = $upRes['rel_path'];
            $stmtImg = $con->prepare('UPDATE campanas_difusion SET header_imagen_path = ?, header_media_id = NULL WHERE id = ?');
            if ($stmtImg) {
                $stmtImg->bind_param('si', $new_rel_path, $id_campana);
                @$stmtImg->execute();
                $stmtImg->close();
            }
            $camp['header_imagen_path'] = $new_rel_path;
            $camp['header_media_id'] = null;
        }

        $quotaApprove = starfi_compute_sede_and_campaign_daily_quota(
            $con,
            $id_sede,
            $id_campana,
            intval($camp['cuota_diaria_programada'] ?? 0)
        );
        $limite_diario_sede = intval($quotaApprove['limite_diario_sede']);
        $cadencia_ms        = intval($quotaApprove['cadencia_ms']);
        $cuota_campana      = intval($quotaApprove['cuota_campana']);
        $tope_efectivo_hoy  = intval($quotaApprove['tope_efectivo']);
        $enviados_hoy_sede  = intval($quotaApprove['enviados_hoy_sede']);
        $enviados_hoy_camp  = intval($quotaApprove['enviados_hoy_camp']);
        $disponibles_hoy    = intval($quotaApprove['disponibles_hoy']);

        $hora_prog_camp = !empty($camp['hora_programada']) ? substr(trim((string)$camp['hora_programada']), 0, 5) : '09:00';
        $hora_actual_hm = date('H:i');
        $iniciar_inmediato = isset($_POST['iniciar_inmediato']) ? (intval($_POST['iniciar_inmediato']) === 1) : true;
        $esperar_hora_programada = (!$iniciar_inmediato && $hora_actual_hm < $hora_prog_camp);

        $nuevo_estado = ($disponibles_hoy > 0 && !$esperar_hora_programada) ? 'APROBADA_EN_PROCESO' : 'PILOTO_AUTOMATICO';
        $stmtApr = $con->prepare(
            'UPDATE campanas_difusion
             SET estado = ?,
                 aprobado_por = COALESCE(aprobado_por, ?),
                 fecha_aprobacion = COALESCE(fecha_aprobacion, NOW())
             WHERE id = ?'
        );
        if ($stmtApr) {
            $stmtApr->bind_param('sii', $nuevo_estado, $id_usuario, $id_campana);
            @$stmtApr->execute();
            $stmtApr->close();
        }

        $cola = [];
        if ($disponibles_hoy > 0 && !$esperar_hora_programada) {
            $stmtUnstick = $con->prepare(
                'UPDATE campanas_difusion_destinatarios
                 SET estado_envio = \'PENDIENTE\'
                 WHERE id_campana = ? AND estado_envio = \'PROCESANDO\' AND (id_mensaje_meta IS NULL OR id_mensaje_meta = \'\')'
            );
            if ($stmtUnstick) {
                $stmtUnstick->bind_param('i', $id_campana);
                @$stmtUnstick->execute();
                $stmtUnstick->close();
            }

            $stmtPend = $con->prepare(
                'SELECT id AS id_destinatario, id_cliente, nombre, telefono, numero_tanda, fecha_programada
                 FROM campanas_difusion_destinatarios
                 WHERE id_campana = ? AND estado_envio = \'PENDIENTE\'
                 ORDER BY numero_tanda ASC, id ASC
                 LIMIT ?'
            );
            if ($stmtPend) {
                $stmtPend->bind_param('ii', $id_campana, $disponibles_hoy);
                if (@$stmtPend->execute()) {
                    $resPend = $stmtPend->get_result();
                    if ($resPend) {
                        while ($r = $resPend->fetch_assoc()) {
                            $cola[] = $r;
                        }
                    }
                }
                $stmtPend->close();
            }

            if (empty($cola)) {
                $hay_fallidos = false;
                $stmtFalChk = $con->prepare(
                    'SELECT id FROM campanas_difusion_destinatarios
                     WHERE id_campana = ? AND estado_envio = \'FALLIDO\' AND fecha_entrega IS NULL AND fecha_lectura IS NULL AND respondido = 0
                     LIMIT 1'
                );
                if ($stmtFalChk) {
                    $stmtFalChk->bind_param('i', $id_campana);
                    if (@$stmtFalChk->execute()) {
                        $stmtFalChk->store_result();
                        $hay_fallidos = ($stmtFalChk->num_rows > 0);
                    }
                    $stmtFalChk->close();
                }

                if ($hay_fallidos) {
                    $stmtReq = $con->prepare(
                        'UPDATE campanas_difusion_destinatarios
                         SET estado_envio = \'PENDIENTE\', error_detalle = NULL, id_mensaje_meta = NULL
                         WHERE id_campana = ? AND estado_envio = \'FALLIDO\' AND fecha_entrega IS NULL AND fecha_lectura IS NULL AND respondido = 0'
                    );
                    if ($stmtReq) {
                        $stmtReq->bind_param('i', $id_campana);
                        @$stmtReq->execute();
                        $stmtReq->close();
                    }
                    recalcularMetricasCampana($con, $id_campana);

                    $stmtPend2 = $con->prepare(
                        'SELECT id AS id_destinatario, id_cliente, nombre, telefono, numero_tanda, fecha_programada
                         FROM campanas_difusion_destinatarios
                         WHERE id_campana = ? AND estado_envio = \'PENDIENTE\'
                         ORDER BY numero_tanda ASC, id ASC
                         LIMIT ?'
                    );
                    if ($stmtPend2) {
                        $stmtPend2->bind_param('ii', $id_campana, $disponibles_hoy);
                        if (@$stmtPend2->execute()) {
                            $resPend2 = $stmtPend2->get_result();
                            if ($resPend2) {
                                while ($r2 = $resPend2->fetch_assoc()) {
                                    $cola[] = $r2;
                                }
                            }
                        }
                        $stmtPend2->close();
                    }
                }
            }
        }

        $camp_despues = obtenerCampanaPorId($con, $id_campana) ?? array_merge($camp, ['estado' => $nuevo_estado]);
        registrar_auditoria(
            'campanas',
            'APROBAR_CAMPANA',
            "Aprobación e inicio de campaña #{$id_campana}: {$camp['nombre_campana']}",
            $datos_anteriores_camp,
            $camp_despues,
            $con,
            $id_usuario,
            $id_sede
        );

        echo json_encode([
            'status' => 'success',
            'id_campana' => $id_campana,
            'nombre_campana' => $camp['nombre_campana'],
            'template_name' => $camp['template_name'],
            'template_language' => $camp['template_language'] ?? 'es',
            'header_format' => $camp['header_format'] ?? 'IMAGE',
            'cadencia_ms' => $cadencia_ms,
            'disponibles_hoy' => $disponibles_hoy,
            'hora_programada' => $hora_prog_camp,
            'esperando_hora' => $esperar_hora_programada,
            'total_tandas' => intval($camp['total_tandas'] ?? 1),
            'piloto_automatico' => intval($camp['piloto_automatico'] ?? 1),
            'cola_envio' => $cola
        ]);
        break;

    // =========================================================================
    // 4.2 RECHAZAR / CANCELAR CAMPAÑA PENDIENTE DE APROBACIÓN (CON FOR UPDATE)
    // =========================================================================
    case 'reject_campaign':
        $id_campana = intval($_POST['id_campana'] ?? 0);
        $resRej = starfi_reject_pending_campaign_tx($con, $id_campana, $id_usuario, $es_global, $id_sede_usuario);
        if (($resRej['status'] ?? '') !== 'success' && !empty($resRej['http_code'])) {
            http_response_code(intval($resRej['http_code']));
        }
        echo json_encode($resRej);
        break;

    // =========================================================================
    // 4.2A ELIMINAR CAMPAÑA (SOLO PENDIENTE_APROBACION SIN ENVÍOS REALES)
    // =========================================================================
    case 'delete_campaign':
        $id_campana = intval($_POST['id_campana'] ?? 0);
        $resDel = starfi_delete_campaign_tx($con, $id_campana, $id_usuario, $es_global, $id_sede_usuario);
        if (($resDel['status'] ?? '') !== 'success' && !empty($resDel['http_code'])) {
            http_response_code(intval($resDel['http_code']));
        }
        echo json_encode($resDel);
        break;

    // =========================================================================
    // 4.2B EDITAR / REAJUSTAR CAMPAÑA ANTES DE APROBAR
    // =========================================================================
    case 'edit_pending_campaign':
        $id_campana = intval($_POST['id_campana'] ?? 0);
        if ($id_campana <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'ID de campaña inválido.']);
            exit;
        }
        $camp = obtenerCampanaPorId($con, $id_campana);
        if (!$camp) {
            echo json_encode(['status' => 'error', 'message' => 'Campaña no encontrada.']);
            exit;
        }
        $datos_anteriores_edit = $camp;
        $id_sede = intval($camp['id_sede']);
        if (!$es_global && $id_sede_usuario > 0 && $id_sede !== $id_sede_usuario) {
            echo json_encode(['status' => 'error', 'message' => 'Acceso denegado: solo puede editar campañas de su propia sede.']);
            exit;
        }
        if (in_array(strtoupper(trim((string)($camp['estado'] ?? ''))), ['ANULADA', 'CANCELADA'], true)) {
            http_response_code(409);
            echo json_encode(['status' => 'error', 'code' => 'CAMPANA_ANULADA', 'message' => 'No es posible editar una campaña que fue anulada.']);
            exit;
        }

        // Validar imagen si fue adjuntada antes de aplicar mutaciones
        $new_rel_path_edit = null;
        if (isset($_FILES['header_imagen']) && intval($_FILES['header_imagen']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $upRes = starfi_validar_y_guardar_imagen_campana($_FILES['header_imagen'], $id_sede, $con, $id_usuario);
            if (!$upRes['ok']) {
                echo json_encode(['status' => 'error', 'message' => $upRes['message']]);
                exit;
            }
            $new_rel_path_edit = $upRes['rel_path'];
        }

        $nuevo_nombre = trim((string)($_POST['nombre_campana'] ?? $camp['nombre_campana']));
        if ($nuevo_nombre === '') {
            $nuevo_nombre = (string)$camp['nombre_campana'];
        }
        $quotaEditSede = starfi_compute_sede_and_campaign_daily_quota($con, $id_sede, $id_campana, 0);
        $limite_diario_sede_edit = intval($quotaEditSede['limite_diario_sede']);
        $nueva_cuota_diaria = max(1, min($limite_diario_sede_edit, intval($_POST['cuota_diaria_programada'] ?? ($camp['cuota_diaria_programada'] ?: $limite_diario_sede_edit))));
        $nueva_hora_raw = trim((string)($_POST['hora_programada'] ?? ($camp['hora_programada'] ?: '09:00:00')));
        if (!preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9])(:[0-5][0-9])?$/', $nueva_hora_raw)) {
            $nueva_hora_raw = '09:00:00';
        } elseif (strlen($nueva_hora_raw) === 5) {
            $nueva_hora_raw .= ':00';
        }
        $nuevo_piloto = isset($_POST['piloto_automatico']) ? (intval($_POST['piloto_automatico']) === 1 ? 1 : 0) : intval($camp['piloto_automatico'] ?? 1);
        $nuevo_presupuesto = max(0, floatval($_POST['presupuesto_max_usd'] ?? ($camp['presupuesto_max_usd'] ?? 0)));
        $tope_destinatarios = intval($_POST['tope_destinatarios'] ?? 0);
        $cuota_por_sede_recorte = intval($_POST['cuota_por_sede'] ?? 0);

        $total_recortados_eliminados = 0;

        // 1. Recorte por cuota por sede con sentencias preparadas
        if ($cuota_por_sede_recorte > 0) {
            $conteo_s = [];
            $ids_eliminar = [];
            $stmtAllD = $con->prepare(
                'SELECT d.id, COALESCE(c.id_sede, 0) AS id_sede_cli
                 FROM campanas_difusion_destinatarios d
                 LEFT JOIN clientes_contactos c ON c.id = d.id_cliente
                 WHERE d.id_campana = ? AND d.estado_envio = \'PENDIENTE\'
                 ORDER BY d.id ASC'
            );
            if ($stmtAllD) {
                $stmtAllD->bind_param('i', $id_campana);
                if (@$stmtAllD->execute()) {
                    $resAllD = $stmtAllD->get_result();
                    if ($resAllD) {
                        while ($rd = $resAllD->fetch_assoc()) {
                            $sc = intval($rd['id_sede_cli']);
                            if (!isset($conteo_s[$sc])) {
                                $conteo_s[$sc] = 0;
                            }
                            if ($conteo_s[$sc] < $cuota_por_sede_recorte) {
                                $conteo_s[$sc]++;
                            } else {
                                $ids_eliminar[] = intval($rd['id']);
                            }
                        }
                    }
                }
                $stmtAllD->close();
            }

            if (!empty($ids_eliminar)) {
                foreach (array_chunk($ids_eliminar, 400) as $chunk_del) {
                    $placeholders = implode(',', array_fill(0, count($chunk_del), '?'));
                    $types_del = 'i' . str_repeat('i', count($chunk_del));
                    $params_del = array_merge([$id_campana], $chunk_del);
                    $stmtDelChunk = $con->prepare(
                        'DELETE FROM campanas_difusion_destinatarios WHERE id_campana = ? AND estado_envio = \'PENDIENTE\' AND id IN (' . $placeholders . ')'
                    );
                    if ($stmtDelChunk) {
                        $stmtDelChunk->bind_param($types_del, ...$params_del);
                        if (@$stmtDelChunk->execute()) {
                            $total_recortados_eliminados += max(0, intval($stmtDelChunk->affected_rows));
                        }
                        $stmtDelChunk->close();
                    }
                }
            }
        }

        // 2. Recorte al tope total de destinatarios con sentencias preparadas
        $costo_unit = floatval($camp['costo_unitario_usd'] ?: 0.0770);
        if ($nuevo_presupuesto > 0 && $costo_unit > 0) {
            $max_pres = intval(floor(($nuevo_presupuesto + 0.00001) / $costo_unit));
            if ($max_pres > 0 && ($tope_destinatarios <= 0 || $max_pres < $tope_destinatarios)) {
                $tope_destinatarios = $max_pres;
            }
        }

        if ($tope_destinatarios > 0) {
            $keep_ids = [];
            $stmtKeep = $con->prepare(
                'SELECT id FROM campanas_difusion_destinatarios
                 WHERE id_campana = ?
                 ORDER BY FIELD(estado_envio, \'RESPONDIDO\',\'LEIDO\',\'ENTREGADO\',\'ENVIADO\',\'PENDIENTE\',\'FALLIDO\'), id ASC
                 LIMIT ?'
            );
            if ($stmtKeep) {
                $stmtKeep->bind_param('ii', $id_campana, $tope_destinatarios);
                if (@$stmtKeep->execute()) {
                    $resKeep = $stmtKeep->get_result();
                    if ($resKeep) {
                        while ($rk = $resKeep->fetch_assoc()) {
                            $keep_ids[] = intval($rk['id']);
                        }
                    }
                }
                $stmtKeep->close();
            }

            if (!empty($keep_ids)) {
                $keep_map = array_flip($keep_ids);
                $del_ids = [];
                $stmtAllP = $con->prepare('SELECT id FROM campanas_difusion_destinatarios WHERE id_campana = ? AND estado_envio = \'PENDIENTE\'');
                if ($stmtAllP) {
                    $stmtAllP->bind_param('i', $id_campana);
                    if (@$stmtAllP->execute()) {
                        $resAllP = $stmtAllP->get_result();
                        if ($resAllP) {
                            while ($rp = $resAllP->fetch_assoc()) {
                                $pid = intval($rp['id']);
                                if (!isset($keep_map[$pid])) {
                                    $del_ids[] = $pid;
                                }
                            }
                        }
                    }
                    $stmtAllP->close();
                }

                if (!empty($del_ids)) {
                    foreach (array_chunk($del_ids, 400) as $chunk_del) {
                        $placeholders = implode(',', array_fill(0, count($chunk_del), '?'));
                        $types_del = 'i' . str_repeat('i', count($chunk_del));
                        $params_del = array_merge([$id_campana], $chunk_del);
                        $stmtDelChunk = $con->prepare(
                            'DELETE FROM campanas_difusion_destinatarios WHERE id_campana = ? AND estado_envio = \'PENDIENTE\' AND id IN (' . $placeholders . ')'
                        );
                        if ($stmtDelChunk) {
                            $stmtDelChunk->bind_param($types_del, ...$params_del);
                            if (@$stmtDelChunk->execute()) {
                                $total_recortados_eliminados += max(0, intval($stmtDelChunk->affected_rows));
                            }
                            $stmtDelChunk->close();
                        }
                    }
                }
            }
        }

        // 3. Reasignar numero_tanda y fecha_programada a los PENDIENTE respetando el límite diario de la sede
        $quotaEditPlan = starfi_compute_sede_and_campaign_daily_quota($con, $id_sede, $id_campana, $nueva_cuota_diaria);
        $ritmo_diario_efectivo = max(1, intval($quotaEditPlan['tope_efectivo']));
        $cupo_hoy = intval($quotaEditPlan['disponibles_hoy']);

        $pend_ids = [];
        $stmtPendIds = $con->prepare('SELECT id FROM campanas_difusion_destinatarios WHERE id_campana = ? AND estado_envio = \'PENDIENTE\' ORDER BY id ASC');
        if ($stmtPendIds) {
            $stmtPendIds->bind_param('i', $id_campana);
            if (@$stmtPendIds->execute()) {
                $resPendIds = $stmtPendIds->get_result();
                if ($resPendIds) {
                    while ($r_pi = $resPendIds->fetch_assoc()) {
                        $pend_ids[] = intval($r_pi['id']);
                    }
                }
            }
            $stmtPendIds->close();
        }

        $total_pend = count($pend_ids);
        $cursor_p = 0;
        $num_tanda_actual = 1;
        $dia_offset = 0;

        if ($total_pend > 0) {
            if ($cupo_hoy > 0) {
                $slice_1 = array_slice($pend_ids, 0, $cupo_hoy);
                if (!empty($slice_1)) {
                    $fecha_t1 = date('Y-m-d');
                    $tanda_uno = 1;
                    foreach (array_chunk($slice_1, 400) as $ch_1) {
                        $ph1 = implode(',', array_fill(0, count($ch_1), '?'));
                        $types1 = 'is' . str_repeat('i', count($ch_1));
                        $params1 = array_merge([$tanda_uno, $fecha_t1], $ch_1);
                        $stmtUpT1 = $con->prepare('UPDATE campanas_difusion_destinatarios SET numero_tanda = ?, fecha_programada = ? WHERE id IN (' . $ph1 . ')');
                        if ($stmtUpT1) {
                            $stmtUpT1->bind_param($types1, ...$params1);
                            @$stmtUpT1->execute();
                            $stmtUpT1->close();
                        }
                    }
                    $cursor_p += count($slice_1);
                    $num_tanda_actual = 2;
                    $dia_offset = 1;
                }
            } else {
                $dia_offset = 1;
            }

            while ($cursor_p < $total_pend) {
                $slice_t = array_slice($pend_ids, $cursor_p, $ritmo_diario_efectivo);
                if (empty($slice_t)) {
                    break;
                }
                $fecha_t = date('Y-m-d', strtotime("+{$dia_offset} days"));
                foreach (array_chunk($slice_t, 400) as $ch_t) {
                    $phT = implode(',', array_fill(0, count($ch_t), '?'));
                    $typesT = 'is' . str_repeat('i', count($ch_t));
                    $paramsT = array_merge([$num_tanda_actual, $fecha_t], $ch_t);
                    $stmtUpTn = $con->prepare('UPDATE campanas_difusion_destinatarios SET numero_tanda = ?, fecha_programada = ? WHERE id IN (' . $phT . ')');
                    if ($stmtUpTn) {
                        $stmtUpTn->bind_param($typesT, ...$paramsT);
                        @$stmtUpTn->execute();
                        $stmtUpTn->close();
                    }
                }
                $cursor_p += count($slice_t);
                $num_tanda_actual++;
                $dia_offset++;
            }
        }

        $nuevas_tandas_totales = max(1, ($num_tanda_actual > 1 ? $num_tanda_actual - 1 : 1));

        recalcularMetricasCampana($con, $id_campana);
        $nuevo_total_dest = 0;
        $nuevo_pend_dest = 0;
        $stmtCnt = $con->prepare('SELECT COUNT(*) AS tot, COALESCE(SUM(CASE WHEN estado_envio = \'PENDIENTE\' THEN 1 ELSE 0 END), 0) AS pend FROM campanas_difusion_destinatarios WHERE id_campana = ?');
        if ($stmtCnt) {
            $stmtCnt->bind_param('i', $id_campana);
            if (@$stmtCnt->execute()) {
                $resCnt = $stmtCnt->get_result();
                if ($resCnt && ($rcnt = $resCnt->fetch_assoc())) {
                    $nuevo_total_dest = intval($rcnt['tot']);
                    $nuevo_pend_dest = intval($rcnt['pend']);
                }
            }
            $stmtCnt->close();
        }
        $nuevo_costo_est = round($nuevo_total_dest * $costo_unit, 4);

        // Construir UPDATE parametrizado para campanas_difusion
        $upd_sets = [
            'nombre_campana = ?',
            'cuota_diaria_programada = ?',
            'total_tandas = ?',
            'hora_programada = ?',
            'piloto_automatico = ?',
            'presupuesto_max_usd = ?',
            'total_destinatarios = ?',
            'pendientes = ?',
            'costo_estimado_usd = ?'
        ];
        $upd_types = 'siisidiid';
        $upd_vals = [
            $nuevo_nombre,
            $nueva_cuota_diaria,
            $nuevas_tandas_totales,
            $nueva_hora_raw,
            $nuevo_piloto,
            $nuevo_presupuesto,
            $nuevo_total_dest,
            $nuevo_pend_dest,
            $nuevo_costo_est
        ];

        if (!empty($_POST['param_cuerpo']) || !empty($_POST['param_eslogan'])) {
            $p_cuerpo = sanitizeMetaTemplateParam($_POST['param_cuerpo'] ?? $camp['param_cuerpo'], true);
            $p_eslogan = sanitizeMetaTemplateParam($_POST['param_eslogan'] ?? $camp['param_eslogan'], true);
            $upd_sets[] = 'param_cuerpo = ?';
            $upd_sets[] = 'param_eslogan = ?';
            $upd_types .= 'ss';
            $upd_vals[] = $p_cuerpo;
            $upd_vals[] = $p_eslogan;

            $tpl_json_curr = !empty($camp['template_params_json']) ? json_decode((string)$camp['template_params_json'], true) : [];
            if (is_array($tpl_json_curr) && isset($tpl_json_curr['body_params']) && is_array($tpl_json_curr['body_params'])) {
                if (count($tpl_json_curr['body_params']) >= 3) {
                    $tpl_json_curr['body_params'][1] = $p_cuerpo;
                    $tpl_json_curr['body_params'][2] = $p_eslogan;
                } elseif (count($tpl_json_curr['body_params']) === 2) {
                    $tpl_json_curr['body_params'][0] = $p_cuerpo;
                    $tpl_json_curr['body_params'][1] = $p_eslogan;
                } elseif (count($tpl_json_curr['body_params']) === 1) {
                    $tpl_json_curr['body_params'][0] = $p_cuerpo;
                }
                $json_upd_str = json_encode($tpl_json_curr, JSON_UNESCAPED_UNICODE);
                $upd_sets[] = 'template_params_json = ?';
                $upd_types .= 's';
                $upd_vals[] = $json_upd_str;
            }
        }

        if ($new_rel_path_edit !== null) {
            $upd_sets[] = 'header_imagen_path = ?';
            $upd_sets[] = 'header_media_id = NULL';
            $upd_types .= 's';
            $upd_vals[] = $new_rel_path_edit;
        }

        $upd_types .= 'i';
        $upd_vals[] = $id_campana;

        $stmtUpdCamp = $con->prepare('UPDATE campanas_difusion SET ' . implode(', ', $upd_sets) . ' WHERE id = ?');
        if ($stmtUpdCamp) {
            $stmtUpdCamp->bind_param($upd_types, ...$upd_vals);
            if (!@$stmtUpdCamp->execute()) {
                starfi_log_exception('campanas', 'Error actualizando campaña en edit_pending_campaign', ['error' => $stmtUpdCamp->error]);
            }
            $stmtUpdCamp->close();
        }

        $datos_nuevos_edit = obtenerCampanaPorId($con, $id_campana) ?? ['id' => $id_campana];
        $datos_nuevos_edit['destinatarios_recortados_eliminados'] = $total_recortados_eliminados;

        registrar_auditoria(
            'campanas',
            'EDITAR_CAMPANA',
            "Edición de campaña #{$id_campana}: {$nuevo_nombre} ({$nuevo_total_dest} contactos, {$nuevas_tandas_totales} tandas)",
            $datos_anteriores_edit,
            $datos_nuevos_edit,
            $con,
            $id_usuario,
            $id_sede
        );

        echo json_encode([
            'status' => 'success',
            'message' => "Campaña actualizada: {$nuevo_total_dest} contactos en {$nuevas_tandas_totales} tanda(s) de hasta {$nueva_cuota_diaria}/día (\${$nuevo_costo_est} USD).",
            'id_campana' => $id_campana,
            'total_destinatarios' => $nuevo_total_dest,
            'cuota_diaria_programada' => $nueva_cuota_diaria,
            'total_tandas' => $nuevas_tandas_totales,
            'costo_estimado_usd' => $nuevo_costo_est
        ]);
        break;

    // =========================================================================
    // 4.3 ALTERNAR PILOTO AUTOMÁTICO DIARIO DE UNA CAMPAÑA
    // =========================================================================
    case 'toggle_autopilot':
        $id_campana = intval($_POST['id_campana'] ?? 0);
        $activo = intval($_POST['piloto_automatico'] ?? 1) === 1 ? 1 : 0;
        if ($id_campana > 0) {
            $camp_ant = obtenerCampanaPorId($con, $id_campana);
            if ($camp_ant) {
                $id_sede_t = intval($camp_ant['id_sede']);
                if (!$es_global && $id_sede_usuario > 0 && $id_sede_t !== $id_sede_usuario) {
                    echo json_encode(['status' => 'error', 'message' => 'Acceso denegado a campaña de otra sede.']);
                    exit;
                }
                if (in_array(strtoupper(trim((string)($camp_ant['estado'] ?? ''))), ['ANULADA', 'CANCELADA'], true)) {
                    http_response_code(409);
                    echo json_encode(['status' => 'error', 'code' => 'CAMPANA_ANULADA', 'message' => 'No es posible activar Piloto Automático en una campaña anulada.']);
                    exit;
                }
                $stmtTog = $con->prepare('UPDATE campanas_difusion SET piloto_automatico = ? WHERE id = ?');
                if ($stmtTog) {
                    $stmtTog->bind_param('ii', $activo, $id_campana);
                    @$stmtTog->execute();
                    $stmtTog->close();
                }
                registrar_auditoria(
                    'campanas',
                    'TOGGLE_PILOTO_AUTOMATICO',
                    "Cambio de Piloto Automático en campaña #{$id_campana} a " . ($activo ? 'ACTIVO' : 'INACTIVO'),
                    ['id_campana' => $id_campana, 'piloto_automatico' => intval($camp_ant['piloto_automatico'] ?? 1)],
                    ['id_campana' => $id_campana, 'piloto_automatico' => $activo],
                    $con,
                    $id_usuario,
                    $id_sede_t
                );
            }
        }
        echo json_encode(['status' => 'success', 'piloto_automatico' => $activo]);
        break;

    // =========================================================================
    // 4.3B [OT 3/5] PAUSAR, REANUDAR Y ANULAR DIFUSIÓN ACTIVA CON FOR UPDATE
    // =========================================================================
    case 'pause_active_campaign':
        $id_campana = intval($_POST['id_campana'] ?? 0);
        $motivo_opc = trim((string)($_POST['motivo'] ?? ''));
        $resPause = starfi_pause_active_campaign_tx($con, $id_campana, $id_usuario, $es_global, $id_sede_usuario, $motivo_opc);
        if (($resPause['status'] ?? '') !== 'success' && !empty($resPause['http_code'])) {
            http_response_code(intval($resPause['http_code']));
        }
        echo json_encode($resPause);
        break;

    case 'resume_paused_campaign':
        $id_campana = intval($_POST['id_campana'] ?? 0);
        $resResume = starfi_resume_paused_campaign_tx($con, $id_campana, $id_usuario, $es_global, $id_sede_usuario);
        if (($resResume['status'] ?? '') !== 'success' && !empty($resResume['http_code'])) {
            http_response_code(intval($resResume['http_code']));
        }
        echo json_encode($resResume);
        break;

    case 'cancel_active_campaign':
        $id_campana = intval($_POST['id_campana'] ?? 0);
        $motivo_req = trim((string)($_POST['motivo_anulacion'] ?? ($_POST['motivo'] ?? '')));
        $resCancel = starfi_cancel_active_campaign_tx($con, $id_campana, $motivo_req, $id_usuario, $es_global, $id_sede_usuario);
        if (($resCancel['status'] ?? '') !== 'success' && !empty($resCancel['http_code'])) {
            http_response_code(intval($resCancel['http_code']));
        }
        echo json_encode($resCancel);
        break;

    // =========================================================================
    // 4.4 CONSULTAR SI HAY LOTES PENDIENTES HOY DE CAMPAÑAS APROBADAS EN PILOTO AUTOMÁTICO
    // =========================================================================
    case 'check_autopilot_due':
        $stmtUnstickAp = $con->prepare(
            'UPDATE campanas_difusion_destinatarios d
             INNER JOIN campanas_difusion c ON c.id = d.id_campana
             SET d.estado_envio = \'PENDIENTE\'
             WHERE d.estado_envio = \'PROCESANDO\'
               AND (d.id_mensaje_meta IS NULL OR d.id_mensaje_meta = \'\')
               AND d.fecha_envio < DATE_SUB(NOW(), INTERVAL 3 MINUTE)
               AND c.estado NOT IN (\'ANULADA\', \'CANCELADA\')'
        );
        if ($stmtUnstickAp) {
            @$stmtUnstickAp->execute();
            $stmtUnstickAp->close();
        }

        $filtro_sede = intval($_GET['id_sede'] ?? $_POST['id_sede'] ?? 0);
        if (!$es_global && $id_sede_usuario > 0) {
            $filtro_sede = $id_sede_usuario;
        }

        if ($filtro_sede > 0) {
            $stmtAp = $con->prepare(
                'SELECT c.id, c.id_sede, c.nombre_campana, c.cuota_diaria_programada, c.hora_programada, c.pendientes, c.total_tandas
                 FROM campanas_difusion c
                 WHERE c.piloto_automatico = 1
                   AND c.aprobado_por IS NOT NULL
                   AND c.pendientes > 0
                   AND c.estado IN (\'PILOTO_AUTOMATICO\',\'EN_COLA_DIARIA\',\'APROBADA_EN_PROCESO\',\'PAUSADA_CUOTA_DIARIA\')
                   AND IFNULL(c.hora_programada, \'00:00:00\') <= CURTIME()
                   AND NOT EXISTS (
                       SELECT 1 FROM campanas_difusion_destinatarios d_act
                       WHERE d_act.id_campana = c.id
                         AND d_act.fecha_envio >= DATE_SUB(NOW(), INTERVAL 90 SECOND)
                   )
                   AND c.id_sede = ?
                 ORDER BY c.id ASC'
            );
            if ($stmtAp) {
                $stmtAp->bind_param('i', $filtro_sede);
            }
        } else {
            $stmtAp = $con->prepare(
                'SELECT c.id, c.id_sede, c.nombre_campana, c.cuota_diaria_programada, c.hora_programada, c.pendientes, c.total_tandas
                 FROM campanas_difusion c
                 WHERE c.piloto_automatico = 1
                   AND c.aprobado_por IS NOT NULL
                   AND c.pendientes > 0
                   AND c.estado IN (\'PILOTO_AUTOMATICO\',\'EN_COLA_DIARIA\',\'APROBADA_EN_PROCESO\',\'PAUSADA_CUOTA_DIARIA\')
                   AND IFNULL(c.hora_programada, \'00:00:00\') <= CURTIME()
                   AND NOT EXISTS (
                       SELECT 1 FROM campanas_difusion_destinatarios d_act
                       WHERE d_act.id_campana = c.id
                         AND d_act.fecha_envio >= DATE_SUB(NOW(), INTERVAL 90 SECOND)
                   )
                 ORDER BY c.id ASC'
            );
        }

        $ap_rows = [];
        if ($stmtAp) {
            if (@$stmtAp->execute()) {
                $resAp = $stmtAp->get_result();
                if ($resAp) {
                    while ($cap = $resAp->fetch_assoc()) {
                        $ap_rows[] = $cap;
                    }
                }
            }
            $stmtAp->close();
        }

        $campanas_listas = [];
        foreach ($ap_rows as $cap) {
            $sid = intval($cap['id_sede']);
            $cid = intval($cap['id']);
            $guardAp = WabaBillingGuardService::checkSedeCanDispatchPaidWaba($con, $sid);
            if (!$guardAp['allowed']) {
                continue;
            }
            $quotaAp = starfi_compute_sede_and_campaign_daily_quota(
                $con,
                $sid,
                $cid,
                intval($cap['cuota_diaria_programada'] ?? 0)
            );
            $disp_hoy = intval($quotaAp['disponibles_hoy']);
            $cad_sede = intval($quotaAp['cadencia_ms']);
            if ($disp_hoy > 0) {
                $campanas_listas[] = [
                    'id_campana' => $cid,
                    'nombre_campana' => $cap['nombre_campana'],
                    'disponibles_hoy' => min($disp_hoy, intval($cap['pendientes'])),
                    'cadencia_ms' => $cad_sede
                ];
            }
        }
        echo json_encode(['status' => 'success', 'autopilot_campaigns' => $campanas_listas]);
        break;

    // =========================================================================
    // 5. DESPACHAR UN DESTINATARIO DE LA COLA (CON ESCUDO ANTI-FATIGA 24H EN BACKEND)
    // =========================================================================
    case 'dispatch_queue_item':
        $id_campana = intval($_POST['id_campana'] ?? 0);
        $id_destinatario = intval($_POST['id_destinatario'] ?? 0);
        $language_code = trim((string)($_POST['language_code'] ?? 'es')) ?: 'es';

        if ($id_campana <= 0 || $id_destinatario <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'Parámetros de cola inválidos.']);
            exit;
        }

        $camp = obtenerCampanaPorId($con, $id_campana);
        $dest = null;
        $stmtDest = $con->prepare('SELECT * FROM campanas_difusion_destinatarios WHERE id = ? AND id_campana = ? LIMIT 1');
        if ($stmtDest) {
            $stmtDest->bind_param('ii', $id_destinatario, $id_campana);
            if (@$stmtDest->execute()) {
                $resDest = $stmtDest->get_result();
                if ($resDest && $resDest->num_rows > 0) {
                    $dest = $resDest->fetch_assoc();
                }
            }
            $stmtDest->close();
        }

        if (!$camp || !$dest) {
            echo json_encode(['status' => 'error', 'message' => 'No se encontró la campaña o el destinatario.']);
            exit;
        }
        $dest_antes = $dest;
        $id_sede = intval($camp['id_sede']);
        if (!$es_global && $id_sede_usuario > 0 && $id_sede !== $id_sede_usuario) {
            echo json_encode(['status' => 'error', 'message' => 'Acceso denegado: esta campaña pertenece a otra sede.']);
            exit;
        }

        $hotCheck = starfi_check_campaign_hot_dispatch_allowed($con, $id_campana);
        if (!$hotCheck['allowed']) {
            echo json_encode($hotCheck);
            exit;
        }
        $guardMoraDisp = WabaBillingGuardService::checkSedeCanDispatchPaidWaba($con, $id_sede);
        if (!$guardMoraDisp['allowed']) {
            echo json_encode([
                'status'            => 'mora_blocked',
                'code'              => 'SUSPENDIDA_POR_MORA',
                'costo_usd'         => 0.0000,
                'deuda_vencida_usd' => $guardMoraDisp['deuda_vencida_usd'],
                'message'           => $guardMoraDisp['message']
            ]);
            exit;
        }

        $quotaDisp = starfi_compute_sede_and_campaign_daily_quota(
            $con,
            $id_sede,
            $id_campana,
            intval($camp['cuota_diaria_programada'] ?? 0)
        );
        $limite_diario_sede = intval($quotaDisp['limite_diario_sede']);
        $cuota_campana      = intval($quotaDisp['cuota_campana']);
        $tope_efectivo_disp = intval($quotaDisp['tope_efectivo']);
        $limite_diario      = $limite_diario_sede;
        $enviados_hoy_sede  = intval($quotaDisp['enviados_hoy_sede']);
        $enviados_hoy_camp  = intval($quotaDisp['enviados_hoy_camp']);
        $enviados_hoy       = $enviados_hoy_sede;

        if (intval($quotaDisp['disponibles_hoy']) <= 0 || $enviados_hoy_sede >= $limite_diario_sede || $enviados_hoy_camp >= $tope_efectivo_disp) {
            $est_pausa = (intval($camp['piloto_automatico'] ?? 1) === 1) ? 'PILOTO_AUTOMATICO' : 'PAUSADA_CUOTA_DIARIA';
            $stmtPausa = $con->prepare('UPDATE campanas_difusion SET estado = ? WHERE id = ? AND estado NOT IN (\'PAUSADA_MANUAL\', \'ANULADA\', \'CANCELADA\')');
            if ($stmtPausa) {
                $stmtPausa->bind_param('si', $est_pausa, $id_campana);
                @$stmtPausa->execute();
                $stmtPausa->close();
            }
            registrar_auditoria(
                'campanas',
                'PAUSAR_CUOTA_DIARIA',
                "Tanda diaria completada ({$tope_efectivo_disp} msgs/día) en campaña #{$id_campana}",
                ['id_campana' => $id_campana, 'estado' => $camp['estado']],
                ['id_campana' => $id_campana, 'estado' => $est_pausa],
                $con,
                $id_usuario,
                $id_sede
            );
            echo json_encode([
                'status' => 'quota_reached',
                'message' => "Tanda diaria completada ({$tope_efectivo_disp} msgs/día). Los destinatarios restantes quedan programados en Piloto Automático para la siguiente tanda diaria."
            ]);
            exit;
        }

        $presupuesto_max = floatval($camp['presupuesto_max_usd']);
        $costo_unit = floatval($camp['costo_unitario_usd']);
        $costo_actual = floatval($camp['costo_real_usd']);
        if ($presupuesto_max > 0 && ($costo_actual + $costo_unit) > ($presupuesto_max + 0.0001)) {
            $stmtBud = $con->prepare('UPDATE campanas_difusion SET estado = \'TOPE_PRESUPUESTO\' WHERE id = ? AND estado NOT IN (\'PAUSADA_MANUAL\', \'ANULADA\', \'CANCELADA\')');
            if ($stmtBud) {
                $stmtBud->bind_param('i', $id_campana);
                @$stmtBud->execute();
                $stmtBud->close();
            }
            registrar_auditoria(
                'campanas',
                'PAUSAR_TOPE_PRESUPUESTO',
                "Tope de presupuesto alcanzado en campaña #{$id_campana}",
                ['id_campana' => $id_campana, 'estado' => $camp['estado'], 'costo_real_usd' => $costo_actual],
                ['id_campana' => $id_campana, 'estado' => 'TOPE_PRESUPUESTO', 'presupuesto_max_usd' => $presupuesto_max],
                $con,
                $id_usuario,
                $id_sede
            );
            echo json_encode([
                'status' => 'budget_reached',
                'message' => 'Se alcanzó el tope de presupuesto asignado a la campaña ($' . number_format($presupuesto_max, 2) . ' USD).'
            ]);
            exit;
        }

        $linea = null;
        $stmtLin = $con->prepare(
            'SELECT l.id, l.meta_app_id, l.id_negocio, l.meta_token, l.numero_telefono, COALESCE(s.id_empresa, 1) AS id_empresa, COALESCE(s.nombre_sede, \'Sede\') AS nombre_sede
             FROM lineas_whatsapp l
             LEFT JOIN sedes s ON s.id = l.id_sede
             WHERE l.id_sede = ? AND l.estado = \'ACTIVO\'
             LIMIT 1'
        );
        if ($stmtLin) {
            $stmtLin->bind_param('i', $id_sede);
            if (@$stmtLin->execute()) {
                $resLin = $stmtLin->get_result();
                if ($resLin && $resLin->num_rows > 0) {
                    $linea = $resLin->fetch_assoc();
                }
            }
            $stmtLin->close();
        }
        if (!$linea) {
            echo json_encode(['status' => 'error', 'message' => 'No hay línea activa en la sede.']);
            exit;
        }

        $id_linea = intval($linea['id']);
        $id_empresa = intval($linea['id_empresa'] ?? 1);
        $nombre_sede_actual = trim((string)($linea['nombre_sede'] ?? 'Sede'));
        $phone_id = trim((string)$linea['meta_app_id']);
        $waba_id_linea = trim((string)($linea['id_negocio'] ?? ''));
        $token = starfi_resolve_meta_oauth_token($linea['meta_token'] ?? '');

        if ($phone_id === '' || $token === '' || $token === 'temp_token') {
            echo json_encode([
                'status'  => 'error',
                'code'    => 'OMITIDO_SIN_TOKEN',
                'message' => 'Despacho omitido: la línea de la sede no dispone de un Token OAuth válido de Meta Graph API.'
            ]);
            exit;
        }

        if ($waba_id_linea !== '' && $token !== '' && $token !== 'temp_token' && intval($camp['enviados'] ?? 0) === 0 && empty($waba_sub_cache['waba_sub_verified_' . $waba_id_linea])) {
            $ch_sub = curl_init("https://graph.facebook.com/{$apiVerGlobal}/{$waba_id_linea}/subscribed_apps");
            curl_setopt($ch_sub, CURLOPT_POST, true);
            curl_setopt($ch_sub, CURLOPT_HTTPHEADER, ["Authorization: Bearer {$token}"]);
            curl_setopt($ch_sub, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch_sub, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch_sub, CURLOPT_CONNECTTIMEOUT, 3);
            curl_setopt($ch_sub, CURLOPT_TIMEOUT, 3);
            @curl_exec($ch_sub);
            curl_close($ch_sub);
        }

        $telefono_limpio = normalizeVenezuelanPhone($dest['telefono']);
        $template_name = trim((string)($camp['template_name'] ?: 'starfi_difusion_directa'));

        if (strtoupper(trim((string)($dest['estado_envio'] ?? ''))) !== 'PENDIENTE' || !empty($dest['id_mensaje_meta'])) {
            echo json_encode([
                'status' => 'already_processed',
                'skipped' => true,
                'telefono' => $telefono_limpio,
                'message' => 'Este destinatario ya fue procesado por otra pestaña o lote en curso.'
            ]);
            exit;
        }

        // Reclamo atómico de la fila verificando simultáneamente que la campaña NO haya sido pausada ni anulada en caliente
        $claimed = false;
        $stmtClaim = $con->prepare(
            'UPDATE campanas_difusion_destinatarios d
             INNER JOIN campanas_difusion c ON c.id = d.id_campana
             SET d.estado_envio = \'PROCESANDO\', d.fecha_envio = NOW()
             WHERE d.id = ?
               AND d.id_campana = ?
               AND d.estado_envio = \'PENDIENTE\'
               AND (d.id_mensaje_meta IS NULL OR d.id_mensaje_meta = \'\')
               AND c.estado NOT IN (\'PAUSADA_MANUAL\', \'ANULADA\', \'CANCELADA\', \'PAUSADA_FALLO_PAGO\', \'SUSPENDIDA_POR_MORA\', \'PENDIENTE_APROBACION\')'
        );
        if ($stmtClaim) {
            $stmtClaim->bind_param('ii', $id_destinatario, $id_campana);
            if (@$stmtClaim->execute()) {
                $claimed = ($stmtClaim->affected_rows > 0);
            }
            $stmtClaim->close();
        }
        if (!$claimed) {
            $hotAfterClaim = starfi_check_campaign_hot_dispatch_allowed($con, $id_campana);
            if (!$hotAfterClaim['allowed']) {
                echo json_encode($hotAfterClaim);
                exit;
            }
            echo json_encode([
                'status' => 'already_processed',
                'skipped' => true,
                'telefono' => $telefono_limpio,
                'message' => 'Destinatario tomado simultáneamente por otro proceso activo.'
            ]);
            exit;
        }

        $camp_cat = strtoupper(trim((string)($camp['categoria_meta'] ?? ($camp['template_category'] ?? 'MARKETING')))) ?: 'MARKETING';

        // ESCUDO ANTI-FATIGA 24H EN BACKEND ANTES DE DISPARAR A META GRAPH API (QA-BUG-CRM2-08 / CHK-CLD-02)
        if ($camp_cat === 'MARKETING' && starfi_check_marketing_antifatigue_24h($con, $telefono_limpio, $id_destinatario)) {
            $err_antifatiga = 'Omitido por Escudo Anti-Fatiga 24h (Meta 131049)';
            $stmtSkipFat = $con->prepare(
                'UPDATE campanas_difusion_destinatarios
                 SET estado_envio = \'OMITIDO_ANTIFATIGA\',
                     error_detalle = ?,
                     costo_usd = 0.0000
                 WHERE id = ?'
            );
            if ($stmtSkipFat) {
                $stmtSkipFat->bind_param('si', $err_antifatiga, $id_destinatario);
                @$stmtSkipFat->execute();
                $stmtSkipFat->close();
            }
            actualizarContadoresRapidosCampana($con, $id_campana);
            registrar_auditoria(
                'campanas',
                'OMITIR_DESTINATARIO_ANTIFATIGA',
                "Destinatario #{$id_destinatario} ({$telefono_limpio}) omitido por Escudo Anti-Fatiga 24h en campaña #{$id_campana}",
                ['id_destinatario' => $id_destinatario, 'estado_envio' => $dest_antes['estado_envio'], 'telefono' => $telefono_limpio],
                ['id_destinatario' => $id_destinatario, 'estado_envio' => 'OMITIDO_ANTIFATIGA', 'error_detalle' => $err_antifatiga],
                $con,
                $id_usuario,
                $id_sede
            );
            echo json_encode([
                'status' => 'already_processed',
                'skipped' => true,
                'reason' => 'antifatigue_24h',
                'telefono' => $telefono_limpio,
                'message' => $err_antifatiga
            ]);
            exit;
        }

        // Verificar anti-duplicado en la misma campaña o plantilla hoy
        $es_duplicado_hoy = false;
        $stmtDupTel = $con->prepare(
            'SELECT id FROM campanas_difusion_destinatarios
             WHERE id_campana = ?
               AND id != ?
               AND telefono = ?
               AND estado_envio IN (\'PROCESANDO\',\'ENVIADO\',\'ENTREGADO\',\'LEIDO\',\'RESPONDIDO\')
             LIMIT 1'
        );
        if ($stmtDupTel) {
            $stmtDupTel->bind_param('iis', $id_campana, $id_destinatario, $telefono_limpio);
            if (@$stmtDupTel->execute()) {
                $stmtDupTel->store_result();
                if ($stmtDupTel->num_rows > 0) {
                    $es_duplicado_hoy = true;
                }
            }
            $stmtDupTel->close();
        }

        if (!$es_duplicado_hoy) {
            $stmtDupNotif = $con->prepare(
                'SELECT id FROM notificacion_enviada
                 WHERE fecha = CURDATE()
                   AND telefono_receptor = ?
                   AND template = ?
                   AND status = \'ENVIADO\'
                 LIMIT 1'
            );
            if ($stmtDupNotif) {
                $stmtDupNotif->bind_param('ss', $telefono_limpio, $template_name);
                if (@$stmtDupNotif->execute()) {
                    $stmtDupNotif->store_result();
                    if ($stmtDupNotif->num_rows > 0) {
                        $es_duplicado_hoy = true;
                    }
                }
                $stmtDupNotif->close();
            }
        }

        if ($es_duplicado_hoy) {
            $msg_dup = 'Omitido automáticamente: número ya recibió esta difusión hoy (protección anti-duplicado).';
            $stmtSkipDup = $con->prepare(
                'UPDATE campanas_difusion_destinatarios
                 SET estado_envio = \'ENVIADO\',
                     error_detalle = ?
                 WHERE id = ?'
            );
            if ($stmtSkipDup) {
                $stmtSkipDup->bind_param('si', $msg_dup, $id_destinatario);
                @$stmtSkipDup->execute();
                $stmtSkipDup->close();
            }
            actualizarContadoresRapidosCampana($con, $id_campana);
            registrar_auditoria(
                'campanas',
                'OMITIR_DESTINATARIO_DUPLICADO',
                "Destinatario #{$id_destinatario} ({$telefono_limpio}) omitido por protección anti-duplicado en campaña #{$id_campana}",
                ['id_destinatario' => $id_destinatario, 'estado_envio' => $dest_antes['estado_envio']],
                ['id_destinatario' => $id_destinatario, 'estado_envio' => 'ENVIADO', 'error_detalle' => $msg_dup],
                $con,
                $id_usuario,
                $id_sede
            );
            echo json_encode([
                'status' => 'already_processed',
                'skipped' => true,
                'telefono' => $telefono_limpio,
                'message' => 'Número ya notificado hoy en esta campaña (duplicado evitado).'
            ]);
            exit;
        }

        $nombre_cliente = trim((string)($dest['nombre'] ?: 'Cliente'));
        $primer_nombre = explode(' ', $nombre_cliente)[0];
        if (empty($primer_nombre) || strlen($primer_nombre) < 2 || preg_match('/^\+?[0-9\s\-]+$/', $primer_nombre)) {
            $primer_nombre = 'Estimado(a) cliente';
        }
        $primer_nombre = sanitizeMetaTemplateParam($primer_nombre, false);

        $camp_lang = trim((string)($camp['template_language'] ?? '')) ?: $language_code;
        $camp_hdr_fmt = strtoupper(trim((string)($camp['header_format'] ?? 'IMAGE'))) ?: 'IMAGE';

        $resolveDynamicToken = function ($val_raw) use ($primer_nombre, $nombre_cliente, $telefono_limpio, $nombre_sede_actual) {
            $str = (string)$val_raw;
            $str = str_ireplace(['@NOMBRE_CLIENTE', '{{nombre_cliente}}'], $primer_nombre, $str);
            $str = str_ireplace(['@NOMBRE_COMPLETO', '{{nombre_completo}}'], $nombre_cliente, $str);
            $str = str_ireplace(['@TELEFONO_CLIENTE', '{{telefono_cliente}}'], $telefono_limpio, $str);
            $str = str_ireplace(['@NOMBRE_SEDE', '{{nombre_sede}}'], $nombre_sede_actual, $str);
            return sanitizeMetaTemplateParam($str, true);
        };

        $tpl_json_data = !empty($camp['template_params_json']) ? json_decode((string)$camp['template_params_json'], true) : null;
        $params_arr = [];
        $header_text_resolved = '';
        $texto_renderizado_log = '';

        if (is_array($tpl_json_data) && isset($tpl_json_data['body_params']) && is_array($tpl_json_data['body_params'])) {
            foreach ($tpl_json_data['body_params'] as $bp_raw) {
                $params_arr[] = $resolveDynamicToken($bp_raw);
            }
            if (!empty($tpl_json_data['header_text_param'])) {
                $header_text_resolved = sanitizeMetaTemplateParam($resolveDynamicToken($tpl_json_data['header_text_param']), false);
            }
            if (!empty($tpl_json_data['body_template'])) {
                $txt_r = (string)$tpl_json_data['body_template'];
                foreach ($params_arr as $idx_p => $val_p) {
                    $num_p = $idx_p + 1;
                    $txt_r = str_replace('{{' . $num_p . '}}', $val_p, $txt_r);
                }
                $texto_renderizado_log = trim($txt_r);
            }
        } else {
            $param_2 = sanitizeMetaTemplateParam($camp['param_cuerpo'], true);
            $param_3 = sanitizeMetaTemplateParam($camp['param_eslogan'], true);
            $params_arr = [$primer_nombre, $param_2, $param_3];
        }

        $url = "https://graph.facebook.com/{$apiVerGlobal}/{$phone_id}/messages";
        $headers = [
            "Authorization: Bearer {$token}",
            'Content-Type: application/json'
        ];

        $primary_lang = ($camp_lang && !in_array($camp_lang, ['es_MX', 'es_LA'], true)) ? $camp_lang : 'es';
        $lang_candidates = array_values(array_unique([$primary_lang, 'es', 'es_ES']));
        $http_code = 0;
        $curl_err = '';
        $resp_data = [];
        $first_resp_data = null;

        $needs_image_header = ($camp_hdr_fmt === 'IMAGE' || $template_name === 'starfi_difusion_directa' || !empty($camp['header_imagen_path']) || !empty($camp['header_media_id']));
        if ($camp_hdr_fmt === 'NONE' || $camp_hdr_fmt === 'TEXT') {
            $needs_image_header = false;
        }
        $header_media_id = null;
        if ($needs_image_header) {
            $header_media_id = getOrUploadCampaignHeaderMediaId($con, $camp, $phone_id, $token);
        }

        $body_parameters_payload = [];
        foreach ($params_arr as $p_val) {
            $body_parameters_payload[] = ['type' => 'text', 'text' => $p_val];
        }

        foreach ($lang_candidates as $idx_lang => $try_lang) {
            for ($attempt_img = 0; $attempt_img < 2; $attempt_img++) {
                $components_payload = [];
                if ($needs_image_header && !empty($header_media_id)) {
                    $components_payload[] = [
                        'type' => 'header',
                        'parameters' => [
                            ['type' => 'image', 'image' => ['id' => $header_media_id]]
                        ]
                    ];
                } elseif ($camp_hdr_fmt === 'TEXT' && $header_text_resolved !== '') {
                    $components_payload[] = [
                        'type' => 'header',
                        'parameters' => [
                            ['type' => 'text', 'text' => $header_text_resolved]
                        ]
                    ];
                }
                if (!empty($body_parameters_payload)) {
                    $components_payload[] = [
                        'type' => 'body',
                        'parameters' => $body_parameters_payload
                    ];
                }

                $payload = [
                    'messaging_product' => 'whatsapp',
                    'recipient_type' => 'individual',
                    'to' => $telefono_limpio,
                    'type' => 'template',
                    'template' => [
                        'name' => $template_name,
                        'language' => ['code' => $try_lang],
                        'components' => $components_payload
                    ]
                ];

                $ch = curl_init($url);
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE));
                curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
                curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
                curl_setopt($ch, CURLOPT_TIMEOUT, 8);

                $response = curl_exec($ch);
                $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $curl_err = curl_error($ch);
                curl_close($ch);

                $resp_data = json_decode((string)$response, true) ?? [];
                if ($idx_lang === 0 && $first_resp_data === null) {
                    $first_resp_data = $resp_data;
                }
                $err_code_meta = intval($resp_data['error']['code'] ?? 0);
                $err_details_meta = strtoupper((string)($resp_data['error']['error_data']['details'] ?? ($resp_data['error']['message'] ?? '')));

                if ($attempt_img === 0 && ($err_code_meta === 132012 || $err_code_meta === 131053 || $err_code_meta === 132000)) {
                    if (strpos($err_details_meta, 'EXPECTED IMAGE') !== false) {
                        $needs_image_header = true;
                        $camp['header_media_id'] = '';
                        $header_media_id = getOrUploadCampaignHeaderMediaId($con, $camp, $phone_id, $token);
                        continue;
                    } elseif (strpos($err_details_meta, 'EXPECTED UNKNOWN') !== false || strpos($err_details_meta, 'EXPECTED TEXT') !== false || ($err_code_meta === 132000 && $needs_image_header)) {
                        $needs_image_header = false;
                        $header_media_id = null;
                        continue;
                    } elseif ($err_code_meta === 131053 && $needs_image_header) {
                        $camp['header_media_id'] = '';
                        $header_media_id = getOrUploadCampaignHeaderMediaId($con, $camp, $phone_id, $token);
                        continue;
                    }
                }
                break;
            }

            $err_code_meta = intval($resp_data['error']['code'] ?? 0);
            if (($http_code >= 200 && $http_code < 300) || $err_code_meta !== 132001) {
                break;
            }
        }

        if (!($http_code >= 200 && $http_code < 300) && intval($resp_data['error']['code'] ?? 0) === 132001 && $first_resp_data !== null) {
            $resp_data = $first_resp_data;
        }

        $contenido_log = 'Envío dinámico de plantilla: ' . $template_name . '. Params: ' . json_encode($params_arr, JSON_UNESCAPED_UNICODE);
        if ($texto_renderizado_log !== '') {
            $contenido_log .= ' | Texto: ' . $texto_renderizado_log;
        }
        $fecha_hoy = date('Y-m-d');
        $hora_actual = date('H:i:s');
        $now_full = "{$fecha_hoy} {$hora_actual}";

        if ($http_code >= 200 && $http_code < 300 && isset($resp_data['messages'][0]['id'])) {
            $wamid = (string)$resp_data['messages'][0]['id'];

            $stmtNotifOk = $con->prepare(
                'INSERT INTO notificacion_enviada (template, fecha, hora, telefono_emisor, telefono_receptor, contenido, status)
                 VALUES (?, ?, ?, ?, ?, ?, \'ENVIADO\')'
            );
            if ($stmtNotifOk) {
                $stmtNotifOk->bind_param('ssssss', $template_name, $fecha_hoy, $hora_actual, $phone_id, $telefono_limpio, $contenido_log);
                @$stmtNotifOk->execute();
                $stmtNotifOk->close();
            }

            // Asegurar cliente en clientes_contactos
            $id_cliente = intval($dest['id_cliente']);
            if ($id_cliente <= 0) {
                $like_tel = '%' . $telefono_limpio . '%';
                $row_cli = null;
                $stmtCFind = $con->prepare('SELECT id, nombre FROM clientes_contactos WHERE numero_whatsapp = ? OR numero_whatsapp LIKE ? LIMIT 1');
                if ($stmtCFind) {
                    $stmtCFind->bind_param('ss', $telefono_limpio, $like_tel);
                    if (@$stmtCFind->execute()) {
                        $resCFind = $stmtCFind->get_result();
                        if ($resCFind && $resCFind->num_rows > 0) {
                            $row_cli = $resCFind->fetch_assoc();
                        }
                    }
                    $stmtCFind->close();
                }

                if ($row_cli) {
                    $id_cliente = intval($row_cli['id']);
                    if ((empty($row_cli['nombre']) || $row_cli['nombre'] === 'Usuario' || $row_cli['nombre'] === 'Cliente') && $primer_nombre !== 'Estimado(a) cliente') {
                        $stmtUpdCli = $con->prepare('UPDATE clientes_contactos SET nombre = ?, id_sede = COALESCE(id_sede, ?), ultimo_contacto = ? WHERE id = ?');
                        if ($stmtUpdCli) {
                            $stmtUpdCli->bind_param('sisi', $nombre_cliente, $id_sede, $now_full, $id_cliente);
                            @$stmtUpdCli->execute();
                            $stmtUpdCli->close();
                        }
                    } else {
                        $stmtUpdCli = $con->prepare('UPDATE clientes_contactos SET ultimo_contacto = ? WHERE id = ?');
                        if ($stmtUpdCli) {
                            $stmtUpdCli->bind_param('si', $now_full, $id_cliente);
                            @$stmtUpdCli->execute();
                            $stmtUpdCli->close();
                        }
                    }
                } else {
                    $nom_insert_param = ($primer_nombre !== 'Estimado(a) cliente') ? $nombre_cliente : null;
                    $stmtInsCli = $con->prepare(
                        'INSERT INTO clientes_contactos (id_empresa, id_sede, numero_whatsapp, nombre, fecha_registro, ultimo_contacto)
                         VALUES (?, ?, ?, ?, ?, ?)'
                    );
                    if ($stmtInsCli) {
                        $stmtInsCli->bind_param('iissss', $id_empresa, $id_sede, $telefono_limpio, $nom_insert_param, $now_full, $now_full);
                        if (@$stmtInsCli->execute()) {
                            $id_cliente = intval($stmtInsCli->insert_id);
                        }
                        $stmtInsCli->close();
                    }
                }
            } else {
                $stmtUpdCli = $con->prepare('UPDATE clientes_contactos SET ultimo_contacto = ? WHERE id = ?');
                if ($stmtUpdCli) {
                    $stmtUpdCli->bind_param('si', $now_full, $id_cliente);
                    @$stmtUpdCli->execute();
                    $stmtUpdCli->close();
                }
            }

            // Asegurar conversación abierta/asociada a la línea de la sede
            $id_conversacion = 0;
            if ($id_cliente > 0) {
                $stmtConv = $con->prepare('SELECT id FROM conversaciones WHERE id_cliente = ? AND id_linea = ? AND estado NOT IN (\'CERRADO\', \'RESUELTO\') ORDER BY id DESC LIMIT 1');
                if ($stmtConv) {
                    $stmtConv->bind_param('ii', $id_cliente, $id_linea);
                    if (@$stmtConv->execute()) {
                        $resConv = $stmtConv->get_result();
                        if ($resConv && ($rowConv = $resConv->fetch_assoc())) {
                            $id_conversacion = intval($rowConv['id']);
                        }
                    }
                    $stmtConv->close();
                }

                if ($id_conversacion <= 0) {
                    $stmtInsConv = $con->prepare('INSERT INTO conversaciones (id_linea, id_cliente, estado, mensajes_no_leidos, fecha_inicio) VALUES (?, ?, \'ESPERA_ASIGNACION\', 0, ?)');
                    if ($stmtInsConv) {
                        $stmtInsConv->bind_param('iis', $id_linea, $id_cliente, $now_full);
                        if (@$stmtInsConv->execute()) {
                            $id_conversacion = intval($stmtInsConv->insert_id);
                        }
                        $stmtInsConv->close();
                    }
                }
            }

            $rel_media_bandeja = null;
            if ($needs_image_header) {
                if (!empty($camp['header_imagen_path'])) {
                    $rel_media_bandeja = '../../' . stripLeadingAppSubpath($camp['header_imagen_path']);
                } else {
                    $abs_img_used = resolveCampaignHeaderImagePath($con, $camp);
                    $base_root = str_replace('\\', '/', realpath(__DIR__ . '/../..') ?: dirname(__DIR__, 2));
                    $abs_norm = $abs_img_used ? str_replace('\\', '/', $abs_img_used) : '';
                    if ($abs_norm !== '' && strpos($abs_norm, $base_root) === 0) {
                        $rel_media_bandeja = '../../' . ltrim(substr($abs_norm, strlen($base_root)), '/');
                    }
                }
            }

            if ($id_conversacion > 0) {
                $tipo_msg_bandeja = !empty($rel_media_bandeja) ? 'IMAGEN' : 'TEXTO';
                $stmtInsEv = $con->prepare(
                    'INSERT INTO mensajes_y_eventos
                        (id_conversacion, id_mensaje_meta, tipo, origen, id_agente, contenido, url_archivo, estado_envio, categoria_meta, es_pagado, costo_meta_estimado, timestamp)
                     VALUES (?, ?, ?, \'API_TRANSACCIONAL\', ?, ?, ?, \'ENVIADO\', ?, 1, ?, ?)'
                );
                if ($stmtInsEv) {
                    $stmtInsEv->bind_param(
                        'ississsds',
                        $id_conversacion,
                        $wamid,
                        $tipo_msg_bandeja,
                        $id_usuario,
                        $contenido_log,
                        $rel_media_bandeja,
                        $camp_cat,
                        $costo_unit,
                        $now_full
                    );
                    if (@$stmtInsEv->execute()) {
                        $new_camp_msg_id = intval($stmtInsEv->insert_id);
                        if ($new_camp_msg_id > 0) {
                            $stmtSyncU = $con->prepare('UPDATE conversaciones SET ultimo_msg_id = GREATEST(IFNULL(ultimo_msg_id, 0), ?) WHERE id = ? AND IFNULL(ultimo_msg_id, 0) < ?');
                            if ($stmtSyncU) {
                                $stmtSyncU->bind_param('iii', $new_camp_msg_id, $id_conversacion, $new_camp_msg_id);
                                @$stmtSyncU->execute();
                                $stmtSyncU->close();
                            }
                        }
                    }
                    $stmtInsEv->close();
                }
            }

            $finOkRes = starfi_finalize_inflight_recipient_success(
                $con,
                $id_campana,
                $id_destinatario,
                $id_cliente,
                $id_conversacion,
                $telefono_limpio,
                $wamid,
                floatval($costo_unit)
            );

            registrar_auditoria(
                'campanas',
                'DESPACHAR_MENSAJE_CAMPANA',
                "Envío exitoso de campaña #{$id_campana} a {$telefono_limpio}",
                ['id_destinatario' => $id_destinatario, 'estado_envio' => $dest_antes['estado_envio']],
                ['id_destinatario' => $id_destinatario, 'estado_envio' => 'ENVIADO', 'wamid' => $wamid, 'telefono' => $telefono_limpio, 'costo_usd' => $costo_unit, 'estado_campana' => $finOkRes['campaign_estado'] ?? ''],
                $con,
                $id_usuario,
                $id_sede
            );

            echo json_encode([
                'status' => 'success',
                'wamid' => $wamid,
                'telefono' => $telefono_limpio,
                'costo_usd' => $costo_unit,
                'enviados_hoy_sede' => $enviados_hoy + 1,
                'limite_diario_sede' => $limite_diario
            ]);
        } else {
            $err_details = $resp_data['error']['error_data']['details'] ?? '';
            $err_msg_base = $curl_err ?: ($resp_data['error']['message'] ?? 'Error desconocido devuelto por Meta API');
            $err_code = intval($resp_data['error']['code'] ?? $http_code);
            if ($err_code === 132001) {
                $err_full = "Meta Error (132001): La plantilla '{$template_name}' en idioma Español (es) aún está en revisión (PENDING) o no está aprobada en la cuenta WABA de esta sede.";
            } else {
                $err_msg = $err_details ? "{$err_msg_base} - {$err_details}" : $err_msg_base;
                $err_full = "Meta Error ({$err_code}): {$err_msg}";
            }

            starfi_log_exception('campanas', 'Fallo enviando destinatario en dispatch_queue_item', [
                'id_campana' => $id_campana,
                'id_destinatario' => $id_destinatario,
                'http_code' => $http_code,
                'detalle' => $err_full
            ]);

            $estado_fallo = ($http_code === 0 && !empty($curl_err)) ? 'PENDIENTE' : 'FALLIDO';
            $finErrRes = starfi_finalize_inflight_recipient_failure(
                $con,
                $id_campana,
                $id_destinatario,
                $estado_fallo,
                $err_full
            );

            // Si mientras el cURL estaba en vuelo la fila fue anulada (CANCELADO) o pausada (PENDIENTE), no sobrescribir ni alterar estado
            if (!empty($finErrRes['hot_interrupted'])) {
                echo json_encode($finErrRes['hot_response']);
                exit;
            }

            $stmtNotifErr = $con->prepare(
                'INSERT INTO notificacion_enviada (template, fecha, hora, telefono_emisor, telefono_receptor, contenido, status)
                 VALUES (?, ?, ?, ?, ?, ?, \'ERROR\')'
            );
            if ($stmtNotifErr) {
                $stmtNotifErr->bind_param('ssssss', $template_name, $fecha_hoy, $hora_actual, $phone_id, $telefono_limpio, $contenido_log);
                @$stmtNotifErr->execute();
                $stmtNotifErr->close();
            }

            // Escudo ante Fallo Financiero en Meta Cloud API (Error 131042)
            if (WabaBillingGuardService::isMetaPaymentError($err_code, $err_full, $resp_data)) {
                WabaBillingGuardService::handleMetaPaymentFailure(
                    $con,
                    $id_sede,
                    $id_campana,
                    'dispatch_queue_item',
                    $err_full,
                    $id_usuario
                );
                registrar_auditoria(
                    'campanas',
                    'PAUSAR_CAMPANA_FALLO_PAGO_131042',
                    "Campaña #{$id_campana} pausada automáticamente (PAUSADA_FALLO_PAGO) tras rechazo financiero Meta 131042 en {$telefono_limpio}",
                    ['id_campana' => $id_campana, 'estado' => $camp['estado'] ?? null, 'id_destinatario' => $id_destinatario],
                    ['id_campana' => $id_campana, 'estado' => 'PAUSADA_FALLO_PAGO', 'id_destinatario' => $id_destinatario, 'estado_envio' => $estado_fallo, 'costo_usd' => 0.0000],
                    $con,
                    $id_usuario,
                    $id_sede
                );
                echo json_encode([
                    'status'          => 'payment_failed',
                    'code'            => 'META_PAYMENT_ISSUE_131042',
                    'telefono'        => $telefono_limpio,
                    'costo_usd'       => 0.0000,
                    'paused_campaign' => true,
                    'message'         => '🚨 Cola pausada automáticamente (PAUSADA_FALLO_PAGO): Meta Cloud API rechazó el envío por falta de pago (Error 131042). Costo fijado en $0.0000 USD y alerta crítica enviada a MASTER y Sede.'
                ]);
                exit;
            }

            registrar_auditoria(
                'campanas',
                'FALLO_ENVIO_CAMPANA',
                "Fallo de despacho en campaña #{$id_campana} para {$telefono_limpio}",
                ['id_destinatario' => $id_destinatario, 'estado_envio' => $dest_antes['estado_envio']],
                ['id_destinatario' => $id_destinatario, 'estado_envio' => $estado_fallo, 'telefono' => $telefono_limpio, 'costo_usd' => 0.0000],
                $con,
                $id_usuario,
                $id_sede
            );

            echo json_encode([
                'status' => 'failed',
                'telefono' => $telefono_limpio,
                'costo_usd' => 0.0000,
                'message' => 'No fue posible entregar el mensaje a través de Meta API.'
            ]);
        }
        break;

    // =========================================================================
    // 6. FINALIZAR O ACTUALIZAR ESTADO DE CAMPAÑA AL TERMINAR LA COLA
    // =========================================================================
    case 'finish_campaign_batch':
        $id_campana = intval($_POST['id_campana'] ?? 0);
        if ($id_campana > 0) {
            $camp_antes = obtenerCampanaPorId($con, $id_campana);
            if (!$camp_antes) {
                echo json_encode(['status' => 'error', 'message' => 'Campaña no encontrada.']);
                exit;
            }
            $id_sede_fin = intval($camp_antes['id_sede']);
            if (!$es_global && $id_sede_usuario > 0 && $id_sede_fin !== $id_sede_usuario) {
                echo json_encode(['status' => 'error', 'message' => 'Acceso denegado a campaña de otra sede.']);
                exit;
            }

            $est_antes_fin = strtoupper(trim((string)($camp_antes['estado'] ?? '')));
            if (!in_array($est_antes_fin, ['PAUSADA_MANUAL', 'ANULADA', 'CANCELADA'], true)) {
                usleep(2000000);
            }
            recalcularMetricasCampana($con, $id_campana);
            $rp = obtenerCampanaPorId($con, $id_campana);
            $pend = $rp ? intval($rp['pendientes']) : 0;
            $piloto = $rp ? intval($rp['piloto_automatico']) : 1;
            $est_actual_fin = strtoupper(trim((string)($rp['estado'] ?? '')));
            if (in_array($est_actual_fin, ['PAUSADA_MANUAL', 'ANULADA', 'CANCELADA', 'PAUSADA_FALLO_PAGO', 'SUSPENDIDA_POR_MORA', 'TOPE_PRESUPUESTO'], true)) {
                $nuevo_estado = $est_actual_fin;
            } else {
                $nuevo_estado = ($pend > 0) ? ($piloto === 1 ? 'PILOTO_AUTOMATICO' : 'EN_COLA_DIARIA') : 'COMPLETADA';
            }

            if (in_array($nuevo_estado, ['COMPLETADA', 'ANULADA', 'CANCELADA'], true)) {
                $stmtFin = $con->prepare('UPDATE campanas_difusion SET estado = ?, fecha_fin = COALESCE(fecha_fin, NOW()) WHERE id = ?');
            } else {
                $stmtFin = $con->prepare('UPDATE campanas_difusion SET estado = ? WHERE id = ?');
            }
            if ($stmtFin) {
                $stmtFin->bind_param('si', $nuevo_estado, $id_campana);
                @$stmtFin->execute();
                $stmtFin->close();
            }

            $errores_async = [];
            $stmtErr = $con->prepare('SELECT nombre, telefono, error_detalle FROM campanas_difusion_destinatarios WHERE id_campana = ? AND estado_envio = \'FALLIDO\'');
            if ($stmtErr) {
                $stmtErr->bind_param('i', $id_campana);
                if (@$stmtErr->execute()) {
                    $resErr = $stmtErr->get_result();
                    if ($resErr) {
                        while ($re = $resErr->fetch_assoc()) {
                            $errores_async[] = $re;
                        }
                    }
                }
                $stmtErr->close();
            }

            registrar_auditoria(
                'campanas',
                'FINALIZAR_TANDA_CAMPANA',
                "Finalización de lote en campaña #{$id_campana} (Estado: {$nuevo_estado})",
                [
                    'id_campana' => $id_campana,
                    'estado' => $camp_antes['estado'],
                    'pendientes' => intval($camp_antes['pendientes']),
                    'enviados' => intval($camp_antes['enviados'])
                ],
                [
                    'id_campana' => $id_campana,
                    'estado' => $nuevo_estado,
                    'pendientes' => $pend,
                    'enviados' => intval($rp['enviados'] ?? 0),
                    'entregados' => intval($rp['entregados'] ?? 0),
                    'fallidos' => intval($rp['fallidos'] ?? 0)
                ],
                $con,
                $id_usuario,
                $id_sede_fin
            );

            echo json_encode([
                'status' => 'success',
                'enviados' => intval($rp['enviados'] ?? 0),
                'entregados' => intval($rp['entregados'] ?? 0),
                'fallidos' => intval($rp['fallidos'] ?? 0),
                'errores_async' => $errores_async
            ]);
            exit;
        }
        echo json_encode(['status' => 'success']);
        break;

    // =========================================================================
    // 7. OBTENER COLA PENDIENTE DE UNA CAMPAÑA PARA REANUDAR ENVÍO
    // =========================================================================
    case 'get_pending_queue':
        $id_campana = intval($_GET['id_campana'] ?? $_POST['id_campana'] ?? 0);
        if ($id_campana <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'ID de campaña inválido.']);
            exit;
        }
        $camp = obtenerCampanaPorId($con, $id_campana);
        if (!$camp) {
            echo json_encode(['status' => 'error', 'message' => 'Campaña no encontrada.']);
            exit;
        }
        $camp_antes_q = $camp;
        $id_sede = intval($camp['id_sede']);
        if (!$es_global && $id_sede_usuario > 0 && $id_sede !== $id_sede_usuario) {
            echo json_encode(['status' => 'error', 'message' => 'Acceso denegado: solo puede gestionar campañas de su propia sede.']);
            exit;
        }

        $est_queue_chk = strtoupper(trim((string)($camp['estado'] ?? '')));
        if (in_array($est_queue_chk, ['ANULADA', 'CANCELADA'], true)) {
            echo json_encode([
                'status'  => 'error',
                'code'    => 'CAMPANA_ANULADA',
                'message' => 'Esta campaña fue anulada y su cola fue cancelada definitivamente.',
            ]);
            exit;
        }
        if ($est_queue_chk === 'PAUSADA_MANUAL') {
            echo json_encode([
                'status'  => 'error',
                'code'    => 'PAUSADA_MANUAL',
                'message' => 'Esta campaña se encuentra en pausa manual (PAUSADA_MANUAL). Utilice el botón Reanudar para continuar el envío.',
            ]);
            exit;
        }

        $guardMoraResume = WabaBillingGuardService::checkSedeCanDispatchPaidWaba($con, $id_sede);
        if (!$guardMoraResume['allowed']) {
            echo json_encode([
                'status'            => 'error',
                'code'              => 'SUSPENDIDA_POR_MORA',
                'message'           => $guardMoraResume['message'],
                'deuda_vencida_usd' => $guardMoraResume['deuda_vencida_usd'],
                'ordenes_vencidas'  => $guardMoraResume['ordenes_vencidas'],
            ]);
            exit;
        }

        $hubo_mutacion = false;

        if ($camp['estado'] === 'PAUSADA_FALLO_PAGO') {
            $estado_previo_pago = $camp['estado'];
            $estReact = (intval($camp['piloto_automatico'] ?? 1) === 1) ? 'PILOTO_AUTOMATICO' : 'APROBADA_EN_PROCESO';
            $stmtReanPago = $con->prepare('UPDATE campanas_difusion SET estado = ? WHERE id = ?');
            if ($stmtReanPago) {
                $stmtReanPago->bind_param('si', $estReact, $id_campana);
                @$stmtReanPago->execute();
                $stmtReanPago->close();
            }
            $camp['estado'] = $estReact;
            $hubo_mutacion = true;
            registrar_auditoria(
                'campanas',
                'REACTIVAR_CAMPANA_COLA',
                "Campaña #{$id_campana} reactivada desde {$estado_previo_pago} a {$estReact}",
                ['id_campana' => $id_campana, 'estado' => $estado_previo_pago],
                ['id_campana' => $id_campana, 'estado' => $estReact],
                $con,
                $id_usuario,
                $id_sede
            );
        }

        if (!empty($_POST['hora_programada'])) {
            $hp_raw = trim((string)$_POST['hora_programada']);
            if (preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9])(:[0-5][0-9])?$/', $hp_raw)) {
                if (strlen($hp_raw) === 5) {
                    $hp_raw .= ':00';
                }
                $stmtHp = $con->prepare('UPDATE campanas_difusion SET hora_programada = ? WHERE id = ?');
                if ($stmtHp) {
                    $stmtHp->bind_param('si', $hp_raw, $id_campana);
                    @$stmtHp->execute();
                    $stmtHp->close();
                }
                $camp['hora_programada'] = $hp_raw;
                $hubo_mutacion = true;
            }
        }

        if (isset($_FILES['header_imagen']) && intval($_FILES['header_imagen']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $upRes = starfi_validar_y_guardar_imagen_campana($_FILES['header_imagen'], $id_sede, $con, $id_usuario);
            if (!$upRes['ok']) {
                echo json_encode(['status' => 'error', 'message' => $upRes['message']]);
                exit;
            }
            $new_rel_path = $upRes['rel_path'];
            $stmtImg = $con->prepare('UPDATE campanas_difusion SET header_imagen_path = ?, header_media_id = NULL WHERE id = ?');
            if ($stmtImg) {
                $stmtImg->bind_param('si', $new_rel_path, $id_campana);
                @$stmtImg->execute();
                $stmtImg->close();
            }
            $camp['header_imagen_path'] = $new_rel_path;
            $camp['header_media_id'] = null;
            $hubo_mutacion = true;
        }

        if ($camp['estado'] === 'PENDIENTE_APROBACION' || empty($camp['aprobado_por'])) {
            $stmtAprQ = $con->prepare('UPDATE campanas_difusion SET aprobado_por = ?, fecha_aprobacion = NOW(), estado = \'APROBADA_EN_PROCESO\' WHERE id = ?');
            if ($stmtAprQ) {
                $stmtAprQ->bind_param('ii', $id_usuario, $id_campana);
                @$stmtAprQ->execute();
                $stmtAprQ->close();
            }
            $camp['estado'] = 'APROBADA_EN_PROCESO';
            $hubo_mutacion = true;
        }

        $quotaQueue = starfi_compute_sede_and_campaign_daily_quota(
            $con,
            $id_sede,
            $id_campana,
            intval($camp['cuota_diaria_programada'] ?? 0)
        );
        $limite_diario_sede = intval($quotaQueue['limite_diario_sede']);
        $cadencia_ms        = intval($quotaQueue['cadencia_ms']);
        $cuota_campana      = intval($quotaQueue['cuota_campana']);
        $tope_efectivo      = intval($quotaQueue['tope_efectivo']);
        $enviados_hoy_sede  = intval($quotaQueue['enviados_hoy_sede']);
        $enviados_hoy_camp  = intval($quotaQueue['enviados_hoy_camp']);
        $disponibles_hoy    = intval($quotaQueue['disponibles_hoy']);

        if ($disponibles_hoy <= 0) {
            if ($hubo_mutacion) {
                registrar_auditoria(
                    'campanas',
                    'REANUDAR_COLA_CAMPANA',
                    "Actualización de campaña #{$id_campana} al consultar cola (cupo diario agotado)",
                    $camp_antes_q,
                    [
                        'id_campana' => $id_campana,
                        'estado' => $camp['estado'],
                        'hora_programada' => $camp['hora_programada'] ?? null,
                        'header_imagen_path' => $camp['header_imagen_path'] ?? null,
                        'encolados_lote' => 0
                    ],
                    $con,
                    $id_usuario,
                    $id_sede
                );
            }
            echo json_encode([
                'status' => 'error',
                'message' => "La campaña o sede ya completó su tanda diaria de hoy ({$tope_efectivo} mensajes/día). Queda en Piloto Automático para continuar en la siguiente jornada."
            ]);
            exit;
        }

        $stmtUnstick = $con->prepare(
            'UPDATE campanas_difusion_destinatarios
             SET estado_envio = \'PENDIENTE\'
             WHERE id_campana = ? AND estado_envio = \'PROCESANDO\' AND (id_mensaje_meta IS NULL OR id_mensaje_meta = \'\')'
        );
        if ($stmtUnstick) {
            $stmtUnstick->bind_param('i', $id_campana);
            @$stmtUnstick->execute();
            if ($stmtUnstick->affected_rows > 0) {
                $hubo_mutacion = true;
            }
            $stmtUnstick->close();
        }

        $cola = [];
        $stmtPend = $con->prepare(
            'SELECT id AS id_destinatario, id_cliente, nombre, telefono, numero_tanda, fecha_programada
             FROM campanas_difusion_destinatarios
             WHERE id_campana = ? AND estado_envio = \'PENDIENTE\'
             ORDER BY numero_tanda ASC, id ASC
             LIMIT ?'
        );
        if ($stmtPend) {
            $stmtPend->bind_param('ii', $id_campana, $disponibles_hoy);
            if (@$stmtPend->execute()) {
                $resPend = $stmtPend->get_result();
                if ($resPend) {
                    while ($r = $resPend->fetch_assoc()) {
                        $cola[] = $r;
                    }
                }
            }
            $stmtPend->close();
        }

        if (empty($cola)) {
            $hay_fal = false;
            $stmtFalChk = $con->prepare(
                'SELECT id FROM campanas_difusion_destinatarios
                 WHERE id_campana = ? AND estado_envio = \'FALLIDO\' AND fecha_entrega IS NULL AND fecha_lectura IS NULL AND respondido = 0
                 LIMIT 1'
            );
            if ($stmtFalChk) {
                $stmtFalChk->bind_param('i', $id_campana);
                if (@$stmtFalChk->execute()) {
                    $stmtFalChk->store_result();
                    $hay_fal = ($stmtFalChk->num_rows > 0);
                }
                $stmtFalChk->close();
            }

            if ($hay_fal) {
                $stmtReq = $con->prepare(
                    'UPDATE campanas_difusion_destinatarios
                     SET estado_envio = \'PENDIENTE\', error_detalle = NULL, id_mensaje_meta = NULL
                     WHERE id_campana = ? AND estado_envio = \'FALLIDO\' AND fecha_entrega IS NULL AND fecha_lectura IS NULL AND respondido = 0'
                );
                if ($stmtReq) {
                    $stmtReq->bind_param('i', $id_campana);
                    @$stmtReq->execute();
                    $stmtReq->close();
                }
                $hubo_mutacion = true;
                recalcularMetricasCampana($con, $id_campana);

                $stmtPend2 = $con->prepare(
                    'SELECT id AS id_destinatario, id_cliente, nombre, telefono, numero_tanda, fecha_programada
                     FROM campanas_difusion_destinatarios
                     WHERE id_campana = ? AND estado_envio = \'PENDIENTE\'
                     ORDER BY numero_tanda ASC, id ASC
                     LIMIT ?'
                );
                if ($stmtPend2) {
                    $stmtPend2->bind_param('ii', $id_campana, $disponibles_hoy);
                    if (@$stmtPend2->execute()) {
                        $resPend2 = $stmtPend2->get_result();
                        if ($resPend2) {
                            while ($r2 = $resPend2->fetch_assoc()) {
                                $cola[] = $r2;
                            }
                        }
                    }
                    $stmtPend2->close();
                }
            }
        }

        if ($hubo_mutacion) {
            registrar_auditoria(
                'campanas',
                'REANUDAR_COLA_CAMPANA',
                "Preparación/reanudación de cola pendiente en campaña #{$id_campana}",
                $camp_antes_q,
                [
                    'id_campana' => $id_campana,
                    'estado' => $camp['estado'],
                    'hora_programada' => $camp['hora_programada'] ?? null,
                    'header_imagen_path' => $camp['header_imagen_path'] ?? null,
                    'encolados_lote' => count($cola)
                ],
                $con,
                $id_usuario,
                $id_sede
            );
        }

        echo json_encode([
            'status' => 'success',
            'id_campana' => $id_campana,
            'nombre_campana' => $camp['nombre_campana'],
            'cadencia_ms' => $cadencia_ms,
            'disponibles_hoy' => $disponibles_hoy,
            'cola_envio' => $cola
        ]);
        break;

    // =========================================================================
    // 8. DETALLE 360° DE DESTINATARIOS DE UNA CAMPAÑA
    // =========================================================================
    case 'get_campaign_recipients':
        $id_campana = intval($_GET['id_campana'] ?? 0);
        if ($id_campana <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'Campaña inválida.']);
            exit;
        }

        recalcularMetricasCampana($con, $id_campana);

        $campana = null;
        $stmtC = $con->prepare(
            'SELECT c.*, s.nombre_sede, l.numero_telefono AS linea_telefono
             FROM campanas_difusion c
             LEFT JOIN sedes s ON s.id = c.id_sede
             LEFT JOIN lineas_whatsapp l ON l.id_sede = c.id_sede AND l.estado = \'ACTIVO\'
             WHERE c.id = ? LIMIT 1'
        );
        if ($stmtC) {
            $stmtC->bind_param('i', $id_campana);
            if (@$stmtC->execute()) {
                $resC = $stmtC->get_result();
                if ($resC && $resC->num_rows > 0) {
                    $campana = $resC->fetch_assoc();
                }
            }
            $stmtC->close();
        }

        if ($campana && !$es_global && $id_sede_usuario > 0 && intval($campana['id_sede']) !== $id_sede_usuario) {
            echo json_encode(['status' => 'error', 'message' => 'Acceso denegado a campaña de otra sede.']);
            exit;
        }

        $destinatarios = [];
        $stmtD = $con->prepare(
            'SELECT d.*,
                    COALESCE(NULLIF(s_cli.nombre_sede, \'\'), NULLIF(s_camp.nombre_sede, \'\'), \'General\') AS nombre_sede_cliente,
                    COALESCE(NULLIF(c_cli.id_sede, 0), d.id_sede) AS id_sede_cliente
             FROM campanas_difusion_destinatarios d
             LEFT JOIN clientes_contactos c_cli ON c_cli.id = d.id_cliente
             LEFT JOIN sedes s_cli ON s_cli.id = c_cli.id_sede
             LEFT JOIN sedes s_camp ON s_camp.id = d.id_sede
             WHERE d.id_campana = ?
             ORDER BY d.respondido DESC, d.fecha_lectura DESC, d.id ASC'
        );
        if ($stmtD) {
            $stmtD->bind_param('i', $id_campana);
            if (@$stmtD->execute()) {
                $resD = $stmtD->get_result();
                if ($resD) {
                    while ($row = $resD->fetch_assoc()) {
                        $destinatarios[] = $row;
                    }
                }
            }
            $stmtD->close();
        }

        echo json_encode([
            'status' => 'success',
            'campana' => $campana,
            'destinatarios' => $destinatarios
        ]);
        break;

    // =========================================================================
    // 9. [IA-03] CONSTRUCTOR Y CLONADOR DE PLANTILLAS OFICIALES META (POST /{waba_id}/message_templates)
    // =========================================================================
    case 'list_all_waba_templates':
        $id_sede_req = intval($_POST['id_sede'] ?? ($_GET['id_sede'] ?? 0));
        if (!$es_global) {
            if ($id_sede_usuario <= 0 || ($id_sede_req > 0 && $id_sede_req !== $id_sede_usuario)) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Acceso denegado: solo puedes consultar plantillas de tu sede asignada.']);
                exit;
            }
            $id_sede_req = $id_sede_usuario;
        }
        if ($id_sede_req <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'Selecciona una sede válida.']);
            exit;
        }
        $resTpls = MetaTemplateService::fetchTemplatesForSede($con, $id_sede_req);
        echo json_encode([
            'status' => $resTpls['ok'] ? 'success' : 'error',
            'id_sede' => $id_sede_req,
            'source' => $resTpls['source'] ?? 'LOCAL_CACHE',
            'waba_id' => $resTpls['waba_id'] ?? '',
            'templates' => $resTpls['templates'] ?? [],
            'warning' => $resTpls['meta_error'] ?? null
        ]);
        break;

    case 'create_official_meta_template':
    case 'clone_meta_template_sedes':
        $rawTargets = $_POST['target_sedes'] ?? [];
        if (is_string($rawTargets)) {
            $decT = json_decode($rawTargets, true);
            $rawTargets = is_array($decT) ? $decT : array_filter(array_map('intval', explode(',', $rawTargets)));
        }
        $targetSedes = is_array($rawTargets) ? array_values(array_unique(array_filter(array_map('intval', $rawTargets)))) : [];
        if (empty($targetSedes) && !empty($_POST['id_sede'])) {
            $targetSedes = [intval($_POST['id_sede'])];
        }

        if (!$es_global) {
            if ($id_sede_usuario <= 0) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Tu usuario no posee una sede asignada.']);
                exit;
            }
            foreach ($targetSedes as $ts) {
                if ($ts !== $id_sede_usuario) {
                    http_response_code(403);
                    echo json_encode(['status' => 'error', 'message' => 'Acceso denegado: solo usuarios Master pueden clonar o crear plantillas en otras sedes.']);
                    exit;
                }
            }
            $targetSedes = [$id_sede_usuario];
        }

        if (empty($targetSedes)) {
            echo json_encode(['status' => 'error', 'message' => 'Selecciona al menos una sede destino.']);
            exit;
        }

        $hdrExamplesArr = [];
        if (isset($_POST['header_examples'])) {
            $hdrExamplesArr = is_string($_POST['header_examples']) ? (json_decode($_POST['header_examples'], true) ?: []) : (is_array($_POST['header_examples']) ? $_POST['header_examples'] : []);
        }
        if (empty($hdrExamplesArr) && !empty($_POST['header_example'])) {
            $hdrExamplesArr = [trim((string)$_POST['header_example'])];
        }

        $specTpl = [
            'name'            => $_POST['name'] ?? ($_POST['template_name'] ?? ''),
            'category'        => $_POST['category'] ?? 'MARKETING',
            'language'        => $_POST['language'] ?? 'es',
            'header_format'   => $_POST['header_format'] ?? 'NONE',
            'header_text'     => $_POST['header_text'] ?? '',
            'header_example'  => $_POST['header_example'] ?? '',
            'header_examples' => $hdrExamplesArr,
            'body'            => $_POST['body'] ?? '',
            'body_examples'   => isset($_POST['body_examples']) && is_string($_POST['body_examples']) ? (json_decode($_POST['body_examples'], true) ?: []) : ($_POST['body_examples'] ?? []),
            'footer'          => $_POST['footer'] ?? '',
            'buttons'         => isset($_POST['buttons']) && is_string($_POST['buttons']) ? (json_decode($_POST['buttons'], true) ?: []) : ($_POST['buttons'] ?? []),
        ];

        $modoOp = ($action_init === 'clone_meta_template_sedes' || ($_POST['action'] ?? '') === 'clone_meta_template_sedes') ? 'CLONAR' : 'CREAR';
        $accionAudTpl = ($modoOp === 'CLONAR') ? 'CLONAR_PLANTILLA_META' : 'CREAR_PLANTILLA_META';
        $pubRes = MetaTemplateService::publishTemplateToSedes($con, $targetSedes, $specTpl, $id_usuario, 'campanas', $accionAudTpl);
        if (!$pubRes['ok']) {
            echo json_encode([
                'status' => 'error',
                'message' => $pubRes['message'] ?? 'Meta rechazó la creación de la plantilla.',
                'results' => $pubRes['results'] ?? []
            ]);
            exit;
        }

        echo json_encode([
            'status'        => 'success',
            'message'       => $pubRes['message'] ?? "Plantilla oficial '{$pubRes['template_name']}' procesada en {$pubRes['success_count']} sede(s).",
            'template_name' => $pubRes['template_name'],
            'success_count' => $pubRes['success_count'],
            'skipped_count' => $pubRes['skipped_count'],
            'fail_count'    => $pubRes['fail_count'],
            'exitosas'      => $pubRes['exitosas'],
            'omitidas'      => $pubRes['omitidas'],
            'fallidas'      => $pubRes['fallidas'],
            'results'       => $pubRes['results']
        ]);
        break;

    case 'ia_draft_template_body':
        $id_sede_ai = !$es_global && $id_sede_usuario > 0 ? $id_sede_usuario : intval($_POST['id_sede'] ?? 0);
        $objetivo = trim((string)($_POST['objetivo'] ?? 'Promoción especial y atención inmediata'));
        $categoria = strtoupper(trim((string)($_POST['category'] ?? 'MARKETING')));
        $cfgIa = $id_sede_ai > 0 ? IaConnector::obtenerConfigIaSede($con, $id_sede_ai, false) : null;
        $draftBody = '';
        $sourceAi = 'LOCAL_SMART';

        if ($cfgIa !== null) {
            $sysCopy = "Eres experto en plantillas oficiales de WhatsApp Business Cloud API v23.0. Redacta únicamente el cuerpo (BODY) en español para categoría {$categoria}, usando las variables {{1}} (nombre del cliente), {{2}} (nombre de la sede) y {{3}} (detalle/beneficio). Regla estricta Meta: NO inicies ni termines el texto con una variable {{n}}. Máximo 380 caracteres. Devuelve SOLO el texto plano.";
            $usrCopy = "Objetivo de la plantilla: {$objetivo}";
            $aiCall = IaConnector::ejecutarPromptCopilotoSede($cfgIa, $sysCopy, $usrCopy, 0.35);
            if (!empty($aiCall['success']) && !empty($aiCall['text'])) {
                $cand = trim((string)$aiCall['text'], " \t\n\r\0\x0B\"'");
                if (mb_strlen($cand, 'UTF-8') >= 25) {
                    $draftBody = $cand;
                    $sourceAi = 'GEMINI_IA';
                }
            }
        }

        if ($draftBody === '') {
            if ($categoria === 'UTILITY') {
                $draftBody = "Estimado(a) {{1}}, desde {{2}} te informamos sobre {{3}}. Si deseas asistencia personalizada de nuestro equipo, responde a este mensaje.";
            } else {
                $draftBody = "Hola {{1}}, en {{2}} tenemos disponible para ti {{3}} con atención inmediata. Responde este mensaje para enviarte cotización hoy mismo.";
            }
        }

        registrar_auditoria(
            'campanas',
            'IA_REDACTAR_PLANTILLA',
            "Borrador IA generado para constructor de plantillas Meta ({$sourceAi})",
            null,
            ['categoria' => $categoria, 'source' => $sourceAi],
            $con,
            $id_usuario,
            $id_sede_ai > 0 ? $id_sede_ai : null
        );

        echo json_encode([
            'status' => 'success',
            'body' => $draftBody,
            'source' => $sourceAi
        ]);
        break;

    // =========================================================================
    // 10. [IA-04] SECUENCIAS AUTOMÁTICAS DE REMARKETING (DRIP CAMPAIGNS)
    // =========================================================================
    case 'save_campaign_drip_rule':
        $id_campana = intval($_POST['id_campana'] ?? 0);
        if ($id_campana <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'ID de campaña inválido.']);
            exit;
        }
        $campDrip = obtenerCampanaPorId($con, $id_campana);
        if (!$campDrip) {
            echo json_encode(['status' => 'error', 'message' => 'Campaña no encontrada.']);
            exit;
        }
        if (!$es_global && $id_sede_usuario > 0 && intval($campDrip['id_sede']) !== $id_sede_usuario) {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => 'Acceso denegado a campaña de otra sede.']);
            exit;
        }
        $estDripSave = strtoupper(trim((string)($campDrip['estado'] ?? '')));
        if (in_array($estDripSave, ['ANULADA', 'CANCELADA'], true)) {
            http_response_code(409);
            echo json_encode([
                'status'  => 'error',
                'code'    => 'CAMPANA_ANULADA',
                'message' => 'No es posible configurar ni modificar secuencias Drip en una campaña anulada.',
            ]);
            exit;
        }

        $resSaveDrip = DripRemarketingService::saveCampaignDripRule($con, $id_campana, [
            'drip_activo'            => intval($_POST['drip_activo'] ?? 0),
            'drip_horas_espera'      => intval($_POST['drip_horas_espera'] ?? 24),
            'drip_accion'            => (string)($_POST['drip_accion'] ?? 'ASIGNAR_ASESOR'),
            'drip_template_name'     => (string)($_POST['drip_template_name'] ?? ($campDrip['template_name'] ?? 'starfi_difusion_directa')),
            'drip_template_language' => (string)($_POST['drip_template_language'] ?? ($campDrip['template_language'] ?? 'es')),
            'drip_template_category' => (string)($_POST['drip_template_category'] ?? 'MARKETING'),
            'drip_params_json'       => (string)($_POST['drip_params_json'] ?? ''),
        ], $id_usuario);

        if (!$resSaveDrip['ok']) {
            if (!empty($resSaveDrip['http_code'])) {
                http_response_code(intval($resSaveDrip['http_code']));
            }
            echo json_encode([
                'status'  => 'error',
                'code'    => $resSaveDrip['code'] ?? 'DRIP_SAVE_ERROR',
                'message' => $resSaveDrip['message'] ?? 'No se pudo guardar la regla Drip.',
            ]);
            exit;
        }
        echo json_encode([
            'status' => 'success',
            'message' => $resSaveDrip['message'],
            'rule' => $resSaveDrip['rule'] ?? $resSaveDrip['data'] ?? null
        ]);
        break;

    case 'run_campaign_drip_now':
        $id_campana = intval($_POST['id_campana'] ?? 0);
        if ($id_campana <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'ID de campaña inválido.']);
            exit;
        }
        $campRun = obtenerCampanaPorId($con, $id_campana);
        if (!$campRun) {
            echo json_encode(['status' => 'error', 'message' => 'Campaña no encontrada.']);
            exit;
        }
        if (!$es_global && $id_sede_usuario > 0 && intval($campRun['id_sede']) !== $id_sede_usuario) {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => 'Acceso denegado a campaña de otra sede.']);
            exit;
        }
        $estDripRun = strtoupper(trim((string)($campRun['estado'] ?? '')));
        if (in_array($estDripRun, ['ANULADA', 'CANCELADA'], true)) {
            http_response_code(409);
            echo json_encode([
                'status'  => 'error',
                'code'    => 'CAMPANA_ANULADA',
                'message' => 'No es posible ejecutar secuencias Drip sobre una campaña anulada.',
            ]);
            exit;
        }
        if ($estDripRun === 'PAUSADA_MANUAL') {
            http_response_code(409);
            echo json_encode([
                'status'  => 'error',
                'code'    => 'PAUSADA_MANUAL',
                'message' => 'La campaña se encuentra en pausa manual (PAUSADA_MANUAL). Reanúdela antes de ejecutar secuencias Drip.',
            ]);
            exit;
        }
        $runRes = DripRemarketingService::processDueDripSequences($con, $id_campana, 50, true);
        echo json_encode([
            'status' => 'success',
            'message' => "Evaluación Drip completada: {$runRes['processed']} procesado(s) ({$runRes['reimpacted']} re-impactados, {$runRes['assigned']} asignados a vendedor).",
            'summary' => $runRes
        ]);
        break;

    default:
        echo json_encode(['status' => 'error', 'message' => 'Acción no reconocida en el ecosistema de campañas.']);
        break;
}
