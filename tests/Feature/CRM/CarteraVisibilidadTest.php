<?php

namespace Tests\Feature\CRM;

use App\Models\CRM\CrmCliente;
use App\Models\CRM\CrmConfiguracionComercial;
use App\Models\CRM\CrmEmpresaExterna;
use App\Models\CRM\CrmProspecto;
use App\Models\CRM\CrmVendedor;
use App\Services\CRM\VisibilidadCartera;
use App\Support\CRM\AlcanceCartera;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesCrmFixtures;
use Tests\TestCase;

/**
 * Cartera por vendedor (spec 2026-12-02 §2 y §3): con `clientes_por_vendedor`
 * encendido, quien no tiene `asignar_vendedor` solo ve y trabaja los clientes
 * y prospectos de su ficha activa. Lo demás responde 404.
 */
class CarteraVisibilidadTest extends TestCase
{
    use CreatesCrmFixtures;
    use RefreshDatabase;

    private CrmVendedor $propio;

    /** Propio, ajeno y pendiente por asignar. */
    private CrmCliente $c1;

    private CrmCliente $c2;

    private CrmCliente $c3;

    private CrmProspecto $p1;

    private CrmProspecto $p2;

    private CrmProspecto $p3;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCrmFixtures();
        Sanctum::actingAs($this->actingUser);

        $this->propio = CrmVendedor::create([
            'empresa_id' => $this->enterprise->id, 'user_id' => $this->actingUser->id,
            'nombre' => 'Vendedora Propia', 'activo' => true,
        ]);

        [$this->c1, $this->c2, $this->c3] = array_map(fn (array $fila) => CrmCliente::create([
            'empresa_id' => $this->enterprise->id, 'nombre' => $fila[0], 'estatus' => 'activo',
            'vendedor_id' => $fila[1],
        ]), [
            ['Comercial Propia', $this->propio->id],
            ['Comercial Ajena', $this->vendedor->id],
            ['Comercial Pendiente', null],
        ]);

        [$this->p1, $this->p2, $this->p3] = array_map(fn (array $fila) => CrmProspecto::create([
            'empresa_id' => $this->enterprise->id, 'nombre' => $fila[0], 'estatus' => 'nuevo',
            'vendedor_id' => $fila[1],
        ]), [
            ['Prospecto Propio', $this->propio->id],
            ['Prospecto Ajeno', $this->vendedor->id],
            ['Prospecto Pendiente', null],
        ]);

