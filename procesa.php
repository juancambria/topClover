<?php

require __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/src/Clover.php';
require_once __DIR__ . '/src/Informes.php';

use ProyectoClover\Modulos\Informes;

try {
    $informes = new Informes();
    // cambiar 'today' por 'yesterday' 
    $ordenes = $informes->ObtenerResumenOrdenes('today'); 

    if (!empty($ordenes)) {
        // Ordenar cronológicamente
        usort($ordenes, fn($a, $b) => $a['timestamp'] <=> $b['timestamp']);

        $lineasResumen   = [];
        $lineasDetalle   = [];
        $erroresGraves   = [];
        $erroresLeves    = [];
        $contadorVentas  = 1;

        foreach ($ordenes as $orden) {

            // ===== Verificar refund total antes de procesar resumen =====
            $ventaAmount = (int) ($orden['total'] ?? 0);
            $refundTotal = 0;
            if (!empty($orden['refunds'])) {
                foreach ($orden['refunds'] as $refund) {
                    $refundTotal += (int) $refund['amount'];
                }
            }
            if ($refundTotal === $ventaAmount) {
                // Refund total → descartamos la orden completamente
                continue;
            }

            // ======= Archivo 1: resumen simple =======
            $pv     = $orden['puntoDeVenta'] ?? '';
            $dia    = $orden['dia'] ?? '';
            $mes    = $orden['mes'] ?? '';
            $estado = ($orden['estado'] === '.ok') ? '.ok' : '.err';
            $lineasResumen[] = "{$pv}{$dia}{$mes}{$estado}";

            // ======= Archivo 2: detalle =======
            if (!empty($orden['id'])) {
                $detalles = $informes->ObtenerDetallesOrden($orden['id']);
                if (!empty($detalles)) {
                    $pv2    = $detalles['puntoDeVenta'] ?? '';
                    $importe = $detalles['total'] ?? '';
                    $dia2   = $detalles['dia'] ?? '';
                    $mes2   = $detalles['mes'] ?? '';
                    $año2   = $detalles['año'] ?? '';
                    $hora2  = $detalles['hora'] ?? '';
                    $tipoTarjeta   = $detalles['tipoTarjeta'] ?? '';
                    $nombreTarjeta = $detalles['nombreTarjeta'] ?? '';
                    $terminal      = $detalles['terminal'] ?? '';
                    $lote          = $detalles['lote'] ?? '';
                    $cuotas        = isset($detalles['cuotas']) ? str_pad($detalles['cuotas'], 3, "0", STR_PAD_LEFT) : '001';
                    $contadorStr   = str_pad($contadorVentas, 5, "0", STR_PAD_LEFT);
                    $idVenta       = $detalles['idVenta'] ?? '';

                    // ===== Verificamos refund total también para detalle =====
                    $ventaAmountDetalle = (int) ($detalles['total'] ?? 0);
                    $refundTotalDetalle = 0;
                    if (!empty($detalles['refunds'])) {
                        foreach ($detalles['refunds'] as $refund) {
                            $refundTotalDetalle += (int) $refund['amount'];
                        }
                    }
                    if ($refundTotalDetalle === $ventaAmountDetalle) {
                        continue; // no procesamos detalle si refund total
                    }

                    // ======= si no fue refund total, seguimos procesando detalle =======
                    $lineaBase = "{$pv2}{$importe}{$dia2}{$mes2}{$año2}{$hora2}" .
                                 "{$tipoTarjeta}{$nombreTarjeta}{$terminal}" .
                                 "{$lote}{$cuotas}{$contadorStr}{$idVenta}";

                    // ===== Clasificación de errores =====
                    $erroresPV     = [];
                    $erroresClover = [];

                    if (is_null($pv2) || $pv2 === '') {
                        $erroresPV[] = "Falta Punto de venta";
                    }

                    $otrosCampos = [
                        'Terminal'       => $terminal,
                        'Lote'           => $lote,
                        'ID de venta'    => $idVenta,
                        'Tipo de tarjeta'=> $tipoTarjeta,
                        'Nombre tarjeta' => trim($nombreTarjeta),
                        'Día'            => $dia2,
                        'Mes'            => $mes2,
                        'Hora'           => $hora2,
                        'Cuotas'         => $cuotas
                    ];

                    foreach ($otrosCampos as $nombre => $valor) {
                        if (is_null($valor) || $valor === '') {
                            $erroresClover[] = "Falta {$nombre}";
                        }
                    }

                    $detalleError = $lineaBase;
                    if (!empty($erroresPV) || !empty($erroresClover)) {
                        $detalleError .= " | ";
                        if (!empty($erroresPV)) {
                            $detalleError .= implode(", ", $erroresPV) . " (Problema en BD)";
                        }
                        if (!empty($erroresPV) && !empty($erroresClover)) {
                            $detalleError .= " | ";
                        }
                        if (!empty($erroresClover)) {
                            $detalleError .= implode(", ", $erroresClover) . " (Problema en Clover)";
                        }
                    }

                    // Clasificación Grave/Leve
                    $graves = in_array("Falta Punto de venta", $erroresPV, true) ||
                              in_array("Falta Terminal", $erroresClover, true) ||
                              in_array("Falta Lote", $erroresClover, true);

                    if ($graves) {
                        $erroresGraves[] = $detalleError;
                        $destino = &$erroresGraves;
                    } elseif (!empty($erroresPV) || !empty($erroresClover)) {
                        $erroresLeves[] = $detalleError;
                        $destino = &$erroresLeves;
                    } else {
                        $lineasDetalle[] = $lineaBase;
                        $destino = &$lineasDetalle;
                    }

                    // ===== Refunds parciales sí se escriben =====
                    if (!empty($detalles['refunds'])) {
                        foreach ($detalles['refunds'] as $refund) {
                            $importeRefund = str_pad(number_format($refund['amount'] / 100, 2, '', ''), 10, "0", STR_PAD_LEFT);
                            $lineaRefund = "{$pv2}-{$importeRefund}{$dia2}{$mes2}{$año2}{$hora2}" .
                                           "{$tipoTarjeta}{$nombreTarjeta}{$terminal}" .
                                           "{$lote}{$cuotas}{$contadorStr}{$idVenta} | Registro con devolucion";
                            $destino[] = $lineaRefund;
                        }
                    }

                    $contadorVentas++;
                }
            }
        }

        // ===== Guardar archivos =====
        file_put_contents(__DIR__ . '/resumen_ordenes.txt', implode(PHP_EOL, $lineasResumen));
        file_put_contents(__DIR__ . '/resumen_detalle_ordenes.txt', implode(PHP_EOL, $lineasDetalle));
        file_put_contents(__DIR__ . '/errores_graves.txt', implode(PHP_EOL, $erroresGraves));
        file_put_contents(__DIR__ . '/errores_leves.txt', implode(PHP_EOL, $erroresLeves));

        echo "Archivos TXT generados correctamente.\n";

    } else {
        echo "No se encontraron órdenes para procesar.\n";
    }

} catch (\Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
