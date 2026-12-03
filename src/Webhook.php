<?php
declare(strict_types=1);

namespace Asistente;

use Closure;
use Throwable;

/**
 * Lo que Meta le manda al asistente. Responde enseguida (Meta reintenta si tarda) y deja lo demás en un
 * Closure para correrlo después de contestar: sin eso, un mensaje se procesaría dos veces.
 */
final class Webhook
{
    /**
     * @param Closure(string, ?string, list<array{id: string, tipo: string, texto: ?string, media_id: ?string}>): void $atender
     * @param int $maxEdad Mensajes más viejos que esto (en segundos) no se contestan: llegan tarde por una caída o un reintento de Meta,
     *                     y una respuesta de golpe, horas después, parece un mensaje que nadie pidió. Por defecto, 30 minutos.
     * @param Closure(array{id: string, de: string, nombre: ?string, hora: int, tipo: string, texto: ?string}): void|null $tarde Qué hacer con uno que llegó tarde (avisar a quien controla)
     * @param Closure(string, string): void|null $estado Qué hacer cuando Meta avisa que un mensaje nuestro se entregó o se leyó (id y estado)
     */
    public function __construct(
        private readonly Almacen $almacen,
        private readonly Closure $atender,
        private readonly string $tokenVerificacion,
        private readonly string $secretoApp,
        private readonly int $espera = 3,
        private readonly int $maxEdad = 1800,
        private readonly ?string $carpetaBloqueos = null,
        private readonly ?Closure $fallo = null,
        private readonly ?Closure $tarde = null,
        private readonly ?Closure $estado = null,
    ) {
    }

    /**
     * @param array<string, string> $consulta Parámetros de la URL
     * @param array<string, string> $cabeceras Con los nombres en minúscula
     * @return array{status: int, cuerpo: string, despues: ?Closure}
     */
    public function manejar(string $metodo, array $consulta, string $cuerpo, array $cabeceras): array
    {
        if ($metodo === 'GET') {
            $modo = $consulta['hub.mode'] ?? $consulta['hub_mode'] ?? '';
            $token = $consulta['hub.verify_token'] ?? $consulta['hub_verify_token'] ?? '';
            $reto = $consulta['hub.challenge'] ?? $consulta['hub_challenge'] ?? '';
            if ($modo === 'subscribe' && $this->tokenVerificacion !== '' && hash_equals($this->tokenVerificacion, $token)) {
                return ['status' => 200, 'cuerpo' => $reto, 'despues' => null];
            }
            return ['status' => 403, 'cuerpo' => 'No autorizado', 'despues' => null];
        }
        if ($metodo !== 'POST') {
            return ['status' => 405, 'cuerpo' => 'Método no permitido', 'despues' => null];
        }
        if (!$this->firmaValida($cuerpo, $cabeceras['x-hub-signature-256'] ?? '')) {
            Util::registrar('webhook', 'pedido rechazado: firma inválida');
            return ['status' => 403, 'cuerpo' => 'Firma inválida', 'despues' => null];
        }
        $datos = json_decode($cuerpo, true);
        if (!is_array($datos)) {
            return ['status' => 400, 'cuerpo' => 'Pedido inválido', 'despues' => null];
        }
        $mensajes = self::mensajesDe($datos);
        $fallos = $this->fallo === null ? [] : self::fallosDe($datos);
        $estados = $this->estado === null ? [] : self::estadosDe($datos);
        return [
            'status'  => 200,
            'cuerpo'  => 'ok',
            'despues' => $mensajes === [] && $fallos === [] && $estados === [] ? null : function () use ($mensajes, $fallos, $estados): void {
                foreach ($estados as [$idEstado, $nuevoEstado]) {
                    try {
                        ($this->estado)($idEstado, $nuevoEstado);
                    } catch (Throwable $error) {
                        Util::registrar('errores', 'webhook (estado de un mensaje): ' . get_class($error) . ': ' . $error->getMessage());
                    }
                }
                foreach ($fallos as $fallo) {
                    try {
                        ($this->fallo)($fallo['id'], $fallo['codigo']);
                    } catch (Throwable $error) {
                        Util::registrar('errores', 'webhook (mensaje no entregado): ' . get_class($error) . ': ' . $error->getMessage());
                    }
                }
                foreach ($mensajes as $mensaje) {
                    $this->procesar($mensaje);
                }
            },
        ];
    }

    /** Enviado, entregado, leído o fallido, de los mensajes que mandamos. @return list<array{0: string, 1: string}> id y estado (en español) */
    public static function estadosDe(array $datos): array
    {
        $traduccion = ['sent' => 'enviado', 'delivered' => 'entregado', 'read' => 'leido', 'failed' => 'fallido'];
        $salida = [];
        foreach ($datos['entry'] ?? [] as $entrada) {
            foreach ($entrada['changes'] ?? [] as $cambio) {
                foreach ($cambio['value']['statuses'] ?? [] as $estado) {
                    if (isset($traduccion[$estado['status'] ?? '']) && ($estado['id'] ?? '') !== '') {
                        $salida[] = [(string) $estado['id'], $traduccion[$estado['status']]];
                    }
                }
            }
        }
        return $salida;
    }

