<?php

namespace Tests\Feature\Admin;

use App\Mail\PruebaConfiguracionCorreo;
use App\Models\ActivityLog;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\MailSettings;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\TestCase;

class MailSettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    /** @var array<int, SentMessage> SMTP en memoria (nunca el SMTP real). */
    public array $memoria = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        // Aislar las pruebas del .env local: sin credenciales de Graph salvo que la prueba las ponga.
        config(['services.microsoft_mail' => ['tenant_id' => null, 'client_id' => null, 'client_secret' => null]]);
        $this->admin = User::factory()->create(['role' => 'admin', 'email' => 'admin@x.com']);
    }

    private function activarSmtp(array $extra = []): void
    {
        app(SettingsService::class)->update(array_merge([
            'mail.enabled' => true,
            'mail.host' => 'smtp.x.com',
            'mail.port' => 465,
            'mail.encryption' => 'ssl',
            'mail.username' => 'usuario',
            'mail.password' => 'secreta',
            'mail.from_address' => 'no-reply@x.com',
            'mail.from_name' => 'Sentinel',
        ], $extra));
    }

    public function test_desactivado_no_toca_la_configuracion(): void
    {
        $antes = config('mail.default');

        app(MailSettings::class)->apply();

        $this->assertSame($antes, config('mail.default'));
    }

    public function test_activado_aplica_la_configuracion_smtp(): void
    {
        $this->activarSmtp();

        app(MailSettings::class)->apply();

        $this->assertSame('smtp', config('mail.default'));
        $this->assertSame('smtp.x.com', config('mail.mailers.smtp.host'));
        $this->assertSame(465, config('mail.mailers.smtp.port'));
        $this->assertSame('smtps', config('mail.mailers.smtp.scheme'));
        $this->assertSame('usuario', config('mail.mailers.smtp.username'));
        $this->assertSame('secreta', config('mail.mailers.smtp.password'));
        $this->assertSame(10, config('mail.mailers.smtp.timeout'));
        $this->assertSame('no-reply@x.com', config('mail.from.address'));
        $this->assertSame('Sentinel', config('mail.from.name'));
    }

    public function test_cifrado_ninguno_desactiva_tls_automatico(): void
    {
        $this->activarSmtp(['mail.encryption' => 'none', 'mail.port' => 25]);

        app(MailSettings::class)->apply();

        $this->assertSame('smtp', config('mail.mailers.smtp.scheme'));
        $this->assertFalse(config('mail.mailers.smtp.auto_tls'));
    }

    public function test_cifrado_tls_activa_starttls_obligatorio(): void
    {
        $this->activarSmtp(['mail.encryption' => 'tls', 'mail.port' => 587]);

        app(MailSettings::class)->apply();

        $this->assertSame('smtp', config('mail.mailers.smtp.scheme'));
        $this->assertTrue(config('mail.mailers.smtp.auto_tls'));
        $this->assertTrue(config('mail.mailers.smtp.require_tls'));
    }

    public function test_correo_de_prueba_con_smtp_desactivado_da_422(): void
    {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/admin/settings/mail/test')
            ->assertStatus(422)
            ->assertJsonPath('message', 'Activa y guarda la configuración SMTP antes de probarla.');
    }

    public function test_correo_de_prueba_se_envia_al_admin_por_defecto(): void
    {
        $this->activarSmtp();
        Mail::fake();
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/admin/settings/mail/test')
            ->assertOk()
            ->assertJsonPath('message', 'Correo de prueba enviado a admin@x.com por SMTP.');

        Mail::assertSent(PruebaConfiguracionCorreo::class, fn ($m) => $m->hasTo('admin@x.com'));
        $log = ActivityLog::where('action', 'mail_test')->sole();
        $this->assertSame(['to' => 'admin@x.com', 'via' => 'smtp', 'ok' => true], $log->new_values);
    }

    public function test_correo_de_prueba_a_otro_destinatario_y_validacion(): void
    {
        $this->activarSmtp();
        Mail::fake();
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/admin/settings/mail/test', ['to' => 'no-es-correo'])
            ->assertStatus(422)->assertJsonValidationErrors('to');

        $this->postJson('/api/admin/settings/mail/test', ['to' => 'otro@x.com'])->assertOk();
        Mail::assertSent(PruebaConfiguracionCorreo::class, fn ($m) => $m->hasTo('otro@x.com'));
    }

    /** Registra un transporte que siempre lanza TransportException con $mensaje. */
    private function transporteQueFalla(string $nombre, string $mensaje): void
    {
        Mail::extend($nombre, fn () => new class($mensaje) extends AbstractTransport
        {
            public function __construct(private string $mensaje)
            {
                parent::__construct();
            }

            protected function doSend(SentMessage $message): void
            {
                throw new TransportException($this->mensaje);
            }

            public function __toString(): string
            {
                return 'falla://';
            }
        });
    }

    /** SMTP en memoria: registra cada SentMessage y no sale a ninguna red. */
    private function smtpEnMemoria(): void
    {
        $prueba = $this;
        Mail::extend('memoria', fn () => new class($prueba) extends AbstractTransport
        {
            public function __construct(private MailSettingsTest $prueba)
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

        // apply() no toca la clave `transport` del mailer smtp.
        config(['mail.mailers.smtp.transport' => 'memoria']);
        Mail::purge('smtp');
    }

    private function fakeGraph(int $estado = 202, ?array $cuerpo = null): void
    {
        Cache::flush();
        Http::preventStrayRequests();
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            'graph.microsoft.com/v1.0/users/*/sendMail' => Http::response($cuerpo ?? '', $estado),
        ]);
    }

    public function test_fallo_de_transporte_da_422_sin_la_contrasena(): void
    {
        $this->activarSmtp();
        Sanctum::actingAs($this->admin);

        $this->transporteQueFalla('falla', 'fallo con secreta dentro');
        config(['mail.mailers.smtp.transport' => 'falla']);
        Mail::purge('smtp');

        $respuesta = $this->postJson('/api/admin/settings/mail/test')->assertStatus(422);

        $this->assertStringStartsWith('No se pudo enviar por SMTP: ', $respuesta->json('message'));
        $this->assertStringContainsString('***', $respuesta->json('message'));
        $this->assertStringNotContainsString('secreta', $respuesta->json('message'));
        $this->assertSame(['to' => 'admin@x.com', 'via' => 'smtp', 'ok' => false], ActivityLog::where('action', 'mail_test')->sole()->new_values);
    }

    public function test_fallo_graph_redacta_el_secreto(): void
    {
        $this->credencialesGraph();
        $this->activarSmtp(['mail.transport' => 'graph']);
        Sanctum::actingAs($this->admin);

        // apply() rearma graph_prueba entero; se sustituye el transporte «graph».
        $this->transporteQueFalla('graph', 'fallo con SECRETO-XYZ dentro');

        $respuesta = $this->postJson('/api/admin/settings/mail/test', ['via' => 'graph'])->assertStatus(422);

        $this->assertStringStartsWith('No se pudo enviar por Microsoft Graph: ', $respuesta->json('message'));
        $this->assertStringContainsString('***', $respuesta->json('message'));
        $this->assertStringNotContainsString('SECRETO-XYZ', $respuesta->json('message'));
        $this->assertSame(['to' => 'admin@x.com', 'via' => 'graph', 'ok' => false], ActivityLog::where('action', 'mail_test')->sole()->new_values);
    }

    public function test_prueba_graph_llama_a_sendmail(): void
    {
        $this->fakeGraph();
        $this->credencialesGraph();
        $this->activarSmtp(['mail.transport' => 'graph']);
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/admin/settings/mail/test', ['via' => 'graph', 'to' => 'a@example.com'])
            ->assertOk()
            ->assertJsonPath('message', 'Correo de prueba enviado a a@example.com por Microsoft Graph.');

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMail'));
        $this->assertSame(['to' => 'a@example.com', 'via' => 'graph', 'ok' => true], ActivityLog::where('action', 'mail_test')->sole()->new_values);
    }

    public function test_prueba_graph_con_403_no_cae_a_smtp_ni_registra_estado(): void
    {
        $this->fakeGraph(403, ['error' => ['code' => 'ErrorAccessDenied', 'message' => 'Access is denied.']]);
        $this->credencialesGraph();
        $this->activarSmtp(['mail.transport' => 'graph']);
        $this->smtpEnMemoria();
        Sanctum::actingAs($this->admin);

        $respuesta = $this->postJson('/api/admin/settings/mail/test', ['via' => 'graph'])->assertStatus(422);

        $this->assertStringStartsWith('No se pudo enviar por Microsoft Graph: ', $respuesta->json('message'));
        $this->assertStringContainsString('ErrorAccessDenied', $respuesta->json('message'));
        $this->assertCount(0, $this->memoria);
        $this->assertNull(app(SettingsService::class)->graphFalla());
    }

    public function test_prueba_via_por_defecto_es_el_canal_configurado(): void
    {
        $this->fakeGraph();
        $this->credencialesGraph();
        $this->activarSmtp(['mail.transport' => 'graph']);
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/admin/settings/mail/test', ['to' => 'a@example.com'])
            ->assertOk()
            ->assertJsonPath('message', 'Correo de prueba enviado a a@example.com por Microsoft Graph.');

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMail'));
    }

    public function test_prueba_graph_sin_credenciales_da_422(): void
    {
        $this->activarSmtp();
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/admin/settings/mail/test', ['via' => 'graph', 'to' => 'a@example.com'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Faltan las credenciales de Microsoft Graph en el servidor (.env).');
    }

    public function test_prueba_smtp_sin_host_da_422(): void
    {
        $this->credencialesGraph();
        $this->activarSmtp(['mail.transport' => 'graph', 'mail.smtp_fallback' => false, 'mail.host' => '']);
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/admin/settings/mail/test', ['via' => 'smtp', 'to' => 'a@example.com'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Configura el servidor SMTP antes de probarlo.');
    }

    public function test_via_invalido_da_422(): void
    {
        $this->activarSmtp();
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/admin/settings/mail/test', ['via' => 'otro'])
            ->assertStatus(422)->assertJsonValidationErrors('via');
    }

    public function test_usuario_normal_no_puede_enviar_prueba(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'user']));

        $this->postJson('/api/admin/settings/mail/test')->assertForbidden();
    }

    private function credencialesGraph(): void
    {
        config(['services.microsoft_mail' => ['tenant_id' => 't', 'client_id' => 'c', 'client_secret' => 'SECRETO-XYZ']]);
    }

    public function test_ajustes_nuevos_tienen_sus_valores_por_defecto(): void
    {
        $mail = app(SettingsService::class)->forClient()['mail'];

        $this->assertSame('smtp', $mail['transport']);
        $this->assertTrue($mail['smtp_fallback']);
        $this->assertFalse($mail['graph_ready']);
        $this->assertNull($mail['graph_falla']);
    }

    public function test_graph_ready_con_las_tres_credenciales(): void
    {
        $this->credencialesGraph();
        Sanctum::actingAs($this->admin);

        $this->assertTrue(app(SettingsService::class)->forClient()['mail']['graph_ready']);

        $cuerpo = $this->getJson('/api/admin/settings')->assertOk();
        $this->assertTrue($cuerpo->json('data.mail.graph_ready'));
        $this->assertStringNotContainsString('SECRETO-XYZ', $cuerpo->getContent());
        $this->assertStringNotContainsString('client_secret', $cuerpo->getContent());

        config(['services.microsoft_mail.client_id' => '']);
        $this->assertFalse(app(SettingsService::class)->forClient()['mail']['graph_ready']);
    }

    public function test_transporte_smtp_por_defecto(): void
    {
        $this->activarSmtp();

        app(MailSettings::class)->apply();

        $this->assertSame('smtp', config('mail.default'));
    }

    public function test_graph_con_respaldo_arma_la_cadena(): void
    {
        $this->credencialesGraph();
        $this->activarSmtp(['mail.transport' => 'graph']);

        app(MailSettings::class)->apply();

        $this->assertSame('sentinel_failover', config('mail.default'));
        $this->assertSame('failover', config('mail.mailers.sentinel_failover.transport'));
        $this->assertSame(['graph', 'smtp'], config('mail.mailers.sentinel_failover.mailers'));
        $this->assertArrayNotHasKey('retry_after', config('mail.mailers.sentinel_failover'));
        $this->assertSame('graph', config('mail.mailers.graph.transport'));
        $this->assertSame('no-reply@x.com', config('mail.mailers.graph.mailbox'));
        $this->assertTrue(config('mail.mailers.graph.registrar_estado'));
        $this->assertSame('graph', config('mail.mailers.graph_prueba.transport'));
        $this->assertFalse(config('mail.mailers.graph_prueba.registrar_estado'));
        $this->assertSame('smtp.x.com', config('mail.mailers.smtp.host'));
    }

    public function test_graph_sin_respaldo(): void
    {
        $this->credencialesGraph();
        $this->activarSmtp(['mail.transport' => 'graph', 'mail.smtp_fallback' => false]);

        app(MailSettings::class)->apply();

        $this->assertSame('graph', config('mail.default'));
    }

    public function test_graph_con_respaldo_pero_sin_host_usa_solo_graph(): void
    {
        $this->credencialesGraph();
        $this->activarSmtp(['mail.transport' => 'graph', 'mail.smtp_fallback' => false]);
        // El respaldo se enciende después, directo: la validación exigiría host.
        SystemSetting::updateOrCreate(['key' => 'mail.smtp_fallback'], ['value' => json_encode(true)]);
        SystemSetting::updateOrCreate(['key' => 'mail.host'], ['value' => json_encode('')]);
        app(SettingsService::class)->flush();

        app(MailSettings::class)->apply();

        $this->assertSame('graph', config('mail.default'));
    }

    public function test_graph_sin_credenciales_usa_smtp(): void
    {
        $this->activarSmtp();
        // La validación impediría guardarlo, así que se inserta la fila directo.
        SystemSetting::updateOrCreate(['key' => 'mail.transport'], ['value' => json_encode('graph')]);
        app(SettingsService::class)->flush();
        Log::spy();

        app(MailSettings::class)->apply();

        $this->assertSame('smtp', config('mail.default'));
        Log::shouldHaveReceived('warning')
            ->with('Correo: se eligió Graph pero faltan credenciales en el servidor; se usa SMTP.')
            ->once();
    }

    public function test_guardar_graph_sin_credenciales_da_422(): void
    {
        Sanctum::actingAs($this->admin);

        $r = $this->putJson('/api/admin/settings', ['mail' => [
            'enabled' => true,
            'transport' => 'graph',
            'host' => 'smtp.example.com',
            'from_address' => 'sistema@example.com',
        ]]);
        $r->assertStatus(422);
        $this->assertSame('Faltan las credenciales de Microsoft Graph en el servidor (.env). Pide al administrador del servidor que las configure.', $r->json('errors')['mail.transport'][0]);
    }

    public function test_host_no_es_obligatorio_con_graph_sin_respaldo(): void
    {
        $this->credencialesGraph();
        Sanctum::actingAs($this->admin);

        $this->putJson('/api/admin/settings', ['mail' => [
            'enabled' => true,
            'transport' => 'graph',
            'smtp_fallback' => false,
            'host' => '',
            'from_address' => 'sistema@example.com',
        ]])->assertOk();
    }

    public function test_host_obligatorio_con_graph_y_respaldo(): void
    {
        $this->credencialesGraph();
        Sanctum::actingAs($this->admin);

        $r = $this->putJson('/api/admin/settings', ['mail' => [
            'enabled' => true,
            'transport' => 'graph',
            'smtp_fallback' => true,
            'host' => '',
            'from_address' => 'sistema@example.com',
        ]]);
        $r->assertStatus(422);
        $this->assertSame('Este campo es obligatorio.', $r->json('errors')['mail.host'][0]);
    }

    public function test_graph_falla_se_guarda_y_se_borra(): void
    {
        $servicio = app(SettingsService::class);
        $falla = ['at' => '2026-12-19T14:05:00-07:00', 'motivo' => 'ErrorAccessDenied'];

        $servicio->guardarGraphFalla($falla);
        $this->assertSame($falla, $servicio->forClient()['mail']['graph_falla']);
        $this->assertSame($falla, $servicio->graphFalla());

        $servicio->guardarGraphFalla(null);
        $this->assertNull($servicio->forClient()['mail']['graph_falla']);
        $this->assertDatabaseMissing('system_settings', ['key' => 'estado_correo.graph_falla']);
    }

    public function test_update_ignora_claves_derivadas(): void
    {
        Sanctum::actingAs($this->admin);

        $this->putJson('/api/admin/settings', [
            'mail' => ['graph_ready' => true, 'graph_falla' => 'x'],
            'estado_correo' => ['graph_falla' => 'x'],
        ])->assertOk();

        $this->assertDatabaseMissing('system_settings', ['key' => 'mail.graph_ready']);
        $this->assertDatabaseMissing('system_settings', ['key' => 'mail.graph_falla']);
        $this->assertDatabaseMissing('system_settings', ['key' => 'estado_correo.graph_falla']);
        $this->assertSame(0, \App\Models\SystemSetting::count());
    }
}
