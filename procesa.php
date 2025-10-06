<?php

require __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/src/Clover.php';
require_once __DIR__ . '/src/Informes.php';

use ProyectoClover\Modulos\Informes;

try {
    $informes = new Informes();

    // <-- Cambiá la fecha aquí si querés procesar otro día:
    $fechaParaProcesar = '2025-10-02';

    $ordenes = $informes->ObtenerResumenOrdenes($fechaParaProcesar);

    if (!empty($ordenes)) {
        // Delegamos todo el procesamiento y la generación de archivos a la clase Informes
        $informes->generarArchivosResumen($ordenes);

        echo "Archivos TXT generados correctamente.\n";
    } else {
        echo "No se encontraron órdenes para procesar.\n";
    }

} catch (\Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
