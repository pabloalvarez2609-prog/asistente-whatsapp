<?php
declare(strict_types=1);

/**
 * Retoma las charlas que quedaron sin contestar porque la IA no andaba: le contesta al cliente lo último que
 * escribió y sigue desde donde estaba. Lo corre bin/tarea.php cada hora; también se puede correr a mano:
 *
 *   php bin/reanudar.php
 *
 * Pasadas 20 horas se deja de intentar (WhatsApp solo deja escribirle al cliente dentro de las 24 h) y el de
 * control recibe el aviso para que le escriba una persona.
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

use Asistente\Almacen;
use Asistente\Aplicacion;
use Asistente\TransporteCurl;
use Asistente\Util;

if (ajustes()['activo'] ?? true) {
    $almacen = new Almacen(carpetaAlmacen() . '/asistente.sqlite');
    $pendientes = $almacen->conversacionesPendientes();
    if ($pendientes !== []) {
        [$asistente] = Aplicacion::asistente(new TransporteCurl(), $almacen);
        foreach ($pendientes as $contacto) {
            // Si justo lo está atendiendo el webhook, se deja para la próxima.
            $carpeta = carpetaAlmacen() . '/bloqueos';
            if (!is_dir($carpeta)) {
                @mkdir($carpeta, 0775, true);
            }
            $bloqueo = @fopen($carpeta . '/' . Util::soloDigitos($contacto) . '.lock', 'c');
            if ($bloqueo !== false && !flock($bloqueo, LOCK_EX | LOCK_NB)) {
                continue;
            }
            try {
                $resultado = $asistente->retomar($contacto);
            } catch (Throwable $error) {
                Util::registrar('errores', 'reanudar: ' . get_class($error) . ': ' . $error->getMessage());
                $resultado = 'error';
            } finally {
                if ($bloqueo !== false) {
                    flock($bloqueo, LOCK_UN);
                    fclose($bloqueo);
                }
            }
            echo date('Y-m-d H:i:s') . ' | reanudar ...' . substr($contacto, -4) . ": $resultado\n";
        }
    }
}
