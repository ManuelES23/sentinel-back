<?php

namespace App\Mail\Transport;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\MessageConverter;
use Symfony\Component\Mime\Part\DataPart;
use Throwable;

/**
 * Envía correo por Microsoft Graph (POST /users/{buzón}/sendMail).
 *
 * Seguridad: TODO lo que falle dentro de doSend() sale como TransportException
 * SIN `previous` (FailoverTransport solo pasa al respaldo con
 * TransportExceptionInterface, y el mensaje de una RequestException trae parte
 * del cuerpo de la respuesta). Ningún mensaje lleva token, secreto ni
 * direcciones de destinatarios.
 */
class GraphTransport extends AbstractTransport
{
    /** Por encima de este JSON (bytes) Graph exige el modo borrador (límite de 4 MB por petición). */
    public const LIMITE_JSON = 3_500_000;

    /** Un adjunto más grande necesitaría una sesión de carga (fuera de alcance). */
    public const LIMITE_ADJUNTO = 3 * 1024 * 1024;

    public const GRAPH = 'https://graph.microsoft.com/v1.0';

    private const FLAGS_JSON = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    public function __construct(
        private readonly GraphTokenProvider $tokens,
        private readonly string $buzon,
        private readonly bool $guardarEnEnviados = true,
        private readonly ?EstadoGraph $estado = null,
    ) {
        parent::__construct();
    }

    public function __toString(): string
    {
        return 'graph';
    }

    protected function doSend(SentMessage $sent): void
    {
        try {
            $email = MessageConverter::toEmail($sent->getOriginalMessage());

            // Antes de codificar nada: un adjunto así de grande necesitaría una sesión de carga.
            foreach ($email->getAttachments() as $parte) {
                if (strlen($parte->getBody()) > self::LIMITE_ADJUNTO) {
                    throw new GraphTransportException(
                        'Un adjunto pesa más de 3 MB; Microsoft Graph necesita una sesión de carga.',
                        'adjunto > 3 MB',
                    );
                }
            }

            $mensaje = $this->mensaje($email, $sent->getEnvelope()->getRecipients());
            $json = $this->codificar([
                'message' => $mensaje,
                'saveToSentItems' => $this->guardarEnEnviados,
            ]);

            if (strlen($json) > self::LIMITE_JSON) {
                $adjuntos = $mensaje['attachments'] ?? [];
                unset($mensaje['attachments']);

                $this->enviarComoBorrador($mensaje, $adjuntos);
            } else {
                // El cuerpo medido es el cuerpo enviado: no se codifica dos veces.
                $this->peticion('POST', $this->rutaBuzon('/sendMail'), $json, [202]);
            }
        } catch (GraphTransportException $e) {
            $this->registrarFallo($e->motivo);

            throw $e;
        } catch (TransportException $e) {
            $this->registrarFallo('error interno');

            throw $e;
        } catch (Throwable $e) {
            $motivo = $e instanceof ConnectionException ? 'conexión' : 'error interno';
            $this->registrarFallo($motivo);

            // Sin `previous`: ver la nota de la clase.
            throw new GraphTransportException('Microsoft Graph: '.$motivo.'.', $motivo);
        }

        $this->registrarExito();
    }

    /**
     * Petición autenticada a Graph. Un 401 olvida el token y reintenta UNA vez.
     * Cualquier respuesta fuera de $exitos lanza GraphTransportException. Un
     * ConnectionException sube tal cual: doSend() lo convierte.
     *
     * @param  array<string, mixed>|string|null  $json  arreglo (se codifica aquí) o JSON ya codificado
     * @param  list<int>  $exitos
     */
    protected function peticion(string $metodo, string $ruta, array|string|null $json, array $exitos): Response
    {
        $cuerpo = is_array($json) ? $this->codificar($json) : $json;

        for ($intento = 1; ; $intento++) {
            $pendiente = Http::withToken($this->tokens->token())
                ->acceptJson()
                ->connectTimeout(5)
                ->timeout(20);

            if ($cuerpo !== null) {
                $pendiente = $pendiente->withBody($cuerpo, 'application/json');
            }

            $respuesta = $pendiente->send($metodo, self::GRAPH.$ruta);

            if (in_array($respuesta->status(), $exitos, true)) {
                return $respuesta;
            }

            if ($respuesta->status() === 401 && $intento === 1) {
                $this->tokens->olvidar();

                continue;
            }

            throw $this->errorDeGraph($respuesta);
        }
    }

