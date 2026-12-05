# Documentación Técnica y Operativa — Módulo de Manuales de Uso y Guías PDF por Rol (Difusión Masiva WABA)

- **Proyecto:** `STARFI CRM` (`c:\xampp\htdocs\starfi_crm`)
- **Rama Activa:** `development`
- **Estándar de Calidad y Seguridad:** `QA-STD-GLOBAL-2.1` (`147 / 147 PASS`)
- **Roles Autorizados:** Exclusivamente `MASTER` (Gobierno Global Multi-Sede) y `ADMINISTRADOR` (Gestión Operativa de Sede)

---

## 1. Resumen Ejecutivo

Se diseñó, ilustró e integró en **STARFI CRM** el ecosistema oficial de documentación para el **Módulo de Difusión Masiva (Campañas WhatsApp Business API v23.0)** compuesto por:

1. **Dos Manuales Oficiales en PDF A4 (8 páginas ilustradas cada uno)** con capturas reales anotadas mediante indicadores numerados (`①`–`⑧`) e identidad visual corporativa STARFI (`logo_starfi.png` en cabecera e `isologo_ni.png` con *"Generado por Starfi"* en pie de página):
   - **Edición Rol `MASTER`:** `docs/guias/Manual_Master_Difusion_Masiva_STARFI_CRM.pdf`
   - **Edición Rol `ADMINISTRADOR` (Sede):** `docs/guias/Manual_Administrador_Difusion_Masiva_STARFI_CRM.pdf`
2. **Nuevo Módulo MVC Independiente `Manuales de Uso` (`modules/manuales/`):**
   - Accesible desde la tarjeta **Manuales de Uso** en el Dashboard Principal (`index.php`) y desde el menú lateral global (`core/auth.php`).
   - **Comportamiento para `MASTER`:** Antes de abrir el visor PDF, muestra una **pantalla previa de selección de rol** donde elige si desea visualizar el **Manual para Rol `MASTER`** o el **Manual para Rol `ADMINISTRADOR`** (y una vez dentro puede alternar entre ambos en un clic).
   - **Comportamiento para `ADMINISTRADOR`:** **Ingresa de una vez directamente** al visor con su **Manual PDF de `ADMINISTRADOR`**, sin preguntas previas y sin exponer controles globales exclusivos de `MASTER`.
3. **Acceso Rápido Integrado dentro de Campañas (`modules/campanas/`):**
   - Botón superior **`Manual Master` / `Manual Administrador`** en la barra de comando de `campanas.php` que despliega una guía interactiva por pestañas con capturas y descarga directa del PDF correspondiente al rol en sesión.
4. **Streaming Seguro Autenticado por Rol (`ver_documento.php?tipo=manual_campanas`):**
   - Valida sesión activa y permiso estricto (`MASTER` o `ADMINISTRADOR`), bloqueando con `HTTP 403` a `OPERADOR` o cualquier rol no autorizado, y previniendo que un usuario `ADMINISTRADOR` pueda forzar por URL la edición de `MASTER`.

---

## 2. Matriz de Comportamiento según el Rol Conectado

| Rol en Base de Datos | Permiso en `manuales` y `campanas` | Al entrar a `modules/manuales/manuales.php` | Edición PDF Entregada por `ver_documento.php` |
| :--- | :---: | :--- | :--- |
| **`MASTER`** (`id = 1` / Rol `MASTER`) | **PERMITIDO** | Muestra primero el **Selector Previo** para elegir entre **Manual `MASTER`** o **Manual `ADMINISTRADOR`**, con conmutador rápido en la barra superior. | `Manual_Master_Difusion_Masiva_STARFI_CRM.pdf` *(o el de `ADMINISTRADOR` si selecciona `edicion=administrador`)* |
| **`ADMINISTRADOR`** (`id_rol = 2`, vinculado a su `id_sede`) | **PERMITIDO** | **Entra directo de una vez** al visor cargando automáticamente su manual de sede sin pantalla previa (`1` única descarga PDF). | `Manual_Administrador_Difusion_Masiva_STARFI_CRM.pdf` *(rechaza con **`HTTP 403`** auditado cualquier solicitud `edicion=master` o `audiencia=master`)* |
| **`OPERADOR` / Otros roles** | **DENEGADO (`403`)** | No aparece en el Dashboard ni en el Sidebar; acceso directo bloqueado con `HTTP 403 Acceso Restringido`. | Bloqueado con `HTTP 403 Acceso denegado` |

---

## 3. Inventario de Archivos Creados y Actualizados

### 3.1 Nueva Cápsula MVC Estricta de 4 Archivos (`modules/manuales/`)

