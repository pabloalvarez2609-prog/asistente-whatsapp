<?php
declare(strict_types=1);

/**
 * Preguntas que el asistente le hizo a los dueños y siguen sin respuesta: a las 3 horas se las recuerda una vez;
 * pasadas 20 horas las da por vencidas y avisa al de control para que le escriba una persona al cliente.
 * Lo corre bin/tarea.php cada hora; también se puede correr a mano:  php bin/recordar.php
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

use Asistente\Almacen;
use Asistente\Aplicacion;
use Asistente\Config;
use Asistente\Equipo;
use Asistente\TransporteCurl;

if (ajustes()['activo'] ?? true) {
    $almacen = new Almacen(carpetaAlmacen() . '/asistente.sqlite');
    if ($almacen->preguntasAbiertas() !== []) {
        $http = new TransporteCurl();
        [, , $duenos] = Aplicacion::asistente($http, $almacen);
        $equipo = new Equipo(Aplicacion::whatsapp($http, $almacen), (array) Config::get('equipo.avisar', []), Config::get('equipo.plantilla_aviso'), $almacen, new Asistente\WebApi($http, (string) Config::get('web_api.url', ''), (string) Config::get('web_api.clave', '')));
        $resultado = $duenos->recordar($equipo, time());
        echo date('Y-m-d H:i:s') . " | preguntas a los dueños: {$resultado['recordadas']} recordada(s), {$resultado['vencidas']} vencida(s)\n";
    }
}
