<?php

namespace Tests\Feature\Combustible;

use App\Models\Combustible\CombustibleMovimiento;
use App\Services\Combustible\LibroTanque;
use App\Services\Combustible\VerificadorTanques;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesCombustibleFixtures;
use Tests\TestCase;

/** Combustible plan 2, tarea 1: la última salida se lleva el resto y el valor no se descarta en 0 L. */
class LibroTanqueRestoTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCombustibleFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCombustibleFixtures();
    }

    /** Vacía, deja en negativo con el dispensador y regresa a 0 L con un residuo de 500. */
    private function escenarioConResiduo(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 100, 2500.00);            // promedio 25
        $this->despachar($this->taller, '2026-03-01 09:00', 100);                    // 0 L, valor 0
        app(LibroTanque::class)->registrarDespacho($this->taller, ['fecha_hora' => '2026-03-02 09:00', 'litros' => 100,
            'fixed_asset_id' => $this->tractor->id, 'origen' => 'dispensador'], $this->usuario->id, permitirNegativo: true);
        $this->rellenar($this->taller, '2026-03-03 08:00', 100, 3000.00);            // regresa a 0 L
    }

    public function test_vaciar_con_traspaso_no_pierde_centavos(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 600, 16000.00);           // promedio 26.6667
        [$salida] = app(LibroTanque::class)->registrarTraspaso($this->taller, $this->movil,
            ['fecha_hora' => '2026-03-01 09:00', 'litros' => 300], $this->usuario->id);
        $this->assertSame('8000.01', (string) $salida->importe);                     // round(300 × 26.6667, 2)
        $ultimo = $this->despachar($this->taller, '2026-03-01 10:00', 300);
        $this->assertSame('7999.99', (string) $ultimo->importe);                     // se lleva el resto
        $this->assertEquals(0, (float) $this->taller->fresh()->valor_total);
        $this->assertEquals(0, (float) $this->taller->fresh()->existencia_litros);
        $this->assertEqualsWithDelta(16000.00,
            CombustibleMovimiento::whereIn('tipo', ['despacho', 'traspaso_salida'])->where('tanque_id', $this->taller->id)->sum('importe'), 0.001);
    }

    public function test_entrada_que_regresa_a_cero_un_negativo_conserva_el_residuo(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 100, 2500.00);            // promedio 25
        $this->despachar($this->taller, '2026-03-01 09:00', 100);                    // 0 L, valor 0
        app(LibroTanque::class)->registrarDespacho($this->taller, ['fecha_hora' => '2026-03-02 09:00', 'litros' => 100,
            'fixed_asset_id' => $this->tractor->id, 'origen' => 'dispensador'], $this->usuario->id, permitirNegativo: true);
        $this->assertEquals(-100, (float) $this->taller->fresh()->existencia_litros);
        $this->assertEquals(-2500, (float) $this->taller->fresh()->valor_total);
        $this->rellenar($this->taller, '2026-03-03 08:00', 100, 3000.00);            // regresa a 0 L
        $this->assertEquals(0, (float) $this->taller->fresh()->existencia_litros);
        $this->assertEquals(500, (float) $this->taller->fresh()->valor_total);       // residuo, no se descarta
        $this->rellenar($this->taller, '2026-03-04 08:00', 1000, 30000.00);
        $this->assertEquals(30.5, (float) $this->taller->fresh()->costo_promedio);   // (500 + 30000) / 1000
        $ultimo = $this->despachar($this->taller, '2026-03-05 08:00', 1000);
        $this->assertSame('30500.00', (string) $ultimo->importe);
        // Comprado 35,500 = salidas 2,500 + 2,500 + 30,500
        $this->assertEqualsWithDelta(35500.00, CombustibleMovimiento::where('tipo', 'despacho')->sum('importe'), 0.001);
    }

    public function test_verificar_tanques_no_reporta_diferencias_con_las_reglas_nuevas(): void
    {
        $this->escenarioConResiduo();
        $this->rellenar($this->taller, '2026-03-04 08:00', 1000, 30000.00);
        $this->despachar($this->taller, '2026-03-05 08:00', 1000);
        $this->rellenar($this->movil, '2026-03-01 08:00', 600, 16000.00);
        app(LibroTanque::class)->registrarTraspaso($this->movil, $this->taller,
            ['fecha_hora' => '2026-03-06 09:00', 'litros' => 600], $this->usuario->id);

        $this->assertSame([], app(VerificadorTanques::class)->verificar(false));
    }

    public function test_la_entrada_del_destino_de_un_traspaso_recibe_el_resto(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 600, 16000.00);           // promedio 26.6667
        app(LibroTanque::class)->registrarTraspaso($this->taller, $this->movil,
            ['fecha_hora' => '2026-03-01 09:00', 'litros' => 300], $this->usuario->id);
        // Traspasa los 300 L que quedan: la salida se lleva el resto y la entrada recibe lo mismo.
        [$salida, $entrada] = app(LibroTanque::class)->registrarTraspaso($this->taller, $this->movil,
            ['fecha_hora' => '2026-03-01 10:00', 'litros' => 300], $this->usuario->id);
        $this->assertSame('7999.99', (string) $salida->fresh()->importe);
        $this->assertSame('7999.99', (string) $entrada->fresh()->importe);
        $this->assertEqualsWithDelta(16000.00, (float) $this->movil->fresh()->valor_total, 0.0001);
        $this->assertEquals(0, (float) $this->taller->fresh()->valor_total);
    }

    public function test_cancelar_la_primera_salida_recalcula_el_resto_de_la_ultima(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 600, 16000.00);
        [$salida] = app(LibroTanque::class)->registrarTraspaso($this->taller, $this->movil,
            ['fecha_hora' => '2026-03-01 09:00', 'litros' => 300], $this->usuario->id);
        $ultimo = $this->despachar($this->taller, '2026-03-01 10:00', 300);
        $this->assertSame('7999.99', (string) $ultimo->fresh()->importe);

        // Sin el traspaso, el despacho de 300 L ya no vacía el tanque: se costea a promedio.
        app(LibroTanque::class)->cancelar($salida->fresh(), 'prueba', $this->usuario->id);
        $this->assertEquals(300, (float) $this->taller->fresh()->existencia_litros);
        $this->assertSame('8000.01', (string) $ultimo->fresh()->importe);
        $this->assertEqualsWithDelta(7999.99, (float) $this->taller->fresh()->valor_total, 0.0001);
    }

    /** Deja 1 L con valor -480 (promedio previo 25): 100 L/2,500, dispensador saca 200 L, entra 101 L por 2,020. */
    private function escenarioPromedioNegativo(): void
    {
        $this->rellenar($this->taller, '2026-04-01 08:00', 100, 2500.00);
        app(LibroTanque::class)->registrarDespacho($this->taller, ['fecha_hora' => '2026-04-02 09:00', 'litros' => 200,
            'fixed_asset_id' => $this->tractor->id, 'origen' => 'dispensador'], $this->usuario->id, permitirNegativo: true);
        $this->rellenar($this->taller, '2026-04-03 08:00', 101, 2020.00);
    }

    public function test_promedio_no_se_vuelve_negativo_y_el_despacho_no_sale_negativo(): void
    {
        $this->escenarioPromedioNegativo();
        $tanque = $this->taller->fresh();
        $this->assertEquals(1, (float) $tanque->existencia_litros);
        $this->assertEquals(-480, (float) $tanque->valor_total);
        $this->assertEquals(25, (float) $tanque->costo_promedio);                    // no -480

        $ultimo = $this->despachar($this->taller, '2026-04-04 08:00', 1);
        $this->assertSame('25.00', (string) $ultimo->importe);                       // nunca negativo
        $this->assertEquals(0, (float) $this->taller->fresh()->existencia_litros);
        $this->assertEquals(-505, (float) $this->taller->fresh()->valor_total);
    }

    public function test_entrada_que_cubre_el_residuo_negativo_recalcula_el_promedio(): void
    {
        $this->escenarioPromedioNegativo();
        $this->rellenar($this->taller, '2026-04-04 08:00', 1000, 30000.00);          // (-480 + 30000) / 1001
        $tanque = $this->taller->fresh();
        $this->assertEquals(1001, (float) $tanque->existencia_litros);
        $this->assertEquals(29520, (float) $tanque->valor_total);
        $this->assertEquals(29.4905, (float) $tanque->costo_promedio);               // 29520 / 1001 = 29.49051
    }

    public function test_entrada_que_cubre_el_residuo_tras_vaciar_en_negativo(): void
    {
        $this->escenarioPromedioNegativo();
        $this->despachar($this->taller, '2026-04-04 08:00', 1);                       // 0 L, valor -505
        $this->rellenar($this->taller, '2026-04-05 08:00', 1000, 30000.00);
        $tanque = $this->taller->fresh();
        $this->assertEquals(1000, (float) $tanque->existencia_litros);
        $this->assertEquals(29495, (float) $tanque->valor_total);
        $this->assertEquals(29.495, (float) $tanque->costo_promedio);                // 29495 / 1000
    }

    public function test_verificar_sin_diferencias_con_promedio_retenido(): void
    {
        $this->escenarioPromedioNegativo();
        $this->despachar($this->taller, '2026-04-04 08:00', 1);
        $this->rellenar($this->taller, '2026-04-05 08:00', 1000, 30000.00);
        $this->assertSame([], app(VerificadorTanques::class)->verificar(false));
    }

    public function test_relleno_sin_precio_sobre_tanque_vaciado_lleva_el_promedio_a_cero(): void
    {
        $this->rellenar($this->taller, '2026-05-01 08:00', 100, 2500.00);
        $this->despachar($this->taller, '2026-05-01 09:00', 100);                    // 0 L, valor 0, promedio retenido 25
        $this->assertEquals(25, (float) $this->taller->fresh()->costo_promedio);
        $this->rellenar($this->taller, '2026-05-02 08:00', 100, 0.00);               // donación: valor 0
        $this->assertEquals(0, (float) $this->taller->fresh()->costo_promedio);
        $d = $this->despachar($this->taller, '2026-05-03 08:00', 50);
        $this->assertSame('0.00', (string) $d->importe);
        $this->assertEquals(50, (float) $this->taller->fresh()->existencia_litros);
        $this->assertEquals(0, (float) $this->taller->fresh()->valor_total);         // nunca negativo
    }

    public function test_entrada_que_deja_el_valor_exactamente_en_cero_lleva_el_promedio_a_cero(): void
    {
        $this->rellenar($this->taller, '2026-05-01 08:00', 100, 2500.00);
        $this->despachar($this->taller, '2026-05-01 09:00', 100);                    // 0 L, promedio 25
        app(LibroTanque::class)->registrarDespacho($this->taller, ['fecha_hora' => '2026-05-02 09:00', 'litros' => 10,
            'fixed_asset_id' => $this->tractor->id, 'origen' => 'dispensador'], $this->usuario->id, permitirNegativo: true);
        $this->assertEquals(-10, (float) $this->taller->fresh()->existencia_litros);
        $this->assertEquals(-250, (float) $this->taller->fresh()->valor_total);
        $this->rellenar($this->taller, '2026-05-03 08:00', 20, 250.00);              // valor -250 + 250 = 0
        $tanque = $this->taller->fresh();
        $this->assertEquals(10, (float) $tanque->existencia_litros);
        $this->assertEquals(0, (float) $tanque->valor_total);
        $this->assertEquals(0, (float) $tanque->costo_promedio);
        $this->assertSame([], app(VerificadorTanques::class)->verificar(false));
    }
}
