<?php

namespace Tests\Feature\Combustible;

use App\Models\ActivityLog;
use App\Models\Combustible\CombustibleMovimiento;
use App\Models\Combustible\CombustibleTanque;
use App\Models\Combustible\CombustibleVinculoDispensador;
use App\Models\CosteoAgricola;
use App\Models\Enterprise;
use App\Services\Combustible\LibroTanque;
use App\Services\Combustible\ResolutorDispensador;
use App\Services\Combustible\SincronizadorDispensador;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreatesCombustibleFixtures;
use Tests\TestCase;

/** Combustible plan 2, tarea 5: resolver las cargas pendientes del dispensador y convertirlas en traspasos. */
class ResolutorDispensadorTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCombustibleFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCombustibleFixtures();

        config([
            'combustible.dispensador.url' => 'https://dispensario.test/api',
            'combustible.dispensador.token' => 'token-de-prueba',
            'combustible.dispensador.tanque_id' => (string) $this->taller->id,
            'combustible.dispensador.usuario_id' => (string) $this->usuario->id,
            'combustible.dispensador.habilitado' => true,
            'combustible.dispensador.margen_dias' => 2,
            'combustible.dispensador.dias_iniciales' => 7,
            'combustible.dispensador.ventana_dias' => 7,
            'combustible.dispensador.reintento_ms' => 0,
        ]);
        Sleep::fake();
        Carbon::setTestNow('2026-03-03 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function resolutor(): ResolutorDispensador
    {
        return app(ResolutorDispensador::class);
    }

    private function libro(): LibroTanque
    {
        return app(LibroTanque::class);
    }

    /** Un despacho del dispensador por revisar, como lo deja la sincronización. */
    private function pendiente(string $idExterno, string $clave, string $fecha = '2026-03-02 10:00:00', float $litros = 50, array $extra = []): CombustibleMovimiento
    {
        return $this->despachar($this->taller, $fecha, $litros, array_merge([
            'origen' => CombustibleMovimiento::ORIGEN_DISPENSADOR,
            'id_externo' => $idExterno,
            'vehiculo_clave' => $clave,
            'vehiculo_externo' => 'Vehículo ' . $clave,
            'motivo_revision' => CombustibleMovimiento::MOTIVO_VEHICULO_SIN_LIGAR,
        ], $extra));
    }

    private function vinculoVehiculo(string $clave, array $destino): CombustibleVinculoDispensador
    {
        return CombustibleVinculoDispensador::create([
            'enterprise_id' => $this->empresa->id, 'tipo' => CombustibleVinculoDispensador::TIPO_VEHICULO,
            'clave_externa' => $clave, 'nombre_externo' => 'Vehículo ' . $clave, 'created_by' => $this->usuario->id,
        ] + $destino);
    }

    private function vinculoLote(string $clave, array $destino): CombustibleVinculoDispensador
    {
        return CombustibleVinculoDispensador::create([
            'enterprise_id' => $this->empresa->id, 'tipo' => CombustibleVinculoDispensador::TIPO_LOTE,
            'clave_externa' => $clave, 'nombre_externo' => $clave,
        ] + $destino);
    }

    private function lineas(array $ids): int
    {
        return CosteoAgricola::where('tipo_fuente', CosteoAgricola::TIPO_FUENTE_COMBUSTIBLE)->whereIn('fuente_id', $ids)->count();
    }

    private function mensajeDe(callable $accion, string $campo): ?string
    {
        try {
            $accion();
        } catch (ValidationException $e) {
            return $e->errors()[$campo][0] ?? null;
        }

        return null;
    }

    public function test_ligar_vehiculo_a_maquina_resuelve_sus_pendientes(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $a = $this->pendiente('1', '15', '2026-03-02 09:00:00');
        $b = $this->pendiente('2', '15', '2026-03-02 10:00:00');
        $otro = $this->pendiente('3', '16', '2026-03-02 11:00:00');
        $v = $this->vinculoVehiculo('15', ['fixed_asset_id' => $this->tractor->id]);

        $this->assertSame(2, $this->resolutor()->resolverVehiculo($v, $this->usuario->id));

        foreach ([$a, $b] as $m) {
            $m->refresh();
            $this->assertSame('vigente', $m->estado);
            $this->assertNull($m->motivo_revision);
            $this->assertSame($this->tractor->id, $m->fixed_asset_id);
            $this->assertSame('despacho', $m->tipo);
            $this->assertTrue(ActivityLog::where('model', 'CombustibleMovimiento')->where('model_id', $m->id)->where('action', 'resolver_dispensador')->exists());
        }
        $otro->refresh();
        $this->assertSame('por_revisar', $otro->estado);
        $this->assertSame('vehiculo_sin_ligar', $otro->motivo_revision);
        $this->assertNull($otro->fixed_asset_id);
        // El tanque no se movió: las pendientes ya contaban en la existencia.
        $this->assertEquals(850, (float) $this->taller->fresh()->existencia_litros);
    }

    public function test_ligar_vehiculo_a_tanque_convierte_en_traspasos(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $ids = [];
        foreach (['1' => '2026-03-02 09:00:00', '2' => '2026-03-02 10:00:00', '3' => '2026-03-02 11:00:00'] as $idExterno => $fecha) {
            $ids[$idExterno] = $this->pendiente($idExterno, '22', $fecha)->id;
        }
        $v = $this->vinculoVehiculo('22', ['combustible_tanque_id' => $this->movil->id]);

        $this->assertSame(3, $this->resolutor()->resolverVehiculo($v, $this->usuario->id));

        foreach ($ids as $idExterno => $id) {
            $m = CombustibleMovimiento::findOrFail($id);
            $this->assertSame('traspaso_salida', $m->tipo);
            $this->assertSame((string) $idExterno, $m->id_externo);
            $this->assertSame('dispensador', $m->origen);
            $this->assertSame('vigente', $m->estado);
            $this->assertSame($this->movil->id, $m->tanque_contraparte_id);
            $this->assertSame('traspaso_entrada', $m->par->tipo);
            $this->assertSame($this->movil->id, $m->par->tanque_id);
        }
        $this->assertSame(3, CombustibleMovimiento::where('tanque_id', $this->movil->id)->where('tipo', 'traspaso_entrada')->count());
        $this->assertEquals(150, (float) $this->movil->fresh()->existencia_litros);
        $this->assertEquals(850, (float) $this->taller->fresh()->existencia_litros);
        // 25 $/L: el traspaso lleva el costo promedio del taller.
        $this->assertEquals(3750, (float) $this->movil->fresh()->valor_total);
        $this->assertSame(0, $this->lineas(array_values($ids)));
    }

    public function test_resolver_maquina_con_lote_de_triton_sin_vinculo_queda_lote_sin_ligar(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $m = $this->pendiente('1', '15', extra: ['lote_externo' => 'Lote  Siete']);
        $v = $this->vinculoVehiculo('15', ['fixed_asset_id' => $this->tractor->id]);

        $this->assertSame(1, $this->resolutor()->resolverVehiculo($v, $this->usuario->id));

        $m->refresh();
        $this->assertSame('por_revisar', $m->estado);
        $this->assertSame('lote_sin_ligar', $m->motivo_revision);
        $this->assertSame($this->tractor->id, $m->fixed_asset_id);
        $this->assertNull($m->lote_id);
        $this->assertSame(0, $this->lineas([$m->id]));

        // Un vínculo de lote que aún no apunta a nada no resuelve.
        $vacio = $this->vinculoLote('lote siete', []);
        $this->assertSame(0, $this->resolutor()->resolverLote($vacio, $this->usuario->id));
        $this->assertSame('por_revisar', $m->fresh()->estado);

        $vacio->update(['lote_id' => $this->lote->id]);
        $this->assertSame(1, $this->resolutor()->resolverLote($vacio->fresh(), $this->usuario->id));

        $m->refresh();
        $this->assertSame('vigente', $m->estado);
        $this->assertNull($m->motivo_revision);
        $this->assertSame($this->lote->id, $m->lote_id);
        $this->assertSame($this->temporada->id, $m->temporada_id);
        $this->assertSame(1, $this->lineas([$m->id]));
        $linea = CosteoAgricola::where('fuente_id', $m->id)->sole();
        $this->assertEquals(1250, (float) $linea->costo_total);
        $this->assertSame($this->usuario->id, $linea->user_id);
    }

    public function test_resolver_maquina_con_lote_ya_ligado_cuesta_en_un_paso(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $this->vinculoLote('lote 7', ['lote_id' => $this->lote->id]);
        $m = $this->pendiente('1', '15', extra: ['lote_externo' => 'Lote 7']);
        $v = $this->vinculoVehiculo('15', ['fixed_asset_id' => $this->tractor->id]);

        $this->assertSame(1, $this->resolutor()->resolverVehiculo($v, $this->usuario->id));

        $m->refresh();
        $this->assertSame('vigente', $m->estado);
        $this->assertSame($this->lote->id, $m->lote_id);
        $this->assertSame(1, $this->lineas([$m->id]));
    }

    public function test_resolver_lote_todos_pone_es_todos(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $m = $this->pendiente('1', '15', extra: [
            'fixed_asset_id' => $this->tractor->id, 'lote_externo' => 'TODOS',
            'motivo_revision' => CombustibleMovimiento::MOTIVO_LOTE_SIN_LIGAR,
        ]);
        $v = $this->vinculoLote('todos', ['es_todos' => true]);

        $this->assertSame(1, $this->resolutor()->resolverLote($v, $this->usuario->id));

        $m->refresh();
        $this->assertSame('vigente', $m->estado);
        $this->assertTrue($m->es_todos);
        $this->assertNull($m->lote_id);
        $this->assertSame(0, $this->lineas([$m->id]));
    }

    public function test_reintentar_temporadas(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $otroLote = \App\Models\Lote::create([
            'productor_id' => $this->lote->productor_id, 'zona_cultivo_id' => $this->lote->zona_cultivo_id,
            'nombre' => 'Lote sin temporada', 'is_active' => true,
        ]);
        $m = $this->despachar($this->taller, '2026-03-02 10:00', 40, [
            'fixed_asset_id' => $this->tractor->id, 'lote_id' => $otroLote->id,
        ]);
        $this->assertSame('por_revisar', $m->estado);
        $this->assertSame('sin_temporada', $m->motivo_revision);
        $this->assertSame(0, $this->lineas([$m->id]));

        // Sin cambios, se revisa pero no se resuelve.
        $this->assertSame(['revisados' => 1, 'resueltos' => 0], $this->resolutor()->reintentarTemporadas($this->empresa->id));

        $this->sembrarLoteEnTemporada($otroLote, $this->temporada);

        $this->assertSame(['revisados' => 1, 'resueltos' => 1], $this->resolutor()->reintentarTemporadas($this->empresa->id));
        $m->refresh();
        $this->assertSame('vigente', $m->estado);
        $this->assertSame($this->temporada->id, $m->temporada_id);
        $this->assertSame(1, $this->lineas([$m->id]));

        $this->assertSame(['revisados' => 0, 'resueltos' => 0], $this->resolutor()->reintentarTemporadas($this->empresa->id));
        $this->assertSame(1, $this->lineas([$m->id]));
    }

    public function test_reintentar_temporadas_no_toca_otra_empresa_ni_otros_motivos(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $m = $this->pendiente('1', '15');
        $otra = Enterprise::create(['name' => 'Otra', 'slug' => 'otra', 'description' => 'Otra', 'is_active' => true, 'asset_code_prefix' => 'OT']);

        $this->assertSame(['revisados' => 0, 'resueltos' => 0], $this->resolutor()->reintentarTemporadas($this->empresa->id));
        $this->assertSame(['revisados' => 0, 'resueltos' => 0], $this->resolutor()->reintentarTemporadas($otra->id));
        $this->assertSame('vehiculo_sin_ligar', $m->fresh()->motivo_revision);
    }

    public function test_convertir_un_despacho_manual_da_422(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $manual = $this->despachar($this->taller, '2026-03-02 10:00', 40, ['fixed_asset_id' => $this->tractor->id]);

        $mensaje = $this->mensajeDe(fn () => $this->libro()->convertirEnTraspaso($manual, $this->movil, $this->usuario->id), 'movimiento');

        $this->assertNotNull($mensaje);
        $this->assertSame('despacho', $manual->fresh()->tipo);
        $this->assertSame(0, CombustibleMovimiento::where('tipo', 'traspaso_entrada')->count());
        $this->assertEquals(960, (float) $this->taller->fresh()->existencia_litros);
    }

    public function test_convertir_rechaza_destino_igual_otra_empresa_inactivo_cancelado_y_no_despachos(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $m = $this->pendiente('1', '22');

        $this->assertNotNull($this->mensajeDe(fn () => $this->libro()->convertirEnTraspaso($m, $this->taller, $this->usuario->id), 'tanque_destino_id'));

        $otra = Enterprise::create(['name' => 'Otra', 'slug' => 'otra', 'description' => 'Otra', 'is_active' => true, 'asset_code_prefix' => 'OT']);
        $ajeno = CombustibleTanque::create([
            'enterprise_id' => $otra->id, 'fixed_asset_id' => $this->crearActivoCombustible('SF-AF-900009', 'Tanque ajeno', $this->subcategoriaTanque)->id, 'nombre' => 'Ajeno',
            'tipo_combustible' => CombustibleTanque::TIPO_DIESEL, 'capacidad_litros' => 100, 'locacion' => 'X',
        ]);
        $this->assertNotNull($this->mensajeDe(fn () => $this->libro()->convertirEnTraspaso($m, $ajeno, $this->usuario->id), 'tanque_destino_id'));

        $this->movil->update(['is_active' => false]);
        $this->assertNotNull($this->mensajeDe(fn () => $this->libro()->convertirEnTraspaso($m, $this->movil->fresh(), $this->usuario->id), 'tanque_destino_id'));
        $this->movil->update(['is_active' => true]);

        $this->assertSame('despacho', $m->fresh()->tipo);

        // Convertido una vez, ya no es un despacho.
        $this->libro()->convertirEnTraspaso($m, $this->movil, $this->usuario->id);
        $this->assertNotNull($this->mensajeDe(fn () => $this->libro()->convertirEnTraspaso($m->fresh(), $this->movil, $this->usuario->id), 'movimiento'));
        $this->assertSame(1, CombustibleMovimiento::where('tanque_id', $this->movil->id)->where('tipo', 'traspaso_entrada')->count());

        $c = $this->pendiente('2', '23', '2026-03-02 12:00:00');
        $this->libro()->cancelar($c, 'Carga duplicada', $this->usuario->id);
        $this->assertNotNull($this->mensajeDe(fn () => $this->libro()->convertirEnTraspaso($c->fresh(), $this->movil, $this->usuario->id), 'movimiento'));
        $this->assertSame('cancelado', $c->fresh()->estado);
    }

    public function test_convertir_deja_el_par_las_existencias_y_quita_el_costeo(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $this->rellenar($this->movil, '2026-03-01 09:00', 100, 3000);
        $despacho = $this->pendiente('77', '22', '2026-03-02 10:00:00', 50, [
            'fixed_asset_id' => $this->tractor->id, 'lote_id' => $this->lote->id, 'motivo_revision' => null,
        ]);
        $this->assertSame(1, $this->lineas([$despacho->id]));

        [$salida, $entrada] = $this->libro()->convertirEnTraspaso($despacho, $this->movil, $this->usuario->id);

        $this->assertSame($despacho->id, $salida->id);
        $this->assertSame('traspaso_salida', $salida->tipo);
        $this->assertSame('77', $salida->id_externo);
        $this->assertSame('dispensador', $salida->origen);
        $this->assertSame('vigente', $salida->estado);
        $this->assertNull($salida->fixed_asset_id);
        $this->assertNull($salida->lote_id);
        $this->assertFalse($salida->es_todos);
        $this->assertNull($salida->temporada_id);
        $this->assertNull($salida->motivo_revision);
        $this->assertSame($entrada->id, $salida->traspaso_par_id);
        $this->assertSame($salida->id, $entrada->traspaso_par_id);
        $this->assertSame($this->movil->id, $entrada->tanque_id);
        $this->assertSame($this->taller->id, $entrada->tanque_contraparte_id);
        $this->assertSame('traspaso_entrada', $entrada->tipo);
        $this->assertNull($entrada->id_externo);
        $this->assertSame('dispensador', $entrada->origen);
        $this->assertEquals(50, (float) $entrada->litros);
        $this->assertSame($salida->fecha_hora->format('Y-m-d H:i:s'), $entrada->fecha_hora->format('Y-m-d H:i:s'));
        $this->assertNotNull($entrada->created_by);

        $this->assertEquals(1250, (float) $salida->importe);
        $this->assertEquals(1250, (float) $entrada->importe);
        $taller = $this->taller->fresh();
        $this->assertEquals(950, (float) $taller->existencia_litros);
        $this->assertEquals(23750, (float) $taller->valor_total);
        $this->assertEquals(25, (float) $taller->costo_promedio);
        $movil = $this->movil->fresh();
        $this->assertEquals(150, (float) $movil->existencia_litros);
        $this->assertEquals(4250, (float) $movil->valor_total);
        $this->assertEquals(28.3333, (float) $movil->costo_promedio);

        $this->assertSame(0, $this->lineas([$despacho->id]));
        $this->assertSame(0, CosteoAgricola::count());
        $log = ActivityLog::where('model', 'CombustibleMovimiento')->where('model_id', $despacho->id)->where('action', 'convertir_traspaso')->first();
        $this->assertNotNull($log);
    }

    public function test_convertir_recosta_los_despachos_posteriores_del_destino(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $this->rellenar($this->movil, '2026-03-01 09:00', 100, 3000);
        $despacho = $this->pendiente('77', '22', '2026-03-02 10:00:00', 50);
        $posterior = $this->despachar($this->movil, '2026-03-02 11:00', 10, ['fixed_asset_id' => $this->tractor->id, 'lote_id' => $this->lote->id]);
        $this->assertEquals(300, (float) CosteoAgricola::where('fuente_id', $posterior->id)->sole()->costo_total);

        $this->libro()->convertirEnTraspaso($despacho, $this->movil, $this->usuario->id);

        // El promedio del móvil pasó de 30 a 28.3333: el despacho posterior se vuelve a costear.
        $this->assertEquals(283.33, (float) CosteoAgricola::where('fuente_id', $posterior->id)->sole()->costo_total);
    }

    public function test_el_id_externo_convertido_no_se_duplica_en_una_nueva_sincronizacion(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $m = $this->pendiente('101', '22', '2026-03-02 10:00:00', 40);
        $this->libro()->convertirEnTraspaso($m, $this->movil, $this->usuario->id);

        Http::fake(['dispensario.test/*' => Http::response(['error' => false, 'data' => [[
            'id' => 101, 'folio' => 'F-9', 'fecha_hora' => '2026-03-02 10:00:00', 'volumen' => '40', 'vehiculo_id' => 22,
        ]]])]);
        $sync = app(SincronizadorDispensador::class)->sincronizar('programada');

        $this->assertSame('ok', $sync->estado);
        $this->assertSame(0, $sync->nuevas);
        $this->assertSame(1, $sync->duplicadas);
        $this->assertSame(1, CombustibleMovimiento::where('id_externo', '101')->count());
        $this->assertSame(1, CombustibleMovimiento::where('tipo', 'traspaso_entrada')->count());
    }

    public function test_resolver_dos_veces_no_duplica(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $this->pendiente('1', '22', '2026-03-02 09:00:00');
        $this->pendiente('2', '22', '2026-03-02 10:00:00');
        $v = $this->vinculoVehiculo('22', ['combustible_tanque_id' => $this->movil->id]);

        $this->assertSame(2, $this->resolutor()->resolverVehiculo($v, $this->usuario->id));
        $this->assertSame(0, $this->resolutor()->resolverVehiculo($v, $this->usuario->id));

        $this->assertSame(2, CombustibleMovimiento::where('tipo', 'traspaso_entrada')->count());
        $this->assertEquals(100, (float) $this->movil->fresh()->existencia_litros);
        $this->assertSame(2, ActivityLog::where('action', 'resolver_dispensador')->count());
    }

    public function test_un_vinculo_sin_destino_no_resuelve_nada(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $m = $this->pendiente('1', '15');
        $v = $this->vinculoVehiculo('15', []);

        $this->assertSame(0, $this->resolutor()->resolverVehiculo($v, $this->usuario->id));
        $this->assertSame('por_revisar', $m->fresh()->estado);
        $this->assertSame('vehiculo_sin_ligar', $m->fresh()->motivo_revision);
    }

    public function test_vinculo_con_tanque_del_dispensador_cae_a_la_maquina(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $m = $this->pendiente('1', '15');
        $v = $this->vinculoVehiculo('15', ['combustible_tanque_id' => $this->taller->id, 'fixed_asset_id' => $this->tractor->id]);

        $this->assertSame(1, $this->resolutor()->resolverVehiculo($v, $this->usuario->id));
        $this->assertSame('despacho', $m->fresh()->tipo);
        $this->assertSame($this->tractor->id, $m->fresh()->fixed_asset_id);

        // Solo con el tanque del propio dispensador no hay a dónde resolver.
        $n = $this->pendiente('2', '16');
        $v2 = $this->vinculoVehiculo('16', ['combustible_tanque_id' => $this->taller->id]);
        $this->assertSame(0, $this->resolutor()->resolverVehiculo($v2, $this->usuario->id));
        $this->assertSame('por_revisar', $n->fresh()->estado);
    }

    public function test_un_fallo_no_revierte_los_demas_y_se_informa_limpio(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $this->pendiente('1', '22');
        $v = $this->vinculoVehiculo('22', ['combustible_tanque_id' => $this->movil->id]);
        $this->movil->update(['is_active' => false]);

        $resolutor = $this->resolutor();
        $this->assertSame(0, $resolutor->resolverVehiculo($v, $this->usuario->id));
        $errores = $resolutor->errores();
        $this->assertCount(1, $errores);
        $this->assertStringContainsString('inactivo', $errores[0]['mensaje']);
        $this->assertStringNotContainsStringIgnoringCase('select ', $errores[0]['mensaje']);
        $this->assertStringNotContainsString('token', strtolower($errores[0]['mensaje']));

        $this->movil->update(['is_active' => true]);
        $this->assertSame(1, $resolutor->resolverVehiculo($v, $this->usuario->id));
        $this->assertSame([], $resolutor->errores());
    }

    public function test_resolver_uno_a_maquina_y_a_tanque(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $sinClave = $this->pendiente('1', '');
        $sinClave->forceFill(['vehiculo_clave' => null])->save();
        $otro = $this->pendiente('2', '15', '2026-03-02 11:00:00');

        $m = $this->resolutor()->resolverUno($sinClave, [
            'fixed_asset_id' => $this->tractor->id, 'lote_id' => $this->lote->id, 'es_todos' => false,
        ], $this->usuario->id);
        $this->assertSame('vigente', $m->estado);
        $this->assertSame($this->lote->id, $m->lote_id);
        $this->assertSame(1, $this->lineas([$m->id]));

        $t = $this->resolutor()->resolverUno($otro, ['tanque_destino_id' => $this->movil->id], $this->usuario->id);
        $this->assertSame('traspaso_salida', $t->tipo);
        $this->assertEquals(50, (float) $this->movil->fresh()->existencia_litros);

        // Ya resuelto: resolverUno explícito lo rechaza con 422.
        $this->assertNotNull($this->mensajeDe(fn () => $this->resolutor()->resolverUno($sinClave->fresh(), ['fixed_asset_id' => $this->tractor->id], $this->usuario->id), 'movimiento'));
    }

    public function test_resolver_uno_rechaza_destinos_invalidos(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $m = $this->pendiente('1', '15');

        $this->assertNotNull($this->mensajeDe(fn () => $this->resolutor()->resolverUno($m, [], $this->usuario->id), 'destino'));
        $this->assertNotNull($this->mensajeDe(fn () => $this->resolutor()->resolverUno($m, ['fixed_asset_id' => 999999], $this->usuario->id), 'fixed_asset_id'));
        $this->assertNotNull($this->mensajeDe(fn () => $this->resolutor()->resolverUno($m, ['fixed_asset_id' => $this->tractor->id, 'lote_id' => 999999], $this->usuario->id), 'lote_id'));
        $this->assertSame('por_revisar', $m->fresh()->estado);
    }
}
