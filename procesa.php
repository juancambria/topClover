<?php

require __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/src/Clover.php';
require_once __DIR__ . '/src/Informes.php';

use ProyectoClover\Modulos\Informes;

/**
 * Función para armar la "key" de cada tarjeta.
 * Básicamente toma el nombre de la tarjeta y lo convierte en un número de referencia
 * según las reglas que vos definiste en el array $entidades.
 */
function armaKey($entidad, $tipo, $cuotas, $lote, $comercio)
{
    // Mapeo de nombres de tarjeta a códigos internos
    $entidades = array(
        "AMEX" => 1170, "AX QR MODO" => 1170, "CA QR MODO" => 1081, "CABAL" => 1081,
        "CBESA-MAST" => 1481, "BE QR MODO" => 1481, "JERARQUICOS" => 1580, "DM QR MODO" => 1041,
        "MA QR MODO" => 1041, "MAESTRO" => 1041, "MASTERCARD" => 1041, "MC QR MODO" => 1041,
        "MC QR CDNI" => 1041, "V3 QR CDNI" => 1091, "MC DEBIT" => 1041, "NARANJA" => 1421,
        "NATIVA MC" => 1520, "NC QR MODO" => 1520, "PLATINO" => 1021, "PLATINO VM" => 1021,
        "V1 QR MODO" => 1091, "V3 QR MODO" => 1091, "VISA DEBITO" => 1091, "VISA" => 1091,
        "TARJ. LOCAL" => 1610, "LA ZONAL" => 1510, "DINERS" => 1030, "V1 QR CDNI" => 1091,
        "MC QR APP T" => 1530, "TN QR MODO" => 1421, "PCT QR MODO" => 1530, "PCT QR CDNI" => 1530,
        "PCT QR MERC" => 1530, "PCT QR PERS" => 1530, "PCT QR NARA" => 1530, "PCT QR" => 1530,
        "PCT QR PREX" => 1530, "PCT QR UALA" => 1530, "PCT QR AGIL" => 1530, "PCT QR CLAR" => 1530,
        "PLATINO" => 1021, "PLATINO VM" => 1021
    );

    // Si la tarjeta no está en la lista → le ponemos un código "default"
    if (!isset($entidades[$entidad])) {
        return "999999"; // fallback
    }

    // Sacamos la parte clave y el flag
    $clave = substr($entidades[$entidad],0,3);
    $flag = substr($entidades[$entidad],-1,1);

    // 🚨 OJO: antes se ponía $tipo acá también (ej: C o D)
    // Eso generaba el doble "C". Lo saco de acá.
    $key = $clave."0";

    // Ajustes especiales según tarjeta/cuotas
    if ($flag == 1){
        if ($clave == 148) {
            $key = substr($key,0,-1) . ((intval($cuotas) == 1) ? "1" : ((intval($cuotas) == 4) ? "3" : "2"));
        }
        if ($clave == 104) {
            if ($entidad == "MAESTRO" OR $entidad == "MA QR MODO" ) {
                $key = substr($key,0,-1)."1"; 
            }
            if ($entidad == "MC DEBIT" OR $entidad == "DM QR MODO" ) {
                $key = substr($key,0,-1)."3"; 
            }
            if (($entidad == "MASTERCARD" OR $entidad == "MC QR MODO" ) AND intval($cuotas) == 1) {
                $key = substr($key,0,-1)."1"; 
            }
            if (($entidad == "MASTERCARD" OR $entidad == "MC QR MODO" ) AND intval($cuotas) != 1) {
                $key = substr($key,0,-1)."2"; 
            }
        }
        if ($clave == 142) {
            $key = substr($key,0,-1) . ((intval($cuotas) == 1) ? "1" : ((intval($cuotas) == 11) ? "2" : "3"));
        }
        if ($clave == 109) {
            $key = substr($key,0,-1) . ((intval($cuotas) == 1) ? "1" : "2");
        }
        if ($clave == 102) {
            if ($comercio == 55000158) {
                $key = substr($key,0,-4)."1960"; 
            }
        }
    } 

    // Agregamos el lote al final
    $key .= sprintf('%03d',$lote); 
    return $key;
}

