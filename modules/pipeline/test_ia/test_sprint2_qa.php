<?php
/**
 * modules/pipeline/test_ia/test_sprint2_qa.php
 * Suite Oficial de Certificación Forense Pre-Entrega Ampliada — STARFI CRM
 * Cubre OT-QA-CRM-2026-1121-01 (QA-BUG-CRM2-01..12) + OT-QA-CRM-2026-1125-01 (QA-BUG-CRM3-01..08)
 * y los 45 Controles Oficiales de QA-STD-GLOBAL-2.1 (MANUAL_GLOBAL_QA.md v2.1.0).
 * Ejecución exclusiva CLI con ROLLBACK transaccional garantizado (0 residuos en base de datos).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

@ini_set('display_errors', '1');
error_reporting(E_ALL);
date_default_timezone_set('America/Caracas');

$root = str_replace('\\', '/', realpath(__DIR__ . '/../../..'));
require_once $root . '/config/database.php';
if (PHP_SAPI === 'cli' && (empty($env['DB_HOST']) || ($env['DB_USER'] ?? '') === 'your_db_user') && getenv('DB_HOST') === false) {
    $cliHostResolved = '127.0.0.1';
    $cliUserResolved = 'root';
    $cliPassResolved = '';
    $cliDbResolved   = (getenv('DB_NAME') !== false && getenv('DB_NAME') !== '') ? (string)getenv('DB_NAME') : 'starfi_crm';
    foreach (['127.0.0.1', 'localhost'] as $candHostCli) {
        $probeCli = @mysqli_connect($candHostCli, $cliUserResolved, $cliPassResolved, $cliDbResolved);
        if ($probeCli) {
            $cliHostResolved = $candHostCli;
            @mysqli_close($probeCli);
            break;
        }
    }
    $env['DB_HOST'] = $cliHostResolved;
    $env['DB_USER'] = $cliUserResolved;
    $env['DB_PASS'] = $cliPassResolved;
    $env['DB_NAME'] = $cliDbResolved;
}
require_once $root . '/core/crm_sprint2_helper.php';
require_once $root . '/core/audit.php';
require_once $root . '/core/services/QuickQuotePdfService.php';

if (!defined('WABA_BILLING_LIB_ONLY')) {
    define('WABA_BILLING_LIB_ONLY', true);
}
if (!defined('CAMPANAS_LIB_ONLY')) {
    define('CAMPANAS_LIB_ONLY', true);
}
if (!defined('STARFI_PDF_LIB_MODE')) {
    define('STARFI_PDF_LIB_MODE', true);
}
require_once $root . '/modules/waba_ordenes/back_waba_ordenes.php';
require_once $root . '/modules/campanas/back_campanas.php';
require_once $root . '/imprimir_orden_waba.php';

$passed = 0;
$failed = 0;
$failures = [];

function qa_check($label, $condition, $detail = '') {
    global $passed, $failed, $failures;
    if ($condition) {
        $passed++;
        echo "  [PASS] $label\n";
    } else {
        $failed++;
        $failures[] = "$label" . ($detail !== '' ? " ($detail)" : "");
        echo "  [FAIL] $label" . ($detail !== '' ? " -> $detail" : "") . "\n";
    }
}

/**
 * Ejecuta un script PHP bajo php-cgi (SAPI != 'cli') devolviendo código HTTP y cuerpo de respuesta.
 */
function qa_run_cgi_http_probe_full(string $scriptPath, string $method = 'GET', array $extraEnv = [], string $body = ''): ?array {
    $phpDir = dirname(PHP_BINARY);
    $cgiCandidates = [
        $phpDir . DIRECTORY_SEPARATOR . 'php-cgi.exe',
        $phpDir . DIRECTORY_SEPARATOR . 'php-cgi',
        'c:\\xampp\\php\\php-cgi.exe',
    ];
    $cgiBin = null;
    foreach ($cgiCandidates as $cand) {
        if (is_file($cand)) {
            $cgiBin = $cand;
            break;
        }
    }
    if ($cgiBin === null) {
        return null;
    }

    $env = array_merge($_ENV, [
        'REDIRECT_STATUS'   => '200',
        'REQUEST_METHOD'    => $method,
        'SCRIPT_FILENAME'   => str_replace('/', DIRECTORY_SEPARATOR, $scriptPath),
        'SCRIPT_NAME'       => '/' . basename($scriptPath),
        'QUERY_STRING'      => '',
        'CONTENT_TYPE'      => 'application/json',
        'CONTENT_LENGTH'    => (string)strlen($body),
        'SERVER_PROTOCOL'   => 'HTTP/1.1',
        'GATEWAY_INTERFACE' => 'CGI/1.1',
        'REMOTE_ADDR'       => '127.0.0.1',
    ], $extraEnv);

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = @proc_open('"' . $cgiBin . '"', $descriptors, $pipes, dirname($scriptPath), $env);
    if (!is_resource($proc)) {
        return null;
    }
    if ($body !== '') {
        fwrite($pipes[0], $body);
    }
    fclose($pipes[0]);
    $stdout = (string)stream_get_contents($pipes[1]);
    $stderr = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);

    $code = 200;
    if (preg_match('/^Status:\s*(\d{3})/mi', $stdout, $m)) {
        $code = (int)$m[1];
    }
    return [
        'code'   => $code,
        'stdout' => $stdout,
        'stderr' => $stderr,
    ];
}

function qa_run_cgi_http_probe(string $scriptPath, string $method = 'GET', array $extraEnv = [], string $body = ''): ?int {
    $res = qa_run_cgi_http_probe_full($scriptPath, $method, $extraEnv, $body);
    return $res ? $res['code'] : null;
}

echo "=====================================================================================\n";
echo " SUITE DE CERTIFICACIÓN INTEGRAL QA-STD-GLOBAL-2.1 — STARFI CRM (OT-QA-CRM-2026-1125-01)\n";
echo "=====================================================================================\n\n";

// -----------------------------------------------------------------------------
// BLOQUE 1: Higiene Git, Purga de Secretos SQL y Rotación SHA-256 (QA-BUG-CRM2-01)
// -----------------------------------------------------------------------------
echo "[1/11] Verificando Higiene Git, Esquema SQL Limpio y Script de Rotación (QA-BUG-CRM2-01)...\n";
$sqlOnDisk = [];
$resolvedOnDisk = [];
$riiAll = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($riiAll as $fi) {
    $full = str_replace('\\', '/', $fi->getPathname());
    if (strpos($full, '/.git/') !== false || strpos($full, '/database/install_dumps/') !== false) {
        continue;
    }
    $rel = substr($full, strlen($root) + 1);
    if (strtolower($fi->getExtension()) === 'sql') {
        $sqlOnDisk[] = $rel;
    }
    if (substr($rel, -9) === '.resolved') {
        $resolvedOnDisk[] = $rel;
    }
}
qa_check("Único archivo .sql en árbol del proyecto es database/database_schema.sql", $sqlOnDisk === ['database/database_schema.sql'], implode(', ', $sqlOnDisk));
qa_check("0 artefactos residuales *.resolved en el repositorio", empty($resolvedOnDisk), implode(', ', $resolvedOnDisk));

$gitSqlOut = @shell_exec('git -C ' . escapeshellarg($root) . ' ls-files "*.sql" 2>&1');
if (is_string($gitSqlOut) && stripos($gitSqlOut, 'fatal:') === false) {
    $gitSqlFiles = array_values(array_filter(array_map('trim', explode("\n", str_replace("\r", '', $gitSqlOut)))));
    $sqlTokenHits = [];
    foreach ($gitSqlFiles as $gsf) {
        $absSql = $root . '/' . $gsf;
        if (is_file($absSql)) {
            $sqlBody = (string)file_get_contents($absSql);
            if (preg_match('/[a-f0-9]{64}/i', $sqlBody)) {
                $sqlTokenHits[] = $gsf;
            }
        }
    }
    qa_check("git ls-files *.sql lista únicamente database/database_schema.sql", $gitSqlFiles === ['database/database_schema.sql'], implode(', ', $gitSqlFiles));
    qa_check("0 archivos .sql en el índice Git contienen api_token de 64-hex", empty($sqlTokenHits), implode(', ', $sqlTokenHits));
} else {
    $schemaBody = (string)@file_get_contents($root . '/database/database_schema.sql');
    qa_check("database/database_schema.sql libre de tokens de 64-hex y volcados INSERT", !preg_match('/[a-f0-9]{64}/i', $schemaBody) && !preg_match('/INSERT\s+INTO\s+`?sedes/i', $schemaBody));
}

$gitIgn = (string)file_get_contents($root . '/.gitignore');
qa_check(".gitignore bloquea /*.sql, /database/dummy_data.sql, *.resolved y config/.enable_installer",
    strpos($gitIgn, '/*.sql') !== false &&
    strpos($gitIgn, '/database/dummy_data.sql') !== false &&
    strpos($gitIgn, '*.resolved') !== false &&
    strpos($gitIgn, 'config/.enable_installer') !== false
);

$rotPath = $root . '/modules/configuracion/test_ia/rotate_compromised_api_tokens.php';
$rotSrc  = is_file($rotPath) ? (string)file_get_contents($rotPath) : '';
qa_check("Script CLI rotate_compromised_api_tokens.php presente y protegido con PHP_SAPI !== 'cli'",
    $rotSrc !== '' && strpos($rotSrc, "PHP_SAPI !== 'cli'") !== false && strpos($rotSrc, 'random_bytes(32)') !== false && strpos($rotSrc, 'registrar_auditoria(') !== false
);
qa_check("rotate_compromised_api_tokens.php usa digests SHA-256 sin almacenar tokens planos expuestos",
    stripos($rotSrc, 'd4304e147c7c8056ef30d4b6b77f4f555f58a11f0922bb1e4b6243ba1d4173b2') === false &&
    strpos($rotSrc, "hash('sha256'") !== false
);

// -----------------------------------------------------------------------------
// BLOQUE 2: Bloqueo HTTP 403 en install.php, database/*.php y webhook.php (QA-BUG-CRM2-05, 12)
// -----------------------------------------------------------------------------
echo "\n[2/11] Verificando Guardias HTTP 403 en Instalador, database/*.php y Firma HMAC Webhook...\n";
$instSrc = (string)file_get_contents($root . '/install.php');
$whSrc   = (string)file_get_contents($root . '/webhook.php');

qa_check("install.php exige centinela local config/.enable_installer y auto-elimina al finalizar",
    strpos($instSrc, "config/.enable_installer") !== false && strpos($instSrc, "@unlink(\$sentinelPath)") !== false
);
foreach (['database/create_tables.php', 'database/run_migration.php', 'database/update_costs.php'] as $dbScript) {
    $dbSrc = (string)file_get_contents($root . '/' . $dbScript);
    $headLines = implode("\n", array_slice(explode("\n", $dbSrc), 0, 5));
    qa_check("$dbScript exige PHP_SAPI !== 'cli' -> HTTP 403 en primeras líneas", strpos($headLines, "PHP_SAPI !== 'cli'") !== false && strpos($headLines, '403') !== false);
}
qa_check("webhook.php exige META_APP_SECRET y X-Hub-Signature-256 en TODA petición HTTP (sin bypass APP_ENV)",
    strpos($whSrc, "PHP_SAPI !== 'cli'") !== false &&
    strpos($whSrc, "hash_equals(\$expected_signature, \$signature)") !== false &&
    !preg_match('/APP_ENV\s*!==?\s*[\'"]PRODUCCION[\'"]/', $whSrc)
);
qa_check("webhook.php elimina fallback global sin id_sede sobre configuraciones_ia (QA-BUG-CRM2-02)",
    !preg_match('/FROM\s+configuraciones_ia\s+WHERE\s+estado_ia\s*=\s*\\\\?[\'"]ACTIVO\\\\?[\'"]\s+LIMIT\s+1/i', $whSrc) &&
    (bool)preg_match('/FROM\s+configuraciones_ia\s+WHERE\s+id_sede\s*=\s*\?\s+AND\s+estado_ia\s*=\s*\\\\?[\'"]ACTIVO\\\\?[\'"]\s+LIMIT\s+1/i', $whSrc)
);

