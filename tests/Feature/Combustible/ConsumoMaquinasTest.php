<?php

namespace Tests\Feature\Combustible;

use App\Models\Combustible\CombustibleMaquina;
use App\Models\Combustible\CombustibleMovimiento;
use App\Models\Enterprise;
use App\Models\FixedAsset;
use App\Models\Submodule;
use App\Services\Combustible\LibroTanque;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesCombustibleFixtures;
use Tests\Concerns\OtorgaPermisos;
use Tests\TestCase;

/** GET maquinas y GET resumen-diario: consumo por máquina y litros por día (diseño «La estación», 2026-12-26). */
class ConsumoMaquinasTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCombustibleFixtures;
    use OtorgaPermisos;

    private const BASE = '/api/splendidfarms/operacion-agricola/maquinaria/combustible';

    private FixedAsset $camion;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-03-10 12:00');
        $this->setUpCombustibleFixtures();
        Sanctum::actingAs($this->usuario);
        $this->camion = $this->crearActivoCombustible('SF-AF-900010', 'Torton 01', $this->subcategoriaTractor);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function dar(string $permiso): void
    {
        $this->otorgarPermisoEn($this->usuario, $this->empresa, 'operacion-agricola', 'maquinaria', 'combustible', $permiso);
    }

    private function escenario(): void
    {
        $this->rellenar($this->taller, '2026-01-02 08:00', 1000, 25000); // $25 por litro
        $this->despachar($this->taller, '2026-01-10 08:00', 40, ['fixed_asset_id' => $this->tractor->id, 'lote_id' => $this->lote->id]);
        $this->despachar($this->taller, '2026-02-05 23:59:59', 30, ['fixed_asset_id' => $this->tractor->id]);
        $this->despachar($this->taller, '2026-02-05 06:00', 200, ['fixed_asset_id' => $this->camion->id]);
    }

    public function test_maquinas_ordena_por_litros_y_trae_meses_lotes_y_ajuste(): void
    {
        $this->dar('view');
        $this->escenario();
        CombustibleMaquina::create(['enterprise_id' => $this->empresa->id, 'fixed_asset_id' => $this->camion->id, 'va_a_lotes' => false]);

        $r = $this->getJson(self::BASE . '/maquinas?desde=2026-01-01&hasta=2026-02-05')->assertOk()->json('data');

        $this->assertSame([$this->camion->id, $this->tractor->id], array_column($r['maquinas'], 'id'));
        [$camion, $tractor] = $r['maquinas'];
        $this->assertFalse($camion['va_a_lotes']);
        $this->assertSame([], $camion['lotes']);
        $this->assertTrue($tractor['va_a_lotes']);
        $this->assertSame('Tractores', $tractor['subcategoria']);
        $this->assertSame('SF-AF-900003', $tractor['codigo']);
        $this->assertEquals(70, $tractor['litros']);
        $this->assertEquals(1750, $tractor['importe']);
        $this->assertSame(2, $tractor['cargas']);
        $this->assertStringStartsWith('2026-02-05T23:59:59', $tractor['ultima_carga']);
        $this->assertEquals([['mes' => '2026-01', 'litros' => 40], ['mes' => '2026-02', 'litros' => 30]], $tractor['meses']);
        $this->assertEquals([['id' => $this->lote->id, 'nombre' => 'Lote 1', 'litros' => 40]], $tractor['lotes']);
        $this->assertEquals(['cargas' => 0, 'litros' => 0], $r['sin_identificar']);
    }

    public function test_no_cuenta_cancelados_ni_fuera_del_rango_ni_de_otra_empresa_y_separa_los_sin_maquina(): void
    {
        $this->dar('view');
        $this->escenario();
        $cancelado = $this->despachar($this->taller, '2026-02-06 08:00', 15, ['fixed_asset_id' => $this->tractor->id]);
        app(LibroTanque::class)->cancelar($cancelado, 'Error', $this->usuario->id);
        $sinMaquina = $this->despachar($this->taller, '2026-02-07 08:00', 12.5);
        $sinMaquina->update(['estado' => CombustibleMovimiento::ESTADO_POR_REVISAR]);
        $this->despachar($this->taller, '2026-02-08 00:00', 99, ['fixed_asset_id' => $this->tractor->id]);
        $otra = Enterprise::create(['name' => 'Otra', 'slug' => 'otra', 'description' => 'Otra', 'is_active' => true]);
        CombustibleMovimiento::where('fixed_asset_id', $this->camion->id)->update(['enterprise_id' => $otra->id]);

        $r = $this->getJson(self::BASE . '/maquinas?desde=2026-02-01&hasta=2026-02-07')->assertOk()->json('data');

        $this->assertSame([$this->tractor->id], array_column($r['maquinas'], 'id'));
        $this->assertEquals(30, $r['maquinas'][0]['litros']);
        $this->assertEquals(['cargas' => 1, 'litros' => 12.5], $r['sin_identificar']);
    }

    public function test_una_maquina_borrada_conserva_su_nombre(): void
    {
        $this->dar('view');
        $this->escenario();
        $this->camion->delete();

        $this->getJson(self::BASE . '/maquinas?desde=2026-01-01&hasta=2026-02-28')->assertOk()->assertJsonPath('data.maquinas.0.nombre', 'Torton 01');
    }

    public function test_resumen_diario_suma_los_despachos_de_cada_dia(): void
    {
        $this->dar('view');
        $this->escenario();

        $r = $this->getJson(self::BASE . '/resumen-diario?desde=2026-01-05&hasta=2026-02-05')->assertOk()->json('data');

        $this->assertEquals([
            ['dia' => '2026-01-10', 'litros' => 40, 'despachos' => 1],
            ['dia' => '2026-02-05', 'litros' => 230, 'despachos' => 2],
        ], $r);
    }

    public function test_piden_permiso_y_rango_valido(): void
    {
        $this->getJson(self::BASE . '/maquinas?desde=2026-01-01&hasta=2026-01-31')->assertForbidden();
        $this->getJson(self::BASE . '/resumen-diario?desde=2026-01-01&hasta=2026-01-31')->assertForbidden();

        $this->dar('view');
        $this->getJson(self::BASE . '/maquinas')->assertStatus(422)->assertJsonValidationErrors(['desde', 'hasta']);
        $this->getJson(self::BASE . '/maquinas?desde=2026-02-01&hasta=2026-01-31')->assertStatus(422)->assertJsonValidationErrors('hasta');
        $this->getJson(self::BASE . '/resumen-diario?desde=2026-01-01&hasta=2026-03-04')->assertOk();
        $this->getJson(self::BASE . '/resumen-diario?desde=2026-01-01&hasta=2026-03-05')->assertStatus(422)->assertJsonValidationErrors('hasta');
    }

    public function test_los_movimientos_dicen_la_subcategoria_de_la_maquina(): void
    {
        $this->dar('view');
        $this->escenario();

        $this->getJson(self::BASE . '/movimientos?tipo=despacho')->assertOk()->assertJsonPath('data.0.maquina_subcategoria', 'Tractores');
    }

    public function test_la_migracion_renombra_el_submodulo_sin_pisar_un_nombre_propio(): void
    {
        $this->dar('view'); // siembra aplicación, módulo y submódulo
        $sub = Submodule::where('slug', 'combustible')->firstOrFail();
        $migracion = require __DIR__ . '/../../../database/migrations/2026_12_26_100000_rename_submodulo_bitacora_combustible.php';

        $sub->update(['name' => 'Combustible']);
        $migracion->up();
        $migracion->up();
        $this->assertSame('Bitácora de combustible', $sub->fresh()->name);

        $migracion->down();
        $this->assertSame('Combustible', $sub->fresh()->name);

        $sub->update(['name' => 'Diésel']);
        $migracion->up();
        $this->assertSame('Diésel', $sub->fresh()->name);
    }
}
