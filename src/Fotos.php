<?php
declare(strict_types=1);

namespace Asistente;

/**
 * Fotos de las propiedades. La web las guarda en WebP y WhatsApp solo acepta JPG o PNG: se convierten
 * una vez, se suben a WhatsApp y se reutiliza el id (WhatsApp las guarda unos 30 días).
 */
final class Fotos
{
    private const ANCHO_MAXIMO = 1280;

    /**
     * @param string|null $carpeta Ruta de uploads/propiedades de la web si el asistente está en el mismo hosting
     *                              (se leen del disco, sin pasar por internet). Si no, se bajan de la dirección pública.
     */
    public function __construct(
        private readonly Transporte $http,
        private readonly Almacen $almacen,
        private readonly WhatsApp $whatsapp,
        private readonly string $urlBase,
        private readonly ?string $carpeta = null,
    ) {
    }

    /** @return string|null id de la imagen en WhatsApp, o null si no se pudo preparar */
    public function idMedia(int $codigo, string $archivo): ?string
    {
        $clave = $codigo . '/' . $archivo;
        if (($id = $this->almacen->fotoMedia($clave)) !== null) {
            return $id;
        }
        $origen = $this->leer($codigo, $archivo);
        $jpg = $origen === null ? null : self::aJpg($origen);
        if ($jpg === null) {
            Util::registrar('fotos', "no se pudo preparar la foto $clave");
            return null;
        }
        $id = $this->whatsapp->subirImagen($jpg, 'image/jpeg');
        if ($id !== null) {
            $this->almacen->guardarFotoMedia($clave, $id);
        }
        return $id;
    }

    /** La foto como JPG chico (768 px de ancho) para que la mire la IA; null si no se pudo leer. */
    public function paraVision(int $codigo, string $archivo): ?string
    {
        $origen = $this->leer($codigo, $archivo);
        $imagen = $origen === null ? false : @imagecreatefromstring($origen);
        if ($imagen === false) {
            return null;
        }
        if (imagesx($imagen) > 768) {
            $imagen = imagescale($imagen, 768) ?: $imagen;
        }
        ob_start();
        imagejpeg($imagen, null, 80);
        $jpg = (string) ob_get_clean();
        return $jpg === '' ? null : $jpg;
    }

    private function leer(int $codigo, string $archivo): ?string
    {
        $relativa = $codigo . '/' . $archivo . '-grande.webp';
        if ($this->carpeta !== null) {
            $ruta = rtrim($this->carpeta, '/') . '/' . $relativa;
            return is_file($ruta) ? (string) file_get_contents($ruta) : null;
        }
        $respuesta = $this->http->enviar('GET', rtrim($this->urlBase, '/') . '/uploads/propiedades/' . $relativa, [], null, 20);
        return $respuesta['status'] === 200 && $respuesta['cuerpo'] !== '' ? $respuesta['cuerpo'] : null;
    }

    private static function aJpg(string $bytes): ?string
    {
        $imagen = @imagecreatefromstring($bytes);
        if ($imagen === false) {
            return null;
        }
        if (imagesx($imagen) > self::ANCHO_MAXIMO) {
            $imagen = imagescale($imagen, self::ANCHO_MAXIMO) ?: $imagen;
        }
        ob_start();
        imagejpeg($imagen, null, 85);
        $jpg = (string) ob_get_clean();
        return $jpg === '' ? null : $jpg;
    }
}
