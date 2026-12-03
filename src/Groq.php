<?php
declare(strict_types=1);

namespace Asistente;

/**
 * Cliente de Groq. Prueba los modelos de la lista en orden: si uno se queda sin cupo, queda
 * frenado el tiempo que indica Groq y se sigue con el siguiente (el cupo es por modelo).
 */
final class Groq
{
    private const URL = 'https://api.groq.com/openai/v1';

    /** Modelo que contestó la última vez (para ver cuál está respondiendo). */
    public ?string $ultimoModelo = null;

    /** Frases que Whisper "escucha" en audios mudos o con ruido (se comparan sin mayúsculas ni puntuación). */
    private const ALUCINACIONES_WHISPER = [
        'subtítulos realizados por la comunidad de amara.org', 'subtítulos por la comunidad de amara.org',
        'subtítulos realizados por la comunidad de amara.org.', 'amara.org', 'subtitulado por la comunidad de amara.org',
        'gracias por ver el video', 'gracias por ver el vídeo', 'gracias por ver', 'gracias por vernos', 'gracias por su atención',
        'suscríbete', 'suscríbete al canal', 'suscríbanse', 'no olvides suscribirte', 'hasta la próxima', 'nos vemos en el próximo video',
        'música', 'aplausos', 'risas', 'ruido', 'silencio',
    ];

    /** Ayuda a Whisper con las palabras del rubro (acierta más con "expensas", "monoambiente" o los nombres de calles). */
    private const PISTA_AUDIO = 'Conversación en español rioplatense sobre alquileres y ventas de propiedades en Santa Fe, Argentina: departamento, monoambiente, dormitorios, expensas, mascotas, garantía, recibos de sueldo, visita.';

    /** Seguridad promedio por debajo de la cual el texto se confirma antes de usarlo (0 = seguro, más negativo = más dudas). */
    private const SEGURIDAD_MINIMA = -0.8;

    /** Groq acepta archivos de hasta 25 MB. */
    private const AUDIO_MAXIMO = 24 * 1024 * 1024;

    /** @param list<string> $modelos */
    public function __construct(
        private readonly Transporte $http,
        private readonly Almacen $almacen,
        private readonly string $clave,
        private readonly array $modelos,
        private readonly string $modeloAudio = 'whisper-large-v3-turbo',
        private readonly int $segundosMaximos = 45,
    ) {
    }

    /**
     * @param list<array{role: string, content: string}> $mensajes El primero es el del sistema.
     * @throws IaNoDisponible
     */
    public function responder(array $mensajes, int $maxTokens = 600): string
    {
        $limite = microtime(true) + $this->segundosMaximos;
        $motivos = [];
        foreach ($this->modelos as $modelo) {
            if ($this->almacen->frenadoHasta($modelo) > microtime(true)) {
                $motivos[] = "$modelo frenado";
                continue;
            }
            for ($intento = 1; $intento <= 2 && microtime(true) < $limite; $intento++) {
                $respuesta = $this->http->enviar('POST', self::URL . '/chat/completions', $this->cabeceras(), json_encode($this->cuerpo($modelo, $mensajes, $maxTokens), JSON_UNESCAPED_UNICODE), 40);
                $estado = $respuesta['status'];
                if ($estado === 200) {
                    $texto = self::limpiar((string) (json_decode($respuesta['cuerpo'], true)['choices'][0]['message']['content'] ?? ''));
                    if ($texto !== '') {
                        $this->ultimoModelo = $modelo;
                        return $texto;
                    }
                    $motivos[] = "$modelo vacío";
                    continue; // gpt-oss a veces gasta todo en razonar y devuelve vacío: un segundo intento suele alcanzar
                }
                if ($estado === 429) {
                    $this->almacen->frenar($modelo, self::esperaSugerida($respuesta));
                    $motivos[] = "$modelo sin cupo";
                    break;
                }
                if ($estado === 400 && str_contains($respuesta['cuerpo'], 'tool_use_failed')) {
                    $motivos[] = "$modelo tool_use_failed";
                    continue; // gpt-oss alucina un llamado a herramienta aunque no se le dio ninguna: se repite
                }
                if ($estado === 0 || $estado >= 500) {
                    $motivos[] = "$modelo error $estado";
                    break;
                }
                $motivos[] = "$modelo rechazó ($estado)";
                break;
            }
        }
        Util::registrar('ia', 'sin respuesta: ' . implode(', ', $motivos));
        throw new IaNoDisponible('Ningún modelo contestó: ' . implode(', ', $motivos));
    }

