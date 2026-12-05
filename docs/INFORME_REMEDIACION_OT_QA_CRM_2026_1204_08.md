# Informe Técnico y Guía de Revisión QA — `OT-QA-CRM-2026-1204-08` + Módulo de Manuales

- **Proyecto:** STARFI CRM (`c:\xampp\htdocs\starfi_crm`)
- **Rama de Trabajo:** `development`
- **Órdenes Atendidas:**
  - `OT-QA-CRM-2026-1204-08` (`71_ReAuditoria_Forense_CRM_WABA_PDF_79cf504`, que unifica y reemplaza `OT-QA-CRM-2026-1204-07` / `70_Auditoria_Forense_CRM_WABA_222a681`)
  - Nuevo **Módulo de Manuales de Uso por Rol** (`MASTER` vs `ADMINISTRADOR` de Sede)
- **Estándar de Certificación:** `QA-STD-GLOBAL-2.1`
- **Resultado de Suite Automatizada en Frío (`SIN .env`):** **`143 / 143 CONTROLES APROBADOS` (`EXIT_CODE = 0`)**

---

## 1. Matriz Ejecutiva de Hallazgos Cerrados (`6 / 6` — `100%`)

| ID Hallazgo | Severidad | Tarea | Estado | Archivos Principales | Causa Raíz Corregida y Solución Implementada |
| :--- | :---: | :---: | :---: | :--- | :--- |
| **`QA-BUG-CRM7-01`** | **S0** | `T1` | **CERRADO** | `core/services/WabaBillingGuardService.php`, `cron_waba_billing.php`, `modules/waba_ordenes/back_waba_ordenes.php`, `modules/waba_ordenes/modals_waba_ordenes.php`, `modules/whatsapp_analytics/modals_whatsapp_analytics.php` | **1) Huecos de facturación:** se reemplazó `MAX(fecha_hasta)` por `resolveUnbilledSlices($con, $idSede, $desde, $hasta)`, que sustrae todos los intervalos de órdenes activas (`NOT IN ('FUSIONADO','FUSIONADA','ANULADO','ANULADA')`) y factura cualquier tramo pendiente previo o intermedio. **2) Cambio de mes en `SOLO_UMBRAL` / `MENSUAL_Y_UMBRAL`:** se ancló el inicio a `getEarliestBillableDate()` en vez de `date('Y-m-01')`, evitando que el 1° del mes borre el consumo acumulado sin facturar del mes anterior. **3) Tarifas negativas:** bloqueo `HTTP 400 JSON` si `valor < 0`, `limite_facturacion < 0` o `tipo_tarifa` inválido (`PORCENTAJE`, `FIJA`, `PORCENTAJE_VOLUMEN`), piso `margen >= 0` en `conciliar_consumo_sede()` y atributo `min="0"` en los modales de tarifas. |
| **`QA-BUG-CRM7-02`** | **S1** | `T2` | **CERRADO** | `imprimir_orden_waba.php`, `modules/waba_ordenes/back_waba_ordenes.php`, `core/services/WabaBillingGuardService.php` | **1) Fuga Multi-Sede de RIF/Logo:** se eliminó `$id_empresa_orden = 1` y `WHERE id_sede = ? OR id = ?` en `imprimir_orden_waba.php`; ahora filtra estrictamente `WHERE id_sede = ?` y cae exclusivamente a los datos propios de `$sede` con `logo_ruta = ''`, erradicando la contaminación del RIF/logo de Sede 2 sobre Sede 3 (`#65`) y demás sedes (`#108`, `#106`, `#105`, `#104`, `#103`). **2) Paridad de vencimiento y mora:** `starfi_normalize_waba_order_row()` e `imprimir_orden_waba.php` usan el mismo `dias_gracia` y `dias_aviso_previo` por sede de `WabaBillingGuardService`. **3) Banner global y fechas:** `get_orders` en vista `MASTER` (`id_sede = 0`) sincroniza previamente todas las sedes con órdenes abiertas y formatea fechas como `YYYY-MM-DD` sin `HH:MM:SS`. |
| **`QA-BUG-CRM7-06`** | **S1** | `T3` | **CERRADO** | `core/crm_sprint2_helper.php`, `imprimir_orden_waba.php`, `core/services/QuickQuotePdfService.php` | **1) Compatibilidad total FPDF en ambos motores PDF:** helpers compartidos `starfi_resolve_pdf_embeddable_image()` y `starfi_fit_pdf_box()` que normalizan PNG entrelazado (Adam7), PNG de 16 bits, PNG RGBA con transparencia, JPEG CMYK de 4 canales y WEBP tanto en `imprimir_orden_waba.php` como en `QuickQuotePdfService`, con `try / catch (\Throwable)` y borrado garantizado de temporales en `finally`. **2) Bounding-Box A4:** logo del cliente acotado a `65.0 x 16.0 mm` en `(12, 10)` (jamás invade `X = 120 mm`) y comprobante de pago acotado a `38.0 x 32.0 mm` centrado en `X = 156..194 mm`. |
| **`QA-BUG-CRM7-03`** | **S1** | `T4` | **CERRADO** | `modules/campanas/back_campanas.php`, `modules/bandeja/back_bandeja.php`, `modules/configuracion/back_configuracion.php`, `modules/waba_ordenes/back_waba_ordenes.php`, `cron_waba_billing.php` | **1) Auditoría y pre-sync en Campañas:** inicialización limpia de `$hubo_mutacion`, traza `registrar_auditoria('campanas', 'REACTIVAR_CAMPANA_COLA', ...)` al salir de `PAUSADA_FALLO_PAGO` y evaluación `evaluateAndSyncSedeMoraStatus()` antes de consultar campañas en `get_ecosystem`. **2) Guardia `131042` transversal:** aplicada en `close_chat`, `reassign_chat` (`back_bandeja.php`) y `test_api` (`back_configuracion.php`) forzando costo `0.0000` y pausando colas ante fallo financiero en Meta. **3) Avisos `POR_VENCER`:** texto diferenciado con fecha de vencimiento explícita, sin fallback de texto libre si Meta devuelve `131042`, y marcado `aviso_por_vencer_enviado = 1` únicamente cuando `$enviadoAviso > 0`. |
| **`QA-BUG-CRM7-04`** | **S1** | `T5` | **CERRADO** | `css/styles.css`, `assets/css/starfi_theme.css`, `core/auth.php`, `modules/waba_ordenes/waba_ordenes.php`, `modules/manuales/manuales.php` | Contención flex `.main-content { flex: 1 1 0%; min-width: 0; max-width: 100%; overflow-x: hidden; }`, barra de filtros envolvente (`flex-wrap`) en `waba_ordenes.php`, menú lateral off-canvas móvil (`#sidebar` en `<= 991.98px`) con botón hamburguesa `#btnMobileSidebarToggle` + `#sidebarMobileBackdrop` y barra superior compacta `.starfi-topbar-nav` sin solapamiento en `390x844`. |
| **`QA-BUG-CRM7-05`** | **S2** | `T6` | **CERRADO** | `core/services/WabaBillingGuardService.php`, `modules/whatsapp_analytics/back_whatsapp_analytics.php`, `modules/whatsapp_analytics/funciones_whatsapp_analytics.js`, `modules/whatsapp_analytics/whatsapp_analytics.php`, `modules/pipeline/test_ia/test_sprint2_qa.php` | **1) `ensureSchema()` resiliente:** incluye hash de BD en el `.flag` y verifica con `SHOW COLUMNS` que las columnas requeridas existan realmente aunque el archivo `.flag` ya exista en `%TEMP%`. **2) Analytics server-side:** `commercial_summary` calculado en PHP aplicando la tarifa real de cada sede en vista Global (`id_sede = 0`) y omitiendo `tarifa_config` / `pricing_analytics` para roles no-`MASTER`. **3) Higiene HTML y QA:** `autocomplete="off"` en `#filterFechaDesde` y `#filterFechaHasta`, conexión loopback CLI sin `.env` y limpieza `try / finally` de temporales en `test_sprint2_qa.php`. |

