<?php
// imprimir_orden_waba.php
// Motor Oficial de Emisión PDF Binaria (FPDF 1.85) y Vista Imprimible de Órdenes WABA — STARFI CRM (QA-STD-GLOBAL-2.1)
// 100% mysqli_prepare(), identidad corporativa del cliente (superior izquierda) y sello institucional
// "Generado por Starfi" + isologo_ni.png (inferior derecha). Cero exposición de costos base Meta o márgenes internos.

@ini_set('display_errors', '0');
date_default_timezone_set('America/Caracas');

require_once __DIR__ . '/includes/libs/pdf/fpdf.php';
require_once __DIR__ . '/core/crm_sprint2_helper.php';
require_once __DIR__ . '/core/audit.php';
require_once __DIR__ . '/core/services/WabaBillingGuardService.php';

if (!function_exists('starfi_pdf_txt')) {
    /**
     * Convierte texto UTF-8 a codificación compatible con FPDF (ISO-8859-1 / WinAnsi),
     * preservando el símbolo Euro (€) mediante chr(128).
     */
    function starfi_pdf_txt($utf8): string {
        $str = (string)$utf8;
        if ($str === '') {
            return '';
        }
        $replacements = [
            '€' => '__STARFI_EURO__',
            '—' => '-',
            '–' => '-',
            '•' => '-',
            '“' => '"',
            '”' => '"',
            '‘' => "'",
            '’' => "'",
            '…' => '...',
        ];
        $prepared = strtr($str, $replacements);
        $converted = @iconv('UTF-8', 'ISO-8859-1//TRANSLIT//IGNORE', $prepared);
        if ($converted === false) {
            $converted = utf8_decode($prepared);
        }
        return str_replace('__STARFI_EURO__', chr(128), $converted);
    }
}

if (!function_exists('starfi_pdf_ellipsis')) {
    /**
     * Trunca texto largo de forma limpia respetando límites de palabra y añadiendo '...' cuando supera $maxChars.
     */
    function starfi_pdf_ellipsis($text, int $maxChars = 50): string {
        $str = trim((string)$text);
        if ($str === '' || mb_strlen($str, 'UTF-8') <= $maxChars) {
            return $str;
        }
        $cut = mb_substr($str, 0, max(1, $maxChars - 3), 'UTF-8');
        $lastSpace = mb_strrpos($cut, ' ', 0, 'UTF-8');
        if ($lastSpace !== false && $lastSpace > intval($maxChars * 0.6)) {
            $cut = mb_substr($cut, 0, $lastSpace, 'UTF-8');
        }
        return rtrim($cut, " \t\n\r\0\x0B.,;:-/") . '...';
    }
}

if (!function_exists('starfi_resolve_pdf_embeddable_image')) {
    /**
     * Valida que una ruta de imagen exista bajo la raíz del proyecto y sea PNG/JPEG integrable en FPDF
     * (convirtiendo WEBP temporalmente a JPEG si GD lo soporta).
     */
    function starfi_resolve_pdf_embeddable_image(string $absPath, array &$tempFilesCollector): array {
        if ($absPath === '' || !is_file($absPath) || !is_readable($absPath)) {
            return ['path' => '', 'type' => ''];
        }
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = strtolower(trim((string)@$finfo->file($absPath)));

        if ($mime === 'image/png') {
            $hdr = (string)@file_get_contents($absPath, false, null, 0, 32);
            if (strlen($hdr) < 29 || substr($hdr, 0, 8) !== "\x89PNG\r\n\x1a\n") {
                return ['path' => '', 'type' => ''];
            }
            $bitDepth  = ord($hdr[24]);
            $colorType = ord($hdr[25]);
            $interlace = ord($hdr[28]);
            // FPDF 1.85 soporta nativamente PNG <= 8-bit, no entrelazado y sin canal alfa complejo (tipos 0, 2, 3)
            if ($bitDepth <= 8 && $interlace === 0 && in_array($colorType, [0, 2, 3], true)) {
                return ['path' => $absPath, 'type' => 'PNG'];
            }
            // Normalizar vía GD cualquier PNG entrelazado (Adam7), de 16 bits o con canal alfa RGBA/Grayscale+Alpha
            if (function_exists('imagecreatefrompng') && function_exists('imagepng')) {
                $im = @imagecreatefrompng($absPath);
                if ($im) {
                    $srcW = max(1, imagesx($im));
                    $srcH = max(1, imagesy($im));
                    $maxDim = 900;
                    if ($srcW > $maxDim || $srcH > $maxDim) {
                        $scale = min($maxDim / $srcW, $maxDim / $srcH);
                        $w = max(1, (int)round($srcW * $scale));
                        $h = max(1, (int)round($srcH * $scale));
                    } else {
                        $w = $srcW;
                        $h = $srcH;
                    }
                    $canvas = imagecreatetruecolor($w, $h);
                    $white = imagecolorallocate($canvas, 255, 255, 255);
                    imagefilledrectangle($canvas, 0, 0, $w, $h, $white);
                    imagealphablending($canvas, true);
                    imagecopyresampled($canvas, $im, 0, 0, 0, 0, $w, $h, $srcW, $srcH);
                    @imageinterlace($canvas, PHP_VERSION_ID >= 80000 ? false : 0);
                    $tmpPng = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'starfi_waba_png_' . bin2hex(random_bytes(6)) . '.png';
                    if (@imagepng($canvas, $tmpPng, 6)) {
                        imagedestroy($im);
                        imagedestroy($canvas);
                        $tempFilesCollector[] = $tmpPng;
                        return ['path' => $tmpPng, 'type' => 'PNG'];
                    }
                    imagedestroy($im);
                    imagedestroy($canvas);
                }
            }
            return ['path' => '', 'type' => ''];
        }
        if ($mime === 'image/jpeg' || $mime === 'image/jpg') {
            $imgInfo = @getimagesize($absPath);
            // Convertir JPEG CMYK (channels === 4) a RGB estándar para evitar error FPDF
            if (is_array($imgInfo) && intval($imgInfo['channels'] ?? 3) === 4 && function_exists('imagecreatefromjpeg') && function_exists('imagejpeg')) {
                $imJ = @imagecreatefromjpeg($absPath);
                if ($imJ) {
                    $w = max(1, imagesx($imJ));
                    $h = max(1, imagesy($imJ));
                    $canvas = imagecreatetruecolor($w, $h);
                    imagecopy($canvas, $imJ, 0, 0, 0, 0, $w, $h);
                    @imageinterlace($canvas, PHP_VERSION_ID >= 80000 ? false : 0);
                    $tmpJpg = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'starfi_waba_cmyk_' . bin2hex(random_bytes(6)) . '.jpg';
                    if (@imagejpeg($canvas, $tmpJpg, 92)) {
                        imagedestroy($imJ);
                        imagedestroy($canvas);
                        $tempFilesCollector[] = $tmpJpg;
                        return ['path' => $tmpJpg, 'type' => 'JPG'];
                    }
                    imagedestroy($imJ);
                    imagedestroy($canvas);
                }
                return ['path' => '', 'type' => ''];
            }
            return ['path' => $absPath, 'type' => 'JPG'];
        }
        if ($mime === 'image/webp' && function_exists('imagecreatefromwebp') && function_exists('imagejpeg')) {
            $im = @imagecreatefromwebp($absPath);
            if ($im) {
                $w = imagesx($im);
                $h = imagesy($im);
                $canvas = imagecreatetruecolor(max(1, $w), max(1, $h));
                $white = imagecolorallocate($canvas, 255, 255, 255);
                imagefilledrectangle($canvas, 0, 0, max(1, $w), max(1, $h), $white);
                imagecopy($canvas, $im, 0, 0, 0, 0, $w, $h);
                $tmpJpg = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'starfi_waba_img_' . bin2hex(random_bytes(6)) . '.jpg';
                if (@imagejpeg($canvas, $tmpJpg, 90)) {
                    imagedestroy($im);
                    imagedestroy($canvas);
                    $tempFilesCollector[] = $tmpJpg;
                    return ['path' => $tmpJpg, 'type' => 'JPG'];
                }
                imagedestroy($im);
                imagedestroy($canvas);
            }
        }
        return ['path' => '', 'type' => ''];
    }
}

if (!class_exists('StarfiOrdenWabaPDF')) {
    class StarfiOrdenWabaPDF extends FPDF {
        public $clientLogoPath = '';
        public $clientLogoType = '';
        public $clientCommercialName = '';
        public $clientLegalName = '';
        public $clientRif = '';
        public $clientAddress = '';
        public $sedeLabel = '';
        public $docTitle = '';
        public $docCode = '';
        public $fechaEmisionLabel = 'Emisión';
        public $fechaEmision = '';
        public $fechaSecundariaLabel = 'Vence';
        public $fechaVencimiento = '';
        public $estadoTexto = '';
        public $estadoRgb = [214, 158, 46];
        public $footerNote = '';
        public $sealLogoPath = '';

        public function Header() {
            $leftX = 12;
            $topY  = 10;
            $infoStartY = $topY;

            // Encabezado Superior Izquierdo: Logo corporativo del cliente acotado a maxW = 65 mm x maxH = 16 mm
            $logoRenderedOk = false;
            if ($this->clientLogoPath !== '' && is_file($this->clientLogoPath)) {
                try {
                    $szLogo = @getimagesize($this->clientLogoPath);
                    $lwPx = (is_array($szLogo) && !empty($szLogo[0])) ? (float)$szLogo[0] : 160.0;
                    $lhPx = (is_array($szLogo) && !empty($szLogo[1])) ? (float)$szLogo[1] : 48.0;
                    $fitLogo = starfi_fit_pdf_box($lwPx, $lhPx, 65.0, 16.0);
                    $this->Image($this->clientLogoPath, 12, 10, $fitLogo['w'], $fitLogo['h'], $this->clientLogoType);
                    $infoStartY = max(21.5, 10.0 + $fitLogo['h'] + 2.0);
                    $logoRenderedOk = true;
                } catch (Throwable $eLogo) {
                    $logoRenderedOk = false;
                }
            }
            if (!$logoRenderedOk) {
                $badgeTxt = starfi_pdf_txt(mb_substr($this->clientCommercialName ?: 'EMPRESA CLIENTE', 0, 38, 'UTF-8'));
                $this->SetFont('helvetica', 'B', 10);
                $this->SetFillColor(30, 41, 59);
                $this->SetDrawColor(232, 91, 20);
                $this->SetLineWidth(0.6);
                $badgeW = min(98, max(48, $this->GetStringWidth($badgeTxt) + 12));
                $this->Rect(12, 10, $badgeW, 10, 'F');
                $this->SetFillColor(232, 91, 20);
                $this->Rect(12, 10, 2.2, 10, 'F');
                $this->SetXY(16, 12);
                $this->SetTextColor(255, 255, 255);
                $this->Cell($badgeW - 6, 6, $badgeTxt, 0, 1, 'L');
                $infoStartY = 22;
            }

            // Razón social, RIF y Sede debajo del logo del cliente
            $this->SetXY($leftX, $infoStartY);
            $this->SetFont('helvetica', 'B', 9.2);
            $this->SetTextColor(30, 41, 59);
            $this->Cell(102, 4.5, starfi_pdf_txt(mb_substr($this->clientLegalName, 0, 56, 'UTF-8')), 0, 1, 'L');

            $this->SetX($leftX);
            $this->SetFont('helvetica', '', 8.2);
            $this->SetTextColor(71, 85, 105);
            $this->Cell(102, 4.2, starfi_pdf_txt('RIF / ID Fiscal: ' . $this->clientRif . '  |  Sede: ' . $this->sedeLabel), 0, 1, 'L');

            if ($this->clientAddress !== '') {
                $this->SetX($leftX);
                $this->SetFont('helvetica', '', 7.6);
                $this->Cell(102, 3.8, starfi_pdf_txt(mb_substr($this->clientAddress, 0, 72, 'UTF-8')), 0, 1, 'L');
            }

            $leftEndY = $this->GetY();

            // Encabezado Superior Derecho: Insignia del Documento (RECIBO DE PAGO / AVISO DE COBRO)
            $rightBoxW = 78;
            $rightBoxX = $this->GetPageWidth() - 12 - $rightBoxW;
            $this->SetFillColor(248, 250, 252);
            $this->SetDrawColor(203, 213, 225);
            $this->SetLineWidth(0.25);
            $this->Rect($rightBoxX, 10, $rightBoxW, 27, 'DF');

            $this->SetXY($rightBoxX + 3, 11.5);
            $this->SetFont('helvetica', 'B', 11.5);
            $this->SetTextColor(26, 54, 93);
            $this->Cell($rightBoxW - 6, 5.5, starfi_pdf_txt(strtoupper($this->docTitle)), 0, 1, 'R');

            $this->SetX($rightBoxX + 3);
            $this->SetFont('helvetica', 'B', 9);
            $this->SetTextColor(55, 65, 74);
            $this->Cell($rightBoxW - 6, 4.5, starfi_pdf_txt('Nro. Documento: ' . $this->docCode), 0, 1, 'R');

            $this->SetX($rightBoxX + 3);
            $this->SetFont('helvetica', '', 8);
            $this->SetTextColor(71, 85, 105);
            $lblEmi = trim((string)$this->fechaEmisionLabel) !== '' ? $this->fechaEmisionLabel : 'Emisión';
            $lblSec = trim((string)$this->fechaSecundariaLabel) !== '' ? $this->fechaSecundariaLabel : 'Vence';
            $this->Cell($rightBoxW - 6, 4, starfi_pdf_txt($lblEmi . ': ' . $this->fechaEmision . '  |  ' . $lblSec . ': ' . $this->fechaVencimiento), 0, 1, 'R');

            $this->SetX($rightBoxX + 3);
            $this->SetFont('helvetica', 'B', 8.2);
            $this->SetTextColor($this->estadoRgb[0], $this->estadoRgb[1], $this->estadoRgb[2]);
            $this->Cell($rightBoxW - 6, 4.5, starfi_pdf_txt('Estado: ' . $this->estadoTexto), 0, 1, 'R');

            $dividerY = max($leftEndY + 2.5, 40.0);
            $this->SetDrawColor(226, 232, 240);
            $this->SetLineWidth(0.35);
            $this->Line(12, $dividerY, $this->GetPageWidth() - 12, $dividerY);
            $this->SetY($dividerY + 4);
        }

        public function Footer() {
            $pageW = $this->GetPageWidth();
            $pageH = $this->GetPageHeight();
            $lineY = $pageH - 18.5;

            $this->SetDrawColor(226, 232, 240);
            $this->SetLineWidth(0.25);
            $this->Line(12, $lineY, $pageW - 12, $lineY);

            // Nota legal a la izquierda
            $this->SetXY(12, $pageH - 14.5);
            $this->SetFont('helvetica', '', 7.6);
            $this->SetTextColor(100, 116, 139);
            $this->Cell(92, 5, starfi_pdf_txt($this->footerNote), 0, 0, 'L');

            // Numeración central
            $this->SetXY(104, $pageH - 14.5);
            $this->SetFont('helvetica', '', 7.6);
            $this->Cell(34, 5, starfi_pdf_txt('Página ' . $this->PageNo() . ' de {nb}'), 0, 0, 'C');

            // Sello institucional oficial en esquina inferior derecha: "Generado por Starfi" + isologo_ni.png
            $sealX = $this->GetPageWidth() - 25;
            $sealY = $this->GetPageHeight() - 16;
            $sealTxt = starfi_pdf_txt('Generado por Starfi');

            $this->SetFont('helvetica', 'B', 8.2);
            $this->SetTextColor(55, 65, 74);
            $sealTxtWidth = $this->GetStringWidth($sealTxt);
            $this->SetXY($sealX - $sealTxtWidth - 2.5, $sealY + 3.0);
            $this->Cell($sealTxtWidth, 5, $sealTxt, 0, 0, 'R');

            if ($this->sealLogoPath !== '' && is_file($this->sealLogoPath)) {
                try {
                    $this->Image($this->sealLogoPath, $sealX, $sealY, 11);
                } catch (Throwable $eSeal) {
                    // Continuar sin interrumpir documento si el sello presenta formato incompatible
                }
            }
        }
    }
}

