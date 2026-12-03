<?php
declare(strict_types=1);

/**
 * Avisa al equipo si la copia de la web quedó vieja (la lectura programada dejó de andar).
 * Correr por cron una vez por hora:   php bin/vigilar.php
 * Con 3 lecturas por día, el mayor hueco normal es de unas 13 horas: pasadas 20 se avisa (una vez cada 12 horas).
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

use Asistente\Config;
use Asistente\Equipo;
use Asistente\Almacen;
use Asistente\TransporteCurl;
use Asistente\Util;
use Asistente\WhatsApp;

const HORAS_MAXIMAS = 20;

$catalogo = carpetaAlmacen() . '/catalogo.json';
$generado = is_file($catalogo) ? strtotime((string) (json_decode((string) file_get_contents($catalogo), true)['generado'] ?? '')) : false;
$antiguedad = is_file($catalogo) ? time() - ($generado !== false ? $generado : (int) filemtime($catalogo)) : PHP_INT_MAX;
if ($antiguedad < HORAS_MAXIMAS * 3600) {
    exit(0);
}
$marca = carpetaAlmacen() . '/vigilar.aviso';
if (is_file($marca) && time() - filemtime($marca) < 12 * 3600) {
    exit(0);
}
$mensaje = is_file($catalogo)
    ? 'La información de la inmobiliaria no se actualiza desde hace ' . intdiv($antiguedad, 3600) . ' horas. El asistente sigue contestando con lo último que leyó; hay que revisar la lectura programada.'
    : 'El asistente todavía no leyó la web: falta correr la primera lectura.';
Util::registrar('errores', 'vigilar: ' . $mensaje);
$http = new TransporteCurl();
$almacen = new Almacen(carpetaAlmacen() . '/asistente.sqlite');
$whatsapp = new WhatsApp($http, $almacen, (string) Config::get('whatsapp.token'), (string) Config::get('whatsapp.id_numero'), (string) Config::get('whatsapp.version', 'v21.0'));
// Es una falla del asistente, no una consulta: va a quien lo controla (equipo.admins); si no hay, al equipo.
$destinatarios = (array) Config::get('equipo.admins', []) ?: (array) Config::get('equipo.avisar', []);
$llegaron = (new Equipo($whatsapp, $destinatarios, Config::get('equipo.plantilla_aviso'), $almacen))->avisar('🔧 CONTROL: ' . $mensaje);
touch($marca);
echo date('Y-m-d H:i:s') . " | copia vieja, aviso enviado a $llegaron persona(s)\n";
