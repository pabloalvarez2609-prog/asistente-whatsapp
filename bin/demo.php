<?php
declare(strict_types=1);

/**
 * Charlas de demostración para que el dueño vea cómo trabaja el asistente (ver src/Demo.php).
 * El "cliente" es de guion; el asistente contesta de verdad (IA real, catálogo real). Al cliente no se le manda nada; los avisos al dueño sí llegan, con "DEMO".
 *
 *   php bin/demo.php                 una vuelta (la usa la tarea horaria, solo si está encendido y de 9 a 22 h de Argentina)
 *   php bin/demo.php --encender      las charlas siguen solas con la tarea horaria (2 mensajes por hora, de 9 a 22 h)
 *   php bin/demo.php --apagar        deja de sumar charlas (lo ya escrito queda)
 *   php bin/demo.php --ahora[=N]     escribe ya hasta N mensajes seguidos (todos si no se indica), con pausa para no pasar el límite de Groq
 *   php bin/demo.php --responder[=M] se queda M minutos (180 si no se indica) mirando el panel: cuando una persona del equipo le escribe a un
 *                                    cliente de demostración, el cliente le contesta (con IA, en su papel) a los pocos segundos
 *   php bin/demo.php --estado        cuántos mensajes faltan
 *   php bin/demo.php --borrar        borra las charlas de demostración del panel
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

use Asistente\Almacen;
use Asistente\Aplicacion;
use Asistente\Demo;
use Asistente\DemoTransporte;
use Asistente\TransporteCurl;
use Asistente\Util;

$bandera = carpetaAlmacen() . '/demo.activo';
$opcion = $argv[1] ?? '';
$almacen = new Almacen(carpetaAlmacen() . '/asistente.sqlite');

try {
    if ($opcion === '--borrar') {
        @unlink($bandera);
        echo 'Borradas ' . $almacen->demoBorrar() . " charlas de demostración. Las demostraciones quedaron apagadas.\n";
        return;
    }
    if ($opcion === '--encender') {
        file_put_contents($bandera, date('c'));
        echo 'Demostraciones encendidas: ' . Demo::sembrar($almacen, time()) . " charlas nuevas; siguen solas con la tarea horaria.\n";
        return;
    }
    if ($opcion === '--apagar') {
        @unlink($bandera);
        echo "Demostraciones apagadas (lo ya escrito queda en el panel).\n";
        return;
    }
    if ($opcion === '--estado') {
        echo (is_file($bandera) ? 'Encendidas' : 'Apagadas') . '. Faltan ' . Demo::pendientes($almacen) . " mensajes de cliente.\n";
        return;
    }

    // Los clientes contestan lo que les escribe una persona del equipo desde el panel (ver Demo::responderALaPersona).
    $responder = static function (int $ahoraSeg, callable $mostrar) use ($almacen): int {
        static $asistente = null, $groq = null; // se arman una sola vez aunque se llame cada pocos segundos
        if ($asistente === null) {
            [$asistente] = Aplicacion::asistente(new TransporteCurl(), $almacen);
            $groq = new Asistente\Groq(new TransporteCurl(), $almacen, (string) Asistente\Config::get('groq.clave'), (array) Asistente\Config::get('groq.modelos', ['openai/gpt-oss-120b', 'openai/gpt-oss-20b']));
        }
        return Demo::responderALaPersona($almacen, $asistente, static fn (array $mensajes): string => $groq->responder($mensajes, 200), $ahoraSeg, $mostrar);
    };
    $mostrarRespuesta = static function (string $nombre, string $texto): void {
        echo date('H:i:s') . " | $nombre: $texto\n";
    };
    if (str_starts_with($opcion, '--responder')) { // se queda mirando el panel y contesta por los clientes de demostración
        $minutos = preg_match('/^--responder=(\d+)$/', $opcion, $m) === 1 ? (int) $m[1] : 180;
        $hasta = time() + $minutos * 60;
        while (time() < $hasta) {
            try {
                $responder(time(), $mostrarRespuesta);
            } catch (Throwable $error) { // base ocupada con otro mensaje, IA caída, etc.: se reintenta en la próxima vuelta
                Util::registrar('errores', 'demo responder: ' . get_class($error) . ': ' . $error->getMessage());
            }
            sleep(8);
        }
        return;
    }

    $ahora = time();
    $ahoraAr =(int) (new DateTimeImmutable('now', new DateTimeZone('America/Argentina/Buenos_Aires')))->format('G');
    if ($opcion === '') { // la tarea horaria
        if (!is_file($bandera) || $ahoraAr < 9 || $ahoraAr >= 22) {
            return;
        }
        $responder($ahora, $mostrarRespuesta);
    } else {
        Demo::sembrar($almacen, $ahora);
    }

    [$asistente] = Aplicacion::asistente(new TransporteCurl(), $almacen);
    $total = 0;
    $limite = $opcion === '' ? Demo::POR_VUELTA : (preg_match('/^--ahora=(\d+)$/', $opcion, $m) === 1 ? (int) $m[1] : PHP_INT_MAX);
    $mostrar = static function (string $nombre, string $texto, int $paso, int $de): void {
        echo date('H:i:s') . " | $nombre ($paso/$de): $texto\n";
    };
    while ($total < $limite) {
        // Con --ahora no se espera la hora de cada mensaje (sinEspera); en la tarea horaria sí.
        $mandados = Demo::avanzar($almacen, $asistente, time(), 1, $mostrar, $opcion !== '');
        if ($mandados === 0) {
            break;
        }
        $total += $mandados;
        if ($opcion !== '' && $total < $limite) {
            sleep(45); // Groq gratis: ~8.000 tokens por minuto
        }
    }
    if ($total > 0 || $opcion !== '') {
        echo date('Y-m-d H:i:s') . " | demo: $total mensaje(s) de cliente\n";
    }
} catch (Throwable $error) {
    Util::registrar('errores', 'demo: ' . get_class($error) . ': ' . $error->getMessage());
    echo date('Y-m-d H:i:s') . ' | demo: ERROR ' . $error->getMessage() . "\n";
}
