<?php
declare(strict_types=1);

namespace Asistente;

/**
 * Salida a internet (WhatsApp, Groq). Es una interfaz para poder probar todo el asistente
 * con respuestas simuladas, sin mandar mensajes de verdad ni gastar cuota de la IA.
 */
interface Transporte
{
    /**
     * Status 0 = no hubo respuesta (sin conexión, timeout): el cuerpo trae el motivo.
     * @param list<string> $cabeceras "Nombre: valor"
     * @return array{status: int, cuerpo: string, cabeceras: array<string, string>}
     */
    public function enviar(string $metodo, string $url, array $cabeceras = [], ?string $cuerpo = null, int $timeout = 30): array;

    /**
     * Envío multipart (subir una imagen, mandar un audio a transcribir).
     * @param list<string> $cabeceras
     * @param array<string, string> $campos
     * @param array<string, array{0: string, 1: string, 2: string}> $archivos campo => [nombre, mime, bytes]
     * @return array{status: int, cuerpo: string, cabeceras: array<string, string>}
     */
    public function multipart(string $url, array $cabeceras, array $campos, array $archivos, int $timeout = 60): array;
}
