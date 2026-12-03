<?php
declare(strict_types=1);

/**
 * Lee la web y deja la copia que usa el asistente (storage/catalogo.json).
 *
 * Se corre por cron 2 o 3 veces por día, y a mano cuando haga falta ("actualizar ahora"):
 *
 *   php bin/sincronizar.php            lectura normal
 *   php bin/sincronizar.php --forzar   acepta una lectura sin propiedades (si de verdad se dio de baja todo)
 *
 * Sale con código 0 si anduvo y 1 si falló; en ese caso conserva la copia anterior.
 * Solo lee la base de la web (sesión de solo lectura): no modifica nada de la web.
 * Ojo con la hora: el cron del hosting usa la hora del servidor (puede ser UTC, 3 horas más que Argentina).
 */

require dirname(__DIR__) . '/src/bootstrap.php';

use Asistente\Config;
use Asistente\FuenteBaseWeb;
use Asistente\Sincronizador;

$forzar = in_array('--forzar', $argv, true);

try {
    $fuente = new FuenteBaseWeb(
        FuenteBaseWeb::conectar((array) Config::get('web_db')),
        (int) (ajustes()['dias_cerradas'] ?? 30)
    );
    $resultado = (new Sincronizador($fuente, carpetaAlmacen()))->ejecutar($forzar);
} catch (Throwable $error) {
    fwrite(STDERR, date('Y-m-d H:i:s') . ' | NO SE PUDO LEER LA WEB: ' . $error->getMessage() . " (sigue la copia anterior)\n");
    file_put_contents(carpetaAlmacen() . '/errores.log', date('Y-m-d H:i:s') . ' ' . $error->getMessage() . "\n", FILE_APPEND | LOCK_EX);
    exit(1);
}

echo date('Y-m-d H:i:s') . ' | ' . $resultado['propiedades'] . ' propiedades | '
    . ($resultado['primera'] ? 'primera lectura' : ($resultado['igual'] ? 'sin cambios' : count($resultado['cambios']) . ' cambios')) . "\n";
foreach ($resultado['cambios'] as $cambio) {
    echo '  - ' . $cambio . "\n";
}