    /**
     * Modo borrador (correos de más de LIMITE_JSON): crea el mensaje sin
     * adjuntos, sube un adjunto por petición y lo envía. Tras /send el id del
     * borrador ya no sirve para borrarlo, así que la copia queda siempre en
     * «Elementos enviados» (save_to_sent_items no se aplica aquí).
     *
     * @param  array<string, mixed>  $mensajeSinAdjuntos
     * @param  list<array<string, mixed>>  $adjuntos
     */
    private function enviarComoBorrador(array $mensajeSinAdjuntos, array $adjuntos): void
    {
        $id = $this->peticion('POST', $this->rutaBuzon('/messages'), $mensajeSinAdjuntos, [201])->json('id');

        if (! is_string($id) || $id === '') {
            throw new GraphTransportException('Microsoft Graph no devolvió el id del borrador.', 'borrador sin id');
        }

        $ruta = $this->rutaBuzon('/messages/'.rawurlencode($id));

        try {
            foreach ($adjuntos as $adjunto) {
                $this->peticion('POST', $ruta.'/attachments', $adjunto, [201]);
            }

            $this->peticion('POST', $ruta.'/send', null, [202]);
        } catch (Throwable $e) {
            $this->borrarBorrador($ruta);

            throw $e;
        }
    }

    /** Mejor esfuerzo: un error al borrar nunca reemplaza la excepción original. */
    private function borrarBorrador(string $ruta): void
    {
        try {
            $this->peticion('DELETE', $ruta, null, [204]);
        } catch (Throwable) {
        }
    }

    protected function rutaBuzon(string $sufijo): string
    {
        return '/users/'.rawurlencode($this->buzon).$sufijo;
    }

    /** @param  array<string, mixed>  $datos */
    protected function codificar(array $datos): string
    {
        return json_encode($datos, self::FLAGS_JSON);
    }

    /**
     * @param  list<Address>  $destinatariosEnvelope
     * @return array<string, mixed>
     */
    private function mensaje(Email $email, array $destinatariosEnvelope): array
    {
        $para = $email->getTo();
        $cc = $email->getCc();
        $cco = $email->getBcc();

        $conocidos = [];
        foreach ([$para, $cc, $cco] as $grupo) {
            foreach ($grupo as $direccion) {
                $conocidos[strtolower($direccion->getAddress())] = true;
            }
        }
        foreach ($destinatariosEnvelope as $direccion) {
            if (! isset($conocidos[strtolower($direccion->getAddress())])) {
                $conocidos[strtolower($direccion->getAddress())] = true;
                $cco[] = $direccion;
            }
        }

        $html = $this->comoTexto($email->getHtmlBody());
        if ($html !== null) {
            $html = $this->reemplazarCids($html, $email->getAttachments());
        }
        $texto = $this->comoTexto($email->getTextBody());

        $mensaje = [
            'subject' => (string) $email->getSubject(),
            'body' => $html !== null
                ? ['contentType' => 'HTML', 'content' => $html]
                : ['contentType' => 'Text', 'content' => $texto ?? ''],
            'toRecipients' => $this->destinatarios($para),
        ];

        foreach (['ccRecipients' => $cc, 'bccRecipients' => $cco, 'replyTo' => $email->getReplyTo()] as $clave => $grupo) {
            if ($grupo !== []) {
                $mensaje[$clave] = $this->destinatarios($grupo);
            }
        }

        $remitente = $this->remitente($email);
        if ($remitente !== null) {
            $mensaje['from'] = $remitente;
        }

        $encabezados = [];
        foreach ($email->getHeaders()->all() as $encabezado) {
            if (str_starts_with(strtolower($encabezado->getName()), 'x-')) {
                $encabezados[] = ['name' => $encabezado->getName(), 'value' => $encabezado->getBodyAsString()];
            }
        }
        if ($encabezados !== []) {
            $mensaje['internetMessageHeaders'] = $encabezados;
        }

        $adjuntos = array_map(fn (DataPart $parte) => $this->adjunto($parte), $email->getAttachments());
        if ($adjuntos !== []) {
            $mensaje['attachments'] = $adjuntos;
        }

        return $mensaje;
    }

