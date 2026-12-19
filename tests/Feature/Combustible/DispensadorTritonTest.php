<?php

namespace Tests\Feature\Combustible;

use App\Exceptions\Combustible\DispensadorNoDisponible;
use App\Services\Combustible\DispensadorTriton;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class DispensadorTritonTest extends TestCase
{
    private const URL = 'https://dispensario.test/api';
    private const TOKEN = 'token-de-prueba';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'combustible.dispensador.url' => self::URL,
            'combustible.dispensador.token' => self::TOKEN,
            'combustible.dispensador.tanque_id' => '7',
            'combustible.dispensador.habilitado' => true,
            'combustible.dispensador.reintento_ms' => 0,
        ]);
        Sleep::fake();
    }

    private function cliente(): DispensadorTriton
    {
        return app(DispensadorTriton::class);
    }

    private function rango(): array
    {
        return [Carbon::parse('2026-12-01 06:30:00'), Carbon::parse('2026-12-08 18:45:10')];
    }

    public function test_trae_las_cargas_del_rango(): void
    {
        Http::fake([
            'dispensario.test/*' => Http::response([
                'error' => false,
                'data' => [['id' => 101, 'volumen' => '50.5']],
            ]),
        ]);

        [$desde, $hasta] = $this->rango();
        $cargas = $this->cliente()->cargas($desde, $hasta);

        $this->assertCount(1, $cargas);
        $this->assertSame(101, $cargas[0]['id']);

        Http::assertSent(function (Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);

            return $request->method() === 'GET'
                && str_starts_with($request->url(), self::URL . '/cargas_rango_fechas.php')
                && ($q['token'] ?? null) === self::TOKEN
                && ($q['fechaHoraInicio'] ?? null) === '2026-12-01 06:30:00'
                && ($q['fechaHoraFin'] ?? null) === '2026-12-08 18:45:10';
        });
    }

    public function test_una_lista_vacia_es_valida(): void
    {
        Http::fake(['*' => Http::response(['error' => false, 'data' => []])]);

        [$desde, $hasta] = $this->rango();
        $this->assertSame([], $this->cliente()->cargas($desde, $hasta));
    }

    public function test_error_de_la_api_lanza_con_su_mensaje(): void
    {
        Http::fake(['*' => Http::response(['error' => true, 'message' => 'Token inválido'])]);

        [$desde, $hasta] = $this->rango();
        try {
            $this->cliente()->cargas($desde, $hasta);
            $this->fail('Debió lanzar DispensadorNoDisponible.');
        } catch (DispensadorNoDisponible $e) {
            $this->assertStringContainsString('Token inválido', $e->getMessage());
        }
    }

    public function test_el_mensaje_de_error_de_la_api_se_limpia(): void
    {
        Http::fake(['*' => Http::response(['error' => true, 'message' => 'Falla con token=token-de-prueba y mas'])]);

        [$desde, $hasta] = $this->rango();
        try {
            $this->cliente()->cargas($desde, $hasta);
            $this->fail('Debió lanzar.');
        } catch (DispensadorNoDisponible $e) {
            $this->assertStringNotContainsString(self::TOKEN, $e->getMessage());
            $this->assertStringContainsString('token=***', $e->getMessage());
        }
    }

    public function test_html_en_vez_de_json_lanza(): void
    {
        Http::fake(['*' => Http::response('<html><body>Mantenimiento</body></html>', 200)]);

        [$desde, $hasta] = $this->rango();
        $this->expectException(DispensadorNoDisponible::class);
        $this->expectExceptionMessage('respuesta no válida');
        $this->cliente()->cargas($desde, $hasta);
    }

    public function test_data_ausente_o_no_lista_lanza(): void
    {
        [$desde, $hasta] = $this->rango();

        foreach ([['error' => false], ['error' => false, 'data' => 'x'], ['error' => false, 'data' => null]] as $cuerpo) {
            Http::fake(['*' => Http::response($cuerpo)]);
            try {
                $this->cliente()->cargas($desde, $hasta);
                $this->fail('Debió lanzar.');
            } catch (DispensadorNoDisponible $e) {
                $this->assertStringContainsString('respuesta no válida', $e->getMessage());
            }
        }
    }

    public function test_http_500_lanza(): void
    {
        Http::fake(['*' => Http::response('boom', 500)]);

        [$desde, $hasta] = $this->rango();
        try {
            $this->cliente()->cargas($desde, $hasta);
            $this->fail('Debió lanzar.');
        } catch (DispensadorNoDisponible $e) {
            $this->assertStringContainsString('HTTP 500', $e->getMessage());
        }
    }

    public function test_reintenta_tres_veces_sin_dormir_de_verdad(): void
    {
        Http::fake(['*' => Http::response('boom', 500)]);

        [$desde, $hasta] = $this->rango();
        try {
            $this->cliente()->cargas($desde, $hasta);
        } catch (DispensadorNoDisponible) {
        }

        Http::assertSentCount(3);
    }

    public function test_el_token_nunca_sale_en_el_mensaje_ni_en_logs(): void
    {
        Log::spy();
        Http::fake(function () {
            throw new ConnectionException(
                'cURL error 28: timeout for https://dispensario.test/api/cargas_rango_fechas.php?token=token-de-prueba&fechaHoraInicio=x'
            );
        });

        [$desde, $hasta] = $this->rango();
        try {
            $this->cliente()->cargas($desde, $hasta);
            $this->fail('Debió lanzar.');
        } catch (DispensadorNoDisponible $e) {
            $this->assertStringNotContainsString(self::TOKEN, $e->getMessage());
            $this->assertStringContainsString('No se pudo conectar con el dispensador.', $e->getMessage());
            $this->assertNull($e->getPrevious(), 'La excepción original arrastra la URL con el token.');
        }

        Log::shouldNotHaveReceived('error');
        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('info');
        Log::shouldNotHaveReceived('debug');
    }

    public function test_sin_configuracion_no_llama(): void
    {
        Http::fake();
        config(['combustible.dispensador.url' => null]);

        $this->assertFalse($this->cliente()->configurado());
        $this->assertFalse($this->cliente()->habilitado());

        [$desde, $hasta] = $this->rango();
        try {
            $this->cliente()->cargas($desde, $hasta);
            $this->fail('Debió lanzar.');
        } catch (DispensadorNoDisponible $e) {
            $this->assertSame('Falta configurar el dispensador.', $e->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_configurado_exige_url_token_y_tanque(): void
    {
        $this->assertTrue($this->cliente()->configurado());

        config(['combustible.dispensador.token' => '']);
        $this->assertFalse($this->cliente()->configurado());

        config(['combustible.dispensador.token' => self::TOKEN, 'combustible.dispensador.tanque_id' => '0']);
        $this->assertFalse($this->cliente()->configurado());

        config(['combustible.dispensador.tanque_id' => null]);
        $this->assertFalse($this->cliente()->configurado());
    }

    public function test_habilitado_exige_el_interruptor(): void
    {
        $this->assertTrue($this->cliente()->habilitado());

        config(['combustible.dispensador.habilitado' => false]);
        $this->assertTrue($this->cliente()->configurado());
        $this->assertFalse($this->cliente()->habilitado());
    }

    public function test_limpiar_oculta_el_token_configurado_y_cualquier_token_en_url(): void
    {
        $limpio = $this->cliente()->limpiar('fallo con token-de-prueba y https://x.test/a?token=otro-valor&b=1');

        $this->assertStringNotContainsString('token-de-prueba', $limpio);
        $this->assertStringNotContainsString('otro-valor', $limpio);
        $this->assertStringContainsString('token=***&b=1', $limpio);
    }

    public function test_limpiar_sin_token_configurado_no_rompe(): void
    {
        config(['combustible.dispensador.token' => null]);

        $this->assertSame('hola token=***', $this->cliente()->limpiar('hola token=abc'));
        $this->assertSame('sin cambios', $this->cliente()->limpiar('sin cambios'));
    }
}
