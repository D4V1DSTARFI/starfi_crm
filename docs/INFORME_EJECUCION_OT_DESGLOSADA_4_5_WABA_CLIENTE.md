# Informe de Ejecución Técnica — Orden de Trabajo Desglosada 4/5 (`STARFI CRM`)

- **Proyecto / Módulo:** `STARFI CRM` — Portal Ejecutivo del Cliente / Sede *"Mis Facturas y Estado de Cuenta"* y Autogestión de Pagos WABA (`modules/waba_ordenes/`, `imprimir_orden_waba.php`)
- **Rama de Trabajo:** `development` (aislamiento estricto; `0` toques a `main`)
- **Responsable Único:** Ronald
- **Normativa Aplicada:** `QA-STD-GLOBAL-2.1` (`100% mysqli_prepare`, bloqueo `SELECT ... FOR UPDATE`, protocolo `VES-First` BCV, `0` CDNs externos, `0` `alert()` nativo, `0` UTF-8 BOM, cápsula MVC estricta de 4 archivos, `100% autocomplete="off"`, cache-busting `@filemtime()`, `registrar_auditoria()`)
- **Resultado Suite QA en Frío (sin `.env` en disco):** **`180 / 180 CONTROLES APROBADOS` (`EXIT_CODE = 0`, `Zero-Footprint 100%`)** — incluye remediación integral `OT-QA-CRM-2026-1211-13` (Expediente `#126`)

---

## 1. Resumen de las 5 Subtareas Implementadas

### Subtarea 1 — Vista Dedicada *"Mis Facturas y Estado de Cuenta"* con los 4 KPIs Ejecutivos para Cliente / Sede
- **Motor Backend (`modules/waba_ordenes/back_waba_ordenes.php` — `starfi_get_client_account_statement()` y `action=get_account_statement`):**
  - Aislamiento Multi-Sede estricto: para perfiles no-`MASTER`, fuerza `$id_sede = $id_sede_agente` y devuelve `HTTP 403` ante cualquier intento de consultar otra sucursal.
  - **KPI 1 — Saldo Total Por Pagar:** calcula el saldo neto pendiente en USD (descontando abonos parciales verificados `monto_abonado_usd`), su equivalente exacto en Bolívares bajo protocolo **`VES-First`** con tasa oficial BCV (`starfi_get_waba_bcv_rate()`), la cantidad de facturas abiertas por reportar y el monto actualmente en revisión administrativa.
  - **KPI 2 — Facturas Vencidas / Próximo Vencimiento:** contabiliza facturas vencidas y monto en mora (`USD` + `VES-First`), o en ausencia de mora identifica la próxima factura por vencer con su código, fecha y días restantes.
  - **KPI 3 — Consumo Acumulado en Curso (`starfi_compute_local_unbilled_consumption()`):** proyecta en tiempo real desde la BD local (`100% mysqli_prepare()`, `0` latencia cURL externa) las tajadas aún no facturadas (`WabaBillingGuardService::resolveUnbilledSlices()`) de campañas y mensajería saliente antes del próximo corte programado (`MENSUAL`, `QUINCENAL` o `SOLO_UMBRAL`), entregando al cliente únicamente su monto proyectado final (`USD` / `VES-First`), volumen de mensajes y porcentaje de avance frente a `limite_facturacion` (**`0` exposición** de `costo_meta` o `margen_ganancia`).
  - **KPI 4 — Semáforo de Estatus de la Línea WABA:** indicador visual de 3 luces (`VERDE` = `LÍNEA OPERATIVA · AL DÍA`, `AMARILLO` = `ATENCIÓN REQUERIDA / PAGO OBSERVADO / POR VENCER / EN REVISIÓN`, `ROJO` = `SUSPENDIDA POR MORA / PAUSADA INCIDENCIA META / LÍNEA INACTIVA`) mostrando el número oficial de WhatsApp de la sucursal y el diagnóstico operativo.

