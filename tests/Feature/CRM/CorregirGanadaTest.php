<?php

namespace Tests\Feature\CRM;

use App\Events\CRM\ActividadUpdated;
use App\Events\CRM\AgendaUpdated;
use App\Events\CRM\OportunidadUpdated;
use App\Models\CRM\CrmActividad;
use App\Models\CRM\CrmAgenda;
use App\Models\CRM\CrmCategoriaRechazo;
use App\Models\CRM\CrmCliente;
use App\Models\CRM\CrmConfiguracionComercial;
use App\Models\CRM\CrmCotizacion;
use App\Models\CRM\CrmMotivoRechazo;
use App\Models\CRM\CrmOportunidad;
use App\Models\CRM\CrmOportunidadAjuste;
use App\Models\CRM\CrmOportunidadProducto;
use App\Models\CRM\CrmOportunidadVenta;
use App\Models\CRM\CrmProducto;
use App\Models\CRM\CrmVendedor;
use App\Services\CRM\CompraAntesService;
use App\Services\CRM\CorreccionGanada;
use App\Services\CRM\EmbudoService;
use App\Services\CRM\PresupuestoResumenService;
use App\Services\CRM\VentaMetaService;
use App\Support\CRM\RangoDashboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesCrmFixtures;
use Tests\TestCase;

/**
 * Deshacer un error: una oportunidad marcada ganada que nunca se vendió pasa a
 * perdida conservando lo capturado (spec 2026-12-02 §6, solo con la cartera por
 * vendedor encendida).
 */
class CorregirGanadaTest extends TestCase
{
    use CreatesCrmFixtures;
    use RefreshDatabase;

    private const SOLO_GANADA = 'Solo se puede corregir una oportunidad ganada.';

    private const COBRADA = 'Ya está cobrada; pide a gerencia que regrese el cobro antes de corregir.';

    private CrmCliente $cliente;

    private CrmProducto $producto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCrmFixtures();
        $this->vendedor->update(['user_id' => $this->actingUser->id]);
        Sanctum::actingAs($this->actingUser);
        $this->otorgarPermisosCrm('oportunidades', 'oportunidades', ['ver', 'editar', 'cerrar']);
        $this->config(['clientes_por_vendedor' => true, 'cotizacion_por_caja' => true, 'moneda' => 'USD']);

