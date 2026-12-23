<?php

namespace Tests\Feature\Combustible;

use App\Models\Combustible\CombustibleMovimiento;
use App\Models\Enterprise;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesCombustibleFixtures;
use Tests\Concerns\OtorgaPermisos;
use Tests\TestCase;

/** Nivel real del tanque según el dispensador (GET dispensador/nivel) y su diferencia contra el libro. */
class NivelTanqueTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCombustibleFixtures;
    use OtorgaPermisos;

    private const RUTA = '/api/splendidfarms/operacion-agricola/maquinaria/combustible/dispensador/nivel';

    private const TOKEN = 'token-de-prueba';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCombustibleFixtures();

        config([
            'combustible.dispensador.url' => 'https://dispensario.test/api',
            'combustible.dispensador.token' => self::TOKEN,
            'combustible.dispensador.tanque_id' => (string) $this->taller->id,
            // Apagada a propósito: el nivel se puede ver antes del día de corte.
            'combustible.dispensador.habilitado' => false,
            'combustible.dispensador.reintento_ms' => 0,
        ]);
        Sleep::fake();
        Carbon::setTestNow('2026-03-03 12:00:00');
        Sanctum::actingAs($this->usuario);
        $this->otorgarPermisoEn($this->usuario, $this->empresa, 'operacion-agricola', 'maquinaria', 'combustible', 'view');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Una fila como la que devuelve la API real (los números llegan como texto y no trae `fecha_hora`). */
    private function fila(array $extra = []): array
    {
        return array_merge([
            'id' => '27', 'tanque_id' => '1', 'tanque_nombre' => 'Diesel', 'producto_nombre' => 'Diesel 34008',
            'altura' => '0.4', 'volumen' => '830.5', 'temperatura' => '17.4', 'nivel_agua' => '1.5',
            'capacidad' => '6407.0', 'fecha_sincronizacion' => '2026-03-03 10:30:00',
        ], $extra);
    }

    private function fingir(array ...$filas): void
    {
        Http::fake(['dispensario.test/*' => Http::response(['error' => false, 'message' => 'Sin errores', 'data' => $filas])]);
    }

    private function nivel(): TestResponse
    {
        $r = $this->getJson(self::RUTA);
        $this->assertStringNotContainsString(self::TOKEN, $r->getContent());

        return $r;
    }

    public function test_devuelve_la_lectura_y_la_diferencia_contra_el_libro(): void
    {
        $this->rellenar($this->taller, '2026-03-02 08:00:00', 1000, 25000);
        $this->despachar($this->taller, '2026-03-03 09:00:00', 100);
        $this->fingir($this->fila());

        $r = $this->nivel()->assertOk();

        $r->assertJsonPath('data.configurado', true)
            ->assertJsonPath('data.tanque_id', $this->taller->id)
            ->assertJsonPath('data.lectura.volumen_litros', 830.5)
            ->assertJsonPath('data.lectura.capacidad_litros', 6407)
            ->assertJsonPath('data.lectura.porcentaje', 13)
            ->assertJsonPath('data.lectura.temperatura', 17.4)
            ->assertJsonPath('data.lectura.nivel_agua', 1.5)
            ->assertJsonPath('data.lectura.atrasada', false)
            ->assertJsonPath('data.comparacion.existencia_litros', 900)
            ->assertJsonPath('data.comparacion.diferencia_litros', -69.5)
            ->assertJsonPath('data.aviso', null);
        $this->assertTrue(Carbon::parse($r->json('data.lectura.leido_at'))->eq(Carbon::parse('2026-03-03 10:30:00')));

        Http::assertSent(function (Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);

            return str_starts_with($request->url(), 'https://dispensario.test/api/inventario.php')
                && $q['token'] === self::TOKEN
                && $q['fechaHoraInicio'] === '2026-03-01 12:00:00'
                && $q['fechaHoraFin'] === '2026-03-03 23:59:59';
        });
    }

    public function test_compara_con_la_existencia_a_la_hora_de_la_lectura_y_no_con_la_actual(): void
    {
        $this->rellenar($this->taller, '2026-03-02 08:00:00', 1000, 25000);
        $this->despachar($this->taller, '2026-03-03 11:00:00', 400); // después de la lectura de las 10:30
        $this->fingir($this->fila(['volumen' => '990']));

        $this->nivel()->assertOk()
            ->assertJsonPath('data.comparacion.existencia_litros', 1000)
            ->assertJsonPath('data.comparacion.diferencia_litros', -10);
    }

    public function test_un_movimiento_cancelado_no_cuenta_en_la_comparacion(): void
    {
        $this->rellenar($this->taller, '2026-03-02 08:00:00', 1000, 25000);
        $d = $this->despachar($this->taller, '2026-03-03 09:00:00', 400);
        CombustibleMovimiento::whereKey($d->id)->update(['estado' => CombustibleMovimiento::ESTADO_CANCELADO]);
        $this->fingir($this->fila(['volumen' => '1000']));

        $this->nivel()->assertOk()->assertJsonPath('data.comparacion.diferencia_litros', 0);
    }

    public function test_sin_movimientos_anteriores_no_hay_comparacion(): void
    {
        $this->rellenar($this->taller, '2026-03-03 11:30:00', 1000, 25000);
        $this->fingir($this->fila());

        $this->nivel()->assertOk()
            ->assertJsonPath('data.lectura.volumen_litros', 830.5)
            ->assertJsonPath('data.comparacion', null);
    }

    public function test_una_lectura_de_mas_de_24_horas_se_marca_atrasada(): void
    {
        $this->fingir($this->fila(['fecha_sincronizacion' => '2026-03-02 11:59:59']));
        $this->nivel()->assertOk()->assertJsonPath('data.lectura.atrasada', true);
    }

    public function test_toma_la_lectura_mas_reciente_y_prefiere_fecha_hora(): void
    {
        $this->fingir(
            $this->fila(['volumen' => '500', 'fecha_hora' => '2026-03-03 08:00:00', 'fecha_sincronizacion' => '2026-03-03 11:59:00']),
            $this->fila(['volumen' => '700', 'fecha_hora' => '2026-03-03 09:00:00']),
            $this->fila(['volumen' => 'x', 'fecha_hora' => '2026-03-03 11:00:00']),
            $this->fila(['volumen' => '900', 'fecha_sincronizacion' => 'sin fecha']),
        );

        $this->nivel()->assertOk()->assertJsonPath('data.lectura.volumen_litros', 700);
    }

    public function test_descarta_fechas_en_cero_o_futuras(): void
    {
        $this->fingir(
            $this->fila(['volumen' => '700', 'fecha_hora' => '0000-00-00 00:00:00']), // vale su fecha_sincronizacion
            $this->fila(['volumen' => '900', 'fecha_sincronizacion' => '2027-01-01 00:00:00']),
        );

        $r = $this->nivel()->assertOk()->assertJsonPath('data.lectura.volumen_litros', 700);
        $this->assertTrue(Carbon::parse($r->json('data.lectura.leido_at'))->eq(Carbon::parse('2026-03-03 10:30:00')));
    }

    public function test_otra_direccion_no_reutiliza_la_lectura_anterior(): void
    {
        $this->fingir($this->fila());
        $this->nivel()->assertOk();

        config(['combustible.dispensador.url' => 'https://otro.test/api']);
        Http::fake(['otro.test/*' => Http::response('boom', 500)]);
        $this->nivel()->assertOk()->assertJsonPath('data.lectura', null);
    }

    public function test_sin_capacidad_en_la_api_usa_la_del_tanque(): void
    {
        $this->taller->update(['capacidad_litros' => 1661]);
        $this->fingir($this->fila(['capacidad' => null]));

        $this->nivel()->assertOk()
            ->assertJsonPath('data.lectura.capacidad_litros', 1661)
            ->assertJsonPath('data.lectura.porcentaje', 50);
    }

    public function test_sin_lecturas_lo_dice(): void
    {
        $this->fingir();

        $this->nivel()->assertOk()
            ->assertJsonPath('data.lectura', null)
            ->assertJsonPath('data.aviso', 'El dispensador no tiene lecturas del nivel del tanque.');
    }

    public function test_reutiliza_la_lectura_cinco_minutos(): void
    {
        $this->fingir($this->fila());
        $this->nivel()->assertOk();
        $this->travelTo('2026-03-03 12:04:00');
        $this->nivel()->assertOk()->assertJsonPath('data.lectura.volumen_litros', 830.5);
        Http::assertSentCount(1);

        $this->travelTo('2026-03-03 12:06:00');
        $this->nivel()->assertOk();
        Http::assertSentCount(2);
    }

    public function test_si_la_api_falla_muestra_la_ultima_lectura_con_aviso_y_no_insiste(): void
    {
        $falla = false;
        $llamadas = 0; // Http::recorded() no cuenta las que fallan al conectar.
        Http::fake(function () use (&$falla, &$llamadas) {
            $llamadas++;
            if ($falla) {
                throw new ConnectionException('timeout https://dispensario.test/api/inventario.php?token=' . self::TOKEN);
            }

            return Http::response(['error' => false, 'data' => [$this->fila()]]);
        });
        $this->nivel()->assertOk()->assertJsonPath('data.aviso', null);

        $falla = true;
        $this->travelTo('2026-03-03 12:10:00');
        $this->nivel()->assertOk()
            ->assertJsonPath('data.lectura.volumen_litros', 830.5)
            ->assertJsonPath('data.aviso', 'No se pudo conectar con el dispensador.');
        $this->assertSame(3, $llamadas, 'Una buena y dos intentos fallidos.');

        $this->travelTo('2026-03-03 12:10:30');
        $this->nivel()->assertOk()->assertJsonPath('data.aviso', 'No se pudo conectar con el dispensador.');
        $this->assertSame(3, $llamadas, 'Dentro del minuto no se vuelve a llamar.');

        $falla = false;
        $this->travelTo('2026-03-03 12:11:31');
        $this->nivel()->assertOk()->assertJsonPath('data.aviso', null);
        $this->assertSame(4, $llamadas);
    }

    public function test_si_nunca_hubo_lectura_y_la_api_falla_responde_200_con_el_aviso(): void
    {
        Http::fake(['*' => Http::response('boom', 500)]);

        $this->nivel()->assertOk()
            ->assertJsonPath('data.lectura', null)
            ->assertJsonPath('data.comparacion', null)
            ->assertJsonPath('data.aviso', 'El dispensador respondió con error HTTP 500.');
        Http::assertSentCount(2);
    }

    public function test_sin_configurar_no_llama(): void
    {
        config(['combustible.dispensador.token' => null]);
        Http::fake();

        $this->nivel()->assertOk()
            ->assertJsonPath('data.configurado', false)
            ->assertJsonPath('data.tanque_id', null)
            ->assertJsonPath('data.lectura', null)
            ->assertJsonPath('data.aviso', null);
        Http::assertNothingSent();
    }

    public function test_tanque_inexistente_ajeno_o_sin_dispensador_avisa_sin_llamar(): void
    {
        Http::fake();

        config(['combustible.dispensador.tanque_id' => '999999']);
        $this->nivel()->assertOk()
            ->assertJsonPath('data.tanque_id', null)
            ->assertJsonPath('data.aviso', 'El tanque configurado para el dispensador no existe o no es de Splendid Farms.');

        config(['combustible.dispensador.tanque_id' => (string) $this->taller->id]);
        $this->taller->update(['tiene_dispensador' => false]);
        $this->nivel()->assertOk()
            ->assertJsonPath('data.aviso', 'El tanque configurado para el dispensador no está marcado con dispensador.');

        $otra = Enterprise::create(['name' => 'Otra', 'slug' => 'otraempresa', 'description' => 'Otra', 'is_active' => true, 'asset_code_prefix' => 'OT']);
        $this->taller->update(['tiene_dispensador' => true, 'enterprise_id' => $otra->id]);
        $this->nivel()->assertOk()
            ->assertJsonPath('data.aviso', 'El tanque configurado para el dispensador no existe o no es de Splendid Farms.');

        Http::assertNothingSent();
    }

    public function test_leer_el_nivel_no_cambia_el_libro(): void
    {
        $this->rellenar($this->taller, '2026-03-02 08:00:00', 1000, 25000);
        $this->fingir($this->fila(['volumen' => '10']));
        $this->nivel()->assertOk();

        $this->assertEquals(1000, (float) $this->taller->refresh()->existencia_litros);
        $this->assertSame(1, CombustibleMovimiento::count());
    }

    public function test_exige_el_permiso_view(): void
    {
        Http::fake();
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(\App\Models\User::factory()->create());

        $this->getJson(self::RUTA)->assertForbidden();
        Http::assertNothingSent();
    }
}
