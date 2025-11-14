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


    public function setCredenciales(string $token, string $mid, string $baseUrl): void
    {
        $this->token = $token;
        $this->mid = $mid;
        $this->baseUrl = $baseUrl;
    }

    public function setSucursal(string $sucursal): void
    {
        $this->sucursal = $sucursal;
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
            "CBESA-MAST" => 1481, "MC BANCOR" => 1481, "MC-BANCOR" => 1481, "BE QR MODO" => 1481, "JERARQUICOS" => 1580, "DM QR MODO" => 1041,
            "MA QR MODO" => 1041, "MAESTRO" => 1041, "MASTERCARD" => 1041, "MC QR MODO" => 1041,
            "MC QR CDNI" => 1041, "V3 QR CDNI" => 1091, "MC DEBIT" => 1041, "NARANJA" => 1421,
            "NATIVA MC" => 1520, "NC QR MODO" => 1520, "PLATINO" => 1021, "PLATINO VM" => 1021,
            "PLATINO 4 RIO" => 1021, "PLATINO VILLTER" => 1021, "TARJ.LOCAL" => 1610,
            "V1 QR MODO" => 1091, "V3 QR MODO" => 1091, "VISA DEBITO" => 1091, "VISA CREDITO" => 1091, "VISA" => 1091, 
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

        return $key;
    }

    // === Genera la clave para presentaciones de cashback (8 caracteres fijos) ===
    private function armaKeyCash(string $entidad, int $lote): string
    {
        $entidades = [
            "CA QR MODO" => 1081, "CABAL" => 1081,
            "DM QR MODO" => 1041, "MA QR MODO" => 1041,
            "MAESTRO" => 1041, "MC DEBIT" => 1041,
            "V3 QR CDNI" => 1091, "V1 QR MODO" => 1091,
            "V3 QR MODO" => 1091, "VISA DEBITO" => 1091,
            "VISA" => 1091, "V1 QR CDNI" => 1091
        ];

        $clave = $entidades[$entidad] ?? 9999;
        $clave = substr($clave, 0, 3);

        if ($clave == 104) {
            if (in_array($entidad, ["MAESTRO", "MA QR MODO"])) {
                $keyCash = "1551";
            } elseif (in_array($entidad, ["MC DEBIT", "DM QR MODO"])) {
                $keyCash = "1553";
            }
        } elseif ($clave == 108) {
            $keyCash = "1650";
        } elseif ($clave == 109) {
            $keyCash = "1620";
        } else {
            $keyCash = "9999";
        }

        // Asegura que todo quede con longitud fija (4 + 3 = 7)
        $keyCash .= str_pad((string)$lote, 3, "0", STR_PAD_LEFT);

        // Y completa hasta 8 posiciones si hace falta
        return str_pad($keyCash, 7, "0", STR_PAD_RIGHT);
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
    public function generarArchivosResumen(array $ordenes, string $fechaArchivo, string $directorioBase = 'SUCURSALES'): void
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
            $lineasResumen = array_values($this->ResumenesDefinitivos); 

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

        // 🔹 Crear carpeta específica por sucursal
        $rutaSalida = "{$directorioBase}/{$this->sucursal}";
        if (!is_dir($rutaSalida)) {
            mkdir($rutaSalida, 0777, true);
        }

        // 🔹 Pasar ruta final al método de guardado
        $this->guardarArchivos(
            $lineasResumen,
            $lineasDetalle,
            $erroresGraves,
            $erroresLeves,
            $resumenTarjetas,
            $fechaArchivo,
            $rutaSalida 
        );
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
        $cashback = isset($detalles['cashback']) ? (int)$detalles['cashback'] : 0;
        $totalVenta = (int)($detalles['total'] ?? 0); // monto real de la venta

        // 1) Procesar la venta completa
        if ($totalVenta > 0) {
            $detallesVenta = $detalles;
            $detallesVenta['total'] = $totalVenta; 

            $lineaBase    = $this->construirLineaBase($detallesVenta);
            $errores      = $this->validarCampos($detallesVenta);
            $detalleErro  = $this->anexarErroresLinea($lineaBase, $errores);

            if ($this->esErrorGrave($errores)) {
                $erroresGraves[] = $detalleErro;
            } elseif (!empty($errores['pv']) || !empty($errores['clover'])) {
                $erroresLeves[] = $detalleErro;
            } else {
                $lineasDetalle[] = $lineaBase;
            }

            $this->procesarRefunds($detalles, $erroresLeves); // registrar devoluciones
            $this->agregarAlResumenTarjetas($detalles, $resumenTarjetas); // resumen tarjetas
        }

        // 2) Procesar línea de cashback (si hay)
        if ($cashback > 0) {
            $this->procesarCashback($detalles, $lineasDetalle); // línea adicional
        }
    }

    private function construirLineaBase(array $detalles): string
    {
        $pv2           = str_pad($detalles['puntoDeVenta'] ?? '0487', 4, "0", STR_PAD_LEFT);
        $importe       = str_pad(number_format(($detalles['total'] ?? 0) / 100, 2, '', ''), 12, "0", STR_PAD_LEFT);
        $dia2          = $detalles['dia'] ?? '';
        $mes2          = $detalles['mes'] ?? '';
        $año2          = substr($detalles['año'] ?? '', -2);
        $hora2         = $detalles['hora'] ?? '';
        $tipoTarjeta   = $detalles['tipoTarjeta'] ?? 'C';

        $nombreTarjeta = isset($detalles['nombreTarjeta']) ? trim($detalles['nombreTarjeta']) : '';
        $nombreTarjeta = strtoupper($nombreTarjeta);
        $nombreTarjeta = str_pad(substr($nombreTarjeta, 0, 20), 20, " ", STR_PAD_RIGHT);

        $terminal = str_pad($detalles['terminal'] ?? '', 10, "0", STR_PAD_LEFT);
        $lote     = str_pad($detalles['lote'] ?? '', 4, "0", STR_PAD_LEFT);
        $cuotas   = isset($detalles['cuotas']) ? str_pad($detalles['cuotas'], 3, "0", STR_PAD_LEFT) : '001';

        // === Determinar contadorStr ===
        $contadorStr = $detalles['receiptNumber'] ?? null;

        if (empty($contadorStr) && !empty($detalles['note'])) {
            $note = trim($detalles['note']);
            if (preg_match('/Cupo(?:n|ón)\s*[:\-]?\s*0*([0-9]+)/iu', $note, $m)) {
                $contadorStr = str_pad($m[1], 5, "0", STR_PAD_LEFT);
            }
        }

        if (empty($contadorStr)) {
            $contadorStr = '00000';
        }

        $contadorStr = str_pad($contadorStr, 5, "0", STR_PAD_LEFT);

        return "{$pv2}{$importe}{$dia2}{$mes2}{$año2}{$hora2}"
            . "{$tipoTarjeta}{$nombreTarjeta}{$terminal}"
            . "{$lote}{$cuotas}{$contadorStr}";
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
        $cashback = isset($detalles['cashback']) ? (int)$detalles['cashback'] : 0;
        $totalVenta = isset($detalles['total']) ? (int)$detalles['total'] : 0;

        // Solo procesar si hay cashback positivo y venta > 0
        if ($cashback > 0 && $totalVenta > 0) {
            $pv2           = str_pad($detalles['puntoDeVenta'] ?? '0000', 4, "0", STR_PAD_LEFT);
            $importeCashback = str_pad($cashback, 12, "0", STR_PAD_LEFT);

            $dia2          = str_pad($detalles['dia'] ?? '00', 2, "0", STR_PAD_LEFT);
            $mes2          = str_pad($detalles['mes'] ?? '00', 2, "0", STR_PAD_LEFT);
            $año2          = str_pad(substr($detalles['año'] ?? '00', -2), 2, "0", STR_PAD_LEFT);
            $hora2         = str_pad($detalles['hora'] ?? '000000', 6, "0", STR_PAD_LEFT);

            $nombreTarjeta = strtoupper(substr($detalles['nombreTarjeta'] ?? '', 0, 20));
            $nombreTarjeta = str_pad($nombreTarjeta, 20, " ", STR_PAD_RIGHT);

            $terminal      = str_pad($detalles['terminal'] ?? '0000000000', 10, "0", STR_PAD_LEFT);
            $lote          = str_pad($detalles['lote'] ?? '0000', 4, "0", STR_PAD_LEFT);
            $cuotas        = str_pad($detalles['cuotas'] ?? '001', 3, "0", STR_PAD_LEFT);

            // === SUMA SEGURA PARA EVITAR DUPLICADO ===
            $contadorOriginal = (int)($detalles['receiptNumber'] ?? 0);
            $contadorNuevo = ($contadorOriginal + 10000) % 100000; // mantiene 5 dígitos sin pasarse
            $contadorStr = str_pad((string)$contadorNuevo, 5, "0", STR_PAD_LEFT);

            $tipoTarjeta = '$';

            // $lineaCashback = "{$pv2}{$importeCashback}{$dia2}{$mes2}{$año2}{$hora2}{$tipoTarjeta}"
            //     . "{$nombreTarjeta}{$terminal}{$lote}{$cuotas}{$contadorStr}{$idVenta}";

            $lineaCashback = "{$pv2}{$importeCashback}{$dia2}{$mes2}{$año2}{$hora2}{$tipoTarjeta}"
                . "{$nombreTarjeta}{$terminal}{$lote}{$cuotas}{$contadorStr}";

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

            // $lineaRefund = "{$pv2}-{$importeRefund}{$dia2}{$mes2}{$año2}{$hora2}"
            //             . "{$tipoTarjeta}{$nombreTarjeta}{$terminal}"
            //             . "{$lote}{$cuotas}{$contadorStr}{$idVenta} | Registro con devolucion";
            $lineaRefund = "{$pv2}-{$importeRefund}{$dia2}{$mes2}{$año2}{$hora2}"
                        . "{$tipoTarjeta}{$nombreTarjeta}{$terminal}"
                        . "{$lote}{$cuotas}{$contadorStr}";

            $erroresLeves[] = $lineaRefund;
        }
    }

    private function agregarAlResumenTarjetas(array $detalles, array &$resumenTarjetas): void
    {
        $sucursal   = str_pad($detalles['sucursal'] ?? '', 2, "0", STR_PAD_LEFT);
        $fecha      = ($detalles['año'] ?? '').($detalles['mes'] ?? '').($detalles['dia'] ?? '');
        $terminal   = str_pad($detalles['terminal'] ?? '', 10, "0", STR_PAD_LEFT);
        $tipo       = $detalles['tipoTarjeta'] ?? 'C';
        $lote       = $detalles['lote'];
        $cuotas     = isset($detalles['cuotas']) ? str_pad($detalles['cuotas'], 3, "0", STR_PAD_LEFT) : '001';

        // Normaliza la entidad
        $entidad = strtoupper(trim($detalles['nombreTarjeta'] ?? ''));
        $comercio = $detalles['mid'] ?? $sucursal;

        // 🔹 Clave principal
        $keyTarjeta = self::armaKey($entidad, $tipo, $cuotas, $lote, $comercio);
        $groupKey = "{$sucursal}{$fecha}{$terminal}{$tipo}{$keyTarjeta}{$lote}";
        if (!isset($resumenTarjetas[$groupKey])) {
            $resumenTarjetas[$groupKey] = 0;
        }
        $resumenTarjetas[$groupKey] += (int)($detalles['total'] ?? 0);

        // 🔹 Presentación CASHBACK (mismo ancho, tipo '$')
        if (!empty($detalles['cashback']) && (int)$detalles['cashback'] > 0) {
            $cashback = (int)$detalles['cashback'];
            $tipoCash = '$';
            $keyCash = $this->armaKeyCash($entidad, (int)$detalles['lote']);

            // Mismo formato y longitud exacta
            $groupKeyCash = "{$sucursal}{$fecha}{$terminal}{$tipoCash}{$keyCash}";
            if (!isset($resumenTarjetas[$groupKeyCash])) {
                $resumenTarjetas[$groupKeyCash] = 0;
            }
            $resumenTarjetas[$groupKeyCash] += $cashback;
        }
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

    private function guardarArchivos(
        array $lineasResumen,
        array $lineasDetalle,
        array $erroresGraves,
        array $erroresLeves,
        array $resumenTarjetas,
        string $fechaArchivo
    ): void {
        // === Ruta base del proyecto === //
        $rootDir = dirname(__DIR__);

        // 🔹 Agregamos subcarpeta según la sucursal (si existe)
        $sucursal = $this->sucursal ?? 'GENERICA';
        $rootDir .= "/SUCURSALES/{$sucursal}";

        // 🔹 Crear la carpeta si no existe
        if (!is_dir($rootDir)) {
            mkdir($rootDir, 0777, true);
        }

        $dt = new \DateTime($fechaArchivo);
        $ddmm = $dt->format('dm');          // Formato día-mes, usado en nombres de archivo
        $diaSemana = (int)$dt->format('N'); // 1 (lunes) - 7 (domingo)

        // === Casos especiales de procesamiento  
        $ponerFechaEnTodos = true;
        // $fechaDiaMes = $dt->format('d-m');

        // if ($diaSemana >= 6) $ponerFechaEnTodos = true;                    // Sábado o domingo → unificamos
        // // elseif ($fechaDiaMes === '16-10') $ponerFechaEnTodos = true;       // Día especial 16-10
        // else $ponerFechaEnTodos = false;                                   // Resto → normal

        // === Definimos los nombres de archivos  
        $archivos = [
            'tarjetas'         => '/tarjetas.txt',          // unificado (sábado, domingo o especial)
            'detalle'          => "/tarj{$ddmm}.txt",
            'errores_graves'   => "/tarj{$ddmm}.er1",
            'errores_leves'    => "/tarj{$ddmm}.er2",
            'resumen_tarjetas' => "/pres{$ddmm}.txt"
        ];

        // === Guardamos cada archivo si hay contenido  
        if (!empty($lineasResumen)) file_put_contents($rootDir . ($ponerFechaEnTodos ? $archivos['tarjetas'] : $archivos['detalle']), implode(PHP_EOL, $lineasResumen) . PHP_EOL, FILE_APPEND);
        if (!empty($lineasDetalle)) file_put_contents($rootDir . $archivos['detalle'], implode(PHP_EOL, $lineasDetalle));
        if (!empty($erroresGraves)) file_put_contents($rootDir . $archivos['errores_graves'], implode(PHP_EOL, $erroresGraves));
        if (!empty($erroresLeves))  file_put_contents($rootDir . $archivos['errores_leves'], implode(PHP_EOL, $erroresLeves));
        if (!empty($resumenTarjetas)) {
            $contenidoResumen = [];
            foreach ($resumenTarjetas as $k => $v) {
                // Formatear importe igual que en construirLineaBase: 12 dígitos, 2 decimales, ceros a la izquierda
                $importeFormateado = str_pad(number_format($v / 100, 2, '', ''), 12, "0", STR_PAD_LEFT);
                $contenidoResumen[] = "{$k}{$importeFormateado}";
            }
            file_put_contents($rootDir . $archivos['resumen_tarjetas'], implode(PHP_EOL, $contenidoResumen));
        }
    }


}