### Subtarea 2 — Selección Individual o Múltiple de Facturas Pendientes para Reportar Pago Directo
- En `modules/waba_ordenes/waba_ordenes.php` y `modules/waba_ordenes/funciones_waba_ordenes.js` (conservando estrictamente los **4 archivos** de la cápsula MVC):
  - Barra rápida de autogestión (`#barraAutogestionCliente`) con píldoras de filtrado en 1 clic (*Todas mis Facturas*, *Pendientes por Pagar*, *En Revisión Tesorería*, *Pagadas / Verificadas*) y botón **Seleccionar Pendientes Visibles** (`#btnSeleccionarTodasPendientesCli`).
  - Pago directo individual en 1 clic (**Reportar Pago** `.btn-pagar`) y selección múltiple mediante checkboxes (`.chk-orden-multi` -> `#barraSeleccionMultiFactura` -> **Pagar Facturas Seleccionadas** en `#modalPagoConsolidado`) con cálculo automático `VES-First` a tasa oficial BCV y bloqueo pesimista `FOR UPDATE` anti-duplicidad de referencias.

### Subtarea 3 — Seguimiento en Vivo de Pagos Generados y Alertas Claras ante Observaciones de Tesorería
- **Banner Superior de Alerta de Tesorería (`#bannerObservacionesTesoreria`):**
  - Cuando Tesorería (`MASTER`) marca cualquier pago de la sede como `OBSERVADO_RECHAZADO` (con `subsanado_por_pago_id == 0`), el portal despliega automáticamente en la cabecera principal una tarjeta de alerta de alta visibilidad con el código del pago (`PAG-YYYY-NNNNN`), número de intento, facturas asociadas, monto `USD`/`VES` y el **motivo exacto registrado por Tesorería**, junto al botón directo **Subsanar Comprobante Ahora** en 1 clic (conservando intacto el intento previo).
- **Pestaña de Seguimiento en Vivo (*Seguimiento de Mis Pagos · Gestión de Pagos Generados*):**
  - Resalta filas observadas (`table-warning`) con recuadro del dictamen de Tesorería, indicadores de validación en curso (`REPORTADO` / `EN_REVISION`) y certificación de pagos conciliados (`VERIFICADO`), además de línea de tiempo completa de intentos en `#modalAuditarPagoTx`.

### Subtarea 4 — Descarga Directa en 1 Clic de Orden de Cobro PDF y Recibos de Pago Verificados + Diseño Responsivo
- **Descarga PDF en 1 Clic (`imprimir_orden_waba.php`):**
  - Se incorporaron `starfi_resolve_waba_pdf_output_dest()` y `starfi_sanitize_waba_pdf_filename()` soportando `?id=<orden>&download=1` (`Orden_Cobro_<codigo>.pdf` / `Recibo_Pago_<codigo>.pdf`) e `?id_pago=<pago>&download=1` (`Recibo_Pago_<codigo>.pdf`) mediante `FPDF::Output('D', ...)` (`Content-Disposition: attachment`), manteniendo intactos el modo inline (`'I'`) y la vista `?format=html` libre de CDN.
  - Botones dedicados de descarga en 1 clic (`.btn-descargar-orden-pdf`, `.btn-descargar-recibo-verificado`, `#btnDetalleDescargarOrdenPdf` y `#btnTxDescargarReciboDirecto`) en las tablas y modales.
- **Diseño 100% Responsivo Móvil / Escritorio:**
  - En viewports móviles (`<= 767.98px`, ej. `390x844`), `table.waba-responsive-table` transforma automáticamente las filas de facturas y pagos en tarjetas apiladas con etiquetas `data-label` y botoneras flexibles sin desbordamiento horizontal (`0` overflow), manteniendo la tabla ejecutiva completa en tablet (`768x1024`), laptop (`1366x768`) y escritorio (`1920x1080`).

