# Informe de Ejecución Técnica — Orden de Trabajo Desglosada 3/5 (`STARFI CRM`)

- **Proyecto / Módulo:** `STARFI CRM` — Control Operativo en Caliente de Campañas de Difusión Masiva (`modules/campanas/`, `cron_campanas_autopilot.php`, `core/services/DripRemarketingService.php`, `core/services/WabaBillingGuardService.php`)
- **Rama de Trabajo:** `development` (aislamiento estricto; `0` toques a `main`)
- **Responsable Único:** Ronald
- **Normativa Aplicada:** `QA-STD-GLOBAL-2.1` (`100% mysqli_prepare`, `SELECT ... FOR UPDATE`, `0` CDNs externos, `0` `alert()` nativo, `0` UTF-8 BOM, cápsula MVC estricta de 4 archivos, cache-busting `@filemtime()`, `registrar_auditoria()`)
- **Remediación Forense Integrada:** `OT-QA-CRM-2026-1211-12` (Expediente `#122`: cierre al `100%` de `QA-BUG-CAMP3-01` .. `QA-BUG-CAMP3-04`)
- **Resultado Suite QA en Frío (sin `.env` en disco):** **`166 / 166 CONTROLES APROBADOS` (`EXIT_CODE = 0`, `Zero-Footprint 100%`)**

---

## 1. Resumen de las 5 Subtareas Implementadas

### Subtarea 1 — Endpoints `pause_active_campaign`, `resume_paused_campaign` y `cancel_active_campaign` con `SELECT ... FOR UPDATE`
- **Esquema Relacional (`database/database_schema.sql` y auto-migración idempotente `ensureCampaignTables()` v7):**
  - Se añadieron y garantizaron mediante `SHOW COLUMNS` (incluso con archivo `.ok` activo en `%TEMP%` y sin ejecutar DDL dentro de transacciones abiertas) las columnas `cancelados`, `pausado_por`, `fecha_pausa`, `motivo_anulacion`, `anulado_por` y `fecha_anulacion` sobre `campanas_difusion`.
- **Funciones Transaccionales con Bloqueo Pesimista (`modules/campanas/back_campanas.php`):**
  - `starfi_pause_active_campaign_tx()` (`action=pause_active_campaign`): bloquea la fila de `campanas_difusion` con `SELECT * FROM campanas_difusion WHERE id = ? LIMIT 1 FOR UPDATE` (compatible con transacciones anidadas vía `SAVEPOINT`), valida pertenencia Multi-Sede (`HTTP 403` ante acceso cruzado), revierte destinatarios en `PROCESANDO` sin `id_mensaje_meta` (`wamid`) de vuelta a `PENDIENTE` (`costo_usd = 0.0000`), pasa la campaña a `PAUSADA_MANUAL` y audita `PAUSAR_CAMPANA_ACTIVA`.
  - `starfi_resume_paused_campaign_tx()` (`action=resume_paused_campaign`): bloquea con `FOR UPDATE`, valida RBAC Multi-Sede y estado de mora (`WabaBillingGuardService::checkSedeCanDispatchPaidWaba()`), conserva intacta la cola `PENDIENTE`, calcula el cupo disponible hoy y la cadencia de la sede (`starfi_compute_sede_and_campaign_daily_quota()`), reactiva la campaña y audita `REANUDAR_CAMPANA_PAUSADA`.
  - `starfi_cancel_active_campaign_tx()` (`action=cancel_active_campaign`): bloquea la campaña y sus destinatarios `PENDIENTE`/`PROCESANDO` sin `wamid` con `FOR UPDATE`, exige motivo obligatorio (`HTTP 400` / `MOTIVO_OBLIGATORIO`), pasa la campaña a `ANULADA` y audita `ANULAR_CAMPANA_ACTIVA`.

### Subtarea 2 — Validación de Estado en Caliente en `dispatch_queue_item` y `cron_campanas_autopilot.php`
- **Freno Instantáneo en `dispatch_queue_item` (`modules/campanas/back_campanas.php`):**
  - Antes de cada envío individual se ejecuta `starfi_check_campaign_hot_dispatch_allowed($con, $id_campana)`, deteniendo de inmediato el despacho con `costo_usd = 0.0000` si la campaña pasó a `PAUSADA_MANUAL` o `ANULADA`.
  - El reclamo atómico de cada destinatario (`UPDATE campanas_difusion_destinatarios d INNER JOIN campanas_difusion c ON c.id = d.id_campana ...`) verifica simultáneamente en la misma sentencia SQL que `c.estado NOT IN ('PAUSADA_MANUAL', 'ANULADA', 'CANCELADA', 'PAUSADA_FALLO_PAGO', 'SUSPENDIDA_POR_MORA', 'PENDIENTE_APROBACION')`, eliminando cualquier ventana de carrera `TOCTOU`.
  - `finish_campaign_batch` y `get_pending_queue` respetan `PAUSADA_MANUAL` y `ANULADA` sin sobrescribirlos al cerrar el bucle del navegador.
