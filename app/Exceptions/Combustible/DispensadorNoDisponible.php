<?php

namespace App\Exceptions\Combustible;

use RuntimeException;

/**
 * El dispensador no se pudo consultar. El mensaje está en español y ya viene
 * limpio (sin token ni URL con credenciales): es seguro mostrarlo o registrarlo.
 */
class DispensadorNoDisponible extends RuntimeException
{
}
