<?php
declare(strict_types=1);

namespace Asistente;

use RuntimeException;

/** Ningún modelo de la lista pudo contestar (cuota agotada, sin conexión, respuesta vacía). */
final class IaNoDisponible extends RuntimeException
{
}