- **Exclusión y Freno en Caliente en `cron_campanas_autopilot.php`:**
  - Exclusión explícita de `'PAUSADA_MANUAL'` y `'ANULADA'` en la consulta principal de campañas pendientes, en `DripRemarketingService` y en `WabaBillingGuardService`.
  - Re-lectura en caliente de `campanas_difusion.estado` dentro del bucle `foreach ($lote_dest as $dest)` antes de cada mensaje + `INNER JOIN campanas_difusion c` en el reclamo atómico y preservación de `PAUSADA_MANUAL` / `ANULADA` al finalizar la tanda.

### Subtarea 3 — Pausar y Reanudar Conservando Intacta la Cola `PENDIENTE`, Límite Diario y Cadencia
- Al pausar (`pause_active_campaign`), todos los destinatarios en `PENDIENTE` se mantienen intactos (y cualquier fila en vuelo `PROCESANDO` que aún no obtuvo `wamid` regresa limpiamente a `PENDIENTE`).
- Al reanudar (`resume_paused_campaign`), `starfi_compute_sede_and_campaign_daily_quota()` calcula el techo efectivo diario entre el límite configurado de la sede (`campanas_cuotas_sede.limite_diario_mensajes`) y la cuota de la campaña, descuenta los mensajes efectivamente enviados hoy y devuelve únicamente el lote permitido hoy junto con `cadencia_ms` de la sucursal. Si el cupo de hoy ya se agotó, deja la campaña lista en `PILOTO_AUTOMATICO` para la siguiente jornada.

### Subtarea 4 — Anular Difusión Activa con Motivo Obligatorio, `CANCELADO` (`$0.0000 USD`) y Liberación de Cuota Diaria
- Exige motivo obligatorio (`>= 4` caracteres; rechaza con `HTTP 400` y `code = 'MOTIVO_OBLIGATORIO'` si está vacío).
- Actualiza únicamente los destinatarios en `PENDIENTE` o `PROCESANDO` **sin `id_mensaje_meta` (`wamid`)** a `estado_envio = 'CANCELADO'` con `costo_usd = 0.0000` y detalle trazable del motivo, preservando intactos los destinatarios ya enviados o que ya obtuvieron `wamid` de Meta Cloud API.
- Ejecuta `recalcularMetricasCampana()` dejando `pendientes = 0`, `piloto_automatico = 0`, `costo_real_usd` ajustado exclusivamente a lo realmente enviado y liberando de inmediato el cupo diario restante de la sede (dado que el conteo diario solo computa `ENVIADO`, `ENTREGADO`, `LEIDO` y `RESPONDIDO`).

### Subtarea 5 — Botones en Vivo **Pausar**, **Reanudar** y **Anular** con SweetAlert2 y Auditoría
- En `modules/campanas/campanas.php`, `modals_campanas.php` y `funciones_campanas.js` (conservando estrictamente los **4 archivos** de la cápsula MVC):
  - Botones de acción en vivo **Pausar** (`pausarCampanaActiva`), **Reanudar** (`reanudarCampanaPausada`) y **Anular** (`anularCampanaActiva`) tanto en la tabla del historial/monitor (`#tbodyCampanas`) como en la consola activa de envío en vivo (`#btnDetenerCola` y `#btnAnularColaViva`).
  - Diálogos corporativos **SweetAlert2 (`Swal.fire`)** con validación obligatoria de motivo (`textarea` con `autocomplete="off"`), bloqueo anti-doble-clic (`lockSprint3Btn`), `100%` `escapeHtml()` contra `DOM-XSS` y `0` llamadas a `alert()` nativo.
  - Filtros y etiquetas visuales dedicadas para campañas `PAUSADA_MANUAL` y `ANULADA` (mostrando motivo y conteo de cancelados) y filtro/etiqueta `CANCELADO ($0)` + banner de auditoría `#detBannerAnulacionModal` en el modal de destinatarios.

---

## 2. Evidencia de Certificación Local y Zero-Footprint

| Verificación | Resultado Obtenido |
| :--- | :--- |
| Sintaxis PHP (`php -l` sobre los 83 archivos `.php`) | **`83 / 83 OK` (`0` errores)** |
| Escaneo UTF-8 sin BOM (`EF BB BF` en todos los archivos del repositorio) | **`100% OK` (`0` BOM)** |
| Cápsula MVC estricta `modules/campanas/` | **`4` archivos exactos** (`campanas.php`, `modals_campanas.php`, `funciones_campanas.js`, `back_campanas.php`) |
| Suite `modules/pipeline/test_ia/test_sprint2_qa.php` en frío (sin `.env` en disco) | **`166 / 166 PASS` (`0` fallos, `EXIT_CODE = 0`)** |
| Pruebas específicas OT 3/5 + Remediación `#122` (`[OT3-01..05]` + `[CAMP3-01..04]`) | **`9 / 9 PASS`** (`FOR UPDATE`, `HTTP 403` cross-sede, cuota única sin `GREATEST`, blindaje post-cURL, inmutabilidad Drip/`reject`/`delete`, `autocomplete="off"` y botón `403` `#E85B14`) |
| Auditoría `Zero-Footprint` (`PRE_COUNTS === POST_COUNTS` en base de datos) | **`TRUE` (`100% Zero-Footprint`)** |
