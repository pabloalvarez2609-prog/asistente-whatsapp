<?php
declare(strict_types=1);

namespace Asistente;

/**
 * Cambios sencillos en la web (estado y precio de una propiedad, expensas, destacada, descripción) que el asistente hace
 * a pedido de un dueño o administrador, ya confirmados por él en el chat. La web los valida con las mismas reglas del panel.
 * Config: web_api.url (la dirección de la web, sin barra final) y web_api.clave (la misma que la web tiene en api.clave).
 */
final class WebApi
{
    public function __construct(
        private readonly Transporte $http,
        private readonly string $url,
        private readonly string $clave,
    ) {
    }

    public function configurada(): bool
    {
        return $this->url !== '' && $this->clave !== '';
    }

    /**
     * @param 'estado'|'precio'|'campo' $accion
     * @param array<string, mixed> $cuerpo
     * @return array{status: int, datos: array<string, mixed>} status 0 si no se pudo conectar
     */
    public function pedir(string $accion, array $cuerpo): array
    {
        if (!$this->configurada()) {
            return ['status' => 503, 'datos' => ['error' => 'apagada', 'mensaje' => 'El acceso a la web no está configurado.']];
        }
        $respuesta = $this->http->enviar(
            'POST',
            rtrim($this->url, '/') . '/api/asistente/' . $accion,
            ['X-Asistente-Key: ' . $this->clave, 'Content-Type: application/json', 'Accept: application/json'],
            json_encode($cuerpo, JSON_UNESCAPED_UNICODE),
            20
        );
        if ($respuesta['status'] === 0) {
            return ['status' => 0, 'datos' => ['error' => 'sin_conexion', 'mensaje' => 'No se pudo conectar con la web.']];
        }
        $datos = json_decode($respuesta['cuerpo'], true);
        return ['status' => $respuesta['status'], 'datos' => is_array($datos) ? $datos : ['error' => 'respuesta', 'mensaje' => 'La web contestó algo inesperado.']];
    }
}
