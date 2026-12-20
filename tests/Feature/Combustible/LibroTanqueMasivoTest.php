<?php

namespace Tests\Feature\Combustible;

use App\Models\Combustible\CombustibleMovimiento;
use App\Models\CosteoAgricola;
use App\Services\Combustible\CosteoCombustible;
use App\Services\Combustible\LibroTanque;
use App\Services\Combustible\VerificadorTanques;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreatesCombustibleFixtures;
use Tests\TestCase;

/** Alta masiva de movimientos (plan 4, tarea 2). */
class LibroTanqueMasivoTest extends TestCase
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

    private function masivo(array $filas): array
    {
        return app(LibroTanque::class)->registrarMasivo($filas, $this->usuario->id);
    }

    /** @return list<array<string, mixed>> */
    private function filasDelDia(): array
    {
        return [
            ['tipo' => 'relleno', 'tanque_id' => $this->taller->id, 'fecha_hora' => '2026-03-01 08:00:00',
                'litros' => 1000, 'importe' => 25000, 'legacy_id' => 'R1'],
            ['tipo' => 'despacho', 'tanque_id' => $this->taller->id, 'fecha_hora' => '2026-03-01 09:00:00',
                'litros' => 100, 'legacy_id' => 'D1'],
            ['tipo' => 'traspaso', 'tanque_id' => $this->taller->id, 'tanque_destino_id' => $this->movil->id,
                'fecha_hora' => '2026-03-01 10:00:00', 'litros' => 200, 'legacy_id' => 'T1'],
            ['tipo' => 'despacho', 'tanque_id' => $this->movil->id, 'fecha_hora' => '2026-03-01 11:00:00',
                'litros' => 50, 'legacy_id' => 'D2'],
            ['tipo' => 'relleno', 'tanque_id' => $this->taller->id, 'fecha_hora' => '2026-03-01 12:00:00',
                'litros' => 500, 'importe' => 14000, 'legacy_id' => 'R2'],
        ];
    }

    private function porLegacy(string $legacyId): CombustibleMovimiento
    {
        return CombustibleMovimiento::where('legacy_id', $legacyId)->sole();
    }

    private function afirmarCifrasDelDia(): void
    {
        $this->assertEquals(2500.00, $this->porLegacy('D1')->importe);
        $this->assertEquals(5000.00, $this->porLegacy('T1')->importe);
        $this->assertEquals(1250.00, $this->porLegacy('D2')->importe);
        $this->taller->refresh();
        $this->assertEquals(26.25, $this->taller->costo_promedio);
        $this->assertEquals(1200, $this->taller->existencia_litros);
        $this->assertEquals(31500.0, $this->taller->valor_total);
        $this->movil->refresh();
        $this->assertEquals(150, $this->movil->existencia_litros);
        $this->assertEquals(3750.0, $this->movil->valor_total);
        $this->assertSame([], app(VerificadorTanques::class)->verificar(false));
    }

    public function test_masivo_deja_el_mismo_libro_que_registrar_uno_por_uno(): void
    {
        $r = $this->masivo($this->filasDelDia());

        $this->assertSame(5, $r['creados']);
        $this->assertEqualsCanonicalizing(
            [$this->porLegacy('D1')->id, $this->porLegacy('D2')->id],
            $r['despacho_ids'],
        );
        $this->assertSame(6, CombustibleMovimiento::count(), 'El traspaso crea dos renglones');
        $this->assertSame(CombustibleMovimiento::ORIGEN_IMPORTACION, $this->porLegacy('R1')->origen);
        $this->afirmarCifrasDelDia();
    }

    public function test_el_orden_de_las_filas_no_importa(): void
    {
        $filas = $this->filasDelDia();
        $barajadas = [$filas[4], $filas[3], $filas[1], $filas[2], $filas[0]];

        $this->masivo($barajadas);

        $this->afirmarCifrasDelDia();
    }

    public function test_masivo_permite_existencia_negativa_y_se_corrige_al_llegar_la_factura(): void
    {
        $this->masivo([
            ['tipo' => 'despacho', 'tanque_id' => $this->taller->id, 'fecha_hora' => '2026-03-01 09:00:00', 'litros' => 100],
        ]);
        $d = CombustibleMovimiento::where('tipo', 'despacho')->sole();
        $this->assertEquals(-100, $d->existencia_despues);
        $this->assertEquals(0, $d->costo_unitario);
        $this->assertEquals(0, $d->importe);
        $this->assertEquals(-100, $this->taller->fresh()->existencia_litros);

        $this->masivo([
            ['tipo' => 'relleno', 'tanque_id' => $this->taller->id, 'fecha_hora' => '2026-03-01 08:00:00',
                'litros' => 1000, 'importe' => 25000, 'factura_folio' => 'F-1'],
        ]);

        $d->refresh();
        $this->assertEquals(2500.00, $d->importe);
        $this->assertEquals(900, $d->existencia_despues);
        $this->assertEquals(900, $this->taller->fresh()->existencia_litros);
        $this->assertSame('F-1', CombustibleMovimiento::where('tipo', 'relleno')->sole()->factura_folio);
    }

    public function test_masivo_crea_el_par_del_traspaso_con_legacy_id_en_cada_lado(): void
    {
        $r = $this->masivo([
            ['tipo' => 'relleno', 'tanque_id' => $this->taller->id, 'fecha_hora' => '2026-03-01 08:00:00',
                'litros' => 1000, 'importe' => 25000],
            ['tipo' => 'traspaso', 'tanque_id' => $this->taller->id, 'tanque_destino_id' => $this->movil->id,
                'fecha_hora' => '2026-03-01 10:00:00', 'litros' => 200, 'legacy_id' => 'S-10',
                'legacy_id_entrada' => 'E-20', 'id_externo' => 'EXT-1', 'origen' => CombustibleMovimiento::ORIGEN_DISPENSADOR],
        ]);

        $this->assertSame(2, $r['creados']);
        $this->assertSame([], $r['despacho_ids']);
        $salida = $this->porLegacy('S-10');
        $entrada = $this->porLegacy('E-20');
        $this->assertSame(CombustibleMovimiento::TIPO_TRASPASO_SALIDA, $salida->tipo);
        $this->assertSame(CombustibleMovimiento::TIPO_TRASPASO_ENTRADA, $entrada->tipo);
        $this->assertSame($this->taller->id, $salida->tanque_id);
        $this->assertSame($this->movil->id, $entrada->tanque_id);
        $this->assertSame($entrada->id, $salida->traspaso_par_id);
        $this->assertSame($salida->id, $entrada->traspaso_par_id);
        $this->assertSame($this->movil->id, $salida->tanque_contraparte_id);
        $this->assertSame($this->taller->id, $entrada->tanque_contraparte_id);
        $this->assertSame('EXT-1', $salida->id_externo);
        $this->assertNull($entrada->id_externo);
        $this->assertSame(CombustibleMovimiento::ORIGEN_DISPENSADOR, $entrada->origen);
        $this->assertEquals(5000.00, $entrada->importe);
    }

    public function test_masivo_costea_los_despachos_con_lote_en_tandas(): void
    {
        CosteoCombustible::$tanda = 2;
        $filas = [['tipo' => 'relleno', 'tanque_id' => $this->taller->id, 'fecha_hora' => '2026-03-01 08:00:00',
            'litros' => 1000, 'importe' => 25000]];
        for ($i = 1; $i <= 5; $i++) {
            $filas[] = ['tipo' => 'despacho', 'tanque_id' => $this->taller->id, 'fecha_hora' => "2026-03-01 1{$i}:00:00",
                'litros' => 40, 'fixed_asset_id' => $this->tractor->id, 'lote_id' => $this->lote->id];
        }

        $r = $this->masivo($filas);

        $this->assertCount(5, $r['despacho_ids']);
        $lineas = CosteoAgricola::where('tipo_fuente', 'combustible')->get();
        $this->assertCount(5, $lineas);
        $this->assertEqualsCanonicalizing($r['despacho_ids'], $lineas->pluck('fuente_id')->all());
        foreach ($lineas as $linea) {
            $this->assertEquals(25.0, $linea->costo_unitario);
            $this->assertEquals(1000.00, $linea->costo_total);
            $this->assertSame($this->temporada->id, $linea->temporada_id);
        }
    }

    public function test_masivo_deja_por_revisar_sin_costear(): void
    {
        $this->masivo([
            ['tipo' => 'relleno', 'tanque_id' => $this->taller->id, 'fecha_hora' => '2026-03-01 08:00:00',
                'litros' => 1000, 'importe' => 25000],
            ['tipo' => 'despacho', 'tanque_id' => $this->taller->id, 'fecha_hora' => '2026-03-01 09:00:00',
                'litros' => 100, 'fixed_asset_id' => $this->tractor->id, 'lote_externo' => 'LOTE VIEJO',
                'motivo_revision' => CombustibleMovimiento::MOTIVO_LOTE_SIN_LIGAR],
        ]);

        $d = CombustibleMovimiento::where('tipo', 'despacho')->sole();
        $this->assertSame(CombustibleMovimiento::ESTADO_POR_REVISAR, $d->estado);
        $this->assertSame(CombustibleMovimiento::MOTIVO_LOTE_SIN_LIGAR, $d->motivo_revision);
        $this->assertSame('LOTE VIEJO', $d->lote_externo);
        $this->assertEquals(900, $this->taller->fresh()->existencia_litros);
        $this->assertSame(0, CosteoAgricola::where('tipo_fuente', 'combustible')->count());
    }

    public function test_masivo_es_atomico(): void
    {
        try {
            $this->masivo([
                ['tipo' => 'relleno', 'tanque_id' => $this->taller->id, 'fecha_hora' => '2026-03-01 08:00:00',
                    'litros' => 1000, 'importe' => 25000],
                ['tipo' => 'despacho', 'tanque_id' => $this->taller->id, 'fecha_hora' => '2026-03-01 09:00:00', 'litros' => 0],
            ]);
            $this->fail('Debió lanzar ValidationException');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Fila 2', implode(' ', $e->validator->errors()->all()));
        }
        $this->assertSame(0, CombustibleMovimiento::count());

        $this->rellenar($this->taller, '2026-02-01 08:00', 10, 250);
        CombustibleMovimiento::query()->update(['legacy_id' => 'L-1']);

        try {
            $this->masivo([
                ['tipo' => 'relleno', 'tanque_id' => $this->taller->id, 'fecha_hora' => '2026-03-01 08:00:00',
                    'litros' => 1000, 'importe' => 25000, 'legacy_id' => 'L-2'],
                ['tipo' => 'despacho', 'tanque_id' => $this->taller->id, 'fecha_hora' => '2026-03-01 09:00:00',
                    'litros' => 100, 'legacy_id' => 'L-1'],
            ]);
            $this->fail('Debió lanzar ValidationException');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Fila 2', implode(' ', $e->validator->errors()->all()));
        }
        $this->assertSame(1, CombustibleMovimiento::count());
        $this->assertEquals(10, $this->taller->fresh()->existencia_litros);
    }
}
