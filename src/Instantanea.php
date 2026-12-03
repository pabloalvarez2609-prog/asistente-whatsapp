<?php
declare(strict_types=1);

namespace Asistente;

use RuntimeException;

/**
 * Lo que el asistente sabe de la inmobiliaria: la copia que dejó la última lectura de la web
 * (catalogo.json). No consulta la base de la web: se lee del archivo, así que contestar un
 * mensaje no le cuesta nada a la web ni depende de que esté prendida.
 *
 * No hay propiedades, zonas, tipos ni horarios escritos en el código: todo sale de la copia.
 */
final class Instantanea
{
    /** Columnas de una propiedad que no se le pasan tal cual a la IA (internas o con tratamiento propio). */
    private const OCULTAS = [
        'id_propiedad', 'codigo', 'slug', 'titulo', 'operacion', 'estado', 'id_tipo', 'id_zona',
        'tipo', 'zona', 'es_comercial', 'portada', 'moneda', 'precio', 'mostrar_direccion',
        'latitud', 'longitud', 'destacada', 'creado_por', 'fecha_alta', 'fecha_modificacion',
        'eliminado_en', 'fecha_cierre', 'fotos', 'url',
    ];

    private const ETIQUETAS = [
        'direccion'        => 'Dirección',
        'expensas'         => 'Expensas',
        'expensas_detalle' => 'Expensas (detalle)',
        'requisitos'       => 'Requisitos',
        'disponible_desde' => 'Disponible desde',
        'amoblado'         => 'Amoblado',
        'dormitorios'      => 'Dormitorios',
        'banos'            => 'Baños',
        'cocheras'         => 'Cocheras',
        'sup_cubierta'     => 'Superficie cubierta (m²)',
        'sup_terreno'      => 'Superficie del terreno (m²)',
        'frente_m'         => 'Frente (m)',
        'fondo_m'          => 'Fondo (m)',
        'regimen'          => 'Régimen',
        'planta'           => 'Planta',
        'ubicacion_unidad' => 'Ubicación en el edificio',
        'caracteristicas'  => 'Características',
        'servicios'        => 'Servicios',
        'referencias'      => 'Referencias cercanas',
        'descripcion'      => 'Descripción',
        'instagram_url'    => 'Publicación en Instagram',
    ];

    private const ESTADOS = [
        'disponible' => 'disponible',
        'reservado'  => 'RESERVADA (hay un acuerdo en curso)',
        'alquilado'  => 'YA ALQUILADA (no está disponible)',
        'vendido'    => 'YA VENDIDA (no está disponible)',
        'pausado'    => 'pausada (no está publicada)',
    ];

    /** Datos del negocio que no le sirven a un cliente. */
    private const CONFIG_OCULTA = ['ga_measurement_id', 'foto_local', 'eslogan', 'eslogan_bajada', 'whatsapp_numero', 'oficina_coordenadas'];

    private const ETIQUETAS_CONFIG = [
        'direccion'        => 'Dirección de la oficina',
        'horario'          => 'Horario de atención',
        'telefono_fijo'    => 'Teléfono de la oficina',
        'whatsapp_visible' => 'WhatsApp',
        'email'            => 'Email',
        'matricula'        => 'Matrículas',
        'instagram_url'    => 'Instagram',
    ];

    /** @param array<string, mixed> $ajustes Ver config/ajustes.php. */
    public function __construct(private readonly array $datos, private readonly array $ajustes = [])
    {
    }

    public static function desdeArchivo(string $ruta, array $ajustes = []): self
    {
        if (!is_file($ruta)) {
            throw new RuntimeException('Todavía no hay una lectura de la web. Correr: php bin/sincronizar.php');
        }
        $datos = json_decode((string) file_get_contents($ruta), true);
        if (!is_array($datos) || !isset($datos['propiedades'], $datos['negocio'])) {
            throw new RuntimeException('catalogo.json está dañado. Correr: php bin/sincronizar.php');
        }
        return new self($datos, $ajustes);
    }

    // ------------------------------------------------------------------ la copia

    public function generado(): string
    {
        return (string) ($this->datos['generado'] ?? '');
    }

    public function huella(): string
    {
        return (string) ($this->datos['huella'] ?? '');
    }