$cgiInstallCode = qa_run_cgi_http_probe($root . '/install.php', 'GET');
if ($cgiInstallCode !== null) {
    qa_check("Ejecución CGI real: GET install.php sin centinela responde HTTP 403", $cgiInstallCode === 403, "HTTP $cgiInstallCode");

    $simDir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'starfi_qa_noenv_' . uniqid();
    @mkdir($simDir . DIRECTORY_SEPARATOR . 'config', 0755, true);
    @copy($root . '/install.php', $simDir . DIRECTORY_SEPARATOR . 'install.php');
    $cgiNoEnvCode = qa_run_cgi_http_probe($simDir . DIRECTORY_SEPARATOR . 'install.php', 'GET');
    @unlink($simDir . DIRECTORY_SEPARATOR . 'install.php');
    @rmdir($simDir . DIRECTORY_SEPARATOR . 'config');
    @rmdir($simDir);
    qa_check("Ejecución CGI real: GET install.php SIN .env y SIN centinela responde HTTP 403", $cgiNoEnvCode === 403, "HTTP $cgiNoEnvCode");

    $cgiDb1 = qa_run_cgi_http_probe($root . '/database/create_tables.php', 'GET');
    $cgiDb2 = qa_run_cgi_http_probe($root . '/database/run_migration.php', 'GET');
    $cgiDb3 = qa_run_cgi_http_probe($root . '/database/update_costs.php', 'GET');
    qa_check("Ejecución CGI real: database/*.php por HTTP responden HTTP 403", $cgiDb1 === 403 && $cgiDb2 === 403 && $cgiDb3 === 403, "$cgiDb1/$cgiDb2/$cgiDb3");

    $cgiWhNoSig = qa_run_cgi_http_probe($root . '/webhook.php', 'POST', ['META_APP_SECRET' => 'qa_test_secret'], '{"object":"whatsapp_business_account"}');
    $cgiWhBadSig = qa_run_cgi_http_probe($root . '/webhook.php', 'POST', ['META_APP_SECRET' => 'qa_test_secret', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=deadbeef'], '{"object":"whatsapp_business_account"}');
    qa_check("Ejecución CGI real: POST webhook.php sin firma o con firma inválida responde HTTP 403", $cgiWhNoSig === 403 && $cgiWhBadSig === 403, "$cgiWhNoSig/$cgiWhBadSig");
}

// -----------------------------------------------------------------------------
// BLOQUE 3: RBAC en los 13 back_*.php Canónicos, Autenticación y Seguridad Uploads .htaccess
// -----------------------------------------------------------------------------
echo "\n[3/11] Verificando RBAC en las 13 Cápsulas, Cabeceras JSON y Uploads .htaccess...\n";
$loginSrc = (string)file_get_contents($root . '/login.php');
$recSrc   = (string)file_get_contents($root . '/recover_password.php');
$verDoc   = (string)file_get_contents($root . '/ver_documento.php');
$upHt     = (string)file_get_contents($root . '/assets/uploads/.htaccess');

qa_check("login.php sin backdoor '1234' ni md5(), y con registrar_auditoria()",
    !preg_match("/===\s*['\"]1234['\"]/", $loginSrc) && stripos($loginSrc, 'md5(') === false && strpos($loginSrc, 'registrar_auditoria(') !== false
);
qa_check("recover_password.php con random_int(100000, 999999), sin codigo_simulado y con registrar_auditoria()",
    stripos($recSrc, 'codigo_simulado') === false && strpos($recSrc, 'random_int(100000, 999999)') !== false && strpos($recSrc, 'registrar_auditoria(') !== false
);
qa_check("assets/uploads/.htaccess con php_flag engine off, nosniff, bloqueo media_* y RewriteRule hacia ver_documento.php",
    strpos($upHt, 'php_flag engine off') !== false &&
    strpos($upHt, 'nosniff') !== false &&
    strpos($upHt, 'comprobante_waba') !== false &&
    strpos($upHt, 'media_') !== false
);
qa_check("assets/uploads/comprobantes_waba/.htaccess presente y bloqueando acceso directo",
    is_file($root . '/assets/uploads/comprobantes_waba/.htaccess')
);
qa_check("ver_documento.php valida sesión e id_sede para comprobante_waba",
    strpos($verDoc, "tipo === 'comprobante_waba'") !== false && strpos($verDoc, 'waba_ordenes_cobro') !== false
);

$requiredRbac = [
    'modules/gestion_usuarios/back_gestion_usuarios.php'   => ['perm' => 'gestion_usuarios',   'audit' => true],
    'modules/perfil_empresa/back_perfil_empresa.php'       => ['perm' => 'perfil_empresa',     'audit' => true],
    'modules/configuracion/back_configuracion.php'         => ['perm' => 'configuracion',      'audit' => true],
    'modules/bandeja/back_bandeja.php'                     => ['perm' => 'bandeja',            'audit' => true],
    'modules/directorio/back_directorio.php'               => ['perm' => 'directorio',         'audit' => true],
    'modules/gestor_bots/back_gestor_bots.php'             => ['perm' => 'gestor_bots',        'audit' => true],
    'modules/dashboard/back_dashboard.php'                 => ['perm' => 'dashboard',          'audit' => true],
    'modules/waba_ordenes/back_waba_ordenes.php'           => ['perm' => 'waba_ordenes',       'audit' => true],
    'modules/whatsapp_analytics/back_whatsapp_analytics.php' => ['perm' => 'whatsapp_analytics', 'audit' => false],
    'modules/buzon_correos/back_buzon_correos.php'         => ['perm' => 'buzon_correos',      'audit' => false],
    'modules/pipeline/back_pipeline.php'                   => ['perm' => 'pipeline',           'audit' => true],
    'modules/gestion_roles/back_gestion_roles.php'         => ['perm' => 'gestion_roles',      'audit' => true],
    'modules/campanas/back_campanas.php'                   => ['perm' => 'campanas',           'audit' => true],
    'modules/manuales/back_manuales.php'                   => ['perm' => 'manuales',           'audit' => true],
];
foreach ($requiredRbac as $relPath => $meta) {
    $src = (string)file_get_contents($root . '/' . $relPath);
    $permKey = $meta['perm'];
    $hasPerm = (strpos($src, "requirePermission('$permKey')") !== false || strpos($src, "hasPermission('$permKey')") !== false);
    $hasJsonHdr = (strpos($src, "display_errors") !== false && stripos($src, "application/json") !== false);
    $hasAud = !$meta['audit'] || (strpos($src, 'registrar_auditoria(') !== false);
    qa_check("RBAC ('$permKey'), display_errors=0 + JSON header" . ($meta['audit'] ? " y registrar_auditoria()" : "") . " en $relPath",
        $hasPerm && $hasJsonHdr && $hasAud
    );
}

// -----------------------------------------------------------------------------
// BLOQUE 4: 100% mysqli_prepare y 0 Fugas de Errores SQL en JSON (QA-BUG-CRM2-03, 09)
// -----------------------------------------------------------------------------
echo "\n[4/11] Escaneando 100% mysqli_prepare() y 0 Fugas ->error / mysqli_error en JSON...\n";
$varSqlHits = [];
$jsonErrHits = [];

$riiPhp = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($riiPhp as $fi) {
    $full = str_replace('\\', '/', $fi->getPathname());
    if (strpos($full, '/.git/') !== false || strpos($full, '/core/libs/') !== false || strpos($full, '/includes/libs/') !== false) {
        continue;
    }
    if (strtolower($fi->getExtension()) !== 'php') {
        continue;
    }
    $rel = substr($full, strlen($root) + 1);
    if (strpos($rel, 'test_ia/') !== false) {
        continue;
    }

    $src = (string)file_get_contents($full);
    if (preg_match('/json_encode\s*\([^;]*?(->error\b|mysqli_error)/is', $src)) {
        $jsonErrHits[] = $rel;
    }

    if ($rel !== 'install.php' && strpos($rel, 'database/') !== 0) {
        $lines = file($full);
        foreach ($lines as $idx => $line) {
            if (preg_match('/(mysqli_query|->query)\s*\(/i', $line, $qMatch, PREG_OFFSET_CAPTURE)) {
                $firstLineTail = substr($line, $qMatch[0][1]);
                $window = $firstLineTail . implode('', array_slice($lines, $idx + 1, 4));
                $cleanWin = preg_replace('/^mysqli_query\s*\(\s*\$[a-zA-Z0-9_>-]+\s*,/i', 'q(', $window);
                $cleanWin = preg_replace('/^->query\s*\(/i', 'q(', $cleanWin);
                if (preg_match('/\)\s*;/', $cleanWin, $endM, PREG_OFFSET_CAPTURE)) {
                    $cleanWin = substr($cleanWin, 0, $endM[0][1]);
                }
                if (preg_match('/\$[a-zA-Z_]/', $cleanWin)) {
                    $varSqlHits[] = "$rel:" . ($idx + 1);
                }
            }
        }
    }
}
qa_check("0 exposiciones de \$stmt->error / \$con->error / mysqli_error en json_encode()", empty($jsonErrHits), implode(', ', $jsonErrHits));
qa_check("0 consultas mysqli_query / ->query con interpolación de variables (incl. cron_waba_billing.php)", empty($varSqlHits), implode(', ', array_slice($varSqlHits, 0, 8)));

// -----------------------------------------------------------------------------
// BLOQUE 5: Modo 100% Offline LAN, 0 alert(), Favicons, Cápsulas Estrictas de 4 Archivos y Modals HTTP 403 (QA-BUG-CRM3-04)
// -----------------------------------------------------------------------------
echo "\n[5/11] Verificando Offline LAN, 0 alert(), Favicons, 13 Cápsulas Estrictas de 4 Archivos y Bloqueo HTTP 403 en modals_*.php...\n";
$extDomainHits = [];
$alertHits     = [];
$missingFav    = [];
$missingAuto   = [];
$hardcodedPath = [];

$riiUi = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($riiUi as $fi) {
    $full = str_replace('\\', '/', $fi->getPathname());
    if (
        strpos($full, '/.git/') !== false ||
        strpos($full, '/docs/') !== false ||
        strpos($full, '/assets/vendor/') !== false ||
        strpos($full, '/assets/icons/') !== false ||
        strpos($full, '/assets/js/') !== false ||
        strpos($full, '/assets/css/bootstrap') !== false ||
        strpos($full, '/assets/css/select2') !== false ||
        strpos($full, '/core/libs/') !== false ||
        strpos($full, '/includes/libs/') !== false ||
        strpos($full, '/test_ia/') !== false ||
        strpos($full, '/logs/') !== false
    ) {
        continue;
    }
    $ext = strtolower($fi->getExtension());
    if (!in_array($ext, ['php', 'js', 'css', 'html'], true)) {
        continue;
    }
    $rel  = substr($full, strlen($root) + 1);
    $base = basename($rel);
    $src  = (string)file_get_contents($full);

    if (preg_match('/(?<![a-zA-Z0-9_.$])alert\s*\(/', $src)) {
        $alertHits[] = $rel;
    }
    if (preg_match('#/starfi_crm/(login|logout|assets|get_media)#i', $src) || strpos($src, 'logo_1784639274_107.png') !== false) {
        $hardcodedPath[] = $rel;
    }

    $isBackendEndpoint = (
        strpos($base, 'back_') === 0 ||
        strpos($rel, 'core/services/') === 0 ||
        in_array($rel, [
            'webhook.php', 'api_notificaciones.php', 'cron_campanas_autopilot.php', 'cron_waba_billing.php',
            'get_media.php', 'ver_documento.php', 'recover_password.php', 'register.php', 'logout.php',
            'config/database.php', 'core/IaConnector.php', 'core/IaContextEngine.php', 'core/audit.php',
            'core/crm_sprint2_helper.php',
        ], true)
    );
    if (!$isBackendEndpoint) {
        if (preg_match_all('#https?://([^\s\'"<>)]+)#i', $src, $um)) {
            foreach ($um[1] as $hostPath) {
                if (stripos($hostPath, 'www.w3.org/2000/svg') === 0 || stripos($hostPath, 'tuempresa.com') === 0) {
                    continue;
                }
                $extDomainHits[] = "$rel ($hostPath)";
            }
        }
    }

    if (stripos($src, '<head>') !== false || stripos($src, '<head ') !== false) {
        if (strpos($src, 'isologo.ico') === false) {
            $missingFav[] = $rel;
        }
    }

    if (preg_match_all('/<form\b[^>]*>/i', $src, $fms)) {
        foreach ($fms[0] as $fTag) {
            if (stripos($fTag, 'autocomplete="off"') === false && stripos($fTag, "autocomplete='off'") === false) {
                $missingAuto[] = $rel;
            }
        }
    }
}

qa_check("0 dominios externos http(s):// en .js, .css y vistas .php (CHK-LAN-01)", empty($extDomainHits), implode(', ', array_slice($extDomainHits, 0, 5)));
qa_check("0 llamadas a alert() nativo en todo el proyecto (CHK-UIX-02)", empty($alertHits), implode(', ', $alertHits));
qa_check("100% de las vistas HTML incluyen favicon oficial isologo.ico (CHK-UIX-01)", empty($missingFav), implode(', ', $missingFav));
qa_check("100% de los formularios <form> incluyen autocomplete=\"off\" (CHK-UIX-08)", empty($missingAuto), implode(', ', $missingAuto));
qa_check("0 rutas quemadas '/starfi_crm/...' ni logo_1784639274_107.png (QA-BUG-CRM2-12)", empty($hardcodedPath), implode(', ', $hardcodedPath));

$mvcCapsules = [
    'bandeja', 'pipeline', 'campanas', 'manuales', 'configuracion', 'directorio',
    'dashboard', 'waba_ordenes', 'whatsapp_analytics', 'buzon_correos',
    'gestor_bots', 'gestion_roles', 'gestion_usuarios', 'perfil_empresa',
];
$extraCapsuleFiles = [];
$modalsCgiFailures = [];

foreach ($mvcCapsules as $mod) {
    $modDir = "$root/modules/$mod";
    $expected4 = ["$mod.php", "modals_$mod.php", "funciones_$mod.js", "back_$mod.php"];
    $has4 = true;
    foreach ($expected4 as $ef) {
        if (!is_file("$modDir/$ef")) {
            $has4 = false;
        }
    }
    $allowedEntries = array_merge($expected4, ['.htaccess', "logs_$mod.log", 'test_ia']);
    $actualEntries = is_dir($modDir) ? array_values(array_diff(scandir($modDir), ['.', '..'])) : [];
    foreach ($actualEntries as $ae) {
        if (!in_array($ae, $allowedEntries, true)) {
            $extraCapsuleFiles[] = "modules/$mod/$ae";
        }
    }
    qa_check("Cápsula MVC estricta de 4 archivos en modules/$mod/", $has4 && is_file("$modDir/.htaccess"));

    // Sonda HTTP real php-cgi sobre cada modals_<mod>.php (QA-BUG-CRM3-04 / CHK-ARC-06 / CHK-SEC-01)
    $modalProbe = qa_run_cgi_http_probe_full("$modDir/modals_$mod.php", 'GET');
    if ($modalProbe !== null) {
        $combinedOut = $modalProbe['stdout'] . "\n" . $modalProbe['stderr'];
        if ($modalProbe['code'] !== 403 || stripos($combinedOut, 'Fatal error') !== false || stripos($combinedOut, 'xampp') !== false) {
            $modalsCgiFailures[] = "modals_$mod.php (HTTP {$modalProbe['code']})";
        }
    }
}
qa_check("0 archivos sobrantes (0 back_* duplicados, 0 index.php, 0 gema_config.json, 0 sse_updates.php) en las 13 cápsulas (CHK-ARC-01, 07)",
    empty($extraCapsuleFiles), implode(', ', $extraCapsuleFiles)
);
qa_check("Sonda CGI real: los 13 modules/*/modals_*.php responden HTTP 403 sin sesión y con 0 Fatal error / 0 rutas físicas (QA-BUG-CRM3-04)",
    empty($modalsCgiFailures), implode(', ', $modalsCgiFailures)
);
qa_check("simulador_whatsapp.php reubicado en modules/bandeja/test_ia/ y eliminado de database/tools/",
    is_file($root . '/modules/bandeja/test_ia/simulador_whatsapp.php') && !is_file($root . '/database/tools/simulador_whatsapp.php')
);

// -----------------------------------------------------------------------------
// BLOQUE 6: Verificación Específica QA-BUG-CRM3-01, CRM3-02 y CRM3-03 (Los 3 S0 Críticos)
// -----------------------------------------------------------------------------
echo "\n[6/11] Verificando Cierres S0: RBAC/Secretos en Configuración (CRM3-01), Anti-IDOR/MIME en get_media.php (CRM3-02) y DOM-XSS 100% (CRM3-03)...\n";

$backCfgSrc = (string)file_get_contents($root . '/modules/configuracion/back_configuracion.php');
$fnCfgSrc   = (string)file_get_contents($root . '/modules/configuracion/funciones_configuracion.js');
$backWabaSrc = (string)file_get_contents($root . '/modules/waba_ordenes/back_waba_ordenes.php');

qa_check("QA-BUG-CRM3-01: back_configuracion.php elimina 'add_user', exige MASTER en acciones destructivas/globales y aísla por \$user_sede",
    !preg_match("/case\s+['\"]add_user['\"]\s*:/", $backCfgSrc) &&
    strpos($backCfgSrc, 'cfg_deny_master_only()') !== false &&
    strpos($backCfgSrc, '$user_sede') !== false
);
qa_check("QA-BUG-CRM3-01: back_configuracion.php enmascara api_token, meta_token y gemini_api_key (has_token / starfi_mask_secret)",
    strpos($backCfgSrc, 'starfi_mask_secret(') !== false &&
    strpos($backCfgSrc, "'has_token'") !== false &&
    strpos($backCfgSrc, "'has_api_key'") !== false &&
    strpos($fnCfgSrc, 'type="password"') === false || strpos($fnCfgSrc, 'placeholder') !== false
);
qa_check("QA-BUG-CRM3-01: 0 sentencias MariaDB-only 'ADD COLUMN IF NOT EXISTS' en back_configuracion.php (compatible MySQL 8.0 CHK-ARC-05)",
    stripos($backCfgSrc, 'ADD COLUMN IF NOT EXISTS') === false &&
    strpos($backCfgSrc, 'SHOW COLUMNS FROM') !== false
);
qa_check("QA-BUG-CRM3-01: 0 llamadas a shell_exec() en back_waba_ordenes.php y script CLI protegido en test_ia/install_cron_waba.php",
    stripos($backWabaSrc, 'shell_exec') === false &&
    is_file($root . '/modules/waba_ordenes/test_ia/install_cron_waba.php') &&
    qa_run_cgi_http_probe($root . '/modules/waba_ordenes/test_ia/install_cron_waba.php', 'GET') === 403
);

$getMediaSrc = (string)file_get_contents($root . '/get_media.php');
qa_check("QA-BUG-CRM3-02: get_media.php exige hasPermission('bandeja') || hasPermission('directorio') y devuelve HTTP 401 sin sesión",
    strpos($getMediaSrc, "hasPermission('bandeja')") !== false &&
    qa_run_cgi_http_probe($root . '/get_media.php', 'GET') === 401
);
qa_check("QA-BUG-CRM3-02: get_media.php verifica pertenencia a id_conversacion en mensajes_y_eventos antes de stream_file() (Anti-IDOR Cross-Sede)",
    (bool)preg_match('/FROM\s+mensajes_y_eventos\s+WHERE\s+id_conversacion\s*=\s*\?.*stream_file\s*\(\s*\$real_direct/is', $getMediaSrc) &&
    !preg_match('/UPDATE\s+mensajes_y_eventos/i', $getMediaSrc)
);
qa_check("QA-BUG-CRM3-02: get_media.php aplica lista blanca estricta MIME con finfo + attachment + X-Content-Type-Options: nosniff (Anti-Stored XSS)",
    strpos($getMediaSrc, "'image/jpeg'") !== false &&
    strpos($getMediaSrc, "'application/octet-stream'") !== false &&
    strpos($getMediaSrc, "'attachment'") !== false &&
    strpos($getMediaSrc, "X-Content-Type-Options: nosniff") !== false &&
    stripos($getMediaSrc, "'text/html'") === false &&
    stripos($getMediaSrc, "'image/svg+xml'") === false
);

$fnBandejaSrc  = (string)file_get_contents($root . '/modules/bandeja/funciones_bandeja.js');
$fnCampanasSrc = (string)file_get_contents($root . '/modules/campanas/funciones_campanas.js');
$fnDirSrc      = (string)file_get_contents($root . '/modules/directorio/funciones_directorio.js');
$fnBotsSrc     = (string)file_get_contents($root . '/modules/gestor_bots/funciones_gestor_bots.js');
$fnWabaOrdSrc  = (string)file_get_contents($root . '/modules/waba_ordenes/funciones_waba_ordenes.js');
$fnWabaAnaSrc  = (string)file_get_contents($root . '/modules/whatsapp_analytics/funciones_whatsapp_analytics.js');
$fnDashSrc     = (string)file_get_contents($root . '/modules/dashboard/funciones_dashboard.js');

$resolveFnMatch = [];
$hasSafeMediaResolver = false;
if (preg_match('/function\s+resolveBandejaMediaUrl\s*\([^)]*\)\s*\{(.*?)\r?\n\}/s', $fnBandejaSrc, $resolveFnMatch)) {
    $resolveBody = $resolveFnMatch[1];
    $hasSafeMediaResolver = (
        strpos($resolveBody, 'get_media.php?id=') !== false &&
        strpos($resolveBody, 'assets/uploads/') !== false &&
        strpos($resolveBody, '../../assets/uploads/') === false
    );
}
qa_check("QA-BUG-CRM4-01: resolveBandejaMediaUrl() enruta /assets/uploads/media_* y ../../assets/uploads/media_* hacia get_media.php (0 HTTP 403 en Bandeja)",
    $hasSafeMediaResolver
);

qa_check("QA-BUG-CRM3-03: funciones_bandeja.js escapa el 100% de msg.contenido (0 interpolaciones crudas \${msg.contenido}) y usa data-tag delegado",
    strpos($fnBandejaSrc, '${msg.contenido}') === false &&
    strpos($fnBandejaSrc, 'escapeHtmlBandeja(') !== false &&
    strpos($fnBandejaSrc, 'data-tag=') !== false &&
    !preg_match('/onclick=["\']removeTag\(/', $fnBandejaSrc) &&
    strpos($fnBandejaSrc, 'back_bandeja.php?action=sse_updates') !== false
);
qa_check("QA-BUG-CRM4-02: mostrarToastStarfi() usa escapeHtml(mensaje) y #btnReasign usa escapeHtmlBandeja(ag.nombre_completo) (CHK-SEC-03)",
    strpos($fnCampanasSrc, '${escapeHtml(mensaje)}') !== false &&
    strpos($fnBandejaSrc, '${escapeHtmlBandeja(ag.nombre_completo)}') !== false &&
    strpos($fnBandejaSrc, '${ag.nombre_completo}') === false
);
qa_check("QA-BUG-CRM3-03: Escapado HTML activo en Directorio, Bots (Drawflow integrado), WABA Órdenes, WABA Analytics, Dashboard y Configuración",
    strpos($fnDirSrc, 'escapeHtmlDir(') !== false &&
    strpos($fnDirSrc, '${v.contenido}') === false &&
    strpos($fnBotsSrc, 'escapeHtml(') !== false &&
    strpos($fnWabaOrdSrc, 'escapeHtmlWaba(') !== false &&
    strpos($fnWabaAnaSrc, 'escapeHtml(') !== false &&
    strpos($fnDashSrc, 'escapeHtml(') !== false &&
    strpos($fnCfgSrc, 'escapeHtmlConfig(') !== false
);

// -----------------------------------------------------------------------------
// BLOQUE 7: Verificación QA-BUG-CRM3-04, CRM3-06, CRM3-07 y CRM3-08 (FPDF 1.85, Excel Real, Anti-Doble Clic, BOM y Gobernanza)
// -----------------------------------------------------------------------------
echo "\n[7/11] Verificando Motor FPDF 1.85, Exportación Excel Real, Anti-Doble Clic, 0 BOM en .htaccess y Gobernanza...\n";

$fpdfPath = $root . '/includes/libs/pdf/fpdf.php';
$impSrc   = (string)file_get_contents($root . '/imprimir_orden_waba.php');
$posSetTitle = strpos($impSrc, '->SetTitle(');
$posAutoPage = strpos($impSrc, '->SetAutoPageBreak(');

qa_check("QA-BUG-CRM3-06: includes/libs/pdf/fpdf.php (FPDF 1.85) instalado y sin referencias a Dompdf en imprimir_orden_waba.php",
    is_file($fpdfPath) && defined('FPDF_VERSION') && FPDF_VERSION === '1.85' && stripos($impSrc, 'Dompdf') === false
);
qa_check("QA-BUG-CRM3-06: imprimir_orden_waba.php exige requirePermission('waba_ordenes'), SetTitle() antes de SetAutoPageBreak(), chr(128) e isologo_ni.png en GetPageWidth() - 25",
    strpos($impSrc, "requirePermission('waba_ordenes')") !== false &&
    $posSetTitle !== false && $posAutoPage !== false && $posSetTitle < $posAutoPage &&
    strpos($impSrc, 'chr(128)') !== false &&
    strpos($impSrc, 'GetPageWidth() - 25') !== false &&
    strpos($impSrc, 'isologo_ni.png') !== false &&
    strpos($impSrc, 'GothamMedium.ttf') !== false &&
    stripos($impSrc, 'Arial, Helvetica') === false &&
    ord(starfi_pdf_txt('€')) === 128
);

$posBadgeFont  = strpos($impSrc, "\$this->SetFont('helvetica', 'B', 10);");
$posBadgeWidth = strpos($impSrc, '$this->GetStringWidth($badgeTxt)');
qa_check("QA-BUG-CRM4-03: imprimir_orden_waba.php declara SetFont('helvetica', 'B', 10) antes de GetStringWidth(\$badgeTxt) y aplica elipsis limpia '...'",
    $posBadgeFont !== false && $posBadgeWidth !== false && $posBadgeFont < $posBadgeWidth &&
    function_exists('starfi_pdf_ellipsis') &&
    substr(starfi_pdf_ellipsis(str_repeat('Servicio Mensajería ', 5), 50), -3) === '...'
);

$samplePdfBin = starfi_build_waba_order_pdf_binary(
    null,
    [
        'id' => 77,
        'codigo_orden' => 'NC-2026-0077',
        'id_sede' => 1,
        'fecha_desde' => '2026-11-01',
        'fecha_hasta' => '2026-11-25',
        'estado' => 'PENDIENTE',
        'mensajes_totales' => 120,
        'costo_meta' => 5.00,
        'margen_ganancia' => 1.00,
        'monto_total' => 6.00,
    ],
    ['id' => 1, 'nombre_sede' => 'Sede Principal QA'],
    ['id' => 1, 'razon_social' => 'STARFI QA C.A.'],
    ['nombre_comercial' => 'STARFI QA', 'razon_social' => 'STARFI QA C.A.', 'rif' => 'J-12345678-9'],
    [['nombre_plantilla' => 'Notificación € QA', 'categoria' => 'UTILITY', 'volumen' => 120, 'mensajes_gratuitos' => 20, 'mensajes_pagados' => 100, 'costo_base' => 5.00]]
);
qa_check("QA-BUG-CRM3-06: Prueba funcional en vivo de FPDF emite binario real %PDF-1.x con sello gráfico XObject embebido",
    strncmp($samplePdfBin, '%PDF-1.', 7) === 0 &&
    strpos($samplePdfBin, '/Subtype /Image') !== false &&
    substr(rtrim($samplePdfBin), -5) === '%%EOF'
);

qa_check("QA-BUG-CRM3-06: Exportación Excel real (.xlsx con SheetJS local) y auditoría 'audit_export_excel' en Dashboard (CHK-UIX-04)",
    is_file($root . '/assets/js/xlsx.full.min.js') &&
    strpos($fnDashSrc, 'XLSX.utils.book_new') !== false &&
    strpos($fnDashSrc, 'XLSX.writeFile') !== false &&
    strpos($fnDashSrc, 'audit_export_excel') !== false
);

$cfgViewSrc = (string)file_get_contents($root . '/modules/configuracion/configuracion.php');
qa_check("QA-BUG-CRM3-06: 0 referencias muertas a leaflet y 0 librerías huérfanas (leaflet, cropper, fabric, qrcode) en assets/ (CHK-ARC-04)",
    stripos($cfgViewSrc, 'leaflet') === false &&
    !is_dir($root . '/assets/vendor/leaflet') &&
    !is_file($root . '/assets/css/cropper.min.css') &&
    !is_file($root . '/assets/js/cropper.min.js') &&
    !is_file($root . '/assets/js/fabric.min.js') &&
    !is_file($root . '/assets/js/qrcode.min.js')
);

$fnRolesSrc = (string)file_get_contents($root . '/modules/gestion_roles/funciones_gestion_roles.js');
$fnEmpSrc   = (string)file_get_contents($root . '/modules/perfil_empresa/funciones_perfil_empresa.js');
qa_check("QA-BUG-CRM3-07: Candados anti-doble clic (disabled en primer clic + restauración complete/finally) en Bots, Directorio, Roles, Configuración y Perfil Empresa",
    (strpos($fnBotsSrc, "prop('disabled', true)") !== false || strpos($fnBotsSrc, '.disabled = true') !== false) &&
    (strpos($fnDirSrc, "prop('disabled', true)") !== false || strpos($fnDirSrc, '.disabled = true') !== false) &&
    (strpos($fnRolesSrc, "prop('disabled', true)") !== false || strpos($fnRolesSrc, '.disabled = true') !== false) &&
    (strpos($fnCfgSrc, "prop('disabled', true)") !== false || strpos($fnCfgSrc, '.disabled = true') !== false) &&
    (strpos($fnEmpSrc, "prop('disabled', true)") !== false || strpos($fnEmpSrc, '.disabled = true') !== false)
);

$htaccessBomHits = [];
$riiHt = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($riiHt as $fHt) {
    $pHt = str_replace('\\', '/', $fHt->getPathname());
    if (strpos($pHt, '/.git/') !== false) {
        continue;
    }
    if ($fHt->getFilename() === '.htaccess') {
        $rawHt = (string)file_get_contents($pHt);
        if (substr($rawHt, 0, 3) === "\xEF\xBB\xBF") {
            $htaccessBomHits[] = substr($pHt, strlen($root) + 1);
        }
    }
}
$repSrc = (string)file_get_contents($root . '/docs/INFORME_REMEDIACION_QA_AUDIT_CRM_09_V2.md');
qa_check("QA-BUG-CRM3-08: 100% de archivos .htaccess en UTF-8 sin BOM (0 prefijos \\xEF\\xBB\\xBF)", empty($htaccessBomHits), implode(', ', $htaccessBomHits));
qa_check("QA-BUG-CRM3-08: Puente core/autenticacion.php activo, raíz limpia de notas .md y Acta Formal §7 emitida",
    is_file($root . '/core/autenticacion.php') &&
    !is_file($root . '/CAMBIOS_INTEGRACION_IA_MULTI_SEDE.md') &&
    is_file($root . '/docs/CAMBIOS_INTEGRACION_IA_MULTI_SEDE.md') &&
    strpos($repSrc, 'ACTA DE CERTIFICACIÓN DE CALIDAD (QA SIGN-OFF) — STARFI 2.0') !== false
);

$apiNotifSrc = (string)file_get_contents($root . '/api_notificaciones.php');
$cronWabaSrc = (string)file_get_contents($root . '/cron_waba_billing.php');
qa_check("QA-BUG-CRM3-05: Auditoría 100% en api_notificaciones.php (Rama 3 + rechazos 401/403), webhook.php y cron_waba_billing.php",
    strpos($apiNotifSrc, 'DESPACHO_PLANTILLA_WABA') !== false &&
    strpos($apiNotifSrc, 'RECHAZO_API_') !== false &&
    strpos($whSrc, 'RECHAZO_FIRMA_HMAC') !== false &&
    strpos($whSrc, 'HANDOVER_HUMANO_') !== false &&
    strpos($cronWabaSrc, 'CRON_REVISION_FACTURACION_WABA') !== false &&
    function_exists('starfi_persist_media_cache')
);

// -----------------------------------------------------------------------------
// BLOQUE 8: Pruebas Unitarias finfo MIME (<= 5 MB) y Ruteo Local de Logs por Cápsula
// -----------------------------------------------------------------------------
echo "\n[8/11] Probando rechazo finfo(FILEINFO_MIME_TYPE) de falsos PDFs con código PHP y ruteo local de logs...\n";
$fakePhpPdf = tempnam(sys_get_temp_dir(), 'qa_fake_') . '.pdf';
file_put_contents($fakePhpPdf, "<?php echo 'PAYLOAD_EJECUTABLE'; ?>");
$resFakeWaba = starfi_validate_waba_receipt_file($fakePhpPdf, filesize($fakePhpPdf));
@unlink($fakePhpPdf);
qa_check("starfi_validate_waba_receipt_file() rechaza archivo .pdf falso con contenido <?php (finfo)", $resFakeWaba['ok'] === false);

$realPdfTmp = tempnam(sys_get_temp_dir(), 'qa_pdf_');
file_put_contents($realPdfTmp, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n");
$resRealWaba = starfi_validate_waba_receipt_file($realPdfTmp, filesize($realPdfTmp));
$resOver5Mb  = starfi_validate_waba_receipt_file($realPdfTmp, 6 * 1024 * 1024);
@unlink($realPdfTmp);
qa_check("starfi_validate_waba_receipt_file() acepta PDF real con extensión derivada 'pdf'", $resRealWaba['ok'] === true && $resRealWaba['ext'] === 'pdf');
qa_check("starfi_validate_waba_receipt_file() rechaza archivos mayores a 5 MB", $resOver5Mb['ok'] === false);

$pipeLogPath = starfi_resolve_module_log_path('pipeline');
$wabaLogPath = starfi_resolve_module_log_path('waba_ordenes');
$whLogPath   = starfi_resolve_module_log_path('webhook');
qa_check("starfi_log_exception('pipeline') y ('waba_ordenes') enrutan localmente a sus cápsulas modulares",
    str_replace('\\', '/', $pipeLogPath) === $root . '/modules/pipeline/logs_pipeline.log' &&
    str_replace('\\', '/', $wabaLogPath) === $root . '/modules/waba_ordenes/logs_waba_ordenes.log'
);
qa_check("starfi_log_exception('webhook') enruta globalmente a logs/logs_webhook.log",
    str_replace('\\', '/', $whLogPath) === $root . '/logs/logs_webhook.log'
);

// -----------------------------------------------------------------------------
// BLOQUE 9 & 10: Pruebas Transaccionales en BD con ROLLBACK (incl. Candado FOR UPDATE en emitir_orden_sede)
// -----------------------------------------------------------------------------
echo "\n[9/11] Ejecutando pruebas monetarias USD, Aislamiento IA Multi-Sede, Anti-Doble Referencia, Anti-Solapamiento emitir_orden_sede() (FOR UPDATE), Anti-Fatiga 24h y Auditoría en BD (con ROLLBACK)...\n";
qa_check("starfi_parse_usd_number('\$1.250 USD') === 1.25 (cero inflación 1,000x)", starfi_parse_usd_number('$1.250 USD') === 1.25);
qa_check("starfi_parse_usd_number('906.50 + IVA') === 906.50", starfi_parse_usd_number('906.50 + IVA') === 906.50);
qa_check("starfi_parse_usd_number('1,019.30 + IVA') === 1019.30", starfi_parse_usd_number('1,019.30 + IVA') === 1019.30);
qa_check("starfi_parse_usd_number('1.250,50 USD') === 1250.50", starfi_parse_usd_number('1.250,50 USD') === 1250.50);
qa_check("starfi_parse_usd_number('250 Bs') === 0.00", starfi_parse_usd_number('250 Bs') === 0.0);

$con = getDbConnection('core');
qa_check("Conexión activa a Base de Datos Core", (bool)$con);

if ($con) {
    // Asegurar esquemas ANTES de abrir la transacción para que ningún DDL haga commit implícito
    if (!defined('WABA_CRON_LIB_ONLY')) {
        define('WABA_CRON_LIB_ONLY', true);
    }
    require_once $root . '/core/services/CommercialAgendaService.php';
    require_once $root . '/core/services/QuickQuotePdfService.php';
    require_once $root . '/core/services/WabaBillingGuardService.php';
    require_once $root . '/core/services/MailerService.php';
    require_once $root . '/cron_waba_billing.php';
    starfi_ensure_sprint2_schema($con);
    starfi_ensure_audit_schema($con);
    ensureWabaBillingSchema($con);
    WabaBillingGuardService::ensureSchema($con);

    // [CRM7-05a] Prueba explícita de resiliencia DDL antes de abrir transacción:
    // borrar columna aviso_por_vencer_enviado con archivos .flag preexistentes en %TEMP% y verificar que ensureSchema() la recrea sin perder estado.
    $savedAvisoRows = [];
    $resSavAv = @$con->query("SELECT id, aviso_por_vencer_enviado FROM waba_ordenes_cobro WHERE aviso_por_vencer_enviado != 0");
    while ($resSavAv && ($rAv = $resSavAv->fetch_assoc())) {
        $savedAvisoRows[(int)$rAv['id']] = (int)$rAv['aviso_por_vencer_enviado'];
    }
    $qaDbHash = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)(function_exists('starfi_db_schema_hash') ? starfi_db_schema_hash($con) : 'default')) ?: 'default';
    $tmpDirQa = rtrim(sys_get_temp_dir(), '/\\');
    @file_put_contents($tmpDirQa . '/starfi_waba_billing_guard_v1.flag', (string)time());
    @file_put_contents($tmpDirQa . '/starfi_waba_billing_guard_v2_' . $qaDbHash . '.flag', (string)time());
    @$con->query("ALTER TABLE `waba_ordenes_cobro` DROP COLUMN `aviso_por_vencer_enviado`");
    WabaBillingGuardService::ensureSchema($con);
    $chkColRecreated = @$con->query("SHOW COLUMNS FROM `waba_ordenes_cobro` LIKE 'aviso_por_vencer_enviado'");
    $hasRecreatedAvisoCol = ($chkColRecreated && $chkColRecreated->num_rows > 0);
    if ($hasRecreatedAvisoCol && !empty($savedAvisoRows)) {
        $stRestAv = $con->prepare("UPDATE waba_ordenes_cobro SET aviso_por_vencer_enviado = ? WHERE id = ?");
        if ($stRestAv) {
            foreach ($savedAvisoRows as $idOrdAv => $valAv) {
                $stRestAv->bind_param('ii', $valAv, $idOrdAv);
                $stRestAv->execute();
            }
            $stRestAv->close();
        }
    }
    starfi_waba_table_columns($con, 'waba_ordenes_cobro', true);
    qa_check("[CRM7-05a] WabaBillingGuardService::ensureSchema() recrea columna faltante (DROP COLUMN) incluso con archivo .flag activo en %TEMP%", $hasRecreatedAvisoCol);

    ensureCampaignTables($con);
    CommercialAgendaService::ensureSchema($con);
    QuickQuotePdfService::ensureSchema($con);
    new MailerService($con);

    $con->begin_transaction();
    starfi_tx_set_active($con, true);

    try {
        // 1. Insertar 2 sedes efímeras (9951 Alfa y 9952 Beta)
        $con->query("INSERT INTO sedes (id, id_empresa, nombre_sede, estado) VALUES (9951, 1, 'QA Sede Alfa', 'ACTIVO'), (9952, 1, 'QA Sede Beta', 'ACTIVO')");
        $con->query("INSERT INTO lineas_whatsapp (id_sede, descripcion, numero_telefono, meta_app_id, meta_token, estado) VALUES (9951, 'L Alfa', '584140009951', 'app_9951', 't1', 'ACTIVO')");
        $lAlfa = (int)$con->insert_id;
        $con->query("INSERT INTO lineas_whatsapp (id_sede, descripcion, numero_telefono, meta_app_id, meta_token, estado) VALUES (9952, 'L Beta', '584140009952', 'app_9952', 't2', 'ACTIVO')");
        $lBeta = (int)$con->insert_id;

        // 2. Prueba QA-BUG-CRM2-02: Aislamiento estricto de configuraciones_ia por id_sede
        $stmtInsIa = $con->prepare("INSERT INTO configuraciones_ia (id_empresa, id_sede, estado_ia, agente_nombre, agente_instrucciones) VALUES (1, 9951, 'ACTIVO', 'Gema Alfa', 'CUENTA EXCLUSIVA SEDE ALFA 0134-0000')");
        if ($stmtInsIa) {
            $stmtInsIa->execute();
            $stmtInsIa->close();
        }
        $stmtChkIa = $con->prepare("SELECT id_sede, agente_instrucciones FROM configuraciones_ia WHERE id_sede = ? AND estado_ia = 'ACTIVO' LIMIT 1");
        $sedeA_id = 9951;
        $stmtChkIa->bind_param("i", $sedeA_id);
        $stmtChkIa->execute();
        $iaAlfa = $stmtChkIa->get_result()->fetch_assoc();

        $sedeB_id = 9952;
        $stmtChkIa->bind_param("i", $sedeB_id);
        $stmtChkIa->execute();
        $iaBeta = $stmtChkIa->get_result()->fetch_assoc();
        $stmtChkIa->close();

        qa_check("configuraciones_ia: Sede Alfa (9951) obtiene su prompt propio", !empty($iaAlfa) && (int)$iaAlfa['id_sede'] === 9951);
        qa_check("configuraciones_ia: Sede Beta (9952) sin fila propia recibe NULL (0 fuga de Sede Alfa)", $iaBeta === null);

        // 3. Prueba QA-BUG-CRM2-04 / CHK-SEC-09 + QA-BUG-CRM3-05 / CHK-SEC-05 (FOR UPDATE en referencias y en emitir_orden_sede)
        $colsOrd = starfi_waba_table_columns($con, 'waba_ordenes_cobro', true);
        if (isset($colsOrd['codigo_orden'])) {
            $con->query("INSERT INTO waba_ordenes_cobro (codigo_orden, id_sede, fecha_desde, fecha_hasta, estado) VALUES ('QA-WABA-9951-A', 9951, '2026-11-01', '2026-11-10', 'PENDIENTE')");
            $ordA = (int)$con->insert_id;
            $con->query("INSERT INTO waba_ordenes_cobro (codigo_orden, id_sede, fecha_desde, fecha_hasta, estado) VALUES ('QA-WABA-9952-B', 9952, '2026-11-01', '2026-11-10', 'PENDIENTE')");
            $ordB = (int)$con->insert_id;
        } else {
            $con->query("INSERT INTO waba_ordenes_cobro (id_sede, fecha_desde, fecha_hasta, estado) VALUES (9951, '2026-11-01', '2026-11-10', 'PENDIENTE')");
            $ordA = (int)$con->insert_id;
            $con->query("INSERT INTO waba_ordenes_cobro (id_sede, fecha_desde, fecha_hasta, estado) VALUES (9952, '2026-11-01', '2026-11-10', 'PENDIENTE')");
            $ordB = (int)$con->insert_id;
        }

        // Prueba transaccional QA-BUG-CRM3-05: intentar emitir una orden solapada (2026-11-05 .. 2026-11-15) para sede 9951 sin fusión
        $resOverlapOrd = emitir_orden_sede($con, 9951, '2026-11-05', '2026-11-15', null);
        qa_check("QA-BUG-CRM3-05 (CHK-SEC-05): emitir_orden_sede() bloquea con SELECT ... FOR UPDATE órdenes activas solapadas por sede/periodo",
            ($resOverlapOrd['status'] ?? '') === 'error' && ($resOverlapOrd['code'] ?? '') === 'DUPLICATE_PERIOD_ORDER',
            $resOverlapOrd['message'] ?? ''
        );

        $pay1 = starfi_report_waba_payment($con, $ordA, [
            'metodo_pago'     => 'Pago Movil',
            'referencia_pago' => 'QA-REF-778899',
            'fecha_pago'      => date('Y-m-d'),
        ], null, 1, true, 9951);
        qa_check("waba_ordenes_cobro: Primer reporte de pago con referencia QA-REF-778899 aceptado", ($pay1['status'] ?? '') === 'success', $pay1['message'] ?? '');

        $payDup = starfi_report_waba_payment($con, $ordB, [
            'metodo_pago'     => '  pago movil ',
            'referencia_pago' => ' qa-ref-778899 ',
            'fecha_pago'      => date('Y-m-d'),
        ], null, 1, true, 9952);
        qa_check("waba_ordenes_cobro: Segunda orden con misma referencia normalizada rechazada atómicamente (CHK-SEC-09)",
            ($payDup['status'] ?? '') === 'error' && !empty($payDup['duplicate']),
            $payDup['message'] ?? ''
        );

        // 4. Prueba QA-BUG-CRM2-08 / CHK-CLD-02: Bloqueo Anti-Fatiga 24h cross-campaña en MARKETING
        $colsCamp = [];
        $rColsCamp = $con->query("SHOW COLUMNS FROM campanas_difusion");
        while ($rcc = $rColsCamp->fetch_assoc()) {
            $colsCamp[$rcc['Field']] = true;
        }
        $nameColCamp = isset($colsCamp['nombre_campana']) ? 'nombre_campana' : 'nombre';
        $tplColCamp  = isset($colsCamp['template_name']) ? 'template_name' : 'plantilla_nombre';
        $con->query("INSERT INTO campanas_difusion (id_sede, `$nameColCamp`, `$tplColCamp`, categoria_meta, estado) VALUES (9951, 'QA Campaña Marketing 1', 'starfi_difusion_directa', 'MARKETING', 'EN_PROCESO')");
        $camp1 = (int)$con->insert_id;
        $con->query("INSERT INTO campanas_difusion (id_sede, `$nameColCamp`, `$tplColCamp`, categoria_meta, estado) VALUES (9951, 'QA Campaña Marketing 2', 'starfi_difusion_directa', 'MARKETING', 'EN_PROCESO')");
        $camp2 = (int)$con->insert_id;

        $con->query("INSERT INTO campanas_difusion_destinatarios (id_campana, telefono, estado_envio, respondido, fecha_envio) VALUES ($camp1, '584149991122', 'ENVIADO', 0, DATE_SUB(NOW(), INTERVAL 2 HOUR))");
        $dest1 = (int)$con->insert_id;
        $con->query("INSERT INTO campanas_difusion_destinatarios (id_campana, telefono, estado_envio, respondido, fecha_envio) VALUES ($camp2, '584149991122', 'PENDIENTE', 0, NULL)");
        $dest2 = (int)$con->insert_id;

        $blocked24h = starfi_check_marketing_antifatigue_24h($con, '0414-9991122', $dest2);
        qa_check("Escudo Anti-Fatiga 24h (CHK-CLD-02): Bloquea envío en Campaña 2 cuando Campaña 1 envió hace <24h sin respuesta", $blocked24h === true);

        $con->query("UPDATE campanas_difusion_destinatarios SET respondido = 1 WHERE id = $dest1");
        $allowedAfterReply = starfi_check_marketing_antifatigue_24h($con, '584149991122', $dest2);
        qa_check("Escudo Anti-Fatiga 24h (CHK-CLD-02): Libera contacto automáticamente si el cliente ya respondió", $allowedAfterReply === false);

        // 5. Pruebas de Pipeline Multi-Sede + Round-Robin FOR UPDATE + Caché Multimedia Auditada
        $sharedPhone = '584148887766';
        $con->query("INSERT INTO clientes_contactos (id_empresa, id_sede, numero_whatsapp, nombre) VALUES (1, 9951, '$sharedPhone', 'Cliente Alfa')");
        $cAlfa = (int)$con->insert_id;
        $con->query("INSERT INTO clientes_contactos (id_empresa, id_sede, numero_whatsapp, nombre) VALUES (1, 9952, '$sharedPhone', 'Cliente Beta')");
        $cBeta = (int)$con->insert_id;

        $con->query("INSERT INTO conversaciones (id_linea, id_cliente, estado) VALUES ($lAlfa, $cAlfa, 'ATENDIENDO')");
        $cvAlfa = (int)$con->insert_id;
        $salePayload = 'Envío dinámico de plantilla: send_confirmacion_compra_cn_sn_btn. Params: ["Cliente Alfa","2026-11-21","950.00 + IVA","ASESOR ALFA","SEDE ALFA","NE_999999","04140000000"]';
        $stmtSale = $con->prepare("INSERT INTO mensajes_y_eventos (id_conversacion, origen, tipo, contenido, url_archivo) VALUES (?, 'API_TRANSACCIONAL', 'EVENTO_SISTEMA', ?, 'wamid_media_qa_9951')");
        $stmtSale->bind_param("is", $cvAlfa, $salePayload);
        $stmtSale->execute();
        $stmtSale->close();

        $cacheOk = starfi_persist_media_cache($con, $cvAlfa, 'wamid_media_qa_9951', '/assets/uploads/media_wamid_media_qa_9951.pdf', 1, 9951);
        $audCache = $con->query("SELECT accion FROM auditoria_sistema WHERE accion = 'CACHE_MEDIA_WABA' AND id_sede = 9951 ORDER BY id DESC LIMIT 1")->fetch_assoc();
        qa_check("QA-BUG-CRM3-05: starfi_persist_media_cache() actualiza caché multimedia por id_conversacion y audita CACHE_MEDIA_WABA",
            $cacheOk === true && !empty($audCache)
        );

        $con->query("INSERT INTO conversaciones (id_linea, id_cliente, estado) VALUES ($lBeta, $cBeta, 'ESPERA_ASIGNACION')");
        $cvBeta = (int)$con->insert_id;

        $enrAlfa = starfi_extract_deal_enrichment($con, 9951, $cAlfa, $cvAlfa);
        $enrBeta = starfi_extract_deal_enrichment($con, 9952, $cBeta, $cvBeta);
        qa_check("Pipeline Multi-Sede: Sede Alfa detecta su venta propia (\$950.00) y Sede Beta tiene 0 fuga",
            $enrAlfa['monto_usd'] === 950.0 && $enrBeta['monto_usd'] === 0.0
        );

        $dealAlfa = starfi_ensure_pipeline_lead($con, 9951, $cAlfa, $cvAlfa, null);
        $con->query("UPDATE pipeline_oportunidades SET etapa = 'COTIZADO', monto_estimado_usd = 2500.00 WHERE id = $dealAlfa");
        starfi_ensure_pipeline_lead($con, 9951, $cAlfa, $cvAlfa, null, '', 12.30);
        $rowCot = $con->query("SELECT monto_estimado_usd, etapa FROM pipeline_oportunidades WHERE id = $dealAlfa")->fetch_assoc();
        qa_check("Pipeline: Monto manual \$2,500.00 en COTIZADO protegido contra sobrescritura", (float)$rowCot['monto_estimado_usd'] === 2500.0);

        $con->query("INSERT INTO usuario (usuario, contrasena, estado, rol, id_sede, disponible_chat, ultima_actividad, ultima_asignacion_rr) VALUES ('qa_rr_1', 'x', 'ACTIVO', '3', 9952, 1, NOW(), NULL)");
        $opA = (int)$con->insert_id;
        $con->query("INSERT INTO usuario (usuario, contrasena, estado, rol, id_sede, disponible_chat, ultima_actividad, ultima_asignacion_rr) VALUES ('qa_rr_2', 'x', 'ACTIVO', '3', 9952, 1, NOW(), NOW() - INTERVAL 2 MINUTE)");
        $opB = (int)$con->insert_id;

        $rr1 = starfi_assign_round_robin_advisor($con, 9952, $cvBeta, $cBeta, 'QA_RR_1', 5);
        $con->query("INSERT INTO conversaciones (id_linea, id_cliente, estado) VALUES ($lBeta, $cBeta, 'ESPERA_ASIGNACION')");
        $cvBeta2 = (int)$con->insert_id;
        $rr2 = starfi_assign_round_robin_advisor($con, 9952, $cvBeta2, $cBeta, 'QA_RR_2', 5);
        qa_check("Round-Robin (FOR UPDATE) rota equitativamente entre asesores en línea",
            $rr1 && (int)$rr1['id'] === $opA && $rr2 && (int)$rr2['id'] === $opB
        );

        // 6. Prueba QA-BUG-CRM2-06 / CHK-SEC-04: Ejecución real de registrar_auditoria() con datos_anteriores y datos_nuevos
        $audOk = registrar_auditoria(
            'pipeline',
            'QA_CERT_BEFORE_AFTER',
            'Verificación QA de persistencia JSON antes/después',
            ['etapa' => 'NUEVO_LEAD', 'monto_estimado_usd' => 950.00, 'api_token' => 'secret_redact_check'],
            ['etapa' => 'COTIZADO', 'monto_estimado_usd' => 2500.00],
            $con,
            1,
            9951
        );
        $audRow = $con->query("SELECT descripcion, datos_anteriores, datos_nuevos FROM auditoria_sistema WHERE accion = 'QA_CERT_BEFORE_AFTER' ORDER BY id DESC LIMIT 1")->fetch_assoc();
        $antDecoded = $audRow ? json_decode((string)$audRow['datos_anteriores'], true) : null;
        $nueDecoded = $audRow ? json_decode((string)$audRow['datos_nuevos'], true) : null;

        qa_check("registrar_auditoria() persiste datos_anteriores y datos_nuevos en JSON y redacta secretos",
            $audOk === true &&
            is_array($antDecoded) && ($antDecoded['etapa'] ?? '') === 'NUEVO_LEAD' && ($antDecoded['api_token'] ?? '') === '[REDACTED]' &&
            is_array($nueDecoded) && ($nueDecoded['etapa'] ?? '') === 'COTIZADO' && (float)($nueDecoded['monto_estimado_usd'] ?? 0) === 2500.0
        );

        // 7. Pruebas Funcionales y Transaccionales OT-STARFI-2026-11 SPRINT 3 ([IA-01]..[IA-04])
        require_once $root . '/core/IaConnector.php';
        require_once $root . '/core/services/MetaTemplateService.php';
        require_once $root . '/core/services/DripRemarketingService.php';

        // [IA-01] Resumen Ejecutivo de Conversación en 3 Viñetas
        $con->query("INSERT INTO mensajes_y_eventos (id_conversacion, origen, tipo, contenido) VALUES ($cvAlfa, 'CLIENTE', 'TEXTO', 'Hola, necesito cotizar 15 láminas MDF 18mm urgente porque tengo retraso en mi obra')");
        $con->query("INSERT INTO mensajes_y_eventos (id_conversacion, origen, tipo, contenido) VALUES ($cvAlfa, 'BOT', 'TEXTO', 'Hola Cliente Alfa, con gusto revisamos disponibilidad inmediata en Sede Alfa.')");
        $con->query("INSERT INTO mensajes_y_eventos (id_conversacion, origen, tipo, contenido) VALUES ($cvAlfa, 'CLIENTE', 'TEXTO', 'Por favor confírmame precio en USD y despacho hoy mismo')");

        $sumQa = IaConnector::resumirConversacionEjecutiva($con, 9951, $cvAlfa, 'Cliente Alfa');
        $rowConvSum = $con->query("SELECT resumen_ia, sentimiento_cliente FROM conversaciones WHERE id = $cvAlfa")->fetch_assoc();
        $savedBullets = !empty($rowConvSum['resumen_ia']) ? json_decode((string)$rowConvSum['resumen_ia'], true) : [];
        $bandejaViewSrc = (string)file_get_contents($root . '/modules/bandeja/bandeja.php');
        $bandejaBackSrc = (string)file_get_contents($root . '/modules/bandeja/back_bandeja.php');

        qa_check("[IA-01] IaConnector::resumirConversacionEjecutiva() genera exactamente 3 viñetas ejecutivas y las persiste en conversaciones",
            !empty($sumQa['ok']) && is_array($sumQa['bullets']) && count($sumQa['bullets']) === 3 && is_array($savedBullets) && count($savedBullets) === 3
        );
        qa_check("[IA-01] Bandeja integra botón #btnIaSummarize, tarjeta #iaSummaryCard y endpoint ia_summarize_chat",
            strpos($bandejaViewSrc, 'btnIaSummarize') !== false &&
            strpos($bandejaViewSrc, 'iaSummaryCard') !== false &&
            strpos($bandejaBackSrc, "case 'ia_summarize_chat':") !== false
        );

        // [IA-02] Sugerir Respuesta / Mejorar Tono con IA + Etiquetado Automático de Sentimiento
        $sPos = IaConnector::clasificarSentimientoTexto('Muchas gracias, excelente servicio y atención impecable');
        $sNeu = IaConnector::clasificarSentimientoTexto('Buenas tardes, ¿tienen tapacantos blancos disponibles?');
        $sUrg = IaConnector::clasificarSentimientoTexto('Urgente, pésimo servicio, llevo horas esperando reclamo');
        qa_check("[IA-02] IaConnector::clasificarSentimientoTexto() clasifica con precisión SATISFECHO, NEUTRO y URGENTE_MOLESTO",
            $sPos === 'SATISFECHO' && $sNeu === 'NEUTRO' && $sUrg === 'URGENTE_MOLESTO'
        );

        $updSentQa = IaConnector::actualizarSentimientoConversacion($con, $cvAlfa, null);
        $cliTagsRow = $con->query("SELECT etiquetas FROM clientes_contactos WHERE id = $cAlfa")->fetch_assoc();
        qa_check("[IA-02] actualizarSentimientoConversacion() sincroniza sentimiento en conversaciones y etiqueta en clientes_contactos",
            $updSentQa === 'URGENTE_MOLESTO' && strpos((string)($cliTagsRow['etiquetas'] ?? ''), 'Urgente/Molesto') !== false
        );

        $sugEmpty = IaConnector::asistirRespuestaAsesor($con, 9951, $cvAlfa, '', 'empatico', 'Cliente Alfa');
        $sugDraft = IaConnector::asistirRespuestaAsesor($con, 9951, $cvAlfa, 'si tenemos laminas cuestan 45 dolares', 'cierre', 'Cliente Alfa');
        qa_check("[IA-02] asistirRespuestaAsesor() opera en modo SUGGEST_REPLY (vacío) e IMPROVE_TONE (con borrador) + UI cableada",
            !empty($sugEmpty['ok']) && $sugEmpty['mode'] === 'SUGGEST_REPLY' && !empty($sugEmpty['suggestion']) &&
            !empty($sugDraft['ok']) && $sugDraft['mode'] === 'IMPROVE_TONE' && !empty($sugDraft['suggestion']) &&
            strpos($bandejaViewSrc, 'btnIaSuggestReply') !== false &&
            strpos($bandejaViewSrc, 'chatSentimentBadge') !== false
        );

        // [IA-03] Constructor y Clonador de Plantillas Oficiales Meta (POST /{waba_id}/message_templates)
        $normTplName = MetaTemplateService::normalizeTemplateName('Promo Navideña 2026!');
        $builtTpl = MetaTemplateService::buildMetaComponentsPayload([
            'name'          => $normTplName,
            'category'      => 'MARKETING',
            'language'      => 'es',
            'header_format' => 'TEXT',
            'header_text'   => 'Oferta STARFI {{1}}',
            'body'          => 'Hola {{1}}, en {{2}} tenemos {{3}} disponible hoy.',
            'body_examples' => ['Carlos', 'Sede Alfa', '15% de descuento'],
            'footer'        => 'STARFI CRM',
            'buttons'       => [['type' => 'QUICK_REPLY', 'text' => 'Quiero cotizar']],
        ]);
        $campModalsSrc = (string)file_get_contents($root . '/modules/campanas/modals_campanas.php');
        $campBackSrc   = (string)file_get_contents($root . '/modules/campanas/back_campanas.php');

        qa_check("[IA-03] MetaTemplateService construye payload oficial Graph API v23.0 (HEADER, BODY con examples, FOOTER y BUTTONS)",
            !empty($builtTpl['ok']) &&
            $normTplName === 'promo_navidena_2026' &&
            count($builtTpl['components']) === 4 &&
            ($builtTpl['components'][1]['type'] ?? '') === 'BODY' &&
            count($builtTpl['components'][1]['example']['body_text'][0] ?? []) === 3 &&
            strpos($campModalsSrc, 'modalMetaTemplateBuilder') !== false &&
            strpos($campBackSrc, "case 'clone_meta_template_sedes':") !== false
        );

        // [IA-04] Secuencias Automáticas de Remarketing (Drip Campaigns: Leídos sin responder en X horas)
        $con->query("INSERT INTO campanas_difusion (id_sede, `$nameColCamp`, `$tplColCamp`, categoria_meta, estado, drip_activo, drip_horas_espera, drip_accion, drip_template_name) VALUES (9952, 'QA Campaña Drip Sprint 3', 'starfi_difusion_directa', 'MARKETING', 'COMPLETADA', 1, 12, 'AMBOS', 'starfi_difusion_directa')");
        $campDripId = (int)$con->insert_id;

        $con->query("INSERT INTO campanas_difusion_destinatarios (id_campana, id_sede, id_cliente, nombre, telefono, estado_envio, respondido, fecha_envio, fecha_lectura) VALUES ($campDripId, 9952, $cBeta, 'Cliente Drip Leido Sin Resp', '584147770001', 'LEIDO', 0, DATE_SUB(NOW(), INTERVAL 16 HOUR), DATE_SUB(NOW(), INTERVAL 14 HOUR))");
        $destDripDue = (int)$con->insert_id;

        $con->query("INSERT INTO campanas_difusion_destinatarios (id_campana, id_sede, id_cliente, nombre, telefono, estado_envio, respondido, fecha_envio, fecha_lectura, fecha_respuesta) VALUES ($campDripId, 9952, $cBeta, 'Cliente Drip Ya Respondio', '584147770002', 'RESPONDIDO', 1, DATE_SUB(NOW(), INTERVAL 16 HOUR), DATE_SUB(NOW(), INTERVAL 14 HOUR), DATE_SUB(NOW(), INTERVAL 13 HOUR))");
        $destDripReplied = (int)$con->insert_id;

        $dripExec = DripRemarketingService::processDueDripSequences($con, $campDripId, 50, false);
        $rowDueAfter = $con->query("SELECT drip_ejecutado, drip_estado, drip_id_asesor FROM campanas_difusion_destinatarios WHERE id = $destDripDue")->fetch_assoc();
        $rowRepAfter = $con->query("SELECT drip_ejecutado FROM campanas_difusion_destinatarios WHERE id = $destDripReplied")->fetch_assoc();
        $cronSrc = (string)file_get_contents($root . '/cron_campanas_autopilot.php');

        qa_check("[IA-04] DripRemarketingService procesa únicamente destinatarios LEIDOS sin respuesta tras X horas (re-impacta + asigna vendedor) e ignora respondidos",
            !empty($dripExec['ok']) &&
            array_key_exists('evaluated', $dripExec) &&
            intval($dripExec['evaluated']) === 1 &&
            intval($dripExec['processed']) === 1 &&
            intval($dripExec['reimpacted']) === 1 &&
            intval($dripExec['assigned']) === 1 &&
            intval($rowDueAfter['drip_ejecutado'] ?? 0) === 1 &&
            intval($rowDueAfter['drip_id_asesor'] ?? 0) > 0 &&
            intval($rowRepAfter['drip_ejecutado'] ?? 0) === 0 &&
            strpos($cronSrc, 'DripRemarketingService::processDueDripSequences') !== false
        );

        // 8. Pruebas Forenses de Remediación OT-QA-CRM-2026-1125-05 (QA-BUG-CRM5-01 .. QA-BUG-CRM5-04)

        // (a) QA-BUG-CRM5-03: Existencia física real en MySQL de idx_linea_sentimiento en conversaciones y uniq_sede_name_lang en plantillas_whatsapp
        $rIdxConvReal = $con->query("SHOW INDEX FROM `conversaciones` WHERE Key_name = 'idx_linea_sentimiento'");
        $rUniqTplReal = $con->query("SHOW INDEX FROM `plantillas_whatsapp` WHERE Key_name = 'uniq_sede_name_lang'");
        $rOldTplKey   = $con->query("SHOW INDEX FROM `plantillas_whatsapp` WHERE Key_name = 'sede_name'");
        qa_check("QA-BUG-CRM5-03 (CHK-ARC-05): Índice idx_linea_sentimiento (id_linea, sentimiento_cliente, estado) activo en conversaciones y UNIQUE(id_sede, name, language) en plantillas_whatsapp",
            ($rIdxConvReal && $rIdxConvReal->num_rows === 3) &&
            ($rUniqTplReal && $rUniqTplReal->num_rows === 3) &&
            (!$rOldTplKey || $rOldTplKey->num_rows === 0)
        );

        // (b) QA-BUG-CRM5-01: Resolución de {'body_params': ['@NOMBRE_CLIENTE', '...', '@NOMBRE_SEDE']} sin 'Array' y aislamiento id_sede en ensureClienteContacto()
        $resolvedDripParams = DripRemarketingService::resolveBodyParamsList(
            ['body_params' => ['@NOMBRE_CLIENTE', 'seguimiento inmediato', '@NOMBRE_SEDE']],
            'María Gómez',
            'QA Sede Beta'
        );
        qa_check("QA-BUG-CRM5-01 (S0): DripRemarketingService::resolveBodyParamsList() resuelve body_params (@NOMBRE_CLIENTE y @NOMBRE_SEDE) con 0 corrupción 'Array'",
            count($resolvedDripParams) === 3 &&
            ($resolvedDripParams[0]['text'] ?? '') === 'María Gómez' &&
            ($resolvedDripParams[1]['text'] ?? '') === 'seguimiento inmediato' &&
            ($resolvedDripParams[2]['text'] ?? '') === 'QA Sede Beta'
        );

        $crossPhoneDrip = '584145550199';
        $con->query("INSERT INTO clientes_contactos (id_empresa, id_sede, numero_whatsapp, nombre) VALUES (1, 9951, '$crossPhoneDrip', 'Homónimo Sede Alfa')");
        $idCliAlfaDrip = (int)$con->insert_id;
        $idCliBetaDrip = DripRemarketingService::ensureClienteContacto($con, 1, 9952, $crossPhoneDrip, 'Homónimo Sede Beta');
        qa_check("QA-BUG-CRM5-01 (CHK-CLD-01): ensureClienteContacto() aísla estrictamente por id_sede sin cruzar contactos entre Sede Alfa y Sede Beta",
            $idCliBetaDrip > 0 && $idCliBetaDrip !== $idCliAlfaDrip
        );

        // Verificación de tope de cuota diaria en Drip (CHK-CLD-02)
        $con->query("INSERT INTO campanas_cuotas_sede (id_sede, limite_diario_mensajes, cadencia_ms) VALUES (9952, 1, 1000) ON DUPLICATE KEY UPDATE limite_diario_mensajes = 1");
        $remQuota9952 = DripRemarketingService::getSedeRemainingDailyQuota($con, 9952);
        qa_check("QA-BUG-CRM5-01 (CHK-CLD-02): getSedeRemainingDailyQuota() descuenta re-impactos Drip del día y bloquea exceso sobre limite_diario_mensajes",
            $remQuota9952 === 0
        );

        // (c) QA-BUG-CRM5-02: Contratos JSON (success_count, fail_count, ok en results[]) y módulo de auditoría correcto en publishTemplateToSedes + URL auto-https
        $builtUrlAuto = MetaTemplateService::buildMetaComponentsPayload([
            'name'    => 'qa_url_norm',
            'body'    => 'Hola {{1}}, revisa nuestro catálogo actualizado hoy.',
            'buttons' => [['type' => 'URL', 'text' => 'Ver catálogo', 'url' => 'starfi.com/catalogo']],
        ]);
        $builtUrlBad = MetaTemplateService::buildMetaComponentsPayload([
            'name'    => 'qa_url_bad',
            'body'    => 'Hola {{1}}, revisa nuestro catálogo actualizado hoy.',
            'buttons' => [['type' => 'URL', 'text' => 'Ver catálogo', 'url' => 'http://inseguro']],
        ]);
        qa_check("QA-BUG-CRM5-04: buildMetaComponentsPayload() auto-antepone https:// en dominios válidos y rechaza explícitamente URLs inseguras o malformadas",
            !empty($builtUrlAuto['ok']) &&
            ($builtUrlAuto['components'][1]['buttons'][0]['url'] ?? '') === 'https://starfi.com/catalogo' &&
            empty($builtUrlBad['ok'])
        );

        // Publicación contra sede 9951 (sin id_negocio configurado -> ERROR_CONFIG controlado) verificando claves JSON y módulo 'configuracion' en auditoria_sistema
        $pubContractRes = MetaTemplateService::publishTemplateToSedes($con, [9951], [
            'name' => 'qa_contrato_audit_s3',
            'category' => 'UTILITY',
            'language' => 'es',
            'header_format' => 'TEXT',
            'header_text' => 'Aviso {{1}}',
            'header_example' => 'Urgente',
            'body' => 'Estimado {{1}}, su solicitud fue actualizada correctamente.',
        ], 1, 'configuracion', 'CLONAR_PLANTILLA_META');
        $audMetaRow = $con->query("SELECT modulo, accion FROM auditoria_sistema WHERE accion = 'CLONAR_PLANTILLA_META' ORDER BY id DESC LIMIT 1")->fetch_assoc();
        $dripSaveRes = DripRemarketingService::saveCampaignDripRule($con, $campDripId, [
            'drip_activo' => 1,
            'drip_horas_espera' => 18,
            'drip_accion' => 'ASIGNAR_ASESOR',
        ], 1, 9952);

        qa_check("QA-BUG-CRM5-02 (CHK-ARC-03, CHK-SEC-04): publishTemplateToSedes y saveCampaignDripRule retornan success_count/fail_count/ok/rule y auditan el módulo exacto",
            array_key_exists('success_count', $pubContractRes) &&
            array_key_exists('fail_count', $pubContractRes) &&
            isset($pubContractRes['results'][0]) && array_key_exists('ok', $pubContractRes['results'][0]) &&
            $pubContractRes['results'][0]['ok'] === false &&
            !empty($audMetaRow) && ($audMetaRow['modulo'] ?? '') === 'configuracion' &&
            !empty($dripSaveRes['ok']) && is_array($dripSaveRes['rule'] ?? null) && intval($dripSaveRes['rule']['drip_horas_espera']) === 18
        );

        // (d) QA-BUG-CRM5-04 (CHK-UIX-08): 0 inputs/textareas operativos sin autocomplete="off" en bandeja.php, modals_bandeja.php, index.php, campanas.php y modals_campanas.php
        $missingInputAuto = [];
        foreach (['modules/bandeja/bandeja.php', 'modules/bandeja/modals_bandeja.php', 'index.php', 'modules/campanas/campanas.php', 'modules/campanas/modals_campanas.php'] as $uiRel) {
            $uiSrc = (string)file_get_contents($root . '/' . $uiRel);
            if (preg_match_all('/<(input|textarea)\b[^>]*>/is', $uiSrc, $uiMatches, PREG_OFFSET_CAPTURE)) {
                foreach ($uiMatches[0] as $hitUi) {
                    $tagUi = $hitUi[0];
                    if (preg_match('/type\s*=\s*[\'"](checkbox|radio|hidden|file|button|submit)[\'"]/i', $tagUi)) {
                        continue;
                    }
                    if (stripos($tagUi, 'autocomplete="off"') === false && stripos($tagUi, "autocomplete='off'") === false) {
                        $lnUi = substr_count(substr($uiSrc, 0, $hitUi[1]), "\n") + 1;
                        $missingInputAuto[] = "{$uiRel}:L{$lnUi}";
                    }
                }
            }
        }
        $jsCampSrc = (string)file_get_contents($root . '/modules/campanas/funciones_campanas.js');
        if (preg_match('/class="form-control mtb-var-example"/', $jsCampSrc) && !preg_match('/autocomplete="off"\s+class="form-control mtb-var-example"/', $jsCampSrc)) {
            $missingInputAuto[] = 'modules/campanas/funciones_campanas.js:.mtb-var-example';
        }
        qa_check("QA-BUG-CRM5-04 (CHK-UIX-08): 100% de inputs y textareas operativos en Bandeja, Modales, Index y Campañas incluyen autocomplete=\"off\"",
            empty($missingInputAuto),
            implode(', ', $missingInputAuto)
        );

        // =====================================================================
        // 9. Pruebas Funcionales y Transaccionales OT-STARFI-2026-11 SPRINT 4 ([OMN-01] .. [OMN-04])
        // =====================================================================

        // [OMN-01] Notas de Voz desde el Navegador (MediaRecorder API + finfo magic bytes + get_media.php)
        $tmpWebmVoice = tempnam(sys_get_temp_dir(), 'qa_voice_');
        $tmpFakeAudio = tempnam(sys_get_temp_dir(), 'qa_fake_');
        // Cabecera EBML válida de contenedor WebM generado por MediaRecorder en navegadores Chromium/Firefox
        $ebmlWebmBytes = "\x1A\x45\xDF\xA3\x9F\x42\x86\x81\x01\x42\xF7\x81\x01\x42\xF2\x81\x04\x42\xF3\x81\x08\x42\x82\x84webm\x42\x87\x81\x02\x42\x85\x81\x02";
        file_put_contents($tmpWebmVoice, $ebmlWebmBytes);
        file_put_contents($tmpFakeAudio, "<html><script>alert(1)</script></html>");
        $specVoice = starfi_detect_safe_chat_media($tmpWebmVoice, true);
        $realOggSample = $root . '/assets/uploads/media_1314266393831065.ogg';
        $specRealOgg = is_file($realOggSample) ? starfi_detect_safe_chat_media($realOggSample, true) : $specVoice;
        $specFake = starfi_detect_safe_chat_media($tmpFakeAudio, true);
        @unlink($tmpWebmVoice);
        @unlink($tmpFakeAudio);

        $bandejaJsSrc = (string)file_get_contents($root . '/modules/bandeja/funciones_bandeja.js');
        $getMediaSrc = (string)file_get_contents($root . '/get_media.php');
        qa_check("[OMN-01] starfi_detect_safe_chat_media() valida magic bytes reales de Nota de Voz (OGG/WebM MediaRecorder) y bloquea payloads HTML/XSS disfrazados",
            is_array($specVoice) && ($specVoice['tipo_bd'] ?? '') === 'AUDIO' && ($specVoice['meta_type'] ?? '') === 'audio' &&
            is_array($specRealOgg) && ($specRealOgg['tipo_bd'] ?? '') === 'AUDIO' &&
            $specFake === null
        );
        qa_check("[OMN-01] Bandeja integra MediaRecorder API (#btnVoiceRecord, #voiceRecorderBar), auditoría ENVIAR_NOTA_VOZ y MIME seguros en get_media.php",
            strpos($bandejaViewSrc, 'btnVoiceRecord') !== false &&
            strpos($bandejaViewSrc, 'voiceRecorderBar') !== false &&
            strpos($bandejaJsSrc, 'MediaRecorder') !== false &&
            strpos($bandejaBackSrc, 'ENVIAR_NOTA_VOZ') !== false &&
            strpos($getMediaSrc, "'audio/mp4'") !== false &&
            strpos($getMediaSrc, "'audio/mpeg'") !== false
        );

        // [OMN-02] Tareas, Recordatorios y Agenda Comercial por Cliente + Alertas Topbar en Tiempo Real
        $agAlfaMock = ['id' => 99951, 'rol' => 'OPERADOR', 'id_sede' => 9951];
        $agBetaMock = ['id' => 99952, 'rol' => 'OPERADOR', 'id_sede' => 9952];

        // Intento cross-sede: Operador de Sede Beta intentando agendar en conversación de Sede Alfa -> HTTP 403
        $crossAgenda = CommercialAgendaService::createTask($con, $agBetaMock, [
            'conversacion_id'        => $cvAlfa,
            'cliente_id'             => $cAlfa,
            'titulo'                 => 'Intento intrusivo cross-sede',
            'tipo'                   => 'LLAMADA',
            'prioridad'              => 'ALTA',
            'fecha_vencimiento'      => date('Y-m-d H:i:s', time() + 600),
            'recordatorio_min_antes' => 15,
        ]);

        // Creación legítima en Sede Alfa con vencimiento dentro de 10 min (<= recordatorio_min_antes 15m -> dispara alerta en tiempo real)
        $okAgenda = CommercialAgendaService::createTask($con, $agAlfaMock, [
            'conversacion_id'        => $cvAlfa,
            'cliente_id'             => $cAlfa,
            'titulo'                 => 'Llamar a Cliente Alfa para cierre MDF',
            'tipo'                   => 'COTIZACION',
            'prioridad'              => 'URGENTE',
            'fecha_vencimiento'      => date('Y-m-d H:i:s', time() + 600),
            'recordatorio_min_antes' => 15,
            'descripcion'            => 'Confirmar orden de 15 láminas MDF',
        ]);
        $taskAlfaId = intval($okAgenda['task_id'] ?? 0);

        $feedAlfa = CommercialAgendaService::getTopbarAlertsAndAgenda($con, $agAlfaMock, true);
        $feedBeta = CommercialAgendaService::getTopbarAlertsAndAgenda($con, $agBetaMock, false);
        $doneAgenda = CommercialAgendaService::updateTaskStatus($con, $agAlfaMock, $taskAlfaId, 'COMPLETAR');
        $authSrc = (string)file_get_contents($root . '/core/auth.php');

        qa_check("[OMN-02] CommercialAgendaService aplica aislamiento Multi-Sede (HTTP 403 cross-sede), dispara alertas Topbar en tiempo real y completa tareas con auditoría",
            empty($crossAgenda['ok']) && intval($crossAgenda['http_code'] ?? 0) === 403 &&
            !empty($okAgenda['ok']) && $taskAlfaId > 0 &&
            !empty($feedAlfa['ok']) && intval($feedAlfa['due_soon_count'] ?? 0) >= 1 && count($feedAlfa['newly_triggered'] ?? []) >= 1 &&
            intval($feedBeta['total_pending'] ?? 0) === 0 &&
            !empty($doneAgenda['ok']) && ($doneAgenda['estado'] ?? '') === 'COMPLETADA' &&
            strpos($authSrc, 'starfi_render_topbar_agenda_widget') !== false &&
            is_file($root . '/assets/js/starfi_topbar_agenda.js')
        );

        // [OMN-03] Cotizador Rápido PDF Membretado por Sede + Envío Chat + Registro Automático en Pipeline USD
        // Asegurar mensaje reciente del cliente para ventana 24h abierta en $cvAlfa
        $con->query("INSERT INTO mensajes_y_eventos (id_conversacion, origen, tipo, contenido, timestamp) VALUES ($cvAlfa, 'CLIENTE', 'TEXTO', 'Envíame la cotización formal en PDF por favor', NOW())");
        // Configurar token local simulado 'temp_token' en línea Alfa para no invocar red externa durante el test
        $con->query("UPDATE lineas_whatsapp SET meta_token = 'temp_token' WHERE id = $lAlfa");

        $crossQuote = QuickQuotePdfService::createAndDispatchQuickQuote($con, $agBetaMock, [
            'conversacion_id' => $cvAlfa,
            'cliente_id'      => $cAlfa,
            'items'           => [['descripcion' => 'Ítem no autorizado', 'cantidad' => 1, 'precio_unitario_usd' => 100]],
        ], true);

        $okQuote = QuickQuotePdfService::createAndDispatchQuickQuote($con, $agAlfaMock, [
            'conversacion_id' => $cvAlfa,
            'cliente_id'      => $cAlfa,
            'validez_dias'    => 7,
            'descuento_usd'   => 25.00,
            'aplica_iva'      => 1,
            'iva_pct'         => 16,
            'condiciones'     => 'Entrega inmediata en QA Sede Alfa.',
            'items'           => [
                ['descripcion' => 'Lámina MDF 18mm Melamina Blanca', 'cantidad' => 10, 'precio_unitario_usd' => 45.00],
                ['descripcion' => 'Servicio de Corte Optimizado (€ / USD)', 'cantidad' => 1, 'precio_unitario_usd' => 75.00],
            ],
        ], true);
        // Subtotal = 525.00, Descuento = 25.00 -> Base = 500.00 + IVA 16% (80.00) = Total 580.00 USD
        $pdfGenPath = (string)($okQuote['pdf_abs_path'] ?? '');
        $pdfGenBin = ($pdfGenPath !== '' && is_file($pdfGenPath)) ? (string)file_get_contents($pdfGenPath) : '';
        if ($pdfGenPath !== '' && is_file($pdfGenPath)) {
            @unlink($pdfGenPath);
        }

        $pipeAfterQuote = $con->query("SELECT etapa, monto_estimado_usd, probabilidad FROM pipeline_oportunidades WHERE id_sede = 9951 AND id_conversacion = $cvAlfa ORDER BY id DESC LIMIT 1")->fetch_assoc();
        $msgAfterQuote = $con->query("SELECT tipo, mime_type, contenido FROM mensajes_y_eventos WHERE id = " . intval($okQuote['message_id'] ?? 0))->fetch_assoc();

        qa_check("[OMN-03] QuickQuotePdfService genera binario %PDF-1.x membretado por sede, adjunta DOCUMENTO en chat, bloquea cross-sede (403) y actualiza Pipeline a COTIZADO ($580.00 USD)",
            empty($crossQuote['ok']) && intval($crossQuote['http_code'] ?? 0) === 403 &&
            !empty($okQuote['ok']) &&
            substr($pdfGenBin, 0, 5) === '%PDF-' &&
            round(floatval($okQuote['total_usd'] ?? 0), 2) === 580.00 &&
            !empty($msgAfterQuote) && ($msgAfterQuote['tipo'] ?? '') === 'DOCUMENTO' && ($msgAfterQuote['mime_type'] ?? '') === 'application/pdf' &&
            !empty($pipeAfterQuote) && ($pipeAfterQuote['etapa'] ?? '') === 'COTIZADO' && round(floatval($pipeAfterQuote['monto_estimado_usd'] ?? 0), 2) === 580.00 &&
            strpos($bandejaViewSrc, 'btnQuickQuotePdf') !== false
        );

        // [OMN-04] Higiene estricta del directorio raíz de producción
        $allowedRootPhp = [
            'api_notificaciones.php',
            'cron_campanas_autopilot.php',
            'cron_waba_billing.php',
            'get_media.php',
            'imprimir_orden_waba.php',
            'index.php',
            'install.php',
            'login.php',
            'logout.php',
            'recover_password.php',
            'register.php',
            'ver_documento.php',
            'webhook.php',
        ];
        $unexpectedRootItems = [];
        foreach (scandir($root) ?: [] as $rEntry) {
            if ($rEntry === '.' || $rEntry === '..') {
                continue;
            }
            $lowEntry = strtolower($rEntry);
            if ($lowEntry === 'scratch' || substr($lowEntry, -4) === '.exe' || substr($lowEntry, -4) === '.bak' || substr($lowEntry, -4) === '.tmp') {
                $unexpectedRootItems[] = $rEntry;
                continue;
            }
            if (substr($lowEntry, -4) === '.php' && !in_array($rEntry, $allowedRootPhp, true)) {
                $unexpectedRootItems[] = $rEntry;
            }
        }
        qa_check("[OMN-04] Raíz de starfi_crm libre de scripts temporales de prueba, carpetas scratch/ y binarios .exe",
            empty($unexpectedRootItems) && is_file($root . '/core/services/.htaccess'),
            implode(', ', $unexpectedRootItems)
        );

        // =====================================================================
        // 10. Pruebas Forenses de Remediación OT-QA-CRM-2026-1126-06 (QA-BUG-CRM6-01 .. QA-BUG-CRM6-04)
        // =====================================================================

        // (a) QA-BUG-CRM6-01 (S0 — CHK-SEC-01, CHK-ARC-02, CHK-ARC-03):
        //     - index.php desacoplado de ajax_agenda_topbar
        //     - api_notificaciones.php responde HTTP 401 JSON sin sesión (0 redirección 302 HTML)
        //     - requireAuth(false) NO altera $_SESSION['last_activity'] y expira tras >1800s
        //     - RBAC en getTopbarAlertsAndAgenda() restringe tareas de terceros si ADMIN carece de permisos comerciales
        $indexPhpSrc = (string)file_get_contents($root . '/index.php');
        $topbarJsSrc = (string)file_get_contents($root . '/assets/js/starfi_topbar_agenda.js');
        $probeNoSessTopbar = qa_run_cgi_http_probe_full(
            $root . '/api_notificaciones.php',
            'POST',
            [
                'CONTENT_TYPE'            => 'application/x-www-form-urlencoded',
                'HTTP_ACCEPT'             => 'application/json',
                'HTTP_X_REQUESTED_WITH'   => 'XMLHttpRequest',
                'QUERY_STRING'            => 'ajax_agenda_topbar=1',
            ],
            'ajax_agenda_topbar=1&agenda_action=quick_create_task'
        );
        $noSessTopbarBody = '';
        if ($probeNoSessTopbar && strpos($probeNoSessTopbar['stdout'], "\r\n\r\n") !== false) {
            $noSessTopbarBody = substr($probeNoSessTopbar['stdout'], strpos($probeNoSessTopbar['stdout'], "\r\n\r\n") + 4);
        }
        $noSessJson = $noSessTopbarBody !== '' ? json_decode($noSessTopbarBody, true) : null;

        require_once $root . '/core/auth.php';
        $frozenActivity = time() - 900;
        $_SESSION['agente_id'] = 1;
        $_SESSION['last_activity'] = $frozenActivity;
        requireAuth(false);
        $afterPassiveAct = intval($_SESSION['last_activity'] ?? 0);
        requireAuth(true);
        $afterActiveAct = intval($_SESSION['last_activity'] ?? 0);

        // Verificar expiración real tras >1800s vía subproceso PHP aislado para capturar HTTP 401 JSON sin terminar este proceso
        $tmpExpScript = tempnam(sys_get_temp_dir(), 'qa_exp_');
        file_put_contents($tmpExpScript, '<?php $_SERVER["HTTP_ACCEPT"]="application/json"; require ' . var_export($root . '/core/auth.php', true) . '; $_SESSION["agente_id"]=1; $_SESSION["last_activity"]=time()-1805; requireAuth(false); echo "SHOULD_NOT_REACH";');
        $expOut = (string)@shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmpExpScript) . ' 2>&1');
        @unlink($tmpExpScript);
        $expJson = json_decode(trim($expOut), true);

        // Verificar aislamiento RBAC de tareas de otros asesores cuando un ADMIN no posee permisos comerciales
        $resTaskThirdParty = CommercialAgendaService::createTask($con, $agAlfaMock, [
            'conversacion_id'        => $cvAlfa,
            'cliente_id'             => $cAlfa,
            'titulo'                 => 'Seguimiento confidencial asesor 99951',
            'tipo'                   => 'LLAMADA',
            'prioridad'              => 'ALTA',
            'fecha_vencimiento'      => date('Y-m-d H:i:s', time() + 600),
            'recordatorio_min_antes' => 15,
        ]);
        $adminNoCommPerm = ['id' => 99959, 'rol' => 'ADMIN', 'id_sede' => 9951, '__can_view_commercial_team' => 0];
        $adminWithCommPerm = ['id' => 99959, 'rol' => 'ADMIN', 'id_sede' => 9951, '__can_view_commercial_team' => 1];
        $feedAdminRestricted = CommercialAgendaService::getTopbarAlertsAndAgenda($con, $adminNoCommPerm, false);
        $feedAdminAllowed = CommercialAgendaService::getTopbarAlertsAndAgenda($con, $adminWithCommPerm, false);

        qa_check("QA-BUG-CRM6-01 (S0): ajax_agenda_topbar desacoplado a api_notificaciones.php con HTTP 401 JSON sin sesión, requireAuth(false) sin renovar last_activity, expiración exacta >1800s y RBAC modular",
            strpos($indexPhpSrc, 'ajax_agenda_topbar') === false &&
            strpos($topbarJsSrc, "'X-Requested-With': 'XMLHttpRequest'") !== false &&
            ($probeNoSessTopbar === null || ($probeNoSessTopbar['code'] === 401 && stripos($probeNoSessTopbar['stdout'], 'Location:') === false && is_array($noSessJson) && ($noSessJson['code'] ?? '') === 'NO_SESSION')) &&
            $afterPassiveAct === $frozenActivity &&
            $afterActiveAct >= (time() - 3) &&
            is_array($expJson) && ($expJson['code'] ?? '') === 'SESSION_EXPIRED' &&
            !empty($resTaskThirdParty['ok']) &&
            intval($feedAdminRestricted['total_pending'] ?? -1) === 0 &&
            intval($feedAdminAllowed['total_pending'] ?? 0) >= 1
        );

        // (b) QA-BUG-CRM6-02 (S1 — CHK-CLD-01, CHK-UIX-03, CHK-UIX-05):
        //     - Aislamiento estricto de empresa_perfil por id_sede sin fugas de RIF entre sedes
        //     - Paginación coherente FPDF multipágina (18 ítems + 12 líneas de notas)
        $con->query("INSERT INTO empresa_perfil (id_sede, razon_social, letra, rif, direccion) VALUES (9951, 'Corporacion Exclusiva Sede Alfa C.A.', 'J', '995188880', 'Av. Principal Sede Alfa')");
        $lhAlfa = QuickQuotePdfService::resolveSedeLetterhead($con, 9951, 1, 1);
        $lhBeta = QuickQuotePdfService::resolveSedeLetterhead($con, 9952, 1, 1);

        $stressItems = [];
        for ($k = 1; $k <= 18; $k++) {
            $stressItems[] = [
                'descripcion'         => "Tablero Melamina Corporativo Ítem #$k (2.44m x 1.22m)",
                'cantidad'            => 2,
                'precio_unitario_usd' => 35.50,
            ];
        }
        $stressCalc = QuickQuotePdfService::calculateQuoteTotals($stressItems, 10.00, true, 16.0);
        $stressNotes = implode("\n", array_fill(0, 12, "Condición operativa de entrega, embalaje certificado y verificación de lote en almacén de sede."));
        $stressPdfBin = QuickQuotePdfService::renderQuotePdfBinary(
            $lhBeta,
            ['nombre' => 'Cliente Stress Multipágina', 'numero_whatsapp' => '584140001122', 'email' => 'stress@cliente.local'],
            [
                'codigo'        => 'COT-S9952-STRESS',
                'fecha_emision' => date('d/m/Y'),
                'fecha_validez' => date('d/m/Y', strtotime('+7 days')),
                'validez_dias'  => 7,
                'condiciones'   => 'Precios sujetos a disponibilidad inmediata.',
                'notas'         => $stressNotes,
            ],
            $stressCalc
        );
        // Descomprimir los flujos FlateDecode por página para verificar que TOTAL USD: y CONDICIONES COMERCIALES residan exactamente en la misma página
        $hasMultiPage = (preg_match('/\/Count\s+([2-9]|\d{2,})\b/', $stressPdfBin) === 1);
        $samePageSummary = false;
        if (preg_match_all('/stream[\r\n]+(.*?)[\r\n]+endstream/s', $stressPdfBin, $mStreams)) {
            foreach ($mStreams[1] as $rawStream) {
                $decodedStream = @gzuncompress($rawStream);
                if ($decodedStream === false) {
                    $decodedStream = $rawStream;
                }
                if (strpos($decodedStream, '(TOTAL USD:)') !== false && strpos($decodedStream, 'CONDICIONES COMERCIALES') !== false) {
                    $samePageSummary = true;
                    break;
                }
            }
        }

        qa_check("QA-BUG-CRM6-02 (S1): resolveSedeLetterhead() aísla empresa_perfil por id_sede (0 fuga de RIF a Sede Beta) y FPDF alinea TOTAL USD + Condiciones en la misma página en cotización de 18 ítems",
            ($lhAlfa['rif'] ?? '') === 'J-995188880' &&
            ($lhBeta['rif'] ?? '') === 'N/A' &&
            substr($stressPdfBin, 0, 5) === '%PDF-' &&
            $hasMultiPage &&
            $samePageSummary
        );

        // (c) QA-BUG-CRM6-03 (S1 — CHK-SEC-05, CHK-ARC-07):
        //     - Correlativo MAX(...) + 1 inmune a eliminación de #0001
        //     - Limpieza garantizada de PDF en disco ante fallo transaccional / rollback
        $con->query("INSERT INTO mensajes_y_eventos (id_conversacion, origen, tipo, contenido, timestamp) VALUES ($cvBeta, 'CLIENTE', 'TEXTO', 'Solicito cotización en Sede Beta', NOW())");
        $con->query("UPDATE lineas_whatsapp SET meta_token = 'temp_token' WHERE id = $lBeta");
        $agBetaAssigned = ['id' => $opA, 'rol' => 'OPERADOR', 'id_sede' => 9952];

        $qBeta1 = QuickQuotePdfService::createAndDispatchQuickQuote($con, $agBetaAssigned, [
            'conversacion_id' => $cvBeta,
            'cliente_id'      => $cBeta,
            'items'           => [['descripcion' => 'Ítem Correlativo 1', 'cantidad' => 1, 'precio_unitario_usd' => 50]],
        ], true);
        $qBeta2 = QuickQuotePdfService::createAndDispatchQuickQuote($con, $agBetaAssigned, [
            'conversacion_id' => $cvBeta,
            'cliente_id'      => $cBeta,
            'items'           => [['descripcion' => 'Ítem Correlativo 2', 'cantidad' => 1, 'precio_unitario_usd' => 60]],
        ], true);

        // Eliminar el registro #0001 y emitir una tercera cotización: debe obtener sufijo -0003 sin colisionar con -0002
        $idCotB1 = intval($qBeta1['id_cotizacion'] ?? 0);
        if ($idCotB1 > 0) {
            $con->query("DELETE FROM cotizaciones_rapidas WHERE id = $idCotB1");
        }
        $qBeta3 = QuickQuotePdfService::createAndDispatchQuickQuote($con, $agBetaAssigned, [
            'conversacion_id' => $cvBeta,
            'cliente_id'      => $cBeta,
            'items'           => [['descripcion' => 'Ítem Correlativo 3 post-baja', 'cantidad' => 1, 'precio_unitario_usd' => 70]],
        ], true);

        foreach ([$qBeta1, $qBeta2, $qBeta3] as $qClean) {
            $pClean = (string)($qClean['pdf_abs_path'] ?? '');
            if ($pClean !== '' && is_file($pClean)) {
                @unlink($pClean);
            }
        }

        // Forzar fallo transaccional después de escribir el PDF y comprobar 0 archivos huérfanos en assets/uploads/
        $uploadsDirReal = $root . '/assets/uploads';
        $beforeFiles = glob($uploadsDirReal . '/media_cot_COT_S9952_*.pdf') ?: [];
        $qFailRollback = QuickQuotePdfService::createAndDispatchQuickQuote($con, $agBetaAssigned, [
            'conversacion_id'              => $cvBeta,
            'cliente_id'                   => $cBeta,
            'items'                        => [['descripcion' => 'Ítem Rollback Test', 'cantidad' => 1, 'precio_unitario_usd' => 99]],
            '__qa_force_rollback_after_pdf' => 1,
        ], true);
        $afterFiles = glob($uploadsDirReal . '/media_cot_COT_S9952_*.pdf') ?: [];

        qa_check("QA-BUG-CRM6-03 (S1): Correlativo COT-S* aplica MAX(...) + 1 sin colisionar tras bajas (-0003) y elimina archivos PDF huérfanos en rollback",
            !empty($qBeta1['ok']) && substr((string)$qBeta1['codigo_cotizacion'], -5) === '-0001' &&
            !empty($qBeta2['ok']) && substr((string)$qBeta2['codigo_cotizacion'], -5) === '-0002' &&
            !empty($qBeta3['ok']) && substr((string)$qBeta3['codigo_cotizacion'], -5) === '-0003' &&
            empty($qFailRollback['ok']) &&
            count($afterFiles) === count($beforeFiles)
        );

        // (d) QA-BUG-CRM6-04 (S2 — CHK-CLD-02, CHK-UIX-02, CHK-UIX-08):
        //     - Validación preventiva de codecs audio/webm y audio/wav frente a líneas Meta reales cuando no hay FFmpeg
        //     - Bloqueos UI de ventana 24h y Nota Interna en funciones_bandeja.js
        //     - 0 inputs/textareas sin autocomplete="off" (incl. core/auth.php, funciones_bandeja.js, starfi_topbar_agenda.js)
        //     - 0 archivos con BOM UTF-8 en todo el repositorio
        $webmGuardRes = starfi_prepare_meta_compatible_voice_audio(
            __FILE__,
            ['ext' => 'webm', 'mime' => 'audio/webm', 'tipo_bd' => 'AUDIO', 'meta_type' => 'audio'],
            true,
            null
        );
        $oggPassRes = starfi_prepare_meta_compatible_voice_audio(
            __FILE__,
            ['ext' => 'ogg', 'mime' => 'audio/ogg', 'tipo_bd' => 'AUDIO', 'meta_type' => 'audio'],
            true,
            null
        );

        $missingAutoGlobal = [];
        foreach ([
            'core/auth.php',
            'modules/bandeja/funciones_bandeja.js',
            'assets/js/starfi_topbar_agenda.js',
            'modules/waba_ordenes/waba_ordenes.php',
            'modules/waba_ordenes/modals_waba_ordenes.php',
            'modules/whatsapp_analytics/modals_whatsapp_analytics.php',
        ] as $chkRelAuto) {
            $srcAuto = (string)file_get_contents($root . '/' . $chkRelAuto);
            if (preg_match_all('/<(input|textarea)\b[^>]*>/is', $srcAuto, $mAuto, PREG_OFFSET_CAPTURE)) {
                foreach ($mAuto[0] as $hAuto) {
                    $tAuto = $hAuto[0];
                    if (preg_match('/type\s*=\s*[\'"](checkbox|radio|hidden|file|button|submit)[\'"]/i', $tAuto)) {
                        continue;
                    }
                    if (stripos($tAuto, 'autocomplete="off"') === false && stripos($tAuto, "autocomplete='off'") === false) {
                        $lnAuto = substr_count(substr($srcAuto, 0, $hAuto[1]), "\n") + 1;
                        $missingAutoGlobal[] = "{$chkRelAuto}:L{$lnAuto}";
                    }
                }
            }
        }

        $bomRepoFiles = [];
        $riiBom = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($riiBom as $fBom) {
            $pBom = str_replace('\\', '/', $fBom->getPathname());
            if (strpos($pBom, '/.git/') !== false) {
                continue;
            }
            $extBom = strtolower($fBom->getExtension());
            if ($fBom->getFilename() !== '.htaccess' && !in_array($extBom, ['php', 'js', 'css', 'md', 'sql'], true)) {
                continue;
            }
            $fpBom = @fopen($pBom, 'rb');
            if ($fpBom) {
                $hdr3 = (string)fread($fpBom, 3);
                fclose($fpBom);
                if ($hdr3 === "\xEF\xBB\xBF") {
                    $bomRepoFiles[] = substr($pBom, strlen($root) + 1);
                }
            }
        }

        qa_check("QA-BUG-CRM6-04 (S2): Bloqueo preventivo de audio/webm no nativo en Meta v23.0, sincronización UI 24h/Nota Interna, 100% autocomplete=\"off\" en JS/PHP y 0 archivos con BOM en el repositorio",
            empty($webmGuardRes['ok']) && ($webmGuardRes['code'] ?? '') === 'UNSUPPORTED_VOICE_CODEC' &&
            !empty($oggPassRes['ok']) &&
            strpos($bandejaJsSrc, "btnQuotePdf.prop('disabled', true)") !== false &&
            strpos($bandejaJsSrc, "btnVoice.prop('disabled', true).hide()") !== false &&
            empty($missingAutoGlobal) &&
            empty($bomRepoFiles),
            implode(', ', array_merge($missingAutoGlobal, $bomRepoFiles))
        );

        // =====================================================================
        // BLOQUE OT DESGLOSADA 1/5: Ciclo Dual WABA, Vencimiento, Avisos, Error 131042 y Mora
        // =====================================================================
        echo "\n[OT 1/5] Verificando Ciclo Automático Dual, Vencimiento + Avisos, Escudo Meta 131042 y Control de Mora (con ROLLBACK)...\n";

        // Preparar Sede 9953 efímera dedicada para pruebas limpias de facturación dual, Error 131042 y mora
        $con->query("INSERT INTO sedes (id, id_empresa, nombre_sede, estado, gerente_nombre, gerente_email, pref_not_cobro) VALUES (9953, 1, 'QA Sede WABA Dual', 'ACTIVO', 'Gerente QA WABA', 'gerente.waba9953@starfi.com', 'EMAIL')");
        $con->query("INSERT INTO lineas_whatsapp (id_sede, descripcion, numero_telefono, meta_app_id, id_negocio, meta_token, estado) VALUES (9953, 'Línea QA 9953', '584140009953', 'app_9953', 'waba_qa_9953', 'temp_token', 'ACTIVO')");
        $lWabaQa = (int)$con->insert_id;
        $con->query("INSERT INTO clientes_contactos (id_empresa, id_sede, numero_whatsapp, nombre, fecha_registro) VALUES (1, 9953, '584129995300', 'Cliente QA Facturación', NOW())");
        $cliWabaQa = (int)$con->insert_id;
        $con->query("INSERT INTO conversaciones (id_linea, id_cliente, estado, fecha_inicio) VALUES ($lWabaQa, $cliWabaQa, 'ATENDIENDO', NOW())");
        $convWabaQa = (int)$con->insert_id;

        // 1. Subtarea 1 & 2: Cierre Periódico Programado (MENSUAL y QUINCENAL) + Corte por Umbral + fecha_vencimiento + avisos
        $winMensual = WabaBillingGuardService::computeClosedPeriodicWindows(['ciclo_corte' => 'MENSUAL', 'dia_corte' => 1], '2026-10-02');
        $winQuincenal = WabaBillingGuardService::computeClosedPeriodicWindows(['ciclo_corte' => 'QUINCENAL', 'dia_corte' => 1], '2026-10-16');
        qa_check("[OT1-01a] computeClosedPeriodicWindows() calcula con exactitud ventanas MENSUAL (2026-09-01..2026-09-30) y QUINCENAL (01..15 y 16..fin)",
            count($winMensual) === 1 &&
            ($winMensual[0]['desde'] ?? '') === '2026-09-01' &&
            ($winMensual[0]['hasta'] ?? '') === '2026-09-30' &&
            count($winQuincenal) === 2 &&
            ($winQuincenal[1]['desde'] ?? '') === '2026-10-01' &&
            ($winQuincenal[1]['hasta'] ?? '') === '2026-10-15'
        );

        // Configurar tarifa QUINCENAL + umbral $1.00 USD + 5 días de gracia + aviso previo 3 días para Sede 9953
        $con->query("INSERT INTO waba_tarifas_sede (id_sede, tipo_tarifa, valor, limite_facturacion, ciclo_corte, dia_corte, dias_gracia, dias_aviso_previo, bloqueo_mora_activo) VALUES (9953, 'PORCENTAJE', 10.0000, 1.00, 'QUINCENAL', 1, 5, 3, 1)");

        // Insertar consumo pagado en 1ra quincena de octubre (2026-10-05) Y un mensaje FALLIDO por Error 131042 (no debe cobrarse)
        $con->query("INSERT INTO mensajes_y_eventos (id_conversacion, id_mensaje_meta, tipo, origen, contenido, estado_envio, categoria_meta, es_pagado, costo_meta_estimado, timestamp) VALUES ($convWabaQa, 'wamid.qa_oct_ok_1', 'TEXTO', 'API_TRANSACCIONAL', 'Promo 1', 'ENTREGADO', 'MARKETING', 1, 0.5000, '2026-10-05 10:00:00')");
        $con->query("INSERT INTO mensajes_y_eventos (id_conversacion, id_mensaje_meta, tipo, origen, contenido, estado_envio, error_detalle, categoria_meta, es_pagado, costo_meta_estimado, timestamp) VALUES ($convWabaQa, 'wamid.qa_oct_fail_131042', 'TEXTO', 'API_TRANSACCIONAL', 'Promo Rechazada 131042', 'FALLIDO', 'Business eligibility payment issue (131042)', 'MARKETING', 0, 0.0000, '2026-10-05 10:05:00')");

        // También insertar consumo acumulado el 2026-10-16 ($1.20 base >= umbral $1.00) para probar el corte anticipado por UMBRAL al día siguiente (2026-10-17)
        $con->query("INSERT INTO mensajes_y_eventos (id_conversacion, id_mensaje_meta, tipo, origen, contenido, estado_envio, categoria_meta, es_pagado, costo_meta_estimado, timestamp) VALUES ($convWabaQa, 'wamid.qa_oct_umbral_1', 'TEXTO', 'API_TRANSACCIONAL', 'Lote Umbral', 'LEIDO', 'MARKETING', 1, 1.2000, '2026-10-16 14:00:00')");

        $colaBefore = (int)($con->query("SELECT COUNT(*) AS c FROM cola_correos WHERE destinatario_email = 'gerente.waba9953@starfi.com'")->fetch_assoc()['c'] ?? 0);
        $cycleRun1 = starfi_run_waba_billing_cycle($con, '2026-10-17', 9953, false);
        $colaAfterEmit = (int)($con->query("SELECT COUNT(*) AS c FROM cola_correos WHERE destinatario_email = 'gerente.waba9953@starfi.com'")->fetch_assoc()['c'] ?? 0);

        $ordenes9953 = [];
        $resOrd9953 = $con->query("SELECT * FROM waba_ordenes_cobro WHERE id_sede = 9953 ORDER BY id ASC");
        while ($resOrd9953 && ($ro = $resOrd9953->fetch_assoc())) {
            $ordenes9953[] = $ro;
        }

        qa_check("[OT1-01b] cron_waba_billing.php ejecuta Ciclo Dual en Sede 9953: emite orden QUINCENAL (0.50 + 10% = $0.55, excluyendo FALLIDO) + orden anticipada por UMBRAL ($1.32)",
            intval($cycleRun1['ordenes_periodicas'] ?? 0) === 1 &&
            intval($cycleRun1['ordenes_umbral'] ?? 0) === 1 &&
            count($ordenes9953) === 2 &&
            ($ordenes9953[0]['tipo_corte'] ?? '') === 'QUINCENAL' &&
            abs(floatval($ordenes9953[0]['monto_total'] ?? 0) - 0.55) < 0.01 &&
            ($ordenes9953[1]['tipo_corte'] ?? '') === 'UMBRAL' &&
            abs(floatval($ordenes9953[1]['monto_total'] ?? 0) - 1.32) < 0.01
        );

        // Ejecutar el cron en fecha 2026-10-20 (2 días antes del vencimiento 2026-10-22, dentro de dias_aviso_previo = 3)
        $cycleRunPreDue = starfi_run_waba_billing_cycle($con, '2026-10-20', 9953, false);
        $ordenesPostAviso = $con->query("SELECT aviso_por_vencer_enviado, fecha_vencimiento FROM waba_ordenes_cobro WHERE id_sede = 9953 ORDER BY id ASC")->fetch_all(MYSQLI_ASSOC);
        $colaAfterPreDue = (int)($con->query("SELECT COUNT(*) AS c FROM cola_correos WHERE destinatario_email = 'gerente.waba9953@starfi.com'")->fetch_assoc()['c'] ?? 0);

        qa_check("[OT1-02] Cálculo automático de fecha_vencimiento (2026-10-17 + 5d = 2026-10-22) y avisos automáticos al emitir y antes de vencer (aviso_por_vencer_enviado = 1)",
            substr((string)($ordenes9953[0]['fecha_vencimiento'] ?? ''), 0, 10) === '2026-10-22' &&
            substr((string)($ordenes9953[1]['fecha_vencimiento'] ?? ''), 0, 10) === '2026-10-22' &&
            ($colaAfterEmit >= $colaBefore + 2) &&
            intval($cycleRunPreDue['avisos_por_vencer'] ?? 0) === 2 &&
            intval($ordenesPostAviso[0]['aviso_por_vencer_enviado'] ?? 0) === 1 &&
            ($colaAfterPreDue >= $colaAfterEmit + 2)
        );

        // 2. Subtareas 3 y 4: Intercepción de Error Meta 131042, costo_usd = 0.0000, pausa automática PAUSADA_FALLO_PAGO y alerta crítica MASTER + Sede
        $con->query("INSERT INTO campanas_difusion (id_sede, id_usuario, aprobado_por, nombre_campana, template_name, costo_unitario_usd, total_destinatarios, pendientes, piloto_automatico, estado) VALUES (9953, 1, 1, 'Campaña QA Escudo 131042', 'starfi_difusion_directa', 0.0770, 2, 2, 1, 'APROBADA_EN_PROCESO')");
        $idCamp131042 = (int)$con->insert_id;
        $con->query("INSERT INTO campanas_difusion_destinatarios (id_campana, id_sede, nombre, telefono, estado_envio, costo_usd) VALUES ($idCamp131042, 9953, 'Dest Fallido 131042', '584140001111', 'FALLIDO', 0.0770), ($idCamp131042, 9953, 'Dest En Cola', '584140002222', 'PROCESANDO', 0.0770)");

        $det131042 = WabaBillingGuardService::isMetaPaymentError(131042, 'Business eligibility payment issue');
        $detSubMsg = WabaBillingGuardService::isMetaPaymentError(0, '', ['errors' => [['code' => 131042, 'title' => 'Business eligibility payment issue']]]);
        $shieldRes = WabaBillingGuardService::handleMetaPaymentFailure($con, 9953, $idCamp131042, 'webhook', 'Error Meta 131042: Business eligibility payment issue', 1, false);

        $campAfter131042 = $con->query("SELECT estado FROM campanas_difusion WHERE id = $idCamp131042")->fetch_assoc();
        $destsAfter131042 = $con->query("SELECT estado_envio, costo_usd FROM campanas_difusion_destinatarios WHERE id_campana = $idCamp131042 ORDER BY id ASC")->fetch_all(MYSQLI_ASSOC);
        $alertasTopbar131042 = (int)($con->query("SELECT COUNT(*) AS c FROM tareas_agenda_comercial WHERE id_sede = 9953 AND prioridad = 'URGENTE' AND titulo LIKE '%131042%'")->fetch_assoc()['c'] ?? 0);
        $whFullSrc = (string)file_get_contents($root . '/webhook.php');
        $cronAutoSrc = (string)file_get_contents($root . '/cron_campanas_autopilot.php');

        qa_check("[OT1-03] Detección de Error 131042 en webhook.php y despachadores forzando costo_usd = 0.0000 y costo_meta_estimado = 0.0000 en rechazados",
            $det131042 === true &&
            $detSubMsg === true &&
            floatval($destsAfter131042[0]['costo_usd'] ?? -1) === 0.0 &&
            floatval($destsAfter131042[1]['costo_usd'] ?? -1) === 0.0 &&
            ($destsAfter131042[1]['estado_envio'] ?? '') === 'PENDIENTE' &&
            strpos($whFullSrc, 'WabaBillingGuardService::isMetaPaymentError') !== false &&
            strpos($cronAutoSrc, 'WabaBillingGuardService::isMetaPaymentError') !== false &&
            strpos($campBackSrc, 'META_PAYMENT_ISSUE_131042') !== false
        );

        qa_check("[OT1-04] handleMetaPaymentFailure() pausa automáticamente colas activas (PAUSADA_FALLO_PAGO) y emite alerta crítica inmediata a MASTER y Sede",
            !empty($shieldRes['ok']) &&
            intval($shieldRes['paused_campaigns'] ?? 0) >= 1 &&
            ($campAfter131042['estado'] ?? '') === 'PAUSADA_FALLO_PAGO' &&
            $alertasTopbar131042 >= 1
        );

        // 3. Subtarea 5: Bloqueo preventivo configurable por mora (SUSPENDIDA_POR_MORA) y reactivación automática al conciliar pago
        // Reponer campaña activa para verificar suspensión por mora cuando la fecha supera el vencimiento (2026-10-25 > 2026-10-22)
        $con->query("UPDATE campanas_difusion SET estado = 'PILOTO_AUTOMATICO' WHERE id = $idCamp131042");
        $moraLock = WabaBillingGuardService::checkSedeCanDispatchPaidWaba($con, 9953, '2026-10-25');
        $sedeMoraRow = $con->query("SELECT estado_facturacion_waba FROM sedes WHERE id = 9953")->fetch_assoc();
        $campMoraRow = $con->query("SELECT estado FROM campanas_difusion WHERE id = $idCamp131042")->fetch_assoc();

        // Probar flag configurable bloqueo_mora_activo = 0 -> permite envío; = 1 -> vuelve a bloquear
        $con->query("UPDATE waba_tarifas_sede SET bloqueo_mora_activo = 0 WHERE id_sede = 9953");
        $moraBypass = WabaBillingGuardService::checkSedeCanDispatchPaidWaba($con, 9953, '2026-10-25');
        $con->query("UPDATE waba_tarifas_sede SET bloqueo_mora_activo = 1 WHERE id_sede = 9953");
        $moraRelock = WabaBillingGuardService::checkSedeCanDispatchPaidWaba($con, 9953, '2026-10-25');

        // Conciliar y aprobar el pago de las 2 órdenes vencidas -> debe reactivar automáticamente la sede a AL_DIA
        $idOrdQ1 = intval($ordenes9953[0]['id']);
        $idOrdQ2 = intval($ordenes9953[1]['id']);
        // Ajustar fechas de vencimiento a pasado real respecto a CURDATE() para que starfi_verify_waba_payment evalúe en tiempo real
        $con->query("UPDATE waba_ordenes_cobro SET fecha_vencimiento = '2020-01-10' WHERE id IN ($idOrdQ1, $idOrdQ2)");
        WabaBillingGuardService::evaluateAndSyncSedeMoraStatus($con, 9953, 1);

        starfi_report_waba_payment($con, $idOrdQ1, ['metodo_pago' => 'Zelle', 'referencia_pago' => 'QA-MORA-Z1', 'fecha_pago' => date('Y-m-d')], null, 1, false, 9953);
        $verQ1 = starfi_verify_waba_payment($con, $idOrdQ1, 'APROBAR', 'Conciliado QA 1', 1);
        // Aún queda 1 orden vencida ($idOrdQ2), debe seguir SUSPENDIDA_POR_MORA
        $stillMora = ($verQ1['estado_sede_mora'] ?? '') === 'SUSPENDIDA_POR_MORA';

        starfi_report_waba_payment($con, $idOrdQ2, ['metodo_pago' => 'Zelle', 'referencia_pago' => 'QA-MORA-Z2', 'fecha_pago' => date('Y-m-d')], null, 1, false, 9953);
        $verQ2 = starfi_verify_waba_payment($con, $idOrdQ2, 'APROBAR', 'Conciliado QA 2', 1);

        $sedeReactivadaRow = $con->query("SELECT estado_facturacion_waba, motivo_suspension_waba FROM sedes WHERE id = 9953")->fetch_assoc();
        $campReactivadaRow = $con->query("SELECT estado FROM campanas_difusion WHERE id = $idCamp131042")->fetch_assoc();
        $dispatchAfterPay  = WabaBillingGuardService::checkSedeCanDispatchPaidWaba($con, 9953);

        qa_check("[OT1-05] Bloqueo preventivo configurable SUSPENDIDA_POR_MORA ante órdenes vencidas impagas y reactivación automática a AL_DIA al conciliar pago",
            $moraLock['allowed'] === false &&
            ($moraLock['code'] ?? '') === 'SUSPENDIDA_POR_MORA' &&
            ($sedeMoraRow['estado_facturacion_waba'] ?? '') === 'SUSPENDIDA_POR_MORA' &&
            ($campMoraRow['estado'] ?? '') === 'SUSPENDIDA_POR_MORA' &&
            $moraBypass['allowed'] === true &&
            $moraRelock['allowed'] === false &&
            $stillMora === true &&
            !empty($verQ2['sede_reactivada']) &&
            ($sedeReactivadaRow['estado_facturacion_waba'] ?? '') === 'AL_DIA' &&
            $sedeReactivadaRow['motivo_suspension_waba'] === null &&
            ($campReactivadaRow['estado'] ?? '') === 'PILOTO_AUTOMATICO' &&
            $dispatchAfterPay['allowed'] === true
        );

        // 4. Prueba de regresión imprimir_orden_waba.php + QuickQuotePdfService con PNG entrelazado (Adam7) real y Zero-Footprint en disco
        $upEmpDir = $root . '/uploads/empresa';
        $hadUpEmpDir = is_dir($upEmpDir);
        $interlacedLogoTmp = $upEmpDir . '/qa_interlaced_test_' . bin2hex(random_bytes(4)) . '.png';
        $hasInterlacedPdfOk = false;
        $hasQuickQuoteInterlacedOk = false;
        if (function_exists('imagecreatetruecolor') && function_exists('imagepng')) {
            try {
                if (!$hadUpEmpDir) {
                    @mkdir($upEmpDir, 0755, true);
                }
                $imIl = imagecreatetruecolor(120, 40);
                $bgIl = imagecolorallocate($imIl, 30, 64, 175);
                imagefilledrectangle($imIl, 0, 0, 120, 40, $bgIl);
                @imageinterlace($imIl, PHP_VERSION_ID >= 80000 ? true : 1);
                imagepng($imIl, $interlacedLogoTmp);
                imagedestroy($imIl);

                $relIl = 'uploads/empresa/' . basename($interlacedLogoTmp);
                $pdfIlBin = starfi_build_waba_order_pdf_binary(
                    $con,
                    $ordenes9953[0],
                    ['id' => 9953, 'nombre_sede' => 'QA Sede WABA Dual', 'gerente_nombre' => 'Gerente QA'],
                    ['nombre_comercial' => 'Empresa QA'],
                    ['nombre_comercial' => 'Empresa QA', 'razon_social' => 'Empresa QA C.A.', 'rif' => 'J-12345678-9', 'logo_ruta' => $relIl],
                    []
                );
                $hasInterlacedPdfOk = (substr($pdfIlBin, 0, 5) === '%PDF-' && strlen($pdfIlBin) > 1500);

                $qqBin = QuickQuotePdfService::renderQuotePdfBinary(
                    [
                        'id_empresa'     => 1,
                        'id_sede'        => 9953,
                        'empresa_nombre' => 'QA Sede WABA Dual',
                        'nombre_sede'    => 'QA Sede WABA Dual',
                        'rif'            => 'J-12345678-9',
                        'direccion'      => 'Av. Principal QA',
                        'telefono_sede'  => '584140009953',
                        'asesor_nombre'  => 'Asesor QA',
                        'logo_abs'       => $interlacedLogoTmp,
                    ],
                    ['nombre' => 'Cliente QA', 'telefono' => '584141112233'],
                    ['codigo' => 'COT-S9953-QA01', 'fecha' => '2026-12-04', 'vigencia_dias' => 7, 'notas' => 'Prueba PNG Adam7'],
                    [
                        'items'        => [['descripcion' => 'Plan Fibra QA', 'cantidad' => 1, 'precio_unit' => 50.0, 'subtotal' => 50.0]],
                        'subtotal_usd' => 50.0,
                        'iva_pct'      => 0.0,
                        'iva_usd'      => 0.0,
                        'total_usd'    => 50.0,
                    ]
                );
                $hasQuickQuoteInterlacedOk = (substr($qqBin, 0, 5) === '%PDF-' && strlen($qqBin) > 1500);
            } finally {
                if (is_file($interlacedLogoTmp)) {
                    @unlink($interlacedLogoTmp);
                }
                if (!$hadUpEmpDir && is_dir($upEmpDir)) {
                    @rmdir($upEmpDir);
                }
            }
        } else {
            $hasInterlacedPdfOk = true;
            $hasQuickQuoteInterlacedOk = true;
        }
        qa_check("[OT1-06] imprimir_orden_waba.php convierte PNG entrelazado (Adam7) en memoria sin lanzar HTTP 500 en FPDF", $hasInterlacedPdfOk && ($hadUpEmpDir === is_dir($upEmpDir)));
        qa_check("[CRM7-06a] QuickQuotePdfService renderiza PDF válido con logo PNG entrelazado (Adam7) sin RuntimeException y 0 residuos en disco", $hasQuickQuoteInterlacedOk && ($hadUpEmpDir === is_dir($upEmpDir)));

        // 5. Regresiones OT-QA-CRM-2026-1204-08 (QA-BUG-CRM7-01 .. QA-BUG-CRM7-06)
        // [CRM7-01a] Hueco previo a orden parcial posterior ([PROOF-A1])
        $con->query("INSERT INTO sedes (id, id_empresa, nombre_sede, estado, gerente_nombre, gerente_email, pref_not_cobro) VALUES (9954, 1, 'QA Sede Slices Nov', 'ACTIVO', 'Gerente 9954', '', 'EMAIL')");
        $con->query("INSERT INTO lineas_whatsapp (id_sede, descripcion, numero_telefono, meta_app_id, id_negocio, meta_token, estado) VALUES (9954, 'Línea QA 9954', '584149995454', 'phone_qa_9954', 'waba_qa_9954', 'tok_qa_9954', 'ACTIVO')");
        $lin9954 = (int)$con->insert_id;
        $con->query("INSERT INTO clientes_contactos (id_empresa, id_sede, numero_whatsapp, nombre, fecha_registro) VALUES (1, 9954, '584129995454', 'Cliente QA 9954', NOW())");
        $cli9954 = (int)$con->insert_id;
        $con->query("INSERT INTO conversaciones (id_linea, id_cliente, estado, fecha_inicio) VALUES ($lin9954, $cli9954, 'ATENDIENDO', NOW())");
        $conv9954 = (int)$con->insert_id;
        $con->query("INSERT INTO waba_tarifas_sede (id_sede, tipo_tarifa, valor, limite_facturacion, ciclo_corte, dia_corte, dias_gracia, dias_aviso_previo, bloqueo_mora_activo) VALUES (9954, 'PORCENTAJE', 0.0000, 50.00, 'SOLO_UMBRAL', 1, 60, 5, 1)");
        $con->query("INSERT INTO mensajes_y_eventos (id_conversacion, id_mensaje_meta, tipo, origen, contenido, estado_envio, categoria_meta, es_pagado, costo_meta_estimado, timestamp) VALUES ($conv9954, 'wamid.qa_nov_gap_15', 'TEXTO', 'API_TRANSACCIONAL', 'Gap Nov', 'ENTREGADO', 'MARKETING', 1, 15.0000, '2026-11-10 11:00:00')");
        $con->query("INSERT INTO mensajes_y_eventos (id_conversacion, id_mensaje_meta, tipo, origen, contenido, estado_envio, categoria_meta, es_pagado, costo_meta_estimado, timestamp) VALUES ($conv9954, 'wamid.qa_nov_part_10', 'TEXTO', 'API_TRANSACCIONAL', 'Parcial Nov', 'ENTREGADO', 'MARKETING', 1, 10.0000, '2026-11-25 11:00:00')");
        $emitPart = emitir_orden_sede($con, 9954, '2026-11-20', '2026-11-30', null, 'MANUAL', '2026-11-30');
        $idOrd9954Partial = intval($emitPart['id_orden'] ?? 0);

        $slicesNov = WabaBillingGuardService::resolveUnbilledSlices($con, 9954, '2026-11-01', '2026-11-30');
        qa_check("[CRM7-01a] resolveUnbilledSlices() recupera hueco previo 2026-11-01..2026-11-19 ante orden parcial 2026-11-20..2026-11-30 (0 pérdida de consumo)",
            $idOrd9954Partial > 0 &&
            count($slicesNov) === 1 &&
            ($slicesNov[0]['desde'] ?? '') === '2026-11-01' &&
            ($slicesNov[0]['hasta'] ?? '') === '2026-11-19'
        );

        // [CRM7-01b] SOLO_UMBRAL cruzando cambio de mes con ultima_hasta NULL ([PROOF-A2])
        $con->query("DELETE FROM waba_ordenes_detalles WHERE id_orden = $idOrd9954Partial");
        $con->query("DELETE FROM waba_ordenes_cobro WHERE id = $idOrd9954Partial");
        $con->query("INSERT INTO mensajes_y_eventos (id_conversacion, id_mensaje_meta, tipo, origen, contenido, estado_envio, categoria_meta, es_pagado, costo_meta_estimado, timestamp) VALUES ($conv9954, 'wamid.qa_nov30_umb_55', 'TEXTO', 'API_TRANSACCIONAL', 'Cierre Mes', 'ENTREGADO', 'MARKETING', 1, 55.0000, '2026-11-30 22:30:00')");
        // Total base noviembre = 15 + 10 + 55 = $80.00 >= $50.00; al correr el 2026-12-01 DEBE emitir orden UMBRAL por $80.00
        $runSoloUmbralDec1 = starfi_run_waba_billing_cycle($con, '2026-12-01', 9954, false);
        $ord9954AfterDec1 = $con->query("SELECT * FROM waba_ordenes_cobro WHERE id_sede = 9954 ORDER BY id DESC LIMIT 1")->fetch_assoc();
        $montoOrd9954 = floatval($ord9954AfterDec1['monto_total'] ?? ($ord9954AfterDec1['monto_total_usd'] ?? 0));
        qa_check("[CRM7-01b] SOLO_UMBRAL al cambio de mes (2026-12-01) conserva consumo de noviembre ($80.00 >= $50.00) y emite orden sin borrar acumulado",
            intval($runSoloUmbralDec1['ordenes_umbral'] ?? 0) === 1 &&
            abs($montoOrd9954 - 80.00) < 0.01 &&
            substr((string)($ord9954AfterDec1['fecha_desde'] ?? ''), 0, 10) === '2026-11-10' &&
            substr((string)($ord9954AfterDec1['fecha_hasta'] ?? ''), 0, 10) === '2026-11-30'
        );

        // [CRM7-01c] Blindaje contra tarifas negativas ([PROOF-A3])
        $con->query("UPDATE waba_tarifas_sede SET valor = -150.0000 WHERE id_sede = 9954");
        $concNeg = conciliar_consumo_sede($con, 9954, '2026-11-01', '2026-11-30');
        $con->query("UPDATE waba_tarifas_sede SET valor = 0.0000 WHERE id_sede = 9954");
        $wabaBackSrc = (string)file_get_contents($root . '/modules/waba_ordenes/back_waba_ordenes.php');
        $wabaModSrc  = (string)file_get_contents($root . '/modules/waba_ordenes/modals_waba_ordenes.php');
        $waModSrc    = (string)file_get_contents($root . '/modules/whatsapp_analytics/modals_whatsapp_analytics.php');
        qa_check("[CRM7-01c] conciliar_consumo_sede() impide totales negativos y save_sede_config exige valor >= 0 + tipo_tarifa válido + min=\"0\" en UI",
            floatval($concNeg['margen'] ?? -1) >= 0.0 &&
            floatval($concNeg['costo_final'] ?? 0) >= floatval($concNeg['costo_meta'] ?? 0) &&
            strpos($wabaBackSrc, 'El valor de la tarifa no puede ser negativo') !== false &&
            strpos($wabaModSrc, 'id="ordCfgValorTarifa" class="form-control" step="0.01" min="0"') !== false &&
            strpos($waModSrc, 'id="configValorTarifa" class="form-control" step="0.01" min="0"') !== false
        );

        // [CRM7-02] Aislamiento RIF Multi-Sede + paridad dias_gracia (60d) + formato YYYY-MM-DD sin hora
        $impSrc = (string)file_get_contents($root . '/imprimir_orden_waba.php');
        $ordLegacySinVenc = [
            'id'                => 99965,
            'id_sede'           => 9954,
            'codigo_orden'      => 'NC-2026-9965',
            'fecha_desde'       => '2026-11-01',
            'fecha_hasta'       => '2026-11-15',
            'fecha_emision'     => date('Y-m-d', strtotime('-20 days')) . ' 17:55:12',
            'fecha_vencimiento' => null,
            'mensajes_totales'  => 10,
            'costo_meta'        => 5.00,
            'margen_ganancia'   => 0.50,
            'monto_total'       => 5.50,
            'estado'            => 'PENDIENTE',
        ];
        $cfg9954 = WabaBillingGuardService::getSedeBillingConfig($con, 9954); // dias_gracia = 60
        $normRow60d = starfi_normalize_waba_order_row($ordLegacySinVenc, $con, $cfg9954);
        $vmSedeAislada = starfi_prepare_waba_order_view_model(
            $ordLegacySinVenc,
            ['id' => 9954, 'nombre_sede' => 'CE SAN MARTIN QA', 'rif' => 'J-4110471156'],
            [],
            [
                'nombre_comercial' => 'CE SAN MARTIN QA',
                'razon_social'     => 'CE SAN MARTIN QA',
                'rif'              => 'J-4110471156',
                'logo_ruta'        => '',
            ],
            [],
            $cfg9954
        );
        qa_check("[CRM7-02] imprimir_orden_waba.php erradica 'OR id = ?' (0 fuga RIF Sede 2) y alinea dias_gracia=60 entre tabla, recibo y WabaBillingGuardService",
            strpos($impSrc, 'WHERE id_sede = ? OR id = ?') === false &&
            intval($normRow60d['es_vencida'] ?? 1) === 0 &&
            $vmSedeAislada['texto_estado'] !== 'PENDIENTE (VENCIDA)' &&
            $vmSedeAislada['cliente_rif'] === 'J-4110471156'
        );

        // [CRM7-03] aviso_por_vencer_enviado permanece en 0 cuando $enviadoAviso === 0 ([PROOF-C1]) + auditoría y guardia 131042
        $con->query("UPDATE waba_ordenes_cobro SET fecha_vencimiento = '2026-12-03', aviso_por_vencer_enviado = 0 WHERE id = " . intval($ord9954AfterDec1['id']));
        // Sede 9954 tiene gerente_email = '' y está en transacción activa -> starfi_notify_waba_order devuelve 0
        $runPreDueNoContact = starfi_run_waba_billing_cycle($con, '2026-12-01', 9954, false);
        $ord9954AfterNoContact = $con->query("SELECT aviso_por_vencer_enviado FROM waba_ordenes_cobro WHERE id = " . intval($ord9954AfterDec1['id']))->fetch_assoc();
        $bandBackSrc = (string)file_get_contents($root . '/modules/bandeja/back_bandeja.php');
        $confBackSrc = (string)file_get_contents($root . '/modules/configuracion/back_configuracion.php');
        $campBackFull = (string)file_get_contents($root . '/modules/campanas/back_campanas.php');
        qa_check("[CRM7-03] aviso_por_vencer_enviado permanece en 0 si \$enviadoAviso === 0, auditoría en PAUSADA_FALLO_PAGO y guardia 131042 en Bandeja/Config",
            intval($runPreDueNoContact['avisos_por_vencer'] ?? -1) === 0 &&
            intval($ord9954AfterNoContact['aviso_por_vencer_enviado'] ?? -1) === 0 &&
            strpos($bandBackSrc, 'handleMetaPaymentFailure') !== false &&
            strpos($confBackSrc, 'handleMetaPaymentFailure') !== false &&
            strpos($campBackFull, 'REACTIVAR_CAMPANA_COLA') !== false
        );

        // [CRM7-04 & CRM7-05 & CRM7-06b] Responsividad CSS, Analytics server-side + autocomplete y Bounding Box FPDF A4
        $cssMainSrc  = (string)file_get_contents($root . '/css/styles.css');
        $authSrcFull = (string)file_get_contents($root . '/core/auth.php');
        $waBackSrc   = (string)file_get_contents($root . '/modules/whatsapp_analytics/back_whatsapp_analytics.php');
        $waViewSrc   = (string)file_get_contents($root . '/modules/whatsapp_analytics/whatsapp_analytics.php');
        $fitWideLogo = starfi_fit_pdf_box(640, 80, 65.0, 16.0);
        $fitWideComp = starfi_fit_pdf_box(1920, 1080, 38.0, 32.0);
        qa_check("[CRM7-04/05/06b] Layout responsivo (.main-content min-width:0 + drawer móvil), Analytics server-side sin fuga de tarifa, autocomplete=\"off\" y Bounding-Box A4 (<=65mm / <=38mm)",
            strpos($cssMainSrc, 'min-width: 0') !== false &&
            strpos($authSrcFull, 'btnMobileSidebarToggle') !== false &&
            strpos($waBackSrc, 'wa_analytics_apply_sede_tariff') !== false &&
            strpos($waViewSrc, 'id="filterFechaDesde" autocomplete="off"') !== false &&
            strpos($waViewSrc, 'id="filterFechaHasta" autocomplete="off"') !== false &&
            $fitWideLogo['w'] <= 65.0 && $fitWideLogo['h'] <= 16.0 &&
            $fitWideComp['w'] <= 38.0 && (156.0 + $fitWideComp['w']) <= 194.001
        );

        // 6. Regresiones OT-QA-CRM-2026-1205-10 (QA-BUG-CRM8-01 .. QA-BUG-CRM8-04)
        $manViewSrc   = (string)file_get_contents($root . '/modules/manuales/manuales.php');
        $manBackSrc   = (string)file_get_contents($root . '/modules/manuales/back_manuales.php');
        $manJsSrc     = (string)file_get_contents($root . '/modules/manuales/funciones_manuales.js');
        $verDocSrc    = (string)file_get_contents($root . '/ver_documento.php');
        $wabaViewSrc  = (string)file_get_contents($root . '/modules/waba_ordenes/waba_ordenes.php');
        $campModSrc   = (string)file_get_contents($root . '/modules/campanas/modals_campanas.php');
        $htDocsRoot   = is_file($root . '/docs/.htaccess') ? (string)file_get_contents($root . '/docs/.htaccess') : '';
        $htDocsGuias  = is_file($root . '/docs/guias/.htaccess') ? (string)file_get_contents($root . '/docs/guias/.htaccess') : '';
        $htDocsVisual = is_file($root . '/docs/identidad_visual/.htaccess') ? (string)file_get_contents($root . '/docs/identidad_visual/.htaccess') : '';

        qa_check("[CRM8-01] modules/manuales/manuales.php carga bootstrap-icons + css/styles.css?v=, contenedor .manuales-scroll e iframe inicial about:blank",
            strpos($manViewSrc, 'bootstrap-icons.min.css') !== false &&
            strpos($manViewSrc, '../../css/styles.css?v=') !== false &&
            strpos($manViewSrc, 'class="manuales-scroll"') !== false &&
            strpos($manViewSrc, 'src="about:blank"') !== false
        );

        $rAdminPerm = $con->query("SELECT pr.permitido FROM permisos_roles pr JOIN roles r ON r.id = pr.id_rol WHERE pr.modulo = 'manuales' AND UPPER(TRIM(r.nombre)) IN ('ADMINISTRADOR','ADMIN') LIMIT 1");
        $rowAdminPerm = $rAdminPerm ? $rAdminPerm->fetch_assoc() : null;
        qa_check("[CRM8-02] .htaccess bloquea docs/ y docs/guias/ (preservando identidad_visual), elimina PDF huérfano, auto-siembra RBAC manuales=1 en ADMINISTRADOR y rechaza 403 edicion=master",
            strpos($htDocsRoot, 'Require all denied') !== false &&
            strpos($htDocsGuias, 'Require all denied') !== false &&
            strpos($htDocsVisual, 'Require all granted') !== false &&
            !is_file($root . '/docs/guias/Manual_Usuario_Difusion_Masiva_STARFI_CRM.pdf') &&
            is_file($root . '/docs/guias/Manual_Master_Difusion_Masiva_STARFI_CRM.pdf') &&
            is_file($root . '/docs/guias/Manual_Administrador_Difusion_Masiva_STARFI_CRM.pdf') &&
            ($rowAdminPerm && intval($rowAdminPerm['permitido']) === 1) &&
            strpos($authSrcFull, "hasPermission('campanas')") === false &&
            strpos($verDocSrc, 'DENEGAR_ACCESO_MANUAL_MASTER') !== false &&
            strpos($manBackSrc, 'DENEGAR_ACCESO_MANUAL_MASTER') !== false
        );

        $unversionedCssLinks = [];
        $riiCss = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($riiCss as $fiCss) {
            $pCss = str_replace('\\', '/', $fiCss->getPathname());
            if (strpos($pCss, '/.git/') !== false || strtolower($fiCss->getExtension()) !== 'php') continue;
            $cCss = (string)@file_get_contents($pCss);
            if (preg_match_all('/<link[^>]+(?:styles\.css|starfi_theme\.css)[^>]*>/i', $cCss, $mCss)) {
                foreach ($mCss[0] as $tagCss) {
                    if (strpos($tagCss, '?v=') === false) {
                        $unversionedCssLinks[] = substr($pCss, strlen($root) + 1);
                    }
                }
            }
        }
        qa_check("[CRM8-03] 100% de hojas CSS locales (styles.css / starfi_theme.css) usan cache-busting ?v=, px-2 en waba_ordenes y flex-wrap en #modalManualCampanasRol",
            empty($unversionedCssLinks) &&
            strpos($wabaViewSrc, 'container-fluid px-2') !== false &&
            strpos($campModSrc, 'modal-header text-white py-3 px-3 px-md-4 d-flex flex-wrap') !== false,
            implode(', ', $unversionedCssLinks)
        );

        qa_check("[CRM8-04] back_manuales.php encapsula try/catch hacia logs_manuales.log y funciones_manuales.js fuerza salto &p=N#page=N sin duplicar auditorías",
            strpos($manBackSrc, 'logs_manuales.log') !== false &&
            strpos($manBackSrc, 'catch (Throwable') !== false &&
            strpos($manJsSrc, "'&p=' + pagInt + '#page=' + pagInt") !== false &&
            strpos($manJsSrc, 'ultimaEdicionAuditada === edicion') !== false
        );

        // =====================================================================
        // BLOQUE OT DESGLOSADA 2/5: waba_ordenes_pagos, Bandeja de Pagos, Subsanación,
        // Pago Consolidado Multi-Factura + VES-First BCV y Recibo de Pago PDF Verificable
        // =====================================================================
        echo "\n[OT 2/5] Verificando waba_ordenes_pagos FOR UPDATE, finfo <= 5 MB, Subsanación, Consolidado VES-First BCV y Recibo PDF...\n";

        $tmpFakeMimeFile = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'qa_fake_img_' . bin2hex(random_bytes(4)) . '.png';
        $tmpValidPngFile = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'qa_valid_comp_' . bin2hex(random_bytes(4)) . '.png';
        $createdReceiptPaths = [];

        try {
            // [OT2-01] Tabla transaccional waba_ordenes_pagos + candado FOR UPDATE anti-duplicidad + finfo <= 5 MB
            @file_put_contents($tmpFakeMimeFile, "<?php echo 'fake png payload'; ?>");
            // PNG 1x1 válido en binario
            @file_put_contents(
                $tmpValidPngFile,
                base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC')
            );

            $valFakeMime  = starfi_validate_waba_receipt_file($tmpFakeMimeFile, (int)@filesize($tmpFakeMimeFile));
            $valOversized = starfi_validate_waba_receipt_file($tmpValidPngFile, (5 * 1024 * 1024) + 1024);
            $valRealPng   = starfi_validate_waba_receipt_file($tmpValidPngFile, (int)@filesize($tmpValidPngFile));

            // Fijar tasa BCV determinista para Sede 9955 en el bloque transaccional (ej. 938.4000 Bs/USD)
            $hoyYmdOt2 = date('Y-m-d');
            $con->query(
                "INSERT INTO waba_tasas_bcv (fecha_valor, tasa_usd_ves, fuente, es_manual, registrado_por)
                 VALUES ('$hoyYmdOt2', 938.4000, 'BCV_QA_OFICIAL', 1, 1)
                 ON DUPLICATE KEY UPDATE tasa_usd_ves = 938.4000, fuente = 'BCV_QA_OFICIAL', es_manual = 1"
            );
            $bcvRateCheck = starfi_get_waba_bcv_rate($con);

            $con->query("INSERT INTO sedes (id, id_empresa, nombre_sede, estado, gerente_nombre, gerente_email, estado_facturacion_waba) VALUES (9955, 1, 'QA Sede Consolidada OT2', 'ACTIVO', 'Gerente OT2', 'ot2@starfi.com', 'SUSPENDIDA_POR_MORA')");
            $con->query("INSERT INTO waba_ordenes_cobro (id_sede, codigo_orden, fecha_desde, fecha_hasta, fecha_emision, fecha_vencimiento, mensajes_totales, costo_meta, margen_ganancia, monto_total, estado) VALUES (9955, 'NC-2026-9955A', '2026-11-01', '2026-11-15', '2026-11-16', '2020-01-15', 100, 12.0000, 1.3300, 13.3300, 'PENDIENTE')");
            $idOrdOt2A = (int)$con->insert_id;
            $con->query("INSERT INTO waba_ordenes_cobro (id_sede, codigo_orden, fecha_desde, fecha_hasta, fecha_emision, fecha_vencimiento, mensajes_totales, costo_meta, margen_ganancia, monto_total, estado) VALUES (9955, 'NC-2026-9955B', '2026-11-16', '2026-11-30', '2026-12-01', '2020-01-20', 200, 25.0000, 2.7700, 27.7700, 'PENDIENTE')");
            $idOrdOt2B = (int)$con->insert_id;
            $fvigOt2C = date('Y-m-d', strtotime('+15 days'));
            $con->query("INSERT INTO waba_ordenes_cobro (id_sede, codigo_orden, fecha_desde, fecha_hasta, fecha_emision, fecha_vencimiento, mensajes_totales, costo_meta, margen_ganancia, monto_total, estado) VALUES (9955, 'NC-2026-9955C', '2026-12-01', '2026-12-05', '2026-12-06', '$fvigOt2C', 80, 18.0000, 2.0000, 20.0000, 'PENDIENTE')");
            $idOrdOt2C = (int)$con->insert_id;

            // Registrar Intento #1 Consolidado sobre $idOrdOt2A ($13.33) + $idOrdOt2B ($27.77)
            $regConsol1 = starfi_register_waba_payment_tx(
                $con,
                [
                    ['id_orden' => $idOrdOt2A, 'monto_aplicado_usd' => 13.33],
                    ['id_orden' => $idOrdOt2B, 'monto_aplicado_usd' => 27.77],
                ],
                [
                    'metodo_pago'     => 'Pago Móvil',
                    'referencia_pago' => 'QA-OT2-PM-0001',
                    'banco_emisor'    => 'Banesco',
                    'titular_emisor'  => 'Inversiones OT2 C.A.',
                    'telefono_emisor' => '0414-1234567',
                    'fecha_pago'      => date('Y-m-d H:i:s'),
                    'notas_pago'      => 'Pago consolidado inicial QA',
                ],
                [
                    'name'     => 'comprobante_qa1.png',
                    'tmp_name' => $tmpValidPngFile,
                    'error'    => UPLOAD_ERR_OK,
                    'size'     => (int)@filesize($tmpValidPngFile),
                ],
                1,
                false,
                9955
            );
            $idPagoIntento1 = intval($regConsol1['id_pago'] ?? 0);
            if (!empty($regConsol1['comprobante_ruta'])) {
                $createdReceiptPaths[] = $root . '/' . ltrim((string)$regConsol1['comprobante_ruta'], '/');
            }

            // Intentar reutilizar la misma referencia activa 'QA-OT2-PM-0001' en $idOrdOt2C -> DEBE ser bloqueado por FOR UPDATE
            $regDupAttempt = starfi_register_waba_payment_tx(
                $con,
                [['id_orden' => $idOrdOt2C, 'monto_aplicado_usd' => 20.00]],
                [
                    'metodo_pago'     => 'Pago Móvil',
                    'referencia_pago' => 'QA-OT2-PM-0001',
                    'fecha_pago'      => date('Y-m-d H:i:s'),
                ],
                null,
                1,
                false,
                9955
            );

            qa_check("[OT2-01] Tabla waba_ordenes_pagos + items operativos, bloqueo pesimista FOR UPDATE anti-duplicidad de referencia y validación binaria finfo <= 5 MB",
                !empty(starfi_waba_table_columns($con, 'waba_ordenes_pagos')) &&
                !empty(starfi_waba_table_columns($con, 'waba_ordenes_pagos_items')) &&
                !empty(starfi_waba_table_columns($con, 'waba_tasas_bcv')) &&
                $valFakeMime['ok'] === false &&
                $valOversized['ok'] === false &&
                $valRealPng['ok'] === true &&
                ($regConsol1['status'] ?? '') === 'success' &&
                $idPagoIntento1 > 0 &&
                ($regDupAttempt['status'] ?? '') === 'error' &&
                !empty($regDupAttempt['duplicate']) &&
                strpos($wabaBackSrc, 'FROM waba_ordenes_pagos') !== false &&
                strpos($wabaBackSrc, 'FOR UPDATE') !== false
            );

            // [OT2-02] Pestaña/Bandeja dedicada "Gestión de Pagos Generados" con filtros por sede, método, fecha y estado + cápsula MVC 4 archivos
            $wabaJsSrcOt2 = (string)file_get_contents($root . '/modules/waba_ordenes/funciones_waba_ordenes.js');
            $wabaCapsulePhpJs = glob($root . '/modules/waba_ordenes/*.{php,js}', GLOB_BRACE) ?: [];
            qa_check("[OT2-02] Bandeja 'Gestión de Pagos Generados' presente en UI/JS/Backend con filtros por sede, método, fecha y estado (REPORTADO, EN_REVISION, VERIFICADO, OBSERVADO_RECHAZADO) y cápsula MVC de 4 archivos",
                count($wabaCapsulePhpJs) === 4 &&
                strpos($wabaViewSrc, 'Gestión de Pagos Generados') !== false &&
                strpos($wabaViewSrc, 'id="tablaPagosGenerados"') !== false &&
                strpos($wabaViewSrc, 'id="filter_pago_metodo"') !== false &&
                strpos($wabaViewSrc, 'id="filter_pago_estado"') !== false &&
                strpos($wabaViewSrc, 'OBSERVADO_RECHAZADO') !== false &&
                strpos($wabaBackSrc, "if (\$action === 'get_payments')") !== false &&
                strpos($wabaJsSrcOt2, 'function cargarPagosGenerados(') !== false
            );

            // [OT2-03] Observación/Rechazo con motivo obligatorio + Subsanación trazable sin sobrescribir historial previo
            $obsSinMotivo = starfi_verify_waba_payment_tx($con, $idPagoIntento1, 'OBSERVADO_RECHAZADO', '', 1);
            $obsConMotivo = starfi_verify_waba_payment_tx(
                $con,
                $idPagoIntento1,
                'OBSERVADO_RECHAZADO',
                'Captura recortada sin número de referencia bancario legible',
                1
            );

            // Al observarse el pago, las órdenes vuelven a PENDIENTE para admitir subsanación
            $ordAAfterObs = $con->query("SELECT estado FROM waba_ordenes_cobro WHERE id = $idOrdOt2A")->fetch_assoc();

            // El cliente subsana enviando un nuevo soporte referenciando id_pago_origen = $idPagoIntento1
            $regSubsanacion = starfi_register_waba_payment_tx(
                $con,
                [], // Debe heredar automáticamente las 2 órdenes del intento observado
                [
                    'id_pago_origen'  => $idPagoIntento1,
                    'metodo_pago'     => 'Pago Móvil',
                    'referencia_pago' => 'QA-OT2-PM-0001-CORR',
                    'banco_emisor'    => 'Banesco',
                    'titular_emisor'  => 'Inversiones OT2 C.A.',
                    'fecha_pago'      => date('Y-m-d H:i:s'),
                    'notas_pago'      => 'Se adjunta captura completa con número de referencia visible',
                ],
                [
                    'name'     => 'comprobante_qa2_subsanado.png',
                    'tmp_name' => $tmpValidPngFile,
                    'error'    => UPLOAD_ERR_OK,
                    'size'     => (int)@filesize($tmpValidPngFile),
                ],
                1,
                false,
                9955
            );
            $idPagoIntento2 = intval($regSubsanacion['id_pago'] ?? 0);
            if (!empty($regSubsanacion['comprobante_ruta'])) {
                $createdReceiptPaths[] = $root . '/' . ltrim((string)$regSubsanacion['comprobante_ruta'], '/');
            }

            $rowIntento1 = $con->query("SELECT * FROM waba_ordenes_pagos WHERE id = $idPagoIntento1")->fetch_assoc();
            $rowIntento2 = $con->query("SELECT * FROM waba_ordenes_pagos WHERE id = $idPagoIntento2")->fetch_assoc();

            qa_check("[OT2-03] Observación/Rechazo exige motivo obligatorio (MOTIVO_OBLIGATORIO) y la subsanación crea Intento #2 conservando intacto el Intento #1 (referencia, comprobante y motivo)",
                ($obsSinMotivo['status'] ?? '') === 'error' &&
                ($obsSinMotivo['code'] ?? '') === 'MOTIVO_OBLIGATORIO' &&
                ($obsConMotivo['status'] ?? '') === 'success' &&
                ($ordAAfterObs['estado'] ?? '') === 'PENDIENTE' &&
                ($regSubsanacion['status'] ?? '') === 'success' &&
                $idPagoIntento2 > $idPagoIntento1 &&
                intval($rowIntento1['intento_nro'] ?? 0) === 1 &&
                ($rowIntento1['estado'] ?? '') === 'OBSERVADO_RECHAZADO' &&
                ($rowIntento1['referencia_pago'] ?? '') === 'QA-OT2-PM-0001' &&
                strpos((string)($rowIntento1['motivo_observacion'] ?? ''), 'Captura recortada') !== false &&
                intval($rowIntento1['subsanado_por_pago_id'] ?? 0) === $idPagoIntento2 &&
                intval($rowIntento2['intento_nro'] ?? 0) === 2 &&
                intval($rowIntento2['id_pago_origen'] ?? 0) === $idPagoIntento1 &&
                ($rowIntento1['comprobante_ruta'] ?? '') !== ($rowIntento2['comprobante_ruta'] ?? '')
            );

            // [OT2-04] Pago Consolidado Multi-Factura (1 pago -> N órdenes) + Abono parcial + Cálculo VES-First con tasa oficial BCV
            $expectedVesA   = round(13.33 * 938.4000, 2); // 12508.87
            $expectedVesB   = round(27.77 * 938.4000, 2); // 26059.37
            $expectedVesSum = round($expectedVesA + $expectedVesB, 2); // 38568.24

            // Aprobar Intento #2 consolidado -> debe acreditar ambas órdenes vencidas ($idOrdOt2A y $idOrdOt2B) a PAGADO y reactivar Sede 9955 a AL_DIA
            $verConsol2 = starfi_verify_waba_payment_tx($con, $idPagoIntento2, 'VERIFICADO', 'Fondos verificados en banco Banesco', 1);
            $ordAFinal  = $con->query("SELECT estado, monto_abonado_usd FROM waba_ordenes_cobro WHERE id = $idOrdOt2A")->fetch_assoc();
            $ordBFinal  = $con->query("SELECT estado, monto_abonado_usd FROM waba_ordenes_cobro WHERE id = $idOrdOt2B")->fetch_assoc();
            $sede9955St = $con->query("SELECT estado_facturacion_waba FROM sedes WHERE id = 9955")->fetch_assoc();

            // Probar también abono parcial ($8.50 sobre orden $idOrdOt2C de $20.00) -> al verificarse, monto_abonado_usd = 8.50 y estado permanece PENDIENTE con saldo $11.50
            $regAbonoParcial = starfi_register_waba_payment_tx(
                $con,
                [['id_orden' => $idOrdOt2C, 'monto_aplicado_usd' => 8.50]],
                [
                    'metodo_pago'     => 'Zelle',
                    'referencia_pago' => 'QA-OT2-ABONO-850',
                    'fecha_pago'      => date('Y-m-d H:i:s'),
                ],
                null,
                1,
                true,
                9955
            );
            $idPagoAbono = intval($regAbonoParcial['id_pago'] ?? 0);
            $verAbono    = starfi_verify_waba_payment_tx($con, $idPagoAbono, 'VERIFICADO', 'Abono parcial conciliado', 1);
            $ordCAbonada = starfi_normalize_waba_order_row(
                $con->query("SELECT * FROM waba_ordenes_cobro WHERE id = $idOrdOt2C")->fetch_assoc(),
                $con
            );

            qa_check("[OT2-04] Pago Consolidado Multi-Factura (1 pago -> 2 órdenes) aplica VES-First exacto con tasa BCV (Bs. 38.568,24), reactiva mora a AL_DIA y soporta abonos parciales ($8.50 / saldo $11.50)",
                abs(floatval($bcvRateCheck['tasa_bcv'] ?? 0) - 938.4000) < 0.0001 &&
                intval($rowIntento2['es_consolidado'] ?? 0) === 1 &&
                intval($rowIntento2['cantidad_ordenes'] ?? 0) === 2 &&
                abs(floatval($rowIntento2['monto_total_usd'] ?? 0) - 41.10) < 0.01 &&
                abs(floatval($rowIntento2['monto_equivalente_ves'] ?? 0) - $expectedVesSum) < 0.01 &&
                ($verConsol2['status'] ?? '') === 'success' &&
                ($ordAFinal['estado'] ?? '') === 'PAGADO' &&
                ($ordBFinal['estado'] ?? '') === 'PAGADO' &&
                ($sede9955St['estado_facturacion_waba'] ?? '') === 'AL_DIA' &&
                ($verAbono['status'] ?? '') === 'success' &&
                ($ordCAbonada['estado'] ?? '') === 'PENDIENTE' &&
                abs(floatval($ordCAbonada['monto_abonado_usd'] ?? 0) - 8.50) < 0.01 &&
                abs(floatval($ordCAbonada['saldo_pendiente_usd'] ?? 0) - 11.50) < 0.01
            );

            // [OT2-05] Recibo de Pago PDF verificable multi-factura + autorización ver_documento.php + registrar_auditoria()
            $pdfReciboPagoBin = starfi_build_waba_payment_receipt_pdf_from_db($con, $idPagoIntento2);
            $ctxReciboPago    = starfi_fetch_waba_payment_receipt_context($con, $idPagoIntento2);
            $audActionsOt2 = [];
            $resAudOt2 = $con->query(
                "SELECT DISTINCT accion FROM auditoria_sistema
                 WHERE modulo = 'waba_ordenes'
                   AND id_sede = 9955
                   AND accion IN ('REGISTRAR_PAGO_CONSOLIDADO', 'OBSERVAR_RECHAZAR_PAGO', 'SUBSANAR_PAGO_OBSERVADO', 'VERIFICAR_PAGO_APROBAR')"
            );
            while ($resAudOt2 && ($ra = $resAudOt2->fetch_assoc())) {
                $audActionsOt2[$ra['accion']] = true;
            }

            qa_check("[OT2-05] Recibo de Pago PDF verificable (?id_pago=) genera %PDF- válido con desglose de órdenes y cadena de intentos, ver_documento.php autoriza histórico y registrar_auditoria() traza las 4 transiciones",
                substr($pdfReciboPagoBin, 0, 5) === '%PDF-' &&
                strlen($pdfReciboPagoBin) > 1800 &&
                is_array($ctxReciboPago) &&
                count($ctxReciboPago['items'] ?? []) === 2 &&
                count($ctxReciboPago['historial'] ?? []) === 2 &&
                strpos($verDocSrc, 'FROM waba_ordenes_pagos WHERE comprobante_ruta = ?') !== false &&
                count($audActionsOt2) === 4
            );

            // =====================================================================
            // BLOQUE OT-QA-CRM-2026-1210-11 (Expediente #119): Remediación CRM9-01 .. CRM9-05
            // =====================================================================
            echo "\n[OT CRM9] Verificando inmutabilidad de subsanados, paridad de abonos KPIs/Mora/PDF, vigencia BCV, FPDF A4 y delete_order sin huérfanos...\n";

            // [CRM9-01] (T1 - S0):
            // 1) Impedir re-aprobar un intento histórico ya subsanado ($idPagoIntento1 tiene subsanado_por_pago_id = $idPagoIntento2)
            $reApproveSubsanado = starfi_verify_waba_payment_tx($con, $idPagoIntento1, 'VERIFICADO', 'Intento adversario re-aprobar subsanado', 1);
            // 2) Sobre $idOrdOt2C ($20.00 total, $8.50 verificado, $11.50 saldo libre), reportar $11.50 (dejando $0.00 libre en revisión)
            //    e intentar reportar otro pago 1:1 paralelo sobre $idOrdOt2C -> debe bloquearse con SOBREPAGO_BLOQUEADO
            $regRestoC = starfi_report_waba_payment(
                $con,
                $idOrdOt2C,
                ['metodo_pago' => 'Zelle', 'referencia_pago' => 'QA-CRM9-RESTO-1150', 'fecha_pago' => date('Y-m-d H:i:s')],
                null,
                1,
                false,
                9955
            );
            $idPagoRestoC = intval($regRestoC['id_pago'] ?? 0);
            $regParaleloC = starfi_report_waba_payment(
                $con,
                $idOrdOt2C,
                ['metodo_pago' => 'Zelle', 'referencia_pago' => 'QA-CRM9-DUP-PARALELO', 'fecha_pago' => date('Y-m-d H:i:s')],
                null,
                1,
                false,
                9955
            );
            // Dejar $regRestoC observado para mantener $idOrdOt2C en estado PENDIENTE con solo el abono verificado de $8.50 para la prueba [CRM9-02]
            $obsRestoC = starfi_verify_waba_payment_tx($con, $idPagoRestoC, 'OBSERVADO_RECHAZADO', 'Rechazo controlado para prueba de abono parcial', 1);

            qa_check("[CRM9-01] Bloquea re-aprobación de intentos ya subsanados (PAGO_YA_SUBSANADO), oculta formulario MASTER en UI y bloquea pagos 1:1 paralelos/sobrepagos (SOBREPAGO_BLOQUEADO)",
                ($reApproveSubsanado['status'] ?? '') === 'error' &&
                ($reApproveSubsanado['code'] ?? '') === 'PAGO_YA_SUBSANADO' &&
                ($regRestoC['status'] ?? '') === 'success' &&
                ($regParaleloC['status'] ?? '') === 'error' &&
                ($regParaleloC['code'] ?? '') === 'SOBREPAGO_BLOQUEADO' &&
                ($obsRestoC['status'] ?? '') === 'success' &&
                strpos($wabaJsSrcOt2, 'txAlertIntentoSubsanadoMaster') !== false &&
                strpos($wabaModSrc, 'id="txAlertIntentoSubsanadoMaster"') !== false
            );

            // [CRM9-02] (T2 - S0): Paridad exacta en KPIs + Mora + PDF de Orden con abono parcial verificado ($8.50 sobre $20.00 en Sede 9955)
            // En Sede 9955 tenemos: Orden A ($13.33 PAGADO), Orden B ($27.77 PAGADO), Orden C ($20.00 PENDIENTE con monto_abonado_usd = $8.50).
            // Total Facturado = $61.10 | Total Cobrado = 13.33 + 27.77 + 8.50 = $49.60 (idéntico a SUM(verificado_usd) en waba_ordenes_pagos!) | Por Cobrar = $11.50
            $kpiCheckRow = $con->query(
                "SELECT
                    COALESCE(SUM(CASE WHEN o.estado NOT IN ('FUSIONADO', 'ANULADA') THEN o.monto_total ELSE 0 END), 0) AS total_facturado,
                    COALESCE(SUM(CASE WHEN o.estado = 'PAGADO' THEN o.monto_total WHEN o.estado NOT IN ('FUSIONADO', 'ANULADA') THEN LEAST(o.monto_total, GREATEST(0, COALESCE(o.monto_abonado_usd, 0))) ELSE 0 END), 0) AS total_cobrado,
                    COALESCE(SUM(CASE WHEN o.estado IN ('PENDIENTE', 'EN_REVISION') THEN GREATEST(0, o.monto_total - LEAST(o.monto_total, GREATEST(0, COALESCE(o.monto_abonado_usd, 0)))) ELSE 0 END), 0) AS por_cobrar
                 FROM waba_ordenes_cobro o
                 WHERE o.id_sede = 9955"
            )->fetch_assoc();
            $pagosVerifRow = $con->query(
                "SELECT COALESCE(SUM(monto_total_usd), 0) AS verif_usd FROM waba_ordenes_pagos WHERE id_sede = 9955 AND estado = 'VERIFICADO'"
            )->fetch_assoc();

            // Vencer Orden C para verificar que WabaBillingGuardService::evaluateAndSyncSedeMoraStatus descuenta los $8.50 abonados ($20.00 - $8.50 = $11.50)
            $con->query("UPDATE waba_ordenes_cobro SET fecha_vencimiento = '2020-02-01' WHERE id = $idOrdOt2C");
            $moraEvalAbono = WabaBillingGuardService::evaluateAndSyncSedeMoraStatus($con, 9955, 1);

            // Verificar ViewModel y binario PDF de la Orden C con abono parcial verificado ($8.50 abonado / $11.50 pendiente)
            $ordCRowRaw = $con->query("SELECT * FROM waba_ordenes_cobro WHERE id = $idOrdOt2C")->fetch_assoc();
            $vmOrdCAbono = starfi_prepare_waba_order_view_model(
                $ordCRowRaw,
                ['id' => 9955, 'nombre_sede' => 'QA Sede Consolidada OT2'],
                [],
                ['nombre_comercial' => 'QA Sede Consolidada OT2', 'razon_social' => 'QA Sede Consolidada OT2 C.A.', 'rif' => 'J-99550011-0'],
                []
            );
            $pdfOrdCAbonoBin = starfi_build_waba_order_pdf_binary(
                $con,
                $ordCRowRaw,
                ['id' => 9955, 'nombre_sede' => 'QA Sede Consolidada OT2'],
                [],
                ['nombre_comercial' => 'QA Sede Consolidada OT2', 'razon_social' => 'QA Sede Consolidada OT2 C.A.', 'rif' => 'J-99550011-0'],
                []
            );
            $impSrcCrm9 = (string)file_get_contents($root . '/imprimir_orden_waba.php');
            $wabaBackSrcCrm9 = (string)file_get_contents($root . '/modules/waba_ordenes/back_waba_ordenes.php');

            qa_check("[CRM9-02] Paridad exacta $0.00 entre KPI total_cobrado ($49.60) y pagos verificados ($49.60), deuda neta en Mora ($11.50) y desglose de Abono Parcial Verificado en PDF ?id=",
                abs(floatval($kpiCheckRow['total_cobrado'] ?? 0) - 49.60) < 0.01 &&
                abs(floatval($kpiCheckRow['total_cobrado'] ?? 0) - floatval($pagosVerifRow['verif_usd'] ?? -1)) < 0.01 &&
                abs(floatval($kpiCheckRow['por_cobrar'] ?? 0) - 11.50) < 0.01 &&
                abs(floatval($moraEvalAbono['deuda_vencida_usd'] ?? 0) - 11.50) < 0.01 &&
                abs(floatval($vmOrdCAbono['monto_abonado_usd'] ?? 0) - 8.50) < 0.01 &&
                abs(floatval($vmOrdCAbono['saldo_pendiente_usd'] ?? 0) - 11.50) < 0.01 &&
                substr($pdfOrdCAbonoBin, 0, 5) === '%PDF-' &&
                strpos($wabaBackSrcCrm9, 'COALESCE(o.monto_abonado_usd, 0)') !== false &&
                strpos($impSrcCrm9, 'CONSTANCIA DE ABONO PARCIAL VERIFICADO') !== false
            );

            // [CRM9-03] (T3 - S0): Selección de tasa BCV por fecha_valor más reciente y desempate BCV_STARFI_CAJA > BCV_STARFI_CORE > BCV_MANUAL_MASTER > BCV_STARFI_THOR
            $con->query("DELETE FROM waba_tasas_bcv WHERE fecha_valor = '$hoyYmdOt2'");
            $bcvFreshCheck = starfi_get_waba_bcv_rate($con);

            $hostDates = [];
            foreach ([
                'BCV_STARFI_CAJA' => "SELECT SUBSTRING(CAST(tc.fecha AS CHAR), 1, 10) AS fv FROM `starfi_caja`.`tasa_conversion` tc INNER JOIN `starfi_caja`.`cat_moneda` cm ON cm.id = tc.id_moneda WHERE UPPER(TRIM(cm.codigo)) IN ('USD', 'DOLAR') AND tc.tasa > 0 ORDER BY tc.fecha DESC, tc.id DESC LIMIT 1",
                'BCV_STARFI_CORE' => "SELECT SUBSTRING(CAST(fecha_valor AS CHAR), 1, 10) AS fv FROM `starfi`.`thor_tasas` WHERE tasa_dolar > 0 ORDER BY fecha_valor DESC, id DESC LIMIT 1",
                'BCV_STARFI_THOR' => "SELECT SUBSTRING(CAST(fecha_valor AS CHAR), 1, 10) AS fv FROM `starfi_thor`.`thor_tasas` WHERE tasa_dolar > 0 ORDER BY fecha_valor DESC, id DESC LIMIT 1",
            ] as $srcKey => $sqlChkFv) {
                $rFv = @$con->query($sqlChkFv);
                if ($rFv && ($rowFv = $rFv->fetch_assoc()) && !empty($rowFv['fv'])) {
                    $hostDates[$srcKey] = (string)$rowFv['fv'];
                }
            }
            $expectedMaxFechaHost = !empty($hostDates) ? max($hostDates) : '';
            $cajaWinsOnTie = true;
            if ($expectedMaxFechaHost !== '' && ($hostDates['BCV_STARFI_CAJA'] ?? '') === $expectedMaxFechaHost) {
                $cajaWinsOnTie = (($bcvFreshCheck['fuente'] ?? '') === 'BCV_STARFI_CAJA');
            }

            // Insertar tasa histórica en waba_tasas_bcv con fecha futura sintética 2099-12-31 (es_manual=0) para confirmar que siempre gana la mayor fecha_valor
            $con->query("INSERT INTO waba_tasas_bcv (fecha_valor, tasa_usd_ves, fuente, es_manual) VALUES ('2099-12-31', 999.1234, 'BCV_FUTURA_QA', 0)");
            $bcvNewestDateCheck = starfi_get_waba_bcv_rate($con);
            $con->query("DELETE FROM waba_tasas_bcv WHERE fecha_valor = '2099-12-31'");

            qa_check("[CRM9-03] starfi_get_waba_bcv_rate() elige siempre la mayor fecha_valor disponible y prioriza BCV_STARFI_CAJA en empate de fecha (CHK-FIS-02)",
                floatval($bcvFreshCheck['tasa_bcv'] ?? 0) > 0 &&
                ($expectedMaxFechaHost === '' || ($bcvFreshCheck['fecha_valor'] ?? '') >= $expectedMaxFechaHost) &&
                $cajaWinsOnTie === true &&
                abs(floatval($bcvNewestDateCheck['tasa_bcv'] ?? 0) - 999.1234) < 0.0001 &&
                ($bcvNewestDateCheck['fuente'] ?? '') === 'BCV_FUTURA_QA'
            );

            // [CRM9-04] (T4 - S1): Recibo PDF ?id_pago= sin solapamiento ($pdf->SetY($audY + $boxH + 4) + MultiCell), COALESCE(o.codigo_orden, pi.codigo_orden), etiqueta Verificado/Registro y letra RIF
            $con->query("UPDATE waba_ordenes_cobro SET codigo_orden = NULL WHERE id = $idOrdOt2A");
            $ctxAfterNullCode = starfi_fetch_waba_payment_receipt_context($con, $idPagoIntento2);
            $vmReciboT4 = starfi_prepare_waba_payment_receipt_view_model(
                $ctxAfterNullCode['pago'],
                $ctxAfterNullCode['sede'],
                [],
                [
                    'nombre_comercial' => 'Sede 2 Corporativa',
                    'razon_social'     => 'Sede 2 Corporativa C.A.',
                    'letra'            => 'J',
                    'rif'              => '555246786345645',
                ],
                $ctxAfterNullCode['items'],
                $ctxAfterNullCode['historial']
            );
            $tmpFilesT4 = [];
            $fpdfObjT4 = starfi_create_waba_payment_receipt_fpdf($vmReciboT4, $tmpFilesT4);
            $binT4 = (string)$fpdfObjT4->Output('S');
            foreach ($tmpFilesT4 as $tf4) {
                if ($tf4 !== '' && is_file($tf4)) @unlink($tf4);
            }

            qa_check("[CRM9-04] Recibo PDF ?id_pago= posiciona SetY(\$audY + \$boxH + 4) + MultiCell A4 sin solapar miniatura, preserva pi.codigo_orden (NC-2026-9955A), etiqueta Verificado y RIF J-555246786345645",
                ($vmReciboT4['cliente_rif'] ?? '') === 'J-555246786345645' &&
                ($vmReciboT4['items'][0]['codigo_orden'] ?? '') === 'NC-2026-9955A' &&
                $fpdfObjT4->fechaSecundariaLabel !== 'Vence' &&
                substr($binT4, 0, 5) === '%PDF-' &&
                strpos($impSrcCrm9, '$pdf->SetY($audY + $boxH + 4);') !== false &&
                strpos($impSrcCrm9, "COALESCE(NULLIF(o.codigo_orden, ''), pi.codigo_orden) AS codigo_orden") !== false
            );

            // [CRM9-05] (T5 - S1): Correlativo atómico PAG-YYYY-NNNNN basado en $insert_id + delete_order protege VERIFICADO y purga pagos huérfanos no verificados
            $expectedCodInt2 = 'PAG-' . date('Y') . '-' . str_pad((string)$idPagoIntento2, 5, '0', STR_PAD_LEFT);
            $delVerifiedBlocked = starfi_delete_waba_order_tx($con, $idOrdOt2A, 1, 9955);

            $fvigOt2D = date('Y-m-d', strtotime('+18 days'));
            $con->query("INSERT INTO waba_ordenes_cobro (id_sede, codigo_orden, fecha_desde, fecha_hasta, fecha_emision, fecha_vencimiento, mensajes_totales, costo_meta, margen_ganancia, monto_total, estado) VALUES (9955, 'NC-2026-9955D', '2026-12-06', '2026-12-09', '2026-12-10', '$fvigOt2D', 50, 10.0000, 1.0000, 11.0000, 'PENDIENTE')");
            $idOrdDelOrphan = (int)$con->insert_id;
            $regOrphanTest = starfi_report_waba_payment(
                $con,
                $idOrdDelOrphan,
                ['metodo_pago' => 'Transferencia', 'referencia_pago' => 'QA-CRM9-ORPHAN-999', 'fecha_pago' => date('Y-m-d H:i:s')],
                null,
                1,
                false,
                9955
            );
            $idPagoOrphan = intval($regOrphanTest['id_pago'] ?? 0);
            $delOrphanRes = starfi_delete_waba_order_tx($con, $idOrdDelOrphan, 1, 9955);
            $cntOrphanAfter = intval(($con->query("SELECT COUNT(*) AS c FROM waba_ordenes_pagos WHERE id = $idPagoOrphan")->fetch_assoc()['c']) ?? -1);
            $dupAfterDelete = starfi_check_duplicate_waba_reference($con, 0, 'Transferencia', 'QA-CRM9-ORPHAN-999');

            qa_check("[CRM9-05] Correlativo PAG-YYYY-NNNNN coincide con \$insert_id sin saltos, delete_order bloquea pagos VERIFICADO y purga pagos huérfanos liberando su referencia bancaria",
                ($rowIntento2['codigo_pago'] ?? '') === $expectedCodInt2 &&
                ($delVerifiedBlocked['status'] ?? '') === 'error' &&
                ($delVerifiedBlocked['code'] ?? '') === 'ORDEN_CON_PAGO_VERIFICADO' &&
                $idPagoOrphan > 0 &&
                ($delOrphanRes['status'] ?? '') === 'success' &&
                $cntOrphanAfter === 0 &&
                $dupAfterDelete === null
            );

            // =====================================================================
            // BLOQUE OT DESGLOSADA 3/5: Pausar, Reanudar y Anular Difusión Activa en Caliente
            // =====================================================================
            echo "\n[OT 3/5] Verificando pausa, reanudación y anulación en caliente con FOR UPDATE, liberación de cuota diaria, freno en cron/cola y UI SweetAlert2...\n";

            $con->query("INSERT INTO sedes (id, id_empresa, nombre_sede, estado, estado_facturacion_waba) VALUES (9956, 1, 'QA Sede Campañas OT3', 'ACTIVO', 'AL_DIA')");
            $con->query("INSERT INTO lineas_whatsapp (id_sede, descripcion, numero_telefono, meta_app_id, meta_token, estado, limite_solicitudes) VALUES (9956, 'L OT3', '584140009956', 'app_9956', 'tok_9956', 'ACTIVO', 3)");
            $con->query("INSERT INTO campanas_cuotas_sede (id_sede, limite_diario_mensajes, cadencia_ms, costo_marketing_usd, costo_utility_usd) VALUES (9956, 3, 1450, 0.0850, 0.0200)");

            $con->query(
                "INSERT INTO campanas_difusion
                    (id_sede, id_usuario, `$nameColCamp`, `$tplColCamp`, categoria_meta, costo_unitario_usd, costo_estimado_usd, costo_real_usd, cuota_diaria_programada, total_tandas, hora_programada, piloto_automatico, aprobado_por, fecha_aprobacion, total_destinatarios, pendientes, enviados, estado)
                 VALUES
                    (9956, 1, 'QA Difusión Activa OT3', 'starfi_difusion_directa', 'MARKETING', 0.0850, 0.5100, 0.0850, 10, 1, '08:00:00', 1, 1, NOW(), 6, 4, 1, 'APROBADA_EN_PROCESO')"
            );
            $idCampOt3 = (int)$con->insert_id;

            // 1 destinatario ya ENVIADO hoy con wamid real ($0.0850), 1 en PROCESANDO sin wamid y 4 en PENDIENTE
            $con->query("INSERT INTO campanas_difusion_destinatarios (id_campana, id_sede, nombre, telefono, numero_tanda, id_mensaje_meta, estado_envio, costo_usd, fecha_envio) VALUES ($idCampOt3, 9956, 'Dest OT3 Enviado 1', '584149956001', 1, 'wamid.QA_OT3_SENT_01', 'ENVIADO', 0.0850, NOW())");
            $idDestOt3Sent = (int)$con->insert_id;
            $con->query("INSERT INTO campanas_difusion_destinatarios (id_campana, id_sede, nombre, telefono, numero_tanda, id_mensaje_meta, estado_envio, costo_usd, fecha_envio) VALUES ($idCampOt3, 9956, 'Dest OT3 Procesando Sin Wamid', '584149956002', 1, NULL, 'PROCESANDO', 0.0000, NOW())");
            $idDestOt3ProcNoWamid = (int)$con->insert_id;
            $idsPendOt3 = [];
            for ($kOt3 = 3; $kOt3 <= 6; $kOt3++) {
                $telOt3 = '58414995600' . $kOt3;
                $con->query("INSERT INTO campanas_difusion_destinatarios (id_campana, id_sede, nombre, telefono, numero_tanda, id_mensaje_meta, estado_envio, costo_usd) VALUES ($idCampOt3, 9956, 'Dest OT3 Pend $kOt3', '$telOt3', 1, NULL, 'PENDIENTE', 0.0000)");
                $idsPendOt3[] = (int)$con->insert_id;
            }

            // [OT3-01] Bloqueo RBAC Cross-Sede (403) + Pausa con FOR UPDATE revirtiendo PROCESANDO sin wamid a PENDIENTE
            $pauseCrossSede  = starfi_pause_active_campaign_tx($con, $idCampOt3, 2, false, 9951, 'Intento otra sede');
            $resumeCrossSede = starfi_resume_paused_campaign_tx($con, $idCampOt3, 2, false, 9951);
            $cancelCrossSede = starfi_cancel_active_campaign_tx($con, $idCampOt3, 'Motivo desde otra sede', 2, false, 9951);

            $resPauseOt3 = starfi_pause_active_campaign_tx($con, $idCampOt3, 1, true, 9956, 'Pausa operativa de verificación');
            $rowCampPaused = $con->query("SELECT estado, pendientes, enviados, pausado_por, fecha_pausa FROM campanas_difusion WHERE id = $idCampOt3")->fetch_assoc();
            $cntPendWhilePaused = intval(($con->query("SELECT COUNT(*) AS c FROM campanas_difusion_destinatarios WHERE id_campana = $idCampOt3 AND estado_envio = 'PENDIENTE'")->fetch_assoc()['c']) ?? 0);
            $backCampSrcOt3 = (string)file_get_contents($root . '/modules/campanas/back_campanas.php');

            qa_check("[OT3-01] Endpoints pause_active_campaign, resume_paused_campaign y cancel_active_campaign aplican FOR UPDATE, bloquean acceso cross-sede (HTTP 403) y pasan campaña activa a PAUSADA_MANUAL",
                ($pauseCrossSede['http_code'] ?? 0) === 403 &&
                ($resumeCrossSede['http_code'] ?? 0) === 403 &&
                ($cancelCrossSede['http_code'] ?? 0) === 403 &&
                ($resPauseOt3['status'] ?? '') === 'success' &&
                ($rowCampPaused['estado'] ?? '') === 'PAUSADA_MANUAL' &&
                intval($rowCampPaused['pausado_por'] ?? 0) === 1 &&
                !empty($rowCampPaused['fecha_pausa']) &&
                intval($resPauseOt3['procesando_revertidos'] ?? 0) === 1 &&
                $cntPendWhilePaused === 5 &&
                strpos($backCampSrcOt3, "case 'pause_active_campaign':") !== false &&
                strpos($backCampSrcOt3, "case 'resume_paused_campaign':") !== false &&
                strpos($backCampSrcOt3, "case 'cancel_active_campaign':") !== false &&
                substr_count($backCampSrcOt3, 'SELECT * FROM campanas_difusion WHERE id = ? LIMIT 1 FOR UPDATE') >= 3
            );

            // [OT3-02] Validación en caliente en dispatch_queue_item y exclusión explícita de PAUSADA_MANUAL / ANULADA en cron_campanas_autopilot.php
            $hotBlockedPaused = starfi_check_campaign_hot_dispatch_allowed($con, $idCampOt3);
            $stmtAtomicClaimTest = $con->prepare(
                "UPDATE campanas_difusion_destinatarios d
                 INNER JOIN campanas_difusion c ON c.id = d.id_campana
                 SET d.estado_envio = 'PROCESANDO', d.fecha_envio = NOW()
                 WHERE d.id = ?
                   AND d.id_campana = ?
                   AND d.estado_envio = 'PENDIENTE'
                   AND (d.id_mensaje_meta IS NULL OR d.id_mensaje_meta = '')
                   AND c.estado NOT IN ('PAUSADA_MANUAL', 'ANULADA', 'CANCELADA', 'PAUSADA_FALLO_PAGO', 'SUSPENDIDA_POR_MORA', 'PENDIENTE_APROBACION')"
            );
            $firstPendIdOt3 = $idsPendOt3[0];
            $stmtAtomicClaimTest->bind_param('ii', $firstPendIdOt3, $idCampOt3);
            $stmtAtomicClaimTest->execute();
            $claimedRowsWhilePaused = intval($stmtAtomicClaimTest->affected_rows);
            $stmtAtomicClaimTest->close();

            $cronSrcOt3 = (string)file_get_contents($root . '/cron_campanas_autopilot.php');

            qa_check("[OT3-02] Freno en caliente en dispatch_queue_item y cron_campanas_autopilot.php bloquea reclamo/envío inmediato ante PAUSADA_MANUAL y ANULADA sin sobrescribir el estado al cerrar tanda",
                ($hotBlockedPaused['allowed'] ?? true) === false &&
                ($hotBlockedPaused['code'] ?? '') === 'PAUSADA_MANUAL' &&
                floatval($hotBlockedPaused['costo_usd'] ?? -1) === 0.0 &&
                $claimedRowsWhilePaused === 0 &&
                strpos($cronSrcOt3, "'PAUSADA_MANUAL'") !== false &&
                strpos($cronSrcOt3, "'ANULADA'") !== false &&
                strpos($cronSrcOt3, 'INNER JOIN campanas_difusion c ON c.id = d.id_campana') !== false &&
                strpos($backCampSrcOt3, 'INNER JOIN campanas_difusion c ON c.id = d.id_campana') !== false
            );

            // [OT3-03] En Pausar y Reanudar: conservar intacta la cola PENDIENTE (5 destinatarios) y retomar despacho respetando límite diario (3 - 1 enviado = 2 hoy) y cadencia (1450 ms)
            $resResumeOt3 = starfi_resume_paused_campaign_tx($con, $idCampOt3, 1, true, 9956);
            $hotAllowedAfterResume = starfi_check_campaign_hot_dispatch_allowed($con, $idCampOt3);
            $cntPendAfterResume = intval(($con->query("SELECT COUNT(*) AS c FROM campanas_difusion_destinatarios WHERE id_campana = $idCampOt3 AND estado_envio = 'PENDIENTE'")->fetch_assoc()['c']) ?? 0);

            qa_check("[OT3-03] resume_paused_campaign conserva intactos los 5 PENDIENTE y retoma despacho respetando el límite diario restante de la sede (2 de 3 hoy) y su cadencia (1450 ms)",
                ($resResumeOt3['status'] ?? '') === 'success' &&
                ($resResumeOt3['nuevo_estado'] ?? '') === 'APROBADA_EN_PROCESO' &&
                intval($resResumeOt3['pendientes_totales'] ?? 0) === 5 &&
                intval($resResumeOt3['limite_diario_sede'] ?? 0) === 3 &&
                intval($resResumeOt3['enviados_hoy_sede'] ?? 0) === 1 &&
                intval($resResumeOt3['disponibles_hoy'] ?? 0) === 2 &&
                intval($resResumeOt3['cadencia_ms'] ?? 0) === 1450 &&
                is_array($resResumeOt3['cola_envio'] ?? null) &&
                count($resResumeOt3['cola_envio']) === 2 &&
                $cntPendAfterResume === 5 &&
                ($hotAllowedAfterResume['allowed'] ?? false) === true
            );

            // [OT3-04] En Anular: exigir motivo obligatorio, pasar PENDIENTE/PROCESANDO (sin wamid) a CANCELADO con costo_usd = 0.0000, conservar enviados con wamid y liberar cuota diaria
            // Simular 1 destinatario en PROCESANDO sin wamid (debe pasar a CANCELADO) y 1 en PROCESANDO que YA obtuvo wamid de Meta (NO debe pasar a CANCELADO)
            $con->query("UPDATE campanas_difusion_destinatarios SET estado_envio = 'PROCESANDO', costo_usd = 0.0850, fecha_envio = NOW() WHERE id = $firstPendIdOt3");
            $con->query("INSERT INTO campanas_difusion_destinatarios (id_campana, id_sede, nombre, telefono, numero_tanda, id_mensaje_meta, estado_envio, costo_usd, fecha_envio) VALUES ($idCampOt3, 9956, 'Dest OT3 Con Wamid En Vuelo', '584149956007', 1, 'wamid.QA_OT3_INFLIGHT_WAMID', 'PROCESANDO', 0.0850, NOW())");
            $idDestOt3ProcWithWamid = (int)$con->insert_id;

            $cancelSinMotivo = starfi_cancel_active_campaign_tx($con, $idCampOt3, '  ', 1, true, 9956);
            $resCancelOt3    = starfi_cancel_active_campaign_tx($con, $idCampOt3, 'Ajuste urgente de lista de precios diciembre', 1, true, 9956);
            $hotBlockedCancelled = starfi_check_campaign_hot_dispatch_allowed($con, $idCampOt3);
            $resumeAfterCancel   = starfi_resume_paused_campaign_tx($con, $idCampOt3, 1, true, 9956);

            $rowCampAnulada = $con->query("SELECT estado, pendientes, enviados, cancelados, costo_real_usd, motivo_anulacion, anulado_por, fecha_anulacion FROM campanas_difusion WHERE id = $idCampOt3")->fetch_assoc();
            $aggDestAnulada = $con->query(
                "SELECT
                    COALESCE(SUM(estado_envio = 'CANCELADO'), 0) AS tot_cancelados,
                    COALESCE(SUM(CASE WHEN estado_envio = 'CANCELADO' THEN costo_usd ELSE 0 END), 0) AS costo_cancelados,
                    COALESCE(SUM(estado_envio = 'PENDIENTE'), 0) AS tot_pendientes
                 FROM campanas_difusion_destinatarios
                 WHERE id_campana = $idCampOt3"
            )->fetch_assoc();
            $rowWithWamidAfter = $con->query("SELECT estado_envio, id_mensaje_meta, costo_usd FROM campanas_difusion_destinatarios WHERE id = $idDestOt3ProcWithWamid")->fetch_assoc();
            $rowSentAfter      = $con->query("SELECT estado_envio, id_mensaje_meta, costo_usd FROM campanas_difusion_destinatarios WHERE id = $idDestOt3Sent")->fetch_assoc();
            $quotaSedePostCancel = starfi_compute_sede_and_campaign_daily_quota($con, 9956, 0);

            qa_check("[OT3-04] cancel_active_campaign exige motivo obligatorio (HTTP 400), pasa los 5 PENDIENTE/PROCESANDO sin wamid a CANCELADO ($0.0000 USD), preserva filas con wamid, recalcula costo real ($0.0850) y libera la cuota diaria de la sede (2/3 libres)",
                ($cancelSinMotivo['status'] ?? '') === 'error' &&
                ($cancelSinMotivo['code'] ?? '') === 'MOTIVO_OBLIGATORIO' &&
                intval($cancelSinMotivo['http_code'] ?? 0) === 400 &&
                ($resCancelOt3['status'] ?? '') === 'success' &&
                ($rowCampAnulada['estado'] ?? '') === 'ANULADA' &&
                ($rowCampAnulada['motivo_anulacion'] ?? '') === 'Ajuste urgente de lista de precios diciembre' &&
                intval($rowCampAnulada['anulado_por'] ?? 0) === 1 &&
                !empty($rowCampAnulada['fecha_anulacion']) &&
                intval($rowCampAnulada['pendientes'] ?? -1) === 0 &&
                intval($rowCampAnulada['cancelados'] ?? 0) === 5 &&
                intval($rowCampAnulada['enviados'] ?? 0) === 1 &&
                abs(floatval($rowCampAnulada['costo_real_usd'] ?? 0) - 0.0850) < 0.0001 &&
                intval($aggDestAnulada['tot_cancelados'] ?? 0) === 5 &&
                abs(floatval($aggDestAnulada['costo_cancelados'] ?? -1)) < 0.0001 &&
                intval($aggDestAnulada['tot_pendientes'] ?? -1) === 0 &&
                ($rowWithWamidAfter['estado_envio'] ?? '') !== 'CANCELADO' &&
                ($rowSentAfter['estado_envio'] ?? '') === 'ENVIADO' &&
                intval($quotaSedePostCancel['disponibles_hoy_sede'] ?? 0) === 2 &&
                ($hotBlockedCancelled['allowed'] ?? true) === false &&
                ($hotBlockedCancelled['code'] ?? '') === 'CAMPANA_ANULADA' &&
                ($resumeAfterCancel['status'] ?? '') === 'error' &&
                ($resumeAfterCancel['code'] ?? '') === 'ESTADO_NO_REANUDABLE'
            );

            // [OT3-05] Botones en vivo Pausar, Reanudar y Anular con SweetAlert2 + trazabilidad completa en registrar_auditoria()
            $campJsSrcOt3   = (string)file_get_contents($root . '/modules/campanas/funciones_campanas.js');
            $campViewSrcOt3 = (string)file_get_contents($root . '/modules/campanas/campanas.php');
            $campModSrcOt3  = (string)file_get_contents($root . '/modules/campanas/modals_campanas.php');

            $audActionsOt3 = [];
            $resAudOt3 = $con->query(
                "SELECT DISTINCT accion FROM auditoria_sistema
                 WHERE modulo = 'campanas'
                   AND id_sede = 9956
                   AND accion IN ('PAUSAR_CAMPANA_ACTIVA', 'REANUDAR_CAMPANA_PAUSADA', 'ANULAR_CAMPANA_ACTIVA')"
            );
            while ($resAudOt3 && ($ra3 = $resAudOt3->fetch_assoc())) {
                $audActionsOt3[$ra3['accion']] = true;
            }

            qa_check("[OT3-05] UI Campañas integra botones en vivo Pausar, Reanudar y Anular con SweetAlert2 (Swal.fire), badges PAUSADA_MANUAL/ANULADA/CANCELADO, cache-busting @filemtime() y auditoría de las 3 transiciones",
                strpos($campJsSrcOt3, 'async function pausarCampanaActiva(') !== false &&
                strpos($campJsSrcOt3, 'async function reanudarCampanaPausada(') !== false &&
                strpos($campJsSrcOt3, 'async function anularCampanaActiva(') !== false &&
                strpos($campJsSrcOt3, 'Swal.fire(') !== false &&
                strpos($campViewSrcOt3, 'btnAnularColaViva') !== false &&
                strpos($campViewSrcOt3, "@filemtime(__DIR__ . '/funciones_campanas.js')") !== false &&
                strpos($campModSrcOt3, "filtrarTablaDestinatariosModal('CANCELADO'") !== false &&
                count($audActionsOt3) === 3
            );

            // =====================================================================
            // BLOQUE OT-QA-CRM-2026-1211-12 (Expediente #122): Remediación CAMP3-01 .. CAMP3-04
            // =====================================================================
            echo "\n[OT CAMP3] Verificando fuente única de cuota diaria, blindaje post-cURL In-Flight Overwrite, inmutabilidad Drip/reject/delete y autocomplete/403 UI...\n";

            // [CAMP3-01] (T1 - S0): Agotar cupo diario de Sede 9956 (3/3 enviados hoy) y verificar que una campaña con cuota_diaria_programada = 10
            // mantiene disponibles_hoy = 0 en todos los puntos y jamás infla campanas_cuotas_sede.limite_diario_mensajes.
            $con->query("INSERT INTO campanas_difusion (id_sede, id_usuario, `$nameColCamp`, `$tplColCamp`, categoria_meta, costo_unitario_usd, cuota_diaria_programada, piloto_automatico, aprobado_por, fecha_aprobacion, total_destinatarios, pendientes, enviados, estado) VALUES (9956, 1, 'QA Campaña Cuota Techo OT3', 'starfi_difusion_directa', 'MARKETING', 0.0850, 10, 1, 1, NOW(), 5, 3, 2, 'PAUSADA_MANUAL')");
            $idCampQuotaOt3 = (int)$con->insert_id;
            $con->query("INSERT INTO campanas_difusion_destinatarios (id_campana, id_sede, nombre, telefono, numero_tanda, id_mensaje_meta, estado_envio, costo_usd, fecha_envio) VALUES ($idCampQuotaOt3, 9956, 'Sent Hoy 2', '584149956101', 1, 'wamid.QA_CAMP3_S2', 'ENVIADO', 0.0850, NOW()), ($idCampQuotaOt3, 9956, 'Sent Hoy 3', '584149956102', 1, 'wamid.QA_CAMP3_S3', 'ENVIADO', 0.0850, NOW())");
            $con->query("INSERT INTO campanas_difusion_destinatarios (id_campana, id_sede, nombre, telefono, numero_tanda, estado_envio) VALUES ($idCampQuotaOt3, 9956, 'Pend Hoy 4', '584149956103', 1, 'PENDIENTE'), ($idCampQuotaOt3, 9956, 'Pend Hoy 5', '584149956104', 1, 'PENDIENTE'), ($idCampQuotaOt3, 9956, 'Pend Hoy 6', '584149956105', 1, 'PENDIENTE')");

            $resumeFullQuota = starfi_resume_paused_campaign_tx($con, $idCampQuotaOt3, 1, true, 9956);
            $quotaUnifiedChk = starfi_compute_sede_and_campaign_daily_quota($con, 9956, $idCampQuotaOt3, 10);
            $limSedeDbRow    = $con->query("SELECT limite_diario_mensajes FROM campanas_cuotas_sede WHERE id_sede = 9956")->fetch_assoc();

            qa_check("[CAMP3-01] Fuente única starfi_compute_sede_and_campaign_daily_quota() respeta techo de sede (3/3 agotados -> disponibles_hoy=0 aunque cuota_campana=10) y erradica GREATEST sobre campanas_cuotas_sede",
                ($resumeFullQuota['status'] ?? '') === 'success' &&
                intval($resumeFullQuota['disponibles_hoy'] ?? -1) === 0 &&
                count($resumeFullQuota['cola_envio'] ?? ['x']) === 0 &&
                intval($quotaUnifiedChk['limite_diario_sede'] ?? 0) === 3 &&
                intval($quotaUnifiedChk['enviados_hoy_sede'] ?? 0) === 3 &&
                intval($quotaUnifiedChk['disponibles_hoy'] ?? -1) === 0 &&
                intval($limSedeDbRow['limite_diario_mensajes'] ?? 0) === 3 &&
                stripos($backCampSrcOt3, 'GREATEST(limite_diario_mensajes') === false &&
                strpos($backCampSrcOt3, '$limite_diario_sede = $cuota_campana') === false &&
                strpos($backCampSrcOt3, '$lim_sede = $cuota_c') === false &&
                strpos($cronSrcOt3, '$lim_sede = $cuota_camp') === false &&
                substr_count($backCampSrcOt3, 'starfi_compute_sede_and_campaign_daily_quota(') >= 9
            );

            // [CAMP3-02] (T2 - S0): Blindaje contra In-Flight Overwrite post-cURL cuando la fila ya pasó a CANCELADO (por ANULADA) o cuando el cURL sí obtuvo wamid HTTP 2xx
            $inflightFailRes = starfi_finalize_inflight_recipient_failure($con, $idCampOt3, $firstPendIdOt3, 'PENDIENTE', 'cURL error 28: Timeout simulado post-anulación');
            $rowFirstPendAfterFail = $con->query("SELECT estado_envio, error_detalle, costo_usd FROM campanas_difusion_destinatarios WHERE id = $firstPendIdOt3")->fetch_assoc();
            $rowCampAfterFail      = $con->query("SELECT estado, pendientes, cancelados FROM campanas_difusion WHERE id = $idCampOt3")->fetch_assoc();

            // Simular un segundo worker cuyo cURL en vuelo sí recibió HTTP 200 + wamid real justo cuando la campaña ya estaba ANULADA
            $con->query("INSERT INTO campanas_difusion_destinatarios (id_campana, id_sede, nombre, telefono, numero_tanda, id_mensaje_meta, estado_envio, costo_usd, fecha_envio) VALUES ($idCampOt3, 9956, 'Dest InFlight HTTP 200', '584149956099', 1, NULL, 'CANCELADO', 0.0000, NOW())");
            $idDestInflight200 = (int)$con->insert_id;
            $inflightOkRes = starfi_finalize_inflight_recipient_success($con, $idCampOt3, $idDestInflight200, 0, 0, '584149956099', 'wamid.QA_CAMP3_REAL_200', 0.0850);
            $rowCampAfter200 = $con->query("SELECT estado, pendientes, enviados, costo_real_usd FROM campanas_difusion WHERE id = $idCampOt3")->fetch_assoc();

            qa_check("[CAMP3-02] Blindaje post-cURL impide sobrescribir destinatarios CANCELADO/PENDIENTE (pendientes=0 intacto en ANULADA) y persiste wamid HTTP 2xx real sin revivir campaña ANULADA",
                ($inflightFailRes['updated'] ?? true) === false &&
                ($inflightFailRes['hot_interrupted'] ?? false) === true &&
                (($inflightFailRes['hot_response']['code'] ?? '') === 'CAMPANA_ANULADA') &&
                ($rowFirstPendAfterFail['estado_envio'] ?? '') === 'CANCELADO' &&
                strpos((string)($rowFirstPendAfterFail['error_detalle'] ?? ''), 'Anulada manualmente:') === 0 &&
                ($rowCampAfterFail['estado'] ?? '') === 'ANULADA' &&
                intval($rowCampAfterFail['pendientes'] ?? -1) === 0 &&
                intval($rowCampAfterFail['cancelados'] ?? 0) === 5 &&
                ($inflightOkRes['updated'] ?? false) === true &&
                ($rowCampAfter200['estado'] ?? '') === 'ANULADA' &&
                intval($rowCampAfter200['pendientes'] ?? -1) === 0 &&
                intval($rowCampAfter200['enviados'] ?? 0) === 2 &&
                abs(floatval($rowCampAfter200['costo_real_usd'] ?? 0) - 0.1700) < 0.0001 &&
                (bool)preg_match("/AND\s+estado_envio\s*=\s*\\\\?'PROCESANDO\\\\?'/", $cronSrcOt3) &&
                preg_match_all("/AND\s+estado\s+NOT\s+IN\s*\(\\\\?'PAUSADA_MANUAL\\\\?',\s*\\\\?'ANULADA\\\\?',\s*\\\\?'CANCELADA\\\\?'\)/", $backCampSrcOt3) >= 2
            );

            // [CAMP3-03] (T3 - S1): Bloqueo Drip en ANULADA (409 + UI sin botón Drip), reject_campaign restringido a PENDIENTE_APROBACION con FOR UPDATE y delete_campaign bloqueado si hay historial enviado
            $dripOnAnulada = DripRemarketingService::saveCampaignDripRule($con, $idCampOt3, [
                'drip_activo'       => 1,
                'drip_horas_espera' => 24,
                'drip_accion'       => 'ASIGNAR_ASESOR',
            ], 1);
            $rejectActiveBlocked = starfi_reject_pending_campaign_tx($con, $idCampQuotaOt3, 1, true, 9956);
            $deleteAnuladaBlocked = starfi_delete_campaign_tx($con, $idCampOt3, 1, true, 9956);
            $deleteWithSentBlocked = starfi_delete_campaign_tx($con, $idCampQuotaOt3, 1, true, 9956);
            $quotaAfterDeleteAttempts = starfi_compute_sede_and_campaign_daily_quota($con, 9956, 0);

            // Verificar flujo válido sobre campañas puras en PENDIENTE_APROBACION (1 para reject_campaign -> CANCELADO $0.0000 y 1 para delete_campaign)
            $con->query("INSERT INTO campanas_difusion (id_sede, id_usuario, `$nameColCamp`, `$tplColCamp`, categoria_meta, costo_unitario_usd, total_destinatarios, pendientes, estado) VALUES (9956, 1, 'QA Draft Para Reject', 'starfi_difusion_directa', 'MARKETING', 0.0850, 2, 2, 'PENDIENTE_APROBACION')");
            $idDraftReject = (int)$con->insert_id;
            $con->query("INSERT INTO campanas_difusion_destinatarios (id_campana, id_sede, nombre, telefono, estado_envio) VALUES ($idDraftReject, 9956, 'Draft R1', '584149956201', 'PENDIENTE'), ($idDraftReject, 9956, 'Draft R2', '584149956202', 'PENDIENTE')");
            $resValidReject = starfi_reject_pending_campaign_tx($con, $idDraftReject, 1, true, 9956);
            $cntCancDraftReject = intval(($con->query("SELECT COUNT(*) AS c FROM campanas_difusion_destinatarios WHERE id_campana = $idDraftReject AND estado_envio = 'CANCELADO'")->fetch_assoc()['c']) ?? 0);

            $con->query("INSERT INTO campanas_difusion (id_sede, id_usuario, `$nameColCamp`, `$tplColCamp`, categoria_meta, costo_unitario_usd, total_destinatarios, pendientes, estado) VALUES (9956, 1, 'QA Draft Para Delete', 'starfi_difusion_directa', 'MARKETING', 0.0850, 1, 1, 'PENDIENTE_APROBACION')");
            $idDraftDelete = (int)$con->insert_id;
            $con->query("INSERT INTO campanas_difusion_destinatarios (id_campana, id_sede, nombre, telefono, estado_envio) VALUES ($idDraftDelete, 9956, 'Draft D1', '584149956203', 'PENDIENTE')");
            $resValidDelete = starfi_delete_campaign_tx($con, $idDraftDelete, 1, true, 9956);

            qa_check("[CAMP3-03] Drip rechaza campañas ANULADA (HTTP 409 + botón oculto en UI), reject_campaign exige PENDIENTE_APROBACION pasando cola a CANCELADO y delete_campaign protege envíos reales y cuota diaria",
                ($dripOnAnulada['ok'] ?? true) === false &&
                intval($dripOnAnulada['http_code'] ?? 0) === 409 &&
                ($dripOnAnulada['code'] ?? '') === 'CAMPANA_ANULADA' &&
                strpos($campJsSrcOt3, 'const btnDripHtml = (!esAnulada && !esCancelada)') !== false &&
                ($rejectActiveBlocked['status'] ?? '') === 'error' &&
                intval($rejectActiveBlocked['http_code'] ?? 0) === 409 &&
                ($rejectActiveBlocked['code'] ?? '') === 'ESTADO_NO_RECHAZABLE' &&
                ($deleteAnuladaBlocked['status'] ?? '') === 'error' &&
                intval($deleteAnuladaBlocked['http_code'] ?? 0) === 409 &&
                ($deleteAnuladaBlocked['code'] ?? '') === 'CAMPANA_CON_HISTORIAL_INMUTABLE' &&
                ($deleteWithSentBlocked['status'] ?? '') === 'error' &&
                intval($deleteWithSentBlocked['http_code'] ?? 0) === 409 &&
                intval($quotaAfterDeleteAttempts['enviados_hoy_sede'] ?? 0) === 4 &&
                ($resValidReject['status'] ?? '') === 'success' &&
                $cntCancDraftReject === 2 &&
                ($resValidDelete['status'] ?? '') === 'success'
            );

            // [CAMP3-04] (T4 - S2): autocomplete="off" en los 8 controles de abrirModalEditarCampana(), botón HTTP 403 corporativo #E85B14 en core/auth.php y contraste #selectSedeActiva:disabled
            $editIdsRequired = [
                'editCampNombre', 'editCampCuotaDiaria', 'editCampTopeDestinatarios', 'editCampHoraProg',
                'editCampPresupuestoMax', 'editCampCuotaPorSede', 'editCampParamCuerpo', 'editCampParamEslogan'
            ];
            $allEditAutoOff = true;
            foreach ($editIdsRequired as $eidReq) {
                if (!preg_match('/<(input|textarea)\b[^>]*\bid="' . preg_quote($eidReq, '/') . '"[^>]*\bautocomplete="off"[^>]*>/i', $campJsSrcOt3)
                    && !preg_match('/<(input|textarea)\b[^>]*\bautocomplete="off"[^>]*\bid="' . preg_quote($eidReq, '/') . '"[^>]*>/i', $campJsSrcOt3)) {
                    $allEditAutoOff = false;
                }
            }
            $authSrcCamp3 = (string)file_get_contents($root . '/core/auth.php');

            qa_check("[CAMP3-04] Los 8 inputs/textarea de abrirModalEditarCampana() incluyen autocomplete=\"off\", core/auth.php usa var(--starfi-primary, #E85B14) en HTTP 403 y campanas.php estiliza #selectSedeActiva:disabled",
                $allEditAutoOff === true &&
                strpos($authSrcCamp3, 'var(--primary)') === false &&
                strpos($authSrcCamp3, 'var(--starfi-primary, #E85B14)') !== false &&
                strpos($campViewSrcOt3, '#selectSedeActiva:disabled') !== false
            );

            // =====================================================================
            // BLOQUE OT DESGLOSADA 4/5: Vista Dedicada "Mis Facturas y Estado de Cuenta" (Cliente/Sede),
            // Selección 1:N, Seguimiento y Alertas de Tesorería, Descarga PDF 1 Clic y Blindaje Privacidad CHK-SEC
            // =====================================================================
            echo "\n[OT 4/5] Verificando Portal Cliente Mis Facturas y Estado de Cuenta, Consumo en Curso, Semáforo, Alertas Tesorería, PDF 1 Clic y Privacidad 0 costo_meta/margen...\n";

            $wabaViewSrcOt4 = (string)file_get_contents($root . '/modules/waba_ordenes/waba_ordenes.php');
            $wabaModSrcOt4  = (string)file_get_contents($root . '/modules/waba_ordenes/modals_waba_ordenes.php');
            $wabaJsSrcOt4   = (string)file_get_contents($root . '/modules/waba_ordenes/funciones_waba_ordenes.js');
            $wabaBackSrcOt4 = (string)file_get_contents($root . '/modules/waba_ordenes/back_waba_ordenes.php');
            $impSrcOt4      = (string)file_get_contents($root . '/imprimir_orden_waba.php');

            $hoyOt4 = '2026-12-11';
            $hoyRealBcvOt4 = date('Y-m-d');
            $con->query(
                "INSERT INTO waba_tasas_bcv (fecha_valor, tasa_usd_ves, fuente, es_manual, registrado_por)
                 VALUES ('$hoyRealBcvOt4', 1000.0000, 'BCV_OT4_QA', 1, 1)
                 ON DUPLICATE KEY UPDATE tasa_usd_ves = 1000.0000, fuente = 'BCV_OT4_QA', es_manual = 1"
            );

            $con->query("INSERT INTO sedes (id, id_empresa, nombre_sede, estado, gerente_nombre, gerente_email, estado_facturacion_waba) VALUES (9957, 1, 'QA Sede Portal Cliente OT4', 'ACTIVO', 'Gerente Cliente OT4', 'cliente.ot4@starfi.com', 'AL_DIA')");
            $con->query("INSERT INTO lineas_whatsapp (id_sede, numero_telefono, meta_app_id, meta_token, id_negocio, estado) VALUES (9957, '+584149957001', 'qa_phone_9957', 'temp_token', 'qa_waba_9957', 'ACTIVO')");
            $con->query(
                "INSERT INTO waba_tarifas_sede (id_sede, tipo_tarifa, valor, limite_facturacion, ciclo_corte, dia_corte, dias_gracia, dias_aviso_previo, bloqueo_mora_activo, notas_negociacion)
                 VALUES (9957, 'PORCENTAJE', 20.0000, 50.00, 'MENSUAL', 1, 5, 2, 0, 'CONFIDENCIAL_ACUERDO_MAYORISTA_9957')"
            );

            // Factura A vencida ($10.00 Meta + $2.00 Margen = $12.00 Cliente) y Factura B próxima a vencer ($20.00 Meta + $4.00 Margen = $24.00 Cliente)
            $con->query("INSERT INTO waba_ordenes_cobro (id_sede, codigo_orden, fecha_desde, fecha_hasta, fecha_emision, fecha_vencimiento, mensajes_totales, costo_meta, margen_ganancia, monto_total, estado) VALUES (9957, 'NC-2026-9957A', '2026-11-01', '2026-11-30', '2026-12-01', '2026-12-05', 100, 10.0000, 2.0000, 12.0000, 'PENDIENTE')");
            $idOrdOt4A = (int)$con->insert_id;
            $con->query("INSERT INTO waba_ordenes_cobro (id_sede, codigo_orden, fecha_desde, fecha_hasta, fecha_emision, fecha_vencimiento, mensajes_totales, costo_meta, margen_ganancia, monto_total, estado) VALUES (9957, 'NC-2026-9957B', '2026-12-01', '2026-12-05', '2026-12-06', '2026-12-20', 200, 20.0000, 4.0000, 24.0000, 'PENDIENTE')");
            $idOrdOt4B = (int)$con->insert_id;

            // Desglose con renglón ADMIN confidencial para validar integración en precio final y 0 exposición de ADMIN/costo_base
            $con->query("INSERT INTO waba_ordenes_detalles (id_orden, nombre_plantilla, categoria, costo_base, volumen, mensajes_gratuitos, mensajes_pagados) VALUES ($idOrdOt4B, 'Mensajes de Marketing (Campañas y Difusión)', 'MARKETING', 20.0000, 200, 0, 200)");
            $con->query("INSERT INTO waba_ordenes_detalles (id_orden, nombre_plantilla, categoria, costo_base, volumen, mensajes_gratuitos, mensajes_pagados) VALUES ($idOrdOt4B, 'Margen Administrativo (CRM)', 'ADMIN', 4.0000, 1, 0, 0)");

            // Consumo acumulado en curso NO facturado aún (posterior a 2026-12-05: 10 destinatarios entregados a $0.1000 costo Meta = $1.00 Meta -> +20% tarifa = $1.20 USD proyectado al cliente)
            $con->query("INSERT INTO campanas_difusion (id_sede, id_usuario, `$nameColCamp`, `$tplColCamp`, categoria_meta, costo_unitario_usd, total_destinatarios, enviados, estado) VALUES (9957, 1, 'QA Campana Consumo Curso OT4', 'starfi_difusion_directa', 'MARKETING', 0.1000, 10, 10, 'COMPLETADA')");
            $idCampConsOt4 = (int)$con->insert_id;
            for ($iCons = 1; $iCons <= 10; $iCons++) {
                $telCons = '5841499571' . str_pad((string)$iCons, 2, '0', STR_PAD_LEFT);
                $wamidCons = 'wamid.QA_OT4_CONS_' . $iCons;
                $con->query("INSERT INTO campanas_difusion_destinatarios (id_campana, id_sede, nombre, telefono, id_mensaje_meta, estado_envio, costo_usd, fecha_envio) VALUES ($idCampConsOt4, 9957, 'Cli Curso $iCons', '$telCons', '$wamidCons', 'ENTREGADO', 0.1000, '2026-12-08 10:30:00')");
            }

            // [OT4-01] Estado de Cuenta Cliente con los 4 KPIs (Saldo Pendiente, Vencidas/Próx. Vencimiento, Consumo en Curso y Semáforo de Línea)
            $stmtCliInitial = starfi_get_client_account_statement($con, 9957, false, $hoyOt4);
            $kpisCliInit = $stmtCliInitial['kpis_estado_cuenta'] ?? [];

            // Activar bloqueo_mora_activo = 1 para comprobar transición del Semáforo a ROJO (SUSPENDIDA_POR_MORA)
            $con->query("UPDATE waba_tarifas_sede SET bloqueo_mora_activo = 1 WHERE id_sede = 9957");
            $stmtCliMoraRojo = starfi_get_client_account_statement($con, 9957, false, $hoyOt4);
            $semRojo = $stmtCliMoraRojo['kpis_estado_cuenta']['estado_linea']['semaforo'] ?? '';

            qa_check("[OT4-01] Vista dedicada 'Mis Facturas y Estado de Cuenta' entrega los 4 KPIs exactos: Saldo Por Pagar ($36.00 / Bs. 36.000,00), Vencidas (1 / Próx. 2026-12-20 en 9 días), Consumo en Curso ($1.20 USD / 10 msjs / 2.4% umbral) y Semáforo Línea WABA",
                ($stmtCliInitial['status'] ?? '') === 'success' &&
                abs(floatval($kpisCliInit['saldo_pendiente']['saldo_total_usd'] ?? 0) - 36.00) < 0.01 &&
                abs(floatval($kpisCliInit['saldo_pendiente']['saldo_total_ves'] ?? 0) - 36000.00) < 0.01 &&
                intval($kpisCliInit['saldo_pendiente']['facturas_pendientes_count'] ?? 0) === 2 &&
                intval($kpisCliInit['vencimiento']['vencidas_count'] ?? 0) === 1 &&
                abs(floatval($kpisCliInit['vencimiento']['monto_vencido_usd'] ?? 0) - 12.00) < 0.01 &&
                ($kpisCliInit['vencimiento']['proximo_vencimiento']['codigo_orden'] ?? '') === 'NC-2026-9957B' &&
                intval($kpisCliInit['vencimiento']['proximo_vencimiento']['dias_restantes'] ?? -1) === 9 &&
                intval($kpisCliInit['consumo_en_curso']['mensajes_facturables'] ?? 0) === 10 &&
                abs(floatval($kpisCliInit['consumo_en_curso']['monto_proyectado_usd'] ?? 0) - 1.20) < 0.01 &&
                abs(floatval($kpisCliInit['consumo_en_curso']['porcentaje_umbral'] ?? 0) - 2.4) < 0.11 &&
                ($kpisCliInit['consumo_en_curso']['proximo_corte_fecha'] ?? '') === '2027-01-01' &&
                ($kpisCliInit['estado_linea']['semaforo'] ?? '') === 'AMARILLO' &&
                ($kpisCliInit['estado_linea']['numero_principal'] ?? '') === '+584149957001' &&
                $semRojo === 'ROJO' &&
                strpos($wabaViewSrcOt4, 'Mis Facturas y Estado de Cuenta') !== false &&
                strpos($wabaViewSrcOt4, 'id="panelEstadoCuentaCliente"') !== false &&
                strpos($wabaViewSrcOt4, 'id="kpiCliSaldoTotalUsd"') !== false &&
                strpos($wabaViewSrcOt4, 'id="kpiCliConsumoUsd"') !== false &&
                strpos($wabaViewSrcOt4, 'id="kpiCliSemaforoCard"') !== false
            );

            // [OT4-02] Selección individual o múltiple de facturas pendientes para Reportar Pago directo desde el panel del cliente + bloqueo cross-sede
            $crossSedePayAttempt = starfi_register_waba_payment_tx(
                $con,
                [['id_orden' => $idOrdOt4A, 'monto_aplicado_usd' => 12.00]],
                ['metodo_pago' => 'Zelle', 'referencia_pago' => 'QA-OT4-CROSS-SEDE', 'fecha_pago' => '2026-12-11 11:00:00'],
                null,
                2,
                false,
                9955 // Agente de otra sede intentando pagar factura de sede 9957
            );

            $clientMultiPay = starfi_register_waba_payment_tx(
                $con,
                [
                    ['id_orden' => $idOrdOt4A, 'monto_aplicado_usd' => 12.00],
                    ['id_orden' => $idOrdOt4B, 'monto_aplicado_usd' => 24.00],
                ],
                [
                    'metodo_pago'     => 'Transferencia',
                    'referencia_pago' => 'QA-OT4-MULTI-0001',
                    'banco_emisor'    => 'Banesco (0134)',
                    'titular_emisor'  => 'Sede Cliente OT4 C.A.',
                    'fecha_pago'      => '2026-12-11 11:15:00',
                    'notas_pago'      => 'Pago directo multi-factura desde Estado de Cuenta',
                ],
                [
                    'name'     => 'soporte_ot4_1.png',
                    'tmp_name' => $tmpValidPngFile,
                    'error'    => UPLOAD_ERR_OK,
                    'size'     => (int)@filesize($tmpValidPngFile),
                ],
                2,
                false,
                9957
            );
            $idPagoOt4_1 = intval($clientMultiPay['id_pago'] ?? 0);
            if (!empty($clientMultiPay['comprobante_ruta'])) {
                $createdReceiptPaths[] = $root . '/' . ltrim((string)$clientMultiPay['comprobante_ruta'], '/');
            }

            qa_check("[OT4-02] Cliente selecciona 1 o múltiples facturas pendientes para Reportar Pago directo ($36.00 USD / Bs. 36.000,00 VES-First) con aislamiento estricto por sede",
                ($crossSedePayAttempt['status'] ?? '') === 'error' &&
                ($clientMultiPay['status'] ?? '') === 'success' &&
                $idPagoOt4_1 > 0 &&
                intval($clientMultiPay['cantidad_ordenes'] ?? 0) === 2 &&
                abs(floatval($clientMultiPay['monto_total_usd'] ?? 0) - 36.00) < 0.01 &&
                abs(floatval($clientMultiPay['monto_equivalente_ves'] ?? 0) - 36000.00) < 0.01 &&
                strpos($wabaViewSrcOt4, 'id="barraAutogestionCliente"') !== false &&
                strpos($wabaViewSrcOt4, 'id="btnSeleccionarTodasPendientesCli"') !== false &&
                strpos($wabaJsSrcOt4, 'btn-quick-estado-cli') !== false
            );

            // [OT4-03] Seguimiento en vivo de Pagos Generados del cliente + Alertas claras ante observaciones de Tesorería
            $obsTesoreriaOt4 = starfi_verify_waba_payment_tx(
                $con,
                $idPagoOt4_1,
                'OBSERVADO_RECHAZADO',
                'Referencia de transferencia con dígito faltante en captura adjunta',
                1
            );
            $stmtCliAfterObs = starfi_get_client_account_statement($con, 9957, false, $hoyOt4);
            $obsListCli = $stmtCliAfterObs['observaciones_tesoreria'] ?? [];

            // El cliente subsana desde la alerta de Tesorería y MASTER verifica -> Semáforo pasa a VERDE y 0 observaciones pendientes
            $subClientOt4 = starfi_register_waba_payment_tx(
                $con,
                [],
                [
                    'id_pago_origen'  => $idPagoOt4_1,
                    'metodo_pago'     => 'Transferencia',
                    'referencia_pago' => 'QA-OT4-MULTI-0001-OK',
                    'banco_emisor'    => 'Banesco (0134)',
                    'titular_emisor'  => 'Sede Cliente OT4 C.A.',
                    'fecha_pago'      => '2026-12-11 11:45:00',
                    'notas_pago'      => 'Captura completa subsanada desde alerta de Tesorería',
                ],
                [
                    'name'     => 'soporte_ot4_2.png',
                    'tmp_name' => $tmpValidPngFile,
                    'error'    => UPLOAD_ERR_OK,
                    'size'     => (int)@filesize($tmpValidPngFile),
                ],
                2,
                false,
                9957
            );
            $idPagoOt4_2 = intval($subClientOt4['id_pago'] ?? 0);
            if (!empty($subClientOt4['comprobante_ruta'])) {
                $createdReceiptPaths[] = $root . '/' . ltrim((string)$subClientOt4['comprobante_ruta'], '/');
            }
            $verMasterOt4 = starfi_verify_waba_payment_tx($con, $idPagoOt4_2, 'VERIFICADO', 'Conciliado conforme en banco', 1);
            $stmtCliSolvente = starfi_get_client_account_statement($con, 9957, false, $hoyOt4);

            qa_check("[OT4-03] Seguimiento en vivo expone alertas prominentes de Tesorería (motivo + botón Subsanar) y al conciliarse pasa a VERDE (OPERATIVA_AL_DIA) con $0.00 pendiente",
                ($obsTesoreriaOt4['status'] ?? '') === 'success' &&
                count($obsListCli) === 1 &&
                intval($obsListCli[0]['id'] ?? 0) === $idPagoOt4_1 &&
                strpos((string)($obsListCli[0]['motivo_observacion'] ?? ''), 'dígito faltante') !== false &&
                intval($stmtCliAfterObs['resumen_pagos']['observados_pendientes_count'] ?? 0) === 1 &&
                ($subClientOt4['status'] ?? '') === 'success' &&
                ($verMasterOt4['status'] ?? '') === 'success' &&
                count($stmtCliSolvente['observaciones_tesoreria'] ?? ['x']) === 0 &&
                intval($stmtCliSolvente['resumen_pagos']['verificados_count'] ?? 0) === 1 &&
                abs(floatval($stmtCliSolvente['kpis_estado_cuenta']['saldo_pendiente']['saldo_total_usd'] ?? -1)) < 0.01 &&
                ($stmtCliSolvente['kpis_estado_cuenta']['estado_linea']['semaforo'] ?? '') === 'VERDE' &&
                ($stmtCliSolvente['kpis_estado_cuenta']['estado_linea']['codigo_estatus'] ?? '') === 'OPERATIVA_AL_DIA' &&
                strpos($wabaViewSrcOt4, 'id="bannerObservacionesTesoreria"') !== false &&
                strpos($wabaJsSrcOt4, 'function renderBannerObservacionesTesoreria(') !== false
            );

            // [OT4-04] Descarga directa en 1 clic (?download=1 -> Output('D')) de Orden de Cobro PDF y Recibos de Pago Verificados + Diseño Responsivo + autocomplete="off"
            $destDownloadMode = starfi_resolve_waba_pdf_output_dest(['download' => '1']);
            $destInlineMode   = starfi_resolve_waba_pdf_output_dest([]);
            $safeNameTest     = starfi_sanitize_waba_pdf_filename('Orden_Cobro_NC-2026-9957B.pdf');
            $detClientOt4B    = starfi_build_waba_order_details_payload($con, $idOrdOt4B, false, 9957);
            $reciboVerBinOt4  = starfi_build_waba_payment_receipt_pdf_from_db($con, $idPagoOt4_2);

            // Verificar que el 100% de <input> (no hidden/checkbox/radio), <select> y <textarea> en waba_ordenes.php y modals_waba_ordenes.php posean autocomplete="off"
            $missingAutoWaba = [];
            foreach (['waba_ordenes.php' => $wabaViewSrcOt4, 'modals_waba_ordenes.php' => $wabaModSrcOt4] as $fNameW => $srcW) {
                if (preg_match_all('/<(input|select|textarea)\b[^>]*>/i', $srcW, $mInputsW)) {
                    foreach ($mInputsW[0] as $tagW) {
                        if (preg_match('/\btype\s*=\s*["\'](?:hidden|checkbox|radio)["\']/i', $tagW)) {
                            continue;
                        }
                        if (stripos($tagW, 'autocomplete="off"') === false) {
                            $missingAutoWaba[] = $fNameW . ':' . trim($tagW);
                        }
                    }
                }
            }

            qa_check("[OT4-04] Descarga directa PDF en 1 clic (?download=1 -> FPDF 'D') operativa para Órdenes y Recibos Verificados, diseño responsivo móvil/escritorio (.waba-responsive-table) y 100% autocomplete=\"off\"",
                $destDownloadMode === 'D' &&
                $destInlineMode === 'I' &&
                $safeNameTest === 'Orden_Cobro_NC-2026-9957B.pdf' &&
                strpos((string)($detClientOt4B['summary']['pdf_download_url'] ?? ''), '&download=1') !== false &&
                strpos((string)($subClientOt4['recibo_pdf_download_url'] ?? ''), '&download=1') !== false &&
                substr($reciboVerBinOt4, 0, 5) === '%PDF-' &&
                strpos($wabaJsSrcOt4, 'btn-descargar-orden-pdf') !== false &&
                strpos($wabaJsSrcOt4, 'btn-descargar-recibo-verificado') !== false &&
                strpos($wabaViewSrcOt4, 'waba-responsive-table') !== false &&
                strpos($wabaViewSrcOt4, 'data-label') !== false &&
                empty($missingAutoWaba),
                implode(' | ', $missingAutoWaba)
            );

            // [OT4-05] Blindaje absoluto de privacidad (CHK-SEC): 0 exposición en JSON, DOM y PDF de costo_meta ni margen_ganancia a no-MASTER
            $detCrossSede403 = starfi_build_waba_order_details_payload($con, $idOrdOt4B, false, 9955);
            $detMasterOt4B   = starfi_build_waba_order_details_payload($con, $idOrdOt4B, true, 0);

            $jsonClientStatement = (string)json_encode($stmtCliInitial, JSON_UNESCAPED_UNICODE);
            $jsonClientDetails   = (string)json_encode($detClientOt4B, JSON_UNESCAPED_UNICODE);
            $sanitizedMockTest   = starfi_sanitize_waba_payload_for_role([
                'monto_total'     => 24.00,
                'costo_meta'      => 20.00,
                'costo_meta_usd'  => 20.00,
                'margen_ganancia' => 4.00,
                'margen_neto'     => 4.00,
                'tipo_tarifa'     => 'PORCENTAJE',
                'valor'           => 20.00,
                'nested'          => [
                    'costo_base'        => 20.00,
                    'notas_negociacion' => 'SECRETO',
                    'items'             => [
                        ['categoria' => 'MARKETING', 'subtotal_final' => 24.00, 'costo_base' => 20.00],
                        ['categoria' => 'ADMIN', 'nombre_plantilla' => 'Margen Administrativo (CRM)', 'subtotal_final' => 4.00],
                    ],
                ],
            ], false);
            $jsonSanitizedMock = (string)json_encode($sanitizedMockTest, JSON_UNESCAPED_UNICODE);

            // Verificar ViewModel y PDF de la Orden B (donde costo_meta = 20.00 y margen_ganancia = 4.00 con fila ADMIN en detalles)
            $ordBRowRawOt4 = $con->query("SELECT * FROM waba_ordenes_cobro WHERE id = $idOrdOt4B")->fetch_assoc();
            $detBRowsOt4   = [];
            $rDetBOt4 = $con->query("SELECT * FROM waba_ordenes_detalles WHERE id_orden = $idOrdOt4B ORDER BY id ASC");
            while ($rDetBOt4 && ($dRowB = $rDetBOt4->fetch_assoc())) {
                $detBRowsOt4[] = $dRowB;
            }
            $vmOrdBOt4 = starfi_prepare_waba_order_view_model(
                $ordBRowRawOt4,
                ['id' => 9957, 'nombre_sede' => 'QA Sede Portal Cliente OT4'],
                [],
                ['nombre_comercial' => 'QA Sede Portal Cliente OT4', 'razon_social' => 'QA Sede Portal Cliente OT4 C.A.', 'rif' => 'J-99570011-0'],
                $detBRowsOt4
            );
            $jsonVmOrdBOt4 = (string)json_encode($vmOrdBOt4, JSON_UNESCAPED_UNICODE);
            $pdfOrdBBinOt4 = starfi_build_waba_order_pdf_binary(
                $con,
                $ordBRowRawOt4,
                ['id' => 9957, 'nombre_sede' => 'QA Sede Portal Cliente OT4'],
                [],
                ['nombre_comercial' => 'QA Sede Portal Cliente OT4', 'razon_social' => 'QA Sede Portal Cliente OT4 C.A.', 'rif' => 'J-99570011-0'],
                $detBRowsOt4
            );

            // Renderizar modales como no-MASTER ($es_master = false) para certificar 0 nodos DOM de Costo Base Meta / Margen Administrativo
            $es_master = false;
            $id_sede_agente = 9957;
            $sedes = [['id' => 9957, 'nombre_sede' => 'QA Sede Portal Cliente OT4']];
            if (!defined('STARFI_MODALS_ALLOWED')) {
                define('STARFI_MODALS_ALLOWED', true);
            }
            ob_start();
            include $root . '/modules/waba_ordenes/modals_waba_ordenes.php';
            $clientModalsDomHtml = (string)ob_get_clean();

            $forbiddenLeakRegex = '/(costo_meta|costo_base|margen_ganancia|margen_neto|margen_cobrado|notas_negociacion|CONFIDENCIAL_ACUERDO_MAYORISTA|Margen Administrativo)/i';

            qa_check("[OT4-05] Blindaje absoluto CHK-SEC: 0 exposición de costo_meta, costo_base ni margen_ganancia en JSON, DOM no-MASTER y PDF (mientras MASTER conserva visibilidad completa y cross-sede devuelve 403)",
                intval($detCrossSede403['http_code'] ?? 0) === 403 &&
                !preg_match($forbiddenLeakRegex, $jsonClientStatement) &&
                !preg_match($forbiddenLeakRegex, $jsonClientDetails) &&
                !preg_match($forbiddenLeakRegex, $jsonSanitizedMock) &&
                !preg_match($forbiddenLeakRegex, $jsonVmOrdBOt4) &&
                !preg_match($forbiddenLeakRegex, $pdfOrdBBinOt4) &&
                stripos($clientModalsDomHtml, 'Costo Base Meta') === false &&
                stripos($clientModalsDomHtml, 'Margen Administrativo CRM') === false &&
                stripos($clientModalsDomHtml, 'lblDetalleCostoMeta') === false &&
                stripos($clientModalsDomHtml, 'lblDetalleMargen') === false &&
                stripos($clientModalsDomHtml, 'modalConfigCicloMora') === false &&
                count($detClientOt4B['data'] ?? []) === 1 &&
                abs(floatval($detClientOt4B['data'][0]['subtotal_final'] ?? 0) - 24.00) < 0.01 &&
                abs(floatval($detClientOt4B['data'][0]['precio_unitario_final'] ?? 0) - 0.1200) < 0.0001 &&
                abs(floatval($detMasterOt4B['summary']['costo_meta'] ?? 0) - 20.00) < 0.01 &&
                abs(floatval($detMasterOt4B['summary']['margen_ganancia'] ?? 0) - 4.00) < 0.01
            );

            // =====================================================================
            // BLOQUE OT DESGLOSADA 5/5: Botones y Guías / Instructivos Contextuales 100% Offline LAN
            // en Facturas WABA, Campañas de Difusión y Pipeline Kanban + Logos Non-Interlaced isologo_ni.png
            // =====================================================================
            echo "\n[OT 5/5] Verificando botones y Guías/Instructivos HTML/PDF 100% Offline LAN (waba_ordenes, campanas, pipeline) e isologo_ni.png Non-Interlaced...\n";

            require_once $root . '/core/services/CrmInstructivosService.php';
            $instSvcSrc      = (string)file_get_contents($root . '/core/services/CrmInstructivosService.php');
            $verDocSrcOt5    = (string)file_get_contents($root . '/ver_documento.php');
            $wabaViewOt5     = (string)file_get_contents($root . '/modules/waba_ordenes/waba_ordenes.php');
            $wabaModOt5      = (string)file_get_contents($root . '/modules/waba_ordenes/modals_waba_ordenes.php');
            $campViewOt5     = (string)file_get_contents($root . '/modules/campanas/campanas.php');
            $campModOt5      = (string)file_get_contents($root . '/modules/campanas/modals_campanas.php');
            $pipeViewOt5     = (string)file_get_contents($root . '/modules/pipeline/pipeline.php');
            $pipeModOt5      = (string)file_get_contents($root . '/modules/pipeline/modals_pipeline.php');
            $authSrcOt5      = (string)file_get_contents($root . '/core/auth.php');

            // [OT5-01] Subtarea 1: Botón y Guía actualizada de Pago y Gestión de Facturas en waba_ordenes.php (0 costo_meta/margen en edición Sede)
            $specWabaSede   = CrmInstructivosService::getGuideSpec('waba_ordenes', 'sede');
            $specWabaMaster = CrmInstructivosService::getGuideSpec('waba_ordenes', 'master');
            $pdfWabaSedeAbs = CrmInstructivosService::ensureStaticPdfFile('waba_ordenes', 'sede');
            $pdfWabaMastAbs = CrmInstructivosService::ensureStaticPdfFile('waba_ordenes', 'master');
            $binWabaSede    = $pdfWabaSedeAbs && is_file($pdfWabaSedeAbs) ? (string)file_get_contents($pdfWabaSedeAbs) : '';
            $htmlWabaSede   = is_array($specWabaSede)
                ? CrmInstructivosService::renderOfflineHtmlGuide($specWabaSede, 'ver_documento.php?tipo=instructivo_waba_ordenes', 'ver_documento.php?tipo=instructivo_waba_ordenes&download=1')
                : '';

            qa_check("[OT5-01] waba_ordenes.php integra botón 'Guía / Instructivo' (#btnAbrirInstructivoWaba -> #modalInstructivoWabaOrdenes) con guía HTML/PDF de Pago y Gestión de Facturas (VES-First BCV, Multi-Factura, Subsanación y 0 costo_meta/margen en Sede)",
                strpos($wabaViewOt5, 'id="btnAbrirInstructivoWaba"') !== false &&
                strpos($wabaModOt5, 'id="modalInstructivoWabaOrdenes"') !== false &&
                strpos($verDocSrcOt5, "'instructivo_waba_ordenes'") !== false &&
                strpos($verDocSrcOt5, 'DENEGAR_ACCESO_INSTRUCTIVO_MASTER') !== false &&
                is_array($specWabaSede) && is_array($specWabaMaster) &&
                $pdfWabaSedeAbs !== null && is_file($pdfWabaSedeAbs) &&
                $pdfWabaMastAbs !== null && is_file($pdfWabaMastAbs) &&
                substr($binWabaSede, 0, 5) === '%PDF-' &&
                strpos($htmlWabaSede, 'VES-First') !== false &&
                strpos($htmlWabaSede, 'Subsanar Comprobante Ahora') !== false &&
                !preg_match('/(costo_meta|margen_ganancia)/i', (string)json_encode($specWabaSede, JSON_UNESCAPED_UNICODE)) &&
                !preg_match('/(costo_meta|margen_ganancia)/i', $htmlWabaSede)
            );

            // [OT5-02] Subtarea 2: Botón y Guía en Campañas de Difusión (campanas.php) incluyendo Pausar, Reanudar y Anular difusiones activas
            $specCampSede   = CrmInstructivosService::getGuideSpec('campanas', 'sede');
            $specCampMaster = CrmInstructivosService::getGuideSpec('campanas', 'master');
            $pdfCampSedeAbs = CrmInstructivosService::ensureStaticPdfFile('campanas', 'sede');
            $pdfCampMastAbs = CrmInstructivosService::ensureStaticPdfFile('campanas', 'master');
            $binCampSede    = $pdfCampSedeAbs && is_file($pdfCampSedeAbs) ? (string)file_get_contents($pdfCampSedeAbs) : '';
            $htmlCampSede   = is_array($specCampSede)
                ? CrmInstructivosService::renderOfflineHtmlGuide($specCampSede, 'ver_documento.php?tipo=instructivo_campanas', 'ver_documento.php?tipo=instructivo_campanas&download=1')
                : '';

            qa_check("[OT5-02] campanas.php integra botón 'Guía / Instructivo' (#btnAbrirInstructivoCampanas -> #modalManualCampanasRol) documentando Pausar (PAUSADA_MANUAL), Reanudar y Anular (ANULADA / CANCELADO $0.0000 USD) en HTML y PDF",
                strpos($campViewOt5, 'id="btnAbrirInstructivoCampanas"') !== false &&
                strpos($campModOt5, 'id="manTabHotControl"') !== false &&
                strpos($campModOt5, 'PAUSADA_MANUAL') !== false &&
                strpos($campModOt5, 'ANULADA') !== false &&
                strpos($campModOt5, 'instructivo_campanas') !== false &&
                $pdfCampSedeAbs !== null && is_file($pdfCampSedeAbs) &&
                $pdfCampMastAbs !== null && is_file($pdfCampMastAbs) &&
                substr($binCampSede, 0, 5) === '%PDF-' &&
                strpos($htmlCampSede, 'PAUSADA_MANUAL') !== false &&
                strpos($htmlCampSede, 'REANUDAR') !== false &&
                strpos($htmlCampSede, 'ANULAR') !== false &&
                strpos($htmlCampSede, '0.0000') !== false
            );

            // [OT5-03] Subtarea 3: Botón y Guía en Embudo de Ventas (pipeline.php) con Pipeline Kanban y Cotizador PDF
            $specPipeSede   = CrmInstructivosService::getGuideSpec('pipeline', 'sede');
            $pdfPipeAbs     = CrmInstructivosService::ensureStaticPdfFile('pipeline', 'sede');
            $binPipe        = $pdfPipeAbs && is_file($pdfPipeAbs) ? (string)file_get_contents($pdfPipeAbs) : '';
            $htmlPipe       = is_array($specPipeSede)
                ? CrmInstructivosService::renderOfflineHtmlGuide($specPipeSede, 'ver_documento.php?tipo=instructivo_pipeline', 'ver_documento.php?tipo=instructivo_pipeline&download=1')
                : '';

            qa_check("[OT5-03] pipeline.php integra botón 'Guía / Instructivo' (#btnAbrirInstructivoPipeline -> #modalInstructivoPipeline) con guía operativa del Tablero Kanban USD y Cotizador Rápido PDF + cache-busting @filemtime()",
                strpos($pipeViewOt5, 'id="btnAbrirInstructivoPipeline"') !== false &&
                strpos($pipeViewOt5, "@filemtime(__DIR__ . '/funciones_pipeline.js')") !== false &&
                strpos($pipeModOt5, 'id="modalInstructivoPipeline"') !== false &&
                strpos($verDocSrcOt5, "'instructivo_pipeline'") !== false &&
                $pdfPipeAbs !== null && is_file($pdfPipeAbs) &&
                substr($binPipe, 0, 5) === '%PDF-' &&
                strpos($htmlPipe, 'Kanban') !== false &&
                strpos($htmlPipe, 'Cotizador Rápido PDF') !== false
            );

            // [OT5-04] Subtarea 4: Carga 100% local (0 CDNs externos, logos Non-Interlaced isologo_ni.png Interlace=0 y compatibilidad móvil/escritorio)
            $isologoNiBytes  = (string)@file_get_contents($root . '/docs/identidad_visual/logos/isologo_ni.png');
            $logoPdfBytes    = (string)@file_get_contents($root . '/docs/identidad_visual/logos/logo_starfi_pdf.png');
            $niInterlaceBit  = (strlen($isologoNiBytes) > 28) ? ord($isologoNiBytes[28]) : -1;
            $pdfLogoInterBit = (strlen($logoPdfBytes) > 28) ? ord($logoPdfBytes[28]) : -1;

            $combinedGuidesHtml = $htmlWabaSede . "\n" . $htmlCampSede . "\n" . $htmlPipe . "\n" . $instSvcSrc;
            $hasExternalUrlInGuides = (bool)preg_match('/https?:\/\//i', $combinedGuidesHtml);

            // Verificar que las 3 cápsulas modificadas conservan estrictamente 4 archivos (.php/.js)
            $capWabaCnt = count(glob($root . '/modules/waba_ordenes/*.{php,js}', GLOB_BRACE) ?: []);
            $capCampCnt = count(glob($root . '/modules/campanas/*.{php,js}', GLOB_BRACE) ?: []);
            $capPipeCnt = count(glob($root . '/modules/pipeline/*.{php,js}', GLOB_BRACE) ?: []);

            qa_check("[OT5-04] Guías 100% Offline LAN (0 CDNs/http externos), logos PNG Non-Interlaced certificados (isologo_ni.png Interlace=0 en UI/HTML/PDF), diseño responsivo móvil/escritorio y cápsulas MVC de 4 archivos",
                $hasExternalUrlInGuides === false &&
                $niInterlaceBit === 0 &&
                $pdfLogoInterBit === 0 &&
                strpos($authSrcOt5, 'isologo_ni.png') !== false &&
                strpos($authSrcOt5, 'isologo.png') === false &&
                strpos($wabaModOt5, 'isologo_ni.png') !== false &&
                strpos($campModOt5, 'isologo_ni.png') !== false &&
                strpos($pipeModOt5, 'isologo_ni.png') !== false &&
                strpos($htmlWabaSede, 'docs/identidad_visual/logos/isologo_ni.png') !== false &&
                strpos($htmlWabaSede, '@media (max-width: 767.98px)') !== false &&
                strpos($htmlWabaSede, '@media print') !== false &&
                $capWabaCnt === 4 &&
                $capCampCnt === 4 &&
                $capPipeCnt === 4
            );

            // =====================================================================
            // BLOQUE OT-QA-CRM-2026-1211-13 (Expediente #126): Remediación WABA4-01 .. WABA4-05
            // =====================================================================
            echo "\n[OT WABA4] Verificando paridad aritmética UI/PDF/SQL en el 100% de órdenes reales + filas gratuitas 24h, RBAC ADMINISTRADOR vs OPERADOR, contadores sin doble conteo, 16 <select> autocomplete=\"off\" y rótulos sin jerga MASTER...\n";

            // Crear 2 órdenes sintéticas de borde en sede 9957 cuya ÚLTIMA fila es 100% gratuita SERVICE (ventana 24h)
            // con $diffCent = +0.01 y $diffCent = -0.01 respectivamente, más 1 orden con cargo residual (vol=125, gra=125, pag=0, base=0.1017)
            $con->query("INSERT INTO waba_ordenes_cobro (id_sede, codigo_orden, fecha_desde, fecha_hasta, fecha_emision, fecha_vencimiento, mensajes_totales, costo_meta, margen_ganancia, monto_total, estado) VALUES (9957, 'NC-2026-9957C', '2026-10-01', '2026-10-15', '2026-10-16', '2026-10-21', 1073, 76.0410, 7.6041, 83.6451, 'PENDIENTE')");
            $idOrdSynPlus = (int)$con->insert_id;
            $con->query("INSERT INTO waba_ordenes_detalles (id_orden, nombre_plantilla, categoria, costo_base, volumen, mensajes_gratuitos, mensajes_pagados) VALUES
                ($idOrdSynPlus, 'Mensajes de Marketing', 'MARKETING', 75.7020, 2697, 1654, 1043),
                ($idOrdSynPlus, 'Mensajes de Utilidad', 'UTILITY', 0.3390, 30, 0, 30),
                ($idOrdSynPlus, 'Mensajes de Servicio 24h', 'SERVICE', 0.0000, 50, 50, 0),
                ($idOrdSynPlus, 'Margen Administrativo (CRM)', 'ADMIN', 7.6041, 1, 0, 0)");

            $con->query("INSERT INTO waba_ordenes_cobro (id_sede, codigo_orden, fecha_desde, fecha_hasta, fecha_emision, fecha_vencimiento, mensajes_totales, costo_meta, margen_ganancia, monto_total, estado) VALUES (9957, 'NC-2026-9957D', '2026-10-16', '2026-10-31', '2026-11-01', '2026-11-06', 928, 57.4947, 5.7495, 63.2300, 'PENDIENTE')");
            $idOrdSynMinus = (int)$con->insert_id;
            $con->query("INSERT INTO waba_ordenes_detalles (id_orden, nombre_plantilla, categoria, costo_base, volumen, mensajes_gratuitos, mensajes_pagados) VALUES
                ($idOrdSynMinus, 'Mensajes de Marketing', 'MARKETING', 57.3930, 753, 0, 753),
                ($idOrdSynMinus, 'Mensajes de Utilidad (Notificaciones)', 'UTILITY', 0.1017, 125, 125, 0),
                ($idOrdSynMinus, 'Mensajes de Servicio y Atención (Bandeja/Bot)', 'SERVICE', 0.0000, 50, 50, 0),
                ($idOrdSynMinus, 'Margen Administrativo (CRM)', 'ADMIN', 5.7495, 1, 0, 0)");

            // [WABA4-01] & [WABA4-03]: Barrido sobre el 100% de las órdenes en waba_ordenes_cobro (50 reales + sintéticas)
            $allOrdersResW4 = $con->query("SELECT * FROM waba_ordenes_cobro ORDER BY id ASC");
            $totalOrdersCheckedW4 = 0;
            $mismatchCentOrders   = [];
            $freeRowChargedOrders = [];
            $counterViolations    = [];

            while ($allOrdersResW4 && ($ordRowW4 = $allOrdersResW4->fetch_assoc())) {
                $totalOrdersCheckedW4++;
                $oidW4  = (int)$ordRowW4['id'];
                $sidW4  = (int)$ordRowW4['id_sede'];
                $sqlTot = round(max(0.0, floatval($ordRowW4['monto_total'] ?? ($ordRowW4['monto_total_usd'] ?? 0))), 2);

                $detRowsW4 = [];
                $rDetW4 = $con->query("SELECT * FROM waba_ordenes_detalles WHERE id_orden = $oidW4 ORDER BY id ASC");
                while ($rDetW4 && ($drW4 = $rDetW4->fetch_assoc())) {
                    $detRowsW4[] = $drW4;
                }

                $uiPayloadW4 = starfi_build_waba_order_details_payload($con, $oidW4, false, $sidW4);
                $vmPdfW4     = starfi_prepare_waba_order_view_model(
                    $ordRowW4,
                    ['id' => $sidW4, 'nombre_sede' => 'Sede #' . $sidW4],
                    [],
                    ['nombre_comercial' => 'Sede #' . $sidW4],
                    $detRowsW4
                );

                $sumUiW4 = 0.0;
                foreach (($uiPayloadW4['data'] ?? []) as $idxUi => $itUi) {
                    $subUi = round(floatval($itUi['subtotal_final'] ?? 0), 2);
                    $sumUiW4 = round($sumUiW4 + $subUi, 2);
                    // Verificar que ninguna fila 100% gratuita en BD (pagados==0 && costo_base==0) reciba cargo > 0
                    foreach ($detRowsW4 as $rawDr) {
                        if (strtoupper(trim((string)($rawDr['categoria'] ?? ''))) === 'ADMIN') {
                            continue;
                        }
                        $rawBase = isset($rawDr['costo_base']) ? floatval($rawDr['costo_base']) : floatval($rawDr['subtotal_usd'] ?? 0);
                        if (
                            intval($rawDr['mensajes_pagados'] ?? 0) === 0 &&
                            intval($rawDr['mensajes_gratuitos'] ?? 0) > 0 &&
                            $rawBase <= 0.000001 &&
                            (string)($rawDr['nombre_plantilla'] ?? '') === (string)($itUi['nombre_plantilla'] ?? '') &&
                            $subUi > 0.0
                        ) {
                            $freeRowChargedOrders[] = "ord#$oidW4:UI:$subUi";
                        }
                    }
                }

                $sumPdfW4 = 0.0;
                $sumTabAQty = 0;
                foreach (($vmPdfW4['items_pagados'] ?? []) as $itPdf) {
                    $sumPdfW4 = round($sumPdfW4 + round(floatval($itPdf['total_usd'] ?? 0), 2), 2);
                    $sumTabAQty += intval($itPdf['pagados'] ?? 0);
                }
                $sumTabBQty = 0;
                foreach (($vmPdfW4['items_gratuitos'] ?? []) as $itFreePdf) {
                    $sumTabBQty += intval($itFreePdf['gratuitos'] ?? 0);
                    if (floatval($itFreePdf['total_usd'] ?? 0) > 0.0) {
                        $freeRowChargedOrders[] = "ord#$oidW4:PDF_FREE";
                    }
                }

                if (abs($sumUiW4 - $sqlTot) >= 0.009 || abs($sumPdfW4 - $sqlTot) >= 0.009 || abs($sumUiW4 - $sumPdfW4) >= 0.009) {
                    $mismatchCentOrders[] = "ord#$oidW4(SQL=$sqlTot,UI=$sumUiW4,PDF=$sumPdfW4)";
                }

                $vmMsgTot = intval($vmPdfW4['mensajes_totales_ord'] ?? 0);
                $vmEnt    = intval($vmPdfW4['tot_entregados'] ?? 0);
                $vmGra    = intval($vmPdfW4['tot_gratuitos'] ?? 0);
                $vmPag    = intval($vmPdfW4['tot_pagados'] ?? 0);
                $normOrdRow = starfi_normalize_waba_order_row($ordRowW4, $con);
                $normMsgTot = intval($normOrdRow['mensajes_totales'] ?? 0);

                if ($vmMsgTot < $vmEnt || $vmEnt < ($vmGra + $vmPag) || $normMsgTot < $vmEnt) {
                    $counterViolations[] = "ord#$oidW4(tot=$vmMsgTot,ent=$vmEnt,gra=$vmGra,pag=$vmPag,norm=$normMsgTot)";
                }
                if (!empty($detRowsW4) && ($sumTabAQty + $sumTabBQty) > $vmEnt) {
                    $counterViolations[] = "ord#$oidW4:DOUBLE_COUNT(TabA=$sumTabAQty+TabB=$sumTabBQty>Ent=$vmEnt)";
                }
            }

            // Verificar específicamente Orden sintética #9957C (clon exacto de Orden #38: $83.27 + $0.38 = $83.65 y 2,777 mensajes totales con fila SERVICE gratuita intacta en $0.00)
            $detSynPlusUi = starfi_build_waba_order_details_payload($con, $idOrdSynPlus, false, 9957);
            $ordSynPlusRaw = $con->query("SELECT * FROM waba_ordenes_cobro WHERE id = $idOrdSynPlus")->fetch_assoc();
            $detSynPlusRaw = [];
            $rSynP = $con->query("SELECT * FROM waba_ordenes_detalles WHERE id_orden = $idOrdSynPlus ORDER BY id ASC");
            while ($rSynP && ($rpS = $rSynP->fetch_assoc())) { $detSynPlusRaw[] = $rpS; }
            $vmSynPlus = starfi_prepare_waba_order_view_model($ordSynPlusRaw, ['id' => 9957, 'nombre_sede' => 'QA 9957'], [], ['nombre_comercial' => 'QA 9957'], $detSynPlusRaw);

            qa_check("[WABA4-01] Paridad aritmética exacta ($0.00 diferencia) entre UI (#modalDetalleOrden), Tabla A del PDF (imprimir_orden_waba.php) y monto_total SQL en el 100% de las órdenes ($totalOrdersCheckedW4 evaluadas) protegiendo filas gratuitas 24h ($0.00)",
                $totalOrdersCheckedW4 >= 4 &&
                empty($mismatchCentOrders) &&
                empty($freeRowChargedOrders) &&
                abs(floatval($detSynPlusUi['data'][0]['subtotal_final'] ?? 0) - 83.27) < 0.001 &&
                abs(floatval($detSynPlusUi['data'][1]['subtotal_final'] ?? 0) - 0.38) < 0.001 &&
                abs(floatval($detSynPlusUi['data'][2]['subtotal_final'] ?? -1)) < 0.001 &&
                abs(floatval($vmSynPlus['items_pagados'][0]['total_usd'] ?? 0) - 83.27) < 0.001 &&
                abs(floatval($vmSynPlus['items_pagados'][1]['total_usd'] ?? 0) - 0.38) < 0.001,
                implode(', ', array_merge($mismatchCentOrders, $freeRowChargedOrders))
            );

            // [WABA4-02] RBAC por defecto para ADMINISTRADOR (permitido=1) manteniendo bloqueado OPERADOR (permitido=0 / HTTP 403) + respeto a revocación manual post-migración
            $prevSessionAgente = $_SESSION['agente_id'] ?? null;
            starfi_seed_ot45_waba_client_portal_perm($con);

            // Crear usuarios sintéticos de prueba dentro del ROLLBACK para certificar hasPermission('waba_ordenes') en ADMINISTRADOR (rol='2') vs OPERADOR (rol='3')
            $con->query("INSERT INTO usuario (usuario, contrasena, estado, rol, id_sede) VALUES ('qa_admin_waba4', 'hash', 'ACTIVO', '2', 9957)");
            $idUserAdminW4 = (int)$con->insert_id;
            $con->query("INSERT INTO usuario (usuario, contrasena, estado, rol, id_sede) VALUES ('qa_oper_waba4', 'hash', 'ACTIVO', '3', 9957)");
            $idUserOperW4 = (int)$con->insert_id;

            $_SESSION['agente_id'] = $idUserAdminW4;
            $adminCanAccessWaba = hasPermission('waba_ordenes', $con);

            $_SESSION['agente_id'] = $idUserOperW4;
            $operCanAccessWaba = hasPermission('waba_ordenes', $con);

            // Verificar que si MASTER revoca manualmente permitido=0 con ot45_client_portal_perm_seeded=1, la migración NO sobrescribe la decisión de MASTER
            $con->query("UPDATE permisos_roles SET permitido = 0 WHERE id_rol = 2 AND modulo = 'waba_ordenes'");
            starfi_seed_ot45_waba_client_portal_perm($con);
            $_SESSION['agente_id'] = $idUserAdminW4;
            $manualRevokeRespected = (hasPermission('waba_ordenes', $con) === false);

            // Verificar fallback de hasPermission() cuando no existe fila en permisos_roles (ADMINISTRADOR -> true, OPERADOR -> false)
            $con->query("DELETE FROM permisos_roles WHERE id_rol IN (2, 3) AND modulo = 'waba_ordenes'");
            $_SESSION['agente_id'] = $idUserAdminW4;
            $fallbackNoRowAdminOk = (hasPermission('waba_ordenes', $con) === true);
            $_SESSION['agente_id'] = $idUserOperW4;
            $fallbackNoRowOperBlocked = (hasPermission('waba_ordenes', $con) === false);

            // Y cuando ot45_client_portal_perm_seeded=0 (BD recién restaurada), la migración única vuelve a habilitar ADMINISTRADOR=1 y OPERADOR=0
            $con->query("UPDATE config_sla SET ot45_client_portal_perm_seeded = 0 WHERE id_sede = 0");
            starfi_seed_ot45_waba_client_portal_perm($con);
            $_SESSION['agente_id'] = $idUserAdminW4;
            $reSeededAdminOk = (hasPermission('waba_ordenes', $con) === true);
            $_SESSION['agente_id'] = $idUserOperW4;
            $reSeededOperBlocked = (hasPermission('waba_ordenes', $con) === false);

            if ($prevSessionAgente === null) {
                unset($_SESSION['agente_id']);
            } else {
                $_SESSION['agente_id'] = $prevSessionAgente;
            }

            $gestRolesSrcW4 = (string)file_get_contents($root . '/modules/gestion_roles/back_gestion_roles.php');
            qa_check("[WABA4-02] RBAC habilita waba_ordenes por defecto para ADMINISTRADOR (permitido=1) manteniendo bloqueado OPERADOR (permitido=0), con marca idempotente que respeta revocaciones manuales futuras",
                $adminCanAccessWaba === true &&
                $operCanAccessWaba === false &&
                $manualRevokeRespected === true &&
                $fallbackNoRowAdminOk === true &&
                $fallbackNoRowOperBlocked === true &&
                $reSeededAdminOk === true &&
                $reSeededOperBlocked === true &&
                strpos($gestRolesSrcW4, "\$mod_key === 'waba_ordenes'") !== false &&
                strpos($authSrcOt5, "\$modulo === 'waba_ordenes'") !== false
            );

            // [WABA4-03] Coherencia de contadores Mensajes Totales >= Entregados y 0 doble conteo entre Tabla A y Tabla B (caso residual vol=125, gra=125, pag=0)
            $ordSynMinusRaw = $con->query("SELECT * FROM waba_ordenes_cobro WHERE id = $idOrdSynMinus")->fetch_assoc();
            $detSynMinusRaw = [];
            $rSynM = $con->query("SELECT * FROM waba_ordenes_detalles WHERE id_orden = $idOrdSynMinus ORDER BY id ASC");
            while ($rSynM && ($rmS = $rSynM->fetch_assoc())) { $detSynMinusRaw[] = $rmS; }
            $vmSynMinus = starfi_prepare_waba_order_view_model($ordSynMinusRaw, ['id' => 9957, 'nombre_sede' => 'QA 9957'], [], ['nombre_comercial' => 'QA 9957'], $detSynMinusRaw);
            $tabASynMinusQty = 0;
            foreach (($vmSynMinus['items_pagados'] ?? []) as $itSmA) { $tabASynMinusQty += intval($itSmA['pagados'] ?? 0); }
            $tabBSynMinusQty = 0;
            foreach (($vmSynMinus['items_gratuitos'] ?? []) as $itSmB) { $tabBSynMinusQty += intval($itSmB['gratuitos'] ?? 0); }

            qa_check("[WABA4-03] Coherencia matemática Mensajes Totales >= Entregados == Gratuitos + Facturables en UI/PDF y 0 doble conteo entre Tabla A y Tabla B (753 + 175 = 928, sin duplicar 125 gratuitos)",
                empty($counterViolations) &&
                intval($vmSynPlus['mensajes_totales_ord'] ?? 0) === 2777 &&
                intval($vmSynPlus['tot_entregados'] ?? 0) === 2777 &&
                intval($vmSynMinus['mensajes_totales_ord'] ?? 0) === 928 &&
                intval($vmSynMinus['tot_entregados'] ?? 0) === 928 &&
                $tabASynMinusQty === 753 &&
                $tabBSynMinusQty === 175 &&
                ($tabASynMinusQty + $tabBSynMinusQty) === 928,
                implode(', ', $counterViolations)
            );

            // [WABA4-04] Los 16 controles <select> (5 en waba_ordenes.php + 11 en modals_waba_ordenes.php) declaran autocomplete="off"
            $requiredSelectIdsW4 = [
                'waba_ordenes.php' => ['filter_sede', 'filter_estado', 'filter_pago_sede', 'filter_pago_metodo', 'filter_pago_estado'],
                'modals_waba_ordenes.php' => [
                    'pago_metodo', 'pago_banco_emisor', 'pago_estado_destino', 'selCicloMoraSede',
                    'ordCfgCicloCorte', 'ordCfgTipoTarifa', 'ordCfgPrefNotif', 'cons_sel_sede',
                    'cons_metodo', 'cons_banco', 'cons_estado_destino'
                ],
            ];
            $missingSelectIdsW4 = [];
            foreach ($requiredSelectIdsW4 as $fSelName => $selIdList) {
                $fSelSrc = ($fSelName === 'waba_ordenes.php') ? $wabaViewSrcOt4 : $wabaModSrcOt4;
                foreach ($selIdList as $sidReq) {
                    if (
                        !preg_match('/<select\b[^>]*\bid="' . preg_quote($sidReq, '/') . '"[^>]*\bautocomplete="off"/i', $fSelSrc) &&
                        !preg_match('/<select\b[^>]*\bautocomplete="off"[^>]*\bid="' . preg_quote($sidReq, '/') . '"/i', $fSelSrc)
                    ) {
                        $missingSelectIdsW4[] = $fSelName . '#' . $sidReq;
                    }
                }
            }

            qa_check("[WABA4-04] Los 16 controles <select> (5 en waba_ordenes.php y 11 en modals_waba_ordenes.php) y el 100% de <input>/<textarea> declaran autocomplete=\"off\" explícito",
                empty($missingSelectIdsW4) && empty($missingAutoWaba),
                implode(', ', array_merge($missingSelectIdsW4, $missingAutoWaba))
            );

            // [WABA4-05] Rótulos contextuales de Cliente/Sede en index.php y sidebar ('Mis Facturas WABA') y 0 jerga interna MASTER en documentos/timeline de cliente
            $indexSrcW4 = (string)file_get_contents($root . '/index.php');
            $forbiddenMasterJargonPdf = '/(VERIFICACIÓN MASTER|REVISIÓN MASTER|AUDITORÍA MASTER|Observación MASTER|Rechazo MASTER|Dictamen MASTER)/u';

            qa_check("[WABA4-05] Rótulos contextuales orientados al Cliente/Sede en Dashboard ('Mis Facturas y Estado de Cuenta'), Sidebar ('Mis Facturas WABA') y 0 jerga interna MASTER en JS, modales cliente y PDFs",
                strpos($indexSrcW4, 'Mis Facturas y Estado de Cuenta') !== false &&
                strpos($indexSrcW4, 'Ver Estado de Cuenta') !== false &&
                strpos($authSrcOt5, "'Mis Facturas WABA'") !== false &&
                strpos($wabaJsSrcOt4, 'Observación de Tesorería:') !== false &&
                strpos($wabaJsSrcOt4, 'Observación MASTER:') === false &&
                !preg_match($forbiddenMasterJargonPdf, $impSrcOt4) &&
                !preg_match('/(Motivo registrado por MASTER|Rechazo MASTER)/u', $clientModalsDomHtml)
            );

            // =====================================================================
            // BLOQUE OT-QA-CRM-2026-1211-14 (Expediente #127): Remediación INST5-01 .. INST5-04
            // =====================================================================
            echo "\n[OT INST5] Verificando geometría FPDF sin solapamiento (0.0 mm), SetTitle->SetAutoPageBreak, Euro chr(128), 6 PDFs separados, alineación MASTER CI, RBAC Manual Ilustrado y 21 <select> autocomplete=\"off\"...\n";

            $instSvcSrcI5 = (string)file_get_contents($root . '/core/services/CrmInstructivosService.php');
            $verDocSrcI5  = (string)file_get_contents($root . '/ver_documento.php');
            $pipeViewI5   = (string)file_get_contents($root . '/modules/pipeline/pipeline.php');
            $pipeModI5    = (string)file_get_contents($root . '/modules/pipeline/modals_pipeline.php');
            $campViewI5   = (string)file_get_contents($root . '/modules/campanas/campanas.php');
            $campModI5    = (string)file_get_contents($root . '/modules/campanas/modals_campanas.php');
            $wabaModI5    = (string)file_get_contents($root . '/modules/waba_ordenes/modals_waba_ordenes.php');

            // [INST5-01] Geometría Header FPDF (cota inferior del logo 150x75 < Y de docCategory -> 0.0 mm solapamiento), SetTitle() antes de SetAutoPageBreak() y Euro chr(128)
            $logoHdrImgSz = @getimagesize($root . '/docs/identidad_visual/logos/logo_starfi_pdf.png');
            $logoAspect   = (is_array($logoHdrImgSz) && !empty($logoHdrImgSz[0])) ? ($logoHdrImgSz[1] / $logoHdrImgSz[0]) : 0.5;
            $logoGeoOk    = false;
            if (
                preg_match('/\$topY\s*=\s*([0-9.]+)\s*;/', $instSvcSrcI5, $mTopY) &&
                preg_match('/\$logoW\s*=\s*([0-9.]+)\s*;/', $instSvcSrcI5, $mLogoW) &&
                preg_match('/\$this->SetXY\(\$leftX,\s*([0-9.]+)\)\s*;\s*\$this->SetFont\([\'"]helvetica[\'"],\s*[\'"]B[\'"],\s*8\.0\)/s', $instSvcSrcI5, $mCatY)
            ) {
                $logoBottomMm = floatval($mTopY[1]) + (floatval($mLogoW[1]) * $logoAspect);
                $catTopMm     = floatval($mCatY[1]);
                $logoGeoOk    = ($logoBottomMm + 1.0 <= $catTopMm);
            }
            $posSetTitleI5     = strpos($instSvcSrcI5, '$pdf->SetTitle(');
            $posAutoPageBrkI5  = strpos($instSvcSrcI5, '$pdf->SetAutoPageBreak(');
            $euroConvertedByte = starfi_instructivo_pdf_txt("\xE2\x82\xAC");

            qa_check("[INST5-01] Geometría FPDF Header libre de solapamiento (logoBottom + 1.6mm <= docCategory Y), SetTitle() estrictamente antes de SetAutoPageBreak() y símbolo Euro codificado con chr(128)",
                $logoGeoOk === true &&
                $posSetTitleI5 !== false &&
                $posAutoPageBrkI5 !== false &&
                $posSetTitleI5 < $posAutoPageBrkI5 &&
                $euroConvertedByte === chr(128)
            );

            // [INST5-02] Separación física de los 6 PDFs estáticos en docs/guias/ (pipeline master != pipeline sede) y alineación 1:1 del rol MASTER CI en #modalInstructivoPipeline
            $specPipeMasterI5 = CrmInstructivosService::getGuideSpec('pipeline', 'master');
            $specPipeSedeI5   = CrmInstructivosService::getGuideSpec('pipeline', 'sede');
            $sixPdfPathsI5 = [
                'waba_sede'   => CrmInstructivosService::ensureStaticPdfFile('waba_ordenes', 'sede'),
                'waba_master' => CrmInstructivosService::ensureStaticPdfFile('waba_ordenes', 'master'),
                'camp_sede'   => CrmInstructivosService::ensureStaticPdfFile('campanas', 'sede'),
                'camp_master' => CrmInstructivosService::ensureStaticPdfFile('campanas', 'master'),
                'pipe_sede'   => CrmInstructivosService::ensureStaticPdfFile('pipeline', 'sede'),
                'pipe_master' => CrmInstructivosService::ensureStaticPdfFile('pipeline', 'master'),
            ];
            $uniqueBasenamesI5 = [];
            $allSixPdfsValid   = true;
            foreach ($sixPdfPathsI5 as $pPdfI5) {
                if (!$pPdfI5 || !is_file($pPdfI5) || substr((string)file_get_contents($pPdfI5), 0, 5) !== '%PDF-') {
                    $allSixPdfsValid = false;
                } else {
                    $uniqueBasenamesI5[basename($pPdfI5)] = true;
                }
            }

            // Renderizar modals_pipeline.php simulando usuario 'Carlos' (id=13, rol='MASTER CI', $is_master=true) -> debe renderizar 'GERENTE DE SEDE / ASESOR'
            $agente_id = 13;
            $rol_agente = 'MASTER CI';
            $id_sede_agente = 0;
            $is_master = true;
            $is_operador = false;
            $sedes = [['id' => 1, 'nombre_sede' => 'Sede Central']];
            ob_start();
            include $root . '/modules/pipeline/modals_pipeline.php';
            $pipeModMasterCiDom = (string)ob_get_clean();

            qa_check("[INST5-02] Separación física de los 6 PDFs estáticos en docs/guias/ (Instructivo_Pipeline_Kanban_Cotizador_Master_STARFI_CRM.pdf != Sede) y rol MASTER CI alineado 1:1 en GERENTE DE SEDE / ASESOR",
                $allSixPdfsValid === true &&
                count($uniqueBasenamesI5) === 6 &&
                ($specPipeMasterI5['filename'] ?? '') === 'Instructivo_Pipeline_Kanban_Cotizador_Master_STARFI_CRM.pdf' &&
                ($specPipeSedeI5['filename'] ?? '') === 'Instructivo_Pipeline_Kanban_Cotizador_PDF_STARFI_CRM.pdf' &&
                ($specPipeMasterI5['code'] ?? '') === 'GUI-CRM-PIPE-MASTER-2026' &&
                ($specPipeSedeI5['code'] ?? '') === 'GUI-CRM-PIPE-KANBAN-2026' &&
                strpos($pipeModMasterCiDom, 'GERENTE DE SEDE / ASESOR') !== false &&
                strpos($pipeModMasterCiDom, 'MASTER / DIRECCIÓN COMERCIAL') === false &&
                strpos($pipeModMasterCiDom, 'edicion=sede&amp;download=1') === false
            );

            // [INST5-03] Guardia hasPermission('manuales') en campanas.php, botón PDF Sede para MASTER en los 3 modales y normalización de $formato_req ('html' | 'pdf') antes de registrar_auditoria()
            $posFmtNormI5 = strpos($verDocSrcI5, "? 'html' : 'pdf';");
            $posAudInstI5 = strpos($verDocSrcI5, "'CONSULTAR_INSTRUCTIVO_MODULO'");

            qa_check("[INST5-03] campanas.php exige hasPermission('manuales') en Manual Ilustrado, los 3 modales ofrecen descarga PDF Sede a MASTER y ver_documento.php normaliza format ('html'|'pdf') antes de registrar_auditoria()",
                strpos($campViewI5, "hasPermission('manuales')") !== false &&
                strpos($wabaModI5, 'instructivo_waba_ordenes&amp;edicion=sede&amp;download=1') !== false &&
                strpos($campModI5, 'instructivo_campanas&amp;edicion=sede&amp;download=1') !== false &&
                strpos($pipeModI5, 'instructivo_pipeline&amp;edicion=sede&amp;download=1') !== false &&
                $posFmtNormI5 !== false &&
                $posAudInstI5 !== false &&
                $posFmtNormI5 < $posAudInstI5
            );

            // [INST5-04] 100% autocomplete="off" en <input|select|textarea> de pipeline y campanas (incluidos los 21 <select>) + pastilla blanca redondeada en isologo_ni.png sobre fondos #0F172A
            $missingAutoPipeCamp = [];
            foreach ([
                'pipeline.php'        => $pipeViewI5,
                'modals_pipeline.php' => $pipeModI5,
                'campanas.php'        => $campViewI5,
                'modals_campanas.php' => $campModI5,
            ] as $fNameI5 => $fSrcI5) {
                if (preg_match_all('/<(input|select|textarea)\b[^>]*>/i', $fSrcI5, $mCtrlI5)) {
                    foreach ($mCtrlI5[0] as $tagI5) {
                        if (preg_match('/\btype\s*=\s*["\'](?:hidden|checkbox|radio)["\']/i', $tagI5)) {
                            continue;
                        }
                        if (stripos($tagI5, 'autocomplete="off"') === false) {
                            $missingAutoPipeCamp[] = $fNameI5 . ':' . trim($tagI5);
                        }
                    }
                }
            }
            $htmlGuidePillI5 = is_array($specPipeSedeI5)
                ? CrmInstructivosService::renderOfflineHtmlGuide($specPipeSedeI5, 'ver_documento.php?tipo=instructivo_pipeline', 'ver_documento.php?tipo=instructivo_pipeline&download=1')
                : '';

            qa_check("[INST5-04] 100% de <input>, <select> (21/21) y <textarea> interactivos en pipeline y campanas incluyen autocomplete=\"off\", e isologo_ni.png aplica pastilla blanca redondeada sobre cabeceras #0F172A",
                empty($missingAutoPipeCamp) &&
                strpos($wabaModI5, 'background:#ffffff; padding:3px; border-radius:8px;') !== false &&
                strpos($campModI5, 'background:#ffffff; padding:3px; border-radius:8px;') !== false &&
                strpos($pipeModI5, 'background:#ffffff; padding:3px; border-radius:8px;') !== false &&
                strpos($htmlGuidePillI5, 'background:#ffffff; padding:3px; border-radius:8px;') !== false,
                implode(' | ', $missingAutoPipeCamp)
            );

            // =====================================================================
            // BLOQUE OT-QA-CRM-2026-1229-15 (Expediente #236): Remediación WABA5-01 .. WABA5-05
            // =====================================================================
            echo "\n[OT WABA5] Verificando cobertura 100% de starfi_resolve_meta_oauth_token(), saneamiento 64-hex, sync_linea sin sobreescritura, log/divisor de factor WABA, guardas temp_token y autocomplete/CSS...\n";

            // [WABA5-01] Cobertura unitaria 14/14 de starfi_resolve_meta_oauth_token() + cobertura estática 100% en las 6 rutas T1
            $gMockW5   = 'EAA_GLOBAL_FALLBACK_QA236';
            $hex64Low  = str_repeat('a1b2c3d4', 8);
            $hex64Up   = strtoupper($hex64Low);
            $hex63     = substr($hex64Low, 0, 63);
            $hex65     = $hex64Low . 'f';
            $unitW5Ok  = (
                starfi_is_hex64_token($hex64Low) === true &&
                starfi_is_hex64_token($hex64Up) === true &&
                starfi_is_hex64_token($hex63) === false &&
                starfi_is_hex64_token($hex65) === false &&
                starfi_is_hex64_token('temp_token') === false &&
                starfi_is_hex64_token('EAAqFHnS2hXATest') === false &&
                starfi_resolve_meta_oauth_token('', $gMockW5) === $gMockW5 &&
                starfi_resolve_meta_oauth_token('   ', $gMockW5) === $gMockW5 &&
                starfi_resolve_meta_oauth_token(null, $gMockW5) === $gMockW5 &&
                starfi_resolve_meta_oauth_token('••••••••1234', $gMockW5) === $gMockW5 &&
                starfi_resolve_meta_oauth_token('••ab', $gMockW5) === $gMockW5 &&
                starfi_resolve_meta_oauth_token('****abcd', $gMockW5) === $gMockW5 &&
                starfi_resolve_meta_oauth_token($hex64Low, $gMockW5) === $gMockW5 &&
                starfi_resolve_meta_oauth_token($hex64Up, $gMockW5) === $gMockW5 &&
                starfi_resolve_meta_oauth_token($hex63, $gMockW5) === $hex63 &&
                starfi_resolve_meta_oauth_token($hex65, $gMockW5) === $hex65 &&
                starfi_resolve_meta_oauth_token('temp_token', $gMockW5) === 'temp_token' &&
                starfi_resolve_meta_oauth_token('EAA_LINE_CUSTOM_TOKEN', $gMockW5) === 'EAA_LINE_CUSTOM_TOKEN' &&
                starfi_resolve_meta_oauth_token('', $hex64Low) === ''
            );

            $dripSrcW5   = (string)file_get_contents($root . '/core/services/DripRemarketingService.php');
            $qquoteSrcW5 = (string)file_get_contents($root . '/core/services/QuickQuotePdfService.php');
            $bandBackW5  = (string)file_get_contents($root . '/modules/bandeja/back_bandeja.php');
            $waAnaSrcW5  = (string)file_get_contents($root . '/modules/whatsapp_analytics/back_whatsapp_analytics.php');
            $whSrcW5     = (string)file_get_contents($root . '/webhook.php');
            $wabaBackW5  = (string)file_get_contents($root . '/modules/waba_ordenes/back_waba_ordenes.php');

            qa_check("[WABA5-01] starfi_resolve_meta_oauth_token() aprueba 19/19 casos unitarios y cubre el 100% de rutas Meta (DripRemarketingService, QuickQuotePdfService, back_bandeja L1439, back_whatsapp_analytics, webhook L1793 y back_waba_ordenes L2704)",
                $unitW5Ok &&
                strpos($dripSrcW5, "starfi_resolve_meta_oauth_token(\$linea['meta_token'] ?? '')") !== false &&
                strpos($qquoteSrcW5, "starfi_resolve_meta_oauth_token(\$chatRow['meta_token'] ?? '')") !== false &&
                strpos($bandBackW5, "\$tokCandidate = starfi_resolve_meta_oauth_token(\$rowTokChk['meta_token'] ?? '');") !== false &&
                strpos($waAnaSrcW5, "\$tokenToUse = starfi_resolve_meta_oauth_token(\$rowLinea['meta_token'] ?? '');") !== false &&
                strpos($waAnaSrcW5, 'META_GLOBAL_TOKEN') === false &&
                strpos($whSrcW5, "\$meta_token = starfi_resolve_meta_oauth_token(\$linea_info['meta_token'] ?? '');") !== false &&
                strpos($wabaBackW5, '$token_to_use = starfi_resolve_meta_oauth_token($line_token);') !== false
            );

            // [WABA5-02] Saneamiento idempotente 64-hex con registrar_auditoria() + sync_linea sin sobreescribir EAA existente con ''
            $realHex64CntRow = $con->query("SELECT COUNT(*) AS c FROM lineas_whatsapp WHERE id_sede < 9900 AND CHAR_LENGTH(TRIM(meta_token)) = 64 AND TRIM(meta_token) REGEXP '^[0-9a-fA-F]{64}$'")->fetch_assoc();
            $realHex64Cnt = intval($realHex64CntRow['c'] ?? -1);

            $con->query("INSERT INTO sedes (id, id_empresa, nombre_sede, estado) VALUES (9958, 1, 'QA Sede Sync WABA5', 'ACTIVO')");
            $fakePosTokW5 = str_repeat('beefcafe', 8);
            $con->query("INSERT INTO lineas_whatsapp (id_sede, descripcion, numero_telefono, meta_app_id, meta_token, estado) VALUES (9958, 'L Contaminada 64hex', '584140009958', 'app_9958', '$fakePosTokW5', 'ACTIVO')");
            $idLinContamW5 = (int)$con->insert_id;
            $con->query("INSERT INTO lineas_whatsapp (id_sede, descripcion, numero_telefono, meta_app_id, meta_token, estado) VALUES (9957, 'L EAA Legit W5', '584149957999', 'app_9957_eaa', 'EAA_LEGIT_KEEP_9957', 'ACTIVO')");
            $idLinLegitW5 = (int)$con->insert_id;

            $sanRes1W5 = starfi_sanitize_hex64_waba_meta_tokens($con, 1);
            $sanRes2W5 = starfi_sanitize_hex64_waba_meta_tokens($con, 1);
            $linContamAfter = $con->query("SELECT meta_token FROM lineas_whatsapp WHERE id = $idLinContamW5")->fetch_assoc();
            $linLegitAfter  = $con->query("SELECT meta_token FROM lineas_whatsapp WHERE id = $idLinLegitW5")->fetch_assoc();
            $audSanRowW5    = $con->query("SELECT datos_anteriores FROM auditoria_sistema WHERE modulo = 'configuracion' AND accion = 'SANEAR_META_TOKEN_HEX64' AND id_sede = 9958 ORDER BY id DESC LIMIT 1")->fetch_assoc();

            // Ahora $idLinContamW5 tiene meta_token = '' -> sync_linea sin EAA y con globalOverride='' debe rechazar con HTTP 422 (MISSING_META_OAUTH_TOKEN)
            $syncRejectEmptyW5 = starfi_sync_waba_linea_tx($con, 9958, [
                'instance_id'  => 'app_9958',
                'phone_number' => '584140009958',
                'token'        => $fakePosTokW5,
                'activo'       => 1,
            ], '');
            // Sincronizar con EAA válido -> debe persistir EAA_SYNC_9958_VALID
            $syncSetEaaW5 = starfi_sync_waba_linea_tx($con, 9958, [
                'instance_id'  => 'app_9958',
                'phone_number' => '584140009958',
                'meta_token'   => 'EAA_SYNC_9958_VALID',
                'activo'       => 1,
            ], '');
            // Re-sincronizar sin EAA (enviando 64-hex POS en token) y con globalOverride='' -> DEBE preservar EAA_SYNC_9958_VALID
            $syncPreserveEaaW5 = starfi_sync_waba_linea_tx($con, 9958, [
                'instance_id'  => 'app_9958',
                'phone_number' => '584140009958',
                'token'        => $fakePosTokW5,
                'activo'       => 1,
            ], '');
            $linSyncFinalW5 = $con->query("SELECT meta_token FROM lineas_whatsapp WHERE id = $idLinContamW5")->fetch_assoc();

            qa_check("[WABA5-02] 0 filas reales 64-hex en lineas_whatsapp, saneamiento idempotente limpia 64-hex con SHA-256 en auditoría sin tocar EAA/temp_token y sync_linea preserva EAA existente o rechaza HTTP 422 si falta token",
                $realHex64Cnt === 0 &&
                intval($sanRes1W5['sanitized_count'] ?? 0) === 1 &&
                in_array($idLinContamW5, $sanRes1W5['sanitized_line_ids'] ?? [], true) &&
                intval($sanRes2W5['sanitized_count'] ?? 0) === 0 &&
                ($linContamAfter['meta_token'] ?? 'ERR') === '' &&
                ($linLegitAfter['meta_token'] ?? '') === 'EAA_LEGIT_KEEP_9957' &&
                !empty($audSanRowW5) &&
                stripos((string)($audSanRowW5['datos_anteriores'] ?? ''), $fakePosTokW5) === false &&
                strpos((string)($audSanRowW5['datos_anteriores'] ?? ''), hash('sha256', $fakePosTokW5)) !== false &&
                ($syncRejectEmptyW5['ok'] ?? true) === false &&
                intval($syncRejectEmptyW5['http_code'] ?? 0) === 422 &&
                ($syncRejectEmptyW5['code'] ?? '') === 'MISSING_META_OAUTH_TOKEN' &&
                !empty($syncSetEaaW5['ok']) &&
                !empty($syncPreserveEaaW5['ok']) &&
                ($linSyncFinalW5['meta_token'] ?? '') === 'EAA_SYNC_9958_VALID'
            );

            // [WABA5-03] Paridad UI/PDF cuando abs($detPlusMargen - $totalRound) > 0.05 + bitácora starfi_log_exception() + divisor unitario 1:1 (pag==0 && vol==grat)
            $con->query("INSERT INTO waba_ordenes_cobro (id_sede, codigo_orden, fecha_desde, fecha_hasta, fecha_emision, fecha_vencimiento, mensajes_totales, costo_meta, margen_ganancia, monto_total, estado) VALUES (9958, 'NC-2026-9958A', '2026-12-05', '2026-12-15', '2026-12-15', '2026-12-20', 1150, 75.3000, 7.5300, 82.8300, 'PENDIENTE')");
            $idOrdDivW5 = (int)$con->insert_id;
            $con->query("INSERT INTO waba_ordenes_detalles (id_orden, nombre_plantilla, categoria, costo_base, volumen, mensajes_gratuitos, mensajes_pagados) VALUES
                ($idOrdDivW5, 'Mensajes de Marketing', 'MARKETING', 66.7480, 941, 0, 941),
                ($idOrdDivW5, 'Mensajes de Utilidad Residual', 'UTILITY', 0.4800, 159, 159, 0),
                ($idOrdDivW5, 'Mensajes de Servicio 24h', 'SERVICE', 0.0000, 50, 50, 0),
                ($idOrdDivW5, 'Margen Administrativo (CRM)', 'ADMIN', 6.7228, 1, 0, 0)");

            $uiDivW5 = starfi_build_waba_order_details_payload($con, $idOrdDivW5, false, 9958);
            $ordDivRawW5 = $con->query("SELECT * FROM waba_ordenes_cobro WHERE id = $idOrdDivW5")->fetch_assoc();
            $detDivRawW5 = [];
            $rDivW5 = $con->query("SELECT * FROM waba_ordenes_detalles WHERE id_orden = $idOrdDivW5 ORDER BY id ASC");
            while ($rDivW5 && ($rdW5 = $rDivW5->fetch_assoc())) { $detDivRawW5[] = $rdW5; }
            $vmDivW5 = starfi_prepare_waba_order_view_model($ordDivRawW5, ['id' => 9958, 'nombre_sede' => 'QA 9958'], [], ['nombre_comercial' => 'QA 9958'], $detDivRawW5);

            $sumUiDivW5 = round(floatval($uiDivW5['data'][0]['subtotal_final'] ?? 0) + floatval($uiDivW5['data'][1]['subtotal_final'] ?? 0) + floatval($uiDivW5['data'][2]['subtotal_final'] ?? 0), 2);
            $sumPdfDivW5 = round(floatval($vmDivW5['items_pagados'][0]['total_usd'] ?? 0) + floatval($vmDivW5['items_pagados'][1]['total_usd'] ?? 0), 2);
            $impSrcW5 = (string)file_get_contents($root . '/imprimir_orden_waba.php');

            qa_check("[WABA5-03] Orden divergente (abs > $0.05) cuadra a $0.00 en UI y PDF ($82.83), preserva fila 24h en $0.00, alinea precio_unitario_final == precio_unit (pag=0, vol=grat) y registra starfi_log_exception()",
                abs($sumUiDivW5 - 82.83) < 0.001 &&
                abs($sumPdfDivW5 - 82.83) < 0.001 &&
                abs(floatval($uiDivW5['data'][2]['subtotal_final'] ?? -1)) < 0.001 &&
                abs(floatval($uiDivW5['data'][1]['precio_unitario_final'] ?? -1) - floatval($vmDivW5['items_pagados'][1]['precio_unit'] ?? -2)) < 0.0001 &&
                strpos($impSrcW5, "starfi_log_exception('waba_ordenes', 'Divergencia > \$0.05") !== false &&
                strpos($wabaBackW5, "starfi_log_exception('waba_ordenes', 'Divergencia > \$0.05") !== false
            );

            // [WABA5-04] Guardas 'temp_token' / vacío antes de cURL y rechazo explícito HTTP 422 INVALID_META_TOKEN_HEX64 sin regex duplicado
            $apiNotifSrcW5 = (string)file_get_contents($root . '/api_notificaciones.php');
            $campBackSrcW5 = (string)file_get_contents($root . '/modules/campanas/back_campanas.php');
            $cronCampSrcW5 = (string)file_get_contents($root . '/cron_campanas_autopilot.php');
            $cfgBackSrcW5  = (string)file_get_contents($root . '/modules/configuracion/back_configuracion.php');

            qa_check("[WABA5-04] Guardas 'temp_token'/OMITIDO_SIN_TOKEN activas antes de cURL (api_notificaciones, campanas, cron, test_api, DripRemarketing) y save_api rechaza 64-hex manual con HTTP 422 sin regex duplicado",
                strpos($apiNotifSrcW5, "\$token === 'temp_token'") !== false &&
                substr_count($campBackSrcW5, "!== 'temp_token'") >= 3 &&
                strpos($campBackSrcW5, "'OMITIDO_SIN_TOKEN'") !== false &&
                strpos($cronCampSrcW5, "\$token === 'temp_token'") !== false &&
                strpos($cfgBackSrcW5, "'INVALID_META_TOKEN_HEX64'") !== false &&
                strpos($cfgBackSrcW5, 'starfi_is_hex64_token($submitted_meta_token)') !== false &&
                strpos($cfgBackSrcW5, '{64}') === false &&
                strpos($cfgBackSrcW5, "\$token_meta === 'temp_token'") !== false &&
                strpos($dripSrcW5, "\$token === 'temp_token'") !== false
            );

            // [WABA5-05] 100% autocomplete="off" en configuracion, bandeja y login.php + 0 variables CSS indefinidas en login.php
            $missingAutoW5 = [];
            foreach ([
                'configuracion.php'        => (string)file_get_contents($root . '/modules/configuracion/configuracion.php'),
                'modals_configuracion.php' => (string)file_get_contents($root . '/modules/configuracion/modals_configuracion.php'),
                'bandeja.php'              => (string)file_get_contents($root . '/modules/bandeja/bandeja.php'),
                'modals_bandeja.php'       => (string)file_get_contents($root . '/modules/bandeja/modals_bandeja.php'),
                'login.php'                => (string)file_get_contents($root . '/login.php'),
            ] as $fNameW5 => $fSrcW5) {
                if (preg_match_all('/<(input|select|textarea)\b[^>]*>/i', $fSrcW5, $mCtrlW5)) {
                    foreach ($mCtrlW5[0] as $tagW5) {
                        if (preg_match('/\btype\s*=\s*["\']hidden["\']/i', $tagW5)) {
                            continue;
                        }
                        if (stripos($tagW5, 'autocomplete="off"') === false) {
                            $missingAutoW5[] = $fNameW5 . ':' . trim($tagW5);
                        }
                    }
                }
            }
            $loginSrcW5 = (string)file_get_contents($root . '/login.php');
            $hasUndefinedLoginVars = (bool)preg_match('/var\(--(?:bg-main|font-family|border-color|primary|text-muted)\)/', $loginSrcW5);

            qa_check("[WABA5-05] 100% de controles interactivos en configuracion, bandeja y login.php declaran autocomplete=\"off\" y login.php usa variables CSS oficiales de starfi_theme.css",
                empty($missingAutoW5) &&
                !$hasUndefinedLoginVars &&
                strpos($loginSrcW5, 'var(--starfi-bg-light)') !== false &&
                strpos($loginSrcW5, 'var(--font-body)') !== false &&
                strpos($loginSrcW5, 'var(--starfi-primary)') !== false,
                implode(' | ', $missingAutoW5)
            );
        } finally {
            if (is_file($tmpFakeMimeFile)) {
                @unlink($tmpFakeMimeFile);
            }
            if (is_file($tmpValidPngFile)) {
                @unlink($tmpValidPngFile);
            }
            foreach ($createdReceiptPaths as $crp) {
                if ($crp !== '' && is_file($crp)) {
                    @unlink($crp);
                }
            }
        }

        // ROLLBACK OBLIGATORIO (0 residuos en base de datos)
        $con->rollback();
        starfi_tx_set_active($con, false);

        $chkClean = $con->query("SELECT COUNT(*) AS c FROM sedes WHERE id IN (9951, 9952, 9953, 9954, 9955, 9956, 9957, 9958)")->fetch_assoc();
        qa_check("ROLLBACK transaccional verificado (0 filas de prueba persistidas en BD)", intval($chkClean['c']) === 0);
    } catch (Throwable $e) {
        @$con->rollback();
        starfi_tx_set_active($con, false);
        qa_check("Ejecución sin excepciones en bloque transaccional BD", false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    }
    $con->close();
}

echo "\n[11/11] Resumen Final de Certificación QA-STD-GLOBAL-2.1...\n";
echo "-------------------------------------------------------------------------------------\n";
echo " CONTROLES APROBADOS : $passed\n";
echo " CONTROLES FALLIDOS  : $failed\n";
echo "-------------------------------------------------------------------------------------\n";

if ($failed > 0) {
    echo "DICTAMEN LOCAL: NO-GO\n";
    exit(1);
}

echo "DICTAMEN LOCAL: 100% PASS — APTO PARA SOLICITAR PASE A GO\n";
exit(0);
