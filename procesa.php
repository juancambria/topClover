<?php

require __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/src/Clover.php';
require_once __DIR__ . '/src/Informes.php';

use ProyectoClover\Modulos\Informes;

try {
    $informes = new Informes();

    //CONFIGURACIÓN DE FECHA Y DÍAS A PROCESAR
    $zonaHoraria = new DateTimeZone('America/Argentina/Buenos_Aires');
    $hoy = new DateTime('now', $zonaHoraria);
    $diaSemana = (int) $hoy->format('N'); // 1=Lunes, 7=Domingo

    $fechasParaProcesar = [];
    //EXCEPCIONES DE FERIADOS Y DÍAS ESPECIALES
    if (empty($fechasParaProcesar)) { 
        $dia = $hoy->format('d');
        $mes = $hoy->format('m');

        switch ("$dia-$mes") {

            //Si hoy es 2 de mayo, procesamos el 30 de abril
            case '02-05':
                $fecha = (clone $hoy)->setDate((int)$hoy->format('Y'), 4, 30);
                $fechasParaProcesar = [$fecha->format('Y-m-d')];
                break;

            //Si hoy es 26 de diciembre, procesamos el 24 de diciembre
            case '26-12':
                $fecha = (clone $hoy)->setDate((int)$hoy->format('Y'), 12, 24);
                $fechasParaProcesar = [$fecha->format('Y-m-d')];
                break;

            //Si hoy es 2 de enero, procesamos el 31 de diciembre del año anterior
            case '02-01':
                $fecha = (clone $hoy)->modify('-1 year')->setDate((int)$hoy->format('Y') - 1, 12, 31);
                $fechasParaProcesar = [$fecha->format('Y-m-d')];
                break;

            //En cualquier otro caso, se evalúa el día de la semana
            default:
                if ($diaSemana === 1) {
                    // Si es lunes, procesamos sábado y domingo
                    $sabado  = (clone $hoy)->modify('-2 days')->format('Y-m-d');
                    $domingo = (clone $hoy)->modify('-1 day')->format('Y-m-d');
                    $fechasParaProcesar = [$sabado, $domingo];
                } else {
                    // Si es cualquier otro día, procesamos solo el día anterior
                    $ayer = (clone $hoy)->modify('-1 day')->format('Y-m-d');
                    $fechasParaProcesar = [$ayer];
                }
                break;
        }
    }

    //PROCESAR TODAS LAS FECHAS
    foreach ($fechasParaProcesar as $fechaParaProcesar) {
        echo "Procesando ventas del día {$fechaParaProcesar}...\n";

        // Obtener las órdenes desde Clover
        $ordenes = $informes->ObtenerResumenOrdenes($fechaParaProcesar);

        echo "Total de órdenes obtenidas: " . count($ordenes) . "\n";
        // Validar resultado antes de generar archivos
        if (!empty($ordenes)) {
            $informes->generarArchivosResumen($ordenes, $fechaParaProcesar);
            echo "Archivos generados correctamente para {$fechaParaProcesar}.\n";
        } else {
            echo "No se encontraron órdenes para procesar el {$fechaParaProcesar}.\n";
        }
    }

} catch (\Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
