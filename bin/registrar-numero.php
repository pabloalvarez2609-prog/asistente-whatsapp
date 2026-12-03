<?php
declare(strict_types=1);

/**
 * Pasa el número de la app WhatsApp Business del celular a la API de Meta, con el número ya cargado en
 * config/config.php (whatsapp.id_numero). Lo usa bin/ultimo-paso.sh; se puede correr a mano:
 *
 *   php bin/registrar-numero.php pedir              Meta manda un código por SMS al número
 *   php bin/registrar-numero.php verificar 123456   confirma el código
 *   php bin/registrar-numero.php registrar          registra el número en la API (PIN nuevo, queda en storage/pin-registro.txt)
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

use Asistente\Config;
use Asistente\TransporteCurl;

$paso = $argv[1] ?? '';
$version = (string) Config::get('whatsapp.version', 'v21.0');
$id = (string) Config::get('whatsapp.id_numero');
$cabeceras = ['Authorization: Bearer ' . Config::get('whatsapp.token'), 'Content-Type: application/json'];
$http = new TransporteCurl();

$llamar = static function (string $ruta, array $cuerpo) use ($http, $cabeceras, $version, $id): bool {
    $r = $http->enviar('POST', "https://graph.facebook.com/$version/$id/$ruta", $cabeceras, json_encode($cuerpo), 30);
    $j = json_decode($r['cuerpo'], true);
    if ($r['status'] === 200 && ($j['success'] ?? false)) {
        return true;
    }
    fwrite(STDERR, 'Meta dijo (HTTP ' . $r['status'] . '): ' . ($j['error']['message'] ?? $r['cuerpo']) . PHP_EOL);
    return false;
};

switch ($paso) {
    case 'pedir':
        exit($llamar('request_code', ['code_method' => 'SMS', 'language' => 'es']) ? 0 : 1);
    case 'verificar':
        $codigo = preg_replace('/\D/', '', (string) ($argv[2] ?? ''));
        exit($codigo !== '' && $llamar('verify_code', ['code' => $codigo]) ? 0 : 1);
    case 'registrar':
        $archivo = carpetaAlmacen() . '/pin-registro.txt';
        $pin = is_file($archivo) ? trim((string) file_get_contents($archivo)) : sprintf('%06d', random_int(0, 999999));
        file_put_contents($archivo, $pin . PHP_EOL);
        @chmod($archivo, 0600);
        exit($llamar('register', ['messaging_product' => 'whatsapp', 'pin' => $pin]) ? 0 : 1);
    default:
        fwrite(STDERR, "Uso: php bin/registrar-numero.php pedir | verificar CODIGO | registrar\n");
        exit(2);
}
