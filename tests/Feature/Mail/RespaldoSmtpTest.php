<?php

namespace Tests\Feature\Mail;

use App\Mail\PruebaConfiguracionCorreo;
use App\Services\MailSettings;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\TestCase;

/**
 * Respaldo de punta a punta: la cadena sentinel_failover (Graph → SMTP) con
 * Graph simulado por Http::fake() y un SMTP en memoria. NUNCA el SMTP real.
 */
class RespaldoSmtpTest extends TestCase
{
    use RefreshDatabase;

    private const SEND_MAIL = 'graph.microsoft.com/v1.0/users/*/sendMail';

    /** @var array<int, SentMessage> */
    public array $memoria = [];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();

        // SMTP en memoria: registra cada SentMessage y no sale a ninguna red.
        $prueba = $this;
        Mail::extend('memoria', fn () => new class($prueba) extends AbstractTransport
        {
            public function __construct(private RespaldoSmtpTest $prueba)
            {
                parent::__construct();
            }

            protected function doSend(SentMessage $message): void
            {
                $this->prueba->memoria[] = $message;
            }

            public function __toString(): string
            {
                return 'memoria://';
            }
        });

        config(['services.microsoft_mail' => ['tenant_id' => 't', 'client_id' => 'c', 'client_secret' => 'SECRETO-XYZ']]);
        app(SettingsService::class)->update([
            'mail.enabled' => true,
            'mail.host' => 'smtp.example.com',
            'mail.port' => 465,
            'mail.encryption' => 'ssl',
            'mail.username' => 'usuario',
            'mail.password' => 'secreta',
            'mail.from_address' => 'sistema@example.com',
            'mail.from_name' => 'Sentinel',
            'mail.transport' => 'graph',
        ]);
        app(MailSettings::class)->apply();

        // Después de apply(): el SMTP real nunca se usa.
        config(['mail.mailers.smtp.transport' => 'memoria']);
        Mail::purge('smtp');
        Mail::purge('sentinel_failover');
    }

    private function token(): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response(['access_token' => 'tok', 'expires_in' => 3600]);
    }

    public function test_la_cadena_esta_armada_con_el_smtp_en_memoria(): void
    {
        $this->assertSame('sentinel_failover', config('mail.default'));
        $this->assertSame('memoria', config('mail.mailers.smtp.transport'));
    }

    public function test_graph_503_cae_a_smtp_y_registra_falla(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => $this->token(),
            self::SEND_MAIL => Http::response('', 503),
        ]);

        Mail::to('a@example.com')->send(new PruebaConfiguracionCorreo);

        $this->assertCount(1, $this->memoria);
        $this->assertSame('HTTP 503', app(SettingsService::class)->graphFalla()['motivo']);
    }

    public function test_conexion_caida_cae_a_smtp(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => $this->token(),
            self::SEND_MAIL => fn () => throw new ConnectionException('cURL error 28: timeout'),
        ]);

        Mail::to('a@example.com')->send(new PruebaConfiguracionCorreo);

        $this->assertCount(1, $this->memoria);
    }

    public function test_graph_ok_no_usa_smtp(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => $this->token(),
            self::SEND_MAIL => Http::response('', 202),
        ]);

        Mail::to('a@example.com')->send(new PruebaConfiguracionCorreo);

        $this->assertCount(0, $this->memoria);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMail'));
        $this->assertNull(app(SettingsService::class)->graphFalla());
    }
}
