# Informe de Ejecución Técnica — Orden de Trabajo Desglosada 5/5 (`STARFI CRM`)

- **Proyecto / Módulo:** `STARFI CRM` — Integración de Botones y Guías / Instructivos de Uso Contextuales 100% Offline LAN (`modules/waba_ordenes/`, `modules/campanas/`, `modules/pipeline/`, `core/services/CrmInstructivosService.php`, `ver_documento.php`)
- **Rama de Trabajo:** `development` (aislamiento estricto; `0` toques a `main`)
- **Responsable Único:** Ronald
- **Normativa Aplicada:** `QA-STD-GLOBAL-2.1` y `docs/identidad_visual/normativa_documentos.md` (`100%` Offline LAN, `0` CDNs externos, PNG Non-Interlaced `isologo_ni.png` + `logo_starfi_pdf.png`, `0` `alert()` nativo, `0` UTF-8 BOM, cápsulas MVC estrictas de 4 archivos, cache-busting `@filemtime()`, `registrar_auditoria()`)
- **Resultado Suite QA en Frío (sin `.env` en disco):** **`184 / 184 CONTROLES APROBADOS` (`EXIT_CODE = 0`, `Zero-Footprint 100%`)** — incluye remediaciones integrales `OT-QA-CRM-2026-1211-13` (`#126`) y `OT-QA-CRM-2026-1211-14` (`#127`)

---

## 1. Resumen de las 4 Subtareas Implementadas

### Subtarea 1 — Botón y Guía Contextual de Pago y Gestión de Facturas en `waba_ordenes.php`
- Se integró el botón superior **`Guía / Instructivo`** (`#btnAbrirInstructivoWaba`) en `modules/waba_ordenes/waba_ordenes.php` enlazado al modal interactivo `#modalInstructivoWabaOrdenes` en `modules/waba_ordenes/modals_waba_ordenes.php`.
- **Sincronización con `CRM-01`, `CRM-02` y `CRM-04` + Blindaje de Privacidad (`CHK-SEC`):**
  - **Edición Cliente / Gerente de Sede (`Instructivo_Pago_Gestion_Facturas_WABA_STARFI_CRM.pdf`):** documenta paso a paso los 4 KPIs de *"Mis Facturas y Estado de Cuenta"* (*Saldo Total Por Pagar `VES-First` BCV*, *Vencidas / Próximo Vencimiento*, *Consumo Acumulado en Curso*, *Semáforo de Línea WABA*), reporte de pago individual o consolidado multi-factura (`1:N`), seguimiento en vivo y subsanación en 1 clic ante alertas de Tesorería, descarga directa PDF (`?download=1`) y reactivación automática de mora (`SUSPENDIDA_POR_MORA` -> `AL_DIA`), con **`0` exposición** de `costo_meta` ni `margen_ganancia`.
  - **Edición `MASTER` (`Instructivo_Pago_Gestion_Facturas_Master_STARFI_CRM.pdf`):** restringida con `HTTP 403` auditado (`DENEGAR_ACCESO_INSTRUCTIVO_MASTER`) exclusivamente al rol `MASTER`, cubriendo Ciclo Automático Dual (`cron_waba_billing.php`), Tasa Oficial BCV, auditoría de `Gestión de Pagos Generados` y escudo Meta `Error 131042` (`$0.0000 USD`).

### Subtarea 2 — Botón y Guía Contextual en Campañas de Difusión (`campanas.php`) con Pausar, Reanudar y Anular
- Se habilitó en la barra de comando de `modules/campanas/campanas.php` el botón **`Guía / Instructivo`** (`#btnAbrirInstructivoCampanas`) para todos los perfiles autorizados del módulo (*Master, Administradores, Gerentes de Sede y Asesores*), preservando la separación estricta de funciones exclusivas `MASTER`.
- En `modules/campanas/modals_campanas.php` (`#modalManualCampanasRol`) y en los PDFs/HTML oficiales (`Instructivo_Campanas_Difusion_Activa_STARFI_CRM.pdf` / `Instructivo_Campanas_Difusion_Master_STARFI_CRM.pdf`) se incorporó el capítulo dedicado **`Pausar, Reanudar & Anular`** (`#manTabHotControl`), documentando:
  - **Pausar (`PAUSADA_MANUAL`):** freno inmediato en navegador y en `cron_campanas_autopilot.php` conservando intacta la cola `PENDIENTE`.
  - **Reanudar:** continuación exacta desde destinatarios `PENDIENTE` respetando el límite diario restante de la sede y su cadencia anti-bloqueo.
  - **Anular (`ANULADA`):** confirmación con motivo obligatorio en SweetAlert2, paso de destinatarios sin `wamid` a `CANCELADO` con **`costo_usd = $0.0000 USD`**, recálculo de costo real y liberación inmediata de cuota diaria.