| Archivo | Propósito Técnico |
| :--- | :--- |
| `modules/manuales/manuales.php` | Vista principal con selector previo exclusivo para `MASTER`, entrada directa en iframe para `ADMINISTRADOR`, barra de herramientas PDF y navegación por capítulos. |
| `modules/manuales/modals_manuales.php` | Modal `#modalResumenCapManual` de salto rápido a las páginas `1..8` del PDF; protegido contra acceso directo con `STARFI_MODALS_ALLOWED` (`HTTP 403`). |
| `modules/manuales/funciones_manuales.js` | Controlador frontend sin dependencias externas (`0` CDNs, `0` `alert()`), conmutación de ediciones, salto de páginas `#page=N` y disparo de auditoría. |
| `modules/manuales/back_manuales.php` | Controlador backend JSON (`requireAuth()`, `requirePermission('manuales')`, `display_errors=0`) con catálogo por rol y trazabilidad en `registrar_auditoria('manuales', 'CONSULTAR_MANUAL_PDF', ...)`. |
| `modules/manuales/.htaccess` | Deshabilita listado de directorios (`Options -Indexes`) y bloquea acceso HTTP directo a `modals_*.php` y `*.log`. |

### 3.2 Documentos PDF e Ilustraciones Anotadas

| Ruta | Descripción |
| :--- | :--- |
| `docs/guias/Manual_Master_Difusion_Masiva_STARFI_CRM.pdf` | Manual PDF de 8 páginas exclusivo para el rol **`MASTER`** (Gobierno Multi-Sede, cuotas `/Sede`, clonador maestro, Órdenes WABA y Error Meta `131042`). |
| `docs/guias/Manual_Administrador_Difusion_Masiva_STARFI_CRM.pdf` | Manual PDF de 8 páginas exclusivo para el rol **`ADMINISTRADOR`** (operación aislada en su sede asignada, clientes locales/CSV, tandas diarias, Drip y Auditoría 360°). |
| `docs/.htaccess` y `docs/guias/.htaccess` | Bloquean descarga HTTP directa sin sesión (`HTTP 403`), exigiendo streaming autenticado vía `ver_documento.php` (mientras `docs/identidad_visual/.htaccess` permite logos y fuentes públicas). |
| `assets/img/manuales/camp_master_*.png` | 4 capturas anotadas exclusivas de la interfaz `MASTER` (`vista`, `audiencia`, `plan`, `auditoria`). |
| `assets/img/manuales/camp_admin_*.png` | 4 capturas anotadas exclusivas de la interfaz `ADMINISTRADOR` de sede (`vista`, `audiencia`, `plan`, `auditoria`). |
| `assets/img/manuales/camp_shared_*.png` | 3 capturas anotadas comunes (`paso1`, `aprobacion`, `plantillas`), exportadas en PNG RGB no-entrelazado. |

### 3.3 Archivos del Núcleo e Integración Actualizados

| Archivo | Cambio Aplicado |
| :--- | :--- |
| `core/auth.php` | Regla `hasPermission('manuales')` habilitada para `MASTER` y `ADMINISTRADOR` (con soporte en `permisos_roles`) e ítem **Manuales de Uso** agregado en `renderSidebar()`. |
| `index.php` | Nueva tarjeta **Manuales de Uso** en el Dashboard Principal visible según `hasPermission('manuales')`. |
| `ver_documento.php` | Nuevo tipo autenticado `?tipo=manual_campanas` (con soporte `&edicion=master|administrador` y `&download=1`) protegido por rol y directorio seguro `docs/guias/`. |
| `modules/gestion_roles/back_gestion_roles.php` | Registro del permiso `manuales` (*Manuales de Uso*) con inicialización automática `permitido = 1` para `ADMINISTRADOR` y `0` para `OPERADOR`. |
| `modules/campanas/campanas.php` y `modals_campanas.php` | Botón directo **`Manual Master` / `Manual Administrador`** en la barra de comando y modal interactivo `#modalManualCampanasRol` filtrado por rol. |
| `modules/pipeline/test_ia/test_sprint2_qa.php` | Incorporación de la cápsula `manuales` en las validaciones automáticas de RBAC, estructura estricta de 4 archivos y sonda CGI `HTTP 403` sobre `modals_manuales.php`. |

---

## 4. Estructura Comparativa de Páginas de Ambos PDFs (8 Páginas A4)

