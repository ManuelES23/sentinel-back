<?php

namespace Tests\Feature\Empaque;

use App\Models\Entity;
use App\Models\Lote;
use App\Models\ProduccionEmpaqueDetalle;
use App\Models\RecepcionEmpaque;
use App\Models\ZonaCultivo;
use App\Services\Empaque\OrigenEmpaque;
use App\Services\Empaque\PartesDePallets;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesReporteEmpaqueFixtures;
use Tests\TestCase;

/** Filtros de productor, zona y lote del dashboard de empaque, y el detalle que los usa. */
class OrigenEmpaqueTest extends TestCase
{
    use CreatesReporteEmpaqueFixtures;
    use RefreshDatabase;

    private const URL = '/api/splendidfarms/operacion-agricola/empaque/dashboard/ejecutivo/detalle';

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
            'O'.++$this->folio,
            ['fecha_recepcion' => $fecha] + $recepcion,
        );
        $r['produccion']->update(['fecha_produccion' => $fecha] + $pallet);

        return $r;
    }

    private function origen(array $filtros): OrigenEmpaque
    {
        return OrigenEmpaque::desde($filtros, $this->temporada->id, $this->entity->id);
    }

    private function otroLote(string $nombre = 'Lote 2', string $zona = 'Zona Sur'): Lote
    {
        return Lote::create([
            'zona_cultivo_id' => ZonaCultivo::create(['nombre' => $zona, 'is_active' => true])->id,
            'productor_id' => $this->productorPrincipal->id,
            'nombre' => $nombre,
            'is_active' => true,
        ]);
    }

    private function detalle(string $campo, string|int $valor, array $filtros = []): array
    {
        $query = http_build_query($filtros + [
            'temporada_id' => $this->temporada->id,
            'campo' => $campo,
            'valor' => $valor,
        ]);

        return $this->getJson(self::URL.'?'.$query)->assertOk()->json('data');
    }

    public function test_sin_filtros_todo_pasa(): void
    {
        $r = $this->dia();
        $origen = $this->origen([]);

        $this->assertFalse($origen->activo());
        $this->assertTrue($origen->recepcion($r['recepcion']->id));
        $this->assertTrue($origen->recepcion(null));
        $this->assertTrue($origen->proceso($r['proceso']->id));
        $this->assertTrue($origen->proceso(null));
        $this->assertTrue($origen->tieneOrigen($r['proceso']->id));
        $this->assertFalse($origen->tieneOrigen(null));
    }

    public function test_lote_filtra_por_la_recepcion_del_proceso(): void
    {
        $lote = $this->otroLote();
        $uno = $this->dia();
        // El proceso sigue diciendo el lote 1: manda la recepción.
        $dos = $this->dia(recepcion: ['lote_id' => $lote->id]);
        $origen = $this->origen(['lote_id' => (string) $lote->id]);

        $this->assertTrue($origen->activo());
        $this->assertFalse($origen->proceso($uno['proceso']->id));
        $this->assertTrue($origen->proceso($dos['proceso']->id));
        $this->assertFalse($origen->recepcion($uno['recepcion']->id));
        $this->assertTrue($origen->recepcion($dos['recepcion']->id));
    }

    public function test_productor_zona_y_lote_se_suman_y_la_zona_puede_venir_del_lote(): void
    {
        $lote = $this->otroLote();
        $r = $this->dia(recepcion: ['lote_id' => $lote->id, 'zona_cultivo_id' => null]);
        $filtros = ['zona_cultivo_id' => $lote->zona_cultivo_id, 'productor_id' => $this->productorPrincipal->id];

        $this->assertTrue($this->origen($filtros)->proceso($r['proceso']->id));
        $this->assertFalse($this->origen(['zona_cultivo_id' => $this->zonaCultivo->id])->proceso($r['proceso']->id));
        $this->assertFalse($this->origen(['productor_id' => $this->productorSecundario->id] + $filtros)->proceso($r['proceso']->id));

        // La zona anotada en la recepción manda sobre la del lote.
        $r['recepcion']->update(['zona_cultivo_id' => $this->zonaCultivo->id]);
        $this->assertTrue($this->origen(['zona_cultivo_id' => $this->zonaCultivo->id])->proceso($r['proceso']->id));
    }

    public function test_proceso_nulo_o_borrado_queda_sin_origen(): void
    {
        $borrado = $this->dia();
        $borrado['proceso']->delete();
        $sinRecepcion = $this->dia();
        $sinRecepcion['proceso']->update(['recepcion_id' => null]);
        $recepcionBorrada = $this->dia();
        $recepcionBorrada['recepcion']->delete();
        $origen = $this->origen(['productor_id' => $this->productorPrincipal->id]);

        foreach ([null, 999999, $borrado['proceso']->id, $sinRecepcion['proceso']->id, $recepcionBorrada['proceso']->id] as $id) {
            $this->assertFalse($origen->tieneOrigen($id));
            $this->assertFalse($origen->proceso($id));
        }
        $this->assertFalse($origen->recepcion(null));
    }

    public function test_un_pallet_de_otro_empaque_conserva_su_origen(): void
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
        $origen = OrigenEmpaque::desde(['lote_id' => $this->lote->id], $this->temporada->id, $b->id);

        $this->assertTrue($origen->proceso($r['proceso']->id));
    }

    public function test_opciones_salen_de_las_recepciones_del_empaque(): void
    {
        $lote = $this->otroLote();
        $rechazado = $this->otroLote('Lote rechazado', 'Zona rechazada');
        $this->dia();
        $this->dia(recepcion: ['lote_id' => $lote->id]);
        $this->dia(recepcion: ['lote_id' => $rechazado->id, 'status' => 'rechazada', 'productor_id' => $this->productorSecundario->id]);
        $this->dia(recepcion: ['lote_id' => null, 'productor_id' => null]);
        $b = Entity::create([
            'branch_id' => $this->entity->branch_id,
            'entity_type_id' => $this->entity->entity_type_id,
            'code' => 'EMP-002',
            'name' => 'Empaque B',
            'slug' => 'empaque-b',
            'is_active' => true,
        ]);
        $ajeno = $this->otroLote('Lote ajeno', 'Zona ajena');
        $this->dia(recepcion: ['lote_id' => $ajeno->id, 'entity_id' => $b->id]);

        $this->assertSame([
            'productores' => [['id' => $this->productorPrincipal->id, 'nombre' => 'Juan Pérez']],
            'zonas' => [
                ['id' => $this->zonaCultivo->id, 'nombre' => 'Zona Norte'],
                ['id' => $lote->zona_cultivo_id, 'nombre' => 'Zona Sur'],
            ],
            'lotes' => [
                ['id' => $this->lote->id, 'nombre' => 'Lote 1'],
                ['id' => $lote->id, 'nombre' => 'Lote 2'],
            ],
        ], OrigenEmpaque::opciones($this->temporada->id, $this->entity->id));

        $this->assertCount(3, OrigenEmpaque::opciones($this->temporada->id, null)['lotes']);
    }

    public function test_cada_parte_lleva_su_proceso(): void
    {
        $base = $this->crearRecepcionConProduccionMultiEntrada($this->productorPrincipal, 'M', $this->productorSecundario);
        // Faltan 10 cajas en los renglones: esas son del proceso del pallet.
        $base['produccion']->update(['total_cajas' => 60]);

        $filas = PartesDePallets::deTemporada($this->temporada->id)->producidas(null, null, null);

        $this->assertSame(
            [$base['proceso']->id, $base['procesoSecundario']->id, $base['proceso']->id],
            $filas->pluck('proceso_id')->all(),
        );

        ProduccionEmpaqueDetalle::query()->update(['proceso_id' => null]);
        $filas = PartesDePallets::deTemporada($this->temporada->id)->producidas(null, null, null);

        $this->assertSame([null, null, $base['proceso']->id], $filas->pluck('proceso_id')->all());
    }

    public function test_detalle_de_productor_con_alcance_periodo_solo_trae_el_periodo(): void
    {
        $this->dia('2026-02-07', ['cantidad_recibida' => 10]);
        $this->dia(recepcion: ['cantidad_recibida' => 5], pallet: ['total_cajas' => 20]);

        $d = $this->detalle('productor', $this->productorPrincipal->id, ['alcance' => 'periodo']);

        $this->assertSame(20, $d['cajas']);
        $this->assertEquals(5, $d['entro']);
        $this->assertEquals(4.0, $d['rendimiento']);
        $this->assertSame(self::HOY, $d['desde']);
        $this->assertSame(self::HOY, $d['hasta']);
    }

    public function test_detalle_de_productor_sin_alcance_responde_como_hoy(): void
    {
        $this->dia('2026-02-07', ['cantidad_recibida' => 10]);
        $this->dia(recepcion: ['cantidad_recibida' => 5], pallet: ['total_cajas' => 20]);

        $d = $this->detalle('productor', $this->productorPrincipal->id);

        $this->assertSame(70, $d['cajas']);
        $this->assertEquals(15, $d['entro']);
        $this->assertSame('2026-02-07', $d['desde']);
        $this->assertSame(self::HOY, $d['hasta']);
    }

    public function test_detalle_filtrado_por_lote_suma_solo_ese_lote(): void
    {
        $lote = $this->otroLote();
        $this->dia(recepcion: ['cantidad_recibida' => 100]);
        $this->dia(recepcion: ['cantidad_recibida' => 10, 'lote_id' => $lote->id], pallet: ['total_cajas' => 30]);
        $this->dia(pallet: ['total_cajas' => 7])['proceso']->delete();

        foreach ([['dia', self::HOY], ['productor', $this->productorPrincipal->id], ['presentacion', 'Sin presentación'], ['calibre', 'Sin calibre']] as [$campo, $valor]) {
            $d = $this->detalle($campo, $valor, ['lote_id' => $lote->id]);

            $this->assertSame(30, $d['cajas'], $campo);
            $this->assertSame([['nombre' => 'Juan Pérez', 'cajas' => 30]], $d['desglose']['productores'], $campo);
            $this->assertSame([['nombre' => 'Por embarcar', 'cajas' => 30]], $d['desglose']['destinos'], $campo);
        }

        $dia = $this->detalle('dia', self::HOY, ['lote_id' => $lote->id]);
        $this->assertEquals(10, $dia['entro']);
        $this->assertEquals(3.0, $dia['rendimiento']);
        $this->assertEquals(100, $this->detalle('calibre', 'Sin calibre', ['lote_id' => $lote->id])['pct_total']);
    }

    public function test_filtros_invalidos(): void
    {
        $url = self::URL.'?temporada_id='.$this->temporada->id.'&campo=calibre&valor=8';

        foreach (['productor_id', 'zona_cultivo_id', 'lote_id'] as $filtro) {
            $this->getJson($url."&{$filtro}=abc")->assertStatus(422)->assertJsonValidationErrors($filtro);
        }
        $this->getJson($url.'&alcance=todo')->assertStatus(422)->assertJsonValidationErrors('alcance');
    }
}