    /**
     * Mira unas fotos (JPG) y contesta una pregunta sobre ellas con un modelo que entiende imágenes.
     * @param list<string> $jpgs Bytes de cada foto.
     * @throws IaNoDisponible
     */
    public function mirar(array $jpgs, string $instruccion, string $modelo = 'qwen/qwen3.8-27b'): string
    {
        if ($this->almacen->frenadoHasta($modelo) > microtime(true)) {
            throw new IaNoDisponible("$modelo frenado");
        }
        $contenido = [['type' => 'text', 'text' => $instruccion]];
        foreach ($jpgs as $jpg) {
            $contenido[] = ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,' . base64_encode($jpg)]];
        }
        $cuerpo = ['model' => $modelo, 'messages' => [['role' => 'user', 'content' => $contenido]], 'temperature' => 0.1, 'max_tokens' => 500];
        $respuesta = $this->http->enviar('POST', self::URL . '/chat/completions', $this->cabeceras(), json_encode($cuerpo, JSON_UNESCAPED_UNICODE), 50);
        if ($respuesta['status'] === 429) {
            $this->almacen->frenar($modelo, self::esperaSugerida($respuesta));
        }
        $texto = $respuesta['status'] === 200 ? self::limpiar((string) (json_decode($respuesta['cuerpo'], true)['choices'][0]['message']['content'] ?? '')) : '';
        if ($texto === '') {
            Util::registrar('ia', "no se pudieron mirar las fotos con $modelo (estado {$respuesta['status']})");
            throw new IaNoDisponible('No se pudieron mirar las fotos');
        }
        return $texto;
    }

    /**
     * Pasa un audio a texto. null si no se entiende o es ruido.
     * @throws IaNoDisponible
     */
    public function transcribir(string $bytes, string $mime): ?string
    {
        return $this->transcribirConConfianza($bytes, $mime)['texto'];
    }

    /**
     * Pasa un audio a texto y dice qué tan seguro está. Descarta el silencio y lo que Whisper "inventa" (frases de relleno,
     * repeticiones, la pista que se le dio): en esos casos el texto es null. Si lo entendió pero con poca seguridad
     * (ruido, voz lejana) devuelve dudoso = true: quien llama tiene que confirmar antes de actuar sobre ese texto.
     * @return array{texto: ?string, dudoso: bool}
     * @throws IaNoDisponible
     */
    public function transcribirConConfianza(string $bytes, string $mime): array
    {
        if (strlen($bytes) > self::AUDIO_MAXIMO) {
            Util::registrar('ia', 'audio demasiado grande: ' . strlen($bytes) . ' bytes');
            return ['texto' => null, 'dudoso' => false];
        }
        $extension = match (true) {
            str_contains($mime, 'ogg')  => 'ogg',
            str_contains($mime, 'mpeg') => 'mp3',
            str_contains($mime, 'mp4')  => 'm4a',
            str_contains($mime, 'amr')  => 'amr',
            default                     => 'ogg',
        };
        $respuesta = $this->http->multipart(
            self::URL . '/audio/transcriptions',
            ['Authorization: Bearer ' . $this->clave],
            ['model' => $this->modeloAudio, 'language' => 'es', 'response_format' => 'verbose_json', 'temperature' => '0', 'prompt' => self::PISTA_AUDIO],
            ['file' => ['audio.' . $extension, $mime ?: 'audio/ogg', $bytes]],
            60
        );
        if ($respuesta['status'] !== 200) {
            Util::registrar('ia', "whisper error {$respuesta['status']}");
            throw new IaNoDisponible('No se pudo transcribir el audio (' . $respuesta['status'] . ')');
        }
        $json = (array) json_decode($respuesta['cuerpo'], true);
        $resultado = self::depurarTranscripcion($json);
        $seguridades = array_map(static fn ($t): float => (float) ($t['avg_logprob'] ?? 0), array_filter((array) ($json['segments'] ?? []), 'is_array'));
        $media = $seguridades === [] ? 'sin dato' : number_format(array_sum($seguridades) / count($seguridades), 2);
        Util::registrar('ia', 'audio ' . ($resultado['texto'] === null ? 'descartado' : ($resultado['dudoso'] ? 'dudoso' : 'entendido')) . " (seguridad $media): " . mb_substr((string) ($json['text'] ?? ''), 0, 120));
        $resultado['crudo'] = (string) ($json['text'] ?? '');
        return $resultado;
    }

