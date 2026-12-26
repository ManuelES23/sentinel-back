<?php

namespace Tests\Feature\Combustible;

use App\Models\ActivityLog;
use App\Models\Combustible\CombustibleMovimiento;
use App\Models\CosteoAgricola;
use App\Services\Combustible\CosteoCombustible;
use App\Services\Combustible\LibroTanque;
use App\Services\Combustible\VerificadorTanques;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreatesCombustibleFixtures;
use Tests\TestCase;

/** Editar, cancelar y recalcular en cadena (plan 1, tarea 3). */
class LibroTanqueCadenaTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCombustibleFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCombustibleFixtures();
    }

    protected function tearDown(): void
    {
        CosteoCombustible::$tanda = 5000;
        parent::tearDown();
    }

    private function libro(): LibroTanque
    {
        return app(LibroTanque::class);
    }

    /** @return array{0: CombustibleMovimiento, 1: CombustibleMovimiento} */
    private function traspasar($origen, $destino, string $fecha, float $litros): array
    {
        return $this->libro()->registrarTraspaso($origen, $destino, ['fecha_hora' => $fecha, 'litros' => $litros], $this->usuario->id);
    }

    /** Carga de dispensador atrasada que deja en negativo un despacho manual posterior (d3 = -30). */
    private function tanqueNegativoPorDispensadorAtrasado(): CombustibleMovimiento
    {
        $this->rellenar($this->taller, '2026-01-01 08:00', 100, 2500);
        $d3 = $this->despachar($this->taller, '2026-01-03 08:00', 80);
        $this->libro()->registrarDespacho($this->taller,
            ['fecha_hora' => '2026-01-02 08:00', 'litros' => 50, 'origen' => CombustibleMovimiento::ORIGEN_DISPENSADOR],
            $this->usuario->id, permitirNegativo: true);
        $this->assertEquals(-30, $d3->fresh()->existencia_despues);

        return $d3;
    }

    // --- Relleno atrasado (brief) ---

    public function test_relleno_atrasado_recalcula_despachos_posteriores(): void
    {
        $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 24000);
        $d = $this->despachar($this->taller, '2026-01-05 08:00', 100);
        $this->assertEquals(24.0, $d->fresh()->costo_unitario);
        $this->rellenar($this->taller, '2026-01-03 08:00', 1000, 26000); // atrasado
        $this->assertEquals(25.0, $d->fresh()->costo_unitario);
        $this->assertEquals(2500.00, $d->fresh()->importe);
    }

    public function test_relleno_atrasado_en_taller_se_propaga_al_movil_y_sus_despachos(): void
    {
        $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 24000);
        $this->traspasar($this->taller, $this->movil, '2026-01-04 08:00', 500);
        $d = $this->despachar($this->movil, '2026-01-05 08:00', 100);
        $this->rellenar($this->taller, '2026-01-02 08:00', 1000, 26000); // promedio taller → 25
        $this->assertEquals(25.0, $d->fresh()->costo_unitario);
        $this->assertEquals(12500.0, $this->movil->fresh()->valor_total + $d->fresh()->importe);
    }

    // --- Cancelar ---

    public function test_cancelar_relleno_ya_consumido_da_422_y_no_cambia_nada(): void
    {
        $this->taller->update(['tiene_dispensador' => false]);
        $r = $this->rellenar($this->taller, '2026-01-01 08:00', 100, 2500);
        $d = $this->despachar($this->taller, '2026-01-02 08:00', 80);
        try {
            $this->libro()->cancelar($r, 'error', $this->usuario->id);
            $this->fail('Debió lanzar ValidationException');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Existencia insuficiente', $e->errors()['litros'][0]);
        }
        $this->assertSame('vigente', $r->fresh()->estado);
        $this->assertSame('vigente', $r->estado, 'El modelo recibido tampoco queda marcado como cancelado');
        $this->assertEquals(20, $this->taller->fresh()->existencia_litros);
        $this->assertEquals(20, $d->fresh()->existencia_despues);
        $this->assertSame(0, ActivityLog::where('model', 'CombustibleMovimiento')->count());
    }

    public function test_cancelar_relleno_recalcula_costos_posteriores_y_devuelve_los_despachos(): void
    {
        $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 24000);
        $r2 = $this->rellenar($this->taller, '2026-01-02 08:00', 1000, 28000); // promedio 26
        $d = $this->despachar($this->taller, '2026-01-03 08:00', 100);
        $this->assertEquals(26.0, $d->fresh()->costo_unitario);

        $ids = $this->libro()->cancelar($r2, 'factura duplicada', $this->usuario->id);

        $this->assertSame([$d->id], $ids);
        $r2->refresh();
        $this->assertSame('cancelado', $r2->estado);
        $this->assertSame('factura duplicada', $r2->cancelado_motivo);
        $this->assertSame($this->usuario->id, $r2->cancelado_por);
        $this->assertNotNull($r2->cancelado_at);
        $this->assertEquals(24.0, $d->fresh()->costo_unitario);
        $this->assertEquals(2400.0, $d->fresh()->importe);
        $this->taller->refresh();
        $this->assertEquals(900, $this->taller->existencia_litros);
        $this->assertEquals(21600.0, $this->taller->valor_total);
        $this->assertEquals(24.0, $this->taller->costo_promedio);
    }

    public function test_cancelar_un_despacho_devuelve_litros_y_lo_incluye_en_los_tocados(): void
    {
        $this->rellenar($this->taller, '2026-01-01 08:00', 100, 2500);
        $d = $this->despachar($this->taller, '2026-01-02 08:00', 40);
        $d2 = $this->despachar($this->taller, '2026-01-03 08:00', 10);

        $ids = $this->libro()->cancelar($d, 'captura repetida', $this->usuario->id);

        sort($ids);
        $this->assertSame([$d->id, $d2->id], $ids);
        $this->assertEquals(90, $this->taller->fresh()->existencia_litros);
        $this->assertEquals(90, $d2->fresh()->existencia_despues);
        $this->assertEquals(2250.0, $this->taller->fresh()->valor_total);
    }

    public function test_cancelar_traspaso_cancela_ambos_lados(): void
    {
        $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 25000);
        [$sal, $ent] = $this->traspasar($this->taller, $this->movil, '2026-01-02 08:00', 300);
        $this->assertEquals(700, $this->taller->fresh()->existencia_litros);
        $this->assertEquals(300, $this->movil->fresh()->existencia_litros);

        $this->libro()->cancelar($sal, 'traspaso mal capturado', $this->usuario->id);

        $this->assertSame('cancelado', $sal->fresh()->estado);
        $this->assertSame('cancelado', $ent->fresh()->estado);
        $this->assertSame('traspaso mal capturado', $ent->fresh()->cancelado_motivo);
        $this->taller->refresh();
        $this->movil->refresh();
        $this->assertEquals(1000, $this->taller->existencia_litros);
        $this->assertEquals(25000.0, $this->taller->valor_total);
        $this->assertEquals(0, $this->movil->existencia_litros);
        $this->assertEquals(0.0, $this->movil->valor_total);
    }

    public function test_cancelar_traspaso_desde_el_lado_de_la_entrada_tambien_cancela_los_dos(): void
    {
        $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 25000);
        [$sal, $ent] = $this->traspasar($this->taller, $this->movil, '2026-01-02 08:00', 300);

        $this->libro()->cancelar($ent, 'traspaso mal capturado', $this->usuario->id);

        $this->assertSame('cancelado', $sal->fresh()->estado);
        $this->assertSame('cancelado', $ent->fresh()->estado);
        $this->assertEquals(1000, $this->taller->fresh()->existencia_litros);
        $this->assertEquals(0, $this->movil->fresh()->existencia_litros);
    }

    public function test_cancelar_traspaso_cuyo_destino_ya_consumio_da_422_y_no_cambia_nada(): void
    {
        $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 25000);
        [$sal, $ent] = $this->traspasar($this->taller, $this->movil, '2026-01-02 08:00', 300);
        $dMovil = $this->despachar($this->movil, '2026-01-03 08:00', 100);

        try {
            $this->libro()->cancelar($sal, 'error', $this->usuario->id);
            $this->fail('Debió lanzar ValidationException');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Tanque móvil', $e->errors()['litros'][0]);
        }

        $this->assertSame('vigente', $sal->fresh()->estado);
        $this->assertSame('vigente', $ent->fresh()->estado);
        $this->assertEquals(700, $this->taller->fresh()->existencia_litros);
        $this->assertEquals(200, $this->movil->fresh()->existencia_litros);
        $this->assertEquals(200, $dMovil->fresh()->existencia_despues);
    }

    public function test_al_fallar_la_cancelacion_los_tanques_en_memoria_quedan_como_en_la_base(): void
    {
        // El origen se guarda (y queda con 1000 L) antes de que falle el destino: sin el refresco
        // posterior al error, $this->taller seguiría mostrando 1000 L aunque la base conserve 700.
        $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 25000);
        [$sal] = $this->traspasar($this->taller, $this->movil, '2026-01-02 08:00', 300);
        $this->despachar($this->movil, '2026-01-03 08:00', 100);

        $this->taller->refresh();
        $this->assertEquals(700, $this->taller->existencia_litros);
        $sal->setRelation('tanque', $this->taller);

        try {
            $this->libro()->cancelar($sal, 'error', $this->usuario->id);
            $this->fail('Debió lanzar ValidationException');
        } catch (ValidationException) {
            $this->assertEquals(700, $this->taller->existencia_litros);
            $this->assertEquals(17500.0, $this->taller->valor_total);
            $this->assertEquals(700, $this->taller->fresh()->existencia_litros);
        }
    }

    public function test_un_movimiento_ya_cancelado_no_se_cancela_ni_se_edita(): void
    {
        $r = $this->rellenar($this->taller, '2026-01-01 08:00', 100, 2500);
        $this->libro()->cancelar($r, 'error', $this->usuario->id);

        try {
            $this->libro()->cancelar($r, 'otra vez', $this->usuario->id);
            $this->fail('Debió lanzar ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('movimiento', $e->errors());
        }
        try {
            $this->libro()->editar($r, ['litros' => 50], 'corrección', $this->usuario->id);
            $this->fail('Debió lanzar ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('movimiento', $e->errors());
        }
        $this->assertEquals(100, $r->fresh()->litros);
    }

    public function test_el_motivo_es_obligatorio_para_cancelar_y_editar(): void
    {
        $r = $this->rellenar($this->taller, '2026-01-01 08:00', 100, 2500);

        foreach (['', '   '] as $motivo) {
            try {
                $this->libro()->cancelar($r, $motivo, $this->usuario->id);
                $this->fail('Debió lanzar ValidationException');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('motivo', $e->errors());
            }
            try {
                $this->libro()->editar($r, ['litros' => 50], $motivo, $this->usuario->id);
                $this->fail('Debió lanzar ValidationException');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('motivo', $e->errors());
            }
        }
        $this->assertSame('vigente', $r->fresh()->estado);
        $this->assertEquals(100, $r->fresh()->litros);
    }

    // --- Editar ---

    public function test_editar_fecha_hacia_atras_reproduce_desde_la_fecha_menor(): void
    {
        $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 24000); // 24
        $this->rellenar($this->taller, '2026-01-03 08:00', 1000, 26000);
        $a = $this->despachar($this->taller, '2026-01-02 08:00', 100); // al 24
        $b = $this->despachar($this->taller, '2026-01-04 08:00', 100);
        $this->assertEquals(24.0, $a->fresh()->costo_unitario);
        $this->assertEquals(25.0526, (float) $b->fresh()->costo_unitario);

        // Se mueve el despacho A después del segundo relleno: ya sale al promedio de 25.
        $ids = $this->libro()->editar($a, ['fecha_hora' => '2026-01-04 12:00'], 'fecha mal capturada', $this->usuario->id);

        sort($ids);
        $this->assertSame([$a->id, $b->id], $ids);
        $this->assertEquals(25.0, $a->fresh()->costo_unitario);
        $this->assertEquals(2500.0, $a->fresh()->importe);
        $this->assertEquals(25.0, $b->fresh()->costo_unitario);
        $this->assertEquals(2500.0, $b->fresh()->importe);
        $this->taller->refresh();
        $this->assertEquals(1800, $this->taller->existencia_litros);
        $this->assertEquals(45000.0, $this->taller->valor_total);
        $this->assertSame('2026-01-04 12:00:00', $a->fresh()->fecha_hora->format('Y-m-d H:i:s'));
    }

    public function test_editar_fecha_hacia_adelante_tambien_reproduce_desde_la_fecha_vieja(): void
    {
        $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 24000);
        $this->rellenar($this->taller, '2026-01-03 08:00', 1000, 26000);
        $a = $this->despachar($this->taller, '2026-01-04 08:00', 100); // al 25
        $this->assertEquals(25.0, $a->fresh()->costo_unitario);

        // Se adelanta antes del segundo relleno: sale al 24.
        $this->libro()->editar($a, ['fecha_hora' => '2026-01-02 08:00'], 'fecha mal capturada', $this->usuario->id);

        $this->assertEquals(24.0, $a->fresh()->costo_unitario);
        $this->assertEquals(2400.0, $a->fresh()->importe);
        $this->assertEquals(1900, $this->taller->fresh()->existencia_litros);
    }

    public function test_editar_el_importe_de_un_relleno_recalcula_los_despachos_posteriores(): void
    {
        $r = $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 24000);
        $d = $this->despachar($this->taller, '2026-01-02 08:00', 100);

        $this->libro()->editar($r, ['importe' => 25000, 'factura_folio' => 'F-77', 'proveedor' => 'Pipa SA'], 'importe corregido', $this->usuario->id);

        $r->refresh();
        $this->assertEquals(25.0, $r->costo_unitario);
        $this->assertSame('F-77', $r->factura_folio);
        $this->assertSame('Pipa SA', $r->proveedor);
        $this->assertEquals(25.0, $d->fresh()->costo_unitario);
        $this->assertEquals(2500.0, $d->fresh()->importe);
        $this->assertEquals(22500.0, $this->taller->fresh()->valor_total);
    }

    public function test_editar_litros_de_un_relleno_que_dejaria_en_negativo_da_422_y_no_cambia_nada(): void
    {
        $this->taller->update(['tiene_dispensador' => false]);
        $r = $this->rellenar($this->taller, '2026-01-01 08:00', 100, 2500);
        $d = $this->despachar($this->taller, '2026-01-02 08:00', 80);

        try {
            $this->libro()->editar($r, ['litros' => 50, 'importe' => 1250], 'corrección', $this->usuario->id);
            $this->fail('Debió lanzar ValidationException');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Existencia insuficiente', $e->errors()['litros'][0]);
        }

        $this->assertEquals(100, $r->fresh()->litros);
        $this->assertEquals(2500.0, $r->fresh()->importe);
        $this->assertEquals(100, $r->litros, 'El modelo recibido queda como en la base');
        $this->assertEquals(20, $this->taller->fresh()->existencia_litros);
        $this->assertEquals(20, $d->fresh()->existencia_despues);
        $this->assertSame(0, ActivityLog::where('model', 'CombustibleMovimiento')->count());
    }

    public function test_editar_los_litros_de_un_despacho_manual_por_encima_de_la_existencia_da_422(): void
    {
        $this->taller->update(['tiene_dispensador' => false]);
        $this->rellenar($this->taller, '2026-01-01 08:00', 100, 2500);
        $d = $this->despachar($this->taller, '2026-01-02 08:00', 60);

        try {
            $this->libro()->editar($d, ['litros' => 120], 'corrección', $this->usuario->id);
            $this->fail('Debió lanzar ValidationException');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Existencia insuficiente', $e->errors()['litros'][0]);
        }
        $this->assertEquals(60, $d->fresh()->litros);
        $this->assertEquals(40, $this->taller->fresh()->existencia_litros);
    }

    public function test_el_movimiento_editado_se_valida_estricto_aunque_ya_estuviera_en_negativo(): void
    {
        $this->taller->update(['tiene_dispensador' => false]);
        $d3 = $this->tanqueNegativoPorDispensadorAtrasado(); // d3 quedó en -30

        // Mejora el negativo (-25), pero el movimiento editado no cuenta con valor guardado: 422.
        try {
            $this->libro()->editar($d3, ['litros' => 75], 'corrección', $this->usuario->id);
            $this->fail('Debió lanzar ValidationException');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Existencia insuficiente', $e->errors()['litros'][0]);
        }
        $this->assertEquals(80, $d3->fresh()->litros);
        $this->assertEquals(-30, $d3->fresh()->existencia_despues);
        $this->assertEquals(-30, $this->taller->fresh()->existencia_litros);
    }

    public function test_editar_solo_datos_descriptivos_de_un_despacho_en_negativo_no_se_rechaza(): void
    {
        $d3 = $this->tanqueNegativoPorDispensadorAtrasado();

        $ids = $this->libro()->editar($d3, [
            'fixed_asset_id' => $this->tractor->id, 'lote_id' => $this->lote->id, 'actividad' => 'Riego', 'km_horas' => 12.5,
            'operador_nombre' => 'Juan', 'observaciones' => 'nota',
        ], 'completar datos', $this->usuario->id);

        $this->assertSame([$d3->id], $ids);
        $d3->refresh();
        $this->assertSame($this->tractor->id, $d3->fixed_asset_id);
        $this->assertSame($this->lote->id, $d3->lote_id);
        $this->assertSame('Riego', $d3->actividad);
        $this->assertSame('Juan', $d3->operador_nombre);
        $this->assertEquals(-30, $d3->existencia_despues);
        $this->assertEquals(-30, $this->taller->fresh()->existencia_litros);
    }

    public function test_editar_litros_y_fecha_de_un_traspaso_cambia_los_dos_lados(): void
    {
        $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 25000);
        [$sal, $ent] = $this->traspasar($this->taller, $this->movil, '2026-01-02 08:00', 300);
        $d = $this->despachar($this->movil, '2026-01-03 08:00', 100);

        $ids = $this->libro()->editar($ent, ['litros' => 400, 'fecha_hora' => '2026-01-02 09:00'], 'litros mal capturados', $this->usuario->id);

        $this->assertSame([$d->id], $ids);
        $sal->refresh();
        $ent->refresh();
        $this->assertEquals(400, $sal->litros);
        $this->assertEquals(400, $ent->litros);
        $this->assertSame('2026-01-02 09:00:00', $sal->fecha_hora->format('Y-m-d H:i:s'));
        $this->assertSame('2026-01-02 09:00:00', $ent->fecha_hora->format('Y-m-d H:i:s'));
        $this->assertEquals(10000.0, $sal->importe);
        $this->assertEquals(10000.0, $ent->importe);
        $this->taller->refresh();
        $this->movil->refresh();
        $this->assertEquals(600, $this->taller->existencia_litros);
        $this->assertEquals(15000.0, $this->taller->valor_total);
        $this->assertEquals(300, $this->movil->existencia_litros);
        $this->assertEquals(7500.0, $this->movil->valor_total);
        $this->assertEquals(25.0, $d->fresh()->costo_unitario);
    }

    public function test_editar_la_fecha_de_un_traspaso_hacia_atras_recalcula_ambos_tanques_desde_la_fecha_menor(): void
    {
        $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 24000); // 24
        $this->rellenar($this->taller, '2026-01-05 08:00', 1000, 28000); // promedio 26 desde el 5
        [$sal] = $this->traspasar($this->taller, $this->movil, '2026-01-06 08:00', 200); // al 26
        $d = $this->despachar($this->movil, '2026-01-07 08:00', 50);
        $this->assertEquals(26.0, $d->fresh()->costo_unitario);

        $this->libro()->editar($sal, ['fecha_hora' => '2026-01-02 08:00'], 'fecha mal capturada', $this->usuario->id); // ahora al 24

        $this->assertEquals(24.0, $sal->fresh()->costo_unitario);
        $this->assertEquals(24.0, $d->fresh()->costo_unitario);
        $this->assertEquals(3600.0, (float) $this->movil->fresh()->valor_total); // 150 L × 24
        $this->taller->refresh();
        $this->assertEquals(1800, $this->taller->existencia_litros);
        // 1000×24 + 1000×28 − 200×24 = 47200; el promedio vuelve a 26.2222 tras el 5 de enero.
        $this->assertEquals(47200.0, $this->taller->valor_total);
    }

    public function test_editar_no_permite_cambiar_tanque_ni_tipo_ni_campos_ajenos_al_tipo(): void
    {
        $r = $this->rellenar($this->taller, '2026-01-01 08:00', 100, 2500);
        $d = $this->despachar($this->taller, '2026-01-02 08:00', 10);

        foreach ([
            [$r, ['tanque_id' => $this->movil->id]],
            [$r, ['tipo' => CombustibleMovimiento::TIPO_DESPACHO]],
            [$r, ['lote_id' => $this->lote->id]],
            [$d, ['importe' => 5]],
            [$d, ['estado' => 'cancelado']],
        ] as [$mov, $cambios]) {
            try {
                $this->libro()->editar($mov, $cambios, 'intento', $this->usuario->id);
                $this->fail('Debió lanzar ValidationException para ' . json_encode($cambios));
            } catch (ValidationException $e) {
                $this->assertArrayHasKey(array_key_first($cambios), $e->errors());
            }
        }
        $this->assertSame($this->taller->id, $r->fresh()->tanque_id);
        $this->assertSame('relleno', $r->fresh()->tipo);
    }

    public function test_editar_rechaza_litros_no_positivos_o_fecha_vacia(): void
    {
        $r = $this->rellenar($this->taller, '2026-01-01 08:00', 100, 2500);

        foreach ([['litros' => 0], ['litros' => -3], ['fecha_hora' => ''], ['importe' => -1], []] as $cambios) {
            try {
                $this->libro()->editar($r, $cambios, 'intento', $this->usuario->id);
                $this->fail('Debió lanzar ValidationException para ' . json_encode($cambios));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertEquals(100, $r->fresh()->litros);
    }

    // --- Bitácora ---

    public function test_cancelar_y_editar_quedan_en_activity_log_con_motivo(): void
    {
        $r = $this->rellenar($this->taller, '2026-01-01 08:00', 100, 2500);
        $r2 = $this->rellenar($this->taller, '2026-01-02 08:00', 100, 2600);

        $this->libro()->editar($r, ['litros' => 120, 'importe' => 3000], 'litros mal capturados', $this->usuario->id);
        $this->libro()->cancelar($r2, 'factura duplicada', $this->usuario->id);

        $edicion = ActivityLog::where('action', 'update')->where('model', 'CombustibleMovimiento')->where('model_id', $r->id)->first();
        $this->assertNotNull($edicion);
        $this->assertEquals(100, $edicion->old_values['litros']);
        $this->assertEquals(2500, $edicion->old_values['importe']);
        $this->assertEquals(120, $edicion->new_values['litros']);
        $this->assertEquals(3000, $edicion->new_values['importe']);
        $this->assertSame('litros mal capturados', $edicion->new_values['motivo']);

        $cancelacion = ActivityLog::where('action', 'cancel')->where('model', 'CombustibleMovimiento')->where('model_id', $r2->id)->first();
        $this->assertNotNull($cancelacion);
        $this->assertSame('vigente', $cancelacion->old_values['estado']);
        $this->assertSame('cancelado', $cancelacion->new_values['estado']);
        $this->assertSame('factura duplicada', $cancelacion->new_values['motivo']);
        $this->assertSame($this->usuario->id, $cancelacion->new_values['usuario_id']);
    }

    // --- combustible:verificar-tanques ---

    public function test_verificar_tanques_reporta_y_corrige_diferencias(): void
    {
        $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 24000);
        $this->despachar($this->taller, '2026-01-02 08:00', 100);
        $this->assertEquals(900, $this->taller->fresh()->existencia_litros);

        DB::table('combustible_tanques')->where('id', $this->taller->id)->update(['existencia_litros' => 777]);

        $this->artisan('combustible:verificar-tanques')
            ->expectsOutputToContain('Tanque del taller')
            ->assertExitCode(1);
        $this->assertEquals(777, $this->taller->fresh()->existencia_litros, 'Sin --corregir no se guarda nada');

        $this->artisan('combustible:verificar-tanques', ['--corregir' => true])
            ->expectsOutputToContain('Tanque del taller')
            ->assertExitCode(0);
        $this->assertEquals(900, $this->taller->fresh()->existencia_litros);

        $this->artisan('combustible:verificar-tanques')->assertExitCode(0);
    }

    public function test_verificar_corregir_con_tanda_chica_da_lo_mismo(): void
    {
        CosteoCombustible::$tanda = 2;
        $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 24000);
        $this->despachar($this->taller, '2026-01-02 08:00', 100);
        $conLote = [];
        foreach (['2026-01-03', '2026-01-04', '2026-01-05'] as $dia) {
            $conLote[] = $this->despachar($this->taller, "{$dia} 08:00", 10, [
                'fixed_asset_id' => $this->tractor->id, 'lote_id' => $this->lote->id,
            ]);
        }
        $this->assertEquals(870, $this->taller->fresh()->existencia_litros);
        $lineas = CosteoAgricola::where('tipo_fuente', 'combustible')->orderBy('id')->pluck('id')->all();
        $this->assertCount(3, $lineas);

        DB::table('combustible_tanques')->where('id', $this->taller->id)->update(['existencia_litros' => 777]);

        $this->artisan('combustible:verificar-tanques')
            ->expectsOutputToContain('Tanque del taller')
            ->assertExitCode(1);
        $this->assertEquals(777, $this->taller->fresh()->existencia_litros, 'Sin --corregir no se guarda nada');

        $this->artisan('combustible:verificar-tanques', ['--corregir' => true])
            ->expectsOutputToContain('Tanque del taller')
            ->assertExitCode(0);
        $this->assertEquals(870, $this->taller->fresh()->existencia_litros);
        // Las líneas de costeo siguen siendo las mismas (nada cambió en los despachos).
        $this->assertSame($lineas, CosteoAgricola::where('tipo_fuente', 'combustible')->orderBy('id')->pluck('id')->all());
        foreach ($conLote as $d) {
            $this->assertEquals(240.00, CosteoAgricola::where('tipo_fuente', 'combustible')->where('fuente_id', $d->id)->sole()->costo_total);
        }

        $this->artisan('combustible:verificar-tanques')->assertExitCode(0);
    }

    public function test_verificar_tanques_detecta_un_movimiento_con_costo_desfasado_y_lo_corrige(): void
    {
        $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 24000);
        [$sal, $ent] = $this->traspasar($this->taller, $this->movil, '2026-01-02 08:00', 300);
        $d = $this->despachar($this->movil, '2026-01-03 08:00', 100);

        DB::table('combustible_movimientos')->where('id', $d->id)->update(['costo_unitario' => 99, 'importe' => 9900]);
        DB::table('combustible_movimientos')->where('id', $ent->id)->update(['valor_despues' => 1]);

        $this->artisan('combustible:verificar-tanques')
            ->expectsOutputToContain('Tanque móvil')
            ->assertExitCode(1);
        $this->assertEquals(99, $d->fresh()->costo_unitario);
        $this->assertEquals(1, $ent->fresh()->valor_despues);

        $this->artisan('combustible:verificar-tanques', ['--corregir' => true])->assertExitCode(0);
        $this->assertEquals(24.0, $d->fresh()->costo_unitario);
        $this->assertEquals(2400.0, $d->fresh()->importe);
        $this->assertEquals(7200.0, $ent->fresh()->valor_despues);
        $this->artisan('combustible:verificar-tanques')->assertExitCode(0);
    }

    public function test_verificar_tanques_no_marca_diferencias_en_un_libro_coherente(): void
    {
        $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 24000);
        $this->traspasar($this->taller, $this->movil, '2026-01-02 08:00', 300);
        $this->despachar($this->movil, '2026-01-03 08:00', 100);
        $this->despachar($this->taller, '2026-01-04 08:00', 50);

        $this->artisan('combustible:verificar-tanques')->assertExitCode(0);
    }

    // --- Ronda de corrección 1: tanque destino con modelo obsoleto, y cambios que no cambian nada ---

    /** El libro está coherente: reproducirlo desde el principio no cambia nada. */
    private function assertLibroCoherente(): void
    {
        $this->assertSame([], app(VerificadorTanques::class)->verificar(false));
    }

    public function test_editar_la_fecha_de_un_traspaso_hacia_adelante_deja_bien_la_existencia_del_destino(): void
    {
        $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 25000);
        $this->rellenar($this->movil, '2026-01-01 09:00', 500, 10000);
        [$sal] = $this->traspasar($this->taller, $this->movil, '2026-01-02 08:00', 300);
        $d = $this->despachar($this->movil, '2026-01-03 08:00', 100);

        $this->libro()->editar($sal, ['fecha_hora' => '2026-01-04 08:00'], 'fecha mal capturada', $this->usuario->id);

        $this->movil->refresh();
        $this->assertEquals(700, $this->movil->existencia_litros);
        $this->assertEquals(15500.0, $this->movil->valor_total);
        $this->assertEquals(20.0, $d->fresh()->costo_unitario);
        $this->assertEquals(400, $d->fresh()->existencia_despues);
        $this->assertEquals(700, $this->movil->movimientos()->vigentes()->ordenLibro()->get()->last()->existencia_despues);
        $this->assertEquals(700, $this->taller->fresh()->existencia_litros);
        $this->assertLibroCoherente();
    }

    public function test_relleno_atrasado_en_el_taller_deja_coherente_el_libro_del_movil(): void
    {
        $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 24000);
        $this->rellenar($this->movil, '2026-01-01 09:00', 500, 10000);
        $this->traspasar($this->taller, $this->movil, '2026-01-04 08:00', 300);
        $this->despachar($this->movil, '2026-01-05 08:00', 100);
        $this->despachar($this->movil, '2026-01-03 08:00', 50);

        $this->rellenar($this->taller, '2026-01-02 08:00', 1000, 26000);

        $this->assertEquals(650, $this->movil->fresh()->existencia_litros);
        $this->assertLibroCoherente();
    }

    public function test_verificar_corregir_arregla_un_destino_con_valores_obsoletos_y_un_segundo_verificar_sale_limpio(): void
    {
        $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 25000);
        $this->rellenar($this->movil, '2026-01-01 09:00', 500, 10000);
        [$sal] = $this->traspasar($this->taller, $this->movil, '2026-01-04 08:00', 300);
        $d = $this->despachar($this->movil, '2026-01-03 08:00', 100);
        $this->assertEquals(700, $this->movil->fresh()->existencia_litros);

        // El despacho trae un saldo guardado equivocado: el arrastre del traspaso del taller
        // sale mal en la primera pasada y solo la reproducción completa del móvil lo arregla.
        DB::table('combustible_movimientos')->where('id', $d->id)->update(['existencia_despues' => 900]);

        $this->artisan('combustible:verificar-tanques', ['--corregir' => true])->assertExitCode(0);

        $this->assertEquals(700, $this->movil->fresh()->existencia_litros);
        $this->assertEquals(400, $d->fresh()->existencia_despues);
        $this->artisan('combustible:verificar-tanques')->assertExitCode(0);
    }

    public function test_reenviar_valores_sin_cambio_no_reproduce_ni_valida_estricto_ni_deja_bitacora(): void
    {
        $d3 = $this->tanqueNegativoPorDispensadorAtrasado(); // d3 en -30; la editada estricta daría 422

        $ids = $this->libro()->editar($d3, [
            'fecha_hora' => '2026-01-03 08:00:00', 'litros' => '80.000', 'es_todos' => false, 'actividad' => null,
        ], 'reenvío', $this->usuario->id);

        $this->assertSame([], $ids);
        $this->assertSame(0, ActivityLog::where('action', 'update')->where('model', 'CombustibleMovimiento')->count());
        $this->assertEquals(-30, $d3->fresh()->existencia_despues);

        // Mezcla: solo lo que cambia se aplica, se registra y cuenta para reproducir.
        $ids = $this->libro()->editar($d3, ['litros' => 80, 'fecha_hora' => '2026-01-03 08:00', 'actividad' => 'Riego'], 'completar', $this->usuario->id);

        $this->assertSame([$d3->id], $ids);
        $log = ActivityLog::where('action', 'update')->where('model_id', $d3->id)->first();
        $this->assertSame(['actividad'], array_keys($log->old_values));
        $this->assertSame('Riego', $log->new_values['actividad']);
        $this->assertArrayNotHasKey('litros', $log->new_values);
        $this->assertSame('Riego', $d3->fresh()->actividad);
        $this->assertEquals(-30, $this->taller->fresh()->existencia_litros);
    }
}
