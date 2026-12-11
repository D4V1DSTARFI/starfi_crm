<?php
/**
 * core/services/CrmInstructivosService.php
 * Motor Oficial 100% Offline LAN de Guías e Instructivos Contextuales HTML/PDF — STARFI CRM (OT Desglosada 5/5).
 *
 * Cumplimiento estricto QA-STD-GLOBAL-2.1 y docs/identidad_visual/normativa_documentos.md:
 * - 0 CDNs ni dominios externos (100% recursos locales: GothamMedium.ttf, logo_starfi_pdf.png e isologo_ni.png).
 * - Uso exclusivo de PNG Non-Interlaced (Interlace = 0): `logo_starfi_pdf.png` en encabezado e `isologo_ni.png`
 *   con sello institucional "Generado por Starfi" en esquina inferior derecha (X = GetPageWidth() - 25).
 * - Sincronizado con CRM-01 (Ciclo Dual, Error 131042 $0.0000, SUSPENDIDA_POR_MORA), CRM-02 (Bandeja de Pagos,
 *   Subsanación Trazable, Multi-Factura VES-First BCV), CRM-03 (Pausar, Reanudar y Anular campañas en caliente)
 *   y CRM-04 (Portal Cliente "Mis Facturas y Estado de Cuenta", Semáforo WABA y blindaje 0 costo_meta/margen).
 */

require_once __DIR__ . '/../../includes/libs/pdf/fpdf.php';

if (!function_exists('starfi_instructivo_pdf_txt')) {
    function starfi_instructivo_pdf_txt(string $utf8): string
    {
        $clean = str_replace(
            ["\xE2\x82\xAC", "\xE2\x80\x93", "\xE2\x80\x94", "\xE2\x80\x9C", "\xE2\x80\x9D", "\xE2\x80\x98", "\xE2\x80\x99", "\xE2\x80\xA2", "\xE2\x86\x92"],
            ['__STARFI_EURO__', '-', '-', '"', '"', "'", "'", '*', '->'],
            $utf8
        );
        if (function_exists('iconv')) {
            $conv = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $clean);
            if ($conv !== false) {
                return str_replace('__STARFI_EURO__', chr(128), $conv);
            }
        }
        return str_replace('__STARFI_EURO__', chr(128), utf8_decode($clean));
    }
}

if (!class_exists('StarfiInstructivoOficialPDF')) {
    class StarfiInstructivoOficialPDF extends FPDF
    {
        public $headerLogoPath = '';
        public $sealLogoPath = '';
        public $docCategory = 'INSTRUCTIVO OPERATIVO OFICIAL';
        public $docTitle = '';
        public $docEdition = '';
        public $docCode = '';

        public function Header()
        {
            $pageW = $this->GetPageWidth();

            // Barra superior corporativa STARFI (#37414A + acento #E85B14)
            $this->SetFillColor(55, 65, 74);
            $this->Rect(0, 0, $pageW, 4.0, 'F');
            $this->SetFillColor(232, 91, 20);
            $this->Rect(0, 4.0, 66.0, 1.4, 'F');

            $leftX = 13.0;
            $topY  = 8.5;
            $logoW = 27.0; // logo_starfi_pdf.png = 150x75 px (2:1) -> alto físico 13.5 mm (Y = 8.5..22.0 mm, 0.0 mm colisión)

            if ($this->headerLogoPath !== '' && is_file($this->headerLogoPath)) {
                try {
                    $this->Image($this->headerLogoPath, $leftX, $topY, $logoW);
                } catch (Throwable $eImg) {
                    // Respaldo tipográfico si no se pudiera renderizar imagen
                }
            }

            $this->SetXY($leftX, 23.6);
            $this->SetFont('helvetica', 'B', 8.0);
            $this->SetTextColor(232, 91, 20);
            $this->Cell(108.0, 4.2, starfi_instructivo_pdf_txt($this->docCategory), 0, 1, 'L');

            $this->SetXY($leftX, 27.8);
            $this->SetFont('helvetica', 'B', 11.2);
            $this->SetTextColor(15, 23, 42);
            $this->Cell(116.0, 5.2, starfi_instructivo_pdf_txt($this->docTitle), 0, 1, 'L');

            // Ficha derecha del instructivo
            $boxW = 64.0;
            $boxX = $pageW - 13.0 - $boxW;
            $this->SetFillColor(248, 250, 252);
            $this->SetDrawColor(203, 213, 225);
            $this->SetLineWidth(0.25);
            $this->Rect($boxX, 8.5, $boxW, 23.5, 'DF');

            $this->SetXY($boxX + 2.5, 10.6);
            $this->SetFont('helvetica', 'B', 8.2);
            $this->SetTextColor(26, 54, 93);
            $this->Cell($boxW - 5.0, 4.6, starfi_instructivo_pdf_txt('Código: ' . $this->docCode), 0, 1, 'R');

            $this->SetX($boxX + 2.5);
            $this->SetFont('helvetica', 'B', 7.8);
            $this->SetTextColor(232, 91, 20);
            $this->Cell($boxW - 5.0, 4.4, starfi_instructivo_pdf_txt('Perfil: ' . $this->docEdition), 0, 1, 'R');

            $this->SetX($boxX + 2.5);
            $this->SetFont('helvetica', '', 7.4);
            $this->SetTextColor(100, 116, 139);
            $this->Cell($boxW - 5.0, 4.2, starfi_instructivo_pdf_txt('Modo: 100% Offline LAN · Ed. Dic 2026'), 0, 1, 'R');

            $this->SetDrawColor(226, 232, 240);
            $this->SetLineWidth(0.35);
            $this->Line(13.0, 35.2, $pageW - 13.0, 35.2);
            $this->SetY(39.0);
        }

        public function Footer()
        {
            $pageW = $this->GetPageWidth();
            $pageH = $this->GetPageHeight();
            $lineY = $pageH - 18.0;

            $this->SetDrawColor(226, 232, 240);
            $this->SetLineWidth(0.25);
            $this->Line(13.0, $lineY, $pageW - 13.0, $lineY);

            $this->SetXY(13.0, $pageH - 14.2);
            $this->SetFont('helvetica', '', 7.4);
            $this->SetTextColor(100, 116, 139);
            $this->Cell(90.0, 5.0, starfi_instructivo_pdf_txt('STARFI CRM · Documentación Operativa Oficial (Offline LAN)'), 0, 0, 'L');

            $this->SetXY(103.0, $pageH - 14.2);
            $this->SetFont('helvetica', '', 7.4);
            $this->Cell(32.0, 5.0, starfi_instructivo_pdf_txt('Página ' . $this->PageNo() . ' de {nb}'), 0, 0, 'C');

            // Sello institucional Non-Interlaced obligatorio en esquina inferior derecha (X = GetPageWidth() - 25)
            $sealX = $pageW - 25.0;
            $sealY = $pageH - 15.8;
            $sealTxt = starfi_instructivo_pdf_txt('Generado por Starfi');

            $this->SetFont('helvetica', 'B', 8.0);
            $this->SetTextColor(55, 65, 74);
            $txtW = $this->GetStringWidth($sealTxt);
            $this->SetXY($sealX - $txtW - 2.5, $sealY + 2.8);
            $this->Cell($txtW, 5.0, $sealTxt, 0, 0, 'R');

            if ($this->sealLogoPath !== '' && is_file($this->sealLogoPath)) {
                try {
                    $this->Image($this->sealLogoPath, $sealX, $sealY, 10.5);
                } catch (Throwable $eSeal) {
                    // Continuar sin interrupción
                }
            }
        }
    }
}

