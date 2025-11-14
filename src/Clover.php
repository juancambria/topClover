<?php

namespace ProyectoClover\Modulos;

use GuzzleHttp\Client;

class Clover
{
    // === Propiedades de la clase === //
    protected static string $logFile = ''; // Ruta al archivo de logs
    protected string $token;              // Token de Clover
    protected string $mid;                // Merchant ID
    protected string $baseUrl;            // URL base de Clover API
    protected string $sucursal;
    // Array donde guardamos los PV cargados desde la BD
    public array $puntosDeVenta = [];

    /**
     * Constructor: carga credenciales y verifica que existan
     */
    public function __construct()
    {
        // Inicializa la ruta del archivo de logs
        self::initLogPath();

        // Crear carpeta y archivo de log si no existen
        if (!empty(self::$logFile)) {
            $dir = dirname(self::$logFile);
            if (!is_dir($dir)) mkdir($dir, 0777, true);

            if (!file_exists(self::$logFile)) {
                file_put_contents(self::$logFile, '');
            }
        } else {
            throw new \RuntimeException("Ruta de log vacía");
        }

        // === Cargar variables desde .env === //
        $envFile = dirname(__DIR__) . '/.env';  // Busca el .env en la misma carpeta que Clover.php
        if (!file_exists($envFile)) {
            throw new \RuntimeException(".env no encontrado en $envFile");
        }

        foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            if ($line && $line[0] !== '#') { // Ignora comentarios y líneas vacías
                putenv(trim($line));
            }
        }
    }

    /**
     * Escribe un mensaje en el archivo de log
     */
    protected static function logMessage(string $message)
    {
        $date = date('Y-m-d H:i:s');
        file_put_contents(self::$logFile, "[$date] $message\n", FILE_APPEND);
    }

    /**
     * Inicializa la ruta del log dependiendo del entorno
     */
    private static function initLogPath() {
        if (strpos(__DIR__, '/var/www/integracionClover') === 0) {
            self::$logFile = '/var/www/integracionClover/logs/clover.log';
        } else {
            self::$logFile = __DIR__ . '/../logs/clover.log';
        }

        $dir = dirname(self::$logFile);
        if (!is_dir($dir)) mkdir($dir, 0777, true);
    }

    // Obtener info de PV para un empleado (por nickname, id o name)
    private function obtenerPuntoDeVenta(array $employeeData): ?array
    {
        $employee = (string) ($employeeData['nickname']
            ?? ($employeeData['name'] ?? ($employeeData['id'] ?? null)));

        if (!$employee) return null;

        $employee = str_pad($employee, 4, "0", STR_PAD_LEFT);

        if (isset($this->puntosDeVenta[$employee])) {
            return $this->puntosDeVenta[$employee]; // si ya estaba en cache lo devolvemos
        }

        // fallback a DB si no lo teníamos
        $suc  = substr($employee, 0, 2);
        $caja = substr($employee, 2, 2);

        $host = "super-imperio.com.ar";
        $dbname = "login";
        $user = "soporte";
        $pass = "soportedesarrollo975";

        $mysqli = new \mysqli($host, $user, $pass, $dbname);
        if ($mysqli->connect_errno) {
            self::logMessage("Error conectando a BD en fallback: " . $mysqli->connect_error);
            return null;
        }

        $stmt = $mysqli->prepare("SELECT pto_vta FROM pv_comanderas WHERE suc=? AND caja=? AND tipo='C' LIMIT 1");
        if (!$stmt) {
            self::logMessage("Error preparando consulta fallback: " . $mysqli->error);
            $mysqli->close();
            return null;
        }

        $stmt->bind_param("ss", $suc, $caja);
        $stmt->execute();
        $stmt->bind_result($pto_vta);
        $stmt->fetch();
        $stmt->close();
        $mysqli->close();

        if ($pto_vta) {
            $this->puntosDeVenta[$employee] = [
                'pto_vta'  => $pto_vta,
                'sucursal' => $suc,
                'caja'     => $caja,
                'terminal' => null
            ];
            return $this->puntosDeVenta[$employee];
        }

        self::logMessage("No se encontró PV ni en caché ni en DB para nickname: $employee");
        return null;
    }


    // Obtiene resumen de órdenes de un día
    public function ObtenerResumenOrdenes(?string $fecha = null): array
    {
        try {
            $zonaAR = new \DateTimeZone('America/Argentina/Buenos_Aires');

            if ($fecha === 'yesterday') {
                $fechaObj = new \DateTimeImmutable('yesterday', $zonaAR);
            } elseif ($fecha === 'today' || $fecha === null) {
                $fechaObj = new \DateTimeImmutable('today', $zonaAR);
            } else {
                $fechaObj = new \DateTimeImmutable($fecha, $zonaAR);
            }

            $fechaInicio = (clone $fechaObj)->setTime(0, 0, 0);
            $fechaFin    = (clone $fechaObj)->setTime(23, 59, 59);

            // Convertimos el rango a UTC para Clover
            $startMs = (clone $fechaInicio)->setTimezone(new \DateTimeZone('UTC'))->getTimestamp() * 1000;
            $endMs   = (clone $fechaFin)->setTimezone(new \DateTimeZone('UTC'))->getTimestamp() * 1000;

            $expand = rawurlencode("employee,payments,payments.cardTransaction,payments.device,lineItems,refunds");
            $baseUrl = "{$this->baseUrl}/{$this->mid}/orders?filter=createdTime>={$startMs}&filter=createdTime<={$endMs}&expand={$expand}&limit=100";

            $client = new Client();
            $resultado = [];
            $pagina = 1;
            $offset = 0;

            do {
                $url = $baseUrl . "&offset={$offset}";
                self::logMessage("Solicitando página {$pagina}: {$url}");

                $response = $client->request('GET', $url, [
                    'headers' => [
                        'accept' => 'application/json',
                        'authorization' => "Bearer {$this->token}",
                    ],
                    'timeout' => 30,
                ]);

                $data = json_decode($response->getBody()->getContents(), true);
                $ordenes = $data['elements'] ?? [];
                self::logMessage("Órdenes obtenidas en página {$pagina}: " . count($ordenes));
                // var_dump($data);
                foreach ($ordenes as $orden) {

                    if (
                        empty($orden['payments']['elements'][0]['result']) ||
                        strtoupper($orden['payments']['elements'][0]['result']) !== 'SUCCESS'
                    ) {
                        self::logMessage("Orden ignorada por resultado no exitoso: " . ($orden['id'] ?? 'sin ID'));
                        continue; //  Saltar esta orden
                    }
                    

                    if (empty($orden['testMode'])) {
                        $employeeData = $orden['employee'] ?? [];
                        $pvInfo = $this->obtenerPuntoDeVenta($employeeData);

                        $employee = $employeeData['nickname']
                            ?? ($employeeData['name'] ?? ($employeeData['id'] ?? null));

                        $ordenTimestamp = (int)($orden['createdTime'] / 1000);
                        $fechaOrden = (new \DateTimeImmutable("@{$ordenTimestamp}"))
                            ->setTimezone($zonaAR);

                        $resultado[] = [
                            'id'           => $orden['id'] ?? null,
                            'empleado'     => $employee,
                            'puntoDeVenta' => $pvInfo['pto_vta'] ?? null,
                            'sucursal'     => $pvInfo['sucursal'] ?? null,
                            'caja'         => $pvInfo['caja'] ?? null,
                            'terminal'     => $pvInfo['terminal'] ?? null,
                            'dia'          => $fechaOrden->format('d'),
                            'mes'          => $fechaOrden->format('m'),
                            'hora'         => $fechaOrden->format('His'),
                            'timestamp'    => $ordenTimestamp,
                            'estado'       => null,
                            'total'        => $orden['total'] ?? 0,
                            'refunds'      => $orden['refunds']['elements'] ?? [],
                        ];
                    }
                }

                $offset += 100;
                $pagina++;
            } while (count($ordenes) === 100); // Si trae menos de 100, ya no hay más

            self::logMessage("Total de órdenes procesadas: " . count($resultado));
            return $resultado;

        } catch (\Exception $e) {
            self::logMessage("Error en ObtenerResumenOrdenes: " . $e->getMessage());
            return [];
        }
    }

    // Obtiene detalle de una orden específica
    public function ObtenerDetallesOrden(string $orderId): array
    {
        try {
            $expand = rawurlencode("payments,payments.cardTransaction,payments.device,employee,lineItems,refunds");
            $url = "{$this->baseUrl}/{$this->mid}/orders/{$orderId}?expand={$expand}";

            $client = new Client();
            $response = $client->request('GET', $url, [
                'headers' => [
                    'accept' => 'application/json',
                    'authorization' => "Bearer {$this->token}",
                ],
                'timeout' => 30,
            ]);

            $data = json_decode($response->getBody()->getContents(), true);
            if (empty($data)) return [];

            $fecha = isset($data['createdTime'])
                ? new \DateTimeImmutable('@' . (int)($data['createdTime'] / 1000))
                : null;

            $dia  = $fecha ? $fecha->format('d') : null;
            $mes  = $fecha ? $fecha->format('m') : null;
            $año  = $fecha ? $fecha->format('Y') : null;
            $hora = $fecha ? $fecha->format('His') : null;

            $employeeData = $data['employee'] ?? [];
            $pvInfo = $this->obtenerPuntoDeVenta($employeeData);

            $tipoTarjeta   = null;
            $nombreTarjeta = null;
            $terminal      = null;
            $lote          = null;
            $cuotas        = null;
            $midPago       = null;
            $noteRaw       = $data['payments']['elements'][0]['note'] ?? ''; 

            if (!empty($data['payments']['elements'])) {
                $pago = $data['payments']['elements'][0];

                $midPago = isset($pago['cardTransaction']['extra']['mid'])
                        ? (int) $pago['cardTransaction']['extra']['mid']
                        : null;

                $extra = !empty($pago['cardTransaction']['extra']) ? $pago['cardTransaction']['extra'] : [];

                //Extraer datos del note
                $infoQR = [];
                if (!empty($pago['note'])) {
                    $partes = explode(';', $pago['note']);
                    foreach ($partes as $parte) {
                        $parte = trim($parte);
                        if (strpos($parte, ':') !== false) {
                            [$clave, $valor] = array_map('trim', explode(':', $parte, 2));
                            $infoQR[$clave] = $valor;
                        }
                    }
                }

                // Complementar con cardTransaction.extra
                if (!empty($extra)) {
                    $infoQR['Medio']     = $infoQR['Medio']     ?? ($extra['cardTypeLabel'] ?? $extra['cardType'] ?? '');
                    $infoQR['Lote']      = $infoQR['Lote']      ?? ($extra['batchNumber'] ?? '');
                    $infoQR['Cuotas']    = $infoQR['Cuotas']    ?? ($extra['installmentsNumber'] ?? '');
                    $infoQR['Terminal']  = $infoQR['Terminal']  ?? ($extra['terminalId'] ?? '');
                }

                //Lote desde note (si falta)
                $lote = !empty($infoQR['Lote']) ? str_pad($infoQR['Lote'], 3, "0", STR_PAD_LEFT) : null;
                if (empty($lote) && !empty($pago['note'])) {
                    if (preg_match('/Lote:\s*0*([0-9]+)/iu', $pago['note'], $m)) {
                        $lote = str_pad($m[1], 3, "0", STR_PAD_LEFT);
                    }
                }
                if (empty($lote)) {
                    $lote = "000";
                }

                // Cuotas
                if (!empty($infoQR['Cuotas'])) {
                    $cuotas = (int)preg_replace('/\D/', '', $infoQR['Cuotas']);
                }

                // Terminal: prioridad terminalId, sino primeros 9 de ID QR
                if (!empty($extra['terminalId'])) {
                    $terminal = $extra['terminalId'];
                } elseif (!empty($infoQR['ID QR'])) {
                    $idQrNumeros = preg_replace('/\D/', '', $infoQR['ID QR']);
                    $terminal = substr($idQrNumeros, 0, 9);
                } elseif (!empty($infoQR['Terminal'])) {
                    $terminal = $infoQR['Terminal'];
                }

                // Nombre tarjeta
                $medio = $infoQR['Medio'] ?? null;
                if (!empty($medio)) {
                    $medioNorm = strtoupper(preg_replace('/[0-9]/', '', $medio));
                    $medioNorm = trim($medioNorm);

                    // --- Prioridad: chequeamos datos reales del pago ---
                    $cardType       = strtoupper($extra['cardType'] ?? '');
                    $cardTypeLabel  = strtoupper($extra['cardTypeLabel'] ?? '');

                    // === Casos especiales según combinación o aparición en note ===
                    if (
                        ($cardType === 'MASTERCARD' && (
                            str_contains($cardTypeLabel, 'DEBIT') ||
                            str_contains($cardTypeLabel, 'MC DEBIT') ||
                            str_contains($cardTypeLabel, 'MASTERCARD DEBIT')
                        )) ||
                        str_contains($medioNorm, 'MC DEBIT') ||
                        str_contains($medioNorm, 'MASTERCARD DEBIT')
                    ) {
                        $nombreTarjeta = 'MC DEBIT';
                        $tipoTarjeta   = 'D';
                    }
                    elseif (
                        ($cardType === 'VISA' && str_contains($cardTypeLabel, 'DEBIT')) ||
                        str_contains($medioNorm, 'VISA DEBIT')
                    ) {
                        $nombreTarjeta = 'VISA';
                        $tipoTarjeta   = 'D';
                    }
                    // === Casos normales ===
                    elseif ($cardType === 'MASTERCARD') {
                        $nombreTarjeta = 'MASTERCARD';
                        $tipoTarjeta   = 'C';
                    }
                    elseif ($cardType === 'VISA') {
                        $nombreTarjeta = 'VISA';
                        $tipoTarjeta   = 'C';
                    }
                    // === Otros medios / genéricos ===
                    elseif (str_contains($medioNorm, 'MAESTRO')) {
                        $nombreTarjeta = 'MAESTRO';
                        $tipoTarjeta   = 'D';
                    }
                    elseif ($medioNorm === 'TRANSFERENCIA') {
                        $nombreTarjeta = 'PCT QR MERC';
                    }
                    elseif (str_contains($medioNorm, 'BNA PM NATIVA')) {
                        $nombreTarjeta = 'NATIVA MC';
                        $tipoTarjeta   = 'C';
                    }
                    else {
                        $nombreTarjeta = $medioNorm;
                    }

                    // === Formato fijo de salida (20 caracteres, rellenado con espacios) ===
                    $nombreTarjeta = str_pad(substr($nombreTarjeta, 0, 20), 20, " ", STR_PAD_RIGHT);
                }




                if (empty($terminal)) $terminal = $pvInfo['terminal'] ?? "0000000001";
                if (empty($lote)) $lote = "000";
                if ($cuotas === null || $cuotas === 0) $cuotas = 1;
            }

            // Total
            $total = isset($data['total'])
                ? str_pad(number_format($data['total'] / 100, 2, '', ''), 12, "0", STR_PAD_LEFT)
                : str_pad('0', 10, "0", STR_PAD_LEFT);

            $idVenta = $data['payments']['elements'][0]['cardTransaction']['paymentRef']['id'] ?? "0000000001";

            // === Determinar receiptNumber / contadorStr ===
            $receiptNumber = null;

            // prioridad receiptNumber
            if (!empty($pago['cardTransaction']['extra']['receiptNumber'])) {
                $receiptNumber = str_pad($pago['cardTransaction']['extra']['receiptNumber'], 5, "0", STR_PAD_LEFT);
            }
            // si no existe, buscar Cupón en note
            elseif (!empty($pago['note']) && preg_match('/Cup[oó]n\s*[:\-]?\s*([0-9]+)/iu', $pago['note'], $m)) {
                $receiptNumber = str_pad($m[1], 5, "0", STR_PAD_LEFT);
            }
            // si sigue vacío, default
            if (empty($receiptNumber)) {
                $receiptNumber = '00000';
            }

            return [
                'idVenta'       => $idVenta,
                'receiptNumber' => $receiptNumber,
                'puntoDeVenta'  => $pvInfo['pto_vta'] ?? null,
                'sucursal'      => $pvInfo['sucursal'] ?? null,
                'caja'          => $pvInfo['caja'] ?? null,
                'terminal'      => $terminal,
                'total'         => $total,
                'dia'           => $dia,
                'mes'           => $mes,
                'año'           => $año,
                'hora'          => $hora,
                'tipoTarjeta'   => $tipoTarjeta,
                'nombreTarjeta' => $nombreTarjeta,
                'mid'           => $midPago,
                'lote'          => $lote,
                'cuotas'        => $cuotas,
                'note'          => $noteRaw,
                'refunds'       => $data['refunds']['elements'] ?? [],
                'cashback'      => $data['payments']['elements'][0]['cashbackAmount'] ?? ($data['cashbackAmount'] ?? null),
            ];
        } catch (\Exception $e) {
            self::logMessage("Error en ObtenerDetallesOrden: " . $e->getMessage());
            return [];
        }
    }







    public function obtenerNombreTarjetaPorMid(int $mid): ?string
    {
        $clavesComercio = [
            "AMEX"=> [9900027277, 9900027293, 9900027228, 9900027285, 9900027236, 9900027244, 9900027210, 9901629204, 9900027202, 9900027194, 9900027178, 9900027160, 9900027152, 9900027145, 9900685850, 9902434802],
            "MC-NATIVA" => [14690821, 14690858, 14690873, 14690886, 15495084, 15495097, 15495106, 15495119, 15495121, 15495361, 15495385, 15495398, 15495407, 15495411],
            "VISA" => [3250554],
            "NARANJA" => [110024623],
            "PLATINO 4 RIO" => [55000158],
            "PLATINO VILLTER" => [53002625],
            "TARJ.LOCAL" => [22855],
            "JERARQUICOS" =>  [5316],
            "CABAL" => [7300560003],
            "PCT QR MODO" => [31024330],
            "MC BANCOR" => [12759307],
        ];

        foreach ($clavesComercio as $nombre => $mids) {
            if (in_array($mid, $mids, true)) {
                return $nombre; // Devuelvo exactamente como está en armaKey
            }
        }

        return null;
    }
}