if (!function_exists('starfi_prepare_waba_order_view_model')) {
    /**
     * Consolida y normaliza todos los datos comerciales, fiscales y de líneas de cobro
     * ocultando el costo base Meta y el margen administrativo (integrados en el precio unitario final).
     */
    function starfi_prepare_waba_order_view_model(array $o, array $sede, array $emp_base, array $perfil_emp, array $detalles, ?array $sedeBillingCfg = null): array {
        $id_orden             = intval($o['id'] ?? 0);
        $id_sede_orden        = intval($o['id_sede'] ?? 0);
        $mensajes_totales_ord = intval($o['mensajes_totales'] ?? ($o['total_mensajes'] ?? 0));
        $costo_meta_ord       = floatval($o['costo_meta'] ?? ($o['costo_meta_usd'] ?? 0));
        $monto_total_ord      = floatval($o['monto_total'] ?? ($o['monto_total_usd'] ?? 0));
        $margen_ord           = isset($o['margen_ganancia']) ? floatval($o['margen_ganancia']) : max(0.0, $monto_total_ord - $costo_meta_ord);
        $notas_pago_ord       = (string)($o['notas_pago'] ?? ($o['observaciones_pago'] ?? ''));
        $comprobante_rel      = trim((string)($o['comprobante_ruta'] ?? ($o['comprobante_path'] ?? '')));

        $detalles_validos = [];
        $margen_total = 0.0;
        $costo_meta_total = 0.0;
        $tot_ent = 0;
        $tot_gra = 0;
        $tot_pag = 0;

        foreach ($detalles as $d) {
            $cBaseD = isset($d['costo_base']) ? floatval($d['costo_base']) : floatval($d['subtotal_usd'] ?? 0);
            $d['_costo_base'] = $cBaseD;
            if (strtoupper(trim((string)($d['categoria'] ?? ''))) === 'ADMIN') {
                $margen_total += $cBaseD;
            } else {
                $costo_meta_total += $cBaseD;
                $detalles_validos[] = $d;
                $tot_ent += intval($d['volumen'] ?? 0);
                $tot_gra += intval($d['mensajes_gratuitos'] ?? 0);
                $tot_pag += intval($d['mensajes_pagados'] ?? 0);
            }
        }

        if ($margen_total <= 0 && $margen_ord > 0) {
            $margen_total = $margen_ord;
        }
        if ($costo_meta_total <= 0 && $costo_meta_ord > 0) {
            $costo_meta_total = $costo_meta_ord;
        }

        $totalRound      = round(max(0.0, $monto_total_ord), 2);
        $detPlusMargen   = $costo_meta_total + $margen_total;
        $hasDivergentPdf = ($totalRound > 0 && abs($detPlusMargen - $totalRound) > 0.05);
        if ($hasDivergentPdf && function_exists('starfi_log_exception')) {
            starfi_log_exception('waba_ordenes', 'Divergencia > $0.05 entre cabecera monto_total y detalles WABA (PDF); aplicando reescalado proporcional', [
                'id_orden'        => $id_orden,
                'id_sede'         => $id_sede_orden,
                'monto_total'     => $totalRound,
                'det_plus_margen' => round($detPlusMargen, 4),
            ]);
        }
        $targetNumerator = $hasDivergentPdf ? $totalRound : $detPlusMargen;
        $factor          = ($costo_meta_total > 0) ? ($targetNumerator / $costo_meta_total) : 1.0;
        $subtotal   = $totalRound;
        $impuesto   = 0.0;
        $total      = $totalRound;

        $items_pagados   = [];
        $items_gratuitos = [];
        $sumItemsPagados = 0.0;

        if (!empty($detalles_validos)) {
            $is_first = true;
            foreach ($detalles_validos as $d) {
                $costo_final_item = floatval($d['_costo_base']) * $factor;
                if ($costo_meta_total == 0 && $is_first) {
                    $costo_final_item = $totalRound;
                }
                $is_first = false;

                $vol_item  = intval($d['volumen'] ?? 0);
                $grat_item = intval($d['mensajes_gratuitos'] ?? 0);
                $pagados   = intval($d['mensajes_pagados'] ?? 0);
                if ($pagados <= 0 && $vol_item > 0 && $grat_item === 0) {
                    $pagados = $vol_item;
                }

                $nomConcepto = trim((string)($d['nombre_plantilla'] ?? 'Servicio de Mensajería WhatsApp API'));
                $catConcepto = strtoupper(trim((string)($d['categoria'] ?? 'MARKETING')));
                $subRounded  = round($costo_final_item, 2);

                if ($pagados > 0 || $subRounded > 0) {
                    // [QA-BUG-WABA4-03] Cantidad facturable real sin duplicar mensajes gratuitos reportados en Tabla B
                    if ($pagados > 0) {
                        $cantFacturable = $pagados;
                    } elseif ($vol_item > $grat_item) {
                        $cantFacturable = $vol_item - $grat_item;
                    } else {
                        $cantFacturable = 0;
                    }
                    $divUnit = ($cantFacturable > 0) ? $cantFacturable : 1;
                    $sumItemsPagados = round($sumItemsPagados + $subRounded, 2);

                    $items_pagados[] = [
                        'concepto'    => $nomConcepto,
                        'categoria'   => $catConcepto,
                        'volumen'     => $cantFacturable,
                        'gratuitos'   => 0,
                        'pagados'     => $cantFacturable,
                        'precio_unit' => round($subRounded / $divUnit, 4),
                        'total_usd'   => $subRounded,
                    ];
                }

                if ($grat_item > 0) {
                    $items_gratuitos[] = [
                        'concepto'    => $nomConcepto . ' (Ventana Gratuita 24h / Servicio)',
                        'categoria'   => $catConcepto,
                        'volumen'     => $grat_item,
                        'gratuitos'   => $grat_item,
                        'pagados'     => 0,
                        'precio_unit' => 0.0,
                        'total_usd'   => 0.0,
                    ];
                }
            }
        }

        // [QA-BUG-WABA4-01] Reconciliación exacta al centavo sobre el último renglón facturable con total_usd > 0
        if (!empty($items_pagados) && $totalRound > 0) {
            $diffCent = round($totalRound - $sumItemsPagados, 2);
            if (abs($diffCent) >= 0.01 && abs($diffCent) <= 0.05) {
                $targetIdx = -1;
                for ($idx = count($items_pagados) - 1; $idx >= 0; $idx--) {
                    if (floatval($items_pagados[$idx]['total_usd']) > 0 && (floatval($items_pagados[$idx]['total_usd']) + $diffCent) >= 0.0) {
                        $targetIdx = $idx;
                        break;
                    }
                }
                if ($targetIdx >= 0) {
                    $adjSub  = round(floatval($items_pagados[$targetIdx]['total_usd']) + $diffCent, 2);
                    $divLast = max(1, intval($items_pagados[$targetIdx]['pagados']));
                    $items_pagados[$targetIdx]['total_usd']   = $adjSub;
                    $items_pagados[$targetIdx]['precio_unit'] = round($adjSub / $divLast, 4);
                }
            }
        }

        if (empty($items_pagados) && ($totalRound > 0 || empty($items_gratuitos))) {
            $cantConsolidado = empty($items_gratuitos) ? $mensajes_totales_ord : 0;
            $divConsolidado  = $cantConsolidado > 0 ? $cantConsolidado : 1;
            $items_pagados[] = [
                'concepto'    => 'Servicios de Mensajería Consolidada WhatsApp API',
                'categoria'   => 'CONSOLIDADO',
                'volumen'     => $cantConsolidado,
                'gratuitos'   => 0,
                'pagados'     => $cantConsolidado,
                'precio_unit' => round($subtotal / $divConsolidado, 4),
                'total_usd'   => $subtotal,
            ];
        }

        $diasGraciaCfg = isset($sedeBillingCfg['dias_gracia']) ? max(0, intval($sedeBillingCfg['dias_gracia'])) : 5;
        $diasAvisoCfg  = isset($sedeBillingCfg['dias_aviso_previo']) ? max(1, intval($sedeBillingCfg['dias_aviso_previo'])) : 2;
        $fecha_emision_raw = $o['fecha_emision'] ?? ($o['created_at'] ?? date('Y-m-d'));
        $fecha_emision     = date('Y-m-d', strtotime((string)$fecha_emision_raw));
        $fecha_vencimiento = (!empty($o['fecha_vencimiento']) && strtotime((string)$o['fecha_vencimiento']))
            ? date('Y-m-d', strtotime((string)$o['fecha_vencimiento']))
            : date('Y-m-d', strtotime($fecha_emision . ' + ' . $diasGraciaCfg . ' days'));
        $codigo_documento  = !empty($o['codigo_orden'])
            ? (string)$o['codigo_orden']
            : ('NC-' . date('Y', strtotime($fecha_emision)) . '-' . str_pad((string)$id_orden, 4, '0', STR_PAD_LEFT));

        $cliente_nombre_comercial = trim((string)(
            $perfil_emp['nombre_comercial']
            ?? ($perfil_emp['razon_social'] ?? ($sede['nombre_sede'] ?? ($emp_base['nombre_comercial'] ?? 'Empresa Cliente')))
        ));
        $cliente_razon_social = trim((string)(
            $perfil_emp['razon_social']
            ?? ($sede['razon_social'] ?? ($sede['nombre_sede'] ?? ($emp_base['razon_social'] ?? $cliente_nombre_comercial)))
        ));
        $cliente_rif_raw = trim((string)($perfil_emp['rif'] ?? ($sede['rif'] ?? ($sede['rif_sede'] ?? ($emp_base['documento_identidad'] ?? 'N/A')))));
        if (!empty($perfil_emp['letra']) && $cliente_rif_raw !== '' && strpos($cliente_rif_raw, '-') === false) {
            $cliente_rif = trim((string)$perfil_emp['letra']) . '-' . $cliente_rif_raw;
        } else {
            $cliente_rif = $cliente_rif_raw !== '' ? $cliente_rif_raw : 'N/A';
        }
        $cliente_direccion = trim((string)($perfil_emp['direccion_fiscal'] ?? ($perfil_emp['direccion'] ?? ($sede['direccion'] ?? ''))));
        $cliente_correo    = trim((string)($perfil_emp['correo_corporativo'] ?? ($perfil_emp['email'] ?? ($sede['gerente_email'] ?? ($sede['correo_notificaciones'] ?? ($sede['email'] ?? ''))))));

        $root_real = realpath(__DIR__);
        $cliente_logo_rel_raw = trim((string)($perfil_emp['logo_ruta'] ?? ($perfil_emp['logo_url'] ?? ($perfil_emp['logo_empresa'] ?? ''))));
        $cliente_logo_rel_url = '';
        $cliente_logo_abs     = '';

        if ($cliente_logo_rel_raw !== '' && $root_real) {
            $cleanRel = ltrim(str_replace('\\', '/', $cliente_logo_rel_raw), './');
            if (stripos($cleanRel, 'identidad_visual/logos/') === false) {
                $candidates = [
                    $cleanRel,
                    'uploads/empresa/' . basename($cleanRel),
                    'assets/uploads/empresa/' . basename($cleanRel),
                ];
                foreach ($candidates as $candRel) {
                    $candAbs = realpath($root_real . '/' . $candRel);
                    if ($candAbs && strpos($candAbs, $root_real) === 0 && is_file($candAbs)) {
                        $cliente_logo_abs     = $candAbs;
                        $cliente_logo_rel_url = $candRel;
                        break;
                    }
                }
            }
        }

        $seal_rel_url = 'docs/identidad_visual/logos/isologo_ni.png';
        $seal_abs     = realpath(__DIR__ . '/' . $seal_rel_url) ?: '';

        $comprobante_abs    = '';
        $comprobante_es_pdf = false;
        if ($comprobante_rel !== '' && $root_real) {
            $compClean = ltrim(str_replace('\\', '/', $comprobante_rel), './');
            $compFull  = realpath($root_real . '/' . $compClean);
            if ($compFull && strpos($compFull, $root_real) === 0 && is_file($compFull)) {
                $finfoComp = new finfo(FILEINFO_MIME_TYPE);
                $compMime  = strtolower(trim((string)@$finfoComp->file($compFull)));
                if (in_array($compMime, ['image/jpeg', 'image/jpg', 'image/png', 'image/webp'], true)) {
                    $comprobante_abs = $compFull;
                } elseif ($compMime === 'application/pdf') {
                    $comprobante_es_pdf = true;
                }
            }
        }

        $estado_orden = strtoupper(trim((string)($o['estado'] ?? 'PENDIENTE')));
        $titulo_doc   = ($estado_orden === 'PAGADO') ? 'Recibo de Pago' : 'Aviso de Cobro';
        $color_estado = '#d69e2e';
        $estado_rgb   = [214, 158, 46];
        $texto_estado = $estado_orden;

        if ($estado_orden === 'PAGADO') {
            $color_estado = '#16a34a';
            $estado_rgb   = [22, 163, 74];
            $texto_estado = 'PAGADO (VERIFICADO)';
        } elseif ($estado_orden === 'EN_REVISION') {
            $color_estado = '#0284c7';
            $estado_rgb   = [2, 132, 199];
            $texto_estado = 'PAGADA (PEND. REVISIÓN)';
        } elseif ($estado_orden === 'PENDIENTE') {
            $hoyDocYmd = date('Y-m-d');
            if ($fecha_vencimiento < $hoyDocYmd) {
                $color_estado = '#c53030';
                $estado_rgb   = [197, 48, 48];
                $texto_estado = 'PENDIENTE (VENCIDA)';
            } elseif ($fecha_vencimiento <= date('Y-m-d', strtotime($hoyDocYmd . ' + ' . $diasAvisoCfg . ' days'))) {
                $color_estado = '#d97706';
                $estado_rgb   = [217, 119, 6];
                $texto_estado = 'PENDIENTE (POR VENCER)';
            } else {
                $color_estado = '#c53030';
                $estado_rgb   = [197, 48, 48];
                $texto_estado = 'PENDIENTE DE PAGO';
            }
        }

        $nombre_sede_lbl = (string)($sede['nombre_sede'] ?? ('Sede #' . $id_sede_orden));
        $atencion_lbl    = trim((string)($sede['gerente_nombre'] ?? '')) ?: 'Administración';
        $correo_sede_lbl = trim((string)($sede['gerente_email'] ?? ($sede['correo_notificaciones'] ?? ($sede['email'] ?? '')))) ?: ($cliente_correo ?: 'No registrado');

        $totalRound = round($total, 2);
        $abonadoRawVm = isset($o['monto_abonado_usd']) ? floatval($o['monto_abonado_usd']) : 0.0;
        if ($estado_orden === 'PAGADO') {
            $monto_abonado_vm   = $totalRound;
            $saldo_pendiente_vm = 0.00;
        } else {
            $monto_abonado_vm   = round(max(0.0, min($totalRound, $abonadoRawVm)), 2);
            $saldo_pendiente_vm = round(max(0.0, $totalRound - $monto_abonado_vm), 2);
        }
        if ($estado_orden === 'PENDIENTE' && $monto_abonado_vm > 0.009) {
            $texto_estado = 'ABONADA PARCIAL (RESTA $' . number_format($saldo_pendiente_vm, 2) . ')';
        }

        $tot_pag_norm          = ($tot_pag > 0) ? $tot_pag : max(0, $mensajes_totales_ord - $tot_gra);
        $totCombinado          = max($tot_ent, $tot_gra + $tot_pag_norm);
        $mensajes_totales_norm = max($mensajes_totales_ord, $totCombinado);
        $tot_entregados_norm   = ($totCombinado > 0) ? $totCombinado : $mensajes_totales_norm;

        return [
            'id_orden'                 => $id_orden,
            'id_sede_orden'            => $id_sede_orden,
            'codigo_documento'         => $codigo_documento,
            'titulo_doc'               => $titulo_doc,
            'estado_orden'             => $estado_orden,
            'texto_estado'             => $texto_estado,
            'color_estado'             => $color_estado,
            'estado_rgb'               => $estado_rgb,
            'fecha_emision'            => $fecha_emision,
            'fecha_vencimiento'        => $fecha_vencimiento,
            'fecha_desde'              => (string)($o['fecha_desde'] ?? ''),
            'fecha_hasta'              => (string)($o['fecha_hasta'] ?? ''),
            'mensajes_totales_ord'     => $mensajes_totales_norm,
            'tot_entregados'           => $tot_entregados_norm,
            'tot_gratuitos'            => $tot_gra,
            'tot_pagados'              => $tot_pag_norm,
            'items_pagados'            => $items_pagados,
            'items_gratuitos'          => $items_gratuitos,
            'subtotal'                 => $subtotal,
            'impuesto'                 => $impuesto,
            'total'                    => $total,
            'monto_abonado_usd'        => $monto_abonado_vm,
            'saldo_pendiente_usd'      => $saldo_pendiente_vm,
            'metodo_pago'              => trim((string)($o['metodo_pago'] ?? '')),
            'referencia_pago'          => trim((string)($o['referencia_pago'] ?? '')),
            'fecha_pago'               => !empty($o['fecha_pago']) ? date('Y-m-d', strtotime((string)$o['fecha_pago'])) : 'N/A',
            'notas_pago'               => $notas_pago_ord,
            'comprobante_abs'          => $comprobante_abs,
            'comprobante_es_pdf'       => $comprobante_es_pdf,
            'comprobante_rel'          => $comprobante_rel,
            'cliente_nombre_comercial' => $cliente_nombre_comercial,
            'cliente_razon_social'     => $cliente_razon_social,
            'cliente_rif'              => $cliente_rif,
            'cliente_direccion'        => $cliente_direccion,
            'nombre_sede_lbl'          => $nombre_sede_lbl,
            'atencion_lbl'             => $atencion_lbl,
            'correo_sede_lbl'          => $correo_sede_lbl,
            'cliente_logo_abs'         => $cliente_logo_abs,
            'cliente_logo_rel_url'     => $cliente_logo_rel_url,
            'seal_abs'                 => $seal_abs,
            'seal_rel_url'             => $seal_rel_url,
            'footer_note'              => ($estado_orden === 'PAGADO')
                ? 'Pago conciliado y verificado por administración.'
                : 'Documento sujeto a recepción y verificación de fondos.',
        ];
    }
}