### Subtarea 5 — Blindaje Absoluto de Privacidad Financiera (`CHK-SEC`: `0` Exposición de `costo_meta` ni `margen_ganancia` a no-MASTER)
- **Sanitización Recursiva en Servidor (`starfi_sanitize_waba_payload_for_role()`):**
  - Aplicada sobre todos los endpoints JSON (`get_account_statement`, `get_orders`, `get_order_details`, `get_pending_orders_sede`, `get_payments`, `get_payment_detail`), eliminando en cualquier nivel de anidamiento `costo_meta`, `costo_meta_usd`, `costo_base`, `_costo_base`, `_costo_base_norm`, `costo_meta_estimado`, `margen`, `margen_ganancia`, `margen_neto`, `margen_cobrado`, `tipo_tarifa`, `valor`, `valor_tarifa`, `notas_negociacion` y cualquier fila de categoría `ADMIN` cuando `!$es_master`.
- **DOM y PDF Blindados:**
  - En `waba_ordenes.php` y `modals_waba_ordenes.php`, ningún nodo ni columna de costo mayorista Meta, margen administrativo o modal de tarifas se renderiza en el HTML entregado a perfiles no-`MASTER`.
  - En `imprimir_orden_waba.php` y `starfi_build_waba_order_details_payload()`, el margen administrativo se integra matemáticamente dentro del precio unitario final con cuadre exacto de céntimos frente a `monto_total`, sin exponer jamás costos mayoristas en el binario `%PDF-` ni en `?format=html`.

---

## 2. Evidencia de Certificación Local y Zero-Footprint

| Verificación | Resultado Obtenido |
| :--- | :--- |
| Sintaxis PHP (`php -l` sobre los 84 archivos `.php`) | **`84 / 84 OK` (`0` errores)** |
| Escaneo UTF-8 sin BOM (`EF BB BF` en todos los archivos del repositorio) | **`100% OK` (`0` BOM)** |
| Cápsula MVC estricta `modules/waba_ordenes/` | **`4` archivos exactos** (`waba_ordenes.php`, `modals_waba_ordenes.php`, `funciones_waba_ordenes.js`, `back_waba_ordenes.php`) |
| Atributo `autocomplete="off"` en `<input>`, `<select>` (`16/16`) y `<textarea>` + `?v=@filemtime()` | **`100% OK` (`0` omisiones)** |
| Suite `modules/pipeline/test_ia/test_sprint2_qa.php` en frío (sin `.env` en disco) | **`180 / 180 PASS` (`0` fallos, `EXIT_CODE = 0`)** |
| Pruebas específicas OT 4/5 + Remediación `#126` (`[OT4-01..05]` + `[WABA4-01..05]`) | **`10 / 10 PASS`** (`50/50` órdenes reales + casos sintéticos a `$0.00` diferencia protegiendo filas gratuitas 24h, RBAC `ADMINISTRADOR=1` / `OPERADOR=0`, contadores coherentes sin doble conteo, `16` `<select>` `autocomplete="off"` y `0` jerga `MASTER` en vistas de cliente) |
| Auditoría `Zero-Footprint` (`PRE_COUNTS === POST_COUNTS` en base de datos) | **`TRUE` (`100% Zero-Footprint`)** |

---

## 3. Remediación Quirúrgica `OT-QA-CRM-2026-1211-13` (Expediente QA `#126`)

