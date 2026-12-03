<?php
declare(strict_types=1);

namespace Asistente;

/**
 * Lo que usa el panel de la web para mostrar los chats "como en WhatsApp" y escribirle a los clientes.
 * La web la llama de servidor a servidor con una clave compartida (panel.clave): el navegador nunca la ve.
 */
final class PanelApi
{
    /** WhatsApp solo deja mandar texto libre dentro de las 24 h desde el último mensaje del cliente. */
    public const VENTANA_SEGUNDOS = 86400;

    public function __construct(
        private readonly Almacen $almacen,
        private readonly WhatsApp $whatsapp,
        private readonly string $clave,
    ) {
    }

    /**
     * @param array<string, mixed> $consulta Parámetros de la URL
     * @param array<string, mixed> $cuerpo   JSON del pedido (en los POST)
     * @param string|null $audio Bytes del audio grabado en el panel (solo en la acción enviar_audio)
     * @return array{status: int, datos: array<string, mixed>}
     */
    public function manejar(string $metodo, array $consulta, array $cuerpo, string $claveRecibida, ?int $ahora = null, ?string $audio = null): array
    {
        $ahora ??= time();
        if ($this->clave === '') {
            return $this->respuesta(503, ['error' => 'El panel de chats no está configurado.']);
        }
        if (!hash_equals($this->clave, $claveRecibida)) {
            return $this->respuesta(401, ['error' => 'Clave inválida.']);
        }
        $accion = (string) ($consulta['accion'] ?? '');
        try {
            return match (true) {
                $metodo === 'GET' && $accion === 'chats'     => $this->chats($ahora),
                $metodo === 'GET' && $accion === 'buscar'    => $this->buscar((string) ($consulta['q'] ?? '')),
                $metodo === 'GET' && $accion === 'mensajes'  => $this->mensajes((string) ($consulta['contacto'] ?? ''), (int) ($consulta['desde'] ?? 0), $ahora),
                $metodo === 'POST' && $accion === 'enviar'   => $this->enviar((string) ($cuerpo['contacto'] ?? ''), (string) ($cuerpo['texto'] ?? ''), $ahora),
                $metodo === 'POST' && $accion === 'enviar_audio' => $this->enviarAudio((string) ($cuerpo['contacto'] ?? ''), (string) $audio, (int) ($cuerpo['duracion'] ?? 0), $ahora),
                $metodo === 'POST' && $accion === 'modo'     => $this->modo((string) ($cuerpo['contacto'] ?? ''), (string) ($cuerpo['modo'] ?? '')),
                $metodo === 'POST' && $accion === 'leer'     => $this->leer((string) ($cuerpo['contacto'] ?? '')),
                default                                      => $this->respuesta(404, ['error' => 'Acción desconocida.']),
            };
        } catch (\Throwable $error) {
            Util::registrar('errores', 'panel-api: ' . get_class($error) . ': ' . $error->getMessage());
            return $this->respuesta(500, ['error' => 'Error del servidor.']);
        }
    }

    /** @return array{status: int, datos: array<string, mixed>} */
    private function chats(int $ahora): array
    {
        $lista = [];
        $textos = $this->almacen->textosDeClientes();
        foreach ($this->almacen->chats() as $chat) {
            $lista[] = $chat + [
                'tema'            => self::temaDe($textos[$chat['contacto']] ?? '', $chat['motivo']),
                'demo'            => $this->almacen->esDemo($chat['contacto']),
                'ventana_abierta' => $this->ventanaAbierta($chat['contacto'], $ahora),
                'espera_minutos'  => $this->esperaMinutos($chat['contacto'], $chat['modo'], $ahora),
            ];
        }
        return $this->respuesta(200, ['chats' => $lista, 'sin_leer_total' => array_sum(array_column($lista, 'sin_leer'))]);
    }

    /** Minúsculas y sin tildes, letra por letra (el largo no cambia: sirve para marcar la coincidencia en el texto original). */
    public static function plegar(string $texto): string
    {
        return strtr(mb_strtolower($texto), ['á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a', 'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e', 'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i', 'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o', 'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u', 'ñ' => 'n']);
    }

    /**
     * Busca lo que se dijeron en los chats: sin importar mayúsculas ni tildes, y con todas las palabras escritas (en cualquier orden).
     * Devuelve, por chat, cuántos mensajes coinciden y un fragmento del más reciente.
     * @return array{status: int, datos: array<string, mixed>}
     */
    private function buscar(string $q): array
    {
        $terminos = array_values(array_filter(preg_split('/\s+/u', self::plegar(trim(mb_substr($q, 0, 80)))) ?: [], static fn (string $t): bool => $t !== ''));
        if ($terminos === [] || mb_strlen(implode('', $terminos)) < 2) {
            return $this->respuesta(200, ['resultados' => []]);
        }
        $porChat = [];
        foreach ($this->almacen->mensajesParaBuscar() as $mensaje) { // del más nuevo al más viejo
            $plano = self::plegar($mensaje['texto']);
            foreach ($terminos as $termino) {
                if (!str_contains($plano, $termino)) {
                    continue 2;
                }
            }
            $contacto = $mensaje['contacto'];
            if (!isset($porChat[$contacto])) {
                $inicio = max(0, (int) mb_strpos($plano, $terminos[0]) - 40);
                $fragmento = mb_substr($mensaje['texto'], $inicio, 120);
                $porChat[$contacto] = ['contacto' => $contacto, 'coincidencias' => 0, 'fragmento' => ($inicio > 0 ? '…' : '') . $fragmento . ($inicio + 120 < mb_strlen($mensaje['texto']) ? '…' : ''), 'sentido' => $mensaje['sentido'], 'hora' => $mensaje['hora']];
            }
            $porChat[$contacto]['coincidencias']++;
        }
        return $this->respuesta(200, ['resultados' => array_slice(array_values($porChat), 0, 100)]);
    }