if (!function_exists('starfi_create_waba_order_fpdf')) {
    /**
     * Construye y maqueta la instancia FPDF completa lista para Output('I') u Output('S').
     */
    function starfi_create_waba_order_fpdf(array $vm, array &$tempFilesCollector): StarfiOrdenWabaPDF {
        $clientLogoResolved = starfi_resolve_pdf_embeddable_image($vm['cliente_logo_abs'], $tempFilesCollector);
        $compImgResolved    = starfi_resolve_pdf_embeddable_image($vm['comprobante_abs'], $tempFilesCollector);
        $sealImgResolved    = starfi_resolve_pdf_embeddable_image($vm['seal_abs'], $tempFilesCollector);

        $pdf = new StarfiOrdenWabaPDF('P', 'mm', 'A4');
        $pdf->clientLogoPath       = $clientLogoResolved['path'];
        $pdf->clientLogoType       = $clientLogoResolved['type'];
        $pdf->clientCommercialName = $vm['cliente_nombre_comercial'];
        $pdf->clientLegalName      = $vm['cliente_razon_social'];
        $pdf->clientRif            = $vm['cliente_rif'];
        $pdf->clientAddress        = $vm['cliente_direccion'];
        $pdf->sedeLabel            = $vm['nombre_sede_lbl'];
        $pdf->docTitle             = $vm['titulo_doc'];
        $pdf->docCode              = $vm['codigo_documento'];
        $pdf->fechaEmision         = $vm['fecha_emision'];
        $pdf->fechaVencimiento     = $vm['fecha_vencimiento'];
        $pdf->estadoTexto          = $vm['texto_estado'];
        $pdf->estadoRgb            = $vm['estado_rgb'];
        $pdf->footerNote           = $vm['footer_note'];
        $pdf->sealLogoPath         = $sealImgResolved['path'];

        $pdf->AliasNbPages();
        $pdf->SetMargins(12, 12, 12);
        $pdf->SetCreator('STARFI CRM', true);
        $pdf->SetAuthor('STARFI CRM', true);
        // ORDEN CRÍTICO FPDF (CHK-UIX-03): SetTitle() estrictamente ANTES de SetAutoPageBreak()
        $pdf->SetTitle($vm['titulo_doc'] . ' ' . $vm['codigo_documento'], true);
        $pdf->SetAutoPageBreak(true, 22);

        $pdf->AddPage();

        // 1. Bloques informativos en dos columnas (Datos Sede/Cliente vs Periodo Facturado)
        $boxY = $pdf->GetY();
        $colW = 91;
        $boxH = 26;

        $pdf->SetFillColor(248, 250, 252);
        $pdf->SetDrawColor(226, 232, 240);
        $pdf->SetLineWidth(0.25);
        $pdf->Rect(12, $boxY, $colW, $boxH, 'DF');

        $pdf->SetFillColor(235, 248, 255);
        $pdf->SetDrawColor(190, 227, 248);
        $pdf->Rect(12 + $colW + 4, $boxY, $colW, $boxH, 'DF');

        // Columna Izquierda
        $pdf->SetXY(15, $boxY + 2.5);
        $pdf->SetFont('helvetica', 'B', 8.2);
        $pdf->SetTextColor(30, 41, 59);
        $pdf->Cell($colW - 6, 4.5, starfi_pdf_txt('DATOS DE LA SEDE / CLIENTE'), 0, 1, 'L');

        $pdf->SetX(15);
        $pdf->SetFont('helvetica', '', 8);
        $pdf->SetTextColor(51, 65, 85);
        $pdf->Cell($colW - 6, 4.2, starfi_pdf_txt('Sede: ' . mb_substr($vm['nombre_sede_lbl'], 0, 42, 'UTF-8')), 0, 1, 'L');
        $pdf->SetX(15);
        $pdf->Cell($colW - 6, 4.2, starfi_pdf_txt('RIF / ID: ' . $vm['cliente_rif']), 0, 1, 'L');
        $pdf->SetX(15);
        $pdf->Cell($colW - 6, 4.2, starfi_pdf_txt('Atención a: ' . mb_substr($vm['atencion_lbl'], 0, 38, 'UTF-8')), 0, 1, 'L');
        $pdf->SetX(15);
        $pdf->Cell($colW - 6, 4.2, starfi_pdf_txt('Correo: ' . mb_substr($vm['correo_sede_lbl'], 0, 42, 'UTF-8')), 0, 1, 'L');

        // Columna Derecha
        $rightColX = 12 + $colW + 4 + 3;
        $pdf->SetXY($rightColX, $boxY + 2.5);
        $pdf->SetFont('helvetica', 'B', 8.2);
        $pdf->SetTextColor(30, 58, 138);
        $pdf->Cell($colW - 6, 4.5, starfi_pdf_txt('DETALLE DEL PERIODO FACTURADO'), 0, 1, 'L');

        $pdf->SetX($rightColX);
        $pdf->SetFont('helvetica', 'B', 9.2);
        $pdf->SetTextColor(29, 78, 216);
        $pdf->Cell($colW - 6, 5.5, starfi_pdf_txt('Del ' . $vm['fecha_desde'] . ' al ' . $vm['fecha_hasta']), 0, 1, 'L');

        $pdf->SetX($rightColX);
        $pdf->SetFont('helvetica', '', 7.6);
        $pdf->SetTextColor(71, 85, 105);
        $pdf->MultiCell($colW - 6, 3.8, starfi_pdf_txt('Liquidación consolidada por consumo de mensajería y servicios operativos de infraestructura WhatsApp Business API.'), 0, 'L');

        $pdf->SetY($boxY + $boxH + 5);

        // 2. Franja de Estadísticas del Periodo (4 tarjetas)
        $statY = $pdf->GetY();
        $statW = 44.5;
        $statGap = 2.66;
        $statsCards = [
            ['label' => 'Mensajes Totales', 'val' => number_format($vm['mensajes_totales_ord']), 'rgb' => [37, 99, 235]],
            ['label' => 'Entregados',       'val' => number_format($vm['tot_entregados']),       'rgb' => [22, 163, 74]],
            ['label' => 'Gratuitos (24h)',  'val' => number_format($vm['tot_gratuitos']),        'rgb' => [13, 148, 136]],
            ['label' => 'Facturables',      'val' => number_format($vm['tot_pagados']),          'rgb' => [217, 119, 6]],
        ];

        foreach ($statsCards as $idx => $sc) {
            $sx = 12 + ($idx * ($statW + $statGap));
            $pdf->SetFillColor(255, 255, 255);
            $pdf->SetDrawColor(226, 232, 240);
            $pdf->Rect($sx, $statY, $statW, 14, 'DF');

            $pdf->SetXY($sx + 2, $statY + 2);
            $pdf->SetFont('helvetica', 'B', 7.5);
            $pdf->SetTextColor($sc['rgb'][0], $sc['rgb'][1], $sc['rgb'][2]);
            $pdf->Cell($statW - 4, 4, starfi_pdf_txt($sc['label']), 0, 1, 'C');

            $pdf->SetXY($sx + 2, $statY + 6.8);
            $pdf->SetFont('helvetica', 'B', 10.5);
            $pdf->SetTextColor(15, 23, 42);
            $pdf->Cell($statW - 4, 5, starfi_pdf_txt($sc['val']), 0, 0, 'C');
        }

        $pdf->SetY($statY + 18);

        // 3. Tabla de Conceptos Facturables vs Mensajes Gratuitos
        $wDesc = 86;
        $wCat  = 26;
        $wCant = 22;
        $wUnit = 26;
        $wSub  = 26;

        $renderTableHeader = static function (StarfiOrdenWabaPDF $p, string $sectionTitle, array $bgRgb) use ($wDesc, $wCat, $wCant, $wUnit, $wSub): void {
            $p->SetFont('helvetica', 'B', 8.5);
            $p->SetTextColor(55, 65, 74);
            $p->Cell(186, 5.5, starfi_pdf_txt($sectionTitle), 0, 1, 'L');

            $p->SetFillColor($bgRgb[0], $bgRgb[1], $bgRgb[2]);
            $p->SetTextColor(255, 255, 255);
            $p->SetDrawColor($bgRgb[0], $bgRgb[1], $bgRgb[2]);
            $p->SetFont('helvetica', 'B', 8);
            $p->Cell($wDesc, 6.5, starfi_pdf_txt('Concepto / Servicio'), 1, 0, 'L', true);
            $p->Cell($wCat,  6.5, starfi_pdf_txt('Categoría'), 1, 0, 'C', true);
            $p->Cell($wCant, 6.5, starfi_pdf_txt('Cantidad'), 1, 0, 'C', true);
            $p->Cell($wUnit, 6.5, starfi_pdf_txt('Precio Unit.'), 1, 0, 'R', true);
            $p->Cell($wSub,  6.5, starfi_pdf_txt('Total (USD)'), 1, 1, 'R', true);
        };

        $renderTableHeader($pdf, 'A. MENSAJES FACTURABLES (CON CARGO OPERATIVO INTEGRADO)', [55, 65, 74]);
        $pdf->SetFont('helvetica', '', 8);
        $pdf->SetTextColor(30, 41, 59);
        $pdf->SetDrawColor(226, 232, 240);

        if (!empty($vm['items_pagados'])) {
            foreach ($vm['items_pagados'] as $idx => $it) {
                $fill = ($idx % 2 === 1);
                $pdf->SetFillColor(248, 250, 252);
                $pdf->Cell($wDesc, 6.2, starfi_pdf_txt(starfi_pdf_ellipsis($it['concepto'], 50)), 'LRB', 0, 'L', $fill);
                $pdf->Cell($wCat,  6.2, starfi_pdf_txt($it['categoria']), 'RB', 0, 'C', $fill);
                $pdf->Cell($wCant, 6.2, number_format(intval($it['pagados'])), 'RB', 0, 'C', $fill);
                $pdf->Cell($wUnit, 6.2, '$' . number_format(floatval($it['precio_unit']), 4), 'RB', 0, 'R', $fill);
                $pdf->SetFont('helvetica', 'B', 8);
                $pdf->Cell($wSub,  6.2, '$' . number_format(floatval($it['total_usd']), 2), 'RB', 1, 'R', $fill);
                $pdf->SetFont('helvetica', '', 8);
            }
        } else {
            $pdf->Cell(186, 6.2, starfi_pdf_txt('Sin mensajes con cargo en este periodo.'), 'LRB', 1, 'C');
        }

        if (!empty($vm['items_gratuitos'])) {
            $pdf->Ln(3);
            $renderTableHeader($pdf, 'B. MENSAJES GRATUITOS (VENTANA DE ATENCIÓN 24H — SIN CARGO)', [15, 118, 110]);
            $pdf->SetFont('helvetica', '', 8);
            $pdf->SetTextColor(51, 65, 85);
            $pdf->SetDrawColor(226, 232, 240);

            foreach ($vm['items_gratuitos'] as $idx => $it) {
                $fill = ($idx % 2 === 1);
                $pdf->SetFillColor(240, 253, 250);
                $pdf->Cell($wDesc, 6.0, starfi_pdf_txt(starfi_pdf_ellipsis($it['concepto'], 50)), 'LRB', 0, 'L', $fill);
                $pdf->Cell($wCat,  6.0, starfi_pdf_txt($it['categoria']), 'RB', 0, 'C', $fill);
                $pdf->Cell($wCant, 6.0, number_format(intval($it['gratuitos'])), 'RB', 0, 'C', $fill);
                $pdf->Cell($wUnit, 6.0, '$0.0000', 'RB', 0, 'R', $fill);
                $pdf->Cell($wSub,  6.0, '$0.00', 'RB', 1, 'R', $fill);
            }
        }

        // 4. Cuadro de Totales Finales (con desglose de Abonos Parciales Verificados y Saldo Pendiente cuando aplica)
        $pdf->Ln(4);
        $totW = 84;
        $lblW = 50;
        $valW = 34;
        $totX = $pdf->GetPageWidth() - 12 - $totW;
        $abonadoVm = floatval($vm['monto_abonado_usd'] ?? 0);
        $saldoVm   = floatval($vm['saldo_pendiente_usd'] ?? $vm['total']);
        $esAbonoParcial = ($abonadoVm > 0.009 && $vm['estado_orden'] !== 'PAGADO');

        $pdf->SetX($totX);
        $pdf->SetFont('helvetica', '', 8.5);
        $pdf->SetTextColor(71, 85, 105);
        $pdf->SetDrawColor(226, 232, 240);
        $pdf->Cell($lblW, 5.5, starfi_pdf_txt('Subtotal Servicios WABA:'), 'LTB', 0, 'L');
        $pdf->Cell($valW, 5.5, '$' . number_format($vm['subtotal'], 2), 'RTB', 1, 'R');

        $pdf->SetX($totX);
        $pdf->Cell($lblW, 5.5, starfi_pdf_txt('Impuestos Aplicables (0%):'), 'LB', 0, 'L');
        $pdf->Cell($valW, 5.5, '$' . number_format($vm['impuesto'], 2), 'RB', 1, 'R');

        $pdf->SetX($totX);
        $pdf->SetFillColor(237, 242, 247);
        $pdf->SetFont('helvetica', 'B', 9.6);
        $pdf->SetTextColor(15, 23, 42);
        $pdf->Cell($lblW, 7.0, starfi_pdf_txt('TOTAL FINAL (USD):'), 1, 0, 'L', true);
        $pdf->SetTextColor($esAbonoParcial ? 30 : 232, $esAbonoParcial ? 41 : 91, $esAbonoParcial ? 59 : 20);
        $pdf->Cell($valW, 7.0, '$' . number_format($vm['total'], 2) . ' USD', 1, 1, 'R', true);

        if ($esAbonoParcial) {
            $pdf->SetX($totX);
            $pdf->SetFillColor(240, 253, 244);
            $pdf->SetDrawColor(187, 247, 208);
            $pdf->SetFont('helvetica', 'B', 8.5);
            $pdf->SetTextColor(22, 101, 52);
            $pdf->Cell($lblW, 6.0, starfi_pdf_txt('Abonos Verificados:'), 1, 0, 'L', true);
            $pdf->Cell($valW, 6.0, '-$' . number_format($abonadoVm, 2) . ' USD', 1, 1, 'R', true);

            $pdf->SetX($totX);
            $pdf->SetFillColor(255, 247, 237);
            $pdf->SetDrawColor(253, 186, 116);
            $pdf->SetFont('helvetica', 'B', 9.6);
            $pdf->SetTextColor(194, 65, 12);
            $pdf->Cell($lblW, 7.2, starfi_pdf_txt('SALDO PENDIENTE (USD):'), 1, 0, 'L', true);
            $pdf->SetTextColor(232, 91, 20);
            $pdf->Cell($valW, 7.2, '$' . number_format($saldoVm, 2) . ' USD', 1, 1, 'R', true);
        }

        // 5. Bloque de Constancia de Pago / Abono Parcial Verificado / Reporte en Revisión o Instrucciones de Pago
        $pdf->Ln(5);
        $hasPaymentInfo = ($vm['estado_orden'] === 'PAGADO' || $vm['estado_orden'] === 'EN_REVISION' || $esAbonoParcial);

        if ($hasPaymentInfo) {
            $neededH = ($compImgResolved['path'] !== '') ? 42 : 28;
            if ($pdf->GetY() + $neededH > ($pdf->GetPageHeight() - 24)) {
                $pdf->AddPage();
            }

            $payY = $pdf->GetY();
            if ($vm['estado_orden'] === 'PAGADO') {
                $pdf->SetFillColor(240, 253, 244);
                $pdf->SetDrawColor(22, 163, 74);
                $hdrRgb = [22, 101, 52];
                $hdrTitle = 'CONSTANCIA DE PAGO REGISTRADO Y VERIFICADO';
            } elseif ($vm['estado_orden'] === 'EN_REVISION') {
                $pdf->SetFillColor(240, 249, 255);
                $pdf->SetDrawColor(2, 132, 199);
                $hdrRgb = [3, 105, 161];
                $hdrTitle = 'REPORTE DE PAGO (PENDIENTE POR VERIFICACIÓN DE TESORERÍA)';
            } else {
                $pdf->SetFillColor(240, 253, 244);
                $pdf->SetDrawColor(22, 163, 74);
                $hdrRgb = [22, 101, 52];
                $hdrTitle = 'CONSTANCIA DE ABONO PARCIAL VERIFICADO (SALDO PENDIENTE: $' . number_format($saldoVm, 2) . ' USD)';
            }

            $boxPayH = ($compImgResolved['path'] !== '') ? 40 : 28;
            $pdf->Rect(12, $payY, 186, $boxPayH, 'DF');

            $pdf->SetXY(15, $payY + 2.5);
            $pdf->SetFont('helvetica', 'B', 8.5);
            $pdf->SetTextColor($hdrRgb[0], $hdrRgb[1], $hdrRgb[2]);
            $pdf->Cell(125, 4.5, starfi_pdf_txt($hdrTitle), 0, 1, 'L');

            $pdf->SetX(15);
            $pdf->SetFont('helvetica', '', 8);
            $pdf->SetTextColor(30, 41, 59);
            $pdf->Cell(125, 4.3, starfi_pdf_txt('Método de Pago: ' . ($vm['metodo_pago'] ?: 'No especificado') . '   |   Fecha: ' . $vm['fecha_pago']), 0, 1, 'L');

            $pdf->SetX(15);
            $pdf->Cell(125, 4.3, starfi_pdf_txt('Referencia / TxID: ' . ($vm['referencia_pago'] ?: 'N/A')), 0, 1, 'L');

            if ($vm['notas_pago'] !== '') {
                $notasOneLine = preg_replace('/\s+/u', ' ', trim($vm['notas_pago']));
                $pdf->SetX(15);
                $pdf->SetFont('helvetica', '', 7.5);
                $pdf->SetTextColor(71, 85, 105);
                $pdf->MultiCell(125, 3.8, starfi_pdf_txt('Observaciones: ' . mb_substr((string)$notasOneLine, 0, 150, 'UTF-8')), 0, 'L');
            } elseif ($vm['comprobante_es_pdf']) {
                $pdf->SetX(15);
                $pdf->SetFont('helvetica', 'I', 7.5);
                $pdf->SetTextColor(71, 85, 105);
                $pdf->Cell(125, 4.0, starfi_pdf_txt('* Soporte digital en formato PDF adjunto en el expediente autenticado.'), 0, 1, 'L');
            }

            if ($compImgResolved['path'] !== '' && is_file($compImgResolved['path'])) {
                try {
                    $szComp = @getimagesize($compImgResolved['path']);
                    $cwPx = (is_array($szComp) && !empty($szComp[0])) ? (float)$szComp[0] : 160.0;
                    $chPx = (is_array($szComp) && !empty($szComp[1])) ? (float)$szComp[1] : 120.0;
                    $fitComp = starfi_fit_pdf_box($cwPx, $chPx, 38.0, 32.0);
                    $compX = 156.0 + max(0.0, (38.0 - $fitComp['w']) / 2.0);
                    $compY = ($payY + 4.0) + max(0.0, (32.0 - $fitComp['h']) / 2.0);
                    $pdf->Image($compImgResolved['path'], $compX, $compY, $fitComp['w'], $fitComp['h'], $compImgResolved['type']);
                } catch (Throwable $eComp) {
                    // Continuar sin interrumpir si el adjunto presenta compresión no estándar
                }
            }
        } else {
            if ($pdf->GetY() + 26 > ($pdf->GetPageHeight() - 24)) {
                $pdf->AddPage();
            }
            $instY = $pdf->GetY();
            $pdf->SetFillColor(241, 245, 249);
            $pdf->SetDrawColor(55, 65, 74);
            $pdf->Rect(12, $instY, 186, 22, 'DF');

            $pdf->SetXY(15, $instY + 2.5);
            $pdf->SetFont('helvetica', 'B', 8.3);
            $pdf->SetTextColor(30, 41, 59);
            $pdf->Cell(180, 4.5, starfi_pdf_txt('INSTRUCCIONES Y MÉTODOS DE PAGO'), 0, 1, 'L');

            $pdf->SetX(15);
            $pdf->SetFont('helvetica', '', 7.8);
            $pdf->SetTextColor(51, 65, 85);
            $pdf->MultiCell(
                180,
                4.0,
                starfi_pdf_txt(
                    'Realice el pago antes del vencimiento indicando el documento ' . $vm['codigo_documento'] .
                    ". Métodos habilitados: Binance, Zelle, Pago Móvil, Transferencia Bancaria o Efectivo.\n" .
                    'Una vez efectuado el pago, regístrelo adjuntando su comprobante en el módulo de Órdenes WABA.'
                ),
                0,
                'L'
            );
        }

        return $pdf;
    }
}

