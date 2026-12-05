<?php
/**
 * modules/manuales/back_manuales.php
 * Controlador Backend Canónico — Módulo de Manuales de Uso por Rol | STARFI CRM
 * Cumple QA-STD-GLOBAL-2.1: RBAC estricto ('manuales'), bloqueo HTTP 403 ante escalamiento a edición MASTER,
 * try/catch con registro en modules/manuales/logs_manuales.log (CHK-ARC-06), JSON puro y trazabilidad de auditoría.
 */

@ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/audit.php';
require_once __DIR__ . '/../../core/crm_sprint2_helper.php';

function starfi_log_manuales_error(string $msg, array $ctx = []): void {
    $line = '[' . date('Y-m-d H:i:s') . '] [manuales] ' . $msg;
    if (!empty($ctx)) {
        $line .= ' | ' . json_encode($ctx, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    @error_log($line . PHP_EOL, 3, __DIR__ . '/logs_manuales.log');
    if (function_exists('starfi_log_exception')) {
        starfi_log_exception('manuales', $msg, $ctx);
    }
}

try {
    requireAuth();
    requirePermission('manuales');

    $agente = getAgenteInfo();
    $id_agente = intval($agente['id'] ?? 0);
    $id_sede_agente = isset($agente['id_sede']) ? intval($agente['id_sede']) : null;
    $rol_agente = strtoupper(trim((string)($agente['rol'] ?? '')));
    $es_master = ($id_agente === 1 || $rol_agente === 'MASTER');

    if (!$es_master && $rol_agente !== 'ADMINISTRADOR' && $rol_agente !== 'ADMIN') {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'status'  => 'error',
            'message' => 'Su rol actual no posee autorización para consultar este manual.'
        ]);
        exit;
    }

    $action = trim((string)($_REQUEST['action'] ?? 'catalog'));
    $edicion_req = strtolower(trim((string)($_REQUEST['edicion'] ?? ($_REQUEST['audiencia'] ?? ''))));
    $con = getDbConnection('core');

    // Bloqueo estricto HTTP 403 ante intento de escalamiento de un no-MASTER a la edición MASTER
    if (!$es_master && $edicion_req === 'master') {
        if ($con) {
            registrar_auditoria(
                'manuales',
                'DENEGAR_ACCESO_MANUAL_MASTER',
                "Intento bloqueado (HTTP 403) de consulta de edición MASTER desde rol {$rol_agente}",
                null,
                ['accion' => $action, 'edicion_solicitada' => $edicion_req, 'rol_usuario' => $rol_agente],
                $con,
                $id_agente,
                $id_sede_agente
            );
        }
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'status'  => 'error',
            'message' => 'Acceso denegado: la edición MASTER está restringida exclusivamente al rol MASTER.'
        ]);
        exit;
    }

    switch ($action) {
        case 'catalog':
            $items = [];
            if ($es_master) {
                $items[] = [
                    'edicion'      => 'master',
                    'titulo'       => 'Manual de Difusión Masiva — Rol MASTER (Gobierno Multi-Sede)',
                    'url_inline'   => '../../ver_documento.php?tipo=manual_campanas&edicion=master',
                    'url_download' => '../../ver_documento.php?tipo=manual_campanas&edicion=master&download=1'
                ];
            }
            $items[] = [
                'edicion'      => 'administrador',
                'titulo'       => 'Manual de Difusión Masiva — Rol ADMINISTRADOR (Gestión de Sede)',
                'url_inline'   => '../../ver_documento.php?tipo=manual_campanas&edicion=administrador',
                'url_download' => '../../ver_documento.php?tipo=manual_campanas&edicion=administrador&download=1'
            ];

            echo json_encode([
                'success'   => true,
                'es_master' => $es_master,
                'rol'       => $rol_agente,
                'items'     => $items
            ]);
            exit;

        case 'registrar_apertura':
            $edicion_solicitada = $edicion_req !== '' ? $edicion_req : 'administrador';
            $edicion_efectiva = ($es_master && $edicion_solicitada === 'master') ? 'MASTER' : 'ADMINISTRADOR';

            if ($con) {
                registrar_auditoria(
                    'manuales',
                    'CONSULTAR_MANUAL_PDF',
                    "Consulta del Manual PDF de Difusión Masiva (Edición {$edicion_efectiva})",
                    null,
                    ['edicion' => $edicion_efectiva, 'rol_usuario' => $rol_agente],
                    $con,
                    $id_agente,
                    $id_sede_agente
                );
            }

            echo json_encode([
                'success' => true,
                'edicion' => strtolower($edicion_efectiva)
            ]);
            exit;

        default:
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'status'  => 'error',
                'message' => 'Acción no reconocida en el módulo de manuales.'
            ]);
            exit;
    }
} catch (Throwable $e) {
    starfi_log_manuales_error('Excepción no controlada en back_manuales.php: ' . $e->getMessage(), [
        'file' => basename($e->getFile()),
        'line' => $e->getLine(),
    ]);
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'status'  => 'error',
        'message' => 'Ocurrió un error interno al procesar la solicitud del manual.'
    ]);
    exit;
}
