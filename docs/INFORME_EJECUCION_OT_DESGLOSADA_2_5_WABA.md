# Informe de Ejecución Técnica — Orden de Trabajo Desglosada 2/5 (`STARFI CRM`)

- **Proyecto / Módulo:** `STARFI CRM` — Gestión Financiera de Órdenes y Pagos WABA (`modules/waba_ordenes/`, `imprimir_orden_waba.php`, `ver_documento.php`)
- **Rama de Trabajo:** `development` (aislamiento estricto; `0` toques a `main`)
- **Responsable Único:** Ronald
- **Normativa Aplicada:** `QA-STD-GLOBAL-2.1` + Protocolo Fiscal `VES-First` (`docs/CUADRE_FISCAL_VES_FIRST.md`)
- **Remediación Forense Integrada:** `OT-QA-CRM-2026-1210-11` (Expediente `#119`: cierre al `100%` de `QA-BUG-CRM9-01` .. `QA-BUG-CRM9-05`)
- **Resultado Suite QA en Frío (sin `.env` en disco):** **`157 / 157 CONTROLES APROBADOS` (`EXIT_CODE = 0`, `Zero-Footprint 100%`)**

---

## 1. Resumen de las 5 Subtareas Implementadas

### Subtarea 1 — Tabla Transaccional `waba_ordenes_pagos`, Candado `FOR UPDATE` (`CHK-SEC-09`) y Validación Binaria `finfo <= 5 MB` (`CHK-SEC-07`)
- **Esquema Relacional (`database/database_schema.sql` y migración idempotente `ensureWabaBillingSchema()` v5):**
  - `waba_ordenes_pagos`: registro transaccional inmutable por intento (`codigo_pago` correlativo `PAG-YYYY-00001` generado bajo `SELECT COALESCE(MAX(id), 0) + 1 FOR UPDATE`, `id_sede`, `id_orden_principal`, `id_pago_origen`, `subsanado_por_pago_id`, `intento_nro`, `es_consolidado`, `cantidad_ordenes`, `metodo_pago`, `referencia_pago`, `tasa_bcv`, `fuente_tasa`, `monto_total_usd`, `monto_equivalente_ves`, `comprobante_ruta`, `comprobante_mime`, `comprobante_tamano`, `estado`, `motivo_observacion`, `notas_verificacion`).
  - `waba_ordenes_pagos_items`: tabla puente `1:N` entre cada pago y las facturas asociadas (`id_pago`, `id_orden`, `monto_orden_usd`, `monto_aplicado_usd`, `tasa_bcv`, `monto_aplicado_ves`).
  - `waba_tasas_bcv`: respaldo local `100% Offline LAN` de tasas oficiales BCV (`tasa_usd_ves`, `tasa_eur_ves`, `fecha_valor`, `fuente`).
  - Columnas de saldo en `waba_ordenes_cobro`: `monto_abonado_usd` y `ultimo_pago_id`, más migración histórica idempotente `starfi_backfill_legacy_waba_payments()` sin mutar órdenes existentes.
- **Candado Pesimista Anti-Duplicidad (`CHK-SEC-09`):** `starfi_check_duplicate_waba_reference()` bloquea con `SELECT ... FOR UPDATE` tanto `waba_ordenes_pagos` (`REPORTADO`, `EN_REVISION`, `VERIFICADO`) como `waba_ordenes_cobro`, impidiendo reutilizar el par normalizado `(metodo_pago, referencia_pago)` mientras permite subsanar intentos en estado `OBSERVADO_RECHAZADO`.
- **Validación Binaria Estricta (`CHK-SEC-07`):** `starfi_validate_waba_receipt_file()` inspecciona bytes reales con `finfo(FILEINFO_MIME_TYPE)` admitiendo exclusivamente `image/jpeg`, `image/png`, `image/webp` y `application/pdf` con límite estricto `<= 5 MB` (`5 * 1024 * 1024` bytes).

### Subtarea 2 — Bandeja Dedicada `"Gestión de Pagos Generados"`
- En `modules/waba_ordenes/waba_ordenes.php` y `funciones_waba_ordenes.js` (manteniendo estrictamente la cápsula MVC de **4 archivos**):
  - Navegación dual por pestañas: **Órdenes de Cobro (Facturas)** y **Gestión de Pagos Generados** con contador de atención en vivo (`#badgePagosAtencion`).
  - Tarjetas resumen de pagos (`Total Registrados`, `Reportados / En Revisión`, `Observados / Por Subsanar`, `Verificados USD / VES-First`).
  - Filtros combinables por **Sede / Sucursal** (`#filter_pago_sede`, aislado por RBAC Multi-Sede), **Método de Pago** (`Binance`, `Zelle`, `Pago Móvil`, `Transferencia`, `Efectivo`), **Estado** (`REPORTADO`, `EN_REVISION`, `VERIFICADO`, `OBSERVADO_RECHAZADO`) y **Rango de Fechas** (`#filter_pago_desde`, `#filter_pago_hasta`).

