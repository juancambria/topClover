<?php

namespace ProyectoClover\Modulos;
use GuzzleHttp\Client;

class Informes extends Clover
{
    private array $puntosDeVenta = [];

    public function __construct()
    {
        parent::__construct();
        $this->cargarPuntosDeVenta();
    }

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

    private function obtenerPuntoDeVenta(array $employeeData): ?array
    {
        $employee = (string) ($employeeData['nickname'] 
            ?? ($employeeData['name'] ?? ($employeeData['id'] ?? null)));

        if (!$employee) return null;

        $employee = str_pad($employee, 4, "0", STR_PAD_LEFT);

        // Busco en la caché primero
        if (isset($this->puntosDeVenta[$employee])) {
            return $this->puntosDeVenta[$employee];
        }

        // Fallback: consulta directa a BD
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
            // agrego a la caché para futuras consultas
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

    public function ObtenerResumenOrdenes(?string $fecha = null): array
    {
        try {
            $fechaObj = $fecha 
                ? new \DateTimeImmutable($fecha, new \DateTimeZone('UTC'))
                : new \DateTimeImmutable('yesterday', new \DateTimeZone('UTC'));

            $startMs = $fechaObj->setTime(0,0,0)->getTimestamp() * 1000;
            $endMs   = $fechaObj->setTime(23,59,59)->getTimestamp() * 1000;

            self::logMessage("Buscando órdenes de " . $fechaObj->format('Y-m-d'));

            $expand = rawurlencode("employee,payments,payments.cardTransaction,payments.device");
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
                    $estado = '.err';
                    if (!empty($orden['payments']['elements'])) {
                        foreach ($orden['payments']['elements'] as $pago) {
                            if (($pago['result'] ?? '') === 'SUCCESS') {
                                $estado = '.ok';
                                break;
                            }
                        }
                    }

                    $employeeData = $orden['employee'] ?? [];
                    $pvInfo = $this->obtenerPuntoDeVenta($employeeData);

                    $employee = $employeeData['nickname'] ?? ($employeeData['name'] ?? ($employeeData['id'] ?? null));

                    $fechaOrden = new \DateTimeImmutable('@' . $ordenTimestamp);
                    $dia  = $fechaOrden->format('d') ?: null;
                    $mes  = $fechaOrden->format('m') ?: null;
                    $hora = $fechaOrden->format('His') ?: null;

                    $resultado[] = [
                        'id'       => $orden['id'] ?? null,        
                        'empleado' => $employee,
                        'puntoDeVenta' => $pvInfo['pto_vta'] ?? null,
                        'sucursal' => $pvInfo['sucursal'] ?? null,
                        'caja'     => $pvInfo['caja'] ?? null,
                        'terminal' => $pvInfo['terminal'] ?? null,
                        'dia'      => $dia,
                        'mes'      => $mes,
                        'hora'     => $hora,
                        'timestamp'=> $ordenTimestamp,
                        'estado'   => $estado,
                        'total'    => $orden['total'] ?? 0, 
                        'refunds'  => $orden['payments']['elements'][0]['refunds']['elements'] ?? []
                    ];
                }
            }

            return $resultado;

        } catch (\Exception $e) {
            self::logMessage("Error en ObtenerResumenOrdenes: " . $e->getMessage());
            return [];
        }
    }

    public function ObtenerDetallesOrden(string $orderId): array
    {
        try {
            $expand = rawurlencode("payments,payments.cardTransaction,payments.device,employee");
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
            $terminal      = $pvInfo['terminal'] ?? null;
            $lote          = null;
            $cuotas        = null;

            if (!empty($data['payments']['elements'])) {
                $pago = $data['payments']['elements'][0];

                $typeCard = strtoupper($pago['cardTransaction']['extra']['func']?? '');
                $tipoTarjeta = ($typeCard === 'DEBIT') ? 'D' : (($typeCard === 'CREDIT') ? 'C' : null);

                $nombreTarjeta = $pago['cardTransaction']['cardType'] 
                              ?? $pago['tender']['label'] 
                              ?? null;
                if ($nombreTarjeta) $nombreTarjeta = substr($nombreTarjeta, 0, 20);

                $lote = $pago['transactionInfo']['batchNumber'] ?? null;

                $cuotas = $pago['transactionInfo']['installmentsQuantity'] ?? null;
                if ($cuotas !== null && (int)$cuotas <= 0) $cuotas = 1;
            }

            $total = isset($data['total']) 
                ? str_pad(number_format($data['total'] / 100, 2, '', ''), 10, "0", STR_PAD_LEFT) 
                : str_pad('0', 10, "0", STR_PAD_LEFT);

            return [
                'idVenta'       => $data['id'] ?? null,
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
                'lote'          => $lote,
                'cuotas'        => $cuotas,
                'refunds'       => $data['payments']['elements'][0]['refunds']['elements'] ?? []
            ];

        } catch (\Exception $e) {
            self::logMessage("Error en ObtenerDetallesOrden: " . $e->getMessage());
            return [];
        }
    }
}