    /** "hoy a las 13:00", "ayer a las 19:00" o "el 27/10 a las 19:00". */
    public function haceCuanto(?int $ahora = null): string
    {
        $t = strtotime($this->generado());
        if ($t === false) {
            return 'en la última lectura';
        }
        $ahora ??= time();
        $dia = date('Y-m-d', $ahora) === date('Y-m-d', $t)
            ? 'hoy'
            : (date('Y-m-d', $ahora - 86400) === date('Y-m-d', $t) ? 'ayer' : 'el ' . date('d/m', $t));
        return $dia . ' a las ' . date('H:i', $t);
    }

    // ------------------------------------------------------------------ formatos

    private static function dato(array $fila, string $columna): mixed
    {
        $valor = $fila[$columna] ?? null;
        return $valor === '' ? null : $valor;
    }

    private static function precioTexto(array $fila): string
    {
        $monto = self::dato($fila, 'precio');
        if ($monto === null || (float) $monto <= 0 || self::dato($fila, 'moneda') === null) {
            return 'Consultar precio';
        }
        return ($fila['moneda'] === 'USD' ? 'U$S' : '$') . ' ' . Util::numero((float) $monto)
            . ($fila['operacion'] === 'alquiler' ? '/mes' : '');
    }

    private static function direccionVisible(array $fila): ?string
    {
        return (bool) (int) ($fila['mostrar_direccion'] ?? 0) ? self::dato($fila, 'direccion') : null;
    }

    private static function ubicacionTexto(array $fila): string
    {
        return implode(' · ', array_filter([self::dato($fila, 'zona'), self::direccionVisible($fila)]));
    }

    /** @return list<string> */
    private static function rasgos(array $fila): array
    {
        $rasgos = [];
        $dormitorios = self::dato($fila, 'dormitorios');
        if ($dormitorios !== null && (int) $dormitorios > 0) {
            $rasgos[] = $dormitorios . ' dorm.';
        } elseif ($dormitorios !== null && ($fila['tipo'] ?? '') === 'Departamento') {
            $rasgos[] = 'Monoambiente';
        }
        $banos = self::dato($fila, 'banos');
        if ($banos !== null && (int) $banos > 0) {
            $rasgos[] = $banos . ((int) $banos === 1 ? ' baño' : ' baños');
        }
        $superficie = self::dato($fila, 'sup_cubierta') ?? self::dato($fila, 'sup_terreno');
        if ($superficie !== null && (float) $superficie > 0) {
            $rasgos[] = Util::numero((float) $superficie) . ' m²';
        }
        if ((int) ($fila['cocheras'] ?? 0) > 0) {
            $rasgos[] = (int) $fila['cocheras'] === 1 ? 'Cochera' : $fila['cocheras'] . ' cocheras';
        }
        return $rasgos;
    }

    private static function legible(string $columna, mixed $valor): string
    {
        return match (true) {
            $columna === 'amoblado'          => (bool) (int) $valor ? 'sí' : 'no',
            $columna === 'disponible_desde'  => date('d/m/Y', (int) strtotime((string) $valor)),
            $columna === 'caracteristicas'   => implode(' · ', array_filter(array_map('trim', preg_split('/\R/', (string) $valor)))),
            is_numeric($valor) && str_contains((string) $valor, '.') => rtrim(rtrim((string) $valor, '0'), '.'),
            default                          => trim((string) $valor),
        };
    }

    // ------------------------------------------------------------------ negocio

    /** @return array<string, string> Indicaciones editables (ajustes.php): solo las confirmadas. */
    public function reglas(): array
    {
        $salida = [];
        foreach ($this->ajustes['reglas'] ?? [] as $regla) {
            if (!empty($regla['confirmada']) && trim((string) ($regla['texto'] ?? '')) !== '') {
                $salida[(string) $regla['id']] = trim((string) $regla['texto']);
            }
        }
        return $salida;
    }