if (!function_exists('starfi_build_waba_order_pdf_binary')) {
    /**
     * Genera y devuelve el binario PDF (%PDF-1.x) en memoria para una orden de cobro WABA.
     */
    function starfi_build_waba_order_pdf_binary($con, array $o, array $sede, array $emp_base, array $perfil_emp, array $detalles, ?array $sedeBillingCfg = null): string {
        $tempFiles = [];
        try {
            if ($sedeBillingCfg === null && ($con instanceof mysqli)) {
                $idSedeOrd = intval($o['id_sede'] ?? ($sede['id'] ?? 0));
                if ($idSedeOrd > 0 && class_exists('WabaBillingGuardService')) {
                    $sedeBillingCfg = WabaBillingGuardService::getSedeBillingConfig($con, $idSedeOrd);
                }
            }
            $vm  = starfi_prepare_waba_order_view_model($o, $sede, $emp_base, $perfil_emp, $detalles, $sedeBillingCfg);
            $pdf = starfi_create_waba_order_fpdf($vm, $tempFiles);
            return (string)$pdf->Output('S');
        } finally {
            foreach ($tempFiles as $tf) {
                if ($tf !== '' && is_file($tf)) {
                    @unlink($tf);
                }
            }
        }
    }
}

if (!function_exists('starfi_prepare_waba_payment_receipt_view_model')) {
    /**
     * Prepara el View-Model auditable para un Recibo de Pago Transaccional / Consolidado Multi-Factura (OT 2/5)
     * desde `waba_ordenes_pagos` + `waba_ordenes_pagos_items`, aplicando VES-First BCV y aislamiento Multi-Sede.
     */
    function starfi_prepare_waba_payment_receipt_view_model(
        array $pago,
        array $sede,
        array $emp_base,
        array $perfil_emp,
        array $items,
        array $historial = []
    ): array {
        $id_pago    = intval($pago['id'] ?? 0);
        $codigoPago = !empty($pago['codigo_pago'])
            ? (string)$pago['codigo_pago']
            : ('PAG-' . date('Y') . '-' . str_pad((string)$id_pago, 5, '0', STR_PAD_LEFT));
        $tasaBcv    = round(max(0.0001, floatval($pago['tasa_bcv'] ?? 1.0)), 4);
        $fuenteTasa = trim((string)($pago['fuente_tasa'] ?? 'BCV_OFICIAL'));
        $intentoNro = max(1, intval($pago['intento_nro'] ?? 1));

        $yearPagoRef = !empty($pago['fecha_pago']) && strtotime((string)$pago['fecha_pago'])
            ? date('Y', strtotime((string)$pago['fecha_pago']))
            : date('Y');
        $normItems = [];
        $sumUsd    = 0.00;
        $sumVes    = 0.00;
        foreach ($items as $it) {
            $oid = intval($it['id_orden'] ?? 0);
            $rawDateOrd = (string)($it['fecha_emision'] ?? ($it['orden_created_at'] ?? ($it['fecha_desde'] ?? '')));
            $yearOrd = ($rawDateOrd !== '' && strtotime($rawDateOrd)) ? date('Y', strtotime($rawDateOrd)) : $yearPagoRef;
            $codOrd  = !empty($it['codigo_orden'])
                ? (string)$it['codigo_orden']
                : ('NC-' . $yearOrd . '-' . str_pad((string)$oid, 4, '0', STR_PAD_LEFT));
            $mOrdUsd   = round(max(0.0, floatval($it['monto_orden_usd'] ?? 0)), 2);
            $mAplUsd   = round(max(0.0, floatval($it['monto_aplicado_usd'] ?? 0)), 2);
            $mAplVes   = isset($it['monto_aplicado_ves']) && floatval($it['monto_aplicado_ves']) > 0
                ? round(floatval($it['monto_aplicado_ves']), 2)
                : round($mAplUsd * $tasaBcv, 2);
            $perDesde  = substr((string)($it['fecha_desde'] ?? ''), 0, 10);
            $perHasta  = substr((string)($it['fecha_hasta'] ?? ''), 0, 10);
            $estOrden  = strtoupper(trim((string)($it['estado_orden'] ?? 'PENDIENTE')));

            $sumUsd = round($sumUsd + $mAplUsd, 2);
            $sumVes = round($sumVes + $mAplVes, 2);

            $normItems[] = [
                'id_orden'           => $oid,
                'codigo_orden'       => $codOrd,
                'periodo'            => ($perDesde !== '' && $perHasta !== '') ? ($perDesde . ' al ' . $perHasta) : 'Consolidado',
                'monto_orden_usd'    => $mOrdUsd,
                'monto_aplicado_usd' => $mAplUsd,
                'monto_aplicado_ves' => $mAplVes,
                'estado_orden'       => $estOrden,
            ];
        }

        if (empty($normItems)) {
            $mPagoUsd = round(max(0.0, floatval($pago['monto_total_usd'] ?? 0)), 2);
            $mPagoVes = round($mPagoUsd * $tasaBcv, 2);
            $sumUsd   = $mPagoUsd;
            $sumVes   = $mPagoVes;
            $oidPrin  = intval($pago['id_orden_principal'] ?? 0);
            $normItems[] = [
                'id_orden'           => $oidPrin,
                'codigo_orden'       => $oidPrin > 0 ? ('Orden #' . $oidPrin) : $codigoPago,
                'periodo'            => substr((string)($pago['fecha_pago'] ?? date('Y-m-d')), 0, 10),
                'monto_orden_usd'    => $mPagoUsd,
                'monto_aplicado_usd' => $mPagoUsd,
                'monto_aplicado_ves' => $mPagoVes,
                'estado_orden'       => 'REGISTRADO',
            ];
        }

        $cliente_nombre = trim((string)($perfil_emp['nombre_comercial'] ?? ($perfil_emp['razon_social'] ?? ($sede['nombre_sede'] ?? 'Sucursal Cliente'))));
        $cliente_razon  = trim((string)($perfil_emp['razon_social'] ?? ($sede['razon_social'] ?? ($sede['nombre_sede'] ?? $cliente_nombre))));
        $cliente_rif_raw = trim((string)($perfil_emp['rif'] ?? ($sede['rif'] ?? ($sede['rif_sede'] ?? ($emp_base['documento_identidad'] ?? 'N/A')))));
        if (!empty($perfil_emp['letra']) && $cliente_rif_raw !== '' && strpos($cliente_rif_raw, '-') === false) {
            $cliente_rif = trim((string)$perfil_emp['letra']) . '-' . $cliente_rif_raw;
        } else {
            $cliente_rif = $cliente_rif_raw !== '' ? $cliente_rif_raw : 'N/A';
        }
        $cliente_dir    = trim((string)($perfil_emp['direccion_fiscal'] ?? ($perfil_emp['direccion'] ?? ($sede['direccion'] ?? ''))));
        $cliente_correo = trim((string)($perfil_emp['correo_corporativo'] ?? ($perfil_emp['email'] ?? ($sede['gerente_email'] ?? ''))));

        $root_real = realpath(__DIR__);
        $cliente_logo_abs = '';
        $logoRelRaw = trim((string)($perfil_emp['logo_ruta'] ?? ($perfil_emp['logo_url'] ?? ($perfil_emp['logo_empresa'] ?? ''))));
        if ($logoRelRaw !== '' && $root_real) {
            $cleanRel = ltrim(str_replace('\\', '/', $logoRelRaw), './');
            if (stripos($cleanRel, 'identidad_visual/logos/') === false) {
                foreach ([$cleanRel, 'uploads/empresa/' . basename($cleanRel), 'assets/uploads/empresa/' . basename($cleanRel)] as $candRel) {
                    $candAbs = realpath($root_real . '/' . $candRel);
                    if ($candAbs && strpos($candAbs, $root_real) === 0 && is_file($candAbs)) {
                        $cliente_logo_abs = $candAbs;
                        break;
                    }
                }
            }
        }

        $compRel = trim((string)($pago['comprobante_ruta'] ?? ''));
        $compAbs = '';
        $compEsPdf = false;
        if ($compRel !== '' && $root_real) {
            $compClean = ltrim(str_replace('\\', '/', $compRel), './');
            $compFull  = realpath($root_real . '/' . $compClean);
            if ($compFull && strpos($compFull, $root_real) === 0 && is_file($compFull)) {
                $finfoC = new finfo(FILEINFO_MIME_TYPE);
                $cMime  = strtolower(trim((string)@$finfoC->file($compFull)));
                if (in_array($cMime, ['image/jpeg', 'image/jpg', 'image/png', 'image/webp'], true)) {
                    $compAbs = $compFull;
                } elseif ($cMime === 'application/pdf') {
                    $compEsPdf = true;
                }
            }
        }

        $estPago = strtoupper(trim((string)($pago['estado'] ?? 'REPORTADO')));
        $esConsol = (count($normItems) > 1 || intval($pago['es_consolidado'] ?? 0) === 1);
        if ($estPago === 'VERIFICADO') {
            $tituloDoc = $esConsol ? 'Recibo Consolidado' : 'Recibo de Pago';
            $estadoTxt = 'VERIFICADO Y ACREDITADO';
            $estadoRgb = [22, 163, 74];
        } elseif ($estPago === 'OBSERVADO_RECHAZADO') {
            $tituloDoc = 'Constancia Observada';
            $estadoTxt = 'OBSERVADO / RECHAZADO';
            $estadoRgb = [220, 38, 38];
        } else {
            $tituloDoc = 'Constancia de Pago';
            $estadoTxt = ($estPago === 'EN_REVISION') ? 'EN REVISIÓN POR TESORERÍA' : 'REPORTADO (PEND. VERIF.)';
            $estadoRgb = [2, 132, 199];
        }

        $fPagoRaw = (string)($pago['fecha_pago'] ?? ($pago['created_at'] ?? date('Y-m-d H:i:s')));
        $fechaPagoYmd = strtotime($fPagoRaw) ? date('Y-m-d', strtotime($fPagoRaw)) : date('Y-m-d');
        $fechaVerif   = !empty($pago['fecha_verificacion']) ? substr((string)$pago['fecha_verificacion'], 0, 16) : '';

        return [
            'id_pago'               => $id_pago,
            'codigo_documento'      => $codigoPago,
            'titulo_doc'            => $tituloDoc,
            'estado_pago'           => $estPago,
            'texto_estado'          => $estadoTxt,
            'estado_rgb'            => $estadoRgb,
            'es_consolidado'        => $esConsol,
            'cantidad_ordenes'      => count($normItems),
            'intento_nro'           => $intentoNro,
            'id_pago_origen'        => !empty($pago['id_pago_origen']) ? intval($pago['id_pago_origen']) : 0,
            'subsanado_por_pago_id' => !empty($pago['subsanado_por_pago_id']) ? intval($pago['subsanado_por_pago_id']) : 0,
            'fecha_pago'            => $fechaPagoYmd,
            'fecha_verificacion'    => $fechaVerif,
            'metodo_pago'           => trim((string)($pago['metodo_pago'] ?? 'No especificado')),
            'referencia_pago'       => trim((string)($pago['referencia_pago'] ?? 'N/A')),
            'banco_emisor'          => trim((string)($pago['banco_emisor'] ?? '')),
            'titular_emisor'        => trim((string)($pago['titular_emisor'] ?? '')),
            'tasa_bcv'              => $tasaBcv,
            'fuente_tasa'           => $fuenteTasa,
            'monto_total_usd'       => $sumUsd,
            'monto_equivalente_ves' => $sumVes,
            'monto_declarado_ves'   => (isset($pago['monto_declarado_ves']) && floatval($pago['monto_declarado_ves']) > 0) ? round(floatval($pago['monto_declarado_ves']), 2) : null,
            'notas_reporte'         => trim((string)($pago['notas_reporte'] ?? '')),
            'motivo_observacion'    => trim((string)($pago['motivo_observacion'] ?? '')),
            'notas_verificacion'    => trim((string)($pago['notas_verificacion'] ?? '')),
            'nombre_sede'           => (string)($sede['nombre_sede'] ?? ('Sede #' . intval($pago['id_sede'] ?? 0))),
            'cliente_nombre'        => $cliente_nombre,
            'cliente_razon'         => $cliente_razon,
            'cliente_rif'           => $cliente_rif,
            'cliente_direccion'     => $cliente_dir,
            'cliente_correo'        => $cliente_correo,
            'cliente_logo_abs'      => $cliente_logo_abs,
            'seal_abs'              => realpath(__DIR__ . '/docs/identidad_visual/logos/isologo_ni.png') ?: '',
            'comprobante_abs'       => $compAbs,
            'comprobante_es_pdf'    => $compEsPdf,
            'items'                 => $normItems,
            'historial'             => $historial,
        ];
    }
}