        $this->cliente = CrmCliente::create([
            'empresa_id' => $this->enterprise->id, 'nombre' => 'Cliente Uno', 'estatus' => 'activo',
            'vendedor_id' => $this->vendedor->id,
        ]);
        $this->producto = CrmProducto::create([
            'empresa_id' => $this->enterprise->id, 'nombre' => 'Mango Ataulfo', 'commodity' => 'Mango', 'precio' => 30,
        ]);
    }

    private function config(array $valores): void
    {
        CrmConfiguracionComercial::paraEmpresa($this->enterprise->id)->update($valores);
    }

    private function abierta(array $atributos = []): CrmOportunidad
    {
        return CrmOportunidad::create($atributos + [
            'empresa_id' => $this->enterprise->id, 'cliente_id' => $this->cliente->id,
            'vendedor_id' => $this->vendedor->id, 'nombre' => 'Oportunidad de prueba',
            'etapa' => 'negociacion', 'monto_esperado' => 1000,
        ]);
    }

    /** Ganada por el camino normal: el observer la deja «por cobrar». */
    private function ganada(array $atributos = []): CrmOportunidad
    {
        $oportunidad = $this->abierta($atributos);
        $oportunidad->update(['etapa' => 'cerrado_ganado', 'fecha_cierre_real' => now()]);

        return $oportunidad->fresh();
    }

    /**
     * Venta vigente con dos renglones (se vende el segundo: 5,000 × 28.50) y un
     * rechazo de 100 cajas; el monto queda en 139,650.00.
     *
     * @return array{cotizacion: CrmCotizacion, venta: CrmOportunidadVenta, ajuste: CrmOportunidadAjuste}
     */
    private function conVenta(CrmOportunidad $oportunidad): array
    {
        $cotizacion = CrmCotizacion::create([
            'empresa_id' => $this->enterprise->id, 'oportunidad_id' => $oportunidad->id,
            'folio' => 'COT-'.$oportunidad->id, 'estado' => 'aprobado', 'fecha_emision' => now()->toDateString(),
            'subtotal' => 142500, 'total' => 142500, 'descuento_global_pct' => 0,
        ]);
        $linea = CrmOportunidadProducto::create([
            'oportunidad_id' => $oportunidad->id, 'cotizacion_id' => $cotizacion->id,
            'producto_id' => $this->producto->id, 'descripcion' => 'Mango Ataulfo',
            'cantidad' => 5000, 'precio_unitario' => 28.50,
        ]);
        $venta = CrmOportunidadVenta::create([
            'empresa_id' => $this->enterprise->id, 'oportunidad_id' => $oportunidad->id,
            'cotizacion_id' => $cotizacion->id, 'vigente' => true, 'descuento_global_pct' => 0,
        ]);
        $venta->renglones()->create([
            'descripcion' => 'Mango Ataulfo', 'calibre' => 'Calibre 8', 'cantidad_cotizada' => 2000,
            'precio_cotizado' => 31, 'vendido' => false,
        ]);
        $vendido = $venta->renglones()->create([
            'cotizacion_linea_id' => $linea->id, 'producto_id' => $this->producto->id,
            'descripcion' => 'Mango Ataulfo', 'calibre' => 'Calibre 9', 'cantidad_cotizada' => 5000,
            'precio_cotizado' => 28.50, 'vendido' => true, 'cantidad_vendida' => 5000, 'precio_vendido' => 28.50,
        ]);
        $ajuste = CrmOportunidadAjuste::create([
            'empresa_id' => $this->enterprise->id, 'oportunidad_id' => $oportunidad->id,
            'venta_renglon_id' => $vendido->id, 'tipo' => 'rechazo', 'cajas' => 100, 'importe' => -2850,
            'fecha' => now()->toDateString(), 'user_id' => $this->actingUser->id,
        ]);
        $oportunidad->update(['monto_esperado' => 139650]);

        return ['cotizacion' => $cotizacion, 'venta' => $venta, 'ajuste' => $ajuste->fresh()];
    }

    private function motivoDeCatalogo(): CrmMotivoRechazo
    {
        $categoria = CrmCategoriaRechazo::create(['empresa_id' => $this->enterprise->id, 'nombre' => 'Calidad']);

        return CrmMotivoRechazo::create(['categoria_id' => $categoria->id, 'nombre' => 'Madurez']);
    }

    private function evento(CrmOportunidad $oportunidad, array $atributos = []): CrmAgenda
    {
        return CrmAgenda::create($atributos + [
            'empresa_id' => $this->enterprise->id, 'vendedor_id' => $this->vendedor->id,
            'tipo' => 'llamada', 'titulo' => 'Llamar', 'fecha_inicio' => now()->addDay(),
            'fecha_fin' => now()->addDay()->addHour(), 'completado' => false,
            'entidad_type' => CrmOportunidad::class, 'entidad_id' => $oportunidad->id,
        ]);
    }

    private function corregir(CrmOportunidad $oportunidad, array $body = ['motivo_perdida' => 'Se marcó por error'])
    {
        return $this->withHeaders($this->crmHeaders())
            ->patchJson("/api/crm/oportunidades/{$oportunidad->id}/corregir-ganada", $body);
    }

    private function notas(CrmOportunidad $oportunidad): array
    {
        return CrmActividad::where('entidad_type', CrmOportunidad::class)
            ->where('entidad_id', $oportunidad->id)
            ->where('fuente', 'sistema')
            ->orderBy('id')
            ->pluck('descripcion')
            ->all();
    }

    // ── El efecto ─────────────────────────────────────────────────────────────

    public function test_corrige_su_ganada(): void
    {
        $oportunidad = $this->ganada();
        ['cotizacion' => $cotizacion, 'venta' => $venta, 'ajuste' => $ajuste] = $this->conVenta($oportunidad);
        $pendiente = $this->evento($oportunidad);
        Event::fake([OportunidadUpdated::class, AgendaUpdated::class, ActividadUpdated::class]);

        $res = $this->corregir($oportunidad)
            ->assertOk()
            ->assertJsonPath('data.etapa', 'cerrado_perdido')
            ->assertJsonPath('data.corregida_por', $this->actingUser->id)
            ->assertJsonPath('data.estado_cobro', null);
        $this->assertNotNull($res->json('data.corregida_at'));

        $despues = $oportunidad->fresh();
        $this->assertSame('cerrado_perdido', $despues->etapa);
        $this->assertSame('Se marcó por error', $despues->motivo_perdida);
        $this->assertNotNull($despues->corregida_at);
        $this->assertNotNull($despues->fecha_cierre_real);
        $this->assertNull($despues->estado_cobro);
        $this->assertNull($despues->cobro_actualizado_at);
        $this->assertNull($despues->cobro_actualizado_por);
        $this->assertSame('139650.00', $despues->monto_esperado);

        $this->assertTrue($venta->fresh()->vigente);
        $this->assertSame($ajuste->getAttributes(), $ajuste->fresh()->getAttributes());
        $this->assertSame('aprobado', $cotizacion->fresh()->estado);
        $this->assertTrue($pendiente->fresh()->completado);

        $this->assertSame(
            ['Corregida: no se vendió. Motivo: Se marcó por error. Estaba ganada por 139,650.00 USD.'],
            $this->notas($oportunidad)
        );
        $this->assertDatabaseHas('crm_oportunidad_etapas', [
            'oportunidad_id' => $oportunidad->id, 'etapa_desde' => 'cerrado_ganado',
            'etapa_hasta' => 'cerrado_perdido', 'user_id' => $this->actingUser->id,
        ]);

        Event::assertDispatched(OportunidadUpdated::class, 1);
        Event::assertDispatched(AgendaUpdated::class, 1);
        Event::assertDispatched(ActividadUpdated::class, 1);

        $this->withHeaders($this->crmHeaders())->getJson("/api/crm/oportunidades/{$oportunidad->id}/venta")
            ->assertOk()
            ->assertJsonCount(2, 'data.venta.renglones')
            ->assertJsonCount(1, 'data.ajustes')
            ->assertJsonPath('data.ajustes.0.vigente', true)
            // De solo lectura: ya no se ofrece anular.
            ->assertJsonPath('data.ajustes.0.anulable', false);
    }

    public function test_sin_venta_registrada(): void
    {
        $oportunidad = $this->ganada(['etapa' => 'prospecto']);

        $this->corregir($oportunidad)->assertOk()->assertJsonPath('data.etapa', 'cerrado_perdido');

        $this->assertSame('1000.00', $oportunidad->fresh()->monto_esperado);
    }

    public function test_con_catalogo_pide_y_guarda_el_motivo(): void
    {
        $motivo = $this->motivoDeCatalogo();
        $oportunidad = $this->ganada();

        $this->corregir($oportunidad, ['motivo_perdida' => 'Texto solo'])
            ->assertStatus(422)->assertJsonValidationErrors('motivo_rechazo_id');
        $this->assertSame('cerrado_ganado', $oportunidad->fresh()->etapa);

        $this->corregir($oportunidad, ['motivo_rechazo_id' => $motivo->id])->assertOk();

        $this->assertSame($motivo->id, $oportunidad->fresh()->motivo_rechazo_id);
        $this->assertNull($oportunidad->fresh()->motivo_perdida);
        $this->assertSame(
            ['Corregida: no se vendió. Motivo: Calidad › Madurez. Estaba ganada por 1,000.00 USD.'],
            $this->notas($oportunidad)
        );
    }

    public function test_sin_catalogo_el_motivo_es_obligatorio(): void
    {
        $oportunidad = $this->ganada();

        $this->corregir($oportunidad, [])->assertStatus(422)->assertJsonValidationErrors('motivo_perdida');

        $this->assertSame('cerrado_ganado', $oportunidad->fresh()->etapa);
        $this->assertSame([], $this->notas($oportunidad));
    }

    // ── Bloqueos ──────────────────────────────────────────────────────────────

    public function test_dos_veces_422(): void
    {
        $oportunidad = $this->ganada();
        $this->corregir($oportunidad)->assertOk();

        $this->corregir($oportunidad)->assertStatus(422)->assertJsonPath('message', self::SOLO_GANADA);

        $this->assertCount(1, $this->notas($oportunidad));
    }

    public function test_abierta_o_perdida_422(): void
    {
        foreach (['propuesta', 'cerrado_perdido'] as $etapa) {
            $oportunidad = $this->abierta(['etapa' => $etapa]);

            // El estado se revisa antes que el motivo.
            $this->corregir($oportunidad, [])->assertStatus(422)->assertJsonPath('message', self::SOLO_GANADA);

            $this->assertSame($etapa, $oportunidad->fresh()->etapa);
        }
    }

    public function test_cobrada_422(): void
    {
        $oportunidad = $this->ganada();
        $oportunidad->update(['estado_cobro' => 'cobrada']);

        $this->corregir($oportunidad, [])->assertStatus(422)->assertJsonPath('message', self::COBRADA);
        $this->assertSame('cerrado_ganado', $oportunidad->fresh()->etapa);

        $oportunidad->update(['estado_cobro' => 'rechazada']);
        $this->corregir($oportunidad)->assertOk();
    }

    /** Lo que cambió entre la lectura y el candado manda: no se corrige con datos viejos. */
    public function test_se_revalida_bajo_el_candado(): void
    {
        $oportunidad = $this->ganada();
        CrmOportunidad::whereKey($oportunidad->id)->update(['estado_cobro' => 'cobrada']);

        try {
            app(CorreccionGanada::class)->corregir($oportunidad, ['motivo_perdida' => 'x'], $this->actingUser);
            $this->fail('Debía rechazar la ya cobrada.');
        } catch (ValidationException $e) {
            $this->assertSame(self::COBRADA, $e->getMessage());
        }

        $this->assertSame('cerrado_ganado', $oportunidad->fresh()->etapa);
    }

    public function test_ajena_403(): void
    {
        $otro = CrmVendedor::create([
            'empresa_id' => $this->enterprise->id, 'nombre' => 'Otro', 'email' => 'otro@example.com', 'activo' => true,
        ]);
        $oportunidad = $this->ganada(['vendedor_id' => $otro->id]);

        $this->corregir($oportunidad)->assertForbidden()
            ->assertJsonPath('message', 'No puedes modificar las oportunidades de otro vendedor.');

        $this->assertSame('cerrado_ganado', $oportunidad->fresh()->etapa);

        // Gerencia (equipo) sí puede.
        $this->otorgarPermisosCrm('oportunidades', 'oportunidades', ['equipo']);
        $this->corregir($oportunidad)->assertOk();
    }

    public function test_sin_cerrar_403(): void
    {
        \App\Models\UserSubmodulePermission::where('user_id', $this->actingUser->id)
            ->whereHas('permissionType', fn ($q) => $q->where('slug', 'cerrar'))
            ->delete();
        $oportunidad = $this->ganada();

        $this->corregir($oportunidad)->assertForbidden()
            ->assertJsonPath('message', 'No tienes permiso para cerrar oportunidades.');

        $this->assertSame('cerrado_ganado', $oportunidad->fresh()->etapa);
    }

    public function test_apagado_404(): void
    {
        $this->config(['clientes_por_vendedor' => false]);
        $oportunidad = $this->ganada();

        $this->corregir($oportunidad)->assertNotFound();

        $this->assertSame('cerrado_ganado', $oportunidad->fresh()->etapa);
    }

    public function test_de_otra_empresa_404(): void
    {
        $otra = $this->crearOtraEmpresa();
        $this->otorgarAccesoA($otra);
        $oportunidad = $this->ganada();

        $this->withHeaders($this->crmHeaders($otra->id))
            ->patchJson("/api/crm/oportunidades/{$oportunidad->id}/corregir-ganada", ['motivo_perdida' => 'x'])
            ->assertNotFound();
    }

    /** Una corregida es una perdida: nada de lo que escribe venta, ajustes o cobro la acepta. */
    public function test_corregida_ya_no_admite_venta_ajustes_ni_cobro(): void
    {
        $this->otorgarPermisosCrm('oportunidades', 'oportunidades', ['cobro']);
        $this->otorgarPermisosCrm('cotizaciones', 'cotizaciones', ['ver', 'crear', 'editar', 'cerrar']);
        $motivo = $this->motivoDeCatalogo();
        $oportunidad = $this->ganada();
        ['cotizacion' => $cotizacion, 'venta' => $venta, 'ajuste' => $ajuste] = $this->conVenta($oportunidad);
        $this->corregir($oportunidad, ['motivo_rechazo_id' => $motivo->id])->assertOk();
        $otra = CrmCotizacion::create([
            'empresa_id' => $this->enterprise->id, 'oportunidad_id' => $oportunidad->id, 'folio' => 'COT-OTRA',
            'estado' => 'enviado', 'fecha_emision' => now()->toDateString(), 'subtotal' => 1, 'total' => 1,
            'descuento_global_pct' => 0,
        ]);
        $antes = $oportunidad->fresh()->getAttributes();
        $base = "/api/crm/oportunidades/{$oportunidad->id}";
        $api = fn () => $this->withHeaders($this->crmHeaders());
        $sinVenta = 'Esta oportunidad no tiene una venta registrada.';

        $api()->postJson("{$base}/ajustes", [
            'venta_renglon_id' => $ajuste->venta_renglon_id, 'tipo' => 'rechazo', 'cajas' => 1,
            'motivo_rechazo_id' => $motivo->id,
        ])->assertStatus(422)->assertJsonPath('message', $sinVenta);
        $api()->postJson("{$base}/ajustes/{$ajuste->id}/anular", ['motivo' => 'x'])
            ->assertStatus(422)->assertJsonPath('message', $sinVenta);
        $api()->postJson("/api/crm/cotizaciones/{$otra->id}/venta", ['renglones' => []])
            ->assertStatus(422)
            ->assertJsonPath('message', 'La oportunidad está cerrada como perdida; no se puede registrar lo vendido.');
        $api()->patchJson("{$base}/cobro", ['estado' => 'cobrada'])->assertStatus(422)->assertJsonValidationErrors('estado');
        $api()->patchJson("{$base}/cambiar-etapa", ['etapa' => 'cerrado_ganado', 'forzar' => true])->assertStatus(422);
        $api()->postJson("{$base}/cotizaciones", [])->assertStatus(422);

        $this->assertSame($antes, $oportunidad->fresh()->getAttributes());
        $this->assertSame(1, CrmOportunidadAjuste::where('oportunidad_id', $oportunidad->id)->count());
        $this->assertNull($ajuste->fresh()->anulado_at);
        $this->assertSame(1, CrmOportunidadVenta::where('oportunidad_id', $oportunidad->id)->count());
        $this->assertSame($venta->id, $cotizacion->oportunidad->ventaVigente->id);
    }

    // ── Lo que deja de contar ─────────────────────────────────────────────────

    public function test_meta_deja_de_contar(): void
    {
        $oportunidad = $this->ganada();
        $this->conVenta($oportunidad);
        $this->ganada(['nombre' => 'La que sí se vendió']);
        $meta = fn () => app(VentaMetaService::class)->para(
            $this->enterprise->id, $this->vendedor->id, now()->startOfMonth(), now()->endOfMonth()
        );
        $antes = $meta();
        $this->assertEquals(143500, $antes['vendido'] + 0);

        $this->corregir($oportunidad)->assertOk();

        $despues = $meta();
        $this->assertEquals(142500, $antes['vendido'] - $despues['vendido']);
        $this->assertEquals(1000, $despues['firme']);
        $this->assertSame(0, $despues['cajasRechazadas']);
    }

    public function test_presupuesto_deja_de_contar_lo_cotizado(): void
    {
        $oportunidad = $this->ganada();
        $this->conVenta($oportunidad);
        $resumen = fn () => app(PresupuestoResumenService::class)->resumenMensual(
            $this->enterprise->id, $this->vendedor->id, now()->month, now()->year
        );
        $this->assertEquals(142500, $resumen()['montoCotizado']);

        $this->corregir($oportunidad)->assertOk();

        $this->assertEquals(0, $resumen()['montoCotizado']);
        $this->assertEquals(0, $resumen()['montoEsperado']);
    }

    public function test_compro_antes_deja_de_ofrecer_lo_no_vendido(): void
    {
        $oportunidad = $this->ganada();
        $this->conVenta($oportunidad);
        $nueva = $this->abierta(['nombre' => 'Nueva']);
        $comprados = fn () => app(CompraAntesService::class)->para($nueva)->pluck('id')->all();
        $this->assertSame([$this->producto->id], $comprados());

        $this->corregir($oportunidad)->assertOk();

        $this->assertSame([], $comprados());
    }

    /** En el embudo cuenta como perdida «sin registro», igual en la cifra y en su detalle. */
    public function test_embudo_cuadra_la_cifra_con_el_detalle(): void
    {
        $oportunidad = $this->ganada();
        $this->corregir($oportunidad)->assertOk();
        $embudos = app(EmbudoService::class);
        $mes = RangoDashboard::desdePeriodo('mes_actual');

        $conversion = $embudos->conversion($this->enterprise->id, null, $mes);
        $detalle = $embudos->detalle($this->enterprise->id, null, $mes, 'perdidas', 'sin_registro');

        $this->assertSame(0, $conversion['ganadas']);
        $this->assertSame(1, $conversion['perdidasSinRegistro']);
        $this->assertSame([$oportunidad->id], array_column($detalle['items'], 'id'));
    }

    // ── Respuestas ────────────────────────────────────────────────────────────

    public function test_mi_dia_trae_la_marca(): void
    {
        $this->otorgarPermisosCrm('mi-dia', 'mi-dia', ['ver']);
        $oportunidad = $this->ganada();
        $detalle = fn () => $this->withHeaders($this->crmHeaders())
            ->getJson("/api/crm/mi-dia/oportunidades/{$oportunidad->id}")->assertOk();
        $detalle()->assertJsonPath('data.oportunidad.corregida_at', null);

        $this->corregir($oportunidad)->assertOk();

        $this->assertNotNull($detalle()->json('data.oportunidad.corregida_at'));
    }

    public function test_ingles(): void
    {
        $this->actingUser->forceFill(['idioma' => 'en'])->save();
        $oportunidad = $this->ganada();
        $oportunidad->update(['estado_cobro' => 'cobrada']);

        $this->corregir($oportunidad)->assertStatus(422)
            ->assertJsonPath('message', 'It is already collected; ask management to revert the collection before correcting.');

        $this->corregir($this->abierta())->assertStatus(422)
            ->assertJsonPath('message', 'Only a won deal can be corrected.');

        // La nota guardada siempre va en español.
        $oportunidad->update(['estado_cobro' => 'por_cobrar']);
        $this->corregir($oportunidad)->assertOk();
        $this->assertStringStartsWith('Corregida: no se vendió.', $this->notas($oportunidad)[0]);
    }

    public function test_la_migracion_se_puede_repetir(): void
    {
        (require base_path('database/migrations/2026_12_02_120000_add_corregida_to_crm_oportunidades.php'))->up();

        $this->assertTrue(Schema::hasColumns('crm_oportunidades', ['corregida_at', 'corregida_por']));
    }
}