---

## 2. Módulo Adicional Integrado: Manuales de Uso por Rol (`modules/manuales/`)

Se construyó e integró la **14.ª cápsula MVC estricta de 4 archivos** (`manuales.php`, `back_manuales.php`, `funciones_manuales.js`, `modals_manuales.php` + `.htaccess`), documentada en detalle en `docs/MODULO_MANUALES_DIFUSION_POR_ROL.md`:

- **Comportamiento para `MASTER`:** antes de abrir el manual, solicita elegir qué edición desea consultar o descargar (**Manual MASTER Global** o **Manual Administrador de Sede**).
- **Comportamiento para `ADMINISTRADOR` (Gerente de Sede):** ingresa de forma directa y automática a su **Manual de Administrador de Sede** sin selector intermedio y con bloqueo `HTTP 403` en `ver_documento.php` y `back_manuales.php` si intenta solicitar la edición `MASTER`.
- **Otros roles (`ASESOR`, `SUPERVISOR`, etc.):** sin permiso al módulo ni acceso a los PDFs (`HTTP 403`).
- **PDFs ilustrados generados (`A4`, 8 páginas cada uno con capturas reales anotadas):**
  - `docs/guias/Manual_Master_Difusion_Masiva_STARFI_CRM.pdf`
  - `docs/guias/Manual_Administrador_Difusion_Masiva_STARFI_CRM.pdf`

---

## 3. Guía Paso a Paso de Revisión para QA / Auditoría

### Paso 1 — Ejecución Automatizada en Frío (`CLI`)
Ejecutar desde PowerShell o CMD en la raíz `c:\xampp\htdocs\starfi_crm`:

```powershell
C:\xampp\php\php.exe modules/pipeline/test_ia/test_sprint2_qa.php
```

