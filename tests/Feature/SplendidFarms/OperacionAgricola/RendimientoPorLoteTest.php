<?php

namespace Tests\Feature\SplendidFarms\OperacionAgricola;

use App\Models\EmbarqueEmpaque;
use App\Models\EmbarqueEmpaqueDetalle;
use App\Models\Lote;
use App\Models\ProduccionEmpaque;
use App\Models\SalidaCampoCosecha;
use App\Models\Variedad;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesReporteEmpaqueFixtures;
use Tests\TestCase;

/** Tarjetas de rendimiento por lote y variedad (mango: sin cierres de cosecha). */
class RendimientoPorLoteTest extends TestCase
{
    use CreatesReporteEmpaqueFixtures;
    use RefreshDatabase;

    private const URL = '/api/splendidfarms/operacion-agricola/cosecha/dashboard/rendimiento-lotes';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReporteEmpaqueFixtures();
        Sanctum::actingAs($this->actingUser);
    }

    private function filas(): array
    {
        return $this->getJson(self::URL.'?temporada_id='.$this->temporada->id)
            ->assertOk()->assertJsonPath('success', true)->json('data');
    }

    private function variedad(string $nombre): Variedad
    {
        return Variedad::create(['cultivo_id' => $this->cultivo->id, 'nombre' => $nombre, 'user_id' => $this->actingUser->id]);
    }

    private function embarcar(ProduccionEmpaque $pallet, string $tipo, int $cajas, array $extra = []): void
    {
        $embarque = EmbarqueEmpaque::create(array_merge([
            'temporada_id' => $this->temporada->id,
            'entity_id' => $this->entity->id,
            'folio_embarque' => 'EMB-'.uniqid(),
            'tipo_venta' => $tipo,
            'fecha_embarque' => '2026-02-10',
        ], $extra));
        EmbarqueEmpaqueDetalle::create([
            'embarque_id' => $embarque->id, 'produccion_id' => $pallet->id, 'cajas' => $cajas, 'peso_kg' => $cajas * 10,
        ]);
    }

    public function test_exige_una_temporada_valida(): void
    {
        $this->getJson(self::URL)->assertStatus(422);
        $this->getJson(self::URL.'?temporada_id=999999')->assertStatus(422);
    }

    public function test_suma_lo_recibido_y_lo_empacado_del_lote(): void
    {
        $this->crearRecepcionConProduccion($this->productorPrincipal, 'A');
        $this->crearRecepcionConProduccion($this->productorPrincipal, 'B', ['fecha_recepcion' => '2026-02-05']);

        $filas = $this->filas();

        $this->assertCount(1, $filas);
        $this->assertEquals([
            'lote_id' => $this->lote->id,
            'lote_nombre' => 'Lote 1',
            'numero_lote' => $this->lote->fresh()->numero_lote,
            'productor_nombre' => 'Juan Pérez',
            'variedad_id' => $this->variedad->id,
            'variedad_nombre' => 'Ataulfo',
            'kg_recibidos' => 2000,
            'kg_empacados' => 1000,
            'cajas' => 100,
            'cajas_exportacion' => 0,
            'cajas_nacional' => 0,
            'ultima_actualizacion' => '2026-02-05',
        ], $filas[0]);
    }

    public function test_reprocesar_la_fruta_no_infla_lo_recibido(): void
    {
        $a = $this->crearRecepcionConProduccion($this->productorPrincipal, 'A');
        $a['proceso']->update(['peso_entrada_kg' => 1000]);
        $otro = $a['proceso']->replicate()->fill(['folio_proceso' => 'PRO-A2', 'peso_entrada_kg' => 900]);
        $otro->save();
        $a['produccion']->replicate()->fill([
            'proceso_id' => $otro->id, 'folio_produccion' => 'PDN-A2', 'total_cajas' => 10, 'peso_neto_kg' => 100,
        ])->save();

        $fila = $this->filas()[0];

        $this->assertEquals(1000, $fila['kg_recibidos']);
        $this->assertSame(60, $fila['cajas']);
    }

    public function test_separa_las_variedades_y_los_lotes_que_se_llaman_igual(): void
    {
        $kent = $this->variedad('Kent');
        $gemelo = Lote::create([
            'zona_cultivo_id' => $this->zonaCultivo->id, 'productor_id' => $this->productorPrincipal->id,
            'numero_lote' => 'L-002', 'nombre' => 'Lote 1', 'is_active' => true,
        ]);
        $this->crearRecepcionConProduccion($this->productorPrincipal, 'A');
        $this->crearRecepcionConProduccion($this->productorPrincipal, 'B', ['variedad_id' => $kent->id]);
        $this->crearRecepcionConProduccion($this->productorPrincipal, 'C', ['lote_id' => $gemelo->id]);

        $claves = collect($this->filas())->map(fn ($f) => $f['lote_id'].'-'.$f['variedad_nombre'])->sort()->values()->all();

        $this->assertSame(collect([
            $this->lote->id.'-Ataulfo', $this->lote->id.'-Kent', $gemelo->id.'-Ataulfo',
        ])->sort()->values()->all(), $claves);
    }

    public function test_sin_variedad_en_la_recepcion_toma_la_de_la_salida_de_campo(): void
    {
        $kent = $this->variedad('Kent');
        $salida = SalidaCampoCosecha::create([
            'temporada_id' => $this->temporada->id, 'lote_id' => $this->lote->id, 'variedad_id' => $kent->id,
            'fecha' => '2026-02-01', 'cantidad' => 10, 'peso_neto_kg' => 1000,
        ]);
        $this->crearRecepcionConProduccion($this->productorPrincipal, 'A', ['variedad_id' => null, 'salida_campo_id' => $salida->id]);

        $filas = $this->filas();

        $this->assertCount(1, $filas);
        $this->assertSame('Kent', $filas[0]['variedad_nombre']);
        $this->assertSame(50, $filas[0]['cajas']);
    }

    public function test_reparte_el_pallet_mixto_y_su_embarque_entre_los_lotes(): void
    {
        $otro = Lote::create([
            'zona_cultivo_id' => $this->zonaCultivo->id, 'productor_id' => $this->productorSecundario->id,
            'numero_lote' => 'L-002', 'nombre' => 'Lote 2', 'is_active' => true,
        ]);
        $m = $this->crearRecepcionConProduccionMultiEntrada($this->productorPrincipal, 'A', $this->productorSecundario);
        $m['recepcionSecundaria']->update(['lote_id' => $otro->id]);
        $this->embarcar($m['produccion'], 'exportacion', 50);
        $this->embarcar($m['produccion'], 'nacional', 50, ['status' => 'cancelado']);

        $filas = collect($this->filas())->keyBy('lote_nombre');

        $this->assertSame([30, 30, 0], [$filas['Lote 1']['cajas'], $filas['Lote 1']['cajas_exportacion'], $filas['Lote 1']['cajas_nacional']]);
        $this->assertSame([20, 20, 0], [$filas['Lote 2']['cajas'], $filas['Lote 2']['cajas_exportacion'], $filas['Lote 2']['cajas_nacional']]);
        $this->assertSame('María López', $filas['Lote 2']['productor_nombre']);
    }

    public function test_no_cuenta_lo_borrado_y_un_lote_sin_empacar_sale_en_cero(): void
    {
        $a = $this->crearRecepcionConProduccion($this->productorPrincipal, 'A');
        $b = $this->crearRecepcionConProduccion($this->productorPrincipal, 'B');
        $a['produccion']->delete();
        $b['produccion']->delete();
        $b['proceso']->delete();
        $b['recepcion']->delete();

        $filas = $this->filas();

        $this->assertCount(1, $filas);
        $this->assertEquals(1000, $filas[0]['kg_recibidos']);
        $this->assertSame(0, $filas[0]['cajas']);
        $this->assertSame('2026-02-01', $filas[0]['ultima_actualizacion']);
    }
}
