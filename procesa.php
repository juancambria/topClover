<?php

require __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/src/Clover.php';
require_once __DIR__ . '/src/Informes.php';

use ProyectoClover\Modulos\Informes;

try {
    // === Cargar variables desde el .env manualmente (solo una vez) === //
    $envFile = __DIR__ . '/src/../.env';
    if (!file_exists($envFile)) {
        throw new \RuntimeException(".env no encontrado en $envFile");
    }

    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if ($line && $line[0] !== '#') {
            putenv(trim($line));
        }
    }

    // === Leer lista de sucursales === //
    $listaSucursales = explode(',', getenv('SUCURSALES') ?: '');
    if (empty($listaSucursales)) {
        throw new \RuntimeException("No se definieron sucursales en el .env (ej: SUCURSALES=SUC01,SUC25)");
    }

    // === Configuración de fecha y días a procesar === //
    $zonaHoraria = new DateTimeZone('America/Argentina/Buenos_Aires');
    $hoy = new DateTime('now', $zonaHoraria);
    $diaSemana = (int) $hoy->format('N');

    $fechasParaProcesar = [];
    if (empty($fechasParaProcesar)) {
        $dia = $hoy->format('d');
        $mes = $hoy->format('m');

        switch ("$dia-$mes") {
            case '02-05':
                $fecha = (clone $hoy)->setDate((int)$hoy->format('Y'), 4, 30);
                $fechasParaProcesar = [$fecha->format('Y-m-d')];
                break;
            case '26-12':
                $fecha = (clone $hoy)->setDate((int)$hoy->format('Y'), 12, 24);
                $fechasParaProcesar = [$fecha->format('Y-m-d')];
                break;
            case '02-01':
                $fecha = (clone $hoy)->modify('-1 year')->setDate((int)$hoy->format('Y') - 1, 12, 31);
                $fechasParaProcesar = [$fecha->format('Y-m-d')];
                break;
            default:
                if ($diaSemana === 1) {
                    $sabado  = (clone $hoy)->modify('-2 days')->format('Y-m-d');
                    $domingo = (clone $hoy)->modify('-1 day')->format('Y-m-d');
                    $fechasParaProcesar = [$sabado, $domingo];
                } else {
                    $ayer = (clone $hoy)->modify('-1 day')->format('Y-m-d');
                    $fechasParaProcesar = [$ayer];
                }
                break;
        }
    }

    // === Procesar cada sucursal === //
    foreach ($listaSucursales as $sucursal) {
        $sucursal = trim($sucursal);
        echo "\n===============================\n";
        echo "Procesando sucursal: {$sucursal}\n";
        echo "===============================\n";

        $token   = getenv("{$sucursal}_TOKEN");
        $mid     = getenv("{$sucursal}_MID");
        $baseUrl = getenv('CLOVER_BASE_URL') ?: 'https://api.la.clover.com/v3/merchants';

        if (empty($token) || empty($mid)) {
            echo "⚠️  Sucursal {$sucursal} no tiene credenciales completas en el .env, se omite.\n";
            continue;
        }

        // Crear instancia de Informes y configurar credenciales
        $informes = new Informes();
        $informes->setCredenciales($token, $mid, $baseUrl);
        $informes->setSucursal($sucursal); // Método que podés agregar para usar en rutas

        // Procesar las fechas
        foreach ($fechasParaProcesar as $fechaParaProcesar) {
            echo "Procesando ventas del día {$fechaParaProcesar}...\n";

            $ordenes = $informes->ObtenerResumenOrdenes($fechaParaProcesar);

            echo "Total de órdenes obtenidas: " . count($ordenes) . "\n";
            if (!empty($ordenes)) {
                $informes->generarArchivosResumen($ordenes, $fechaParaProcesar, "SUCURSALES");
                echo "Archivos generados correctamente para {$sucursal} - {$fechaParaProcesar}.\n";
            } else {
                echo "No se encontraron órdenes para procesar el {$fechaParaProcesar}.\n";
            }
        }
    }

} catch (\Exception $e) {
    echo "❌ Error: " . $e->getMessage() . "\n";
}
