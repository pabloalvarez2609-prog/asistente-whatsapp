<?php
declare(strict_types=1);

/**
 * Resumen de la mañana para los dueños (consultas sin atender, datos que faltan, alquileres y ventas cerrados).
 * No manda nada si no hay novedades. Lo corre bin/tarea.php a las 9:00 de Argentina; a mano:  php bin/resumen.php
 * Además anota a diario los cierres de la web: la copia solo los guarda unos días y así quedan para los números del mes.
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

use Asistente\Almacen;
use Asistente\Aplicacion;
use Asistente\Config;
use Asistente\Equipo;
use Asistente\Instantanea;
use Asistente\ResumenDueno;
use Asistente\TransporteCurl;

if (ajustes()['activo'] ?? true) {
    $almacen = new Almacen(carpetaAlmacen() . '/asistente.sqlite');
    $resumen = new ResumenDueno($almacen, Instantanea::desdeArchivo(carpetaAlmacen() . '/catalogo.json', ajustes()));
    $texto = $resumen->diario(time());
    if ($texto === null) {
        echo date('Y-m-d H:i:s') . " | resumen: nada para contar\n";
    } else {
        $equipo = new Equipo(Aplicacion::whatsapp(new TransporteCurl(), $almacen), (array) Config::get('equipo.avisar', []), Config::get('equipo.plantilla_aviso'), $almacen, new Asistente\WebApi(new TransporteCurl(), (string) Config::get('web_api.url', ''), (string) Config::get('web_api.clave', '')));
        echo date('Y-m-d H:i:s') . ' | resumen enviado a ' . $equipo->avisar($texto) . " persona(s)\n";
    }
}
