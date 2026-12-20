<?php

namespace App\Mail\Compras;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Invitación a un proveedor para que capture su cotización en el enlace público. */
final class SolicitudCotizacionMail extends Mailable
{
    public function __construct(
        public string $asunto,
        public string $mensaje,
        public string $enlace,
        public string $empresa,
        public string $folio,
        public string $fechaLimite,
        public string $remitente,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->asunto);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.solicitud-cotizacion', with: [
            'mensaje' => $this->mensaje,
            'enlace' => $this->enlace,
            'empresa' => $this->empresa,
            'folio' => $this->folio,
            'fechaLimite' => $this->fechaLimite,
            'remitente' => $this->remitente,
        ]);
    }
}
