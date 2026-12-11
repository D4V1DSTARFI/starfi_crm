// modules/waba_ordenes/funciones_waba_ordenes.js
// Controlador Frontend de Órdenes de Cobro y Gestión Transaccional de Pagos Generados (OT 2/5) — STARFI CRM (QA-STD-GLOBAL-2.1)
// 100% escapeHtmlWaba() contra DOM-XSS, protocolo VES-First con tasa oficial BCV, bloqueo anti-doble-clic y 100% SweetAlert2.

function escapeHtmlWaba(value) {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function formatVesWaba(num) {
    const n = parseFloat(num) || 0;
    const fixed = n.toFixed(2);
    const parts = fixed.split('.');
    parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    return parts.join(',');
}

$(document).ready(function () {
    const $root = $('#wabaOrdenesRoot');
    const isMaster = String($root.attr('data-es-master') || '0') === '1';
    const userSedeId = parseInt($root.attr('data-id-sede') || '0', 10) || 0;

    let currentPage = 1;
    let currentPagosPage = 1;
    let currentOrdersMap = {};
    let currentPagosMap = {};
    let selectedMultiOrders = {};
    let currentBcvRate = 1.0000;
    let currentBcvInfo = { tasa_bcv: 1.0000, fecha_valor: '', fuente: 'BCV_OFICIAL' };
    let activeAuditPagoDetail = null;

    const toggleBtn = document.getElementById('toggleSidebar');
    if (toggleBtn) {
        toggleBtn.addEventListener('click', function () {
            const sb = document.getElementById('sidebar');
            if (sb) sb.classList.toggle('collapsed');
        });
    }

    function cargarTasaBcv(onReady) {
        $.ajax({
            url: 'back_waba_ordenes.php',
            type: 'POST',
            dataType: 'json',
            data: { action: 'get_bcv_rate' },
            success: function (res) {
                if (res && res.status === 'success') {
                    currentBcvRate = parseFloat(res.tasa_bcv) > 0 ? parseFloat(res.tasa_bcv) : 1.0000;
                    currentBcvInfo = res;
                    $('#lblTasaBcvValor').text('Bs. ' + formatVesWaba(currentBcvRate) + ' / USD');
                    $('#lblConsTasaBcv').text('Bs. ' + currentBcvRate.toFixed(4).replace('.', ','));
                    actualizarBarraMultiSeleccion();
                    recalcularTotalesConsolidado();
                }
            },
            complete: function () {
                if (typeof onReady === 'function') onReady();
            }
        });
    }

    cargarTasaBcv(function () {
        if (!isMaster) {
            cargarEstadoCuentaCliente();
        }
        cargarOrdenes(1);
        cargarPagosGenerados(1);
    });

    // =========================================================================
    // PORTAL EJECUTIVO CLIENTE/SEDE: "MIS FACTURAS Y ESTADO DE CUENTA" (OT 4/5)
    // =========================================================================
    function renderSemaforoLineaCliente(lineaObj) {
        const l = lineaObj || {};
        const color = String(l.semaforo || 'VERDE').toUpperCase();
        const $card = $('#kpiCliSemaforoCard');
        const $tit = $('#kpiCliSemaforoTitulo');
        const $num = $('#kpiCliSemaforoLineaNum');
        const $desc = $('#kpiCliSemaforoDesc');

        $('#lampWabaRojo, #lampWabaAmarillo, #lampWabaVerde').removeClass('is-active');

        if (color === 'ROJO') {
            $('#lampWabaRojo').addClass('is-active');
            $card.css('border-left', '4px solid #dc2626');
            $tit.removeClass('text-success text-warning').addClass('text-danger').text(String(l.etiqueta || 'SUSPENDIDA POR MORA'));
        } else if (color === 'AMARILLO') {
            $('#lampWabaAmarillo').addClass('is-active');
            $card.css('border-left', '4px solid #d97706');
            $tit.removeClass('text-success text-danger').css('color', '#b45309').text(String(l.etiqueta || 'ATENCIÓN REQUERIDA'));
        } else {
            $('#lampWabaVerde').addClass('is-active');
            $card.css('border-left', '4px solid #16a34a');
            $tit.removeClass('text-danger text-warning').css('color', '').addClass('text-success').text(String(l.etiqueta || 'LÍNEA OPERATIVA · AL DÍA'));
        }

        const tel = String(l.numero_principal || '').trim();
        const actCnt = parseInt(l.lineas_activas_count, 10) || 0;
        const totCnt = parseInt(l.lineas_total_count, 10) || 0;
        if (tel !== '') {
            $num.html('<i class="fab fa-whatsapp text-success me-1"></i>Línea: <strong>' + escapeHtmlWaba(tel) + '</strong> <small class="text-muted">(' + escapeHtmlWaba(actCnt) + '/' + escapeHtmlWaba(totCnt) + ' activa)</small>');
        } else if (totCnt > 0) {
            $num.html('<i class="fab fa-whatsapp text-secondary me-1"></i>' + escapeHtmlWaba(actCnt) + ' de ' + escapeHtmlWaba(totCnt) + ' línea(s) activa(s)');
        } else {
            $num.html('<i class="fab fa-whatsapp text-muted me-1"></i>Sin línea oficial vinculada');
        }
        $desc.text(String(l.descripcion || ''));
    }

    function renderBannerObservacionesTesoreria(obsList) {
        const $banner = $('#bannerObservacionesTesoreria');
        if (!Array.isArray(obsList) || obsList.length === 0) {
            $banner.addClass('d-none').empty();
            return;
        }

        let rowsHtml = '';
        obsList.forEach(function (po) {
            const pid = parseInt(po.id, 10) || 0;
            if (pid > 0) {
                currentPagosMap[pid] = po;
            }
            const cod = po.codigo_pago || ('PAG-' + pid);
            const intento = parseInt(po.intento_nro, 10) || 1;
            const usd = (parseFloat(po.monto_total_usd) || 0).toFixed(2);
            const ves = formatVesWaba(po.monto_equivalente_ves || 0);
            const motivo = po.motivo_observacion || 'Verifique los datos y soporte adjunto del pago.';

            let ordsTxt = '';
            if (Array.isArray(po.ordenes_items) && po.ordenes_items.length > 0) {
                ordsTxt = po.ordenes_items.map(function (it) {
                    return escapeHtmlWaba(it.codigo_orden || ('#' + it.id_orden));
                }).join(', ');
            }

            rowsHtml +=
                '<div class="bg-white border border-warning rounded-3 p-2.5 px-3 mt-2 d-flex flex-wrap justify-content-between align-items-center gap-2">' +
                    '<div style="min-width: 0; flex: 1 1 260px;">' +
                        '<div class="small fw-bold text-dark">' +
                            '<span class="badge bg-danger me-1">OBSERVADO POR TESORERÍA</span> ' +
                            '<code>' + escapeHtmlWaba(cod) + '</code> · Intento #' + escapeHtmlWaba(intento) +
                            ' · <span class="text-primary">$' + escapeHtmlWaba(usd) + ' USD</span> <small class="text-muted">(Bs. ' + escapeHtmlWaba(ves) + ')</small>' +
                            (ordsTxt ? ' · <small class="text-secondary">Facturas: ' + ordsTxt + '</small>' : '') +
                        '</div>' +
                        '<div class="small text-danger mt-1">' +
                            '<i class="fas fa-comment-exclamation me-1"></i><strong>Motivo de Tesorería:</strong> ' + escapeHtmlWaba(motivo) +
                        '</div>' +
                    '</div>' +
                    '<div class="d-flex flex-wrap gap-2">' +
                        '<button type="button" class="btn btn-sm btn-warning text-dark fw-bold btn-subsanar-pago-tx" data-id-pago="' + escapeHtmlWaba(pid) + '">' +
                            '<i class="fas fa-rotate me-1"></i> Subsanar Comprobante Ahora' +
                        '</button>' +
                        '<button type="button" class="btn btn-sm btn-outline-dark btn-auditar-pago-tx" data-id-pago="' + escapeHtmlWaba(pid) + '">' +
                            '<i class="fas fa-eye me-1"></i> Ver Expediente' +
                        '</button>' +
                    '</div>' +
                '</div>';
        });

        $banner.html(
            '<div class="d-flex flex-wrap align-items-center justify-content-between gap-2">' +
                '<div class="fw-bold text-danger">' +
                    '<i class="fas fa-triangle-exclamation me-2"></i>Atención Requerida: Tesorería registró observaciones en ' + escapeHtmlWaba(obsList.length) + ' reporte(s) de pago' +
                '</div>' +
                '<small class="text-dark fw-semibold">Su historial previo se conserva intacto; envíe la subsanación en 1 clic:</small>' +
            '</div>' +
            rowsHtml
        ).removeClass('d-none');
    }

    function cargarEstadoCuentaCliente(onDone) {
        if (isMaster) {
            if (typeof onDone === 'function') onDone();
            return;
        }
        $.ajax({
            url: 'back_waba_ordenes.php',
            type: 'POST',
            dataType: 'json',
            data: { action: 'get_account_statement' },
            success: function (res) {
                if (!res || res.status !== 'success') return;

                if (res.bcv && parseFloat(res.bcv.tasa_bcv) > 0) {
                    currentBcvRate = parseFloat(res.bcv.tasa_bcv);
                    currentBcvInfo = res.bcv;
                    $('#lblTasaBcvValor').text('Bs. ' + formatVesWaba(currentBcvRate) + ' / USD');
                    $('#lblConsTasaBcv').text('Bs. ' + currentBcvRate.toFixed(4).replace('.', ','));
                }

                const k = res.kpis_estado_cuenta || {};
                const sp = k.saldo_pendiente || {};
                const vc = k.vencimiento || {};
                const cc = k.consumo_en_curso || {};
                const el = k.estado_linea || {};

                // KPI 1: Saldo Total Por Pagar
                const saldoUsd = parseFloat(sp.saldo_total_usd) || 0;
                const saldoVes = parseFloat(sp.saldo_total_ves) || 0;
                const pendCnt = parseInt(sp.facturas_pendientes_count, 10) || 0;
                const revUsd = parseFloat(sp.en_revision_usd) || 0;
                $('#kpiCliSaldoTotalUsd').text('$' + saldoUsd.toFixed(2) + ' USD');
                $('#kpiCliSaldoTotalVes').text('Equiv. BCV: Bs. ' + formatVesWaba(saldoVes));
                $('#kpiCliSaldoSub').text(
                    pendCnt + ' factura(s) por reportar' +
                    (revUsd > 0 ? (' · En revisión: $' + revUsd.toFixed(2)) : ' · Pagado: $' + (parseFloat(sp.total_pagado_verificado_usd) || 0).toFixed(2))
                );

                if (pendCnt > 0) {
                    $('#badgeFacturasPendientesTab').text(String(pendCnt)).removeClass('d-none');
                } else {
                    $('#badgeFacturasPendientesTab').addClass('d-none');
                }

                // KPI 2: Facturas Vencidas / Próximo Vencimiento
                const vencCnt = parseInt(vc.vencidas_count, 10) || 0;
                const vencUsd = parseFloat(vc.monto_vencido_usd) || 0;
                const vencVes = parseFloat(vc.monto_vencido_ves) || 0;
                const prox = vc.proximo_vencimiento || null;

                if (vencCnt > 0) {
                    $('#kpiCliVencidasCard').css('border-left', '4px solid #dc2626');
                    $('#kpiCliVencidasIcon').css({ background: 'rgba(220, 38, 38, 0.12)', color: '#dc2626' }).html('<i class="fas fa-calendar-xmark"></i>');
                    $('#kpiCliVencidasValor').removeClass('text-success text-dark').addClass('text-danger').text(vencCnt + (vencCnt === 1 ? ' Factura Vencida' : ' Facturas Vencidas'));
                    $('#kpiCliVencidasMonto').removeClass('text-secondary').addClass('text-danger').text('Mora: $' + vencUsd.toFixed(2) + ' (Bs. ' + formatVesWaba(vencVes) + ')');
                    $('#kpiCliProximoVencSub').text(
                        prox
                            ? ('Próx. factura: ' + prox.fecha_vencimiento + ' (' + prox.codigo_orden + ')')
                            : ('Vencida desde: ' + (vc.vencida_mas_antigua_fecha || '-'))
                    );
                } else if (prox) {
                    const diasR = parseInt(prox.dias_restantes, 10) || 0;
                    const esPronto = diasR <= 2;
                    $('#kpiCliVencidasCard').css('border-left', esPronto ? '4px solid #d97706' : '4px solid #2563eb');
                    $('#kpiCliVencidasIcon').css({
                        background: esPronto ? 'rgba(217, 119, 6, 0.12)' : 'rgba(37, 99, 235, 0.1)',
                        color: esPronto ? '#d97706' : '#2563eb'
                    }).html('<i class="fas fa-calendar-day"></i>');
                    $('#kpiCliVencidasValor').removeClass('text-danger text-success').addClass('text-dark').text(String(prox.fecha_vencimiento));
                    $('#kpiCliVencidasMonto').removeClass('text-danger').addClass('text-secondary').text(
                        prox.codigo_orden + ' · $' + (parseFloat(prox.saldo_usd) || 0).toFixed(2) + ' USD'
                    );
                    $('#kpiCliProximoVencSub').text(
                        diasR === 0 ? 'Vence hoy · Reporte su pago a tiempo' : ('0 vencidas · Vence en ' + diasR + (diasR === 1 ? ' día' : ' días'))
                    );
                } else {
                    $('#kpiCliVencidasCard').css('border-left', '4px solid #16a34a');
                    $('#kpiCliVencidasIcon').css({ background: 'rgba(22, 163, 74, 0.12)', color: '#16a34a' }).html('<i class="fas fa-calendar-check"></i>');
                    $('#kpiCliVencidasValor').removeClass('text-danger text-dark').addClass('text-success').text('0 Vencidas');
                    $('#kpiCliVencidasMonto').removeClass('text-danger').addClass('text-secondary').text('Cuenta 100% Solvente');
                    $('#kpiCliProximoVencSub').text('Sin facturas pendientes por vencer');
                }

                // KPI 3: Consumo Acumulado en Curso
                const proyUsd = parseFloat(cc.monto_proyectado_usd) || 0;
                const proyVes = parseFloat(cc.monto_proyectado_ves) || 0;
                const msjFact = parseInt(cc.mensajes_facturables, 10) || 0;
                const msjTot = parseInt(cc.mensajes_totales, 10) || 0;
                const limUsd = parseFloat(cc.limite_facturacion_usd) || 0;
                const pctUmb = parseFloat(cc.porcentaje_umbral) || 0;

                $('#kpiCliConsumoUsd').text('$' + proyUsd.toFixed(2) + ' USD');
                $('#kpiCliConsumoVes').text('Proyección BCV: Bs. ' + formatVesWaba(proyVes));
                $('#kpiCliConsumoSub').text(
                    msjFact + ' msjs facturables (' + msjTot + ' totales) · ' +
                    (cc.proximo_corte_fecha ? ('Próx. corte: ' + cc.proximo_corte_fecha) : (cc.proximo_corte_etiqueta || 'Ciclo activo'))
                );
                if (limUsd > 0) {
                    $('#kpiCliUmbralPct').text(pctUmb.toFixed(1) + '% de $' + limUsd.toFixed(2));
                    $('#kpiCliUmbralBar').css('width', Math.min(100, Math.max(0, pctUmb)) + '%');
                    $('#kpiCliUmbralWrap').removeClass('d-none');
                } else {
                    $('#kpiCliUmbralWrap').addClass('d-none');
                }

                // KPI 4: Semáforo de Estatus de la Línea WABA
                renderSemaforoLineaCliente(el);

                // Alertas prominentes ante observaciones de Tesorería
                renderBannerObservacionesTesoreria(res.observaciones_tesoreria || []);
            },
            complete: function () {
                if (typeof onDone === 'function') onDone();
            }
        });
    }

    $(document).on('click', '.btn-quick-estado-cli', function () {
        const $pill = $(this);
        const est = String($pill.attr('data-estado') || '');
        $('.btn-quick-estado-cli').removeClass('active');
        $pill.addClass('active');
        $('#filter_estado').val(est);
        cargarOrdenes(1);
    });

    $('#btnSeleccionarTodasPendientesCli').on('click', function () {
        const $visibles = $('.chk-orden-multi');
        if ($visibles.length > 0) {
            $('#chkAllOrdenesPend').prop('checked', true).trigger('change');
        } else {
            abrirModalConsolidado(userSedeId, [], null);
        }
    });

    if (isMaster) {
        $('#badgeTasaBcvHeader').on('click', function () {
            $('#inpTasaBcvUsd').val(currentBcvRate.toFixed(4));
            $('#inpTasaBcvEur').val(currentBcvInfo.tasa_eur ? parseFloat(currentBcvInfo.tasa_eur).toFixed(4) : '');
            $('#lblFuenteTasaActual').text('Fuente activa: ' + (currentBcvInfo.fuente || 'BCV') + ' (' + (currentBcvInfo.fecha_valor || '') + ')');
            $('#modalTasaBcvWaba').modal('show');
        });

        $('#formTasaBcvWaba').on('submit', function (e) {
            e.preventDefault();
            const $btn = $('#btnGuardarTasaBcv');
            if ($btn.prop('disabled')) return;
            $btn.prop('disabled', true);
            $.ajax({
                url: 'back_waba_ordenes.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    action: 'save_bcv_rate',
                    tasa_bcv: $('#inpTasaBcvUsd').val(),
                    tasa_eur: $('#inpTasaBcvEur').val()
                },
                success: function (res) {
                    if (res && res.status === 'success') {
                        $('#modalTasaBcvWaba').modal('hide');
                        Swal.fire('Tasa BCV Actualizada', String(res.message || 'Tasa guardada.'), 'success');
                        cargarTasaBcv();
                    } else {
                        Swal.fire('Atención', (res && res.message) ? String(res.message) : 'No se pudo actualizar la tasa.', 'warning');
                    }
                },
                error: function () {
                    Swal.fire('Error', 'Fallo de comunicación al guardar la tasa BCV.', 'error');
                },
                complete: function () {
                    $btn.prop('disabled', false);
                }
            });
        });
    }

    // =========================================================================
    // PESTAÑA 1: ÓRDENES DE COBRO (FACTURAS) Y SELECCIÓN MULTI-FACTURA
    // =========================================================================
    $('#formFiltrosOrdenesWaba').on('submit', function (e) {
        e.preventDefault();
        const $btn = $('#btnFiltrar');
        if ($btn.prop('disabled')) return;
        $btn.prop('disabled', true);
        cargarOrdenes(1, function () {
            $btn.prop('disabled', false);
        });
    });

    $('#filter_estado, #filter_sede').on('change', function () {
        const estVal = String($('#filter_estado').val() || '');
        $('.btn-quick-estado-cli').removeClass('active');
        $('.btn-quick-estado-cli[data-estado="' + estVal + '"]').addClass('active');
        cargarOrdenes(1);
    });

    $('#btnLimpiar').on('click', function () {
        const $btn = $(this);
        if ($btn.prop('disabled')) return;
        $btn.prop('disabled', true);
        if (isMaster) {
            $('#filter_sede').val('');
        }
        $('#filter_estado').val('');
        $('.btn-quick-estado-cli').removeClass('active');
        $('.btn-quick-estado-cli[data-estado=""]').addClass('active');
        $('#filter_fecha_desde').val('');
        $('#filter_fecha_hasta').val('');
        cargarOrdenes(1, function () {
            $btn.prop('disabled', false);
        });
    });

    $(document).on('click', '.page-link-btn', function (e) {
        e.preventDefault();
        const page = parseInt($(this).attr('data-page'), 10);
        if (page > 0) {
            cargarOrdenes(page);
        }
    });

    function renderEstadoBadge(estadoRaw) {
        const estado = String(estadoRaw || '').toUpperCase();
        if (estado === 'PENDIENTE') {
            return '<span class="badge bg-warning text-dark"><i class="fas fa-clock me-1"></i>PENDIENTE</span>';
        }
        if (estado === 'EN_REVISION') {
            return '<span class="badge bg-info text-dark"><i class="fas fa-magnifying-glass-dollar me-1"></i>PAGADA (PEND. REVISIÓN)</span>';
        }
        if (estado === 'PAGADO') {
            return '<span class="badge bg-success"><i class="fas fa-check-circle me-1"></i>PAGADO</span>';
        }
        if (estado === 'FUSIONADO') {
            return '<span class="badge bg-secondary"><i class="fas fa-code-merge me-1"></i>FUSIONADO</span>';
        }
        return '<span class="badge bg-light text-dark border">' + escapeHtmlWaba(estado) + '</span>';
    }

    function renderEstadoPagoTxBadge(estadoRaw, subsanadoId) {
        const est = String(estadoRaw || '').toUpperCase();
        if (est === 'REPORTADO') {
            return '<span class="badge bg-primary"><i class="fas fa-paper-plane me-1"></i>REPORTADO</span>';
        }
        if (est === 'EN_REVISION') {
            return '<span class="badge bg-info text-dark"><i class="fas fa-magnifying-glass-dollar me-1"></i>EN REVISIÓN</span>';
        }
        if (est === 'VERIFICADO') {
            return '<span class="badge bg-success"><i class="fas fa-check-double me-1"></i>VERIFICADO</span>';
        }
        if (est === 'OBSERVADO_RECHAZADO') {
            const subTag = (parseInt(subsanadoId, 10) > 0)
                ? '<br><span class="badge bg-secondary mt-1" style="font-size:0.65rem;">Subsanado</span>'
                : '<br><span class="badge bg-warning text-dark mt-1" style="font-size:0.65rem;">Requiere Subsanación</span>';
            return '<span class="badge bg-danger"><i class="fas fa-triangle-exclamation me-1"></i>OBSERVADO / RECHAZADO</span>' + subTag;
        }
        return '<span class="badge bg-secondary">' + escapeHtmlWaba(est) + '</span>';
    }

    function actualizarBarraMultiSeleccion() {
        const keys = Object.keys(selectedMultiOrders);
        const $bar = $('#barraSeleccionMultiFactura');
        if (keys.length === 0) {
            $bar.addClass('d-none');
            $('#chkAllOrdenesPend').prop('checked', false);
            return;
        }
        let sumUsd = 0;
        let sumVesFirst = 0;
        keys.forEach(function (k) {
            const item = selectedMultiOrders[k];
            const u = parseFloat(item.saldo_usd) || 0;
            const v = parseFloat((u * currentBcvRate).toFixed(2));
            sumUsd = parseFloat((sumUsd + u).toFixed(2));
            sumVesFirst = parseFloat((sumVesFirst + v).toFixed(2));
        });
        $('#lblCantSelMulti').text(String(keys.length));
        $('#lblUsdSelMulti').text('$' + sumUsd.toFixed(2) + ' USD');
        $('#lblVesSelMulti').text('Bs. ' + formatVesWaba(sumVesFirst));
        $bar.removeClass('d-none');
    }

    $(document).on('change', '.chk-orden-multi', function () {
        const $chk = $(this);
        const idOrd = parseInt($chk.val(), 10) || 0;
        const o = currentOrdersMap[idOrd];
        if (!o) return;

        if ($chk.is(':checked')) {
            const existingKeys = Object.keys(selectedMultiOrders);
            if (existingKeys.length > 0) {
                const firstSede = selectedMultiOrders[existingKeys[0]].id_sede;
                if (parseInt(o.id_sede, 10) !== firstSede) {
                    $chk.prop('checked', false);
                    Swal.fire('Sedes distintas', 'Para un Pago Consolidado Multi-Factura, todas las facturas seleccionadas deben pertenecer a la misma sede.', 'info');
                    return;
                }
            }
            const montoTot = parseFloat(o.monto_total) || 0;
            const saldo = (o.saldo_pendiente_usd !== undefined) ? parseFloat(o.saldo_pendiente_usd) : montoTot;
            selectedMultiOrders[idOrd] = {
                id_orden: idOrd,
                id_sede: parseInt(o.id_sede, 10) || 0,
                nombre_sede: o.nombre_sede || '',
                saldo_usd: saldo > 0 ? saldo : montoTot
            };
        } else {
            delete selectedMultiOrders[idOrd];
        }
        actualizarBarraMultiSeleccion();
    });

    $('#chkAllOrdenesPend').on('change', function () {
        const checked = $(this).is(':checked');
        if (!checked) {
            $('.chk-orden-multi').prop('checked', false);
            selectedMultiOrders = {};
            actualizarBarraMultiSeleccion();
            return;
        }
        let targetSede = 0;
        const existingKeys = Object.keys(selectedMultiOrders);
        if (existingKeys.length > 0) {
            targetSede = selectedMultiOrders[existingKeys[0]].id_sede;
        }
        $('.chk-orden-multi').each(function () {
            const idOrd = parseInt($(this).val(), 10) || 0;
            const o = currentOrdersMap[idOrd];
            if (!o) return;
            const sId = parseInt(o.id_sede, 10) || 0;
            if (targetSede === 0) targetSede = sId;
            if (sId === targetSede) {
                $(this).prop('checked', true);
                const montoTot = parseFloat(o.monto_total) || 0;
                const saldo = (o.saldo_pendiente_usd !== undefined) ? parseFloat(o.saldo_pendiente_usd) : montoTot;
                selectedMultiOrders[idOrd] = {
                    id_orden: idOrd,
                    id_sede: sId,
                    nombre_sede: o.nombre_sede || '',
                    saldo_usd: saldo > 0 ? saldo : montoTot
                };
            }
        });
        actualizarBarraMultiSeleccion();
    });

    $('#btnLimpiarSeleccionMulti').on('click', function () {
        selectedMultiOrders = {};
        $('.chk-orden-multi, #chkAllOrdenesPend').prop('checked', false);
        actualizarBarraMultiSeleccion();
    });

    $('#btnPagarSeleccionMulti').on('click', function () {
        const keys = Object.keys(selectedMultiOrders);
        if (keys.length === 0) return;
        const firstSede = selectedMultiOrders[keys[0]].id_sede;
        const preselectedIds = keys.map(function (k) { return parseInt(k, 10); });
        abrirModalConsolidado(firstSede, preselectedIds, null);
    });

    $('#btnAbrirPagoConsolidadoHeader').on('click', function () {
        const keys = Object.keys(selectedMultiOrders);
        if (keys.length > 0) {
            const firstSede = selectedMultiOrders[keys[0]].id_sede;
            const preselectedIds = keys.map(function (k) { return parseInt(k, 10); });
            abrirModalConsolidado(firstSede, preselectedIds, null);
        } else {
            const filterSede = parseInt($('#filter_sede').val() || '0', 10) || (isMaster ? 0 : userSedeId);
            abrirModalConsolidado(filterSede, [], null);
        }
    });

    function cargarOrdenes(page, onDone) {
        currentPage = page || 1;

        const reqData = {
            action: 'get_orders',
            page: currentPage,
            id_sede: $('#filter_sede').val() || '',
            estado: $('#filter_estado').val() || '',
            fecha_desde: $('#filter_fecha_desde').val() || '',
            fecha_hasta: $('#filter_fecha_hasta').val() || ''
        };

        $.ajax({
            url: 'back_waba_ordenes.php',
            type: 'POST',
            dataType: 'json',
            data: reqData,
            success: function (res) {
                if (res && res.status === 'success') {
                    if (res.kpis) {
                        $('#kpiTotalFacturado').text('$' + (parseFloat(res.kpis.total_facturado) || 0).toFixed(2));
                        $('#kpiTotalCobrado').text('$' + (parseFloat(res.kpis.total_cobrado) || 0).toFixed(2));
                        $('#kpiPorCobrar').text('$' + (parseFloat(res.kpis.por_cobrar) || 0).toFixed(2));
                        $('#kpiEnRevisionSub').text('En revisión: $' + (parseFloat(res.kpis.en_revision) || 0).toFixed(2));
                        if (isMaster && res.kpis.margen_neto !== undefined) {
                            $('#kpiMargenNeto').text('$' + (parseFloat(res.kpis.margen_neto) || 0).toFixed(2));
                            $('#kpiMargenCobradoSub').text('Margen cobrado: $' + (parseFloat(res.kpis.margen_cobrado) || 0).toFixed(2));
                        }
                    }

                    const $bannerMora = $('#bannerSedesMoraWaba');
                    if (Array.isArray(res.sedes_en_mora) && res.sedes_en_mora.length > 0) {
                        let itemsHtml = '';
                        res.sedes_en_mora.forEach(function (sm) {
                            itemsHtml += '<li class="mb-1"><strong>' + escapeHtmlWaba(sm.nombre_sede || ('Sede #' + sm.id_sede)) + ':</strong> ' + escapeHtmlWaba(sm.motivo || 'Órdenes vencidas impagas') + '</li>';
                        });
                        $bannerMora.html(
                            '<div class="d-flex align-items-start gap-3">' +
                                '<i class="fas fa-ban fa-2x text-danger mt-1"></i>' +
                                '<div>' +
                                    '<div class="fw-bold">Bloqueo Preventivo Activo (<code>SUSPENDIDA_POR_MORA</code>)</div>' +
                                    '<div class="small mb-1">El envío de nuevas campañas de difusión y plantillas pagas se encuentra bloqueado preventivamente hasta conciliar las órdenes vencidas:</div>' +
                                    '<ul class="small mb-0 ps-3">' + itemsHtml + '</ul>' +
                                '</div>' +
                            '</div>'
                        ).removeClass('d-none');
                    } else {
                        $bannerMora.addClass('d-none').empty();
                    }

                    const $tbody = $('#tablaOrdenes tbody');
                    $tbody.empty();
                    currentOrdersMap = {};

                    const colSpan = isMaster ? 13 : 10;
                    if (!Array.isArray(res.data) || res.data.length === 0) {
                        $tbody.append('<tr><td colspan="' + colSpan + '" class="text-center py-4 text-muted waba-empty-row-cell">No se encontraron órdenes para los filtros seleccionados</td></tr>');
                        $('#paginationContainer').attr('style', 'display: none !important;');
                        return;
                    }

                    res.data.forEach(function (o) {
                        const orderId = parseInt(o.id, 10) || 0;
                        currentOrdersMap[orderId] = o;
                        const estadoUpper = String(o.estado || '').toUpperCase();
                        const badge = renderEstadoBadge(o.estado);

                        let chkCell = '<td class="text-center" data-label="Selección"><span class="text-muted small">-</span></td>';
                        if (estadoUpper === 'PENDIENTE') {
                            const isChecked = selectedMultiOrders[orderId] ? 'checked' : '';
                            chkCell = '<td class="text-center" data-label="Seleccionar"><input type="checkbox" class="form-check-input chk-orden-multi" value="' + escapeHtmlWaba(orderId) + '" ' + isChecked + ' title="Marcar factura para pago directo o consolidado"></td>';
                        }

                        let pagoResumen = '<span class="text-muted small">-</span>';
                        if (o.metodo_pago) {
                            pagoResumen =
                                '<span class="fw-semibold small">' + escapeHtmlWaba(o.metodo_pago) + '</span><br>' +
                                '<small class="text-muted">Ref: ' + escapeHtmlWaba(o.referencia_pago || '-') + '</small>';
                        }

                        const cTotalNum = parseFloat(o.monto_total) || 0;
                        const cAbonadoNum = parseFloat(o.monto_abonado_usd) || 0;
                        const cSaldoNum = (o.saldo_pendiente_usd !== undefined) ? parseFloat(o.saldo_pendiente_usd) : (estadoUpper === 'PAGADO' ? 0 : cTotalNum);
                        const cSaldoVes = parseFloat((cSaldoNum * currentBcvRate).toFixed(2));
                        let abonoSub = '';
                        if (cAbonadoNum > 0 && estadoUpper !== 'PAGADO') {
                            abonoSub = '<br><small class="text-success fw-semibold">Abonado: $' + escapeHtmlWaba(cAbonadoNum.toFixed(2)) + '</small>' +
                                       '<br><small class="text-danger fw-bold">Resta: $' + escapeHtmlWaba(cSaldoNum.toFixed(2)) + '</small>';
                        }
                        if (!isMaster && estadoUpper !== 'PAGADO' && cSaldoNum > 0) {
                            abonoSub += '<br><small class="text-muted" style="font-size:0.71rem;">Bs. ' + escapeHtmlWaba(formatVesWaba(cSaldoVes)) + '</small>';
                        }

                        let colsPrecios = '';
                        if (isMaster) {
                            const cMeta = (parseFloat(o.costo_meta) || 0).toFixed(2);
                            const cMargen = (parseFloat(o.margen_ganancia) || 0).toFixed(2);
                            colsPrecios =
                                '<td data-label="Costo Base Meta">$' + escapeHtmlWaba(cMeta) + '</td>' +
                                '<td class="text-info fw-semibold" data-label="Margen CRM">$' + escapeHtmlWaba(cMargen) + '</td>' +
                                '<td class="fw-bold text-primary" data-label="Total / Saldo">$' + escapeHtmlWaba(cTotalNum.toFixed(2)) + abonoSub + '</td>';
                        } else {
                            colsPrecios = '<td class="fw-bold text-primary" data-label="Total / Saldo">$' + escapeHtmlWaba(cTotalNum.toFixed(2)) + abonoSub + '</td>';
                        }

                        let colNotif = '';
                        if (isMaster) {
                            const cantNotif = parseInt(o.notificacion_enviada, 10) || 0;
                            const notifBadge = cantNotif > 0
                                ? '<span class="badge bg-info text-dark"><i class="fas fa-check-double"></i> Enviada (' + escapeHtmlWaba(cantNotif) + ')</span>'
                                : '<span class="badge bg-light text-dark border"><i class="fas fa-clock"></i> Pendiente</span>';
                            colNotif = '<td data-label="Notificaciones">' + notifBadge + '</td>';
                        }

                        const pdfHref = o.pdf_view_url || ('../../imprimir_orden_waba.php?id=' + encodeURIComponent(orderId));
                        const pdfDownloadHref = o.pdf_download_url || ('../../imprimir_orden_waba.php?id=' + encodeURIComponent(orderId) + '&download=1');
                        let btns = '<a href="' + escapeHtmlWaba(pdfDownloadHref) + '" class="btn btn-sm btn-outline-primary fw-semibold btn-descargar-orden-pdf" title="Descargar Orden de Cobro / Factura PDF en 1 clic"><i class="fas fa-download me-1"></i>PDF</a>';
                        btns += '<a href="' + escapeHtmlWaba(pdfHref) + '" target="_blank" class="btn btn-sm btn-outline-secondary" title="Abrir vista de impresión PDF"><i class="fas fa-eye"></i></a>';
                        btns += '<button type="button" class="btn btn-sm btn-outline-info btn-detalle" data-id="' + escapeHtmlWaba(orderId) + '" title="Ver Desglose de Consumo"><i class="fas fa-list me-1"></i>Desglose</button>';

                        if (estadoUpper === 'PENDIENTE') {
                            btns += '<button type="button" class="btn btn-sm btn-success text-white fw-semibold btn-pagar" data-id="' + escapeHtmlWaba(orderId) + '" title="Reportar Pago Directo"><i class="fas fa-hand-holding-dollar me-1"></i>Reportar Pago</button>';
                            if (o.ultimo_pago_id) {
                                btns += '<button type="button" class="btn btn-sm btn-outline-warning text-dark btn-ver-pago-orden" data-id="' + escapeHtmlWaba(orderId) + '" title="Ver Historial de Intentos / Observaciones de Tesorería"><i class="fas fa-clock-rotate-left"></i></button>';
                            }
                        } else if (estadoUpper === 'EN_REVISION') {
                            if (isMaster) {
                                btns += '<button type="button" class="btn btn-sm btn-warning text-dark fw-bold btn-ver-pago-orden" data-id="' + escapeHtmlWaba(orderId) + '" title="Verificar Pago Reportado"><i class="fas fa-magnifying-glass-dollar me-1"></i>Verificar Pago</button>';
                            } else {
                                btns += '<button type="button" class="btn btn-sm btn-outline-dark btn-ver-pago-orden" data-id="' + escapeHtmlWaba(orderId) + '" title="Ver Seguimiento del Pago en Revisión"><i class="fas fa-receipt me-1"></i>Seguimiento</button>';
                            }
                        } else if (estadoUpper === 'PAGADO') {
                            if (o.recibo_verificado_download_url || o.ultimo_pago_id) {
                                const recVerDl = o.recibo_verificado_download_url || ('../../imprimir_orden_waba.php?id_pago=' + encodeURIComponent(o.ultimo_pago_id) + '&download=1');
                                btns += '<a href="' + escapeHtmlWaba(recVerDl) + '" class="btn btn-sm btn-success text-white fw-semibold btn-descargar-recibo-verificado" title="Descargar Recibo de Pago Verificado en 1 clic"><i class="fas fa-file-circle-check me-1"></i>Recibo</a>';
                            }
                            btns += '<button type="button" class="btn btn-sm btn-outline-dark fw-semibold btn-ver-pago-orden" data-id="' + escapeHtmlWaba(orderId) + '" title="Ver Soporte y Expediente Conciliado"><i class="fas fa-receipt"></i></button>';
                        }

                        if (isMaster) {
                            if (estadoUpper === 'PENDIENTE') {
                                btns += '<button type="button" class="btn btn-sm btn-outline-primary btn-notificar" data-id="' + escapeHtmlWaba(orderId) + '" title="Reenviar Notificación"><i class="fas fa-paper-plane"></i></button>';
                            }
                            btns += '<button type="button" class="btn btn-sm btn-outline-danger btn-eliminar" data-id="' + escapeHtmlWaba(orderId) + '" title="Eliminar Orden"><i class="fas fa-trash"></i></button>';
                        }

                        const codigoLabel = o.codigo_orden ? ('<br><small class="text-muted">' + escapeHtmlWaba(o.codigo_orden) + '</small>') : '';
                        const tipoCorteTxt = String(o.tipo_corte || 'MANUAL').toUpperCase();
                        const corteBadge = '<br><span class="badge bg-light text-secondary border mt-1" style="font-size:0.65rem;">' + escapeHtmlWaba(tipoCorteTxt) + '</span>';

                        let vencBadge = '<span class="small fw-semibold">' + escapeHtmlWaba(o.fecha_vencimiento || '-') + '</span>';
                        if (parseInt(o.es_vencida, 10) === 1) {
                            vencBadge += '<br><span class="badge bg-danger"><i class="fas fa-triangle-exclamation me-1"></i>VENCIDA (MORA)</span>';
                        } else if (parseInt(o.por_vencer, 10) === 1) {
                            vencBadge += '<br><span class="badge bg-warning text-dark"><i class="fas fa-bell me-1"></i>Por Vencer</span>';
                        } else if (estadoUpper === 'PAGADO') {
                            vencBadge += '<br><small class="text-success">Solvente</small>';
                        }

                        const tr =
                            '<tr>' +
                                chkCell +
                                '<td data-label="# Factura / Orden"><b>#' + escapeHtmlWaba(orderId) + '</b>' + codigoLabel + corteBadge + '</td>' +
                                '<td data-label="Sede">' + escapeHtmlWaba(o.nombre_sede || '') + '</td>' +
                                '<td data-label="Periodo"><span>' + escapeHtmlWaba(o.fecha_desde || '') + '<br><small class="text-muted">al ' + escapeHtmlWaba(o.fecha_hasta || '') + '</small></span></td>' +
                                '<td data-label="Vencimiento"><span>' + vencBadge + '</span></td>' +
                                '<td data-label="Mensajes">' + escapeHtmlWaba(parseInt(o.mensajes_totales, 10) || 0) + '</td>' +
                                colsPrecios +
                                '<td data-label="Estado">' + badge + '</td>' +
                                '<td data-label="Método / Ref."><span>' + pagoResumen + '</span></td>' +
                                colNotif +
                                '<td class="text-end" data-label="Acciones"><div class="waba-action-stack">' + btns + '</div></td>' +
                            '</tr>';
                        $tbody.append(tr);
                    });

                    const totalPages = parseInt(res.total_pages, 10) || 0;
                    const curPage = parseInt(res.current_page, 10) || 1;
                    const totalItems = parseInt(res.total_records, 10) || 0;

                    if (totalPages > 1) {
                        $('#paginationContainer').attr('style', 'display: flex !important;');
                        $('#lblTotalRegistros').text('Mostrando pág ' + curPage + ' de ' + totalPages + ' (' + totalItems + ' registros)');

                        const $ul = $('#ulPagination');
                        $ul.empty();
                        const prevDisabled = (curPage <= 1) ? 'disabled' : '';
                        $ul.append('<li class="page-item ' + prevDisabled + '"><a class="page-link page-link-btn" href="#" data-page="' + (curPage - 1) + '">Anterior</a></li>');

                        for (let i = 1; i <= totalPages; i++) {
                            const active = (i === curPage) ? 'active' : '';
                            $ul.append('<li class="page-item ' + active + '"><a class="page-link page-link-btn" href="#" data-page="' + i + '">' + i + '</a></li>');
                        }

                        const nextDisabled = (curPage >= totalPages) ? 'disabled' : '';
                        $ul.append('<li class="page-item ' + nextDisabled + '"><a class="page-link page-link-btn" href="#" data-page="' + (curPage + 1) + '">Siguiente</a></li>');
                    } else {
                        $('#paginationContainer').attr('style', 'display: none !important;');
                    }
                } else {
                    Swal.fire('Error', (res && res.message) ? String(res.message) : 'No se pudieron cargar las órdenes', 'error');
                }
            },
            error: function () {
                Swal.fire('Error', 'Fallo de comunicación al cargar las órdenes WABA.', 'error');
            },
            complete: function () {
                if (typeof onDone === 'function') onDone();
            }
        });
    }

    // =========================================================================
    // PESTAÑA 2: BANDEJA DEDICADA "GESTIÓN DE PAGOS GENERADOS" (OT 2/5)
    // =========================================================================
    $('#tabBtnPagosGenerados').on('shown.bs.tab', function () {
        cargarPagosGenerados(currentPagosPage);
    });

    $('#formFiltrosPagosWaba').on('submit', function (e) {
        e.preventDefault();
        const $btn = $('#btnFiltrarPagos');
        if ($btn.prop('disabled')) return;
        $btn.prop('disabled', true);
        cargarPagosGenerados(1, function () {
            $btn.prop('disabled', false);
        });
    });

    $('#filter_pago_sede, #filter_pago_metodo, #filter_pago_estado').on('change', function () {
        cargarPagosGenerados(1);
    });

    $('#btnLimpiarPagos').on('click', function () {
        const $btn = $(this);
        if ($btn.prop('disabled')) return;
        $btn.prop('disabled', true);
        if (isMaster) $('#filter_pago_sede').val('');
        $('#filter_pago_metodo').val('');
        $('#filter_pago_estado').val('');
        $('#filter_pago_desde').val('');
        $('#filter_pago_hasta').val('');
        cargarPagosGenerados(1, function () {
            $btn.prop('disabled', false);
        });
    });

    $(document).on('click', '.page-link-pagos-btn', function (e) {
        e.preventDefault();
        const p = parseInt($(this).attr('data-page'), 10);
        if (p > 0) cargarPagosGenerados(p);
    });

    function cargarPagosGenerados(page, onDone) {
        currentPagosPage = page || 1;
        $.ajax({
            url: 'back_waba_ordenes.php',
            type: 'POST',
            dataType: 'json',
            data: {
                action: 'get_payments',
                page: currentPagosPage,
                id_sede: $('#filter_pago_sede').val() || '',
                metodo_pago: $('#filter_pago_metodo').val() || '',
                estado: $('#filter_pago_estado').val() || '',
                fecha_desde: $('#filter_pago_desde').val() || '',
                fecha_hasta: $('#filter_pago_hasta').val() || ''
            },
            success: function (res) {
                if (!res || res.status !== 'success') {
                    return;
                }
                if (res.bcv && parseFloat(res.bcv.tasa_bcv) > 0) {
                    currentBcvRate = parseFloat(res.bcv.tasa_bcv);
                    currentBcvInfo = res.bcv;
                    $('#lblTasaBcvValor').text('Bs. ' + formatVesWaba(currentBcvRate) + ' / USD');
                }
                const s = res.summary || {};
                const revCnt = parseInt(s.pendientes_revision, 10) || 0;
                const obsCnt = parseInt(s.observados_sin_subsanar, 10) || 0;
                $('#sumPagosTotal').text(String(parseInt(s.total_pagos, 10) || 0));
                $('#sumPagosRevision').text(String(revCnt));
                $('#sumPagosObservados').text(String(obsCnt));
                $('#sumPagosVerificados').html(
                    '$' + escapeHtmlWaba((parseFloat(s.verificado_usd) || 0).toFixed(2)) +
                    ' <small class="text-muted fw-normal" id="sumPagosVerificadosVes">(Bs. ' + escapeHtmlWaba(formatVesWaba(s.verificado_ves || 0)) + ')</small>'
                );

                const alertBadgeCount = isMaster ? revCnt : obsCnt;
                if (alertBadgeCount > 0) {
                    $('#badgePagosAtencion').text(String(alertBadgeCount)).removeClass('d-none');
                } else {
                    $('#badgePagosAtencion').addClass('d-none');
                }

                const $tbody = $('#tablaPagosGenerados tbody');
                $tbody.empty();
                currentPagosMap = {};

                if (!Array.isArray(res.data) || res.data.length === 0) {
                    $tbody.append('<tr><td colspan="8" class="text-center py-4 text-muted waba-empty-row-cell">No se encontraron pagos registrados con los filtros seleccionados.</td></tr>');
                    $('#paginationPagosContainer').attr('style', 'display: none !important;');
                    return;
                }

                res.data.forEach(function (p) {
                    const pid = parseInt(p.id, 10) || 0;
                    currentPagosMap[pid] = p;
                    const intento = parseInt(p.intento_nro, 10) || 1;
                    const esCons = parseInt(p.es_consolidado, 10) === 1 || (parseInt(p.cantidad_ordenes, 10) > 1);
                    const estUpper = String(p.estado || '').toUpperCase();
                    const subPorId = parseInt(p.subsanado_por_pago_id, 10) || 0;

                    let tagsIntento = '<br><span class="badge bg-light text-dark border mt-1" style="font-size:0.65rem;">Intento #' + escapeHtmlWaba(intento) + '</span>';
                    if (esCons) {
                        tagsIntento += ' <span class="badge bg-dark mt-1" style="font-size:0.65rem;"><i class="fas fa-layer-group me-1"></i>Consolidado (' + escapeHtmlWaba(p.cantidad_ordenes) + ')</span>';
                    }

                    let facturasBadges = '';
                    if (Array.isArray(p.ordenes_items) && p.ordenes_items.length > 0) {
                        p.ordenes_items.forEach(function (it) {
                            const lblO = it.codigo_orden ? it.codigo_orden : ('#' + it.id_orden);
                            facturasBadges += '<span class="badge bg-light text-primary border me-1 mb-1">' + escapeHtmlWaba(lblO) + ' ($' + escapeHtmlWaba((parseFloat(it.monto_aplicado_usd) || 0).toFixed(2)) + ')</span>';
                        });
                    } else if (p.id_orden_principal) {
                        facturasBadges = '<span class="badge bg-light text-primary border">Orden #' + escapeHtmlWaba(p.id_orden_principal) + '</span>';
                    }

                    let motivoHtml = '';
                    if (estUpper === 'OBSERVADO_RECHAZADO' && p.motivo_observacion) {
                        motivoHtml =
                            '<div class="small text-danger bg-danger bg-opacity-10 border border-danger rounded p-1.5 px-2 mt-1" style="max-width: 260px;">' +
                                '<strong><i class="fas fa-triangle-exclamation me-1"></i>Tesorería:</strong> ' + escapeHtmlWaba(p.motivo_observacion) +
                            '</div>';
                    } else if (!isMaster && (estUpper === 'REPORTADO' || estUpper === 'EN_REVISION')) {
                        motivoHtml = '<div class="small text-muted mt-1" style="font-size:0.72rem;"><i class="fas fa-hourglass-half me-1"></i>En validación por Tesorería</div>';
                    } else if (estUpper === 'VERIFICADO') {
                        motivoHtml = '<div class="small text-success fw-semibold mt-1" style="font-size:0.72rem;"><i class="fas fa-certificate me-1"></i>Conciliado · Recibo disponible</div>';
                    }

                    const pdfUrl = p.recibo_pdf_url || ('../../imprimir_orden_waba.php?id_pago=' + encodeURIComponent(pid));
                    const pdfDownloadUrl = p.recibo_pdf_download_url || ('../../imprimir_orden_waba.php?id_pago=' + encodeURIComponent(pid) + '&download=1');
                    let btns = '';
                    if (estUpper === 'VERIFICADO') {
                        btns += '<a href="' + escapeHtmlWaba(pdfDownloadUrl) + '" class="btn btn-sm btn-success text-white fw-semibold btn-descargar-recibo-verificado" title="Descargar Recibo de Pago Verificado en 1 clic"><i class="fas fa-download me-1"></i>Recibo Verificado</a>';
                        btns += '<a href="' + escapeHtmlWaba(pdfUrl) + '" target="_blank" class="btn btn-sm btn-outline-secondary" title="Abrir Recibo de Pago PDF"><i class="fas fa-eye"></i></a>';
                    } else {
                        btns += '<a href="' + escapeHtmlWaba(pdfDownloadUrl) + '" class="btn btn-sm btn-outline-secondary" title="Descargar Constancia de Reporte PDF en 1 clic"><i class="fas fa-download me-1"></i>PDF</a>';
                    }
                    btns += '<button type="button" class="btn btn-sm btn-outline-dark fw-semibold btn-auditar-pago-tx" data-id-pago="' + escapeHtmlWaba(pid) + '"><i class="fas fa-shield-halved me-1"></i>' + (isMaster && (estUpper === 'REPORTADO' || estUpper === 'EN_REVISION') ? 'Verificar' : 'Detalle') + '</button>';

                    if (estUpper === 'OBSERVADO_RECHAZADO' && subPorId === 0) {
                        btns += '<button type="button" class="btn btn-sm btn-warning text-dark fw-bold btn-subsanar-pago-tx" data-id-pago="' + escapeHtmlWaba(pid) + '"><i class="fas fa-rotate me-1"></i>Subsanar</button>';
                    }

                    const trClass = (estUpper === 'OBSERVADO_RECHAZADO' && subPorId === 0) ? ' class="table-warning"' : '';
                    const tr =
                        '<tr' + trClass + '>' +
                            '<td data-label="# Pago / Intento"><span><strong>' + escapeHtmlWaba(p.codigo_pago || ('PAG-' + pid)) + '</strong>' + tagsIntento + '</span></td>' +
                            '<td data-label="Sede">' + escapeHtmlWaba(p.nombre_sede || ('Sede #' + p.id_sede)) + '</td>' +
                            '<td data-label="Facturas Cubiertas"><span>' + facturasBadges + '</span></td>' +
                            '<td class="small" data-label="Fecha Pago">' + escapeHtmlWaba(String(p.fecha_pago || '').substring(0, 16)) + '</td>' +
                            '<td data-label="Método / Ref."><span><span class="fw-semibold small">' + escapeHtmlWaba(p.metodo_pago || '-') + '</span><br><small class="text-muted">Ref: ' + escapeHtmlWaba(p.referencia_pago || '-') + '</small></span></td>' +
                            '<td data-label="Monto USD / BCV"><span><strong class="text-primary">$' + escapeHtmlWaba((parseFloat(p.monto_total_usd) || 0).toFixed(2)) + ' USD</strong>' +
                                '<br><small class="text-success fw-semibold">Bs. ' + escapeHtmlWaba(formatVesWaba(p.monto_equivalente_ves || 0)) + '</small>' +
                                '<br><small class="text-muted" style="font-size:0.68rem;">Tasa BCV: ' + escapeHtmlWaba((parseFloat(p.tasa_bcv) || 1).toFixed(4)) + '</small></span></td>' +
                            '<td data-label="Estatus Revisión"><span>' + renderEstadoPagoTxBadge(estUpper, subPorId) + motivoHtml + '</span></td>' +
                            '<td class="text-end" data-label="Acciones"><div class="waba-action-stack">' + btns + '</div></td>' +
                        '</tr>';
                    $tbody.append(tr);
                });

                const totalPages = parseInt(res.total_pages, 10) || 0;
                const curPage = parseInt(res.current_page, 10) || 1;
                const totalItems = parseInt(res.total_records, 10) || 0;
                if (totalPages > 1) {
                    $('#paginationPagosContainer').attr('style', 'display: flex !important;');
                    $('#lblTotalPagosRegistros').text('Mostrando pág ' + curPage + ' de ' + totalPages + ' (' + totalItems + ' pagos)');
                    const $ul = $('#ulPaginationPagos');
                    $ul.empty();
                    $ul.append('<li class="page-item ' + (curPage <= 1 ? 'disabled' : '') + '"><a class="page-link page-link-pagos-btn" href="#" data-page="' + (curPage - 1) + '">Anterior</a></li>');
                    for (let i = 1; i <= totalPages; i++) {
                        $ul.append('<li class="page-item ' + (i === curPage ? 'active' : '') + '"><a class="page-link page-link-pagos-btn" href="#" data-page="' + i + '">' + i + '</a></li>');
                    }
                    $ul.append('<li class="page-item ' + (curPage >= totalPages ? 'disabled' : '') + '"><a class="page-link page-link-pagos-btn" href="#" data-page="' + (curPage + 1) + '">Siguiente</a></li>');
                } else {
                    $('#paginationPagosContainer').attr('style', 'display: none !important;');
                }
            },
            complete: function () {
                if (typeof onDone === 'function') onDone();
            }
        });
    }

    // =========================================================================
    // MODAL PAGO CONSOLIDADO MULTI-FACTURA (1 -> N) Y SUBSANACIÓN TRAZABLE
    // =========================================================================
    function actualizarCamposMetodoConsolidado(metodo) {
        $('#consWrapBanco, #consWrapTitular, #consWrapTelefono, #consWrapMontoBs').hide();
        $('#cons_referencia').prop('required', metodo !== '' && metodo !== 'Efectivo');
        if (metodo === 'Binance' || metodo === 'Zelle' || metodo === 'Efectivo') {
            $('#consWrapTitular').show();
        } else if (metodo === 'Pago Móvil') {
            $('#consWrapBanco, #consWrapTelefono, #consWrapMontoBs').show();
        } else if (metodo === 'Transferencia') {
            $('#consWrapBanco, #consWrapTitular, #consWrapMontoBs').show();
        }
    }

    $('#cons_metodo').on('change', function () {
        actualizarCamposMetodoConsolidado($(this).val());
    });

    function recalcularTotalesConsolidado() {
        let count = 0;
        let sumUsd = 0;
        let sumVesFirst = 0;
        const specs = [];

        $('#tablaOrdenesPendConsolidado tbody tr.cons-order-row').each(function () {
            const $tr = $(this);
            const $chk = $tr.find('.chk-cons-item');
            const $inp = $tr.find('.inp-cons-usd');
            const idOrd = parseInt($tr.attr('data-id-orden'), 10) || 0;
            const maxSaldo = parseFloat($tr.attr('data-saldo-usd')) || 0;

            if (!$chk.is(':checked')) {
                $inp.prop('disabled', true);
                $tr.find('.cell-cons-ves').text('Bs. 0,00');
                return;
            }
            $inp.prop('disabled', false);
            let valUsd = parseFloat($inp.val());
            if (isNaN(valUsd) || valUsd <= 0) valUsd = maxSaldo;
            if (maxSaldo > 0 && valUsd > maxSaldo + 0.009) {
                valUsd = maxSaldo;
                $inp.val(maxSaldo.toFixed(2));
            }

            const rowVes = parseFloat((valUsd * currentBcvRate).toFixed(2));
            $tr.find('.cell-cons-ves').text('Bs. ' + formatVesWaba(rowVes));

            count++;
            sumUsd = parseFloat((sumUsd + valUsd).toFixed(2));
            sumVesFirst = parseFloat((sumVesFirst + rowVes).toFixed(2));
            specs.push({
                id_orden: idOrd,
                monto_aplicado_usd: parseFloat(valUsd.toFixed(2))
            });
        });

        $('#lblConsCantFacturas').text(String(count));
        $('#lblConsTotalUsd').text('$' + sumUsd.toFixed(2) + ' USD');
        $('#lblConsTotalVes').text('Bs. ' + formatVesWaba(sumVesFirst));
        $('#cons_ordenes_json').val(JSON.stringify(specs));
    }

    $(document).on('change', '.chk-cons-item', function () {
        recalcularTotalesConsolidado();
    });
    $(document).on('input change', '.inp-cons-usd', function () {
        recalcularTotalesConsolidado();
    });
    $('#chkConsSelectAll').on('change', function () {
        const ck = $(this).is(':checked');
        $('#tablaOrdenesPendConsolidado .chk-cons-item').prop('checked', ck);
        recalcularTotalesConsolidado();
    });

    function cargarFacturasPendientesModal(idSede, preselectedIds, customAmountsByOrder) {
        const $tbody = $('#tablaOrdenesPendConsolidado tbody');
        if (!idSede || idSede <= 0) {
            $tbody.html('<tr><td colspan="5" class="text-center text-muted py-4 small">Seleccione una sede para listar sus facturas pendientes.</td></tr>');
            recalcularTotalesConsolidado();
            return;
        }
        $tbody.html('<tr><td colspan="5" class="text-center text-muted py-3 small"><i class="fas fa-spinner fa-spin me-1"></i>Cargando facturas pendientes...</td></tr>');

        $.ajax({
            url: 'back_waba_ordenes.php',
            type: 'POST',
            dataType: 'json',
            data: { action: 'get_pending_orders_sede', id_sede: idSede },
            success: function (res) {
                $tbody.empty();
                if (!res || res.status !== 'success') {
                    $tbody.html('<tr><td colspan="5" class="text-center text-danger py-3 small">No se pudieron consultar las facturas pendientes.</td></tr>');
                    return;
                }
                if (res.bcv && parseFloat(res.bcv.tasa_bcv) > 0) {
                    currentBcvRate = parseFloat(res.bcv.tasa_bcv);
                    $('#lblConsTasaBcv').text('Bs. ' + currentBcvRate.toFixed(4).replace('.', ','));
                }
                if (!Array.isArray(res.data) || res.data.length === 0) {
                    $tbody.html('<tr><td colspan="5" class="text-center text-muted py-4 small">Esta sucursal no posee facturas pendientes por pagar.</td></tr>');
                    recalcularTotalesConsolidado();
                    return;
                }

                res.data.forEach(function (ord) {
                    const oid = parseInt(ord.id, 10) || 0;
                    const saldo = parseFloat(ord.saldo_pendiente_usd !== undefined ? ord.saldo_pendiente_usd : ord.monto_total) || 0;
                    const preChecked = (Array.isArray(preselectedIds) && preselectedIds.indexOf(oid) !== -1) ||
                                       (!preselectedIds || preselectedIds.length === 0);
                    const initAmount = (customAmountsByOrder && customAmountsByOrder[oid] !== undefined)
                        ? parseFloat(customAmountsByOrder[oid])
                        : saldo;
                    const vesRow = parseFloat((initAmount * currentBcvRate).toFixed(2));

                    $tbody.append(
                        '<tr class="cons-order-row" data-id-orden="' + escapeHtmlWaba(oid) + '" data-saldo-usd="' + escapeHtmlWaba(saldo.toFixed(2)) + '">' +
                            '<td class="text-center"><input type="checkbox" class="form-check-input chk-cons-item" ' + (preChecked ? 'checked' : '') + '></td>' +
                            '<td class="small"><strong>#' + escapeHtmlWaba(oid) + '</strong> <span class="text-muted">(' + escapeHtmlWaba(ord.codigo_visible || '') + ')</span>' +
                                '<br><small class="text-muted">' + escapeHtmlWaba(ord.fecha_desde || '') + ' al ' + escapeHtmlWaba(ord.fecha_hasta || '') + '</small></td>' +
                            '<td class="text-end small fw-semibold">$' + escapeHtmlWaba(saldo.toFixed(2)) + '</td>' +
                            '<td class="text-end"><input type="number" step="0.01" min="0.01" max="' + escapeHtmlWaba(Math.max(0.01, saldo).toFixed(2)) + '" class="form-control form-control-sm text-end fw-bold inp-cons-usd" value="' + escapeHtmlWaba(initAmount.toFixed(2)) + '" autocomplete="off"></td>' +
                            '<td class="text-end small fw-bold text-success cell-cons-ves">Bs. ' + escapeHtmlWaba(formatVesWaba(vesRow)) + '</td>' +
                        '</tr>'
                    );
                });
                $('#chkConsSelectAll').prop('checked', $('.chk-cons-item:checked').length === $('.chk-cons-item').length);
                recalcularTotalesConsolidado();
            }
        });
    }

    $('#cons_sel_sede').on('change', function () {
        const sId = parseInt($(this).val(), 10) || 0;
        cargarFacturasPendientesModal(sId, [], null);
    });

    function abrirModalConsolidado(idSede, preselectedIds, origenPagoObj) {
        $('#formPagoConsolidado')[0].reset();
        $('#cons_ordenes_json').val('[]');
        $('#chkConsSelectAll').prop('checked', false);

        if (origenPagoObj && parseInt(origenPagoObj.id, 10) > 0) {
            $('#cons_action_input').val('subsanar_payment');
            $('#cons_id_pago_origen').val(String(parseInt(origenPagoObj.id, 10)));
            $('#lblTituloModalConsolidado').html('<i class="fas fa-rotate text-warning me-2"></i>Subsanar Pago Observado / Rechazado');
            $('#lblSubtituloModalConsolidado').text('Re-envíe el comprobante corregido o referencia exacta sin sobrescribir el historial previo.');
            $('#lblSubsanarCodigoOrigen').text(String(origenPagoObj.codigo_pago || ('PAG-' + origenPagoObj.id)));
            $('#lblSubsanarIntentoPrev').text(String(origenPagoObj.intento_nro || 1));
            $('#lblSubsanarMotivoOrigen').text(String(origenPagoObj.motivo_observacion || 'Verifique los datos del soporte.'));
            $('#alertaSubsanacionOrigen').removeClass('d-none');
            $('#cons_sel_sede').prop('disabled', true);

            $('#cons_metodo').val(origenPagoObj.metodo_pago || '');
            if (origenPagoObj.referencia_pago && origenPagoObj.referencia_pago !== 'Entrega en Efectivo') {
                $('#cons_referencia').val(origenPagoObj.referencia_pago);
            }
            if (origenPagoObj.banco_emisor) $('#cons_banco').val(origenPagoObj.banco_emisor);
            if (origenPagoObj.titular_emisor) $('#cons_titular').val(origenPagoObj.titular_emisor);
            if (origenPagoObj.telefono_emisor) $('#cons_telefono').val(origenPagoObj.telefono_emisor);
            if (origenPagoObj.fecha_pago) $('#cons_fecha').val(String(origenPagoObj.fecha_pago).substring(0, 10));
            $('#btnSubmitPagoConsolidado').html('<i class="fas fa-paper-plane me-1"></i> Enviar Subsanación (Nuevo Intento)');
        } else {
            $('#cons_action_input').val('register_consolidated_payment');
            $('#cons_id_pago_origen').val('0');
            $('#lblTituloModalConsolidado').html('<i class="fas fa-layer-group text-success me-2"></i>Pago Consolidado Multi-Factura / Abono (VES-First BCV)');
            $('#lblSubtituloModalConsolidado').text('Asocie una sola transferencia o comprobante a múltiples órdenes pendientes con cálculo exacto a tasa oficial BCV.');
            $('#alertaSubsanacionOrigen').addClass('d-none');
            if (isMaster) $('#cons_sel_sede').prop('disabled', false);
            $('#btnSubmitPagoConsolidado').html('<i class="fas fa-paper-plane me-1"></i> Registrar Pago Transaccional');
        }

        actualizarCamposMetodoConsolidado($('#cons_metodo').val());

        const targetSede = idSede > 0 ? idSede : (!isMaster ? userSedeId : 0);
        if (targetSede > 0) {
            $('#cons_sel_sede').val(String(targetSede));
        }

        const customAmounts = {};
        if (origenPagoObj && Array.isArray(origenPagoObj.ordenes_items)) {
            preselectedIds = [];
            origenPagoObj.ordenes_items.forEach(function (it) {
                const oid = parseInt(it.id_orden, 10) || 0;
                if (oid > 0) {
                    preselectedIds.push(oid);
                    customAmounts[oid] = parseFloat(it.monto_aplicado_usd) || 0;
                }
            });
        }

        cargarFacturasPendientesModal(targetSede, preselectedIds, Object.keys(customAmounts).length > 0 ? customAmounts : null);
        $('#modalPagoConsolidado').modal('show');
    }

    $('#formPagoConsolidado').on('submit', function (e) {
        e.preventDefault();
        const $btn = $('#btnSubmitPagoConsolidado');
        if ($btn.prop('disabled')) return;

        recalcularTotalesConsolidado();
        let specs = [];
        try { specs = JSON.parse($('#cons_ordenes_json').val() || '[]'); } catch (err) { specs = []; }
        if (!Array.isArray(specs) || specs.length === 0) {
            Swal.fire('Seleccione facturas', 'Debe marcar al menos una factura pendiente para aplicar el pago.', 'warning');
            return;
        }

        const fileInput = document.getElementById('cons_comprobante');
        if (fileInput && fileInput.files && fileInput.files.length > 0) {
            if (fileInput.files[0].size > 5 * 1024 * 1024) {
                Swal.fire('Archivo demasiado grande', 'El comprobante no debe superar 5 MB.', 'warning');
                return;
            }
        }

        $btn.prop('disabled', true);
        const fd = new FormData(this);

        Swal.fire({
            title: 'Procesando transacción...',
            text: 'Validando referencia FOR UPDATE y soporte digital',
            allowOutsideClick: false,
            didOpen: function () { Swal.showLoading(); }
        });

        $.ajax({
            url: 'back_waba_ordenes.php',
            type: 'POST',
            data: fd,
            processData: false,
            contentType: false,
            dataType: 'json',
            success: function (res) {
                if (res && res.status === 'success') {
                    $('#modalPagoConsolidado').modal('hide');
                    selectedMultiOrders = {};
                    actualizarBarraMultiSeleccion();
                    Swal.fire({
                        title: '¡Pago Registrado!',
                        text: String(res.message || 'Transacción registrada exitosamente.'),
                        icon: 'success',
                        showCancelButton: Boolean(res.recibo_pdf_url),
                        confirmButtonText: 'Aceptar',
                        cancelButtonText: 'Abrir Recibo PDF',
                        cancelButtonColor: '#0f172a'
                    }).then(function (rSwal) {
                        if (rSwal.dismiss === Swal.DismissReason.cancel && res.recibo_pdf_url) {
                            window.open(res.recibo_pdf_url, '_blank');
                        }
                    });
                    cargarEstadoCuentaCliente();
                    cargarOrdenes(currentPage);
                    cargarPagosGenerados(1);
                } else {
                    Swal.fire('Atención', (res && res.message) ? String(res.message) : 'No se pudo registrar el pago.', 'warning');
                }
            },
            error: function (xhr) {
                const msg = (xhr && xhr.responseJSON && xhr.responseJSON.message)
                    ? String(xhr.responseJSON.message)
                    : 'Error de comunicación con el servidor.';
                Swal.fire('Atención', msg, 'warning');
            },
            complete: function () {
                $btn.prop('disabled', false);
            }
        });
    });

    // =========================================================================
    // MODAL EXPEDIENTE AUDITABLE, HISTORIAL DE SUBSANACIÓN Y VERIFICACIÓN MASTER
    // =========================================================================
    function renderComprobanteInto($cont, compRel) {
        $cont.empty();
        const rel = String(compRel || '');
        if (rel === '') {
            $cont.html('<div class="py-4 text-muted"><i class="fas fa-file-circle-xmark fa-2x mb-2 d-block"></i>Sin archivo de comprobante adjunto</div>');
            return;
        }
        const fileBase = rel.replace(/\\/g, '/').split('/').pop() || '';
        const safeUrl = '../../ver_documento.php?tipo=comprobante_waba&file=' + encodeURIComponent(fileBase);
        const ext = (fileBase.split('.').pop() || '').toLowerCase();
        if (ext === 'pdf') {
            $cont.html(
                '<div class="py-4">' +
                    '<i class="fas fa-file-pdf fa-3x text-danger mb-2"></i>' +
                    '<p class="mb-2 fw-semibold small">Comprobante en PDF</p>' +
                    '<a href="' + escapeHtmlWaba(safeUrl) + '" target="_blank" class="btn btn-sm btn-primary">' +
                        '<i class="fas fa-up-right-from-square me-1"></i> Abrir PDF Original' +
                    '</a>' +
                '</div>'
            );
        } else {
            $cont.html(
                '<a href="' + escapeHtmlWaba(safeUrl) + '" target="_blank">' +
                    '<img src="' + escapeHtmlWaba(safeUrl) + '" alt="Comprobante de Pago">' +
                '</a>' +
                '<div class="mt-2">' +
                    '<a href="' + escapeHtmlWaba(safeUrl) + '" target="_blank" class="btn btn-sm btn-outline-primary">' +
                        '<i class="fas fa-magnifying-glass-plus me-1"></i> Ver tamaño completo' +
                    '</a>' +
                '</div>'
            );
        }
    }

    function abrirExpedientePagoTx(paramsReq) {
        $.ajax({
            url: 'back_waba_ordenes.php',
            type: 'POST',
            dataType: 'json',
            data: Object.assign({ action: 'get_payment_detail' }, paramsReq),
            success: function (res) {
                if (!res || res.status !== 'success' || !res.pago) {
                    Swal.fire('Información', (res && res.message) ? String(res.message) : 'No se encontró expediente transaccional para este pago.', 'info');
                    return;
                }
                const p = res.pago;
                activeAuditPagoDetail = res;
                const pid = parseInt(p.id, 10) || 0;
                const estUpper = String(p.estado || '').toUpperCase();
                const subId = parseInt(p.subsanado_por_pago_id, 10) || 0;

                $('#txVerCodigoPago').text(String(p.codigo_pago || ('PAG-' + pid)));
                $('#txVerSede').text(String(p.nombre_sede || ('Sede #' + p.id_sede)));
                $('#txVerIntento').text(String(p.intento_nro || 1));
                $('#txVerEstadoBadge').html(renderEstadoPagoTxBadge(estUpper, subId));
                $('#txVerMetodo').text(String(p.metodo_pago || '-'));
                $('#txVerReferencia').text(String(p.referencia_pago || '-'));
                $('#txVerFecha').text(String(p.fecha_pago || '-'));
                $('#txVerTasaBcv').text('Bs. ' + (parseFloat(p.tasa_bcv) || 1).toFixed(4) + ' (' + (p.fuente_tasa || 'BCV') + ')');
                $('#txVerMontoUsd').text('$' + (parseFloat(p.monto_total_usd) || 0).toFixed(2) + ' USD');
                $('#txVerMontoVes').text('Bs. ' + formatVesWaba(p.monto_equivalente_ves || 0));
                $('#txVerNotas').text(String(p.notas_reporte || 'Sin observaciones'));
                $('#btnTxDescargarReciboPdf').attr('href', p.recibo_pdf_url || ('../../imprimir_orden_waba.php?id_pago=' + encodeURIComponent(pid)));
                $('#btnTxDescargarReciboDirecto').attr('href', p.recibo_pdf_download_url || ('../../imprimir_orden_waba.php?id_pago=' + encodeURIComponent(pid) + '&download=1'));

                if (p.motivo_observacion) {
                    $('#txVerMotivoTexto').text(String(p.motivo_observacion));
                    $('#txBoxMotivoObservacion').removeClass('d-none');
                } else {
                    $('#txBoxMotivoObservacion').addClass('d-none');
                }

                if (estUpper === 'OBSERVADO_RECHAZADO' && subId === 0) {
                    $('#txPanelSubsanarCliente').removeClass('d-none');
                } else {
                    $('#txPanelSubsanarCliente').addClass('d-none');
                }

                if (isMaster) {
                    $('#txMasterIdPago').val(String(pid));
                    $('#txtTxMotivoObservacion').val('');
                    if (subId > 0) {
                        $('#formAuditarPagoMasterTx').addClass('d-none');
                        $('#btnTxVerificarMaster, #btnTxEnRevisionMaster, #btnTxObservarMaster').prop('disabled', true);
                        $('#txAlertIntentoSubsanadoMaster').removeClass('d-none');
                    } else {
                        $('#txAlertIntentoSubsanadoMaster').addClass('d-none');
                        $('#formAuditarPagoMasterTx').removeClass('d-none');
                        $('#btnTxVerificarMaster, #btnTxEnRevisionMaster, #btnTxObservarMaster').prop('disabled', false);
                    }
                }

                const $tbF = $('#tablaTxFacturasCubiertas tbody');
                $tbF.empty();
                if (Array.isArray(res.items) && res.items.length > 0) {
                    res.items.forEach(function (it) {
                        $tbF.append(
                            '<tr>' +
                                '<td><strong>#' + escapeHtmlWaba(it.id_orden) + '</strong> <small class="text-muted">' + escapeHtmlWaba(it.codigo_orden || '') + '</small></td>' +
                                '<td>' + escapeHtmlWaba(it.fecha_desde || '') + ' al ' + escapeHtmlWaba(it.fecha_hasta || '') + '</td>' +
                                '<td class="text-end fw-bold">$' + escapeHtmlWaba((parseFloat(it.monto_aplicado_usd) || 0).toFixed(2)) + '</td>' +
                                '<td class="text-end text-success fw-semibold">Bs. ' + escapeHtmlWaba(formatVesWaba(it.monto_aplicado_ves || 0)) + '</td>' +
                                '<td class="text-center">' + renderEstadoBadge(it.estado_orden || 'PENDIENTE') + '</td>' +
                            '</tr>'
                        );
                    });
                } else {
                    $tbF.append('<tr><td colspan="5" class="text-center text-muted">Sin desglose de facturas</td></tr>');
                }

                renderComprobanteInto($('#txComprobantePreviewBox'), p.comprobante_ruta);

                const $tl = $('#txTimelineIntentos');
                $tl.empty();
                const hist = Array.isArray(res.historial_intentos) ? res.historial_intentos : [p];
                hist.forEach(function (h) {
                    const hid = parseInt(h.id, 10) || 0;
                    const isCurrent = (hid === pid);
                    const compBtn = h.comprobante_url
                        ? '<a href="' + escapeHtmlWaba(h.comprobante_url) + '" target="_blank" class="btn btn-xs btn-outline-secondary py-0 px-2" style="font-size:0.72rem;"><i class="fas fa-paperclip me-1"></i>Soporte</a>'
                        : '';
                    const verBtn = !isCurrent
                        ? '<button type="button" class="btn btn-xs btn-outline-primary py-0 px-2 ms-1 btn-auditar-pago-tx" data-id-pago="' + escapeHtmlWaba(hid) + '" style="font-size:0.72rem;">Abrir</button>'
                        : '<span class="badge bg-dark ms-1" style="font-size:0.65rem;">Viendo ahora</span>';
                    const obsLine = h.motivo_observacion
                        ? '<div class="text-danger small mt-1"><i class="fas fa-comment-dots me-1"></i><strong>Observación de Tesorería:</strong> ' + escapeHtmlWaba(h.motivo_observacion) + '</div>'
                        : '';

                    $tl.append(
                        '<div class="p-2 mb-2 rounded border ' + (isCurrent ? 'bg-white border-primary' : 'bg-white') + '">' +
                            '<div class="d-flex flex-wrap justify-content-between align-items-center gap-1">' +
                                '<div class="small"><strong>Intento #' + escapeHtmlWaba(h.intento_nro || 1) + '</strong> · <code>' + escapeHtmlWaba(h.codigo_pago || ('PAG-' + hid)) + '</code>' + verBtn + '</div>' +
                                '<div>' + renderEstadoPagoTxBadge(h.estado, h.subsanado_por_pago_id) + '</div>' +
                            '</div>' +
                            '<div class="d-flex flex-wrap justify-content-between align-items-center mt-1 small text-muted">' +
                                '<span>' + escapeHtmlWaba(h.metodo_pago || '') + ' · Ref: ' + escapeHtmlWaba(h.referencia_pago || '-') + ' · $' + escapeHtmlWaba((parseFloat(h.monto_total_usd) || 0).toFixed(2)) + '</span>' +
                                '<span>' + compBtn + '</span>' +
                            '</div>' +
                            obsLine +
                        '</div>'
                    );
                });

                $('#modalAuditarPagoTx').modal('show');
            }
        });
    }

    $(document).on('click', '.btn-auditar-pago-tx', function () {
        const idPago = parseInt($(this).attr('data-id-pago'), 10) || 0;
        if (idPago > 0) abrirExpedientePagoTx({ id_pago: idPago });
    });

    $(document).on('click', '.btn-ver-pago-orden', function () {
        const idOrden = parseInt($(this).attr('data-id'), 10) || 0;
        if (idOrden > 0) abrirExpedientePagoTx({ id_orden: idOrden });
    });

    $(document).on('click', '.btn-subsanar-pago-tx', function () {
        const idPago = parseInt($(this).attr('data-id-pago'), 10) || 0;
        const p = currentPagosMap[idPago];
        if (p) {
            abrirModalConsolidado(parseInt(p.id_sede, 10) || 0, [], p);
        } else if (idPago > 0) {
            $.post('back_waba_ordenes.php', { action: 'get_payment_detail', id_pago: idPago }, function (res) {
                if (res && res.status === 'success' && res.pago) {
                    res.pago.ordenes_items = res.items || [];
                    abrirModalConsolidado(parseInt(res.pago.id_sede, 10) || 0, [], res.pago);
                }
            }, 'json');
        }
    });

    $('#btnAbrirSubsanacionDesdeDetalle').on('click', function () {
        if (!activeAuditPagoDetail || !activeAuditPagoDetail.pago) return;
        const p = Object.assign({}, activeAuditPagoDetail.pago, { ordenes_items: activeAuditPagoDetail.items || [] });
        $('#modalAuditarPagoTx').modal('hide');
        abrirModalConsolidado(parseInt(p.id_sede, 10) || 0, [], p);
    });

    function enviarDecisionMasterTx($btn, decision) {
        if ($btn.prop('disabled')) return;
        const idPago = parseInt($('#txMasterIdPago').val(), 10) || 0;
        const motivo = ($('#txtTxMotivoObservacion').val() || '').trim();

        if (decision === 'OBSERVADO_RECHAZADO' && motivo.length < 4) {
            Swal.fire('Motivo Obligatorio', 'Para observar o rechazar un pago debe escribir el motivo detallado (mínimo 4 caracteres) para que la sede pueda subsanarlo.', 'warning');
            $('#txtTxMotivoObservacion').trigger('focus');
            return;
        }

        const confirmCfg = (decision === 'OBSERVADO_RECHAZADO')
            ? {
                title: '¿Observar / Rechazar este pago?',
                text: 'El intento quedará guardado en el historial con su motivo y las facturas volverán a PENDIENTE para permitir subsanación.',
                icon: 'warning',
                confirmButtonColor: '#dc2626',
                confirmButtonText: 'Sí, observar / rechazar'
            }
            : {
                title: decision === 'VERIFICADO' ? '¿Verificar y acreditar pago?' : '¿Marcar pago En Revisión?',
                text: decision === 'VERIFICADO' ? 'Se acreditarán los montos sobre las facturas cubiertas y se actualizará el estado de mora de la sede.' : 'El pago quedará marcado en revisión administrativa.',
                icon: 'question',
                confirmButtonColor: '#16a34a',
                confirmButtonText: 'Confirmar'
            };

        Swal.fire(Object.assign({ showCancelButton: true, cancelButtonText: 'Cancelar' }, confirmCfg)).then(function (r) {
            if (!r.isConfirmed) return;
            $('#btnTxVerificarMaster, #btnTxEnRevisionMaster, #btnTxObservarMaster').prop('disabled', true);
            $.ajax({
                url: 'back_waba_ordenes.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    action: 'verify_payment_tx',
                    id_pago: idPago,
                    decision: decision,
                    motivo_observacion: motivo
                },
                success: function (res) {
                    if (res && res.status === 'success') {
                        $('#modalAuditarPagoTx').modal('hide');
                        Swal.fire('Dictamen Registrado', String(res.message || 'Actualizado.'), decision === 'VERIFICADO' ? 'success' : 'info');
                        cargarEstadoCuentaCliente();
                        cargarOrdenes(currentPage);
                        cargarPagosGenerados(currentPagosPage);
                    } else {
                        Swal.fire('Atención', (res && res.message) ? String(res.message) : 'No se pudo procesar.', 'warning');
                    }
                },
                error: function (xhr) {
                    const msg = (xhr && xhr.responseJSON && xhr.responseJSON.message)
                        ? String(xhr.responseJSON.message)
                        : 'Fallo de comunicación al procesar verificación.';
                    Swal.fire('Error', msg, 'error');
                },
                complete: function () {
                    $('#btnTxVerificarMaster, #btnTxEnRevisionMaster, #btnTxObservarMaster').prop('disabled', false);
                }
            });
        });
    }

    $('#btnTxVerificarMaster').on('click', function () { enviarDecisionMasterTx($(this), 'VERIFICADO'); });
    $('#btnTxEnRevisionMaster').on('click', function () { enviarDecisionMasterTx($(this), 'EN_REVISION'); });
    $('#btnTxObservarMaster').on('click', function () { enviarDecisionMasterTx($(this), 'OBSERVADO_RECHAZADO'); });

    // =========================================================================
    // DESGLOSE DE ORDEN Y PAGO INDIVIDUAL / ABONO 1:1 (#modalReportarPago)
    // =========================================================================
    $(document).on('click', '.btn-detalle', function () {
        const $btn = $(this);
        if ($btn.prop('disabled')) return;
        $btn.prop('disabled', true);

        const idOrden = parseInt($btn.attr('data-id'), 10) || 0;
        $('#lblOrdenId').text(String(idOrden));

        $.ajax({
            url: 'back_waba_ordenes.php',
            type: 'POST',
            dataType: 'json',
            data: { action: 'get_order_details', id_orden: idOrden },
            success: function (res) {
                if (res && res.status === 'success') {
                    const s = res.summary || {};
                    $('#lblOrdenSede').text(s.nombre_sede ? ('(' + String(s.nombre_sede) + ')') : '');
                    $('#lblTotalCobrar').text('$' + (parseFloat(s.monto_total) || 0).toFixed(2));
                    $('#btnDetalleDescargarOrdenPdf').attr('href', s.pdf_download_url || ('../../imprimir_orden_waba.php?id=' + encodeURIComponent(idOrden) + '&download=1'));

                    if (isMaster) {
                        $('#lblDetalleCostoMeta').text('$' + (parseFloat(s.costo_meta) || 0).toFixed(2) + ' USD');
                        $('#lblDetalleMargen').text('$' + (parseFloat(s.margen_ganancia) || 0).toFixed(2) + ' USD');
                    }

                    const $tbody = $('#tablaDesglose tbody');
                    $tbody.empty();
                    const colsCount = isMaster ? 7 : 6;

                    if (!Array.isArray(res.data) || res.data.length === 0) {
                        $tbody.append('<tr><td colspan="' + colsCount + '" class="text-center text-muted">No hay desglose detallado para esta orden</td></tr>');
                    } else {
                        res.data.forEach(function (d) {
                            const colCostoBase = isMaster
                                ? '<td class="text-end text-muted">$' + escapeHtmlWaba((parseFloat(d.costo_base) || 0).toFixed(4)) + '</td>'
                                : '';
                            $tbody.append(
                                '<tr>' +
                                    '<td><strong>' + escapeHtmlWaba(d.nombre_plantilla || '') + '</strong><br><small class="text-muted">Categoría: ' + escapeHtmlWaba(d.categoria || 'MARKETING') + '</small></td>' +
                                    '<td class="text-center">' + escapeHtmlWaba(parseInt(d.volumen, 10) || 0) + '</td>' +
                                    '<td class="text-center">' + escapeHtmlWaba(parseInt(d.mensajes_gratuitos, 10) || 0) + '</td>' +
                                    '<td class="text-center">' + escapeHtmlWaba(parseInt(d.mensajes_pagados, 10) || 0) + '</td>' +
                                    colCostoBase +
                                    '<td class="text-end">$' + escapeHtmlWaba((parseFloat(d.precio_unitario_final) || 0).toFixed(4)) + '</td>' +
                                    '<td class="text-end fw-bold">$' + escapeHtmlWaba((parseFloat(d.subtotal_final) || 0).toFixed(2)) + '</td>' +
                                '</tr>'
                            );
                        });
                    }
                    $('#modalDetalleOrden').modal('show');
                } else {
                    Swal.fire('Error', (res && res.message) ? String(res.message) : 'No se pudo obtener el detalle', 'error');
                }
            },
            error: function () {
                Swal.fire('Error', 'Error de red al consultar el desglose de la orden.', 'error');
            },
            complete: function () {
                $btn.prop('disabled', false);
            }
        });
    });

    function actualizarCamposMetodoPago(metodo) {
        if (!metodo) {
            $('#avisoSeleccionarMetodo').show();
            $('#bloqueCamposDinamicosPago').hide();
            $('#pago_referencia, #pago_banco_emisor, #pago_titular_emisor, #pago_telefono_emisor').prop('required', false);
            return;
        }
        $('#avisoSeleccionarMetodo').hide();
        $('#bloqueCamposDinamicosPago').fadeIn(150);

        $('#wrapBanco, #wrapTitular, #wrapTelefonoEmisor, #wrapMontoBs').hide();
        $('#pago_banco_emisor, #pago_titular_emisor, #pago_telefono_emisor, #pago_referencia').prop('required', false);
        $('#wrapReferencia').show();

        if (metodo === 'Binance') {
            $('#lblPagoReferencia').html('TxID / ID de Orden Binance <span class="text-danger">*</span>');
            $('#pago_referencia').attr('placeholder', 'Ej: 284910293847102938 / TxID').prop('required', true);
            $('#wrapTitular').show();
            $('#lblPagoTitular').html('Correo o Binance ID Emisor <span class="text-danger">*</span>');
            $('#pago_titular_emisor').attr('placeholder', 'Ej: usuario@correo.com o Pay ID').prop('required', true);
            $('#lblPagoComprobante').text('Captura de Pantalla Binance (Imagen o PDF)');
        } else if (metodo === 'Zelle') {
            $('#lblPagoReferencia').html('Código de Confirmación Zelle <span class="text-danger">*</span>');
            $('#pago_referencia').attr('placeholder', 'Ej: 094812394 / Confirmation #').prop('required', true);
            $('#wrapTitular').show();
            $('#lblPagoTitular').html('Titular de la Cuenta / Correo Zelle <span class="text-danger">*</span>');
            $('#pago_titular_emisor').attr('placeholder', 'Ej: Juan Pérez (juan@correo.com)').prop('required', true);
            $('#lblPagoComprobante').text('Captura del Comprobante Zelle (Imagen o PDF)');
        } else if (metodo === 'Pago Móvil') {
            $('#wrapBanco').show();
            $('#pago_banco_emisor').prop('required', true);
            $('#lblPagoReferencia').html('Número de Referencia <span class="text-danger">*</span>');
            $('#pago_referencia').attr('placeholder', 'Ej: 004829103842').prop('required', true);
            $('#wrapTelefonoEmisor').show();
            $('#lblPagoTelefono').html('Teléfono y Cédula/RIF Emisor <span class="text-danger">*</span>');
            $('#pago_telefono_emisor').attr('placeholder', 'Ej: 0414-1234567 / V-12345678').prop('required', true);
            $('#wrapMontoBs').show();
            $('#lblPagoComprobante').text('Captura de Pago Móvil (Imagen o PDF)');
        } else if (metodo === 'Transferencia') {
            $('#wrapBanco').show();
            $('#pago_banco_emisor').prop('required', true);
            $('#lblPagoReferencia').html('Número de Referencia / Operación <span class="text-danger">*</span>');
            $('#pago_referencia').attr('placeholder', 'Ej: 984512369').prop('required', true);
            $('#wrapTitular').show();
            $('#lblPagoTitular').html('Titular / RIF de la Cuenta Emisora <span class="text-danger">*</span>');
            $('#pago_titular_emisor').attr('placeholder', 'Ej: Inversiones XYZ, C.A.').prop('required', true);
            $('#wrapMontoBs').show();
            $('#lblPagoComprobante').text('Comprobante de Transferencia (Imagen o PDF)');
        } else if (metodo === 'Efectivo') {
            $('#wrapTitular').show();
            $('#lblPagoTitular').html('Entregado por / Recibido por <span class="text-danger">*</span>');
            $('#pago_titular_emisor').attr('placeholder', 'Ej: Entregado por Gerente a Administración').prop('required', true);
            $('#lblPagoReferencia').html('Nº de Recibo o Seriales <span class="text-muted fw-normal">(Opcional)</span>');
            $('#pago_referencia').attr('placeholder', 'Ej: Recibo #045').prop('required', false);
            $('#lblPagoComprobante').text('Foto de Recibo o Billetes (Opcional)');
        }
    }

    $('#pago_metodo').on('change', function () {
        actualizarCamposMetodoPago($(this).val());
    });

    $('#pago_monto_abono_usd').on('input change', function () {
        const u = parseFloat($(this).val()) || 0;
        const ves = parseFloat((u * currentBcvRate).toFixed(2));
        $('#lblPagoAbonoVesPreview').text('Bs. ' + formatVesWaba(ves));
    });

    $(document).on('click', '.btn-pagar', function () {
        const idOrden = parseInt($(this).attr('data-id'), 10) || 0;
        const o = currentOrdersMap[idOrden];
        if (!o) return;

        $('#formPagoOrden')[0].reset();
        const montoTot = parseFloat(o.monto_total) || 0;
        const saldo = (o.saldo_pendiente_usd !== undefined && parseFloat(o.saldo_pendiente_usd) > 0)
            ? parseFloat(o.saldo_pendiente_usd)
            : montoTot;
        const vesEq = parseFloat((saldo * currentBcvRate).toFixed(2));

        $('#pago_id_orden').val(String(idOrden));
        $('#lblPagoOrdenId').text(String(idOrden));
        $('#lblPagoSedeNombre').text(String(o.nombre_sede || '-'));
        $('#lblPagoMontoTotal').text('$' + saldo.toFixed(2) + ' USD');
        $('#lblPagoEquivVesSingle').text('Equiv. VES-First (BCV): Bs. ' + formatVesWaba(vesEq));
        $('#pago_monto_abono_usd').attr('max', Math.max(0.01, saldo).toFixed(2)).val(saldo.toFixed(2));
        $('#lblPagoAbonoVesPreview').text('Bs. ' + formatVesWaba(vesEq));

        actualizarCamposMetodoPago($('#pago_metodo').val());
        $('#modalReportarPago').modal('show');
    });

    $('#formPagoOrden').on('submit', function (e) {
        e.preventDefault();
        const $btnSubmit = $('#btnSubmitPago');
        if ($btnSubmit.prop('disabled')) return;

        const fileInput = document.getElementById('pago_comprobante');
        if (fileInput && fileInput.files && fileInput.files.length > 0) {
            if (fileInput.files[0].size > 5 * 1024 * 1024) {
                Swal.fire('Archivo demasiado grande', 'El comprobante no debe superar 5 MB.', 'warning');
                return;
            }
        }

        $btnSubmit.prop('disabled', true);
        const formData = new FormData(this);

        Swal.fire({
            title: 'Procesando pago...',
            text: 'Guardando registro transaccional y comprobante adjunto',
            allowOutsideClick: false,
            didOpen: function () { Swal.showLoading(); }
        });

        $.ajax({
            url: 'back_waba_ordenes.php',
            type: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            dataType: 'json',
            success: function (res) {
                if (res && res.status === 'success') {
                    $('#modalReportarPago').modal('hide');
                    Swal.fire({
                        icon: 'success',
                        title: '¡Registrado!',
                        text: String(res.message || 'Pago reportado.'),
                        showCancelButton: Boolean(res.recibo_pdf_url),
                        confirmButtonText: 'Aceptar',
                        cancelButtonText: 'Abrir Recibo PDF'
                    }).then(function (rSw) {
                        if (rSw.dismiss === Swal.DismissReason.cancel && res.recibo_pdf_url) {
                            window.open(res.recibo_pdf_url, '_blank');
                        }
                    });
                    cargarEstadoCuentaCliente();
                    cargarOrdenes(currentPage);
                    cargarPagosGenerados(1);
                } else {
                    Swal.fire('Atención', (res && res.message) ? String(res.message) : 'Error al registrar el pago', 'warning');
                }
            },
            error: function () {
                Swal.fire('Error', 'Error de comunicación con el servidor.', 'error');
            },
            complete: function () {
                $btnSubmit.prop('disabled', false);
            }
        });
    });

    // =========================================================================
    // REENVÍO DE NOTIFICACIÓN, ELIMINACIÓN Y CONFIGURACIÓN DE CICLO/MORA
    // =========================================================================
    $(document).on('click', '.btn-notificar', function () {
        const $btn = $(this);
        if ($btn.prop('disabled')) return;
        $btn.prop('disabled', true);

        const idOrden = parseInt($btn.attr('data-id'), 10) || 0;
        Swal.fire({
            title: '¿Reenviar Notificación?',
            text: 'Se enviará un recordatorio de pago al Gerente de esta sucursal por WhatsApp/Email.',
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Sí, enviar',
            cancelButtonText: 'Cancelar'
        }).then(function (result) {
            if (!result.isConfirmed) {
                $btn.prop('disabled', false);
                return;
            }
            Swal.fire({ title: 'Enviando...', allowOutsideClick: false, didOpen: function () { Swal.showLoading(); } });
            $.ajax({
                url: 'back_waba_ordenes.php',
                type: 'POST',
                dataType: 'json',
                data: { action: 'resend_notification', id_orden: idOrden },
                success: function (res) {
                    if (res && res.status === 'success') {
                        Swal.fire('¡Enviado!', String(res.message || 'Notificación enviada.'), 'success');
                        cargarOrdenes(currentPage);
                    } else {
                        Swal.fire('Error', (res && res.message) ? String(res.message) : 'No se pudo enviar la notificación.', 'error');
                    }
                },
                error: function () {
                    Swal.fire('Error', 'Fallo de red al reenviar la notificación.', 'error');
                },
                complete: function () {
                    $btn.prop('disabled', false);
                }
            });
        });
    });

    $(document).on('click', '.btn-eliminar', function () {
        const $btn = $(this);
        if ($btn.prop('disabled')) return;
        $btn.prop('disabled', true);

        const idOrden = parseInt($btn.attr('data-id'), 10) || 0;
        Swal.fire({
            title: '¿Eliminar Orden?',
            text: 'Esta acción anulará y eliminará esta orden de cobro permanentemente. ¿Está seguro?',
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#d33',
            cancelButtonColor: '#3085d6',
            confirmButtonText: 'Sí, eliminar',
            cancelButtonText: 'Cancelar'
        }).then(function (result) {
            if (!result.isConfirmed) {
                $btn.prop('disabled', false);
                return;
            }
            Swal.fire({ title: 'Eliminando...', allowOutsideClick: false, didOpen: function () { Swal.showLoading(); } });
            $.ajax({
                url: 'back_waba_ordenes.php',
                type: 'POST',
                dataType: 'json',
                data: { action: 'delete_order', id_orden: idOrden },
                success: function (res) {
                    if (res && res.status === 'success') {
                        Swal.fire('¡Eliminado!', String(res.message || 'Orden eliminada.'), 'success');
                        delete selectedMultiOrders[idOrden];
                        actualizarBarraMultiSeleccion();
                        cargarEstadoCuentaCliente();
                        cargarOrdenes(currentPage);
                        cargarPagosGenerados(currentPagosPage);
                    } else {
                        Swal.fire('Error', (res && res.message) ? String(res.message) : 'No se pudo eliminar la orden.', 'error');
                    }
                },
                error: function () {
                    Swal.fire('Error', 'Fallo de comunicación al eliminar la orden.', 'error');
                },
                complete: function () {
                    $btn.prop('disabled', false);
                }
            });
        });
    });

    $('#selCicloMoraSede').on('change', function () {
        const $sel = $(this);
        const idSede = parseInt($sel.val(), 10) || 0;
        if (idSede <= 0) {
            $('#panelCamposCicloMora').hide();
            $('#btnGuardarCicloMora').hide();
            return;
        }
        $sel.prop('disabled', true);
        $.ajax({
            url: 'back_waba_ordenes.php',
            type: 'POST',
            dataType: 'json',
            data: { action: 'get_sede_config', id_sede: idSede },
            success: function (res) {
                if (res && res.status === 'success') {
                    const t = res.tarifa || {};
                    const s = res.sede || {};
                    $('#ordCfgCicloCorte').val(t.ciclo_corte || 'MENSUAL');
                    $('#ordCfgDiaCorte').val(t.dia_corte !== undefined ? t.dia_corte : 1);
                    $('#ordCfgLimiteFact').val((parseFloat(t.limite_facturacion) || 0).toFixed(2));
                    $('#ordCfgTipoTarifa').val(t.tipo_tarifa || 'PORCENTAJE');
                    $('#ordCfgValorTarifa').val(t.valor !== undefined ? t.valor : '10.00');
                    $('#ordCfgDiasGracia').val(t.dias_gracia !== undefined ? t.dias_gracia : 5);
                    $('#ordCfgDiasAviso').val(t.dias_aviso_previo !== undefined ? t.dias_aviso_previo : 2);
                    $('#ordCfgBloqueoMora').prop('checked', parseInt(t.bloqueo_mora_activo !== undefined ? t.bloqueo_mora_activo : 1, 10) === 1);
                    $('#ordCfgGerenteNom').val(s.gerente_nombre || '');
                    $('#ordCfgGerenteTel').val(s.gerente_telefono || '');
                    $('#ordCfgGerenteMail').val(s.gerente_email || '');
                    $('#ordCfgPrefNotif').val(s.pref_not_cobro || 'AMBOS');
                    $('#ordCfgNotas').val(t.notas_negociacion || '');

                    const estFact = String(s.estado_facturacion_waba || 'AL_DIA').toUpperCase();
                    if (estFact === 'SUSPENDIDA_POR_MORA') {
                        $('#badgeEstadoMoraModal').html(
                            '<div class="alert alert-danger py-2 small mb-0"><i class="fas fa-ban me-1"></i><strong>SUSPENDIDA_POR_MORA:</strong> ' +
                            escapeHtmlWaba(s.motivo_suspension_waba || 'Facturas vencidas pendientes de pago.') + '</div>'
                        );
                    } else {
                        $('#badgeEstadoMoraModal').html(
                            '<div class="alert alert-success py-2 small mb-0"><i class="fas fa-check-circle me-1"></i>Estado de facturación actual: <strong>AL DÍA</strong></div>'
                        );
                    }

                    $('#panelCamposCicloMora').fadeIn(150);
                    $('#btnGuardarCicloMora').show();
                } else {
                    Swal.fire('Error', (res && res.message) ? String(res.message) : 'No se pudo obtener la configuración.', 'error');
                }
            },
            error: function () {
                Swal.fire('Error', 'Fallo de red al cargar configuración de la sede.', 'error');
            },
            complete: function () {
                $sel.prop('disabled', false);
            }
        });
    });

    $('#formConfigCicloMora').on('submit', function (e) {
        e.preventDefault();
        const $btn = $('#btnGuardarCicloMora');
        if ($btn.prop('disabled')) return;
        const idSede = parseInt($('#selCicloMoraSede').val(), 10) || 0;
        if (idSede <= 0) return;

        $btn.prop('disabled', true);
        $.ajax({
            url: 'back_waba_ordenes.php',
            type: 'POST',
            dataType: 'json',
            data: {
                action: 'save_sede_config',
                id_sede: idSede,
                ciclo_corte: $('#ordCfgCicloCorte').val(),
                dia_corte: $('#ordCfgDiaCorte').val(),
                limite_facturacion: $('#ordCfgLimiteFact').val(),
                tipo_tarifa: $('#ordCfgTipoTarifa').val(),
                valor: $('#ordCfgValorTarifa').val(),
                dias_gracia: $('#ordCfgDiasGracia').val(),
                dias_aviso_previo: $('#ordCfgDiasAviso').val(),
                bloqueo_mora_activo: $('#ordCfgBloqueoMora').is(':checked') ? 1 : 0,
                gerente_nombre: $('#ordCfgGerenteNom').val(),
                gerente_telefono: $('#ordCfgGerenteTel').val(),
                gerente_email: $('#ordCfgGerenteMail').val(),
                pref_not_cobro: $('#ordCfgPrefNotif').val(),
                notas: $('#ordCfgNotas').val()
            },
            success: function (res) {
                if (res && res.status === 'success') {
                    $('#modalConfigCicloMora').modal('hide');
                    Swal.fire('Guardado', String(res.message || 'Configuración guardada.'), 'success');
                    cargarOrdenes(currentPage);
                } else {
                    Swal.fire('Error', (res && res.message) ? String(res.message) : 'No se pudo guardar.', 'error');
                }
            },
            error: function () {
                Swal.fire('Error', 'Fallo de red al guardar la configuración.', 'error');
            },
            complete: function () {
                $btn.prop('disabled', false);
            }
        });
    });
});