### Subtarea 3 — Flujo de Observación / Rechazo con Motivo Obligatorio y Subsanación Trazable
- **Observación / Rechazo (`MASTER`):** `starfi_verify_waba_payment_tx()` rechaza con código `MOTIVO_OBLIGATORIO` cualquier intento de marcar `OBSERVADO_RECHAZADO` sin un motivo descriptivo (`>= 4` caracteres). Al observarse un pago, el intento fallido conserva intactos su comprobante, referencia, monto y motivo, mientras las órdenes asociadas recalculan su saldo abierto (`starfi_sync_order_from_payments()`) para admitir subsanación.
- **Subsanación Trazable (`Cliente / Sede`):** Desde la bandeja o el modal `#modalAuditarPagoTx`, el botón **Subsanar** abre `#modalPagoConsolidado` precargado con `id_pago_origen`, generando un nuevo registro `intento_nro = N + 1` y enlazando el intento anterior mediante `subsanado_por_pago_id` **sin sobrescribir ni borrar ningún soporte previo**.
- **Acceso Seguro a Comprobantes Históricos:** `ver_documento.php?tipo=comprobante_waba` valida pertenencia Multi-Sede tanto en `waba_ordenes_cobro` como en `waba_ordenes_pagos`, permitiendo auditar los soportes de todos los intentos previos de su propia sede y devolviendo `HTTP 403` ante accesos cruzados.

### Subtarea 4 — Pago Consolidado Multi-Factura (`1 -> N`), Abonos Parciales y Protocolo `VES-First` (Tasa Oficial BCV)
- **Selección Multi-Factura y Abonos:** Permite seleccionar múltiples facturas `PENDIENTE` de una misma sede desde la tabla principal (barra flotante `#barraSeleccionMultiFactura`) o desde el botón `+ Pago Consolidado / Multi-Factura`, así como registrar abonos parciales (`monto_aplicado_usd < saldo_pendiente_usd`) que acreditan `monto_abonado_usd` al verificarse y liquidan la orden a `PAGADO` únicamente cuando la suma verificada cubre el total.
- **Cálculo `VES-First` en Servidor (`starfi_get_waba_bcv_rate()` + `starfi_compute_ves_first_items()`):**
  - El servidor resuelve directamente en BD la tasa oficial BCV (`waba_tasas_bcv` manual del día -> `starfi_thor.thor_tasas` -> `starfi.thor_tasas` -> `starfi_caja.tasa_conversion` -> histórico local `waba_tasas_bcv`), ignorando cualquier tasa enviada desde el cliente.
  - Cada factura cubierta calcula primero su renglón redondeado en Bolívares `monto_aplicado_ves = round(monto_aplicado_usd * tasa_bcv, 2)` y el total del pago en Bolívares es la suma exacta de los renglones redondeados (`0,00 Bs` de descuadre).
- **Reactivación Automática de Mora:** Al verificarse un pago consolidado que liquida todas las facturas vencidas de una sucursal en `SUSPENDIDA_POR_MORA`, `WabaBillingGuardService::evaluateAndSyncSedeMoraStatus()` reactiva automáticamente la sede a `AL_DIA`.

### Subtarea 5 — Recibo de Pago PDF Verificable (`FPDF 1.85`), `registrar_auditoria()` y Certificación `QA-STD-GLOBAL-2.1`
- **Recibo PDF Verificable (`imprimir_orden_waba.php?id_pago=<id>`):**
  - Protegido con `requireAuth()`, `requirePermission('waba_ordenes')` y aislamiento estricto Multi-Sede (`HTTP 403` cruzado y `empresa_perfil WHERE id_sede = ?`).
  - Incluye membrete corporativo acotado (`<= 65 x 16 mm`), ficha de transacción, tabla de órdenes cubiertas (`1..N`) con columnas USD y `VES-First (Bs.)`, cuadro dual de totales con tasa oficial BCV + fuente, miniatura normalizada del comprobante (`<= 38 x 32 mm`, soporte PNG Adam7/RGBA/CMYK/WEBP), historial auditable de intentos/subsanaciones y sello institucional `"Generado por Starfi"` + `isologo_ni.png`.
  - Cumple orden estricto `$pdf->SetTitle(..., true)` antes de `$pdf->SetAutoPageBreak(...)` (`CHK-UIX-03`).
- **Trazabilidad Completa `registrar_auditoria()`:** Registra `REPORTAR_PAGO`, `REGISTRAR_PAGO_CONSOLIDADO`, `SUBSANAR_PAGO_OBSERVADO`, `VERIFICAR_PAGO_EN_REVISION`, `OBSERVAR_RECHAZAR_PAGO`, `VERIFICAR_PAGO_APROBAR` y `ACTUALIZAR_TASA_BCV`.

---

## 2. Evidencia de Certificación Local y Zero-Footprint

| Verificación | Resultado Obtenido |
| :--- | :--- |
| Sintaxis PHP (`php -l` sobre los 83 archivos `.php`) | **`83 / 83 OK` (`0` errores)** |
| Escaneo UTF-8 sin BOM (`EF BB BF` en 194 archivos de código/docs/SQL/htaccess) | **`194 / 194 OK` (`0` BOM)** |
| Cápsula MVC estricta `modules/waba_ordenes/` | **`4` archivos exactos** (`waba_ordenes.php`, `modals_waba_ordenes.php`, `funciones_waba_ordenes.js`, `back_waba_ordenes.php`) |
| Suite `modules/pipeline/test_ia/test_sprint2_qa.php` en frío (sin `.env` en disco) | **`152 / 152 PASS` (`0` fallos, `EXIT_CODE = 0`)** |
| Pruebas específicas OT 2/5 (`[OT2-01]` .. `[OT2-05]`) | **`5 / 5 PASS`** (incluye `ROLLBACK` transaccional y limpieza de archivos temporales) |
| Auditoría `Zero-Footprint` (`PRE_COUNTS === POST_COUNTS` en 14 tablas + `comprobantes_waba`) | **`TRUE` (`100% Zero-Footprint`)** |
| Verificación HTTP real en Apache (`waba_ordenes.php`, `get_bcv_rate`, `get_payments`, `imprimir_orden_waba.php?id_pago=`) | **`HTTP 302` sin sesión / `HTTP 200` autenticado (`%PDF-1.3` válido, `0` CDNs externos)** |
