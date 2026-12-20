<?php

namespace App\Exceptions\Combustible;

use RuntimeException;

/**
 * La base de la versión vieja no se pudo leer. El mensaje está en español y ya viene limpio
 * (sin servidor, base, usuario ni el error crudo del driver): es seguro mostrarlo o registrarlo.
 */
class LegacyNoDisponible extends RuntimeException
{
}