try {
    $informes = new Informes();

    // Traemos las órdenes del día anterior
    $ordenes = $informes->ObtenerResumenOrdenes('today');

    if (!empty($ordenes)) {

        // Ordenamos por fecha
        usort($ordenes, fn($a, $b) => $a['timestamp'] <=> $b['timestamp']);

        // Armamos los arrays que van a terminar en los TXT
        $lineasResumen   = [];
        $lineasDetalle   = [];
        $erroresGraves   = [];
        $erroresLeves    = [];
        $resumenTarjetas = [];
        $contadorVentas  = 1;

        foreach ($ordenes as $orden) {
            // =======================
            // Chequeo refund total
            // =======================
            $ventaAmount = (int) ($orden['total'] ?? 0);
            $refundTotal = 0;

            if (!empty($orden['refunds'])) {
                foreach ($orden['refunds'] as $refund) {
                    $refundTotal += (int) $refund['amount'];
                }
            }

            if ($refundTotal === $ventaAmount) {
                continue; // si devolvieron todo → descartamos
            }

            // =======================
            // TXT resumen_ordenes
            // =======================
            $pv     = $orden['puntoDeVenta'] ?? '';
            $dia    = $orden['dia'] ?? '';
            $mes    = $orden['mes'] ?? '';
            $estado = ($orden['estado'] === '.ok') ? '.ok' : '.err';

            $lineasResumen[] = "{$pv}{$dia}{$mes}{$estado}";

            // =======================
            // TXT detalle de órdenes
            // =======================
            if (!empty($orden['id'])) {
                $detalles = $informes->ObtenerDetallesOrden($orden['id']);

                if (!empty($detalles)) {
                    // Variables de detalle
                    $pv2           = $detalles['puntoDeVenta'] ?? '';
                    $importe       = $detalles['total'] ?? '';
                    $dia2          = $detalles['dia'] ?? '';
                    $mes2          = $detalles['mes'] ?? '';
                    $año2          = $detalles['año'] ?? '';
                    $hora2         = $detalles['hora'] ?? '';
                    $tipoTarjeta   = $detalles['tipoTarjeta'] ?? '';
                    $nombreTarjeta = $detalles['nombreTarjeta'] ?? '';
                    $terminal      = $detalles['terminal'] ?? '';
                    $lote          = $detalles['lote'] ?? '';
                    $cuotas        = isset($detalles['cuotas']) ? str_pad($detalles['cuotas'], 3, "0", STR_PAD_LEFT) : '001';
                    $contadorStr   = str_pad($contadorVentas, 5, "0", STR_PAD_LEFT);
                    $idVenta       = $detalles['idVenta'] ?? '';

                    // Refund total en detalle
                    $ventaAmountDetalle = (int) ($detalles['total'] ?? 0);
                    $refundTotalDetalle = 0;
                    if (!empty($detalles['refunds'])) {
                        foreach ($detalles['refunds'] as $refund) {
                            $refundTotalDetalle += (int) $refund['amount'];
                        }
                    }
                    if ($refundTotalDetalle === $ventaAmountDetalle) {
                        continue;
                    }

                    // Línea base del detalle
                    $lineaBase = "{$pv2}{$importe}{$dia2}{$mes2}{$año2}{$hora2}" .
                                 "{$tipoTarjeta}{$nombreTarjeta}{$terminal}" .
                                 "{$lote}{$cuotas}{$contadorStr}{$idVenta}";

                    // =======================
                    // Manejo de errores
                    // =======================
                    $erroresPV     = [];
                    $erroresClover = [];

                    if (is_null($pv2) || $pv2 === '') {
                        $erroresPV[] = "Falta Punto de venta";
                    }

                    $otrosCampos = [
                        'Terminal'        => $terminal,
                        'Lote'            => $lote,
                        'ID de venta'     => $idVenta,
                        'Tipo de tarjeta' => $tipoTarjeta,
                        'Nombre tarjeta'  => trim($nombreTarjeta),
                        'Día'             => $dia2,
                        'Mes'             => $mes2,
                        'Hora'            => $hora2,
                        'Cuotas'          => $cuotas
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

                    // Refunds parciales (los marcamos aparte)
                    if (!empty($detalles['refunds'])) {
                        foreach ($detalles['refunds'] as $refund) {
                            $importeRefund = str_pad(number_format($refund['amount'] / 100, 2, '', ''), 10, "0", STR_PAD_LEFT);
                            $lineaRefund = "{$pv2}-{$importeRefund}{$dia2}{$mes2}{$año2}{$hora2}" .
                                           "{$tipoTarjeta}{$nombreTarjeta}{$terminal}" .
                                           "{$lote}{$cuotas}{$contadorStr}{$idVenta} | Registro con devolucion";
                            $destino[] = $lineaRefund;
                        }
                    }

                    // =======================
                    // Resumen tarjetas
                    // =======================
                    $sucursal   = $detalles['sucursal'] ?? '';
                    $fecha      = ($detalles['dia'] ?? '').($detalles['mes'] ?? '').($detalles['año'] ?? '');
                    $keyTarjeta = armaKey($nombreTarjeta, $tipoTarjeta, $cuotas, $lote, $sucursal);

                    $groupKey = "{$sucursal}|{$fecha}|{$terminal}|{$tipoTarjeta}|{$keyTarjeta}|{$lote}";
                    if (!isset($resumenTarjetas[$groupKey])) {
                        $resumenTarjetas[$groupKey] = 0;
                    }
                    $resumenTarjetas[$groupKey] += (int)($detalles['total'] ?? 0);

                    $contadorVentas++;
                }
            }
        }

        // =======================
        // Guardar archivos
        // =======================
        file_put_contents(__DIR__ . '/resumen_ordenes.txt', implode(PHP_EOL, $lineasResumen));
        file_put_contents(__DIR__ . '/resumen_detalle_ordenes.txt', implode(PHP_EOL, $lineasDetalle));
        file_put_contents(__DIR__ . '/errores_graves.txt', implode(PHP_EOL, $erroresGraves));
        file_put_contents(__DIR__ . '/errores_leves.txt', implode(PHP_EOL, $erroresLeves));

        // Guardar resumen_tarjetas
        $lineasTarjetas = [];
        foreach ($resumenTarjetas as $k => $importe) {
            list($sucursal, $fecha, $terminal, $tipo, $keyTarjeta, $lote) = explode("|", $k);
            $lineasTarjetas[] = "{$sucursal}+{$fecha}+{$terminal}+{$tipo}+{$keyTarjeta}+{$lote}+{$importe}";
        }
        file_put_contents(__DIR__ . '/resumen_tarjetas.txt', implode(PHP_EOL, $lineasTarjetas));

        echo "Archivos TXT generados correctamente.\n";

    } else {
        echo "No se encontraron órdenes para procesar.\n";
    }

} catch (\Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
