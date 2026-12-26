<?php

namespace Tests\Feature\Combustible;

use App\Models\Combustible\CombustibleMovimiento;
use App\Services\Combustible\LibroTanque;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreatesCombustibleFixtures;
use Tests\TestCase;

class LibroTanqueTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCombustibleFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCombustibleFixtures();
    }

    public function test_relleno_sube_existencia_y_fija_promedio(): void
    {
        $m = $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 24000);
        $this->taller->refresh();
        $this->assertEquals(1000, $this->taller->existencia_litros);
        $this->assertEquals(24.0, $this->taller->costo_promedio);
        $this->assertEquals(1000, $m->existencia_despues);
    }

    public function test_promedio_ponderado_con_dos_rellenos_y_despacho_al_promedio(): void
    {
        $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 24000); // 24.00
        $this->rellenar($this->taller, '2026-01-02 08:00', 1000, 26000); // promedio 25.00
        $d = $this->despachar($this->taller, '2026-01-03 08:00', 200, ['fixed_asset_id' => $this->tractor->id, 'lote_id' => $this->lote->id]);
        $this->assertEquals(25.0, $d->costo_unitario);
        $this->assertEquals(5000.00, $d->importe);
        $this->taller->refresh();
        $this->assertEquals(1800, $this->taller->existencia_litros);
        $this->assertEquals(45000.0, $this->taller->valor_total);
    }

    public function test_despacho_manual_mayor_a_la_existencia_da_422_y_no_guarda_nada(): void
    {
        $this->taller->update(['tiene_dispensador' => false]);
        $this->rellenar($this->taller, '2026-01-01 08:00', 100, 2400);
        $this->expectException(ValidationException::class);
        try {
            $this->despachar($this->taller, '2026-01-02 08:00', 150);
        } finally {
            $this->assertSame(1, CombustibleMovimiento::count());
        }
    }

    public function test_el_tanque_del_dispensador_no_rechaza_por_existencia_porque_se_mide_con_su_sensor(): void
    {
        $this->rellenar($this->taller, '2026-01-01 08:00', 100, 2400);
        $this->assertTrue($this->taller->fresh()->tiene_dispensador);

        $this->despachar($this->taller, '2026-01-02 08:00', 150);
        app(LibroTanque::class)->registrarTraspaso($this->taller, $this->movil, ['fecha_hora' => '2026-01-03 08:00', 'litros' => 30], $this->usuario->id);

        $this->assertEquals(-80, $this->taller->fresh()->existencia_litros);
        // El móvil no tiene sensor: ahí la regla sigue.
        $this->expectException(ValidationException::class);
        $this->despachar($this->movil, '2026-01-04 08:00', 31);
    }

    public function test_traspaso_mueve_litros_y_costo_al_destino(): void
    {
        $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 25000);
        [$sal, $ent] = app(LibroTanque::class)->registrarTraspaso($this->taller, $this->movil,
            ['fecha_hora' => '2026-01-02 08:00', 'litros' => 300], $this->usuario->id);
        $this->assertSame($ent->id, $sal->traspaso_par_id);
        $this->assertEquals(25.0, $ent->costo_unitario);
        $this->assertEquals(300, $this->movil->fresh()->existencia_litros);
        $this->assertEquals(7500.0, $this->movil->fresh()->valor_total);
    }

    public function test_salida_con_existencia_cero_usa_el_ultimo_promedio_si_se_permite_negativo(): void
    {
        $this->rellenar($this->taller, '2026-01-01 08:00', 100, 2500);
        $this->despachar($this->taller, '2026-01-02 08:00', 100);
        $d = app(LibroTanque::class)->registrarDespacho($this->taller,
            ['fecha_hora' => '2026-01-03 08:00', 'litros' => 10], $this->usuario->id, permitirNegativo: true);
        $this->assertEquals(25.0, $d->costo_unitario);
        $this->assertEquals(-10, $this->taller->fresh()->existencia_litros);
    }

    public function test_al_vaciar_el_tanque_el_valor_queda_en_cero_con_el_resto_en_la_ultima_salida(): void
    {
        $this->rellenar($this->taller, '2026-01-01 08:00', 3, 10); // promedio 3.3333
        $this->despachar($this->taller, '2026-01-02 08:00', 1); // 3.33
        $this->despachar($this->taller, '2026-01-03 08:00', 1); // 3.33
        $ultimo = $this->despachar($this->taller, '2026-01-04 08:00', 1); // la última se lleva el resto: 3.34
        $this->assertSame('3.34', (string) $ultimo->importe);
        $this->taller->refresh();
        $this->assertEquals(0, $this->taller->existencia_litros);
        $this->assertEquals(0.0, $this->taller->valor_total);
    }

    // --- Pruebas adicionales del juicio del implementador ---

    public function test_traspaso_enlaza_ambos_renglones_y_marca_contrapartes(): void
    {
        $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 25000);
        [$sal, $ent] = app(LibroTanque::class)->registrarTraspaso($this->taller, $this->movil,
            ['fecha_hora' => '2026-01-02 08:00', 'litros' => 300], $this->usuario->id);

        $this->assertSame(CombustibleMovimiento::TIPO_TRASPASO_SALIDA, $sal->tipo);
        $this->assertSame(CombustibleMovimiento::TIPO_TRASPASO_ENTRADA, $ent->tipo);
        $this->assertSame($sal->id, $ent->fresh()->traspaso_par_id);
        $this->assertSame($this->movil->id, $sal->tanque_contraparte_id);
        $this->assertSame($this->taller->id, $ent->tanque_contraparte_id);
        $this->assertEquals(7500.0, $sal->importe);
        $this->assertEquals(7500.0, $ent->importe);
        $this->assertEquals(700, $this->taller->fresh()->existencia_litros);
        $this->assertEquals(17500.0, $this->taller->fresh()->valor_total);
    }

    public function test_traspaso_mayor_a_la_existencia_da_422_y_no_deja_nada(): void
    {
        $this->taller->update(['tiene_dispensador' => false]);
        $this->rellenar($this->taller, '2026-01-01 08:00', 100, 2500);
        try {
            app(LibroTanque::class)->registrarTraspaso($this->taller, $this->movil,
                ['fecha_hora' => '2026-01-02 08:00', 'litros' => 150], $this->usuario->id);
            $this->fail('Debió lanzar ValidationException');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Existencia insuficiente en Tanque del taller', $e->errors()['litros'][0]);
        }
        $this->assertSame(1, CombustibleMovimiento::count());
        $this->assertEquals(0, $this->movil->fresh()->existencia_litros);
        $this->assertEquals(100, $this->taller->fresh()->existencia_litros);
    }

    public function test_traspaso_al_mismo_tanque_o_a_otra_empresa_se_rechaza(): void
    {
        $this->rellenar($this->taller, '2026-01-01 08:00', 100, 2500);
        $libro = app(LibroTanque::class);

        try {
            $libro->registrarTraspaso($this->taller, $this->taller, ['fecha_hora' => '2026-01-02 08:00', 'litros' => 10], $this->usuario->id);
            $this->fail('Debió lanzar ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('tanque_destino', $e->errors());
        }

        $otra = \App\Models\Enterprise::create(['name' => 'Otra', 'slug' => 'otra', 'description' => 'x', 'is_active' => true]);
        $this->movil->update(['enterprise_id' => $otra->id]);
        try {
            $libro->registrarTraspaso($this->taller, $this->movil->fresh(), ['fecha_hora' => '2026-01-02 08:00', 'litros' => 10], $this->usuario->id);
            $this->fail('Debió lanzar ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('tanque_destino', $e->errors());
        }
        $this->assertSame(1, CombustibleMovimiento::count());
    }

    public function test_litros_en_cero_o_importe_negativo_se_rechazan(): void
    {
        $libro = app(LibroTanque::class);
        foreach ([
            fn () => $libro->registrarRelleno($this->taller, ['fecha_hora' => '2026-01-01 08:00', 'litros' => 0, 'importe' => 10], $this->usuario->id),
            fn () => $libro->registrarRelleno($this->taller, ['fecha_hora' => '2026-01-01 08:00', 'litros' => 10, 'importe' => -1], $this->usuario->id),
            fn () => $libro->registrarDespacho($this->taller, ['fecha_hora' => '2026-01-01 08:00', 'litros' => -5], $this->usuario->id),
        ] as $intento) {
            try {
                $intento();
                $this->fail('Debió lanzar ValidationException');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, CombustibleMovimiento::count());
    }

    public function test_relleno_con_fecha_anterior_recalcula_los_despachos_posteriores(): void
    {
        $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 24000); // 24
        $d = $this->despachar($this->taller, '2026-01-03 08:00', 100);
        $this->assertEquals(24.0, $d->costo_unitario);

        // Relleno atrasado entre ambos: 1000 L a 28 → promedio 26 a partir del 2 de enero.
        $this->rellenar($this->taller, '2026-01-02 08:00', 1000, 28000);

        $d->refresh();
        $this->assertEquals(26.0, $d->costo_unitario);
        $this->assertEquals(2600.0, $d->importe);
        $this->assertEquals(1900, $d->existencia_despues);
        $this->taller->refresh();
        $this->assertEquals(1900, $this->taller->existencia_litros);
        $this->assertEquals(49400.0, $this->taller->valor_total);
    }

    public function test_reproducir_devuelve_los_despachos_incluidos_los_del_tanque_destino(): void
    {
        $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 25000);
        app(LibroTanque::class)->registrarTraspaso($this->taller, $this->movil,
            ['fecha_hora' => '2026-01-02 08:00', 'litros' => 300], $this->usuario->id);
        $dMovil = $this->despachar($this->movil, '2026-01-03 08:00', 50);
        $dTaller = $this->despachar($this->taller, '2026-01-04 08:00', 10);
        $this->assertEquals(25.0, $dMovil->costo_unitario);

        // Relleno atrasado en el taller: 1000 L a 27 → promedio 26; el traspaso se lleva ese costo al móvil.
        app(LibroTanque::class)->registrarRelleno($this->taller,
            ['fecha_hora' => '2026-01-01 12:00', 'litros' => 1000, 'importe' => 27000], $this->usuario->id);

        $this->assertEquals(26.0, $dMovil->fresh()->costo_unitario);
        $this->assertEquals(26.0, $dTaller->fresh()->costo_unitario);
        $this->assertEquals(300 * 26.0 - 50 * 26.0, (float) $this->movil->fresh()->valor_total);

        $ids = app(LibroTanque::class)->reproducir($this->taller, '2026-01-01 00:00', false);
        sort($ids);
        $this->assertSame([$dMovil->id, $dTaller->id], $ids);
    }

    public function test_despacho_de_origen_dispensador_puede_dejar_el_tanque_en_negativo(): void
    {
        $this->rellenar($this->taller, '2026-01-01 08:00', 100, 2500);
        $d = app(LibroTanque::class)->registrarDespacho($this->taller,
            ['fecha_hora' => '2026-01-02 08:00', 'litros' => 150, 'origen' => CombustibleMovimiento::ORIGEN_DISPENSADOR],
            $this->usuario->id);
        $this->assertEquals(25.0, $d->costo_unitario);
        $this->assertEquals(-50, $this->taller->fresh()->existencia_litros);
    }

    public function test_relleno_manual_sobre_tanque_negativo_por_dispensador_no_se_rechaza(): void
    {
        app(LibroTanque::class)->registrarDespacho($this->taller,
            ['fecha_hora' => '2026-01-01 08:00', 'litros' => 50, 'origen' => CombustibleMovimiento::ORIGEN_DISPENSADOR],
            $this->usuario->id);
        $this->rellenar($this->taller, '2026-01-02 08:00', 20, 500);
        $this->assertEquals(-30, $this->taller->fresh()->existencia_litros);
    }

    /** Carga de dispensador atrasada que deja en negativo un despacho manual posterior (d3 = -30). */
    private function tanqueNegativoPorDispensadorAtrasado(): CombustibleMovimiento
    {
        $this->rellenar($this->taller, '2026-01-01 08:00', 100, 2500);
        $d3 = $this->despachar($this->taller, '2026-01-03 08:00', 80);
        app(LibroTanque::class)->registrarDespacho($this->taller,
            ['fecha_hora' => '2026-01-02 08:00', 'litros' => 50, 'origen' => CombustibleMovimiento::ORIGEN_DISPENSADOR],
            $this->usuario->id, permitirNegativo: true);
        $this->assertEquals(-30, $d3->fresh()->existencia_despues);

        return $d3;
    }

    public function test_relleno_parcial_que_mejora_un_negativo_existente_se_guarda(): void
    {
        $d3 = $this->tanqueNegativoPorDispensadorAtrasado();

        $this->rellenar($this->taller, '2026-01-02 12:00', 10, 250);

        $this->assertEquals(-20, $d3->fresh()->existencia_despues);
        $this->assertEquals(-20, $this->taller->fresh()->existencia_litros);
        $this->assertSame(4, CombustibleMovimiento::count());
    }

    public function test_despacho_manual_nuevo_que_empeora_un_negativo_existente_da_422_sin_guardar_nada(): void
    {
        $this->taller->update(['tiene_dispensador' => false]);
        $this->tanqueNegativoPorDispensadorAtrasado();
        $antes = CombustibleMovimiento::count();

        try {
            $this->despachar($this->taller, '2026-01-04 08:00', 5);
            $this->fail('Debió lanzar ValidationException');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Existencia insuficiente', $e->errors()['litros'][0]);
        }

        $this->assertSame($antes, CombustibleMovimiento::count());
        $this->assertEquals(-30, $this->taller->existencia_litros, 'El modelo en memoria queda como en la base');
        $this->assertEquals(-30, $this->taller->fresh()->existencia_litros);
    }

    public function test_al_fallar_el_traspaso_los_tanques_en_memoria_quedan_como_en_la_base(): void
    {
        $this->taller->update(['tiene_dispensador' => false]);
        $this->rellenar($this->taller, '2026-01-01 08:00', 100, 2500);
        try {
            app(LibroTanque::class)->registrarTraspaso($this->taller, $this->movil,
                ['fecha_hora' => '2026-01-02 08:00', 'litros' => 150], $this->usuario->id);
            $this->fail('Debió lanzar ValidationException');
        } catch (ValidationException) {
            $this->assertEquals(100, $this->taller->existencia_litros);
            $this->assertEquals(0, $this->movil->existencia_litros);
        }
    }
}