| Tarea | Severidad / Hallazgo | Solución Implementada | Verificación |
| :---: | :--- | :--- | :--- |
| **`T1`** | `S0` · `QA-BUG-WABA4-01` | En `imprimir_orden_waba.php` (`starfi_prepare_waba_order_view_model()`), cada renglón facturable redondea `$subRounded = round($costo_final_item, 2)`, calcula `precio_unit = round($subRounded / $divUnit, 4)` y reconcilia `$diffCent = round($totalRound - $sumItemsPagados, 2)` (`0.01..0.05`) sobre el último renglón con `total_usd > 0`. En `modules/waba_ordenes/back_waba_ordenes.php` (`starfi_build_waba_order_details_payload()`), la reconciliación busca de atrás hacia adelante el último renglón con `subtotal_final > 0`, impidiendo imputar o absorber `±$0.01` sobre filas gratuitas de ventana 24h (`SERVICE`). | `[WABA4-01]` **`PASS`** (`50/50` órdenes reales + `2` casos sintéticos con fila `SERVICE` gratuita final cuadran a `$0.00` entre UI, Tabla A PDF y SQL; Orden `#38`: `$83.27 + $0.38 = $83.65`). |
| **`T2`** | `S1` · `QA-BUG-WABA4-02` | En `core/crm_sprint2_helper.php` (`starfi_seed_ot45_waba_client_portal_perm()` invocada desde `starfi_ensure_sprint2_schema()` y `ensureWabaBillingSchema()`), se implementó migración idempotente de una sola ejecución controlada por `config_sla.ot45_client_portal_perm_seeded` (`id_sede = 0`) que habilita `permitido = 1` en `permisos_roles` para `ADMINISTRADOR`/`ADMIN` sobre `waba_ordenes`, conservando `OPERADOR` en `0` (`HTTP 403`) y respetando revocaciones manuales futuras. Se añadió además el fallback sin fila previa en `core/auth.php` (`hasPermission()`) y `modules/gestion_roles/back_gestion_roles.php`. | `[WABA4-02]` **`PASS`** (`Mersha` `ADMINISTRADOR` accede con `permitido = 1`; `Luis17` `OPERADOR` bloqueado con `403`; revocación manual post-migración respetada). |
| **`T3`** | `S1` · `QA-BUG-WABA4-03` | En `imprimir_orden_waba.php` y `back_waba_ordenes.php` (`starfi_normalize_waba_order_row()` y `starfi_build_waba_order_details_payload()`), se normalizó `mensajes_totales = max($mensajes_totales_ord, $tot_ent, $tot_gra + $tot_pag)` (Orden `#38`: `2,727` totales / `2,727` entregados / `1,654` gratuitos / `1,073` facturables) y se eliminó el doble conteo en Tabla A cuando `$pagados === 0`, `$grat_item > 0` y `$subRounded > 0` (Orden `#57`: `753 + 175 = 928`, sin duplicar `125` mensajes gratuitos). | `[WABA4-03]` **`PASS`** (`0` violaciones de contadores y `0` doble conteo entre Tabla A y Tabla B en todas las órdenes). |
| **`T4`** | `S2` · `QA-BUG-WABA4-04` | Se añadió `autocomplete="off"` explícito en los `16` controles `<select>` (`5` en `waba_ordenes.php` y `11` en `modals_waba_ordenes.php`) y se amplió la expresión regular de `[OT4-04]` en `test_sprint2_qa.php` a `/<(input|select|textarea)\b[^>]*>/i`. | `[OT4-04]` + `[WABA4-04]` **`PASS`** (`16/16` `<select>` y `100%` `<input>`/`<textarea>` con `autocomplete="off"`). |
| **`T5`** | `S2` · `QA-BUG-WABA4-05` | En `index.php` se muestran rótulos contextuales para no-`MASTER` (*"Mis Facturas y Estado de Cuenta"* / *"Ver Estado de Cuenta"*); en `core/auth.php` (`renderSidebar()`) se muestra `'Mis Facturas WABA'` para no-`MASTER` y `'Órdenes WABA'` para `MASTER`; y en `funciones_waba_ordenes.js`, `modals_waba_ordenes.php` e `imprimir_orden_waba.php` se sustituyó la jerga `MASTER` por `Tesorería`. | `[WABA4-05]` **`PASS`** (`0` menciones de jerga `MASTER` en vistas/documentos de cliente). |