    /**
     * En qué solapa del panel va un chat, según lo que escribió el cliente: locales (comercial), venta, alquiler u otros.
     * Un chat que el asistente ya pasó a una persona por una compra cuenta como venta.
     * @return 'locales'|'venta'|'alquiler'|'otros'
     */
    public static function temaDe(string $textoDelCliente, ?string $motivo = null): string
    {
        $texto = mb_strtolower($textoDelCliente);
        if (preg_match('/\b(locales?|comerciales?|oficinas?|galp[oó]n(es)?|dep[oó]sitos?|negocios?|fondo de comercio)\b/u', $texto)) {
            return 'locales';
        }
        if ($motivo === 'venta' || preg_match('/\b(compr\w*|vend\w*|vent[ao]s?|invert\w*|inversi[oó]n|financ\w*|hipotec\w*|escritur\w*)\b/u', $texto)) {
            return 'venta';
        }
        if (preg_match('/\b(alquil\w*|rent[ao]\w*)\b/u', $texto)) {
            return 'alquiler';
        }
        return 'otros';
    }

    /** @return array{status: int, datos: array<string, mixed>} */
    private function mensajes(string $contacto, int $desdeId, int $ahora): array
    {
        $contacto = Util::soloDigitos($contacto);
        if ($contacto === '') {
            return $this->respuesta(400, ['error' => 'Falta el contacto.']);
        }
        $conversacion = $this->almacen->conversacion($contacto);
        return $this->respuesta(200, [
            'contacto'        => $contacto,
            'nombre'          => $conversacion['nombre'],
            'demo'            => $this->almacen->esDemo($contacto),
            'modo'            => $this->almacen->modoDe($contacto),
            'ventana_abierta' => $this->ventanaAbierta($contacto, $ahora),
            'ventana_cierra'  => $this->cierreDeVentana($contacto),
            'espera_minutos'  => $this->esperaMinutos($contacto, $this->almacen->modoDe($contacto), $ahora),
            'cerrada'         => $this->almacen->cerradaDe($contacto),
            'mensajes'        => $this->almacen->mensajesDe($contacto, $desdeId),
        ]);
    }

    /** @return array{status: int, datos: array<string, mixed>} */
    private function enviar(string $contacto, string $texto, int $ahora): array
    {
        $contacto = Util::soloDigitos($contacto);
        $texto = trim($texto);
        if ($contacto === '' || $texto === '') {
            return $this->respuesta(400, ['error' => 'Falta el contacto o el texto.']);
        }
        if (mb_strlen($texto) > 4000) {
            return $this->respuesta(400, ['error' => 'El mensaje es demasiado largo.']);
        }
        if ($this->almacen->ultimoMensajeDelCliente($contacto) === null) {
            return $this->respuesta(404, ['error' => 'Ese chat no existe.']);
        }
        if (!$this->ventanaAbierta($contacto, $ahora)) {
            return $this->respuesta(409, ['error' => 'fuera_de_ventana', 'mensaje' => 'Pasaron más de 24 horas desde el último mensaje del cliente: WhatsApp solo deja contestar cuando el cliente escribe de nuevo.']);
        }
        $resultado = $this->whatsapp->enviarTexto($contacto, $texto);
        $id = $this->almacen->registrarMensaje($contacto, 's', 'persona', 'texto', $texto, $resultado['id'], $resultado['ok'] ? 'enviado' : 'fallido');
        $this->almacen->ponerModo($contacto, 'persona', 'panel'); // si una persona escribe, el asistente no se mete en el medio
        $this->almacen->reabrir($contacto); // si una persona le escribe, la charla vuelve a estar abierta
        if (!$resultado['ok']) {
            return $this->respuesta(502, ['error' => 'No se pudo enviar el mensaje por WhatsApp.', 'id' => $id]);
        }
        return $this->respuesta(200, ['ok' => true, 'id' => $id]);
    }

    /** Nota de voz grabada en el panel. El formato se reconoce por el contenido (no por lo que diga el navegador). */
    public const AUDIO_MAXIMO_BYTES = 8 * 1024 * 1024;

