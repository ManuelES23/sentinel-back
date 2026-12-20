<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Aplica la configuración de correo de /admin/settings sobre config('mail').
 * Si está desactivada, el sistema sigue usando lo que diga .env.
 *
 * Canales: SMTP, Microsoft Graph, o la cadena Graph → SMTP (respaldo automático).
 */
class MailSettings
{
    /** Mailer que prueba Graph y, si falla, SMTP. */
    public const MAILER_RESPALDO = 'sentinel_failover';

    public function __construct(private SettingsService $settings)
    {
    }

    public function apply(): void
    {
        $s = $this->settings->all();

        if (! $s['mail.enabled']) {
            return;
        }

        $cifrado = $s['mail.encryption'];
        $hayHost = $s['mail.host'] !== '';

        config([
            'mail.mailers.smtp.scheme' => $cifrado === 'ssl' ? 'smtps' : 'smtp',
            'mail.mailers.smtp.host' => $s['mail.host'],
            'mail.mailers.smtp.port' => $s['mail.port'],
            'mail.mailers.smtp.username' => $s['mail.username'] !== '' ? $s['mail.username'] : null,
            'mail.mailers.smtp.password' => $s['mail.password'] !== '' ? $s['mail.password'] : null,
            'mail.mailers.smtp.timeout' => 10,
            'mail.mailers.smtp.auto_tls' => $cifrado !== 'none',
            'mail.mailers.smtp.require_tls' => $cifrado === 'tls',
            'mail.from.address' => $s['mail.from_address'],
            'mail.from.name' => $s['mail.from_name'],
        ]);

        $graph = [
            'transport' => 'graph',
            'tenant_id' => config('services.microsoft_mail.tenant_id'),
            'client_id' => config('services.microsoft_mail.client_id'),
            'client_secret' => config('services.microsoft_mail.client_secret'),
            'mailbox' => $s['mail.from_address'],
            'save_to_sent_items' => true,
            'registrar_estado' => true,
        ];

        // graph_prueba: igual, pero el correo de prueba no escribe ni borra el estado de fallo.
        config([
            'mail.mailers.graph' => $graph,
            'mail.mailers.graph_prueba' => ['registrar_estado' => false] + $graph,
        ]);

        $default = 'smtp';

        if ($s['mail.transport'] === 'graph') {
            if (! $this->settings->graphListo()) {
                // Alguien vació el .env: no se deja al sistema sin correo.
                Log::warning('Correo: se eligió Graph pero faltan credenciales en el servidor; se usa SMTP.');
            } elseif ($s['mail.smtp_fallback'] && $hayHost) {
                // Sin retry_after: Laravel lo lee del último mailer hijo (smtp), y el
                // valor por defecto basta.
                config(['mail.mailers.'.self::MAILER_RESPALDO => [
                    'transport' => 'failover',
                    'mailers' => ['graph', 'smtp'],
                ]]);
                $default = self::MAILER_RESPALDO;
            } else {
                $default = 'graph';
            }
        }

        config(['mail.default' => $default]);

        // Descarta los mailers ya resueltos para que usen los valores nuevos.
        foreach (['smtp', 'graph', 'graph_prueba', self::MAILER_RESPALDO] as $mailer) {
            Mail::purge($mailer);
        }
    }
}
