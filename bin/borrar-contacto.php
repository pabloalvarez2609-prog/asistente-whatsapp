<?php
declare(strict_types=1);

/**
 * Borra todo lo que el asistente guardó de una persona (la conversación, sus consultas y el destino recordado).
 * Es lo que prometemos en la política de privacidad cuando alguien pide que se eliminen sus datos.
 *
 *   php bin/borrar-contacto.php 3420000000
 *
 * Se compara por los últimos 10 dígitos, así que sirve 3420000000, +54 9 342 000-0000 o 5493420000000.
 */

require dirname(__DIR__) . '/src/bootstrap.php';

use Asistente\Almacen;

$numero = substr((string) preg_replace('/\D+/', '', $argv[1] ?? ''), -10);
if (strlen($numero) < 10) {
    fwrite(STDERR, "Uso: php bin/borrar-contacto.php <número con característica, ej. 3420000000>\n");
    exit(1);
}

$pdo = (new Almacen(carpetaAlmacen() . '/asistente.sqlite'))->pdo();
$total = 0;
foreach (['conversacion', 'pendiente', 'consulta', 'destino'] as $tabla) {
    $borrados = $pdo->prepare("DELETE FROM $tabla WHERE substr(contacto, -10) = ?");
    $borrados->execute([$numero]);
    $total += $borrados->rowCount();
}
echo $total > 0 ? "Borrado: $total registro(s) del número terminado en ..." . substr($numero, -4) . "\n" : "No había nada guardado de ese número.\n";