    /** Mensajes que Meta dice que no pudo entregar (por ejemplo, fuera de las 24 h). @return list<array{id: string, codigo: int}> */
    public static function fallosDe(array $datos): array
    {
        $salida = [];
        foreach ($datos['entry'] ?? [] as $entrada) {
            foreach ($entrada['changes'] ?? [] as $cambio) {
                foreach ($cambio['value']['statuses'] ?? [] as $estado) {
                    if (($estado['status'] ?? '') === 'failed' && ($estado['id'] ?? '') !== '') {
                        $salida[] = ['id' => (string) $estado['id'], 'codigo' => (int) ($estado['errors'][0]['code'] ?? 0)];
                    }
                }
            }
        }
        return $salida;
    }

    private function firmaValida(string $cuerpo, string $firma): bool
    {
        if ($this->secretoApp === '') {
            return false; // sin el secreto de la app cualquiera podría hacer que el número mande mensajes
        }
        return hash_equals('sha256=' . hash_hmac('sha256', $cuerpo, $this->secretoApp), $firma);
    }

    /**
     * @return list<array{id: string, de: string, nombre: ?string, hora: int, tipo: string, texto: ?string, media_id: ?string}>
     */
    public static function mensajesDe(array $datos): array
    {
        $salida = [];
        foreach ($datos['entry'] ?? [] as $entrada) {
            foreach ($entrada['changes'] ?? [] as $cambio) {
                $valor = $cambio['value'] ?? [];
                $nombres = [];
                foreach ($valor['contacts'] ?? [] as $contacto) {
                    $nombres[(string) ($contacto['wa_id'] ?? '')] = $contacto['profile']['name'] ?? null;
                }
                foreach ($valor['statuses'] ?? [] as $estado) {
                    if (($estado['status'] ?? '') === 'failed') {
                        Util::registrar('whatsapp', 'un mensaje no se entregó: codigo=' . ($estado['errors'][0]['code'] ?? '-'));
                    }
                }
                foreach ($valor['messages'] ?? [] as $m) {
                    $salida[] = [
                        'id'       => (string) ($m['id'] ?? ''),
                        'de'       => (string) ($m['from'] ?? ''),
                        'nombre'   => $nombres[(string) ($m['from'] ?? '')] ?? null,
                        'hora'     => (int) ($m['timestamp'] ?? time()),
                        'tipo'     => (string) ($m['type'] ?? ''),
                        'texto'    => $m['text']['body'] ?? $m['image']['caption'] ?? $m['video']['caption'] ?? $m['document']['caption']
                            ?? $m['button']['text'] ?? $m['interactive']['button_reply']['title'] ?? null,
                        'media_id' => $m['audio']['id'] ?? $m['image']['id'] ?? null,
                    ];
                }
            }
        }
        return array_values(array_filter($salida, static fn (array $m): bool => $m['id'] !== '' && $m['de'] !== ''));
    }

    private function procesar(array $mensaje): void
    {
        $id = $mensaje['id'];
        if (!$this->almacen->reclamar($id)) {
            return; // ya lo vio otro pedido (Meta reintentó)
        }
        try {
            $tipo = in_array($mensaje['tipo'], ['button', 'interactive'], true) ? 'text' : $mensaje['tipo'];
            $conocido = in_array($tipo, ['text', 'audio', 'image', 'video', 'document', 'sticker', 'location'], true);
            if (!$conocido) {
                return;
            }
            if (time() - $mensaje['hora'] > $this->maxEdad) {
                if ($this->tarde !== null) {
                    ($this->tarde)($mensaje);
                }
                return;
            }
            $de = $mensaje['de'];
            $llegada = $this->almacen->agregarPendiente($id, $de, $tipo, $mensaje['texto'], $mensaje['media_id']);
            if ($this->espera > 0) {
                usleep($this->espera * 1000000); // si el cliente manda varios mensajes seguidos, contesta el último pedido
            }
            if ($this->almacen->hayMasNuevos($de, $llegada)) {
                return;
            }
            $this->contestar($de, $mensaje['nombre']);
        } catch (Throwable $error) {
            Util::registrar('errores', get_class($error) . ': ' . $error->getMessage() . ' en ' . basename($error->getFile()) . ':' . $error->getLine());
        } finally {
            $this->almacen->terminar($id);
        }
    }

    /** Un cliente a la vez: si manda otro mensaje mientras se le contesta, el segundo espera su turno. */
    private function contestar(string $de, ?string $nombre): void
    {
        $carpeta = $this->carpetaBloqueos ?? carpetaAlmacen() . '/bloqueos';
        if (!is_dir($carpeta)) {
            @mkdir($carpeta, 0775, true);
        }
        $bloqueo = @fopen($carpeta . '/' . Util::soloDigitos($de) . '.lock', 'c');
        if ($bloqueo !== false) {
            flock($bloqueo, LOCK_EX);
        }
        try {
            $lote = $this->almacen->tomarPendientes($de);
            if ($lote === []) {
                return; // otro pedido ya se ocupó de estos mensajes
            }
            $entrantes = [];
            foreach ($lote as $fila) {
                $entrantes[] = ['id' => (string) $fila['wa_id'], 'tipo' => (string) $fila['tipo'], 'texto' => $fila['texto'], 'media_id' => $fila['media_id']];
                $this->almacen->terminar((string) $fila['wa_id']);
            }
            ($this->atender)($de, $nombre, $entrantes);
        } finally {
            if ($bloqueo !== false) {
                flock($bloqueo, LOCK_UN);
                fclose($bloqueo);
            }
        }
    }
}
