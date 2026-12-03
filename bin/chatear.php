<?php
declare(strict_types=1);

/**
 * Chat de práctica: escribís como si fueras un cliente y contesta el asistente de verdad (IA real, catálogo real).
 * WhatsApp es de mentira: no se manda nada a nadie y no se toca la base de conversaciones del servidor.
 * Muestra también lo que recibirían los dueños y el de control.
 *
 *   php bin/chatear.php [nombre]
 *
 * Para hacer de dueño, empezá la línea con  d:  (por ejemplo  d: sí, aceptan mascotas chicas  o  d: ¿qué hay pendiente?).
 * Comandos: /nuevo (empieza otra conversación desde cero), /salir.
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

use Asistente\Almacen;
use Asistente\Aplicacion;
use Asistente\Config;
use Asistente\Transporte;
use Asistente\TransporteCurl;

const CLIENTE = '5493425000000';
const DUENOS = '5493425000001';

/** Groq de verdad; WhatsApp y Meta, de mentira (lo que "manda" se muestra en pantalla). */
final class Simulado implements Transporte
{
    public function __construct(private readonly TransporteCurl $real, private readonly string $control)
    {
    }

    public function enviar(string $metodo, string $url, array $cabeceras = [], ?string $cuerpo = null, int $timeout = 30): array
    {
        if (str_contains($url, 'api.groq.com')) {
            return $this->real->enviar($metodo, $url, $cabeceras, $cuerpo, $timeout);
        }
        if (str_ends_with($url, '/messages')) {
            $m = json_decode((string) $cuerpo, true);
            if (!isset($m['status'])) {
                $this->mostrar($m);
            }
            return ['status' => 200, 'cuerpo' => json_encode(['messages' => [['id' => 'wamid.' . uniqid()]]]), 'cabeceras' => []];
        }
        return ['status' => 404, 'cuerpo' => '', 'cabeceras' => []];
    }

    public function multipart(string $url, array $cabeceras, array $campos, array $archivos, int $timeout = 60): array
    {
        return ['status' => 200, 'cuerpo' => json_encode(['id' => 'MEDIA' . uniqid()]), 'cabeceras' => []];
    }

    private function mostrar(array $m): void
    {
        $para = (string) ($m['to'] ?? '');
        $etiqueta = $para === CLIENTE ? "\033[32m🤖 Asistente\033[0m" : ($para === $this->control ? "\033[33m🔧 CONTROL (te llega a vos)\033[0m" : "\033[36m📣 DUEÑOS\033[0m");
        $cuerpo = match ($m['type'] ?? '') {
            'text' => (string) $m['text']['body'],
            'image' => '🖼  [foto]',
            'location' => '📍 [pin: ' . ($m['location']['name'] ?? '') . ']',
            'template' => '[plantilla ' . ($m['template']['name'] ?? '') . ']',
            default => '[' . ($m['type'] ?? '?') . ']',
        };
        echo "$etiqueta: " . str_replace("\n", "\n    ", $cuerpo) . "\n";
    }
}

$temporal = sys_get_temp_dir() . '/asistente-chat-' . getmypid();
mkdir($temporal);
copy(RAIZ_ASISTENTE . '/storage/catalogo.json', $temporal . '/catalogo.json');
$config = require RAIZ_ASISTENTE . '/config/config.php';
$config['almacen'] = $temporal;
$config['equipo']['avisar'] = [DUENOS];
Config::cargar($config);

$control = (string) (((array) Config::get('equipo.admins', []))[0] ?? '');
$control = preg_replace('/\D/', '', $control) ?? '';
$http = new Simulado(new TransporteCurl(), $control);
$nombre = $argv[1] ?? 'Cliente';
$numero = 0;
$crear = static fn (): Almacen => new Almacen($GLOBALS['temporal'] . '/chat' . $GLOBALS['numero'] . '.sqlite');
$almacen = $crear();
[$asistente, , $duenos] = Aplicacion::asistente($http, $almacen);

echo "Chat de práctica (IA real, WhatsApp de mentira). Escribí como cliente; con  d:  hablás como dueño. /nuevo = otra conversación, /salir = terminar.\n\n";
$n = 0;
while (true) {
    echo "\033[1mVos:\033[0m ";
    $texto = trim((string) fgets(STDIN));
    if ($texto === '' ) {
        if (feof(STDIN)) {
            break;
        }
        continue;
    }
    if ($texto === '/salir') {
        break;
    }
    if ($texto === '/nuevo') {
        $numero++;
        $almacen = $crear();
        [$asistente, , $duenos] = Aplicacion::asistente($http, $almacen);
        echo "--- conversación nueva ---\n\n";
        continue;
    }
    if (preg_match('/^d:\s*(.+)$/iu', $texto, $m) === 1) {
        $duenos->atiende(DUENOS, [['id' => 'wamid.D' . ++$n, 'tipo' => 'text', 'texto' => $m[1], 'media_id' => null]]);
        echo "\n";
        continue;
    }
    $asistente->atender(CLIENTE, $nombre, [['id' => 'wamid.C' . ++$n, 'tipo' => 'text', 'texto' => $texto, 'media_id' => null]]);
    echo "\n";
}
array_map('unlink', glob($temporal . '/*') ?: []);
@rmdir($temporal);
