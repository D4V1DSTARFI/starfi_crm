<?php if (!defined('STARFI_MODALS_ALLOWED')) { http_response_code(403); exit('403 Forbidden'); } ?>
<!-- MODAL DE RESUMEN RÁPIDO DE CAPÍTULOS DEL MANUAL ACTIVO -->
<div class="modal fade" id="modalResumenCapManual" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 16px;">
            <div class="modal-header text-white py-3 px-4" style="background: linear-gradient(135deg, #0F172A, #1E293B); border-bottom: 3px solid #E85B14; border-radius: 16px 16px 0 0;">
                <div>
                    <h6 class="modal-title fw-bold mb-0" id="mdlTituloResumenManual">
                        <i class="fa-solid fa-list-ol text-warning me-2"></i>Índice Rápido de Páginas del PDF
                    </h6>
                    <small class="text-white-50" id="mdlSubtituloResumenManual">Salta rápidamente a cualquier página dentro del visor</small>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4" style="background-color: #F8FAFC;">
                <div class="list-group shadow-sm" style="border-radius: 12px; overflow: hidden;">
                    <button type="button" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center py-2.5" onclick="irPaginaPdfManual(1)">
                        <span><strong class="text-warning me-2">Pág. 1</strong> Portada Oficial e Índice Ejecutivo</span>
                        <span class="badge bg-dark rounded-pill">Ir</span>
                    </button>
                    <button type="button" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center py-2.5" onclick="irPaginaPdfManual(2)">
                        <span><strong class="text-warning me-2">Pág. 2</strong> Cap. 01 — Reconocimiento del Panel y Flujo Diario Anti-Bloqueo</span>
                        <span class="badge bg-dark rounded-pill">Ir</span>
                    </button>
                    <button type="button" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center py-2.5" onclick="irPaginaPdfManual(3)">
                        <span><strong class="text-warning me-2">Pág. 3</strong> Cap. 02 — Paso 1: Mensaje, Variables Dinámicas, Flyer y Simulador</span>
                        <span class="badge bg-dark rounded-pill">Ir</span>
                    </button>
                    <button type="button" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center py-2.5" onclick="irPaginaPdfManual(4)">
                        <span><strong class="text-warning me-2">Pág. 4</strong> Cap. 03 — Paso 2: Selección de Audiencia, Lista CSV y Escudo Anti-Fatiga</span>
                        <span class="badge bg-dark rounded-pill">Ir</span>
                    </button>
                    <button type="button" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center py-2.5" onclick="irPaginaPdfManual(5)">
                        <span><strong class="text-warning me-2">Pág. 5</strong> Cap. 04 — Paso 3: Tandas Diarias, Presupuesto USD, Autopilot y Drip</span>
                        <span class="badge bg-dark rounded-pill">Ir</span>
                    </button>
                    <button type="button" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center py-2.5" onclick="irPaginaPdfManual(6)">
                        <span><strong class="text-warning me-2">Pág. 6</strong> Cap. 05 — Aprobación en 2 Pasos, Edición y Consola en Vivo</span>
                        <span class="badge bg-dark rounded-pill">Ir</span>
                    </button>
                    <button type="button" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center py-2.5" onclick="irPaginaPdfManual(7)">
                        <span><strong class="text-warning me-2">Pág. 7</strong> Cap. 06 — Constructor con IA y Plantillas Oficiales Meta</span>
                        <span class="badge bg-dark rounded-pill">Ir</span>
                    </button>
                    <button type="button" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center py-2.5" onclick="irPaginaPdfManual(8)">
                        <span><strong class="text-warning me-2">Pág. 8</strong> Cap. 07 — Auditoría 360°, Estados Financieros y Reglas de Oro</span>
                        <span class="badge bg-dark rounded-pill">Ir</span>
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>
