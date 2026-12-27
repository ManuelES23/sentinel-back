<?php

namespace App\Services\Abcsoft;

use RuntimeException;

/**
 * ABCSoft no contestó o la consulta falló. No lleva la excepción original: su mensaje trae el servidor, el usuario
 * y el SQL, y con APP_DEBUG encendido llegaría al navegador.
 */
class AbcsoftNoDisponible extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('ABCSoft no responde. Inténtalo de nuevo en un momento.');
    }
}
