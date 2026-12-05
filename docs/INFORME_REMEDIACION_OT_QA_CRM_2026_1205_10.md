# Informe Técnico de Remediación — `OT-QA-CRM-2026-1205-10` (Expedientes `#73` y `#76`)

- **Proyecto:** STARFI CRM (`c:\xampp\htdocs\starfi_crm`)
- **Rama de Trabajo:** `development`
- **Orden Atendida:** `OT-QA-CRM-2026-1205-10` (actualiza y sustituye `OT-QA-CRM-2026-1205-09`, derivada de `76_ReAuditoria_Forense_CRM_WABA_Manuales_6e42ac8`)
- **Estándar de Certificación:** `QA-STD-GLOBAL-2.1`
- **Resultado de Suite Automatizada en Frío (`SIN .env`):** **`147 / 147 CONTROLES APROBADOS` (`EXIT_CODE = 0`)**

---

## 1. Matriz Quirúrgica de Hallazgos Cerrados (`4 / 4` — `100%`)

| ID Hallazgo | Severidad | Tarea | Estado | Archivos Intervenidos | Solución Técnica Implementada |
| :--- | :---: | :---: | :---: | :--- | :--- |
| **`QA-BUG-CRM8-01`** | **S1** | `T1` | **CERRADO** | `modules/manuales/manuales.php` | Inclusión en `<head>` de `../../assets/icons/bootstrap-icons/font/bootstrap-icons.min.css` y `../../css/styles.css?v=...` (requeridos por `renderSidebar('manuales')`), más envoltura `.manuales-scroll` (`flex: 1 1 0%; width: 100%; max-width: 100%; min-width: 0; min-height: 0; overflow-y: auto; overflow-x: hidden;`). Verificado en Chrome Headless: `#sidebar` mide `260 px` en Desktop (`1920`, `1366`), pasa a drawer off-canvas (`left = -262 px`) en Tablet/Móvil (`768`, `390`) y `main.main-content` + `#boxSelectorPrevioMaster` son `100%` visibles con `scrollWidth === innerWidth`. |
| **`QA-BUG-CRM8-02`** | **S1** | `T2` | **CERRADO** | `docs/.htaccess`, `docs/guias/.htaccess`, `docs/identidad_visual/.htaccess`, `core/crm_sprint2_helper.php`, `core/auth.php`, `ver_documento.php`, `modules/manuales/back_manuales.php` | **1) Bloqueo HTTP directo (`403`):** creados `docs/.htaccess` y `docs/guias/.htaccess` (`Options -Indexes` + `Require all denied`), más `docs/identidad_visual/.htaccess` autorizando únicamente `.png`, `.ico`, `.svg`, `.jpg`, `.jpeg`, `.webp`, `.ttf`, `.woff`, `.woff2`; eliminado el duplicado huérfano `docs/guias/Manual_Usuario_Difusion_Masiva_STARFI_CRM.pdf`. **2) Auto-siembra RBAC (`v8`):** `starfi_ensure_sprint2_schema()` auto-siembra idempotentemente `modulo = 'manuales'` (`permitido = 1` en `ADMINISTRADOR`/`ADMIN` y `0` en demás roles no-Master) y `core/auth.php` + `ver_documento.php` ya no dependen de `hasPermission('campanas')`. **3) Antiescalamiento `403`:** `ver_documento.php` y `back_manuales.php` rechazan con **`HTTP 403`** y auditan (`DENEGAR_ACCESO_MANUAL_MASTER`) cualquier intento no-`MASTER` con `edicion=master` o `audiencia=master`. |
| **`QA-BUG-CRM8-03`** | **S1** | `T3` | **CERRADO** | `core/crm_sprint2_helper.php`, `core/auth.php`, `index.php`, `login.php`, `install.php`, `modules/*/*.php`, `modules/campanas/modals_campanas.php` | Incorporado cache-busting dinámico `?v=<?= @filemtime(...) ?: 1 ?>` (y helper `starfi_asset_v()`) en el **`100%` de etiquetas `<link>` hacia `css/styles.css` y `assets/css/starfi_theme.css`** de todas las vistas del sistema para invalidar de inmediato cachés previas tras despliegues OTA; ajustado `container-fluid px-2` en `waba_ordenes.php` y añadido `d-flex flex-wrap` + `gap: 10px` en la cabecera de `#modalManualCampanasRol` (`modals_campanas.php`). |
| **`QA-BUG-CRM8-04`** | **S2** | `T4` | **CERRADO** | `modules/manuales/back_manuales.php`, `modules/manuales/manuales.php`, `modules/manuales/funciones_manuales.js`, `modules/pipeline/test_ia/test_sprint2_qa.php` | Encapsulado `back_manuales.php` en `try / catch (Throwable $e)` escribiendo en `modules/manuales/logs_manuales.log` (`CHK-ARC-06`); inicializado `#iframeVisorManualPdf` en `src="about:blank"` para evitar doble descarga de `2.18 MB` en `ADMINISTRADOR`; y actualizado `irPaginaPdfManual(numPag)` agregando `&p=N#page=N` sin duplicar registros en `auditoria_sistema` al navegar entre páginas de una misma edición. |

---

## 2. Verificación en Frío y sobre Apache `localhost`

1. **Sondas HTTP Reales sobre Apache (`localhost`):**
   - `GET /starfi_crm/docs/guias/Manual_Master_Difusion_Masiva_STARFI_CRM.pdf` -> **`HTTP 403`**
   - `GET /starfi_crm/docs/guias/Manual_Administrador_Difusion_Masiva_STARFI_CRM.pdf` -> **`HTTP 403`**
   - `GET /starfi_crm/docs/INFORME_REMEDIACION_OT_QA_CRM_2026_1204_08.md` -> **`HTTP 403`**
   - `GET /starfi_crm/docs/identidad_visual/NORMAS_DISENO.md` -> **`HTTP 403`**
   - `GET /starfi_crm/docs/identidad_visual/logos/logo_starfi.png`, `isologo.ico`, `tipografia/GothamMedium.ttf` -> **`HTTP 200`**
2. **Flujo Multi-Rol Real (`ADMINISTRADOR` vs `MASTER`):**
   - `ADMINISTRADOR` visualiza tarjeta *Manuales de Uso* en `index.php` (`HTTP 200`), abre `manuales.php` (`HTTP 200`, `1` sola carga PDF), descarga su manual (`HTTP 200`) y recibe **`HTTP 403`** auditado ante `edicion=master` / `audiencia=master` en `ver_documento.php` y `back_manuales.php`.
3. **Suite CLI en Frío (`SIN .env` + `.flag` previo):**
   - `C:\xampp\php\php.exe modules/pipeline/test_ia/test_sprint2_qa.php` -> **`147 / 147 CONTROLES APROBADOS` (`EXIT_CODE = 0`)**, `0` errores `php -l`, `0` archivos con BOM UTF-8 y `Zero-Footprint` absoluto en BD y disco.
