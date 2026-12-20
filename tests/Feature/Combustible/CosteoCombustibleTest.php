<?php

namespace Tests\Feature\Combustible;

use App\Models\ActivityLog;
use App\Models\Combustible\CombustibleMaquina;
use App\Models\Combustible\CombustibleMovimiento;
use App\Models\CosteoAgricola;
use App\Models\Lote;
use App\Models\Temporada;
use App\Services\Combustible\CosteoCombustible;
use App\Services\Combustible\LibroTanque;
use App\Services\Combustible\TemporadaDeLote;
use App\Services\Combustible\VerificadorTanques;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesCombustibleFixtures;
use Tests\TestCase;

class CosteoCombustibleTest extends TestCase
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

    private function otroLote(string $nombre = 'Lote 2'): Lote
    {
        $lote = Lote::create([
            'productor_id' => $this->lote->productor_id, 'zona_cultivo_id' => $this->lote->zona_cultivo_id,
            'nombre' => $nombre, 'is_active' => true,
        ]);
        $this->sembrarLoteEnTemporada($lote, $this->temporada);

        return $lote;
    }

    private function lineas(CombustibleMovimiento $d)
    {
        return CosteoAgricola::where('tipo_fuente', 'combustible')->where('fuente_id', $d->id);
    }

    private function otraTemporada(string $nombre, string $inicio, string $fin, array $extra = []): Temporada
    {
        return Temporada::create(array_merge([
            'cultivo_id' => $this->cultivoCombustible->id, 'nombre' => $nombre, 'locacion' => 'Los Mochis',
            'folio_temporada' => $this->cultivoCombustible->id . '-' . random_int(100, 999),
            'año_inicio' => 2026, 'año_fin' => 2026,
            'fecha_inicio' => $inicio, 'fecha_fin' => $fin, 'user_id' => $this->usuario->id,
        ], $extra));
    }

    private function despachoALote(string $fecha = '2026-02-02 08:00', float $litros = 40): CombustibleMovimiento
    {
        return $this->despachar($this->taller, $fecha, $litros, [
            'fixed_asset_id' => $this->tractor->id, 'lote_id' => $this->lote->id,
        ]);
    }

    public function test_despacho_con_lote_crea_una_linea_de_costeo_combustible(): void
    {
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        $d = $this->despachoALote();

        $l = $this->lineas($d)->sole();
        $this->assertSame($this->temporada->id, $l->temporada_id);
        $this->assertSame($this->lote->id, $l->lote_id);
        $this->assertNull($l->etapa_id);
        $this->assertNull($l->product_id);
        $this->assertNull($l->unit_id);
        $this->assertSame('combustible', $l->categoria);
        $this->assertSame('Combustible 40 L — Tractor John Deere (Tanque del taller)', $l->descripcion);
        $this->assertEquals(40, $l->cantidad);
        $this->assertEquals(25.0, $l->costo_unitario);
        $this->assertEquals(1000.00, $l->costo_total);
        $this->assertSame('2026-02-02', $l->fecha->toDateString());
        $this->assertSame($this->usuario->id, $l->user_id);

        // El costeo solo toca estado y temporada: lo que dejó el libro sigue igual.
        $d->refresh();
        $this->assertSame('vigente', $d->estado);
        $this->assertNull($d->motivo_revision);
        $this->assertSame($this->temporada->id, $d->temporada_id);
        $this->assertEquals(960, $d->existencia_despues);
        $this->assertEquals(24000.0, $d->valor_despues);
        $this->assertEquals(25.0, $d->costo_promedio_despues);
    }

    public function test_descripcion_muestra_decimales_de_los_litros(): void
    {
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        $d = $this->despachoALote('2026-02-02 08:00', 40.5);

        $this->assertSame('Combustible 40.5 L — Tractor John Deere (Tanque del taller)', $this->lineas($d)->sole()->descripcion);
    }

    public function test_relleno_atrasado_actualiza_la_linea_de_costeo(): void
    {
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 24000);
        $d = $this->despachoALote('2026-02-03 08:00', 40);
        $this->assertEquals(960.00, $this->lineas($d)->sole()->costo_total);

        // Un relleno capturado después, con fecha anterior al despacho, sube el promedio a 25.
        $this->rellenar($this->taller, '2026-02-02 08:00', 1000, 26000);

        $l = $this->lineas($d)->sole();
        $this->assertEquals(25.0, $l->costo_unitario);
        $this->assertEquals(1000.00, $l->costo_total);
    }

    public function test_relleno_atrasado_en_el_taller_actualiza_los_despachos_del_movil(): void
    {
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 24000);
        app(LibroTanque::class)->registrarTraspaso($this->taller, $this->movil,
            ['fecha_hora' => '2026-02-03 08:00', 'litros' => 500], $this->usuario->id);
        $d = $this->despachar($this->movil, '2026-02-04 08:00', 100, [
            'fixed_asset_id' => $this->tractor->id, 'lote_id' => $this->lote->id,
        ]);
        $this->assertEquals(2400.00, $this->lineas($d)->sole()->costo_total);

        $this->rellenar($this->taller, '2026-02-02 08:00', 1000, 26000);

        $this->assertEquals(2500.00, $this->lineas($d)->sole()->costo_total);
    }

    public function test_cancelar_despacho_borra_su_costeo(): void
    {
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        $d = $this->despachoALote();
        $this->assertSame(1, $this->lineas($d)->count());

        app(LibroTanque::class)->cancelar($d, 'Captura duplicada', $this->usuario->id);

        $this->assertSame(0, $this->lineas($d)->count());
        $this->assertSame('cancelado', $d->fresh()->estado);
    }

    public function test_cancelar_un_relleno_rehace_el_costo_de_las_lineas_posteriores(): void
    {
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 24000);
        $segundo = $this->rellenar($this->taller, '2026-02-02 08:00', 1000, 26000);
        $d = $this->despachoALote('2026-02-03 08:00', 40);
        $this->assertEquals(1000.00, $this->lineas($d)->sole()->costo_total);

        app(LibroTanque::class)->cancelar($segundo, 'Factura equivocada', $this->usuario->id);

        $this->assertEquals(960.00, $this->lineas($d)->sole()->costo_total);
    }

    public function test_editar_litros_de_un_despacho_rehace_su_linea(): void
    {
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        $d = $this->despachoALote('2026-02-02 08:00', 40);

        app(LibroTanque::class)->editar($d, ['litros' => 60], 'Corrección de litros', $this->usuario->id);

        $l = $this->lineas($d)->sole();
        $this->assertEquals(60, $l->cantidad);
        $this->assertEquals(1500.00, $l->costo_total);
        $this->assertSame('Combustible 60 L — Tractor John Deere (Tanque del taller)', $l->descripcion);
    }

    public function test_editar_el_relleno_rehace_la_linea_del_despacho(): void
    {
        $r = $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 24000);
        $d = $this->despachoALote('2026-02-02 08:00', 40);

        app(LibroTanque::class)->editar($r, ['importe' => 26000], 'Importe corregido', $this->usuario->id);

        $this->assertEquals(1040.00, $this->lineas($d)->sole()->costo_total);
    }

    public function test_editar_maquina_lote_o_todos_rehace_el_costeo_aunque_no_cambie_el_libro(): void
    {
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        $libro = app(LibroTanque::class);
        $sinLote = $this->despachar($this->taller, '2026-02-02 08:00', 40, ['fixed_asset_id' => $this->tractor->id]);
        $this->assertSame(0, $this->lineas($sinLote)->count());

        // Le asignan el lote: aparece la línea.
        $libro->editar($sinLote, ['lote_id' => $this->lote->id], 'Faltaba el lote', $this->usuario->id);
        $this->assertSame(1, $this->lineas($sinLote)->count());
        $this->assertEquals(1000.00, $this->lineas($sinLote)->sole()->costo_total);

        // La máquina pasa a una que no va a lotes: la línea desaparece.
        $otra = $this->crearActivoCombustible('SF-AF-900004', 'Camioneta', $this->subcategoriaTractor);
        CombustibleMaquina::create(['enterprise_id' => $this->empresa->id, 'fixed_asset_id' => $otra->id, 'va_a_lotes' => false]);
        $libro->editar($sinLote, ['fixed_asset_id' => $otra->id], 'Era la camioneta', $this->usuario->id);
        $this->assertSame(0, $this->lineas($sinLote)->count());

        // Vuelve al tractor: regresa la línea.
        $libro->editar($sinLote, ['fixed_asset_id' => $this->tractor->id], 'Era el tractor', $this->usuario->id);
        $this->assertSame(1, $this->lineas($sinLote)->count());

        // «Todos los lotes»: se queda sin línea (lo reparte el plan 3).
        $libro->editar($sinLote, ['es_todos' => true, 'lote_id' => null], 'Es para todos', $this->usuario->id);
        $this->assertSame(0, $this->lineas($sinLote)->count());
        $this->assertSame('vigente', $sinLote->fresh()->estado);
    }

    public function test_maquina_que_no_va_a_lotes_no_crea_costeo(): void
    {
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        CombustibleMaquina::create(['enterprise_id' => $this->empresa->id, 'fixed_asset_id' => $this->tractor->id, 'va_a_lotes' => false]);

        $d = $this->despachoALote();

        $this->assertSame(0, $this->lineas($d)->count());
        $d->refresh();
        $this->assertSame('vigente', $d->estado);
        $this->assertNull($d->temporada_id);
    }

    public function test_maquina_con_va_a_lotes_true_si_se_costea(): void
    {
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        CombustibleMaquina::create(['enterprise_id' => $this->empresa->id, 'fixed_asset_id' => $this->tractor->id, 'va_a_lotes' => true]);

        $this->assertSame(1, $this->lineas($this->despachoALote())->count());
    }

    public function test_despacho_sin_lote_o_todos_no_crea_costeo(): void
    {
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);

        $sinLote = $this->despachar($this->taller, '2026-02-02 08:00', 40, ['fixed_asset_id' => $this->tractor->id]);
        $todos = $this->despachar($this->taller, '2026-02-03 08:00', 40, ['fixed_asset_id' => $this->tractor->id, 'es_todos' => true]);
        // «Todos» gana aunque también traiga un lote.
        $todosConLote = $this->despachar($this->taller, '2026-02-04 08:00', 40, [
            'fixed_asset_id' => $this->tractor->id, 'es_todos' => true, 'lote_id' => $this->lote->id,
        ]);

        foreach ([$sinLote, $todos, $todosConLote] as $d) {
            $this->assertSame(0, $this->lineas($d)->count());
            $this->assertSame('vigente', $d->fresh()->estado);
        }
        $this->assertSame(0, CosteoAgricola::where('tipo_fuente', 'combustible')->count());
    }

    public function test_relleno_y_traspaso_no_crean_costeo(): void
    {
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        app(LibroTanque::class)->registrarTraspaso($this->taller, $this->movil,
            ['fecha_hora' => '2026-02-02 08:00', 'litros' => 100], $this->usuario->id);

        $this->assertSame(0, CosteoAgricola::where('tipo_fuente', 'combustible')->count());
    }

    public function test_lote_en_dos_temporadas_gana_la_de_inicio_mas_reciente(): void
    {
        $segunda = $this->otraTemporada('Segunda', '2026-01-15', '2026-06-30');
        $this->sembrarLoteEnTemporada($this->lote, $segunda);
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);

        $d = $this->despachoALote('2026-02-02 08:00');
        $this->assertSame($segunda->id, $this->lineas($d)->sole()->temporada_id);
        $this->assertSame($segunda->id, $d->fresh()->temporada_id);

        // Fuera de la segunda temporada, solo cubre la primera.
        $tarde = $this->despachoALote('2026-08-01 08:00');
        $this->assertSame($this->temporada->id, $this->lineas($tarde)->sole()->temporada_id);
    }

    public function test_temporadas_empatadas_deja_por_revisar_sin_costeo(): void
    {
        $empatada = $this->otraTemporada('Empatada', '2026-01-01', '2026-06-30');
        $this->sembrarLoteEnTemporada($this->lote, $empatada);
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);

        $d = $this->despachoALote();

        $this->assertSame('por_revisar', $d->fresh()->estado);
        $this->assertSame('temporadas_empatadas', $d->fresh()->motivo_revision);
        $this->assertNull($d->fresh()->temporada_id);
        $this->assertSame(0, CosteoAgricola::where('fuente_id', $d->id)->where('tipo_fuente', 'combustible')->count());
    }

    public function test_lote_sin_temporada_en_la_fecha_queda_por_revisar(): void
    {
        $this->rellenar($this->taller, '2025-05-01 08:00', 1000, 25000);

        $d = $this->despachoALote('2025-06-01 08:00');

        $this->assertSame('por_revisar', $d->fresh()->estado);
        $this->assertSame('sin_temporada', $d->fresh()->motivo_revision);
        $this->assertSame(0, $this->lineas($d)->count());
    }

    public function test_por_revisar_sigue_contando_en_el_libro_del_tanque(): void
    {
        $this->rellenar($this->taller, '2025-05-01 08:00', 1000, 25000);
        $d = $this->despachoALote('2025-06-01 08:00', 100);

        $this->assertSame('por_revisar', $d->fresh()->estado);
        $this->taller->refresh();
        $this->assertEquals(900, $this->taller->existencia_litros);
        $this->assertEquals(900, $d->fresh()->existencia_despues);

        // Un relleno posterior reproduce el libro y no devuelve el despacho a vigente.
        $this->rellenar($this->taller, '2025-05-15 08:00', 100, 2600);
        $d->refresh();
        $this->assertSame('por_revisar', $d->estado);
        $this->assertSame('sin_temporada', $d->motivo_revision);
        $this->assertEquals(1000, $d->existencia_despues);
    }

    public function test_temporada_borrada_o_fila_inactiva_no_cuenta(): void
    {
        $borrada = $this->otraTemporada('Borrada', '2026-01-10', '2026-06-30');
        $this->sembrarLoteEnTemporada($this->lote, $borrada);
        $borrada->delete();

        $inactiva = $this->otraTemporada('Inactiva', '2026-01-20', '2026-06-30');
        $this->sembrarLoteEnTemporada($this->lote, $inactiva, ['is_active' => false]);

        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        $d = $this->despachoALote();

        // Ni la borrada ni la inactiva empatan o ganan: queda la de todo 2026.
        $this->assertSame('vigente', $d->fresh()->estado);
        $this->assertSame($this->temporada->id, $this->lineas($d)->sole()->temporada_id);
    }

    public function test_temporada_cerrada_si_recibe_costeo(): void
    {
        $this->temporada->update(['estado' => 'cerrada']);
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);

        $d = $this->despachoALote();

        $this->assertSame($this->temporada->id, $this->lineas($d)->sole()->temporada_id);
        $this->assertSame('vigente', $d->fresh()->estado);
    }

    public function test_por_revisar_vuelve_a_vigente_al_resolverse_y_limpia_el_motivo(): void
    {
        $this->rellenar($this->taller, '2025-05-01 08:00', 1000, 25000);
        $d = $this->despachoALote('2025-06-01 08:00', 40);
        $this->assertSame('por_revisar', $d->fresh()->estado);

        // Aparece una temporada que cubre la fecha; cualquier reconstrucción lo resuelve.
        $nueva = $this->otraTemporada('Temporada 2025', '2025-01-01', '2025-12-31');
        $this->sembrarLoteEnTemporada($this->lote, $nueva);
        app(LibroTanque::class)->editar($d, ['actividad' => 'Riego'], 'Se anota la actividad', $this->usuario->id);

        $d->refresh();
        $this->assertSame('vigente', $d->estado);
        $this->assertNull($d->motivo_revision);
        $this->assertSame($nueva->id, $d->temporada_id);
        $this->assertSame($nueva->id, $this->lineas($d)->sole()->temporada_id);
    }

    public function test_reconstruir_no_duplica_las_lineas(): void
    {
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        $d = $this->despachoALote();

        $costeo = app(CosteoCombustible::class);
        $costeo->rehacer([$d->id]);
        $costeo->rehacer([$d->id, $d->id]);

        $this->assertSame(1, $this->lineas($d)->count());
    }

    public function test_un_despacho_cancelado_no_vuelve_a_vigente_ni_a_costearse(): void
    {
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        $d = $this->despachoALote();
        app(LibroTanque::class)->cancelar($d, 'Error de captura', $this->usuario->id);

        app(CosteoCombustible::class)->rehacer([$d->id]);

        $this->assertSame('cancelado', $d->fresh()->estado);
        $this->assertSame(0, $this->lineas($d)->count());
    }

    public function test_rehacer_ignora_ids_que_no_son_despachos(): void
    {
        $r = $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);

        app(CosteoCombustible::class)->rehacer([$r->id, 999999]);

        $this->assertSame('vigente', $r->fresh()->estado);
        $this->assertSame(0, CosteoAgricola::where('tipo_fuente', 'combustible')->count());
    }

    public function test_temporada_de_lote_devuelve_id_o_motivo(): void
    {
        $servicio = new TemporadaDeLote();

        $this->assertSame(['temporada_id' => $this->temporada->id, 'motivo' => null], $servicio->para($this->lote->id, '2026-03-01'));
        $this->assertSame(['temporada_id' => null, 'motivo' => 'sin_temporada'], $servicio->para($this->lote->id, '2027-03-01'));

        $empatada = $this->otraTemporada('Empatada', '2026-01-01', '2026-06-30');
        $this->sembrarLoteEnTemporada($this->lote, $empatada);
        $this->assertSame(['temporada_id' => null, 'motivo' => 'temporadas_empatadas'], $servicio->para($this->lote->id, '2026-03-01'));
        // Después del fin de la empatada solo queda la de todo el año.
        $this->assertSame(['temporada_id' => $this->temporada->id, 'motivo' => null], $servicio->para($this->lote->id, '2026-09-01 10:30:00'));
    }

    public function test_verificar_con_corregir_deja_el_costeo_al_dia(): void
    {
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        $d = $this->despachoALote();
        // Se descuadra el costo guardado y la línea.
        CombustibleMovimiento::whereKey($d->id)->update(['costo_unitario' => 99, 'importe' => 3960]);
        CosteoAgricola::where('fuente_id', $d->id)->where('tipo_fuente', 'combustible')->update(['costo_total' => 3960]);

        app(VerificadorTanques::class)->verificar(true);

        $this->assertEquals(1000.00, $this->lineas($d)->sole()->costo_total);
    }

    // --- Plan 4, tarea 1: volumen y líneas que no se tocan ---

    public function test_rehacer_con_tanda_de_2_da_lo_mismo_que_con_tanda_grande(): void
    {
        $loteB = $this->otroLote();
        $relleno = $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        $ids = [$relleno->id];
        for ($i = 1; $i <= 7; $i++) {
            $ids[] = $this->despachar($this->taller, sprintf('2026-02-%02d 08:00', $i + 1), 10 * $i, [
                'fixed_asset_id' => $this->tractor->id, 'lote_id' => $i % 2 ? $this->lote->id : $loteB->id,
            ])->id;
        }

        $foto = fn () => CosteoAgricola::where('tipo_fuente', 'combustible')->orderBy('fuente_id')->get()
            ->map(fn ($l) => [$l->fuente_id, $l->lote_id, $l->temporada_id, (string) $l->cantidad, (string) $l->costo_total])
            ->all();
        $original = $foto();
        $this->assertCount(7, $original);

        CosteoCombustible::$tanda = 2;
        CosteoAgricola::where('tipo_fuente', 'combustible')->forceDelete();
        app(CosteoCombustible::class)->rehacer(array_reverse($ids));
        $conTandaChica = $foto();

        CosteoCombustible::$tanda = 5000;
        CosteoAgricola::where('tipo_fuente', 'combustible')->forceDelete();
        app(CosteoCombustible::class)->rehacer($ids);
        $conTandaGrande = $foto();

        $this->assertSame($original, $conTandaChica);
        $this->assertSame($conTandaChica, $conTandaGrande);
    }

    public function test_rehacer_no_toca_las_lineas_que_no_cambiaron(): void
    {
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        $d = $this->despachoALote();
        $linea = $this->lineas($d)->sole();
        $logs = ActivityLog::count();

        app(CosteoCombustible::class)->rehacer([$d->id]);

        $this->assertSame($linea->id, $this->lineas($d)->sole()->id);
        $this->assertSame(1, CosteoAgricola::withTrashed()->where('tipo_fuente', 'combustible')->count());
        $this->assertSame($logs, ActivityLog::count());
    }

    public function test_rehacer_reemplaza_la_linea_si_cambia_el_costo_o_el_lote(): void
    {
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 24000);
        $d = $this->despachoALote('2026-02-03 08:00', 40);
        $primera = $this->lineas($d)->sole();

        // Un relleno atrasado sube el promedio: la línea se reemplaza por una con el importe nuevo.
        $this->rellenar($this->taller, '2026-02-02 08:00', 1000, 26000);
        $vigente = $this->lineas($d)->sole();
        $this->assertNotSame($primera->id, $vigente->id);
        $this->assertEquals(1000.00, $vigente->costo_total);
        $this->assertTrue(CosteoAgricola::withTrashed()->find($primera->id)->trashed());

        // El despacho cambia de lote: una sola línea vigente, en el lote nuevo; la vieja queda borrada.
        $loteB = $this->otroLote();
        app(LibroTanque::class)->editar($d, ['lote_id' => $loteB->id], 'Era el otro lote', $this->usuario->id);
        $nueva = $this->lineas($d)->sole();
        $this->assertSame($loteB->id, $nueva->lote_id);
        $this->assertEquals(1000.00, $nueva->costo_total);
        $this->assertTrue(CosteoAgricola::withTrashed()->find($vigente->id)->trashed());
    }
}