    /** @return array{status: int, datos: array<string, mixed>} */
    private function enviarAudio(string $contacto, string $bytes, int $duracion, int $ahora): array
    {
        $contacto = Util::soloDigitos($contacto);
        if ($contacto === '' || $bytes === '') {
            return $this->respuesta(400, ['error' => 'Falta el contacto o el audio.']);
        }
        if (strlen($bytes) > self::AUDIO_MAXIMO_BYTES) {
            return $this->respuesta(413, ['error' => 'El audio es demasiado largo.']);
        }
        $mime = self::tipoDeAudio($bytes);
        if ($mime === null) {
            return $this->respuesta(415, ['error' => 'formato_no_aceptado', 'mensaje' => 'Este navegador grabó el audio en un formato que WhatsApp no acepta. Probá con Brave, Chrome o Firefox actualizados.']);
        }
        if ($this->almacen->ultimoMensajeDelCliente($contacto) === null) {
            return $this->respuesta(404, ['error' => 'Ese chat no existe.']);
        }
        if (!$this->ventanaAbierta($contacto, $ahora)) {
            return $this->respuesta(409, ['error' => 'fuera_de_ventana', 'mensaje' => 'Pasaron más de 24 horas desde el último mensaje del cliente: WhatsApp solo deja contestar cuando el cliente escribe de nuevo.']);
        }
        $duracion = max(0, min($duracion, 3600));
        $texto = sprintf('Audio (%d:%02d)', intdiv($duracion, 60), $duracion % 60);
        $mediaId = $this->whatsapp->subirAudio($bytes, $mime);
        $resultado = $mediaId === null
            ? ['ok' => false, 'id' => null]
            : $this->whatsapp->enviarAudio($contacto, $mediaId);
        $id = $this->almacen->registrarMensaje($contacto, 's', 'persona', 'audio', $texto, $resultado['id'], $resultado['ok'] ? 'enviado' : 'fallido');
        $this->almacen->ponerModo($contacto, 'persona', 'panel');
        $this->almacen->reabrir($contacto);
        if (!$resultado['ok']) {
            return $this->respuesta(502, ['error' => 'No se pudo enviar el audio por WhatsApp.', 'id' => $id]);
        }
        return $this->respuesta(200, ['ok' => true, 'id' => $id]);
    }

    /** @return string|null audio/ogg (opus), audio/mp4 (aac) o audio/mpeg; null si WhatsApp no lo acepta (por ejemplo webm). */
    private static function tipoDeAudio(string $bytes): ?string
    {
        if (str_starts_with($bytes, 'OggS')) {
            return 'audio/ogg';
        }
        if (substr($bytes, 4, 4) === 'ftyp') {
            return 'audio/mp4';
        }
        if (str_starts_with($bytes, 'ID3') || (strlen($bytes) > 2 && ord($bytes[0]) === 0xFF && (ord($bytes[1]) & 0xE0) === 0xE0)) {
            return 'audio/mpeg';
        }
        return null;
    }

    /** @return array{status: int, datos: array<string, mixed>} */
    private function modo(string $contacto, string $modo): array
    {
        $contacto = Util::soloDigitos($contacto);
        if ($contacto === '' || !in_array($modo, ['bot', 'persona'], true)) {
            return $this->respuesta(400, ['error' => 'Pedido inválido.']);
        }
        $this->almacen->ponerModo($contacto, $modo, 'panel');
        $this->almacen->reabrir($contacto);
        return $this->respuesta(200, ['ok' => true, 'modo' => $modo]);
    }

    /** @return array{status: int, datos: array<string, mixed>} */
    private function leer(string $contacto): array
    {
        $contacto = Util::soloDigitos($contacto);
        if ($contacto === '') {
            return $this->respuesta(400, ['error' => 'Falta el contacto.']);
        }
        $ultimo = $this->almacen->ultimoEntrante($contacto);
        $this->almacen->marcarChatLeido($contacto);
        if ($ultimo !== null && $ultimo['wa_id'] !== null && $ultimo['wa_id'] !== '') {
            $this->whatsapp->marcarLeido($ultimo['wa_id'], false); // el cliente ve los tildes azules recién cuando alguien abre el chat
        }
        return $this->respuesta(200, ['ok' => true]);
    }

    /** Hace cuántos minutos espera respuesta de una persona (solo en chats que atiende una persona); null si no espera. */
    private function esperaMinutos(string $contacto, string $modo, int $ahora): ?int
    {
        if ($modo !== 'persona' || $this->almacen->cerradaDe($contacto) !== null) {
            return null; // con la conversación finalizada nadie espera nada
        }
        $desde = $this->almacen->esperandoDesde($contacto);
        return $desde === null ? null : max(0, intdiv($ahora - $desde, 60));
    }

    private function cierreDeVentana(string $contacto): ?int
    {
        $ultimo = $this->almacen->ultimoMensajeDelCliente($contacto);
        return $ultimo === null ? null : $ultimo + self::VENTANA_SEGUNDOS;
    }

    private function ventanaAbierta(string $contacto, int $ahora): bool
    {
        $cierre = $this->cierreDeVentana($contacto);
        return $cierre !== null && $cierre > $ahora;
    }

    /** @return array{status: int, datos: array<string, mixed>} */
    private function respuesta(int $status, array $datos): array
    {
        return ['status' => $status, 'datos' => $datos];
    }
}