class CrmInstructivosService
{
    /**
     * Resuelve el catálogo estructurado de cada guía oficial sincronizada con CRM-01 .. CRM-04.
     * Garantiza blindaje de privacidad (0 exposición de costo_meta ni margen_ganancia en ediciones no-MASTER).
     */
    public static function getGuideSpec(string $modulo, string $edicion = 'sede'): ?array
    {
        $mod = strtolower(trim($modulo));
        $ed = (strtolower(trim($edicion)) === 'master') ? 'master' : 'sede';

        if ($mod === 'waba_ordenes' || $mod === 'instructivo_waba_ordenes') {
            if ($ed === 'master') {
                return [
                    'slug'        => 'waba_ordenes',
                    'edicion'     => 'master',
                    'filename'    => 'Instructivo_Pago_Gestion_Facturas_Master_STARFI_CRM.pdf',
                    'code'        => 'GUI-CRM-WABA-MASTER-2026',
                    'category'    => 'GUÍA FINANCIERA Y CONCILIACIÓN WABA',
                    'title'       => 'Pago, Estado de Cuenta y Conciliación WABA',
                    'edition_lbl' => 'MASTER (Gobierno y Tesorería)',
                    'summary'     => 'Instructivo integral para Tesorería y Administración MASTER: ciclo automático dual (mensual/quincenal y umbral USD), control preventivo de mora, auditoría de pagos multi-factura VES-First BCV, observaciones con subsanación trazable y escudo ante Error Meta 131042.',
                    'sections'    => [
                        [
                            'badge' => 'PASO 1 · CICLO AUTOMÁTICO DUAL Y TASA OFICIAL BCV',
                            'title' => 'Configuración de Cortes Programados, Días de Gracia y Tasa BCV (VES-First)',
                            'bullets' => [
                                'Ciclo Automático Dual (cron_waba_billing.php): pulse "Ciclos, Vencimiento y Mora" para definir por sucursal el cierre MENSUAL o QUINCENAL (días 1 y 16) junto al corte anticipado por umbral en USD.',
                                'Vencimiento y Avisos Automáticos: cada orden calcula su fecha_vencimiento según los días de gracia de la sede y envía avisos automáticos por WhatsApp/Correo al emitir y antes de vencer.',
                                'Tasa Oficial BCV (VES-First): haga clic sobre la insignia superior "BCV" para verificar o actualizar la tasa oficial Bs./USD del día. El motor redondea cada factura individual en Bolívares antes de totalizar (cero desfase de céntimos).',
                            ],
                        ],
                        [
                            'badge' => 'PASO 2 · BANDEJA DE GESTIÓN DE PAGOS GENERADOS',
                            'title' => 'Verificación, Observación con Motivo Obligatorio e Historial Inmutable',
                            'bullets' => [
                                'Ingrese a la pestaña "Gestión de Pagos Generados" y filtre por sede, método (Binance, Zelle, Pago Móvil, Transferencia, Efectivo), rango de fechas o estado (REPORTADO, EN_REVISION, VERIFICADO, OBSERVADO_RECHAZADO).',
                                'Pulse "Verificar" para inspeccionar el comprobante validado por MIME real (<= 5 MB), las facturas cubiertas y la equivalencia exacta VES-First BCV.',
                                'Si el soporte presenta inconsistencias, pulse "Observar / Rechazar" indicando obligatoriamente el motivo detallado: el intento previo se conserva intacto y el cliente verá una alerta destacada para enviar su subsanación (Intento #2) sin sobrescribir el historial.',
                            ],
                        ],
                        [
                            'badge' => 'PASO 3 · MORA PREVENTIVA Y ESCUDO META ERROR 131042',
                            'title' => 'Suspensión por Mora (SUSPENDIDA_POR_MORA) y Protección $0.0000 USD',
                            'bullets' => [
                                'Control de Mora: cuando una sede supera sus días de gracia con órdenes vencidas impagas, pasa automáticamente a SUSPENDIDA_POR_MORA bloqueando nuevas difusiones pagas. Al aprobar su pago (VERIFICADO), la sede se reactiva sola a AL_DIA.',
                                'Escudo Meta 131042: ante cualquier rechazo financiero en Meta Cloud API ("Business eligibility payment issue"), el sistema fuerza costo_usd = 0.0000, pausa las colas activas (PAUSADA_FALLO_PAGO) y emite alerta inmediata a MASTER y Sede.',
                                'Descarga en 1 Clic: descargue cualquier Orden de Cobro PDF o Recibo de Pago Verificado con los botones directos de descarga (?download=1).',
                            ],
                        ],
                    ],
                ];
            }

            // Edición Cliente / Gerente de Sede (0 exposición de costo_meta ni margen_ganancia)
            return [
                'slug'        => 'waba_ordenes',
                'edicion'     => 'sede',
                'filename'    => 'Instructivo_Pago_Gestion_Facturas_WABA_STARFI_CRM.pdf',
                'code'        => 'GUI-CRM-WABA-SEDE-2026',
                'category'    => 'GUÍA DE AUTOGESTIÓN FINANCIERA DEL CLIENTE',
                'title'       => 'Mis Facturas, Estado de Cuenta y Reporte de Pagos',
                'edition_lbl' => 'CLIENTE / GERENTE DE SEDE',
                'summary'     => 'Guía práctica paso a paso para consultar su Estado de Cuenta WABA, proyectar su consumo en curso, reportar pagos de una o varias facturas con tasa oficial BCV (VES-First), subsanar observaciones de Tesorería y descargar sus facturas y recibos verificados en 1 clic.',
                'sections'    => [
                    [
                        'badge' => 'PASO 1 · MIS FACTURAS Y ESTADO DE CUENTA (4 KPIs)',
                        'title' => 'Lectura Rápida de Saldo, Vencimientos, Consumo en Curso y Semáforo WABA',
                        'bullets' => [
                            'Saldo Total Por Pagar: muestra su saldo neto pendiente en USD (descontando cualquier abono parcial ya verificado) y su equivalente exacto en Bolívares a Tasa Oficial BCV (protocolo VES-First).',
                            'Vencidas / Próximo Vencimiento: indica si posee facturas vencidas en mora o cuántos días restan para el próximo vencimiento programado.',
                            'Consumo Acumulado en Curso: proyecta en tiempo real los mensajes facturables acumulados en el periodo abierto antes de la próxima fecha de corte.',
                            'Semáforo de Estatus de la Línea WABA: VERDE (Línea Operativa · Al Día), AMARILLO (Factura por vencer, pago en revisión u observación por subsanar) y ROJO (Suspendida preventivamente por mora o incidencia de línea).',
                        ],
                    ],
                    [
                        'badge' => 'PASO 2 · PAGO INDIVIDUAL O CONSOLIDADO MULTI-FACTURA (1:N)',
                        'title' => 'Cómo Reportar el Pago de Una o Varias Facturas Pendientes',
                        'bullets' => [
                            'Pago Rápido de 1 Factura: en la fila de cualquier factura PENDIENTE pulse el botón verde "Reportar Pago", elija el método (Binance, Zelle, Pago Móvil, Transferencia o Efectivo), ingrese la referencia exacta y adjunte su comprobante (JPG, PNG, WEBP o PDF de hasta 5 MB).',
                            'Pago Consolidado Multi-Factura: marque las casillas de dos o más facturas pendientes (o pulse "Seleccionar Pendientes Visibles") y haga clic en "Pagar Facturas Seleccionadas" para asociar una sola transferencia o comprobante a múltiples órdenes con cálculo automático VES-First BCV.',
                            'Abonos Parciales: si realiza un abono parcial, indique el monto exacto abonado en USD; una vez verificado por Tesorería, su factura reflejará automáticamente el saldo restante.',
                        ],
                    ],
                    [
                        'badge' => 'PASO 3 · SEGUIMIENTO EN VIVO Y ALERTAS DE TESORERÍA',
                        'title' => 'Consulta de Estatus de Revisión y Subsanación en 1 Clic',
                        'bullets' => [
                            'Pestaña "Seguimiento de Mis Pagos": consulte en tiempo real si su reporte está REPORTADO, EN REVISIÓN por Tesorería, VERIFICADO o si presenta una observación.',
                            'Alerta Superior de Tesorería: si Tesorería detecta un soporte ilegible o referencia incompleta, aparecerá un aviso destacado en la parte superior con el motivo exacto. Pulse "Subsanar Comprobante Ahora" para reenviar el soporte corregido (se crea un nuevo intento verificable conservando su historial previo).',
                        ],
                    ],
                    [
                        'badge' => 'PASO 4 · DESCARGA PDF EN 1 CLIC Y REACTIVACIÓN DE LÍNEA',
                        'title' => 'Facturas PDF, Recibos Verificados y Levantamiento Automático de Mora',
                        'bullets' => [
                            'Descarga Directa en 1 Clic: pulse el botón "PDF" (icono de descarga) en cualquier factura para bajar su Orden de Cobro PDF al instante, o pulse "Recibo Verificado" en sus pagos aprobados para descargar el comprobante oficial conciliado.',
                            'Reactivación Automática: si su sede tenía bloqueo preventivo por facturas vencidas (SUSPENDIDA_POR_MORA), en cuanto Tesorería aprueba su pago la línea vuelve automáticamente a estado AL DÍA habilitando sus campañas.',
                        ],
                    ],
                ],
            ];
        }

        if ($mod === 'campanas' || $mod === 'instructivo_campanas') {
            $isMasterEd = ($ed === 'master');
            return [
                'slug'        => 'campanas',
                'edicion'     => $ed,
                'filename'    => $isMasterEd
                    ? 'Instructivo_Campanas_Difusion_Master_STARFI_CRM.pdf'
                    : 'Instructivo_Campanas_Difusion_Activa_STARFI_CRM.pdf',
                'code'        => $isMasterEd ? 'GUI-CRM-CAMP-MASTER-2026' : 'GUI-CRM-CAMP-SEDE-2026',
                'category'    => 'GUÍA OPERATIVA DE DIFUSIÓN MASIVA WABA',
                'title'       => 'Campañas WABA: Creación, Pausa, Reanudación y Anulación',
                'edition_lbl' => $isMasterEd ? 'MASTER (Gobierno Multi-Sede)' : 'GERENTE DE SEDE / ASESOR',
                'summary'     => 'Guía actualizada del Ecosistema de Campañas de Difusión Masiva WhatsApp Cloud API: asistente en 3 pasos, escudo anti-fatiga 24h, piloto automático, Drip Remarketing y nuevos controles en caliente para Pausar, Reanudar y Anular difusiones activas.',
                'sections'    => [
                    [
                        'badge' => 'PASO 1 · LÍNEA OFICIAL, CUOTA DIARIA Y DISEÑO CON SIMULADOR',
                        'title' => $isMasterEd
                            ? 'Selector Maestro Multi-Sede, Ritmo Anti-Bloqueo y Plantilla Oficial Meta'
                            : 'Panel de su Sede, Medidor Diario Anti-Bloqueo y Plantilla Oficial Meta',
                        'bullets' => [
                            $isMasterEd
                                ? 'Seleccione la sede emisora en el Selector Maestro (el panel inicia bloqueado en id_sede = 0 por seguridad) y calibre el límite diario según el Tier Meta (250 / 1,000 / 10,000) y la cadencia en segundos.'
                                : 'Su línea oficial de WhatsApp se carga vinculada exclusivamente a su sede junto al medidor de Control de Flujo Diario Anti-Bloqueo (mensajes enviados hoy vs cupo diario seguro).',
                            'En el Paso 1 del asistente defina el nombre interno, elija una plantilla aprobada (MARKETING o UTILITY), personalice variables como @NOMBRE_CLIENTE, adjunte flyer opcional (JPG/PNG/WEBP <= 5 MB) y valide la burbuja en el Simulador WhatsApp.',
                        ],
                    ],
                    [
                        'badge' => 'PASO 2 · AUDIENCIA, ESCUDO ANTI-FATIGA 24H Y APROBACIÓN',
                        'title' => 'Segmentación Segura, Dosificación en Tandas y Doble Llave de Envío',
                        'bullets' => [
                            $isMasterEd
                                ? 'Elija contactos por sede, cuotas equitativas nacionales ([N]/Sede) o pegue listados CSV/Excel (normalización automática 0412/0414 -> 584... y descarte de duplicados).'
                                : 'Seleccione clientes de su sede por actividad/etiquetas o pegue listados desde Excel/CSV (formato Nombre, Telefono con conversión automática a 584...).',
                            'Mantenga activo el Escudo Anti-Fatiga 24h (previene el Error Meta 131049), fije cuota diaria, tope USD, Piloto Automático / Drip Remarketing y apruebe la campaña desde el Historial eligiendo arranque en vivo o en hora programada.',
                        ],
                    ],
                    [
                        'badge' => 'PASO 3 · CONTROL EN CALIENTE DE DIFUSIONES ACTIVAS (NUEVO)',
                        'title' => 'Cómo Usar Pausar, Reanudar y Anular sobre Campañas en Curso',
                        'bullets' => [
                            'PAUSAR (Estado PAUSADA_MANUAL): disponible en el Historial y en la Consola de Envío en Vivo. Frena de inmediato tanto el bucle del navegador como el cron automático (cron_campanas_autopilot.php), conservando intactos todos los destinatarios PENDIENTE para cuando decida continuar.',
                            'REANUDAR: reactiva una campaña en PAUSADA_MANUAL retomando exactamente los destinatarios PENDIENTE sin duplicar envíos ya realizados y respetando el cupo diario disponible y la cadencia configurada de la sede.',
                            'ANULAR (Estado ANULADA): solicita confirmación con motivo obligatorio en SweetAlert2, detiene definitivamente la difusión, pasa todos los destinatarios PENDIENTE o en vuelo sin wamid a estado CANCELADO con costo_usd = 0.0000, recalcula el costo real solo sobre lo efectivamente enviado y libera al instante la cuota diaria restante de la sucursal.',
                        ],
                    ],
                    [
                        'badge' => 'PASO 4 · ESCUDO FINANCIERO Y AUDITORÍA 360° DE VENTAS',
                        'title' => 'Costo $0.0000 en Fallidos, Bloqueo Preventivo de Mora e Ir al Chat',
                        'bullets' => [
                            'Cero Cobro por Mensajes No Entregados: todo destinatario FALLIDO, CANCELADO o frenado por falta de pago en Meta (Error 131042 -> PAUSADA_FALLO_PAGO) registra costo_usd = 0.0000 USD.',
                            'Control de Mora (SUSPENDIDA_POR_MORA): si la sede posee facturas WABA vencidas tras sus días de gracia, el despacho pago se bloquea preventivamente mostrando un aviso claro y se reactiva automáticamente al conciliarse el pago.',
                            'Auditoría 360°: abra el detalle de destinatarios para filtrar por estado (incluyendo CANCELADO), exportar en CSV o pulsar "Ir al Chat" para atender al cliente en la Bandeja Omnicanal.',
                        ],
                    ],
                ],
            ];
        }

        if ($mod === 'pipeline' || $mod === 'instructivo_pipeline') {
            $isMasterPipe = ($ed === 'master');
            return [
                'slug'        => 'pipeline',
                'edicion'     => $ed,
                'filename'    => $isMasterPipe
                    ? 'Instructivo_Pipeline_Kanban_Cotizador_Master_STARFI_CRM.pdf'
                    : 'Instructivo_Pipeline_Kanban_Cotizador_PDF_STARFI_CRM.pdf',
                'code'        => $isMasterPipe ? 'GUI-CRM-PIPE-MASTER-2026' : 'GUI-CRM-PIPE-KANBAN-2026',
                'category'    => 'GUÍA COMERCIAL DE VENTAS Y COTIZACIÓN',
                'title'       => 'Embudo de Ventas (Pipeline Kanban) y Cotizador PDF',
                'edition_lbl' => $isMasterPipe ? 'MASTER / DIRECCIÓN COMERCIAL' : 'GERENTE DE SEDE / ASESOR',
                'summary'     => 'Guía operativa paso a paso para gestionar oportunidades comerciales en el Tablero Kanban en USD, sincronizar conversaciones de WhatsApp, emitir propuestas formales con el Cotizador Rápido PDF membretado por sede y cerrar ventas con seguimiento de Agenda Comercial.',
                'sections'    => [
                    [
                        'badge' => 'PASO 1 · LECTURA DEL EMBUDO KANBAN USD Y KPIs EJECUTIVOS',
                        'title' => 'Indicadores Financieros en Vivo y las 6 Etapas Ponderadas',
                        'bullets' => [
                            'Franja Superior de KPIs: monitoree al instante el Pipeline Activo (USD) junto a su valor Ponderado por probabilidad, las Ventas Ganadas (USD), la Tasa de Cierre (%) y el Ticket Promedio por oportunidad.',
                            '6 Columnas Operativas: Nuevo Lead (Prob. 20%), Cotizado (Prob. 45%), En Negociación (Prob. 70%), Pago Pendiente (Prob. 90%), Ganado (100% venta cerrada) y Perdido (0% con registro de motivo de pérdida).',
                            $isMasterPipe
                                ? 'Filtro Global Multi-Sede y Supervisión: seleccione "Todas las Sedes" o una sucursal específica en la barra superior, audite por asesor responsable, rango temporal (30 días, 90 días, mes actual o histórico) o busque en vivo por cliente, teléfono WhatsApp o producto cotizado.'
                                : 'Filtros Contextuales de Sede: filtre por asesor, rango temporal (30 días, 90 días, mes actual o histórico) o busque en vivo por nombre del cliente, teléfono WhatsApp o producto cotizado.',
                        ],
                    ],
                    [
                        'badge' => 'PASO 2 · CAPTURA DE OPORTUNIDADES Y DRAG & DROP',
                        'title' => 'Sincronización de Chats de WhatsApp, Creación y Arrastre entre Etapas',
                        'bullets' => [
                            'Sincronizar Chats: pulse "Sincronizar Chats" en la barra superior para importar automáticamente conversaciones activas de WhatsApp que aún no tengan tarjeta abierta en el embudo de su sede.',
                            'Nueva Oportunidad: pulse "+ Nueva Oportunidad" para registrar el producto/servicio solicitado, monto estimado en USD, cliente existente o prospecto nuevo, etapa inicial, asesor responsable y notas de medidas o condiciones.',
                            'Movimiento Drag & Drop: arrastre cualquier tarjeta de una columna a otra para actualizar su etapa y recalcular los totales USD en tiempo real. Al mover una tarjeta a "Perdido", registre el motivo para retroalimentar la gestión comercial.',
                        ],
                    ],
                    [
                        'badge' => 'PASO 3 · SALTO AL CHAT Y COTIZADOR RÁPIDO PDF MEMBRETADO',
                        'title' => 'Cómo Generar y Enviar la Cotización Formal PDF al Cliente',
                        'bullets' => [
                            'Abrir el Hilo del Cliente: en cualquier tarjeta del Kanban pulse el botón verde "Chat" para saltar directamente a la conversación activa del cliente en la Bandeja Omnicanal.',
                            'Emitir Cotización PDF ([OMN-03]): dentro del chat pulse el icono/botón de "Cotizador Rápido PDF", agregue los renglones (descripción, cantidad, precio unitario USD), configure descuento, IVA o validez de oferta y pulse Generar.',
                            'Membrete Multi-Sede y Sello Oficial: el sistema genera un PDF A4 con el logotipo, razón social y RIF exclusivos de la sede activa + sello "Generado por Starfi" (isologo_ni.png), lo envía directo al WhatsApp del cliente (si la ventana 24h está abierta) o permite descargarlo, y actualiza automáticamente la tarjeta del Pipeline a etapa "Cotizado" con el monto total USD.',
                        ],
                    ],
                    [
                        'badge' => 'PASO 4 · AGENDA COMERCIAL Y CIERRE DE LA OPORTUNIDAD',
                        'title' => 'Recordatorios de Seguimiento y Conciliación Final a Ganado',
                        'bullets' => [
                            'Agenda Comercial Integrada: programe recordatorios de Llamada, Seguimiento de Cotización, Reunión o Cobranza desde la Bandeja; el CRM mostrará alertas preventivas en la campana superior al cumplirse la fecha/hora.',
                            'Cierre Exitoso: una vez confirmado el pago del cliente, mueva la tarjeta a la columna "Ganado" para consolidar el ingreso en las métricas de conversión de su sede y asesor.',
                        ],
                    ],
                ],
            ];
        }

        return null;
    }

