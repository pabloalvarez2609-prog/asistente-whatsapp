<?php
declare(strict_types=1);

namespace Asistente;

use Closure;
use Throwable;

/**
 * Órdenes que da el equipo escribiéndole al número del asistente ("actualizar", "estado").
 * Solo las atiende si quien escribe está en la lista de equipo; a los demás los atiende el asistente normal.
 */
final class Comandos
{
    /**
     * @param list<string> $equipo Números autorizados
     * @param Closure(): array{propiedades: int, cambios: list<string>, igual: bool, primera: bool} $sincronizar Lee la web ahora
     * @param Closure(): Instantanea $copia La copia actual de la web
     */
    public function __construct(
        private readonly WhatsApp $whatsapp,
        private readonly Almacen $almacen,
        private readonly array $equipo,
        private readonly Closure $sincronizar,
        private readonly Closure $copia,
    ) {
    }

    /** @param list<array{id: string, tipo: string, texto: ?string, media_id: ?string}> $entrantes @return bool true si era una orden y ya se contestó */
    public function atiende(string $contacto, array $entrantes): bool
    {
        if (count($entrantes) !== 1 || $entrantes[0]['tipo'] !== 'text' || !$this->esDelEquipo($contacto)) {
            return false;
        }
        $orden = self::normalizar((string) $entrantes[0]['texto']);
        if (in_array($orden, ['actualizar', 'actualizar ahora', 'actualiza', 'actualizalo'], true)) {
            $this->whatsapp->enviarTexto($contacto, $this->actualizar());
            return true;
        }
        if ($orden === 'estado') {
            $this->whatsapp->enviarTexto($contacto, $this->estado());
            return true;
        }
        return false;
    }

    private function esDelEquipo(string $contacto): bool
    {
        // Se comparan los últimos 10 dígitos: 5493420000001 y 543420000001 son la misma persona.
        $clave = substr(Util::soloDigitos($contacto), -10);
        foreach ($this->equipo as $numero) {
            if ($clave !== '' && substr(Util::soloDigitos($numero), -10) === $clave) {
                return true;
            }
        }
        return false;
    }

    private function actualizar(): string
    {
        try {
            $resultado = ($this->sincronizar)();
        } catch (Throwable $error) {
            Util::registrar('errores', 'actualizar a pedido: ' . $error->getMessage());
            return 'No pude leer la web ahora. Sigo con la información de la última lectura (' . ($this->copia)()->haceCuanto() . ').';
        }
        $cambios = count($resultado['cambios']);
        return 'Listo, ya leí la web: ' . $resultado['propiedades'] . ' propiedades'
            . ($resultado['igual'] ? ', sin cambios desde la última vez.' : ($cambios > 0 ? ", $cambios cambios." : '.'));
    }

    private function estado(): string
    {
        $datos = ($this->copia)();
        $pasadas = count($this->almacen->consultas());
        return 'Leí la web ' . $datos->haceCuanto() . ': ' . $datos->cantidadPublicadas() . ' propiedades publicadas. Consultas pasadas al equipo hasta ahora: ' . $pasadas . '.';
    }

    private static function normalizar(string $texto): string
    {
        $texto = mb_strtolower(trim($texto));
        return trim(preg_replace('/[^a-z ]+/', '', strtr($texto, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u'])) ?? '');
    }
}
