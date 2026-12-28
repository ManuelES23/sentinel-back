<?php

namespace Tests\Feature\Empaque;

use App\Models\EmbarqueEmpaque;
use App\Models\EmbarqueEmpaqueDetalle;
use App\Models\Entity;
use App\Models\ProduccionEmpaque;
use App\Models\ProduccionEmpaqueDetalle;
use App\Models\TipoCarga;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesReporteEmpaqueFixtures;
use Tests\TestCase;

/** GET dashboard/ejecutivo/detalle: lo que abre cada celda, día o productor del dashboard. */
class EjecutivoEmpaqueDetalleTest extends TestCase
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

    private function embarcar(ProduccionEmpaque $pallet, int $cajas, array $embarque = []): void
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
        EmbarqueEmpaqueDetalle::create([
            'embarque_id' => $e->id,
            'produccion_id' => $pallet->id,
            'cajas' => $cajas,
            'peso_kg' => $cajas * 10,
        ]);
    }

    private function detalle(string $campo, string|int $valor, array $filtros = []): array
    {
        $query = http_build_query($filtros + [
            'temporada_id' => $this->temporada->id,
            'campo' => $campo,
            'valor' => $valor,
        ]);

        return $this->getJson(self::URL.'/detalle?'.$query)->assertOk()->assertJson(['success' => true])->json('data');
    }

    private function resumen(array $filtros = []): array
    {
        $query = http_build_query($filtros + ['temporada_id' => $this->temporada->id]);

        return $this->getJson(self::URL.'?'.$query)->assertOk()->json('data');
    }

    private function assertListasSuman(array $d): void
    {
        foreach (['presentaciones', 'calibres', 'productores', 'destinos'] as $lista) {
            $this->assertSame($d['cajas'], array_sum(array_column($d['desglose'][$lista], 'cajas')), $lista);
        }
    }

    public function test_calibre_suma_lo_escrito_distinto_y_cuadra_con_la_matriz(): void
    {
        $this->dia(pallet: ['calibre' => '8 x 6']);
        $this->dia(pallet: ['calibre' => '8x6', 'total_cajas' => 60]);
        $this->dia(pallet: ['calibre' => '10', 'total_cajas' => 40]);

        $d = $this->detalle('calibre', '8×6');

        $this->assertSame('calibre', $d['campo']);
        $this->assertSame('8×6', $d['titulo']);
        $this->assertSame(self::HOY, $d['desde']);
        $this->assertSame(self::HOY, $d['hasta']);
        $this->assertSame(110, $d['cajas']);
        $this->assertSame(110, collect($this->resumen()['matriz'])->where('calibre', '8×6')->sum('producidas'));
        $this->assertEquals(73.33, $d['pct_total']);
        $this->assertNull($d['entro']);
        $this->assertNull($d['rendimiento']);
        $this->assertSame([['nombre' => '8×6', 'cajas' => 110]], $d['desglose']['calibres']);
        $this->assertListasSuman($d);
    }

    public function test_presentacion_con_acentos_y_diagonal(): void
    {
        $this->dia(pallet: ['presentacion' => 'Cartón 18/22 LBS', 'calibre' => '8']);
        $this->dia(pallet: ['presentacion' => 'cartón 18/22 lbs', 'calibre' => '10', 'total_cajas' => 30]);
        $this->dia(pallet: ['presentacion' => 'RPC']);

        $d = $this->detalle('presentacion', 'Cartón 18/22 LBS');

        $this->assertSame('Cartón 18/22 LBS', $d['titulo']);
        $this->assertSame(80, $d['cajas']);
        $this->assertSame([['nombre' => 'Cartón 18/22 LBS', 'cajas' => 80]], $d['desglose']['presentaciones']);
        $this->assertSame([['nombre' => '8', 'cajas' => 50], ['nombre' => '10', 'cajas' => 30]], $d['desglose']['calibres']);
        $this->assertListasSuman($d);
    }

    public function test_etiquetas_numericas_parecidas_no_se_juntan(): void
    {
        $this->dia(pallet: ['calibre' => '8', 'presentacion' => '10']);
        $this->dia(pallet: ['calibre' => '08', 'presentacion' => '10.0', 'total_cajas' => 30]);

        $this->assertSame(50, $this->detalle('calibre', '8')['cajas']);
        $this->assertSame(30, $this->detalle('calibre', '08')['cajas']);
        $this->assertSame(50, $this->detalle('presentacion', '10')['cajas']);
        $this->assertSame(30, $this->detalle('presentacion', '10.0')['cajas']);
    }

    public function test_dia_trae_entrada_y_rendimiento(): void
    {
        $tipo = TipoCarga::create([
            'cultivo_id' => $this->cultivo->id, 'nombre' => 'Bin', 'peso_estimado_kg' => 290, 'is_active' => true,
        ]);
        $this->dia('2026-02-07', ['tipo_carga_id' => $tipo->id, 'cantidad_recibida' => 10]);
        $this->dia(recepcion: ['tipo_carga_id' => $tipo->id, 'cantidad_recibida' => 4]);

        // El día manda sobre el periodo elegido.
        $d = $this->detalle('dia', '2026-02-07', ['periodo' => 'hoy']);

        $this->assertSame('Sábado, 7 de febrero', $d['titulo']);
        $this->assertSame('2026-02-07', $d['desde']);
        $this->assertSame('2026-02-07', $d['hasta']);
        $this->assertSame(50, $d['cajas']);
        $this->assertEquals(10, $d['entro']);
        $this->assertEquals(5.0, $d['rendimiento']);
        $this->assertNull($d['pct_total']);
        $this->assertListasSuman($d);
    }

    public function test_productor_y_sin_productor_toda_la_temporada(): void
    {
        $this->dia('2026-02-07', ['cantidad_recibida' => 10]);
        $this->crearRecepcionConProduccion($this->productorSecundario, 'S', ['cantidad_recibida' => 5])['produccion']
            ->update(['total_cajas' => 80]);
        $this->dia(pallet: ['total_cajas' => 20])['proceso']->delete();

        $sin = $this->detalle('productor', 'sin', ['periodo' => 'hoy']);
        $this->assertSame('Sin productor', $sin['titulo']);
        $this->assertSame(20, $sin['cajas']);
        $this->assertNull($sin['pct_total']);
        $this->assertEquals(0, $sin['entro']);
        $this->assertNull($sin['rendimiento']);
        $this->assertSame([['nombre' => 'Sin productor', 'cajas' => 20]], $sin['desglose']['productores']);
        $this->assertListasSuman($sin);

        $maria = $this->detalle('productor', $this->productorSecundario->id, ['periodo' => 'hoy']);
        $this->assertSame('María López', $maria['titulo']);
        $this->assertSame(80, $maria['cajas']);
        $this->assertEquals(5, $maria['entro']);
        $this->assertEquals(16.0, $maria['rendimiento']);
        $this->assertSame('2026-02-01', $maria['desde']);
        $this->assertSame(self::HOY, $maria['hasta']);
        $this->assertListasSuman($maria);
    }

    public function test_destinos_de_un_pallet_embarcado_en_parte(): void
    {
        $r = $this->dia(pallet: ['calibre' => '8']);
        $this->embarcar($r['produccion'], 30);
        $this->embarcar($r['produccion'], 20, ['status' => 'cancelado']);

        foreach ([['calibre', '8'], ['presentacion', 'Sin presentación'], ['dia', self::HOY], ['productor', $this->productorPrincipal->id]] as [$campo, $valor]) {
            $d = $this->detalle($campo, $valor);

            $this->assertSame(50, $d['cajas'], $campo);
            $this->assertSame(
                [['nombre' => 'Exportación', 'cajas' => 30], ['nombre' => 'Por embarcar', 'cajas' => 20]],
                $d['desglose']['destinos'],
                $campo,
            );
            $this->assertListasSuman($d);
        }
    }

    public function test_destinos_no_se_descuadran_con_el_redondeo_entre_embarques(): void
    {
        $r = $this->crearRecepcionConProduccionMultiEntrada($this->productorPrincipal, 'M', $this->productorSecundario);
        $pallet = $r['produccion'];
        $pallet->update(['fecha_produccion' => self::HOY, 'total_cajas' => 50, 'calibre' => '8']);
        ProduccionEmpaqueDetalle::where('numero_entrada', 1)->update(['total_cajas' => 25]);
        ProduccionEmpaqueDetalle::where('numero_entrada', 2)->update(['total_cajas' => 25, 'calibre' => '10']);
        // Sale de otro empaque: el pallet igual ya no está por embarcar.
        $b = Entity::create([
            'branch_id' => $this->entity->branch_id,
            'entity_type_id' => $this->entity->entity_type_id,
            'code' => 'EMP-002',
            'name' => 'Empaque B',
            'slug' => 'empaque-b',
            'is_active' => true,
        ]);
        $this->embarcar($pallet, 25);
        $this->embarcar($pallet, 25, ['entity_id' => $b->id, 'tipo_venta' => 'nacional']);

        $ocho = $this->detalle('calibre', '8', ['entity_id' => $this->entity->id]);
        $diez = $this->detalle('calibre', '10', ['entity_id' => $this->entity->id]);

        foreach ([$ocho, $diez] as $d) {
            $this->assertSame(25, $d['cajas']);
            $this->assertEqualsCanonicalizing(['Exportación', 'Nacional'], array_column($d['desglose']['destinos'], 'nombre'));
            $this->assertListasSuman($d);
        }
    }

    public function test_un_valor_sin_datos_responde_ceros(): void
    {
        $this->dia();

        foreach ([['dia', '2026-01-05'], ['productor', 999999], ['presentacion', 'No existe'], ['calibre', '99']] as [$campo, $valor]) {
            $d = $this->detalle($campo, $valor);

            $this->assertSame(0, $d['cajas'], $campo);
            $this->assertSame(
                ['presentaciones' => [], 'calibres' => [], 'productores' => [], 'destinos' => []],
                $d['desglose'],
                $campo,
            );
        }
    }

    public function test_temporada_vacia(): void
    {
        $d = $this->detalle('calibre', '8');

        $this->assertSame(0, $d['cajas']);
        $this->assertNull($d['pct_total']);
    }

    public function test_parametros_invalidos(): void
    {
        $url = self::URL.'/detalle?temporada_id='.$this->temporada->id;

        $this->getJson($url.'&campo=variedad&valor=x')->assertStatus(422)->assertJsonValidationErrors('campo');
        $this->getJson($url.'&valor=x')->assertStatus(422)->assertJsonValidationErrors('campo');
        $this->getJson($url.'&campo=calibre')->assertStatus(422)->assertJsonValidationErrors('valor');
        $this->getJson($url.'&campo=dia&valor=ayer')->assertStatus(422)->assertJsonValidationErrors('valor');
        $this->getJson($url.'&campo=productor&valor=juan')->assertStatus(422)->assertJsonValidationErrors('valor');
    }
}
