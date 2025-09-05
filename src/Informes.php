<?php

namespace ProyectoClover\Modulos;

class Informes extends Clover
{
    /**
     * Verifica que las credenciales estén cargadas antes de hacer una petición.
     * Si falta alguna, lanza una excepción.
     */
    private function checkCredenciales(): void
    {
        if (empty($this->token)) {
            throw new \RuntimeException("CLOVER_TOKEN no cargado, verifique su archivo .env");
        }
        if (empty($this->mid)) {
            throw new \RuntimeException("CLOVER_MID no cargado, verifique su archivo .env");
        }
        if (empty($this->baseUrl)) {
            throw new \RuntimeException("CLOVER_BASE_URL no cargado, verifique su archivo .env");
        }
    }

    /**
     * Función de prueba para traer datos del comercio usando el MID
     */
    public function PedirMID(): array
    {
        // Chequeamos que existan las credenciales antes de hacer la llamada
        $this->checkCredenciales();

        $url = "{$this->baseUrl}/{$this->mid}";
        self::logMessage("Solicitando info del comercio a $url");

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => [
                "accept: application/json",
                "authorization: Bearer {$this->token}",
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
        ]);

        $resp = curl_exec($ch);
        $httpcode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpcode !== 200) {
            self::logMessage("Error HTTP $httpcode: $resp");
            echo "Error HTTP $httpcode\n";
            return [];
        }

        $data = json_decode($resp, true);
        return $data ?: [];
    }

    // /**
    //  * Traer todos los pagos de un día completo (fecha en formato Y-m-d)
    //  */
    // public function PideTodoPorDia(string $fecha): array
    // {
    //     // Chequeamos credenciales
    //     $this->checkCredenciales();

    //     $dia = new \DateTimeImmutable($fecha);
    //     $startMs = $dia->getTimestamp() * 1000;
    //     $endMs   = $dia->modify('+1 day')->getTimestamp() * 1000;

    //     return $this->Pedir($startMs, $endMs);
    // }

    // /**
    //  * Traer todos los pagos de una orden específica
    //  */
    // public function PideTodoDeUnaOrden(string $orderId): array
    // {
    //     // Chequeamos credenciales
    //     $this->checkCredenciales();

    //     $url = "{$this->baseUrl}/{$this->mid}/orders/{$orderId}/payments";
    //     self::logMessage("Buscando pagos de la orden {$orderId}");

    //     $ch = curl_init($url);
    //     curl_setopt_array($ch, [
    //         CURLOPT_HTTPHEADER => [
    //             "accept: application/json",
    //             "authorization: Bearer {$this->token}",
    //         ],
    //         CURLOPT_RETURNTRANSFER => true,
    //         CURLOPT_TIMEOUT => 30,
    //     ]);

    //     $resp = curl_exec($ch);
    //     if ($resp === false) {
    //         self::logMessage("cURL error: " . curl_error($ch));
    //         return [];
    //     }

    //     $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    //     curl_close($ch);

    //     if ($code < 200 || $code >= 300) {
    //         self::logMessage("HTTP {$code}: {$resp}");
    //         return [];
    //     }

    //     $json = json_decode($resp, true);
    //     $pagos = $json['elements'] ?? [];

    //     self::logMessage("Pagos encontrados en orden {$orderId}: " . count($pagos));

    //     return $pagos;
    // }
}
