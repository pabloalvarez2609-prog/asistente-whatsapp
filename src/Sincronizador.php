<?php
declare(strict_types=1);

namespace Asistente;

use RuntimeException;

/**
 * Lee la web (2 o 3 veces por día, por cron) y deja la copia que usa el asistente.
 *
 *  - La copia se escribe entera y se reemplaza de golpe: el asistente nunca lee un archivo a medias.
 *  - Si la lectura falla (la web o su base caída), se conserva la copia anterior.
 *  - Si la lectura vuelve sin ninguna propiedad pero antes había, no se pisa: lo más probable es un
 *    error y no que la inmobiliaria haya dado de baja todo.
 *  - Cada corrida anota qué cambió respecto de la anterior (cambios.log).
 */
final class Sincronizador
{
    public function __construct(
        private readonly object $fuente,
        private readonly string $carpeta,
    ) {
    }

    public function rutaCatalogo(): string
    {
        return $this->carpeta . DIRECTORY_SEPARATOR . 'catalogo.json';
    }

    /** @return array{propiedades: int, cambios: list<string>, igual: bool, generado: string} */
    public function ejecutar(bool $forzar = false): array
    {
        if (!is_dir($this->carpeta) && !mkdir($this->carpeta, 0775, true) && !is_dir($this->carpeta)) {
            throw new RuntimeException('No pude crear la carpeta ' . $this->carpeta);
        }

        $nuevo = $this->fuente->leer();
        $previo = $this->leerPrevio();

        if (!$forzar && $previo !== null && $nuevo['propiedades'] === [] && $previo['propiedades'] !== []) {
            throw new RuntimeException(sprintf(
                'La lectura volvió sin propiedades y la copia actual tiene %d: no la piso. Si es real, correr con --forzar.',
                count($previo['propiedades'])
            ));
        }

        $nuevo['generado'] = date('Y-m-d H:i:s');
        $nuevo['huella'] = md5((string) json_encode([$nuevo['negocio'], $nuevo['propiedades']]));
        $igual = $previo !== null && ($previo['huella'] ?? null) === $nuevo['huella'];
        $cambios = $previo === null ? [] : self::comparar($previo, $nuevo);

        if (!$igual) {
            $this->escribir($nuevo, $previo !== null);
        } else {
            // Sin cambios: solo se renueva la hora de la lectura, para saber que el cron sigue andando.
            $previo['generado'] = $nuevo['generado'];
            $this->escribir($previo, false);
        }
        $this->anotar($cambios, count($nuevo['propiedades']), $igual, $previo === null);

        return [
            'propiedades' => count($nuevo['propiedades']),
            'cambios'     => $cambios,
            'igual'       => $igual,
            'primera'     => $previo === null,
            'generado'    => $nuevo['generado'],
        ];
    }

    private function leerPrevio(): ?array
    {
        if (!is_file($this->rutaCatalogo())) {
            return null;
        }
        $datos = json_decode((string) file_get_contents($this->rutaCatalogo()), true);
        return is_array($datos) && isset($datos['propiedades'], $datos['negocio']) ? $datos : null;
    }

    private function escribir(array $datos, bool $guardarAnterior): void
    {
        $destino = $this->rutaCatalogo();
        $temporal = $destino . '.tmp';
        $json = json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (file_put_contents($temporal, $json, LOCK_EX) === false) {
            throw new RuntimeException('No pude escribir ' . $temporal);
        }
        if ($guardarAnterior && is_file($destino)) {
            copy($destino, $this->carpeta . DIRECTORY_SEPARATOR . 'catalogo.anterior.json');
        }
        if (!rename($temporal, $destino)) {
            throw new RuntimeException('No pude reemplazar ' . $destino);
        }
    }

    private function anotar(array $cambios, int $propiedades, bool $igual, bool $primera): void
    {
        $resumen = $primera ? 'primera lectura' : ($igual ? 'sin cambios' : count($cambios) . ' cambios');
        $linea = date('Y-m-d H:i:s') . ' | ' . $propiedades . ' propiedades | ' . $resumen;
        foreach ($cambios as $cambio) {
            $linea .= "\n    - " . $cambio;
        }
        file_put_contents($this->carpeta . DIRECTORY_SEPARATOR . 'cambios.log', $linea . "\n", FILE_APPEND | LOCK_EX);
    }

    /** @return list<string> Qué cambió entre dos lecturas, en palabras. */
    public static function comparar(array $antes, array $ahora): array
    {
        $cambios = [];
        $texto = static fn (array $p): string => '#' . $p['codigo'] . ' ' . $p['titulo'];

        foreach ($ahora['propiedades'] as $codigo => $p) {
            $a = $antes['propiedades'][$codigo] ?? null;
            if ($a === null) {
                $cambios[] = 'Nueva: ' . $texto($p) . ' (' . $p['estado'] . ')';
                continue;
            }
            if ($a['estado'] !== $p['estado']) {
                $cambios[] = $texto($p) . ': estado ' . $a['estado'] . ' → ' . $p['estado'];
            }
            if ((string) $a['precio'] !== (string) $p['precio'] || (string) $a['moneda'] !== (string) $p['moneda']) {
                $cambios[] = $texto($p) . ': precio ' . ($a['precio'] ?? 'sin precio') . ' → ' . ($p['precio'] ?? 'sin precio');
            }
            if (($a['fotos'] ?? []) !== ($p['fotos'] ?? [])) {
                $cambios[] = $texto($p) . ': fotos ' . count($a['fotos'] ?? []) . ' → ' . count($p['fotos'] ?? []);
            }
            foreach (['descripcion', 'caracteristicas', 'requisitos', 'expensas', 'expensas_detalle', 'direccion', 'disponible_desde'] as $campo) {
                if ((string) ($a[$campo] ?? '') !== (string) ($p[$campo] ?? '')) {
                    $cambios[] = $texto($p) . ': cambió ' . $campo;
                }
            }
        }
        foreach ($antes['propiedades'] as $codigo => $p) {
            if (!isset($ahora['propiedades'][$codigo])) {
                $cambios[] = 'Ya no está en la lectura: ' . $texto($p);
            }
        }
        foreach ($ahora['negocio']['config'] as $clave => $dato) {
            if (($antes['negocio']['config'][$clave]['valor'] ?? null) !== $dato['valor']) {
                $cambios[] = 'Configuración "' . $clave . '" cambió';
            }
        }
        foreach (['servicios', 'faq', 'puntos'] as $bloque) {
            if (($antes['negocio'][$bloque] ?? []) !== $ahora['negocio'][$bloque]) {
                $cambios[] = 'Cambió el bloque "' . $bloque . '"';
            }
        }
        return $cambios;
    }
}