if (!function_exists('starfi_create_waba_payment_receipt_fpdf')) {
    /**
     * Construye el Recibo de Pago PDF Auditable (FPDF 1.85, A4) con desglose de órdenes cubiertas (1..N),
     * equivalencia VES-First a tasa oficial BCV, trazabilidad de intentos/subsanación y sello Starfi.
     */
    function starfi_create_waba_payment_receipt_fpdf(array $vm, array &$tempFiles): StarfiOrdenWabaPDF {
        $clientLogoResolved = starfi_resolve_pdf_embeddable_image((string)$vm['cliente_logo_abs'], $tempFiles);
        $sealLogoResolved   = starfi_resolve_pdf_embeddable_image((string)$vm['seal_abs'], $tempFiles);
        $compImgResolved    = starfi_resolve_pdf_embeddable_image((string)$vm['comprobante_abs'], $tempFiles);

        $pdf = new StarfiOrdenWabaPDF('P', 'mm', 'A4');
        $pdf->clientLogoPath       = $clientLogoResolved['path'];
        $pdf->clientLogoType       = $clientLogoResolved['type'];
        $pdf->sealLogoPath         = $sealLogoResolved['path'];
        $pdf->clientCommercialName = $vm['cliente_nombre'];
        $pdf->clientLegalName      = $vm['cliente_razon'];
        $pdf->clientRif            = $vm['cliente_rif'];
        $pdf->clientAddress        = $vm['cliente_direccion'];
        $pdf->sedeLabel            = $vm['nombre_sede'];
        $pdf->docTitle             = $vm['titulo_doc'];
        $pdf->docCode              = $vm['codigo_documento'];
        $pdf->fechaEmisionLabel    = 'Pago';
        $pdf->fechaEmision         = $vm['fecha_pago'];
        $pdf->fechaSecundariaLabel = ($vm['fecha_verificacion'] !== '') ? 'Verificado' : 'Registro';
        $pdf->fechaVencimiento     = $vm['fecha_verificacion'] !== '' ? substr($vm['fecha_verificacion'], 0, 10) : $vm['fecha_pago'];
        $pdf->estadoTexto          = $vm['texto_estado'];
        $pdf->estadoRgb            = $vm['estado_rgb'];
        $pdf->footerNote           = 'Recibo auditable de gestión de pagos WABA (Protocolo VES-First BCV).';

        $pdf->AliasNbPages();
        $pdf->SetMargins(12, 12, 12);
        $pdf->SetAuthor('STARFI CRM', true);
        $pdf->SetCreator('STARFI CRM Financial Engine FPDF', true);
        // ORDEN CRÍTICO FPDF (CHK-UIX-03): SetTitle() estrictamente ANTES de SetAutoPageBreak()
        $pdf->SetTitle($vm['titulo_doc'] . ' ' . $vm['codigo_documento'] . ' - ' . $vm['nombre_sede'], true);
        $pdf->SetAutoPageBreak(true, 22);
        $pdf->AddPage();

        // 1. Ficha Ejecutiva de la Transacción
        $boxY = $pdf->GetY();
        $pdf->SetFillColor(248, 250, 252);
        $pdf->SetDrawColor(226, 232, 240);
        $pdf->Rect(12, $boxY, 186, 24, 'DF');

        $pdf->SetXY(15, $boxY + 2.5);
        $pdf->SetFont('helvetica', 'B', 7.5);
        $pdf->SetTextColor(232, 91, 20);
        $tipoModalidad = $vm['es_consolidado']
            ? ('PAGO CONSOLIDADO MULTI-FACTURA (' . $vm['cantidad_ordenes'] . ' ÓRDENES CUBIERTAS)')
            : 'PAGO TRANSACCIONAL WABA (INTENTO #' . $vm['intento_nro'] . ')';
        $pdf->Cell(180, 4, starfi_pdf_txt($tipoModalidad), 0, 1, 'L');

        $pdf->SetX(15);
        $pdf->SetFont('helvetica', 'B', 9.2);
        $pdf->SetTextColor(15, 23, 42);
        $pdf->Cell(95, 4.8, starfi_pdf_txt('Sucursal: ' . $vm['nombre_sede'] . '  (RIF: ' . $vm['cliente_rif'] . ')'), 0, 0, 'L');
        $pdf->SetFont('helvetica', '', 8.3);
        $pdf->SetTextColor(51, 65, 85);
        $pdf->Cell(85, 4.8, starfi_pdf_txt('Método: ' . $vm['metodo_pago'] . '  |  Ref: ' . $vm['referencia_pago']), 0, 1, 'R');

        $pdf->SetX(15);
        $pdf->SetFont('helvetica', '', 8);
        $extraEmisor = [];
        if ($vm['banco_emisor'] !== '') $extraEmisor[] = 'Banco: ' . $vm['banco_emisor'];
        if ($vm['titular_emisor'] !== '') $extraEmisor[] = 'Titular: ' . $vm['titular_emisor'];
        $emisorLine = !empty($extraEmisor) ? implode('  |  ', $extraEmisor) : ('Intento Auditable #' . $vm['intento_nro']);
        $pdf->Cell(95, 4.5, starfi_pdf_txt(starfi_pdf_ellipsis($emisorLine, 58)), 0, 0, 'L');
        $pdf->Cell(85, 4.5, starfi_pdf_txt('Tasa Oficial BCV: Bs. ' . number_format($vm['tasa_bcv'], 4, ',', '.') . ' / USD (' . $vm['fuente_tasa'] . ')'), 0, 1, 'R');

        $pdf->SetY($boxY + 28);

        // 2. Tabla de Desglose de Órdenes / Facturas Cubiertas (VES-First)
        $pdf->SetFillColor(15, 23, 42);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('helvetica', 'B', 8.2);
        $pdf->Cell(186, 6.2, starfi_pdf_txt('  DESGLOSE DE ÓRDENES DE COBRO CUBIERTAS POR ESTA TRANSACCIÓN (PROTOCOLO VES-FIRST)'), 0, 1, 'L', true);

        $wCod = 34; $wPer = 48; $wFac = 30; $wApl = 30; $wVes = 44;
        $pdf->SetFillColor(241, 245, 249);
        $pdf->SetTextColor(51, 65, 85);
        $pdf->SetDrawColor(203, 213, 225);
        $pdf->SetFont('helvetica', 'B', 7.8);
        $pdf->Cell($wCod, 6, starfi_pdf_txt('Documento / Orden'), 1, 0, 'L', true);
        $pdf->Cell($wPer, 6, starfi_pdf_txt('Periodo Facturado'), 1, 0, 'C', true);
        $pdf->Cell($wFac, 6, starfi_pdf_txt('Monto Factura'), 1, 0, 'R', true);
        $pdf->Cell($wApl, 6, starfi_pdf_txt('Aplicado (USD)'), 1, 0, 'R', true);
        $pdf->Cell($wVes, 6, starfi_pdf_txt('Equiv. VES-First (Bs.)'), 1, 1, 'R', true);

        $pdf->SetFont('helvetica', '', 8);
        $pdf->SetTextColor(30, 41, 59);
        foreach ($vm['items'] as $idx => $it) {
            $fill = ($idx % 2 === 1);
            $pdf->SetFillColor(248, 250, 252);
            $lblDoc = $it['codigo_orden'] . ($it['id_orden'] > 0 ? (' (#' . $it['id_orden'] . ')') : '');
            $pdf->Cell($wCod, 6.0, starfi_pdf_txt(starfi_pdf_ellipsis($lblDoc, 22)), 'LRB', 0, 'L', $fill);
            $pdf->Cell($wPer, 6.0, starfi_pdf_txt($it['periodo']), 'RB', 0, 'C', $fill);
            $pdf->Cell($wFac, 6.0, '$' . number_format($it['monto_orden_usd'], 2) . ' USD', 'RB', 0, 'R', $fill);
            $pdf->SetFont('helvetica', 'B', 8);
            $pdf->Cell($wApl, 6.0, '$' . number_format($it['monto_aplicado_usd'], 2) . ' USD', 'RB', 0, 'R', $fill);
            $pdf->Cell($wVes, 6.0, 'Bs. ' . number_format($it['monto_aplicado_ves'], 2, ',', '.'), 'RB', 1, 'R', $fill);
            $pdf->SetFont('helvetica', '', 8);
        }

        // 3. Cuadro Dual de Totales (VES-First + USD)
        $pdf->Ln(4);
        $totX = $pdf->GetPageWidth() - 12 - 92;
        $pdf->SetX($totX);
        $pdf->SetFont('helvetica', '', 8.3);
        $pdf->SetTextColor(71, 85, 105);
        $pdf->SetDrawColor(226, 232, 240);
        $pdf->Cell(52, 5.5, starfi_pdf_txt('Tasa Oficial BCV Aplicada:'), 'LTB', 0, 'L');
        $pdf->Cell(40, 5.5, starfi_pdf_txt('Bs. ' . number_format($vm['tasa_bcv'], 4, ',', '.') . ' / USD'), 'RTB', 1, 'R');

        $pdf->SetX($totX);
        $pdf->SetFont('helvetica', 'B', 8.8);
        $pdf->SetTextColor(22, 101, 52);
        $pdf->Cell(52, 6.0, starfi_pdf_txt('Total Exacto VES-First (Bs.):'), 'LB', 0, 'L');
        $pdf->Cell(40, 6.0, starfi_pdf_txt('Bs. ' . number_format($vm['monto_equivalente_ves'], 2, ',', '.')), 'RB', 1, 'R');

        $pdf->SetX($totX);
        $pdf->SetFillColor(237, 242, 247);
        $pdf->SetFont('helvetica', 'B', 9.8);
        $pdf->SetTextColor(15, 23, 42);
        $pdf->Cell(52, 7.2, starfi_pdf_txt('TOTAL APLICADO (USD):'), 1, 0, 'L', true);
        $pdf->SetTextColor(232, 91, 20);
        $pdf->Cell(40, 7.2, '$' . number_format($vm['monto_total_usd'], 2) . ' USD', 1, 1, 'R', true);

        // 4. Bloque de Trazabilidad, Observaciones y Miniatura del Comprobante (acotada a 38x32 mm)
        $pdf->Ln(5);
        $boxH = ($compImgResolved['path'] !== '') ? 40 : 28;
        if ($pdf->GetY() + $boxH > ($pdf->GetPageHeight() - 24)) {
            $pdf->AddPage();
        }
        $audY = $pdf->GetY();
        if ($vm['estado_pago'] === 'VERIFICADO') {
            $pdf->SetFillColor(240, 253, 244);
            $pdf->SetDrawColor(22, 163, 74);
            $hdrRgb = [22, 101, 52];
            $hdrTxt = 'CERTIFICACIÓN DE CONCILIACIÓN Y TESORERÍA';
        } elseif ($vm['estado_pago'] === 'OBSERVADO_RECHAZADO') {
            $pdf->SetFillColor(254, 242, 242);
            $pdf->SetDrawColor(220, 38, 38);
            $hdrRgb = [185, 28, 28];
            $hdrTxt = 'REGISTRO DE OBSERVACIÓN / RECHAZO (REQUIERE SUBSANACIÓN)';
        } else {
            $pdf->SetFillColor(240, 249, 255);
            $pdf->SetDrawColor(2, 132, 199);
            $hdrRgb = [3, 105, 161];
            $hdrTxt = 'CONSTANCIA DE REPORTE TRANSACCIONAL EN REVISIÓN';
        }
        $pdf->Rect(12, $audY, 186, $boxH, 'DF');

        $pdf->SetXY(15, $audY + 2.5);
        $pdf->SetFont('helvetica', 'B', 8.3);
        $pdf->SetTextColor($hdrRgb[0], $hdrRgb[1], $hdrRgb[2]);
        $pdf->Cell(135, 4.5, starfi_pdf_txt($hdrTxt), 0, 1, 'L');

        $pdf->SetX(15);
        $pdf->SetFont('helvetica', '', 7.8);
        $pdf->SetTextColor(30, 41, 59);
        $trazaLine = 'Expediente: ' . $vm['codigo_documento'] . ' (Intento #' . $vm['intento_nro'] . ')';
        if ($vm['id_pago_origen'] > 0) {
            $trazaLine .= '  |  Subsana intento previo #' . $vm['id_pago_origen'];
        }
        if ($vm['fecha_verificacion'] !== '') {
            $trazaLine .= '  |  Dictamen: ' . $vm['fecha_verificacion'];
        }
        $pdf->Cell(135, 4.2, starfi_pdf_txt($trazaLine), 0, 1, 'L');

        $detalleAud = '';
        if ($vm['motivo_observacion'] !== '') {
            $detalleAud = 'Motivo de Observación (Tesorería): ' . $vm['motivo_observacion'];
        } elseif ($vm['notas_verificacion'] !== '') {
            $detalleAud = 'Dictamen de Tesorería: ' . $vm['notas_verificacion'];
        } elseif ($vm['notas_reporte'] !== '') {
            $detalleAud = 'Detalle Reportado: ' . $vm['notas_reporte'];
        }
        if ($detalleAud !== '') {
            $oneLine = preg_replace('/\s+/u', ' ', trim($detalleAud));
            $pdf->SetX(15);
            $pdf->SetFont('helvetica', '', 7.5);
            $pdf->SetTextColor(71, 85, 105);
            $pdf->MultiCell(135, 3.8, starfi_pdf_txt(mb_substr((string)$oneLine, 0, 175, 'UTF-8')), 0, 'L');
        }

        if ($compImgResolved['path'] !== '' && is_file($compImgResolved['path'])) {
            try {
                $szComp = @getimagesize($compImgResolved['path']);
                $cwPx = (is_array($szComp) && !empty($szComp[0])) ? (float)$szComp[0] : 160.0;
                $chPx = (is_array($szComp) && !empty($szComp[1])) ? (float)$szComp[1] : 120.0;
                $fitComp = starfi_fit_pdf_box($cwPx, $chPx, 38.0, 32.0);
                $compX = 156.0 + max(0.0, (38.0 - $fitComp['w']) / 2.0);
                $compY = ($audY + 4.0) + max(0.0, (32.0 - $fitComp['h']) / 2.0);
                $pdf->Image($compImgResolved['path'], $compX, $compY, $fitComp['w'], $fitComp['h'], $compImgResolved['type']);
            } catch (Throwable $eComp) {
                // Continuar sin interrumpir generación documental
            }
        }

        // T4 (QA-BUG-CRM9-04): Posicionar cursor obligatoriamente DEBAJO del recuadro de certificación y miniatura antes del historial
        $pdf->SetY($audY + $boxH + 4);

        if (count($vm['historial']) > 1) {
            if ($pdf->GetY() + 18 > ($pdf->GetPageHeight() - 22)) {
                $pdf->AddPage();
            }
            $pdf->SetX(12);
            $pdf->SetFont('helvetica', 'B', 7.8);
            $pdf->SetTextColor(51, 65, 85);
            $pdf->Cell(186, 5, starfi_pdf_txt('HISTORIAL AUDITABLE DE INTENTOS Y SUBSANACIONES:'), 0, 1, 'L');
            $pdf->SetFont('helvetica', '', 7.4);
            foreach ($vm['historial'] as $hRow) {
                if ($pdf->GetY() + 10 > ($pdf->GetPageHeight() - 22)) {
                    $pdf->AddPage();
                    $pdf->SetFont('helvetica', '', 7.4);
                    $pdf->SetTextColor(51, 65, 85);
                }
                $hLine = ' - Intento #' . intval($hRow['intento_nro'] ?? 1) . ' [' . ($hRow['codigo_pago'] ?? '') . ']: ' .
                         ($hRow['estado'] ?? '') . ' | ' . ($hRow['metodo_pago'] ?? '') . ' Ref: ' . ($hRow['referencia_pago'] ?? '-') .
                         ' | $' . number_format(floatval($hRow['monto_total_usd'] ?? 0), 2) . ' USD';
                if (!empty($hRow['motivo_observacion'])) {
                    $hLine .= ' | Obs: ' . trim((string)preg_replace('/\s+/u', ' ', (string)$hRow['motivo_observacion']));
                }
                $pdf->SetX(12);
                $pdf->MultiCell(186, 4.0, starfi_pdf_txt($hLine), 0, 'L');
            }
        }

        return $pdf;
    }
}

