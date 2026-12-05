<?php
// modules/manuales/manuales.php
// Centro Oficial de Manuales de Uso en PDF filtrado por Rol | STARFI CRM
date_default_timezone_set('America/Caracas');
require_once __DIR__ . '/../../core/auth.php';
requireAuth();
requirePermission('manuales');

$agente = getAgenteInfo();
$id_agente = intval($agente['id'] ?? 0);
$nombre_agente = $agente['nombre_completo'] ?? 'Operador';
$rol_agente = strtoupper(trim((string)($agente['rol'] ?? 'AGENTE')));
$es_master = ($id_agente === 1 || $rol_agente === 'MASTER');

if (!$es_master && $rol_agente !== 'ADMINISTRADOR' && $rol_agente !== 'ADMIN') {
    http_response_code(403);
    exit('Acceso restringido exclusivamente a los roles MASTER y ADMINISTRADOR.');
}
?>
<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manuales de Uso | STARFI CRM</title>
    <link rel="icon" href="../../docs/identidad_visual/logos/isologo.ico" type="image/x-icon">
    <link href="../../assets/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../../assets/icons/bootstrap-icons/font/bootstrap-icons.min.css">
    <link href="../../assets/css/starfi_theme.css?v=<?= @filemtime(__DIR__ . '/../../assets/css/starfi_theme.css') ?: 1 ?>" rel="stylesheet">
    <link rel="stylesheet" href="../../assets/vendor/fontawesome/css/all.min.css">
    <link rel="stylesheet" href="../../css/styles.css?v=<?= @filemtime(__DIR__ . '/../../css/styles.css') ?: 1 ?>">
    <style>
        .manuales-scroll {
            flex: 1 1 0%;
            width: 100%;
            max-width: 100%;
            min-width: 0;
            min-height: 0;
            overflow-y: auto;
            overflow-x: hidden;
            background-color: var(--bg-main, #F1F5F9);
        }

        .role-choice-card {
            background: #FFFFFF;
            border: 2px solid #E2E8F0;
            border-radius: 20px;
            padding: 28px;
            height: 100%;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            transition: all 0.25s ease;
            cursor: pointer;
            box-shadow: 0 8px 24px rgba(15, 23, 42, 0.05);
        }

        .role-choice-card:hover {
            transform: translateY(-6px);
            border-color: #E85B14;
            box-shadow: 0 18px 36px rgba(232, 91, 20, 0.14);
        }

        .role-choice-card.master-card {
            background: linear-gradient(145deg, #0F172A 0%, #1E293B 100%);
            color: #F8FAFC;
            border-color: #334155;
        }

        .role-choice-card.master-card:hover {
            border-color: #E85B14;
        }

        .role-icon-box {
            width: 58px;
            height: 58px;
            border-radius: 16px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 1.6rem;
            margin-bottom: 18px;
        }

        .manual-command-bar {
            background: linear-gradient(135deg, #0F172A 0%, #1E293B 100%);
            border-radius: 16px;
            padding: 14px 20px;
            color: #FFFFFF;
            box-shadow: 0 8px 22px rgba(15, 23, 42, 0.14);
        }

        .pdf-Stage-card {
            background: #334155;
            border-radius: 16px;
            overflow: hidden;
            border: 1px solid #CBD5E1;
            box-shadow: 0 10px 28px rgba(15, 23, 42, 0.10);
            height: calc(100vh - 185px);
            min-height: 580px;
        }

        .pdf-Stage-card iframe {
            width: 100%;
            height: 100%;
            border: none;
            display: block;
            background: #475569;
        }
    </style>
</head>

<body data-es-master="<?= $es_master ? '1' : '0' ?>" data-edicion-inicial="administrador">
    <?php renderHeader('Centro Oficial de Manuales de Uso'); ?>
    <div class="app-container">
        <?php renderSidebar('manuales'); ?>

        <main class="main-content">
            <div class="manuales-scroll">
                <div class="container-fluid p-3 p-md-4">

                <?php if ($es_master): ?>
                <!-- ========================================================================= -->
                <!-- PASO PREVIO EXCLUSIVO PARA MASTER: ELEGIR ENTRE MANUAL MASTER O ADMIN     -->
                <!-- ========================================================================= -->
                <div id="boxSelectorPrevioMaster" class="py-3">
                    <div class="row justify-content-center">
                        <div class="col-12 col-xl-10">
                            <div class="text-center mb-4">
                                <span class="badge px-3 py-1.5 rounded-pill fw-bold mb-2" style="background: rgba(232, 91, 20, 0.14); color: #C2410C; border: 1px solid #FDBA74; font-size: 0.78rem;">
                                    <i class="fa-solid fa-crown me-1"></i> SESIÓN ACTIVA: ROL MASTER
                                </span>
                                <h3 class="fw-bold text-dark mb-2">¿Qué versión del Manual deseas visualizar?</h3>
                                <p class="text-muted mb-0" style="max-width: 680px; margin: 0 auto;">
                                    Selecciona si deseas abrir el manual de <strong>Gobierno Global para MASTER</strong> o revisar el manual operativo que ven los usuarios con rol <strong>ADMINISTRADOR</strong> en sus sedes:
                                </p>
                            </div>

                            <div class="row g-4 align-items-stretch">
                                <!-- OPCIÓN 1: MANUAL PARA MASTER -->
                                <div class="col-12 col-md-6">
                                    <div class="role-choice-card master-card" onclick="abrirEdicionManual('master', 0)">
                                        <div>
                                            <div class="d-flex justify-content-between align-items-start">
                                                <div class="role-icon-box" style="background: rgba(232, 91, 20, 0.22); color: #FDBA74; border: 1px solid #E85B14;">
                                                    <i class="fa-solid fa-crown"></i>
                                                </div>
                                                <span class="badge rounded-pill px-3 py-1" style="background: #E85B14; color: #FFFFFF; font-size: 0.72rem;">PDF · 8 Páginas Ilustradas</span>
                                            </div>
                                            <h4 class="fw-bold mb-2 text-white">Manual para Rol MASTER</h4>
                                            <p class="small mb-3" style="color: #CBD5E1; line-height: 1.55;">
                                                Guía completa de <strong>Gobierno Multi-Sede</strong> del Módulo de Difusión Masiva y WhatsApp Business API:
                                            </p>
                                            <ul class="small ps-3 mb-4" style="color: #E2E8F0; line-height: 1.65;">
                                                <li>Selector Maestro de todas las líneas WABA y bloqueo preventivo inicial.</li>
                                                <li>Calibración de límites diarios por Tier (<code>250 / 1,000 / 10,000</code>) y cadencia.</li>
                                                <li>Difusión nacional con <strong>Cuota Equitativa por Sede</strong> (<code>/Sede</code>).</li>
                                                <li>Clonador Maestro de plantillas Meta hacia todas las sucursales.</li>
                                                <li>Conciliación de <code>SUSPENDIDA_POR_MORA</code> (Órdenes WABA) y Error <code>131042</code>.</li>
                                            </ul>
                                        </div>
                                        <button type="button" class="btn fw-bold text-white w-100 py-2.5" style="background-color: #E85B14; border-radius: 12px;">
                                            <i class="fa-solid fa-book-open me-2"></i>Ver Manual de MASTER
                                        </button>
                                    </div>
                                </div>

                                <!-- OPCIÓN 2: MANUAL PARA ADMINISTRADOR -->
                                <div class="col-12 col-md-6">
                                    <div class="role-choice-card" onclick="abrirEdicionManual('administrador', 0)">
                                        <div>
                                            <div class="d-flex justify-content-between align-items-start">
                                                <div class="role-icon-box" style="background: rgba(232, 91, 20, 0.12); color: #E85B14;">
                                                    <i class="fa-solid fa-store"></i>
                                                </div>
                                                <span class="badge bg-light text-dark border rounded-pill px-3 py-1" style="font-size: 0.72rem;">PDF · 8 Páginas Ilustradas</span>
                                            </div>
                                            <h4 class="fw-bold mb-2 text-dark">Manual para Rol ADMINISTRADOR</h4>
                                            <p class="small text-muted mb-3" style="line-height: 1.55;">
                                                Guía operativa exacta que visualizan directamente los <strong>Administradores de Sede</strong> al ingresar a este módulo:
                                            </p>
                                            <ul class="small text-secondary ps-3 mb-4" style="line-height: 1.65;">
                                                <li>Panel exclusivo con la línea oficial de su sede ya vinculada.</li>
                                                <li>Diseño del mensaje, variables <code>@NOMBRE_CLIENTE</code>, flyer y simulador.</li>
                                                <li>Selección de clientes de su sede, carga Excel/CSV y Escudo Anti-Fatiga 24h.</li>
                                                <li>Cuota diaria, tope en USD, Piloto Automático y Drip Remarketing.</li>
                                                <li>Aprobación en 2 pasos, plantillas con IA y Auditoría 360° de ventas.</li>
                                            </ul>
                                        </div>
                                        <button type="button" class="btn btn-dark fw-bold w-100 py-2.5" style="border-radius: 12px;">
                                            <i class="fa-solid fa-user-tie me-2 text-warning"></i>Ver Manual de ADMINISTRADOR
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <!-- ========================================================================= -->
                <!-- VISOR PDF INTEGRADO (DIRECTO PARA ADMINISTRADOR / TRAS ELEGIR EN MASTER)  -->
                <!-- ========================================================================= -->
                <div id="boxVisorPdfManual" class="<?= $es_master ? 'd-none' : '' ?>">
                    <div class="manual-command-bar mb-3">
                        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
                            <div class="d-flex align-items-center gap-3">
                                <?php if ($es_master): ?>
                                <button type="button" class="btn btn-outline-light btn-sm fw-bold px-3" style="border-radius: 10px;" onclick="volverSelectorMaster()" title="Volver a elegir entre Master y Administrador">
                                    <i class="fa-solid fa-arrow-left me-1"></i>Elegir Rol
                                </button>
                                <?php endif; ?>
                                <div>
                                    <div class="d-flex align-items-center gap-2 mb-0.5">
                                        <span id="badgeEdicionActivaManual" class="badge px-2.5 py-1" style="background-color: #E85B14; font-size: 0.68rem;">
                                            EDICIÓN ROL: <?= $es_master ? 'MASTER' : 'ADMINISTRADOR' ?>
                                        </span>
                                        <span class="text-white-50 small d-none d-md-inline">Módulo de Difusión Masiva WABA v23.0</span>
                                    </div>
                                    <h6 class="mb-0 fw-bold text-white" id="lblTituloManualActivo">
                                        Manual de Difusión Masiva — Gestión Operativa de Sede (ADMINISTRADOR)
                                    </h6>
                                    <small class="text-white-50 d-none d-xl-block" id="lblSubtituloManualActivo" style="font-size: 0.74rem;">
                                        Guía paso a paso con imágenes para crear campañas en tu sede, cargar audiencias/CSV, programar envíos y auditar ventas.
                                    </small>
                                </div>
                            </div>

                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <?php if ($es_master): ?>
                                <div class="btn-group btn-group-sm me-1" role="group" aria-label="Alternar edición">
                                    <button type="button" id="btnSwitchRapidoMaster" class="btn btn-outline-light fw-bold" onclick="abrirEdicionManual('master', 0)">
                                        <i class="fa-solid fa-crown me-1"></i>Master
                                    </button>
                                    <button type="button" id="btnSwitchRapidoAdmin" class="btn btn-outline-light fw-bold" onclick="abrirEdicionManual('administrador', 0)">
                                        <i class="fa-solid fa-store me-1"></i>Administrador
                                    </button>
                                </div>
                                <?php endif; ?>

                                <button type="button" class="btn btn-outline-light btn-sm fw-semibold" data-bs-toggle="modal" data-bs-target="#modalResumenCapManual">
                                    <i class="fa-solid fa-list-ol text-warning me-1"></i>Capítulos
                                </button>
                                <a id="btnAbrirPdfPestana" href="../../ver_documento.php?tipo=manual_campanas" target="_blank" rel="noopener" class="btn btn-light btn-sm fw-bold text-dark">
                                    <i class="fa-solid fa-up-right-from-square text-primary me-1"></i>Pantalla Completa
                                </a>
                                <a id="btnDescargarPdfActivo" href="../../ver_documento.php?tipo=manual_campanas&amp;download=1" class="btn btn-sm fw-bold text-white" style="background-color: #E85B14;">
                                    <i class="fa-solid fa-download me-1"></i>Descargar PDF
                                </a>
                            </div>
                        </div>
                    </div>

                    <div class="pdf-Stage-card">
                        <iframe id="iframeVisorManualPdf"
                            src="about:blank"
                            title="Visor de Manual Oficial en PDF"></iframe>
                    </div>
                </div>

                </div>
            </div>
        </main>
    </div>

    <?php
    define('STARFI_MODALS_ALLOWED', true);
    require __DIR__ . '/modals_manuales.php';
    ?>

    <script src="../../assets/js/bootstrap.bundle.min.js"></script>
    <script src="funciones_manuales.js?v=<?= @filemtime(__DIR__ . '/funciones_manuales.js') ?: 1 ?>"></script>
</body>

</html>
