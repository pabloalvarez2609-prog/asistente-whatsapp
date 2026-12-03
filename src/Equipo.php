<?php
declare(strict_types=1);

namespace Asistente;

/**
 * Avisos al equipo de la inmobiliaria (consultas nuevas, pedidos de visita, llamadas).
 * Dentro de las 24 h desde que la persona le escribió al número, el aviso es un mensaje común; fuera de esa
 * ventana WhatsApp solo deja mandar una plantilla aprobada, que se configura en 'equipo.plantilla_aviso'.
 */
final class Equipo
{
    /**
     * @param list<string> $destinatarios Números con código de país, sin + (5493420000001).
     */
    public function __construct(
        private readonly WhatsApp $whatsapp,
        private readonly array $destinatarios,
        private readonly ?string $plantilla = null,
        private readonly ?Almacen $almacen = null,
        /** Si está, cada aviso a los dueños también llega como notificación al celular de los administradores que activaron los avisos del panel. */
        private readonly ?WebApi $web = null,
    ) {
    }

    /** El texto del aviso para la variable de la plantilla: sin saltos de línea (no los admite) y dentro del largo permitido. */
    public static function paraPlantilla(string $texto): string
    {
        return mb_substr(trim(preg_replace('/\s+/', ' ', $texto) ?? $texto), 0, 900);
    }

    /** @return int a cuántas personas llegó el aviso */
    public function avisar(string $texto): int
    {
        // A los dueños no se les muestran códigos de propiedad ("#257"); los avisos técnicos de control (🔧) sí los llevan para poder rastrear.
        if (!str_starts_with($texto, '🔧')) {
            $texto = Asistente::sinCodigos($texto);
        }
        $llegaron = 0;
        foreach ($this->destinatarios as $numero) {
            $resultado = $this->whatsapp->enviarTexto($numero, $texto);
            if (!$resultado['ok'] && $resultado['codigo'] === WhatsApp::FUERA_DE_VENTANA && $this->plantilla !== null) {
                $resultado = $this->whatsapp->enviarPlantilla($numero, $this->plantilla, [self::paraPlantilla($texto)]);
            } elseif ($resultado['ok'] && $this->almacen !== null && $resultado['id'] !== null) {
                // Meta suele aceptar el texto y avisar después (por el webhook) que no pudo entregarlo: ahí se reenvía como plantilla.
                $this->almacen->anotarAviso($resultado['id'], $numero, $texto);
            }
            if ($resultado['ok']) {
                $llegaron++;
            } else {
                Util::registrar('equipo', 'aviso no entregado a ...' . substr($numero, -4) . ' codigo=' . ($resultado['codigo'] ?? '-'));
            }
        }
        $this->notificarAlPanel($texto);
        return $llegaron;
    }

    /** Título y destino de la notificación, a partir del texto del aviso. @return array{0: string, 1: string} */
    public static function paraNotificacion(string $texto): array
    {
        $titulo = match (true) {
            str_starts_with($texto, '🧑‍💼 Para ') => 'Chat derivado para vos',
            preg_match('/sin el bot activado/iu', $texto) === 1 => 'Chat sin devolver al bot',
            preg_match('/espera tu respuesta/iu', $texto) === 1 => 'Un cliente espera tu respuesta',
            preg_match('/visita/iu', $texto) === 1 => 'Pedido de visita',
            preg_match('/compra|venta/iu', $texto) === 1 => 'Cliente de compra',
            preg_match('/pregunta/iu', $texto) === 1 => 'Un cliente pregunta',
            default => 'Aviso de Inmobiliaria Ejemplo',
        };
        $url = preg_match('/\+?(549\d{9,10})/', $texto, $m) === 1 ? '/panel/chats?abrir=' . $m[1] : '/panel/chats';
        return [$titulo, $url];
    }

    private function notificarAlPanel(string $texto): void
    {
        if ($this->web === null || !$this->web->configurada() || str_starts_with($texto, '🔧')) {
            return; // los avisos técnicos de control no van al celular de los dueños
        }
        [$titulo, $url] = self::paraNotificacion($texto);
        try {
            $this->web->pedir('notificar', ['titulo' => $titulo, 'texto' => mb_substr(trim(preg_replace('/\s+/', ' ', $texto) ?? $texto), 0, 280), 'url' => $url, 'etiqueta' => 'aviso']);
        } catch (\Throwable $error) {
            Util::registrar('equipo', 'no se pudo mandar la notificación al panel: ' . $error->getMessage());
        }
    }
}
