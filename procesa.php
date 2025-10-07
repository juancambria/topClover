<?php

require __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/src/Clover.php';
require_once __DIR__ . '/src/Informes.php';

use ProyectoClover\Modulos\Informes;

try {
    $informes = new Informes();

    // === CONFIGURACIÓN DE FECHA Y DÍAS A PROCESAR === //
    $zonaHoraria = new DateTimeZone('America/Argentina/Buenos_Aires');
    $hoy = new DateTime('now', $zonaHoraria);
    $diaSemana = (int) $hoy->format('N'); // 1=Lunes, 7=Domingo

    $fechasParaProcesar = [];

    // === EXCEPCIONES DE FERIADOS === //
    $dia = $hoy->format('d');
    $mes = $hoy->format('m');

    if ($dia == '02' && $mes == '05') {
        // el dia 2 de mayo, al procesar, traera las ventas del dia 30 de abril
        $fecha = (clone $hoy)->setDate((int)$hoy->format('Y'), 4, 30);
        $fechasParaProcesar = [$fecha->format('Y-m-d')];
    } elseif ($dia == '26' && $mes == '12') {
        //el dia 26 de diciembre, al procesar, traera las ventas del dia 24 de diciembre
        $fecha = (clone $hoy)->setDate((int)$hoy->format('Y'),112, 24);
        $fechaParaProcesar = [$fecha->format('Y-m-d')];
    } elseif ($dia == '02' && $mes == '01') {
        // el dia 2 de enero, al procesar, traera las ventas del dia 31 de diciembre del año anterior
        $fecha = (clone $hoy)->modify('last year')->setDate((int)$hoy->format('Y') -1, 12, 31);
        $fechasParaProcesar = [$fecha->format('Y-m-d')];
    } else {
        if ($diaSemana === 1) {
            //Si el programa se ejecuta el dia 1 de la semana, es decir, un lunes, procesara las ventas del sabado y domingo haciendo un tratamiento especifico en guardarArchivos
            $sabado = (clone $hoy)->modify('-2 days')->format('Y-m-d');
            $domgino = (clone $hoy)->modify('-1 day')->format('Y-m-d)');
            $fechasParaProcesar = [$sabado, $domingo];
        } else {
            //Cualquier otro dia que se ejecute el programa, procesara y traera en los .txt las ventas del dia anterior
            $ayer = (clone $hoy)->modify('-1 day')->format('Y-m-d');
            $fechasParaProcesar = [$ayer];
        }
    }

    // === PROCESAR TODAS LAS FECHAS === //
    foreach ($fechasParaProcesar as $fechaParaProcesar) {
        echo "Procesando ventas del día {$fechaParaProcesar}...\n";

        $ordenes = $informes->generarArchivosResumen($ordenes, $fechaParaProcesar);

        if (!empty($ordenes)) {
            // Le pasamos la fecha para que los archivos tengan esa fecha
            $informes->generarArchivosResumen($ordenes, $fechaParaProcesar);
            echo "Archivos generados correctamente para {$fechaParaProcesar}.\n";
        } else {
            echo "No se encontraron órdenes para procesar el {$fechaParaProcesar}.\n";
        }
    }

} catch (\Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
