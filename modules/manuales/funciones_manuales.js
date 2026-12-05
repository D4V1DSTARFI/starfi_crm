/**
 * modules/manuales/funciones_manuales.js
 * Lógica Frontend del Módulo de Manuales de Uso | STARFI CRM
 * - Si el usuario es MASTER: muestra primero la pantalla de elección (MASTER vs ADMINISTRADOR) antes de abrir el PDF.
 * - Si el usuario es ADMINISTRADOR: ingresa directamente sin preguntar a su PDF oficial de ADMINISTRADOR (1 sola carga).
 */

(function () {
    'use strict';

    let edicionActual = '';
    let ultimaEdicionAuditada = '';

    function obtenerConfigBody() {
        const body = document.body;
        return {
            esMaster: body.getAttribute('data-es-master') === '1',
            edicionInicial: body.getAttribute('data-edicion-inicial') || 'administrador'
        };
    }

    function registrarAperturaAuditoria(edicion) {
        if (ultimaEdicionAuditada === edicion) {
            return;
        }
        ultimaEdicionAuditada = edicion;
        const fd = new FormData();
        fd.append('action', 'registrar_apertura');
        fd.append('edicion', edicion);
        fetch('back_manuales.php', {
            method: 'POST',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: fd
        }).catch(function () {});
    }

    window.abrirEdicionManual = function (edicion, pageNum, skipAudit) {
        const cfg = obtenerConfigBody();
        const edicionSegura = (cfg.esMaster && edicion === 'master') ? 'master' : 'administrador';
        const cambioEdicion = (edicionActual !== edicionSegura);
        edicionActual = edicionSegura;

        const gateBox = document.getElementById('boxSelectorPrevioMaster');
        const viewerBox = document.getElementById('boxVisorPdfManual');
        const iframe = document.getElementById('iframeVisorManualPdf');
        const badgeRol = document.getElementById('badgeEdicionActivaManual');
        const tituloManual = document.getElementById('lblTituloManualActivo');
        const subtituloManual = document.getElementById('lblSubtituloManualActivo');
        const btnNuevaPestana = document.getElementById('btnAbrirPdfPestana');
        const btnDescargar = document.getElementById('btnDescargarPdfActivo');
        const btnSwitchMaster = document.getElementById('btnSwitchRapidoMaster');
        const btnSwitchAdmin = document.getElementById('btnSwitchRapidoAdmin');

        const pagInt = parseInt(pageNum, 10) || 0;
        const basePdfUrl = '../../ver_documento.php?tipo=manual_campanas&edicion=' + encodeURIComponent(edicionSegura);
        const targetUrl = pagInt > 0
            ? (basePdfUrl + '&p=' + pagInt + '#page=' + pagInt)
            : basePdfUrl;

        if (gateBox) {
            gateBox.classList.add('d-none');
        }
        if (viewerBox) {
            viewerBox.classList.remove('d-none');
        }

        if (edicionSegura === 'master') {
            if (badgeRol) {
                badgeRol.textContent = 'EDICIÓN ROL: MASTER';
                badgeRol.style.backgroundColor = '#0F172A';
                badgeRol.style.color = '#FDBA74';
                badgeRol.style.border = '1px solid #E85B14';
            }
            if (tituloManual) {
                tituloManual.textContent = 'Manual de Difusión Masiva — Gobierno Global Multi-Sede (MASTER)';
            }
            if (subtituloManual) {
                subtituloManual.textContent = 'Incluye selector global de sucursales, calibración de Tier diario, cuotas /Sede, clonador maestro y conciliación WABA.';
            }
        } else {
            if (badgeRol) {
                badgeRol.textContent = 'EDICIÓN ROL: ADMINISTRADOR';
                badgeRol.style.backgroundColor = '#E85B14';
                badgeRol.style.color = '#FFFFFF';
                badgeRol.style.border = '1px solid #E85B14';
            }
            if (tituloManual) {
                tituloManual.textContent = 'Manual de Difusión Masiva — Gestión Operativa de Sede (ADMINISTRADOR)';
            }
            if (subtituloManual) {
                subtituloManual.textContent = 'Guía paso a paso con imágenes para crear campañas en tu sede, cargar audiencias/CSV, programar envíos y auditar ventas.';
            }
        }

        if (btnSwitchMaster && btnSwitchAdmin) {
            btnSwitchMaster.classList.toggle('active', edicionSegura === 'master');
            btnSwitchMaster.classList.toggle('btn-warning', edicionSegura === 'master');
            btnSwitchMaster.classList.toggle('btn-outline-light', edicionSegura !== 'master');

            btnSwitchAdmin.classList.toggle('active', edicionSegura === 'administrador');
            btnSwitchAdmin.classList.toggle('btn-warning', edicionSegura === 'administrador');
            btnSwitchAdmin.classList.toggle('btn-outline-light', edicionSegura !== 'administrador');
        }

        if (btnNuevaPestana) {
            btnNuevaPestana.href = basePdfUrl;
        }
        if (btnDescargar) {
            btnDescargar.href = basePdfUrl + '&download=1';
        }
        if (iframe && iframe.getAttribute('src') !== targetUrl) {
            iframe.src = targetUrl;
        }

        if (!skipAudit && cambioEdicion) {
            registrarAperturaAuditoria(edicionSegura);
        }
    };

    window.volverSelectorMaster = function () {
        const cfg = obtenerConfigBody();
        if (!cfg.esMaster) {
            return;
        }
        const gateBox = document.getElementById('boxSelectorPrevioMaster');
        const viewerBox = document.getElementById('boxVisorPdfManual');
        const iframe = document.getElementById('iframeVisorManualPdf');
        if (iframe) {
            iframe.src = 'about:blank';
        }
        if (viewerBox) {
            viewerBox.classList.add('d-none');
        }
        if (gateBox) {
            gateBox.classList.remove('d-none');
        }
    };

    window.irPaginaPdfManual = function (numPag) {
        const modalEl = document.getElementById('modalResumenCapManual');
        if (modalEl && window.bootstrap) {
            const inst = window.bootstrap.Modal.getInstance(modalEl);
            if (inst) {
                inst.hide();
            }
        }
        const ed = edicionActual || obtenerConfigBody().edicionInicial;
        const pagInt = Math.max(1, parseInt(numPag, 10) || 1);
        const yaEnMismaEdicion = (edicionActual === ed);
        window.abrirEdicionManual(ed, pagInt, yaEnMismaEdicion);
    };

    document.addEventListener('DOMContentLoaded', function () {
        const cfg = obtenerConfigBody();
        // Si es ADMINISTRADOR (no MASTER), entra de una vez directo a su PDF con 1 única petición HTTP
        if (!cfg.esMaster) {
            window.abrirEdicionManual('administrador', 0, false);
        }
    });
})();
