<?php
declare(strict_types=1);

namespace Asistente;

use CURLFile;

final class TransporteCurl implements Transporte
{
    public function enviar(string $metodo, string $url, array $cabeceras = [], ?string $cuerpo = null, int $timeout = 30): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $metodo,
            CURLOPT_HTTPHEADER     => $cabeceras,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => true,
        ]);
        if ($cuerpo !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $cuerpo);
        }
        return $this->ejecutar($ch);
    }

    public function multipart(string $url, array $cabeceras, array $campos, array $archivos, int $timeout = 60): array
    {
        $temporales = [];
        $datos = $campos;
        foreach ($archivos as $campo => [$nombre, $mime, $bytes]) {
            $ruta = tempnam(sys_get_temp_dir(), 'asist');
            file_put_contents($ruta, $bytes);
            $temporales[] = $ruta;
            $datos[$campo] = new CURLFile($ruta, $mime, $nombre);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $datos,
            CURLOPT_HTTPHEADER     => $cabeceras,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);
        try {
            return $this->ejecutar($ch);
        } finally {
            foreach ($temporales as $ruta) {
                @unlink($ruta);
            }
        }
    }

    /** @param \CurlHandle $ch */
    private function ejecutar($ch): array
    {
        $cabeceras = [];
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($ch, string $linea) use (&$cabeceras): int {
            $partes = explode(':', $linea, 2);
            if (count($partes) === 2) {
                $cabeceras[strtolower(trim($partes[0]))] = trim($partes[1]);
            }
            return strlen($linea);
        });
        $cuerpo = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($cuerpo === false) {
            $motivo = curl_error($ch);
            curl_close($ch);
            return ['status' => 0, 'cuerpo' => $motivo, 'cabeceras' => []];
        }
        curl_close($ch);
        return ['status' => $status, 'cuerpo' => (string) $cuerpo, 'cabeceras' => $cabeceras];
    }
}
