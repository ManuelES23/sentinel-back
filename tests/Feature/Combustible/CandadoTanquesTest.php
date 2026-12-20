<?php

namespace Tests\Feature\Combustible;

use App\Models\Combustible\CombustibleTanque;
use App\Models\Enterprise;
use App\Models\FixedAsset;
use App\Services\Combustible\CandadoTanques;
use App\Services\Combustible\LibroTanque;
use App\Services\Combustible\VerificadorTanques;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesCombustibleFixtures;
use Tests\TestCase;

/** Candado de tanques en orden fijo y verificador del libro (plan 3, tarea 1). */
class CandadoTanquesTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCombustibleFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCombustibleFixtures();
    }

    public function test_empresa_devuelve_los_tanques_de_la_empresa_en_orden_de_id(): void
    {
        // Un tanque de otra empresa creado entre `taller` y `movil` no debe aparecer.
        $otra = Enterprise::create([
            'name' => 'Otra', 'slug' => 'otra', 'description' => 'Otra', 'is_active' => true, 'asset_code_prefix' => 'OT',
        ]);
        $activo = FixedAsset::create([
            'enterprise_id' => $otra->id, 'code' => 'OT-AF-000001', 'name' => 'Tanque ajeno',
            'category_id' => $this->categoriaMaquinaria->id, 'subcategory_id' => $this->subcategoriaTanque->id,
            'branch_id' => $this->sucursalCombustible->id, 'entity_id' => $this->entidadCombustible->id,
        ]);
        $ajeno = CombustibleTanque::create([
            'enterprise_id' => $otra->id, 'fixed_asset_id' => $activo->id, 'nombre' => 'Tanque ajeno',
            'tipo_combustible' => CombustibleTanque::TIPO_DIESEL, 'capacidad_litros' => 100,
        ]);
        $tercero = CombustibleTanque::create([
            'enterprise_id' => $this->empresa->id, 'fixed_asset_id' => $this->tractor->id, 'nombre' => 'Tercer tanque',
            'tipo_combustible' => CombustibleTanque::TIPO_DIESEL, 'capacidad_litros' => 100,
        ]);
        $this->assertGreaterThan($this->movil->id, $ajeno->id);

        DB::beginTransaction();
        try {
            $ids = CandadoTanques::empresa($this->empresa->id)->keys()->all();
        } finally {
            DB::rollBack();
        }

        $this->assertSame([$this->taller->id, $this->movil->id, $tercero->id], $ids);
    }

    public function test_ciclo_taller_movil_taller_a_la_misma_hora_reproduce_bien(): void
    {
        $libro = app(LibroTanque::class);
        $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 25000);
        $libro->registrarTraspaso($this->taller, $this->movil, ['fecha_hora' => '2026-01-01 09:00', 'litros' => 200], $this->usuario->id);
        $libro->registrarTraspaso($this->movil, $this->taller, ['fecha_hora' => '2026-01-01 09:00', 'litros' => 50], $this->usuario->id);
        $despacho = $this->despachar($this->taller, '2026-01-01 10:00', 100);

        $this->assertEquals(750, $this->taller->fresh()->existencia_litros);
        $this->assertEquals(150, $this->movil->fresh()->existencia_litros);
        $this->assertEquals(2500.00, (float) $despacho->fresh()->importe);
        $this->assertEqualsWithDelta(22500.00,
            (float) $this->taller->fresh()->valor_total + (float) $this->movil->fresh()->valor_total, 0.005);
    }

    public function test_verificador_reporta_y_corrige_igual_que_antes(): void
    {
        $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 24000);
        $this->despachar($this->taller, '2026-01-02 08:00', 100);
        $this->assertEquals(900, $this->taller->fresh()->existencia_litros);

        DB::table('combustible_tanques')->where('id', $this->taller->id)->update(['existencia_litros' => 777]);

        $lineas = app(VerificadorTanques::class)->verificar(false);
        $this->assertCount(1, $lineas);
        $this->assertSame('Tanque del taller: existencia guardado 777.000, correcto 900.000.', $lineas[0]);
        $this->assertEquals(777, $this->taller->fresh()->existencia_litros, 'Sin corregir no se guarda nada');

        $this->assertSame($lineas, app(VerificadorTanques::class)->verificar(true));
        $this->assertEquals(900, $this->taller->fresh()->existencia_litros);

        $this->assertSame([], app(VerificadorTanques::class)->verificar(false));
    }
}
