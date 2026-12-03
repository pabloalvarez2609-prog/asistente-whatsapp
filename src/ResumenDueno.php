<?php
declare(strict_types=1);

namespace Asistente;

/**
 * Lo que se le cuenta a los dueños: los números de alquileres y ventas cerrados, las consultas que siguen
 * pendientes y el resumen de cada mañana. También es el contexto con el que el asistente les contesta cuando
 * le escriben ("ChatDueno").
 */
final class ResumenDueno
{
    private const TIPOS = ['visita' => 'visitas pedidas', 'derivacion' => 'pedidos de contacto'];

    public function __construct(private readonly Almacen $almacen, private readonly Instantanea $datos)
    {
    }

    /** Anota los cierres que haya en la copia de la web (se corre a diario, antes de que salgan de la copia). */
    public function actualizarCierres(): int
    {
        return $this->almacen->registrarCierres($this->datos->propiedades());
    }

    /** Números para el chat con los dueños: propiedades, cierres del mes, consultas y charlas. */
    public function numeros(int $ahora): string
    {
        $this->actualizarCierres();
        $mes = date('Y-m-01', $ahora);
        $mesAnterior = date('Y-m-01', strtotime($mes . ' -1 month'));
        $hace7 = date('Y-m-d', $ahora - 7 * 86400);
        $lineas = ['Propiedades publicadas hoy: ' . $this->datos->cantidadPublicadas() . ' (' . $this->porOperacion() . ').'];
        $lineas[] = 'Cerrados este mes (' . self::mesEn($mes) . '): ' . $this->cierres($this->almacen->cierresDesde($mes)) . '.';
        $lineas[] = 'Cerrados el mes anterior (' . self::mesEn($mesAnterior) . '): ' . $this->cierres($this->almacen->cierresDesde($mesAnterior, date('Y-m-d', strtotime($mes . ' -1 day')))) . '. (El registro empieza cuando se activó el asistente.)';
        $lineas[] = 'Cerrados en los últimos 7 días: ' . $this->cierres($this->almacen->cierresDesde($hace7)) . '.';
        $lineas[] = 'Consultas que pasó el asistente en los últimos 7 días: ' . $this->consultas($this->almacen->consultasDesde(date('Y-m-d 00:00:00', $ahora - 7 * 86400))) . '; en lo que va del mes: ' . $this->consultas($this->almacen->consultasDesde($mes . ' 00:00:00')) . '.';
        $lineas[] = 'Personas que escribieron por primera vez: ' . $this->almacen->conversacionesNuevasDesde(date('Y-m-d 00:00:00', $ahora - 7 * 86400)) . ' en los últimos 7 días, ' . $this->almacen->conversacionesNuevasDesde($mes . ' 00:00:00') . ' en el mes.';
        return implode("\n", $lineas);
    }

    /** Consultas que nadie marcó como atendidas, para el chat con los dueños. */
    public function pendientes(int $ahora): string
    {
        $filas = $this->almacen->consultasPendientes();
        if ($filas === []) {
            return 'No hay consultas pendientes.';
        }
        $lineas = [];
        foreach ($filas as $f) {
            $propiedad = $f['codigo'] !== null && ($fila = $this->datos->propiedad((int) $f['codigo'])) !== null ? ' | #' . $f['codigo'] . ' ' . $fila['titulo'] : '';
            $lineas[] = '#' . $f['id'] . ' ' . ($f['tipo'] === 'visita' ? 'VISITA' : 'CONTACTO') . ' | ' . ($f['nombre'] ?: 'sin nombre') . ' (+' . $f['contacto'] . ')' . $propiedad
                . ' | ' . str_replace("\n", ' / ', (string) $f['detalle']) . ' | hace ' . self::hace($ahora - (int) strtotime((string) $f['creada']));
        }
        $total = $this->almacen->totalConsultasPendientes();
        return implode("\n", $lineas) . ($total > count($lineas) ? "\n(y " . ($total - count($lineas)) . ' más antiguas)' : '');
    }

    /** Datos que se les preguntó a los dueños y siguen sin respuesta. */
    public function preguntasAbiertas(): string
    {
        $lineas = [];
        foreach ($this->almacen->preguntasAbiertas() as $p) {
            $lineas[] = '- ' . ($p['codigo'] !== null ? 'propiedad #' . $p['codigo'] : 'consulta general') . ': ' . $p['tema'] . ' (' . count($this->almacen->clientesEsperando($p['id'])) . ' cliente/s esperando)';
        }
        return $lineas === [] ? 'No hay datos pendientes.' : implode("\n", $lineas);
    }

