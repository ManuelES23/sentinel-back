<?php

namespace Tests\Feature\Empaque;

use App\Models\CalidadEmpaque;
use App\Models\EmbarqueEmpaque;
use App\Models\EmbarqueEmpaqueDetalle;
use App\Models\Entity;
use App\Models\ProduccionEmpaque;
use App\Models\ProduccionEmpaqueDetalle;
use App\Models\RezagaEmpaque;
use App\Models\TipoCarga;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesReporteEmpaqueFixtures;
use Tests\TestCase;

/** GET dashboard/ejecutivo: el dashboard de empaque contado en cajas. */
class EjecutivoEmpaqueTest extends TestCase
{
    use CreatesReporteEmpaqueFixtures;
    use RefreshDatabase;

    private const URL = '/api/splendidfarms/operacion-agricola/empaque/dashboard/ejecutivo';

    private const HOY = '2026-02-10';

    private int $folio = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::HOY.' 12:00'));
        $this->setUpReporteEmpaqueFixtures();
        Sanctum::actingAs($this->actingUser);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Recepción y pallet de 50 cajas, ambos en la fecha dada (hoy por omisión). */
    private function dia(string $fecha = self::HOY, array $recepcion = [], array $pallet = []): array
    {
        $r = $this->crearRecepcionConProduccion(
            $this->productorPrincipal,
            'E'.++$this->folio,
            ['fecha_recepcion' => $fecha] + $recepcion,
        );
        $r['produccion']->update(['fecha_produccion' => $fecha] + $pallet);

        return $r;
    }

    private function tipo(string $nombre, float $kg): TipoCarga
    {
        return TipoCarga::create([
            'cultivo_id' => $this->cultivo->id,
            'nombre' => $nombre,
            'peso_estimado_kg' => $kg,
            'is_active' => true,
        ]);
    }

    private function embarcar(ProduccionEmpaque $pallet, int $cajas, array $embarque = [], array $detalle = []): EmbarqueEmpaque
    {
        $e = EmbarqueEmpaque::create($embarque + [
            'temporada_id' => $this->temporada->id,
            'entity_id' => $this->entity->id,
            'folio_embarque' => 'EMB-'.++$this->folio,
            'tipo_venta' => 'exportacion',
            'cliente' => 'Cliente',
            'fecha_embarque' => self::HOY,
            'status' => 'en_transito',
        ]);
        EmbarqueEmpaqueDetalle::create($detalle + [
            'embarque_id' => $e->id,
            'produccion_id' => $pallet->id,
            'cajas' => $cajas,
            'peso_kg' => $cajas * 10,
        ]);

        return $e;
    }

    private function datos(array $filtros = []): array
    {
        $query = http_build_query($filtros + ['temporada_id' => $this->temporada->id]);

        return $this->getJson(self::URL.'?'.$query)->assertOk()->assertJson(['success' => true])->json('data');
    }

    public function test_bins_hoy(): void
    {
        $this->dia(recepcion: ['tipo_carga_id' => $this->tipo('Bin', 290)->id, 'cantidad_recibida' => 10]);

        $d = $this->datos();

        $this->assertSame('bins', $d['modo']);
        $this->assertSame('hoy', $d['periodo']['clave']);
        $this->assertSame(self::HOY, $d['periodo']['desde']);
        $this->assertSame(self::HOY, $d['periodo']['hasta']);
        $this->assertFalse($d['periodo']['ultimo_movimiento']);
        $this->assertEquals(10, $d['linea']['entro']);
        $this->assertSame(1, $d['linea']['recepciones']);
        $this->assertSame(50, $d['linea']['cajas']);
        $this->assertSame(1, $d['linea']['pallets']);
        $this->assertEquals(5.0, $d['rendimiento']['periodo']);
        $this->assertEquals(5.0, $d['rendimiento']['temporada']);
    }

    public function test_kilos_en_toneladas(): void
    {
        $this->dia(recepcion: ['tipo_carga_id' => $this->tipo('KG', 1)->id, 'cantidad_recibida' => 2000]);

        $d = $this->datos();

        $this->assertSame('kilos', $d['modo']);
        $this->assertEquals(2.0, $d['linea']['entro']);
        $this->assertEquals(25.0, $d['rendimiento']['periodo']);
        $this->assertEquals(2.0, $d['por_dia'][0]['entro']);
    }

    public function test_colas_aparte(): void
    {
        $this->dia();
        $this->dia(pallet: ['is_cola' => true, 'total_cajas' => 12]);

        $d = $this->datos();

        $this->assertSame(50, $d['linea']['cajas']);
        $this->assertSame(1, $d['linea']['pallets']);
        $this->assertSame(12, $d['linea']['colas_cajas']);
    }

    public function test_hoy_sin_movimiento_usa_el_ultimo_dia(): void
    {
        $this->dia('2026-02-07');

        $d = $this->datos();

        $this->assertTrue($d['periodo']['ultimo_movimiento']);
        $this->assertSame('2026-02-07', $d['periodo']['desde']);
        $this->assertSame('2026-02-07', $d['periodo']['hasta']);
        $this->assertSame(50, $d['linea']['cajas']);
    }

    public function test_comparacion_salta_dias_sin_cajas(): void
    {
        $sabado = $this->dia('2026-02-07', ['cantidad_recibida' => 40]);
        $this->embarcar($sabado['produccion'], 20, ['fecha_embarque' => '2026-02-07']);
        // El domingo solo se recibe: no sirve para comparar cajas.
        $this->dia('2026-02-08', pallet: ['is_cola' => true]);
        $this->dia('2026-02-09');

        Carbon::setTestNow(Carbon::parse('2026-02-09 12:00'));
        $d = $this->datos();

        $this->assertSame(['desde' => '2026-02-07', 'hasta' => '2026-02-07'], $d['periodo']['comparado']);
        $this->assertEquals(40, $d['linea']['anterior']['entro']);
        $this->assertSame(50, $d['linea']['anterior']['cajas']);
        $this->assertSame(20, $d['linea']['anterior']['embarcadas']);
    }

    public function test_siete_dias_contra_los_siete_previos(): void
    {
        $this->dia('2026-02-02');
        $this->dia('2026-02-04');

        $d = $this->datos(['periodo' => '7d']);

        $this->assertSame('2026-02-04', $d['periodo']['desde']);
        $this->assertSame(self::HOY, $d['periodo']['hasta']);
        $this->assertSame(['desde' => '2026-01-28', 'hasta' => '2026-02-03'], $d['periodo']['comparado']);
        $this->assertSame(50, $d['linea']['cajas']);
        $this->assertSame(50, $d['linea']['anterior']['cajas']);
    }

    public function test_siete_dias_sin_datos_previos_no_compara(): void
    {
        $this->dia();

        $d = $this->datos(['periodo' => '7d']);

        $this->assertNull($d['periodo']['comparado']);
        $this->assertNull($d['linea']['anterior']);
    }

    public function test_temporada_y_personalizado_no_comparan(): void
    {
        $this->dia('2026-02-07');
        $this->dia('2026-02-09');

        $t = $this->datos(['periodo' => 'temporada']);
        $this->assertNull($t['periodo']['comparado']);
        $this->assertNull($t['linea']['anterior']);
        $this->assertSame('2026-02-07', $t['periodo']['desde']);
        $this->assertSame('2026-02-09', $t['periodo']['hasta']);
        $this->assertSame(100, $t['linea']['cajas']);

        $p = $this->datos(['periodo' => 'personalizado', 'from' => '2026-02-08', 'to' => '2026-02-09']);
        $this->assertNull($p['periodo']['comparado']);
        $this->assertNull($p['linea']['anterior']);
        $this->assertSame('2026-02-08', $p['periodo']['desde']);
        $this->assertSame(50, $p['linea']['cajas']);
    }

    public function test_matriz_cuadra_con_la_linea(): void
    {
        $r = $this->crearRecepcionConProduccionMultiEntrada($this->productorPrincipal, 'M', $this->productorSecundario);
        $pallet = $r['produccion'];
        $pallet->update(['fecha_produccion' => self::HOY, 'is_mixto' => true, 'en_cuarto_frio' => true, 'calibre' => '8']);
        ProduccionEmpaqueDetalle::where('numero_entrada', 2)->update(['calibre' => '10', 'presentacion' => 'Caja']);
        $this->embarcar($pallet, 30);
        $this->embarcar($pallet, 10, ['tipo_venta' => 'nacional']);
        $this->embarcar($pallet, 10, ['status' => 'cancelado']);

        $d = $this->datos();

        $this->assertSame(50, array_sum(array_column($d['matriz'], 'producidas')));
        $this->assertSame(50, $d['linea']['cajas']);
        $this->assertSame(50, $d['linea']['cuarto_frio_cajas']);
        $this->assertSame(1, $d['linea']['cuarto_frio_pallets']);
        $this->assertSame(50, array_sum(array_column($d['matriz'], 'cuarto_frio')));
        $this->assertSame(40, $d['linea']['embarcadas']);
        $this->assertSame(40, array_sum(array_column($d['matriz'], 'embarcadas')));
        $this->assertSame(30, $d['linea']['embarcadas_exportacion']);
        $this->assertSame(10, $d['linea']['embarcadas_nacional']);
        $this->assertSame(2, $d['linea']['embarques']);
        $this->assertSame(['8', '10'], $d['calibres']);
        $this->assertEquals(
            [['nombre' => 'Sin presentación', 'kg_catalogo' => 10], ['nombre' => 'Caja', 'kg_catalogo' => 10]],
            $d['presentaciones'],
        );
    }

    public function test_matriz_embarcada_cuadra_en_otro_empaque(): void
    {
        $r = $this->dia();
        $b = Entity::create([
            'branch_id' => $this->entity->branch_id,
            'entity_type_id' => $this->entity->entity_type_id,
            'code' => 'EMP-002',
            'name' => 'Empaque B',
            'slug' => 'empaque-b',
            'is_active' => true,
        ]);
        $this->embarcar($r['produccion'], 50, ['entity_id' => $b->id], ['entity_id' => $b->id]);

        $d = $this->datos(['entity_id' => $b->id]);

        $this->assertSame(50, $d['linea']['embarcadas']);
        $this->assertSame(50, array_sum(array_column($d['matriz'], 'embarcadas')));
        $this->assertSame(1, $d['linea']['embarques']);
        $this->assertSame(0, $d['linea']['cajas']);
        $this->assertSame(0, $this->datos(['entity_id' => $this->entity->id])['linea']['embarcadas']);
    }

    public function test_productores_cuadran_con_la_temporada(): void
    {
        $this->dia('2026-02-07', ['cantidad_recibida' => 10]);
        $this->crearRecepcionConProduccion($this->productorSecundario, 'S', ['cantidad_recibida' => 5])['produccion']
            ->update(['total_cajas' => 80]);
        $this->dia()['proceso']->delete();

        $d = $this->datos(['periodo' => 'hoy']);

        $this->assertSame(180, array_sum(array_column($d['productores'], 'cajas')));
        $this->assertSame(180, $this->datos(['periodo' => 'temporada'])['linea']['cajas']);
        $this->assertSame(['María López', 'Juan Pérez', 'Sin productor'], array_column($d['productores'], 'nombre'));
        $this->assertNull($d['productores'][2]['id']);
        $this->assertEquals(16.0, $d['productores'][0]['rendimiento']);
    }

    public function test_por_dia_ascendente_y_solo_dias_con_cajas(): void
    {
        $r = $this->dia('2026-02-07', ['cantidad_recibida' => 10]);
        $this->embarcar($r['produccion'], 20, ['fecha_embarque' => '2026-02-09']);
        $this->dia('2026-02-08', pallet: ['is_cola' => true]);
        $this->dia('2026-02-09', ['cantidad_recibida' => 4]);

        $d = $this->datos();

        $this->assertEquals([
            ['fecha' => '2026-02-07', 'entro' => 10, 'cajas' => 50, 'pallets' => 1, 'embarcadas' => 0],
            ['fecha' => '2026-02-09', 'entro' => 4, 'cajas' => 50, 'pallets' => 1, 'embarcadas' => 20],
        ], $d['por_dia']);
    }

    public function test_calibres_escritos_distinto_son_uno(): void
    {
        $this->dia(pallet: ['calibre' => '8 x 6', 'presentacion' => 'caja']);
        $this->dia(pallet: ['calibre' => '8x6', 'presentacion' => 'Caja', 'total_cajas' => 60]);

        $d = $this->datos();

        $this->assertCount(1, $d['matriz']);
        $this->assertSame(110, $d['matriz'][0]['producidas']);
        $this->assertSame('Caja', $d['matriz'][0]['presentacion']);
        $this->assertSame(['8×6'], $d['calibres']);
        $this->assertSame(['Caja'], array_column($d['presentaciones'], 'nombre'));
    }

    public function test_calibres_que_php_compara_como_numeros_no_se_juntan(): void
    {
        $this->dia(pallet: ['calibre' => '8']);
        $this->dia(pallet: ['calibre' => '08']);

        $d = $this->datos();

        $this->assertEqualsCanonicalizing(['8', '08'], $d['calibres']);
        $this->assertSame([50, 50], array_column($d['matriz'], 'producidas'));
    }

    public function test_presentaciones_que_php_compara_como_numeros_no_se_mezclan(): void
    {
        // En orden: «10» (60) y «9» (55). Si «10.0» (50) se sumara con «10», no cambiaría su propio lugar.
        $this->dia(pallet: ['presentacion' => '10', 'total_cajas' => 30]);
        $this->dia(pallet: ['presentacion' => '10.0', 'total_cajas' => 50]);
        $this->dia(pallet: ['presentacion' => '9', 'total_cajas' => 55]);

        $d = $this->datos();

        $this->assertSame(['9', '10.0', '10'], array_column($d['presentaciones'], 'nombre'));
        $this->assertSame([55, 50, 30], array_column($d['matriz'], 'producidas'));
    }

    public function test_temporada_abarca_los_embarques(): void
    {
        $r = $this->dia('2026-02-02');
        $this->embarcar($r['produccion'], 20, ['fecha_embarque' => '2026-02-08']);

        $d = $this->datos(['periodo' => 'temporada']);

        $this->assertSame('2026-02-02', $d['periodo']['desde']);
        $this->assertSame('2026-02-08', $d['periodo']['hasta']);
    }

    private function rezaga(float $kg): void
    {
        RezagaEmpaque::create([
            'temporada_id' => $this->temporada->id,
            'entity_id' => $this->entity->id,
            'folio_rezaga' => 'REZ-'.++$this->folio,
            'tipo_rezaga' => 'merma',
            'fecha' => self::HOY,
            'cantidad_kg' => $kg,
            'status' => 'pendiente',
        ]);
    }

    public function test_rezaga_no_capturada(): void
    {
        $this->dia(recepcion: ['peso_bascula' => 4000]);
        $this->rezaga(5);

        $r = $this->datos()['rezaga'];

        $this->assertFalse($r['capturada']);
        $this->assertEquals(5, $r['kg']);
        $this->assertEquals(0.13, $r['pct']);
    }

    public function test_rezaga_capturada(): void
    {
        $this->dia();
        $this->rezaga(200);

        $r = $this->datos()['rezaga'];

        $this->assertTrue($r['capturada']);
        $this->assertEquals(20.0, $r['pct']);
        $this->assertSame(0, $r['bins']);
        $this->assertSame(['producto'], array_column($r['tipos'], 'tipo'));
    }

    public function test_rezaga_pct_de_la_temporada_no_cambia_con_el_periodo(): void
    {
        $this->dia('2026-02-01', recepcion: ['peso_bascula' => 3000]);
        $this->dia(recepcion: ['peso_bascula' => 1000]);
        $this->rezaga(20);

        $r = $this->datos()['rezaga'];

        $this->assertEquals(2.0, $r['pct']);
        $this->assertEquals(0.5, $r['pct_temporada']);
        $this->assertFalse($r['capturada']);
    }

    public function test_kilos_con_bascula_parcial(): void
    {
        $this->dia(recepcion: ['peso_recibido_kg' => 900, 'peso_bascula' => 1100]);
        $this->dia(recepcion: ['peso_recibido_kg' => 900, 'peso_bascula' => 0]);

        $k = $this->datos()['kilos'];

        $this->assertEquals(2000, $k['recibidos']);
        $this->assertEquals(1000, $k['en_cajas']);
        $this->assertEquals(50.0, $k['aprovechamiento']);
        $this->assertEquals(10.0, $k['por_caja']);
        $this->assertEquals(50.0, $k['bascula_pct']);
    }

    public function test_calidad_del_periodo(): void
    {
        $this->dia();
        $this->assertNull($this->datos()['calidad']);

        foreach ([[self::HOY, 90], [self::HOY, 80], ['2026-02-01', 10]] as [$fecha, $cumple]) {
            CalidadEmpaque::create([
                'temporada_id' => $this->temporada->id,
                'entity_id' => $this->entity->id,
                'tipo_evaluacion' => 'empacado',
                'evaluable_type' => ProduccionEmpaque::class,
                'evaluable_id' => 1,
                'folio_evaluacion' => 'CAL-'.++$this->folio,
                'fecha_evaluacion' => $fecha,
                'porcentaje_cumple' => $cumple,
            ]);
        }

        $this->assertEquals(['muestreos' => 2, 'cumple' => 85], $this->datos()['calidad']);
    }

    public function test_temporada_vacia(): void
    {
        $d = $this->datos();

        $this->assertSame('cajas_campo', $d['modo']);
        $this->assertSame(self::HOY, $d['periodo']['desde']);
        $this->assertFalse($d['periodo']['ultimo_movimiento']);
        $this->assertNull($d['periodo']['comparado']);
        $this->assertEquals(0, $d['linea']['entro']);
        $this->assertSame(0, $d['linea']['cajas']);
        $this->assertSame(0, $d['linea']['embarcadas']);
        $this->assertNull($d['linea']['anterior']);
        $this->assertNull($d['rendimiento']['periodo']);
        $this->assertNull($d['rendimiento']['temporada']);
        $this->assertNull($d['rezaga']['pct']);
        $this->assertNull($d['rezaga']['pct_temporada']);
        $this->assertFalse($d['rezaga']['capturada']);
        $this->assertSame([], $d['matriz']);
        $this->assertSame([], $d['por_dia']);
        $this->assertSame([], $d['productores']);
        $this->assertNull($d['kilos']['aprovechamiento']);
        $this->assertNull($d['kilos']['por_caja']);
        $this->assertNull($d['kilos']['bascula_pct']);
    }

    public function test_personalizado_exige_fechas(): void
    {
        $url = self::URL.'?temporada_id='.$this->temporada->id.'&periodo=personalizado';

        $this->getJson($url.'&from=2026-02-01')->assertStatus(422)->assertJsonValidationErrors('to');
        $this->getJson($url.'&from=2026-02-05&to=2026-02-01')->assertStatus(422)->assertJsonValidationErrors('to');
        $this->getJson(self::URL)->assertStatus(422)->assertJsonValidationErrors('temporada_id');
    }

    public function test_hoy_es_el_de_mazatlan(): void
    {
        // A las 23:30 de Mazatlán ya es mañana en Ciudad de México y en UTC.
        Carbon::setTestNow(Carbon::parse(self::HOY.' 23:30', 'America/Mazatlan'));
        $this->dia();

        $d = $this->datos();

        $this->assertSame(self::HOY, $d['periodo']['desde']);
        $this->assertFalse($d['periodo']['ultimo_movimiento']);
    }
}
