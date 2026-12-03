<?php
declare(strict_types=1);

namespace Asistente;

/** Cliente de la API de WhatsApp Business (Cloud API de Meta). */
final class WhatsApp
{
    /** Errores de Meta que se resuelven cambiando el formato del número o usando una plantilla. */
    public const NO_EN_LISTA = 131030;
    public const FUERA_DE_VENTANA = 131047;

    public function __construct(
        private readonly Transporte $http,
        private readonly Almacen $almacen,
        private readonly string $token,
        private readonly string $idNumero,
        private readonly string $version = 'v21.0',
    ) {
    }

    private function base(): string
    {
        return 'https://graph.facebook.com/' . $this->version;
    }

    /** @return list<string> */
    private function cabeceras(bool $json = true): array
    {
        return array_values(array_filter(['Authorization: Bearer ' . $this->token, $json ? 'Content-Type: application/json' : null]));
    }

    // ------------------------------------------------------------------ envíos

    /** @return array{ok: bool, id: ?string, codigo: ?int, error: ?string} */
    public function enviarTexto(string $a, string $texto): array
    {
        return $this->mensaje($a, ['type' => 'text', 'text' => ['body' => $texto, 'preview_url' => false]]);
    }

    /** @return array{ok: bool, id: ?string, codigo: ?int, error: ?string} */
    public function enviarImagen(string $a, string $mediaId, ?string $pie = null): array
    {
        return $this->mensaje($a, ['type' => 'image', 'image' => array_filter(['id' => $mediaId, 'caption' => $pie])]);
    }

    /** @return array{ok: bool, id: ?string, codigo: ?int, error: ?string} */
    public function enviarUbicacion(string $a, float $lat, float $lng, string $nombre, string $direccion): array
    {
        return $this->mensaje($a, ['type' => 'location', 'location' => ['latitude' => $lat, 'longitude' => $lng, 'name' => $nombre, 'address' => $direccion]]);
    }

    /**
     * Plantilla aprobada: es lo único que se puede mandar fuera de las 24 h desde el último mensaje del cliente.
     * @param list<string> $parametros Texto de las variables de la plantilla, en orden.
     * @return array{ok: bool, id: ?string, codigo: ?int, error: ?string}
     */
    public function enviarPlantilla(string $a, string $nombre, array $parametros, string $idioma = 'es_AR'): array
    {
        $componentes = $parametros
            ? [['type' => 'body', 'parameters' => array_map(static fn (string $p): array => ['type' => 'text', 'text' => $p], $parametros)]]
            : [];
        return $this->mensaje($a, ['type' => 'template', 'template' => ['name' => $nombre, 'language' => ['code' => $idioma], 'components' => $componentes]]);
    }

    /** Tilde azul y el "escribiendo" mientras se arma la respuesta. No es grave si falla. */
    public function marcarLeido(string $waId, bool $escribiendo = true): void
    {
        if (str_starts_with($waId, 'wamid.DEMO')) { // mensaje de un cliente de demostración
            return;
        }
        $cuerpo = ['messaging_product' => 'whatsapp', 'status' => 'read', 'message_id' => $waId];
        if ($escribiendo) {
            $cuerpo['typing_indicator'] = ['type' => 'text'];
        }
        $this->http->enviar('POST', $this->base() . '/' . $this->idNumero . '/messages', $this->cabeceras(), json_encode($cuerpo), 10);
    }

    /**
     * Manda un mensaje. Si Meta dice que el número no está en la lista de prueba (131030), prueba la otra forma de
     * escribir un número argentino (con y sin el 9 después del 54) y se acuerda de la que funcionó.
     * @param array<string, mixed> $contenido
     * @return array{ok: bool, id: ?string, codigo: ?int, error: ?string}
     */
    private function mensaje(string $a, array $contenido): array
    {
        if ($this->almacen->esDemo($a)) { // cliente de demostración: no se manda nada de verdad
            return ['ok' => true, 'id' => 'wamid.DEMO' . bin2hex(random_bytes(6)), 'codigo' => null, 'error' => null];
        }
        $destino = $this->almacen->destinoPara($a);
        $resultado = $this->publicar($destino, $contenido);
        if (!$resultado['ok'] && $resultado['codigo'] === self::NO_EN_LISTA) {
            foreach (self::variantes($destino) as $variante) {
                $reintento = $this->publicar($variante, $contenido);
                if ($reintento['ok']) {
                    $this->almacen->recordarDestino($a, $variante);
                    return $reintento;
                }
            }
        }
        return $resultado;
    }

