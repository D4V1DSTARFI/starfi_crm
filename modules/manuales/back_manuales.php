<?php
/**
 * modules/manuales/back_manuales.php
 * Controlador Backend Canónico — Módulo de Manuales de Uso por Rol | STARFI CRM
 * Cumple QA-STD-GLOBAL-2.1: RBAC estricto ('manuales'), JSON puro, display_errors=0 y trazabilidad de auditoría.
 */

@ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../core/auth.php';
require_once __DIR__ . '/../../core/audit.php';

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
        'message' => 'Su rol actual no posee autorización para consultar este manual.'
    ]);
    exit;
}

$action = trim((string)($_REQUEST['action'] ?? 'catalog'));
$con = getDbConnection('core');

switch ($action) {
    case 'catalog':
        $items = [];
        if ($es_master) {
            $items[] = [
                'edicion' => 'master',
                'titulo' => 'Manual de Difusión Masiva — Rol MASTER (Gobierno Multi-Sede)',
                'url_inline' => '../../ver_documento.php?tipo=manual_campanas&edicion=master',
                'url_download' => '../../ver_documento.php?tipo=manual_campanas&edicion=master&download=1'
            ];
        }
        $items[] = [
            'edicion' => 'administrador',
            'titulo' => 'Manual de Difusión Masiva — Rol ADMINISTRADOR (Gestión de Sede)',
            'url_inline' => '../../ver_documento.php?tipo=manual_campanas&edicion=administrador',
            'url_download' => '../../ver_documento.php?tipo=manual_campanas&edicion=administrador&download=1'
        ];

        echo json_encode([
            'success' => true,
            'es_master' => $es_master,
            'rol' => $rol_agente,
            'items' => $items
        ]);
        exit;

    case 'registrar_apertura':
        $edicion_solicitada = strtolower(trim((string)($_POST['edicion'] ?? 'administrador')));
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
            'message' => 'Acción no reconocida en el módulo de manuales.'
        ]);
        exit;
}
