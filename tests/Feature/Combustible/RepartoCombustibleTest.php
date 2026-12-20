<?php

namespace Tests\Feature\Combustible;

use App\Models\Combustible\CombustibleMaquina;
use App\Models\Combustible\CombustibleMovimiento;
use App\Models\Combustible\CombustibleReparto;
use App\Models\Combustible\CombustibleTanque;
use App\Models\CosteoAgricola;
use App\Models\FixedAsset;
use App\Models\Lote;
use App\Services\Combustible\RepartoCombustible;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreatesCombustibleFixtures;
use Tests\TestCase;

class RepartoCombustibleTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCombustibleFixtures;

    private Lote $loteB;

    private Lote $loteC;

    private FixedAsset $camion;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-03-10 12:00');
        $this->setUpCombustibleFixtures();

        // Lote A (el de los fixtures): sembrada 30.
        DB::table('temporada_lote')->where('lote_id', $this->lote->id)->update(['superficie_sembrada' => 30]);
        // Lote B: sembrada vacía, superficie del lote 10.
        $this->loteB = $this->crearLote('Lote B', 10);
        // Lote C: sin ninguna superficie.
        $this->loteC = $this->crearLote('Lote C', null);

        $this->camion = $this->crearActivoCombustible('SF-AF-900010', 'Camión Kenworth', $this->subcategoriaTractor);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function crearLote(string $nombre, ?float $superficie): Lote
    {
        $lote = Lote::create([
            'productor_id' => $this->lote->productor_id, 'zona_cultivo_id' => $this->lote->zona_cultivo_id,
            'nombre' => $nombre, 'superficie' => $superficie, 'is_active' => true,
        ]);
        $this->sembrarLoteEnTemporada($lote, $this->temporada);

        return $lote;
    }

    private function servicio(): RepartoCombustible
    {
        return app(RepartoCombustible::class);
    }

    private function directo(CombustibleTanque $tanque, Lote $lote, string $fecha = '2026-02-05 08:00', float $litros = 10): void
    {
        $this->despachar($tanque, $fecha, $litros, ['fixed_asset_id' => $this->tractor->id, 'lote_id' => $lote->id]);
    }

    /** Escenario de febrero: relleno, directos a A, B y C y el camión sin lote de 16 L ($400.00). */
    private function escenarioFebrero(): void
    {
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        $this->directo($this->taller, $this->lote);
        $this->directo($this->taller, $this->loteB);
        $this->directo($this->taller, $this->loteC);
        $this->despachar($this->taller, '2026-02-10 09:00', 16, ['fixed_asset_id' => $this->camion->id]);
    }

    private function lineasReparto()
    {
        return CosteoAgricola::where('tipo_fuente', 'combustible_reparto');
    }

    private function errorDeMes(callable $fn): string
    {
        try {
            $fn();
        } catch (ValidationException $e) {
            $this->assertSame(422, $e->status);

            return $e->errors()['mes'][0];
        }
        $this->fail('Se esperaba un 422 con la clave mes.');
    }

    public function test_reparte_por_superficie_sembrada_y_cae_a_la_del_lote(): void
    {
        $this->escenarioFebrero();

        $propuesta = $this->servicio()->propuesta($this->taller, '2026-02');
        $this->assertEquals(16.0, $propuesta['litros']);
        $this->assertEquals(400.0, $propuesta['importe']);
        $this->assertSame(1, $propuesta['despachos']);
        $this->assertSame([
            ['lote_id' => $this->loteC->id, 'temporada_id' => $this->temporada->id, 'motivo' => 'sin_superficie'],
        ], $propuesta['excluidos']);

        $r = $this->servicio()->repartir($this->taller, '2026-02', $this->usuario->id);

        $this->assertSame('2026-02-01', $r->mes);
        $this->assertEquals(16.0, $r->litros);
        $this->assertEquals(400.0, $r->importe);
        $this->assertSame(1, $r->despachos);
        $this->assertSame($this->usuario->id, $r->repartido_por);
        $this->assertNotNull($r->repartido_at);

        $lotes = $r->lotes()->orderBy('lote_id')->get();
        $this->assertCount(2, $lotes);
        $this->assertSame($this->lote->id, $lotes[0]->lote_id);
        $this->assertSame('sembrada', $lotes[0]->fuente_superficie);
        $this->assertEquals(30, $lotes[0]->superficie);
        $this->assertSame('12.000', $lotes[0]->litros);
        $this->assertSame('300.00', $lotes[0]->importe);
        $this->assertSame($this->loteB->id, $lotes[1]->lote_id);
        $this->assertSame('lote', $lotes[1]->fuente_superficie);
        $this->assertEquals(10, $lotes[1]->superficie);
        $this->assertSame('4.000', $lotes[1]->litros);
        $this->assertSame('100.00', $lotes[1]->importe);

        $lineas = $this->lineasReparto()->orderBy('lote_id')->get();
        $this->assertCount(2, $lineas);
        $this->assertEquals(400.00, $lineas->sum('costo_total'));
        $a = $lineas[0];
        $this->assertSame($this->lote->id, $a->lote_id);
        $this->assertSame($this->temporada->id, $a->temporada_id);
        $this->assertNull($a->etapa_id);
        $this->assertNull($a->product_id);
        $this->assertNull($a->unit_id);
        $this->assertSame($r->id, $a->fuente_id);
        $this->assertSame('combustible', $a->categoria);
        $this->assertEquals(12, $a->cantidad);
        $this->assertEquals(25.0, $a->costo_unitario);
        $this->assertEquals(300.00, $a->costo_total);
        $this->assertSame('2026-02-28', $a->fecha->toDateString());
        $this->assertSame($this->usuario->id, $a->user_id);
        $this->assertSame('Combustible repartido 2026-02 — Tanque del taller (1 despachos)', $a->descripcion);

        $camion = CombustibleMovimiento::where('fixed_asset_id', $this->camion->id)->sole();
        $this->assertSame($r->id, $camion->reparto_id);
        // Los directos no entran al reparto.
        $this->assertSame(1, CombustibleMovimiento::where('reparto_id', $r->id)->count());
    }

    public function test_todos_los_lotes_del_movil_tambien_se_reparte(): void
    {
        // Misma locación escrita distinto: cuenta como el mismo grupo.
        $this->movil->update(['locacion' => '  los mochis ']);
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        $this->rellenar($this->movil, '2026-02-01 08:00', 100, 3000);
        $this->directo($this->taller, $this->lote);           // A, desde el taller
        $this->directo($this->movil, $this->loteB);           // B, desde el móvil
        $this->despachar($this->movil, '2026-02-12 09:00', 8, ['fixed_asset_id' => $this->tractor->id, 'es_todos' => true]);

        $p = $this->servicio()->propuesta($this->movil, '2026-02');
        $this->assertSame(1, $p['despachos']);
        $this->assertEquals(240.0, $p['importe']);

        $r = $this->servicio()->repartir($this->movil, '2026-02', $this->usuario->id);
        $lotes = $r->lotes()->orderBy('lote_id')->get();
        $this->assertSame([$this->lote->id, $this->loteB->id], $lotes->pluck('lote_id')->all());
        $this->assertSame(['180.00', '60.00'], $lotes->pluck('importe')->all());
        $this->assertSame(['6.000', '2.000'], $lotes->pluck('litros')->all());

        // El taller no tiene nada por repartir en febrero.
        $this->assertSame(0, $this->servicio()->propuesta($this->taller, '2026-02')['despachos']);
    }

    public function test_un_lote_de_otra_locacion_no_recibe(): void
    {
        $activo = $this->crearActivoCombustible('SF-AF-900020', 'Tanque Culiacán', $this->subcategoriaTanque);
        $culiacan = CombustibleTanque::create([
            'enterprise_id' => $this->empresa->id, 'fixed_asset_id' => $activo->id,
            'nombre' => 'Tanque Culiacán', 'tipo_combustible' => CombustibleTanque::TIPO_DIESEL,
            'capacidad_litros' => 5000, 'locacion' => 'Culiacán',
        ]);
        $loteD = $this->crearLote('Lote D', 50);

        $this->escenarioFebrero();
        $this->rellenar($culiacan, '2026-02-01 08:00', 500, 12500);
        $this->directo($culiacan, $loteD);

        $p = $this->servicio()->propuesta($this->taller, '2026-02');
        $this->assertNotContains($loteD->id, array_column($p['lotes'], 'lote_id'));
        $this->assertNotContains($loteD->id, array_column($p['excluidos'], 'lote_id'));
        $this->assertSame([$this->lote->id, $this->loteB->id], array_column($p['lotes'], 'lote_id'));
    }

    public function test_maquina_que_no_va_a_lotes_no_se_reparte(): void
    {
        $this->escenarioFebrero();
        $pipa = $this->crearActivoCombustible('SF-AF-900030', 'Pipa de agua', $this->subcategoriaTractor);
        CombustibleMaquina::create(['enterprise_id' => $this->empresa->id, 'fixed_asset_id' => $pipa->id, 'va_a_lotes' => false]);
        $this->despachar($this->taller, '2026-02-11 09:00', 20, ['fixed_asset_id' => $pipa->id]);

        $p = $this->servicio()->propuesta($this->taller, '2026-02');
        $this->assertSame(1, $p['despachos']);
        $this->assertEquals(16.0, $p['litros']);
        $this->assertEquals(400.0, $p['importe']);
    }

    public function test_mes_invalido_da_422(): void
    {
        foreach (['2026-13', '2019-12', '26-02', 'febrero', '2026-2'] as $mes) {
            $this->assertSame('Mes inválido.', $this->errorDeMes(
                fn () => $this->servicio()->repartir($this->taller, $mes, $this->usuario->id)
            ), $mes);
        }
    }

    public function test_mes_en_curso_da_422(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $this->directo($this->taller, $this->lote, '2026-03-02 08:00');
        $this->despachar($this->taller, '2026-03-03 09:00', 16, ['fixed_asset_id' => $this->camion->id]);

        foreach (['2026-03', '2026-04'] as $mes) {
            $this->assertSame('Solo se reparten meses terminados.', $this->errorDeMes(
                fn () => $this->servicio()->repartir($this->taller, $mes, $this->usuario->id)
            ));
        }
        $this->assertSame(0, CombustibleReparto::count());
    }

    public function test_sin_nada_por_repartir_da_422(): void
    {
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        $this->directo($this->taller, $this->lote);

        $this->assertSame('No hay combustible por repartir de Tanque del taller en 2026-02.', $this->errorDeMes(
            fn () => $this->servicio()->repartir($this->taller, '2026-02', $this->usuario->id)
        ));
        $this->assertSame(0, CombustibleReparto::count());
    }

    public function test_sin_lotes_con_superficie_da_422_y_no_escribe(): void
    {
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        $this->directo($this->taller, $this->loteC);
        $this->despachar($this->taller, '2026-02-10 09:00', 16, ['fixed_asset_id' => $this->camion->id]);

        $this->assertSame(
            'Ningún lote con superficie recibió diésel directo en Los Mochis ese mes; no hay a quién repartir.',
            $this->errorDeMes(fn () => $this->servicio()->repartir($this->taller, '2026-02', $this->usuario->id))
        );
        $this->assertSame(0, CombustibleReparto::count());
        $this->assertSame(0, DB::table('combustible_reparto_lotes')->count());
        $this->assertSame(0, $this->lineasReparto()->withTrashed()->count());
        $this->assertSame(0, CombustibleMovimiento::whereNotNull('reparto_id')->count());
    }

    public function test_repartir_dos_veces_deja_un_reparto_y_una_linea_por_lote(): void
    {
        $this->escenarioFebrero();

        $r1 = $this->servicio()->repartir($this->taller, '2026-02', $this->usuario->id);
        $r2 = $this->servicio()->repartir($this->taller, '2026-02', $this->usuario->id);

        $this->assertSame($r1->id, $r2->id);
        $this->assertSame(1, CombustibleReparto::count());
        $this->assertSame(2, DB::table('combustible_reparto_lotes')->count());
        $this->assertSame(2, $this->lineasReparto()->count());
        $this->assertEquals(400.00, $this->lineasReparto()->sum('costo_total'));
        $this->assertEqualsCanonicalizing(
            [$this->lote->id, $this->loteB->id],
            $this->lineasReparto()->pluck('lote_id')->all()
        );
    }

    public function test_temporada_cerrada_tambien_recibe(): void
    {
        $this->escenarioFebrero();
        $this->temporada->update(['estado' => 'cerrada']);

        $r = $this->servicio()->repartir($this->taller, '2026-02', $this->usuario->id);

        $this->assertSame(2, $this->lineasReparto()->where('temporada_id', $this->temporada->id)->count());
        $this->assertEquals(400.00, $r->importe);
    }

    public function test_litros_con_importe_cero_si_llevan_linea(): void
    {
        // Tanque a costo 0: el camión de 16 L vale $0.00, pero sus litros sí se reparten.
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 0);
        $this->directo($this->taller, $this->lote);
        $this->directo($this->taller, $this->loteB);
        $this->despachar($this->taller, '2026-02-10 09:00', 16, ['fixed_asset_id' => $this->camion->id]);

        $r = $this->servicio()->repartir($this->taller, '2026-02', $this->usuario->id);

        $this->assertEquals(16.0, $r->litros);
        $this->assertEquals(0.0, $r->importe);
        $lineas = $this->lineasReparto()->where('fuente_id', $r->id)->orderBy('lote_id')->get();
        $this->assertCount(2, $lineas);
        $this->assertSame([$this->lote->id, $this->loteB->id], $lineas->pluck('lote_id')->all());
        $this->assertSame(['0.00', '0.00'], $lineas->map(fn ($l) => number_format((float) $l->costo_total, 2, '.', ''))->all());
        $this->assertEquals([12.0, 4.0], $lineas->map(fn ($l) => (float) $l->cantidad)->all());
    }

    public function test_desactualizado_cuando_cambian_los_lotes(): void
    {
        $this->escenarioFebrero();
        $r = $this->servicio()->repartir($this->taller, '2026-02', $this->usuario->id);
        $this->assertFalse($this->servicio()->desactualizado($r));

        $this->loteC->update(['superficie' => 20]);
        $this->directo($this->taller, $this->loteC, '2026-02-20 08:00', 5);
        $this->assertTrue($this->servicio()->desactualizado($r));

        $r = $this->servicio()->repartir($this->taller, '2026-02', $this->usuario->id);
        $this->assertFalse($this->servicio()->desactualizado($r));

        $lotes = $r->lotes()->orderBy('lote_id')->get();
        $this->assertSame([$this->lote->id, $this->loteB->id, $this->loteC->id], $lotes->pluck('lote_id')->all());
        // 40,000 centavos por 30/10/20: 20,000, 6,666.67 y 13,333.33 → el centavo que sobra va a B.
        $this->assertSame(['200.00', '66.67', '133.33'], $lotes->pluck('importe')->all());
        $this->assertSame(['8.000', '2.667', '5.333'], $lotes->pluck('litros')->all());
        $this->assertSame(3, $this->lineasReparto()->count());
        $this->assertEquals(400.00, $this->lineasReparto()->sum('costo_total'));
    }
}
