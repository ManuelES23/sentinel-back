<?php

namespace App\Mail\Transport;

use Symfony\Component\Mailer\Exception\TransportException;

/**
 * TransportException con el motivo corto que se guarda en el estado de falla
 * de Graph («ErrorAccessDenied», «HTTP 503», «token: invalid_client»...).
 * Nunca lleva `previous`: el mensaje de una RequestException trae parte del
 * cuerpo de la respuesta.
 */
class GraphTransportException extends TransportException
{
    public function __construct(string $message, public readonly string $motivo)
    {
        parent::__construct($message);
    }
}