    /**
     * Mira la respuesta de Whisper (texto y, si vienen, los tramos con su seguridad) y decide qué se puede usar.
     * @param array<string, mixed> $json
     * @return array{texto: ?string, dudoso: bool}
     */
    public static function depurarTranscripcion(array $json): array
    {
        $tramos = array_values(array_filter((array) ($json['segments'] ?? []), 'is_array'));
        $dudoso = false;
        if ($tramos === []) {
            $texto = trim((string) ($json['text'] ?? ''));
        } else {
            $buenos = [];
            foreach ($tramos as $t) {
                $silencio = (float) ($t['no_speech_prob'] ?? 0) > 0.6 && (float) ($t['avg_logprob'] ?? 0) < -1.0;
                $repetido = (float) ($t['compression_ratio'] ?? 0) > 2.4; // el modelo se queda en bucle repitiendo
                if (!$silencio && !$repetido) {
                    $buenos[] = $t;
                }
            }
            $texto = trim(implode(' ', array_map(static fn (array $t): string => trim((string) ($t['text'] ?? '')), $buenos)));
            if ($buenos !== []) {
                $media = array_sum(array_map(static fn (array $t): float => (float) ($t['avg_logprob'] ?? 0), $buenos)) / count($buenos);
                $dudoso = $media < self::SEGURIDAD_MINIMA;
            }
        }
        $minusculas = mb_strtolower(trim($texto, " \t\n\r.!¡¿?,"));
        if (mb_strlen($minusculas) < 2) {
            return ['texto' => null, 'dudoso' => false];
        }
        foreach (self::ALUCINACIONES_WHISPER as $frase) {
            if ($minusculas === $frase) {
                return ['texto' => null, 'dudoso' => false];
            }
        }
        if (str_contains(mb_strtolower(self::PISTA_AUDIO), $minusculas) && mb_strlen($minusculas) > 15) {
            return ['texto' => null, 'dudoso' => false]; // en audios sin voz Whisper a veces repite la pista que se le dio
        }
        if (preg_match('/\b(\p{L}+)(?:[\s,.]+\1\b){4,}/iu', $texto) === 1) {
            return ['texto' => null, 'dudoso' => false]; // la misma palabra una y otra vez: ruido
        }
        if (self::esBucle($texto)) {
            return ['texto' => null, 'dudoso' => false]; // una frase de tres palabras que se repite y ocupa casi todo el audio: Whisper en bucle
        }
        if (preg_match('~www\.|https?:|\.com\b|\.ar\b~iu', $texto) === 1) {
            return ['texto' => null, 'dudoso' => false]; // nadie dicta una web por audio: es un invento de Whisper con ruido
        }
        if ($dudoso && count(preg_split('/\s+/u', trim($texto)) ?: []) < 3) {
            return ['texto' => null, 'dudoso' => false]; // con dudas y una o dos palabras sueltas ("Conexión."): ruido, no vale la pena confirmarlo
        }
        return ['texto' => $texto, 'dudoso' => $dudoso];
    }

    /** ¿La transcripción es una misma frase corta repetida? ("a la Cora, a la Cora, a la Cora") */
    private static function esBucle(string $texto): bool
    {
        $palabras = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($texto), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $total = count($palabras);
        if ($total < 8) {
            return false;
        }
        $veces = [];
        for ($i = 0; $i <= $total - 3; $i++) {
            $clave = $palabras[$i] . ' ' . $palabras[$i + 1] . ' ' . $palabras[$i + 2];
            $veces[$clave] = ($veces[$clave] ?? 0) + 1;
        }
        return max($veces) >= 2 && max($veces) * 3 / $total >= 0.55;
    }

    /** @return list<string> */
    private function cabeceras(): array
    {
        return ['Authorization: Bearer ' . $this->clave, 'Content-Type: application/json'];
    }

    /** @return array<string, mixed> */
    private function cuerpo(string $modelo, array $mensajes, int $maxTokens): array
    {
        $cuerpo = ['model' => $modelo, 'messages' => $mensajes, 'temperature' => 0.5, 'max_tokens' => $maxTokens];
        if (str_contains($modelo, 'gpt-oss')) {
            $cuerpo['reasoning_effort'] = 'low'; // el razonamiento largo se come los tokens y deja la respuesta cortada
            $cuerpo['max_tokens'] = $maxTokens + 700;
        }
        return $cuerpo;
    }

    /** Segundos que pide esperar Groq (cabecera retry-after); si no dice, 2 minutos. */
    private static function esperaSugerida(array $respuesta): float
    {
        $espera = (float) ($respuesta['cabeceras']['retry-after'] ?? 0);
        return $espera > 0 ? min($espera, 3600.0) : 120.0;
    }

    /** Saca el razonamiento que algunos modelos dejan en el texto y los espacios raros que se cuelan en los números. */
    private static function limpiar(string $texto): string
    {
        $texto = preg_replace('/<think>.*?<\/think>/su', '', $texto) ?? $texto;
        $texto = preg_replace('/(?<=\d)[\x{00A0}\x{202F}\x{2009}](?=\d{3}(?!\d))/u', '.', $texto) ?? $texto;
        $texto = preg_replace('/[\x{00A0}\x{202F}\x{2009}]/u', ' ', $texto) ?? $texto;
        return trim($texto);
    }
}
