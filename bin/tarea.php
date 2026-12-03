<?php
declare(strict_types=1);

/**
 * Tarea horaria (cron, minuto 15 de cada hora). Hace dos cosas:
 *   - a las 16 y a las 22 (hora del servidor, UTC) lee la web: junto con la tarea de las 11 son las 8, 13 y 19 hs de Argentina;
 *   - retoma las charlas que quedaron sin contestar porque la IA no andaba (bin/reanudar.php);
 *   - recuerda a los dueños los datos que se les preguntó y no contestaron (bin/recordar.php);
 *   - a las 12 UTC (9:00 de Argentina) les manda el resumen del día (bin/resumen.php);
 *   - siempre comprueba que la copia de la web no esté vieja (bin/vigilar.php).
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

use Asistente\Config;
use Asistente\FuenteBaseWeb;
use Asistente\Sincronizador;
use Asistente\Util;

if (in_array((int) gmdate('G'), [16, 22], true)) {
    try {
        $fuente = new FuenteBaseWeb(FuenteBaseWeb::conectar((array) Config::get('web_db')), (int) (ajustes()['dias_cerradas'] ?? 30));
        $resultado = (new Sincronizador($fuente, carpetaAlmacen()))->ejecutar();
        echo date('Y-m-d H:i:s') . ' | ' . $resultado['propiedades'] . ' propiedades | '
            . ($resultado['igual'] ? 'sin cambios' : count($resultado['cambios']) . ' cambios') . "\n";
    } catch (Throwable $error) {
        Util::registrar('errores', 'tarea: no se pudo leer la web: ' . $error->getMessage());
        echo date('Y-m-d H:i:s') . " | NO SE PUDO LEER LA WEB (sigue la copia anterior)\n";
    }
}

require __DIR__ . '/reanudar.php';
require __DIR__ . '/espera.php';
require __DIR__ . '/recordar.php';
require __DIR__ . '/demo.php'; // charlas de demostración (solo si están encendidas: php bin/demo.php --encender)
if ((int) gmdate('G') === 12) { // 9:00 de Argentina
    require __DIR__ . '/resumen.php';
}
require __DIR__ . '/vigilar.php';
