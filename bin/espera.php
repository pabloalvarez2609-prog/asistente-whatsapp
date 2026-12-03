<?php
declare(strict_types=1);

/**
 * Clientes esperando que una persona les conteste (consultas de compra): aviso al cliente a los 5 minutos y recordatorios
 * a los dueños a los 5 minutos, 1 hora y 4 horas. Va en un cron cada 5 minutos (hPanel > Cron Jobs):
 *
 *   *\/5 * * * *  php ~/asistente/bin/espera.php
 *
 * Además lo revisan cada mensaje que entra por el webhook y la tarea horaria (bin/tarea.php).
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

use Asistente\Almacen;
use Asistente\Aplicacion;
use Asistente\TransporteCurl;
use Asistente\Util;

try {
    $avisos = Aplicacion::espera(new TransporteCurl(), new Almacen(carpetaAlmacen() . '/asistente.sqlite'))->revisar();
    if ($avisos > 0) {
        echo date('Y-m-d H:i:s') . " | espera: $avisos aviso(s)\n";
    }
} catch (Throwable $error) {
    Util::registrar('errores', 'espera: ' . get_class($error) . ': ' . $error->getMessage());
    echo date('Y-m-d H:i:s') . ' | espera: ERROR ' . $error->getMessage() . "\n";
}
