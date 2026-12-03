<?php
declare(strict_types=1);

/**
 * Carga datos en config/config.php sin abrirlo ni mostrarlos: llegan por la entrada estándar como JSON.
 *
 *   echo '{"whatsapp.id_numero":"123","equipo.avisar":["+54 342 000-0001"]}' | php bin/configurar.php
 *
 * Solo acepta las claves de la lista de abajo. Valida el formato, deja el archivo con permisos 600 y
 * guarda la versión anterior como config.php.anterior.
 */

$archivo = dirname(__DIR__) . '/config/config.php';
if (!is_file($archivo)) {
    fwrite(STDERR, "Falta config/config.php\n");
    exit(1);
}

$cambios = json_decode((string) stream_get_contents(STDIN), true);
if (!is_array($cambios) || $cambios === []) {
    fwrite(STDERR, "No llegó nada para cargar.\n");
    exit(1);
}

function numeroArgentino(string $texto): ?string
{
    $d = ltrim((string) preg_replace('/\D+/', '', $texto), '0');
    if (strlen($d) === 10) {
        return '549' . $d;
    }
    if (str_starts_with($d, '54') && !str_starts_with($d, '549') && strlen($d) === 12) {
        return '549' . substr($d, 2);
    }
    return strlen($d) >= 11 && strlen($d) <= 15 ? $d : null;
}

/** @return array{0: bool, 1: mixed, 2: string} ok, valor limpio, motivo */
function limpiar(string $clave, mixed $valor): array
{
    switch ($clave) {
        case 'whatsapp.token':
            $v = trim((string) $valor);
            return [preg_match('/^[A-Za-z0-9_\-]{60,}$/', $v) === 1, $v, 'el token de acceso es una cadena larga sin espacios'];
        case 'whatsapp.id_numero':
            $v = trim((string) $valor);
            return [preg_match('/^\d{10,20}$/', $v) === 1, $v, 'el Phone number ID son solo dígitos (no es el teléfono)'];
        case 'whatsapp.app_secret':
            $v = trim((string) $valor);
            return [preg_match('/^[a-f0-9]{32}$/i', $v) === 1, $v, 'el App Secret son 32 caracteres (0-9 y a-f)'];
        case 'whatsapp.version':
            return [preg_match('/^v\d+\.\d$/', (string) $valor) === 1, (string) $valor, 'formato v21.0'];
        case 'equipo.avisar':
        case 'equipo.admins':
            $lista = [];
            foreach ((array) $valor as $numero) {
                $n = numeroArgentino((string) $numero);
                if ($n === null) {
                    return [false, null, 'número no válido: ' . $numero];
                }
                $lista[] = $n;
            }
            return [true, array_values(array_unique($lista)), ''];
        case 'equipo.plantilla_aviso':
            $v = trim((string) $valor);
            return [$v === '' || preg_match('/^[a-z0-9_]{1,512}$/', $v) === 1, $v === '' ? null : $v, 'nombre de plantilla: minúsculas, números y _'];
        case 'sitio.url_base':
            $v = rtrim(trim((string) $valor), '/');
            return [preg_match('#^https://[a-z0-9.\-]+$#i', $v) === 1, $v, 'dirección con https:// y sin barra final'];
        case 'panel.clave':
            $v = trim((string) $valor);
            return [preg_match('/^[A-Za-z0-9]{32,80}$/', $v) === 1, $v, 'la clave del panel de chats son 32 a 80 letras y números (es la misma en la web y acá)'];
        case 'groq.clave':
            $v = trim((string) $valor);
            return [str_starts_with($v, 'gsk_') && strlen($v) > 30, $v, 'la clave de Groq empieza con gsk_'];
    }
    return [false, null, 'clave no permitida'];
}

$config = require $archivo;
$avisos = [];
foreach ($cambios as $clave => $valor) {
    [$ok, $limpio, $motivo] = limpiar((string) $clave, $valor);
    if (!$ok) {
        fwrite(STDERR, "No se cargó nada. $clave: $motivo\n");
        exit(1);
    }
    $ruta = explode('.', (string) $clave);
    $ultima = array_pop($ruta);
    $destino = &$config;
    foreach ($ruta as $parte) {
        if (!isset($destino[$parte]) || !is_array($destino[$parte])) {
            $destino[$parte] = [];
        }
        $destino = &$destino[$parte];
    }
    $destino[$ultima] = $limpio;
    unset($destino);
    $avisos[] = "  cargado: $clave" . (is_array($limpio) ? ' (' . implode(', ', $limpio) . ')' : '');
}

copy($archivo, $archivo . '.anterior');
chmod($archivo . '.anterior', 0600);
$temporal = $archivo . '.nuevo';
file_put_contents($temporal, "<?php\n// Actualizado por bin/configurar.php el " . date('Y-m-d H:i') . "\nreturn " . var_export($config, true) . ";\n");
chmod($temporal, 0600);
rename($temporal, $archivo);
echo implode(PHP_EOL, $avisos) . PHP_EOL . 'Listo.' . PHP_EOL;