    /** Datos de la oficina, servicios y preguntas frecuentes, tal como están en la web. */
    public function negocio(): string
    {
        $negocio = $this->datos['negocio'];
        $partes = [];
        $datos = [];
        foreach ($negocio['config'] as $clave => $dato) {
            if (in_array($clave, self::CONFIG_OCULTA, true) || str_starts_with($clave, 'modulo_') || str_starts_with($clave, 'bot_')
                || trim((string) $dato['valor']) === '') {
                continue;
            }
            $datos[] = '- ' . (self::ETIQUETAS_CONFIG[$clave] ?? $dato['descripcion']) . ': ' . trim((string) $dato['valor']);
        }
        if ($datos) {
            $partes[] = "DATOS DE LA INMOBILIARIA:\n" . implode("\n", $datos);
        }
        if ($negocio['servicios']) {
            $partes[] = "SERVICIOS:\n" . implode("\n", array_map(static fn (array $s): string => "- {$s['titulo']}: {$s['descripcion']}", $negocio['servicios']));
        }
        if ($negocio['faq']) {
            $partes[] = "PREGUNTAS FRECUENTES (respuestas oficiales):\n" . implode("\n", array_map(static fn (array $f): string => "- {$f['pregunta']} {$f['respuesta']}", $negocio['faq']));
        }
        return implode("\n\n", $partes);
    }

    // ------------------------------------------------------------------ inventario

    public function propiedad(int $codigo): ?array
    {
        return $this->datos['propiedades'][$codigo] ?? null;
    }

    /** @return list<array<string, mixed>> Disponibles y reservadas. */
    private function publicadas(): array
    {
        return array_values(array_filter($this->datos['propiedades'], static fn (array $p): bool => in_array($p['estado'], ['disponible', 'reservado'], true)));
    }

    /** @return list<array<string, mixed>> Todas las propiedades de la copia (publicadas, cerradas hace poco y pausadas). */
    public function propiedades(): array
    {
        return $this->datos['propiedades'];
    }

    /** @return list<array<string, mixed>> Alquiladas o vendidas hace poco, la más reciente primero. */
    private function cerradas(): array
    {
        $cerradas = array_values(array_filter($this->datos['propiedades'], static fn (array $p): bool => in_array($p['estado'], ['alquilado', 'vendido'], true)));
        usort($cerradas, static fn (array $a, array $b): int => strcmp((string) $b['fecha_cierre'], (string) $a['fecha_cierre']));
        return $cerradas;
    }

    public function cantidadPublicadas(): int
    {
        return count($this->publicadas());
    }

    /** Cómo nombrar una propiedad ante una persona, sin su código: "Departamento en Centro · Crespo 3200". */
    public function descripcion(int $codigo): string
    {
        $fila = $this->propiedad($codigo);
        if ($fila === null) {
            return 'esa propiedad';
        }
        $lugar = self::ubicacionTexto($fila) ?: (string) ($fila['direccion'] ?? '');
        $nombre = trim((string) ($fila['tipo'] ?? '')) !== '' ? (string) $fila['tipo'] . ($lugar !== '' ? ' en ' . $lugar : '') : (string) ($fila['titulo'] ?? 'esa propiedad');
        return trim($nombre) !== '' ? $nombre : 'esa propiedad';
    }

    /** Una línea por propiedad: alcanza para recomendar y comparar sin gastar muchos tokens. */
    public function lineaInventario(array $fila): string
    {
        $partes = [
            '#' . $fila['codigo'],
            ucfirst((string) $fila['operacion']) . ' · ' . $fila['tipo'],
            self::ubicacionTexto($fila) ?: 'sin ubicación cargada',
            self::precioTexto($fila),
        ];
        if ($rasgos = self::rasgos($fila)) {
            $partes[] = implode(', ', $rasgos);
        }
        if (($fila['operacion'] ?? '') === 'alquiler' && array_key_exists('amoblado', $fila) && $fila['amoblado'] !== null) {
            $partes[] = (bool) (int) $fila['amoblado'] ? 'amoblado' : 'sin amoblar'; // se pregunta seguido: que no haga falta abrir la ficha
        }
        if ($fila['estado'] !== 'disponible') {
            $partes[] = strtoupper(explode(' (', self::ESTADOS[$fila['estado']])[0]);
        }
        foreach (['requisitos' => 'requisitos', 'expensas_detalle' => 'expensas', 'ubicacion_unidad' => 'unidad al'] as $columna => $rotulo) {
            if (($valor = self::dato($fila, $columna)) !== null) {
                $partes[] = $rotulo . ($columna === 'ubicacion_unidad' ? ' ' : ': ') . $valor;
            }
        }
        if (self::dato($fila, 'disponible_desde') !== null) {
            $partes[] = 'disponible desde ' . date('d/m/Y', (int) strtotime((string) $fila['disponible_desde']));
        }
        if ($cerca = $this->cercanos($fila, 1200, 2)) {
            $partes[] = 'cerca de ' . implode(' y ', $cerca);
        }
        return '- ' . implode(' | ', $partes);
    }

