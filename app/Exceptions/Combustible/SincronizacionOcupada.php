<?php

namespace App\Exceptions\Combustible;

use RuntimeException;

/** Ya hay una sincronización con el dispensador en curso (no se corren dos a la vez). */
class SincronizacionOcupada extends RuntimeException
{
}
