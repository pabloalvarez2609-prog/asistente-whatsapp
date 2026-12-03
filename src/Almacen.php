<?php
declare(strict_types=1);

namespace Asistente;

use PDO;

/**
 * Lo que el asistente guarda por su cuenta (conversaciones, mensajes ya vistos, consultas).
 * Es un archivo SQLite propio: no usa la base de la web ni necesita credenciales.
 */
final class Almacen
{
    private const MAX_HISTORIAL = 24;

    private PDO $pdo;

    public function __construct(string $ruta)
    {
        $carpeta = dirname($ruta);
        if (!is_dir($carpeta)) {
            mkdir($carpeta, 0775, true);
        }
        $this->pdo = new PDO('sqlite:' . $ruta, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT            => 10, // espera hasta 10 s si otro mensaje está escribiendo
        ]);
        try {
            $this->pdo->exec('PRAGMA journal_mode = WAL');
        } catch (\PDOException) {
            // algunos hostings no permiten WAL: queda el modo normal
        }
        $this->pdo->exec('PRAGMA synchronous = NORMAL');
        $this->crearTablas();
    }

    private function crearTablas(): void
    {
        $this->pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS conversacion (
                contacto         TEXT PRIMARY KEY,
                nombre           TEXT,
                historial        TEXT NOT NULL DEFAULT '[]',
                mencionadas      TEXT NOT NULL DEFAULT '{}',
                fotos_enviadas   TEXT NOT NULL DEFAULT '{}',
                derivada_hasta   TEXT,
                mensajes_cliente INTEGER NOT NULL DEFAULT 0,
                ultima_actividad TEXT NOT NULL,
                creada           TEXT NOT NULL
            );
            CREATE TABLE IF NOT EXISTS pendiente (
                id       INTEGER PRIMARY KEY AUTOINCREMENT,
                wa_id    TEXT UNIQUE,
                contacto TEXT NOT NULL,
                tipo     TEXT NOT NULL,
                texto    TEXT,
                media_id TEXT,
                llegada  REAL NOT NULL
            );
            CREATE INDEX IF NOT EXISTS ix_pendiente_contacto ON pendiente (contacto, llegada);
            CREATE TABLE IF NOT EXISTS mensaje_visto (
                wa_id  TEXT PRIMARY KEY,
                estado TEXT NOT NULL,
                fecha  TEXT NOT NULL
            );
            CREATE TABLE IF NOT EXISTS consulta (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                contacto     TEXT NOT NULL,
                nombre       TEXT,
                tipo         TEXT NOT NULL,
                codigo       INTEGER,
                detalle      TEXT,
                fecha_visita TEXT,
                hora_visita  TEXT,
                atendida     INTEGER NOT NULL DEFAULT 0,
                recordatorio TEXT,
                creada       TEXT NOT NULL
            );
            CREATE TABLE IF NOT EXISTS freno (
                modelo TEXT PRIMARY KEY,
                hasta  REAL NOT NULL
            );
            CREATE TABLE IF NOT EXISTS foto_cache (
                clave    TEXT PRIMARY KEY,
                media_id TEXT NOT NULL,
                expira   REAL NOT NULL
            );
            CREATE TABLE IF NOT EXISTS destino (
                contacto TEXT PRIMARY KEY,
                numero   TEXT NOT NULL
            );
            CREATE TABLE IF NOT EXISTS pregunta (
                id        INTEGER PRIMARY KEY AUTOINCREMENT,
                codigo    INTEGER,
                tema      TEXT NOT NULL,
                estado    TEXT NOT NULL DEFAULT 'abierta',
                creada    INTEGER NOT NULL,
                recordada INTEGER NOT NULL DEFAULT 0,
                respuesta TEXT
            );
            CREATE TABLE IF NOT EXISTS pregunta_cliente (
                pregunta_id INTEGER NOT NULL,
                contacto    TEXT NOT NULL,
                texto       TEXT NOT NULL,
                PRIMARY KEY (pregunta_id, contacto)
            );
            CREATE TABLE IF NOT EXISTS dato (
                id     INTEGER PRIMARY KEY AUTOINCREMENT,
                codigo INTEGER,
                tema   TEXT NOT NULL,
                texto  TEXT NOT NULL,
                creado INTEGER NOT NULL
            );
            CREATE TABLE IF NOT EXISTS cierre (
                codigo    INTEGER PRIMARY KEY,
                operacion TEXT NOT NULL,
                estado    TEXT NOT NULL,
                titulo    TEXT NOT NULL,
                precio    REAL,
                moneda    TEXT,
                fecha     TEXT NOT NULL,
                avisado   INTEGER NOT NULL DEFAULT 0
            );
            CREATE TABLE IF NOT EXISTS aviso (
                wa_id     TEXT PRIMARY KEY,
                numero    TEXT NOT NULL,
                texto     TEXT NOT NULL,
                creado    INTEGER NOT NULL,
                reenviado INTEGER NOT NULL DEFAULT 0
            );
            CREATE TABLE IF NOT EXISTS mensaje (
                id       INTEGER PRIMARY KEY AUTOINCREMENT,
                contacto TEXT NOT NULL,
                sentido  TEXT NOT NULL,
                origen   TEXT NOT NULL,
                tipo     TEXT NOT NULL,
                texto    TEXT,
                wa_id    TEXT,
                estado   TEXT NOT NULL DEFAULT '',
                hora     TEXT NOT NULL
            );
            CREATE INDEX IF NOT EXISTS mensaje_contacto ON mensaje (contacto, id);
            CREATE INDEX IF NOT EXISTS mensaje_wa ON mensaje (wa_id);
            -- Cambios en la web que un dueño pidió por WhatsApp: el pendiente de confirmar (uno por persona) y lo ya hecho (para poder deshacer).
            CREATE TABLE IF NOT EXISTS cambio_pendiente (
                contacto TEXT PRIMARY KEY,
                datos    TEXT NOT NULL,
                creado   INTEGER NOT NULL
            );
            CREATE TABLE IF NOT EXISTS cambio_web (
                id       INTEGER PRIMARY KEY AUTOINCREMENT,
                contacto TEXT NOT NULL,
                datos    TEXT NOT NULL,
                hora     INTEGER NOT NULL,
                deshecho INTEGER NOT NULL DEFAULT 0
            );
            -- Clientes de demostración (ver Demo): charlas de mentira para que el dueño vea cómo funciona el asistente.
            CREATE TABLE IF NOT EXISTS demo (
                contacto  TEXT PRIMARY KEY,
                guion     TEXT NOT NULL,
                paso      INTEGER NOT NULL DEFAULT 0,
                proximo   INTEGER NOT NULL DEFAULT 0
            );
            SQL);
        // Bases creadas antes del panel de chats: modo (bot o persona), motivo del pase y hasta qué mensaje leyó el panel.
        $columnasModo = array_column($this->pdo->query('PRAGMA table_info(conversacion)')->fetchAll(), 'name');
        foreach ([
            'modo' => "TEXT NOT NULL DEFAULT 'bot'", 'motivo_modo' => 'TEXT', 'leido_hasta' => 'INTEGER NOT NULL DEFAULT 0',
            // Cliente esperando que una persona le conteste: desde cuándo, qué recordatorio ya se mandó y si ya se le avisó al cliente.
            'espera_desde' => 'TEXT', 'espera_nivel' => 'INTEGER NOT NULL DEFAULT 0', 'espera_cliente' => 'INTEGER NOT NULL DEFAULT 0',
            // Chat que una persona dejó de atender sin devolvérselo al asistente: última actividad ya avisada y cuántos avisos se mandaron.
            'olvido_ref' => 'INTEGER', 'olvido_nivel' => 'INTEGER NOT NULL DEFAULT 0',
            // Conversación finalizada (cliente agresivo, se despidió, o dejó de contestar): el asistente no le responde hasta que empiece una consulta nueva.
            'cerrada_en' => 'TEXT', 'cerrada_motivo' => 'TEXT',
        ] as $columna => $definicion) {
            if (!in_array($columna, $columnasModo, true)) {
                $this->pdo->exec("ALTER TABLE conversacion ADD COLUMN $columna $definicion");
            }
        }
        // Bases creadas antes de existir "pendiente_desde": se le agrega la columna.
        $columnas = array_column($this->pdo->query('PRAGMA table_info(conversacion)')->fetchAll(), 'name');
        if (!in_array('pendiente_desde', $columnas, true)) {
            $this->pdo->exec('ALTER TABLE conversacion ADD COLUMN pendiente_desde TEXT');
        }
    }

    /** @return list<string> Clientes cuyo último mensaje quedó sin contestar porque la IA no andaba. */
    public function conversacionesPendientes(): array
    {
        return array_column($this->pdo->query('SELECT contacto FROM conversacion WHERE pendiente_desde IS NOT NULL ORDER BY pendiente_desde')->fetchAll(), 'contacto');
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    // ------------------------------------------------------------------ conversaciones

    /** @return array{contacto: string, nombre: ?string, historial: list<array{r: string, t: string, f: string}>, mencionadas: array, fotos_enviadas: array, derivada_hasta: ?string, mensajes_cliente: int} */
    public function conversacion(string $contacto): array
    {
        $consulta = $this->pdo->prepare('SELECT * FROM conversacion WHERE contacto = ?');
        $consulta->execute([$contacto]);
        $fila = $consulta->fetch();
        if ($fila === false) {
            $ahora = date('Y-m-d H:i:s');
            $this->pdo->prepare('INSERT OR IGNORE INTO conversacion (contacto, ultima_actividad, creada) VALUES (?, ?, ?)')->execute([$contacto, $ahora, $ahora]);
            $consulta->execute([$contacto]);
            $fila = $consulta->fetch();
        }
        return [
            'contacto'         => (string) $fila['contacto'],
            'nombre'           => $fila['nombre'],
            'historial'        => json_decode((string) $fila['historial'], true) ?: [],
            'mencionadas'      => json_decode((string) $fila['mencionadas'], true) ?: [],
            'fotos_enviadas'   => json_decode((string) $fila['fotos_enviadas'], true) ?: [],
            'derivada_hasta'   => $fila['derivada_hasta'],
            'mensajes_cliente' => (int) $fila['mensajes_cliente'],
            'pendiente_desde'  => $fila['pendiente_desde'] ?? null,
        ];
    }

    public function guardarConversacion(array $c): void
    {
        $historial = array_slice($c['historial'], -self::MAX_HISTORIAL);
        $this->pdo->prepare('UPDATE conversacion SET nombre = ?, historial = ?, mencionadas = ?, fotos_enviadas = ?, derivada_hasta = ?,
                mensajes_cliente = ?, pendiente_desde = ?, ultima_actividad = ? WHERE contacto = ?')->execute([
            $c['nombre'],
            json_encode($historial, JSON_UNESCAPED_UNICODE),
            json_encode($c['mencionadas'], JSON_UNESCAPED_UNICODE),
            json_encode($c['fotos_enviadas']),
            $c['derivada_hasta'],
            $c['mensajes_cliente'],
            $c['pendiente_desde'] ?? null,
            date('Y-m-d H:i:s'),
            $c['contacto'],
        ]);
    }

    // ------------------------------------------------------------------ mensajes entrantes

    /**
     * true si este pedido tiene que procesar el mensaje. Meta reintenta si tarda en recibir la
     * respuesta: el mismo mensaje no se contesta dos veces. Si un proceso se cayó a la mitad
     * (más de 3 minutos "procesando"), el reintento lo retoma.
     */
    public function reclamar(string $waId): bool
    {
        $ahora = date('Y-m-d H:i:s');
        $insertar = $this->pdo->prepare("INSERT OR IGNORE INTO mensaje_visto (wa_id, estado, fecha) VALUES (?, 'procesando', ?)");
        $insertar->execute([$waId, $ahora]);
        if ($insertar->rowCount() === 1) {
            return true;
        }
        $consulta = $this->pdo->prepare('SELECT estado, fecha FROM mensaje_visto WHERE wa_id = ?');
        $consulta->execute([$waId]);
        $fila = $consulta->fetch();
        if ($fila && $fila['estado'] === 'procesando' && strtotime((string) $fila['fecha']) < time() - 180) {
            $this->pdo->prepare('UPDATE mensaje_visto SET fecha = ? WHERE wa_id = ?')->execute([$ahora, $waId]);
            return true;
        }
        return false;
    }

    public function terminar(string $waId): void
    {
        $this->pdo->prepare("UPDATE mensaje_visto SET estado = 'hecho' WHERE wa_id = ?")->execute([$waId]);
    }

    /** Deja un mensaje en la bandeja del contacto. Devuelve la hora de llegada. */
    public function agregarPendiente(string $waId, string $contacto, string $tipo, ?string $texto, ?string $mediaId): float
    {
        $llegada = microtime(true);
        $this->pdo->prepare('INSERT OR IGNORE INTO pendiente (wa_id, contacto, tipo, texto, media_id, llegada) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$waId, $contacto, $tipo, $texto, $mediaId, $llegada]);
        return $llegada;
    }

    public function hayMasNuevos(string $contacto, float $llegada): bool
    {
        $consulta = $this->pdo->prepare('SELECT 1 FROM pendiente WHERE contacto = ? AND llegada > ? LIMIT 1');
        $consulta->execute([$contacto, $llegada]);
        return $consulta->fetchColumn() !== false;
    }

    /** Saca de la bandeja todo lo que hay del contacto (un solo pedido se queda con el lote). @return list<array<string, mixed>> */
    public function tomarPendientes(string $contacto): array
    {
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $consulta = $this->pdo->prepare('SELECT * FROM pendiente WHERE contacto = ? ORDER BY llegada, id');
            $consulta->execute([$contacto]);
            $filas = $consulta->fetchAll();
            $this->pdo->prepare('DELETE FROM pendiente WHERE contacto = ?')->execute([$contacto]);
            $this->pdo->exec('COMMIT');
            return $filas;
        } catch (\Throwable $error) {
            $this->pdo->exec('ROLLBACK');
            throw $error;
        }
    }

    /** Contactos con mensajes en la bandeja hace más de $segundos (un pedido se cayó antes de contestar). @return list<string> */
    public function contactosAtrasados(int $segundos): array
    {
        $consulta = $this->pdo->prepare('SELECT DISTINCT contacto FROM pendiente WHERE llegada < ?');
        $consulta->execute([microtime(true) - $segundos]);
        return array_map('strval', $consulta->fetchAll(PDO::FETCH_COLUMN));
    }

    // ------------------------------------------------------------------ consultas del equipo

    public function crearConsulta(array $c): int
    {
        $this->pdo->prepare('INSERT INTO consulta (contacto, nombre, tipo, codigo, detalle, fecha_visita, hora_visita, creada) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$c['contacto'], $c['nombre'] ?? null, $c['tipo'], $c['codigo'] ?? null, $c['detalle'] ?? null, $c['fecha_visita'] ?? null, $c['hora_visita'] ?? null, date('Y-m-d H:i:s')]);
        return (int) $this->pdo->lastInsertId();
    }

    /** @return list<array<string, mixed>> */
    public function consultas(?string $tipo = null): array
    {
        $consulta = $tipo === null
            ? $this->pdo->query('SELECT * FROM consulta ORDER BY id')
            : $this->pdo->prepare('SELECT * FROM consulta WHERE tipo = ? ORDER BY id');
        if ($tipo !== null) {
            $consulta->execute([$tipo]);
        }
        return $consulta->fetchAll();
    }

    // ------------------------------------------------------------------ IA: modelos frenados

    public function frenadoHasta(string $modelo): float
    {
        $consulta = $this->pdo->prepare('SELECT hasta FROM freno WHERE modelo = ?');
        $consulta->execute([$modelo]);
        return (float) ($consulta->fetchColumn() ?: 0);
    }

    public function frenar(string $modelo, float $segundos): void
    {
        $this->pdo->prepare('INSERT INTO freno (modelo, hasta) VALUES (?, ?) ON CONFLICT(modelo) DO UPDATE SET hasta = MAX(hasta, excluded.hasta)')
            ->execute([$modelo, microtime(true) + $segundos]);
    }

    // ------------------------------------------------------------------ fotos ya subidas a WhatsApp

    public function fotoMedia(string $clave): ?string
    {
        $consulta = $this->pdo->prepare('SELECT media_id FROM foto_cache WHERE clave = ? AND expira > ?');
        $consulta->execute([$clave, time()]);
        $id = $consulta->fetchColumn();
        return $id === false ? null : (string) $id;
    }

    public function guardarFotoMedia(string $clave, string $mediaId): void
    {
        // WhatsApp guarda lo subido unos 30 días: se reutiliza 25.
        $this->pdo->prepare('INSERT OR REPLACE INTO foto_cache (clave, media_id, expira) VALUES (?, ?, ?)')->execute([$clave, $mediaId, time() + 25 * 86400]);
    }

    // ------------------------------------------------------------------ número de destino

    /** Argentina: el webhook trae 549..., pero algunas listas de prueba piden 54... (sin el 9). Se recuerda el que funcionó. */
    public function destinoPara(string $contacto): string
    {
        $consulta = $this->pdo->prepare('SELECT numero FROM destino WHERE contacto = ?');
        $consulta->execute([$contacto]);
        return (string) ($consulta->fetchColumn() ?: $contacto);
    }

    public function recordarDestino(string $contacto, string $numero): void
    {
        $this->pdo->prepare('INSERT OR REPLACE INTO destino (contacto, numero) VALUES (?, ?)')->execute([$contacto, $numero]);
    }

    // ------------------------------------------------------------------ avisos al equipo

    /**
     * Anota un aviso mandado al equipo. Meta acepta un texto común aunque hayan pasado más de 24 h y recién después
     * avisa por el webhook que no se entregó: con esto se sabe qué reenviar como plantilla.
     */
    public function anotarAviso(string $waId, string $numero, string $texto): void
    {
        $this->pdo->prepare('INSERT OR IGNORE INTO aviso (wa_id, numero, texto, creado) VALUES (?, ?, ?, ?)')->execute([$waId, $numero, $texto, time()]);
    }

    /** El aviso que Meta dijo que no entregó, una sola vez (para no reenviarlo en bucle). @return array{numero: string, texto: string}|null */
    public function tomarAvisoFallido(string $waId): ?array
    {
        $marcar = $this->pdo->prepare('UPDATE aviso SET reenviado = 1 WHERE wa_id = ? AND reenviado = 0');
        $marcar->execute([$waId]);
        if ($marcar->rowCount() === 0) {
            return null;
        }
        $consulta = $this->pdo->prepare('SELECT numero, texto FROM aviso WHERE wa_id = ?');
        $consulta->execute([$waId]);
        $fila = $consulta->fetch();
        return $fila === false ? null : ['numero' => (string) $fila['numero'], 'texto' => (string) $fila['texto']];
    }

    // ------------------------------------------------------------------ alquileres y ventas cerrados (historial propio)

    /**
     * La copia de la web solo guarda unos días las propiedades alquiladas o vendidas: acá se anotan para tener los números
     * del mes y del anterior. La primera vez que se corre se anotan como ya avisadas (no son novedades).
     * @param list<array<string, mixed>> $propiedades
     * @return int cuántos cierres nuevos se anotaron
     */
    public function registrarCierres(array $propiedades): int
    {
        // codigo 0 es la marca de "ya se corrió una vez" (con 0 cierres la tabla estaría vacía y no se sabría)
        $primera = (int) $this->pdo->query('SELECT COUNT(*) FROM cierre WHERE codigo = 0')->fetchColumn() === 0;
        if ($primera) {
            $this->pdo->exec("INSERT INTO cierre (codigo, operacion, estado, titulo, fecha, avisado) VALUES (0, '-', 'inicio', '', '0000-00-00', 1)");
        }
        $nuevos = 0;
        $insertar = $this->pdo->prepare('INSERT OR IGNORE INTO cierre (codigo, operacion, estado, titulo, precio, moneda, fecha, avisado) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($propiedades as $p) {
            if (!in_array($p['estado'] ?? '', ['alquilado', 'vendido'], true) || empty($p['fecha_cierre'])) {
                continue;
            }
            $insertar->execute([(int) $p['codigo'], (string) $p['operacion'], (string) $p['estado'], (string) $p['titulo'], isset($p['precio']) ? (float) $p['precio'] : null, $p['moneda'] ?? null, substr((string) $p['fecha_cierre'], 0, 10), $primera ? 1 : 0]);
            $nuevos += $insertar->rowCount();
        }
        return $nuevos;
    }

    /** @return list<array{codigo: int, operacion: string, estado: string, titulo: string, precio: ?float, moneda: ?string, fecha: string}> */
    public function cierresDesde(string $desde, string $hasta = '9999-12-31'): array
    {
        $consulta = $this->pdo->prepare('SELECT codigo, operacion, estado, titulo, precio, moneda, fecha FROM cierre WHERE codigo > 0 AND fecha >= ? AND fecha <= ? ORDER BY fecha, codigo');
        $consulta->execute([$desde, $hasta]);
        return array_map(static fn (array $f): array => ['codigo' => (int) $f['codigo'], 'operacion' => (string) $f['operacion'], 'estado' => (string) $f['estado'], 'titulo' => (string) $f['titulo'], 'precio' => $f['precio'] === null ? null : (float) $f['precio'], 'moneda' => $f['moneda'], 'fecha' => (string) $f['fecha']], $consulta->fetchAll());
    }

    /** @return list<array{codigo: int, operacion: string, estado: string, titulo: string, precio: ?float, moneda: ?string, fecha: string}> */
    public function cierresSinAvisar(): array
    {
        $filas = $this->cierresDesde('0000-00-00');
        $sin = array_flip(array_column($this->pdo->query('SELECT codigo FROM cierre WHERE avisado = 0')->fetchAll(), 'codigo'));
        return array_values(array_filter($filas, static fn (array $c): bool => isset($sin[$c['codigo']])));
    }

    public function marcarCierresAvisados(): void
    {
        $this->pdo->exec('UPDATE cierre SET avisado = 1');
    }

    // ------------------------------------------------------------------ consultas del equipo (para el chat con los dueños)

    /** @return list<array<string, mixed>> Las que nadie marcó como atendidas, las más nuevas primero. */
    public function consultasPendientes(int $limite = 12): array
    {
        return $this->pdo->query('SELECT * FROM consulta WHERE atendida = 0 ORDER BY id DESC LIMIT ' . $limite)->fetchAll();
    }

    public function totalConsultasPendientes(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM consulta WHERE atendida = 0')->fetchColumn();
    }

    /** @param int|null $id null = todas las pendientes. @return int cuántas se marcaron */
    public function marcarAtendida(?int $id): int
    {
        $consulta = $id === null ? $this->pdo->prepare('UPDATE consulta SET atendida = 1 WHERE atendida = 0') : $this->pdo->prepare('UPDATE consulta SET atendida = 1 WHERE atendida = 0 AND id = ?');
        $consulta->execute($id === null ? [] : [$id]);
        return $consulta->rowCount();
    }

    /** @return array<string, int> tipo => cantidad de consultas creadas desde esa fecha */
    public function consultasDesde(string $desde): array
    {
        $consulta = $this->pdo->prepare('SELECT tipo, COUNT(*) AS n FROM consulta WHERE creada >= ? GROUP BY tipo');
        $consulta->execute([$desde]);
        $salida = [];
        foreach ($consulta->fetchAll() as $f) {
            $salida[(string) $f['tipo']] = (int) $f['n'];
        }
        return $salida;
    }

    public function conversacionesNuevasDesde(string $desde): int
    {
        $consulta = $this->pdo->prepare('SELECT COUNT(*) FROM conversacion WHERE creada >= ?');
        $consulta->execute([$desde]);
        return (int) $consulta->fetchColumn();
    }

    // ------------------------------------------------------------------ lo que el asistente no sabía y le preguntó al dueño

    /**
     * Anota que un cliente espera un dato que falta. Si ya hay una pregunta abierta por lo mismo, el cliente se suma.
     * @return array{id: int, nueva: bool}
     */
    public function abrirPregunta(?int $codigo, string $tema, string $contacto, string $textoCliente): array
    {
        $clave = mb_strtolower(trim($tema));
        $abierta = $this->pdo->prepare("SELECT id FROM pregunta WHERE estado = 'abierta' AND COALESCE(codigo, 0) = CAST(? AS INTEGER) AND LOWER(tema) = ? LIMIT 1");
        $abierta->execute([$codigo ?? 0, $clave]);
        $id = $abierta->fetchColumn();
        $nueva = $id === false;
        if ($nueva) {
            $this->pdo->prepare('INSERT INTO pregunta (codigo, tema, creada) VALUES (?, ?, ?)')->execute([$codigo, trim($tema), time()]);
            $id = $this->pdo->lastInsertId();
        }
        $this->pdo->prepare('INSERT OR REPLACE INTO pregunta_cliente (pregunta_id, contacto, texto) VALUES (?, ?, ?)')->execute([(int) $id, $contacto, $textoCliente]);
        return ['id' => (int) $id, 'nueva' => $nueva];
    }

    /** @return list<array{id: int, codigo: ?int, tema: string, creada: int, recordada: int}> */
    public function preguntasAbiertas(): array
    {
        $filas = $this->pdo->query("SELECT id, codigo, tema, creada, recordada FROM pregunta WHERE estado = 'abierta' ORDER BY id")->fetchAll();
        return array_map(static fn (array $f): array => ['id' => (int) $f['id'], 'codigo' => $f['codigo'] === null ? null : (int) $f['codigo'], 'tema' => (string) $f['tema'], 'creada' => (int) $f['creada'], 'recordada' => (int) $f['recordada']], $filas);
    }

    /** @return list<array{contacto: string, texto: string}> Clientes que esperan esa respuesta. */
    public function clientesEsperando(int $preguntaId): array
    {
        $consulta = $this->pdo->prepare('SELECT contacto, texto FROM pregunta_cliente WHERE pregunta_id = ?');
        $consulta->execute([$preguntaId]);
        return array_map(static fn (array $f): array => ['contacto' => (string) $f['contacto'], 'texto' => (string) $f['texto']], $consulta->fetchAll());
    }

    public function cerrarPregunta(int $id, string $estado, ?string $respuesta = null): void
    {
        $this->pdo->prepare('UPDATE pregunta SET estado = ?, respuesta = ? WHERE id = ?')->execute([$estado, $respuesta, $id]);
    }

    public function recordarPregunta(int $id): void
    {
        $this->pdo->prepare('UPDATE pregunta SET recordada = ? WHERE id = ?')->execute([time(), $id]);
    }

    /** Guarda un dato que dio el dueño: de una propiedad (codigo) o general (null). Un dato nuevo del mismo tema reemplaza al anterior. */
    public function guardarDato(?int $codigo, string $tema, string $texto): void
    {
        $this->pdo->prepare('DELETE FROM dato WHERE COALESCE(codigo, 0) = CAST(? AS INTEGER) AND LOWER(tema) = ?')->execute([$codigo ?? 0, mb_strtolower(trim($tema))]);
        $this->pdo->prepare('INSERT INTO dato (codigo, tema, texto, creado) VALUES (?, ?, ?, ?)')->execute([$codigo, trim($tema), trim($texto), time()]);
    }

    /** @return list<array{codigo: ?int, tema: string, texto: string}> Datos que dieron los dueños, los más recientes primero. */
    public function datosAprendidos(int $maximo = 60): array
    {
        $filas = $this->pdo->query('SELECT codigo, tema, texto FROM dato ORDER BY id DESC LIMIT ' . $maximo)->fetchAll();
        return array_map(static fn (array $f): array => ['codigo' => $f['codigo'] === null ? null : (int) $f['codigo'], 'tema' => (string) $f['tema'], 'texto' => (string) $f['texto']], $filas);
    }

    // ------------------------------------------------------------------ chats (panel)

    /**
     * Deja asentado un mensaje para verlo en el panel, como en WhatsApp.
     * @param string $sentido 'e' (del cliente) o 's' (hacia el cliente)
     * @param string $origen  'cliente', 'bot' o 'persona'
     * @param string $tipo    texto, audio, imagen, foto, ubicacion, otro
     */
    public function registrarMensaje(string $contacto, string $sentido, string $origen, string $tipo, ?string $texto, ?string $waId = null, ?string $estado = null, ?int $hora = null): int
    {
        $this->conversacion($contacto); // asegura que exista la fila del chat
        $this->pdo->prepare('INSERT INTO mensaje (contacto, sentido, origen, tipo, texto, wa_id, estado, hora) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$contacto, $sentido, $origen, $tipo, $texto, $waId, $estado ?? ($sentido === 's' ? 'enviado' : ''), date('Y-m-d H:i:s', $hora ?? time())]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('UPDATE conversacion SET ultima_actividad = ? WHERE contacto = ?')->execute([date('Y-m-d H:i:s', $hora ?? time()), $contacto]);
        return $id;
    }

    /** Meta avisa que un mensaje se entregó, se leyó o falló. Solo avanza (no pasa de "leído" a "entregado"). */
    public function estadoMensaje(string $waId, string $estado): void
    {
        $orden = ['' => 0, 'enviado' => 1, 'entregado' => 2, 'leido' => 3, 'fallido' => 4];
        if (!isset($orden[$estado]) || $waId === '') {
            return;
        }
        $consulta = $this->pdo->prepare('SELECT id, estado FROM mensaje WHERE wa_id = ? AND sentido = ?');
        $consulta->execute([$waId, 's']);
        foreach ($consulta->fetchAll() as $fila) {
            if (($orden[$fila['estado']] ?? 0) < $orden[$estado] && !($fila['estado'] === 'leido' && $estado === 'fallido')) {
                $this->pdo->prepare('UPDATE mensaje SET estado = ? WHERE id = ?')->execute([$estado, $fila['id']]);
            }
        }
    }

    /** @return 'bot'|'persona' Quién contesta ese chat: el asistente o una persona (desde el panel). */
    public function modoDe(string $contacto): string
    {
        $consulta = $this->pdo->prepare('SELECT modo FROM conversacion WHERE contacto = ?');
        $consulta->execute([$contacto]);
        return $consulta->fetchColumn() === 'persona' ? 'persona' : 'bot';
    }

    public function ponerModo(string $contacto, string $modo, ?string $motivo = null): void
    {
        $this->conversacion($contacto);
        $this->pdo->prepare('UPDATE conversacion SET modo = ?, motivo_modo = ? WHERE contacto = ?')
            ->execute([$modo === 'persona' ? 'persona' : 'bot', $modo === 'persona' ? $motivo : null, $contacto]);
    }

    /** Da por finalizada la conversación (sigue visible en el panel, con su marca). $motivo: 'agresivo' | 'despedida' | 'sin_respuesta'. */
    public function cerrar(string $contacto, string $motivo): void
    {
        $this->conversacion($contacto);
        $this->pdo->prepare('UPDATE conversacion SET cerrada_en = ?, cerrada_motivo = ? WHERE contacto = ?')->execute([date('Y-m-d H:i:s'), $motivo, $contacto]);
    }

    /** El cliente empezó algo nuevo: la conversación vuelve a estar abierta. */
    public function reabrir(string $contacto): void
    {
        $this->pdo->prepare('UPDATE conversacion SET cerrada_en = NULL, cerrada_motivo = NULL WHERE contacto = ? AND cerrada_en IS NOT NULL')->execute([$contacto]);
    }

    /** @return string|null El motivo si la conversación está finalizada, o null si sigue abierta. */
    public function cerradaDe(string $contacto): ?string
    {
        $consulta = $this->pdo->prepare('SELECT cerrada_motivo FROM conversacion WHERE contacto = ? AND cerrada_en IS NOT NULL');
        $consulta->execute([$contacto]);
        $motivo = $consulta->fetchColumn();
        return $motivo === false ? null : (string) ($motivo ?: 'despedida');
    }

    /** Lo último que se le mandó al cliente (del asistente o de una persona), para saber si le quedó una pregunta abierta. */
    public function ultimoSaliente(string $contacto): ?string
    {
        $consulta = $this->pdo->prepare("SELECT texto FROM mensaje WHERE contacto = ? AND sentido = 's' AND tipo = 'texto' AND texto IS NOT NULL ORDER BY id DESC LIMIT 1");
        $consulta->execute([$contacto]);
        $texto = $consulta->fetchColumn();
        return $texto === false ? null : (string) $texto;
    }

    /**
     * Lista de chats para el panel, el que se movió último primero.
     * @return list<array{contacto: string, nombre: ?string, modo: string, motivo: ?string, sin_leer: int, ultimo: ?array{tipo: string, texto: ?string, sentido: string, origen: string, estado: string, hora: string}, ultima_actividad: string}>
     */
    public function chats(int $limite = 100): array
    {
        $filas = $this->pdo->query('SELECT c.contacto, c.nombre, c.modo, c.motivo_modo, c.leido_hasta, c.ultima_actividad, c.cerrada_en, c.cerrada_motivo,
                (SELECT COUNT(*) FROM mensaje m WHERE m.contacto = c.contacto AND m.sentido = \'e\' AND m.id > c.leido_hasta) AS sin_leer,
                (SELECT MAX(id) FROM mensaje m WHERE m.contacto = c.contacto) AS ultimo_id
            FROM conversacion c WHERE EXISTS (SELECT 1 FROM mensaje m WHERE m.contacto = c.contacto)
            ORDER BY ultimo_id DESC LIMIT ' . max(1, $limite))->fetchAll();
        $salida = [];
        foreach ($filas as $fila) {
            $ultimo = $this->pdo->prepare('SELECT tipo, texto, sentido, origen, estado, hora FROM mensaje WHERE id = ?');
            $ultimo->execute([$fila['ultimo_id']]);
            $salida[] = [
                'contacto'         => (string) $fila['contacto'],
                'nombre'           => $fila['nombre'],
                'modo'             => $fila['modo'] === 'persona' ? 'persona' : 'bot',
                'motivo'           => $fila['motivo_modo'],
                'sin_leer'         => (int) $fila['sin_leer'],
                'ultimo'           => $ultimo->fetch() ?: null,
                'ultima_actividad' => (string) $fila['ultima_actividad'],
                'cerrada'          => $fila['cerrada_en'] !== null ? ((string) ($fila['cerrada_motivo'] ?: 'despedida')) : null,
            ];
        }
        return $salida;
    }

    /** Los mensajes de texto más recientes de todos los chats, para el buscador del panel. @return list<array{id: int, contacto: string, sentido: string, texto: string, hora: string}> */
    public function mensajesParaBuscar(int $limite = 20000): array
    {
        $filas = $this->pdo->query("SELECT id, contacto, sentido, texto, hora FROM mensaje WHERE texto IS NOT NULL AND texto <> '' ORDER BY id DESC LIMIT " . max(1, $limite))->fetchAll();
        return array_map(static fn (array $f): array => ['id' => (int) $f['id'], 'contacto' => (string) $f['contacto'], 'sentido' => (string) $f['sentido'], 'texto' => (string) $f['texto'], 'hora' => (string) $f['hora']], $filas);
    }

    /** Todo lo que escribió cada cliente, junto, para clasificar los chats por tema. @return array<string, string> contacto => textos */
    public function textosDeClientes(): array
    {
        $filas = $this->pdo->query("SELECT contacto, group_concat(texto, ' ') AS textos FROM mensaje WHERE sentido = 'e' AND texto IS NOT NULL GROUP BY contacto")->fetchAll();
        $salida = [];
        foreach ($filas as $fila) {
            $salida[(string) $fila['contacto']] = (string) $fila['textos'];
        }
        return $salida;
    }

    /** @return list<array{id: int, sentido: string, origen: string, tipo: string, texto: ?string, estado: string, hora: string}> */
    public function mensajesDe(string $contacto, int $desdeId = 0, int $limite = 300): array
    {
        $consulta = $this->pdo->prepare('SELECT * FROM (SELECT id, sentido, origen, tipo, texto, estado, hora FROM mensaje WHERE contacto = ? AND id > ? ORDER BY id DESC LIMIT ' . max(1, $limite) . ') ORDER BY id');
        $consulta->execute([$contacto, $desdeId]);
        return array_map(static fn (array $f): array => ['id' => (int) $f['id']] + $f, $consulta->fetchAll());
    }

    /** Última vez que el cliente escribió (para saber si WhatsApp todavía deja contestarle texto libre: 24 h). */
    public function ultimoMensajeDelCliente(string $contacto): ?int
    {
        $consulta = $this->pdo->prepare('SELECT hora FROM mensaje WHERE contacto = ? AND sentido = ? ORDER BY id DESC LIMIT 1');
        $consulta->execute([$contacto, 'e']);
        $hora = $consulta->fetchColumn();
        return $hora === false ? null : (int) strtotime((string) $hora);
    }

    /** Id del último mensaje del cliente en ese chat y su id de WhatsApp (para marcarlo leído). @return array{id: int, wa_id: ?string}|null */
    public function ultimoEntrante(string $contacto): ?array
    {
        $consulta = $this->pdo->prepare('SELECT id, wa_id FROM mensaje WHERE contacto = ? AND sentido = ? ORDER BY id DESC LIMIT 1');
        $consulta->execute([$contacto, 'e']);
        $fila = $consulta->fetch();
        return $fila === false ? null : ['id' => (int) $fila['id'], 'wa_id' => $fila['wa_id']];
    }

    /**
     * Desde cuándo espera el cliente que una persona le conteste: el primer mensaje suyo posterior a la última respuesta
     * de una persona (lo que contestó el asistente no cuenta). null si no espera nada.
     */
    public function esperandoDesde(string $contacto): ?int
    {
        $ultima = $this->pdo->prepare('SELECT COALESCE(MAX(id), 0) FROM mensaje WHERE contacto = ? AND sentido = ? AND origen = ?');
        $ultima->execute([$contacto, 's', 'persona']);
        $primero = $this->pdo->prepare('SELECT hora FROM mensaje WHERE contacto = ? AND sentido = ? AND id > ? ORDER BY id LIMIT 1');
        $primero->execute([$contacto, 'e', (int) $ultima->fetchColumn()]);
        $hora = $primero->fetchColumn();
        return $hora === false ? null : (int) strtotime((string) $hora);
    }

    /** ¿El cliente escribió después de que una persona del equipo le contestó? (es decir, ya hablaron los dos, no solo escribió la persona). */
    public function clienteLeContestoALaPersona(string $contacto): bool
    {
        $consulta = $this->pdo->prepare("SELECT 1 FROM mensaje c WHERE c.contacto = ? AND c.sentido = 'e'
            AND c.id > (SELECT COALESCE(MIN(p.id), 9223372036854775807) FROM mensaje p WHERE p.contacto = c.contacto AND p.sentido = 's' AND p.origen = 'persona') LIMIT 1");
        $consulta->execute([$contacto]);
        return $consulta->fetchColumn() !== false;
    }

    /** @return list<string> Chats atendidos por una persona. */
    public function contactosConPersona(): array
    {
        return array_map('strval', $this->pdo->query("SELECT contacto FROM conversacion WHERE modo = 'persona'")->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** @return array{desde: ?int, nivel: int, cliente: bool} Qué recordatorios ya se mandaron por la espera de este chat. */
    public function estadoEspera(string $contacto): array
    {
        $consulta = $this->pdo->prepare('SELECT espera_desde, espera_nivel, espera_cliente FROM conversacion WHERE contacto = ?');
        $consulta->execute([$contacto]);
        $fila = $consulta->fetch() ?: ['espera_desde' => null, 'espera_nivel' => 0, 'espera_cliente' => 0];
        return ['desde' => $fila['espera_desde'] === null ? null : (int) $fila['espera_desde'], 'nivel' => (int) $fila['espera_nivel'], 'cliente' => (bool) $fila['espera_cliente']];
    }

    public function guardarEspera(string $contacto, ?int $desde, int $nivel, bool $cliente): void
    {
        $this->pdo->prepare('UPDATE conversacion SET espera_desde = ?, espera_nivel = ?, espera_cliente = ? WHERE contacto = ?')
            ->execute([$desde === null ? null : (string) $desde, $nivel, $cliente ? 1 : 0, $contacto]);
    }

    /** Cuándo se movió por última vez el chat (cualquier mensaje, de quien sea). */
    public function ultimoMovimiento(string $contacto): ?int
    {
        $consulta = $this->pdo->prepare('SELECT hora FROM mensaje WHERE contacto = ? ORDER BY id DESC LIMIT 1');
        $consulta->execute([$contacto]);
        $hora = $consulta->fetchColumn();
        return $hora === false ? null : (int) strtotime((string) $hora);
    }

    /** @return array{ref: ?int, nivel: int} Avisos de "devolvele el chat al asistente" ya mandados para la última actividad. */
    public function estadoOlvido(string $contacto): array
    {
        $consulta = $this->pdo->prepare('SELECT olvido_ref, olvido_nivel FROM conversacion WHERE contacto = ?');
        $consulta->execute([$contacto]);
        $fila = $consulta->fetch() ?: ['olvido_ref' => null, 'olvido_nivel' => 0];
        return ['ref' => $fila['olvido_ref'] === null ? null : (int) $fila['olvido_ref'], 'nivel' => (int) $fila['olvido_nivel']];
    }

    public function guardarOlvido(string $contacto, ?int $ref, int $nivel): void
    {
        $this->pdo->prepare('UPDATE conversacion SET olvido_ref = ?, olvido_nivel = ? WHERE contacto = ?')->execute([$ref, $nivel, $contacto]);
    }

    /** Cuántos mensajes del cliente llegaron en los últimos segundos (para no avisar a cada línea). */
    public function entrantesRecientes(string $contacto, int $segundos): int
    {
        $consulta = $this->pdo->prepare('SELECT COUNT(*) FROM mensaje WHERE contacto = ? AND sentido = ? AND hora >= ?');
        $consulta->execute([$contacto, 'e', date('Y-m-d H:i:s', time() - $segundos)]);
        return (int) $consulta->fetchColumn();
    }

    /** El panel abrió el chat: todo lo anterior queda leído. */
    public function marcarChatLeido(string $contacto): void
    {
        $this->pdo->prepare('UPDATE conversacion SET leido_hasta = COALESCE((SELECT MAX(id) FROM mensaje WHERE contacto = ?), 0) WHERE contacto = ?')->execute([$contacto, $contacto]);
    }

    // ------------------------------------------------------------------ cambios en la web pedidos por WhatsApp

    /** @param array<string, mixed> $datos */
    public function guardarCambioPendiente(string $contacto, array $datos, int $ahora): void
    {
        $this->pdo->prepare('INSERT OR REPLACE INTO cambio_pendiente (contacto, datos, creado) VALUES (?, ?, ?)')->execute([$contacto, json_encode($datos, JSON_UNESCAPED_UNICODE), $ahora]);
    }

    /** @return array<string, mixed>|null el cambio que espera el "sí" de esa persona (vence a los 10 minutos) */
    public function cambioPendiente(string $contacto, int $ahora): ?array
    {
        $consulta = $this->pdo->prepare('SELECT datos, creado FROM cambio_pendiente WHERE contacto = ?');
        $consulta->execute([$contacto]);
        $fila = $consulta->fetch();
        if ($fila === false || (int) $fila['creado'] < $ahora - 600) {
            return null;
        }
        return json_decode((string) $fila['datos'], true) ?: null;
    }

    public function borrarCambioPendiente(string $contacto): void
    {
        $this->pdo->prepare('DELETE FROM cambio_pendiente WHERE contacto = ?')->execute([$contacto]);
    }

    /** @param array<string, mixed> $datos */
    public function registrarCambioWeb(string $contacto, array $datos, int $ahora): void
    {
        $this->pdo->prepare('INSERT INTO cambio_web (contacto, datos, hora) VALUES (?, ?, ?)')->execute([$contacto, json_encode($datos, JSON_UNESCAPED_UNICODE), $ahora]);
    }

    /** @return array{id: int, datos: array<string, mixed>}|null el último cambio de esa persona que no se deshizo */
    public function ultimoCambioWeb(string $contacto): ?array
    {
        $consulta = $this->pdo->prepare('SELECT id, datos FROM cambio_web WHERE contacto = ? AND deshecho = 0 ORDER BY id DESC LIMIT 1');
        $consulta->execute([$contacto]);
        $fila = $consulta->fetch();
        return $fila === false ? null : ['id' => (int) $fila['id'], 'datos' => json_decode((string) $fila['datos'], true) ?: []];
    }

    public function marcarCambioDeshecho(int $id): void
    {
        $this->pdo->prepare('UPDATE cambio_web SET deshecho = 1 WHERE id = ?')->execute([$id]);
    }

    // ------------------------------------------------------------------ demostración

    /** ¿Es un cliente de demostración? A ellos nunca se les manda nada por WhatsApp de verdad. */
    public function esDemo(string $contacto): bool
    {
        $consulta = $this->pdo->prepare('SELECT 1 FROM demo WHERE contacto = ?');
        $consulta->execute([$contacto]);
        return $consulta->fetchColumn() !== false;
    }

    public function demoRegistrar(string $contacto, string $guion, int $proximo): void
    {
        $this->pdo->prepare('INSERT OR IGNORE INTO demo (contacto, guion, paso, proximo) VALUES (?, ?, 0, ?)')->execute([$contacto, $guion, $proximo]);
    }

    /** @return list<array{contacto: string, guion: string, paso: int, proximo: int}> */
    public function demoTodos(): array
    {
        return array_map(static fn (array $f): array => ['contacto' => (string) $f['contacto'], 'guion' => (string) $f['guion'], 'paso' => (int) $f['paso'], 'proximo' => (int) $f['proximo']],
            $this->pdo->query('SELECT contacto, guion, paso, proximo FROM demo ORDER BY proximo, contacto')->fetchAll());
    }

    public function demoAvanzar(string $contacto, int $paso, int $proximo): void
    {
        $this->pdo->prepare('UPDATE demo SET paso = ?, proximo = ? WHERE contacto = ?')->execute([$paso, $proximo, $contacto]);
    }

    /** Borra por completo las charlas de demostración (para dejar el panel limpio antes de usarlo de verdad). @return int cuántos chats se borraron */
    public function demoBorrar(): int
    {
        $contactos = array_map('strval', $this->pdo->query('SELECT contacto FROM demo')->fetchAll(\PDO::FETCH_COLUMN));
        foreach ($contactos as $contacto) {
            foreach (['mensaje', 'conversacion', 'consulta', 'pregunta', 'mensaje_visto', 'pendiente'] as $tabla) {
                $columnas = array_column($this->pdo->query("PRAGMA table_info($tabla)")->fetchAll(), 'name');
                if (in_array('contacto', $columnas, true)) {
                    $this->pdo->prepare("DELETE FROM $tabla WHERE contacto = ?")->execute([$contacto]);
                }
            }
        }
        $this->pdo->exec('DELETE FROM demo');
        return count($contactos);
    }

    // ------------------------------------------------------------------ limpieza

    public function limpiar(): void
    {
        // Los chats del panel (tabla mensaje) no se borran: el dueño tiene que poder volver a ver cualquier conversación.
        $this->pdo->prepare('DELETE FROM aviso WHERE creado < ?')->execute([time() - 3 * 86400]);
        $this->pdo->prepare('DELETE FROM mensaje_visto WHERE fecha < ?')->execute([date('Y-m-d H:i:s', time() - 3 * 86400)]);
        $this->pdo->prepare('DELETE FROM pendiente WHERE llegada < ?')->execute([microtime(true) - 86400]);
        $this->pdo->prepare('DELETE FROM foto_cache WHERE expira < ?')->execute([time()]);
    }

    /** Para no avisar dos veces al equipo por lo mismo: ¿hubo ya una consulta igual hace poco? */
    public function consultaReciente(string $contacto, string $tipo, ?int $codigo, int $horas = 6, ?string $detalle = null): bool
    {
        $consulta = $this->pdo->prepare('SELECT 1 FROM consulta WHERE contacto = ? AND tipo = ? AND COALESCE(codigo, 0) = CAST(? AS INTEGER) AND creada > ? AND (? IS NULL OR detalle = ?) LIMIT 1');
        $consulta->execute([$contacto, $tipo, $codigo ?? 0, date('Y-m-d H:i:s', time() - $horas * 3600), $detalle, $detalle]);
        return $consulta->fetchColumn() !== false;
    }
}
