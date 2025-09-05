<?php

namespace ProyectoClover\Modulos;

class Clover
{
    // === Propiedades de la clase === //
    protected static string $logFile = ''; // Ruta al archivo de logs
    protected string $token;              // Token de Clover
    protected string $mid;                // Merchant ID
    protected string $baseUrl;            // URL base de Clover API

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

        // === Cargar variables desde el archivo .env === //
        $envFile = __DIR__ . '/.env';  // Busca el .env en la misma carpeta que Clover.php
        if (!file_exists($envFile)) {
            throw new \RuntimeException(".env no encontrado en $envFile");
        }

        // Procesa cada línea del archivo .env
        foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            if ($line && $line[0] !== '#') { // Ignora comentarios y líneas vacías
                putenv(trim($line));
            }
        }

        // === Leer credenciales desde las variables de entorno === //
        $this->token   = getenv('CLOVER_TOKEN') ?: null;
        $this->mid     = getenv('CLOVER_MID') ?: null;
        $this->baseUrl = getenv('CLOVER_BASE_URL') ?: 'https://apisandbox.dev.clover.com/v3/merchants';

        // === Validar que los valores requeridos existan === //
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
     * Inicializa la ruta del log dependiendo del entorno
     */
    private static function initLogPath() {
        if (strpos(__DIR__, '/var/www/integracionClover') === 0) {
            // Entorno producción
            self::$logFile = '/var/www/integracionClover/logs/clover.log';
        } else {
            // Entorno local
            self::$logFile = __DIR__ . '/../logs/clover.log';
        }

        // Crear carpeta logs si no existe
        $dir = dirname(self::$logFile);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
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
     * Consulta los pagos de Clover entre dos timestamps
     */
    public function Pedir(int $startMs, int $endMs): array
    {
        $url = "{$this->baseUrl}/{$this->mid}/payments";
        $filter = rawurlencode("createdTime>={$startMs} AND createdTime<{$endMs}");
        $expand = rawurlencode("order,employee,tender");
        $url = "{$url}?filter={$filter}&expand={$expand}&limit=1000";

        self::logMessage("Buscando pagos entre {$startMs} y {$endMs}");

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
        if ($resp === false) {
            self::logMessage("cURL error: " . curl_error($ch));
            return [];
        }

        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($code < 200 || $code >= 300) {
            self::logMessage("HTTP {$code}: {$resp}");
            return [];
        }

        $json = json_decode($resp, true);
        $pagos = $json['elements'] ?? [];

        self::logMessage("Pagos encontrados: " . count($pagos));

        return $pagos;
    }
}
