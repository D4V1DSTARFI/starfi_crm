# Informe Técnico de Ejecución — ORDEN DE TRABAJO DESGLOSADA 1/5 (STARFI CRM)

- **Responsable:** Ronald
- **Rama Activa:** `development`
- **Estándar de Calidad y Seguridad:** `QA-STD-GLOBAL-2.1` (`MANUAL_GLOBAL_QA.md` v2.1.0)
- **Alcance:** Ciclo Automático Dual de Facturación WABA (`cron_waba_billing.php`), Vencimientos y Avisos Automáticos, Escudo Financiero ante Error Meta `131042` (`PAUSADA_FALLO_PAGO` + Costo `0.0000`) y Bloqueo Preventivo Configurable por Mora (`SUSPENDIDA_POR_MORA`) con Reactivación Automática al Conciliar Pago.

---

## 1. Trazabilidad de las 5 Subtareas Implementadas

| # | Subtarea de la Orden de Trabajo | Archivos Principales Intervenidos | Estado |
| :--- | :--- | :--- | :--- |
| **1** | Automatizar en `cron_waba_billing.php` el cierre periódico programado (`MENSUAL` / `QUINCENAL`) además del corte anticipado por umbral `limite_facturacion`. | `cron_waba_billing.php`, `core/services/WabaBillingGuardService.php`, `modules/waba_ordenes/back_waba_ordenes.php` | **COMPLETADO** |
| **2** | Agregar cálculo de `fecha_vencimiento` en `waba_ordenes_cobro` y avisos automáticos WhatsApp/Correo al emitir y antes de vencer. | `modules/waba_ordenes/back_waba_ordenes.php`, `cron_waba_billing.php`, `core/services/MailerService.php`, `database/database_schema.sql` | **COMPLETADO** |
| **3** | Interceptar fallo de envío Meta por falta de pago (Error `131042`) en `webhook.php` y despachadores forzando `costo_usd = 0.0000`. | `webhook.php`, `modules/campanas/back_campanas.php`, `cron_campanas_autopilot.php`, `modules/bandeja/back_bandeja.php`, `api_notificaciones.php` | **COMPLETADO** |
| **4** | Pausar automáticamente colas de difusión activas ante fallo de pago en Meta (`PAUSADA_FALLO_PAGO`) y emitir alerta crítica inmediata a MASTER y Sede. | `core/services/WabaBillingGuardService.php`, `webhook.php`, `modules/campanas/back_campanas.php`, `cron_campanas_autopilot.php`, `modules/campanas/funciones_campanas.js` | **COMPLETADO** |
| **5** | Implementar bloqueo preventivo configurable por mora (`SUSPENDIDA_POR_MORA`) en sedes con facturas vencidas impagas y reactivación automática al conciliar pago. | `core/services/WabaBillingGuardService.php`, `modules/waba_ordenes/*`, `modules/campanas/*`, `modules/whatsapp_analytics/*`, `core/services/DripRemarketingService.php` | **COMPLETADO** |

---

## 2. Detalle Técnico por Componente

### 2.1 Ciclo Automático Dual (`cron_waba_billing.php` + `WabaBillingGuardService`)
- `WabaBillingGuardService::computeClosedPeriodicWindows()` calcula de forma determinista las ventanas cerradas:
  - **`MENSUAL`:** cierre automático del periodo mensual vencido según `dia_corte` (`1..28`).
  - **`QUINCENAL`:** cierres automáticos `[01..15]` (a partir del día 16) y `[16..fin_de_mes]` (a partir del día 1 del mes siguiente).
- `WabaBillingGuardService::resolveUnbilledSlice()` descuenta rangos ya cubiertos por órdenes previas sin alterar las fechas de vencimiento de facturas pendientes anteriores.
- Mantiene en paralelo el corte anticipado por superación de umbral (`limite_facturacion > 0` -> `tipo_corte = 'UMBRAL'`).

### 2.2 Vencimientos y Avisos Automáticos (`waba_ordenes_cobro`)
- `emitir_orden_sede()` asigna `fecha_emision` y calcula automáticamente `fecha_vencimiento = fecha_emision + dias_gracia` según la configuración de la sede en `waba_tarifas_sede`.
- `starfi_notify_waba_order()` despacha automáticamente aviso por WhatsApp y/o Correo Electrónico (con encolamiento de respaldo en `cola_correos`) al momento de emitir la orden e incluye la fecha exacta de vencimiento.
- `cron_waba_billing.php` evalúa órdenes `PENDIENTE` próximas a vencer (`dias_aviso_previo`), dispara el aviso preventivo (`POR_VENCER`), marca `aviso_por_vencer_enviado = 1` y audita `AVISO_ORDEN_POR_VENCER`.

### 2.3 Escudo ante Fallo Financiero en Meta Cloud API (Error `131042`)
- `WabaBillingGuardService::isMetaPaymentError()` intercepta el código `131042` (`Business eligibility payment issue`) tanto en webhooks asíncronos (`webhook.php`) como en respuestas síncronas (`dispatch_queue_item`, `cron_campanas_autopilot.php`, `DripRemarketingService`, `back_bandeja.php` y `api_notificaciones.php`).
- Garantiza `costo_usd = 0.0000` en `campanas_difusion_destinatarios` y `es_pagado = 0, costo_meta_estimado = 0.0000` en `mensajes_y_eventos`, además de excluir explícitamente `FALLIDO` en `conciliar_consumo_sede()` y `whatsapp_analytics`.
- `WabaBillingGuardService::handleMetaPaymentFailure()` pausa de inmediato las colas activas (`PAUSADA_FALLO_PAGO`), devuelve ítems `PROCESANDO` sin `wamid` a `PENDIENTE` con costo `0.0000`, crea alertas urgentes en la barra superior (`tareas_agenda_comercial`) para MASTER y Gerencia de Sede, encola correo crítico y audita `PAUSA_FALLO_PAGO_META_131042`.

### 2.4 Control Preventivo de Mora (`SUSPENDIDA_POR_MORA`) y Reactivación Automática
- `WabaBillingGuardService::evaluateAndSyncSedeMoraStatus()` opera bajo candado `SELECT ... FOR UPDATE`:
  - Cuando `bloqueo_mora_activo = 1` y existen órdenes `PENDIENTE` o `EN_REVISION` con `fecha_vencimiento < CURDATE()`, suspende preventivamente la sede (`SUSPENDIDA_POR_MORA`), retiene campañas activas con pendientes y bloquea nuevas difusiones/plantillas pagas (`checkSedeCanDispatchPaidWaba()`).
  - Al aprobar/conciliar el pago (`PAGADO`) en `starfi_verify_waba_payment()` o `starfi_report_waba_payment()`, re-evalúa al instante la sede y la **reactiva automáticamente** a `AL_DIA`, restaurando sus campañas en cola (`PILOTO_AUTOMATICO` / `EN_COLA_DIARIA`) y registrando `REACTIVAR_SEDE_PAGO_CONCILIADO`.