if (!function_exists('starfi_build_waba_payment_receipt_pdf_binary')) {
    /**
     * Genera en memoria el binario `%PDF-1.x` del Recibo de Pago verificable (1:1 o Consolidado Multi-Factura).
     */
    function starfi_build_waba_payment_receipt_pdf_binary(
        array $pago,
        array $sede,
        array $emp_base,
        array $perfil_emp,
        array $items,
        array $historial = []
    ): string {
        $tempFiles = [];
        try {
            $vm  = starfi_prepare_waba_payment_receipt_view_model($pago, $sede, $emp_base, $perfil_emp, $items, $historial);
            $pdf = starfi_create_waba_payment_receipt_fpdf($vm, $tempFiles);
            return (string)$pdf->Output('S');
        } finally {
            foreach ($tempFiles as $tf) {
                if ($tf !== '' && is_file($tf)) {
                    @unlink($tf);
                }
            }
        }
    }
}

if (!function_exists('starfi_fetch_waba_payment_receipt_context')) {
    /**
     * Carga desde BD todos los insumos auditables de un pago transaccional (`waba_ordenes_pagos`),
     * sus órdenes cubiertas (`waba_ordenes_pagos_items` + `waba_ordenes_cobro`), su cadena de intentos
     * y el perfil corporativo estrictamente aislado por sede (`empresa_perfil WHERE id_sede = ?`).
     */
    function starfi_fetch_waba_payment_receipt_context($con, int $idPago): ?array {
        if (!($con instanceof mysqli) || $idPago <= 0) {
            return null;
        }
        $stmtP = $con->prepare("SELECT * FROM waba_ordenes_pagos WHERE id = ? LIMIT 1");
        $pago = null;
        if ($stmtP) {
            $stmtP->bind_param("i", $idPago);
            $stmtP->execute();
            $resP = $stmtP->get_result();
            $pago = ($resP && $resP->num_rows > 0) ? $resP->fetch_assoc() : null;
            $stmtP->close();
        }
        if (!$pago) {
            return null;
        }

        $idSede = intval($pago['id_sede'] ?? 0);
        $sede = [];
        if ($idSede > 0) {
            $stmtS = $con->prepare("SELECT * FROM sedes WHERE id = ? LIMIT 1");
            if ($stmtS) {
                $stmtS->bind_param("i", $idSede);
                $stmtS->execute();
                $resS = $stmtS->get_result();
                $sede = ($resS && $resS->num_rows > 0) ? $resS->fetch_assoc() : [];
                $stmtS->close();
            }
        }

        $idEmpresa = intval($sede['id_empresa'] ?? 0);
        $empBase = [];
        if ($idEmpresa > 0) {
            $stmtEmp = @$con->prepare("SELECT * FROM empresas WHERE id = ? LIMIT 1");
            if ($stmtEmp) {
                $stmtEmp->bind_param("i", $idEmpresa);
                if ($stmtEmp->execute()) {
                    $resEmp = $stmtEmp->get_result();
                    $empBase = ($resEmp && $resEmp->num_rows > 0) ? $resEmp->fetch_assoc() : [];
                }
                $stmtEmp->close();
            }
        }

        $perfilEmp = [];
        $empPerfilCols = [];
        $resCols = @$con->prepare("SHOW COLUMNS FROM empresa_perfil");
        if ($resCols && $resCols->execute()) {
            $rc = $resCols->get_result();
            while ($rc && ($col = $rc->fetch_assoc())) {
                $empPerfilCols[$col['Field']] = true;
            }
            $resCols->close();
        }
        if (!empty($empPerfilCols) && isset($empPerfilCols['id_sede']) && $idSede > 0) {
            $stmtProf = $con->prepare("SELECT * FROM empresa_perfil WHERE id_sede = ? ORDER BY id ASC LIMIT 1");
            if ($stmtProf) {
                $stmtProf->bind_param("i", $idSede);
                $stmtProf->execute();
                $resProf = $stmtProf->get_result();
                $perfilEmp = ($resProf && $resProf->num_rows > 0) ? $resProf->fetch_assoc() : [];
                $stmtProf->close();
            }
        }
        if (empty($perfilEmp)) {
            $perfilEmp = [
                'nombre_comercial'   => (string)($sede['nombre_sede'] ?? ('Sede #' . $idSede)),
                'razon_social'       => (string)($sede['razon_social'] ?? ($sede['nombre_sede'] ?? ('Sede #' . $idSede))),
                'rif'                => (string)($sede['rif'] ?? ($sede['rif_sede'] ?? 'N/A')),
                'direccion_fiscal'   => (string)($sede['direccion'] ?? ''),
                'telefono'           => (string)($sede['gerente_telefono'] ?? ($sede['telefono'] ?? '')),
                'correo_corporativo' => (string)($sede['gerente_email'] ?? ($sede['correo_notificaciones'] ?? ($sede['email'] ?? ''))),
                'logo_ruta'          => '',
            ];
        }

        $items = [];
        $stmtIt = $con->prepare(
            "SELECT pi.*, COALESCE(NULLIF(o.codigo_orden, ''), pi.codigo_orden) AS codigo_orden,
                    o.fecha_desde, o.fecha_hasta, o.fecha_emision, o.estado AS estado_orden
             FROM waba_ordenes_pagos_items pi
             LEFT JOIN waba_ordenes_cobro o ON o.id = pi.id_orden
             WHERE pi.id_pago = ?
             ORDER BY pi.id ASC"
        );
        if ($stmtIt) {
            $stmtIt->bind_param("i", $idPago);
            $stmtIt->execute();
            $resIt = $stmtIt->get_result();
            while ($resIt && ($rIt = $resIt->fetch_assoc())) {
                $items[] = $rIt;
            }
            $stmtIt->close();
        }

        // Reconstruir cadena completa de intentos (hacia atrás hasta la raíz y hacia adelante hasta el último intento)
        $visited = [];
        $rootId = $idPago;
        $cursor = $pago;
        $guard = 0;
        while (!empty($cursor['id_pago_origen']) && $guard < 25) {
            $guard++;
            $parentId = intval($cursor['id_pago_origen']);
            if ($parentId <= 0 || isset($visited[$parentId])) {
                break;
            }
            $visited[$parentId] = true;
            $stmtPar = $con->prepare("SELECT * FROM waba_ordenes_pagos WHERE id = ? LIMIT 1");
            $parRow = null;
            if ($stmtPar) {
                $stmtPar->bind_param("i", $parentId);
                $stmtPar->execute();
                $resPar = $stmtPar->get_result();
                $parRow = ($resPar && $resPar->num_rows > 0) ? $resPar->fetch_assoc() : null;
                $stmtPar->close();
            }
            if (!$parRow) {
                break;
            }
            $rootId = intval($parRow['id']);
            $cursor = $parRow;
        }

        $historial = [];
        $walkId = $rootId;
        $seenWalk = [];
        $guardF = 0;
        while ($walkId > 0 && !isset($seenWalk[$walkId]) && $guardF < 25) {
            $guardF++;
            $seenWalk[$walkId] = true;
            $stmtW = $con->prepare(
                "SELECT id, codigo_pago, intento_nro, estado, metodo_pago, referencia_pago, monto_total_usd, motivo_observacion, subsanado_por_pago_id
                 FROM waba_ordenes_pagos WHERE id = ? LIMIT 1"
            );
            $wRow = null;
            if ($stmtW) {
                $stmtW->bind_param("i", $walkId);
                $stmtW->execute();
                $resW = $stmtW->get_result();
                $wRow = ($resW && $resW->num_rows > 0) ? $resW->fetch_assoc() : null;
                $stmtW->close();
            }
            if (!$wRow) {
                break;
            }
            $historial[] = $wRow;
            $walkId = intval($wRow['subsanado_por_pago_id'] ?? 0);
        }

        return [
            'pago'       => $pago,
            'sede'       => $sede,
            'emp_base'   => $empBase,
            'perfil_emp' => $perfilEmp,
            'items'      => $items,
            'historial'  => $historial,
        ];
    }
}

if (!function_exists('starfi_build_waba_payment_receipt_pdf_from_db')) {
    /**
     * Carga el expediente transaccional `id_pago` desde BD y devuelve su binario `%PDF-1.x`.
     */
    function starfi_build_waba_payment_receipt_pdf_from_db($con, int $idPago): string {
        $ctx = starfi_fetch_waba_payment_receipt_context($con, $idPago);
        if (!$ctx) {
            return '';
        }
        return starfi_build_waba_payment_receipt_pdf_binary(
            $ctx['pago'],
            $ctx['sede'],
            $ctx['emp_base'],
            $ctx['perfil_emp'],
            $ctx['items'],
            $ctx['historial']
        );
    }
}

if (!function_exists('starfi_resolve_waba_pdf_output_dest')) {
    /**
     * [OT 4/5 - Subtarea 4] Determina el destino FPDF::Output():
     * - 'D' (descarga directa en 1 clic con Content-Disposition: attachment) cuando ?download=1
     * - 'I' (visualización inline en navegador) por defecto
     */
    function starfi_resolve_waba_pdf_output_dest(array $queryParams): string {
        $dl = strtolower(trim((string)($queryParams['download'] ?? '')));
        return in_array($dl, ['1', 'true', 'yes', 'attachment'], true) ? 'D' : 'I';
    }
}

if (!function_exists('starfi_sanitize_waba_pdf_filename')) {
    function starfi_sanitize_waba_pdf_filename(string $rawName): string {
        $clean = preg_replace('/[^A-Za-z0-9._-]+/', '_', trim($rawName));
        $clean = trim((string)$clean, '_');
        if ($clean === '' || strtolower(substr($clean, -4)) !== '.pdf') {
            $clean = ($clean !== '' ? $clean : 'Documento_WABA') . '.pdf';
        }
        return $clean;
    }
}

// Modo librería para pruebas unitarias / QA sin despacho HTTP inmediato
if (defined('STARFI_PDF_LIB_MODE') && STARFI_PDF_LIB_MODE === true) {
    return;
}

require_once __DIR__ . '/core/auth.php';
require_once __DIR__ . '/config/database.php';

requireAuth();
requirePermission('waba_ordenes');

$agente = getAgenteInfo();
$es_master = (intval($agente['id'] ?? 0) === 1 || strtoupper(trim((string)($agente['rol'] ?? ''))) === 'MASTER');
$id_sede_agente = intval($agente['id_sede'] ?? 0);

session_write_close();

$id_pago  = intval($_GET['id_pago'] ?? 0);
$id_orden = intval($_GET['id'] ?? 0);
if ($id_pago <= 0 && $id_orden <= 0) {
    http_response_code(400);
    exit('ID de Orden o ID de Pago no válido.');
}

$con = getDbConnection();
if (!$con) {
    http_response_code(500);
    exit('Error de conexión a la base de datos.');
}

