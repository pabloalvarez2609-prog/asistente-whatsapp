<?php
declare(strict_types=1);

namespace Asistente;

/**
 * Atiende a un cliente: entiende lo que mandó (texto o audio), arma la respuesta con la IA y hace lo que
 * la respuesta pide (fotos, pin de ubicación, aviso de visita, pasar con una persona).
 */
final class Asistente
{
    private const ETIQUETA = '/\[\[\s*(FOTOS|UBICACION|UBICACIÓN|VISITA|DERIVAR|PREGUNTAR|CATALOGO|CATÁLOGO|MIRAR)\s*(?::\s*([^\]]*?))?\s*\]\]/iu';
    private const FOTOS_POR_PEDIDO = 5;
    private const MENSAJES_MAXIMOS = 3;
    private const FICHAS_MAXIMAS = 3;
    private const HISTORIAL_A_LA_IA = 16;

    /** Mensajes y archivos que salieron en esta atención: si no salió nada, el cliente no puede quedar sin respuesta. */
    private int $salidas = 0;

    /** @var list<string> Lo que se le escribió al cliente en esta atención (es lo que queda en el historial). */
    private array $dichos = [];

    /** Quedó un mensaje sin contestar en esta atención (la IA no andaba): quien llama programa el reintento. */
    public bool $quedoPendiente = false;

    public function __construct(
        private readonly Almacen $almacen,
        private readonly Groq $ia,
        private readonly WhatsApp $whatsapp,
        private readonly Fotos $fotos,
        private readonly Equipo $equipo,
        private readonly Instantanea $datos,
        private readonly string $inmobiliaria,
        private readonly ?Equipo $control = null,
    ) {
    }

    /**
     * @param list<array{id: string, tipo: string, texto: ?string, media_id: ?string}> $entrantes Lo que mandó, en orden.
     */
    public function atender(string $contacto, ?string $nombrePerfil, array $entrantes, ?int $ahora = null): void
    {
        $ahora ??= time();
        $this->salidas = 0;
        $this->dichos = [];
        $this->quedoPendiente = false;
        if ($entrantes === []) {
            return;
        }
        $conPersona = $this->almacen->modoDe($contacto) === 'persona';
        if (!$conPersona) {
            $this->whatsapp->marcarLeido($entrantes[array_key_last($entrantes)]['id']); // con una persona al frente, el tilde azul lo pone el panel al abrir el chat
        }

        $conv = $this->almacen->conversacion($contacto);
        if ($conv['nombre'] === null && $nombrePerfil !== null && trim($nombrePerfil) !== '') {
            $conv['nombre'] = trim($nombrePerfil);
        }
        ['texto' => $texto, 'directa' => $directa, 'items' => $items] = $this->entender($entrantes, $contacto);
        foreach ($items as [$tipoItem, $textoItem, $idItem]) {
            $this->almacen->registrarMensaje($contacto, 'e', 'cliente', $tipoItem, $textoItem, $idItem);
        }
        $conv['mensajes_cliente']++;

        // Insultos, intentos de romper el asistente y despedidas ("gracias", "ok") no se contestan: la conversación se da por finalizada
        // hasta que el cliente empiece una consulta nueva.
        $cierre = $texto !== '' ? self::motivoDeCierre($texto, $this->almacen->ultimoSaliente($contacto)) : null;
        if ($cierre !== null) {
            $conv['historial'][] = ['r' => 'u', 't' => $texto, 'f' => date('Y-m-d H:i:s', $ahora)];
            $this->almacen->guardarConversacion($conv);
            $this->almacen->cerrar($contacto, $cierre);
            if ($cierre === 'agresivo') {
                $this->controlar($contacto, 'Mensaje agresivo o para romper el asistente (no se contestó; conversación finalizada)', 'Escribió: "' . mb_substr($texto, 0, 200) . '"');
            }
            return;
        }
        $this->almacen->reabrir($contacto);

        if ($conPersona) {
            // Lo atiende una persona desde el panel: el asistente no contesta, solo avisa que hay mensaje nuevo (sin repetirse a cada línea).
            $conv['historial'][] = ['r' => 'u', 't' => $texto !== '' ? $texto : implode(' / ', array_column($items, 1)), 'f' => date('Y-m-d H:i:s', $ahora)];
            $this->almacen->guardarConversacion($conv);
            $this->avisarMensajeNuevo($contacto, $conv, $texto !== '' ? $texto : implode(' / ', array_column($items, 1)));
            return;
        }
        if ($texto !== '' && $this->esVenta($texto, $conv)) {
            $this->pasarAVentas($contacto, $conv, $texto, $ahora);
            return;
        }

        if ($texto === '') {
            // Solo mandó algo que no se puede leer (una foto, un audio sin voz): se le pide por escrito.
            $this->decir($contacto, [$directa ?? 'Perdoná, no pude entender eso. ¿Me lo escribís?']);
            $conv['historial'][] = ['r' => 'a', 't' => implode("\n\n", $this->dichos), 'f' => date('Y-m-d H:i:s', $ahora)];
            $this->almacen->guardarConversacion($conv);
            return;
        }

        $avisos = $this->ponerAlDia($conv, $texto, $ahora);
        $conv['historial'][] = ['r' => 'u', 't' => $texto, 'f' => date('Y-m-d H:i:s', $ahora)];

        if (self::silenciosa() && self::esAsesoria($texto)) {
            // Un pedido armado, con muchos requisitos: lo atiende directamente el asesor. Sin pasar por la IA y sin decirle nada al cliente.
            $this->derivarEnSilencio($contacto, $conv, $texto, $ahora, 'Consulta de asesoría (muchos requisitos o muy específica)');
            return;
        }
        if (!$this->contestar($contacto, $conv, $texto, $avisos, $ahora)) {
            $this->fallaDeLaIa($contacto, $conv, $texto, $ahora);
        }
    }

    private const AGRESIVO = '/\b(?:mierda|pelotud[oa]s?|imb[eé]cil(?:es)?|est[uú]pid[oa]s?|idiota|forr[oa]s?|hij[oa] de puta|hdp|la puta|puta madre|la concha|concha de|conchud[oa]|basura|in[uú]til|no serv[ií]s|no sirv[eé]s|andate a|and[aá] a (?:la )?(?:mierda|cagar)|c[aá]gate|te voy a (?:romper|matar)|mogol[oó]nic[oa])\b/u';
    private const INYECCION = '/(?:ignor[aá]|ignore|olvid[aá]te de|olvid[aá]|desobedec[eé]).{0,40}(?:instrucciones|indicaciones|reglas|prompt)|\b(?:system prompt|tu prompt|el prompt|jailbreak|modo desarrollador|developer mode)\b|act[uú]a como|actu[aá] como|ahora sos (?:un|una) /u';
    /** Palabras de una despedida o de un "listo, gracias": si el mensaje es solo de estas y trae alguna de las que cierran, la charla terminó. */
    private const DESPEDIDA = ['ok', 'oka', 'okey', 'dale', 'listo', 'perfecto', 'genial', 'buenisimo', 'joya', 'barbaro', 'excelente', 'bueno', 'entendido', 'bien',
        'gracias', 'muchas', 'mil', 'muchisimas', 're', 'por', 'todo', 'igual', 'che', 'amigo', 'amiga', 'loco', 'genio', 'crack', 'de', 'nada', 'a', 'vos',
        'chau', 'chao', 'saludos', 'hasta', 'luego', 'pronto', 'nos', 'vemos', 'un', 'abrazo', 'buen', 'buena', 'buenas', 'dia', 'dias', 'tarde', 'tardes', 'noche', 'noches',
        'quedo', 'atento', 'atenta', 'cualquier', 'cosa', 'te', 'aviso', 'ya', 'despues', 'escribo', 'manana', 'hoy', 'vuelvo', 'cuento', 'y', 'lo', 'dejame', 'pensarlo', 'pienso',
        'hablo', 'charlo', 'consulto', 'veo', 'con', 'mi', 'marido', 'esposa', 'esposo', 'pareja', 'familia', 'igualmente', 'que', 'tengas', 'andes'];
    private const DESPEDIDA_QUE_CIERRA = ['gracias', 'chau', 'chao', 'saludos', 'abrazo', 'aviso', 'atento', 'atenta', 'luego', 'vemos', 'noches', 'igualmente', 'nada', 'vuelvo', 'escribo'];
    private const SOLO_ASIENTO = ['ok', 'oka', 'okey', 'dale', 'listo', 'perfecto', 'genial', 'buenisimo', 'joya', 'barbaro', 'excelente', 'bueno', 'entendido', 'bien'];