    /** Inventario completo para el prompt: publicadas y, aparte, las cerradas hace poco. */
    public function inventario(): string
    {
        // Separadas por operación para que la IA no mezcle un alquiler cuando piden comprar (ni al revés).
        $porOperacion = [];
        foreach ($this->publicadas() as $fila) {
            $porOperacion[(string) $fila['operacion']][] = $this->lineaInventario($fila);
        }
        // Nada de "según la web" ni la hora de la lectura: la IA lo repetiría tal cual y sonaría a sistema.
        $bloques = [];
        foreach ($porOperacion as $operacion => $lineas) {
            $bloques[] = 'EN ' . strtoupper($operacion) . ":\n" . implode("\n", $lineas);
        }
        $texto = $bloques
            ? "PROPIEDADES DISPONIBLES:\n" . implode("\n\n", $bloques)
            : 'Por ahora no hay propiedades disponibles.';
        $cerradas = array_map(
            static fn (array $f): string => '- #' . $f['codigo'] . ' ' . $f['titulo'] . ' (' . self::ubicacionTexto($f) . '): ' . self::ESTADOS[$f['estado']],
            $this->cerradas()
        );
        if ($cerradas) {
            $texto .= "\n\nCERRADAS HACE POCO (ya no están disponibles; ofrecé parecidas):\n" . implode("\n", $cerradas);
        }
        return $texto;
    }

    // ------------------------------------------------------------------ una propiedad en detalle

    /** Ficha completa: se agrega al prompt solo de las propiedades de las que se está hablando. */
    public function detalle(int $codigo): ?string
    {
        $f = $this->propiedad($codigo);
        if ($f === null) {
            return null;
        }
        $lineas = [
            "FICHA #{$f['codigo']}: {$f['titulo']}",
            'Operación: ' . ucfirst((string) $f['operacion']) . ' · Tipo: ' . $f['tipo'],
            'Estado: ' . self::ESTADOS[$f['estado']],
            'Precio: ' . self::precioTexto($f),
        ];
        if (self::dato($f, 'zona') !== null) {
            $lineas[] = 'Zona: ' . $f['zona'];
        }
        foreach ($f as $columna => $valor) {
            if (in_array($columna, self::OCULTAS, true) || $valor === null || $valor === '') {
                continue;
            }
            if ($columna === 'direccion' && !(bool) (int) $f['mostrar_direccion']) {
                continue; // la web no muestra la dirección de esta propiedad: el asistente tampoco
            }
            $lineas[] = (self::ETIQUETAS[$columna] ?? ucfirst(str_replace('_', ' ', (string) $columna))) . ': ' . self::legible((string) $columna, $valor);
        }
        if ($cerca = $this->cercanos($f, 2000, 4)) {
            $lineas[] = 'Puntos cercanos: ' . implode(', ', $cerca);
        }
        $lineas[] = 'Link de la propiedad (para mandárselo al cliente): ' . rtrim((string) Config::get('sitio.url_base', ''), '/') . $f['url'];
        $lineas[] = 'Fotos cargadas: ' . count($f['fotos']);
        $lineas[] = 'Se puede mandar el pin de ubicación: ' . ($this->tieneUbicacion($f) ? 'sí' : 'no');
        return implode("\n", $lineas);
    }

    // ------------------------------------------------------------------ fotos y ubicación

    /** @return list<string> Nombres de archivo, en el orden de la web (la primera es la portada). */
    public function fotos(int $codigo): array
    {
        return $this->propiedad($codigo)['fotos'] ?? [];
    }

    /** El pin exacto solo sale si la web muestra la dirección de esa propiedad. */
    private function tieneUbicacion(array $fila): bool
    {
        return ($fila['latitud'] ?? null) !== null && ($fila['longitud'] ?? null) !== null && (bool) (int) ($fila['mostrar_direccion'] ?? 0);
    }

    /** @return array{lat: float, lng: float, nombre: string, direccion: string}|null */
    public function ubicacion(int $codigo): ?array
    {
        $f = $this->propiedad($codigo);
        if ($f === null || !$this->tieneUbicacion($f)) {
            return null;
        }
        return [
            'lat'       => (float) $f['latitud'],
            'lng'       => (float) $f['longitud'],
            'nombre'    => '#' . $f['codigo'] . ' ' . $f['titulo'],
            'direccion' => self::ubicacionTexto($f),
        ];
    }