        $this->otorgarPermisosCrm('clientes', 'clientes', ['ver', 'crear', 'editar', 'eliminar']);
        $this->otorgarPermisosCrm('prospectos', 'prospectos', ['ver', 'crear', 'editar', 'eliminar']);
        $this->interruptor(true);
    }

    private function interruptor(bool $encendido): void
    {
        CrmConfiguracionComercial::paraEmpresa($this->enterprise->id)->update(['clientes_por_vendedor' => $encendido]);
    }

    private function api(string $metodo, string $url, array $datos = []): TestResponse
    {
        return $this->withHeaders($this->crmHeaders())->json($metodo, '/api/crm/'.$url, $datos);
    }

    private function assertIds(array $modelos, string $url): void
    {
        $respuesta = $this->api('GET', $url)->assertOk();

        $this->assertEqualsCanonicalizing(
            array_map(fn ($m) => $m->id, $modelos),
            array_column($respuesta->json('data'), 'id'),
            "GET {$url}",
        );
        $respuesta->assertJsonPath('meta.total', count($modelos));
    }

    public function test_vendedor_lista_solo_sus_clientes(): void
    {
        $this->assertIds([$this->c1], 'clientes');
        $this->assertIds([$this->c1], 'clientes?search=Comercial');
    }

    public function test_vendedor_lista_solo_sus_prospectos(): void
    {
        $this->assertIds([$this->p1], 'prospectos');
        $this->assertIds([$this->p1], 'prospectos?search=Prospecto');
        $this->assertIds([$this->p1], 'prospectos?activos=1');
    }

    public function test_vendedor_abre_y_edita_lo_suyo(): void
    {
        $this->api('GET', "clientes/{$this->c1->id}")->assertOk();
        $this->api('GET', "clientes/{$this->c1->id}/resumen")->assertOk();
        $this->api('PUT', "clientes/{$this->c1->id}", ['notas' => 'x'])->assertOk();
        $this->api('DELETE', "clientes/{$this->c1->id}")->assertOk();

        $this->api('GET', "prospectos/{$this->p1->id}")->assertOk();
        $this->api('PUT', "prospectos/{$this->p1->id}", ['notas' => 'x'])->assertOk();
        $this->api('POST', "prospectos/{$this->p1->id}/convertir-cliente")->assertCreated();
        $this->api('DELETE', "prospectos/{$this->p1->id}")->assertOk();
    }

    public function test_cliente_ajeno_da_404(): void
    {
        foreach ([$this->c2, $this->c3] as $cliente) {
            foreach ([
                ['GET', "clientes/{$cliente->id}"],
                ['GET', "clientes/{$cliente->id}/resumen"],
                ['PUT', "clientes/{$cliente->id}"],
                ['DELETE', "clientes/{$cliente->id}"],
            ] as [$metodo, $url]) {
                $this->api($metodo, $url, ['notas' => 'intruso'])
                    ->assertNotFound()
                    ->assertJsonPath('message', 'Cliente no encontrado');
            }

            $this->assertDatabaseHas('crm_clientes', ['id' => $cliente->id, 'notas' => null, 'deleted_at' => null]);
        }
    }

    public function test_prospecto_ajeno_da_404(): void
    {
        $clientes = CrmCliente::count();

        foreach ([$this->p2, $this->p3] as $prospecto) {
            foreach ([
                ['GET', "prospectos/{$prospecto->id}"],
                ['PUT', "prospectos/{$prospecto->id}"],
                ['DELETE', "prospectos/{$prospecto->id}"],
                ['POST', "prospectos/{$prospecto->id}/convertir-cliente"],
                ['PATCH', "prospectos/{$prospecto->id}/asignar-vendedor"],
            ] as [$metodo, $url]) {
                $this->api($metodo, $url, ['notas' => 'intruso', 'vendedor_id' => $this->propio->id])
                    ->assertNotFound()
                    ->assertJsonPath('message', 'Prospecto no encontrado');
            }

            $this->assertDatabaseHas('crm_prospectos', [
                'id' => $prospecto->id, 'notas' => null, 'estatus' => 'nuevo',
                'vendedor_id' => $prospecto->vendedor_id, 'deleted_at' => null,
            ]);
        }

        $this->assertSame($clientes, CrmCliente::count());
    }

    public function test_el_404_sale_en_ingles(): void
    {
        $this->actingUser->forceFill(['idioma' => 'en'])->save();

        $this->api('GET', "clientes/{$this->c2->id}")->assertNotFound()->assertJsonPath('message', 'Customer not found');
        $this->api('GET', "prospectos/{$this->p2->id}")->assertNotFound()->assertJsonPath('message', 'Lead not found');
    }

    public function test_gerente_que_vende_ve_todo(): void
    {
        $this->otorgarPermisosCrm('clientes', 'clientes', ['asignar_vendedor']);
        $this->otorgarPermisosCrm('prospectos', 'prospectos', ['asignar_vendedor']);

        $this->assertIds([$this->c1, $this->c2, $this->c3], 'clientes');
        $this->assertIds([$this->c3], 'clientes?vendedor_id=sin');
        $this->assertIds([$this->p1, $this->p2, $this->p3], 'prospectos');
        $this->api('GET', "clientes/{$this->c2->id}")->assertOk();
        $this->api('GET', "clientes/{$this->c3->id}/resumen")->assertOk();
        $this->api('GET', "prospectos/{$this->p3->id}")->assertOk();
    }

    public function test_cada_submodulo_tiene_su_permiso(): void
    {
        $this->otorgarPermisosCrm('clientes', 'clientes', ['asignar_vendedor']);

        $this->assertIds([$this->c1, $this->c2, $this->c3], 'clientes');
        $this->assertIds([$this->p1], 'prospectos');
    }

    public function test_sin_ficha_activa_lista_vacia(): void
    {
        $this->propio->update(['activo' => false]);

        $this->assertIds([], 'clientes');
        $this->assertIds([], 'prospectos');
        $this->api('GET', "clientes/{$this->c1->id}")->assertNotFound();
        $this->api('GET', "clientes/{$this->c3->id}")->assertNotFound();
        $this->api('GET', "prospectos/{$this->p3->id}")->assertNotFound();
    }

    public function test_filtro_vendedor_no_amplia(): void
    {
        $this->assertIds([], "clientes?vendedor_id={$this->vendedor->id}");
        $this->assertIds([], 'clientes?vendedor_id=sin');
        $this->assertIds([$this->c1], "clientes?vendedor_id={$this->propio->id}");
        $this->assertIds([], "prospectos?vendedor_id={$this->vendedor->id}");
        $this->assertIds([], 'prospectos?vendedor_id=sin');
    }

    public function test_apagado_como_hoy(): void
    {
        $this->interruptor(false);

        $this->assertIds([$this->c1, $this->c2, $this->c3], 'clientes');
        $this->assertIds([$this->p1, $this->p2, $this->p3], 'prospectos');
        $this->api('GET', "clientes/{$this->c2->id}")->assertOk();
        $this->api('GET', "clientes/{$this->c3->id}/resumen")->assertOk();
        $this->api('PUT', "clientes/{$this->c2->id}", ['notas' => 'x'])->assertOk();
        $this->api('GET', "prospectos/{$this->p2->id}")->assertOk();
    }

    /** Sin contexto de empresa válido el listado de clientes sigue respondiendo vacío, no 500. */
    public function test_listado_con_empresa_sin_acceso_sigue_vacio(): void
    {
        $this->withHeaders(['X-Enterprise-Id' => 999999])->getJson('/api/crm/clientes')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    // ── Prospecto de origen del cliente (`prospecto_id`) ──────────────────

    /** Alta de un cliente y edición de C1 con ese `prospecto_id`. */
    private function enviosDeProspectoOrigen(mixed $prospectoId): array
    {
        return [
            $this->api('POST', 'clientes', ['nombre' => 'Nuevo con origen', 'prospecto_id' => $prospectoId]),
            $this->api('PUT', "clientes/{$this->c1->id}", ['prospecto_id' => $prospectoId]),
        ];
    }

    private function assertProspectoOrigenRechazado(int $prospectoId): void
    {
        $clientes = CrmCliente::count();
        $antes = $this->c1->fresh()->prospecto_id;
        // Lo mismo que responde un id que no existe: no revela si el prospecto está.
        $inexistente = $this->enviosDeProspectoOrigen(999999);

        foreach ($this->enviosDeProspectoOrigen($prospectoId) as $i => $respuesta) {
            $respuesta->assertStatus(422)->assertJsonValidationErrors(['prospecto_id']);
            $this->assertSame($inexistente[$i]->json(), $respuesta->json());
        }

        $this->assertSame($clientes, CrmCliente::count());
        $this->assertSame($antes, $this->c1->fresh()->prospecto_id);
    }

    public function test_prospecto_origen_propio_se_acepta(): void
    {
        foreach ($this->enviosDeProspectoOrigen($this->p1->id) as $respuesta) {
            $respuesta->assertSuccessful()->assertJsonPath('data.prospecto.nombre', 'Prospecto Propio');
        }

        $this->api('PUT', "clientes/{$this->c1->id}", ['prospecto_id' => null])
            ->assertOk()->assertJsonPath('data.prospecto_id', null);
    }

    public function test_prospecto_origen_ajeno_o_pendiente_se_rechaza(): void
    {
        $this->assertProspectoOrigenRechazado($this->p2->id);
        $this->assertProspectoOrigenRechazado($this->p3->id);
    }

    public function test_prospecto_origen_manda_la_cartera_de_prospectos(): void
    {
        // Ver todos los clientes no abre los prospectos.
        $this->otorgarPermisosCrm('clientes', 'clientes', ['asignar_vendedor']);
        $this->assertProspectoOrigenRechazado($this->p2->id);

        $this->propio->update(['activo' => false]);
        $this->assertProspectoOrigenRechazado($this->p1->id);
        $this->assertProspectoOrigenRechazado($this->p3->id);
    }

    public function test_prospecto_origen_de_otra_empresa_se_rechaza(): void
    {
        $externo = CrmProspecto::create([
            'empresa_id' => $this->crearOtraEmpresa()->id, 'nombre' => 'Prospecto Externo', 'estatus' => 'nuevo',
        ]);

        foreach ([false, true] as $encendido) {
            $this->interruptor($encendido);
            $this->assertProspectoOrigenRechazado($externo->id);
        }

        $this->otorgarPermisosCrm('prospectos', 'prospectos', ['asignar_vendedor']);
        $this->assertProspectoOrigenRechazado($externo->id);
    }

    public function test_prospecto_origen_que_no_cambia_se_acepta(): void
    {
        // El prospecto de origen hoy es de otro vendedor: editar el cliente sigue funcionando.
        $this->c1->update(['prospecto_id' => $this->p2->id]);

        $this->api('PUT', "clientes/{$this->c1->id}", ['prospecto_id' => $this->p2->id, 'notas' => 'x'])
            ->assertOk()->assertJsonPath('data.prospecto_id', $this->p2->id);
        $this->api('PUT', "clientes/{$this->c1->id}", ['prospecto_id' => (string) $this->p2->id])->assertOk();
    }

    public function test_prospecto_origen_apagado_o_gerencia_como_hoy(): void
    {
        $this->interruptor(false);
        foreach ($this->enviosDeProspectoOrigen($this->p2->id) as $respuesta) {
            $respuesta->assertSuccessful();
        }

        $this->interruptor(true);
        $this->otorgarPermisosCrm('prospectos', 'prospectos', ['asignar_vendedor']);
        foreach ($this->enviosDeProspectoOrigen($this->p3->id) as $respuesta) {
            $respuesta->assertSuccessful();
        }
    }

    public function test_prospecto_origen_que_no_es_un_id_da_422(): void
    {
        foreach ([[$this->p1->id, $this->p2->id], "{$this->p1->id}x"] as $valor) {
            foreach ($this->enviosDeProspectoOrigen($valor) as $respuesta) {
                $respuesta->assertStatus(422)->assertJsonValidationErrors(['prospecto_id']);
            }
        }
    }

    // ── Interfaz del servicio que usan las demás tareas ───────────────────

    public function test_interfaz_del_servicio(): void
    {
        $cartera = app(VisibilidadCartera::class);
        $empresaId = $this->enterprise->id;

        $this->assertTrue($cartera->activa($empresaId));
        $this->assertFalse($cartera->veTodos($empresaId, 'cliente'));
        $this->assertFalse($cartera->veTodos($empresaId, 'prospecto'));
        $this->assertTrue($cartera->esVisible($this->c1));
        $this->assertFalse($cartera->esVisible($this->c2));
        $this->assertFalse($cartera->esVisible($this->p3));
        $this->assertTrue($cartera->esVisible(new CrmEmpresaExterna(['empresa_id' => $empresaId])));

        $alcance = $cartera->alcance($empresaId, 'cliente');
        $this->assertFalse($alcance->todos);
        $this->assertSame($this->propio->id, $alcance->vendedorId);
        $this->assertFalse($alcance->ninguno());

        // Sobre una relación usa la tabla del modelo consultado.
        $this->assertSame([], $alcance->aplicar($this->vendedor->clientes())->pluck('id')->all());
        $this->assertSame([$this->c1->id], $alcance->aplicar($this->propio->clientes())->pluck('id')->all());

        $this->interruptor(false);
        $this->assertFalse($cartera->activa($empresaId));
        $this->assertTrue($cartera->veTodos($empresaId, 'cliente'));
        $this->assertTrue($cartera->esVisible($this->c2));
    }

    public function test_alcance_sin_ficha_no_incluye_ni_los_pendientes(): void
    {
        $alcance = new AlcanceCartera($this->enterprise->id, false, null);

        $this->assertTrue($alcance->ninguno());
        $this->assertFalse($alcance->incluye($this->c3));
        $this->assertSame(0, $alcance->aplicar(CrmCliente::query())->count());
    }

    public function test_alcance_no_incluye_otra_empresa(): void
    {
        $otra = $this->crearOtraEmpresa();

        $this->assertFalse((new AlcanceCartera($otra->id, true, null))->incluye($this->c1));
        $this->assertTrue((new AlcanceCartera($this->enterprise->id, true, null))->incluye($this->c1));
    }

    public function test_un_modelo_a_medio_cargar_no_se_cuela(): void
    {
        $cartera = app(VisibilidadCartera::class);
        $casos = [
            [CrmCliente::class, $this->c1, $this->c2, $this->c3],
            [CrmProspecto::class, $this->p1, $this->p2, $this->p3],
        ];

        foreach ($casos as [$clase, $propio, $ajeno, $pendiente]) {
            foreach (['id,nombre', 'id,nombre,empresa_id', 'id,nombre,vendedor_id'] as $columnas) {
                $cargar = fn ($modelo) => $clase::select(explode(',', $columnas))->findOrFail($modelo->id);

                $this->assertTrue($cartera->esVisible($cargar($propio)), "{$clase} propio con {$columnas}");
                $this->assertFalse($cartera->esVisible($cargar($ajeno)), "{$clase} ajeno con {$columnas}");
                $this->assertFalse($cartera->esVisible($cargar($pendiente)), "{$clase} pendiente con {$columnas}");
            }
        }

        // Borrado lógico: se sigue resolviendo por su dueño.
        $parcial = CrmCliente::select('id', 'nombre')->findOrFail($this->c1->id);
        $this->c1->delete();
        $this->assertTrue($cartera->esVisible($parcial));
    }
}