    /**
     * ¿Hay que dejar sin contestar este mensaje y dar por finalizada la conversación?
     * @param string|null $ultimoSaliente Lo último que se le mandó al cliente (null si todavía no se le escribió nada)
     * @return string|null 'agresivo' (insulto o intento de romper el asistente) | 'despedida' ("ok", "gracias", "después te aviso") | null: se contesta
     */
    public static function motivoDeCierre(string $texto, ?string $ultimoSaliente): ?string
    {
        $minusculas = mb_strtolower(trim($texto));
        $pregunta = str_contains($minusculas, '?') || str_contains($minusculas, '¿');
        if ($pregunta) {
            return null; // con una pregunta de por medio, se le contesta aunque venga con malos modos
        }
        if (preg_match(self::AGRESIVO, $minusculas) === 1 || preg_match(self::INYECCION, $minusculas) === 1) {
            return 'agresivo';
        }
        if ($ultimoSaliente === null) {
            return null; // todavía no hablaron: un "gracias" suelto no es una despedida
        }
        $limpio = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^\p{L}\p{N}\s]/u', ' ', strtr($minusculas, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']))));
        $dejoPregunta = str_contains(mb_substr($ultimoSaliente, -250), '?');
        if ($limpio === '') {
            return mb_strlen($minusculas) <= 8 && !$dejoPregunta ? 'despedida' : null; // un 👍 o un 🙏 suelto
        }
        $palabras = explode(' ', $limpio);
        if (count($palabras) > 10) {
            return null;
        }
        if (array_diff($palabras, self::SOLO_ASIENTO) === []) {
            return $dejoPregunta ? null : 'despedida'; // "ok" o "dale" pueden ser la respuesta a lo que se le preguntó
        }
        if (array_diff($palabras, self::DESPEDIDA) === [] && array_intersect($palabras, self::DESPEDIDA_QUE_CIERRA) !== []) {
            return 'despedida';
        }
        return null;
    }

    /**
     * Si la IA no pudo contestar, el último mensaje del cliente quedó pendiente: se lo contesta ahora y se sigue
     * la charla desde donde estaba. Lo llama el reintento automático después de la falla y la tarea horaria.
     *
     * @return string 'retomada' | 'sigue_caida' | 'vencida' (pasó demasiado tiempo) | 'sin_pendiente'
     */
    public function retomar(string $contacto, ?int $ahora = null, int $horasMaximas = 20): string
    {
        $ahora ??= time();
        $this->salidas = 0;
        $this->dichos = [];
        $conv = $this->almacen->conversacion($contacto);
        if ($conv['pendiente_desde'] === null) {
            return 'sin_pendiente';
        }
        $ultimo = $conv['historial'] === [] ? null : $conv['historial'][array_key_last($conv['historial'])];
        if ($ultimo === null || $ultimo['r'] !== 'u') {
            $conv['pendiente_desde'] = null; // ya se le contestó por otro lado
            $this->almacen->guardarConversacion($conv);
            return 'sin_pendiente';
        }
        if ($ahora - (int) strtotime($conv['pendiente_desde']) > $horasMaximas * 3600) {
            $conv['pendiente_desde'] = null;
            $this->almacen->guardarConversacion($conv);
            $this->controlar($contacto, 'No se pudo retomar la charla (pasaron más de ' . $horasMaximas . ' h)', 'Escribile vos. Su último mensaje: "' . mb_substr($ultimo['t'], 0, 200) . '"');
            return 'vencida';
        }
        $texto = $ultimo['t'];
        $nota = 'Hace un rato no pudiste contestar lo último que escribió el cliente. Ya está resuelto: contestá ahora lo que preguntó y seguí la charla desde donde estaba, con naturalidad. '
            . 'No pidas disculpas ni menciones demoras, fallas técnicas ni problemas de sistema: respondé como si recién lo leyeras.';
        $avisos = $this->ponerAlDia($conv, $texto, $ahora);
        if (!$this->contestar($contacto, $conv, $texto, $avisos, $ahora, $nota)) {
            return 'sigue_caida';
        }
        $this->controlar($contacto, 'Se retomó sola la charla que había quedado sin contestar', 'Preguntó: "' . mb_substr($texto, 0, 200) . "\"\nContestó: \"" . mb_substr(implode(' / ', $this->dichos), 0, 300) . '"');
        return 'retomada';
    }

    /** Reintenta con pausas (la IA suele volver en un minuto, cuando se renueva el cupo). */
    public function retomarConReintentos(string $contacto, array $pausas = [30, 60]): string
    {
        $resultado = 'sigue_caida';
        foreach ($pausas as $segundos) {
            if ($segundos > 0) {
                sleep($segundos);
            }
            $resultado = $this->retomar($contacto);
            if ($resultado !== 'sigue_caida') {
                break;
            }
        }
        return $resultado;
    }

    /**
     * Compara con lo que ya se habló, anota las propiedades que nombra y devuelve los avisos de cambios para la IA.
     * @return list<string>
     */
    private function ponerAlDia(array &$conv, string $texto, int $ahora): array
    {
        $cambios = $this->datos->cambios($conv['mencionadas']);
        foreach (array_keys($conv['mencionadas']) as $codigo) {
            if (isset($cambios['marcas'][$codigo])) {
                $conv['mencionadas'][$codigo] = $cambios['marcas'][$codigo] + ['ts' => $conv['mencionadas'][$codigo]['ts'] ?? $ahora];
            } else {
                unset($conv['mencionadas'][$codigo]); // ya no está en la web: se avisa una vez y se deja de seguir
            }
        }
        foreach (self::codigosEn($texto) as $codigo) {
            $this->mencionar($conv, $codigo, $ahora);
        }
        return $cambios['avisos'];
    }

    /**
     * Le pide la respuesta a la IA y la entrega (texto, fotos, pin, avisos al equipo).
     * @param list<string> $avisos
     * @return bool false si la IA no contestó: no se mandó nada y el mensaje sigue pendiente
     */
    private function contestar(string $contacto, array &$conv, string $texto, array $avisos, int $ahora, ?string $nota = null): bool
    {
        try {
            $mensajes = $this->mensajesParaLaIa($conv, $avisos, $ahora, $nota);
            $respuesta = $this->ia->responder($mensajes);
            if (preg_match('/#\d+/u', $respuesta) === 1) {
                // Escribió un código ("#257") o copió las líneas del listado tal cual: se le pide una sola vez que las cuente como corresponde.
                try {
                    $respuesta = $this->ia->responder([...$mensajes, ['role' => 'assistant', 'content' => $respuesta], ['role' => 'user', 'content' => '(Aviso interno, el cliente no lo ve: escribiste un código con "#" o copiaste las líneas del listado. Los códigos son solo para vos y las etiquetas: al cliente NUNCA se le muestra el signo # ni el número de la propiedad. Reescribí tu respuesta para el cliente: una línea por propiedad que empiece con 📍, con calle y altura, el barrio entre paréntesis, dormitorios, baños, metros y precio, sin códigos ni barras "|", todo en un solo mensaje y con una pregunta corta al final.)']]);
                } catch (IaNoDisponible) {
                    // se queda con la primera respuesta: mejor eso que no contestar
                }
            }
        } catch (IaNoDisponible) {
            return false;
        }

        ['texto' => $limpio, 'acciones' => $acciones] = self::separar($respuesta);
        foreach ($acciones as [$tipo, $argumento]) {
            if ($tipo === 'MIRAR') {
                // Pidió mirar las fotos: se mira y se rehace la respuesta con lo que se ve (o se le pregunta al equipo si no se ve).
                $respuesta = $this->respuestaMirandoFotos($mensajes, $respuesta, $argumento, $conv);
                ['texto' => $limpio, 'acciones' => $acciones] = self::separar($respuesta);
                break;
            }
        }
        // El asistente solo contesta lo que está en la web. Si hace falta un dato que no tiene, o una persona, lo atiende el asesor:
        // el chat queda con él y al cliente no se le dice nada (ni "lo consulto" ni "te paso con el equipo").
        foreach ($acciones as [$tipo, $argumento]) {
            if (self::silenciosa() && ($tipo === 'PREGUNTAR' || ($tipo === 'DERIVAR' && !$this->esConsultaGeneral($conv)))) {
                $falta = $tipo === 'PREGUNTAR' ? trim((string) (explode('|', $argumento, 2)[1] ?? $argumento)) : $argumento;
                $this->derivarEnSilencio($contacto, $conv, $texto, $ahora, ($tipo === 'PREGUNTAR' ? 'Falta un dato en la web: ' : 'Motivo: ') . ($falta !== '' ? $falta : 'pidió hablar con una persona'));
                return true;
            }
        }
        if ($limpio === '' && $acciones === []) {
            return false;
        }
        if (self::silenciosa() && array_filter($acciones, static fn (array $a): bool => in_array($a[0], ['CATALOGO', 'CATÁLOGO'], true)) !== []) {
            $limpio = ''; // le llega el link de la web y nada más: sin "te paso con el equipo"
        }
        foreach (self::codigosCitados($limpio, $acciones) as $codigo) {
            $this->mencionar($conv, $codigo, $ahora);
        }
        $this->revisarRespuesta($contacto, $texto, $respuesta, $limpio, $acciones);

        if ($limpio !== '') {
            $this->decir($contacto, self::partir($limpio));
        }
        foreach ($acciones as [$tipo, $argumento]) {
            $this->ejecutar($tipo, $argumento, $contacto, $conv, $ahora);
        }
        if ($this->salidas === 0) {
            $this->decir($contacto, ['Listo, ya lo dejé anotado. El equipo te contacta.']);
        }

        $conv['historial'][] = ['r' => 'a', 't' => implode("\n\n", $this->dichos), 'f' => date('Y-m-d H:i:s', $ahora)];
        $conv['pendiente_desde'] = null;
        $this->almacen->guardarConversacion($conv);
        return true;
    }

    /**
     * Derivación en silencio (lo normal): lo que el asistente no resuelve pasa directo al asesor y al cliente no se le dice nada.
     * Con 'derivacion_silenciosa' => false en config/config.php vuelve el modo anterior (avisarle al cliente y preguntarle al dueño).
     */
    private static function silenciosa(): bool
    {
        return (bool) Config::get('derivacion_silenciosa', true);
    }

    /** Nombre del asesor que atiende lo que el asistente no resuelve (equipo.asesor en config/config.php). */
    private static function asesor(): string
    {
        return (string) Config::get('equipo.asesor', 'Alex');
    }

    /**
     * ¿Es un pedido de asesoría? Muchos requisitos juntos (movilidad reducida, cerca de tal lugar, mascotas, cochera, garantías…) o un mensaje larguísimo:
     * una recomendación del asistente sería floja, así que lo atiende directamente el asesor.
     */
    public static function esAsesoria(string $texto): bool
    {
        if (mb_strlen($texto) >= 300) {
            return true;
        }
        $requisitos = '/\b(?:escaleras?|ascensor|planta baja|persona mayor|adulto mayor|abuel[oa]|discapacidad|silla de ruedas|movilidad|cerca de|orientaci[oó]n|baulera|pileta|quincho|patio|parrilla|mascotas?|perr[oa]|gat[oa]|garant[ií]a|cochera|balc[oó]n|amoblad[oa]|sin expensas|luminos[oa]|tranquil[oa]|colegio|escuela|hospital|ingresos|recibos|monotributo|hijos|mudarme|piso alto|aire acondicionado|calefacci[oó]n|gas natural)\b/iu';
        preg_match_all($requisitos, $texto, $m);
        return count(array_unique(array_map('mb_strtolower', $m[0]))) >= 4;
    }

    /** Deja el chat con el asesor: avisa en el panel y por WhatsApp, y el asistente se calla. Al cliente no se le manda nada. */
    private function derivarEnSilencio(string $contacto, array &$conv, string $texto, int $ahora, string $motivo): void
    {
        $conv['pendiente_desde'] = null;
        $this->almacen->guardarConversacion($conv);
        $this->almacen->ponerModo($contacto, 'persona', 'asesor');
        $this->avisarEquipo($contacto, $conv, 'derivacion', null, '🧑‍💼 Para ' . self::asesor() . ': el asistente te pasó este chat', $motivo . "\nEscribió: \"" . mb_substr($texto, 0, 300) . "\"\nEl cliente no sabe que se lo derivó. Respondele desde el panel (Chats); el asistente ya no le contesta.");
    }

    /**
     * El cliente pregunta algo que se ve en las fotos (balcón, luz, pisos…) y la ficha no lo dice: se miran hasta 4 fotos con un modelo de visión.
     * Si se ve con claridad, la IA rehace la respuesta contándolo. Si no se ve (una foto no muestra todo), nunca se dice "no tiene":
     * se le dice que se consulta y se le pregunta al equipo.
     * @param list<array{role: string, content: string}> $mensajes
     */
    private function respuestaMirandoFotos(array $mensajes, string $respuesta, string $argumento, array $conv): string
    {
        [$codigo, $que] = array_pad(array_map('trim', explode('|', $argumento, 2)), 2, '');
        if (!ctype_digit(ltrim($codigo, '# '))) {
            $recientes = $conv['mencionadas'];
            uasort($recientes, static fn (array $a, array $b): int => ($b['ts'] ?? 0) <=> ($a['ts'] ?? 0));
            $codigo = (string) (array_key_first($recientes) ?? 0);
        }
        $codigo = (int) ltrim($codigo, '# ');
        $que = $que !== '' ? $que : 'lo que preguntó el cliente';
        $consultar = "Por las fotos no llego a verlo bien. Lo consulto con el equipo y te aviso en cuanto lo sepa.\n[[PREGUNTAR:" . ($codigo > 0 ? $codigo : '') . '|' . $que . ']]';
        $fotos = $codigo > 0 ? array_slice($this->datos->fotos($codigo), 0, 4) : [];
        $jpgs = [];
        foreach ($fotos as $archivo) {
            if (($jpg = $this->fotos->paraVision($codigo, $archivo)) !== null) {
                $jpgs[] = $jpg;
            }
        }
        if ($jpgs === []) {
            return $consultar;
        }
        try {
            $vista = $this->ia->mirar($jpgs, 'Son fotos de una propiedad en alquiler o venta. Pregunta del cliente: "' . $que . '". Contestá SOLO con una línea que empiece con SI (se ve claramente en alguna foto), NO_SE_VE (no aparece en las fotos, lo que no prueba que no exista) o DUDOSO; después de un guion, qué se ve en una frase corta. No inventes nada que no esté a la vista.');
        } catch (IaNoDisponible) {
            return $consultar;
        }
        if (preg_match('/^\W*SI\b/iu', $vista) !== 1) {
            return $consultar;
        }
        $visto = trim(preg_replace('/^\W*SI\b\W*/iu', '', $vista) ?? $vista);
        try {
            return $this->ia->responder([...$mensajes, ['role' => 'assistant', 'content' => $respuesta], ['role' => 'user', 'content' => '(Aviso interno, el cliente no lo ve: miraste las fotos y se ve esto: "' . mb_substr($visto, 0, 300) . '". Contestale lo que preguntó en una o dos frases naturales, diciendo que en las fotos se ve (sin prometer más de lo que muestran), y sin etiquetas MIRAR.)']]);
        } catch (IaNoDisponible) {
            return $consultar;
        }
    }

    // ------------------------------------------------------------------ entender lo que mandó

    /**
     * @param list<array{id: string, tipo: string, texto: ?string, media_id: ?string}> $entrantes
     * @return array{texto: string, directa: ?string, items: list<array{0: string, 1: string, 2: string}>} directa: qué contestar sin pasar por la IA si no hay texto;
     *         items: cada mensaje como se ve en el chat del panel (tipo, texto, id de WhatsApp)
     */
    private function entender(array $entrantes, string $contacto = ''): array
    {
        $textos = [];
        $items = [];
        $directa = null;
        $mudo = false;
        foreach ($entrantes as $mensaje) {
            switch ($mensaje['tipo']) {
                case 'text':
                    $textos[] = trim((string) $mensaje['texto']);
                    $items[] = ['texto', trim((string) $mensaje['texto']), $mensaje['id']];
                    break;
                case 'audio':
                    $transcripcion = $this->transcribir((string) $mensaje['media_id']);
                    $items[] = ['audio', $transcripcion['texto'] !== null && !$transcripcion['dudoso'] ? $transcripcion['texto'] : '(audio que no se pudo entender)', $mensaje['id']];
                    if ($transcripcion['texto'] === null || $transcripcion['dudoso']) {
                        // Con ruido o poca seguridad no se actúa sobre lo que se creyó escuchar, y tampoco se le repite al cliente
                        // (suele ser un disparate): se le pide que lo mande de nuevo y se avisa al equipo de control para que lo escuche.
                        $directa = 'No te llegué a escuchar bien. ¿Me lo escribís o me mandás el audio de nuevo?';
                        $this->controlar($contacto, 'Audio que no se pudo entender (se le pidió que lo repita)', 'Whisper oyó: "' . mb_substr($transcripcion['crudo'] ?? '', 0, 200) . '"' . "\nEscuchalo en el chat y contestale vos si hace falta.");
                    } else {
                        $textos[] = $transcripcion['texto'];
                    }
                    break;
                case 'location':
                    $textos[] = 'Te mandé mi ubicación.';
                    $items[] = ['ubicacion', 'Compartió su ubicación', $mensaje['id']];
                    break;
                case 'image':
                case 'video':
                case 'document':
                case 'sticker':
                    $items[] = [$mensaje['tipo'] === 'image' ? 'imagen' : 'otro', (trim((string) $mensaje['texto']) !== '' ? trim((string) $mensaje['texto']) : '(' . ['image' => 'imagen', 'video' => 'video', 'document' => 'documento', 'sticker' => 'sticker'][$mensaje['tipo']] . ')'), $mensaje['id']];
                    $mudo = true;
                    $directa ??= $mensaje['tipo'] === 'sticker'
                        ? 'Jaja, gracias. Contame, ¿en qué te puedo ayudar?'
                        : 'Por acá no puedo ver imágenes ni archivos. Contame por escrito qué necesitás y te ayudo.';
                    if (trim((string) $mensaje['texto']) !== '') {
                        $textos[] = trim((string) $mensaje['texto']); // el pie de la foto
                    }
                    break;
            }
        }
        $textos = array_values(array_filter($textos, static fn (string $t): bool => $t !== ''));
        if ($textos !== [] && $mudo) {
            $textos[] = '(Mandó además una imagen o archivo que no podés ver.)';
        }
        return ['texto' => implode("\n", $textos), 'directa' => $directa, 'items' => $items];
    }

    /** @return array{texto: ?string, dudoso: bool, crudo?: string} crudo: lo que dijo Whisper antes de depurarlo (solo para avisar al equipo) */
    private function transcribir(string $mediaId): array
    {
        $archivo = $this->whatsapp->descargar($mediaId);
        if ($archivo === null) {
            return ['texto' => null, 'dudoso' => false, 'crudo' => '(no se pudo descargar el audio)'];
        }
        try {
            return $this->ia->transcribirConConfianza($archivo['bytes'], $archivo['mime']);
        } catch (IaNoDisponible) {
            return ['texto' => null, 'dudoso' => false, 'crudo' => '(la transcripción no estuvo disponible)'];
        }
    }

    /** @return list<int> Códigos que alguien nombra ("#126", "la propiedad 126", "código 126", "la 126"); después se descartan los que no existen. */
    public static function codigosEn(string $texto): array
    {
        $codigos = [];
        if (preg_match_all('/#\s?(\d{1,6})\b|\b(?:propiedad|prop|c[oó]digo|cod|ref|referencia)\.?\s*(?:n[°º.o]*\s*)?(\d{1,6})\b|\b(?:la|el)\s+(\d{2,4})\b/iu', $texto, $m, PREG_SET_ORDER)) {
            foreach ($m as $hallazgo) {
                $codigos[] = (int) ($hallazgo[1] ?? '' ?: $hallazgo[2] ?? '' ?: $hallazgo[3] ?? '');
            }
        }
        return array_values(array_unique($codigos));
    }

    /** @param list<array{0: string, 1: string}> $acciones @return list<int> */
    private static function codigosCitados(string $texto, array $acciones): array
    {
        $codigos = self::codigosEn($texto);
        foreach ($acciones as [$tipo, $argumento]) {
            if (in_array($tipo, ['FOTOS', 'UBICACION', 'VISITA'], true) && preg_match('/^\s*#?(\d{1,6})/', $argumento, $m)) {
                $codigos[] = (int) $m[1];
            }
        }
        return array_values(array_unique($codigos));
    }

    /** Deja anotada la propiedad como "de la que se está hablando" (si existe), con cómo estaba en ese momento. */
    private function mencionar(array &$conv, int $codigo, int $ahora): void
    {
        $fila = $this->datos->propiedad($codigo);
        if ($fila === null) {
            return;
        }
        $previa = $conv['mencionadas'][$codigo] ?? null;
        $conv['mencionadas'][$codigo] = ($previa !== null ? array_diff_key($previa, ['ts' => 1]) : $this->datos->marca($fila)) + ['ts' => $ahora];
    }

    // ------------------------------------------------------------------ la IA

    /**
     * @param list<string> $avisos
     * @return list<array{role: string, content: string}>
     */
    private function mensajesParaLaIa(array $conv, array $avisos, int $ahora, ?string $nota = null): array
    {
        $recientes = $conv['mencionadas'];
        uasort($recientes, static fn (array $a, array $b): int => ($b['ts'] ?? 0) <=> ($a['ts'] ?? 0));
        $fichas = array_map('intval', array_slice(array_keys($recientes), 0, self::FICHAS_MAXIMAS));
        // Se saluda una vez por día: en la primera charla y cuando vuelve a escribir otro día (aunque ya hubieran hablado).
        $hoy = date('Y-m-d', $ahora);
        $primero = count(array_filter($conv['historial'], static fn (array $h): bool => $h['r'] === 'a' && str_starts_with((string) ($h['f'] ?? ''), $hoy))) === 0;

        $sistema = Prompt::sistema($this->inmobiliaria, $this->datos, $fichas, $avisos, $conv['fotos_enviadas'], $conv['nombre'], $primero, $ahora, $this->almacen->datosAprendidos());
        if ($nota !== null) {
            $sistema .= "\n\nNOTA PARA ESTA RESPUESTA: " . $nota;
        }
        $mensajes = [['role' => 'system', 'content' => $sistema]];
        foreach (array_slice($conv['historial'], -self::HISTORIAL_A_LA_IA) as $turno) {
            if ($turno['t'] !== '') {
                $mensajes[] = ['role' => $turno['r'] === 'u' ? 'user' : 'assistant', 'content' => $turno['r'] === 'u' ? $turno['t'] : self::sinVicios($turno['t'])];
            }
        }
        if ($nota !== null && end($mensajes)['role'] !== 'user') {
            $mensajes[] = ['role' => 'user', 'content' => '(El cliente sigue esperando la respuesta a su consulta anterior.)'];
        }
        return $mensajes;
    }

    /**
     * La IA imita lo que ella misma dijo antes: una respuesta vieja con el listado copiado ("#240 | Departamento | ...") o con
     * frases de sistema ("en el listado actual") le enseña a repetirlo aunque las instrucciones digan lo contrario.
     * Esas respuestas viejas se le muestran resumidas, no tal cual.
     */
    public static function sinVicios(string $dicho): string
    {
        if (preg_match('/#\d+/u', $dicho) === 1) {
            return '(Le mostraste unas opciones de propiedades.)';
        }
        if (preg_match('/en (?:el|los) (?:listado|inventario|datos)\b[^.]{0,30}\b(?:actual|que tengo)|no (?:aparece|figura) ninguna referencia/iu', $dicho) === 1) {
            return '(Le contestaste que de eso no tenés nada por ahora y le preguntaste qué busca.)';
        }
        return $dicho;
    }

    /**
     * Separa el texto para el cliente de las etiquetas de acción.
     * @return array{texto: string, acciones: list<array{0: string, 1: string}>}
     */
    public static function separar(string $respuesta): array
    {
        $acciones = [];
        $vistas = [];
        $texto = preg_replace_callback(self::ETIQUETA, static function (array $m) use (&$acciones, &$vistas): string {
            $tipo = mb_strtoupper($m[1]) === 'UBICACIÓN' ? 'UBICACION' : strtoupper($m[1]);
            $argumento = trim($m[2] ?? '');
            if (!isset($vistas[$tipo . '|' . $argumento])) {
                $vistas[$tipo . '|' . $argumento] = true;
                $acciones[] = [$tipo, $argumento];
            }
            return '';
        }, $respuesta) ?? $respuesta;
        $texto = preg_replace('/\[\[[^\]]*\]\]/u', '', $texto) ?? $texto; // etiquetas mal armadas: que no lleguen al cliente
        $texto = str_replace('**', '*', $texto);                          // WhatsApp usa un solo asterisco
        $texto = self::voseo($texto);
        $texto = preg_replace(['/[ \t]+\n/', '/\n{3,}/'], ["\n", "\n\n"], $texto) ?? $texto;
        return ['texto' => trim($texto), 'acciones' => $acciones];
    }

    /** Si el modelo se desliza al "tú" ("dime", "puedes"), lo pasa al voseo con el que se habla acá. */
    public static function voseo(string $texto): string
    {
        return preg_replace_callback('/\b(dime|puedes|quieres|tienes|prefieres|necesitas|sabes|dinos)\b/iu', static function (array $m): string {
            $vos = ['dime' => 'decime', 'puedes' => 'podés', 'quieres' => 'querés', 'tienes' => 'tenés', 'prefieres' => 'preferís', 'necesitas' => 'necesitás', 'sabes' => 'sabés', 'dinos' => 'decinos'][mb_strtolower($m[1])];
            return mb_substr($m[1], 0, 1) === mb_strtoupper(mb_substr($m[1], 0, 1)) ? mb_strtoupper(mb_substr($vos, 0, 1)) . mb_substr($vos, 1) : $vos;
        }, $texto) ?? $texto;
    }

    /** @return list<string> Hasta tres mensajes: un párrafo por mensaje, como escribiría una persona. */
    public static function partir(string $texto): array
    {
        if (str_contains($texto, '📍')) {
            return [trim((string) preg_replace('/\n{2,}/', "\n", $texto))]; // una lista de propiedades va entera en un solo mensaje, con su pregunta final
        }
        $partes = array_values(array_filter(array_map('trim', preg_split('/\n{2,}/', $texto) ?: [$texto]), static fn (string $p): bool => $p !== ''));
        if (count($partes) > self::MENSAJES_MAXIMOS) {
            $resto = implode("\n\n", array_slice($partes, self::MENSAJES_MAXIMOS - 1));
            $partes = [...array_slice($partes, 0, self::MENSAJES_MAXIMOS - 1), $resto];
        }
        return $partes;
    }

    /**
     * Al cliente nunca se le muestra el código de una propiedad ("#257"): se saca de lo que se manda, diga lo que diga la IA.
     * (Los códigos se leen antes, para saber de qué propiedad se habló; esto es lo último que se hace con el texto.)
     */
    public static function sinCodigos(string $texto): string
    {
        $texto = preg_replace('/\s*\(\s*#\d{1,5}\s*\)/u', '', $texto) ?? $texto;
        // Al principio de una línea o de una viñeta ("#257, alquiler, departamento…"): se saca el código y lo que lo acompaña.
        $texto = preg_replace_callback('/(^|\n)([ \t]*(?:[•*\-–]\s+)?)#\d{1,5}\s*[,:|\-–]*\s*(\S)/u', static fn (array $m): string => $m[1] . $m[2] . mb_strtoupper($m[3]), $texto) ?? $texto;
        // En medio de una frase ("la propiedad #257 tiene…"): se saca solo el código.
        $texto = preg_replace('/[ \t]*#\d{1,5}\b/u', '', $texto) ?? $texto;
        return trim(preg_replace(['/[ \t]{2,}/', '/ +([,.:;?!])/'], [' ', '$1'], $texto) ?? $texto);
    }

    /** @param list<string> $mensajes */
    private function decir(string $contacto, array $mensajes): void
    {
        foreach ($mensajes as $indice => $mensaje) {
            $mensaje = self::sinCodigos($mensaje);
            if ($mensaje === '') {
                continue;
            }
            $resultado = $this->whatsapp->enviarTexto($contacto, $mensaje);
            $this->almacen->registrarMensaje($contacto, 's', 'bot', 'texto', $mensaje, $resultado['id'], $resultado['ok'] ? 'enviado' : 'fallido');
            if (!$resultado['ok']) {
                $this->controlar($contacto, 'No se pudo enviar un mensaje al cliente', 'Código de WhatsApp: ' . ($resultado['codigo'] ?? '-') . "\nIba a decir: \"" . mb_substr($mensaje, 0, 200) . '"');
            }
            $this->salidas++;
            $this->dichos[] = $mensaje;
        }
    }

    /**
     * Aviso de control: va solo a quien sigue el funcionamiento del asistente (equipo.admins), no a los dueños.
     * Fallas, cosas que el asistente no supo contestar y respuestas con algo raro, para ir corrigiéndolo.
     */
    private function controlar(string $contacto, string $titulo, string $detalle): void
    {
        $this->control?->avisar("🔧 CONTROL: $titulo\nCliente: +$contacto\n$detalle");
    }

    /** Mira la respuesta de la IA antes de mandarla: etiquetas rotas o "no tengo el dato" sin pasarlo al equipo. */
    private function revisarRespuesta(string $contacto, string $pregunta, string $cruda, string $limpio, array $acciones): void
    {
        $contexto = "Preguntó: \"" . mb_substr($pregunta, 0, 200) . "\"\nContestó: \"" . mb_substr($limpio, 0, 300) . '"';
        if (substr_count($cruda, '[[') > (int) preg_match_all(self::ETIQUETA, $cruda)) {
            $this->controlar($contacto, 'Respuesta con una etiqueta mal armada (se descartó)', $contexto);
        }
        $derivo = array_filter($acciones, static fn (array $a): bool => in_array($a[0], ['DERIVAR', 'PREGUNTAR', 'CATALOGO', 'CATÁLOGO'], true)) !== [];
        if (!$derivo && preg_match('/no tengo (?:ese |el |esa |la )?(?:dato|informaci[oó]n)|no (?:lo|la) s[eé]|(?:lo|la) confirma(?:rá)? (?:un|el) (?:asesor|equipo)|no cuento con/iu', $limpio) === 1) {
            $this->controlar($contacto, 'No supo responder (sin pasarlo al equipo)', $contexto);
        }
    }

    /** La IA no contestó (sin cupo, sin conexión): al cliente no se le manda nada, el mensaje queda pendiente para reintentar, y se avisa a control. */
    private function fallaDeLaIa(string $contacto, array $conv, string $texto, int $ahora): void
    {
        // El mensaje del cliente ya está en el historial y queda marcado como pendiente: se lo contesta apenas la IA vuelva.
        $conv['pendiente_desde'] ??= date('Y-m-d H:i:s', $ahora);
        $this->quedoPendiente = true;
        // Al cliente no se le dice nada (ni disculpas ni "esperame"): se reintenta en silencio y la falla va solo a quien controla el asistente,
        // una vez cada 10 minutos aunque lleguen más mensajes.
        $yaAvisado = $conv['derivada_hasta'] !== null && strtotime($conv['derivada_hasta']) > $ahora;
        if (!$yaAvisado) {
            $conv['derivada_hasta'] = date('Y-m-d H:i:s', $ahora + 600);
            $this->controlar($contacto, 'FALLA: la IA no pudo contestar', "Escribió: \"" . mb_substr($texto, 0, 200) . "\"\nSe reintenta sola y, si vuelve, le contesta y sigue la charla. Revisar cupo de Groq o storage/ia.log.");
        }
        $this->almacen->guardarConversacion($conv);
    }

    // ------------------------------------------------------------------ ventas y chats que atiende una persona

    /**
     * ¿Es una consulta por una compra o una venta? Esas las atiende directamente una persona del equipo: el asistente
     * no arma la charla, solo avisa y se hace a un lado.
     */
    public function esVenta(string $texto, array $conv = []): bool
    {
        if (preg_match('/\b(comprar|comprarlo|comprarla|compra|compro|venta|ventas|vender|vendo|invertir|inversi[oó]n|financi\w+|hipotec\w+|escritura|escriturar)\b/iu', $texto) === 1) {
            return true;
        }
        foreach (self::codigosEn($texto) as $codigo) {
            $fila = $this->datos->propiedad($codigo);
            if ($fila !== null && (string) ($fila['operacion'] ?? '') === 'venta') {
                return true; // pregunta por una propiedad en venta
            }
        }
        return false;
    }

    /** Pasa el chat a una persona: aviso a los dueños y el asistente se calla hasta que alguien lo devuelva desde el panel (al cliente no se le dice nada). */
    private function pasarAVentas(string $contacto, array &$conv, string $texto, int $ahora): void
    {
        if (!self::silenciosa()) {
            $hoy = date('Y-m-d', $ahora);
            $saludoHoy = count(array_filter($conv['historial'], static fn (array $h): bool => $h['r'] === 'a' && str_starts_with((string) ($h['f'] ?? ''), $hoy))) > 0;
            $pila = $conv['nombre'] !== null && $conv['nombre'] !== '' ? explode(' ', trim($conv['nombre']))[0] : null;
            $frase = 'Te paso con una persona del equipo para que te asesore con la compra. Te va a responder por este mismo chat en breve.';
            $this->decir($contacto, [$saludoHoy ? $frase : '¡Hola' . ($pila !== null && preg_match('/^\p{L}{2,}$/u', $pila) === 1 ? ', ' . $pila : '') . '! ' . $frase]);
        }
        // Con la derivación en silencio, al cliente no se le dice nada: el chat queda con el asesor y le contesta él.
        $this->almacen->ponerModo($contacto, 'persona', 'venta');
        $conv['historial'][] = ['r' => 'u', 't' => $texto, 'f' => date('Y-m-d H:i:s', $ahora)];
        if ($this->dichos !== []) {
            $conv['historial'][] = ['r' => 'a', 't' => implode("\n\n", $this->dichos), 'f' => date('Y-m-d H:i:s', $ahora)];
        }
        $conv['pendiente_desde'] = null;
        $this->almacen->guardarConversacion($conv);
        $this->avisarEquipo($contacto, $conv, 'venta', null, '💰 Consulta por una compra: te la pasé a vos', 'Escribió: "' . mb_substr($texto, 0, 300) . "\"\nRespondele desde el panel (Chats): el asistente no le contesta más hasta que se lo devuelvas.");
    }

    /** Un chat atendido por una persona recibió algo: se avisa a los dueños, pero no por cada línea (una vez cada 15 minutos). */
    private function avisarMensajeNuevo(string $contacto, array $conv, string $texto): void
    {
        if ($this->almacen->entrantesRecientes($contacto, 900) > 1 + substr_count($texto, ' / ')) {
            return;
        }
        $this->equipo->avisar('💬 ' . ($conv['nombre'] ?: 'Un cliente') . ' (+' . $contacto . ') te escribió: "' . mb_substr($texto, 0, 200) . '". Respondele desde el panel (Chats).');
    }

    // ------------------------------------------------------------------ acciones

    private function ejecutar(string $tipo, string $argumento, string $contacto, array &$conv, int $ahora): void
    {
        switch ($tipo) {
            case 'FOTOS':
                $this->enviarFotos($contacto, $conv, (int) ltrim($argumento, '# '));
                break;
            case 'UBICACION':
                $this->enviarUbicacion($contacto, (int) ltrim($argumento, '# '));
                break;
            case 'VISITA':
                $this->pedirVisita($contacto, $conv, $argumento);
                break;
            case 'PREGUNTAR':
                $this->preguntarAlDueno($contacto, $conv, $argumento);
                break;
            case 'CATALOGO':
            case 'CATÁLOGO':
                $this->mostrarCatalogo($contacto, $conv, $argumento);
                break;
            case 'DERIVAR':
                if ($this->esConsultaGeneral($conv)) {
                    // El cliente ya recibió su respuesta: no es una falla, solo queda anotado (storage/ia.log).
                    Util::registrar('ia', 'derivación descartada en una consulta general (' . $argumento . '): ' . $this->ultimoDelCliente($conv));
                    break;
                }
                $this->avisarEquipo($contacto, $conv, 'derivacion', null, 'Un cliente necesita que lo atienda una persona', ($argumento !== '' ? "Motivo: $argumento\n" : '') . $this->ultimoDelCliente($conv));
                $this->controlar($contacto, 'Lo pasó al equipo: no supo o no pudo resolverlo', ($argumento !== '' ? "Motivo: $argumento\n" : '') . $this->ultimoDelCliente($conv) . ($this->dichos !== [] ? "\nContestó: \"" . mb_substr(implode(' / ', $this->dichos), 0, 300) . '"' : ''));
                break;
        }
    }

    /**
     * Lo que pidió el cliente no figura en el listado (o un dato como los m² puede estar sin cargar): en vez de decirle que no hay,
     * se le manda el link de la sección de la web y se avisa enseguida al equipo, que suele tener la propiedad en su red de colegas.
     */
    private function mostrarCatalogo(string $contacto, array &$conv, string $argumento): void
    {
        [$seccion, $busca] = array_pad(array_map('trim', explode('|', $argumento, 2)), 2, '');
        $seccion = mb_strtolower($seccion);
        if (!in_array($seccion, ['alquileres', 'ventas', 'comerciales'], true)) {
            $seccion = preg_match('/local|galp[oó]n|cochera|comercial|oficina/iu', $busca . ' ' . $this->ultimoTextoDelCliente($conv)) === 1 ? 'comerciales' : 'alquileres';
        }
        $busca = $busca !== '' ? $busca : $this->ultimoTextoDelCliente($conv);
        $base = rtrim((string) Config::get('sitio.url_base', ''), '/');
        if ($base !== '') {
            $this->decir($contacto, ["Mirá todo lo disponible acá: $base/$seccion"]);
        }
        if (self::silenciosa()) {
            $this->almacen->ponerModo($contacto, 'persona', 'asesor');
        }
        $this->avisarEquipo($contacto, $conv, 'derivacion', null, '🧑‍💼 Para ' . self::asesor() . ': busca algo que no está en la web', 'Busca: ' . mb_substr($busca, 0, 200) . "\nLe mandé el link de la web, sin decirle que se lo derivó. Escribile desde el panel (Chats) o buscale algo entre tus colegas.");
    }

    private function enviarFotos(string $contacto, array &$conv, int $codigo): void
    {
        $fotos = $this->datos->fotos($codigo);
        $ya = (int) ($conv['fotos_enviadas'][$codigo] ?? 0);
        if ($this->datos->propiedad($codigo) === null) {
            return;
        }
        if ($fotos === []) {
            $this->decir($contacto, ['De esa todavía no tengo fotos cargadas. Si querés, le pido al equipo que te las pase.']);
            $this->controlar($contacto, 'Pidieron fotos y la propiedad no tiene', "Propiedad #$codigo");
            return;
        }
        if ($ya >= count($fotos)) {
            if ($this->salidas === 0) {
                $this->decir($contacto, ['Esas son todas las fotos que tengo de esa propiedad. Si querés, te cuento más de ella o te muestro otra.']);
            }
            return;
        }
        $enviadas = 0;
        foreach (array_slice($fotos, $ya, self::FOTOS_POR_PEDIDO) as $archivo) {
            $media = $this->fotos->idMedia($codigo, $archivo);
            $resultadoFoto = $media !== null ? $this->whatsapp->enviarImagen($contacto, $media) : null;
            if ($resultadoFoto !== null && $resultadoFoto['ok']) {
                $this->almacen->registrarMensaje($contacto, 's', 'bot', 'foto', 'Foto de la propiedad #' . $codigo, $resultadoFoto['id']);
                $enviadas++;
                $this->salidas++;
            }
        }
        if ($enviadas === 0) {
            $this->decir($contacto, ['Esas fotos te las paso en un ratito.']);
            $this->controlar($contacto, 'FALLA: no se pudieron mandar las fotos', "Propiedad #$codigo. Revisar storage/fotos.log y whatsapp.log.");
            return;
        }
        $conv['fotos_enviadas'][$codigo] = $ya + $enviadas;
    }

    private function enviarUbicacion(string $contacto, int $codigo): void
    {
        $lugar = $this->datos->ubicacion($codigo);
        if ($lugar === null) {
            $this->decir($contacto, ['La dirección exacta te la confirma un asesor.']);
            $this->controlar($contacto, 'Pidieron la ubicación y la propiedad no tiene', "Propiedad #$codigo");
            return;
        }
        $resultadoPin = $this->whatsapp->enviarUbicacion($contacto, $lugar['lat'], $lugar['lng'], $lugar['nombre'], $lugar['direccion']);
        $this->almacen->registrarMensaje($contacto, 's', 'bot', 'ubicacion', $lugar['nombre'] . ' · ' . $lugar['direccion'], $resultadoPin['id'], $resultadoPin['ok'] ? 'enviado' : 'fallido');
        $this->salidas++;
    }

    private function pedirVisita(string $contacto, array &$conv, string $argumento): void
    {
        [$codigo, $cuando, $nombre] = array_pad(array_map('trim', explode('|', $argumento, 3)), 3, '');
        $codigo = (int) ltrim($codigo, '# ');
        if ($nombre !== '' && ($conv['nombre'] === null || $conv['nombre'] === '')) {
            $conv['nombre'] = $nombre;
        }
        $propiedad = $codigo > 0 ? $this->datos->propiedad($codigo) : null;
        $this->avisarEquipo($contacto, $conv, 'visita', $propiedad !== null ? $codigo : null, 'Pidieron una visita', 'Cuándo: ' . ($cuando !== '' ? $cuando : 'a coordinar') . ($nombre !== '' ? "\nNombre que dio: $nombre" : '') . "\nConfirmale el horario por favor.");
    }

    /** Guarda la consulta y avisa al equipo (una sola vez por lo mismo en 6 horas). */
    private function avisarEquipo(string $contacto, array $conv, string $tipo, ?int $codigo, string $titulo, string $detalle): void
    {
        if ($this->almacen->consultaReciente($contacto, $tipo, $codigo, 6, $detalle)) {
            return;
        }
        $this->almacen->crearConsulta(['contacto' => $contacto, 'nombre' => $conv['nombre'], 'tipo' => $tipo, 'codigo' => $codigo, 'detalle' => $detalle]);
        $lineas = [$titulo, 'Cliente: ' . ($conv['nombre'] ?: 'sin nombre') . ' (+' . $contacto . ')'];
        if ($codigo !== null && ($fila = $this->datos->propiedad($codigo)) !== null) {
            $lineas[] = 'Propiedad: #' . $codigo . ' ' . $fila['titulo'];
        }
        $lineas[] = $detalle;
        $this->equipo->avisar(implode("\n", array_filter($lineas, static fn (string $l): bool => trim($l) !== '')));
    }

    /**
     * No tenía un dato: se lo pregunta a los dueños (una sola vez por lo mismo) y deja al cliente esperando.
     * Cuando un dueño responde, RespuestasDuenos guarda el dato y llama a contestarConDato().
     */
    private function preguntarAlDueno(string $contacto, array $conv, string $argumento): void
    {
        [$codigo, $tema] = array_pad(array_map('trim', explode('|', $argumento, 2)), 2, '');
        if ($tema === '' && ltrim($codigo, '# ') !== '' && !ctype_digit(ltrim($codigo, '# '))) {
            [$codigo, $tema] = ['', $codigo]; // la IA puso solo el dato, sin código
        }
        $codigo = ctype_digit(ltrim($codigo, '# ')) ? (int) ltrim($codigo, '# ') : null;
        if ($codigo !== null && $this->datos->propiedad($codigo) === null) {
            $codigo = null;
        }
        $tema = $tema !== '' ? $tema : 'dato que pidió el cliente';
        // Casi todo debería estar en la web: mientras se le pregunta al dueño, el cliente puede mirarla (la ficha si se sabe de qué propiedad habla).
        $base = rtrim((string) Config::get('sitio.url_base', ''), '/');
        $fila = $codigo !== null ? $this->datos->propiedad($codigo) : null;
        if ($fila !== null && $base !== '') {
            $this->decir($contacto, ['Mientras tanto podés ver la ficha completa acá: ' . $base . $fila['url']]);
        } elseif ($base !== '') {
            $this->decir($contacto, ['Mientras tanto podés mirar todo en nuestra web: ' . $base]);
        }
        $pregunta = $this->ultimoTextoDelCliente($conv);
        $abierta = $this->almacen->abrirPregunta($codigo, $tema, $contacto, $pregunta);
        $propiedad = $codigo !== null ? '#' . $codigo . ' ' . ($this->datos->propiedad($codigo)['titulo'] ?? '') : null;
        $this->controlar($contacto, 'No tenía un dato: se lo preguntó al dueño', 'Preguntó: "' . mb_substr($pregunta, 0, 200) . "\"\nDato que falta: $tema" . ($propiedad !== null ? "\nPropiedad: $propiedad" : '') . "\nSi es algo que un cliente espera ver en la web, conviene cargarlo ahí.");
        if (!$abierta['nueva']) {
            return; // ya se le preguntó al dueño por lo mismo: este cliente espera con los demás
        }
        $lineas = ['❓ Un cliente pregunta algo que no tengo cargado:', '«' . mb_substr($pregunta, 0, 300) . '»'];
        if ($propiedad !== null) {
            $lineas[] = 'Propiedad: ' . $propiedad;
        }
        $lineas[] = 'Dato que falta: ' . $tema;
        $lineas[] = 'Respondeme por acá con el dato y lo guardo para este cliente y los próximos.';
        if ($this->equipo->avisar(implode("\n", $lineas)) === 0) {
            $this->controlar($contacto, 'FALLA: la pregunta al dueño no llegó a nadie', "Dato que falta: $tema\nRevisar equipo.avisar y storage/equipo.log. El cliente está esperando: contestale vos.");
        }
    }

    /**
     * El dueño ya dio el dato (queda en los datos confirmados): se le contesta al cliente lo que había preguntado.
     * @return string 'enviada' | 'ventana' (pasaron más de 24 h: WhatsApp no deja escribirle) | 'sigue_caida'
     */
    public function contestarConDato(string $contacto, string $preguntaCliente, ?int $ahora = null): string
    {
        $ahora ??= time();
        $this->salidas = 0;
        $this->dichos = [];
        $conv = $this->almacen->conversacion($contacto);
        $ultimo = null;
        foreach (array_reverse($conv['historial']) as $turno) {
            if ($turno['r'] === 'u') {
                $ultimo = $turno;
                break;
            }
        }
        if ($ultimo === null || $ahora - (int) strtotime($ultimo['f']) > 23 * 3600) {
            $this->controlar($contacto, 'El dueño respondió, pero el cliente escribió hace más de 24 h y WhatsApp no deja contestarle', 'Escribile vos. Había preguntado: "' . mb_substr($preguntaCliente, 0, 200) . '"');
            return 'ventana';
        }
        $nota = 'El cliente te había hecho una consulta y le dijiste que la consultabas con el equipo. Ya tenés la respuesta (figura en DATOS CONFIRMADOS POR EL EQUIPO). '
            . 'Contestale ahora lo que preguntó: "' . $preguntaCliente . '". Podés abrir con algo breve como "Ya lo consulté". No uses [[PREGUNTAR]] ni [[DERIVAR]] para esto.';
        $avisos = $this->ponerAlDia($conv, $preguntaCliente, $ahora);
        if ($this->contestar($contacto, $conv, $preguntaCliente, $avisos, $ahora, $nota)) {
            return 'enviada';
        }
        // La IA no andaba: queda como mensaje pendiente y lo retoma bin/reanudar.php (el dato ya está guardado).
        $conv['historial'][] = ['r' => 'u', 't' => $preguntaCliente, 'f' => date('Y-m-d H:i:s', $ahora)];
        $conv['pendiente_desde'] ??= date('Y-m-d H:i:s', $ahora);
        $this->almacen->guardarConversacion($conv);
        return 'sigue_caida';
    }

    /**
     * Lo que escribió o dijo (por audio) en esa tanda de mensajes, como texto; y, si no se pudo entender, qué contestarle.
     * @return array{texto: string, directa: ?string}
     */
    public function entenderMensajes(array $entrantes, string $contacto = ''): array
    {
        return $this->entender($entrantes, $contacto);
    }

    private function ultimoTextoDelCliente(array $conv): string
    {
        foreach (array_reverse($conv['historial']) as $turno) {
            if ($turno['r'] === 'u') {
                return $turno['t'];
            }
        }
        return '';
    }

    /** Primer mensaje del cliente y sin pedir a una persona: un saludo o "quería consultar por alquileres" no es para los dueños. */
    private function esConsultaGeneral(array $conv): bool
    {
        $turnos = array_values(array_filter($conv['historial'], static fn (array $t): bool => $t['r'] === 'u'));
        return count($turnos) <= 1
            && preg_match('/persona|asesor|alguien|llam|hablar|humano|agente|reclamo|queja|duen[oó]/iu', (string) ($turnos[0]['t'] ?? '')) !== 1;
    }

    private function ultimoDelCliente(array $conv): string
    {
        foreach (array_reverse($conv['historial']) as $turno) {
            if ($turno['r'] === 'u') {
                return 'Último mensaje: "' . mb_substr($turno['t'], 0, 200) . '"';
            }
        }
        return '';
    }
}
