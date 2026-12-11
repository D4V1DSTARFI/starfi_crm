<?php if (!defined('STARFI_MODALS_ALLOWED')) { http_response_code(403); exit('403 Forbidden'); } ?>
<!-- Modal Detalles de Orden (#modalDetalleOrden) -->
<div class="modal fade" id="modalDetalleOrden" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-light">
                <h5 class="modal-title fw-bold">
                    <i class="fas fa-list-check text-primary me-2"></i>Desglose de Orden #<span id="lblOrdenId"></span>
                    <small class="text-muted ms-2 fw-normal" id="lblOrdenSede"></small>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <div class="table-responsive">
                    <table class="table table-sm table-bordered align-middle" id="tablaDesglose">
                        <thead class="table-light">
                            <tr>
                                <th>Concepto / Categoría</th>
                                <th class="text-center">Volumen</th>
                                <th class="text-center">Gratuitos</th>
                                <th class="text-center">Pagados</th>
                                <?php if (!empty($es_master)): ?>
                                    <th class="text-end">Costo Base Meta</th>
                                <?php endif; ?>
                                <th class="text-end">Precio Unit. Final</th>
                                <th class="text-end">Subtotal</th>
                            </tr>
                        </thead>
                        <tbody>
                        </tbody>
                    </table>
                </div>

                <?php if (!empty($es_master)): ?>
                <div class="row g-2 mt-2 p-2 bg-light rounded border">
                    <div class="col-md-4 text-center border-end">
                        <div class="small text-muted fw-semibold">Costo Base Meta</div>
                        <div class="fw-bold text-secondary fs-6" id="lblDetalleCostoMeta">$0.00 USD</div>
                    </div>
                    <div class="col-md-4 text-center border-end">
                        <div class="small text-muted fw-semibold">Margen Administrativo CRM</div>
                        <div class="fw-bold text-info fs-6" id="lblDetalleMargen">$0.00 USD</div>
                    </div>
                    <div class="col-md-4 text-center">
                        <div class="small text-muted fw-semibold">Total a Cobrar</div>
                        <div class="fw-bold text-primary fs-5" id="lblTotalCobrar">$0.00 USD</div>
                    </div>
                </div>
                <?php else: ?>
                <div class="mt-3 text-end">
                    <h5 class="mb-0">Total a Pagar: <span id="lblTotalCobrar" class="text-primary fw-bold"></span> USD</h5>
                </div>
                <?php endif; ?>
            </div>
            <div class="modal-footer flex-wrap gap-2">
                <a href="#" id="btnDetalleDescargarOrdenPdf" class="btn btn-primary fw-semibold">
                    <i class="fas fa-download me-1"></i> Descargar Orden PDF
                </a>
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cerrar</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal Registro / Reporte de Pago (#modalReportarPago) -->
<div class="modal fade" id="modalReportarPago" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form id="formPagoOrden" enctype="multipart/form-data" autocomplete="off">
                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title fw-bold">
                        <i class="fas fa-money-check-dollar me-2"></i>
                        <?= !empty($es_master) ? 'Registrar / Confirmar Pago de Orden' : 'Reportar Pago de Orden' ?> #<span id="lblPagoOrdenId"></span>
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="action" value="register_payment">
                    <input type="hidden" name="id_orden" id="pago_id_orden">

                    <div class="alert alert-light border d-flex flex-wrap justify-content-between align-items-center gap-2 py-2 mb-2">
                        <div>
                            <small class="text-muted d-block">Sede:</small>
                            <strong id="lblPagoSedeNombre">-</strong>
                        </div>
                        <div class="text-end">
                            <small class="text-muted d-block">Saldo Pendiente:</small>
                            <strong class="text-primary fs-5" id="lblPagoMontoTotal">$0.00 USD</strong>
                            <small class="text-success d-block fw-semibold" id="lblPagoEquivVesSingle" style="font-size:0.74rem;">Equiv. VES-First (BCV): Bs. 0,00</small>
                        </div>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-12">
                            <label class="form-label fw-semibold small mb-1" for="pago_monto_abono_usd">
                                Monto a Pagar / Abonar (USD) <small class="text-muted fw-normal">(Deje igual al saldo para pago total o indique un abono parcial)</small>
                            </label>
                            <div class="input-group input-group-sm">
                                <span class="input-group-text fw-bold">$</span>
                                <input type="number" step="0.01" min="0.01" name="monto_abono_usd" id="pago_monto_abono_usd" class="form-control fw-bold" autocomplete="off" placeholder="0.00">
                                <span class="input-group-text bg-light text-dark small" id="lblPagoAbonoVesPreview">Bs. 0,00</span>
                            </div>
                        </div>
                    </div>

                    <?php if (empty($es_master)): ?>
                    <div class="alert alert-info py-2 small">
                        <i class="fas fa-info-circle me-1"></i> Al enviar los datos y el comprobante, su orden pasará a estado <strong>Pagada (Pendiente por Revisión)</strong> para que el equipo administrativo valide el ingreso.
                    </div>
                    <?php endif; ?>

                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label fw-semibold small" for="pago_metodo">Método de Pago <span class="text-danger">*</span></label>
                            <select name="metodo_pago" id="pago_metodo" class="form-select" autocomplete="off" required>
                                <option value="">Seleccione la forma de pago...</option>
                                <option value="Binance">Binance (USDT / Binance Pay)</option>
                                <option value="Zelle">Zelle (USD)</option>
                                <option value="Pago Móvil">Pago Móvil (Bs.)</option>
                                <option value="Transferencia">Transferencia Bancaria</option>
                                <option value="Efectivo">Efectivo (Divisas / Taquilla)</option>
                            </select>
                        </div>
                    </div>

                    <div id="avisoSeleccionarMetodo" class="text-center text-muted border rounded-3 py-4 mt-3 bg-light">
                        <i class="fas fa-hand-pointer fa-lg mb-2 d-block text-secondary"></i>
                        <span class="small">Seleccione primero el <strong>Método de Pago</strong> para desplegar los campos requeridos.</span>
                    </div>

                    <div id="bloqueCamposDinamicosPago" class="row g-3 mt-1" style="display: none;">
                        <div class="col-md-6" id="wrapBanco" style="display: none;">
                            <label class="form-label fw-semibold small" id="lblPagoBanco" for="pago_banco_emisor">Banco Emisor <span class="text-danger">*</span></label>
                            <select name="banco_emisor" id="pago_banco_emisor" class="form-select" autocomplete="off">
                                <option value="">Seleccione banco...</option>
                                <option value="Banesco (0134)">Banesco (0134)</option>
                                <option value="Banco de Venezuela (0102)">Banco de Venezuela (0102)</option>
                                <option value="Mercantil (0105)">Mercantil (0105)</option>
                                <option value="BBVA Provincial (0108)">BBVA Provincial (0108)</option>
                                <option value="BNC (0191)">BNC (0191)</option>
                                <option value="Bancamiga (0172)">Bancamiga (0172)</option>
                                <option value="Banplus (0174)">Banplus (0174)</option>
                                <option value="BFC (0151)">BFC Fondo Común (0151)</option>
                                <option value="Venezolano de Crédito (0104)">Venezolano de Crédito (0104)</option>
                                <option value="Bancaribe (0114)">Bancaribe (0114)</option>
                                <option value="Banco Exterior (0115)">Banco Exterior (0115)</option>
                                <option value="Otro Banco">Otro Banco</option>
                            </select>
                        </div>

                        <div class="col-md-6" id="wrapReferencia">
                            <label class="form-label fw-semibold small" id="lblPagoReferencia" for="pago_referencia">Referencia / TxID <span class="text-danger">*</span></label>
                            <input type="text" name="referencia_pago" id="pago_referencia" class="form-control" placeholder="Ej: 984512369 / TxID" autocomplete="off">
                        </div>

                        <div class="col-md-6" id="wrapTitular" style="display: none;">
                            <label class="form-label fw-semibold small" id="lblPagoTitular" for="pago_titular_emisor">Titular / Cuenta Emisora <span class="text-danger">*</span></label>
                            <input type="text" name="titular_emisor" id="pago_titular_emisor" class="form-control" placeholder="Nombre del titular o correo" autocomplete="off">
                        </div>

                        <div class="col-md-6" id="wrapTelefonoEmisor" style="display: none;">
                            <label class="form-label fw-semibold small" id="lblPagoTelefono" for="pago_telefono_emisor">Teléfono y Cédula/RIF Emisor <span class="text-danger">*</span></label>
                            <input type="text" name="telefono_emisor" id="pago_telefono_emisor" class="form-control" placeholder="Ej: 0414-1234567 / V-12345678" autocomplete="off">
                        </div>

                        <div class="col-md-6" id="wrapMontoBs" style="display: none;">
                            <label class="form-label fw-semibold small" id="lblPagoMontoBs" for="pago_monto_bs">Monto Pagado en Bs. <span class="text-muted fw-normal">(Opcional)</span></label>
                            <input type="text" name="monto_bs" id="pago_monto_bs" class="form-control" placeholder="Ej: 1.450,00 Bs" autocomplete="off">
                        </div>

                        <div class="col-md-6" id="wrapFechaPago">
                            <label class="form-label fw-semibold small" for="pago_fecha">Fecha del Pago <span class="text-danger">*</span></label>
                            <input type="date" name="fecha_pago" id="pago_fecha" class="form-control" autocomplete="off" value="<?= htmlspecialchars(date('Y-m-d'), ENT_QUOTES, 'UTF-8') ?>" required>
                        </div>

                        <?php if (!empty($es_master)): ?>
                        <div class="col-md-6" id="wrapEstadoDestino">
                            <label class="form-label fw-semibold small" for="pago_estado_destino">Estado Inicial del Reporte</label>
                            <select name="estado_destino" id="pago_estado_destino" class="form-select" autocomplete="off">
                                <option value="EN_REVISION" selected>PAGADA - PEND. REVISIÓN (Verificar ingreso luego)</option>
                                <option value="PAGADO">PAGADO (Confirmar directo)</option>
                            </select>
                        </div>
                        <?php endif; ?>

                        <div class="col-12">
                            <label class="form-label fw-semibold small" id="lblPagoComprobante" for="pago_comprobante">Comprobante Adjunto (Imagen o PDF)</label>
                            <input type="file" name="comprobante" id="pago_comprobante" class="form-control" autocomplete="off" accept=".jpg,.jpeg,.png,.webp,.pdf">
                            <small class="text-muted">Formatos aceptados: JPG, PNG, WEBP o PDF (Máx. 5MB).</small>
                        </div>

                        <div class="col-12">
                            <label class="form-label fw-semibold small" for="pago_notas">Notas / Observaciones Adicionales</label>
                            <textarea name="notas_pago" id="pago_notas" class="form-control" rows="2" placeholder="Comentarios adicionales sobre el pago..." autocomplete="off"></textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-success fw-bold" id="btnSubmitPago">
                        <i class="fas fa-paper-plane me-1"></i> <?= !empty($es_master) ? 'Guardar Pago' : 'Enviar Reporte de Pago' ?>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Verificación / Consulta de Comprobante y Pago (#modalVerificarPago) -->
<div class="modal fade" id="modalVerificarPago" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-dark text-white">
                <h5 class="modal-title fw-bold">
                    <i class="fas fa-receipt me-2"></i>Soporte y Verificación de Pago — Orden #<span id="verPagoOrdenId"></span>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3">
                    <div class="col-md-5">
                        <div class="p-3 bg-light rounded border h-100">
                            <h6 class="fw-bold text-primary border-bottom pb-2 mb-3">Datos Reportados</h6>
                            <p class="mb-2"><strong>Sede:</strong> <span id="verPagoSede">-</span></p>
                            <p class="mb-2"><strong>Monto:</strong> <span class="fw-bold text-success" id="verPagoMonto">$0.00 USD</span></p>
                            <p class="mb-2"><strong>Estado Actual:</strong> <span id="verPagoEstadoBadge"></span></p>
                            <p class="mb-2"><strong>Método de Pago:</strong> <span id="verPagoMetodo">-</span></p>
                            <p class="mb-2"><strong>Referencia / TxID:</strong> <code class="fs-6" id="verPagoReferencia">-</code></p>
                            <p class="mb-2"><strong>Fecha de Pago:</strong> <span id="verPagoFecha">-</span></p>
                            <div class="mt-2">
                                <strong>Notas:</strong>
                                <div class="p-2 bg-white border rounded small mt-1" id="verPagoNotas" style="white-space: pre-wrap; min-height: 48px;">-</div>
                            </div>

                            <?php if (!empty($es_master)): ?>
                            <form id="formVerificarPagoMaster" class="mt-3 pt-3 border-top" autocomplete="off">
                                <div id="masterVerifyPanel">
                                    <label class="form-label small fw-bold text-dark" for="txtNotaVerificacion">Control de Auditoría MASTER:</label>
                                    <textarea id="txtNotaVerificacion" class="form-control form-control-sm mb-2" rows="2" placeholder="Ej: Fondos confirmados en cuenta Binance / Zelle..." autocomplete="off"></textarea>
                                    <div class="d-grid gap-2">
                                        <button type="button" class="btn btn-success btn-sm fw-bold" id="btnAprobarPagoMaster">
                                            <i class="fas fa-check-double me-1"></i> Confirmar Ingreso y Marcar PAGADO
                                        </button>
                                        <button type="button" class="btn btn-warning btn-sm fw-bold text-dark" id="btnPonerEnRevisionMaster" style="display:none;">
                                            <i class="fas fa-magnifying-glass-dollar me-1"></i> Pasar a PENDIENTE POR REVISIÓN
                                        </button>
                                        <button type="button" class="btn btn-outline-danger btn-sm fw-semibold" id="btnRechazarPagoMaster">
                                            <i class="fas fa-rotate-left me-1"></i> Rechazar y Devolver a PENDIENTE
                                        </button>
                                    </div>
                                </div>
                            </form>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="col-md-7">
                        <h6 class="fw-bold text-secondary mb-2">Comprobante Adjunto</h6>
                        <div class="comprobante-preview-box" id="verPagoComprobanteContainer">
                            <span class="text-muted">Sin comprobante adjunto</span>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-light">
                <a href="#" target="_blank" id="btnImprimirReciboModal" class="btn btn-outline-primary">
                    <i class="fas fa-file-pdf me-1"></i> Descargar Recibo PDF
                </a>
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cerrar</button>
            </div>
        </div>
    </div>
</div>

<?php if (!empty($es_master)): ?>
<!-- Modal Configuración de Ciclo Periódico, Vencimiento y Mora por Sede (#modalConfigCicloMora) -->
<div class="modal fade" id="modalConfigCicloMora" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <form id="formConfigCicloMora" autocomplete="off">
                <div class="modal-header bg-dark text-white">
                    <h5 class="modal-title fw-bold">
                        <i class="fas fa-sliders me-2"></i>Ciclo Automático Dual, Vencimiento y Mora por Sede
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label fw-bold small" for="selCicloMoraSede">Seleccione Sucursal a Configurar:</label>
                        <select id="selCicloMoraSede" class="form-select" autocomplete="off">
                            <option value="">-- Seleccione una sede --</option>
                            <?php foreach ($sedes as $s): ?>
                                <option value="<?= intval($s['id']) ?>"><?= htmlspecialchars((string)$s['nombre_sede'], ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div id="panelCamposCicloMora" style="display:none;">
                        <div id="badgeEstadoMoraModal" class="mb-3"></div>

                        <h6 class="border-bottom pb-2 mb-3 text-primary fw-bold">1. Ciclo Automático Dual y Tarifa</h6>
                        <div class="row g-3 mb-3">
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold" for="ordCfgCicloCorte">Ciclo de Cierre Programado</label>
                                <select id="ordCfgCicloCorte" class="form-select" autocomplete="off">
                                    <option value="MENSUAL">Mensual Automático</option>
                                    <option value="QUINCENAL">Quincenal Automático (Días 1 y 16)</option>
                                    <option value="SOLO_UMBRAL">Solo por Umbral USD</option>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold" for="ordCfgDiaCorte">Día de Corte Mensual (1–28)</label>
                                <input type="number" id="ordCfgDiaCorte" class="form-control" min="1" max="28" value="1" autocomplete="off">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold" for="ordCfgLimiteFact">Corte Anticipado por Umbral ($)</label>
                                <input type="number" id="ordCfgLimiteFact" class="form-control" step="0.01" min="0" value="0.00" autocomplete="off">
                                <small class="text-muted" style="font-size:0.7rem;">0 = Sin corte por umbral</small>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold" for="ordCfgTipoTarifa">Esquema de Margen</label>
                                <select id="ordCfgTipoTarifa" class="form-select" autocomplete="off">
                                    <option value="PORCENTAJE">Porcentaje Sobre Costo (+%)</option>
                                    <option value="FIJA">Tarifa Fija por Mensaje ($)</option>
                                    <option value="PORCENTAJE_VOLUMEN">Porcentaje Dinámico por Volumen</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold" for="ordCfgValorTarifa">Valor del Margen</label>
                                <input type="number" id="ordCfgValorTarifa" class="form-control" step="0.01" min="0" value="10.00" autocomplete="off">
                            </div>
                        </div>

                        <h6 class="border-bottom pb-2 mb-3 text-primary fw-bold">2. Días de Gracia, Avisos Pre-Vencimiento y Mora</h6>
                        <div class="row g-3 mb-3 align-items-center">
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold" for="ordCfgDiasGracia">Días de Gracia (Vencimiento)</label>
                                <input type="number" id="ordCfgDiasGracia" class="form-control" min="0" max="90" value="5" autocomplete="off">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold" for="ordCfgDiasAviso">Aviso Previo al Vencimiento (Días)</label>
                                <input type="number" id="ordCfgDiasAviso" class="form-control" min="1" max="30" value="2" autocomplete="off">
                            </div>
                            <div class="col-md-4">
                                <div class="form-check form-switch mt-3 pt-1">
                                    <input class="form-check-input" type="checkbox" id="ordCfgBloqueoMora" checked>
                                    <label class="form-check-label small fw-bold text-danger" for="ordCfgBloqueoMora">
                                        Bloquear por Mora (<code>SUSPENDIDA_POR_MORA</code>)
                                    </label>
                                </div>
                            </div>
                        </div>

                        <h6 class="border-bottom pb-2 mb-3 text-primary fw-bold">3. Destinatario de Avisos Automáticos (WhatsApp / Correo)</h6>
                        <div class="row g-3 mb-2">
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold" for="ordCfgGerenteNom">Gerente / Responsable</label>
                                <input type="text" id="ordCfgGerenteNom" class="form-control" autocomplete="off">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold" for="ordCfgGerenteTel">WhatsApp Notificación</label>
                                <input type="text" id="ordCfgGerenteTel" class="form-control" placeholder="584141234567" autocomplete="off">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold" for="ordCfgGerenteMail">Correo Electrónico</label>
                                <input type="email" id="ordCfgGerenteMail" class="form-control" autocomplete="off">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold" for="ordCfgPrefNotif">Canal Automático de Aviso</label>
                                <select id="ordCfgPrefNotif" class="form-select" autocomplete="off">
                                    <option value="AMBOS">WhatsApp y Correo Electrónico</option>
                                    <option value="WHATSAPP">Solo WhatsApp</option>
                                    <option value="EMAIL">Solo Correo Electrónico</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold" for="ordCfgNotas">Notas Internas</label>
                                <input type="text" id="ordCfgNotas" class="form-control" placeholder="Acuerdo comercial de la sede..." autocomplete="off">
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cerrar</button>
                    <button type="submit" class="btn btn-primary fw-bold" id="btnGuardarCicloMora" style="display:none;">
                        <i class="fas fa-save me-1"></i> Guardar Reglas de Facturación y Mora
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Actualización de Tasa Oficial Referencial BCV (MASTER) -->
<div class="modal fade" id="modalTasaBcvWaba" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form id="formTasaBcvWaba" autocomplete="off">
                <div class="modal-header bg-dark text-white">
                    <h5 class="modal-title fw-bold">
                        <i class="fas fa-scale-balanced text-warning me-2"></i>Tasa Oficial Referencial BCV (VES-First)
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-info py-2 small">
                        <i class="fas fa-circle-info me-1"></i> El motor financiero aplica el protocolo <strong>VES-First</strong> (redondeo en Bolívares por factura individual). Si el sincronizador central está disponible se toma automáticamente; aquí puede fijar la tasa oficial BCV del día.
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold" for="inpTasaBcvUsd">Tasa Oficial BCV (Bs. / USD) <span class="text-danger">*</span></label>
                        <input type="number" step="0.0001" min="0.0001" id="inpTasaBcvUsd" class="form-control fw-bold" required autocomplete="off" placeholder="Ej: 938.4000">
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold" for="inpTasaBcvEur">Tasa Oficial BCV (Bs. / EUR) <span class="text-muted">(Opcional)</span></label>
                        <input type="number" step="0.0001" min="0.0001" id="inpTasaBcvEur" class="form-control" autocomplete="off" placeholder="Ej: 1021.4500">
                    </div>
                    <small class="text-muted d-block" id="lblFuenteTasaActual"></small>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-success fw-bold" id="btnGuardarTasaBcv">
                        <i class="fas fa-save me-1"></i> Guardar Tasa BCV
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ================================================================================= -->
<!-- MODAL PAGO CONSOLIDADO MULTI-FACTURA (1 -> N) Y SUBSANACIÓN TRAZABLE (OT 2/5)     -->
<!-- ================================================================================= -->
<div class="modal fade" id="modalPagoConsolidado" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <form id="formPagoConsolidado" enctype="multipart/form-data" autocomplete="off">
                <div class="modal-header bg-dark text-white d-flex flex-wrap align-items-center justify-content-between" style="gap: 10px; border-bottom: 3px solid #16a34a;">
                    <div>
                        <h5 class="modal-title fw-bold mb-0" id="lblTituloModalConsolidado">
                            <i class="fas fa-layer-group text-success me-2"></i>Pago Consolidado Multi-Factura / Abono (VES-First BCV)
                        </h5>
                        <small class="text-white-50" id="lblSubtituloModalConsolidado">
                            Asocie una sola transferencia o comprobante a múltiples órdenes pendientes con cálculo exacto a tasa oficial BCV.
                        </small>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="action" id="cons_action_input" value="register_consolidated_payment">
                    <input type="hidden" name="id_pago_origen" id="cons_id_pago_origen" value="0">
                    <input type="hidden" name="ordenes_json" id="cons_ordenes_json" value="[]">

                    <div id="alertaSubsanacionOrigen" class="alert alert-warning border-warning d-none mb-3">
                        <div class="fw-bold text-dark mb-1">
                            <i class="fas fa-rotate me-1"></i>Subsanación de Pago Observado / Rechazado (<span id="lblSubsanarCodigoOrigen">-</span> · Intento Previo #<span id="lblSubsanarIntentoPrev">1</span>)
                        </div>
                        <div class="small text-dark mb-1">
                            <strong>Motivo registrado por Tesorería:</strong> <span id="lblSubsanarMotivoOrigen" class="text-danger fw-semibold">-</span>
                        </div>
                        <div class="small text-muted">
                            Su intento anterior y su soporte previo permanecerán conservados intactos en el historial de auditoría; este envío registrará un nuevo intento verificable.
                        </div>
                    </div>

                    <div class="row g-3">
                        <div class="col-12 col-lg-7">
                            <div class="p-3 bg-light rounded-3 border h-100">
                                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                                    <h6 class="fw-bold text-dark mb-0"><i class="fas fa-file-invoice-dollar text-primary me-1"></i>1. Facturas Pendientes a Cubrir</h6>
                                    <span class="badge bg-white text-dark border px-2.5 py-1.5">
                                        Tasa Oficial BCV: <strong class="text-success" id="lblConsTasaBcv">Bs. 1,0000</strong>
                                    </span>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label small fw-bold" for="cons_sel_sede">Sucursal / Sede:</label>
                                    <select id="cons_sel_sede" class="form-select form-select-sm" autocomplete="off" <?= empty($es_master) ? 'disabled' : '' ?>>
                                        <?php if (!empty($es_master)): ?>
                                            <option value="">-- Seleccione la sede a conciliar --</option>
                                        <?php endif; ?>
                                        <?php foreach ($sedes as $s): ?>
                                            <option value="<?= intval($s['id']) ?>" <?= (empty($es_master) && intval($s['id']) === intval($id_sede_agente ?? 0)) ? 'selected' : '' ?>>
                                                <?= htmlspecialchars((string)$s['nombre_sede'], ENT_QUOTES, 'UTF-8') ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="table-responsive border rounded bg-white" style="max-height: 290px; overflow-y: auto;">
                                    <table class="table table-sm table-hover align-middle mb-0" id="tablaOrdenesPendConsolidado">
                                        <thead class="table-light sticky-top">
                                            <tr>
                                                <th class="text-center" style="width: 34px;">
                                                    <input type="checkbox" class="form-check-input" id="chkConsSelectAll">
                                                </th>
                                                <th>Factura / Periodo</th>
                                                <th class="text-end">Saldo USD</th>
                                                <th class="text-end" style="width: 125px;">Aplicar USD</th>
                                                <th class="text-end">VES-First (Bs.)</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <tr>
                                                <td colspan="5" class="text-center text-muted py-4 small">Seleccione una sede para listar sus facturas pendientes.</td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>

                                <div class="row g-2 mt-3 p-2.5 bg-white rounded border">
                                    <div class="col-4 text-center border-end">
                                        <div class="text-muted" style="font-size: 0.72rem;">Facturas Marcadas</div>
                                        <div class="fw-bold fs-6 text-dark" id="lblConsCantFacturas">0</div>
                                    </div>
                                    <div class="col-4 text-center border-end">
                                        <div class="text-muted" style="font-size: 0.72rem;">Total Aplicado (USD)</div>
                                        <div class="fw-bold fs-6 text-primary" id="lblConsTotalUsd">$0.00 USD</div>
                                    </div>
                                    <div class="col-4 text-center">
                                        <div class="text-muted" style="font-size: 0.72rem;">Total VES-First (BCV)</div>
                                        <div class="fw-bold fs-6 text-success" id="lblConsTotalVes">Bs. 0,00</div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="col-12 col-lg-5">
                            <div class="p-3 bg-white rounded-3 border h-100">
                                <h6 class="fw-bold text-dark border-bottom pb-2 mb-3"><i class="fas fa-receipt text-success me-1"></i>2. Soporte de la Transacción</h6>

                                <div class="row g-2">
                                    <div class="col-12">
                                        <label class="form-label small fw-semibold" for="cons_metodo">Método de Pago <span class="text-danger">*</span></label>
                                        <select name="metodo_pago" id="cons_metodo" class="form-select form-select-sm" autocomplete="off" required>
                                            <option value="">Seleccione método...</option>
                                            <option value="Binance">Binance (USDT / Binance Pay)</option>
                                            <option value="Zelle">Zelle (USD)</option>
                                            <option value="Pago Móvil">Pago Móvil (Bs.)</option>
                                            <option value="Transferencia">Transferencia Bancaria</option>
                                            <option value="Efectivo">Efectivo (Divisas / Taquilla)</option>
                                        </select>
                                    </div>

                                    <div class="col-12 col-sm-6" id="consWrapReferencia">
                                        <label class="form-label small fw-semibold" id="lblConsReferencia" for="cons_referencia">Referencia / TxID <span class="text-danger">*</span></label>
                                        <input type="text" name="referencia_pago" id="cons_referencia" class="form-control form-control-sm" placeholder="Ej: 984512369" autocomplete="off">
                                    </div>

                                    <div class="col-12 col-sm-6">
                                        <label class="form-label small fw-semibold" for="cons_fecha">Fecha del Pago <span class="text-danger">*</span></label>
                                        <input type="date" name="fecha_pago" id="cons_fecha" class="form-control form-control-sm" autocomplete="off" value="<?= htmlspecialchars(date('Y-m-d'), ENT_QUOTES, 'UTF-8') ?>" required>
                                    </div>

                                    <div class="col-12 col-sm-6" id="consWrapBanco" style="display:none;">
                                        <label class="form-label small fw-semibold" for="cons_banco">Banco Emisor</label>
                                        <select name="banco_emisor" id="cons_banco" class="form-select form-select-sm" autocomplete="off">
                                            <option value="">Seleccione banco...</option>
                                            <option value="Banesco (0134)">Banesco (0134)</option>
                                            <option value="Banco de Venezuela (0102)">Banco de Venezuela (0102)</option>
                                            <option value="Mercantil (0105)">Mercantil (0105)</option>
                                            <option value="BBVA Provincial (0108)">BBVA Provincial (0108)</option>
                                            <option value="BNC (0191)">BNC (0191)</option>
                                            <option value="Bancamiga (0172)">Bancamiga (0172)</option>
                                            <option value="Banplus (0174)">Banplus (0174)</option>
                                            <option value="Bancaribe (0114)">Bancaribe (0114)</option>
                                            <option value="Otro Banco">Otro Banco</option>
                                        </select>
                                    </div>

                                    <div class="col-12 col-sm-6" id="consWrapTitular" style="display:none;">
                                        <label class="form-label small fw-semibold" id="lblConsTitular" for="cons_titular">Titular / Cuenta Emisora</label>
                                        <input type="text" name="titular_emisor" id="cons_titular" class="form-control form-control-sm" placeholder="Nombre o correo emisor" autocomplete="off">
                                    </div>

                                    <div class="col-12 col-sm-6" id="consWrapTelefono" style="display:none;">
                                        <label class="form-label small fw-semibold" for="cons_telefono">Teléfono / Cédula-RIF</label>
                                        <input type="text" name="telefono_emisor" id="cons_telefono" class="form-control form-control-sm" placeholder="0414-1234567 / J-..." autocomplete="off">
                                    </div>

                                    <div class="col-12 col-sm-6" id="consWrapMontoBs" style="display:none;">
                                        <label class="form-label small fw-semibold" for="cons_monto_bs">Monto Transferido en Bs.</label>
                                        <input type="text" name="monto_bs" id="cons_monto_bs" class="form-control form-control-sm" placeholder="Ej: 1.876,80" autocomplete="off">
                                    </div>

                                    <?php if (!empty($es_master)): ?>
                                    <div class="col-12">
                                        <label class="form-label small fw-semibold" for="cons_estado_destino">Estado Inicial del Pago (MASTER)</label>
                                        <select name="estado_destino" id="cons_estado_destino" class="form-select form-select-sm" autocomplete="off">
                                            <option value="EN_REVISION" selected>EN REVISIÓN (Verificar luego)</option>
                                            <option value="VERIFICADO">VERIFICADO DIRECTO (Acreditar facturas ya)</option>
                                        </select>
                                    </div>
                                    <?php endif; ?>

                                    <div class="col-12">
                                        <label class="form-label small fw-semibold" for="cons_comprobante">Comprobante Digital (JPG, PNG, WEBP o PDF · Máx. 5 MB)</label>
                                        <input type="file" name="comprobante" id="cons_comprobante" class="form-control form-control-sm" autocomplete="off" accept=".jpg,.jpeg,.png,.webp,.pdf">
                                    </div>

                                    <div class="col-12">
                                        <label class="form-label small fw-semibold" for="cons_notas">Observaciones / Concepto</label>
                                        <textarea name="notas_pago" id="cons_notas" class="form-control form-control-sm" rows="2" placeholder="Detalle del pago o aclaratoria de subsanación..." autocomplete="off"></textarea>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-success fw-bold" id="btnSubmitPagoConsolidado">
                        <i class="fas fa-paper-plane me-1"></i> Registrar Pago Transaccional
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ================================================================================= -->
<!-- MODAL AUDITORÍA, TIMELINE DE SUBSANACIÓN Y VERIFICACIÓN DE PAGO (OT 2/5)          -->
<!-- ================================================================================= -->
<div class="modal fade" id="modalAuditarPagoTx" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-dark text-white d-flex flex-wrap align-items-center justify-content-between" style="gap: 10px;">
                <div>
                    <h5 class="modal-title fw-bold mb-0">
                        <i class="fas fa-shield-halved text-warning me-2"></i>Expediente Auditable de Pago <span id="txVerCodigoPago">-</span>
                    </h5>
                    <small class="text-white-50">Sede: <strong class="text-white" id="txVerSede">-</strong> · Intento #<span id="txVerIntento">1</span></small>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3">
                    <div class="col-12 col-lg-6">
                        <div class="p-3 bg-light rounded-3 border mb-3">
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 border-bottom pb-2 mb-2">
                                <span class="fw-bold text-primary small">RESUMEN FINANCIERO (VES-FIRST BCV)</span>
                                <span id="txVerEstadoBadge"></span>
                            </div>
                            <div class="row g-2 small">
                                <div class="col-6"><strong>Método:</strong> <span id="txVerMetodo">-</span></div>
                                <div class="col-6"><strong>Referencia:</strong> <code id="txVerReferencia">-</code></div>
                                <div class="col-6"><strong>Fecha Pago:</strong> <span id="txVerFecha">-</span></div>
                                <div class="col-6"><strong>Tasa Oficial BCV:</strong> <span id="txVerTasaBcv">-</span></div>
                                <div class="col-6"><strong>Total Aplicado USD:</strong> <span class="fw-bold text-primary" id="txVerMontoUsd">$0.00</span></div>
                                <div class="col-6"><strong>Equivalente BCV:</strong> <span class="fw-bold text-success" id="txVerMontoVes">Bs. 0,00</span></div>
                            </div>
                            <div class="mt-2 small">
                                <strong>Notas del Reporte:</strong>
                                <div class="p-2 bg-white border rounded mt-1" id="txVerNotas" style="white-space: pre-wrap;">-</div>
                            </div>
                            <div id="txBoxMotivoObservacion" class="alert alert-danger py-2 px-3 mt-2 mb-0 small d-none">
                                <strong><i class="fas fa-triangle-exclamation me-1"></i>Motivo de Observación (Tesorería):</strong>
                                <div id="txVerMotivoTexto" class="mt-1"></div>
                            </div>
                        </div>

                        <div class="border rounded-3 bg-white p-2.5 mb-3">
                            <h6 class="fw-bold small text-secondary px-2 pt-1 mb-2"><i class="fas fa-list-check me-1"></i>Facturas Cubiertas por esta Transacción</h6>
                            <div class="table-responsive">
                                <table class="table table-sm table-bordered align-middle mb-0 small" id="tablaTxFacturasCubiertas">
                                    <thead class="table-light">
                                        <tr>
                                            <th># Orden</th>
                                            <th>Periodo</th>
                                            <th class="text-end">Aplicado USD</th>
                                            <th class="text-end">VES-First (Bs.)</th>
                                            <th class="text-center">Estado Orden</th>
                                        </tr>
                                    </thead>
                                    <tbody></tbody>
                                </table>
                            </div>
                        </div>

                        <div id="txPanelSubsanarCliente" class="alert alert-warning border-warning d-none mb-3">
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                                <div class="small">
                                    <strong>¿Desea corregir y re-enviar el soporte?</strong><br>
                                    Se conservará este intento en el historial y se creará un nuevo intento verificable.
                                </div>
                                <button type="button" class="btn btn-sm btn-warning fw-bold text-dark" id="btnAbrirSubsanacionDesdeDetalle">
                                    <i class="fas fa-upload me-1"></i> Subsanar Comprobante
                                </button>
                            </div>
                        </div>

                        <?php if (!empty($es_master)): ?>
                        <div id="txAlertIntentoSubsanadoMaster" class="alert alert-secondary border small d-none mb-0">
                            <i class="fas fa-lock me-1"></i><strong>Intento Histórico Subsanado (Inmutable):</strong>
                            Este intento ya fue reemplazado por una subsanación posterior y permanece bloqueado contra modificaciones para impedir doble acreditación contable.
                        </div>
                        <form id="formAuditarPagoMasterTx" class="p-3 bg-white rounded-3 border" autocomplete="off">
                            <input type="hidden" id="txMasterIdPago" value="0">
                            <label class="form-label small fw-bold text-dark" for="txtTxMotivoObservacion">
                                Dictamen / Motivo de Observación MASTER <span class="text-danger">(Obligatorio para Observar/Rechazar)</span>:
                            </label>
                            <textarea id="txtTxMotivoObservacion" class="form-control form-control-sm mb-2" rows="2" placeholder="Ej: Fondos verificados en banco / O motivo detallado si el comprobante es ilegible o monto incompleto..." autocomplete="off"></textarea>
                            <div class="d-flex flex-wrap gap-2">
                                <button type="button" class="btn btn-success btn-sm fw-bold flex-fill" id="btnTxVerificarMaster">
                                    <i class="fas fa-check-double me-1"></i> Verificar y Aprobar (VERIFICADO)
                                </button>
                                <button type="button" class="btn btn-info btn-sm fw-semibold text-dark" id="btnTxEnRevisionMaster">
                                    <i class="fas fa-magnifying-glass-dollar me-1"></i> En Revisión
                                </button>
                                <button type="button" class="btn btn-outline-danger btn-sm fw-bold flex-fill" id="btnTxObservarMaster">
                                    <i class="fas fa-ban me-1"></i> Observar / Rechazar
                                </button>
                            </div>
                        </form>
                        <?php endif; ?>
                    </div>

                    <div class="col-12 col-lg-6">
                        <h6 class="fw-bold text-secondary small mb-2"><i class="fas fa-image me-1"></i>Comprobante Digital Adjunto</h6>
                        <div class="comprobante-preview-box mb-3" id="txComprobantePreviewBox">
                            <span class="text-muted">Sin comprobante adjunto</span>
                        </div>

                        <h6 class="fw-bold text-secondary small mb-2"><i class="fas fa-clock-rotate-left me-1"></i>Historial Trazable de Intentos y Subsanaciones</h6>
                        <div id="txTimelineIntentos" class="border rounded-3 bg-light p-2.5" style="max-height: 250px; overflow-y: auto;">
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-light flex-wrap gap-2">
                <a href="#" id="btnTxDescargarReciboDirecto" class="btn btn-success fw-bold">
                    <i class="fas fa-download me-1"></i> Descargar Recibo PDF (1 Clic)
                </a>
                <a href="#" target="_blank" id="btnTxDescargarReciboPdf" class="btn btn-outline-primary fw-semibold">
                    <i class="fas fa-file-pdf me-1"></i> Abrir / Imprimir PDF
                </a>
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cerrar</button>
            </div>
        </div>
    </div>
</div>

<?php
require_once __DIR__ . '/../../core/services/CrmInstructivosService.php';
$specGuideWaba = CrmInstructivosService::getGuideSpec('waba_ordenes', !empty($es_master) ? 'master' : 'sede');
?>
<!-- ================================================================================= -->
<!-- MODAL GUÍA / INSTRUCTIVO DE USO: PAGO Y GESTIÓN DE FACTURAS WABA (OT 5/5)         -->
<!-- ================================================================================= -->
<div class="modal fade" id="modalInstructivoWabaOrdenes" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 16px;">
            <div class="modal-header text-white py-3 px-3 px-md-4 d-flex flex-wrap align-items-center justify-content-between" style="gap: 10px; background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%); border-bottom: 3px solid #E85B14; border-radius: 16px 16px 0 0;">
                <div class="d-flex align-items-center gap-3" style="min-width: 0; flex: 1 1 280px;">
                    <img src="../../docs/identidad_visual/logos/isologo_ni.png" alt="STARFI" style="height: 38px; width: auto; background:#ffffff; padding:3px; border-radius:8px;" class="flex-shrink-0">
                    <div style="min-width: 0;">
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <h5 class="modal-title fw-bold mb-0" style="font-size: 1.05rem;">
                                <?= htmlspecialchars((string)($specGuideWaba['title'] ?? 'Guía de Pago y Gestión de Facturas'), ENT_QUOTES, 'UTF-8') ?>
                            </h5>
                            <span class="badge" style="background-color: #E85B14; font-size: 0.68rem;">
                                <?= htmlspecialchars((string)($specGuideWaba['edition_lbl'] ?? 'CLIENTE / SEDE'), ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </div>
                        <small class="text-white-50 d-block">Guía paso a paso 100% Offline LAN sincronizada con Estado de Cuenta, Multi-Factura VES-First BCV y Recibos PDF.</small>
                    </div>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-2 ms-auto">
                    <a href="../../ver_documento.php?tipo=instructivo_waba_ordenes&amp;format=html" target="_blank" rel="noopener" class="btn btn-outline-light btn-sm fw-semibold">
                        <i class="fas fa-print me-1"></i>Guía Imprimible HTML
                    </a>
                    <a href="../../ver_documento.php?tipo=instructivo_waba_ordenes" target="_blank" rel="noopener" class="btn btn-outline-info btn-sm fw-semibold">
                        <i class="fas fa-up-right-from-square me-1"></i>Abrir PDF
                    </a>
                    <a href="../../ver_documento.php?tipo=instructivo_waba_ordenes&amp;download=1" class="btn btn-sm fw-bold text-white" style="background-color: #E85B14;">
                        <i class="fas fa-download me-1"></i>Descargar Guía PDF
                    </a>
                    <?php if (!empty($es_master)): ?>
                    <a href="../../ver_documento.php?tipo=instructivo_waba_ordenes&amp;edicion=sede&amp;download=1" class="btn btn-outline-warning btn-sm fw-semibold" title="Descargar instructivo edición Cliente / Gerente de Sede">
                        <i class="fas fa-file-arrow-down me-1"></i>PDF Cliente/Sede
                    </a>
                    <?php endif; ?>
                    <button type="button" class="btn-close btn-close-white ms-1" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                </div>
            </div>
            <div class="modal-body p-3 p-md-4" style="background-color: #f8fafc;">
                <div class="alert alert-light border shadow-sm mb-3 small" style="border-left: 4px solid #E85B14 !important;">
                    <i class="fas fa-circle-info text-warning me-1"></i>
                    <?= htmlspecialchars((string)($specGuideWaba['summary'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                </div>
                <div class="row g-3">
                    <?php foreach (($specGuideWaba['sections'] ?? []) as $secW): ?>
                    <div class="col-12 col-lg-6">
                        <div class="card h-100 border shadow-sm" style="border-radius: 12px; overflow: hidden;">
                            <div class="px-3 py-2 fw-bold" style="background: #0f172a; color: #fdba74; font-size: 0.74rem; letter-spacing: 0.03em;">
                                <?= htmlspecialchars((string)($secW['badge'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                            </div>
                            <div class="card-body p-3 bg-white">
                                <h6 class="fw-bold text-dark mb-2"><?= htmlspecialchars((string)($secW['title'] ?? ''), ENT_QUOTES, 'UTF-8') ?></h6>
                                <ol class="small text-secondary ps-3 mb-0" style="line-height: 1.58;">
                                    <?php foreach (($secW['bullets'] ?? []) as $bulW): ?>
                                    <li class="mb-1"><?= htmlspecialchars((string)$bulW, ENT_QUOTES, 'UTF-8') ?></li>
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
