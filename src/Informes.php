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

        $sql = "SELECT suc, caja, pto_vta
                FROM pv_comanderas 
                WHERE tipo = 'C'";
        $result = $mysqli->query($sql);

        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $nickname = str_pad($row['suc'] . $row['caja'], 4, "0", STR_PAD_LEFT);
                $this->puntosDeVenta[$nickname] = $row['pto_vta'];
            }
            $result->free();
        } else {
            self::logMessage("Error ejecutando consulta: " . $mysqli->error);
        }

        $mysqli->close();
    }

    private function obtenerPuntoDeVenta(array $employeeData): ?string
    {
        $employee = $employeeData['nickname'] 
            ?? ($employeeData['name'] ?? ($employeeData['id'] ?? null));

        if (!$employee) return null;
        $employee = str_pad($employee, 4, "0", STR_PAD_LEFT);

        return $this->puntosDeVenta[$employee] ?? null;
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

            $expand = rawurlencode("employee,payments,payments.cardTransaction,payments.device,payments.refunds");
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
                    $puntoDeVenta = $this->obtenerPuntoDeVenta($employeeData);

                    $employee = $employeeData['nickname'] ?? ($employeeData['name'] ?? ($employeeData['id'] ?? null));

                    $fechaOrden = new \DateTimeImmutable('@' . $ordenTimestamp);
                    $dia  = $fechaOrden->format('d') ?: null;
                    $mes  = $fechaOrden->format('m') ?: null;
                    $hora = $fechaOrden->format('His') ?: null;

                    // refunds asociados al primer pago (si existe)
                    $refunds = [];
                    if (!empty($orden['payments']['elements'][0]['refunds']['elements'])) {
                        foreach ($orden['payments']['elements'][0]['refunds']['elements'] as $r) {
                            $refunds[] = [
                                'id'     => $r['id'] ?? null,
                                'amount' => $r['amount'] ?? 0
                            ];
                        }
                    }

                    $resultado[] = [
                        'id'           => $orden['id'] ?? null,        
                        'empleado'     => $employee,
                        'puntoDeVenta' => $puntoDeVenta,
                        'dia'          => $dia,
                        'mes'          => $mes,
                        'hora'         => $hora,
                        'timestamp'    => $ordenTimestamp,
                        'estado'       => $estado,
                        'refunds'      => $refunds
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
            $expand = rawurlencode("payments,payments.cardTransaction,payments.device,payments.refunds,employee");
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
            $puntoDeVenta = $this->obtenerPuntoDeVenta($employeeData);

            $tipoTarjeta   = null;
            $nombreTarjeta = null;
            $terminal      = null;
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

                $terminal = $pago['device']['name'] 
                         ?? $pago['device']['id'] 
                         ?? null;
                if ($terminal) $terminal = substr($terminal, 0, 10);

                $lote = $pago['transactionInfo']['batchNumber'] ?? null;

                $cuotas = $pago['transactionInfo']['installmentsQuantity'] ?? null;
                if ($cuotas !== null && (int)$cuotas <= 0) $cuotas = 1;
            }

            $total = isset($data['total']) 
                ? str_pad(number_format($data['total'] / 100, 2, '', ''), 12, "0", STR_PAD_LEFT) 
                : str_pad('0', 12, "0", STR_PAD_LEFT);

            // refunds asociados
            $refunds = [];
            if (!empty($data['payments']['elements'][0]['refunds']['elements'])) {
                foreach ($data['payments']['elements'][0]['refunds']['elements'] as $r) {
                    $refunds[] = [
                        'id'     => $r['id'] ?? null,
                        'amount' => $r['amount'] ?? 0
                    ];
                }
            }

            return [
                'idVenta'       => $data['id'] ?? null,
                'puntoDeVenta'  => $puntoDeVenta,
                'total'         => $total,
                'dia'           => $dia,
                'mes'           => $mes,
                'año'           => $año,
                'hora'          => $hora,
                'tipoTarjeta'   => $tipoTarjeta,
                'nombreTarjeta' => $nombreTarjeta,
                'terminal'      => $terminal,
                'lote'          => $lote,
                'cuotas'        => $cuotas,
                'refunds'       => $refunds
            ];

        } catch (\Exception $e) {
            self::logMessage("Error en ObtenerDetallesOrden: " . $e->getMessage());
            return [];
        }
    }
}
