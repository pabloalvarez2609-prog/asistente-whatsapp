<?php
declare(strict_types=1);

/**
 * Crea en Meta la plantilla de aviso (categoría Utilidad) con la que el asistente le escribe al equipo cuando
 * pasaron más de 24 h desde su último mensaje, y carga su nombre en la configuración (equipo.plantilla_aviso).
 * Meta la revisa: suele aprobarla en minutos; hasta entonces los avisos solo llegan dentro de las 24 h.
 *
 *   php bin/crear-plantilla.php [ID_DE_LA_CUENTA_WHATSAPP]     (por defecto )
 *   php bin/crear-plantilla.php --estado                        muestra si ya está aprobada
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

use Asistente\Config;
use Asistente\TransporteCurl;

const NOMBRE = 'aviso_equipo';

$version = (string) Config::get('whatsapp.version', 'v21.0');
$cuenta = preg_match('/^\d{10,}$/', (string) ($argv[1] ?? '')) === 1 ? $argv[1] : '';
$cabeceras = ['Authorization: Bearer ' . Config::get('whatsapp.token'), 'Content-Type: application/json'];
$http = new TransporteCurl();

if (($argv[1] ?? '') === '--estado') {
    $r = $http->enviar('GET', "https://graph.facebook.com/$version/$cuenta/message_templates?name=" . NOMBRE . '&fields=name,status,category,language,rejected_reason', $cabeceras, null, 20);
    echo $r['cuerpo'] . PHP_EOL;
    exit($r['status'] === 200 ? 0 : 1);
}

$cuerpo = [
    'name' => NOMBRE,
    'language' => 'es_AR',
    'category' => 'UTILITY',
    'components' => [[
        'type' => 'BODY',
        'text' => 'Aviso del asistente de Inmobiliaria Ejemplo: {{1}} Respondé a este mensaje para recibir el detalle.',
        'example' => ['body_text' => [['Pidieron una visita a la propiedad 126 para el sábado a la mañana.']]],
    ]],
];
$r = $http->enviar('POST', "https://graph.facebook.com/$version/$cuenta/message_templates", $cabeceras, json_encode($cuerpo, JSON_UNESCAPED_UNICODE), 30);
$j = json_decode($r['cuerpo'], true);
if ($r['status'] !== 200) {
    fwrite(STDERR, 'Meta dijo (HTTP ' . $r['status'] . '): ' . ($j['error']['error_user_msg'] ?? $j['error']['message'] ?? $r['cuerpo']) . PHP_EOL);
    exit(1);
}
echo 'Plantilla enviada a revisión: ' . NOMBRE . ' (estado: ' . ($j['status'] ?? '?') . ')' . PHP_EOL;
passthru('cd ' . escapeshellarg(dirname(__DIR__)) . ' && printf %s ' . escapeshellarg(json_encode(['equipo.plantilla_aviso' => NOMBRE])) . ' | php bin/configurar.php');