    /**
     * Construye en memoria el binario `%PDF-1.x` A4 de la guía solicitada empleando exclusivamente
     * imágenes PNG Non-Interlaced (`logo_starfi_pdf.png` e `isologo_ni.png`).
     */
    public static function buildGuidePdfBinary(array $spec): string
    {
        $rootDir = realpath(__DIR__ . '/../../') ?: (__DIR__ . '/../../');
        $headerLogo = $rootDir . '/docs/identidad_visual/logos/logo_starfi_pdf.png';
        $sealLogo   = $rootDir . '/docs/identidad_visual/logos/isologo_ni.png';

        $pdf = new StarfiInstructivoOficialPDF('P', 'mm', 'A4');
        $pdf->AliasNbPages();
        $pdf->SetMargins(13.0, 14.0, 13.0);

        $pdf->headerLogoPath = is_file($headerLogo) ? $headerLogo : '';
        $pdf->sealLogoPath   = is_file($sealLogo) ? $sealLogo : '';
        $pdf->docCategory    = (string)($spec['category'] ?? 'INSTRUCTIVO OPERATIVO OFICIAL');
        $pdf->docTitle       = (string)($spec['title'] ?? 'Guía Operativa STARFI CRM');
        $pdf->docEdition     = (string)($spec['edition_lbl'] ?? 'SEDE');
        $pdf->docCode        = (string)($spec['code'] ?? 'GUI-CRM-2026');

        // ORDEN CRÍTICO FPDF (CHK-UIX-03): SetTitle/SetAuthor/SetCreator estrictamente ANTES de SetAutoPageBreak()
        $pdf->SetTitle(starfi_instructivo_pdf_txt($pdf->docTitle . ' — ' . $pdf->docEdition));
        $pdf->SetAuthor(starfi_instructivo_pdf_txt('STARFI CRM'));
        $pdf->SetCreator(starfi_instructivo_pdf_txt('STARFI CRM Offline Guide Engine'));
        $pdf->SetAutoPageBreak(true, 22.0);

        $pdf->AddPage();

        // Resumen ejecutivo inicial
        $usableW = $pdf->GetPageWidth() - 26.0;
        $summaryTxt = trim((string)($spec['summary'] ?? ''));
        if ($summaryTxt !== '') {
            $yBox = $pdf->GetY();
            $pdf->SetFillColor(241, 245, 249);
            $pdf->SetDrawColor(203, 213, 225);
            $pdf->SetLineWidth(0.25);
            $pdf->SetFont('helvetica', '', 8.8);
            $pdf->SetTextColor(30, 41, 59);

            $pdf->SetXY(15.5, $yBox + 2.5);
            $pdf->MultiCell($usableW - 5.0, 4.6, starfi_instructivo_pdf_txt($summaryTxt), 0, 'L');
            $endY = $pdf->GetY() + 2.5;

            // Barra lateral naranja de acento
            $pdf->SetFillColor(232, 91, 20);
            $pdf->Rect(13.0, $yBox, 2.0, max(10.0, $endY - $yBox), 'F');
            $pdf->SetDrawColor(203, 213, 225);
            $pdf->Rect(13.0, $yBox, $usableW, max(10.0, $endY - $yBox), 'D');
            $pdf->SetY($endY + 4.5);
        }

        $sections = is_array($spec['sections'] ?? null) ? $spec['sections'] : [];
        foreach ($sections as $sec) {
            if ($pdf->GetY() > 236.0) {
                $pdf->AddPage();
            }

            // Etiqueta de paso
            $badge = (string)($sec['badge'] ?? 'PASO OPERATIVO');
            $secTitle = (string)($sec['title'] ?? '');

            $pdf->SetFillColor(15, 23, 42);
            $pdf->SetTextColor(253, 186, 116);
            $pdf->SetFont('helvetica', 'B', 7.8);
            $pdf->Cell($usableW, 5.8, starfi_instructivo_pdf_txt('  ' . $badge), 0, 1, 'L', true);

            $pdf->SetFillColor(248, 250, 252);
            $pdf->SetTextColor(15, 23, 42);
            $pdf->SetFont('helvetica', 'B', 9.6);
            $pdf->Cell($usableW, 6.4, starfi_instructivo_pdf_txt('  ' . $secTitle), 'LRB', 1, 'L', true);
            $pdf->Ln(1.8);

            $bullets = is_array($sec['bullets'] ?? null) ? $sec['bullets'] : [];
            foreach ($bullets as $idxB => $bText) {
                if ($pdf->GetY() > 255.0) {
                    $pdf->AddPage();
                }
                $numLbl = ($idxB + 1) . '.';
                $startY = $pdf->GetY();
                $pdf->SetFont('helvetica', 'B', 8.6);
                $pdf->SetTextColor(232, 91, 20);
                $pdf->SetXY(14.5, $startY);
                $pdf->Cell(6.0, 4.6, starfi_instructivo_pdf_txt($numLbl), 0, 0, 'L');

                $pdf->SetFont('helvetica', '', 8.6);
                $pdf->SetTextColor(30, 41, 59);
                $pdf->SetXY(20.5, $startY);
                $pdf->MultiCell($usableW - 8.5, 4.6, starfi_instructivo_pdf_txt((string)$bText), 0, 'L');
                $pdf->Ln(1.4);
            }

            $pdf->Ln(2.4);
        }

        return (string)$pdf->Output('S');
    }

