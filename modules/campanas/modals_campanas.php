<?php if (!defined('STARFI_MODALS_ALLOWED')) { http_response_code(403); exit('403 Forbidden'); } ?>
    <!-- MODAL 1: CONFIGURACIÓN DE LÍMITE Y RITMO DIARIO POR SEDE -->
    <div class="modal fade" id="modalFlujoSede" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 shadow-lg" style="border-radius: 16px;">
                <form id="formFlujoSede" autocomplete="off">
                    <div class="modal-header bg-dark text-white" style="border-radius: 16px 16px 0 0;">
                        <h6 class="modal-title fw-bold">
                            <i class="fa-solid fa-shield-halved text-warning me-2"></i>Límite y Ritmo Diario de la Sede
                        </h6>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body p-4">
                        <div class="alert alert-info small py-2 mb-3">
                            <i class="fa-solid fa-circle-info me-1"></i>
                            Proteja la reputación del número oficial de la sede definiendo un tope de mensajes diarios y la
                            pausa entre envíos para evitar bloqueos de Meta (Error 131049).
                        </div>

                        <div class="mb-3">
                            <label class="form-label small fw-bold" for="cfgLimiteDiario">Límite Máximo de Mensajes Diarios para esta Sede</label>
                            <input type="number" id="cfgLimiteDiario" class="form-control" min="10" max="100000"
                                value="250" autocomplete="off">
                            <small class="text-muted">Recomendado por nivel WABA: Tier Inicial = <code>250/día</code>, Nivel
                                Estándar = <code>1,000/día</code>.</small>
                        </div>

                        <div class="mb-0">
                            <label class="form-label small fw-bold" for="cfgCadenciaMs">Cadencia / Ritmo entre Mensajes (Anti-Spam)</label>
                            <select id="cfgCadenciaMs" class="form-select" autocomplete="off">
                                <option value="500">Rápido (0.5 segundos por mensaje)</option>
                                <option value="1000" selected>Seguro Recomendado (1.0 segundo por mensaje)</option>
                                <option value="2000">Conservador Anti-Bloqueo (2.0 segundos por mensaje)</option>
                                <option value="3500">Ultra-Cuidadoso (3.5 segundos por mensaje)</option>
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer bg-light">
                        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancelar</button>
                        <button type="button" class="btn btn-primary btn-sm fw-bold"
                            style="background-color: #E85B14; border-color: #E85B14;"
                            onclick="guardarConfiguracionFlujoSede()">
                            <i class="fa-solid fa-floppy-disk me-1"></i>Guardar Límite y Ritmo
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- MODAL 2: AUDITORÍA 360° DE DESTINATARIOS DE UNA CAMPAÑA (ENVIADOS, LEÍDOS, RESPUESTAS) -->
    <div class="modal fade" id="modalDetalleCampana" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content border-0 shadow-lg" style="border-radius: 16px;">
                <div class="modal-header bg-dark text-white" style="border-radius: 16px 16px 0 0;">
                    <div>
                        <h6 class="modal-title fw-bold mb-0" id="detTituloCampana">Detalle de Campaña</h6>
                        <small class="text-white-50" id="detSubtituloCampana"></small>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body p-4">
                    <!-- Embudo Visual de Conversión dentro del Modal -->
                    <div class="row g-2 mb-3" id="detFunnelResumenRow">
                        <div class="col-6 col-md-2">
                            <div class="p-2.5 px-3 rounded-3 border bg-light h-100">
                                <div class="text-muted small fw-bold text-uppercase" style="font-size: 0.66rem;">Enviados</div>
                                <div class="fs-5 fw-bold text-primary" id="detKpiEnviados">0</div>
                            </div>
                        </div>
                        <div class="col-6 col-md-2">
                            <div class="p-2.5 px-3 rounded-3 border bg-light h-100">
                                <div class="text-muted small fw-bold text-uppercase" style="font-size: 0.66rem;">Entregados</div>
                                <div class="fs-5 fw-bold text-dark" id="detKpiEntregados">0</div>
                            </div>
                        </div>
                        <div class="col-6 col-md-2">
                            <div class="p-2.5 px-3 rounded-3 border bg-light h-100">
                                <div class="text-muted small fw-bold text-uppercase" style="font-size: 0.66rem;">Leídos (Open)</div>
                                <div class="fs-5 fw-bold text-info" id="detKpiLeidos">0</div>
                            </div>
                        </div>
                        <div class="col-6 col-md-2">
                            <div class="p-2.5 px-3 rounded-3 border bg-light h-100">
                                <div class="text-muted small fw-bold text-uppercase" style="font-size: 0.66rem;">Respondidos</div>
                                <div class="fs-5 fw-bold text-success" id="detKpiRespondidos">0</div>
                            </div>
                        </div>
                        <div class="col-6 col-md-2">
                            <div class="p-2.5 px-3 rounded-3 border bg-light h-100">
                                <div class="text-muted small fw-bold text-uppercase" style="font-size: 0.66rem;">Fallidos</div>
                                <div class="fs-5 fw-bold text-danger" id="detKpiFallidos">0</div>
                            </div>
                        </div>
                        <div class="col-6 col-md-2">
                            <div class="p-2.5 px-3 rounded-3 border bg-light h-100">
                                <div class="text-muted small fw-bold text-uppercase" style="font-size: 0.66rem;">Inversión USD</div>
                                <div class="fs-5 fw-bold" style="color: #E85B14;" id="detKpiCosto">$0.00</div>
                            </div>
                        </div>
                    </div>

                    <div id="detBannerAnulacionModal" class="d-none mb-3"></div>

                    <!-- Filtros rápidos dentro del modal + Buscador + Exportar CSV -->
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                        <div class="btn-group btn-group-sm flex-wrap" role="group" id="detGrupoFiltrosEstadoModal">
                            <button type="button" class="btn btn-outline-dark active"
                                onclick="filtrarTablaDestinatariosModal('TODOS', this)">Todos</button>
                            <button type="button" class="btn btn-outline-success"
                                onclick="filtrarTablaDestinatariosModal('RESPONDIDO', this)">Respondidos</button>
                            <button type="button" class="btn btn-outline-info"
                                onclick="filtrarTablaDestinatariosModal('LEIDO', this)">Leídos</button>
                            <button type="button" class="btn btn-outline-secondary"
                                onclick="filtrarTablaDestinatariosModal('PENDIENTE', this)">Pendientes</button>
                            <button type="button" class="btn btn-outline-danger"
                                onclick="filtrarTablaDestinatariosModal('FALLIDO', this)">Fallidos</button>
                            <button type="button" class="btn btn-outline-dark"
                                onclick="filtrarTablaDestinatariosModal('CANCELADO', this)">Cancelados</button>
                        </div>
                        <div class="d-flex flex-wrap align-items-center gap-2 ms-auto">
                            <div class="input-group input-group-sm" style="width: 240px;">
                                <span class="input-group-text bg-white text-muted"><i class="fa-solid fa-magnifying-glass"></i></span>
                                <input type="text" id="detInputBuscarModal" class="form-control" autocomplete="off" placeholder="Buscar cliente, tlf o sede..." oninput="buscarEnDestinatariosModal(this.value)">
                            </div>
                            <select id="detSelectPageSizeModal" class="form-select form-select-sm" style="width: auto;" autocomplete="off" onchange="cambiarPageSizeDestinatariosModal(this.value)">
                                <option value="10" selected>10 / pág.</option>
                                <option value="25">25 / pág.</option>
                                <option value="50">50 / pág.</option>
                                <option value="100">100 / pág.</option>
                            </select>
                            <button type="button" class="btn btn-sm btn-outline-success fw-semibold" onclick="exportarDestinatariosCampanaCsv()">
                                <i class="fa-solid fa-file-csv me-1"></i>Exportar CSV
                            </button>
                        </div>
                    </div>

                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0" style="font-size: 0.84rem;">
                            <thead class="table-light">
                                <tr>
                                    <th>Cliente</th>
                                    <th>Sede Cliente</th>
                                    <th>Teléfono</th>
                                    <th class="text-center">Estado</th>
                                    <th>Enviado / Tanda</th>
                                    <th>Leído (Apertura)</th>
                                    <th>Respuesta / Detalle Meta</th>
                                    <th class="text-end">Acción</th>
                                </tr>
                            </thead>
                            <tbody id="tbodyDetalleDestinatarios"></tbody>
                        </table>
                    </div>

                    <!-- Barra de Paginación del Modal de Destinatarios -->
                    <div class="d-flex flex-wrap justify-content-between align-items-center pt-3 mt-2 border-top gap-2" style="font-size: 0.8rem;">
                        <span class="text-muted fw-semibold" id="detResumenModal">Mostrando 0 de 0 destinatarios</span>
                        <div class="d-flex align-items-center gap-1" id="detControlesPaginacionModal"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- MODAL 3: DIÁLOGO CORPORATIVO DE CONFIRMACIÓN Y NOTIFICACIONES STARFI -->
    <div class="modal fade" id="modalStarfiDialog" tabindex="-1" data-bs-backdrop="static" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content starfi-dialog-card">
                <div class="starfi-dialog-header d-flex align-items-center justify-content-between">
                    <div class="d-flex align-items-center gap-3">
                        <div id="starfiDialogIcon" class="starfi-dialog-icon-circle" style="background: rgba(232, 91, 20, 0.2); color: #FB923C;">
                            <i class="fa-solid fa-bullhorn"></i>
                        </div>
                        <div>
                            <span id="starfiDialogBadge" class="badge mb-1" style="background-color: #E85B14; font-size: 0.68rem;">CONFIRMACIÓN DE CAMPAÑA</span>
                            <h6 class="mb-0 fw-bold text-white" id="starfiDialogTitle">Confirmar Operación</h6>
                        </div>
                    </div>
                    <button type="button" class="btn-close btn-close-white" id="btnStarfiDialogCloseX"></button>
                </div>
                <div class="modal-body p-4" id="starfiDialogBody" style="font-size: 0.9rem; color: #334155;">
                </div>
                <div class="modal-footer bg-light border-top px-4 py-3 d-flex justify-content-end gap-2">
                    <button type="button" class="btn btn-outline-secondary fw-semibold px-3" id="btnStarfiDialogCancel" style="border-radius: 10px;">
                        Cancelar
                    </button>
                    <button type="button" class="btn text-white fw-bold px-4" id="btnStarfiDialogConfirm" style="background-color: #E85B14; border-radius: 10px;">
                        Confirmar
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- MODAL 4: [IA-03] CONSTRUCTOR Y CLONADOR DE PLANTILLAS OFICIALES META (POST /{waba_id}/message_templates) -->
    <div class="modal fade" id="modalMetaTemplateBuilder" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content border-0 shadow-lg" style="border-radius: 18px;">
                <div class="modal-header bg-dark text-white" style="border-radius: 18px 18px 0 0;">
                    <div class="d-flex align-items-center gap-2">
                        <i class="fa-brands fa-meta text-info fs-4"></i>
                        <div>
                            <h6 class="modal-title fw-bold mb-0">Constructor y Clonador Oficial de Plantillas Meta WABA</h6>
                            <small class="text-white-50">Publica vía <code>POST /{waba_id}/message_templates</code> y clona plantillas entre sedes sin salir del CRM</small>
                        </div>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body p-4">
                    <ul class="nav nav-pills mb-3 gap-2" id="tabsMetaBuilder" role="tablist">
                        <li class="nav-item" role="presentation">
                            <button class="nav-link active fw-bold btn-sm px-3" id="tabBtnCrearTpl" data-bs-toggle="pill" data-bs-target="#paneCrearMetaTpl" type="button" role="tab">
                                <i class="fa-solid fa-plus-circle me-1"></i>1. Crear Nueva Plantilla Oficial
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link fw-bold btn-sm px-3" id="tabBtnClonarTpl" data-bs-toggle="pill" data-bs-target="#paneClonarMetaTpl" type="button" role="tab" onclick="cargarPlantillasOrigenClonador()">
                                <i class="fa-solid fa-clone me-1"></i>2. Clonar Plantilla entre Sedes
                            </button>
                        </li>
                    </ul>

                    <div class="tab-content">
                        <!-- PESTAÑA 1: CREAR NUEVA PLANTILLA OFICIAL META -->
                        <div class="tab-pane fade show active" id="paneCrearMetaTpl" role="tabpanel">
                            <form id="formMetaTemplateBuilder" autocomplete="off">
                                <div class="row g-3">
                                    <div class="col-12 col-lg-7">
                                        <div class="row g-2 mb-2">
                                            <div class="col-12 col-md-5">
                                                <label class="form-label small fw-bold mb-1">Nombre Técnico (snake_case) *</label>
                                                <input type="text" id="mtbName" autocomplete="off" class="form-control form-control-sm font-monospace" placeholder="ej: promo_fin_de_mes" oninput="normalizarInputNombrePlantilla(this); actualizarPreviewConstructorMeta();">
                                            </div>
                                            <div class="col-6 col-md-4">
                                                <label class="form-label small fw-bold mb-1">Categoría Meta *</label>
                                                <select id="mtbCategory" class="form-select form-select-sm" autocomplete="off" onchange="actualizarPreviewConstructorMeta()">
                                                    <option value="MARKETING" selected>MARKETING (Promocional)</option>
                                                    <option value="UTILITY">UTILITY (Transaccional / Seguimiento)</option>
                                                </select>
                                            </div>
                                            <div class="col-6 col-md-3">
                                                <label class="form-label small fw-bold mb-1">Idioma *</label>
                                                <select id="mtbLanguage" class="form-select form-select-sm" autocomplete="off">
                                                    <option value="es" selected>Español (es)</option>
                                                    <option value="es_LA">Español LATAM (es_LA)</option>
                                                    <option value="en_US">Inglés (en_US)</option>
                                                </select>
                                            </div>
                                        </div>

                                        <div class="row g-2 mb-2">
                                            <div class="col-12 col-md-4">
                                                <label class="form-label small fw-bold mb-1">Cabecera (Header)</label>
                                                <select id="mtbHeaderFormat" class="form-select form-select-sm" autocomplete="off" onchange="actualizarPreviewConstructorMeta()">
                                                    <option value="NONE" selected>Sin cabecera</option>
                                                    <option value="TEXT">Texto corto (máx. 60 car.)</option>
                                                </select>
                                            </div>
                                            <div class="col-12 col-md-8 d-none" id="mtbHeaderTextWrap">
                                                <label class="form-label small fw-bold mb-1">Texto de Cabecera</label>
                                                <input type="text" id="mtbHeaderText" autocomplete="off" class="form-control form-control-sm" maxlength="60" placeholder="Ej: Novedades STARFI {{1}}" oninput="actualizarPreviewConstructorMeta()">
                                            </div>
                                        </div>

                                        <div class="mb-2">
                                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-1 mb-1">
                                                <label class="form-label small fw-bold mb-0">Cuerpo del Mensaje (Body) *</label>
                                                <div class="d-flex align-items-center gap-1">
                                                    <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" style="font-size:0.7rem;" onclick="insertarVariableMtb('{{1}}')">+ {{1}}</button>
                                                    <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" style="font-size:0.7rem;" onclick="insertarVariableMtb('{{2}}')">+ {{2}}</button>
                                                    <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" style="font-size:0.7rem;" onclick="insertarVariableMtb('{{3}}')">+ {{3}}</button>
                                                    <button type="button" id="btnMtbDraftIa" class="btn btn-sm py-0 px-2 text-white fw-bold" style="font-size:0.7rem; background: linear-gradient(135deg, #6D28D9, #8B5CF6);" onclick="redactarCuerpoPlantillaConIa()">
                                                        <i class="fa-solid fa-wand-magic-sparkles me-1"></i>Redactar con IA
                                                    </button>
                                                </div>
                                            </div>
                                            <textarea id="mtbBody" autocomplete="off" class="form-control form-control-sm" rows="4" placeholder="Hola {{1}}, te escribimos de {{2}} para informarte sobre {{3}}." oninput="renderizarInputsEjemplosMtb(); actualizarPreviewConstructorMeta();">Hola {{1}}, te saludamos de {{2}}. Queremos compartirte {{3}}. Responde este mensaje si deseas atención inmediata.</textarea>
                                            <small class="text-muted" style="font-size:0.7rem;">Meta exige no colocar variables <code>{{1}}</code> ni al inicio exacto ni al final exacto de la oración.</small>
                                        </div>

                                        <div id="mtbExamplesBox" class="p-2.5 px-3 rounded-3 border bg-light mb-2"></div>

                                        <div class="row g-2 mb-2">
                                            <div class="col-12 col-md-5">
                                                <label class="form-label small fw-bold mb-1">Pie de Mensaje (Footer opcional)</label>
                                                <input type="text" id="mtbFooter" autocomplete="off" class="form-control form-control-sm" maxlength="60" placeholder="Ej: Responde STOP para baja" oninput="actualizarPreviewConstructorMeta()">
                                            </div>
                                            <div class="col-6 col-md-3">
                                                <label class="form-label small fw-bold mb-1">Botón Interactivo</label>
                                                <select id="mtbBtn1Type" class="form-select form-select-sm" autocomplete="off" onchange="actualizarPreviewConstructorMeta()">
                                                    <option value="NONE">Sin botón</option>
                                                    <option value="QUICK_REPLY" selected>Respuesta Rápida</option>
                                                    <option value="URL">Enlace Web (https)</option>
                                                </select>
                                            </div>
                                            <div class="col-6 col-md-4" id="mtbBtn1TextWrap">
                                                <label class="form-label small fw-bold mb-1">Texto del Botón</label>
                                                <input type="text" id="mtbBtn1Text" autocomplete="off" class="form-control form-control-sm" maxlength="25" value="Quiero más info" oninput="actualizarPreviewConstructorMeta()">
                                            </div>
                                            <div class="col-12 d-none" id="mtbBtn1UrlWrap">
                                                <label class="form-label small fw-bold mb-1">URL Destino (https://)</label>
                                                <input type="text" id="mtbBtn1Url" autocomplete="off" class="form-control form-control-sm" placeholder="https://tuempresa.com/catalogo">
                                            </div>
                                        </div>

                                        <div class="p-2.5 px-3 rounded-3 border bg-light">
                                            <div class="d-flex justify-content-between align-items-center mb-1">
                                                <label class="form-label small fw-bold text-dark mb-0"><i class="fa-solid fa-store text-primary me-1"></i>Sedes WABA Destino donde se creará:</label>
                                                <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none fw-bold" style="font-size:0.72rem;" id="btnMtbSelectAllSedes" onclick="toggleTodasSedesMetaBuilder('mtbTargetSedesList')">Seleccionar todas</button>
                                            </div>
                                            <div id="mtbTargetSedesList" class="d-flex flex-wrap gap-2 mt-1"></div>
                                        </div>
                                    </div>

                                    <div class="col-12 col-lg-5">
                                        <div class="p-3 rounded-3 border bg-light h-100 d-flex flex-column justify-content-between">
                                            <div>
                                                <div class="small fw-bold text-secondary mb-2"><i class="fa-brands fa-whatsapp text-success me-1"></i>Vista Previa Oficial WhatsApp</div>
                                                <div class="wa-phone-mockup">
                                                    <div class="wa-phone-header">
                                                        <div class="wa-phone-avatar"><i class="fa-brands fa-whatsapp"></i></div>
                                                        <div>
                                                            <div class="fw-bold" style="font-size:0.82rem;">Vista Previa Plantilla</div>
                                                            <div style="font-size:0.68rem; opacity:0.85;">Graph API v23.0</div>
                                                        </div>
                                                    </div>
                                                    <div class="wa-preview-frame">
                                                        <div class="wa-bubble" id="mtbLivePreviewBubble"></div>
                                                    </div>
                                                </div>
                                                <div id="mtbCreateResultsBox" class="mt-3"></div>
                                            </div>
                                            <div class="mt-3 d-grid">
                                                <button type="button" id="btnSubmitCreateMetaTpl" class="btn fw-bold text-white py-2" style="background-color:#E85B14; border-radius:10px;" onclick="enviarNuevaPlantillaOficialMeta()">
                                                    <i class="fa-solid fa-cloud-arrow-up me-1"></i>Enviar Plantilla a Revisión en Meta
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </form>
                        </div>

                        <!-- PESTAÑA 2: CLONAR PLANTILLA EXISTENTE ENTRE SEDES -->
                        <div class="tab-pane fade" id="paneClonarMetaTpl" role="tabpanel">
                            <form id="formMetaTemplateCloner" autocomplete="off">
                                <div class="row g-3">
                                    <div class="col-12 col-lg-6">
                                        <div class="mb-2">
                                            <label class="form-label small fw-bold mb-1">1. Sede Origen (de donde se copiará la plantilla)</label>
                                            <div class="input-group input-group-sm">
                                                <select id="mtcSourceSede" class="form-select" autocomplete="off" onchange="cargarPlantillasOrigenClonador()"></select>
                                                <button type="button" class="btn btn-outline-secondary" onclick="cargarPlantillasOrigenClonador()" title="Sincronizar con Meta">
                                                    <i class="fa-solid fa-rotate"></i>
                                                </button>
                                            </div>
                                        </div>
                                        <div class="mb-2">
                                            <label class="form-label small fw-bold mb-1">2. Plantilla Oficial a Clonar</label>
                                            <select id="mtcSourceTemplate" class="form-select form-select-sm" autocomplete="off" onchange="seleccionarPlantillaClonador()"></select>
                                        </div>
                                        <div class="mb-2">
                                            <label class="form-label small fw-bold mb-1">3. Nombre en Sedes Destino (snake_case)</label>
                                            <input type="text" id="mtcTargetName" autocomplete="off" class="form-control form-control-sm font-monospace" oninput="normalizarInputNombrePlantilla(this)">
                                        </div>
                                        <div class="p-2.5 px-3 rounded-3 border bg-light">
                                            <div class="d-flex justify-content-between align-items-center mb-1">
                                                <label class="form-label small fw-bold text-dark mb-0">4. Sedes Destino donde se clonará:</label>
                                                <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none fw-bold" style="font-size:0.72rem;" onclick="toggleTodasSedesMetaBuilder('mtcTargetSedesList')">Seleccionar todas</button>
                                            </div>
                                            <div id="mtcTargetSedesList" class="d-flex flex-wrap gap-2 mt-1"></div>
                                        </div>
                                    </div>
                                    <div class="col-12 col-lg-6">
                                        <div class="p-3 rounded-3 border bg-light h-100 d-flex flex-column justify-content-between">
                                            <div>
                                                <div class="small fw-bold text-secondary mb-2"><i class="fa-solid fa-eye text-primary me-1"></i>Estructura Detectada a Clonar</div>
                                                <div id="mtcClonePreviewBox" class="p-3 rounded-3 bg-white border small text-dark" style="min-height:130px;">
                                                    Seleccione una sede y plantilla origen para inspeccionar su estructura.
                                                </div>
                                                <div id="mtcResultsContainer" class="mt-3"></div>
                                            </div>
                                            <div class="mt-3 d-grid">
                                                <button type="button" id="btnSubmitCloneMetaTpl" class="btn btn-primary fw-bold py-2" style="border-radius:10px;" onclick="ejecutarClonacionPlantillaMeta()">
                                                    <i class="fa-solid fa-clone me-1"></i>Clonar Plantilla en Sedes Seleccionadas
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- MODAL 5: [IA-04] CONFIGURAR Y EJECUTAR REGLA DRIP REMARKETING EN CAMPAÑA -->
    <div class="modal fade" id="modalConfigDripCampana" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 shadow-lg" style="border-radius: 16px;">
                <form id="formConfigDripCampana" autocomplete="off">
                    <input type="hidden" id="mdlDripCampanaId" value="0">
                    <div class="modal-header bg-dark text-white" style="border-radius: 16px 16px 0 0;">
                        <div>
                            <h6 class="modal-title fw-bold mb-0"><i class="fa-solid fa-arrows-spin text-info me-2"></i>Secuencia Drip Remarketing</h6>
                            <small class="text-white-50" id="mdlDripSubtituloCampana">Seguimiento automático a leídos sin respuesta</small>
                        </div>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body p-4">
                        <div class="form-check form-switch mb-3 p-2.5 px-3 rounded-3 border bg-light">
                            <input class="form-check-input ms-0 me-2" type="checkbox" id="mdlDripActivo">
                            <label class="form-check-label fw-bold small text-dark" for="mdlDripActivo">
                                Activar Regla Automática en Cron para esta campaña
                            </label>
                        </div>
                        <div class="row g-2 mb-3">
                            <div class="col-5">
                                <label class="form-label small fw-bold mb-1">Horas sin respuesta tras LEÍDO</label>
                                <input type="number" id="mdlDripHoras" autocomplete="off" class="form-control form-control-sm fw-bold" min="1" max="720" value="24">
                            </div>
                            <div class="col-7">
                                <label class="form-label small fw-bold mb-1">Acción al cumplirse el plazo</label>
                                <select id="mdlDripAccion" class="form-select form-select-sm fw-semibold" autocomplete="off">
                                    <option value="ASIGNAR_ASESOR">👤 Asignar a Vendedor (Round-Robin)</option>
                                    <option value="REIMPACTAR_PLANTILLA">📲 Re-impactar con Plantilla Meta</option>
                                    <option value="AMBOS">🚀 Re-impactar + Asignar a Vendedor</option>
                                </select>
                            </div>
                        </div>
                        <div class="mb-2">
                            <label class="form-label small fw-bold mb-1">Plantilla Oficial de Re-impacto</label>
                            <select id="mdlDripTemplate" class="form-select form-select-sm" autocomplete="off"></select>
                        </div>
                        <div class="mb-2">
                            <label class="form-label small fw-bold mb-1">Mensaje de Seguimiento ({{2}})</label>
                            <textarea id="mdlDripParamTexto" autocomplete="off" class="form-control form-control-sm" rows="2" placeholder="vimos que leíste nuestra información y queremos saber si podemos ayudarte con precios o disponibilidad..."></textarea>
                        </div>
                        <div id="mdlDripResultadoBox" class="mt-2"></div>
                    </div>
                    <div class="modal-footer bg-light d-flex justify-content-between">
                        <button type="button" id="btnEjecutarDripAhoraModal" class="btn btn-outline-primary btn-sm fw-bold" onclick="ejecutarDripCampanaAhora()">
                            <i class="fa-solid fa-bolt me-1"></i>Evaluar Vencidos Ahora
                        </button>
                        <div class="d-flex gap-2">
                            <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cerrar</button>
                            <button type="button" id="btnGuardarReglaDripModal" class="btn btn-sm fw-bold text-white" style="background-color:#E85B14;" onclick="guardarReglaDripModal()">
                                <i class="fa-solid fa-floppy-disk me-1"></i>Guardar Regla Drip
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <?php if (!empty($puede_ver_manual_campanas)): ?>
    <!-- MODAL 6: MANUAL DE USUARIO DINÁMICO FILTRADO SEGÚN ROL (MASTER vs ADMINISTRADOR) -->
    <div class="modal fade" id="modalManualCampanasRol" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content border-0 shadow-lg" style="border-radius: 16px;">
                <div class="modal-header text-white py-3 px-3 px-md-4 d-flex flex-wrap align-items-center justify-content-between" style="gap: 10px; background: linear-gradient(135deg, #0F172A 0%, #1E293B 100%); border-bottom: 3px solid #E85B14; border-radius: 16px 16px 0 0;">
                    <div class="d-flex align-items-center gap-3" style="min-width: 0; flex: 1 1 280px;">
                        <img src="../../docs/identidad_visual/logos/isologo_ni.png" alt="STARFI" style="height: 38px; width: auto; background:#ffffff; padding:3px; border-radius:8px;" class="flex-shrink-0">
                        <div style="min-width: 0;">
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <h6 class="modal-title fw-bold mb-0">Guía / Instructivo Paso a Paso — Difusión Masiva WABA</h6>
                                <span class="badge" style="background-color: #E85B14; font-size: 0.68rem;">
                                    Edición Rol: <?= !empty($es_master_manual) ? 'MASTER (Global Multi-Sede)' : 'GERENTE DE SEDE / ASESOR' ?>
                                </span>
                            </div>
                            <small class="text-white-50 d-block">
                                <?php if (!empty($es_master_manual)): ?>
                                    Gobierno global WABA, cuotas multi-sede, clonador maestro y control en caliente (Pausar, Reanudar y Anular).
                                <?php else: ?>
                                    Guía práctica 100% Offline LAN para crear campañas, usar Pausar/Reanudar/Anular en vivo y cerrar ventas en tu sede.
                                <?php endif; ?>
                            </small>
                        </div>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2 ms-auto">
                        <a href="../../ver_documento.php?tipo=instructivo_campanas&amp;format=html" target="_blank" rel="noopener" class="btn btn-outline-light btn-sm fw-semibold">
                            <i class="fa-solid fa-print me-1"></i>Guía HTML Offline
                        </a>
                        <a href="../../ver_documento.php?tipo=instructivo_campanas" target="_blank" rel="noopener" class="btn btn-outline-info btn-sm fw-semibold">
                            <i class="fa-solid fa-up-right-from-square me-1"></i>Abrir Guía PDF
                        </a>
                        <a href="../../ver_documento.php?tipo=instructivo_campanas&amp;download=1" class="btn btn-sm fw-bold text-white" style="background-color: #E85B14;">
                            <i class="fa-solid fa-download me-1"></i>Descargar Guía PDF
                        </a>
                        <?php if (!empty($es_master_manual)): ?>
                        <a href="../../ver_documento.php?tipo=instructivo_campanas&amp;edicion=sede&amp;download=1" class="btn btn-outline-light btn-sm fw-semibold" style="border-color:#fdba74; color:#fdba74;" title="Descargar instructivo edición Gerente de Sede / Asesor">
                            <i class="fa-solid fa-file-arrow-down me-1"></i>PDF Sede
                        </a>
                        <?php endif; ?>
                        <?php if (!empty($es_rol_manual_pdf_ilustrado)): ?>
                        <a href="../../ver_documento.php?tipo=manual_campanas&amp;download=1" class="btn btn-outline-warning btn-sm fw-semibold" title="Descargar Manual Ilustrado de 8 páginas para <?= !empty($es_master_manual) ? 'MASTER' : 'ADMINISTRADOR' ?>">
                            <i class="fa-solid fa-file-pdf me-1"></i>Manual Ilustrado
                        </a>
                        <?php endif; ?>
                        <button type="button" class="btn-close btn-close-white ms-1" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                    </div>
                </div>

                <div class="modal-body p-4" style="background-color: #F8FAFC;">
                    <!-- Navegación rápida por capítulos -->
                    <ul class="nav nav-pills gap-2 mb-4 p-2 bg-white rounded-3 border shadow-sm" id="tabsManualCampanasRol" role="tablist" style="font-size: 0.8rem;">
                        <li class="nav-item" role="presentation">
                            <button class="nav-link active fw-bold py-1.5 px-3" data-bs-toggle="pill" data-bs-target="#manTab1" type="button" role="tab">
                                1. <?= !empty($es_master_manual) ? 'Gobierno Multi-Sede' : 'Panel de Tu Sede' ?>
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link fw-bold py-1.5 px-3" data-bs-toggle="pill" data-bs-target="#manTab2" type="button" role="tab">
                                2. Paso 1: Mensaje &amp; Flyer
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link fw-bold py-1.5 px-3" data-bs-toggle="pill" data-bs-target="#manTab3" type="button" role="tab">
                                3. Paso 2: Audiencia &amp; CSV
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link fw-bold py-1.5 px-3" data-bs-toggle="pill" data-bs-target="#manTab4" type="button" role="tab">
                                4. Paso 3: Costos &amp; Drip
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link fw-bold py-1.5 px-3" data-bs-toggle="pill" data-bs-target="#manTab5" type="button" role="tab">
                                5. Aprobar &amp; Control en Vivo
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link fw-bold py-1.5 px-3" data-bs-toggle="pill" data-bs-target="#manTabHotControl" type="button" role="tab">
                                6. Pausar, Reanudar &amp; Anular
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link fw-bold py-1.5 px-3" data-bs-toggle="pill" data-bs-target="#manTab6" type="button" role="tab">
                                7. Plantillas con IA
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link fw-bold py-1.5 px-3" data-bs-toggle="pill" data-bs-target="#manTab7" type="button" role="tab">
                                8. Auditoría 360° &amp; Estados
                            </button>
                        </li>
                    </ul>

                    <div class="tab-content">
                        <!-- CAPÍTULO 1 (DIFERENCIADO POR ROL) -->
                        <div class="tab-pane fade show active" id="manTab1" role="tabpanel">
                            <?php if (!empty($es_master_manual)): ?>
                                <div class="bg-white p-3 rounded-3 border mb-3 text-center">
                                    <img src="../../assets/img/manuales/camp_master_vista.png" alt="Gobierno Multi-Sede Master" class="img-fluid rounded border">
                                </div>
                                <div class="row g-2 small">
                                    <div class="col-md-6"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-warning h-100"><strong>① Selector Maestro Multi-Sede (Exclusivo MASTER):</strong> Alterna en caliente entre todas las sedes y números oficiales WABA del grupo.</div></div>
                                    <div class="col-md-6"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-warning h-100"><strong>⑥ Seguro Inicial (<code>id_sede = 0</code>):</strong> El panel inicia bloqueado hasta elegir la sede emisora para impedir disparos accidentales desde otra línea.</div></div>
                                    <div class="col-md-6"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-warning h-100"><strong>② y ④ Calibración de Tier y Cadencia:</strong> Configura en <em>Límite y Ritmo Diario</em> el tope según el Tier Meta (<code>250</code>, <code>1,000</code>, <code>10,000/día</code>) y pausa anti-spam (<code>1.0s/msg</code>).</div></div>
                                    <div class="col-md-6"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-warning h-100"><strong>⑤ Supervisión Financiera:</strong> Audita entregas, aperturas, respuestas y facturación acumulada real por sucursal (con la comisión de <code>waba_tarifas_sede</code>).</div></div>
                                </div>
                            <?php else: ?>
                                <div class="bg-white p-3 rounded-3 border mb-3 text-center">
                                    <img src="../../assets/img/manuales/camp_admin_vista.png" alt="Panel Administrador Sede" class="img-fluid rounded border">
                                </div>
                                <div class="row g-2 small">
                                    <div class="col-md-6"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-warning h-100"><strong>① Tu Sede Vinculada Automáticamente:</strong> Tu línea oficial de WhatsApp ya aparece cargada en <em>Modo Exclusivo de tu Sede</em> sin riesgo de mezclar datos con otras sucursales.</div></div>
                                    <div class="col-md-6"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-warning h-100"><strong>② Medidor Diario Anti-Bloqueo:</strong> Revisa cuántos mensajes llevas enviados hoy frente al límite diario seguro de tu línea y tu ritmo por segundo.</div></div>
                                    <div class="col-md-6"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-warning h-100"><strong>③ y ④ Controles Superiores:</strong> Crea nuevas plantillas oficiales con IA para tu sede o revisa el <em>Límite y Ritmo Diario</em>.</div></div>
                                    <div class="col-md-6"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-warning h-100"><strong>⑤–⑧ Trabajo en 3 Paneles:</strong> Arma la campaña a la izquierda, mírala en vivo en el teléfono central y apruébala/audítala a la derecha.</div></div>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- CAPÍTULO 2: PASO 1 -->
                        <div class="tab-pane fade" id="manTab2" role="tabpanel">
                            <div class="bg-white p-3 rounded-3 border mb-3 text-center">
                                <img src="../../assets/img/manuales/camp_shared_paso1.png" alt="Paso 1 Mensaje y Simulador" class="img-fluid rounded border">
                            </div>
                            <div class="row g-2 small">
                                <div class="col-md-6"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-warning h-100"><strong>① y ② Nombre y Plantilla Meta:</strong> Escribe un nombre interno identificativo y selecciona una plantilla aprobada (<code>MARKETING</code> para promociones o <code>UTILITY</code> para avisos operativos).</div></div>
                                <div class="col-md-6"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-warning h-100"><strong>③ Variables Dinámicas (<code>{{1}}</code>, <code>{{2}}</code>):</strong> Usa <strong>Nombre Cliente (<code>@NOMBRE_CLIENTE</code>)</strong> para personalizar automáticamente cada envío, sin saltos de línea dentro de las variables.</div></div>
                                <div class="col-md-6"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-warning h-100"><strong>④ Flyer de Cabecera:</strong> Sube imagen <code>JPG</code>, <code>PNG</code> o <code>WEBP</code> (máx. 5 MB); si no adjuntas una, el sistema usa automáticamente el Logo Oficial de la Sede.</div></div>
                                <div class="col-md-6"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-warning h-100"><strong>⑤ Simulador WhatsApp:</strong> Comprueba en tiempo real cómo se verá la burbuja en el celular del destinatario antes de avanzar.</div></div>
                            </div>
                        </div>

                        <!-- CAPÍTULO 3: PASO 2 (DIFERENCIADO POR ROL) -->
                        <div class="tab-pane fade" id="manTab3" role="tabpanel">
                            <?php if (!empty($es_master_manual)): ?>
                                <div class="bg-white p-3 rounded-3 border mb-3 text-center">
                                    <img src="../../assets/img/manuales/camp_master_audiencia.png" alt="Paso 2 Audiencia Master" class="img-fluid rounded border">
                                </div>
                                <div class="row g-2 small">
                                    <div class="col-md-6"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-warning h-100"><strong>① y ② Difusión Nacional con Cuota por Sede (Exclusivo MASTER):</strong> Accede a <em>Cartera Completa (Global)</em> y usa <code>50/sede</code>, <code>100/sede</code> o <code>250/sede</code> para repartir impactos equitativamente entre todas las sucursales.</div></div>
                                    <div class="col-md-6"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-warning h-100"><strong>③ Escudo Anti-Fatiga 24h (Error 131049):</strong> Excluye automáticamente contactos impactados en las últimas 24h sin respuesta para cuidar la calidad de todas las líneas.</div></div>
                                    <div class="col-md-12"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-warning"><strong>④ y ⑤ Lista Manual CSV / Excel:</strong> Pega listados externos con formato <code>Nombre, Telefono</code>; el sistema convierte automáticamente prefijos venezolanos (<code>0412/0414/0424/0416/0426</code> → <code>584...</code>) y descarta duplicados.</div></div>
                                </div>
                            <?php else: ?>
                                <div class="bg-white p-3 rounded-3 border mb-3 text-center">
                                    <img src="../../assets/img/manuales/camp_admin_audiencia.png" alt="Paso 2 Audiencia Sede" class="img-fluid rounded border">
                                </div>
                                <div class="row g-2 small">
                                    <div class="col-md-6"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-warning h-100"><strong>① y ③ Clientes de Tu Sede:</strong> Selecciona en 1 clic <em>Toda mi Sede</em>, <em>Activos 30 días</em> o <em>Ajustar a Cuota Hoy</em>, y filtra tus contactos por etiquetas comerciales.</div></div>
                                    <div class="col-md-6"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-warning h-100"><strong>② Escudo Anti-Fatiga Meta 24h:</strong> Mantén siempre activa esta casilla para no reenviar promos en menos de 24h a quien no ha respondido (evita el Error Meta <code>131049</code>).</div></div>
                                    <div class="col-md-12"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-warning"><strong>④ y ⑤ Pegar Lista desde Excel / Texto:</strong> Elige <em>Ingresar lista manual (CSV/Texto)</em> y pega <code>Nombre, Telefono</code> (ej. <code>Juan Perez, 04125551234</code>); el sistema formatea solo a <code>584...</code> y quita repetidos.</div></div>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- CAPÍTULO 4: PASO 3 (DIFERENCIADO POR ROL) -->
                        <div class="tab-pane fade" id="manTab4" role="tabpanel">
                            <?php if (!empty($es_master_manual)): ?>
                                <div class="bg-white p-3 rounded-3 border mb-3 text-center">
                                    <img src="../../assets/img/manuales/camp_master_plan.png" alt="Paso 3 Planificación Master" class="img-fluid rounded border">
                                </div>
                                <div class="row g-2 small">
                                    <div class="col-md-6"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-warning h-100"><strong>① Ajuste Exacto <code>[ N ] /Sede</code> (Exclusivo MASTER):</strong> Digita cualquier cuota exacta por sucursal mientras observas el impacto inmediato en tandas y presupuesto total USD.</div></div>
                                    <div class="col-md-6"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-warning h-100"><strong>②–⑤ Dosificación, Tope USD y Piloto Automático:</strong> Fija cuota diaria, hora de despacho, techo máximo en USD y deja activo <code>cron_campanas_autopilot.php</code>.</div></div>
                                    <div class="col-md-12"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-warning"><strong>⑥ Drip Remarketing + Disparo Manual:</strong> Automatiza re-impacto o asignación Round-Robin a quienes lean sin responder, o fuerza el barrido inmediato desde el historial con <strong>⚡ Evaluar Vencidos Ahora</strong>.</div></div>
                                </div>
                            <?php else: ?>
                                <div class="bg-white p-3 rounded-3 border mb-3 text-center">
                                    <img src="../../assets/img/manuales/camp_admin_plan.png" alt="Paso 3 Planificación Sede" class="img-fluid rounded border">
                                </div>
                                <div class="row g-2 small">
                                    <div class="col-md-6"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-warning h-100"><strong>①–④ Tandas Diarias, Tope USD y Piloto Automático:</strong> Define cuántos mensajes saldrán por día, a qué hora, tu presupuesto máximo en dólares y activa el envío diario automático.</div></div>
                                    <div class="col-md-6"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-warning h-100"><strong>⑤ y ⑥ Drip Remarketing y Registro Seguro:</strong> Programa seguimiento automático para quienes lean (<code>✓✓ azul</code>) sin responder y pulsa <strong>Registrar Campaña</strong> (queda lista para aprobar).</div></div>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- CAPÍTULO 5: APROBACIÓN Y CONSOLA EN VIVO -->
                        <div class="tab-pane fade" id="manTab5" role="tabpanel">
                            <div class="bg-white p-3 rounded-3 border mb-3 text-center">
                                <img src="../../assets/img/manuales/camp_shared_aprobacion.png" alt="Aprobación y Consola en Vivo" class="img-fluid rounded border">
                            </div>
                            <div class="row g-2 small">
                                <div class="col-md-6"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-warning h-100"><strong>① y ② Doble Llave de Seguridad:</strong> En la tabla de Historial pulsa <strong>✔ Aprobar</strong> (eligiendo entre <em>Enviar 1ª tanda AHORA en vivo</em> o <em>Esperar hora programada</em>) o <strong>✎ Editar</strong> para hacer ajustes previos.</div></div>
                                <div class="col-md-6"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-warning h-100"><strong>③ y ④ Consola en Vivo, Pausa y Anulación:</strong> Monitorea cada mensaje despachado en tiempo real y usa <strong>Pausar</strong> o <strong>Anular</strong> directamente desde la consola o el historial en caliente.</div></div>
                            </div>
                        </div>

                        <!-- CAPÍTULO 6 (NUEVO OT 3/5 & OT 5/5): CONTROL EN CALIENTE PAUSAR, REANUDAR Y ANULAR -->
                        <div class="tab-pane fade" id="manTabHotControl" role="tabpanel">
                            <div class="alert alert-light border shadow-sm mb-3 small" style="border-left: 4px solid #E85B14 !important;">
                                <strong><i class="fa-solid fa-bolt text-warning me-1"></i>Control Operativo en Caliente sobre Difusiones Activas (<code>FOR UPDATE</code>):</strong>
                                Desde el Historial/Monitor de Campañas o desde la Consola de Envío en Vivo puedes frenar, retomar o anular definitivamente cualquier campaña activa con protección instantánea en navegador y en <code>cron_campanas_autopilot.php</code>.
                            </div>
                            <div class="row g-3 small">
                                <div class="col-12 col-md-4">
                                    <div class="p-3 bg-white rounded-3 border border-start border-4 border-warning h-100 shadow-sm">
                                        <div class="fw-bold text-dark mb-1"><i class="fa-solid fa-circle-pause text-warning me-1"></i>1. Pausar Difusión Activa (<code>PAUSADA_MANUAL</code>)</div>
                                        <p class="text-secondary mb-0">Detiene en el acto el envío en curso tanto en la cola interactiva como en el Piloto Automático, <strong>conservando intactos todos los destinatarios <code>PENDIENTE</code></strong> y revirtiendo cualquier envío en vuelo sin <code>wamid</code> con costo <code>$0.0000 USD</code>.</p>
                                    </div>
                                </div>
                                <div class="col-12 col-md-4">
                                    <div class="p-3 bg-white rounded-3 border border-start border-4 border-success h-100 shadow-sm">
                                        <div class="fw-bold text-dark mb-1"><i class="fa-solid fa-circle-play text-success me-1"></i>2. Reanudar Difusión Pausada</div>
                                        <p class="text-secondary mb-0">Disponible sobre campañas en <code>PAUSADA_MANUAL</code>. Retoma exactamente los destinatarios <code>PENDIENTE</code> sin duplicar envíos previos, respetando el <strong>cupo diario restante de la sede</strong> y su cadencia anti-bloqueo.</p>
                                    </div>
                                </div>
                                <div class="col-12 col-md-4">
                                    <div class="p-3 bg-white rounded-3 border border-start border-4 border-danger h-100 shadow-sm">
                                        <div class="fw-bold text-dark mb-1"><i class="fa-solid fa-ban text-danger me-1"></i>3. Anular Difusión Activa (<code>ANULADA</code>)</div>
                                        <p class="text-secondary mb-0">Solicita confirmación con <strong>motivo obligatorio</strong>, pasa los destinatarios <code>PENDIENTE</code>/<code>PROCESANDO</code> (sin <code>wamid</code>) a <code>CANCELADO</code> con <strong><code>costo_usd = $0.0000 USD</code></strong>, recalcula métricas reales y <strong>libera al instante la cuota diaria</strong> de la sede.</p>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- CAPÍTULO 6: PLANTILLAS META -->
                        <div class="tab-pane fade" id="manTab6" role="tabpanel">
                            <div class="bg-white p-3 rounded-3 border mb-3 text-center">
                                <img src="../../assets/img/manuales/camp_shared_plantillas.png" alt="Constructor Plantillas Meta" class="img-fluid rounded border">
                            </div>
                            <div class="row g-2 small">
                                <div class="col-md-6"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-warning h-100"><strong>①–③ Crear Plantilla con IA:</strong> Define nombre en <code>snake_case</code>, categoría, pulsa el botón morado <strong>Redactar con IA</strong>, completa siempre los <strong>Ejemplos obligatorios</strong> y añade botones de respuesta rápida.</div></div>
                                <div class="col-md-6"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-warning h-100">
                                    <?php if (!empty($es_master_manual)): ?>
                                        <strong>④ y ⑤ Publicación Simultánea y Clonador Maestro (MASTER):</strong> Selecciona todas las sedes WABA al crear una plantilla o usa la pestaña <em>Clonar entre Sedes</em> para replicar plantillas aprobadas en 1 clic.
                                    <?php else: ?>
                                        <strong>④ Revisión Rápida en Meta:</strong> Envía la plantilla en tu sede; Meta suele aprobarla en <strong>1 a 5 minutos</strong>. Luego pulsa <em>Actualizar Métricas</em> para usarla en tus campañas.
                                    <?php endif; ?>
                                </div></div>
                            </div>
                        </div>

                        <!-- CAPÍTULO 7: AUDITORÍA 360° Y ESTADOS (DIFERENCIADO POR ROL) -->
                        <div class="tab-pane fade" id="manTab7" role="tabpanel">
                            <?php if (!empty($es_master_manual)): ?>
                                <div class="bg-white p-3 rounded-3 border mb-3 text-center">
                                    <img src="../../assets/img/manuales/camp_master_auditoria.png" alt="Auditoría 360 Master" class="img-fluid rounded border">
                                </div>
                                <div class="row g-2 small">
                                    <div class="col-md-6"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-warning h-100"><strong>①–③ Embudo Real, CSV y Chat:</strong> Los mensajes fallidos marcan costo <strong>$0.0000 USD</strong>. Puedes exportar auditorías completas en CSV o saltar directo al hilo en Bandeja Omnicanal.</div></div>
                                    <div class="col-md-6"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-danger h-100"><strong>④ Desbloqueo Financiero (Exclusivo MASTER):</strong> Ante <code>SUSPENDIDA_POR_MORA</code>, concilia el pago de la sucursal en <strong>Órdenes WABA</strong> (se reactiva sola). Ante <code>PAUSADA_FALLO_PAGO</code> (Error <code>131042</code>), actualiza el pago en Meta Business Suite.</div></div>
                                </div>
                            <?php else: ?>
                                <div class="bg-white p-3 rounded-3 border mb-3 text-center">
                                    <img src="../../assets/img/manuales/camp_admin_auditoria.png" alt="Auditoría 360 Sede" class="img-fluid rounded border">
                                </div>
                                <div class="row g-2 small">
                                    <div class="col-md-6"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-warning h-100"><strong>①–③ Resultados, CSV e Ir al Chat:</strong> Revisa quién leyó y respondió, descarga tu reporte en Excel (<em>Exportar CSV</em>) y pulsa <strong>Ir al Chat</strong> para cerrar la venta en la Bandeja Omnicanal (los fallidos cuestan <strong>$0.00 USD</strong>).</div></div>
                                    <div class="col-md-6"><div class="p-2.5 px-3 bg-white rounded border-start border-4 border-warning h-100"><strong>④ Avisos de Saldo / Mora WABA:</strong> Si tu sede muestra alerta de <em>Mora WABA</em> o <em>Fallo Pago Meta</em>, notifica a <strong>Administración Master</strong>; apenas se concilie el pago tus campañas se reactivarán automáticamente.</div></div>
                                </div>
                            <?php endif; ?>
                        </div>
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
    <?php endif; ?>

    <!-- CONTENEDOR DE TOASTS CORPORATIVOS -->
    <div class="toast-container position-fixed bottom-0 end-0 p-3" id="starfiToastContainer" style="z-index: 1090;"></div>