    /** @return array{ok: bool, id: ?string, codigo: ?int, error: ?string} */
    private function publicar(string $destino, array $contenido): array
    {
        $cuerpo = ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $destino] + $contenido;
        $respuesta = $this->http->enviar('POST', $this->base() . '/' . $this->idNumero . '/messages', $this->cabeceras(), json_encode($cuerpo, JSON_UNESCAPED_UNICODE), 20);
        $datos = json_decode($respuesta['cuerpo'], true);
        if ($respuesta['status'] === 200 && isset($datos['messages'][0]['id'])) {
            return ['ok' => true, 'id' => (string) $datos['messages'][0]['id'], 'codigo' => null, 'error' => null];
        }
        $codigo = isset($datos['error']['code']) ? (int) $datos['error']['code'] : null;
        $detalle = $datos['error']['message'] ?? $respuesta['cuerpo'];
        Util::registrar('whatsapp', "envío falló status={$respuesta['status']} codigo=" . ($codigo ?? '-') . ' ' . mb_substr((string) $detalle, 0, 160));
        return ['ok' => false, 'id' => null, 'codigo' => $codigo, 'error' => (string) $detalle];
    }

    /** @return list<string> */
    private static function variantes(string $numero): array
    {
        if (preg_match('/^549(\d+)$/', $numero, $m)) {
            return ['54' . $m[1]];
        }
        if (preg_match('/^54(?!9)(\d+)$/', $numero, $m)) {
            return ['549' . $m[1]];
        }
        return [];
    }

    // ------------------------------------------------------------------ archivos

    /** Baja un audio o imagen que mandó el cliente. @return array{bytes: string, mime: string}|null */
    public function descargar(string $mediaId): ?array
    {
        $info = $this->http->enviar('GET', $this->base() . '/' . rawurlencode($mediaId), $this->cabeceras(false), null, 15);
        $datos = json_decode($info['cuerpo'], true);
        if ($info['status'] !== 200 || empty($datos['url'])) {
            Util::registrar('whatsapp', "no se pudo ubicar el archivo status={$info['status']}");
            return null;
        }
        $archivo = $this->http->enviar('GET', (string) $datos['url'], $this->cabeceras(false), null, 40);
        if ($archivo['status'] !== 200 || $archivo['cuerpo'] === '') {
            Util::registrar('whatsapp', "no se pudo bajar el archivo status={$archivo['status']}");
            return null;
        }
        return ['bytes' => $archivo['cuerpo'], 'mime' => (string) ($datos['mime_type'] ?? 'application/octet-stream')];
    }

    /**
     * Mensaje con botones de respuesta (hasta 3, de hasta 20 letras cada uno): al tocar uno, a nosotros nos llega su título como un mensaje de texto.
     * @param list<array{id: string, titulo: string}> $botones
     * @return array{ok: bool, id: ?string, codigo: ?int, error: ?string}
     */
    public function enviarBotones(string $a, string $texto, array $botones): array
    {
        $botones = array_map(static fn (array $b): array => ['type' => 'reply', 'reply' => ['id' => mb_substr($b['id'], 0, 256), 'title' => mb_substr($b['titulo'], 0, 20)]], array_slice($botones, 0, 3));
        return $this->mensaje($a, ['type' => 'interactive', 'interactive' => ['type' => 'button', 'body' => ['text' => mb_substr($texto, 0, 1024)], 'action' => ['buttons' => $botones]]]);
    }

    /** @return array{ok: bool, id: ?string, codigo: ?int, error: ?string} */
    public function enviarAudio(string $a, string $mediaId): array
    {
        return $this->mensaje($a, ['type' => 'audio', 'audio' => ['id' => $mediaId]]);
    }

    /** Sube un audio (ogg/opus, mp4/aac, mp3) a WhatsApp y devuelve su id para mandarlo. */
    public function subirAudio(string $bytes, string $mime): ?string
    {
        $extension = ['audio/ogg' => 'ogg', 'audio/mp4' => 'm4a', 'audio/mpeg' => 'mp3'][$mime] ?? 'ogg';
        $respuesta = $this->http->multipart(
            $this->base() . '/' . $this->idNumero . '/media',
            $this->cabeceras(false),
            ['messaging_product' => 'whatsapp', 'type' => $mime],
            ['file' => ['audio.' . $extension, $mime, $bytes]],
            40
        );
        $id = json_decode($respuesta['cuerpo'], true)['id'] ?? null;
        if ($respuesta['status'] !== 200 || $id === null) {
            Util::registrar('whatsapp', "no se pudo subir un audio status={$respuesta['status']}");
            return null;
        }
        return (string) $id;
    }

    /** Sube una imagen JPG o PNG a WhatsApp y devuelve su id para mandarla. */
    public function subirImagen(string $bytes, string $mime): ?string
    {
        $respuesta = $this->http->multipart(
            $this->base() . '/' . $this->idNumero . '/media',
            $this->cabeceras(false),
            ['messaging_product' => 'whatsapp', 'type' => $mime],
            ['file' => [$mime === 'image/png' ? 'foto.png' : 'foto.jpg', $mime, $bytes]],
            40
        );
        $id = json_decode($respuesta['cuerpo'], true)['id'] ?? null;
        if ($respuesta['status'] !== 200 || $id === null) {
            Util::registrar('whatsapp', "no se pudo subir una imagen status={$respuesta['status']}");
            return null;
        }
        return (string) $id;
    }
}
