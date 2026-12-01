<?php

namespace Tests\Feature\CRM;

use App\Events\CRM\ActividadUpdated;
use App\Events\CRM\CotizacionUpdated;
use App\Events\CRM\OportunidadUpdated;
use App\Models\ActivityLog;
use App\Models\CRM\CrmActividad;
use App\Models\CRM\CrmCliente;
use App\Models\CRM\CrmConfiguracionComercial;
use App\Models\CRM\CrmCotizacion;
use App\Models\CRM\CrmCotizacionVersion;
use App\Models\CRM\CrmOportunidad;
use App\Models\CRM\CrmProducto;
use App\Support\CRM\IdiomaCrm;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesCrmFixtures;
use Tests\TestCase;

/** Idioma por petición del CRM (es|en) e idioma propio de la cotización (spec 2026-11-30). */
class IdiomaCrmTest extends TestCase
{
    use CreatesCrmFixtures;
    use RefreshDatabase;

    private CrmCliente $cliente;

    private CrmOportunidad $oportunidad;

    private CrmProducto $producto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCrmFixtures();
        Sanctum::actingAs($this->actingUser);

        $this->cliente = CrmCliente::create([
            'empresa_id' => $this->enterprise->id, 'nombre' => 'Cliente Uno', 'estatus' => 'activo',
            'vendedor_id' => $this->vendedor->id,
        ]);
        $this->oportunidad = CrmOportunidad::create([
            'empresa_id' => $this->enterprise->id, 'cliente_id' => $this->cliente->id,
            'vendedor_id' => $this->vendedor->id, 'nombre' => 'Oportunidad de prueba',
        ]);
        $this->producto = CrmProducto::create([
            'empresa_id' => $this->enterprise->id, 'nombre' => 'Aguacate Hass', 'commodity' => 'Aguacate', 'precio' => 250,
        ]);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        IdiomaCrm::establecer('es');
    }

    private function usuarioEn(string $idioma): void
    {
        $this->actingUser->forceFill(['idioma' => $idioma])->save();
    }

    private function asignarVendedor(): TestResponse
    {
        return $this->withHeaders($this->crmHeaders())
            ->patchJson("/api/crm/clientes/{$this->cliente->id}/asignar-vendedor", ['vendedor_id' => $this->vendedor->id]);
    }

    private function payloadCotizacion(array $extra = []): array
    {
        return array_merge([
            'fecha_emision' => now()->toDateString(),
            'lineas' => [[
                'producto_id' => $this->producto->id, 'calibre' => 'Calibre 8',
                'presentacion' => 'Caja 8.85 LBS', 'cantidad' => 2, 'precio_unitario' => 250,
            ]],
        ], $extra);
    }

    private function postCotizacion(array $extra = []): TestResponse
    {
        return $this->withHeaders($this->crmHeaders())
            ->postJson("/api/crm/oportunidades/{$this->oportunidad->id}/cotizaciones", $this->payloadCotizacion($extra));
    }

    private function crearCotizacion(array $extra = []): CrmCotizacion
    {
        return CrmCotizacion::findOrFail($this->postCotizacion($extra)->assertCreated()->json('data.id'));
    }

    private function patchIdioma(CrmCotizacion $cotizacion, array $cuerpo): TestResponse
    {
        return $this->withHeaders($this->crmHeaders())
            ->patchJson("/api/crm/cotizaciones/{$cotizacion->id}/idioma", $cuerpo);
    }

    // ── IdiomaCrm ─────────────────────────────────────────────────────────

    public function test_t_traduce_solo_en_ingles_y_cae_al_espanol_si_falta_la_llave(): void
    {
        $es = 'No tienes permiso para crear clientes.';

        $this->assertSame('es', IdiomaCrm::actual());
        $this->assertSame($es, IdiomaCrm::t($es));

        IdiomaCrm::establecer('en');
        $this->assertSame('en', IdiomaCrm::actual());
        $this->assertSame("You don't have permission to create customers.", IdiomaCrm::t($es));
        $this->assertSame('Texto sin traducción', IdiomaCrm::t('Texto sin traducción'));

        IdiomaCrm::establecer('fr');
        $this->assertSame('es', IdiomaCrm::actual());
        $this->assertSame($es, IdiomaCrm::t($es));
    }

    public function test_t_reemplaza_marcadores_empezando_por_la_clave_mas_larga(): void
    {
        foreach (['es', 'en'] as $idioma) {
            IdiomaCrm::establecer($idioma);
            $this->assertSame(
                'Folio A-1 de 3, otra vez 3',
                IdiomaCrm::t('Folio :folio de :n, otra vez :n', ['n' => 3, 'folio' => 'A-1']),
            );
            $this->assertSame(
                'corto 1 largo 2',
                IdiomaCrm::t('corto :n largo :nombre', ['n' => 1, 'nombre' => 2]),
            );
        }
    }

    // ── Middleware del CRM ────────────────────────────────────────────────

    public function test_usuario_en_ingles_recibe_el_403_del_crm_en_ingles(): void
    {
        $this->usuarioEn('en');

        $this->asignarVendedor()
            ->assertForbidden()
            ->assertJsonPath('message', "You don't have permission to assign a sales rep to customers.");
    }

    public function test_con_token_real_el_idioma_se_toma_despues_de_autenticar(): void
    {
        $this->usuarioEn('en');
        $token = $this->actingUser->createToken('prueba')->plainTextToken;
        // Sin el usuario puesto por Sanctum::actingAs: como llega en producción.
        auth()->forgetGuards();
        auth()->shouldUse('web');

        $this->withToken($token)->asignarVendedor()
            ->assertForbidden()
            ->assertJsonPath('message', "You don't have permission to assign a sales rep to customers.");
    }

    public function test_usuario_en_espanol_recibe_el_mismo_texto_de_hoy(): void
    {
        $this->usuarioEn('es');

        $this->asignarVendedor()
            ->assertForbidden()
            ->assertJsonPath('message', 'No tienes permiso para asignar vendedor a clientes.');
    }

    public function test_el_idioma_no_se_filtra_fuera_del_crm(): void
    {
        $this->usuarioEn('en');

        // Petición que termina en excepción.
        $this->asignarVendedor()->assertForbidden()
            ->assertJsonPath('message', "You don't have permission to assign a sales rep to customers.");
        $this->assertSame('es', IdiomaCrm::actual());

        // Petición que termina bien.
        $this->otorgarTodosLosPermisosCrm();
        $this->asignarVendedor()->assertOk();
        $this->assertSame('es', IdiomaCrm::actual());
    }

    public function test_solo_las_rutas_del_crm_fijan_el_idioma(): void
    {
        $rutas = collect(app('router')->getRoutes()->getRoutes());
        $conIdioma = $rutas->filter(fn ($ruta) => in_array('idioma.crm', $ruta->gatherMiddleware(), true));

        $this->assertNotEmpty($conIdioma);
        foreach ($conIdioma as $ruta) {
            $this->assertStringStartsWith('api/crm/', $ruta->uri());
        }

        $sinIdioma = $rutas
            ->filter(fn ($ruta) => str_starts_with($ruta->uri(), 'api/crm/'))
            ->reject(fn ($ruta) => in_array('idioma.crm', $ruta->gatherMiddleware(), true))
            ->map(fn ($ruta) => $ruta->uri())
            ->values()
            ->all();

        // El callback público de Outlook (routes/api.php) no tiene usuario autenticado.
        $this->assertSame(['api/crm/integraciones/outlook/callback'], $sinIdioma);
    }

    // ── Idioma de la cotización ───────────────────────────────────────────

    public function test_cotizacion_nueva_toma_el_idioma_del_usuario(): void
    {
        $this->otorgarTodosLosPermisosCrm();
        $this->usuarioEn('en');

        $res = $this->postCotizacion()->assertCreated()->assertJsonPath('data.idioma', 'en');
        $this->assertDatabaseHas('crm_cotizaciones', ['id' => $res->json('data.id'), 'idioma' => 'en']);

        // Un `idioma` nulo cuenta como no enviado.
        $this->postCotizacion(['idioma' => null])->assertCreated()->assertJsonPath('data.idioma', 'en');
    }

    public function test_cotizacion_respeta_el_idioma_enviado(): void
    {
        $this->otorgarTodosLosPermisosCrm();

        $this->usuarioEn('en');
        $this->postCotizacion(['idioma' => 'es'])->assertCreated()->assertJsonPath('data.idioma', 'es');

        $this->usuarioEn('es');
        $this->postCotizacion(['idioma' => 'en'])->assertCreated()->assertJsonPath('data.idioma', 'en');

        $this->postCotizacion(['idioma' => 'fr'])->assertStatus(422)->assertJsonValidationErrors('idioma');
    }

    public function test_editar_conserva_el_idioma_si_no_llega(): void
    {
        $this->otorgarTodosLosPermisosCrm();
        $c = $this->crearCotizacion(['idioma' => 'en']);
        $url = "/api/crm/cotizaciones/{$c->id}";

        $this->withHeaders($this->crmHeaders())->putJson($url, ['notas' => 'Cambio'])
            ->assertOk()->assertJsonPath('data.idioma', 'en');
        $this->withHeaders($this->crmHeaders())->putJson($url, ['notas' => 'Otro', 'idioma' => null])
            ->assertOk()->assertJsonPath('data.idioma', 'en');
        $this->withHeaders($this->crmHeaders())->putJson($url, ['idioma' => 'es'])
            ->assertOk()->assertJsonPath('data.idioma', 'es');
        $this->withHeaders($this->crmHeaders())->putJson($url, ['idioma' => 'fr'])
            ->assertStatus(422)->assertJsonValidationErrors('idioma');

        $this->assertSame('es', $c->fresh()->idioma);
    }

    public function test_el_idioma_va_en_lista_detalle_y_versiones_y_la_nueva_version_lo_conserva(): void
    {
        $this->otorgarTodosLosPermisosCrm();
        CrmConfiguracionComercial::paraEmpresa($this->enterprise->id)->update(['cotizacion_por_caja' => true]);
        $c = $this->crearCotizacion(['idioma' => 'en']);

        $this->withHeaders($this->crmHeaders())->patchJson("/api/crm/cotizaciones/{$c->id}/enviar")
            ->assertOk()->assertJsonPath('data.idioma', 'en');
        $this->withHeaders($this->crmHeaders())
            ->putJson("/api/crm/cotizaciones/{$c->id}", ['notas' => 'Cambio', 'motivo_cambio' => 'Precio'])
            ->assertOk()->assertJsonPath('data.idioma', 'en');

        $this->withHeaders($this->crmHeaders())->getJson('/api/crm/cotizaciones')
            ->assertOk()->assertJsonPath('data.0.idioma', 'en');
        $this->withHeaders($this->crmHeaders())->getJson("/api/crm/oportunidades/{$this->oportunidad->id}/cotizaciones")
            ->assertOk()->assertJsonPath('data.0.idioma', 'en');
        $this->withHeaders($this->crmHeaders())->getJson("/api/crm/cotizaciones/{$c->id}")
            ->assertOk()->assertJsonPath('data.idioma', 'en');
        $this->withHeaders($this->crmHeaders())->getJson("/api/crm/cotizaciones/{$c->id}/versiones")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.idioma', 'en')
            ->assertJsonPath('data.1.idioma', 'en');
    }

    public function test_patch_idioma_cambia_sin_importar_el_estado(): void
    {
        $this->otorgarTodosLosPermisosCrm();
        $c = $this->crearCotizacion();
        $esperado = 'es';

        foreach (['borrador', 'enviado', 'aprobado', 'rechazado', 'superado'] as $estado) {
            DB::table('crm_cotizaciones')->where('id', $c->id)->update(['estado' => $estado]);
            $esperado = $esperado === 'es' ? 'en' : 'es';

            $this->patchIdioma($c, ['idioma' => $esperado])
                ->assertOk()
                ->assertJsonPath('data.id', $c->id)
                ->assertJsonPath('data.estado', $estado)
                ->assertJsonPath('data.idioma', $esperado);
            $this->assertDatabaseHas('crm_cotizaciones', ['id' => $c->id, 'estado' => $estado, 'idioma' => $esperado]);
        }
    }

    public function test_patch_idioma_deja_la_auditoria_estandar_sin_version_ni_actividad_ni_difusion(): void
    {
        $this->otorgarTodosLosPermisosCrm();
        CrmConfiguracionComercial::paraEmpresa($this->enterprise->id)->update(['cotizacion_por_caja' => true]);
        $c = $this->crearCotizacion();
        $this->withHeaders($this->crmHeaders())->patchJson("/api/crm/cotizaciones/{$c->id}/enviar")->assertOk();

        $versiones = CrmCotizacionVersion::count();
        $ultimoRegistro = (int) ActivityLog::max('id');
        $actividades = CrmActividad::count();
        Event::fake([CotizacionUpdated::class, OportunidadUpdated::class, ActividadUpdated::class]);

        $this->patchIdioma($c, ['idioma' => 'en'])->assertOk();

        // Solo la fila de auditoría de cualquier edición (trait Loggable).
        $registros = ActivityLog::where('id', '>', $ultimoRegistro)->get();
        $this->assertCount(1, $registros);
        $registro = $registros->first();
        $this->assertSame('update', $registro->action);
        $this->assertSame('CrmCotizacion', $registro->model);
        $this->assertSame($c->id, (int) $registro->model_id);
        $this->assertSame($this->actingUser->id, (int) $registro->user_id);
        $this->assertSame('es', $registro->old_values['idioma']);
        $this->assertSame('en', $registro->new_values['idioma']);

        $this->assertSame($versiones, CrmCotizacionVersion::count());
        $this->assertSame($actividades, CrmActividad::count());
        Event::assertNotDispatched(CotizacionUpdated::class);
        Event::assertNotDispatched(OportunidadUpdated::class);
        Event::assertNotDispatched(ActividadUpdated::class);
    }

    public function test_patch_idioma_exige_editar(): void
    {
        $this->otorgarPermisosCrm('cotizaciones', 'cotizaciones', ['ver', 'crear']);
        $this->otorgarPermisosCrm('oportunidades', 'oportunidades', ['ver', 'equipo']);
        $c = $this->crearCotizacion();

        $this->patchIdioma($c, ['idioma' => 'en'])
            ->assertForbidden()
            ->assertJsonPath('message', 'No tienes permiso para editar cotizaciones.');

        $this->assertSame('es', $c->fresh()->idioma);
    }

    public function test_patch_idioma_de_otra_empresa_responde_404(): void
    {
        $this->otorgarTodosLosPermisosCrm();
        $c = $this->crearCotizacion();
        $otra = $this->crearOtraEmpresa();
        DB::table('crm_cotizaciones')->where('id', $c->id)->update(['empresa_id' => $otra->id]);

        $this->patchIdioma($c, ['idioma' => 'en'])->assertNotFound();

        $this->assertSame('es', $c->fresh()->idioma);
    }

    public function test_patch_idioma_exige_ver_la_oportunidad(): void
    {
        $this->otorgarPermisosCrm('cotizaciones', 'cotizaciones', ['ver', 'crear', 'editar']);
        $this->otorgarPermisosCrm('oportunidades', 'oportunidades', ['ver', 'equipo']);
        $c = $this->crearCotizacion();

        // Sin `equipo` y sin vendedor propio, la oportunidad de otro no se ve.
        DB::table('user_submodule_permissions')
            ->where('user_id', $this->actingUser->id)
            ->whereIn('permission_type_id', DB::table('submodule_permission_types')->where('slug', 'equipo')->pluck('id'))
            ->delete();

        $this->patchIdioma($c, ['idioma' => 'en'])->assertForbidden();

        $this->assertSame('es', $c->fresh()->idioma);
    }

    public function test_patch_idioma_rechaza_fr(): void
    {
        $this->otorgarTodosLosPermisosCrm();
        $c = $this->crearCotizacion();

        foreach (['fr', 'EN', '', null, ['en']] as $invalido) {
            $this->patchIdioma($c, ['idioma' => $invalido])
                ->assertStatus(422)
                ->assertJsonValidationErrors('idioma');
        }
        $this->patchIdioma($c, [])->assertStatus(422)->assertJsonValidationErrors('idioma');

        $this->assertSame('es', $c->fresh()->idioma);
    }

    public function test_cotizacion_vieja_sin_idioma_responde_es(): void
    {
        $this->otorgarTodosLosPermisosCrm();
        $this->usuarioEn('en');
        // Como las que ya existían antes de la columna: nadie les puso idioma.
        $id = DB::table('crm_cotizaciones')->insertGetId([
            'empresa_id' => $this->enterprise->id, 'oportunidad_id' => $this->oportunidad->id,
            'folio' => 'COT-00099', 'estado' => 'enviado', 'fecha_emision' => now()->toDateString(),
            'descuento_global_pct' => 0, 'subtotal' => 0, 'total' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->withHeaders($this->crmHeaders())->getJson("/api/crm/cotizaciones/{$id}")
            ->assertOk()->assertJsonPath('data.idioma', 'es');

        // Un valor guardado que no sea es|en también se trata como es.
        DB::table('crm_cotizaciones')->where('id', $id)->update(['idioma' => 'fr']);

        $this->withHeaders($this->crmHeaders())->getJson("/api/crm/cotizaciones/{$id}")
            ->assertOk()->assertJsonPath('data.idioma', 'es');
    }
}
