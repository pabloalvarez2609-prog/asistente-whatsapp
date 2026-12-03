<?php
declare(strict_types=1);

namespace Asistente;

use PDO;

/**
 * Lee el catálogo de la web desde su base MySQL. SOLO LECTURA: la conexión se abre con
 * la sesión en modo "read only", así que aunque hubiera un error en este código, el
 * servidor rechazaría cualquier INSERT, UPDATE o DELETE. La web no se toca.
 *
 * Se usa desde el sincronizador (cron, 2 o 3 veces por día). El asistente nunca consulta
 * la base de la web cuando un cliente escribe: trabaja sobre la copia que deja esta lectura.
 */
final class FuenteBaseWeb
{
    private const SELECT = 'SELECT p.*, t.nombre AS tipo, t.es_comercial, z.nombre AS zona
                              FROM propiedad p
                              JOIN tipo_propiedad t ON t.id_tipo = p.id_tipo
                              LEFT JOIN zona z ON z.id_zona = p.id_zona';

    public function __construct(
        private readonly PDO $pdo,
        private readonly int $diasCerradas = 30,
        bool $soloLectura = true,
    ) {
        if ($soloLectura) {
            $this->pdo->exec('SET SESSION TRANSACTION READ ONLY');
        }
    }

    /** @param array{host: string, puerto?: int, nombre: string, usuario: string, clave: string} $db */
    public static function conectar(array $db): PDO
    {
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $db['host'], $db['puerto'] ?? 3306, $db['nombre']),
            $db['usuario'],
            $db['clave'],
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_TIMEOUT            => 15,
            ]
        );
        $pdo->exec("SET time_zone = '-03:00'");
        return $pdo;
    }

    /**
     * Todo lo que el asistente necesita saber, en una sola lectura consistente.
     * @return array{negocio: array, propiedades: array<int, array>}
     */
    public function leer(): array
    {
        $propia = !$this->pdo->inTransaction();
        if ($propia) {
            $this->pdo->beginTransaction(); // una foto coherente: ninguna tabla cambia a mitad de lectura
        }
        try {
            $propiedades = $this->propiedades();
            return [
                'negocio'     => [
                    'config'    => $this->configuracion(),
                    'servicios' => $this->pdo->query('SELECT titulo, descripcion FROM servicio WHERE activo = 1 ORDER BY orden, id_servicio')->fetchAll(),
                    'faq'       => $this->pdo->query('SELECT pregunta, respuesta FROM faq WHERE activo = 1 ORDER BY orden, id_faq')->fetchAll(),
                    'puntos'    => $this->pdo->query('SELECT nombre, categoria, latitud, longitud FROM punto_interes WHERE activo = 1 ORDER BY nombre')->fetchAll(),
                ],
                'propiedades' => $propiedades,
            ];
        } finally {
            if ($propia) {
                $this->pdo->rollBack(); // solo se leyó: no hay nada que confirmar
            }
        }
    }

    /** @return array<int, array<string, mixed>> codigo => fila, con sus fotos. */
    private function propiedades(): array
    {
        // Publicadas, cerradas hace poco y pausadas: las pausadas no se ofrecen, pero se guardan
        // para poder avisar a un cliente que la propiedad de la que hablaban dejó de estar publicada.
        $consulta = $this->pdo->prepare(self::SELECT . " WHERE p.eliminado_en IS NULL AND (
                p.estado IN ('disponible', 'reservado', 'pausado')
                OR (p.estado IN ('alquilado', 'vendido') AND p.fecha_cierre >= DATE_SUB(NOW(), INTERVAL ? DAY))
            ) ORDER BY p.operacion, t.orden, p.codigo");
        $consulta->bindValue(1, $this->diasCerradas, PDO::PARAM_INT);
        $consulta->execute();

        $propiedades = [];
        foreach ($consulta->fetchAll() as $fila) {
            $fila['fotos'] = [];
            $fila['url'] = '/propiedad/' . $fila['slug']; // la web ya no muestra el código en la dirección
            $propiedades[(int) $fila['codigo']] = $fila;
        }

        $fotos = $this->pdo->query('SELECT p.codigo, f.archivo FROM foto f JOIN propiedad p ON p.id_propiedad = f.id_propiedad
                                      WHERE p.eliminado_en IS NULL ORDER BY p.codigo, f.orden, f.id_foto');
        foreach ($fotos->fetchAll() as $foto) {
            if (isset($propiedades[(int) $foto['codigo']])) {
                $propiedades[(int) $foto['codigo']]['fotos'][] = (string) $foto['archivo'];
            }
        }
        return $propiedades;
    }

    /** @return array<string, array{valor: string, descripcion: string}> */
    private function configuracion(): array
    {
        $salida = [];
        foreach ($this->pdo->query('SELECT clave, valor, COALESCE(descripcion, clave) AS descripcion FROM configuracion ORDER BY clave')->fetchAll() as $fila) {
            $salida[(string) $fila['clave']] = ['valor' => (string) $fila['valor'], 'descripcion' => (string) $fila['descripcion']];
        }
        return $salida;
    }
}
