<?php

namespace Tests\Feature\CRM;

use App\Events\CRM\CotizacionUpdated;
use App\Events\CRM\OportunidadUpdated;
use App\Models\CRM\CrmActividad;
use App\Models\CRM\CrmCategoriaRechazo;
use App\Models\CRM\CrmCliente;
use App\Models\CRM\CrmConfiguracionComercial;
use App\Models\CRM\CrmCotizacion;
use App\Models\CRM\CrmMotivoRechazo;
use App\Models\CRM\CrmOportunidad;
use App\Models\CRM\CrmOportunidadVenta;
use App\Models\CRM\CrmProducto;
use App\Models\CRM\CrmVendedor;
use App\Models\SubmodulePermissionType;
use App\Models\UserSubmodulePermission;
use App\Services\CRM\EmbudoService;
use App\Services\CRM\VentaMetaService;
use App\Support\CRM\RangoDashboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesCrmFixtures;
use Tests\TestCase;

/**
 * Regresar o reabrir la etapa de una oportunidad (spec 2026-12-13, solo con la
 * cartera por vendedor encendida).
 */
class RegresarEtapaTest extends TestCase
{
    use CreatesCrmFixtures;
    use RefreshDatabase;

    private const COBRADA = 'Ya está cobrada; pide a gerencia que regrese el cobro antes de corregir.';

    private CrmCliente $cliente;

    private CrmProducto $producto;

    private CrmMotivoRechazo $motivo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCrmFixtures();
        $this->vendedor->update(['user_id' => $this->actingUser->id]);
        Sanctum::actingAs($this->actingUser);
        $this->otorgarPermisosCrm('oportunidades', 'oportunidades', ['ver', 'editar', 'cerrar']);
        $this->otorgarPermisosCrm('cotizaciones', 'cotizaciones', ['ver', 'crear', 'editar']);
        CrmConfiguracionComercial::paraEmpresa($this->enterprise->id)
            ->update(['clientes_por_vendedor' => true, 'cotizacion_por_caja' => true, 'moneda' => 'USD']);