### Subtarea 3 — Botón y Guía Operativa en Embudo de Ventas (`pipeline.php`) con Pipeline Kanban y Cotizador PDF
- Se integró en la barra de comando de `modules/pipeline/pipeline.php` el botón **`Guía / Instructivo`** (`#btnAbrirInstructivoPipeline`) enlazado al modal `#modalInstructivoPipeline` en `modules/pipeline/modals_pipeline.php` (junto con cache-busting determinista `@filemtime()` en `funciones_pipeline.js` y hojas de estilo locales).
- Documenta en modal, vista HTML imprimible y PDFs independientes por edición (`Instructivo_Pipeline_Kanban_Cotizador_PDF_STARFI_CRM.pdf` para Sede/Asesor e `Instructivo_Pipeline_Kanban_Cotizador_Master_STARFI_CRM.pdf` para `MASTER`) los 4 KPIs financieros en USD, las 6 columnas ponderadas (*Nuevo Lead 20%, Cotizado 45%, En Negociación 70%, Pago Pendiente 90%, Ganado 100%, Perdido 0%*), `Sincronizar Chats`, `Drag & Drop`, el salto directo al chat para emitir propuestas con el **Cotizador Rápido PDF Membretado por Sede (`[OMN-03]`)** y la **Agenda Comercial**.

### Subtarea 4 — Carga 100% Local (`0` CDNs Externos), Logos Non-Interlaced `isologo_ni.png` y Diseño Responsivo
- **Motor Centralizado `core/services/CrmInstructivosService.php` + Streaming Autenticado `ver_documento.php`:**
  - Sirve tanto el formato **PDF A4** (`?tipo=instructivo_<modulo>` inline y `&download=1` en 1 clic) como la **Guía HTML Imprimible 100% Offline LAN** (`?tipo=instructivo_<modulo>&format=html`) empleando tipografía local `@font-face` (`assets/fonts/GothamMedium.ttf`) y **`0` dominios/CDNs externos**.
  - **Certificación Binaria Non-Interlaced (`IHDR Interlace = 0`):** todas las vistas, modales, guías HTML, `core/auth.php` y pies de página FPDF utilizan `docs/identidad_visual/logos/isologo_ni.png` (*"Generado por Starfi"*) y `docs/identidad_visual/logos/logo_starfi_pdf.png`, previniendo cualquier excepción FPDF por PNG entrelazado.
  - **Compatibilidad Móvil / Escritorio:** tarjetas y barras de acción flexibles (`flex-wrap`, `@media (max-width: 767.98px)`, `@media print` y `modal-dialog-scrollable`) verificadas sin desbordamiento horizontal y conservando estrictamente **4 archivos** en cada cápsula MVC.

---

## 2. Evidencia de Certificación Local y Zero-Footprint

