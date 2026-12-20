<?php

namespace Tests\Feature\Mail;

use App\Mail\Transport\GraphTokenProvider;
use App\Mail\Transport\GraphTransportException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

/**
 * Token de Microsoft Graph por client credentials. Nunca toca la red real:
 * todo va con Http::fake() y Http::preventStrayRequests().
 */
class GraphTokenProviderTest extends TestCase
{
    private const URL = 'https://login.microsoftonline.com/t/oauth2/v2.0/token';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();
    }

    public function test_pide_token_con_client_credentials(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'tok-1', 'expires_in' => 3599]),
        ]);

        $this->assertSame('tok-1', (new GraphTokenProvider('t', 'c', 's'))->token());

        Http::assertSent(function (Request $request) {
            return $request->url() === self::URL
                && $request->method() === 'POST'
                && $request['grant_type'] === 'client_credentials'
                && $request['client_id'] === 'c'
                && $request['client_secret'] === 's'
                && $request['scope'] === 'https://graph.microsoft.com/.default';
        });
    }

    public function test_cachea_el_token(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'tok-1', 'expires_in' => 3599]),
        ]);

        $proveedor = new GraphTokenProvider('t', 'c', 's');

        $this->assertSame('tok-1', $proveedor->token());
        $this->assertSame('tok-1', $proveedor->token());

        Http::assertSentCount(1);
    }

    public function test_token_nuevo_si_cambia_el_secreto(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::sequence()
                ->push(['access_token' => 'tok-1', 'expires_in' => 3599])
                ->push(['access_token' => 'tok-2', 'expires_in' => 3599]),
        ]);

        $primero = (new GraphTokenProvider('t', 'c', 's1'))->token();
        $segundo = (new GraphTokenProvider('t', 'c', 's2'))->token();

        $this->assertSame('tok-1', $primero);
        $this->assertSame('tok-2', $segundo);
        Http::assertSentCount(2);
    }

    public function test_olvidar_fuerza_token_nuevo(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::sequence()
                ->push(['access_token' => 'tok-1', 'expires_in' => 3599])
                ->push(['access_token' => 'tok-2', 'expires_in' => 3599]),
        ]);

        $proveedor = new GraphTokenProvider('t', 'c', 's');

        $this->assertSame('tok-1', $proveedor->token());
        $proveedor->olvidar();
        $this->assertSame('tok-2', $proveedor->token());

        Http::assertSentCount(2);
    }

    public function test_error_de_entra_lanza_transport_exception_sin_secreto(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::response([
                'error' => 'invalid_client',
                'error_description' => 'AADSTS7000215 Invalid client secret provided. s',
            ], 401),
        ]);

        try {
            (new GraphTokenProvider('t', 'c', 's'))->token();
            $this->fail('Debía lanzar TransportException.');
        } catch (TransportException $e) {
            $this->assertSame(
                'Microsoft Graph: no se pudo obtener el token (invalid_client, HTTP 401).',
                $e->getMessage(),
            );
            $this->assertStringContainsString('invalid_client', $e->getMessage());
            $this->assertStringContainsString('HTTP 401', $e->getMessage());
            $this->assertStringNotContainsString('AADSTS', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
    }

    public function test_error_sin_codigo_usa_desconocido(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::response('<html>boom</html>', 500),
        ]);

        try {
            (new GraphTokenProvider('t', 'c', 's'))->token();
            $this->fail('Debía lanzar TransportException.');
        } catch (TransportException $e) {
            $this->assertSame(
                'Microsoft Graph: no se pudo obtener el token (desconocido, HTTP 500).',
                $e->getMessage(),
            );
        }
    }

    public function test_respuesta_sin_access_token_lanza_transport_exception(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['expires_in' => 3599]),
        ]);

        $this->expectException(TransportException::class);

        (new GraphTokenProvider('t', 'c', 's'))->token();
    }

    public function test_conexion_caida_lanza_transport_exception(): void
    {
        Http::fake(fn () => throw new ConnectionException('x'));

        try {
            (new GraphTokenProvider('t', 'c', 's'))->token();
            $this->fail('Debía lanzar TransportException.');
        } catch (TransportException $e) {
            $this->assertSame('Microsoft Graph: no se pudo conectar para obtener el token.', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
    }

    public function test_codigo_de_error_raro_no_se_interpola(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::response([
                'error' => "invalid_client\nSECRETO-XYZ <script>",
            ], 401),
        ]);

        try {
            (new GraphTokenProvider('t', 'c', 'SECRETO-XYZ'))->token();
            $this->fail('Debía lanzar TransportException.');
        } catch (TransportException $e) {
            $this->assertSame(
                'Microsoft Graph: no se pudo obtener el token (desconocido, HTTP 401).',
                $e->getMessage(),
            );
        }
    }

    public function test_codigo_de_error_demasiado_largo_no_se_interpola(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['error' => str_repeat('a', 65)], 400),
        ]);

        try {
            (new GraphTokenProvider('t', 'c', 's'))->token();
            $this->fail('Debía lanzar TransportException.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('(desconocido, HTTP 400)', $e->getMessage());
        }
    }

    public function test_el_motivo_del_estado_lleva_el_prefijo_token(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['error' => 'invalid_client'], 401),
        ]);

        try {
            (new GraphTokenProvider('t', 'c', 's'))->token();
            $this->fail('Debía lanzar TransportException.');
        } catch (GraphTransportException $e) {
            $this->assertSame('token: invalid_client', $e->motivo);
        }
    }

    public function test_el_secreto_no_aparece_ni_en_el_mensaje_ni_se_registra_en_trazas(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::response([
                'error' => 'invalid_client',
                'error_description' => 'AADSTS7000215',
            ], 401),
        ]);

        // El constructor ya no está en la pila cuando se crea la excepción, así que
        // lo que protege al secreto en cualquier traza es el atributo del parámetro.
        $parametro = (new \ReflectionMethod(GraphTokenProvider::class, '__construct'))->getParameters()[2];
        $this->assertSame('clientSecret', $parametro->getName());
        $this->assertNotEmpty($parametro->getAttributes(\SensitiveParameter::class));

        try {
            (new GraphTokenProvider('t', 'c', 'SECRETO-XYZ'))->token();
            $this->fail('Debía lanzar TransportException.');
        } catch (TransportException $e) {
            $this->assertStringNotContainsString('SECRETO-XYZ', $e->getMessage());
        }
    }
}
