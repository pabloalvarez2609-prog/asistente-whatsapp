<?php
declare(strict_types=1);

namespace Asistente;

final class Util
{
    public static function numero(float|int $valor, int $decimales = 0): string
    {
        return number_format($valor, $decimales, ',', '.');
    }

    /** Distancia en metros entre dos coordenadas (haversine). */
    public static function distanciaMetros(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $radio = 6371000;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        return 2 * $radio * asin(min(1, sqrt($a)));
    }

    /** Una línea en storage/<archivo>.log. Nunca van tokens ni el texto de los mensajes de los clientes. */
    public static function registrar(string $archivo, string $mensaje): void
    {
        $carpeta = carpetaAlmacen();
        if (!is_dir($carpeta)) {
            @mkdir($carpeta, 0775, true);
        }
        @file_put_contents($carpeta . '/' . $archivo . '.log', date('Y-m-d H:i:s') . ' ' . $mensaje . "\n", FILE_APPEND | LOCK_EX);
    }

    /** Solo dígitos, para comparar números de teléfono. */
    public static function soloDigitos(string $texto): string
    {
        return preg_replace('/\D+/', '', $texto) ?? '';
    }
}