    /**
     * @param  list<Address>  $direcciones
     * @return list<array{emailAddress: array<string, string>}>
     */
    private function destinatarios(array $direcciones): array
    {
        return array_map(function (Address $direccion) {
            $destino = ['address' => $direccion->getAddress()];
            if ($direccion->getName() !== '') {
                $destino['name'] = $direccion->getName();
            }

            return ['emailAddress' => $destino];
        }, array_values($direcciones));
    }

    /** @return array{emailAddress: array<string, string>}|null */
    private function remitente(Email $email): ?array
    {
        $from = $email->getFrom()[0] ?? null;
        if ($from === null) {
            return null;
        }

        if (strcasecmp($from->getAddress(), $this->buzon) !== 0) {
            // Mandar como otro remitente exigiría el permiso «Send As»: se ignora (sin direcciones en el log).
            Log::info('Correo: el remitente del mensaje no es el buzón de Graph; se envía como el buzón.');

            return null;
        }

        return $this->destinatarios([$from])[0];
    }

    /** @return array<string, mixed> */
    private function adjunto(DataPart $parte): array
    {
        $adjunto = [
            '@odata.type' => '#microsoft.graph.fileAttachment',
            // getFilename(), no getName(): prepareParts() renombra las imágenes incrustadas a «<hex>@symfony».
            'name' => $parte->getFilename() ?? 'adjunto',
            'contentType' => $parte->getMediaType().'/'.$parte->getMediaSubtype(),
            'contentBytes' => base64_encode($parte->getBody()),
        ];

        if ($parte->getDisposition() === 'inline') {
            $adjunto['isInline'] = true;
            $adjunto['contentId'] = $parte->getContentId();
        }

        return $adjunto;
    }

    /**
     * Symfony reescribe «cid:nombre» a «cid:<contentId>» solo al generar el MIME
     * (Email::prepareParts() trabaja con una copia local del HTML), así que el
     * HTML del Email conserva el nombre con que Laravel incrustó la imagen
     * (Message::embedData() devuelve «cid:nombre»). Graph exige que el HTML
     * apunte al contentId del adjunto inline, así que se hace la misma
     * reescritura aquí.
     *
     * @param  list<DataPart>  $adjuntos
     */
    private function reemplazarCids(string $html, array $adjuntos): string
    {
        foreach ($adjuntos as $parte) {
            $nombre = $parte->getFilename();
            if ($parte->getDisposition() !== 'inline' || $nombre === null || $nombre === '' || $nombre === $parte->getContentId()) {
                continue;
            }

            // preg_replace_callback: `$` o `\` del contentId nunca se leen como referencia.
            $contentId = $parte->getContentId();
            $html = preg_replace_callback(
                '/cid:'.preg_quote($nombre, '/').'(?=["\'\s>)\/]|$)/',
                static fn (array $coincidencia) => 'cid:'.$contentId,
                $html,
            ) ?? $html;
        }

        return $html;
    }

    private function comoTexto(mixed $cuerpo): ?string
    {
        if (is_resource($cuerpo)) {
            rewind($cuerpo);

            return (string) stream_get_contents($cuerpo);
        }

        return $cuerpo === null ? null : (string) $cuerpo;
    }

    private function errorDeGraph(Response $respuesta): GraphTransportException
    {
        $estado = $respuesta->status();
        $codigo = $respuesta->json('error.code');
        $texto = $respuesta->json('error.message');

        if (! is_string($codigo) || preg_match('/^[A-Za-z0-9_]{1,64}$/', $codigo) !== 1) {
            return new GraphTransportException("Microsoft Graph respondió HTTP {$estado}.", 'HTTP '.$estado);
        }

        return new GraphTransportException(
            "Microsoft Graph respondió {$codigo} (HTTP {$estado}): ".$this->limpiar(is_string($texto) ? $texto : ''),
            $codigo,
        );
    }

    /** Recorta a 200 caracteres y quita direcciones de correo y caracteres de control. */
    private function limpiar(string $texto): string
    {
        $texto = preg_replace('/[^\s@<>"\']+@[^\s@<>"\']+/u', '[correo]', $texto) ?? '';
        $texto = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $texto) ?? '';

        return mb_substr(trim($texto), 0, 200);
    }

    /** Guardar el estado nunca debe cambiar el resultado del envío ni la excepción. */
    private function registrarFallo(string $motivo): void
    {
        try {
            $this->estado?->fallo($motivo);
        } catch (Throwable) {
        }
    }

    private function registrarExito(): void
    {
        try {
            $this->estado?->exito();
        } catch (Throwable) {
        }
    }
}
