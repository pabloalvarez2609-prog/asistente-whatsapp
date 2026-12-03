<?php
declare(strict_types=1);

namespace Asistente;

/**
 * Cuando el asistente no sabe algo le pregunta a los dueños (Asistente::preguntarAlDueno). Acá se recibe lo que
 * contestan: se entiende a qué pregunta responden, el dato queda guardado como confirmado para este cliente y
 * los próximos, y se le contesta solo al cliente que estaba esperando.
 */
final class RespuestasDuenos
{
    /** @param list<string> $numeros Números de los dueños (equipo.avisar). */
    public function __construct(
        private readonly Almacen $almacen,
        private readonly Groq $ia,
        private readonly WhatsApp $whatsapp,
        private readonly Asistente $asistente,
        private readonly Instantanea $datos,
        private readonly array $numeros,
        private readonly ?Equipo $control = null,
        private readonly ?ResumenDueno $resumen = null,
        private readonly string $inmobiliaria = 'la inmobiliaria',
        private readonly ?WebApi $web = null,
        /** Vuelve a leer la web después de un cambio, para que el asistente no ofrezca algo que ya cambió. @var (\Closure(): mixed)|null */
        private readonly ?\Closure $alCambiarLaWeb = null,
    ) {
    }

    public function esDueno(string $contacto): bool
    {
        $mio = self::ultimos($contacto);
        foreach ($this->numeros as $numero) {
            if ($mio !== '' && $mio === self::ultimos((string) $numero)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param list<array{id: string, tipo: string, texto: ?string, media_id: ?string}> $entrantes
     * @return bool true si el mensaje era de un dueño (ya está atendido: respondía un dato o charló con el asistente); false: seguir como cualquier mensaje
     */
    public function atiende(string $contacto, array $entrantes, ?int $ahora = null): bool
    {
        if (!$this->esDueno($contacto)) {
            return false;
        }
        ['texto' => $texto, 'directa' => $directa] = $this->asistente->entenderMensajes($entrantes, $contacto);
        $texto = trim($texto);
        if ($texto === '') {
            if ($directa === null) {
                return false;
            }
            // Un audio que no se entendió (o con dudas) no se usa para guardar datos ni para contestar: se le pide de nuevo.
            $this->hablar($contacto, $directa);
            return true;
        }
        $abiertas = $this->almacen->preguntasAbiertas();
        if ($abiertas === []) {
            return $this->conversar($contacto, $texto, $ahora);
        }
        try {
            $veredicto = $this->clasificar($texto, $abiertas);
        } catch (IaNoDisponible) {
            $this->hablar($contacto, 'Recibido. Se me complicó un momento y no pude guardarlo: mandámelo de nuevo en un rato, por favor.');
            $this->controlar('FALLA: no se pudo procesar la respuesta de un dueño', "Dijo: \"" . mb_substr($texto, 0, 200) . "\"\nLa IA no contestó. Pedile que la mande de nuevo.");
            return true;
        }
        if ($veredicto === null) {
            return $this->conversar($contacto, $texto, $ahora); // no responde a nada pendiente: charla normal con el asistente
        }
        $pregunta = null;
        foreach ($abiertas as $abierta) {
            if ($abierta['id'] === $veredicto['pregunta']) {
                $pregunta = $abierta;
            }
        }
        if ($pregunta === null || $veredicto['dato'] === '') {
            $this->hablar($contacto, "No me quedó claro a cuál de las consultas pendientes responde eso:\n" . $this->listar($abiertas) . "\nMandame el dato mencionando la propiedad o el tema.");
            return true;
        }

        $codigo = $pregunta['codigo'] ?? $veredicto['codigo'];
        $this->almacen->guardarDato($codigo, $pregunta['tema'], $veredicto['dato']);
        $this->almacen->cerrarPregunta($pregunta['id'], 'respondida', $veredicto['dato']);
        $esperando = $this->almacen->clientesEsperando($pregunta['id']);
        $this->hablar($contacto, 'Listo, lo anoté: «' . $veredicto['dato'] . '»' . ($esperando !== [] ? '. Ya se lo paso al cliente.' : '.') . ' Lo voy a usar con los próximos clientes.');
        $this->controlar('Aprendió un dato nuevo', 'Tema: ' . $pregunta['tema'] . ($codigo !== null ? " (propiedad #$codigo)" : ' (general)') . "\nDato: \"" . mb_substr($veredicto['dato'], 0, 300) . "\"\nClientes esperando: " . count($esperando));
        foreach ($esperando as $cliente) {
            $this->asistente->contestarConDato($cliente['contacto'], $cliente['texto'], $ahora);
        }
        return true;
    }

    /**
     * Pregunta abierta que lleva mucho sin respuesta: la tarea horaria (bin/recordar.php) le insiste a los dueños una vez
     * y, pasadas 20 horas, la da por vencida y avisa al de control para que le escriba una persona al cliente.
     * @return array{recordadas: int, vencidas: int}
     */
    public function recordar(Equipo $duenos, int $ahora, int $horasParaRecordar = 3, int $horasParaVencer = 20): array
    {
        $recordadas = $vencidas = 0;
        foreach ($this->almacen->preguntasAbiertas() as $pregunta) {
            $edad = $ahora - $pregunta['creada'];
            if ($edad > $horasParaVencer * 3600) {
                $this->almacen->cerrarPregunta($pregunta['id'], 'vencida');
                $clientes = array_map(static fn (array $c): string => '+' . $c['contacto'], $this->almacen->clientesEsperando($pregunta['id']));
                $this->controlar('Nadie respondió una pregunta al dueño (pasaron más de ' . $horasParaVencer . ' h)', 'Dato que falta: ' . $pregunta['tema'] . "\nClientes esperando: " . implode(', ', $clientes) . "\nEscribiles vos.");
                $vencidas++;
            } elseif ($edad > $horasParaRecordar * 3600 && $pregunta['recordada'] === 0) {
                $this->almacen->recordarPregunta($pregunta['id']);
                $duenos->avisar("⏰ Sigue pendiente un dato que un cliente espera:\n" . $this->describir($pregunta) . "\nRespondeme por acá con el dato.");
                $recordadas++;
            }
        }
        return ['recordadas' => $recordadas, 'vencidas' => $vencidas];
    }

    // ------------------------------------------------------------------ chat con el dueño

    /** Charla con un dueño: le cuenta los pendientes y los números, y puede marcar consultas como atendidas o aprender un dato. */
    private function conversar(string $contacto, string $texto, ?int $ahora): bool
    {
        $ahora ??= time();
        $conv = $this->almacen->conversacion($contacto);
        // ¿Había un cambio en la web esperando el "sí"? Se hace solo con la confirmación; cualquier otra cosa lo deja sin efecto.
        $pendiente = $this->almacen->cambioPendiente($contacto, $ahora);
        if ($pendiente !== null) {
            $this->almacen->borrarCambioPendiente($contacto);
            if (self::esSi($texto)) {
                $this->hablar($contacto, $this->ejecutarCambio($contacto, $pendiente, $ahora));
                return true;
            }
            if (self::esNo($texto)) {
                $this->hablar($contacto, 'Dale, no hice ningún cambio.');
                return true;
            }
        }
        $conv['historial'][] = ['r' => 'u', 't' => $texto, 'f' => date('Y-m-d H:i:s', $ahora)];
        $mensajes = [['role' => 'system', 'content' => $this->instrucciones($ahora)]];
        foreach (array_slice($conv['historial'], -10) as $turno) {
            if ($turno['t'] !== '') {
                $mensajes[] = ['role' => $turno['r'] === 'u' ? 'user' : 'assistant', 'content' => $turno['t']];
            }
        }
        try {
            $respuesta = $this->ia->responder($mensajes, 500);
        } catch (IaNoDisponible) {
            $this->hablar($contacto, 'Se me complicó un momento. Escribime de nuevo en un rato, por favor.');
            $this->controlar('FALLA: la IA no pudo contestarle a un dueño', 'Escribió: "' . mb_substr($texto, 0, 200) . '"');
            return true;
        }
        $acciones = [];
        $limpio = preg_replace_callback('/\[\[\s*(ATENDIDA|DATO|CAMBIAR|DESHACER)\s*(?::\s*([^\]]*?))?\s*\]\]/iu', static function (array $m) use (&$acciones): string {
            $acciones[] = [strtoupper($m[1]), trim($m[2] ?? '')];
            return '';
        }, $respuesta) ?? $respuesta;
        $limpio = Asistente::voseo(trim(preg_replace(['/\[\[[^\]]*\]\]/u', '/\n{3,}/', '/\*\*/'], ['', "\n\n", '*'], $limpio) ?? $limpio));
        $anotados = [];
        $confirmar = null;
        foreach ($acciones as [$tipo, $argumento]) {
            if ($tipo === 'CAMBIAR') {
                $confirmar ??= $this->prepararCambio($contacto, $argumento, $ahora);
            } elseif ($tipo === 'DESHACER') {
                $confirmar ??= $this->prepararDeshacer($contacto, $ahora);
            } elseif ($tipo === 'ATENDIDA') {
                $this->almacen->marcarAtendida(strtolower($argumento) === 'todas' ? null : (int) ltrim($argumento, '# '));
            } else {
                [$codigo, $tema, $dato] = array_pad(array_map('trim', explode('|', $argumento, 3)), 3, '');
                $codigo = ctype_digit(ltrim($codigo, '# ')) && $this->datos->propiedad((int) ltrim($codigo, '# ')) !== null ? (int) ltrim($codigo, '# ') : null;
                if ($dato !== '') {
                    $this->almacen->guardarDato($codigo, $tema !== '' ? $tema : $dato, $dato);
                    $this->controlar('Un dueño le enseñó un dato', ($codigo !== null ? "Propiedad #$codigo" : 'General') . ': ' . mb_substr($dato, 0, 300));
                    $anotados[] = $dato;
                }
            }
        }
        if ($anotados !== [] && ($limpio === '' || str_ends_with($limpio, ':'))) {
            // La IA a veces deja la frase en "anoté el dato:" y el dato va en la etiqueta: se completa para que el dueño vea qué quedó.
            $limpio = ($limpio === '' ? 'Anotado' : rtrim($limpio, ': ')) . ': «' . implode('» «', $anotados) . '»';
        }
        if ($confirmar !== null) {
            // Un cambio en la web: lo que se le dice al dueño lo arma el sistema (no la IA) y siempre pide confirmación.
            if ($confirmar['botones']) {
                $this->botones($contacto, $confirmar['texto']);
            } else {
                $this->hablar($contacto, $confirmar['texto']);
            }
            $conv['historial'][] = ['r' => 'a', 't' => $confirmar['texto'], 'f' => date('Y-m-d H:i:s', $ahora)];
            $conv['historial'] = array_slice($conv['historial'], -20);
            $this->almacen->guardarConversacion($conv);
            return true;
        }
        if (self::afirmaCambiosEnLaWeb($limpio)) {
            // Dice que cambió algo, pero no pidió el cambio con la etiqueta: no pasó nada. Se corrige antes de que el dueño lo crea.
            $limpio = $anotados !== []
                ? 'Anotado: «' . implode('» «', $anotados) . '». Ojo: en la web todavía no cambié nada.'
                : 'Eso todavía no lo hice. Si querés cambiar el estado, el precio, las expensas, si está destacada o la descripción de una propiedad, decime cuál y cómo, y te pido que lo confirmes con un botón. Otros cambios se hacen desde el panel de la web, en Propiedades.';
        }
        $this->hablar($contacto, mb_substr($limpio !== '' ? $limpio : 'Listo.', 0, 1500));
        $conv['historial'][] = ['r' => 'a', 't' => $limpio, 'f' => date('Y-m-d H:i:s', $ahora)];
        $conv['historial'] = array_slice($conv['historial'], -20);
        $this->almacen->guardarConversacion($conv);
        return true;
    }

    // ------------------------------------------------------------------ cambios en la web (con confirmación)

    private const ESTADOS = ['disponible' => 'disponible', 'reservado' => 'reservado', 'alquilado' => 'alquilado', 'vendido' => 'vendido', 'pausado' => 'pausado (se oculta de la web)'];

    public static function esSi(string $texto): bool
    {
        return preg_match('/^\s*(?:s[ií]|dale|ok(?:ey)?|confirmo|confirmado|hacelo|adelante|de una)(?:[\s,.!]+(?:hacelo|dale|confirmo|por favor|gracias))*[\s.!]*$/iu', trim($texto)) === 1;
    }

    public static function esNo(string $texto): bool
    {
        return preg_match('/^\s*(?:no|cancel\w*|mejor no|dejalo|olvidalo)(?:[\s,.!]+(?:cancelar|gracias|dejalo|por favor))*[\s.!]*$/iu', trim($texto)) === 1;
    }

    private function botones(string $contacto, string $texto): void
    {
        $this->whatsapp->enviarBotones($contacto, Asistente::sinCodigos($texto), [['id' => 'cambio_si', 'titulo' => 'Sí, hacelo'], ['id' => 'cambio_no', 'titulo' => 'No, cancelar']]);
    }

    private static function dinero(float $monto, string $moneda): string
    {
        return ($moneda === 'USD' ? 'U$S ' : '$ ') . number_format($monto, 0, ',', '.');
    }

    /** @return array{texto: string, botones: bool} lo que se le dice al dueño (pidiendo confirmación, o por qué no se puede) */
    private function prepararCambio(string $contacto, string $argumento, int $ahora): array
    {
        if ($this->web === null || !$this->web->configurada()) {
            return ['texto' => 'Todavía no puedo hacer cambios en la web desde acá. Hacelo desde el panel (Propiedades) y, si querés, te anoto el dato para avisarles a los clientes.', 'botones' => false];
        }
        [$tipo, $codigo, $valor, $extra] = array_pad(array_map('trim', explode('|', $argumento, 4)), 4, '');
        $tipo = strtolower($tipo);
        $codigo = ltrim($codigo, '# ');
        if (!ctype_digit($codigo) || $this->datos->propiedad((int) $codigo) === null) {
            return ['texto' => 'No ubiqué cuál es la propiedad. Decime la calle y el barrio y lo vemos.', 'botones' => false];
        }
        $codigo = (int) $codigo;
        $fila = $this->datos->propiedad($codigo) ?? [];
        $nombre = '*' . $this->datos->descripcion($codigo) . '*';
        $datos = ['tipo' => $tipo, 'codigo' => $codigo, 'valor' => $valor, 'descripcion' => $this->datos->descripcion($codigo)];
        switch ($tipo) {
            case 'estado':
                $valor = strtolower($valor);
                if (!isset(self::ESTADOS[$valor])) {
                    return ['texto' => 'No entendí a qué estado pasarla (disponible, reservado, alquilado, vendido o pausado).', 'botones' => false];
                }
                $datos['valor'] = $valor;
                $texto = "¿Confirmás que pase $nombre a *" . self::ESTADOS[$valor] . '*?';
                break;
            case 'precio':
            case 'expensas':
                $monto = (float) str_replace(['.', ','], ['', '.'], preg_replace('/[^\d.,]/', '', $valor) ?? '');
                if ($monto <= 0 && !($tipo === 'expensas' && $monto === 0.0 && preg_match('/\d/', $valor) === 1)) {
                    return ['texto' => 'No entendí el monto. Decime el número, por ejemplo 650000.', 'botones' => false];
                }
                $moneda = strtoupper($extra) === 'USD' || preg_match('/u\$s|usd|d[oó]lar/iu', $valor . ' ' . $extra) === 1 ? 'USD' : (strtoupper($extra) === 'ARS' ? 'ARS' : (string) ($fila['moneda'] ?? 'ARS'));
                $datos['valor'] = $monto;
                $datos['moneda'] = $moneda;
                $hoy = isset($fila[$tipo]) && $fila[$tipo] !== null && (float) $fila[$tipo] > 0 ? ' (hoy: ' . self::dinero((float) $fila[$tipo], (string) ($fila['moneda'] ?? $moneda)) . ')' : '';
                $texto = '¿Confirmás cambiar ' . ($tipo === 'precio' ? 'el precio' : 'las expensas') . " de $nombre a *" . self::dinero($monto, $moneda) . "*$hoy?";
                break;
            case 'destacada':
                $si = preg_match('/^(?:1|s[ií]|true|destacar|destacada)$/iu', $valor) === 1;
                $datos['valor'] = $si ? 1 : 0;
                $texto = '¿Confirmás ' . ($si ? 'destacar' : 'dejar de destacar') . " $nombre en la web?";
                break;
            case 'descripcion':
                $valor = trim(mb_substr($valor . ($extra !== '' ? '|' . $extra : ''), 0, 3000));
                if ($valor === '') {
                    return ['texto' => 'No me dijiste cuál es la descripción nueva. Escribila y la cargo.', 'botones' => false];
                }
                $datos['valor'] = $valor;
                $texto = "¿Confirmás reemplazar la descripción de $nombre por esta?\n\n«" . mb_substr($valor, 0, 600) . '»';
                break;
            default:
                return ['texto' => 'Eso no lo puedo cambiar desde acá. Desde el WhatsApp puedo cambiar el estado, el precio, las expensas, si está destacada y la descripción; lo demás, desde el panel de la web.', 'botones' => false];
        }
        $this->almacen->guardarCambioPendiente($contacto, $datos, $ahora);
        return ['texto' => $texto, 'botones' => true];
    }

    /** @return array{texto: string, botones: bool} */
    private function prepararDeshacer(string $contacto, int $ahora): array
    {
        $ultimo = $this->almacen->ultimoCambioWeb($contacto);
        if ($ultimo === null || !isset($ultimo['datos']['antes'])) {
            return ['texto' => 'No tengo ningún cambio tuyo reciente que se pueda deshacer.', 'botones' => false];
        }
        $c = $ultimo['datos'];
        $inverso = ['tipo' => $c['tipo'], 'codigo' => $c['codigo'], 'valor' => $c['antes'], 'moneda' => $c['moneda_antes'] ?? null, 'descripcion' => $c['descripcion'] ?? ''];
        $this->almacen->guardarCambioPendiente($contacto, ['tipo' => 'deshacer', 'id' => $ultimo['id'], 'inverso' => $inverso, 'descripcion' => $c['descripcion'] ?? ''], $ahora);
        return ['texto' => '¿Confirmás que deshaga el último cambio (' . $c['tipo'] . ' de *' . ($c['descripcion'] ?? 'la propiedad') . '*) y lo vuelva a como estaba?', 'botones' => true];
    }

    /** @param array<string, mixed> $c @return string lo que se le cuenta al dueño */
    private function ejecutarCambio(string $contacto, array $c, int $ahora): string
    {
        $deshacer = ($c['tipo'] ?? '') === 'deshacer';
        $a = $deshacer ? $c['inverso'] : $c;
        if ($this->web === null || !$this->web->configurada()) {
            return 'No pude hacer el cambio: el acceso a la web no está configurado. Hacelo desde el panel.';
        }
        $quien = trim((string) ($this->almacen->conversacion($contacto)['nombre'] ?? '')) ?: 'un administrador';
        $quien .= ' (…' . substr($contacto, -4) . ')';
        [$accion, $cuerpo] = match ($a['tipo']) {
            'estado'   => ['estado', ['codigo' => $a['codigo'], 'nuevo' => $a['valor']]],
            'precio'   => ['precio', ['codigo' => $a['codigo'], 'precio' => $a['valor'], 'moneda' => $a['moneda'] ?? null]],
            default    => ['campo', ['codigo' => $a['codigo'], 'campo' => $a['tipo'], 'valor' => $a['valor']]],
        };
        $r = $this->web->pedir($accion, $cuerpo + ['quien' => $quien]);
        if ($r['status'] !== 200) {
            $this->controlar('Un cambio en la web pedido por WhatsApp NO se hizo', "Pidió: {$a['tipo']} de la propiedad #{$a['codigo']}\nMotivo: " . ($r['datos']['mensaje'] ?? ('estado ' . $r['status'])));
            return $r['status'] === 0 || $r['status'] === 503
                ? 'No pude conectarme con la web y el cambio no se hizo. Probá de nuevo en un rato o hacelo desde el panel.'
                : 'No hice el cambio: ' . ($r['datos']['mensaje'] ?? 'la web lo rechazó') . ' Si hace falta, hacelo desde el panel.';
        }
        $d = $r['datos'];
        $nombre = '*' . ($a['descripcion'] ?? 'la propiedad') . '*';
        if ($deshacer) {
            $this->almacen->marcarCambioDeshecho((int) $c['id']);
        } else {
            $antes = match ($a['tipo']) {
                'estado' => $d['anterior'] ?? null,
                'precio' => $d['anterior']['precio'] ?? null,
                default  => $d['anterior'] ?? null,
            };
            $this->almacen->registrarCambioWeb($contacto, ['tipo' => $a['tipo'], 'codigo' => $a['codigo'], 'antes' => $antes, 'moneda_antes' => $d['anterior']['moneda'] ?? null, 'descripcion' => $a['descripcion'] ?? ''], $ahora);
        }
        $this->controlar($deshacer ? 'Se deshizo un cambio en la web (pedido por WhatsApp)' : 'Cambio en la web pedido por WhatsApp', "$quien: {$a['tipo']} de la propiedad #{$a['codigo']}" . ($deshacer ? ' (deshacer)' : ''));
        if ($this->alCambiarLaWeb !== null) {
            try {
                ($this->alCambiarLaWeb)();
            } catch (\Throwable $error) {
                Util::registrar('errores', 'no se pudo releer la web después de un cambio: ' . $error->getMessage());
            }
        }
        $hecho = match ($a['tipo']) {
            'estado'      => "Listo: $nombre quedó como *" . self::ESTADOS[(string) $a['valor']] . '* en la web.',
            'precio'      => "Listo: el precio de $nombre ahora es *" . self::dinero((float) $a['valor'], (string) ($a['moneda'] ?? 'ARS')) . '* en la web.',
            'expensas'    => "Listo: las expensas de $nombre ahora son *" . self::dinero((float) $a['valor'], (string) ($a['moneda'] ?? 'ARS')) . '* en la web.',
            'destacada'   => "Listo: $nombre " . ((int) $a['valor'] === 1 ? 'quedó destacada' : 'ya no está destacada') . ' en la web.',
            default       => "Listo: cargué la descripción nueva de $nombre en la web.",
        };
        return $hecho . ($deshacer ? ' (Quedó como estaba antes.)' : ' Si te equivocaste, decime "deshacé" y lo vuelvo atrás.');
    }

    /** ¿La respuesta dice que se cambió algo en la web o en el panel (estado, precio, publicación…)? Si no pidió el cambio con la etiqueta, no pasó. */
    public static function afirmaCambiosEnLaWeb(string $texto): bool
    {
        return preg_match('/\b(?:actualic|actualiz|marqu|marc|cambi|modific|edit|public|di de baja|dej[eé] como)\w*[^.\n]{0,70}\b(?:panel|estado|reservad|alquilad|vendid|disponible|precio|web|publicaci)/iu', $texto) === 1;
    }

    /** Todo lo que se le escribe a un dueño: sin códigos de propiedad ("#257"), como al resto de las personas. */
    private function hablar(string $contacto, string $texto): void
    {
        $this->whatsapp->enviarTexto($contacto, Asistente::sinCodigos($texto));
    }

    private function instrucciones(int $ahora): string
    {
        $resumen = $this->resumen;
        return "Sos el asistente de $this->inmobiliaria y ahora estás chateando por WhatsApp con uno de los dueños (no es un cliente). Es un chat interno: respondé corto y directo, en español rioplatense con voseo, como un colaborador de confianza. Para dar varios datos podés usar líneas con guiones; nada de títulos ni markdown.\n"
            . "Nunca escribas el signo # ni el número de código de una propiedad (los códigos son solo para las etiquetas): nombrá cada propiedad por su calle, altura y barrio. Usá solo la información de abajo. Si te piden algo que no figura, decilo y no lo inventes. Los números y las consultas son reales: copialos tal cual, sin redondear.\n\n"
            . 'AHORA: ' . date('d/m/Y H:i', $ahora) . " (hora de Argentina).\n\n"
            . "CONSULTAS PENDIENTES (sin marcar como atendidas):\n" . ($resumen?->pendientes($ahora) ?? 'Sin datos.') . "\n\n"
            . "DATOS QUE LE PREGUNTASTE A LOS DUEÑOS Y SIGUEN SIN RESPUESTA:\n" . ($resumen?->preguntasAbiertas() ?? 'Sin datos.') . "\n\n"
            . "NÚMEROS:\n" . ($resumen?->numeros($ahora) ?? 'Sin datos.') . "\n\n"
            . $this->datos->inventario() . "\n\n"
            . "ACCIONES (etiquetas al final del mensaje, cada una en su línea; el dueño no las ve):\n"
            . "[[ATENDIDA:id]] cuando el dueño dice que ya atendió o resolvió una consulta (id es el número que figura con #; o [[ATENDIDA:todas]] si dice que atendió todas). Confirmale cuáles marcaste.\n"
            . "[[DATO:codigo|tema|dato]] cuando el dueño te cuenta algo para que uses con los clientes (por ejemplo \"la 126 acepta mascotas\"): codigo es la propiedad o vacío si es general, tema es corto (\"si acepta mascotas\") y dato es la frase completa y clara. Confirmale con una frase completa lo que anotaste (no la dejes terminada en dos puntos).\n"
            . "\nLO QUE PODÉS Y NO PODÉS HACER\n"
            . "- Podés: contar las consultas pendientes y los números, marcar consultas como atendidas ([[ATENDIDA]]), anotar datos para usar con los clientes ([[DATO]]) y contar qué propiedades hay según la información de arriba.\n"
            . "- Podés pedir estos cambios en la web, y solo estos, con etiquetas al final del mensaje: [[CAMBIAR:estado|codigo|nuevo]] (nuevo: disponible, reservado, alquilado, vendido o pausado), [[CAMBIAR:precio|codigo|monto|moneda]] (monto solo con números; moneda ARS o USD), [[CAMBIAR:expensas|codigo|monto|moneda]], [[CAMBIAR:destacada|codigo|si o no]] y [[CAMBIAR:descripcion|codigo|texto nuevo]]. Y [[DESHACER]] si pide deshacer el último cambio. El sistema le pide la confirmación con botones y lo hace recién cuando el dueño toca \"Sí\": vos NO digas que ya está hecho ni pidas la confirmación por tu cuenta, escribí una frase corta (\"Dale, confirmame.\"). Si no estás seguro de cuál propiedad es, preguntale antes la calle y el barrio.\n"
            . "- NO podés hacer ningún otro cambio en la web (fotos, publicar o dar de baja, textos que no sean la descripción, usuarios), ni agendar visitas, ni escribirles a los clientes por tu cuenta. Nunca digas que lo hiciste: sería mentira. Para eso, que lo haga el dueño desde el panel de la web, en Propiedades.\n"
            . "- Solo contás como hecho lo que el sistema confirma con su propio mensaje (\"Listo: …\").\n"
            . "\nCÓMO RESPONDÉS\n"
            . "- Contestá solo lo que te preguntó, como en una charla normal. Si te saluda o charla (\"hola\", \"buenas tardes\", \"¿cómo estás?\", \"gracias\"), contestá igual de simple en una frase corta (\"¡Hola! Todo bien, ¿y vos? Decime qué necesitás.\") y nada más: no cuentes pendientes, números ni propiedades si no los pidió.\n"
            . "- Solo cuando pregunte por las consultas pendientes, los números o las propiedades, se lo contás, y solo lo que pidió. Si pregunta por propiedades, no vuelques el listado completo: mencioná hasta 3 y ofrecé más.\n"
            . '- Nunca copies las líneas del inventario tal cual (con barras y puntos): decilo con tus palabras.';
    }

    // ------------------------------------------------------------------

    /**
     * Le pide a la IA que entienda a qué pregunta responde el dueño y cuál es el dato.
     * @param list<array{id: int, codigo: ?int, tema: string}> $abiertas
     * @return array{pregunta: ?int, dato: string, codigo: ?int}|null null si el mensaje no responde a nada pendiente
     * @throws IaNoDisponible
     */
    private function clasificar(string $texto, array $abiertas): ?array
    {
        $sistema = "Sos un clasificador. Una inmobiliaria le hizo estas preguntas a su dueño:\n" . $this->listar($abiertas)
            . "\n\nEl dueño acaba de escribir un mensaje. Decidí si responde a alguna de las preguntas. Contestá SOLO un JSON, sin texto antes ni después, con esta forma:\n"
            . '{"responde": true|false, "pregunta": <id de la pregunta que responde, o null si no se sabe cuál>, "dato": "<el dato, en una frase clara y breve, en tercera persona, sin \"me dijeron\" ni saludos>", "codigo": <número de la propiedad si el dato es de una propiedad puntual, o null>}'
            . "\nSi el mensaje no responde a ninguna pregunta (un saludo, un agradecimiento, otra consulta), poné \"responde\": false. Si hay una sola pregunta abierta y el mensaje es una respuesta posible, es esa.";
        $respuesta = $this->ia->responder([['role' => 'system', 'content' => $sistema], ['role' => 'user', 'content' => $texto]], 300);
        if (preg_match('/\{.*\}/su', $respuesta, $m) !== 1) {
            return null;
        }
        $json = json_decode($m[0], true);
        if (!is_array($json) || empty($json['responde'])) {
            return null;
        }
        $pregunta = isset($json['pregunta']) && is_numeric($json['pregunta']) ? (int) $json['pregunta'] : null;
        if ($pregunta === null && count($abiertas) === 1) {
            $pregunta = $abiertas[0]['id'];
        }
        $codigo = isset($json['codigo']) && is_numeric($json['codigo']) && $this->datos->propiedad((int) $json['codigo']) !== null ? (int) $json['codigo'] : null;
        return ['pregunta' => $pregunta, 'dato' => trim((string) ($json['dato'] ?? '')), 'codigo' => $codigo];
    }

    /** @param list<array{id: int, codigo: ?int, tema: string}> $abiertas */
    private function listar(array $abiertas): string
    {
        return implode("\n", array_map(fn (array $p): string => $this->describir($p), $abiertas));
    }

    /** @param array{id: int, codigo: ?int, tema: string} $pregunta */
    private function describir(array $pregunta): string
    {
        $propiedad = $pregunta['codigo'] !== null ? 'propiedad #' . $pregunta['codigo'] . ' ' . ($this->datos->propiedad($pregunta['codigo'])['titulo'] ?? '') : 'consulta general';
        return '- ' . $pregunta['id'] . ') ' . $propiedad . ': ' . $pregunta['tema'];
    }

    private function controlar(string $titulo, string $detalle): void
    {
        $this->control?->avisar("🔧 CONTROL: $titulo\n$detalle");
    }

    /** Los últimos 10 dígitos: 5493420000001 y 543420000001 son la misma persona. */
    private static function ultimos(string $numero): string
    {
        return substr(Util::soloDigitos($numero), -10);
    }
}
