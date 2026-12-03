<?php
declare(strict_types=1);

// Arranque común para los scripts de consola (bin/ y tests/) y, más adelante, el webhook.

define('RAIZ_ASISTENTE', dirname(__DIR__));

spl_autoload_register(static function (string $clase): void {
    if (!str_starts_with($clase, 'Asistente\\')) {
        return;
    }
    $ruta = RAIZ_ASISTENTE . '/src/' . str_replace('\\', '/', substr($clase, 10)) . '.php';
    if (is_file($ruta)) {
        require $ruta;
    }
});

$archivoConfig = RAIZ_ASISTENTE . '/config/config.php';
if (!is_file($archivoConfig)) {
    fwrite(STDERR, "Falta config/config.php (copiar config/config.example.php y completar).\n");
    exit(1);
}
Asistente\Config::cargar(require $archivoConfig);
date_default_timezone_set('America/Argentina/Buenos_Aires');
error_reporting(E_ALL);
ini_set('display_errors', PHP_SAPI === 'cli' ? '1' : '0');

/** Carpeta donde queda la copia de la web (catalogo.json) y la base del asistente. Nunca se sirve por internet. */
function carpetaAlmacen(): string
{
    $carpeta = (string) Asistente\Config::get('almacen', RAIZ_ASISTENTE . '/storage');
    if (!is_file($carpeta . '/.htaccess')) {
        @mkdir($carpeta, 0775, true);
        @file_put_contents($carpeta . '/.htaccess', "Require all denied\n"); // por si queda dentro de la carpeta pública
    }
    return $carpeta;
}

/** @return array<string, mixed> config/ajustes.php */
function ajustes(): array
{
    return require RAIZ_ASISTENTE . '/config/ajustes.php';
}
