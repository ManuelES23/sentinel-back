<?php

namespace Tests\Feature\Combustible;

use App\Models\ActivityLog;
use App\Models\Combustible\CombustibleMovimiento;
use App\Models\Combustible\CombustibleReparto;
use App\Models\CosteoAgricola;
use App\Models\FixedAsset;
use App\Models\Lote;
use App\Models\User;
use App\Services\Combustible\CandadoTanques;
use App\Services\Combustible\CosteoCombustible;
use App\Services\Combustible\LibroTanque;
use App\Services\Combustible\RepartoCombustible;
use App\Services\Combustible\ResolutorDispensador;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesCombustibleFixtures;
use Tests\Concerns\OtorgaPermisos;
use Tests\TestCase;

/**
 * Combustible plan 3, tarea 3: el reparto sigue a la cadena de costo. Cada vez que se rehace el
 * costeo de unos despachos, se re-aplican los repartos que los tenían y los de su tanque y mes.
 *
 * Escenario base: relleno del taller 2026-01-02 1,000 L / $25,000 ($25/L); directos 2026-01-11 de
 * 100 L al lote A (sembrada 30) y al lote B (sembrada 10); camión sin lote 2026-01-10 100 L ($2,500).
 * Repartir enero → A 1,875.00 y B 625.00.
 */
class RepartoCadenaTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCombustibleFixtures;
    use OtorgaPermisos;

    private const BASE = '/api/splendidfarms/operacion-agricola/maquinaria/combustible';

    private Lote $loteB;

    private FixedAsset $camion;

    private CombustibleMovimiento $despachoCamion;

    private CombustibleReparto $enero;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-03-10 12:00');
        $this->setUpCombustibleFixtures();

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
        CosteoCombustible::$tanda = 5000;
        parent::tearDown();
    }

    private function servicio(): RepartoCombustible
    {
        return app(RepartoCombustible::class);
    }

    private function directo(Lote $lote, string $fecha, float $litros = 100): CombustibleMovimiento
    {
        return $this->despachar($this->taller, $fecha, $litros, ['fixed_asset_id' => $this->tractor->id, 'lote_id' => $lote->id]);
    }

    private function sinLote(string $fecha, float $litros): CombustibleMovimiento
    {
        return $this->despachar($this->taller, $fecha, $litros, ['fixed_asset_id' => $this->camion->id]);
    }

    private function escenarioBase(): void
    {
        $this->rellenar($this->taller, '2026-01-02 08:00', 1000, 25000);
        $this->despachoCamion = $this->sinLote('2026-01-10 08:00', 100);
        $this->directo($this->lote, '2026-01-11 08:00');
        $this->directo($this->loteB, '2026-01-11 09:00');

        $this->enero = $this->servicio()->repartir($this->taller, '2026-01', $this->usuario->id);
        $this->assertSame(['A' => 1875.0, 'B' => 625.0], $this->lineasPorLote($this->enero));
    }

    /** Importe de las líneas vigentes del reparto, por lote (A = lote de los fixtures, B = loteB). */
    private function lineasPorLote(CombustibleReparto $r): array
    {
        $nombres = [$this->lote->id => 'A', $this->loteB->id => 'B'];

        return CosteoAgricola::where('tipo_fuente', CosteoAgricola::TIPO_FUENTE_COMBUSTIBLE_REPARTO)
            ->where('fuente_id', $r->id)
            ->orderBy('lote_id')
            ->get()
            ->mapWithKeys(fn ($l) => [$nombres[$l->lote_id] => round((float) $l->costo_total, 2)])
            ->all();
    }

    private function sumaLineas(CombustibleReparto $r): float
    {
        return round((float) CosteoAgricola::where('tipo_fuente', CosteoAgricola::TIPO_FUENTE_COMBUSTIBLE_REPARTO)
            ->where('fuente_id', $r->id)
            ->sum('costo_total'), 2);
    }

    private function lineas(CombustibleReparto $r): int
    {
        return CosteoAgricola::where('tipo_fuente', CosteoAgricola::TIPO_FUENTE_COMBUSTIBLE_REPARTO)
            ->where('fuente_id', $r->id)
            ->count();
    }

    public function test_relleno_atrasado_recostea_el_reparto(): void
    {
        $this->escenarioBase();

        $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 27000);

        $this->assertSame('2600.00', number_format((float) $this->despachoCamion->fresh()->importe, 2, '.', ''));
        $this->assertSame(['A' => 1950.0, 'B' => 650.0], $this->lineasPorLote($this->enero));
        $this->assertSame(2600.0, $this->sumaLineas($this->enero));
        $this->assertSame('2600.00', (string) $this->enero->fresh()->importe);
    }

    public function test_cancelar_el_despacho_repartido_deja_el_reparto_en_cero(): void
    {
        $this->escenarioBase();

        app(LibroTanque::class)->cancelar($this->despachoCamion, 'Capturado por error', $this->usuario->id);

        $r = $this->enero->fresh();
        $this->assertSame('0.000', (string) $r->litros);
        $this->assertSame('0.00', (string) $r->importe);
        $this->assertSame(0, $r->despachos);
        $this->assertSame(0, $this->lineas($r));
        $this->assertNull($this->despachoCamion->fresh()->reparto_id);
    }

    public function test_despacho_nuevo_tardio_entra_al_reparto_existente(): void
    {
        $this->escenarioBase();

        $tardio = $this->sinLote('2026-01-20 08:00', 50);

        $tardio->refresh();
        $this->assertSame($this->enero->id, $tardio->reparto_id);
        $esperado = round((float) $this->despachoCamion->fresh()->importe + (float) $tardio->importe, 2);
        $this->assertSame(3750.0, $esperado);
        $this->assertSame($esperado, $this->sumaLineas($this->enero));
        $this->assertSame(['A' => 2812.5, 'B' => 937.5], $this->lineasPorLote($this->enero));
        $this->assertSame(2, $this->enero->fresh()->despachos);
    }

    public function test_mover_un_despacho_de_mes_reparte_en_los_dos(): void
    {
        $this->escenarioBase();
        $this->directo($this->lote, '2026-02-05 08:00', 10);
        $camionFebrero = $this->sinLote('2026-02-04 08:00', 50);
        $febrero = $this->servicio()->repartir($this->taller, '2026-02', $this->usuario->id);

        app(LibroTanque::class)->editar($this->despachoCamion, ['fecha_hora' => '2026-02-03 08:00'], 'Fecha equivocada', $this->usuario->id);

        $this->assertSame(0, $this->lineas($this->enero));
        $enero = $this->enero->fresh();
        $this->assertSame('0.00', (string) $enero->importe);
        $this->assertSame('0.000', (string) $enero->litros);
        $this->assertSame(0, $enero->despachos);

        // Camión de enero 100 L ($2,500) + camión de febrero 50 L ($1,250), todo a A.
        $this->assertSame(3750.0, $this->sumaLineas($febrero));
        $this->assertSame(['A' => 3750.0], $this->lineasPorLote($febrero));
        $this->assertSame('1250.00', (string) $camionFebrero->fresh()->importe);
        $this->assertSame($febrero->id, $this->despachoCamion->fresh()->reparto_id);

        $this->assertSame(0, CombustibleMovimiento::where('fecha_hora', '<', '2026-02-01 00:00:00')
            ->whereNotNull('reparto_id')->count());
        $this->assertSame(0, CosteoAgricola::where('tipo_fuente', CosteoAgricola::TIPO_FUENTE_COMBUSTIBLE_REPARTO)
            ->whereNotIn('fuente_id', [$this->enero->id, $febrero->id])->count());
    }

    public function test_ligar_un_vehiculo_por_revisar_lo_lleva_al_reparto(): void
    {
        $this->rellenar($this->taller, '2026-01-02 08:00', 1000, 25000);
        $pendiente = $this->despachar($this->taller, '2026-01-15 10:00', 40, [
            'origen' => CombustibleMovimiento::ORIGEN_DISPENSADOR,
            'id_externo' => 'TR-1',
            'vehiculo_clave' => 'V-77',
            'vehiculo_externo' => 'Vehículo V-77',
            'motivo_revision' => CombustibleMovimiento::MOTIVO_VEHICULO_SIN_LIGAR,
        ]);
        $this->assertSame(CombustibleMovimiento::ESTADO_POR_REVISAR, $pendiente->fresh()->estado);
        $this->despachoCamion = $this->sinLote('2026-01-10 08:00', 100);
        $this->directo($this->lote, '2026-01-11 08:00');
        $this->directo($this->loteB, '2026-01-11 09:00');
        $this->enero = $this->servicio()->repartir($this->taller, '2026-01', $this->usuario->id);
        $this->assertSame(1, $this->enero->despachos);

        app(ResolutorDispensador::class)->resolverUno($pendiente->fresh(), ['fixed_asset_id' => $this->camion->id], $this->usuario->id);

        $pendiente->refresh();
        $this->assertSame(CombustibleMovimiento::ESTADO_VIGENTE, $pendiente->estado);
        $this->assertSame($this->enero->id, $pendiente->reparto_id);
        $this->assertSame(2, $this->enero->fresh()->despachos);
        // Camión 100 L ($2,500) + pendiente 40 L ($1,000).
        $this->assertSame(3500.0, $this->sumaLineas($this->enero));
    }

    public function test_convertir_en_traspaso_un_despacho_repartido_lo_saca_del_reparto(): void
    {
        $this->rellenar($this->taller, '2026-01-02 08:00', 1000, 25000);
        $this->despachoCamion = $this->sinLote('2026-01-10 08:00', 100);
        $this->directo($this->lote, '2026-01-11 08:00');
        $this->directo($this->loteB, '2026-01-11 09:00');
        // Carga del dispensador ya ligada a la máquina (vigente, sin lote): entra al reparto.
        $carga = $this->despachar($this->taller, '2026-01-12 10:00', 40, [
            'origen' => CombustibleMovimiento::ORIGEN_DISPENSADOR,
            'id_externo' => 'TR-2',
            'fixed_asset_id' => $this->camion->id,
        ]);
        $this->enero = $this->servicio()->repartir($this->taller, '2026-01', $this->usuario->id);
        $this->assertSame($this->enero->id, $carga->fresh()->reparto_id);
        $this->assertSame(3500.0, $this->sumaLineas($this->enero));

        app(LibroTanque::class)->convertirEnTraspaso($carga->fresh(), $this->movil, $this->usuario->id, false);

        $carga->refresh();
        $this->assertSame(CombustibleMovimiento::TIPO_TRASPASO_SALIDA, $carga->tipo);
        $this->assertNull($carga->reparto_id);
        $r = $this->enero->fresh();
        $this->assertSame(1, $r->despachos);
        $this->assertSame('2500.00', (string) $r->importe);
        $this->assertSame(['A' => 1875.0, 'B' => 625.0], $this->lineasPorLote($r));
    }

    public function test_el_usuario_de_corridas_inexistente_cuenta_como_ausente(): void
    {
        $this->escenarioBase();
        CombustibleReparto::whereKey($this->enero->id)->update(['repartido_por' => null]);
        config(['combustible.dispensador.usuario_id' => '999999']);

        try {
            $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 27000);
            $this->fail('Se esperaba ValidationException.');
        } catch (ValidationException $e) {
            $this->assertSame('No se puede aplicar el reparto: falta un usuario responsable.', $e->errors()['mes'][0]);
        }
        $this->assertSame(['A' => 1875.0, 'B' => 625.0], $this->lineasPorLote($this->enero));
    }

    public function test_marcar_maquina_no_va_a_lotes_la_saca_del_reparto(): void
    {
        $this->escenarioBase();
        $this->otorgarPermisoEn($this->usuario, $this->empresa, 'operacion-agricola', 'maquinaria', 'combustible', 'configurar');
        Sanctum::actingAs($this->usuario);

        $this->putJson(self::BASE . "/maquinas/{$this->camion->id}", ['va_a_lotes' => false])->assertOk();

        $r = $this->enero->fresh();
        $this->assertSame('0.00', (string) $r->importe);
        $this->assertSame(0, $r->despachos);
        $this->assertSame(0, $this->lineas($r));
        $this->assertNull($this->despachoCamion->fresh()->reparto_id);
    }

    public function test_reaplicar_sin_repartido_por_usa_el_usuario_autenticado(): void
    {
        $this->escenarioBase();
        CombustibleReparto::whereKey($this->enero->id)->update(['repartido_por' => null]);
        $otro = User::factory()->create(['role' => 'user']);
        $this->actingAs($otro);

        $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 27000);

        $usuarios = CosteoAgricola::where('tipo_fuente', CosteoAgricola::TIPO_FUENTE_COMBUSTIBLE_REPARTO)
            ->where('fuente_id', $this->enero->id)->pluck('user_id')->unique()->values()->all();
        $this->assertSame([$otro->id], array_map('intval', $usuarios));
    }

    public function test_reaplicar_sin_sesion_usa_el_usuario_de_corridas(): void
    {
        $this->escenarioBase();
        CombustibleReparto::whereKey($this->enero->id)->update(['repartido_por' => null]);
        $corridas = User::factory()->create(['role' => 'user']);
        config(['combustible.dispensador.usuario_id' => (string) $corridas->id]);
        $this->assertNull(auth()->id());

        $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 27000);

        $usuarios = CosteoAgricola::where('tipo_fuente', CosteoAgricola::TIPO_FUENTE_COMBUSTIBLE_REPARTO)
            ->where('fuente_id', $this->enero->id)->pluck('user_id')->unique()->values()->all();
        $this->assertSame([$corridas->id], array_map('intval', $usuarios));
        $this->assertSame(['A' => 1950.0, 'B' => 650.0], $this->lineasPorLote($this->enero));
    }

    public function test_reaplicar_sin_ningun_usuario_responsable_da_error_claro(): void
    {
        $this->escenarioBase();
        CombustibleReparto::whereKey($this->enero->id)->update(['repartido_por' => null]);
        config(['combustible.dispensador.usuario_id' => null]);

        try {
            $this->rellenar($this->taller, '2026-01-01 08:00', 1000, 27000);
            $this->fail('Se esperaba ValidationException.');
        } catch (ValidationException $e) {
            $this->assertSame('No se puede aplicar el reparto: falta un usuario responsable.', $e->errors()['mes'][0]);
        }
        // La escritura se revirtió completa: el reparto sigue como estaba.
        $this->assertSame(['A' => 1875.0, 'B' => 625.0], $this->lineasPorLote($this->enero));
    }

    // --- Plan 4, tarea 1: volumen y líneas que no se tocan ---

    /** Ids de las líneas vigentes del reparto, por lote_id. */
    private function idsDeLineas(CombustibleReparto $r): array
    {
        return CosteoAgricola::where('tipo_fuente', CosteoAgricola::TIPO_FUENTE_COMBUSTIBLE_REPARTO)
            ->where('fuente_id', $r->id)
            ->orderBy('lote_id')
            ->pluck('id', 'lote_id')
            ->all();
    }

    public function test_cada_reparto_afectado_se_reaplica_una_sola_vez_aunque_varias_tandas_lo_toquen(): void
    {
        $this->escenarioBase();
        $ids = [$this->despachoCamion->id];
        foreach (['2026-01-12', '2026-01-13', '2026-01-14', '2026-01-15'] as $dia) {
            $ids[] = $this->sinLote("{$dia} 08:00", 10)->id;
        }
        $this->assertSame(5, $this->enero->fresh()->despachos);
        $antes = $this->lineasPorLote($this->enero);

        $contador = new class extends RepartoCombustible {
            /** @var array<int, int> */
            public array $veces = [];

            public function aplicar(CombustibleReparto $r): void
            {
                $this->veces[$r->id] = ($this->veces[$r->id] ?? 0) + 1;
                parent::aplicar($r);
            }
        };
        $this->app->instance(RepartoCombustible::class, $contador);

        CosteoCombustible::$tanda = 2;
        DB::transaction(fn () => app(CosteoCombustible::class)->rehacer($ids));

        $this->assertSame([$this->enero->id => 1], $contador->veces);
        $this->assertSame($antes, $this->lineasPorLote($this->enero));
        $this->assertSame(5, $this->enero->fresh()->despachos);
    }

    public function test_reaplicar_un_reparto_sin_cambios_no_recrea_sus_lineas(): void
    {
        $this->escenarioBase();
        $antes = $this->idsDeLineas($this->enero);
        $this->assertCount(2, $antes);
        $logs = ActivityLog::count();

        $aplicar = function () {
            DB::transaction(function () {
                CandadoTanques::empresa($this->empresa->id);
                $this->servicio()->aplicar($this->enero);
            });
        };
        $aplicar();
        $aplicar();

        $this->assertSame($antes, $this->idsDeLineas($this->enero));
        $this->assertSame($logs, ActivityLog::count());

        // La línea del lote A ya no trae lo que le toca: solo esa se rehace.
        CosteoAgricola::whereKey($antes[$this->lote->id])->update(['costo_total' => 1]);
        $aplicar();

        $despues = $this->idsDeLineas($this->enero);
        $this->assertNotSame($antes[$this->lote->id], $despues[$this->lote->id]);
        $this->assertSame($antes[$this->loteB->id], $despues[$this->loteB->id]);
        $this->assertSame(['A' => 1875.0, 'B' => 625.0], $this->lineasPorLote($this->enero));
        $this->assertTrue(CosteoAgricola::withTrashed()->find($antes[$this->lote->id])->trashed());
    }
}
