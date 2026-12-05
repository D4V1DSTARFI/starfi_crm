<?php
/**
 * cron_waba_billing.php
 * Motor Automatizado de Ciclo Dual de Facturación WABA [OT Desglosada 1/5 — STARFI CRM]:
 *  1) Cierre periódico programado automático (`MENSUAL` / `QUINCENAL`) según día de corte de cada sede.
 *  2) Corte anticipado por superación de umbral (`limite_facturacion > 0`).
 *  3) Cálculo automático de `fecha_vencimiento` según `dias_gracia` y aviso automático WhatsApp/Correo al emitir.
 *  4) Avisos preventivos automáticos WhatsApp/Correo antes del vencimiento (`dias_aviso_previo` / `aviso_por_vencer_enviado`).
 *  5) Barrido automático de control preventivo de mora (`SUSPENDIDA_POR_MORA` / reactivación `AL_DIA`).
 *
 * Cumplimiento estricto QA-STD-GLOBAL-2.1: CLI-only en ejecución directa, 100% mysqli_prepare(), registrar_auditoria().
 */

if (!defined('WABA_CRON_LIB_ONLY') && PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

@ini_set('display_errors', '0');
date_default_timezone_set('America/Caracas');
if (!defined('WABA_BILLING_LIB_ONLY')) {
    define('WABA_BILLING_LIB_ONLY', true);
}

require_once __DIR__ . '/core/audit.php';
require_once __DIR__ . '/core/services/WabaBillingGuardService.php';
require_once __DIR__ . '/modules/waba_ordenes/back_waba_ordenes.php';

if (!function_exists('starfi_run_waba_billing_cycle')) {
    /**
     * Ejecuta el ciclo dual completo de facturación automática, avisos pre-vencimiento y evaluación de mora.
     *
     * @param mysqli $con             Conexión activa al núcleo CRM.
     * @param string $todayOverride   Fecha YYYY-MM-DD opcional para pruebas deterministas.
     * @param int    $onlySedeId      Si > 0, restringe la evaluación únicamente a esa sede.
     * @param bool   $verbose         Si true, imprime traza de consola CLI.
     * @return array Resumen estructurado de la ejecución.
     */
    function starfi_run_waba_billing_cycle(
        mysqli $con,
        string $todayOverride = '',
        int $onlySedeId = 0,
        bool $verbose = false
    ): array {
        ensureWabaBillingSchema($con);

        $hoyYmd = ($todayOverride !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $todayOverride))
            ? $todayOverride
            : date('Y-m-d');
        $ayerYmd = date('Y-m-d', strtotime($hoyYmd . ' - 1 day'));

        if ($verbose) {
            echo "Iniciando Ciclo Automático Dual de Facturación WABA ({$hoyYmd})...\n";
        }

        // 1. Consultar todas las sedes activas con línea WhatsApp activa (o sede puntual en modo test)
        if ($onlySedeId > 0) {
            $stmtSedes = $con->prepare(
                "SELECT DISTINCT s.id AS id_sede, s.nombre_sede
                 FROM sedes s
                 LEFT JOIN lineas_whatsapp l ON l.id_sede = s.id
                 WHERE s.id = ?
                 LIMIT 1"
            );
            if ($stmtSedes) {
                $stmtSedes->bind_param('i', $onlySedeId);
            }
        } else {
            $estadoActivo = 'ACTIVO';
            $stmtSedes = $con->prepare(
                "SELECT DISTINCT s.id AS id_sede, s.nombre_sede
                 FROM sedes s
                 JOIN lineas_whatsapp l ON l.id_sede = s.id
                 WHERE s.estado = ? AND l.estado = ?
                 ORDER BY s.id ASC"
            );
            if ($stmtSedes) {
                $stmtSedes->bind_param('ss', $estadoActivo, $estadoActivo);
            }
        }

        $sedesRows = [];
        if ($stmtSedes) {
            if (@$stmtSedes->execute()) {
                $resS = $stmtSedes->get_result();
                while ($resS && ($rowS = $resS->fetch_assoc())) {
                    $sedesRows[] = $rowS;
                }
            }
            $stmtSedes->close();
        }

        $summary = [
            'fecha_ejecucion'          => $hoyYmd,
            'sedes_evaluadas'          => 0,
            'ordenes_periodicas'       => 0,
            'ordenes_umbral'           => 0,
            'ordenes_generadas'        => 0,
            'avisos_por_vencer'        => 0,
            'sedes_suspendidas_mora'   => 0,
            'ordenes_detalle'          => [],
        ];

        foreach ($sedesRows as $sRow) {
            $summary['sedes_evaluadas']++;
            $idSede = intval($sRow['id_sede']);
            $nomSede = (string)($sRow['nombre_sede'] ?? ('Sede #' . $idSede));
            $cfg = WabaBillingGuardService::getSedeBillingConfig($con, $idSede);
            $ciclo = $cfg['ciclo_corte'];
            $limite = floatval($cfg['limite_facturacion']);

            if ($verbose) {
                echo "Revisando {$nomSede} (#{$idSede}) — Ciclo: {$ciclo} (día {$cfg['dia_corte']}) | Umbral: \$" . number_format($limite, 2) . " USD\n";
            }

            // -----------------------------------------------------------------
            // A. CIERRE PERIÓDICO PROGRAMADO (MENSUAL / QUINCENAL)
            // -----------------------------------------------------------------
            if (in_array($ciclo, ['MENSUAL', 'QUINCENAL'], true)) {
                $windows = WabaBillingGuardService::computeClosedPeriodicWindows($cfg, $hoyYmd);
                foreach ($windows as $win) {
                    $slices = WabaBillingGuardService::resolveUnbilledSlices($con, $idSede, $win['desde'], $win['hasta']);
                    foreach ($slices as $slice) {
                        $concPer = conciliar_consumo_sede($con, $idSede, $slice['desde'], $slice['hasta']);
                        if (($concPer['status'] ?? '') !== 'success') {
                            continue;
                        }
                        $montoPer = floatval($concPer['costo_final'] ?? 0);
                        $volPer   = intval($concPer['mensajes_totales'] ?? 0);
                        if ($montoPer <= 0 || $volPer <= 0) {
                            continue;
                        }

                        $resEmit = emitir_orden_sede(
                            $con,
                            $idSede,
                            $slice['desde'],
                            $slice['hasta'],
                            null,
                            $win['tipo_corte'],
                            $hoyYmd
                        );
                        if (($resEmit['status'] ?? '') === 'success') {
                            $summary['ordenes_periodicas']++;
                            $summary['ordenes_generadas']++;
                            $summary['ordenes_detalle'][] = $resEmit;

                            registrar_auditoria(
                                'waba_ordenes',
                                'CRON_CIERRE_PERIODICO_WABA',
                                "Orden periódica ({$win['tipo_corte']}) #{$resEmit['id_orden']} emitida automáticamente para {$nomSede} ({$slice['desde']} al {$slice['hasta']}, vence {$resEmit['fecha_vencimiento']})",
                                null,
                                [
                                    'id_orden'          => $resEmit['id_orden'],
                                    'codigo_orden'      => $resEmit['codigo_orden'] ?? null,
                                    'id_sede'           => $idSede,
                                    'tipo_corte'        => $win['tipo_corte'],
                                    'fecha_desde'       => $slice['desde'],
                                    'fecha_hasta'       => $slice['hasta'],
                                    'fecha_vencimiento' => $resEmit['fecha_vencimiento'] ?? null,
                                    'monto_total'       => $resEmit['monto_total'],
                                ],
                                $con,
                                null,
                                $idSede
                            );

                            if ($verbose) {
                                echo " - [CIERRE {$win['tipo_corte']}] Orden #{$resEmit['id_orden']} generada (\${$resEmit['monto_total']} USD, vence {$resEmit['fecha_vencimiento']}).\n";
                            }
                        }
                    }
                }
            }

            // -----------------------------------------------------------------
            // B. CORTE ANTICIPADO POR UMBRAL (limite_facturacion > 0)
            // -----------------------------------------------------------------
            if ($limite > 0) {
                $minFechaReal = WabaBillingGuardService::getEarliestBillableDate($con, $idSede, $ayerYmd);
                if ($minFechaReal <= $ayerYmd) {
                    $umbralSlices = WabaBillingGuardService::resolveUnbilledSlices($con, $idSede, $minFechaReal, $ayerYmd);
                    $slicesConConsumo = [];
                    $costoBaseAcum = 0.0;
                    $montoEstUmb   = 0.0;

                    foreach ($umbralSlices as $uSlice) {
                        $concUmb = conciliar_consumo_sede($con, $idSede, $uSlice['desde'], $uSlice['hasta']);
                        if (($concUmb['status'] ?? '') === 'success') {
                            $cBaseSl  = floatval($concUmb['costo_meta'] ?? 0);
                            $cFinalSl = floatval($concUmb['costo_final'] ?? 0);
                            $volSl    = intval($concUmb['mensajes_totales'] ?? 0);
                            if ($cFinalSl > 0 && $volSl > 0) {
                                $costoBaseAcum += $cBaseSl;
                                $montoEstUmb   += $cFinalSl;
                                $slicesConConsumo[] = $uSlice;
                            }
                        }
                    }

                    if ($verbose && !empty($slicesConConsumo)) {
                        echo " - Consumo acumulado no facturado ({$minFechaReal} al {$ayerYmd}): Base \$" . number_format($costoBaseAcum, 2) . " / Final \$" . number_format($montoEstUmb, 2) . "\n";
                    }

                    if ($costoBaseAcum >= $limite && $montoEstUmb > 0) {
                        foreach ($slicesConConsumo as $uSliceEmit) {
                            $resUmb = emitir_orden_sede(
                                $con,
                                $idSede,
                                $uSliceEmit['desde'],
                                $uSliceEmit['hasta'],
                                null,
                                'UMBRAL',
                                $hoyYmd
                            );
                            if (($resUmb['status'] ?? '') === 'success') {
                                $summary['ordenes_umbral']++;
                                $summary['ordenes_generadas']++;
                                $summary['ordenes_detalle'][] = $resUmb;

                                registrar_auditoria(
                                    'waba_ordenes',
                                    'CRON_EMISION_ORDEN_WABA',
                                    "Orden automática por umbral #{$resUmb['id_orden']} emitida para {$nomSede} ({$uSliceEmit['desde']} al {$uSliceEmit['hasta']}, vence {$resUmb['fecha_vencimiento']})",
                                    null,
                                    [
                                        'id_orden'          => $resUmb['id_orden'],
                                        'codigo_orden'      => $resUmb['codigo_orden'] ?? null,
                                        'id_sede'           => $idSede,
                                        'tipo_corte'        => 'UMBRAL',
                                        'fecha_desde'       => $uSliceEmit['desde'],
                                        'fecha_hasta'       => $uSliceEmit['hasta'],
                                        'fecha_vencimiento' => $resUmb['fecha_vencimiento'] ?? null,
                                        'monto_total'       => $resUmb['monto_total'],
                                    ],
                                    $con,
                                    null,
                                    $idSede
                                );

                                if ($verbose) {
                                    echo " - [CORTE UMBRAL] Orden #{$resUmb['id_orden']} generada (\${$resUmb['monto_total']} USD, vence {$resUmb['fecha_vencimiento']}).\n";
                                }
                            }
                        }
                    }
                }
            }

            // -----------------------------------------------------------------
            // C. AVISO AUTOMÁTICO ANTES DE VENCER (dias_aviso_previo)
            // -----------------------------------------------------------------
            $diasAviso = max(1, intval($cfg['dias_aviso_previo'] ?? 2));
            $limiteAvisoYmd = date('Y-m-d', strtotime($hoyYmd . ' + ' . $diasAviso . ' days'));
            $colsOrd = starfi_waba_table_columns($con, 'waba_ordenes_cobro');
            $montoColSql = isset($colsOrd['monto_total']) ? 'COALESCE(monto_total, 0)' : 'COALESCE(monto_total_usd, 0)';

            if (isset($colsOrd['fecha_vencimiento']) && isset($colsOrd['aviso_por_vencer_enviado'])) {
                $stmtProx = $con->prepare(
                    "SELECT id, fecha_desde, fecha_hasta, DATE(fecha_vencimiento) AS fecha_vencimiento, {$montoColSql} AS monto_ord
                     FROM waba_ordenes_cobro
                     WHERE id_sede = ?
                       AND estado = 'PENDIENTE'
                       AND IFNULL(aviso_por_vencer_enviado, 0) = 0
                       AND fecha_vencimiento IS NOT NULL
                       AND DATE(fecha_vencimiento) >= ?
                       AND DATE(fecha_vencimiento) <= ?
                     ORDER BY fecha_vencimiento ASC"
                );
                $proxRows = [];
                if ($stmtProx) {
                    $stmtProx->bind_param('iss', $idSede, $hoyYmd, $limiteAvisoYmd);
                    if (@$stmtProx->execute()) {
                        $rPx = $stmtProx->get_result();
                        while ($rPx && ($rpx = $rPx->fetch_assoc())) {
                            $proxRows[] = $rpx;
                        }
                    }
                    $stmtProx->close();
                }

                foreach ($proxRows as $px) {
                    $idOrdPx = intval($px['id']);
                    $vencPx  = (string)$px['fecha_vencimiento'];
                    $montoPx = floatval($px['monto_ord'] ?? 0);
                    $enviadoAviso = starfi_notify_waba_order(
                        $con,
                        $idOrdPx,
                        $idSede,
                        (string)$px['fecha_desde'],
                        (string)$px['fecha_hasta'],
                        $montoPx,
                        '',
                        true,
                        $vencPx,
                        'POR_VENCER'
                    );

                    // Marcar aviso_por_vencer_enviado = 1 ÚNICAMENTE cuando $enviadoAviso > 0 (permite reintentos ante fallos transitorios)
                    if ($enviadoAviso > 0) {
                        $stmtMarkPx = $con->prepare(
                            "UPDATE waba_ordenes_cobro
                             SET aviso_por_vencer_enviado = 1,
                                 fecha_aviso_por_vencer = NOW(),
                                 notificacion_enviada = COALESCE(notificacion_enviada, 0) + ?
                             WHERE id = ?"
                        );
                        if ($stmtMarkPx) {
                            $stmtMarkPx->bind_param('ii', $enviadoAviso, $idOrdPx);
                            @$stmtMarkPx->execute();
                            $stmtMarkPx->close();
                        }
                        $summary['avisos_por_vencer']++;

                        registrar_auditoria(
                            'waba_ordenes',
                            'AVISO_ORDEN_POR_VENCER',
                            "Aviso preventivo de vencimiento enviado para orden #{$idOrdPx} en {$nomSede} (vence {$vencPx})",
                            ['id_orden' => $idOrdPx, 'aviso_por_vencer_enviado' => 0],
                            ['id_orden' => $idOrdPx, 'aviso_por_vencer_enviado' => 1, 'fecha_vencimiento' => $vencPx, 'notificado' => $enviadoAviso],
                            $con,
                            null,
                            $idSede
                        );

                        if ($verbose) {
                            echo " - [AVISO POR VENCER] Orden #{$idOrdPx} (vence {$vencPx}) notificada al gerente.\n";
                        }
                    } else {
                        if ($verbose) {
                            echo " - [AVISO PENDIENTE REINTENTO] Orden #{$idOrdPx} sin destinatarios entregados; se reintentará en el próximo ciclo.\n";
                        }
                    }
                }
            }

            // -----------------------------------------------------------------
            // D. EVALUACIÓN AUTOMÁTICA DE BLOQUEO PREVENTIVO POR MORA
            // -----------------------------------------------------------------
            $moraEval = WabaBillingGuardService::evaluateAndSyncSedeMoraStatus($con, $idSede, null, $hoyYmd);
            if (!empty($moraEval['suspendida_por_mora'])) {
                $summary['sedes_suspendidas_mora']++;
                if ($verbose) {
                    echo " - [MORA ACTIVA] {$nomSede} en estado SUSPENDIDA_POR_MORA (\${$moraEval['deuda_vencida_usd']} USD vencidos).\n";
                }
            }
        }

        registrar_auditoria(
            'waba_ordenes',
            'CRON_REVISION_FACTURACION_WABA',
            "Ciclo dual WABA ejecutado ({$summary['sedes_evaluadas']} sedes, {$summary['ordenes_generadas']} órdenes emitidas, {$summary['avisos_por_vencer']} avisos pre-vencimiento, {$summary['sedes_suspendidas_mora']} sedes en mora).",
            null,
            [
                'fecha_ejecucion'        => $hoyYmd,
                'sedes_evaluadas'        => $summary['sedes_evaluadas'],
                'ordenes_periodicas'     => $summary['ordenes_periodicas'],
                'ordenes_umbral'         => $summary['ordenes_umbral'],
                'ordenes_generadas'      => $summary['ordenes_generadas'],
                'avisos_por_vencer'      => $summary['avisos_por_vencer'],
                'sedes_suspendidas_mora' => $summary['sedes_suspendidas_mora'],
            ],
            $con,
            null,
            $onlySedeId > 0 ? $onlySedeId : null
        );

        if ($verbose) {
            echo "Ciclo dual finalizado: {$summary['ordenes_generadas']} órdenes generadas, {$summary['avisos_por_vencer']} avisos pre-vencimiento, {$summary['sedes_suspendidas_mora']} sedes en mora.\n";
        }

        return $summary;
    }
}

if (defined('WABA_CRON_LIB_ONLY') && WABA_CRON_LIB_ONLY === true) {
    return;
}

$con = getDbConnection();
if (!$con) {
    echo "Error de conexión a la base de datos.\n";
    exit(1);
}

starfi_run_waba_billing_cycle($con, '', 0, true);
