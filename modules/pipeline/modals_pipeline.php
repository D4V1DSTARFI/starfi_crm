<?php if (!defined('STARFI_MODALS_ALLOWED')) { http_response_code(403); exit('403 Forbidden'); } ?>
    <!-- Modal Crear / Editar Oportunidad Comercial -->
    <div class="modal fade" id="modalDealKanban" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content"
                style="border-radius: 20px; border: none; box-shadow: 0 20px 50px rgba(55,65,74,0.22);">
                <div class="modal-header border-0"
                    style="background: linear-gradient(135deg, #37414A 0%, #262D34 100%); color: white; border-radius: 20px 20px 0 0; padding: 18px 24px;">
                    <h5 class="modal-title fw-bold mb-0" id="modalDealTitle"><i
                            class="fa-solid fa-sack-dollar text-warning me-2"></i>Nueva Oportunidad Comercial</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"
                        aria-label="Close"></button>
                </div>
                <form id="formDealKanban" autocomplete="off" onsubmit="return false;">
                    <div class="modal-body p-4" style="background:#F8FAFC;">
                        <input type="hidden" id="dealIdInput" value="0">
                        <div class="row g-3">
                            <div class="col-12 col-md-8">
                                <label class="form-label small fw-bold text-dark">Título / Producto Cotizado *</label>
                                <input type="text" id="dealTituloInput" class="form-control" autocomplete="off"
                                    placeholder="Ej: 25 Láminas Mármol PVC + Instalación">
                            </div>
                            <div class="col-12 col-md-4">
                                <label class="form-label small fw-bold text-dark">Monto Estimado (USD) *</label>
                                <div class="input-group">
                                    <span class="input-group-text fw-bold bg-white text-success">$</span>
                                    <input type="number" step="0.01" min="0" id="dealMontoInput" autocomplete="off"
                                        class="form-control fw-bold" value="0.00">
                                    <span class="input-group-text small text-muted bg-light">USD</span>
                                </div>
                            </div>

                            <!-- Bloque Cliente (visible al crear) -->
                            <div class="col-12" id="dealClientBlock">
                                <div class="p-3 bg-white rounded-3 border">
                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <label class="form-label small fw-bold text-dark mb-0"><i
                                                class="fa-brands fa-whatsapp text-success me-1"></i>Cliente
                                            Vinculado</label>
                                        <div class="form-check form-switch mb-0">
                                            <input class="form-check-input" type="checkbox" id="chkNuevoProspecto">
                                            <label class="form-check-label small fw-semibold text-muted"
                                                for="chkNuevoProspecto">Registrar número nuevo</label>
                                        </div>
                                    </div>
                                    <div id="existingClientPane">
                                        <input type="text" id="searchClientInput" class="form-control form-control-sm mb-2"
                                            autocomplete="off"
                                            placeholder="Escribe nombre o WhatsApp para filtrar clientes...">
                                        <select id="dealClienteSelect" class="form-select form-select-sm" autocomplete="off"></select>
                                    </div>
                                    <div id="newClientPane" style="display:none;">
                                        <div class="row g-2">
                                            <div class="col-12 col-md-6">
                                                <input type="text" id="dealNuevoNombre" class="form-control form-control-sm"
                                                    autocomplete="off"
                                                    placeholder="Nombre del cliente (Ej: María Pérez)">
                                            </div>
                                            <div class="col-12 col-md-6">
                                                <input type="text" id="dealNuevoTelefono"
                                                    class="form-control form-control-sm" autocomplete="off"
                                                    placeholder="WhatsApp con código país (Ej: 584121234567)">
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="col-12 col-md-4">
                                <label class="form-label small fw-bold text-dark">Etapa del Embudo</label>
                                <select id="dealEtapaSelect" class="form-select" autocomplete="off">
                                    <option value="NUEVO_LEAD">📥 Nuevo Lead (20%)</option>
                                    <option value="COTIZADO">📄 Cotizado (45%)</option>
                                    <option value="EN_NEGOCIACION">🤝 En Negociación (70%)</option>
                                    <option value="PAGO_PENDIENTE">💳 Pago Pendiente (90%)</option>
                                    <option value="GANADO">🏆 Ganado (100%)</option>
                                    <option value="PERDIDO">❌ Perdido (0%)</option>
                                </select>
                            </div>

                            <?php if ($is_master): ?>
                                <div class="col-12 col-md-4">
                                    <label class="form-label small fw-bold text-dark">Sede</label>
                                    <select id="dealSedeSelect" class="form-select" autocomplete="off">
                                        <?php foreach ($sedes as $s): ?>
                                            <option value="<?= intval($s['id']) ?>"><?= htmlspecialchars($s['nombre_sede']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            <?php else: ?>
                                <input type="hidden" id="dealSedeSelect" value="<?= intval($id_sede_agente) ?>">
                            <?php endif; ?>

                            <?php if (!$is_operador): ?>
                                <div class="col-12 col-md-4">
                                    <label class="form-label small fw-bold text-dark">Asesor Responsable</label>
                                    <select id="dealAgenteSelect" class="form-select" autocomplete="off">
                                        <option value="0">-- Sin asignar --</option>
                                    </select>
                                </div>
                            <?php else: ?>
                                <input type="hidden" id="dealAgenteSelect" value="<?= intval($agente_id) ?>">
                            <?php endif; ?>

                            <div class="col-12" id="dealMotivoPerdidaWrap" style="display:none;">
                                <label class="form-label small fw-bold text-danger">Motivo de Pérdida</label>
                                <input type="text" id="dealMotivoPerdidaInput" class="form-control" autocomplete="off"
                                    placeholder="Ej: Precio fuera de presupuesto / Compró en otra tienda / Sin respuesta">
                            </div>

                            <div class="col-12">
                                <label class="form-label small fw-bold text-dark">Notas Comerciales / Seguimiento</label>
                                <textarea id="dealNotasInput" class="form-control" rows="2" autocomplete="off"
                                    placeholder="Detalles de medidas, condiciones de pago, fecha tentativa de compra..."></textarea>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer border-0 bg-white d-flex justify-content-between"
                        style="border-radius: 0 0 20px 20px; padding: 14px 24px;">
                        <div>
                            <?php if (!$is_operador): ?>
                                <button type="button" id="btnDeleteDeal" class="btn btn-outline-danger btn-sm rounded-pill px-3"
                                    style="display:none;">
                                    <i class="fa-solid fa-trash-can me-1"></i> Eliminar
                                </button>
                            <?php endif; ?>
                        </div>
                        <div class="d-flex gap-2">
                            <button type="button" class="btn btn-light border rounded-pill px-4"
                                data-bs-dismiss="modal">Cancelar</button>
                            <button type="button" id="btnSaveDealModal" class="btn text-white fw-bold rounded-pill px-4"
                                style="background:linear-gradient(135deg,#E85B14,#FF7A33); border:none;">
                                <i class="fa-solid fa-floppy-disk me-1"></i> Guardar Oportunidad
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>

<?php
require_once __DIR__ . '/../../core/services/CrmInstructivosService.php';
$es_master_instructivo_pipe = (intval($agente_id ?? 0) === 1 || ($rol_agente ?? '') === 'MASTER');
$specGuidePipeline = CrmInstructivosService::getGuideSpec('pipeline', $es_master_instructivo_pipe ? 'master' : 'sede');
?>
    <!-- ================================================================================= -->
    <!-- MODAL GUÍA / INSTRUCTIVO DE USO: PIPELINE KANBAN USD Y COTIZADOR PDF (OT 5/5)     -->
    <!-- ================================================================================= -->
    <div class="modal fade" id="modalInstructivoPipeline" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content border-0 shadow-lg" style="border-radius: 16px;">
                <div class="modal-header text-white py-3 px-3 px-md-4 d-flex flex-wrap align-items-center justify-content-between"
                    style="gap: 10px; background: linear-gradient(135deg, #0F172A 0%, #1E293B 100%); border-bottom: 3px solid #E85B14; border-radius: 16px 16px 0 0;">
                    <div class="d-flex align-items-center gap-3" style="min-width: 0; flex: 1 1 280px;">
                        <img src="../../docs/identidad_visual/logos/isologo_ni.png" alt="STARFI" style="height: 38px; width: auto; background:#ffffff; padding:3px; border-radius:8px;" class="flex-shrink-0">
                        <div style="min-width: 0;">
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <h5 class="modal-title fw-bold mb-0" style="font-size: 1.05rem;">
                                    <?= htmlspecialchars((string)($specGuidePipeline['title'] ?? 'Guía del Embudo de Ventas y Cotizador PDF'), ENT_QUOTES, 'UTF-8') ?>
                                </h5>
                                <span class="badge" style="background-color: #E85B14; font-size: 0.68rem;">
                                    <?= htmlspecialchars((string)($specGuidePipeline['edition_lbl'] ?? 'ASESOR / SEDE'), ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </div>
                            <small class="text-white-50 d-block">Guía operativa 100% Offline LAN para gestionar oportunidades Kanban USD, Cotizador Rápido PDF y seguimiento comercial.</small>
                        </div>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2 ms-auto">
                        <a href="../../ver_documento.php?tipo=instructivo_pipeline&amp;format=html" target="_blank" rel="noopener" class="btn btn-outline-light btn-sm fw-semibold">
                            <i class="fa-solid fa-print me-1"></i>Guía Imprimible HTML
                        </a>
                        <a href="../../ver_documento.php?tipo=instructivo_pipeline" target="_blank" rel="noopener" class="btn btn-outline-info btn-sm fw-semibold">
                            <i class="fa-solid fa-up-right-from-square me-1"></i>Abrir PDF
                        </a>
                        <a href="../../ver_documento.php?tipo=instructivo_pipeline&amp;download=1" class="btn btn-sm fw-bold text-white" style="background-color: #E85B14;">
                            <i class="fa-solid fa-download me-1"></i>Descargar Guía PDF
                        </a>
                        <?php if (!empty($es_master_instructivo_pipe)): ?>
                        <a href="../../ver_documento.php?tipo=instructivo_pipeline&amp;edicion=sede&amp;download=1" class="btn btn-outline-warning btn-sm fw-semibold" title="Descargar instructivo edición Gerente de Sede / Asesor">
                            <i class="fa-solid fa-file-arrow-down me-1"></i>PDF Sede
                        </a>
                        <?php endif; ?>
                        <button type="button" class="btn-close btn-close-white ms-1" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                    </div>
                </div>
                <div class="modal-body p-3 p-md-4" style="background-color: #F8FAFC;">
                    <div class="alert alert-light border shadow-sm mb-3 small" style="border-left: 4px solid #E85B14 !important;">
                        <i class="fa-solid fa-circle-info text-warning me-1"></i>
                        <?= htmlspecialchars((string)($specGuidePipeline['summary'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                    </div>
                    <div class="row g-3">
                        <?php foreach (($specGuidePipeline['sections'] ?? []) as $secP): ?>
                        <div class="col-12 col-lg-6">
                            <div class="card h-100 border shadow-sm" style="border-radius: 12px; overflow: hidden;">
                                <div class="px-3 py-2 fw-bold" style="background: #0F172A; color: #FDBA74; font-size: 0.74rem; letter-spacing: 0.03em;">
                                    <?= htmlspecialchars((string)($secP['badge'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                                </div>
                                <div class="card-body p-3 bg-white">
                                    <h6 class="fw-bold text-dark mb-2"><?= htmlspecialchars((string)($secP['title'] ?? ''), ENT_QUOTES, 'UTF-8') ?></h6>
                                    <ol class="small text-secondary ps-3 mb-0" style="line-height: 1.58;">
                                        <?php foreach (($secP['bullets'] ?? []) as $bulP): ?>
                                        <li class="mb-1"><?= htmlspecialchars((string)$bulP, ENT_QUOTES, 'UTF-8') ?></li>
                                        <?php endforeach; ?>
                                    </ol>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="modal-footer bg-white d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div class="d-inline-flex align-items-center gap-2 small text-muted fw-semibold">
                        <img src="../../docs/identidad_visual/logos/isologo_ni.png" alt="Generado por Starfi" style="height: 22px; width: auto;">
                        <span>Generado por Starfi · Documentación 100% Local (0 CDNs)</span>
                    </div>
                    <button type="button" class="btn btn-secondary btn-sm px-3" data-bs-dismiss="modal">Cerrar Guía</button>
                </div>
            </div>
        </div>
    </div>
