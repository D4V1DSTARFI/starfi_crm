<?php
require_once __DIR__ . '/../../core/auth.php';
requireAuth();
requirePermission('waba_ordenes');

$agente = getAgenteInfo();
$nombre_agente = $agente['nombre_completo'] ?? 'Usuario';
$rol_agente = strtoupper(trim((string)($agente['rol'] ?? 'AGENTE')));
$es_master = (intval($agente['id'] ?? 0) === 1 || $rol_agente === 'MASTER');
$id_sede_agente = intval($agente['id_sede'] ?? 0);

$con = getDbConnection();
$sedes = [];
if ($con) {
    if ($es_master) {
        $stmt_sedes = $con->prepare("SELECT id, nombre_sede FROM sedes WHERE estado = 'ACTIVO' ORDER BY nombre_sede ASC");
    } else {
        $stmt_sedes = $con->prepare("SELECT id, nombre_sede FROM sedes WHERE id = ? LIMIT 1");
        if ($stmt_sedes) {
            $stmt_sedes->bind_param("i", $id_sede_agente);
        }
    }
    if ($stmt_sedes) {
        $stmt_sedes->execute();
        $res_sedes = $stmt_sedes->get_result();
        while ($res_sedes && ($row = $res_sedes->fetch_assoc())) {
            $sedes[] = $row;
        }
        $stmt_sedes->close();
    }
}
$nombre_sede_cliente = (!empty($sedes[0]['nombre_sede'])) ? (string)$sedes[0]['nombre_sede'] : ('Sede #' . $id_sede_agente);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $es_master ? 'Órdenes de Cobro WABA | STARFI CRM' : 'Mis Facturas y Estado de Cuenta | STARFI CRM' ?></title>
    <link rel="icon" href="../../docs/identidad_visual/logos/isologo.ico" type="image/x-icon">
    <link href="../../assets/css/bootstrap.min.css?v=<?= @filemtime(__DIR__ . '/../../assets/css/bootstrap.min.css') ?: 1 ?>" rel="stylesheet">
    <link rel="stylesheet" href="../../assets/icons/bootstrap-icons/font/bootstrap-icons.min.css?v=<?= @filemtime(__DIR__ . '/../../assets/icons/bootstrap-icons/font/bootstrap-icons.min.css') ?: 1 ?>">
    <link href="../../assets/css/starfi_theme.css?v=<?= @filemtime(__DIR__ . '/../../assets/css/starfi_theme.css') ?: 1 ?>" rel="stylesheet">
    <link rel="stylesheet" href="../../assets/vendor/fontawesome/css/all.min.css?v=<?= @filemtime(__DIR__ . '/../../assets/vendor/fontawesome/css/all.min.css') ?: 1 ?>">
    <link rel="stylesheet" href="../../css/styles.css?v=<?= @filemtime(__DIR__ . '/../../css/styles.css') ?: 1 ?>">
    <style>
        .waba-ordenes-scroll {
            flex: 1 1 0%;
            width: 100%;
            max-width: 100%;
            min-width: 0;
            min-height: 0;
            overflow-y: auto;
            overflow-x: hidden;
            padding: 24px;
            background-color: var(--bg-main);
        }
        #wabaOrdenesRoot .card,
        #wabaOrdenesRoot .card-body {
            min-width: 0;
            max-width: 100%;
        }
        #wabaOrdenesRoot .table-responsive {
            display: block;
            width: 100%;
            max-width: 100%;
            min-width: 0;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
        }
        .waba-filter-action-btn {
            flex: 1 1 105px;
            min-width: 0;
            white-space: nowrap;
        }
        @media (max-width: 767.98px) {
            .waba-ordenes-scroll {
                padding: 14px 12px;
            }
        }
        .kpi-card {
            border-radius: 12px;
            border: 1px solid #e2e8f0;
            background: #ffffff;
            transition: transform 0.15s ease, box-shadow 0.15s ease;
        }
        .kpi-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 16px rgba(15, 23, 42, 0.06);
        }
        .kpi-icon {
            width: 46px;
            height: 46px;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.25rem;
        }
        .kpi-label {
            font-size: 0.78rem;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: #64748b;
            font-weight: 700;
        }
        .kpi-value {
            font-size: 1.55rem;
            font-weight: 800;
            color: #0f172a;
            line-height: 1.2;
        }
        .comprobante-preview-box {
            max-height: 360px;
            overflow: auto;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            background: #f8fafc;
            padding: 10px;
            text-align: center;
        }
        .comprobante-preview-box img {
            max-width: 100%;
            max-height: 320px;
            border-radius: 6px;
        }
        .waba-semaforo-housing {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: #0f172a;
            padding: 5px 10px;
            border-radius: 999px;
            box-shadow: inset 0 1px 3px rgba(0, 0, 0, 0.4);
        }
        .waba-semaforo-lamp {
            width: 12px;
            height: 12px;
            border-radius: 50%;
            opacity: 0.24;
            transition: opacity 0.2s ease, box-shadow 0.2s ease, transform 0.2s ease;
        }
        .waba-semaforo-lamp.lamp-red { background: #ef4444; }
        .waba-semaforo-lamp.lamp-amber { background: #f59e0b; }
        .waba-semaforo-lamp.lamp-green { background: #22c55e; }
        .waba-semaforo-lamp.is-active {
            opacity: 1;
            transform: scale(1.14);
        }
        .waba-semaforo-lamp.lamp-red.is-active { box-shadow: 0 0 8px #ef4444; }
        .waba-semaforo-lamp.lamp-amber.is-active { box-shadow: 0 0 8px #f59e0b; }
        .waba-semaforo-lamp.lamp-green.is-active { box-shadow: 0 0 8px #22c55e; }
        .waba-tesoreria-alert-card {
            background: #fffbeb;
            border: 1px solid #f59e0b;
            border-left: 5px solid #dc2626;
            border-radius: 12px;
            padding: 14px 16px;
        }
        .waba-quick-pill {
            border-radius: 999px;
            font-size: 0.78rem;
            font-weight: 600;
            padding: 5px 13px;
            border: 1px solid #cbd5e1;
            background: #ffffff;
            color: #334155;
            transition: all 0.15s ease;
        }
        .waba-quick-pill.active,
        .waba-quick-pill:hover {
            background: #0f172a;
            color: #ffffff;
            border-color: #0f172a;
        }
        .waba-action-stack {
            display: inline-flex;
            flex-wrap: wrap;
            gap: 4px;
            justify-content: flex-end;
        }
        @media (max-width: 767.98px) {
            .kpi-value {
                font-size: 1.32rem;
            }
            #wabaOrdenesRoot .table-responsive {
                overflow-x: visible;
            }
            table.waba-responsive-table,
            table.waba-responsive-table thead,
            table.waba-responsive-table tbody,
            table.waba-responsive-table th,
            table.waba-responsive-table td,
            table.waba-responsive-table tr {
                display: block;
                width: 100%;
            }
            table.waba-responsive-table thead {
                display: none;
            }
            table.waba-responsive-table tbody tr {
                background: #ffffff;
                border: 1px solid #cbd5e1;
                border-radius: 12px;
                margin-bottom: 12px;
                padding: 10px 12px;
                box-shadow: 0 2px 6px rgba(15, 23, 42, 0.04);
            }
            table.waba-responsive-table tbody td {
                border: 0;
                border-bottom: 1px dashed #e2e8f0;
                padding: 7px 4px;
                display: flex;
                flex-wrap: wrap;
                justify-content: space-between;
                align-items: center;
                gap: 8px;
                text-align: right !important;
                min-width: 0;
                word-break: break-word;
            }
            table.waba-responsive-table tbody td:last-child {
                border-bottom: 0;
                padding-top: 10px;
                justify-content: stretch;
            }
            table.waba-responsive-table tbody td[data-label]::before {
                content: attr(data-label);
                font-weight: 700;
                font-size: 0.74rem;
                text-transform: uppercase;
                color: #64748b;
                text-align: left;
                margin-right: auto;
            }
            table.waba-responsive-table tbody td.waba-empty-row-cell {
                display: block;
                text-align: center !important;
                border-bottom: 0;
            }
            table.waba-responsive-table tbody td.waba-empty-row-cell::before {
                display: none;
            }
            .waba-action-stack {
                width: 100%;
                justify-content: stretch;
            }
            .waba-action-stack > .btn {
                flex: 1 1 calc(50% - 4px);
                text-align: center;
            }
        }
    </style>
</head>
<body>
    <?php renderHeader($es_master ? 'Panel de Órdenes WABA' : 'Mis Facturas y Estado de Cuenta'); ?>
    <div class="app-container" id="wabaOrdenesRoot" data-es-master="<?= $es_master ? '1' : '0' ?>" data-id-sede="<?= $id_sede_agente ?>">
        <?php renderSidebar('waba_ordenes'); ?>

        <main class="main-content">
            <div class="waba-ordenes-scroll">
                <div class="container-fluid px-2">
                    <!-- Cabecera y Navegación Directa -->
                    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
                        <div style="min-width: 0;">
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <h2 class="mb-0 fw-bold" style="font-size: clamp(1.12rem, 2.2vw, 1.45rem); color: #1e293b;">
                                    <i class="fas fa-file-invoice-dollar text-primary me-2"></i>
                                    <?= $es_master ? 'Panel Administrativo - Órdenes de Cobro WhatsApp' : 'Mis Facturas y Estado de Cuenta' ?>
                                </h2>
                                <?php if (!$es_master): ?>
                                    <span class="badge bg-dark text-white px-2.5 py-1.5 rounded-pill" style="font-size: 0.76rem;">
                                        <i class="fas fa-building me-1 text-warning"></i><?= htmlspecialchars($nombre_sede_cliente, ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                            <small class="text-muted d-block mt-1">
                                <?= $es_master
                                    ? 'Control de facturación, conciliación de pagos y auditoría financiera por sede.'
                                    : 'Autogestión ejecutiva de facturas WABA, proyección de consumo en curso, reporte de pagos y descarga en 1 clic de recibos verificados.' ?>
                            </small>
                        </div>
                        <div class="d-flex gap-2 flex-wrap align-items-center">
                            <span class="badge bg-white text-dark border shadow-sm px-3 py-2 d-inline-flex align-items-center gap-2" id="badgeTasaBcvHeader" style="font-size: 0.8rem; border-radius: 10px; <?= $es_master ? 'cursor:pointer;' : '' ?>" <?= $es_master ? 'title="Clic para actualizar tasa referencial BCV"' : '' ?>>
                                <i class="fas fa-scale-balanced text-success"></i>
                                <span>BCV: <strong id="lblTasaBcvValor">Cargando...</strong></span>
                            </span>
                            <button type="button" class="btn btn-outline-dark bg-white fw-semibold shadow-sm" id="btnAbrirInstructivoWaba" data-bs-toggle="modal" data-bs-target="#modalInstructivoWabaOrdenes" title="Consultar o descargar Guía Paso a Paso de Pago y Gestión de Facturas (100% Offline LAN)">
                                <i class="fas fa-book-open text-warning me-1"></i> Guía / Instructivo
                            </button>
                            <button type="button" class="btn btn-success fw-semibold shadow-sm" id="btnAbrirPagoConsolidadoHeader">
                                <i class="fas <?= $es_master ? 'fa-layer-group' : 'fa-hand-holding-dollar' ?> me-1"></i>
                                <?= $es_master ? 'Pago Consolidado / Multi-Factura' : 'Reportar Pago / Multi-Factura' ?>
                            </button>
                            <?php if ($es_master): ?>
                            <button type="button" class="btn btn-dark shadow-sm" data-bs-toggle="modal" data-bs-target="#modalConfigCicloMora">
                                <i class="fas fa-sliders me-1"></i> Ciclos, Vencimiento y Mora
                            </button>
                            <?php endif; ?>
                            <?php if (hasPermission('whatsapp_analytics')): ?>
                            <a href="../whatsapp_analytics/whatsapp_analytics.php" class="btn btn-primary shadow-sm">
                                <i class="fas fa-chart-line me-1"></i> Estadísticas WABA
                            </a>
                            <?php endif; ?>
                            <a href="../../index.php" class="btn btn-outline-secondary bg-white shadow-sm">
                                <i class="fas fa-arrow-left me-1"></i> Volver al Inicio
                            </a>
                        </div>
                    </div>

                    <!-- Alerta Dinámica de Bloqueo Preventivo por Mora (SUSPENDIDA_POR_MORA) -->
                    <div id="bannerSedesMoraWaba" class="alert alert-danger border-danger shadow-sm mb-3 d-none" role="alert"></div>

                    <!-- Alerta Prominente de Observaciones de Tesorería (OT 4/5 Subtarea 3: Pagos OBSERVADO_RECHAZADO por subsanar) -->
                    <div id="bannerObservacionesTesoreria" class="waba-tesoreria-alert-card shadow-sm mb-4 d-none" role="alert"></div>

                    <?php if (!$es_master): ?>
                    <!-- ================================================================================= -->
                    <!-- VISTA EJECUTIVA DEDICADA CLIENTE/SEDE: "MIS FACTURAS Y ESTADO DE CUENTA" (OT 4/5) -->
                    <!-- 4 KPIs: Saldo Por Pagar, Vencidas/Próx. Vencimiento, Consumo en Curso, Semáforo   -->
                    <!-- ================================================================================= -->
                    <div class="row g-3 mb-4" id="panelEstadoCuentaCliente">
                        <!-- KPI 1: Saldo Total Por Pagar -->
                        <div class="col-12 col-sm-6 col-xl-3">
                            <div class="kpi-card p-3 shadow-sm h-100" style="border-left: 4px solid #E85B14;">
                                <div class="d-flex justify-content-between align-items-start gap-2">
                                    <div style="min-width: 0;">
                                        <div class="kpi-label">Saldo Total Por Pagar</div>
                                        <div class="kpi-value mt-1" id="kpiCliSaldoTotalUsd" style="color: #E85B14;">$0.00</div>
                                        <div class="small fw-bold text-success mt-1" id="kpiCliSaldoTotalVes">Bs. 0,00 (BCV)</div>
                                        <small class="text-muted d-block mt-1" id="kpiCliSaldoSub" style="font-size: 0.74rem;">Consultando estado de cuenta...</small>
                                    </div>
                                    <div class="kpi-icon flex-shrink-0" style="background: rgba(232, 91, 20, 0.12); color: #E85B14;">
                                        <i class="fas fa-wallet"></i>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- KPI 2: Facturas Vencidas / Próximo Vencimiento -->
                        <div class="col-12 col-sm-6 col-xl-3">
                            <div class="kpi-card p-3 shadow-sm h-100" id="kpiCliVencidasCard" style="border-left: 4px solid #2563eb;">
                                <div class="d-flex justify-content-between align-items-start gap-2">
                                    <div style="min-width: 0;">
                                        <div class="kpi-label">Vencidas / Próx. Vencimiento</div>
                                        <div class="kpi-value mt-1" id="kpiCliVencidasValor">0 Vencidas</div>
                                        <div class="small fw-semibold mt-1 text-secondary" id="kpiCliVencidasMonto">Sin mora vencida</div>
                                        <small class="text-muted d-block mt-1" id="kpiCliProximoVencSub" style="font-size: 0.74rem;">Próximo vencimiento: Al día</small>
                                    </div>
                                    <div class="kpi-icon flex-shrink-0" id="kpiCliVencidasIcon" style="background: rgba(37, 99, 235, 0.1); color: #2563eb;">
                                        <i class="fas fa-calendar-check"></i>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- KPI 3: Consumo Acumulado en Curso (Proyección antes del próximo corte - 0 costo_meta/margen) -->
                        <div class="col-12 col-sm-6 col-xl-3">
                            <div class="kpi-card p-3 shadow-sm h-100" style="border-left: 4px solid #0284c7;">
                                <div class="d-flex justify-content-between align-items-start gap-2">
                                    <div style="min-width: 0; width: 100%;">
                                        <div class="kpi-label">Consumo Acumulado en Curso</div>
                                        <div class="kpi-value mt-1" id="kpiCliConsumoUsd" style="color: #0284c7;">$0.00</div>
                                        <div class="small fw-semibold text-dark mt-1" id="kpiCliConsumoVes">Proyección BCV: Bs. 0,00</div>
                                        <small class="text-muted d-block mt-1" id="kpiCliConsumoSub" style="font-size: 0.73rem;">0 msjs en ciclo actual</small>
                                        <div id="kpiCliUmbralWrap" class="mt-2 d-none">
                                            <div class="d-flex justify-content-between small text-muted" style="font-size: 0.69rem;">
                                                <span>Umbral anticipado</span>
                                                <strong id="kpiCliUmbralPct">0%</strong>
                                            </div>
                                            <div class="progress mt-1" style="height: 5px;">
                                                <div class="progress-bar bg-info" id="kpiCliUmbralBar" role="progressbar" style="width: 0%;"></div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="kpi-icon flex-shrink-0" style="background: rgba(2, 132, 199, 0.12); color: #0284c7;">
                                        <i class="fas fa-chart-area"></i>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- KPI 4: Semáforo de Estatus de la Línea WABA -->
                        <div class="col-12 col-sm-6 col-xl-3">
                            <div class="kpi-card p-3 shadow-sm h-100" id="kpiCliSemaforoCard" style="border-left: 4px solid #16a34a;">
                                <div class="d-flex justify-content-between align-items-center mb-2 gap-2">
                                    <div class="kpi-label mb-0">Estatus de Línea WABA</div>
                                    <div class="waba-semaforo-housing" id="kpiCliSemaforoHousing" aria-label="Semáforo de Estatus de Línea WABA">
                                        <span class="waba-semaforo-lamp lamp-red" id="lampWabaRojo"></span>
                                        <span class="waba-semaforo-lamp lamp-amber" id="lampWabaAmarillo"></span>
                                        <span class="waba-semaforo-lamp lamp-green is-active" id="lampWabaVerde"></span>
                                    </div>
                                </div>
                                <div class="fw-bold fs-6 text-success" id="kpiCliSemaforoTitulo">LÍNEA OPERATIVA · AL DÍA</div>
                                <div class="small fw-semibold text-dark mt-1" id="kpiCliSemaforoLineaNum">
                                    <i class="fab fa-whatsapp text-success me-1"></i>Verificando línea oficial...
                                </div>
                                <small class="text-muted d-block mt-1" id="kpiCliSemaforoDesc" style="font-size: 0.73rem;">Envíos API habilitados.</small>
                            </div>
                        </div>
                    </div>
                    <?php else: ?>
                    <!-- Tarjetas KPI Financieras Administrativas (MASTER) -->
                    <div class="row g-3 mb-4">
                        <div class="col-md-6 col-xl-3">
                            <div class="kpi-card p-3 shadow-sm h-100" style="border-left: 4px solid #2563eb;">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <div class="kpi-label">Total Facturado</div>
                                        <div class="kpi-value mt-1" id="kpiTotalFacturado">$0.00</div>
                                        <small class="text-muted" style="font-size: 0.75rem;">Acumulado del filtro activo</small>
                                    </div>
                                    <div class="kpi-icon" style="background: rgba(37, 99, 235, 0.1); color: #2563eb;">
                                        <i class="fas fa-file-invoice"></i>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-6 col-xl-3">
                            <div class="kpi-card p-3 shadow-sm h-100" style="border-left: 4px solid #16a34a;">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <div class="kpi-label">Total Cobrado</div>
                                        <div class="kpi-value mt-1 text-success" id="kpiTotalCobrado">$0.00</div>
                                        <small class="text-muted" style="font-size: 0.75rem;">Pagos verificados (PAGADO)</small>
                                    </div>
                                    <div class="kpi-icon" style="background: rgba(22, 163, 74, 0.1); color: #16a34a;">
                                        <i class="fas fa-check-circle"></i>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-6 col-xl-3">
                            <div class="kpi-card p-3 shadow-sm h-100" style="border-left: 4px solid #d97706;">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <div class="kpi-label">Por Cobrar</div>
                                        <div class="kpi-value mt-1 text-warning" id="kpiPorCobrar" style="color: #d97706 !important;">$0.00</div>
                                        <small class="text-muted" id="kpiEnRevisionSub" style="font-size: 0.75rem;">En revisión: $0.00</small>
                                    </div>
                                    <div class="kpi-icon" style="background: rgba(217, 119, 6, 0.1); color: #d97706;">
                                        <i class="fas fa-clock"></i>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-6 col-xl-3">
                            <div class="kpi-card p-3 shadow-sm h-100" style="border-left: 4px solid #7c3aed;">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <div class="kpi-label">Margen Neto CRM <span class="badge bg-dark ms-1" style="font-size:0.65rem;">MASTER</span></div>
                                        <div class="kpi-value mt-1" id="kpiMargenNeto" style="color: #7c3aed;">$0.00</div>
                                        <small class="text-muted" id="kpiMargenCobradoSub" style="font-size: 0.75rem;">Margen cobrado: $0.00</small>
                                    </div>
                                    <div class="kpi-icon" style="background: rgba(124, 58, 237, 0.1); color: #7c3aed;">
                                        <i class="fas fa-sack-dollar"></i>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Pestañas Principales: Mis Facturas / Estado de Cuenta vs Seguimiento / Gestión de Pagos Generados -->
                    <ul class="nav nav-tabs mb-3 border-bottom-0 gap-2 flex-wrap" id="tabsWabaOrdenesPagos" role="tablist">
                        <li class="nav-item" role="presentation">
                            <button class="nav-link active fw-bold px-3 py-2 rounded-top shadow-sm border" id="tabBtnOrdenesWaba" data-bs-toggle="tab" data-bs-target="#tabPaneOrdenes" type="button" role="tab" aria-selected="true">
                                <i class="fas fa-file-invoice-dollar text-primary me-1"></i>
                                <?= $es_master ? 'Órdenes de Cobro (Facturas)' : 'Mis Facturas y Estado de Cuenta' ?>
                                <span class="badge rounded-pill bg-warning text-dark ms-1 d-none" id="badgeFacturasPendientesTab">0</span>
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link fw-bold px-3 py-2 rounded-top shadow-sm border" id="tabBtnPagosGenerados" data-bs-toggle="tab" data-bs-target="#tabPanePagosGenerados" type="button" role="tab" aria-selected="false">
                                <i class="fas fa-money-check-dollar text-success me-1"></i>
                                <?= $es_master ? 'Gestión de Pagos Generados' : 'Seguimiento de Mis Pagos · Gestión de Pagos Generados' ?>
                                <span class="badge rounded-pill bg-danger ms-1 d-none" id="badgePagosAtencion">0</span>
                            </button>
                        </li>
                    </ul>

                    <div class="tab-content" id="tabContentWabaOrdenesPagos">
                        <!-- ========================================================================= -->
                        <!-- PESTAÑA 1: ÓRDENES DE COBRO (CON SELECCIÓN PARA PAGO CONSOLIDADO 1:N)     -->
                        <!-- ========================================================================= -->
                        <div class="tab-pane fade show active" id="tabPaneOrdenes" role="tabpanel">
                            <!-- Barra flotante contextual cuando se marcan facturas pendientes -->
                            <div id="barraSeleccionMultiFactura" class="alert alert-primary border-primary shadow-sm d-none mb-3 py-2 px-3">
                                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                                    <div class="small">
                                        <i class="fas fa-check-double me-1"></i>
                                        <strong id="lblCantSelMulti">0</strong> factura(s) pendiente(s) seleccionada(s) ·
                                        Total USD: <strong id="lblUsdSelMulti">$0.00 USD</strong> ·
                                        Equiv. VES-First (BCV): <strong id="lblVesSelMulti" class="text-dark">Bs. 0,00</strong>
                                    </div>
                                    <div class="d-flex gap-2">
                                        <button type="button" class="btn btn-sm btn-outline-secondary bg-white" id="btnLimpiarSeleccionMulti">Desmarcar</button>
                                        <button type="button" class="btn btn-sm btn-success fw-bold" id="btnPagarSeleccionMulti">
                                            <i class="fas fa-hand-holding-dollar me-1"></i> Pagar Facturas Seleccionadas
                                        </button>
                                    </div>
                                </div>
                            </div>

                            <?php if (!$es_master): ?>
                            <!-- Barra Rápida de Autogestión del Cliente (Selección Rápida 1 o N Facturas + Filtros de Estado) -->
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3" id="barraAutogestionCliente">
                                <div class="d-flex flex-wrap gap-1 align-items-center" id="barraQuickFiltrosCliente">
                                    <button type="button" class="waba-quick-pill active btn-quick-estado-cli" data-estado="">Todas mis Facturas</button>
                                    <button type="button" class="waba-quick-pill btn-quick-estado-cli" data-estado="PENDIENTE">Pendientes por Pagar</button>
                                    <button type="button" class="waba-quick-pill btn-quick-estado-cli" data-estado="EN_REVISION">En Revisión Tesorería</button>
                                    <button type="button" class="waba-quick-pill btn-quick-estado-cli" data-estado="PAGADO">Pagadas / Verificadas</button>
                                </div>
                                <div class="d-flex flex-wrap gap-2">
                                    <button type="button" class="btn btn-sm btn-outline-primary bg-white fw-semibold" id="btnSeleccionarTodasPendientesCli">
                                        <i class="fas fa-check-double me-1"></i> Seleccionar Pendientes Visibles
                                    </button>
                                </div>
                            </div>
                            <?php endif; ?>

                            <!-- Barra de Filtros de Órdenes -->
                            <div class="card shadow-sm mb-3 border-0">
                                <div class="card-body py-3">
                                    <form id="formFiltrosOrdenesWaba" class="row g-2 align-items-end flex-wrap" autocomplete="off">
                                        <div class="col-12 col-sm-6 col-xl-3">
                                            <label for="filter_sede" class="form-label mb-1 fw-semibold small text-secondary">Sede / Sucursal</label>
                                            <select id="filter_sede" class="form-select" autocomplete="off" <?= !$es_master ? 'disabled' : '' ?>>
                                                <?php if ($es_master): ?>
                                                    <option value="">Todas las Sedes</option>
                                                <?php endif; ?>
                                                <?php foreach ($sedes as $s): ?>
                                                    <option value="<?= intval($s['id']) ?>" <?= (!$es_master && intval($s['id']) === $id_sede_agente) ? 'selected' : '' ?>>
                                                        <?= htmlspecialchars((string)$s['nombre_sede'], ENT_QUOTES, 'UTF-8') ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="col-12 col-sm-6 col-xl-2">
                                            <label for="filter_estado" class="form-label mb-1 fw-semibold small text-secondary">Estado</label>
                                            <select id="filter_estado" class="form-select" autocomplete="off">
                                                <option value="">Todos los Estados</option>
                                                <option value="PENDIENTE">PENDIENTE</option>
                                                <option value="EN_REVISION">PAGADA (PEND. REVISIÓN)</option>
                                                <option value="PAGADO">PAGADO (VERIFICADO)</option>
                                                <option value="FUSIONADO">FUSIONADO</option>
                                            </select>
                                        </div>
                                        <div class="col-12 col-sm-6 col-xl-2">
                                            <label for="filter_fecha_desde" class="form-label mb-1 fw-semibold small text-secondary">Fecha Desde</label>
                                            <input type="date" id="filter_fecha_desde" class="form-control" autocomplete="off">
                                        </div>
                                        <div class="col-12 col-sm-6 col-xl-2">
                                            <label for="filter_fecha_hasta" class="form-label mb-1 fw-semibold small text-secondary">Fecha Hasta</label>
                                            <input type="date" id="filter_fecha_hasta" class="form-control" autocomplete="off">
                                        </div>
                                        <div class="col-12 col-xl-3 d-flex flex-wrap gap-2">
                                            <button type="submit" id="btnFiltrar" class="btn btn-primary fw-semibold waba-filter-action-btn"><i class="fas fa-search me-1"></i>Buscar</button>
                                            <button type="button" id="btnLimpiar" class="btn btn-outline-secondary waba-filter-action-btn"><i class="fas fa-eraser me-1"></i>Limpiar</button>
                                        </div>
                                    </form>
                                </div>
                            </div>

                            <!-- Tabla Principal de Órdenes -->
                            <div class="card shadow-sm border-0">
                                <div class="card-body">
                                    <div class="table-responsive">
                                        <table class="table table-hover table-striped align-middle mb-0 waba-responsive-table" id="tablaOrdenes">
                                            <thead class="table-dark">
                                                <tr>
                                                    <th style="width: 34px;" class="text-center">
                                                        <input type="checkbox" class="form-check-input" id="chkAllOrdenesPend" title="Seleccionar órdenes pendientes visibles de la misma sede">
                                                    </th>
                                                    <th># Orden</th>
                                                    <th>Sede / Sucursal</th>
                                                    <th>Periodo</th>
                                                    <th>Vencimiento</th>
                                                    <th>Mensajes</th>
                                                    <?php if ($es_master): ?>
                                                        <th>Costo Base Meta</th>
                                                        <th>Margen CRM</th>
                                                        <th>Total / Saldo</th>
                                                    <?php else: ?>
                                                        <th>Total / Saldo</th>
                                                    <?php endif; ?>
                                                    <th>Estado</th>
                                                    <th>Método / Ref.</th>
                                                    <?php if ($es_master): ?>
                                                        <th>Notificaciones</th>
                                                    <?php endif; ?>
                                                    <th class="text-end">Acciones</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                            </tbody>
                                        </table>
                                    </div>

                                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3" id="paginationContainer" style="display:none !important;">
                                        <span class="text-muted small" id="lblTotalRegistros">Mostrando 0 registros</span>
                                        <nav>
                                            <ul class="pagination pagination-sm mb-0" id="ulPagination">
                                            </ul>
                                        </nav>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- ========================================================================= -->
                        <!-- PESTAÑA 2: BANDEJA DEDICADA "GESTIÓN DE PAGOS GENERADOS" (OT 2/5)         -->
                        <!-- ========================================================================= -->
                        <div class="tab-pane fade" id="tabPanePagosGenerados" role="tabpanel">
                            <!-- Resumen Rápido de Pagos Generados -->
                            <div class="row g-2 mb-3">
                                <div class="col-6 col-lg-3">
                                    <div class="p-2.5 px-3 bg-white rounded-3 border shadow-sm h-100">
                                        <div class="text-muted small fw-semibold">Pagos Registrados</div>
                                        <div class="fw-bold fs-5 text-dark" id="sumPagosTotal">0</div>
                                    </div>
                                </div>
                                <div class="col-6 col-lg-3">
                                    <div class="p-2.5 px-3 bg-white rounded-3 border shadow-sm h-100" style="border-left: 3px solid #0284c7 !important;">
                                        <div class="text-muted small fw-semibold">Reportados / En Revisión</div>
                                        <div class="fw-bold fs-5 text-info" id="sumPagosRevision">0</div>
                                    </div>
                                </div>
                                <div class="col-6 col-lg-3">
                                    <div class="p-2.5 px-3 bg-white rounded-3 border shadow-sm h-100" style="border-left: 3px solid #dc2626 !important;">
                                        <div class="text-muted small fw-semibold">Observados / Por Subsanar</div>
                                        <div class="fw-bold fs-5 text-danger" id="sumPagosObservados">0</div>
                                    </div>
                                </div>
                                <div class="col-6 col-lg-3">
                                    <div class="p-2.5 px-3 bg-white rounded-3 border shadow-sm h-100" style="border-left: 3px solid #16a34a !important;">
                                        <div class="text-muted small fw-semibold">Verificados (USD / VES-First)</div>
                                        <div class="fw-bold fs-6 text-success" id="sumPagosVerificados">$0.00 <small class="text-muted fw-normal" id="sumPagosVerificadosVes">(Bs. 0,00)</small></div>
                                    </div>
                                </div>
                            </div>

                            <!-- Filtros de la Bandeja de Pagos Generados -->
                            <div class="card shadow-sm mb-3 border-0">
                                <div class="card-body py-3">
                                    <form id="formFiltrosPagosWaba" class="row g-2 align-items-end flex-wrap" autocomplete="off">
                                        <div class="col-12 col-sm-6 col-xl-2">
                                            <label for="filter_pago_sede" class="form-label mb-1 fw-semibold small text-secondary">Sede / Sucursal</label>
                                            <select id="filter_pago_sede" class="form-select" autocomplete="off" <?= !$es_master ? 'disabled' : '' ?>>
                                                <?php if ($es_master): ?>
                                                    <option value="">Todas las Sedes</option>
                                                <?php endif; ?>
                                                <?php foreach ($sedes as $s): ?>
                                                    <option value="<?= intval($s['id']) ?>" <?= (!$es_master && intval($s['id']) === $id_sede_agente) ? 'selected' : '' ?>>
                                                        <?= htmlspecialchars((string)$s['nombre_sede'], ENT_QUOTES, 'UTF-8') ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="col-12 col-sm-6 col-xl-2">
                                            <label for="filter_pago_metodo" class="form-label mb-1 fw-semibold small text-secondary">Método de Pago</label>
                                            <select id="filter_pago_metodo" class="form-select" autocomplete="off">
                                                <option value="">Todos los Métodos</option>
                                                <option value="Binance">Binance</option>
                                                <option value="Zelle">Zelle</option>
                                                <option value="Pago Móvil">Pago Móvil</option>
                                                <option value="Transferencia">Transferencia</option>
                                                <option value="Efectivo">Efectivo</option>
                                            </select>
                                        </div>
                                        <div class="col-12 col-sm-6 col-xl-2">
                                            <label for="filter_pago_estado" class="form-label mb-1 fw-semibold small text-secondary">Estado del Pago</label>
                                            <select id="filter_pago_estado" class="form-select" autocomplete="off">
                                                <option value="">Todos los Estados</option>
                                                <option value="REPORTADO">REPORTADO</option>
                                                <option value="EN_REVISION">EN REVISIÓN</option>
                                                <option value="VERIFICADO">VERIFICADO</option>
                                                <option value="OBSERVADO_RECHAZADO">OBSERVADO / RECHAZADO</option>
                                            </select>
                                        </div>
                                        <div class="col-6 col-sm-4 col-xl-2">
                                            <label for="filter_pago_desde" class="form-label mb-1 fw-semibold small text-secondary">Fecha Desde</label>
                                            <input type="date" id="filter_pago_desde" class="form-control" autocomplete="off">
                                        </div>
                                        <div class="col-6 col-sm-4 col-xl-2">
                                            <label for="filter_pago_hasta" class="form-label mb-1 fw-semibold small text-secondary">Fecha Hasta</label>
                                            <input type="date" id="filter_pago_hasta" class="form-control" autocomplete="off">
                                        </div>
                                        <div class="col-12 col-sm-4 col-xl-2 d-flex flex-wrap gap-2">
                                            <button type="submit" id="btnFiltrarPagos" class="btn btn-primary fw-semibold waba-filter-action-btn"><i class="fas fa-filter me-1"></i>Filtrar</button>
                                            <button type="button" id="btnLimpiarPagos" class="btn btn-outline-secondary waba-filter-action-btn"><i class="fas fa-eraser me-1"></i>Limpiar</button>
                                        </div>
                                    </form>
                                </div>
                            </div>

                            <!-- Tabla de Gestión de Pagos Generados -->
                            <div class="card shadow-sm border-0">
                                <div class="card-body">
                                    <div class="table-responsive">
                                        <table class="table table-hover table-striped align-middle mb-0 waba-responsive-table" id="tablaPagosGenerados">
                                            <thead class="table-dark">
                                                <tr>
                                                    <th># Pago / Intento</th>
                                                    <th>Sede / Sucursal</th>
                                                    <th>Facturas Cubiertas</th>
                                                    <th>Fecha Pago</th>
                                                    <th>Método / Referencia</th>
                                                    <th>Monto USD / Equiv. BCV</th>
                                                    <th>Estado / Trazabilidad</th>
                                                    <th class="text-end">Acciones</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                            </tbody>
                                        </table>
                                    </div>

                                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3" id="paginationPagosContainer" style="display:none !important;">
                                        <span class="text-muted small" id="lblTotalPagosRegistros">Mostrando 0 pagos</span>
                                        <nav>
                                            <ul class="pagination pagination-sm mb-0" id="ulPaginationPagos">
                                            </ul>
                                        </nav>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </main>
    </div>

    <?php
    define('STARFI_MODALS_ALLOWED', true);
    require __DIR__ . '/modals_waba_ordenes.php';
    ?>

    <script src="../../assets/js/jquery-3.7.1.min.js?v=<?= @filemtime(__DIR__ . '/../../assets/js/jquery-3.7.1.min.js') ?: 1 ?>"></script>
    <script src="../../assets/js/bootstrap.bundle.min.js?v=<?= @filemtime(__DIR__ . '/../../assets/js/bootstrap.bundle.min.js') ?: 1 ?>"></script>
    <script src="../../assets/js/sweetalert2.all.min.js?v=<?= @filemtime(__DIR__ . '/../../assets/js/sweetalert2.all.min.js') ?: 1 ?>"></script>
    <script src="funciones_waba_ordenes.js?v=<?= @filemtime(__DIR__ . '/funciones_waba_ordenes.js') ?: 1 ?>"></script>
</body>
</html>
