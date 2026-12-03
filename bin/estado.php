<?php
declare(strict_types=1);

/**
 * Revisa de punta a punta si el asistente está listo para atender y dice qué falta.
 *
 *   php bin/estado.php            revisa lo local (config, copia de la web, base propia, errores)
 *   php bin/estado.php --red      además prueba con internet: token de Meta, número, clave de Groq
 */

require dirname(__DIR__) . '/src/bootstrap.php';

use Asistente\Config;
use Asistente\TransporteCurl;

$red = in_array('--red', $argv, true);
$faltan = [];
$avisos = [];

function linea(string $marca, string $texto): void
{
    echo str_pad($marca, 7) . $texto . PHP_EOL;
}
function ok(string $texto): void { linea('OK', $texto); }
function falta(string $texto, array &$lista): void { linea('FALTA', $texto); $lista[] = $texto; }
function aviso(string $texto, array &$lista): void { linea('AVISO', $texto); $lista[] = $texto; }
function lleno(string $clave): bool
{
    $v = Config::get($clave);
    return is_string($v) && trim($v) !== '' && strtoupper(trim($v)) !== 'CAMBIAR';
}

echo "== Datos de WhatsApp (Meta)\n";
foreach (['whatsapp.token' => 'token de acceso', 'whatsapp.id_numero' => 'Phone number ID', 'whatsapp.app_secret' => 'App Secret'] as $clave => $nombre) {
    lleno($clave) ? ok($nombre) : falta($nombre . ' (llega con el número real)', $faltan);
}
lleno('whatsapp.verify_token') ? ok('token de verificación del webhook') : falta('token de verificación del webhook', $faltan);

echo "== Equipo y avisos\n";
$avisar = (array) Config::get('equipo.avisar', []);
count($avisar) > 0 ? ok(count($avisar) . ' número(s) reciben los avisos') : falta('números del equipo que reciben los avisos de visitas y derivaciones', $faltan);
lleno('equipo.plantilla_aviso')
    ? ok('plantilla de aviso: ' . Config::get('equipo.plantilla_aviso'))
    : aviso('sin plantilla de aviso: si nadie del equipo escribió en las últimas 24 h, el aviso de WhatsApp no llega', $avisos);

echo "== IA\n";
lleno('groq.clave') ? ok('clave de Groq cargada') : falta('clave de Groq', $faltan);

echo "== Copia de la web\n";
$catalogo = carpetaAlmacen() . '/catalogo.json';
if (!is_file($catalogo)) {
    falta('todavía no se leyó la web (php bin/sincronizar.php)', $faltan);
} else {
    $datos = json_decode((string) file_get_contents($catalogo), true);
    $horas = (time() - (int) strtotime((string) ($datos['generado'] ?? ''))) / 3600;
    $total = count($datos['propiedades'] ?? []);
    $total > 0 ? ok("$total propiedades en la copia") : falta('la copia no tiene propiedades', $faltan);
    $horas < 20 ? ok('copia de hace ' . round($horas, 1) . ' h') : falta('la copia tiene ' . round($horas) . ' h: la lectura programada no anda', $faltan);
}
echo '        sitio: ' . (string) Config::get('sitio.url_base') . PHP_EOL;

echo "== Actividad\n";
$base = carpetaAlmacen() . '/asistente.sqlite';
if (is_file($base)) {
    $pdo = (new Asistente\Almacen($base))->pdo();
    $conv = (int) $pdo->query('SELECT COUNT(*) FROM conversacion')->fetchColumn();
    $ultima = $pdo->query('SELECT MAX(ultima_actividad) FROM conversacion')->fetchColumn();
    $pend = (int) $pdo->query('SELECT COUNT(*) FROM consulta WHERE atendida = 0')->fetchColumn();
    ok("$conv conversaciones" . ($ultima ? ", la última: $ultima" : '') . ", $pend consulta(s) para el equipo sin atender");
} else {
    ok('sin conversaciones todavía');
}
foreach (['errores', 'whatsapp', 'webhook'] as $nombre) {
    $archivo = carpetaAlmacen() . "/$nombre.log";
    if (is_file($archivo) && filesize($archivo) > 0) {
        $ultimas = array_slice(file($archivo, FILE_IGNORE_NEW_LINES), -3);
        aviso("$nombre.log tiene entradas; las últimas:", $avisos);
        foreach ($ultimas as $l) { echo '        ' . substr($l, 0, 200) . PHP_EOL; }
    }
}

if ($red) {
    echo "== Con internet\n";
    $http = new TransporteCurl();
    if (lleno('whatsapp.token') && lleno('whatsapp.id_numero')) {
        $version = (string) Config::get('whatsapp.version', 'v21.0');
        $r = $http->enviar('GET', "https://graph.facebook.com/$version/" . Config::get('whatsapp.id_numero') . '?fields=display_phone_number,verified_name,quality_rating,code_verification_status,platform_type',
            ['Authorization: Bearer ' . Config::get('whatsapp.token')], null, 20);
        $j = json_decode($r['cuerpo'], true);
        if ($r['status'] === 200) {
            ok('Meta acepta el token. Número: ' . ($j['display_phone_number'] ?? '?') . ' | nombre: ' . ($j['verified_name'] ?? '?') . ' | calidad: ' . ($j['quality_rating'] ?? '?'));
            if (($j['platform_type'] ?? '') === 'ON_PREMISE') {
                falta('el número sigue en la app WhatsApp Business del celular: falta pasarlo a la API (bash bin/ultimo-paso.sh)', $faltan);
            } else {
                ok('el número está en la API de WhatsApp (' . ($j['platform_type'] ?? '?') . ')');
            }
        } else {
            falta('Meta rechazó el token o el ID: ' . ($j['error']['message'] ?? $r['cuerpo']), $faltan);
        }
    } else {
        linea('-', 'Meta: sin token e ID todavía, no se prueba');
    }
    if (lleno('groq.clave')) {
        $r = $http->enviar('GET', 'https://api.groq.com/openai/v1/models', ['Authorization: Bearer ' . Config::get('groq.clave')], null, 20);
        $r['status'] === 200 ? ok('Groq acepta la clave') : falta('Groq rechazó la clave (HTTP ' . $r['status'] . ')', $faltan);
    }
}

echo PHP_EOL;
if ($faltan === []) {
    echo "LISTO: el asistente puede atender." . ($avisos ? ' Hay avisos arriba para mirar.' : '') . PHP_EOL;
    exit(0);
}
echo 'FALTAN ' . count($faltan) . " cosa(s):" . PHP_EOL;
foreach ($faltan as $f) { echo " - $f" . PHP_EOL; }
exit(2);