        $this->cliente = CrmCliente::create([
            'empresa_id' => $this->enterprise->id, 'nombre' => 'Cliente Uno', 'estatus' => 'activo',
            'vendedor_id' => $this->vendedor->id,
        ]);
        $this->producto = CrmProducto::create([
            'empresa_id' => $this->enterprise->id, 'nombre' => 'Mango Ataulfo', 'commodity' => 'Mango', 'precio' => 30,
        ]);
        $categoria = CrmCategoriaRechazo::create(['empresa_id' => $this->enterprise->id, 'nombre' => 'Calidad']);
        $this->motivo = CrmMotivoRechazo::create(['categoria_id' => $categoria->id, 'nombre' => 'Madurez']);
    }

    private function abierta(array $atributos = []): CrmOportunidad
    {
        return CrmOportunidad::create($atributos + [
            'empresa_id' => $this->enterprise->id, 'cliente_id' => $this->cliente->id,
            'vendedor_id' => $this->vendedor->id, 'nombre' => 'Oportunidad de prueba',
            'etapa' => 'negociacion', 'monto_esperado' => 1000,
        ]);
    }

    /** Cotización de 100 cajas a 10.00 = 1,000.00, sin enviar. */
    private function cotizacion(CrmOportunidad $oportunidad): CrmCotizacion
    {
        $id = $this->withHeaders($this->crmHeaders())
            ->postJson("/api/crm/oportunidades/{$oportunidad->id}/cotizaciones", [
                'fecha_emision' => now()->toDateString(),
                'lineas' => [['producto_id' => $this->producto->id, 'cantidad' => 100, 'precio_unitario' => 10]],
            ])->assertCreated()->json('data.id');

        return CrmCotizacion::findOrFail($id);
    }

    private function registrarVenta(CrmCotizacion $c, bool $vendido = true, int $cajas = 80)
    {
        $linea = $c->lineas()->value('id');
        $renglon = $vendido
            ? ['linea_id' => $linea, 'vendido' => true, 'cantidad' => $cajas, 'precio' => 10]
            : ['linea_id' => $linea, 'vendido' => false, 'motivo_rechazo_id' => $this->motivo->id];

        return $this->withHeaders($this->crmHeaders())
            ->postJson("/api/crm/cotizaciones/{$c->id}/venta", ['renglones' => [$renglon]]);
    }

    private function regresar(CrmOportunidad $o, string $etapa = 'negociacion', ?string $motivo = 'Me equivoqué')
    {
        return $this->withHeaders($this->crmHeaders())
            ->patchJson("/api/crm/oportunidades/{$o->id}/regresar-etapa", ['etapa' => $etapa, 'motivo' => $motivo]);
    }

    private function meta(): array
    {
        $rango = RangoDashboard::desdePeriodo('mes_actual');

        return app(VentaMetaService::class)->para($this->enterprise->id, $this->vendedor->id, $rango->inicio, $rango->fin);
    }

    public function test_una_etapa_abierta_solo_cambia_de_etapa_y_deja_nota(): void
    {
        $o = $this->abierta();

        $this->regresar($o, 'calificado')
            ->assertOk()
            ->assertJsonPath('data.etapa', 'calificado');

        $o->refresh();
        $this->assertSame('calificado', $o->etapa);
        $this->assertEquals(1000.0, (float) $o->monto_esperado);
        $this->assertDatabaseHas('crm_oportunidad_etapas', [
            'oportunidad_id' => $o->id, 'etapa_desde' => 'negociacion', 'etapa_hasta' => 'calificado',
        ]);
        $nota = CrmActividad::where('entidad_id', $o->id)->where('fuente', 'sistema')->firstOrFail();
        $this->assertSame('Etapa cambiada de Negociación a Calificado. Motivo: Me equivoqué.', $nota->descripcion);
    }

    public function test_reabrir_una_ganada_deshace_la_venta_y_permite_registrarla_otra_vez(): void
    {
        $o = $this->abierta();
        $c = $this->cotizacion($o);
        $this->registrarVenta($c)->assertOk();
        $this->assertEquals(800.0, (float) $o->fresh()->monto_esperado);

        Event::fake([OportunidadUpdated::class, CotizacionUpdated::class]);
        $this->regresar($o)->assertOk()->assertJsonPath('data.etapa', 'negociacion');
        Event::assertDispatched(OportunidadUpdated::class);
        Event::assertDispatched(CotizacionUpdated::class);

        $o->refresh();
        $this->assertSame('negociacion', $o->etapa);
        $this->assertNull($o->fecha_cierre_real);
        $this->assertNull($o->estado_cobro);
        $this->assertNull($o->cobro_actualizado_at);
        $this->assertEquals(1000.0, (float) $o->monto_esperado);
        $this->assertSame('enviado', $c->fresh()->estado);
        $this->assertSame(0, CrmOportunidadVenta::where('oportunidad_id', $o->id)->where('vigente', true)->count());
        $this->assertSame(1, CrmOportunidadVenta::where('oportunidad_id', $o->id)->count());
        $this->assertStringContainsString(
            'Estaba ganada por 800.00 USD.',
            CrmActividad::where('entidad_id', $o->id)->where('descripcion', 'like', 'Etapa cambiada%')->value('descripcion'),
        );

        $this->registrarVenta($c->fresh(), true, 50)->assertOk();
        $this->assertEquals(500.0, (float) $o->fresh()->monto_esperado);
    }

    public function test_reabrir_una_perdida_por_no_vender_nada_recupera_la_cotizacion(): void
    {
        $o = $this->abierta();
        $c = $this->cotizacion($o);
        $this->registrarVenta($c, false)->assertOk();
        $this->assertSame('cerrado_perdido', $o->fresh()->etapa);

        $this->regresar($o, 'propuesta')->assertOk();

        $o->refresh();
        $this->assertSame('propuesta', $o->etapa);
        $this->assertNull($o->motivo_perdida);
        $this->assertNull($o->motivo_rechazo_id);
        $this->assertNull($o->fecha_cierre_real);
        $this->assertSame('enviado', $c->fresh()->estado);
        $this->assertStringContainsString(
            'Estaba perdida: Calidad › Madurez',
            CrmActividad::where('entidad_id', $o->id)->where('descripcion', 'like', 'Etapa cambiada%')->value('descripcion'),
        );
    }

    public function test_reabrir_una_corregida_quita_la_marca_y_la_aprobada(): void
    {
        $o = $this->abierta();
        $c = $this->cotizacion($o);
        $this->registrarVenta($c)->assertOk();
        $this->withHeaders($this->crmHeaders())
            ->patchJson("/api/crm/oportunidades/{$o->id}/corregir-ganada", ['motivo_rechazo_id' => $this->motivo->id])
            ->assertOk();

        $this->regresar($o)->assertOk();

        $o->refresh();
        $this->assertNull($o->corregida_at);
        $this->assertNull($o->corregida_por);
        $this->assertSame('enviado', $c->fresh()->estado);
        $this->assertSame(0, CrmOportunidadVenta::where('oportunidad_id', $o->id)->where('vigente', true)->count());
    }

    public function test_una_cobrada_no_se_regresa(): void
    {
        $o = $this->abierta();
        $this->registrarVenta($this->cotizacion($o))->assertOk();
        $o->fresh()->update(['estado_cobro' => 'cobrada']);

        $this->regresar($o)->assertStatus(422)->assertJsonPath('errors.etapa.0', self::COBRADA);

        $this->assertSame('cerrado_ganado', $o->fresh()->etapa);
    }

    public function test_la_reabierta_deja_de_contar_en_la_meta_y_en_el_embudo(): void
    {
        $o = $this->abierta();
        $this->registrarVenta($this->cotizacion($o))->assertOk();
        $this->assertEquals(800.0, $this->meta()['firme']);

        $this->regresar($o, 'prospecto')->assertOk();

        $this->assertEquals(0.0, $this->meta()['firme']);
        $embudo = app(EmbudoService::class)->conversion($this->enterprise->id, null, RangoDashboard::desdePeriodo('mes_actual'));
        $this->assertSame(0, $embudo['ganadas']);
    }

    public function test_valida_etapa_y_motivo(): void
    {
        $o = $this->abierta();

        $this->regresar($o, 'negociacion')->assertStatus(422)->assertJsonValidationErrors(['etapa']);
        $this->regresar($o, 'cerrado_ganado')->assertStatus(422)->assertJsonValidationErrors(['etapa']);
        $this->regresar($o, 'cerrado_perdido')->assertStatus(422)->assertJsonValidationErrors(['etapa']);
        $this->regresar($o, 'propuesta', '   ')->assertStatus(422)->assertJsonValidationErrors(['motivo']);
        $this->regresar($o, 'propuesta', str_repeat('a', 1001))->assertStatus(422)->assertJsonValidationErrors(['motivo']);

        $this->assertSame('negociacion', $o->fresh()->etapa);
    }

    public function test_salir_de_ganada_exige_cerrar_y_una_abierta_solo_editar(): void
    {
        $ganada = $this->abierta();
        $this->registrarVenta($this->cotizacion($ganada))->assertOk();
        $abierta = $this->abierta();
        UserSubmodulePermission::where('user_id', $this->actingUser->id)
            ->whereIn('permission_type_id', SubmodulePermissionType::where('slug', 'cerrar')->select('id'))
            ->update(['is_granted' => false]);

        $this->regresar($ganada)->assertForbidden();
        $this->assertSame('cerrado_ganado', $ganada->fresh()->etapa);
        $this->regresar($abierta, 'calificado')->assertOk();
    }

    public function test_la_de_otro_vendedor_da_403(): void
    {
        $otro = CrmVendedor::create(['empresa_id' => $this->enterprise->id, 'nombre' => 'Otro', 'activo' => true]);
        $o = $this->abierta(['vendedor_id' => $otro->id]);

        $this->regresar($o, 'calificado')->assertForbidden();

        $this->assertSame('negociacion', $o->fresh()->etapa);
    }

    public function test_sin_el_interruptor_responde_404(): void
    {
        $o = $this->abierta();
        CrmConfiguracionComercial::paraEmpresa($this->enterprise->id)->update(['clientes_por_vendedor' => false]);

        $this->regresar($o, 'calificado')->assertNotFound();
    }
}