| Página | Edición Rol `MASTER` (`Manual_Master_...pdf`) | Edición Rol `ADMINISTRADOR` (`Manual_Administrador_...pdf`) |
| :---: | :--- | :--- |
| **Pág. 1** | Portada Ejecutiva de Gobierno WABA Multi-Sede + Índice | Portada Operativa para Gestión Segura de Sede + Índice |
| **Pág. 2** | **Cap. 01:** Selector Maestro de todas las sedes, bloqueo preventivo inicial (`id_sede = 0`), calibración de Tier (`250 / 1,000 / 10,000`) y cadencia (`0.5s`–`3.5s`), y tarifas en `waba_tarifas_sede`. | **Cap. 01:** Reconocimiento del panel con la línea oficial de su sede ya fijada en *Modo Exclusivo*, medidor diario anti-bloqueo y lectura de KPIs. |
| **Pág. 3** | **Cap. 02 (Paso 1):** Plantillas `MARKETING` vs `UTILITY`, variables `@NOMBRE_CLIENTE`, flyer de cabecera y Simulador WhatsApp en vivo. | **Cap. 02 (Paso 1):** Selección de plantilla aprobada, llenado limpio de variables dinámicas (`{{1}}`, `{{2}}`), subida de flyer y revisión en el Simulador. |
| **Pág. 4** | **Cap. 03 (Paso 2):** *Todo el Directorio 360 (Global)*, **Cuota Equitativa por Sede** (`50/sede`, `100/sede`, `250/sede`), lista CSV y Escudo Anti-Fatiga `131049`. | **Cap. 03 (Paso 2):** Selección de clientes propios de su sede (*Toda mi Sede*, *Activos 30 días*, etiquetas), pegado desde Excel/CSV (`0412...` → `584...`) y Escudo Anti-Fatiga 24h. |
| **Pág. 5** | **Cap. 04 (Paso 3):** Ajuste numérico personalizado **`[ N ] /Sede`**, tope máximo USD, `cron_campanas_autopilot.php` y disparo manual **`⚡ Evaluar Vencidos Ahora`** en Drip. | **Cap. 04 (Paso 3):** División en tandas diarias seguras, hora programada, tope máximo en USD, Piloto Automático Diario y reglas Drip Remarketing de su sede. |
| **Pág. 6** | **Cap. 05:** Auditoría y autorización administrativa (`✔ Aprobar`, `✎ Editar`, `✖ Cancelar`), arranque inmediato vs programado y parada de emergencia en vivo. | **Cap. 05:** Confirmación en 2 pasos de sus campañas registradas, edición previa y botón para pausar la cola de envío en vivo. |
| **Pág. 7** | **Cap. 06:** Constructor con IA, publicación simultánea en todas las cuentas WABA y **Clonador Maestro entre Sedes** en 1 clic. | **Cap. 06:** Cómo crear nuevas plantillas promocionales para su sede usando **Redactar con IA**, ejemplos obligatorios y botones de respuesta rápida. |
| **Pág. 8** | **Cap. 07:** Auditoría 360° nominal, exportación CSV y protocolo exclusivo `MASTER` para destrabar **`SUSPENDIDA_POR_MORA`** en `waba_ordenes.php` y **`PAUSADA_FALLO_PAGO` (`131042`)** en Meta Billing. | **Cap. 07:** Auditoría 360° (fallidos a `$0.0000 USD`), descarga Excel/CSV, botón **`Ir al Chat`** hacia Bandeja Omnicanal y qué hacer ante avisos de saldo/mora. |

---

## 5. Guía Rápida de Comprobación y Certificación QA

### 5.1 Cómo probarlo en el navegador
1. **Prueba con cuenta `MASTER`:**
   - Ingresa a `http://127.0.0.1/starfi_crm/index.php` y haz clic en la tarjeta **Manuales de Uso** (o entra a `http://127.0.0.1/starfi_crm/modules/manuales/manuales.php`).
   - Verifica que aparece primero la pantalla **"¿Qué versión del Manual deseas visualizar?"** con las opciones **Manual para Rol MASTER** y **Manual para Rol ADMINISTRADOR**.
   - Haz clic en cualquiera de las dos tarjetas para cargar el PDF embebido, y prueba en la barra superior los botones **Master / Administrador**, **Capítulos**, **Pantalla Completa** y **Descargar PDF**.
2. **Prueba con cuenta `ADMINISTRADOR` (cualquier encargado de sede):**
   - Inicia sesión con un usuario de rol `ADMINISTRADOR` y entra a **Manuales de Uso**.
   - Verifica que **entra directo sin pantalla previa**, mostrando de inmediato el PDF exclusivo de `ADMINISTRADOR` de sede.
3. **Prueba con cuenta `OPERADOR`:**
   - Verifica que no aparece el módulo **Manuales de Uso** y que al abrir `modules/manuales/manuales.php` o `ver_documento.php?tipo=manual_campanas` el sistema responde `HTTP 403 Acceso Restringido`.

### 5.2 Resultado de la Suite Automatizada Pre-Entrega
```text
Comando ejecutado:
c:\xampp\php\php.exe c:\xampp\htdocs\starfi_crm\modules\pipeline\test_ia\test_sprint2_qa.php

Resultado:
CONTROLES APROBADOS : 147
CONTROLES FALLIDOS  : 0
DICTAMEN LOCAL      : 100% PASS — APTO PARA SOLICITAR PASE A GO
```