// Despacho A: Recibo de Pago Transaccional / Consolidado Multi-Factura (?id_pago=<id>) — OT 2/5
if ($id_pago > 0) {
    if (!defined('WABA_BILLING_LIB_ONLY')) {
        define('WABA_BILLING_LIB_ONLY', true);
    }
    require_once __DIR__ . '/modules/waba_ordenes/back_waba_ordenes.php';
    ensureWabaBillingSchema($con);

    $ctxPago = starfi_fetch_waba_payment_receipt_context($con, $id_pago);
    if (!$ctxPago) {
        http_response_code(404);
        exit('Expediente de pago no encontrado.');
    }
    $id_sede_pago = intval($ctxPago['pago']['id_sede'] ?? 0);
    if (!$es_master && ($id_sede_agente <= 0 || $id_sede_pago !== $id_sede_agente)) {
        http_response_code(403);
        exit('403 Forbidden');
    }

    $id_usuario_audit = intval($agente['id'] ?? 0);
    registrar_auditoria(
        'waba_ordenes',
        'EMITIR_RECIBO_PAGO_PDF',
        'Emisión de Recibo de Pago verificable ' . ($ctxPago['pago']['codigo_pago'] ?? ('PAG-' . $id_pago)),
        null,
        [
            'id_pago'               => $id_pago,
            'codigo_pago'           => $ctxPago['pago']['codigo_pago'] ?? '',
            'intento_nro'           => intval($ctxPago['pago']['intento_nro'] ?? 1),
            'estado'                => $ctxPago['pago']['estado'] ?? '',
            'cantidad_ordenes'      => count($ctxPago['items']),
            'monto_total_usd'       => floatval($ctxPago['pago']['monto_total_usd'] ?? 0),
            'tasa_bcv'              => floatval($ctxPago['pago']['tasa_bcv'] ?? 1),
            'monto_equivalente_ves' => floatval($ctxPago['pago']['monto_equivalente_ves'] ?? 0),
        ],
        $con,
        $id_usuario_audit > 0 ? $id_usuario_audit : null,
        $id_sede_pago > 0 ? $id_sede_pago : null
    );

    $vmPago = starfi_prepare_waba_payment_receipt_view_model(
        $ctxPago['pago'],
        $ctxPago['sede'],
        $ctxPago['emp_base'],
        $ctxPago['perfil_emp'],
        $ctxPago['items'],
        $ctxPago['historial']
    );

    if (($_GET['format'] ?? '') !== 'html') {
        $tempFiles = [];
        try {
            $pdfPago = starfi_create_waba_payment_receipt_fpdf($vmPago, $tempFiles);
            $destModePago = starfi_resolve_waba_pdf_output_dest($_GET);
            $fileNamePago = starfi_sanitize_waba_pdf_filename('Recibo_Pago_' . $vmPago['codigo_documento'] . '.pdf');
            $pdfPago->Output($destModePago, $fileNamePago);
        } finally {
            foreach ($tempFiles as $tf) {
                if ($tf !== '' && is_file($tf)) {
                    @unlink($tf);
                }
            }
        }
        exit;
    }

    // Vista HTML imprimible sin CDN (?id_pago=<id>&format=html)
    $compUrlPago = '';
    $compRelPago = trim((string)($ctxPago['pago']['comprobante_ruta'] ?? ''));
    if ($compRelPago !== '') {
        $baseCp = basename(str_replace('\\', '/', $compRelPago));
        if ($baseCp !== '' && $baseCp !== '.' && $baseCp !== '..') {
            $compUrlPago = 'ver_documento.php?tipo=comprobante_waba&file=' . rawurlencode($baseCp);
        }
    }
    ?>
    <!DOCTYPE html>
    <html lang="es">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title><?= htmlspecialchars($vmPago['titulo_doc'] . ' ' . $vmPago['codigo_documento'], ENT_QUOTES, 'UTF-8') ?></title>
        <link rel="icon" href="docs/identidad_visual/logos/isologo.ico" type="image/x-icon">
        <style>
            @font-face {
                font-family: 'Gotham';
                src: url('assets/fonts/GothamMedium.ttf') format('truetype');
                font-weight: 400 700;
                font-style: normal;
                font-display: swap;
            }
            body { font-family: 'Gotham', sans-serif; font-size: 12.5px; color: #1e293b; margin: 0; padding: 22px; background: #fff; }
            .hdr { width: 100%; border-collapse: collapse; border-bottom: 2px solid #e2e8f0; margin-bottom: 16px; }
            .hdr td { vertical-align: top; padding-bottom: 10px; }
            .tbl { width: 100%; border-collapse: collapse; margin: 14px 0; }
            .tbl th { background: #0f172a; color: #fff; padding: 7px 8px; text-align: left; font-size: 11.5px; }
            .tbl td { border-bottom: 1px solid #e2e8f0; padding: 7px 8px; }
            .tot { width: 46%; margin-left: auto; border-collapse: collapse; margin-bottom: 16px; }
            .tot td { padding: 5px 8px; border-bottom: 1px solid #e2e8f0; }
            .box { background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 6px; padding: 12px; margin-top: 12px; }
            .ftr { width: 100%; border-collapse: collapse; margin-top: 24px; border-top: 1px solid #e2e8f0; padding-top: 10px; }
        </style>
    </head>
    <body>
        <table class="hdr">
            <tr>
                <td>
                    <strong><?= htmlspecialchars($vmPago['cliente_razon'], ENT_QUOTES, 'UTF-8') ?></strong><br>
                    RIF / ID Fiscal: <?= htmlspecialchars($vmPago['cliente_rif'], ENT_QUOTES, 'UTF-8') ?> | Sede: <?= htmlspecialchars($vmPago['nombre_sede'], ENT_QUOTES, 'UTF-8') ?>
                </td>
                <td style="text-align: right;">
                    <strong style="font-size: 18px; color: #1a365d; text-transform: uppercase;"><?= htmlspecialchars($vmPago['titulo_doc'], ENT_QUOTES, 'UTF-8') ?></strong><br>
                    <strong>Expediente:</strong> <?= htmlspecialchars($vmPago['codigo_documento'], ENT_QUOTES, 'UTF-8') ?> (Intento #<?= intval($vmPago['intento_nro']) ?>)<br>
                    <strong>Fecha Pago:</strong> <?= htmlspecialchars($vmPago['fecha_pago'], ENT_QUOTES, 'UTF-8') ?> | <strong>Estado:</strong> <?= htmlspecialchars($vmPago['texto_estado'], ENT_QUOTES, 'UTF-8') ?>
                </td>
            </tr>
        </table>

        <div class="box">
            <strong>Método:</strong> <?= htmlspecialchars($vmPago['metodo_pago'], ENT_QUOTES, 'UTF-8') ?> |
            <strong>Referencia / TxID:</strong> <?= htmlspecialchars($vmPago['referencia_pago'], ENT_QUOTES, 'UTF-8') ?> |
            <strong>Tasa Oficial BCV:</strong> Bs. <?= number_format($vmPago['tasa_bcv'], 4, ',', '.') ?> / USD (<?= htmlspecialchars($vmPago['fuente_tasa'], ENT_QUOTES, 'UTF-8') ?>)
        </div>

        <table class="tbl">
            <thead>
                <tr>
                    <th>Documento / Orden</th>
                    <th>Periodo Facturado</th>
                    <th style="text-align: right;">Monto Factura</th>
                    <th style="text-align: right;">Aplicado (USD)</th>
                    <th style="text-align: right;">Equiv. VES-First (Bs.)</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($vmPago['items'] as $itP): ?>
                <tr>
                    <td><strong><?= htmlspecialchars($itP['codigo_orden'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                    <td><?= htmlspecialchars($itP['periodo'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td style="text-align: right;">$<?= number_format($itP['monto_orden_usd'], 2) ?> USD</td>
                    <td style="text-align: right; font-weight: 700;">$<?= number_format($itP['monto_aplicado_usd'], 2) ?> USD</td>
                    <td style="text-align: right; font-weight: 700;">Bs. <?= number_format($itP['monto_aplicado_ves'], 2, ',', '.') ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <table class="tot">
            <tr>
                <td>Total Exacto VES-First (Bs.):</td>
                <td style="text-align: right; font-weight: 700; color: #166534;">Bs. <?= number_format($vmPago['monto_equivalente_ves'], 2, ',', '.') ?></td>
            </tr>
            <tr>
                <td><strong>TOTAL APLICADO (USD):</strong></td>
                <td style="text-align: right; font-weight: 700; color: #E85B14;">$<?= number_format($vmPago['monto_total_usd'], 2) ?> USD</td>
            </tr>
        </table>

        <?php if ($vmPago['motivo_observacion'] !== ''): ?>
            <div class="box" style="border-color: #fca5a5; background: #fef2f2; color: #991b1b;">
                <strong>Motivo de Observación (Tesorería):</strong> <?= htmlspecialchars($vmPago['motivo_observacion'], ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>

        <?php if ($compUrlPago !== '' && !$vmPago['comprobante_es_pdf']): ?>
            <div class="box">
                <strong>Soporte Digital Adjunto:</strong><br>
                <img src="<?= htmlspecialchars($compUrlPago, ENT_QUOTES, 'UTF-8') ?>" style="max-width: 180px; max-height: 130px; margin-top: 6px; border: 1px solid #cbd5e1; border-radius: 4px;" alt="Comprobante">
            </div>
        <?php endif; ?>

        <table class="ftr">
            <tr>
                <td style="font-size: 10.5px; color: #64748b;">Recibo auditable de gestión de pagos WABA (Protocolo VES-First BCV).</td>
                <td style="text-align: right;">
                    <strong style="font-size: 11px; color: #37414A; vertical-align: middle; margin-right: 6px;">Generado por Starfi</strong>
                    <img src="docs/identidad_visual/logos/isologo_ni.png" style="height: 24px; vertical-align: middle;" alt="Generado por Starfi">
                </td>
            </tr>
        </table>
    </body>
    </html>
    <?php
    exit;
}

// 1. Obtener datos de la orden vía mysqli_prepare()
$stmtOrd = $con->prepare("SELECT * FROM waba_ordenes_cobro WHERE id = ? LIMIT 1");
$o = null;
if ($stmtOrd) {
    $stmtOrd->bind_param("i", $id_orden);
    $stmtOrd->execute();
    $res_o = $stmtOrd->get_result();
    $o = ($res_o && $res_o->num_rows > 0) ? $res_o->fetch_assoc() : null;
    $stmtOrd->close();
}

if (!$o) {
    http_response_code(404);
    exit('Orden no encontrada.');
}

$id_sede_orden = intval($o['id_sede'] ?? 0);
if (!$es_master && ($id_sede_agente <= 0 || $id_sede_orden !== $id_sede_agente)) {
    http_response_code(403);
    exit('403 Forbidden');
}

// 2. Obtener datos de la sede vía mysqli_prepare()
$sede = [];
$stmtSede = $con->prepare("SELECT * FROM sedes WHERE id = ? LIMIT 1");
if ($stmtSede) {
    $stmtSede->bind_param("i", $id_sede_orden);
    $stmtSede->execute();
    $resSede = $stmtSede->get_result();
    $sede = ($resSede && $resSede->num_rows > 0) ? $resSede->fetch_assoc() : [];
    $stmtSede->close();
}

// 3. Consultar perfil corporativo ESTRICTAMENTE aislado por sede (QA-BUG-CRM7-02: 0 cruce de RIF/logo entre sedes)
$id_empresa_sede = intval($sede['id_empresa'] ?? 0);
$emp_base = [];
if ($id_empresa_sede > 0) {
    $stmtEmp = @$con->prepare("SELECT * FROM empresas WHERE id = ? LIMIT 1");
    if ($stmtEmp) {
        $stmtEmp->bind_param("i", $id_empresa_sede);
        if ($stmtEmp->execute()) {
            $resEmp = $stmtEmp->get_result();
            $emp_base = ($resEmp && $resEmp->num_rows > 0) ? $resEmp->fetch_assoc() : [];
        }
        $stmtEmp->close();
    }
}

$perfil_emp = [];
$empPerfilCols = [];
$resPerfilCols = @$con->prepare("SHOW COLUMNS FROM empresa_perfil");
if ($resPerfilCols && $resPerfilCols->execute()) {
    $rc = $resPerfilCols->get_result();
    while ($rc && ($col = $rc->fetch_assoc())) {
        $empPerfilCols[$col['Field']] = true;
    }
    $resPerfilCols->close();
}

if (!empty($empPerfilCols) && isset($empPerfilCols['id_sede']) && $id_sede_orden > 0) {
    $stmtProf = $con->prepare("SELECT * FROM empresa_perfil WHERE id_sede = ? ORDER BY id ASC LIMIT 1");
    if ($stmtProf) {
        $stmtProf->bind_param("i", $id_sede_orden);
        $stmtProf->execute();
        $resProf = $stmtProf->get_result();
        $perfil_emp = ($resProf && $resProf->num_rows > 0) ? $resProf->fetch_assoc() : [];
        $stmtProf->close();
    }
}

if (empty($perfil_emp)) {
    $perfil_emp = [
        'nombre_comercial'   => (string)($sede['nombre_sede'] ?? ('Sede #' . $id_sede_orden)),
        'razon_social'       => (string)($sede['razon_social'] ?? ($sede['nombre_sede'] ?? ('Sede #' . $id_sede_orden))),
        'rif'                => (string)($sede['rif'] ?? ($sede['rif_sede'] ?? 'N/A')),
        'direccion_fiscal'   => (string)($sede['direccion'] ?? ''),
        'telefono'           => (string)($sede['gerente_telefono'] ?? ($sede['telefono'] ?? '')),
        'correo_corporativo' => (string)($sede['gerente_email'] ?? ($sede['correo_notificaciones'] ?? ($sede['email'] ?? ''))),
        'logo_ruta'          => '',
    ];
}

// 4. Obtener detalles de la orden vía mysqli_prepare()
$detalles = [];
$stmtDet = $con->prepare("SELECT * FROM waba_ordenes_detalles WHERE id_orden = ? ORDER BY id ASC");
if ($stmtDet) {
    $stmtDet->bind_param("i", $id_orden);
    $stmtDet->execute();
    $res_det = $stmtDet->get_result();
    while ($res_det && ($row = $res_det->fetch_assoc())) {
        $detalles[] = $row;
    }
    $stmtDet->close();
}

$sedeBillingCfg = WabaBillingGuardService::getSedeBillingConfig($con, $id_sede_orden);
$vm = starfi_prepare_waba_order_view_model($o, $sede, $emp_base, $perfil_emp, $detalles, $sedeBillingCfg);

// 5. Salida binaria PDF por defecto vía FPDF 1.85
if (($_GET['format'] ?? '') !== 'html') {
    $tempFiles = [];
    try {
        $pdf = starfi_create_waba_order_fpdf($vm, $tempFiles);
        $prefix_file = ($vm['estado_orden'] === 'PAGADO') ? 'Recibo_Pago_' : 'Orden_Cobro_';
        $destModeOrd = starfi_resolve_waba_pdf_output_dest($_GET);
        $fileNameOrd = starfi_sanitize_waba_pdf_filename($prefix_file . $vm['codigo_documento'] . '.pdf');
        $pdf->Output($destModeOrd, $fileNameOrd);
    } finally {
        foreach ($tempFiles as $tf) {
            if ($tf !== '' && is_file($tf)) {
                @unlink($tf);
            }
        }
    }
    exit;
}

// 6. Modo vista imprimible HTML (?format=html) con tipografía local Gotham 100% libre de CDN
$comprobante_secure_url = '';
if ($vm['comprobante_rel'] !== '') {
    $baseComp = basename(str_replace('\\', '/', $vm['comprobante_rel']));
    if ($baseComp !== '' && $baseComp !== '.' && $baseComp !== '..') {
        $comprobante_secure_url = 'ver_documento.php?tipo=comprobante_waba&file=' . rawurlencode($baseComp);
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($vm['titulo_doc'] . ' ' . $vm['codigo_documento'], ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="icon" href="docs/identidad_visual/logos/isologo.ico" type="image/x-icon">
    <style>
        @font-face {
            font-family: 'Gotham';
            src: url('assets/fonts/GothamMedium.ttf') format('truetype');
            font-weight: 400 700;
            font-style: normal;
            font-display: swap;
        }
        body {
            font-family: 'Gotham', sans-serif;
            font-size: 12.5px;
            color: #1e293b;
            margin: 0;
            padding: 22px;
            background-color: #ffffff;
        }
        .header-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 16px;
            padding-bottom: 12px;
            border-bottom: 2px solid #e2e8f0;
        }
        .header-table td {
            vertical-align: top;
        }
        .logo {
            max-width: 160px;
            max-height: 64px;
            height: auto;
            display: block;
            margin-bottom: 6px;
        }
        .client-brand-badge {
            display: inline-block;
            background-color: #1e293b;
            color: #ffffff;
            padding: 8px 14px;
            border-radius: 6px;
            border-left: 4px solid #E85B14;
            font-size: 14px;
            font-weight: 700;
            margin-bottom: 6px;
        }
        .title {
            font-size: 19px;
            font-weight: 700;
            color: #1a365d;
            text-align: right;
            text-transform: uppercase;
        }
        .two-column {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 14px;
        }
        .two-column td {
            width: 50%;
            vertical-align: top;
        }
        .info-box {
            background-color: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 6px;
            padding: 12px;
            min-height: 92px;
        }
        .badge-periodo {
            display: inline-block;
            background-color: #dbeafe;
            color: #1d4ed8;
            padding: 4px 8px;
            border-radius: 4px;
            font-weight: 700;
        }
        .stats-table {
            width: 100%;
            margin: 8px 0 16px 0;
            border-collapse: separate;
            border-spacing: 8px 0;
            text-align: center;
        }
        .stats-table td {
            width: 25%;
            padding: 8px;
            border: 1px solid #e2e8f0;
            border-radius: 6px;
        }
        .section-caption {
            font-size: 11.5px;
            font-weight: 700;
            color: #37414A;
            margin: 10px 0 5px 0;
            text-transform: uppercase;
        }
        .items-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 14px;
        }
        .items-table th {
            background-color: #37414A;
            color: #ffffff;
            padding: 7px 8px;
            text-align: left;
            font-size: 11.5px;
        }
        .items-table.free-items th {
            background-color: #0f766e;
        }
        .items-table td {
            border-bottom: 1px solid #e2e8f0;
            padding: 7px 8px;
        }
        .totals-table {
            width: 44%;
            margin-left: auto;
            border-collapse: collapse;
            margin-bottom: 16px;
        }
        .totals-table td {
            padding: 5px 8px;
        }
        .totals-table .total-row {
            font-weight: 700;
            font-size: 14.5px;
            background-color: #edf2f7;
            border-top: 2px solid #cbd5e1;
        }
        .payment-methods {
            background-color: #f1f5f9;
            border-left: 4px solid #37414A;
            padding: 10px 12px;
            margin-top: 12px;
            font-size: 11.5px;
        }
        .payment-receipt-box {
            background-color: #f0fdf4;
            border: 1px solid #bbf7d0;
            border-left: 4px solid #16a34a;
            border-radius: 6px;
            padding: 10px 12px;
            margin-top: 12px;
            font-size: 11.5px;
        }
        .payment-review-box {
            background-color: #f0f9ff;
            border: 1px solid #bae6fd;
            border-left: 4px solid #0284c7;
            border-radius: 6px;
            padding: 10px 12px;
            margin-top: 12px;
            font-size: 11.5px;
        }
        .footer-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 24px;
            padding-top: 10px;
            border-top: 1px solid #e2e8f0;
        }
        .footer-note {
            font-size: 10.5px;
            color: #64748b;
            vertical-align: middle;
        }
        .footer-seal-cell {
            text-align: right;
            vertical-align: middle;
            white-space: nowrap;
        }
        .seal-text {
            font-size: 11px;
            font-weight: 700;
            color: #37414A;
            vertical-align: middle;
            margin-right: 6px;
        }
        .seal-isologo {
            height: 24px;
            width: auto;
            vertical-align: middle;
        }
    </style>
</head>
<body>
    <!-- Encabezado Superior Izquierdo: Logo Corporativo de la Empresa Cliente -->
    <table class="header-table">
        <tr>
            <td>
                <?php if ($vm['cliente_logo_rel_url'] !== ''): ?>
                    <img src="<?= htmlspecialchars($vm['cliente_logo_rel_url'], ENT_QUOTES, 'UTF-8') ?>" class="logo" alt="<?= htmlspecialchars($vm['cliente_nombre_comercial'], ENT_QUOTES, 'UTF-8') ?>">
                <?php else: ?>
                    <div class="client-brand-badge"><?= htmlspecialchars($vm['cliente_nombre_comercial'], ENT_QUOTES, 'UTF-8') ?></div>
                <?php endif; ?>
                <div>
                    <strong><?= htmlspecialchars($vm['cliente_razon_social'], ENT_QUOTES, 'UTF-8') ?></strong><br>
                    RIF / ID Fiscal: <?= htmlspecialchars($vm['cliente_rif'], ENT_QUOTES, 'UTF-8') ?><br>
                    <?php if ($vm['cliente_direccion'] !== ''): ?>
                        <?= htmlspecialchars($vm['cliente_direccion'], ENT_QUOTES, 'UTF-8') ?><br>
                    <?php endif; ?>
                    Sede: <?= htmlspecialchars($vm['nombre_sede_lbl'], ENT_QUOTES, 'UTF-8') ?>
                </div>
            </td>
            <td style="text-align: right;">
                <div class="title"><?= htmlspecialchars($vm['titulo_doc'], ENT_QUOTES, 'UTF-8') ?></div>
                <p style="margin: 4px 0;"><strong>Nº de Documento:</strong> <?= htmlspecialchars($vm['codigo_documento'], ENT_QUOTES, 'UTF-8') ?></p>
                <p style="margin: 4px 0;"><strong>Fecha de Emisión:</strong> <?= htmlspecialchars($vm['fecha_emision'], ENT_QUOTES, 'UTF-8') ?></p>
                <p style="margin: 4px 0;"><strong>Fecha Vencimiento:</strong> <span style="color: #c53030; font-weight: 700;"><?= htmlspecialchars($vm['fecha_vencimiento'], ENT_QUOTES, 'UTF-8') ?></span></p>
                <p style="margin: 4px 0;"><strong>Estado:</strong> <span style="color: <?= htmlspecialchars($vm['color_estado'], ENT_QUOTES, 'UTF-8') ?>; font-weight: 700;"><?= htmlspecialchars($vm['texto_estado'], ENT_QUOTES, 'UTF-8') ?></span></p>
            </td>
        </tr>
    </table>

    <!-- Datos de la Sede y Periodo -->
    <table class="two-column">
        <tr>
            <td style="padding-right: 8px;">
                <div class="info-box">
                    <strong>DATOS DE LA SEDE / CLIENTE:</strong><br>
                    <strong>Sede / Sucursal:</strong> <?= htmlspecialchars($vm['nombre_sede_lbl'], ENT_QUOTES, 'UTF-8') ?><br>
                    <strong>Identificación (RIF/ID):</strong> <?= htmlspecialchars($vm['cliente_rif'], ENT_QUOTES, 'UTF-8') ?><br>
                    <strong>Atención a:</strong> <?= htmlspecialchars($vm['atencion_lbl'], ENT_QUOTES, 'UTF-8') ?><br>
                    <strong>Correo:</strong> <?= htmlspecialchars($vm['correo_sede_lbl'], ENT_QUOTES, 'UTF-8') ?>
                </div>
            </td>
            <td style="padding-left: 8px;">
                <div class="info-box" style="border-color: #bfdbfe; background-color: #eff6ff;">
                    <strong>DETALLE DEL PERIODO FACTURADO:</strong><br><br>
                    <span class="badge-periodo"><?= htmlspecialchars($vm['fecha_desde'], ENT_QUOTES, 'UTF-8') ?> al <?= htmlspecialchars($vm['fecha_hasta'], ENT_QUOTES, 'UTF-8') ?></span><br><br>
                    <small>Liquidación consolidada por consumo de mensajería y servicios operativos de infraestructura WhatsApp Business API.</small>
                </div>
            </td>
        </tr>
    </table>

    <!-- Estadísticas -->
    <table class="stats-table">
        <tr>
            <td>
                <strong style="color: #2563eb;">Mensajes Totales</strong>
                <div style="font-size: 15px; font-weight: 700; margin-top: 4px;"><?= number_format($vm['mensajes_totales_ord']) ?></div>
            </td>
            <td>
                <strong style="color: #16a34a;">Entregados</strong>
                <div style="font-size: 15px; font-weight: 700; margin-top: 4px;"><?= number_format($vm['tot_entregados']) ?></div>
            </td>
            <td>
                <strong style="color: #0d9488;">Gratuitos (24h)</strong>
                <div style="font-size: 15px; font-weight: 700; margin-top: 4px;"><?= number_format($vm['tot_gratuitos']) ?></div>
            </td>
            <td>
                <strong style="color: #d97706;">Facturables</strong>
                <div style="font-size: 15px; font-weight: 700; margin-top: 4px;"><?= number_format($vm['tot_pagados']) ?></div>
            </td>
        </tr>
    </table>

    <!-- Tabla A: Mensajes Facturables -->
    <div class="section-caption">A. Mensajes Facturables (Con Cargo Operativo Integrado)</div>
    <table class="items-table">
        <thead>
            <tr>
                <th>Concepto / Servicio</th>
                <th style="text-align: center; width: 110px;">Categoría</th>
                <th style="text-align: center; width: 85px;">Cantidad</th>
                <th style="text-align: right; width: 105px;">Precio Unit.</th>
                <th style="text-align: right; width: 110px;">Total (USD)</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($vm['items_pagados'] as $it): ?>
            <tr>
                <td><strong><?= htmlspecialchars($it['concepto'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                <td style="text-align: center;"><?= htmlspecialchars($it['categoria'], ENT_QUOTES, 'UTF-8') ?></td>
                <td style="text-align: center;"><?= number_format(intval($it['pagados'])) ?></td>
                <td style="text-align: right;">$<?= number_format(floatval($it['precio_unit']), 4) ?></td>
                <td style="text-align: right; font-weight: 700;">$<?= number_format(floatval($it['total_usd']), 2) ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <?php if (!empty($vm['items_gratuitos'])): ?>
    <!-- Tabla B: Mensajes Gratuitos -->
    <div class="section-caption">B. Mensajes Gratuitos (Ventana de Atención 24h — Sin Cargo)</div>
    <table class="items-table free-items">
        <thead>
            <tr>
                <th>Concepto / Servicio</th>
                <th style="text-align: center; width: 110px;">Categoría</th>
                <th style="text-align: center; width: 85px;">Cantidad</th>
                <th style="text-align: right; width: 105px;">Precio Unit.</th>
                <th style="text-align: right; width: 110px;">Total (USD)</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($vm['items_gratuitos'] as $it): ?>
            <tr>
                <td><?= htmlspecialchars($it['concepto'], ENT_QUOTES, 'UTF-8') ?></td>
                <td style="text-align: center;"><?= htmlspecialchars($it['categoria'], ENT_QUOTES, 'UTF-8') ?></td>
                <td style="text-align: center;"><?= number_format(intval($it['gratuitos'])) ?></td>
                <td style="text-align: right;">$0.0000</td>
                <td style="text-align: right;">$0.00</td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>

    <!-- Totales Finales -->
    <?php
    $htmlAbonado = floatval($vm['monto_abonado_usd'] ?? 0);
    $htmlSaldo   = floatval($vm['saldo_pendiente_usd'] ?? $vm['total']);
    $htmlEsAbonoParcial = ($htmlAbonado > 0.009 && $vm['estado_orden'] !== 'PAGADO');
    ?>
    <table class="totals-table">
        <tr>
            <td>Subtotal Servicios WABA:</td>
            <td style="text-align: right;">$<?= number_format($vm['subtotal'], 2) ?></td>
        </tr>
        <tr>
            <td>Impuestos Aplicables (0%):</td>
            <td style="text-align: right;">$<?= number_format($vm['impuesto'], 2) ?></td>
        </tr>
        <tr class="total-row">
            <td>Total Final:</td>
            <td style="text-align: right; color: <?= $htmlEsAbonoParcial ? '#1e293b' : '#E85B14' ?>;">$<?= number_format($vm['total'], 2) ?> USD</td>
        </tr>
        <?php if ($htmlEsAbonoParcial): ?>
        <tr style="background-color: #f0fdf4; color: #166534; font-weight: 700;">
            <td>Abonos Verificados:</td>
            <td style="text-align: right;">-$<?= number_format($htmlAbonado, 2) ?> USD</td>
        </tr>
        <tr class="total-row" style="background-color: #fff7ed;">
            <td style="color: #c2410c;">SALDO PENDIENTE (USD):</td>
            <td style="text-align: right; color: #E85B14;">$<?= number_format($htmlSaldo, 2) ?> USD</td>
        </tr>
        <?php endif; ?>
    </table>

    <!-- Constancia de Pago / Abono Parcial Verificado / Reporte en Revisión o Instrucciones -->
    <?php if ($vm['estado_orden'] === 'PAGADO' || $vm['estado_orden'] === 'EN_REVISION' || $htmlEsAbonoParcial): ?>
        <?php
        $htmlIsVerifiedBox = ($vm['estado_orden'] === 'PAGADO' || ($htmlEsAbonoParcial && $vm['estado_orden'] !== 'EN_REVISION'));
        $htmlBoxTitle = ($vm['estado_orden'] === 'PAGADO')
            ? 'CONSTANCIA DE PAGO REGISTRADO Y VERIFICADO'
            : (($vm['estado_orden'] === 'EN_REVISION')
                ? 'REPORTE DE PAGO (PENDIENTE POR VERIFICACIÓN DE TESORERÍA)'
                : ('CONSTANCIA DE ABONO PARCIAL VERIFICADO (SALDO PENDIENTE: $' . number_format($htmlSaldo, 2) . ' USD)'));
        ?>
        <div class="<?= $htmlIsVerifiedBox ? 'payment-receipt-box' : 'payment-review-box' ?>">
            <strong style="color: <?= $htmlIsVerifiedBox ? '#166534' : '#0369a1' ?>;">
                <?= htmlspecialchars($htmlBoxTitle, ENT_QUOTES, 'UTF-8') ?>
            </strong>
            <table style="width: 100%; margin-top: 6px; border-collapse: collapse;">
                <tr>
                    <td style="width: 68%; vertical-align: top;">
                        <p style="margin: 3px 0;"><strong>Método de Pago:</strong> <?= htmlspecialchars($vm['metodo_pago'] ?: 'No especificado', ENT_QUOTES, 'UTF-8') ?></p>
                        <p style="margin: 3px 0;"><strong>Referencia / TxID:</strong> <?= htmlspecialchars($vm['referencia_pago'] ?: 'N/A', ENT_QUOTES, 'UTF-8') ?></p>
                        <p style="margin: 3px 0;"><strong>Fecha de Pago:</strong> <?= htmlspecialchars($vm['fecha_pago'], ENT_QUOTES, 'UTF-8') ?></p>
                        <?php if ($vm['notas_pago'] !== ''): ?>
                            <p style="margin: 3px 0;"><strong>Observaciones:</strong> <?= nl2br(htmlspecialchars($vm['notas_pago'], ENT_QUOTES, 'UTF-8')) ?></p>
                        <?php endif; ?>
                    </td>
                    <td style="width: 32%; text-align: right; vertical-align: top;">
                        <?php if ($comprobante_secure_url !== '' && !$vm['comprobante_es_pdf']): ?>
                            <img src="<?= htmlspecialchars($comprobante_secure_url, ENT_QUOTES, 'UTF-8') ?>" style="max-width: 140px; max-height: 105px; border: 1px solid #cbd5e1; border-radius: 4px;" alt="Comprobante">
                        <?php endif; ?>
                    </td>
                </tr>
            </table>
        </div>
    <?php else: ?>
        <div class="payment-methods">
            <strong>INSTRUCCIONES Y MÉTODOS DE PAGO:</strong>
            <p style="margin: 5px 0 0 0;">Realice el pago antes del vencimiento indicando el documento <strong><?= htmlspecialchars($vm['codigo_documento'], ENT_QUOTES, 'UTF-8') ?></strong>. Métodos habilitados: Binance, Zelle, Pago Móvil, Transferencia Bancaria o Efectivo.</p>
        </div>
    <?php endif; ?>

    <!-- Pie Institucional: Sello Oficial "Generado por Starfi" + isologo_ni.png en esquina inferior derecha -->
    <table class="footer-table">
        <tr>
            <td class="footer-note"><?= htmlspecialchars($vm['footer_note'], ENT_QUOTES, 'UTF-8') ?></td>
            <td class="footer-seal-cell">
                <span class="seal-text">Generado por Starfi</span>
                <img src="docs/identidad_visual/logos/isologo_ni.png" class="seal-isologo" alt="Generado por Starfi">
            </td>
        </tr>
    </table>
</body>
</html>
