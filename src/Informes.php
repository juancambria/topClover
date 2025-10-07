<?php

namespace ProyectoClover\Modulos;

class Informes extends Clover
{


    // Array donde guardamos los resúmenes definitivos para evitar duplicados
    private array $ResumenesDefinitivos = [];

    public function __construct()
    {
        parent::__construct();
        $this->cargarPuntosDeVenta(); // cargamos todos los puntos de venta al iniciar
    }

    // Carga los PV desde la base de datos
    private function cargarPuntosDeVenta(): void
    {
        $host = "super-imperio.com.ar";
        $dbname = "login";
        $user = "soporte";
        $pass = "soportedesarrollo975";

        $mysqli = new \mysqli($host, $user, $pass, $dbname);
        if ($mysqli->connect_errno) {
            self::logMessage("Error conectando a BD: " . $mysqli->connect_error);
            return;
        }

        $sql = "SELECT c.suc, c.caja, c.pto_vta, t.terminal
                FROM pv_comanderas c
                INNER JOIN terminales_posnet t
                  ON c.suc = t.sucursal AND c.caja = t.caja
                WHERE c.tipo = 'C'";

        $result = $mysqli->query($sql);
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $nickname = str_pad((string)($row['suc'] . $row['caja']), 4, "0", STR_PAD_LEFT);
                $this->puntosDeVenta[$nickname] = [
                    'pto_vta'  => $row['pto_vta'],
                    'sucursal' => $row['suc'],
                    'caja'     => $row['caja'],
                    'terminal' => $row['terminal'],
                ];
            }
            $result->free();
        } else {
            self::logMessage("Error ejecutando consulta: " . $mysqli->error);
        }

        $mysqli->close();
    }

    

    /**
     * armaKey
     * Función para armar la "key" de cada tarjeta.
     * Básicamente toma el nombre de la tarjeta y lo convierte en un número de referencia
     * según las reglas definidas en el array $entidades.
     *
     * La dejo pública y estática para que puedas llamarla desde cualquier parte.
     */
    public static function armaKey($entidad, $tipo, $cuotas, $lote, $comercio)
    {
        $entidades = [
            "AMEX" => 1170, "AX QR MODO" => 1170, "CA QR MODO" => 1081, "CABAL" => 1081,
            "CBESA-MAST" => 1481, "BE QR MODO" => 1481, "JERARQUICOS" => 1580, "DM QR MODO" => 1041,
            "MA QR MODO" => 1041, "MAESTRO" => 1041, "MASTERCARD" => 1041, "MC QR MODO" => 1041,
            "MC QR CDNI" => 1041, "V3 QR CDNI" => 1091, "MC DEBIT" => 1041, "NARANJA" => 1421,
            "NATIVA MC" => 1520, "NC QR MODO" => 1520, "PLATINO" => 1021, "PLATINO VM" => 1021,
            "PLATINO 4 RIO" => 1021, "PLATINO VILLTER" => 1021, "TARJ.LOCAL" => 1610,
            "V1 QR MODO" => 1091, "V3 QR MODO" => 1091, "VISA DEBITO" => 1091, "VISA" => 1091,
            "TARJ. LOCAL" => 1610, "LA ZONAL" => 1510, "DINERS" => 1030, "V1 QR CDNI" => 1091,
            "MC QR APP T" => 1530, "TN QR MODO" => 1421, "PCT QR MODO" => 1530, "PCT QR CDNI" => 1530,
            "PCT QR MERC" => 1530, "PCT QR PERS" => 1530, "PCT QR NARA" => 1530, "PCT QR" => 1530,
            "PCT QR PREX" => 1530, "PCT QR UALA" => 1530, "PCT QR AGIL" => 1530, "PCT QR CLAR" => 1530,
        ];

        if (!isset($entidades[$entidad])) return "999999";

        $clave = intval(substr($entidades[$entidad], 0, 3));
        $flag  = intval(substr($entidades[$entidad], -1, 1));

        $key = $clave . "0";

        // Reglas específicas por clave
        if ($flag === 1) {
            switch ($clave) {
                case 148:
                    $key = substr($key,0,-1) . (intval($cuotas) === 1 ? "1" : (intval($cuotas) === 4 ? "3" : "2"));
                    break;
                case 104:
                    if (in_array($entidad, ["MAESTRO","MA QR MODO"])) $key = substr($key,0,-1)."1";
                    if (in_array($entidad, ["MC DEBIT","DM QR MODO"])) $key = substr($key,0,-1)."3";
                    if (in_array($entidad, ["MASTERCARD","MC QR MODO"])) $key = substr($key,0,-1).(intval($cuotas)===1?"1":"2");
                    break;
                case 142:
                    $key = substr($key,0,-1) . (intval($cuotas)===1?"1":(intval($cuotas)===11?"2":"3"));
                    break;
                case 109:
                    $key = substr($key,0,-1) . (intval($cuotas)===1?"1":"2");
                    break;
                case 102:
                    if ($comercio == 55000158) $key = substr($key,0,-4)."1960";
                    break;
            }
        }

        $key .= sprintf('%03d', $lote);
        return $key;
    }

    /**
     * generarArchivosResumen
     * Toma el array de órdenes resumidas (lo que devuelve ObtenerResumenOrdenes),
     * hace las consultas a ObtenerDetallesOrden, aplica validaciones y genera los archivos:
     * Mantiene la lógica original, y escribe los archivos en la raíz del proyecto
     * (misma ubicación donde antes lo hacía procesa.php). Para eso uso dirname(__DIR__).
     *
     * NOTA: este método escribe los archivos directamente.
     */
    public function generarArchivosResumen(array $ordenes, string $fechaArchivo): void
    {
        if (empty($ordenes)) {
            return;
        }

        // Ordenar por timestamp
        usort($ordenes, fn($a, $b) => $a['timestamp'] <=> $b['timestamp']);

        $lineasResumen   = [];
        $lineasDetalle   = [];
        $erroresGraves   = [];
        $erroresLeves    = [];
        $resumenTarjetas = [];

        foreach ($ordenes as $orden) {
            if (empty($orden['id'])) continue;

            $detalles = $this->ObtenerDetallesOrden($orden['id']);
            if (empty($detalles)) continue;

            if ($this->ordenRefundTotal($detalles)) continue;

            $this->lineaResumenDefinitiva($orden, $detalles);

            $this->procesarDetallesOrden(
                $detalles,
                $lineasDetalle,
                $erroresGraves,
                $erroresLeves,
                $resumenTarjetas
            );
        }

        $ventasOk = [];
        foreach ($lineasDetalle as $linea) {
            if (preg_match('/(\d+)$/', $linea, $matches)) {
                $ventasOk[] = $matches[1];
            }
        }

        foreach ($ordenes as &$orden) {
            $idVenta = $orden['id'] ?? null;
            if ($idVenta && in_array($idVenta, $ventasOk, true)) {
                $orden['estado'] = '.ok';
            } else {
                $orden['estado'] = '.err';
            }
        }
        unset($orden);

        // Pasar fechaArchivo a guardarArchivos
        $this->guardarArchivos($lineasResumen, $lineasDetalle, $erroresGraves, $erroresLeves, $resumenTarjetas, $fechaArchivo);
    }


    /* ================= FUNCIONES AUXILIARES ================= */

    private function ordenRefundTotal(array $orden): bool
    {
        $ventaAmount = (int) ($orden['total'] ?? 0);
        $refundTotal = 0;

        if (!empty($orden['refunds']['elements'])) {
            foreach ($orden['refunds']['elements'] as $refund) {
                $refundTotal += (int) ($refund['amount'] ?? 0);
            }
        }

        // ignorar si el total de refunds es exactamente igual al total de la venta
        if ($refundTotal === $ventaAmount) {
            return true;
        }

        return false;
    }

    private function generarLineaResumen(array $orden, array $errores = []): string
    {
        $pv  = str_pad($orden['puntoDeVenta'] ?? '', 4, "0", STR_PAD_LEFT);
        $dia = $orden['dia'] ?? '';
        $mes = $orden['mes'] ?? '';

        // si hay errores, .err, si no .ok
        $estado = (!empty($errores['pv']) || !empty($errores['clover'])) ? '.err' : '.ok';

        return "{$pv}{$dia}{$mes}{$estado}";
    }


    private function procesarDetallesOrden(
        array $detalles,
        array &$lineasDetalle,
        array &$erroresGraves,
        array &$erroresLeves,
        array &$resumenTarjetas
    ): void {
        $refundTotal = array_sum(array_column($detalles['refunds'] ?? [], 'amount'));

        $totalVenta = (int)($detalles['total'] ?? 0);

        // Solo procesar si no es refund total
        if ($refundTotal < $totalVenta) {
            $lineaBase = $this->construirLineaBase($detalles);
            $errores   = $this->validarCampos($detalles);
            $detalleErro = $this->anexarErroresLinea($lineaBase, $errores);

            if ($this->esErrorGrave($errores)) {
                $erroresGraves[] = $detalleErro;
            } elseif (!empty($errores['pv']) || !empty($errores['clover'])) {
                $erroresLeves[] = $detalleErro;
            } else {
                $lineasDetalle[] = $lineaBase;
            }

            $this->procesarRefunds($detalles, $erroresLeves);  // registro de devoluciones
        }

        // Cashback siempre que exista, aunque haya refund parcial
        $this->procesarCashback($detalles, $lineasDetalle);

        // Resumen tarjetas (si no es refund total)
        if ($refundTotal < $totalVenta) 
        $this->agregarAlResumenTarjetas($detalles, $resumenTarjetas);

    }

    private function construirLineaBase(array $detalles): string
    {
        $pv2           = str_pad($detalles['puntoDeVenta'] ?? '', 4, "0", STR_PAD_LEFT);
        $importe       = $detalles['total'] ?? '';
        $dia2          = $detalles['dia'] ?? '';
        $mes2          = $detalles['mes'] ?? '';
        $año2          = $detalles['año'] ?? '';
        $hora2         = $detalles['hora'] ?? '';
        $tipoTarjeta   = $detalles['tipoTarjeta'] ?? 'C';
        $nombreTarjeta = strtoupper($detalles['nombreTarjeta'] ?? '');
        $nombreTarjeta = str_pad(substr($nombreTarjeta, 0, 20), 20, " ", STR_PAD_RIGHT);
        $terminal      = $detalles['terminal'] ?? '';
        $lote          = $detalles['lote'] ?? '';
        $cuotas        = isset($detalles['cuotas']) ? str_pad($detalles['cuotas'], 3, "0", STR_PAD_LEFT) : '001';
        $contadorStr   = $detalles['receiptNumber'] ?? '00000';
        $idVenta       = $detalles['idVenta'] ?? '';

        return "{$pv2}{$importe}{$dia2}{$mes2}{$año2}{$hora2}"
            . "{$tipoTarjeta}{$nombreTarjeta}{$terminal}"
            . "{$lote}{$cuotas}{$contadorStr}{$idVenta}";
    }

    private function validarCampos(array $detalles): array
    {
        $erroresPV     = [];
        $erroresClover = [];

        if (empty($detalles['puntoDeVenta'])) {
            $erroresPV[] = "Falta Punto de venta";
        }

        $otrosCampos = [
            'Terminal'        => $detalles['terminal'] ?? null,
            'Lote'            => $detalles['lote'] ?? null,
            'ID de venta'     => $detalles['idVenta'] ?? null,
            'Tipo de tarjeta' => !empty($detalles['tipoTarjeta']) ? $detalles['tipoTarjeta'] : 'C', 
            'Nombre tarjeta'  => trim($detalles['nombreTarjeta'] ?? ''),
            'Día'             => $detalles['dia'] ?? null,
            'Mes'             => $detalles['mes'] ?? null,
            'Hora'            => $detalles['hora'] ?? null,
            'Cuotas'          => isset($detalles['cuotas']) ? str_pad($detalles['cuotas'], 3, "0", STR_PAD_LEFT) : null,
        ];

        foreach ($otrosCampos as $nombre => $valor) {
            if (is_null($valor) || $valor === '') {
                $erroresClover[] = "Falta {$nombre}";
            }
        }

        return ['pv' => $erroresPV, 'clover' => $erroresClover];
    }

    private function anexarErroresLinea(string $lineaBase, array $errores): string
    {
        if (empty($errores['pv']) && empty($errores['clover'])) {
            return $lineaBase;
        }

        $detalleError = $lineaBase . " | ";
        if (!empty($errores['pv'])) {
            $detalleError .= implode(", ", $errores['pv']) . " (Problema en BD)";
        }
        if (!empty($errores['pv']) && !empty($errores['clover'])) {
            $detalleError .= " | ";
        }
        if (!empty($errores['clover'])) {
            $detalleError .= implode(", ", $errores['clover']) . " (Problema en Clover)";
        }

        return $detalleError;
    }

    private function esErrorGrave(array $errores): bool
    {
        return in_array("Falta Punto de venta", $errores['pv'], true) ||
            in_array("Falta Terminal", $errores['clover'], true) ||
            in_array("Falta Lote", $errores['clover'], true);
    }

    private function procesarCashback(array $detalles, array &$lineasDetalle): void
    {
        // si refund total, ignorar cashback
        if ($this->ordenRefundTotal($detalles)) {
            return;
        }

        if (!empty($detalles['cashback']) && $detalles['cashback'] > 0) {
            $pv2             = str_pad($detalles['puntoDeVenta'] ?? '', 4, "0", STR_PAD_LEFT);
            $importeCashback = str_pad(number_format($detalles['cashback'] / 100, 2, '', ''), 12, "0", STR_PAD_LEFT);
            $dia2            = $detalles['dia'] ?? '';
            $mes2            = $detalles['mes'] ?? '';
            $año2            = $detalles['año'] ?? '';
            $hora2           = $detalles['hora'] ?? '';
            $nombreTarjeta = strtoupper($detalles['nombreTarjeta'] ?? '');
            $nombreTarjeta = str_pad(substr($nombreTarjeta, 0, 20), 20, " ", STR_PAD_RIGHT);
            $terminal      = $detalles['terminal'] ?? '';
            $lote            = $detalles['lote'] ?? '';
            $cuotas          = isset($detalles['cuotas']) ? str_pad($detalles['cuotas'], 3, "0", STR_PAD_LEFT) : '001';
            $contadorStr     = $detalles['receiptNumber'] ?? '00000';
            $idVenta         = $detalles['idVenta'] ?? '';

            $lineaCashback = "{$pv2}{$importeCashback}{$dia2}{$mes2}{$año2}{$hora2}$"
                        . "{$nombreTarjeta}{$terminal}{$lote}{$cuotas}{$contadorStr}{$idVenta} | Registro de retiro/cashback";

            $lineasDetalle[] = $lineaCashback;
        }
    }

    private function procesarRefunds(array $detalles, array &$erroresLeves): void
    {
        $totalVenta = isset($detalles['total']) ? (int)$detalles['total'] : 0;
        $refunds    = $detalles['refunds'] ?? [];
        $refundTotal = 0;

        foreach ($refunds as $refund) {
            $refundTotal += (int)($refund['amount'] ?? 0);
        }

        // Si refund total → NO procesamos
        if ($refundTotal >= $totalVenta) {
            return;
        }

        foreach ($refunds as $refund) {
            $pv2           = $detalles['puntoDeVenta'] ?? '';
            $importeRefund = str_pad(number_format($refund['amount'] / 100, 2, '', ''), 12, "0", STR_PAD_LEFT);
            $dia2          = $detalles['dia'] ?? '';
            $mes2          = $detalles['mes'] ?? '';
            $año2          = $detalles['año'] ?? '';
            $hora2         = $detalles['hora'] ?? '';
            $tipoTarjeta   = $detalles['tipoTarjeta'] ?? 'C';
            $nombreTarjeta = $detalles['nombreTarjeta'] ?? '';
            $terminal      = $detalles['terminal'] ?? '';
            $lote          = $detalles['lote'] ?? '';
            $cuotas        = isset($detalles['cuotas']) ? str_pad($detalles['cuotas'], 3, "0", STR_PAD_LEFT) : '001';
            $contadorStr   = $detalles['receiptNumber'] ?? '00000';
            $idVenta       = $detalles['idVenta'] ?? '';

            $lineaRefund = "{$pv2}-{$importeRefund}{$dia2}{$mes2}{$año2}{$hora2}"
                        . "{$tipoTarjeta}{$nombreTarjeta}{$terminal}"
                        . "{$lote}{$cuotas}{$contadorStr}{$idVenta} | Registro con devolucion";

            $erroresLeves[] = $lineaRefund;
        }
    }

    private function agregarAlResumenTarjetas(array $detalles, array &$resumenTarjetas): void
    {
        $sucursal   = $detalles['sucursal'] ?? '';
        $fecha      = ($detalles['dia'] ?? '').($detalles['mes'] ?? '').($detalles['año'] ?? '');
        $terminal   = str_pad($detalles['terminal'] ?? '', 10, "0", STR_PAD_LEFT);
        $tipo       = $detalles['tipoTarjeta'] ?? 'C';
        $lote       = $detalles['lote'] ?? '';
        $cuotas     = isset($detalles['cuotas']) ? str_pad($detalles['cuotas'], 3, "0", STR_PAD_LEFT) : '001';

        // 1) Normalizar nombre de tarjeta (trim + upper)
        $entidad = strtoupper(trim($detalles['nombreTarjeta'] ?? ''));

        // // 2) Mapeo de variantes comunes hacia las claves que espera armaKey()
        // $normalizaciones = [
        //     // === AMERICAN EXPRESS ===
        //     'AMERICAN EXPRESS' => 'AMEX',
        //     'AMEX'             => 'AMEX',
        //     'AX QR MODO'       => 'AMEX',

        //     // === MC-NATIVA (Mastercard Nativa) ===
        //     'MC-NATIVA'        => 'NATIVA MC',
        //     'MC NATIVA'        => 'NATIVA MC',
        //     'NATIVA MC'        => 'NATIVA MC',
        //     'NC QR MODO'       => 'NATIVA MC',

        //     // === VISA ===
        //     'VISA'             => 'VISA',
        //     'VISA DEBITO'      => 'VISA DEBITO',
        //     'V1 QR MODO'       => 'VISA',
        //     'V3 QR MODO'       => 'VISA',
        //     'V1 QR CDNI'       => 'VISA',
        //     'V3 QR CDNI'       => 'VISA',

        //     // === NARANJA ===
        //     'NARANJA'          => 'NARANJA',
        //     'TN QR MODO'       => 'NARANJA',
        //     'PCT QR NARA'      => 'NARANJA',

        //     // === PLATINO (Río y Villter) ===
        //     'PLATINO 4 RIO'    => 'PLATINO',
        //     'PLATINO VILLTER'  => 'PLATINO',
        //     'PLATINO'          => 'PLATINO',
        //     'PLATINO VM'       => 'PLATINO',

        //     // === CABAL ===
        //     'CABAL'            => 'CABAL',
        //     'CA QR MODO'       => 'CABAL',

        //     // === JERARQUICO ===
        //     'JERARQUICO'       => 'JERARQUICOS',
        //     'JERARQUICOS'      => 'JERARQUICOS',

        //     // === BELL VILLE CORFA (local) ===
        //     'BELL VILLE CORFA' => 'TARJ. LOCAL',
        //     'TARJETA LOCAL'    => 'TARJ. LOCAL',
        //     'TARJ. LOCAL'      => 'TARJ. LOCAL',

        //     // === PAGOS QR (cuentas y medios varios) ===
        //     'PAGOS QR IN CTA'  => 'PCT QR MODO',
        //     'PCT QR MODO'      => 'PCT QR MODO',
        //     'PCT QR CDNI'      => 'PCT QR CDNI',
        //     'PCT QR MERC'      => 'PCT QR MERC',
        //     'PCT QR PERS'      => 'PCT QR PERS',
        //     'PCT QR PREX'      => 'PCT QR PREX',
        //     'PCT QR UALA'      => 'PCT QR UALA',
        //     'PCT QR AGIL'      => 'PCT QR AGIL',
        //     'PCT QR CLAR'      => 'PCT QR CLAR',
        //     'PCT QR'           => 'PCT QR',

        //     // === MASTERCARD y derivados ===
        //     'MASTERCARD'       => 'MASTERCARD',
        //     'MC QR MODO'       => 'MASTERCARD',
        //     'MC QR CDNI'       => 'MASTERCARD',
        //     'MC QR APP T'      => 'MASTERCARD',
        //     'CBESA-MAST'       => 'MASTERCARD',
        //     'BE QR MODO'       => 'MASTERCARD',
        //     'DM QR MODO'       => 'MASTERCARD',
        //     'MA QR MODO'       => 'MASTERCARD',
        //     'MAESTRO'          => 'MAESTRO',
        //     'MC DEBIT'         => 'MAESTRO',

        //     // === Otros ===
        //     'DINERS'           => 'DINERS',
        //     'LA ZONAL'         => 'LA ZONAL',
        // ];

        // $entidad = $normalizaciones[$rawNombre] ?? $rawNombre;

        // 3) Usar MID si está disponible para la regla especial dentro de armaKey()
        $comercio = $detalles['mid'] ?? $sucursal;

        // 4) Llamar armaKey con la entidad normalizada
        $keyTarjeta = self::armaKey($entidad, $tipo, $cuotas, $lote, $comercio);

        $groupKey = "{$sucursal}|{$fecha}|{$terminal}|{$tipo}|{$keyTarjeta}|{$lote}";
        if (!isset($resumenTarjetas[$groupKey])) {
            $resumenTarjetas[$groupKey] = 0;
        }
        $resumenTarjetas[$groupKey] += (int)($detalles['total'] ?? 0);
    }


    private function lineaResumenDefinitiva(array $orden, array $detalles): void
    {
        $pv  = $orden['puntoDeVenta'] ?? '';
        $dia = $orden['dia'] ?? '';
        $mes = $orden['mes'] ?? '';

        $key = "{$pv}_{$dia}_{$mes}";

        // Validamos los campos usando los DETALLES
        $errores = $this->validarCampos($detalles);

        // Generamos la línea base según si hay errores o no
        $lineaBase = $this->generarLineaResumen($orden, $errores);

        // Anexamos errores si existen
        $linea = $this->anexarErroresLinea($lineaBase, $errores);

        // Si no existe la clave todavía → lo guardamos tal cual
        if (!isset($this->ResumenesDefinitivos[$key])) {
            $this->ResumenesDefinitivos[$key] = $linea;
            return;
        }

        // Si estaba en .ok y ahora viene .err → lo pisamos
        if (str_contains($linea, '.err')) {
            $this->ResumenesDefinitivos[$key] = $linea;
        }

        // Si ya está en .err → se mantiene
        if (str_contains($this->ResumenesDefinitivos[$key], '.err')) {
            return;
        }
    }



    private function guardarArchivos(array $lineasResumen, array $lineasDetalle, array $erroresGraves, array $erroresLeves, array $resumenTarjetas, string $fechaArchivo): void {
        $rootDir = dirname(__DIR__);
        $dt = new \DateTime($fechaArchivo);
        $ddmm = $dt->format('dm');
        $diaSemana = (int)$dt->format('N');
        $ponerFechaEnTodos = $diaSemana >= 6;

        $archivos = [
            'tarjetas' => '/tarjetas.txt', // unificado (sábado + domingo)
            'detalle'  => "/tarj{$ddmm}.txt",
            'errores_graves' => "/tarj{$ddmm}.er1",
            'errores_leves'  => "/tarj{$ddmm}.er2",
            'resumen_tarjetas' => "/pres{$ddmm}.txt"
        ];

        if (!empty($lineasResumen)) file_put_contents($rootDir . $archivos['tarjetas'], implode(PHP_EOL, $lineasResumen) . PHP_EOL, FILE_APPEND);
        if (!empty($lineasDetalle)) file_put_contents($rootDir . $archivos['detalle'], implode(PHP_EOL, $lineasDetalle));
        if (!empty($erroresGraves)) file_put_contents($rootDir . $archivos['errores_graves'], implode(PHP_EOL, $erroresGraves));
        if (!empty($erroresLeves)) file_put_contents($rootDir . $archivos['errores_leves'], implode(PHP_EOL, $erroresLeves));

        if (!empty($resumenTarjetas)) {
            $lineasTarjetas = [];
            foreach ($resumenTarjetas as $k => $importe) {
                list($sucursal, $fecha, $terminal, $tipo, $keyTarjeta, $lote) = explode("|", $k);
                $importeFormateado = str_pad(number_format($importe / 100, 2, '', ''), 12, "0", STR_PAD_LEFT);
                $lineasTarjetas[] = "{$sucursal}{$fecha}{$terminal}{$tipo}{$keyTarjeta}{$importeFormateado}";
            }
            file_put_contents($rootDir . $archivos['resumen_tarjetas'], implode(PHP_EOL, $lineasTarjetas));
        }
    }

}