    /**
     * El resumen de la mañana. null si no hay nada para contar (no se molesta a los dueños por nada).
     * Los cierres nuevos se cuentan una sola vez.
     */
    public function diario(int $ahora): ?string
    {
        $this->actualizarCierres();
        $nuevos = $this->almacen->cierresSinAvisar();
        $pendientes = $this->almacen->totalConsultasPendientes();
        $abiertas = $this->almacen->preguntasAbiertas();
        if ($nuevos === [] && $pendientes === 0 && $abiertas === []) {
            return null;
        }
        $lineas = ['☀️ Buen día. Esto hay hoy:'];
        if ($pendientes > 0) {
            $lineas[] = '• Consultas sin atender: ' . $pendientes . "\n" . $this->pendientes($ahora);
        }
        if ($abiertas !== []) {
            $lineas[] = '• Datos que me faltan para contestarle a clientes:' . "\n" . $this->preguntasAbiertas();
        }
        if ($nuevos !== []) {
            $lineas[] = '• Se cerraron desde el último resumen: ' . $this->detalleCierres($nuevos);
            $lineas[] = '• Este mes: ' . $this->cierres($this->almacen->cierresDesde(date('Y-m-01', $ahora)));
        }
        $lineas[] = 'Escribime por acá para ver los números, los pendientes, o para decirme que ya atendiste algo.';
        $this->almacen->marcarCierresAvisados();
        return implode("\n", $lineas);
    }

    // ------------------------------------------------------------------

    private function porOperacion(): string
    {
        $cuenta = ['alquiler' => 0, 'venta' => 0];
        foreach ($this->datos->propiedades() as $p) {
            if (in_array($p['estado'], ['disponible', 'reservado'], true) && isset($cuenta[$p['operacion']])) {
                $cuenta[$p['operacion']]++;
            }
        }
        return $cuenta['alquiler'] . ' en alquiler, ' . $cuenta['venta'] . ' en venta';
    }

    /** @param list<array{operacion: string, precio: ?float, moneda: ?string}> $cierres */
    private function cierres(array $cierres): string
    {
        if ($cierres === []) {
            return 'ninguno';
        }
        $partes = [];
        foreach (['alquiler' => ['alquiler', 'alquileres'], 'venta' => ['venta', 'ventas']] as $operacion => [$singular, $plural]) {
            $delTipo = array_values(array_filter($cierres, static fn (array $c): bool => $c['operacion'] === $operacion));
            if ($delTipo === []) {
                continue;
            }
            $montos = [];
            foreach ($delTipo as $c) {
                if ($c['precio'] !== null && $c['precio'] > 0 && $c['moneda'] !== null) {
                    $montos[$c['moneda']] = ($montos[$c['moneda']] ?? 0.0) + $c['precio'];
                }
            }
            $suma = [];
            foreach ($montos as $moneda => $total) {
                $suma[] = ($moneda === 'USD' ? 'U$S' : '$') . ' ' . Util::numero($total) . ($operacion === 'alquiler' ? '/mes en total' : ' en total');
            }
            $partes[] = count($delTipo) . ' ' . (count($delTipo) === 1 ? $singular : $plural) . ($suma !== [] ? ' (' . implode(' y ', $suma) . ')' : '');
        }
        return implode(', ', $partes);
    }

    /** @param list<array{codigo: int, estado: string, titulo: string, precio: ?float, moneda: ?string, operacion: string}> $cierres */
    private function detalleCierres(array $cierres): string
    {
        return implode('; ', array_map(static fn (array $c): string => ($c['estado'] === 'alquilado' ? 'alquiler' : 'venta') . ' #' . $c['codigo'] . ' ' . $c['titulo']
            . ($c['precio'] !== null && $c['precio'] > 0 && $c['moneda'] !== null ? ' (' . ($c['moneda'] === 'USD' ? 'U$S' : '$') . ' ' . Util::numero($c['precio']) . ')' : ''), $cierres));
    }

    /** @param array<string, int> $porTipo */
    private function consultas(array $porTipo): string
    {
        $partes = [];
        foreach (self::TIPOS as $tipo => $nombre) {
            $partes[] = ($porTipo[$tipo] ?? 0) . ' ' . $nombre;
        }
        return implode(', ', $partes);
    }

    private static function mesEn(string $fecha): string
    {
        $meses = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
        return $meses[(int) substr($fecha, 5, 2) - 1] . ' ' . substr($fecha, 0, 4);
    }

    private static function hace(int $segundos): string
    {
        return match (true) {
            $segundos < 3600 => max(1, intdiv($segundos, 60)) . ' min',
            $segundos < 86400 => intdiv($segundos, 3600) . ' h',
            default => intdiv($segundos, 86400) . ' días',
        };
    }
}
