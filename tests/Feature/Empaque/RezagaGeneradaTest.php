<?php

namespace Tests\Feature\Empaque;

use App\Models\ProcesoEmpaque;
use App\Services\Empaque\RezagaGenerada;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesEloteBinsFixtures;
use Tests\TestCase;

/**
 * Rezaga generada = lo que queda en la rezaga + lo que ya salió (venta, regalía
 * o desecho), por la fecha de la rezaga.
 */
class RezagaGeneradaTest extends TestCase
{
    use CreatesEloteBinsFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpEloteBinsFixtures();
        Sanctum::actingAs($this->actingUser);

        // El top de productores de los KPIs usa CONCAT (MySQL) y SQLite no lo trae.
        if (DB::getDriverName() === 'sqlite') {
            DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$partes) => implode('', $partes));
        }
    }

    /** 450 kg de hoja intactos; producto con 300 kg y 150 kg vendidos; 200 kg desechados completos. */
    private function rezagaDelFolio(): ProcesoEmpaque
    {
        $proceso = $this->crearProcesoBins(10);

        $this->crearRezagaBins($proceso);

        $producto = $this->crearRezagaBins($proceso, ['subtipo_rezaga' => 'producto', 'cantidad_bins' => 2, 'cantidad_kg' => 300]);
        $this->crearVentaDeRezaga($producto, 150, [], 1);

        $desechada = $this->crearRezagaBins($proceso, [
            'subtipo_rezaga' => 'producto', 'cantidad_bins' => 0, 'cantidad_kg' => 0, 'status' => 'destruida',
        ]);
        $this->crearVentaDeRezaga($desechada, 200, ['tipo_salida' => 'desecho']);

        return $proceso;
    }

    private function generada(?string $desde = null, ?string $hasta = null, ?int $entityId = null): array
    {
        return app(RezagaGenerada::class)->de($this->temporadaBins->id, $entityId, $desde, $hasta);
    }

    public function test_suma_lo_que_queda_lo_vendido_y_lo_desechado(): void
    {
        $this->rezagaDelFolio();

        $r = $this->generada();

        $this->assertSame(1100.0, $r['kg']);
        $this->assertSame(6, $r['bins']);
        $this->assertEqualsWithDelta($r['kg'], array_sum(array_column($r['tipos'], 'kg')), 0.01);
        $this->assertSame([
            ['tipo' => 'hoja', 'nombre' => 'Hoja', 'kg' => 450.0, 'bins' => 3],
            ['tipo' => 'producto', 'nombre' => 'Producto', 'kg' => 650.0, 'bins' => 3],
        ], $r['tipos']);
    }

    public function test_desglosa_cada_tipo_en_su_orden_y_lo_viejo_cae_en_producto(): void
    {
        $proceso = $this->crearProcesoBins(10);

        foreach (['cuarto_frio' => 50, 'merma' => 40, 'hidrotermico' => 20, 'lavado' => 10] as $tipo => $kg) {
            $this->crearRezagaBins($proceso, ['tipo_rezaga' => $tipo, 'cantidad_bins' => null, 'cantidad_kg' => $kg]);
        }

        $r = $this->generada();

        $this->assertSame(
            ['lavado' => 10.0, 'hidrotermico' => 20.0, 'producto' => 40.0, 'cuarto_frio' => 50.0],
            array_column($r['tipos'], 'kg', 'tipo'),
        );
        $this->assertSame(['Lavado', 'Hidrotérmico', 'Producto', 'Cuarto frío'], array_column($r['tipos'], 'nombre'));
        $this->assertSame(120.0, $r['kg']);
        $this->assertSame(0, $r['bins']);
    }

    public function test_el_rango_filtra_por_la_fecha_de_la_rezaga_y_no_por_la_de_la_venta(): void
    {
        $proceso = $this->crearProcesoBins(10);

        $dentro = $this->crearRezagaBins($proceso, ['fecha' => '2026-02-02', 'cantidad_bins' => 2, 'cantidad_kg' => 300]);
        $this->crearVentaDeRezaga($dentro, 150, ['fecha_venta' => '2026-03-20'], 1);
        $fuera = $this->crearRezagaBins($proceso, ['fecha' => '2026-01-10']);
        $this->crearVentaDeRezaga($fuera, 150, ['fecha_venta' => '2026-02-02'], 1);

        $r = $this->generada('2026-02-01', '2026-02-28');

        $this->assertSame(450.0, $r['kg']);
        $this->assertSame(3, $r['bins']);
    }

    public function test_no_cuenta_rezagas_borradas_ni_de_otra_temporada_o_empaque(): void
    {
        $proceso = $this->rezagaDelFolio();
        $borrada = $this->crearRezagaBins($proceso);
        $this->crearVentaDeRezaga($borrada, 150, [], 1);
        $borrada->delete();
        $this->crearRezagaBins($proceso, ['temporada_id' => $this->temporada->id]);

        $this->assertSame(1100.0, $this->generada()['kg']);
        $this->assertSame(1100.0, $this->generada(entityId: $this->entity->id)['kg']);
        $this->assertSame(['kg' => 0.0, 'bins' => 0, 'tipos' => []], $this->generada(entityId: $this->entity->id + 1));
    }

    public function test_kpis_usa_la_rezaga_generada_completa(): void
    {
        $this->rezagaDelFolio();

        $r = $this->getJson('/api/splendidfarms/operacion-agricola/empaque/dashboard/kpis?temporada_id='
            .$this->temporadaBins->id.'&from=2026-01-01&to=2026-12-31')->assertOk();

        $this->assertEquals(1100, $r->json('data.acumulado.rezaga.generada_kg'));
        // 1100 entre los 4000 kg recibidos.
        $this->assertEquals(27.5, $r->json('data.kpis.rezaga_pct'));
        $this->assertEquals(750, $r->json('data.acumulado.rezaga.disponible_kg'));
        $this->assertSame(6, $r->json('data.acumulado.rezaga.generada_bins'));
        $this->assertSame(5, $r->json('data.acumulado.rezaga.disponible_bins'));
    }
}
