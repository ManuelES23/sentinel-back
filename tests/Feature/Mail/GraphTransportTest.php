<?php

namespace Tests\Feature\Mail;

use App\Mail\Transport\EstadoGraph;
use App\Mail\Transport\GraphTokenProvider;
use App\Mail\Transport\GraphTransport;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Tests\TestCase;

/**
 * Transporte de Microsoft Graph (sendMail). Nunca toca la red real ni el SMTP
 * real: todo va con Http::fake() y Http::preventStrayRequests(), y el
 * transporte se construye directo (sin Mail::fake ni MailSettings).
 */
class GraphTransportTest extends TestCase
{
    use RefreshDatabase;

    private const SEND_MAIL = 'https://graph.microsoft.com/v1.0/users/sistema%40example.com/sendMail';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();
    }

    private function token(): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response(['access_token' => 'tok', 'expires_in' => 3600]);
    }

    private function transporte(bool $conEstado = true, bool $guardar = true): GraphTransport
    {
        return new GraphTransport(
            new GraphTokenProvider('t', 'c', 's'),
            'sistema@example.com',
            $guardar,
            $conEstado ? new EstadoGraph(app(SettingsService::class)) : null,
        );
    }

    private function correo(): Email
    {
        return (new Email)
            ->from(new Address('sistema@example.com', 'Sentinel'))
            ->to('a@example.com')
            ->subject('Asunto')
            ->html('<p>Hola</p>');
    }

    public function test_destinatarios_para_cc_y_cco(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => $this->token(),
            'graph.microsoft.com/*' => Http::response('', 202),
        ]);

        $email = $this->correo()->cc('b@example.com')->bcc('c@example.com', 'd@example.com');
        $this->transporte()->send($email);

        Http::assertSent(function (Request $request) {
            if ($request->url() !== self::SEND_MAIL) {
                return false;
            }
            $m = $request['message'];

            return $request->method() === 'POST'
                && $request->hasHeader('Authorization', 'Bearer tok')
                && $m['toRecipients'][0]['emailAddress']['address'] === 'a@example.com'
                && count($m['toRecipients']) === 1
                && $m['ccRecipients'][0]['emailAddress']['address'] === 'b@example.com'
                && array_column(array_column($m['bccRecipients'], 'emailAddress'), 'address') === ['c@example.com', 'd@example.com']
                && $m['subject'] === 'Asunto'
                && $request['saveToSentItems'] === true;
        });
    }

    public function test_guardar_en_enviados_falso(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => $this->token(),
            'graph.microsoft.com/*' => Http::response('', 202),
        ]);

        $this->transporte(true, false)->send($this->correo());

        Http::assertSent(fn (Request $request) => $request->url() === self::SEND_MAIL
            && $request['saveToSentItems'] === false);
    }

    public function test_destinatario_solo_del_envelope_va_a_cco(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => $this->token(),
            'graph.microsoft.com/*' => Http::response('', 202),
        ]);

        $this->transporte()->send(
            $this->correo(),
            new Envelope(new Address('sistema@example.com'), [new Address('a@example.com'), new Address('x@example.com')]),
        );

        Http::assertSent(function (Request $request) {
            if ($request->url() !== self::SEND_MAIL) {
                return false;
            }
            $m = $request['message'];

            return array_column(array_column($m['bccRecipients'], 'emailAddress'), 'address') === ['x@example.com']
                && ! isset($m['ccRecipients']);
        });
    }

    public function test_html_y_texto(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => $this->token(),
            'graph.microsoft.com/*' => Http::response('', 202),
        ]);

        $this->transporte()->send($this->correo());
        $solo = (new Email)->from('sistema@example.com')->to('a@example.com')->subject('s')->text('Hola');
        $this->transporte()->send($solo);

        $tipos = [];
        Http::assertSent(function (Request $request) use (&$tipos) {
            if ($request->url() === self::SEND_MAIL) {
                $tipos[] = [$request['message']['body']['contentType'], $request['message']['body']['content']];
            }

            return true;
        });

        $this->assertSame([['HTML', '<p>Hola</p>'], ['Text', 'Hola']], $tipos);
    }

    public function test_imagen_incrustada_y_adjuntos(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => $this->token(),
            'graph.microsoft.com/*' => Http::response('', 202),
        ]);

        $png = "\x89PNG\r\n\x1a\nfake";
        $xlsx = "PK\x03\x04fake-xlsx";
        $email = $this->correo()
            ->html('<img src="cid:grafica">')
            ->embed($png, 'grafica', 'image/png')
            ->attach($xlsx, 'programa.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $this->transporte()->send($email);

        Http::assertSent(function (Request $request) use ($png, $xlsx) {
            if ($request->url() !== self::SEND_MAIL) {
                return false;
            }

            $adjuntos = $request['message']['attachments'];
            $porNombre = collect($adjuntos)->keyBy('name');
            $inline = $porNombre['grafica'];
            $normal = $porNombre['programa.xlsx'];

            return count($adjuntos) === 2
                && $inline['@odata.type'] === '#microsoft.graph.fileAttachment'
                && $inline['isInline'] === true
                && $inline['contentType'] === 'image/png'
                && $inline['contentBytes'] === base64_encode($png)
                && $inline['contentId'] !== ''
                && str_contains($request['message']['body']['content'], 'cid:'.$inline['contentId'])
                && $normal['contentBytes'] === base64_encode($xlsx)
                && $normal['contentType'] === 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
                && ($normal['isInline'] ?? false) !== true
                && ! isset($normal['contentId']);
        });
    }

    public function test_imagen_incrustada_como_lo_hace_laravel_con_embed_data(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => $this->token(),
            'graph.microsoft.com/*' => Http::response('', 202),
        ]);

        // Message::embedData() devuelve «cid:<contentId>» y deja ese id en el HTML.
        $parte = (new \Symfony\Component\Mime\Part\DataPart('png-1', 'grafica.png', 'image/png'))->asInline();
        $email = $this->correo()->html('<img src="cid:'.$parte->getContentId().'">')->addPart($parte);

        $this->transporte()->send($email);

        Http::assertSent(function (Request $request) use ($parte) {
            if ($request->url() !== self::SEND_MAIL) {
                return false;
            }
            $adjunto = $request['message']['attachments'][0];

            return $adjunto['name'] === 'grafica.png'
                && $adjunto['contentId'] === $parte->getContentId()
                && $request['message']['body']['content'] === '<img src="cid:'.$parte->getContentId().'">';
        });
    }

    public function test_cids_con_nombres_parecidos_no_se_pisan(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => $this->token(),
            'graph.microsoft.com/*' => Http::response('', 202),
        ]);

        $email = $this->correo()
            ->html('<img src="cid:g"><img src="cid:g2">')
            ->embed('uno', 'g', 'image/png')
            ->embed('dos', 'g2', 'image/png');

        $this->transporte()->send($email);

        Http::assertSent(function (Request $request) {
            if ($request->url() !== self::SEND_MAIL) {
                return false;
            }
            $porNombre = collect($request['message']['attachments'])->keyBy('name');

            return $request['message']['body']['content']
                === '<img src="cid:'.$porNombre['g']['contentId'].'"><img src="cid:'.$porNombre['g2']['contentId'].'">';
        });
    }

    public function test_from_del_buzon_conserva_el_nombre(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => $this->token(),
            'graph.microsoft.com/*' => Http::response('', 202),
        ]);

        $this->transporte()->send($this->correo());
        $this->transporte()->send($this->correo()->from('otro@example.com'));

        $froms = [];
        Http::assertSent(function (Request $request) use (&$froms) {
            if ($request->url() === self::SEND_MAIL) {
                $froms[] = $request['message']['from'] ?? null;
            }

            return true;
        });

        $this->assertSame(['address' => 'sistema@example.com', 'name' => 'Sentinel'], $froms[0]['emailAddress']);
        $this->assertNull($froms[1]);
    }

    public function test_solo_encabezados_x(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => $this->token(),
            'graph.microsoft.com/*' => Http::response('', 202),
        ]);

        $email = $this->correo();
        $email->getHeaders()->addTextHeader('X-Sentinel', '1');
        $email->getHeaders()->addTextHeader('Precedence', 'bulk');
        $this->transporte()->send($email);

        Http::assertSent(fn (Request $request) => $request->url() === self::SEND_MAIL
            && $request['message']['internetMessageHeaders'] === [['name' => 'X-Sentinel', 'value' => '1']]);
    }

    public function test_sin_encabezados_x_no_manda_la_clave(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => $this->token(),
            'graph.microsoft.com/*' => Http::response('', 202),
        ]);

        $this->transporte()->send($this->correo());

        Http::assertSent(fn (Request $request) => $request->url() === self::SEND_MAIL
            && ! isset($request['message']['internetMessageHeaders']));
    }

    public function test_reintenta_una_vez_tras_401(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::sequence()
                ->push(['access_token' => 'tok-1', 'expires_in' => 3600])
                ->push(['access_token' => 'tok-2', 'expires_in' => 3600]),
            'graph.microsoft.com/*' => Http::sequence()
                ->push(['error' => ['code' => 'InvalidAuthenticationToken', 'message' => 'x']], 401)
                ->push('', 202),
        ]);

        $this->transporte()->send($this->correo());

        $enviados = Http::recorded(fn (Request $r) => $r->url() === self::SEND_MAIL)->values();
        $this->assertCount(2, $enviados);
        $this->assertTrue($enviados[0][0]->hasHeader('Authorization', 'Bearer tok-1'));
        $this->assertTrue($enviados[1][0]->hasHeader('Authorization', 'Bearer tok-2'));
    }

    public function test_401_dos_veces_lanza(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::sequence()
                ->push(['access_token' => 'tok-1', 'expires_in' => 3600])
                ->push(['access_token' => 'tok-2', 'expires_in' => 3600]),
            'graph.microsoft.com/*' => Http::response(['error' => ['code' => 'InvalidAuthenticationToken', 'message' => 'x']], 401),
        ]);

        try {
            $this->transporte()->send($this->correo());
            $this->fail('Debía lanzar TransportException.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('InvalidAuthenticationToken', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }

        $this->assertCount(2, Http::recorded(fn (Request $r) => $r->url() === self::SEND_MAIL));
    }

    public function test_403_lanza_y_registra_estado(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => $this->token(),
            'graph.microsoft.com/*' => Http::sequence()
                ->push(['error' => ['code' => 'ErrorAccessDenied', 'message' => 'Access is denied.']], 403)
                ->push('', 202),
        ]);
        $transporte = $this->transporte();

        try {
            $transporte->send($this->correo());
            $this->fail('Debía lanzar TransportException.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('ErrorAccessDenied', $e->getMessage());
            $this->assertStringContainsString('HTTP 403', $e->getMessage());
            $this->assertStringContainsString('Access is denied.', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }

        $this->assertSame('ErrorAccessDenied', app(SettingsService::class)->graphFalla()['motivo']);

        $transporte->send($this->correo());

        $this->assertNull(app(SettingsService::class)->graphFalla());
    }

    public function test_el_mensaje_de_graph_no_filtra_direcciones(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => $this->token(),
            'graph.microsoft.com/*' => Http::response(['error' => [
                'code' => 'ErrorInvalidRecipients',
                'message' => 'Invalid recipient persona@example.com.',
            ]], 400),
        ]);

        try {
            $this->transporte()->send($this->correo());
            $this->fail('Debía lanzar TransportException.');
        } catch (TransportException $e) {
            $this->assertStringNotContainsString('persona@example.com', $e->getMessage());
            $this->assertStringNotContainsString('a@example.com', $e->getMessage());
        }
    }

    public function test_sin_estado_no_toca_la_falla(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => $this->token(),
            'graph.microsoft.com/*' => Http::response(['error' => ['code' => 'ErrorAccessDenied', 'message' => 'x']], 403),
        ]);

        try {
            $this->transporte(false)->send($this->correo());
            $this->fail('Debía lanzar TransportException.');
        } catch (TransportException $e) {
            // Prueba que el 403 de Graph llegó (y no un «error interno» por una petición sin fake).
            $this->assertStringContainsString('ErrorAccessDenied', $e->getMessage());
        }

        $this->assertCount(1, Http::recorded(fn (Request $r) => $r->url() === self::SEND_MAIL));
        $this->assertNull(app(SettingsService::class)->graphFalla());
    }

    public function test_conexion_caida_sale_como_transport_exception(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => $this->token(),
            'graph.microsoft.com/*' => fn () => throw new ConnectionException('cURL error: secreto-interno'),
        ]);

        try {
            $this->transporte()->send($this->correo());
            $this->fail('Debía lanzar TransportException.');
        } catch (TransportException $e) {
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString('secreto-interno', $e->getMessage());
        }

        $this->assertSame('conexión', app(SettingsService::class)->graphFalla()['motivo']);
    }

    public function test_json_invalido_sale_como_transport_exception(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => $this->token(),
            'graph.microsoft.com/*' => Http::response('', 202),
        ]);

        try {
            $this->transporte()->send($this->correo()->subject("\xB1\x31"));
            $this->fail('Debía lanzar TransportException.');
        } catch (TransportException $e) {
            $this->assertNull($e->getPrevious());
        }

        Http::assertNotSent(fn (Request $request) => $request->url() === self::SEND_MAIL);
        $this->assertSame('error interno', app(SettingsService::class)->graphFalla()['motivo']);
    }

    public function test_503_lanza_transport_exception_con_motivo_http(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => $this->token(),
            'graph.microsoft.com/*' => Http::response('<html>Service Unavailable</html>', 503),
        ]);

        try {
            $this->transporte()->send($this->correo());
            $this->fail('Debía lanzar TransportException.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('HTTP 503', $e->getMessage());
            $this->assertStringNotContainsString('Service Unavailable', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }

        $this->assertSame('HTTP 503', app(SettingsService::class)->graphFalla()['motivo']);
    }

    public function test_falla_del_token_registra_motivo_de_token(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['error' => 'invalid_client'], 401),
        ]);

        try {
            $this->transporte()->send($this->correo());
            $this->fail('Debía lanzar TransportException.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('invalid_client', $e->getMessage());
        }

        $this->assertSame('token: invalid_client', app(SettingsService::class)->graphFalla()['motivo']);
    }

    public function test_cache_o_token_rotos_salen_como_transport_exception_sin_previous(): void
    {
        $tokens = Mockery::mock(GraphTokenProvider::class);
        $tokens->shouldReceive('token')->andThrow(new \RuntimeException('cache rota: secreto-interno'));
        $transporte = new GraphTransport($tokens, 'sistema@example.com', true, new EstadoGraph(app(SettingsService::class)));

        try {
            $transporte->send($this->correo());
            $this->fail('Debía lanzar TransportException.');
        } catch (TransportException $e) {
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString('secreto-interno', $e->getMessage());
        }

        $this->assertSame('error interno', app(SettingsService::class)->graphFalla()['motivo']);
    }

    public function test_olvidar_roto_tras_401_sale_como_transport_exception_sin_previous(): void
    {
        Http::fake([
            'graph.microsoft.com/*' => Http::response(['error' => ['code' => 'InvalidAuthenticationToken', 'message' => 'x']], 401),
        ]);
        $tokens = Mockery::mock(GraphTokenProvider::class);
        $tokens->shouldReceive('token')->andReturn('tok');
        $tokens->shouldReceive('olvidar')->once()->andThrow(new \RuntimeException('cache rota: secreto-interno'));
        $transporte = new GraphTransport($tokens, 'sistema@example.com');

        try {
            $transporte->send($this->correo());
            $this->fail('Debía lanzar TransportException.');
        } catch (TransportException $e) {
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString('secreto-interno', $e->getMessage());
            $this->assertStringContainsString('error interno', $e->getMessage());
        }

        // El 401 sí llegó a Graph (una sola petición): el fallo es el de olvidar(), no una petición sin fake.
        $this->assertCount(1, Http::recorded(fn (Request $r) => $r->url() === self::SEND_MAIL));
    }

    public function test_un_error_al_guardar_el_estado_no_cambia_la_excepcion(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => $this->token(),
            'graph.microsoft.com/*' => Http::response(['error' => ['code' => 'ErrorAccessDenied', 'message' => 'x']], 403),
        ]);
        $estado = Mockery::mock(EstadoGraph::class);
        $estado->shouldReceive('fallo')->andThrow(new \RuntimeException('BD caída'));
        $transporte = new GraphTransport(new GraphTokenProvider('t', 'c', 's'), 'sistema@example.com', true, $estado);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('ErrorAccessDenied');

        $transporte->send($this->correo());
    }

    public function test_un_error_al_borrar_la_falla_no_hace_fallar_un_envio_correcto(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => $this->token(),
            'graph.microsoft.com/*' => Http::response('', 202),
        ]);
        $estado = Mockery::mock(EstadoGraph::class);
        $estado->shouldReceive('exito')->andThrow(new \RuntimeException('BD caída'));
        $transporte = new GraphTransport(new GraphTokenProvider('t', 'c', 's'), 'sistema@example.com', true, $estado);

        $transporte->send($this->correo());

        Http::assertSentCount(2);
    }

    public function test_cid_seguido_de_barra_se_reescribe(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => $this->token(),
            'graph.microsoft.com/*' => Http::response('', 202),
        ]);

        $email = $this->correo()
            ->html('<img src=cid:grafica/>')
            ->embed('png', 'grafica', 'image/png');

        $this->transporte()->send($email);

        Http::assertSent(function (Request $request) {
            if ($request->url() !== self::SEND_MAIL) {
                return false;
            }
            $id = $request['message']['attachments'][0]['contentId'];

            return $request['message']['body']['content'] === '<img src=cid:'.$id.'/>';
        });
    }

    public function test_content_id_con_signos_de_regex_no_se_lee_como_referencia(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => $this->token(),
            'graph.microsoft.com/*' => Http::response('', 202),
        ]);

        $parte = (new DataPart('png', 'grafica', 'image/png'))->asInline()->setContentId('a$1\\0${1}z@example.com');
        $email = $this->correo()->html('<img src="cid:grafica">')->addPart($parte);

        $this->transporte()->send($email);

        Http::assertSent(function (Request $request) use ($parte) {
            if ($request->url() !== self::SEND_MAIL) {
                return false;
            }

            return $request['message']['attachments'][0]['contentId'] === $parte->getContentId()
                && $request['message']['body']['content'] === '<img src="cid:'.$parte->getContentId().'">';
        });
    }

    /** @return list<array{string, string}> método y ruta (sin el prefijo de Graph) de cada petición a Graph, en orden */
    private function peticionesAGraph(): array
    {
        $prefijo = 'https://graph.microsoft.com/v1.0/users/sistema%40example.com';

        return Http::recorded()
            ->map(fn (array $par) => $par[0])
            ->filter(fn (Request $r) => str_starts_with($r->url(), $prefijo))
            ->map(fn (Request $r) => [$r->method(), substr($r->url(), strlen($prefijo))])
            ->values()
            ->all();
    }

    private function fakeBorrador(int $adjuntos = 201, int $enviar = 202, int $borrar = 204): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => $this->token(),
            'graph.microsoft.com/v1.0/users/*/messages/AAA/attachments' => Http::response('', $adjuntos),
            'graph.microsoft.com/v1.0/users/*/messages/AAA/send' => Http::response('', $enviar),
            'graph.microsoft.com/v1.0/users/*/messages/AAA' => Http::response('', $borrar),
            'graph.microsoft.com/v1.0/users/*/messages' => Http::response(['id' => 'AAA'], 201),
        ]);
    }

    private function correoGrande(): Email
    {
        return $this->correo()
            ->html('<img src="cid:grafica">')
            ->embed(random_bytes(2 * 1024 * 1024), 'grafica', 'image/png')
            ->attach(random_bytes(2 * 1024 * 1024), 'datos.bin', 'application/octet-stream');
    }

    public function test_correo_grande_usa_modo_borrador(): void
    {
        $this->fakeBorrador();

        $this->transporte()->send($this->correoGrande());

        $this->assertSame([
            ['POST', '/messages'],
            ['POST', '/messages/AAA/attachments'],
            ['POST', '/messages/AAA/attachments'],
            ['POST', '/messages/AAA/send'],
        ], $this->peticionesAGraph());

        $recorridas = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/attachments'))->map(fn ($par) => $par[0])->values();
        $this->assertSame([true, false], $recorridas->map(fn (Request $r) => (bool) ($r['isInline'] ?? false))->all());
        $this->assertSame('#microsoft.graph.fileAttachment', $recorridas[0]['@odata.type']);

        $borrador = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/messages'))->first()[0];
        $this->assertArrayNotHasKey('attachments', $borrador->data());
        $this->assertSame('Asunto', $borrador['subject']);
        $this->assertSame('a@example.com', $borrador['toRecipients'][0]['emailAddress']['address']);
        $this->assertStringContainsString('cid:'.$recorridas[0]['contentId'], $borrador['body']['content']);

        $this->assertNull(app(SettingsService::class)->graphFalla());
    }

    public function test_modo_borrador_no_cuenta_como_falla_y_borra_una_previa(): void
    {
        $this->fakeBorrador();
        app(SettingsService::class)->guardarGraphFalla(['at' => now()->toIso8601String(), 'motivo' => 'HTTP 503']);

        $this->transporte()->send($this->correoGrande());

        $this->assertNull(app(SettingsService::class)->graphFalla());
    }

    public function test_adjunto_de_mas_de_3_mb_lanza_sin_llamar_a_graph(): void
    {
        Http::fake();
        $email = $this->correo()->attach(str_repeat('x', 3 * 1024 * 1024 + 1), 'enorme.bin', 'application/octet-stream');

        try {
            $this->transporte()->send($email);
            $this->fail('Debía lanzar TransportException.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('Un adjunto pesa más de 3 MB', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'graph.microsoft.com'));
        $this->assertSame('adjunto > 3 MB', app(SettingsService::class)->graphFalla()['motivo']);
    }

    public function test_fallo_al_subir_adjunto_borra_el_borrador(): void
    {
        $this->fakeBorrador(adjuntos: 500);

        try {
            $this->transporte()->send($this->correoGrande());
            $this->fail('Debía lanzar TransportException.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('HTTP 500', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }

        $this->assertSame([
            ['POST', '/messages'],
            ['POST', '/messages/AAA/attachments'],
            ['DELETE', '/messages/AAA'],
        ], $this->peticionesAGraph());
        $this->assertSame('HTTP 500', app(SettingsService::class)->graphFalla()['motivo']);
    }

    public function test_si_el_delete_del_borrador_falla_la_excepcion_sigue_siendo_la_del_adjunto(): void
    {
        $this->fakeBorrador(adjuntos: 500, borrar: 503);

        try {
            $this->transporte()->send($this->correoGrande());
            $this->fail('Debía lanzar TransportException.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('HTTP 500', $e->getMessage());
            $this->assertStringNotContainsString('503', $e->getMessage());
        }

        $this->assertSame(['DELETE', '/messages/AAA'], $this->peticionesAGraph()[2]);
        $this->assertSame('HTTP 500', app(SettingsService::class)->graphFalla()['motivo']);
    }

    public function test_fallo_en_send_del_borrador_lo_borra(): void
    {
        $this->fakeBorrador(enviar: 503);

        try {
            $this->transporte()->send($this->correoGrande());
            $this->fail('Debía lanzar TransportException.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('HTTP 503', $e->getMessage());
        }

        $this->assertSame(['DELETE', '/messages/AAA'], $this->peticionesAGraph()[4]);
    }

    public function test_borrador_sin_id_lanza(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => $this->token(),
            'graph.microsoft.com/*' => Http::response(['otro' => 'x'], 201),
        ]);

        try {
            $this->transporte()->send($this->correoGrande());
            $this->fail('Debía lanzar TransportException.');
        } catch (TransportException $e) {
            $this->assertNull($e->getPrevious());
        }

        $this->assertSame([['POST', '/messages']], $this->peticionesAGraph());
        $this->assertSame('borrador sin id', app(SettingsService::class)->graphFalla()['motivo']);
    }

    public function test_to_string(): void
    {
        $this->assertSame('graph', (string) $this->transporte());
    }

    public function test_estado_no_reescribe_el_mismo_motivo_reciente(): void
    {
        $settings = app(SettingsService::class);
        $estado = new EstadoGraph($settings);

        $this->travelTo(now()->setMicrosecond(0));
        $estado->fallo('ErrorAccessDenied');
        $primero = $settings->graphFalla()['at'];

        $this->travel(2)->minutes();
        $estado->fallo('ErrorAccessDenied');
        $this->assertSame($primero, $settings->graphFalla()['at']);

        $estado->fallo('HTTP 503');
        $this->assertSame('HTTP 503', $settings->graphFalla()['motivo']);

        $this->travel(6)->minutes();
        $segundo = $settings->graphFalla()['at'];
        $estado->fallo('HTTP 503');
        $this->assertNotSame($segundo, $settings->graphFalla()['at']);
    }

    public function test_estado_exito_sin_falla_no_escribe(): void
    {
        $settings = Mockery::mock(SettingsService::class);
        $settings->shouldReceive('graphFalla')->once()->andReturn(null);
        $settings->shouldNotReceive('guardarGraphFalla');

        (new EstadoGraph($settings))->exito();
    }

    public function test_driver_graph_registrado(): void
    {
        config(['mail.mailers.graph' => [
            'transport' => 'graph',
            'tenant_id' => 't',
            'client_id' => 'c',
            'client_secret' => 's',
            'mailbox' => 'sistema@example.com',
            'save_to_sent_items' => true,
            'registrar_estado' => true,
        ]]);
        Mail::purge('graph');

        $this->assertInstanceOf(GraphTransport::class, Mail::mailer('graph')->getSymfonyTransport());
    }

    public function test_driver_graph_sin_registrar_estado(): void
    {
        config(['mail.mailers.graph' => [
            'transport' => 'graph',
            'tenant_id' => 't',
            'client_id' => 'c',
            'client_secret' => 's',
            'mailbox' => 'sistema@example.com',
            'registrar_estado' => false,
        ]]);
        Mail::purge('graph');
        Http::fake([
            'login.microsoftonline.com/*' => $this->token(),
            'graph.microsoft.com/*' => Http::response(['error' => ['code' => 'ErrorAccessDenied', 'message' => 'x']], 403),
        ]);

        try {
            Mail::mailer('graph')->getSymfonyTransport()->send($this->correo());
            $this->fail('Debía lanzar TransportException.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('ErrorAccessDenied', $e->getMessage());
        }

        $this->assertCount(1, Http::recorded(fn (Request $r) => $r->url() === self::SEND_MAIL));
        $this->assertNull(app(SettingsService::class)->graphFalla());
    }
}
