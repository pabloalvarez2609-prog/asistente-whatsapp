<?php
declare(strict_types=1);

// La llama el panel de la web (de servidor a servidor) con la clave compartida en el encabezado X-Panel-Key.
require dirname(__DIR__) . '/src/bootstrap.php';

use Asistente\Almacen;
use Asistente\Aplicacion;
use Asistente\Config;
use Asistente\PanelApi;
use Asistente\TransporteCurl;
use Asistente\Util;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

try {
    $almacen = new Almacen(carpetaAlmacen() . '/asistente.sqlite');
    $api = new PanelApi($almacen, Aplicacion::whatsapp(new TransporteCurl(), $almacen), (string) Config::get('panel.clave', ''));
    $audio = null;
    if (isset($_FILES['audio']) && is_uploaded_file((string) $_FILES['audio']['tmp_name']) && (int) $_FILES['audio']['error'] === UPLOAD_ERR_OK) {
        $audio = (string) file_get_contents($_FILES['audio']['tmp_name']);
        $cuerpo = $_POST; // el audio viaja como formulario, no como JSON
    } else {
        $cuerpo = json_decode((string) file_get_contents('php://input'), true);
    }
    $resultado = $api->manejar(
        $_SERVER['REQUEST_METHOD'] ?? 'GET',
        $_GET,
        is_array($cuerpo) ? $cuerpo : [],
        (string) ($_SERVER['HTTP_X_PANEL_KEY'] ?? ''),
        null,
        $audio
    );
} catch (Throwable $error) {
    Util::registrar('errores', 'panel-api: ' . get_class($error) . ': ' . $error->getMessage());
    $resultado = ['status' => 500, 'datos' => ['error' => 'Error del servidor.']];
}

http_response_code($resultado['status']);
echo json_encode($resultado['datos'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
