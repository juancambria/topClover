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

        // === Leer credenciales desde variables de entorno === //
        $this->token   = getenv('CLOVER_TOKEN');
        $this->mid     = getenv('CLOVER_MID');
        $this->baseUrl = getenv('CLOVER_BASE_URL') ?: 'https://apisandbox.dev.clover.com/v3/merchants';

        // === Validar credenciales === //
        if (empty($this->token)) {
            throw new \RuntimeException("CLOVER_TOKEN no definido en .env");
        }
        if (empty($this->mid)) {
            throw new \RuntimeException("CLOVER_MID no definido en .env");
        }
        if (empty($this->baseUrl)) {
            throw new \RuntimeException("CLOVER_BASE_URL no definido en .env");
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
            $fechaObj = $fecha
                ? new \DateTimeImmutable($fecha, new \DateTimeZone('UTC'))
                : new \DateTimeImmutable('yesterday', new \DateTimeZone('UTC'));

            $startMs = $fechaObj->setTime(0,0,0)->getTimestamp() * 1000;
            $endMs   = $fechaObj->setTime(23,59,59)->getTimestamp() * 1000;

            self::logMessage("Buscando órdenes de " . $fechaObj->format('Y-m-d'));

            $expand = rawurlencode("employee,payments,payments.cardTransaction,payments.device,lineItems,refunds");
            $url = "{$this->baseUrl}/{$this->mid}/orders?createdTimeStart={$startMs}&createdTimeEnd={$endMs}&limit=100&expand={$expand}";

            $client = new Client();
            $response = $client->request('GET', $url, [
                'headers' => [
                    'accept' => 'application/json',
                    'authorization' => "Bearer {$this->token}",
                ],
                'timeout' => 30,
            ]);

            $data = json_decode($response->getBody()->getContents(), true);
            $ordenes = $data['elements'] ?? [];

            $resultado = [];
            foreach ($ordenes as $orden) {
                $ordenTimestamp = (int)($orden['createdTime'] / 1000);

                if ($ordenTimestamp >= ($startMs / 1000) && $ordenTimestamp <= ($endMs / 1000) && empty($orden['testMode'])) {
                    $employeeData = $orden['employee'] ?? [];
                    $pvInfo = $this->obtenerPuntoDeVenta($employeeData);

                    $employee = $employeeData['nickname']
                        ?? ($employeeData['name'] ?? ($employeeData['id'] ?? null));

                    $fechaOrden = new \DateTimeImmutable('@' . $ordenTimestamp);
                    $dia  = $fechaOrden->format('d') ?: null;
                    $mes  = $fechaOrden->format('m') ?: null;
                    $hora = $fechaOrden->format('His') ?: null;

                    $resultado[] = [
                        'id'         => $orden['id'] ?? null,
                        'empleado'   => $employee,
                        'puntoDeVenta' => $pvInfo['pto_vta'] ?? null,
                        'sucursal'   => $pvInfo['sucursal'] ?? null,
                        'caja'       => $pvInfo['caja'] ?? null,
                        'terminal'   => $pvInfo['terminal'] ?? null,
                        'dia'        => $dia,
                        'mes'        => $mes,
                        'hora'       => $hora,
                        'timestamp'  => $ordenTimestamp,
                        'estado'     => null,
                        'total'      => $orden['total'] ?? 0,
                        'refunds'    => $orden['refunds']['elements'] ?? [],
                    ];
                }
            }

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

            if (!empty($data['payments']['elements'])) {
                $pago = $data['payments']['elements'][0];

                // === CORRECCIÓN: obtener nombre de tarjeta desde MID ===
                $midPago = isset($pago['cardTransaction']['extra']['mid'])
                           ? (int) $pago['cardTransaction']['extra']['mid']
                           : null;

                $nombreTarjeta = $midPago
                           ? ($this->obtenerNombreTarjetaPorMid($midPago) ?? $pago['cardTransaction']['cardType'] ?? $pago['tender']['label'] ?? null)
                           : ($pago['cardTransaction']['cardType'] ?? $pago['tender']['label'] ?? null);

                if ($nombreTarjeta) {
                    $nombreTarjeta = strtoupper(substr($nombreTarjeta, 0, 20));
                    $nombreTarjeta = str_pad($nombreTarjeta, 20, " ", STR_PAD_RIGHT);
                }

                $terminal = $pago['cardTransaction']['extra']['terminalId'] ?? $pvInfo['terminal'] ?? null;
                $lote = $pago['cardTransaction']['extra']['batchNumber'] ?? null;

                if (isset($pago['cardTransaction']['extra']['installmentsNumber'])) {
                    $cuotas = (int) $pago['cardTransaction']['extra']['installmentsNumber'];
                    $tipoTarjeta = 'C';
                }
                if ($cuotas === null || $cuotas <= 0) {
                    $cuotas = 1;
                    $tipoTarjeta = 'D';
                }
            }

            $total = isset($data['total'])
                ? str_pad(number_format($data['total'] / 100, 2, '', ''), 12, "0", STR_PAD_LEFT)
                : str_pad('0', 10, "0", STR_PAD_LEFT);

            $idVenta = null;
            if (!empty($data['payments']['elements'][0]['cardTransaction']['paymentRef']['id'])) {
                $idVenta = $data['payments']['elements'][0]['cardTransaction']['paymentRef']['id'];
            }

            $receiptNumber = null;
            if (!empty($data['payments']['elements'][0]['cardTransaction']['extra']['receiptNumber'])) {
                $rawReceipt = $data['payments']['elements'][0]['cardTransaction']['extra']['receiptNumber'];
                $receiptNumber = str_pad($rawReceipt, 5, "0", STR_PAD_LEFT);
            }

            return [
                'idVenta'      => $idVenta,   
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
            "AMERICAN EXPRESS" => [9900027277, 9900027293, 9900027228, 9900027285, 9900027236, 9900027244, 9900027210, 9901629204, 9900027202, 9900027194, 9900027178, 9900027160, 9900027152, 9900027145, 9900685850, 9902434802],
            "MC-NATIVA" => [14690821, 14690858, 14690873, 14690886, 15495084, 15495097, 15495106, 15495119, 15495121, 15495361, 15495385, 15495398, 15495407, 15495411],
            "VISA" => [3250554],
            "NARANJA" => [110024623],
            "PLATINO 4 RIO" => [55000158],
            "PLATINO VILLTER" => [53002625],
            "BELL VILLE CORFA" => [22855],
            "JERARQUICO" =>  [5316],
            "CABAL" => [7300560003],
            "PAGOS QR IN CTA" => [31024330],
        ];

        foreach ($clavesComercio as $nombre => $mids) {
            if (in_array($mid, $mids, true)) {
                return $nombre; // Devuelvo exactamente como está en armaKey
            }
        }

        return null;
    }
}
