<?php

namespace Tests\Feature\Combustible;

use App\Exceptions\Combustible\DispensadorNoDisponible;
use App\Exceptions\Combustible\SincronizacionOcupada;
use App\Models\Combustible\CombustibleMovimiento;
use App\Models\Combustible\CombustibleSincronizacion;
use App\Models\Combustible\CombustibleVinculoDispensador;
use App\Models\CosteoAgricola;
use App\Services\Combustible\SincronizadorDispensador;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Concerns\CreatesCombustibleFixtures;
use Tests\TestCase;

/** Combustible plan 2, tarea 4: cargas del dispensador convertidas en movimientos del libro. */
class SincronizadorDispensadorTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCombustibleFixtures;

    private const TOKEN = 'token-de-prueba';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCombustibleFixtures();

        config([
            'combustible.dispensador.url' => 'https://dispensario.test/api',
            'combustible.dispensador.token' => self::TOKEN,
            'combustible.dispensador.tanque_id' => (string) $this->taller->id,
            'combustible.dispensador.usuario_id' => (string) $this->usuario->id,
            'combustible.dispensador.habilitado' => true,
            'combustible.dispensador.margen_dias' => 2,
            'combustible.dispensador.dias_iniciales' => 7,
            'combustible.dispensador.ventana_dias' => 7,
            'combustible.dispensador.reintento_ms' => 0,
        ]);
        Sleep::fake();
        Carbon::setTestNow('2026-03-03 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function cargaApi(array $extra = []): array
    {
        return array_merge([
            'id' => 101, 'folio' => 'F-9', 'fecha_hora' => '2026-03-02 10:00:00', 'volumen' => '40',
            'vehiculo_id' => 15, 'vehiculo_nombre' => 'Tractor 15', 'lote_nombre' => 'Lote 7',
            'conductor_nombre' => 'Juan Pérez', 'kilometraje_final' => '1234.5',
        ], $extra);
    }

    private function fingir(array ...$cargas): void
    {
        Http::fake(['dispensario.test/*' => Http::response(['error' => false, 'data' => $cargas])]);
    }

    private function vinculoVehiculo(string $clave, array $destino): CombustibleVinculoDispensador
    {
        return CombustibleVinculoDispensador::create([
            'enterprise_id' => $this->empresa->id, 'tipo' => CombustibleVinculoDispensador::TIPO_VEHICULO,
            'clave_externa' => $clave, 'nombre_externo' => 'Vehículo ' . $clave, 'created_by' => $this->usuario->id,
        ] + $destino);
    }

    private function vinculoLote(string $clave, array $destino): CombustibleVinculoDispensador
    {
        return CombustibleVinculoDispensador::create([
            'enterprise_id' => $this->empresa->id, 'tipo' => CombustibleVinculoDispensador::TIPO_LOTE,
            'clave_externa' => $clave, 'nombre_externo' => $clave,
        ] + $destino);
    }

    private function sincronizar(string $origen = 'programada'): CombustibleSincronizacion
    {
        return app(SincronizadorDispensador::class)->sincronizar($origen);
    }

    private function dispensadas()
    {
        return CombustibleMovimiento::where('origen', CombustibleMovimiento::ORIGEN_DISPENSADOR);
    }

    public function test_carga_de_maquina_ligada_crea_despacho_costeado(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 100, 2500);
        $this->vinculoVehiculo('15', ['fixed_asset_id' => $this->tractor->id]);
        $this->vinculoLote('lote 7', ['lote_id' => $this->lote->id]);
        $this->fingir($this->cargaApi());

        $sync = $this->sincronizar();

        $this->assertSame("ok", $sync->estado);
        $this->assertSame(1, $sync->nuevas);
        $this->assertSame(0, $sync->por_revisar);
        $mov = $this->dispensadas()->sole();
        $this->assertSame('despacho', $mov->tipo);
        $this->assertSame('101', $mov->id_externo);
        $this->assertSame($this->taller->id, $mov->tanque_id);
        $this->assertSame($this->tractor->id, $mov->fixed_asset_id);
        $this->assertSame($this->lote->id, $mov->lote_id);
        $this->assertSame('vigente', $mov->estado);
        $this->assertSame('15', $mov->vehiculo_clave);
        $this->assertSame('Tractor 15', $mov->vehiculo_externo);
        $this->assertSame('Lote 7', $mov->lote_externo);
        $this->assertSame('Juan Pérez', $mov->operador_nombre);
        $this->assertSame('Triton folio F-9', $mov->observaciones);
        $this->assertEquals(1234.5, (float) $mov->km_horas);
        $this->assertSame('2026-03-02 10:00:00', $mov->fecha_hora->format('Y-m-d H:i:s'));
        $this->assertEquals(25, (float) $mov->costo_unitario);
        $this->assertEquals(1000, (float) $mov->importe);
        $this->assertSame(1, CosteoAgricola::where('tipo_fuente', CosteoAgricola::TIPO_FUENTE_COMBUSTIBLE)
            ->where('fuente_id', $mov->id)->count());
        $this->assertEquals(60, (float) $this->taller->fresh()->existencia_litros);
    }

    public function test_carga_con_lote_todos_marca_es_todos(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 100, 2500);
        $this->vinculoVehiculo('15', ['fixed_asset_id' => $this->tractor->id]);
        $this->vinculoLote('lote 7', ['es_todos' => true]);
        $this->fingir($this->cargaApi());

        $this->sincronizar();

        $mov = $this->dispensadas()->sole();
        $this->assertTrue($mov->es_todos);
        $this->assertNull($mov->lote_id);
        $this->assertSame('vigente', $mov->estado);
    }

    public function test_carga_de_vehiculo_ligado_a_tanque_crea_traspaso(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 100, 2500);
        $this->vinculoVehiculo('22', ['combustible_tanque_id' => $this->movil->id]);
        $this->fingir($this->cargaApi(['id' => 202, 'vehiculo_id' => 22, 'volumen' => '50']));

        $sync = $this->sincronizar();

        $this->assertSame(1, $sync->nuevas);
        $salida = $this->dispensadas()->where('tipo', 'traspaso_salida')->sole();
        $this->assertSame('202', $salida->id_externo);
        $this->assertSame($this->taller->id, $salida->tanque_id);
        $this->assertSame($this->movil->id, $salida->tanque_contraparte_id);
        $this->assertEquals(50, (float) $salida->litros);
        $entrada = CombustibleMovimiento::where('tipo', 'traspaso_entrada')->sole();
        $this->assertSame($this->movil->id, $entrada->tanque_id);
        $this->assertSame('dispensador', $entrada->origen);
        $this->assertEquals(50, (float) $this->movil->fresh()->existencia_litros);
        $this->assertEquals(50, (float) $this->taller->fresh()->existencia_litros);
        $this->assertEquals(1250, (float) $this->movil->fresh()->valor_total);
    }

    public function test_vehiculo_sin_ligar_queda_por_revisar_y_descuenta(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 100, 2500);
        $this->fingir($this->cargaApi());

        $sync = $this->sincronizar();

        $this->assertSame(1, $sync->nuevas);
        $this->assertSame(1, $sync->por_revisar);
        $mov = $this->dispensadas()->sole();
        $this->assertSame('por_revisar', $mov->estado);
        $this->assertSame('vehiculo_sin_ligar', $mov->motivo_revision);
        $this->assertSame('15', $mov->vehiculo_clave);
        $this->assertSame('Lote 7', $mov->lote_externo);
        $this->assertNull($mov->fixed_asset_id);
        $this->assertEquals(60, (float) $this->taller->fresh()->existencia_litros);
        $this->assertSame(0, CosteoAgricola::where('tipo_fuente', CosteoAgricola::TIPO_FUENTE_COMBUSTIBLE)->count());
    }

    public function test_carga_sin_vehiculo_ni_clave_queda_por_revisar(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 100, 2500);
        $this->fingir($this->cargaApi(['vehiculo_id' => 0, 'implemento_id' => null]));

        $this->sincronizar();

        $mov = $this->dispensadas()->sole();
        $this->assertSame('vehiculo_sin_ligar', $mov->motivo_revision);
        $this->assertNull($mov->vehiculo_clave);
    }

    public function test_vinculo_con_destinos_nulos_cuenta_como_sin_ligar(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 100, 2500);
        $this->vinculoVehiculo('15', []); // la máquina ligada se borró
        $this->fingir($this->cargaApi());

        $this->sincronizar();

        $this->assertSame('vehiculo_sin_ligar', $this->dispensadas()->sole()->motivo_revision);
    }

    public function test_vehiculo_ligado_al_tanque_del_dispensador_no_es_traspaso_a_si_mismo(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 100, 2500);
        $this->vinculoVehiculo('15', ['combustible_tanque_id' => $this->taller->id]);
        $this->fingir($this->cargaApi());

        $sync = $this->sincronizar();

        $this->assertSame(1, $sync->nuevas);
        $this->assertSame(0, $sync->errores);
        $this->assertSame(0, CombustibleMovimiento::where('tipo', 'like', 'traspaso%')->count());
        $this->assertSame('vehiculo_sin_ligar', $this->dispensadas()->sole()->motivo_revision);
    }

    public function test_lote_de_triton_sin_ligar_queda_por_revisar(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 100, 2500);
        $this->vinculoVehiculo('15', ['fixed_asset_id' => $this->tractor->id]);
        $this->fingir($this->cargaApi());

        $sync = $this->sincronizar();

        $this->assertSame(1, $sync->por_revisar);
        $mov = $this->dispensadas()->sole();
        $this->assertSame('por_revisar', $mov->estado);
        $this->assertSame('lote_sin_ligar', $mov->motivo_revision);
        $this->assertSame($this->tractor->id, $mov->fixed_asset_id);
        $this->assertNull($mov->lote_id);
        $this->assertSame('Lote 7', $mov->lote_externo);
    }

    public function test_carga_de_maquina_sin_lote_es_vigente(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 100, 2500);
        $this->vinculoVehiculo('15', ['fixed_asset_id' => $this->tractor->id]);
        $this->fingir($this->cargaApi(['lote_nombre' => '  ']));

        $sync = $this->sincronizar();

        $this->assertSame(0, $sync->por_revisar);
        $mov = $this->dispensadas()->sole();
        $this->assertSame('vigente', $mov->estado);
        $this->assertNull($mov->lote_externo);
    }

    public function test_la_misma_carga_dos_veces_es_una_sola(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 100, 2500);
        $this->vinculoVehiculo('22', ['combustible_tanque_id' => $this->movil->id]);
        $this->fingir(
            $this->cargaApi(['id' => 202, 'vehiculo_id' => 22, 'volumen' => '50']),
            $this->cargaApi(['id' => 203, 'vehiculo_id' => 99, 'volumen' => '10']),
        );

        $primera = $this->sincronizar();
        $segunda = $this->sincronizar();

        $this->assertSame(2, $primera->nuevas);
        $this->assertSame(0, $segunda->nuevas);
        $this->assertSame(2, $segunda->duplicadas);
        $this->assertSame(2, $this->dispensadas()->count() - 1); // salida + despacho; la entrada del traspaso no lleva id
        $this->assertSame(1, $this->dispensadas()->where('id_externo', '202')->count());
        $this->assertSame(1, $this->dispensadas()->where('id_externo', '203')->count());
        $this->assertEquals(40, (float) $this->taller->fresh()->existencia_litros);
        $this->assertSame(2, CombustibleSincronizacion::count());
    }

    public function test_una_carga_repetida_en_la_misma_respuesta_es_duplicada(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 100, 2500);
        $this->fingir($this->cargaApi(), $this->cargaApi());

        $sync = $this->sincronizar();

        $this->assertSame(1, $sync->nuevas);
        $this->assertSame(1, $sync->duplicadas);
    }

    public function test_dos_corridas_a_la_vez(): void
    {
        $this->fingir($this->cargaApi());
        $candado = Cache::lock('combustible:dispensador', 900);
        $this->assertTrue($candado->get());

        try {
            $this->sincronizar();
            $this->fail('Debió lanzar SincronizacionOcupada.');
        } catch (SincronizacionOcupada) {
            $this->assertSame(0, CombustibleSincronizacion::count());
            Http::assertNothingSent();
        } finally {
            $candado->release();
        }

        // Liberado el candado, la siguiente corrida sí avanza.
        $this->assertSame('ok', $this->sincronizar()->estado);
    }

    public function test_el_candado_se_libera_aunque_falle(): void
    {
        Http::fake(['*' => Http::response(['error' => true, 'message' => 'Sin servicio'])]);

        $this->assertSame('error', $this->sincronizar()->estado);

        $candado = Cache::lock('combustible:dispensador', 900);
        $this->assertTrue($candado->get());
        $candado->release();
    }

    public function test_carga_sin_existencia_no_se_rechaza(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 30, 750);
        $this->vinculoVehiculo('15', ['fixed_asset_id' => $this->tractor->id]);
        $this->vinculoLote('lote 7', ['lote_id' => $this->lote->id]);
        $this->fingir($this->cargaApi()); // 40 L con solo 30 L

        $sync = $this->sincronizar();

        $this->assertSame('ok', $sync->estado);
        $this->assertSame(1, $sync->nuevas);
        $this->assertSame(0, $sync->errores);
        $this->assertEquals(-10, (float) $this->taller->fresh()->existencia_litros);

        // Entra el relleno que faltaba, con fecha anterior a la carga: la carga se recalcula.
        $this->rellenar($this->taller, '2026-03-02 06:00', 100, 2500);

        $mov = $this->dispensadas()->sole()->fresh();
        $this->assertEquals(25, (float) $mov->costo_unitario);
        $this->assertEquals(1000, (float) $mov->importe);
        $this->assertEquals(90, (float) $this->taller->fresh()->existencia_litros);
    }

    public function test_ventana_usa_la_ultima_carga_menos_el_margen(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 100, 2500);
        $this->despachar($this->taller, '2026-03-10 10:00', 5, ['origen' => 'dispensador', 'id_externo' => '50']);
        Carbon::setTestNow('2026-03-11 12:00:00');
        $this->fingir();

        $sync = $this->sincronizar();

        $this->assertSame('2026-03-08 10:00:00', $sync->desde->format('Y-m-d H:i:s'));
        $this->assertSame('2026-03-11 12:00:00', $sync->hasta->format('Y-m-d H:i:s'));
        Http::assertSent(function (Request $r) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

            return ($q['fechaHoraInicio'] ?? null) === '2026-03-08 10:00:00'
                && ($q['fechaHoraFin'] ?? null) === '2026-03-11 12:00:00';
        });
    }

    public function test_la_ventana_cuenta_los_traspasos_de_salida_del_dispensador(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 100, 2500);
        app(\App\Services\Combustible\LibroTanque::class)->registrarTraspaso($this->taller, $this->movil, [
            'fecha_hora' => '2026-03-10 10:00:00', 'litros' => 5, 'origen' => 'dispensador', 'id_externo' => '51',
        ], $this->usuario->id, permitirNegativo: true);
        Carbon::setTestNow('2026-03-11 12:00:00');
        $this->fingir();

        $this->assertSame('2026-03-08 10:00:00', $this->sincronizar()->desde->format('Y-m-d H:i:s'));
    }

    public function test_sin_cargas_previas_pide_los_dias_iniciales(): void
    {
        $this->fingir();

        $sync = $this->sincronizar();

        $this->assertSame('2026-02-24 12:00:00', $sync->desde->format('Y-m-d H:i:s'));
    }

    public function test_pide_en_tramos_de_la_ventana(): void
    {
        config(['combustible.dispensador.ventana_dias' => 2]);
        $this->fingir();

        $this->sincronizar(); // 2026-02-24 12:00 -> 2026-03-03 12:00 en tramos de 2 días

        $inicios = [];
        Http::assertSent(function (Request $r) use (&$inicios) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            $inicios[] = $q['fechaHoraInicio'];

            return true;
        });
        $this->assertSame(
            ['2026-02-24 12:00:00', '2026-02-26 12:00:00', '2026-02-28 12:00:00', '2026-03-02 12:00:00'],
            $inicios
        );
    }

    public function test_desde_y_hasta_manuales(): void
    {
        $this->fingir();

        $sync = app(SincronizadorDispensador::class)->sincronizar(
            'manual', $this->usuario->id, Carbon::parse('2026-03-01 00:00:00'), Carbon::parse('2026-03-02 00:00:00')
        );

        $this->assertSame('manual', $sync->origen);
        $this->assertSame($this->usuario->id, $sync->user_id);
        $this->assertSame($this->empresa->id, $sync->enterprise_id);
        $this->assertSame('2026-03-01 00:00:00', $sync->desde->format('Y-m-d H:i:s'));
        $this->assertSame('2026-03-02 00:00:00', $sync->hasta->format('Y-m-d H:i:s'));
    }

    public function test_api_caida_deja_la_corrida_en_error(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 100, 2500);
        Http::fake(['*' => Http::response('boom', 500)]);

        $sync = $this->sincronizar();

        $this->assertSame('error', $sync->estado);
        $this->assertNotEmpty($sync->mensaje);
        $this->assertStringNotContainsString(self::TOKEN, (string) $sync->mensaje);
        $this->assertStringNotContainsString(self::TOKEN, json_encode($sync->fresh()->toArray()));
        $this->assertSame(0, $sync->nuevas);
        $this->assertNotNull($sync->finished_at);
        $this->assertSame(0, $this->dispensadas()->count());
        $this->assertEquals(100, (float) $this->taller->fresh()->existencia_litros);
    }

    public function test_si_la_api_falla_a_media_corrida_lo_registrado_se_queda(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 100, 2500);
        config(['combustible.dispensador.ventana_dias' => 2]);
        Http::fake(['dispensario.test/*' => Http::sequence()
            ->push(['error' => false, 'data' => [$this->cargaApi()]])
            ->push('boom', 500)]);

        $sync = $this->sincronizar();

        $this->assertSame('error', $sync->estado);
        $this->assertSame(1, $sync->nuevas);
        $this->assertSame(1, $this->dispensadas()->count());
    }

    public function test_el_mensaje_de_error_nunca_lleva_el_token(): void
    {
        Http::fake(['*' => Http::response(['error' => true, 'message' => 'Falló token=' . self::TOKEN . ' ya'])]);

        $sync = $this->sincronizar();

        $this->assertSame('error', $sync->estado);
        $this->assertStringNotContainsString(self::TOKEN, (string) $sync->mensaje);
    }

    public function test_carga_invalida_no_detiene_las_demas(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 100, 2500);
        $this->fingir(
            $this->cargaApi(['id' => 301, 'volumen' => 0]),
            $this->cargaApi(['id' => 302, 'volumen' => 'abc']),
            $this->cargaApi(['id' => null]),
            $this->cargaApi(['id' => 304, 'fecha_hora' => 'no es fecha']),
            $this->cargaApi(['id' => 305, 'fecha_hora' => null]),
            $this->cargaApi(['id' => 306, 'volumen' => '10']),
        );

        $sync = $this->sincronizar();

        $this->assertSame('ok', $sync->estado);
        $this->assertSame(1, $sync->nuevas);
        $this->assertSame(5, $sync->errores);
        $this->assertEqualsCanonicalizing(['301', '302', null, '304', '305'], array_map(fn ($d) => $d['id_externo'], $sync->detalle));
        $this->assertNotEmpty($sync->detalle[0]['mensaje']);
        $this->assertSame(1, $this->dispensadas()->count());
    }

    public function test_el_detalle_guarda_a_lo_mas_50_errores(): void
    {
        $malas = [];
        foreach (range(1, 60) as $i) {
            $malas[] = $this->cargaApi(['id' => 400 + $i, 'volumen' => 0]);
        }
        $this->fingir(...$malas);

        $sync = $this->sincronizar();

        $this->assertSame(60, $sync->errores);
        $this->assertCount(50, $sync->detalle);
    }

    public function test_un_error_inesperado_en_una_carga_no_detiene_las_demas(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 100, 2500);
        // Un tanque de otra empresa no se puede traspasar: la validación del libro falla solo para esa carga.
        $otra = \App\Models\Enterprise::create(['name' => 'Otra', 'slug' => 'otra', 'description' => 'x', 'is_active' => true, 'asset_code_prefix' => 'OT']);
        $ajeno = \App\Models\Combustible\CombustibleTanque::create([
            'enterprise_id' => $otra->id, 'fixed_asset_id' => $this->crearActivoCombustible('SF-AF-900099', 'Ajeno', $this->subcategoriaTanque)->id,
            'nombre' => 'Ajeno', 'tipo_combustible' => 'diesel', 'capacidad_litros' => 100,
        ]);
        $this->vinculoVehiculo('22', ['combustible_tanque_id' => $ajeno->id]);
        $this->fingir(
            $this->cargaApi(['id' => 501, 'vehiculo_id' => 22]),
            $this->cargaApi(['id' => 502, 'volumen' => '10']),
        );

        $sync = $this->sincronizar();

        $this->assertSame(1, $sync->nuevas);
        $this->assertSame(1, $sync->errores);
        $this->assertSame('501', $sync->detalle[0]['id_externo']);
    }

    public function test_corrida_programada_atribuye_las_cargas_al_usuario_configurado(): void
    {
        $otro = \App\Models\User::factory()->create(['role' => 'user']);
        config(['combustible.dispensador.usuario_id' => (string) $otro->id]);
        $this->rellenar($this->taller, '2026-03-01 08:00', 100, 2500);
        // El vínculo lo creó otro usuario: no cuenta.
        $this->vinculoVehiculo('15', ['fixed_asset_id' => $this->tractor->id]);
        $this->vinculoLote('lote 7', ['lote_id' => $this->lote->id]);
        $this->fingir(
            $this->cargaApi(),                                                   // vigente y costeada
            $this->cargaApi(['id' => 102, 'vehiculo_id' => 99, 'fecha_hora' => '2026-03-02 11:00:00']), // por revisar
        );

        $sync = $this->sincronizar();

        $this->assertSame(2, $sync->nuevas);
        $this->assertSame(1, $sync->por_revisar);
        $vigente = $this->dispensadas()->where('id_externo', '101')->sole();
        $revisar = $this->dispensadas()->where('id_externo', '102')->sole();
        $this->assertSame('vigente', $vigente->estado);
        $this->assertSame('por_revisar', $revisar->estado);
        $this->assertSame($otro->id, $vigente->created_by);
        $this->assertSame($otro->id, $revisar->created_by);
        $costeo = CosteoAgricola::where('fuente_id', $vigente->id)->sole();
        $this->assertSame($otro->id, $costeo->user_id);
    }

    public function test_un_traspaso_programado_lleva_al_usuario_configurado(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 100, 2500);
        $this->vinculoVehiculo('22', ['combustible_tanque_id' => $this->movil->id]);
        $this->fingir($this->cargaApi(['id' => 202, 'vehiculo_id' => 22]));

        $this->sincronizar();

        $this->assertSame(2, CombustibleMovimiento::where('tipo', 'like', 'traspaso%')->where('created_by', $this->usuario->id)->count());
    }

    public function test_corrida_manual_atribuye_las_cargas_a_quien_la_lanza(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 100, 2500);
        $otro = \App\Models\User::factory()->create(['role' => 'user']);
        $this->vinculoVehiculo('15', ['fixed_asset_id' => $this->tractor->id]);
        $this->vinculoLote('lote 7', ['lote_id' => $this->lote->id]);
        $this->fingir($this->cargaApi());

        $sync = app(SincronizadorDispensador::class)->sincronizar('manual', $otro->id);

        $mov = $this->dispensadas()->sole();
        $this->assertSame($otro->id, $mov->created_by);
        $this->assertSame($otro->id, CosteoAgricola::where('fuente_id', $mov->id)->sole()->user_id);
        $this->assertSame($otro->id, $sync->user_id);
    }

    public function test_una_corrida_manual_no_necesita_el_usuario_configurado(): void
    {
        config(['combustible.dispensador.usuario_id' => null]);
        $this->rellenar($this->taller, '2026-03-01 08:00', 100, 2500);
        $this->fingir($this->cargaApi());

        $sync = app(SincronizadorDispensador::class)->sincronizar('manual', $this->usuario->id);

        $this->assertSame('ok', $sync->estado);
        $this->assertSame($this->usuario->id, $this->dispensadas()->sole()->created_by);
    }

    /** @dataProvider usuariosInvalidos */
    public function test_sin_usuario_valido_la_corrida_termina_en_error_sin_leer_el_dispensador($valor): void
    {
        config(['combustible.dispensador.usuario_id' => $valor === 'INEXISTENTE' ? '999999' : $valor]);
        $this->vinculoVehiculo('15', ['fixed_asset_id' => $this->tractor->id]);
        Http::fake();

        $sync = $this->sincronizar();

        Http::assertNothingSent();
        $this->assertSame('error', $sync->estado);
        $this->assertSame('Falta configurar un usuario válido para el dispensador (DISPENSADOR_USUARIO_ID).', $sync->mensaje);
        $this->assertSame(0, $sync->nuevas);
        $this->assertSame(0, $this->dispensadas()->count());
        $this->assertSame(1, CombustibleSincronizacion::count());
        $this->assertNotNull($sync->finished_at);
    }

    public static function usuariosInvalidos(): array
    {
        return ['sin configurar' => [null], 'vacío' => [''], 'cero' => ['0'], 'no existe' => ['INEXISTENTE'], 'texto' => ['abc']];
    }

    public function test_comando_sin_usuario_valido_sale_con_error_sin_llamar(): void
    {
        config(['combustible.dispensador.usuario_id' => null]);
        Http::fake();

        $this->artisan('combustible:sincronizar-dispensador')->assertExitCode(1);

        Http::assertNothingSent();
        $this->assertSame('error', CombustibleSincronizacion::sole()->estado);
    }

    public function test_ultimo_movimiento_con_fecha_futura_no_invierte_la_ventana(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 100, 2500);
        $this->despachar($this->taller, '2026-03-20 10:00', 5, ['origen' => 'dispensador', 'id_externo' => '60']); // «hoy» es 2026-03-03
        $this->fingir();

        $sync = $this->sincronizar();

        $this->assertSame('2026-03-01 12:00:00', $sync->desde->format('Y-m-d H:i:s')); // hasta menos el margen (2 días)
        $this->assertSame('2026-03-03 12:00:00', $sync->hasta->format('Y-m-d H:i:s'));
        Http::assertSentCount(1);
    }

    public function test_fecha_con_zona_explicita_se_guarda_en_la_zona_de_la_aplicacion(): void
    {
        config(['app.timezone' => 'America/Mazatlan']); // UTC-7 todo el año
        $this->rellenar($this->taller, '2026-12-01 08:00', 100, 2500);
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'America/Mazatlan'));
        $this->fingir(
            $this->cargaApi(['id' => 601, 'fecha_hora' => '2026-12-01T18:00:00Z']),
            $this->cargaApi(['id' => 602, 'fecha_hora' => '2026-12-01 18:00:00']), // sin zona: hora local de pared
        );

        $this->sincronizar();

        $this->assertSame('2026-12-01 11:00:00', $this->dispensadas()->where('id_externo', '601')->sole()->fecha_hora->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-01 18:00:00', $this->dispensadas()->where('id_externo', '602')->sole()->fecha_hora->format('Y-m-d H:i:s'));
    }
    public function test_violacion_del_indice_unico_cuenta_como_duplicada(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 100, 2500);
        $this->fingir($this->cargaApi());

        // Simula que otra corrida inserta ese id_externo justo antes que esta (la consulta previa ya pasó).
        $yaInsertada = false;
        CombustibleMovimiento::creating(function (CombustibleMovimiento $m) use (&$yaInsertada) {
            if ($m->origen === 'dispensador' && ! $yaInsertada) {
                $yaInsertada = true;
                \Illuminate\Support\Facades\DB::table('combustible_movimientos')->insert([
                    'enterprise_id' => $m->enterprise_id, 'tanque_id' => $m->tanque_id, 'tipo' => 'despacho',
                    'fecha_hora' => '2026-03-02 10:00:00', 'litros' => 40, 'existencia_despues' => 0, 'valor_despues' => 0,
                    'costo_promedio_despues' => 0, 'origen' => 'dispensador', 'id_externo' => $m->id_externo,
                    'estado' => 'vigente', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        $sync = $this->sincronizar();

        $this->assertSame(0, $sync->nuevas);
        $this->assertSame(1, $sync->duplicadas);
        $this->assertSame(0, $sync->errores);
    }

    public function test_apagado_no_llama_a_la_api(): void
    {
        config(['combustible.dispensador.habilitado' => false]);
        Http::fake();

        try {
            $this->sincronizar();
            $this->fail('Debió lanzar DispensadorNoDisponible.');
        } catch (DispensadorNoDisponible $e) {
            $this->assertNotSame('', $e->getMessage());
        }

        Http::assertNothingSent();
        $this->assertSame(0, CombustibleSincronizacion::count());
    }

    public function test_tanque_configurado_que_no_sirve_lanza(): void
    {
        Http::fake();

        $this->taller->update(['tiene_dispensador' => false]);
        $this->assertTanqueNoSirve();

        $this->taller->update(['tiene_dispensador' => true]);
        config(['combustible.dispensador.tanque_id' => '999999']);
        $this->assertTanqueNoSirve();

        $otra = \App\Models\Enterprise::create(['name' => 'Otra', 'slug' => 'otra', 'description' => 'x', 'is_active' => true, 'asset_code_prefix' => 'OT']);
        $this->taller->update(['enterprise_id' => $otra->id]);
        config(['combustible.dispensador.tanque_id' => (string) $this->taller->id]);
        $this->assertTanqueNoSirve();

        Http::assertNothingSent();
    }

    private function assertTanqueNoSirve(): void
    {
        try {
            $this->sincronizar();
            $this->fail('Debió lanzar DispensadorNoDisponible.');
        } catch (DispensadorNoDisponible) {
            $this->assertSame(0, CombustibleSincronizacion::count());
        }
    }

    public function test_comando_apagado_no_llama(): void
    {
        config(['combustible.dispensador.habilitado' => false]);
        Http::fake();

        $this->artisan('combustible:sincronizar-dispensador')
            ->expectsOutput('La sincronización con el dispensador está apagada.')
            ->assertExitCode(0);

        Http::assertNothingSent();
        $this->assertSame(0, CombustibleSincronizacion::count());
    }

    public function test_comando_corre_y_muestra_el_resumen(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 100, 2500);
        $this->fingir($this->cargaApi());

        $this->artisan('combustible:sincronizar-dispensador')
            ->expectsOutputToContain('nuevas: 1')
            ->assertExitCode(0);

        $sync = CombustibleSincronizacion::sole();
        $this->assertSame('programada', $sync->origen);
        $this->assertNull($sync->user_id);
        $this->assertSame(1, $this->dispensadas()->count());
    }

    public function test_comando_acepta_desde_y_hasta(): void
    {
        $this->fingir();

        $this->artisan('combustible:sincronizar-dispensador', ['--desde' => '2026-03-01 00:00:00', '--hasta' => '2026-03-02 00:00:00'])
            ->assertExitCode(0);

        $sync = CombustibleSincronizacion::sole();
        $this->assertSame('2026-03-01 00:00:00', $sync->desde->format('Y-m-d H:i:s'));
        $this->assertSame('2026-03-02 00:00:00', $sync->hasta->format('Y-m-d H:i:s'));
    }

    public function test_comando_con_fecha_invalida_falla_sin_llamar(): void
    {
        Http::fake();

        $this->artisan('combustible:sincronizar-dispensador', ['--desde' => 'ayer-por-la-tarde-quizas'])
            ->assertExitCode(1);

        Http::assertNothingSent();
    }

    public function test_comando_con_corrida_en_curso_no_falla(): void
    {
        Http::fake();
        $candado = Cache::lock('combustible:dispensador', 900);
        $candado->get();

        try {
            $this->artisan('combustible:sincronizar-dispensador')->assertExitCode(0);
        } finally {
            $candado->release();
        }

        Http::assertNothingSent();
    }

    public function test_comando_con_api_caida_sale_con_error(): void
    {
        Http::fake(['*' => Http::response('boom', 500)]);

        $this->artisan('combustible:sincronizar-dispensador')->assertExitCode(1);

        $this->assertSame('error', CombustibleSincronizacion::sole()->estado);
    }

    public function test_el_comando_esta_programado_cada_15_minutos(): void
    {
        $evento = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'combustible:sincronizar-dispensador'));

        $this->assertNotNull($evento);
        $this->assertSame('*/15 * * * *', $evento->expression);
        $this->assertTrue($evento->withoutOverlapping);
        $this->assertTrue($evento->runInBackground);
    }
}