    /**
     * Asegura que el archivo PDF estático oficial exista en `docs/guias/<filename>` y devuelve su ruta absoluta.
     */
    public static function ensureStaticPdfFile(string $modulo, string $edicion = 'sede', bool $forceRebuild = false): ?string
    {
        $spec = self::getGuideSpec($modulo, $edicion);
        if (!$spec) {
            return null;
        }
        $rootDir = realpath(__DIR__ . '/../../') ?: (__DIR__ . '/../../');
        $guiasDir = $rootDir . '/docs/guias';
        if (!is_dir($guiasDir)) {
            @mkdir($guiasDir, 0755, true);
        }
        $targetAbs = $guiasDir . '/' . basename((string)$spec['filename']);
        if ($forceRebuild || !is_file($targetAbs) || filesize($targetAbs) < 800) {
            $bin = self::buildGuidePdfBinary($spec);
            @file_put_contents($targetAbs, $bin);
        }
        return is_file($targetAbs) ? (realpath($targetAbs) ?: $targetAbs) : null;
    }

    /**
     * Renderiza la versión HTML imprimible y responsiva 100% Offline LAN (0 CDNs, fuente local GothamMedium.ttf
     * y logos Non-Interlaced `logo_starfi_pdf.png` + `isologo_ni.png`).
     */
    public static function renderOfflineHtmlGuide(array $spec, string $pdfInlineUrl, string $pdfDownloadUrl): string
    {
        $h = static function ($v): string {
            return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        };

        $title     = $h($spec['title'] ?? 'Guía Operativa STARFI CRM');
        $category  = $h($spec['category'] ?? 'INSTRUCTIVO OPERATIVO OFICIAL');
        $edition   = $h($spec['edition_lbl'] ?? 'SEDE');
        $code      = $h($spec['code'] ?? 'GUI-CRM-2026');
        $summary   = $h($spec['summary'] ?? '');
        $inlineU   = $h($pdfInlineUrl);
        $downloadU = $h($pdfDownloadUrl);

        $sectionsHtml = '';
        $sections = is_array($spec['sections'] ?? null) ? $spec['sections'] : [];
        foreach ($sections as $sec) {
            $bBadge = $h($sec['badge'] ?? '');
            $bTitle = $h($sec['title'] ?? '');
            $itemsLi = '';
            foreach (($sec['bullets'] ?? []) as $idx => $bTxt) {
                $num = intval($idx) + 1;
                $itemsLi .= '<li class="step-bullet"><span class="step-num">' . $num . '</span><div>' . $h($bTxt) . '</div></li>';
            }
            $sectionsHtml .= '
            <section class="guide-section">
                <div class="guide-sec-badge">' . $bBadge . '</div>
                <h2 class="guide-sec-title">' . $bTitle . '</h2>
                <ul class="step-list">' . $itemsLi . '</ul>
            </section>';
        }

        return '<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>' . $title . ' | STARFI CRM</title>
    <link rel="icon" href="docs/identidad_visual/logos/isologo.ico" type="image/x-icon">
    <style>
        @font-face {
            font-family: "Gotham";
            src: url("assets/fonts/GothamMedium.ttf") format("truetype");
            font-weight: 400 700;
            font-style: normal;
            font-display: swap;
        }
        * { box-sizing: border-box; }
        body {
            font-family: "Gotham", "Segoe UI", Arial, sans-serif;
            margin: 0;
            padding: 0;
            background-color: #f1f5f9;
            color: #1e293b;
            line-height: 1.55;
        }
        .toolbar-offline {
            position: sticky;
            top: 0;
            z-index: 20;
            background: #0f172a;
            color: #ffffff;
            padding: 10px 18px;
            border-bottom: 3px solid #E85B14;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
        }
        .toolbar-offline .brand-pill {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-size: 13px;
            font-weight: 700;
        }
        .toolbar-offline .actions {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
        }
        .btn-tool {
            display: inline-block;
            text-decoration: none;
            font-size: 12.5px;
            font-weight: 700;
            padding: 7px 14px;
            border-radius: 999px;
            border: 1px solid rgba(255,255,255,0.25);
            color: #ffffff;
            background: rgba(255,255,255,0.08);
            cursor: pointer;
        }
        .btn-tool.primary {
            background: #E85B14;
            border-color: #E85B14;
            color: #ffffff;
        }
        .page-sheet {
            max-width: 920px;
            margin: 22px auto;
            background: #ffffff;
            border-radius: 16px;
            border: 1px solid #cbd5e1;
            box-shadow: 0 10px 28px rgba(15, 23, 42, 0.08);
            padding: 28px 30px;
        }
        .doc-header {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: flex-start;
            gap: 16px;
            padding-bottom: 16px;
            border-bottom: 2px solid #e2e8f0;
        }
        .doc-logo {
            max-height: 44px;
            width: auto;
            display: block;
            margin-bottom: 8px;
        }
        .doc-cat {
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 0.05em;
            color: #E85B14;
            text-transform: uppercase;
        }
        .doc-title {
            font-size: clamp(18px, 2.5vw, 23px);
            font-weight: 800;
            color: #0f172a;
            margin: 4px 0 0 0;
        }
        .doc-meta-box {
            background: #f8fafc;
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            padding: 10px 14px;
            font-size: 12px;
            text-align: right;
            min-width: 220px;
        }
        .doc-summary {
            margin: 18px 0 22px 0;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-left: 4px solid #E85B14;
            border-radius: 10px;
            padding: 13px 16px;
            font-size: 13.5px;
            color: #334155;
        }
        .guide-section {
            margin-bottom: 20px;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            overflow: hidden;
            background: #ffffff;
        }
        .guide-sec-badge {
            background: #0f172a;
            color: #fdba74;
            font-size: 11px;
            font-weight: 700;
            padding: 7px 14px;
            letter-spacing: 0.04em;
        }
        .guide-sec-title {
            margin: 0;
            padding: 10px 14px;
            font-size: 15px;
            background: #f8fafc;
            border-bottom: 1px solid #e2e8f0;
            color: #0f172a;
        }
        .step-list {
            list-style: none;
            margin: 0;
            padding: 12px 14px;
        }
        .step-bullet {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            padding: 7px 0;
            border-bottom: 1px dashed #e2e8f0;
            font-size: 13.2px;
        }
        .step-bullet:last-child { border-bottom: 0; }
        .step-num {
            width: 23px;
            height: 23px;
            border-radius: 50%;
            background: rgba(232, 91, 20, 0.14);
            color: #c2410c;
            font-weight: 800;
            font-size: 12px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            margin-top: 1px;
        }
        .doc-footer {
            margin-top: 24px;
            padding-top: 12px;
            border-top: 1px solid #e2e8f0;
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            font-size: 11.5px;
            color: #64748b;
        }
        .seal-wrap {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            font-weight: 700;
            color: #37414A;
        }
        .seal-wrap img {
            height: 24px;
            width: auto;
        }
        @media (max-width: 767.98px) {
            .page-sheet {
                margin: 10px;
                padding: 16px 14px;
            }
            .doc-meta-box {
                width: 100%;
                text-align: left;
            }
            .toolbar-offline .actions {
                width: 100%;
            }
            .btn-tool {
                flex: 1 1 auto;
                text-align: center;
            }
        }
        @media print {
            body { background: #ffffff; }
            .toolbar-offline { display: none !important; }
            .page-sheet {
                margin: 0;
                box-shadow: none;
                border: 0;
                padding: 0;
                max-width: 100%;
            }
        }
    </style>
</head>
<body>
    <div class="toolbar-offline">
        <div class="brand-pill">
            <img src="docs/identidad_visual/logos/isologo_ni.png" alt="Starfi" style="height: 26px; width: auto; background:#ffffff; padding:3px; border-radius:8px;">
            <span>Centro Contextual de Guías Operativas · 100% Offline LAN</span>
        </div>
        <div class="actions">
            <button type="button" class="btn-tool" onclick="window.print()">Imprimir Guía</button>
            <a href="' . $inlineU . '" class="btn-tool">Ver Formato PDF</a>
            <a href="' . $downloadU . '" class="btn-tool primary">Descargar PDF (1 Clic)</a>
        </div>
    </div>

    <main class="page-sheet">
        <header class="doc-header">
            <div>
                <img src="docs/identidad_visual/logos/logo_starfi_pdf.png" alt="STARFI CRM" class="doc-logo">
                <div class="doc-cat">' . $category . '</div>
                <h1 class="doc-title">' . $title . '</h1>
            </div>
            <div class="doc-meta-box">
                <div><strong>Código:</strong> ' . $code . '</div>
                <div><strong>Perfil:</strong> <span style="color:#E85B14; font-weight:700;">' . $edition . '</span></div>
                <div><strong>Disponibilidad:</strong> 100% Local / Offline LAN</div>
            </div>
        </header>

        <div class="doc-summary">' . $summary . '</div>

        ' . $sectionsHtml . '

        <footer class="doc-footer">
            <span>STARFI CRM · Instructivo Operativo Sincronizado (CRM-01 a CRM-04)</span>
            <span class="seal-wrap">
                <span>Generado por Starfi</span>
                <img src="docs/identidad_visual/logos/isologo_ni.png" alt="Generado por Starfi">
            </span>
        </footer>
    </main>
</body>
</html>';
    }
}