**Resultado esperado:**
- `CONTROLES APROBADOS : 143` | `CONTROLES FALLIDOS : 0`
- `DICTAMEN LOCAL: 100% PASS — APTO PARA SOLICITAR PASE A GO` (`EXIT_CODE = 0`)
- `0` residuos en las 11 tablas auditadas (`ROLLBACK` transaccional completo) y `0` archivos temporales en `uploads/empresa`.
- *(En estación limpia QA también puede correrse renombrando temporalmente `.env` y dejando un archivo `starfi_waba_billing_guard_v1.flag` en `%TEMP%`: el runner conecta por loopback local, prueba `DROP COLUMN` + autorreparación `ensureSchema()` y pasa `143/143`).*

### Paso 2 — Verificación de PDFs WABA y Cotización Rápida en Navegador
1. Iniciar sesión como `MASTER` en `http://localhost/starfi_crm/`.
2. Abrir **Órdenes WABA** (`http://localhost/starfi_crm/index.php?mod=waba_ordenes`):
   - Verificar que el banner global de sedes en mora (si existen órdenes vencidas) muestre fechas limpias `YYYY-MM-DD` (sin `HH:MM:SS`).
   - Abrir el PDF de la **Orden `#109`** (`http://localhost/starfi_crm/imprimir_orden_waba.php?id=109`): debe cargar inmediatamente en `HTTP 200` (`application/pdf`) sin error `500` por PNG entrelazado (Adam7), con el logo contenido a la izquierda (`<= 65 x 16 mm`) y el comprobante contenido en su recuadro derecho (`<= 38 x 32 mm`).
   - Abrir el PDF de la **Orden `#65`** (`http://localhost/starfi_crm/imprimir_orden_waba.php?id=65`, Sede 3 `CE SAN MARTIN`) o cualquier orden de sede distinta a la Sede 2 (`#108`, `#106`, `#105`, `#104`, `#103`): verificar que muestra **únicamente** el nombre y RIF propios de esa sede (ej. `J-4110471156` en `#65`) y **jamás** `STARFI CODE` ni `J-555246786345645`.
3. En **Configurar Tarifas de Sede**, intentar guardar un valor negativo (ej. `-15`): el sistema debe impedirlo en el input (`min="0"`) y rechazarlo en backend con `HTTP 400 JSON`.

### Paso 3 — Verificación Responsiva (`Desktop`, `Tablet` y `Móvil`)
1. Abrir DevTools (`F12` -> modo dispositivo responsivo) en `index.php?mod=waba_ordenes` e `index.php?mod=manuales`:
   - Probar **`1920x1080`**, **`1366x768`**, **`768x1024`** y **`390x844`**.
   - Confirmar que no existe scroll horizontal global (`document.documentElement.scrollWidth <= window.innerWidth`), que los filtros envuelven limpiamente y que en `768x1024` / `390x844` el botón hamburguesa `#btnMobileSidebarToggle` despliega y cierra el menú lateral sobre `#sidebarMobileBackdrop`.

### Paso 4 — Verificación de WhatsApp Analytics y Manuales por Rol
1. En **WhatsApp Analytics** (`index.php?mod=whatsapp_analytics`):
   - Como `MASTER` en vista **Todas las Sedes**, verificar que los totales comerciales consolidan la tarifa real de cada sede desde el servidor.
   - Con un usuario no-`MASTER`, verificar en la pestaña *Network* que el JSON de `get_analytics` **no** incluye `tarifa_config` ni márgenes internos.
2. En **Manuales de Uso** (`index.php?mod=manuales`):
   - Como `MASTER`: comprobar que aparece primero el selector de audiencia (*Manual MASTER* vs *Manual Administrador*) antes de cargar el visor PDF.
   - Como `ADMINISTRADOR`: comprobar que entra directamente al Manual de Administrador sin preguntar rol, y que `ver_documento.php?tipo=manual_campanas&audiencia=master` devuelve `HTTP 403`.

---

## 4. Resumen de Métricas Certificadas Pre-Entrega

| Métrica de Calidad (`QA-STD-GLOBAL-2.1`) | Resultado |
| :--- | :--- |
| Lint sintáctico PHP (`php -l` sobre todos los `.php` propios) | **`75 / 75 OK` (`0` errores)** |
| Escaneo binario UTF-8 BOM (`EF BB BF` en código, CSS, JS, SQL y MD) | **`190 / 190` archivos con `0` BOM** |
| Suite `modules/pipeline/test_ia/test_sprint2_qa.php` (sin `.env` + `.flag` previo) | **`143 / 143 PASS` (`EXIT_CODE = 0`)** |
| Huella en Base de Datos y Disco (`Zero-Footprint`) | **`PRE_COUNTS === POST_COUNTS` en 11 tablas y `0` residuos en `uploads/`** |
| Cápsulas MVC estrictas de 4 archivos certificadas | **`14 / 14` (incluyendo `modules/manuales/`)** |
| Viewports responsivos auditados (`1920`, `1366`, `768`, `390` px) | **`4 / 4` con `scrollWidth === innerWidth` (`0` overflow)** |