    /** @return list<string> "Terminal de Ómnibus (900 m)", del más cercano al más lejano. */
    private function cercanos(array $fila, int $radio, int $maximo): array
    {
        if (($fila['latitud'] ?? null) === null || ($fila['longitud'] ?? null) === null) {
            return [];
        }
        $encontrados = [];
        foreach ($this->datos['negocio']['puntos'] as $punto) {
            $metros = Util::distanciaMetros((float) $fila['latitud'], (float) $fila['longitud'], (float) $punto['latitud'], (float) $punto['longitud']);
            if ($metros <= $radio) {
                $encontrados[(string) $punto['nombre']] = $metros;
            }
        }
        asort($encontrados);
        $salida = [];
        foreach (array_slice($encontrados, 0, $maximo, true) as $nombre => $metros) {
            $salida[] = $nombre . ' (' . ($metros >= 1000 ? Util::numero($metros / 1000, 1) . ' km' : Util::numero(round($metros / 10) * 10) . ' m') . ')';
        }
        return $salida;
    }

    /** @return list<string> Parecidas disponibles (misma operación; primero el mismo tipo), para cuando la pedida ya no está. */
    public function parecidas(int $codigo, int $limite = 3): array
    {
        $base = $this->propiedad($codigo);
        if ($base === null) {
            return [];
        }
        $candidatas = array_values(array_filter(
            $this->publicadas(),
            static fn (array $p): bool => $p['codigo'] !== $base['codigo'] && $p['operacion'] === $base['operacion']
        ));
        usort($candidatas, static function (array $a, array $b) use ($base): int {
            $mismoTipoA = $a['tipo'] === $base['tipo'] ? 0 : 1;
            $mismoTipoB = $b['tipo'] === $base['tipo'] ? 0 : 1;
            return ($mismoTipoA <=> $mismoTipoB) ?: strcmp((string) $b['fecha_modificacion'], (string) $a['fecha_modificacion']);
        });
        return array_map($this->lineaInventario(...), array_slice($candidatas, 0, $limite));
    }

    // ------------------------------------------------------------------ cambios entre lecturas

    /**
     * Cómo está una propiedad, en lo que le importa a un cliente. Se guarda en la conversación
     * al hablar de ella y se compara en los mensajes siguientes.
     * @return array{estado: string, precio: string, titulo: string}
     */
    public function marca(array $fila): array
    {
        return ['estado' => (string) $fila['estado'], 'precio' => self::precioTexto($fila), 'titulo' => (string) $fila['titulo']];
    }

    /**
     * Compara las propiedades de las que ya se habló con lo que dice la última lectura de la web.
     * @param array<int|string, array{estado?: string, precio?: string, titulo?: string}> $mencionadas
     * @return array{avisos: list<string>, marcas: array<int, array>} Avisos para el prompt y las marcas ya actualizadas.
     */
    public function cambios(array $mencionadas): array
    {
        $avisos = [];
        $marcas = [];
        foreach ($mencionadas as $codigo => $antes) {
            $codigo = (int) $codigo;
            $fila = $this->propiedad($codigo);
            $titulo = $antes['titulo'] ?? "#$codigo";
            if ($fila === null) {
                $avisos[] = "La propiedad #$codigo ($titulo) ya no está publicada: avisale al cliente con naturalidad y ofrecé parecidas.";
                continue;
            }
            $ahora = $this->marca($fila);
            if (($antes['estado'] ?? $ahora['estado']) !== $ahora['estado']) {
                $avisos[] = sprintf(
                    'La #%d (%s) CAMBIÓ de estado desde que hablaron: antes %s, ahora %s.',
                    $codigo, $ahora['titulo'], self::ESTADOS[$antes['estado']] ?? $antes['estado'], self::ESTADOS[$ahora['estado']]
                );
            }
            if (($antes['precio'] ?? $ahora['precio']) !== $ahora['precio']) {
                $avisos[] = sprintf('La #%d (%s) CAMBIÓ de precio desde que hablaron: antes %s, ahora %s.', $codigo, $ahora['titulo'], $antes['precio'], $ahora['precio']);
            }
            $marcas[$codigo] = $ahora;
        }
        return ['avisos' => $avisos, 'marcas' => $marcas];
    }
}
