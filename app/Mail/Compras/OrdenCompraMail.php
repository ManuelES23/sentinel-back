<?php

namespace App\Mail\Compras;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** La orden de compra autorizada, con su PDF, para el proveedor. */
final class OrdenCompraMail extends Mailable
{
    /** @param string|null $pdf Bytes del PDF; null en la vista previa (no se genera). */
    public function __construct(
        public string $asunto,
        public string $mensaje,
        public string $empresa,
        public string $folio,
        public string $remitente,
        public ?string $pdf = null,
        public ?string $nombreArchivo = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->asunto);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.orden-compra', with: [
            'mensaje' => $this->mensaje,
            'empresa' => $this->empresa,
            'folio' => $this->folio,
            'remitente' => $this->remitente,
            'nombreArchivo' => $this->nombreArchivo,
        ]);
    }

    public function attachments(): array
    {
        if ($this->pdf === null || $this->nombreArchivo === null) {
            return [];
        }

        return [Attachment::fromData(fn () => $this->pdf, $this->nombreArchivo)->withMime('application/pdf')];
    }
}
