<?php

namespace ProyectoClover\Modulos;
use GuzzleHttp\Client;

class Informes extends Clover
{


    
    private function obtenerPuntoDeVenta(array $employeeData): ?string
    {
        $employee = $employeeData['nickname'] 
                ?? ($employeeData['name'] ?? ($employeeData['id'] ?? null));

        if (!$employee) {
            return null;
        }

        $employee = str_pad($employee, 4, "0", STR_PAD_LEFT);
        $suc  = substr($employee, 0, 2);
        $caja = substr($employee, 2, 2);

        $host = "super-imperio.com.ar";
        $dbname = "login";
        $user = "soporte";
        $pass = "soportedesarrollo975";
 
        // Conexión MySQL
        $mysqli = new \mysqli($host, $user, $pass, $dbname);

        if ($mysqli->connect_errno) {
            self::logMessage("Error conectando a BD: " . $mysqli->connect_error);
            return null;
        }

        $sql = "SELECT pto_vta 
                FROM pv_comanderas 
                WHERE suc = ? AND caja = ? AND tipo = 'C' 
                LIMIT 1";

        $stmt = $mysqli->prepare($sql);

        if (!$stmt) {
            self::logMessage("Error preparando consulta: " . $mysqli->error);
            $mysqli->close();
            return null;
        }

        $stmt->bind_param("ss", $suc, $caja);
        $stmt->execute();
        $stmt->bind_result($pto_vta);
        $stmt->fetch();

        $stmt->close();
        $mysqli->close();

        return $pto_vta ?? null;
    }


    public function ObtenerResumenOrdenes(?string $fecha = null): array
    {
        try {
            $fechaObj = $fecha 
                ? new \DateTimeImmutable($fecha, new \DateTimeZone('UTC'))
                : new \DateTimeImmutable('today', new \DateTimeZone('UTC')); //Cambiar a yesterday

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
            // var_dump($data);
            // die();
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

                    $resultado[] = [
                        'id'       => $orden['id'] ?? null,        
                        'empleado' => $employee,
                        'puntoDeVenta' => $puntoDeVenta,
                        'dia'      => $dia,
                        'mes'      => $mes,
                        'hora'     => $hora,
                        'timestamp'=> $ordenTimestamp,
                        'estado'   => $estado,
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
            $puntoDeVenta = $this->obtenerPuntoDeVenta($employeeData);

            // Todos los campos empiezan como null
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
                if ($nombreTarjeta) {
                    $nombreTarjeta = substr($nombreTarjeta, 0, 20);
                }

                $terminal = $pago['device']['name'] 
                         ?? $pago['device']['id'] 
                         ?? null;
                if ($terminal) {
                    $terminal = substr($terminal, 0, 10);
                }

                $lote = $pago['transactionInfo']['batchNumber'] ?? null;

                $cuotas = $pago['transactionInfo']['installmentsQuantity'] ?? null;
                if ($cuotas !== null && (int)$cuotas <= 0) {
                    $cuotas = 1;
                }
            }

            return [
                'idVenta'       => $data['id'] ?? null,
                'puntoDeVenta'  => $puntoDeVenta,
                'total'         => isset($data['total']) ? $data['total'] / 100 : null,
                'dia'           => $dia,
                'mes'           => $mes,
                'año'           => $año,
                'hora'          => $hora,
                'tipoTarjeta'   => $tipoTarjeta,
                'nombreTarjeta' => $nombreTarjeta,
                'terminal'      => $terminal,
                'lote'          => $lote,
                'cuotas'        => $cuotas,
            ];

        } catch (\Exception $e) {
            self::logMessage("Error en ObtenerDetallesOrden: " . $e->getMessage());
            return [];
        }
    }
}
