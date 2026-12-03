<?php
declare(strict_types=1);

namespace Asistente;

/**
 * Cuida que ningún cliente quede colgado cuando su chat lo atiende una persona (por ejemplo, una consulta de compra).
 *  - A los 5 minutos sin respuesta de una persona, se le avisa una vez al cliente que su consulta está con el equipo.
 *  - A los 5 minutos (junto con el aviso al cliente), 1 hora y 4 horas se le recuerda a los dueños (a las 4 horas también al de control).
 *  - Si se cierra la ventana de 24 h de WhatsApp sin que nadie contestara, se avisa para que lo llamen por otro lado.
 * Los recordatorios a los dueños no se mandan de noche (de 22 a 8 h, hora de Argentina): se retoman a la mañana.
 * Se revisa cada 5 minutos (bin/espera.php), con cada mensaje que entra y en la tarea horaria.
 */
final class Espera
{
    public const MINUTOS_AVISO_AL_CLIENTE = 5;
    /** @var list<int> Minutos de espera en los que se recuerda a los dueños, de menor a mayor. */
    public const RECORDATORIOS = [5, 60, 240];
    /** @var list<int> Horas sin movimiento, en un chat que sigue en modo persona, en las que se pregunta si devolverlo al asistente. */
    public const AVISOS_DEVOLVER_HORAS = [3, 24];
    public const HORA_DESDE = 8;
    public const HORA_HASTA = 22;
    private const VENTANA_CERRADA = 99;
    /** Horas sin que escriba un cliente que ya había hablado con una persona, para dar la conversación por finalizada. */
    private const HORAS_PARA_FINALIZAR = 24;

    public function __construct(
        private readonly Almacen $almacen,
        private readonly WhatsApp $whatsapp,
        private readonly Equipo $duenos,
        private readonly ?Equipo $control = null,
    ) {
    }

    /** @return int Cuántos avisos se mandaron (para los tests y el log). */
    public function revisar(?int $ahora = null): int
    {
        $ahora ??= time();
        $avisos = 0;
        foreach ($this->almacen->contactosConPersona() as $contacto) {
            if ($this->almacen->cerradaDe($contacto) !== null) {
                continue; // conversación finalizada (el cliente se despidió o dejó de contestar): no hay nadie esperando
            }
            $avisos += $this->revisarChat($contacto, $ahora);
            $this->cerrarSiSeFueElCliente($contacto, $ahora);
        }
        return $avisos;
    }

    /**
     * Un cliente que ya conversó con una persona del equipo (le contestó, no solo recibió un mensaje) y hace más de un día que no escribe
     * da la conversación por finalizada. Si vuelve a escribir algo nuevo, se reabre sola.
     */
    private function cerrarSiSeFueElCliente(string $contacto, int $ahora): void
    {
        if ($this->almacen->cerradaDe($contacto) !== null || $this->almacen->esperandoDesde($contacto) !== null) {
            return;
        }
        $ultimo = $this->almacen->ultimoMensajeDelCliente($contacto);
        if ($ultimo === null || $ahora - $ultimo < self::HORAS_PARA_FINALIZAR * 3600 || !$this->almacen->clienteLeContestoALaPersona($contacto)) {
            return;
        }
        $this->almacen->cerrar($contacto, 'sin_respuesta');
    }

