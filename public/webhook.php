<?php
declare(strict_types=1);

// Dirección que se carga en Meta (Webhook > Callback URL): https://<dominio>/<carpeta>/webhook.php
require dirname(__DIR__) . '/src/bootstrap.php';

use Asistente\Aplicacion;
use Asistente\Util;

$cabeceras = [];
foreach ($_SERVER as $clave => $valor) {
    if (str_starts_with($clave, 'HTTP_')) {
        $cabeceras[strtolower(str_replace('_', '-', substr($clave, 5)))] = (string) $valor;
    }
}

// Verificación de Meta: se anota que llegó y con qué largo de token (nunca el token), para poder diagnosticar un rechazo.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    Util::registrar('webhook', sprintf(
        'verificación: modo=%s token_largo=%d ua=%s',
        (string) ($_GET['hub_mode'] ?? $_GET['hub.mode'] ?? '-'),
        strlen((string) ($_GET['hub_verify_token'] ?? $_GET['hub.verify_token'] ?? '')),
        substr($cabeceras['user-agent'] ?? '-', 0, 60)
    ));
}

try {
    $respuesta = Aplicacion::webhook()->manejar(
        $_SERVER['REQUEST_METHOD'] ?? 'GET',
        $_GET,
        (string) file_get_contents('php://input'),
        $cabeceras
    );
} catch (Throwable $error) {
    Util::registrar('errores', 'webhook: ' . get_class($error) . ': ' . $error->getMessage());
    $respuesta = ['status' => 500, 'cuerpo' => 'Error', 'despues' => null];
}

// Se contesta a Meta ya mismo; lo que sigue (la IA, mandar los mensajes) corre con la conexión cerrada.
http_response_code($respuesta['status']);
header('Content-Type: text/plain; charset=utf-8');
header('Content-Length: ' . strlen($respuesta['cuerpo']));
header('Connection: close');
echo $respuesta['cuerpo'];

if ($respuesta['despues'] !== null) {
    ignore_user_abort(true);
    set_time_limit(150);
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } elseif (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
    } else {
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        flush();
    }
    ($respuesta['despues'])();
}
