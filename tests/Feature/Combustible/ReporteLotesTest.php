<?php

namespace Tests\Feature\Combustible;

use App\Models\Combustible\CombustibleMaquina;
use App\Models\Combustible\CombustibleMovimiento;
use App\Models\Combustible\CombustibleReparto;
use App\Models\CosteoAgricola;
use App\Models\Enterprise;
use App\Models\FixedAsset;
use App\Models\Lote;
use App\Models\Temporada;
use App\Services\Combustible\RepartoCombustible;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesCombustibleFixtures;
use Tests\Concerns\OtorgaPermisos;
use Tests\TestCase;

/**
 * Combustible plan 3, tarea 5: GET reporte-lotes. Escenario base: relleno del taller 2026-01-02
 * 1,000 L / $25,000 ($25/L); directos 2026-01-11 de 100 L al lote A (sembrada 30) y al lote B
 * (sembrada 10); camión sin lote 2026-01-10 100 L ($2,500). Repartir enero → A 1,875.00 / 75 L
 * y B 625.00 / 25 L. Además: una bomba con va_a_lotes = false (40 L, $1,000) y un despacho
 * por revisar (30 L, $750).
 */
class ReporteLotesTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCombustibleFixtures;
    use OtorgaPermisos;

    private const BASE = '/api/splendidfarms/operacion-agricola/maquinaria/combustible';

    private Lote $loteB;

    private FixedAsset $camion;

    private CombustibleReparto $enero;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-03-10 12:00');
        $this->setUpCombustibleFixtures();
        Sanctum::actingAs($this->usuario);

        DB::table('temporada_lote')->where('lote_id', $this->lote->id)->update(['superficie_sembrada' => 30]);
        $this->loteB = Lote::create([
            'productor_id' => $this->lote->productor_id, 'zona_cultivo_id' => $this->lote->zona_cultivo_id,
            'nombre' => 'Lote B', 'is_active' => true,
        ]);
        $this->sembrarLoteEnTemporada($this->loteB, $this->temporada, ['superficie_sembrada' => 10]);
        $this->camion = $this->crearActivoCombustible('SF-AF-900010', 'Camión Kenworth', $this->subcategoriaTractor);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function url(array $query = []): string
    {
        return self::BASE . '/reporte-lotes' . ($query ? '?' . http_build_query($query) : '');
    }

    private function dar(string ...$permisos): void
    {
        foreach ($permisos as $p) {
            $this->otorgarPermisoEn($this->usuario, $this->empresa, 'operacion-agricola', 'maquinaria', 'combustible', $p);
        }
    }

    private function escenario(): void
    {
        $this->rellenar($this->taller, '2026-01-02 08:00', 1000, 25000);
        $this->despachar($this->taller, '2026-01-10 08:00', 100, ['fixed_asset_id' => $this->camion->id]);
        $this->despachar($this->taller, '2026-01-11 08:00', 100, ['fixed_asset_id' => $this->tractor->id, 'lote_id' => $this->lote->id]);
        $this->despachar($this->taller, '2026-01-11 09:00', 100, ['fixed_asset_id' => $this->tractor->id, 'lote_id' => $this->loteB->id]);
        $this->enero = app(RepartoCombustible::class)->repartir($this->taller, '2026-01', $this->usuario->id);
    }

    /** Bomba que no va a lotes (40 L) y un despacho del dispensador por revisar (30 L). */
    private function fueraDeLotes(): void
    {
        $bomba = $this->crearActivoCombustible('SF-AF-900011', 'Bomba de riego', $this->subcategoriaTractor);
        CombustibleMaquina::create(['enterprise_id' => $this->empresa->id, 'fixed_asset_id' => $bomba->id, 'va_a_lotes' => false]);
        $this->despachar($this->taller, '2026-01-20 08:00', 40, ['fixed_asset_id' => $bomba->id]);
        $this->despachar($this->taller, '2026-01-15 10:00', 30, [
            'origen' => CombustibleMovimiento::ORIGEN_DISPENSADOR,
            'id_externo' => 'TR-1',
            'vehiculo_clave' => 'V-77',
            'vehiculo_externo' => 'Vehículo V-77',
            'motivo_revision' => CombustibleMovimiento::MOTIVO_VEHICULO_SIN_LIGAR,
        ]);
    }

    private function filasPorLote(array $json): array
    {
        $filas = [];
        foreach ($json['data']['lotes'] as $f) {
            $filas[$f['lote']['id'] . '|' . $f['mes']] = $f;
        }

        return $filas;
    }

    // ---------------------------------------------------------------- permisos y validación

    public function test_sin_permiso_view_da_403_antes_de_validar(): void
    {
        $this->getJson($this->url())->assertForbidden();
        $this->getJson($this->url(['desde' => '2026-01-01', 'hasta' => '2026-01-31']))->assertForbidden();
    }

    public function test_permiso_en_otra_empresa_no_abre_el_reporte(): void
    {
        $otra = Enterprise::create(['name' => 'Otra', 'slug' => 'otra', 'description' => 'Otra', 'is_active' => true]);
        $this->otorgarPermisoEn($this->usuario, $otra, 'operacion-agricola', 'maquinaria', 'combustible', 'view');

        $this->getJson($this->url(['desde' => '2026-01-01', 'hasta' => '2026-01-31']))->assertForbidden();
    }

    public function test_desde_y_hasta_son_obligatorias_y_hasta_no_puede_ser_anterior(): void
    {
        $this->dar('view');

        $this->getJson($this->url())->assertStatus(422)->assertJsonValidationErrors(['desde', 'hasta']);
        $this->getJson($this->url(['desde' => '2026-02-01', 'hasta' => '2026-01-31']))
            ->assertStatus(422)->assertJsonValidationErrors(['hasta']);
        $this->getJson($this->url(['desde' => 'ayer', 'hasta' => '2026-01-31']))
            ->assertStatus(422)->assertJsonValidationErrors(['desde']);
    }

    public function test_lote_o_temporada_en_cero_da_422(): void
    {
        $this->dar('view');

        $this->getJson($this->url(['desde' => '2026-01-01', 'hasta' => '2026-01-31', 'lote_id' => 0]))
            ->assertStatus(422)->assertJsonValidationErrors(['lote_id']);
        $this->getJson($this->url(['desde' => '2026-01-01', 'hasta' => '2026-01-31', 'temporada_id' => 0]))
            ->assertStatus(422)->assertJsonValidationErrors(['temporada_id']);
    }

    public function test_rango_de_mas_de_731_dias_da_422(): void
    {
        $this->dar('view');

        $this->getJson($this->url(['desde' => '2024-01-01', 'hasta' => '2026-03-10']))
            ->assertStatus(422)->assertJsonValidationErrors(['hasta']);
        // 731 días exactos sí se permite.
        $this->getJson($this->url(['desde' => '2024-01-01', 'hasta' => '2026-01-01']))->assertOk();
    }

    // ---------------------------------------------------------------- reporte

    public function test_lote_a_en_enero_trae_directo_y_repartido(): void
    {
        $this->dar('view');
        $this->escenario();

        $r = $this->getJson($this->url(['desde' => '2026-01-01', 'hasta' => '2026-01-31']))->assertOk();

        $filas = $this->filasPorLote($r->json());
        $this->assertCount(2, $filas);

        $a = $filas[$this->lote->id . '|2026-01'];
        $this->assertEquals(['id' => $this->temporada->id, 'nombre' => 'Elote Mochis'], $a['temporada']);
        $this->assertEquals(['id' => $this->lote->id, 'nombre' => 'Lote 1'], $a['lote']);
        $this->assertEquals(100.0, $a['litros_directo']);
        $this->assertEquals(2500.0, $a['importe_directo']);
        $this->assertEquals(75.0, $a['litros_repartido']);
        $this->assertEquals(1875.0, $a['importe_repartido']);
        $this->assertEquals(175.0, $a['litros_total']);
        $this->assertEquals(4375.0, $a['importe_total']);

        $b = $filas[$this->loteB->id . '|2026-01'];
        $this->assertEquals(100.0, $b['litros_directo']);
        $this->assertEquals(2500.0, $b['importe_directo']);
        $this->assertEquals(25.0, $b['litros_repartido']);
        $this->assertEquals(625.0, $b['importe_repartido']);
    }

    public function test_los_totales_cuadran_con_la_suma_de_las_lineas(): void
    {
        $this->dar('view');
        $this->escenario();

        $t = $this->getJson($this->url(['desde' => '2026-01-01', 'hasta' => '2026-01-31']))
            ->assertOk()->json('data.totales');

        $this->assertEquals(['litros_directo', 'importe_directo', 'litros_repartido', 'importe_repartido', 'litros_total', 'importe_total'], array_keys($t));
        $this->assertEquals(200.0, $t['litros_directo']);
        $this->assertEquals(5000.0, $t['importe_directo']);
        $this->assertEquals(100.0, $t['litros_repartido']);
        $this->assertEquals(2500.0, $t['importe_repartido']);
        $this->assertEquals(300.0, $t['litros_total']);
        $this->assertEquals(7500.0, $t['importe_total']);

        $suma = round((float) CosteoAgricola::whereIn('tipo_fuente', ['combustible', 'combustible_reparto'])->sum('costo_total'), 2);
        $this->assertEquals($suma, $t['importe_total']);
    }

    public function test_agrupa_por_mes_y_respeta_el_rango(): void
    {
        $this->dar('view');
        $this->escenario();
        $this->despachar($this->taller, '2026-02-05 08:00', 10, ['fixed_asset_id' => $this->tractor->id, 'lote_id' => $this->lote->id]);

        $todo = $this->getJson($this->url(['desde' => '2026-01-01', 'hasta' => '2026-02-28']))->assertOk();
        $filas = $this->filasPorLote($todo->json());
        $this->assertCount(3, $filas);
        $this->assertEquals(250.0, $filas[$this->lote->id . '|2026-02']['importe_directo']);
        $this->assertEquals(0.0, $filas[$this->lote->id . '|2026-02']['importe_repartido']);
        // Ordenadas por temporada, lote y mes.
        $this->assertEquals(
            [$this->lote->id . '|2026-01', $this->lote->id . '|2026-02', $this->loteB->id . '|2026-01'],
            array_keys($filas)
        );

        // Las líneas del reparto llevan la fecha de fin de mes (2026-01-31): quedan fuera si el rango termina el 30.
        $recorte = $this->getJson($this->url(['desde' => '2026-01-01', 'hasta' => '2026-01-30']))->assertOk();
        $this->assertEquals(0.0, $this->filasPorLote($recorte->json())[$this->lote->id . '|2026-01']['importe_repartido']);
    }

    public function test_el_filtro_de_lote_deja_solo_a_y_los_totales_lo_siguen(): void
    {
        $this->dar('view');
        $this->escenario();

        $r = $this->getJson($this->url(['desde' => '2026-01-01', 'hasta' => '2026-01-31', 'lote_id' => $this->lote->id]))->assertOk();

        $this->assertCount(1, $r->json('data.lotes'));
        $this->assertEquals($this->lote->id, $r->json('data.lotes.0.lote.id'));
        $this->assertEquals(4375.0, $r->json('data.totales.importe_total'));
        $this->assertEquals(175.0, $r->json('data.totales.litros_total'));
    }

    public function test_el_filtro_de_temporada_excluye_otras_temporadas(): void
    {
        $this->dar('view');
        $this->escenario();
        $otra = Temporada::create([
            'cultivo_id' => $this->cultivoCombustible->id, 'nombre' => 'Otra temporada', 'locacion' => 'Los Mochis',
            'folio_temporada' => $this->cultivoCombustible->id . '-002', 'año_inicio' => 2026, 'año_fin' => 2026,
            'fecha_inicio' => '2026-01-01', 'fecha_fin' => '2026-12-31', 'user_id' => $this->usuario->id,
        ]);

        $this->getJson($this->url(['desde' => '2026-01-01', 'hasta' => '2026-01-31', 'temporada_id' => $otra->id]))
            ->assertOk()->assertJsonPath('data.lotes', [])->assertJsonPath('data.totales.importe_total', 0);
        $this->getJson($this->url(['desde' => '2026-01-01', 'hasta' => '2026-01-31', 'temporada_id' => $this->temporada->id]))
            ->assertOk()->assertJsonCount(2, 'data.lotes');
    }

    public function test_fuera_de_lotes_trae_los_tres_bloques_e_ignora_los_filtros(): void
    {
        $this->dar('view');
        $this->escenario();
        $this->fueraDeLotes();

        $bloques = $this->getJson($this->url(['desde' => '2026-01-01', 'hasta' => '2026-01-31', 'lote_id' => $this->lote->id]))
            ->assertOk()->json('data.fuera_de_lotes');

        $this->assertEquals(['otros_consumos', 'por_repartir', 'por_revisar'], array_keys($bloques));
        $this->assertEquals(['litros' => 40.0, 'importe' => 1000.0, 'despachos' => 1], $bloques['otros_consumos']);
        // El camión de 100 L ya está repartido (reparto_id), así que no cuenta como por repartir.
        $this->assertEquals(['litros' => 0.0, 'importe' => 0.0, 'despachos' => 0], $bloques['por_repartir']);
        $this->assertEquals(['litros' => 30.0, 'importe' => 750.0, 'despachos' => 1], $bloques['por_revisar']);
    }

    public function test_por_repartir_cuenta_los_despachos_sin_reparto(): void
    {
        $this->dar('view');
        $this->rellenar($this->taller, '2026-01-02 08:00', 1000, 25000);
        $this->despachar($this->taller, '2026-01-10 08:00', 100, ['fixed_asset_id' => $this->camion->id]);

        $b = $this->getJson($this->url(['desde' => '2026-01-01', 'hasta' => '2026-01-31']))
            ->assertOk()->json('data.fuera_de_lotes');

        $this->assertEquals(['litros' => 100.0, 'importe' => 2500.0, 'despachos' => 1], $b['por_repartir']);
    }

    public function test_fuera_de_lotes_respeta_los_limites_del_rango(): void
    {
        $this->dar('view');
        $this->rellenar($this->taller, '2025-12-20 08:00', 1000, 25000);
        // 31 de enero a las 23:59 entra con hasta = 2026-01-31; 1 de febrero 00:00 no.
        $this->despachar($this->taller, '2026-01-31 23:59:00', 10, ['fixed_asset_id' => $this->camion->id]);
        $this->despachar($this->taller, '2026-02-01 00:00:00', 20, ['fixed_asset_id' => $this->camion->id]);
        $this->despachar($this->taller, '2026-01-01 00:00:00', 5, ['fixed_asset_id' => $this->camion->id]);

        $b = $this->getJson($this->url(['desde' => '2026-01-01', 'hasta' => '2026-01-31']))
            ->assertOk()->json('data.fuera_de_lotes.por_repartir');

        $this->assertEquals(15.0, $b['litros']);
        $this->assertEquals(2, $b['despachos']);
    }

    public function test_no_incluye_lineas_borradas_ni_de_otras_empresas(): void
    {
        $this->dar('view');
        $this->escenario();

        // Línea de combustible de otra empresa: su fuente_id apunta a un movimiento de otra empresa.
        $otra = Enterprise::create(['name' => 'Otra', 'slug' => 'otra', 'description' => 'Otra', 'is_active' => true]);
        $movAjeno = CombustibleMovimiento::whereKey(CombustibleMovimiento::max('id'))->first()->replicate();
        $movAjeno->enterprise_id = $otra->id;
        $movAjeno->id_externo = null;
        $movAjeno->save();
        CosteoAgricola::create([
            'temporada_id' => $this->temporada->id, 'lote_id' => $this->lote->id, 'tipo_fuente' => 'combustible',
            'fuente_id' => $movAjeno->id, 'descripcion' => 'ajeno', 'categoria' => 'combustible',
            'cantidad' => 999, 'costo_unitario' => 1, 'costo_total' => 999, 'fecha' => '2026-01-12', 'user_id' => $this->usuario->id,
        ]);
        // Línea borrada de la propia empresa.
        $propio = CombustibleMovimiento::where('enterprise_id', $this->empresa->id)->where('lote_id', $this->lote->id)->first();
        CosteoAgricola::where('tipo_fuente', 'combustible')->where('fuente_id', $propio->id)->delete();

        $t = $this->getJson($this->url(['desde' => '2026-01-01', 'hasta' => '2026-01-31']))->assertOk()->json('data.totales');

        $this->assertEquals(100.0, $t['litros_directo']);
        $this->assertEquals(2500.0, $t['importe_directo']);
    }

    // ---------------------------------------------------------------- detalle por lote

    private function detalle(array $query): array
    {
        return collect($this->getJson($this->url($query))->assertOk()->json('data.detalle_lotes'))->keyBy('lote_id')->all();
    }

    public function test_el_detalle_trae_hectareas_y_maquinas_de_cada_lote(): void
    {
        $this->dar('view');
        $this->escenario();
        $this->despachar($this->taller, '2026-01-12 08:00', 20, ['fixed_asset_id' => $this->camion->id, 'lote_id' => $this->lote->id]);
        $this->despachar($this->taller, '2026-01-13 08:00', 10, ['fixed_asset_id' => $this->camion->id, 'lote_id' => $this->lote->id]);
        $this->despachar($this->taller, '2026-02-13 08:00', 500, ['fixed_asset_id' => $this->camion->id, 'lote_id' => $this->lote->id]);

        $d = $this->detalle(['desde' => '2026-01-01', 'hasta' => '2026-01-31']);

        $this->assertCount(2, $d);
        $a = $d[$this->lote->id];
        $this->assertEquals($this->temporada->id, $a['temporada_id']);
        $this->assertEquals([30, 'sembrada'], [$a['superficie'], $a['fuente_superficie']]);
        $this->assertEquals([[$this->tractor->id, 100, 2500], [$this->camion->id, 30, 750]], array_map(fn ($m) => [$m['id'], $m['litros'], $m['importe']], $a['maquinas']));
        $this->assertSame('Camión Kenworth', $a['maquinas'][1]['nombre']);
        $this->assertSame('SF-AF-900010', $a['maquinas'][1]['codigo']);
        $this->assertEquals(10, $d[$this->loteB->id]['superficie']);
        $this->assertCount(1, $d[$this->loteB->id]['maquinas']);
    }

    public function test_el_detalle_usa_la_superficie_del_lote_o_ninguna(): void
    {
        $this->dar('view');
        $this->escenario();
        DB::table('temporada_lote')->update(['superficie_sembrada' => null]);
        $this->lote->update(['superficie' => 12.5]);
        $this->loteB->update(['superficie' => null]);

        $d = $this->detalle(['desde' => '2026-01-01', 'hasta' => '2026-01-31']);

        $this->assertEquals([12.5, 'lote'], [$d[$this->lote->id]['superficie'], $d[$this->lote->id]['fuente_superficie']]);
        $this->assertNull($d[$this->loteB->id]['superficie']);
    }

    public function test_el_detalle_sigue_los_filtros_y_no_trae_despachos_de_otra_empresa(): void
    {
        $this->dar('view');
        $this->escenario();
        $otra = Enterprise::create(['name' => 'Otra', 'slug' => 'otra', 'description' => 'Otra', 'is_active' => true]);
        CombustibleMovimiento::where('lote_id', $this->lote->id)->update(['enterprise_id' => $otra->id]);

        $d = $this->detalle(['desde' => '2026-01-01', 'hasta' => '2026-01-31', 'lote_id' => $this->lote->id]);

        $this->assertSame([$this->lote->id], array_keys($d), 'Sigue por lo repartido.');
        $this->assertSame([], $d[$this->lote->id]['maquinas']);
        $this->assertSame([], $this->getJson($this->url(['desde' => '2020-01-01', 'hasta' => '2020-01-31']))->assertOk()->json('data.detalle_lotes'));
    }
}