| Verificación | Resultado Obtenido |
| :--- | :--- |
| Sintaxis PHP (`php -l` sobre los 84 archivos `.php`) | **`84 / 84 OK` (`0` errores)** |
| Escaneo UTF-8 sin BOM (`EF BB BF`) y `0` `alert()` nativo | **`100% OK` (`0` BOM, `0` `alert()`)** |
| Cápsulas MVC estrictas (`waba_ordenes`, `campanas`, `pipeline`, `manuales`) | **`4` archivos exactos en cada cápsula** |
| Verificación binaria IHDR PNG (`isologo_ni.png` y `logo_starfi_pdf.png`) | **`Interlace = 0` (`100%` Non-Interlaced, `0` CDNs)** |
| Suite `modules/pipeline/test_ia/test_sprint2_qa.php` en frío (sin `.env` en disco) | **`184 / 184 PASS` (`0` fallos, `EXIT_CODE = 0`)** |
| Pruebas específicas OT 5/5 + Remediación `#127` (`[OT5-01..04]` + `[INST5-01..04]`) | **`8 / 8 PASS`** (`6` PDFs estáticos sin solapamientos `0.0 mm`, `SetTitle` previo a `SetAutoPageBreak`, `€` vía `chr(128)`, separación `MASTER`/`SEDE` en Pipeline + alineación `MASTER CI`, `hasPermission('manuales')` y `21/21` `<select>` `autocomplete="off"`) |
| Auditoría `Zero-Footprint` (`PRE_COUNTS === POST_COUNTS` en base de datos) | **`TRUE` (`100% Zero-Footprint`)** |

---

## 3. Remediación Quirúrgica `OT-QA-CRM-2026-1211-14` (Expediente QA `#127`)

| Tarea | Severidad / Hallazgo | Solución Implementada | Verificación |
| :---: | :--- | :--- | :--- |
| **`T1`** | `S1` · `QA-BUG-INST5-01` | En `StarfiInstructivoOficialPDF::Header()` (`core/services/CrmInstructivosService.php`), `logo_starfi_pdf.png` (`150x75`, `2:1`) se renderiza en `Y = 8.5 mm` con `W = 27.0 mm` (`H = 13.5 mm`, terminando en `Y = 22.0 mm`), desplazando `$this->docCategory` a `Y = 23.6 mm` y `$this->docTitle` a `Y = 27.8 mm` (`0.0 mm` de solapamiento sobre `"CODE"`). `SetTitle()`/`SetAuthor()`/`SetCreator()` preceden a `SetAutoPageBreak()`, `starfi_instructivo_pdf_txt('€')` devuelve `chr(128)` y se regeneraron con `$forceRebuild = true` los `6` PDFs en `docs/guias/`. | `[INST5-01]` **`PASS`** + inspección visual página por página de los `6` PDFs regenerados. |
| **`T2`** | `S1` · `QA-BUG-INST5-02` | En `CrmInstructivosService::getGuideSpec('pipeline', $ed)` se separaron archivos y códigos entre `master` (`Instructivo_Pipeline_Kanban_Cotizador_Master_STARFI_CRM.pdf` · `GUI-CRM-PIPE-MASTER-2026`) y `sede` (`Instructivo_Pipeline_Kanban_Cotizador_PDF_STARFI_CRM.pdf` · `GUI-CRM-PIPE-KANBAN-2026`); y en `modules/pipeline/modals_pipeline.php` se definió `$es_master_instructivo_pipe = (intval($agente_id ?? 0) === 1 || ($rol_agente ?? '') === 'MASTER')` para alinear `MASTER CI` `1:1` con `ver_documento.php`. | `[INST5-02]` **`PASS`** (`6` archivos PDF independientes y `MASTER CI` alineado en `GERENTE DE SEDE / ASESOR`). |
| **`T3`** | `S2` · `QA-BUG-INST5-03` | En `modules/campanas/campanas.php:16` se exige `hasPermission('manuales')` para `$es_rol_manual_pdf_ilustrado`; en `modals_campanas.php` y `modals_pipeline.php` se añadió el botón `PDF Sede` para `MASTER`; y en `ver_documento.php:277` se normalizó `$formato_req` a `'html' \| 'pdf'` antes de `registrar_auditoria()`. | `[INST5-03]` **`PASS`**. |
| **`T4`** | `S2` · `QA-BUG-INST5-04` | Se añadió `autocomplete="off"` en los `21` `<select>` de `pipeline.php` (`3`), `modals_pipeline.php` (`4`), `campanas.php` (`6`) y `modals_campanas.php` (`8`), y se aplicó pastilla blanca redondeada (`background:#ffffff; padding:3px; border-radius:8px;`) a `isologo_ni.png` sobre cabeceras `#0F172A`. | `[INST5-04]` **`PASS`**. |