    private function revisarChat(string $contacto, int $ahora): int
    {
        $desde = $this->almacen->esperandoDesde($contacto);
        $estado = $this->almacen->estadoEspera($contacto);
        if ($desde === null) {
            if ($estado['desde'] !== null) {
                $this->almacen->guardarEspera($contacto, null, 0, false); // alguien contestó: se limpia
            }
            return $this->revisarOlvido($contacto, $ahora);
        }
        if ($estado['desde'] !== $desde) {
            $estado = ['desde' => $desde, 'nivel' => 0, 'cliente' => false]; // otra espera, otra tanda de avisos
        }
        if ($estado['nivel'] === self::VENTANA_CERRADA) {
            return 0;
        }
        $nombre = (string) ($this->almacen->conversacion($contacto)['nombre'] ?: 'Un cliente');
        $minutos = intdiv($ahora - $desde, 60);
        $avisos = 0;

        $ultimoDelCliente = $this->almacen->ultimoMensajeDelCliente($contacto) ?? $desde;
        if ($ultimoDelCliente + PanelApi::VENTANA_SEGUNDOS <= $ahora) {
            $texto = "⚠️ $nombre (+$contacto) quedó sin respuesta y ya se cerró la ventana de 24 h de WhatsApp: desde el panel no se le puede escribir hasta que él escriba de nuevo. Si todavía te interesa, contactalo desde tu celular.";
            $this->duenos->avisar($texto);
            $this->control?->avisar("🔧 CONTROL: Cliente de compra sin respuesta de una persona (se cerró la ventana de 24 h)\nCliente: +$contacto");
            $this->almacen->guardarEspera($contacto, $desde, self::VENTANA_CERRADA, $estado['cliente']);
            return 1;
        }

        // Con la derivación en silencio al cliente no se le manda ningún "ya está con el equipo": contesta el asesor y listo (los recordatorios van solo a los dueños).
        if (!Config::get('derivacion_silenciosa', true)) {
            if ($minutos >= self::MINUTOS_AVISO_AL_CLIENTE && !$estado['cliente']) {
                $mensaje = 'Tu consulta ya está con el equipo. Apenas pueda te responde por acá.';
                $resultado = $this->whatsapp->enviarTexto($contacto, $mensaje);
                $this->almacen->registrarMensaje($contacto, 's', 'bot', 'texto', $mensaje, $resultado['id'], $resultado['ok'] ? 'enviado' : 'fallido');
                $estado['cliente'] = true;
                $avisos++;
            }
        }

        $hora = (int) date('G', $ahora);
        if ($hora >= self::HORA_DESDE && $hora < self::HORA_HASTA) {
            $debido = 0;
            foreach (self::RECORDATORIOS as $indice => $limite) {
                if ($minutos >= $limite) {
                    $debido = $indice + 1;
                }
            }
            if ($debido > $estado['nivel']) {
                $ultimo = $this->ultimoDelClienteTexto($contacto);
                $espera = $minutos >= 120 ? intdiv($minutos, 60) . ' horas' : ($minutos >= 60 ? '1 hora' : "$minutos minutos");
                $final = $debido === count(self::RECORDATORIOS);
                $this->duenos->avisar(($final ? '⚠️ ' : '⏳ ') . "$nombre (+$contacto) espera tu respuesta hace $espera" . ($ultimo !== '' ? ": «{$ultimo}»" : '') . '. Respondele desde el panel (Chats)'
                    . ($final ? '. Si no podés ahora, devolvele el chat al asistente desde el mismo panel.' : '.'));
                if ($final) {
                    $this->control?->avisar("🔧 CONTROL: Cliente de compra sin respuesta de una persona hace $espera\nCliente: +$contacto");
                }
                $estado['nivel'] = $debido;
                $avisos++;
            }
        }
        $this->almacen->guardarEspera($contacto, $desde, $estado['nivel'], $estado['cliente']);
        return $avisos;
    }

    /**
     * Una persona ya contestó pero el chat sigue en modo "persona": el asistente no atiende lo que el cliente escriba después.
     * Si pasan horas sin movimiento, se le pregunta a los dueños si quieren seguir así o devolverle el chat al asistente.
     */
    private function revisarOlvido(string $contacto, int $ahora): int
    {
        if ($this->almacen->cerradaDe($contacto) !== null) {
            return 0; // conversación finalizada: no hay nada que devolverle al asistente
        }
        $ultimo = $this->almacen->ultimoMovimiento($contacto);
        if ($ultimo === null) {
            return 0;
        }
        $estado = $this->almacen->estadoOlvido($contacto);
        if ($estado['ref'] !== $ultimo) {
            $estado = ['ref' => $ultimo, 'nivel' => 0]; // hubo movimiento: se vuelve a contar
        }
        $horas = intdiv($ahora - $ultimo, 3600);
        $debido = 0;
        foreach (self::AVISOS_DEVOLVER_HORAS as $indice => $limite) {
            if ($horas >= $limite) {
                $debido = $indice + 1;
            }
        }
        $hora = (int) date('G', $ahora);
        if ($debido <= $estado['nivel'] || $hora < self::HORA_DESDE || $hora >= self::HORA_HASTA) {
            $this->almacen->guardarOlvido($contacto, $ultimo, $estado['nivel']);
            return 0;
        }
        $nombre = (string) ($this->almacen->conversacion($contacto)['nombre'] ?: 'Un cliente');
        $hace = $horas >= 48 ? intdiv($horas, 24) . ' días' : ($horas >= 24 ? '1 día' : "$horas horas");
        $this->duenos->avisar("🔁 El chat de $nombre (+$contacto) sigue con vos y hace $hace que no hay movimiento. Mientras siga así, el asistente no le contesta si vuelve a escribir. ¿Deseas continuar sin el bot activado? Si ya terminaste con ese cliente, devolvéselo al bot desde el panel (Chats > Devolver al bot).");
        $this->almacen->guardarOlvido($contacto, $ultimo, $debido);
        return 1;
    }

    private function ultimoDelClienteTexto(string $contacto): string
    {
        foreach (array_reverse($this->almacen->mensajesDe($contacto, 0, 30)) as $mensaje) {
            if ($mensaje['sentido'] === 'e' && trim((string) $mensaje['texto']) !== '') {
                return mb_substr(trim((string) $mensaje['texto']), 0, 120);
            }
        }
        return '';
    }
}
