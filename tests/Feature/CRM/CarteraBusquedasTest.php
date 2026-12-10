<?php

namespace Tests\Feature\CRM;

use App\Models\CRM\CrmActividad;
use App\Models\CRM\CrmAgenda;
use App\Models\CRM\CrmCliente;
use App\Models\CRM\CrmConfiguracionComercial;
use App\Models\CRM\CrmContacto;
use App\Models\CRM\CrmEmpresaExterna;
use App\Models\CRM\CrmEtiquetaActividad;
use App\Models\CRM\CrmOportunidad;
use App\Models\CRM\CrmProspecto;
use App\Models\CRM\CrmVendedor;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesCrmFixtures;
use Tests\TestCase;

/**
 * Cartera por vendedor (spec 2026-12-02 §3) en todo lo que lee o escribe por un
 * cliente o prospecto: contactos, WhatsApp, actividades, historial, agenda,
 * seguimientos, Mi día, Dialpad y la apertura de oportunidades.
 */
class CarteraBusquedasTest extends TestCase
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

    private CrmEmpresaExterna $externa;

    private CrmEtiquetaActividad $etiqueta;

    /** @var array<string, CrmContacto> */
    private array $contactos = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCrmFixtures();
        Sanctum::actingAs($this->actingUser);
        Carbon::setTestNow('2026-12-02 10:00:00');
        CarbonImmutable::setTestNow('2026-12-02 10:00:00');

        $this->propio = CrmVendedor::create([
            'empresa_id' => $this->enterprise->id, 'user_id' => $this->actingUser->id,
            'nombre' => 'Vendedora Propia', 'activo' => true,
        ]);

        [$this->c1, $this->c2, $this->c3] = array_map(fn (array $fila) => CrmCliente::create([
            'empresa_id' => $this->enterprise->id, 'nombre' => $fila[0], 'estatus' => 'activo',
            'vendedor_id' => $fila[1], 'telefono' => $fila[2],
        ]), [
            ['Comercial Propia', $this->propio->id, '6681000001'],
            ['Comercial Ajena', $this->vendedor->id, '6681000002'],
            ['Comercial Pendiente', null, '6681000003'],
        ]);

        [$this->p1, $this->p2] = array_map(fn (array $fila) => CrmProspecto::create([
            'empresa_id' => $this->enterprise->id, 'nombre' => $fila[0], 'estatus' => 'nuevo',
            'vendedor_id' => $fila[1], 'telefono' => $fila[2],
        ]), [
            ['Prospecto Propio', $this->propio->id, '6682000001'],
            ['Prospecto Ajeno', $this->vendedor->id, '6682000002'],
        ]);

        $this->externa = CrmEmpresaExterna::create(['empresa_id' => $this->enterprise->id, 'razon_social' => 'Fletes Externos']);

        foreach ([
            'c1' => $this->c1, 'c2' => $this->c2, 'p1' => $this->p1, 'p2' => $this->p2, 'externa' => $this->externa,
        ] as $clave => $duenio) {
            $this->contactos[$clave] = $this->contacto($duenio, "Contacto {$clave}");
        }

        $this->etiqueta = CrmEtiquetaActividad::create([
            'empresa_id' => $this->enterprise->id, 'nombre' => 'Seguimiento de cartera', 'activo' => true,
        ]);

        $this->otorgarPermisosCrm('clientes', 'clientes', ['ver', 'crear', 'editar', 'eliminar']);
        $this->otorgarPermisosCrm('prospectos', 'prospectos', ['ver', 'crear', 'editar', 'eliminar']);
        $this->otorgarPermisosCrm('empresas-externas', 'empresas-externas', ['gestionar_contactos']);
        $this->otorgarPermisosCrm('actividades', 'actividades', ['ver', 'crear', 'editar', 'eliminar']);
        $this->otorgarPermisosCrm('agenda', 'agenda', ['ver', 'crear', 'editar', 'eliminar']);
        $this->otorgarPermisosCrm('oportunidades', 'oportunidades', ['ver', 'crear', 'editar']);
        $this->otorgarPermisosCrm('mi-dia', 'mi-dia', ['ver']);
        $this->otorgarPermisosCrm('integraciones', 'dialpad', ['ver', 'editar']);
        $this->interruptor(true);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function interruptor(bool $encendido): void
    {
        CrmConfiguracionComercial::paraEmpresa($this->enterprise->id)->update(['clientes_por_vendedor' => $encendido]);
    }

    private function gerencia(): void
    {
        $this->otorgarPermisosCrm('clientes', 'clientes', ['asignar_vendedor']);
        $this->otorgarPermisosCrm('prospectos', 'prospectos', ['asignar_vendedor']);
    }

    private function api(string $metodo, string $url, array $datos = []): TestResponse
    {
        return $this->withHeaders($this->crmHeaders())->json($metodo, '/api/crm/'.$url, $datos);
    }

    private function contacto(CrmCliente|CrmProspecto|CrmEmpresaExterna $duenio, string $nombre): CrmContacto
    {
        return CrmContacto::create([
            'empresa_id' => $this->enterprise->id, 'entidad_type' => $duenio::class, 'entidad_id' => $duenio->id,
            'nombre' => $nombre, 'telefono' => '6689999999',
        ]);
    }

    private function actividad(object $entidad, array $extra = []): CrmActividad
    {
        return CrmActividad::create($extra + [
            'empresa_id' => $this->enterprise->id, 'entidad_type' => $entidad::class, 'entidad_id' => $entidad->id,
            'vendedor_id' => $this->propio->id, 'tipo' => 'nota', 'descripcion' => 'Nota',
            'fecha_actividad' => now()->subDay(), 'fuente' => 'manual',
        ]);
    }

    private function evento(?object $entidad, array $extra = []): CrmAgenda
    {
        return CrmAgenda::create($extra + [
            'empresa_id' => $this->enterprise->id, 'vendedor_id' => $this->propio->id,
            'entidad_type' => $entidad ? $entidad::class : null, 'entidad_id' => $entidad?->id,
            'tipo' => 'llamada', 'titulo' => 'Llamar', 'completado' => false,
            'fecha_inicio' => now()->addHour(), 'fecha_fin' => now()->addHours(2),
        ]);
    }

    private function oportunidad(object $entidad, ?int $vendedorId = null): CrmOportunidad
    {
        return CrmOportunidad::create([
            'empresa_id' => $this->enterprise->id,
            $entidad instanceof CrmProspecto ? 'prospecto_id' : 'cliente_id' => $entidad->id,
            'vendedor_id' => $vendedorId ?? $this->propio->id,
            'nombre' => 'Oportunidad de '.$entidad->nombre, 'etapa' => 'prospecto', 'monto_esperado' => 100,
        ]);
    }

    private function assertIds(array $modelos, TestResponse $respuesta, string $ruta = 'data'): void
    {
        $this->assertEqualsCanonicalizing(
            array_map(fn ($m) => $m->id, $modelos),
            array_column($respuesta->assertOk()->json($ruta), 'id'),
        );
    }

    // ── Contactos ─────────────────────────────────────────────────────────

    public function test_contactos_de_cliente_ajeno(): void
    {
        $this->assertIds([], $this->api('GET', "contactos?entidad_tipo=cliente&entidad_id={$this->c2->id}"));
        $this->assertIds([], $this->api('GET', "contactos?entidad_tipo=prospecto&entidad_id={$this->p2->id}"));
        $this->assertIds(
            [$this->contactos['c1'], $this->contactos['p1'], $this->contactos['externa']],
            $this->api('GET', 'contactos'),
        );
        $this->assertIds([$this->contactos['externa']], $this->api('GET', 'contactos?entidad_tipo=empresa_externa'));
        $this->assertIds([], $this->api('GET', 'contactos?search=Contacto+c2'));

        foreach (['c2', 'p2'] as $clave) {
            $id = $this->contactos[$clave]->id;
            foreach (['GET', 'PUT', 'DELETE'] as $metodo) {
                $this->api($metodo, "contactos/{$id}", ['cargo' => 'intruso'])
                    ->assertNotFound()->assertJsonPath('message', 'Contacto no encontrado');
            }
            $this->assertDatabaseHas('crm_contactos', ['id' => $id, 'cargo' => null]);
        }

        $total = CrmContacto::count();
        foreach ([['cliente', $this->c2], ['cliente', $this->c3], ['prospecto', $this->p2]] as [$tipo, $duenio]) {
            $this->api('POST', 'contactos', ['entidad_tipo' => $tipo, 'entidad_id' => $duenio->id, 'nombre' => 'Intruso'])
                ->assertNotFound()
                ->assertJsonPath('message', 'La entidad relacionada no existe o no pertenece a la empresa.');
        }
        $this->assertSame($total, CrmContacto::count());
    }

    public function test_contactos_propios_y_externos_siguen_igual(): void
    {
        foreach (['c1', 'p1', 'externa'] as $clave) {
            $id = $this->contactos[$clave]->id;
            $this->api('GET', "contactos/{$id}")->assertOk();
            $this->api('PUT', "contactos/{$id}", ['cargo' => 'Compras'])->assertOk();
        }
        $this->api('POST', 'contactos', ['entidad_tipo' => 'cliente', 'entidad_id' => $this->c1->id, 'nombre' => 'Nuevo'])->assertCreated();
        $this->api('DELETE', "contactos/{$this->contactos['c1']->id}")->assertOk();
    }

    /** Para capturar se ofrecen los contactos de cualquier cliente o prospecto (spec 2026-12-10 §3). */
    public function test_contactos_de_registro_de_cualquier_cliente(): void
    {
        foreach ([['cliente', $this->c2, 'c2'], ['prospecto', $this->p2, 'p2'], ['cliente', $this->c1, 'c1']] as [$tipo, $duenio, $clave]) {
            $this->api('GET', "contactos/de-registro?entidad_tipo={$tipo}&entidad_id={$duenio->id}")
                ->assertOk()
                ->assertJsonPath('data.empresa.id', $duenio->id)
                ->assertJsonPath('data.contactos.0.nombre', "Contacto {$clave}");
        }
        $this->api('GET', "contactos/de-registro?entidad_tipo=cliente&entidad_id={$this->c3->id}")
            ->assertOk()->assertJsonPath('data.empresa.id', $this->c3->id)->assertJsonCount(0, 'data.contactos');
    }

    // ── WhatsApp ──────────────────────────────────────────────────────────

    public function test_whatsapp_destinatarios_cliente_ajeno_404(): void
    {
        foreach ([['cliente', $this->c2], ['cliente', $this->c3], ['prospecto', $this->p2]] as [$tipo, $duenio]) {
            $this->api('GET', "whatsapp/destinatarios?entidad_tipo={$tipo}&entidad_id={$duenio->id}")
                ->assertNotFound()
                ->assertJsonPath('message', 'El registro no existe o no pertenece a la empresa.');
            $this->api('POST', 'whatsapp/renderizar', ['entidad_tipo' => $tipo, 'entidad_id' => $duenio->id, 'plantilla_id' => 1])
                ->assertNotFound()
                ->assertJsonPath('message', 'El registro no existe o no pertenece a la empresa.');
        }
        $this->api('GET', "whatsapp/destinatarios?entidad_tipo=cliente&entidad_id={$this->c1->id}")
            ->assertOk()->assertJsonCount(2, 'data.destinatarios');
    }

    // ── Capturas directas ─────────────────────────────────────────────────

    public function test_seguimiento_y_actividad_sobre_ajeno_404(): void
    {
        $actividades = CrmActividad::count();
        $eventos = CrmAgenda::count();

        foreach ([['cliente', $this->c2, 'Cliente'], ['cliente', $this->c3, 'Cliente'], ['prospecto', $this->p2, 'Prospecto']] as [$tipo, $duenio, $nombre]) {
            $cuerpo = ['entidad_tipo' => $tipo, 'entidad_id' => $duenio->id];
            $this->api('POST', 'actividades', $cuerpo + ['tipo' => 'nota', 'descripcion' => 'x', 'fecha_actividad' => now()->toDateTimeString()])
                ->assertNotFound()->assertJsonPath('message', "{$nombre} no encontrado");
            $this->api('POST', 'seguimientos', $cuerpo + ['actividad' => ['tipo' => 'nota', 'descripcion' => 'x']])
                ->assertNotFound()->assertJsonPath('message', "{$nombre} no encontrado");
            $this->api('POST', 'agenda', $cuerpo + [
                'tipo' => 'llamada', 'titulo' => 'x', 'vendedor_id' => $this->propio->id,
                'fecha_inicio' => now()->addDay()->toDateTimeString(), 'fecha_fin' => now()->addDay()->toDateTimeString(),
            ])->assertNotFound()->assertJsonPath('message', "{$nombre} no encontrado");
        }

        $this->assertSame($actividades, CrmActividad::count());
        $this->assertSame($eventos, CrmAgenda::count());

        // Sobre lo propio sigue la regla de siempre: la captura va en una oportunidad.
        $this->api('POST', 'seguimientos', [
            'entidad_tipo' => 'cliente', 'entidad_id' => $this->c1->id,
            'actividad' => ['tipo' => 'nota', 'descripcion' => 'x'],
        ])->assertStatus(422)->assertJsonValidationErrors(['entidad_tipo']);
    }

    // ── Listado, historial y actividad por id ─────────────────────────────

    public function test_actividades_no_muestran_ajenos(): void
    {
        $propias = [$this->actividad($this->c1), $this->actividad($this->p1), $this->actividad($this->externa)];
        $ajenas = [
            $this->actividad($this->c2), $this->actividad($this->p2), $this->actividad($this->c3),
            // Llamada de Dialpad ligada a un contacto de un cliente ajeno.
            $this->actividad($this->contactos['c2'], ['fuente' => 'dialpad']),
        ];

        $this->assertIds($propias, $this->api('GET', 'actividades'));
        $this->assertIds([], $this->api('GET', "actividades?entidad_tipo=cliente&entidad_id={$this->c2->id}"));
        $this->assertIds([$propias[0]], $this->api('GET', "actividades?entidad_tipo=cliente&entidad_id={$this->c1->id}"));

        foreach ($ajenas as $ajena) {
            foreach (['GET', 'PUT', 'DELETE'] as $metodo) {
                $this->api($metodo, "actividades/{$ajena->id}", ['descripcion' => 'intruso'])
                    ->assertNotFound()->assertJsonPath('message', 'Actividad no encontrada');
            }
            $this->assertDatabaseHas('crm_actividades', ['id' => $ajena->id, 'descripcion' => 'Nota']);
        }
        $this->api('GET', "actividades/{$propias[0]->id}")->assertOk();
        $this->api('PUT', "actividades/{$propias[1]->id}", ['descripcion' => 'ok'])->assertOk();
    }

    public function test_historial_de_ajeno_404(): void
    {
        $this->actividad($this->c1);
        $this->actividad($this->c2);
        $this->actividad($this->p2);

        foreach (["cliente/{$this->c2->id}", "cliente/{$this->c3->id}", 'cliente/999999'] as $ruta) {
            $this->api('GET', "{$ruta}/historial")->assertNotFound()->assertJsonPath('message', 'Cliente no encontrado');
        }
        $this->api('GET', "prospecto/{$this->p2->id}/historial")->assertNotFound()->assertJsonPath('message', 'Prospecto no encontrado');
        $this->api('GET', "cliente/{$this->c1->id}/historial")->assertOk()->assertJsonCount(1, 'data');
        $this->api('GET', "empresa_externa/{$this->externa->id}/historial")->assertOk();
    }

    // ── Agenda y Mi día ───────────────────────────────────────────────────

    public function test_agenda_no_muestra_ni_deja_tocar_ajenos(): void
    {
        $propios = [$this->evento($this->c1), $this->evento(null), $this->evento($this->externa)];
        $ajenos = [$this->evento($this->c2), $this->evento($this->p2)];
        $url = "agenda?vendedor_id={$this->propio->id}";

        $this->assertIds($propios, $this->api('GET', $url));

        CrmAgenda::query()->update(['fecha_inicio' => now()->subDays(3), 'fecha_fin' => now()->subDays(3)->addHour()]);
        $this->assertIds($propios, $this->api('GET', $url.'&vencidos=1'));

        $miDia = $this->api('GET', 'mi-dia')->assertOk();
        $this->assertIds($propios, $miDia, 'data.vencidos');
        $this->assertIds($propios, $miDia, 'data.agenda.vencidas');
        $miDia->assertJsonPath('data.contadores.vencidos', 3);

        $oportunidad = $this->oportunidad($this->c1);
        foreach ($ajenos as $ajeno) {
            foreach ([
                ['PUT', "agenda/{$ajeno->id}", ['titulo' => 'intruso']],
                ['PATCH', "agenda/{$ajeno->id}/completar", []],
                ['POST', "agenda/{$ajeno->id}/ligar", ['oportunidad_id' => $oportunidad->id]],
                ['DELETE', "agenda/{$ajeno->id}", []],
            ] as [$metodo, $ruta, $cuerpo]) {
                $this->api($metodo, $ruta, $cuerpo)->assertNotFound()->assertJsonPath('message', 'Evento de agenda no encontrado');
            }
            $this->assertDatabaseHas('crm_agenda', ['id' => $ajeno->id, 'titulo' => 'Llamar', 'completado' => false]);
        }
        $this->assertSame(0, CrmActividad::count());
        $this->api('PUT', "agenda/{$propios[0]->id}", ['titulo' => 'Mío'])->assertOk();
    }

    public function test_mi_dia_detalle_no_trae_el_seguimiento_de_un_cliente_ajeno(): void
    {
        $oportunidad = $this->oportunidad($this->c2);
        $this->actividad($this->c2);
        $deOportunidad = $this->actividad($oportunidad);

        $this->assertIds([$deOportunidad], $this->api('GET', "mi-dia/oportunidades/{$oportunidad->id}"), 'data.seguimiento');
    }

    /** Mi día «nueva actividad» sobre un cliente o prospecto de otro vendedor abre la oportunidad a nombre propio. */
    public function test_mi_dia_nueva_actividad_cliente_de_otro(): void
    {
        foreach ([['cliente_id', $this->c2], ['cliente_id', $this->c3], ['prospecto_id', $this->p2]] as [$campo, $duenio]) {
            $id = $this->api('POST', 'mi-dia/actividades', [
                $campo => $duenio->id,
                'actividad' => ['tipo' => 'nota', 'descripcion' => 'x', 'etiqueta_id' => $this->etiqueta->id],
            ])->assertCreated()->json('data.oportunidad.id');

            $oportunidad = CrmOportunidad::findOrFail($id);
            $this->assertSame($this->propio->id, $oportunidad->vendedor_id);
            $this->assertSame($duenio->id, $oportunidad->{$campo});
        }

        // El cliente sigue siendo de su dueño.
        $this->assertSame($this->vendedor->id, $this->c2->fresh()->vendedor_id);
        $this->assertNull($this->c3->fresh()->vendedor_id);
    }

    // ── Apertura de oportunidades ─────────────────────────────────────────

    /** Cualquier cliente o prospecto de la empresa se puede elegir; la oportunidad queda a nombre propio. */
    public function test_abrir_oportunidad_sobre_cliente_de_otro(): void
    {
        foreach ([['cliente_id', $this->c3], ['cliente_id', $this->c2], ['prospecto_id', $this->p2], ['cliente_id', $this->c1]] as [$campo, $duenio]) {
            $rapida = $this->api('POST', 'oportunidades/rapida', [$campo => $duenio->id])->assertCreated();
            $this->assertSame($this->propio->id, CrmOportunidad::findOrFail($rapida->json('data.id'))->vendedor_id);
            $this->api('POST', 'oportunidades', [$campo => $duenio->id, 'vendedor_id' => $this->propio->id, 'nombre' => 'Mía'])
                ->assertCreated();
        }

        // Sin `oportunidades.equipo` sigue sin poder ponerla a nombre de otro vendedor.
        $this->api('POST', 'oportunidades/rapida', ['cliente_id' => $this->c2->id, 'vendedor_id' => $this->vendedor->id])
            ->assertForbidden();
        $this->assertSame(8, CrmOportunidad::count());
    }

    public function test_editar_oportunidad_la_mueve_a_un_cliente_de_otro(): void
    {
        $oportunidad = $this->oportunidad($this->c1);

        $this->api('PUT', "oportunidades/{$oportunidad->id}", ['cliente_id' => $this->c2->id])->assertOk();
        $this->assertSame($this->c2->id, $oportunidad->fresh()->cliente_id);
        $this->assertSame($this->propio->id, $oportunidad->fresh()->vendedor_id);
    }

    /** El buscador de captura (`elegir=1`) trae todos, con lo mínimo; el listado sigue siendo la cartera. */
    public function test_buscar_para_elegir_trae_los_de_otros(): void
    {
        $this->assertIds([$this->c1, $this->c2, $this->c3], $this->api('GET', 'clientes?elegir=1'));
        $this->assertIds([$this->p1, $this->p2], $this->api('GET', 'prospectos?elegir=1'));
        $this->assertIds([$this->c2], $this->api('GET', 'clientes?elegir=1&search=Ajena'));
        $this->assertIds([$this->p2], $this->api('GET', 'prospectos?elegir=1&search=Ajeno'));

        $fila = collect($this->api('GET', 'clientes?elegir=1')->json('data'))->firstWhere('id', $this->c2->id);
        $this->assertEqualsCanonicalizing(['id', 'nombre', 'vendedor_id', 'vendedor'], array_keys($fila));
        $this->assertSame(['id' => $this->vendedor->id, 'nombre' => $this->vendedor->nombre], $fila['vendedor']);
        $fila = collect($this->api('GET', 'prospectos?elegir=1')->json('data'))->firstWhere('id', $this->p2->id);
        $this->assertEqualsCanonicalizing(['id', 'nombre', 'vendedor_id', 'vendedor'], array_keys($fila));

        // La pantalla de Clientes y la ficha siguen cerradas.
        $this->assertIds([$this->c1], $this->api('GET', 'clientes'));
        $this->assertIds([$this->p1], $this->api('GET', 'prospectos'));
        $this->api('GET', "clientes/{$this->c2->id}")->assertNotFound();
        $this->api('GET', "prospectos/{$this->p2->id}")->assertNotFound();
    }

    // ── Oportunidad propia sobre un cliente que ya no es del vendedor ─────

    /** Su oportunidad sobre un cliente de otro: usa los contactos y el WhatsApp de ese cliente, no su historial. */
    public function test_oportunidad_propia_sobre_cliente_de_otro_usa_sus_contactos(): void
    {
        CrmConfiguracionComercial::paraEmpresa($this->enterprise->id)->update(['prospecto_como_empresa' => true]);
        $oportunidad = $this->oportunidad($this->c2);

        $this->api('GET', "contactos/de-registro?entidad_tipo=oportunidad&entidad_id={$oportunidad->id}")
            ->assertOk()->assertJsonPath('data.empresa.id', $this->c2->id)
            ->assertJsonPath('data.contactos.0.nombre', 'Contacto c2');
        $this->api('GET', "whatsapp/destinatarios?entidad_tipo=oportunidad&entidad_id={$oportunidad->id}")
            ->assertOk()->assertJsonCount(2, 'data.destinatarios');
        $this->api('GET', "oportunidades/{$oportunidad->id}/compro-antes")->assertOk()->assertJsonCount(0, 'data');

        $registro = fn (array $extra) => $this->api('POST', 'seguimientos', [
            'entidad_tipo' => 'oportunidad', 'entidad_id' => $oportunidad->id,
            'actividad' => ['tipo' => 'llamada', 'descripcion' => 'x', 'etiqueta_id' => $this->etiqueta->id],
        ] + $extra);

        // Con quién habló es obligatorio, como en sus propios clientes.
        $registro([])->assertStatus(422)->assertJsonValidationErrors(['contacto_id']);
        $registro(['contacto_id' => $this->contactos['c2']->id])->assertCreated();
        $registro(['contacto_nuevo' => ['nombre' => 'Compras Nueva']])->assertCreated();
        $this->assertDatabaseHas('crm_contactos', [
            'nombre' => 'Compras Nueva', 'entidad_type' => CrmCliente::class, 'entidad_id' => $this->c2->id,
        ]);
        // Un contacto de otro cliente no se acepta.
        $registro(['contacto_id' => $this->contactos['c1']->id])->assertStatus(422)->assertJsonValidationErrors(['contacto_id']);
    }

    public function test_prospecto_propio_convertido_a_cliente_de_otro(): void
    {
        $this->c2->update(['prospecto_id' => $this->p1->id]);

        $this->api('GET', "contactos/de-registro?entidad_tipo=prospecto&entidad_id={$this->p1->id}")
            ->assertOk()->assertJsonPath('data.empresa.id', $this->c2->id)->assertJsonPath('data.contactos.0.nombre', 'Contacto c2');
        // Queda el teléfono del propio prospecto, no los contactos del cliente.
        $this->api('GET', "whatsapp/destinatarios?entidad_tipo=prospecto&entidad_id={$this->p1->id}")
            ->assertOk()->assertJsonCount(1, 'data.destinatarios')->assertJsonPath('data.destinatarios.0.clave', 'entidad');
        // El mensaje de «ya es cliente» no revela el nombre del cliente ajeno.
        $this->api('POST', 'oportunidades/rapida', ['prospecto_id' => $this->p1->id])
            ->assertStatus(422)->assertDontSee('Comercial Ajena');
    }

    // ── Dialpad ───────────────────────────────────────────────────────────

    public function test_dialpad_no_lista_ni_clasifica_ajenos(): void
    {
        $llamada = fn (?object $entidad) => CrmActividad::create([
            'empresa_id' => $this->enterprise->id, 'entidad_type' => $entidad ? $entidad::class : null,
            'entidad_id' => $entidad?->id, 'vendedor_id' => $this->propio->id, 'tipo' => 'llamada',
            'descripcion' => 'Llamada', 'fecha_actividad' => now(), 'fuente' => 'dialpad',
        ]);
        $propias = [$llamada($this->c1), $llamada(null), $llamada($this->contactos['p1'])];
        $ajenas = [$llamada($this->c2), $llamada($this->p2), $llamada($this->contactos['c2'])];

        $this->assertIds($propias, $this->api('GET', 'integraciones/dialpad/llamadas'));

        foreach ($ajenas as $ajena) {
            $this->api('PATCH', "integraciones/dialpad/llamadas/{$ajena->id}/clasificar", ['resultado' => 'intruso'])
                ->assertNotFound();
            $this->assertNull($ajena->fresh()->resultado);
        }

        foreach ([['cliente', $this->c2], ['prospecto', $this->p2], ['contacto', $this->contactos['c2']]] as [$tipo, $destino]) {
            $this->api('PATCH', "integraciones/dialpad/llamadas/{$propias[1]->id}/clasificar", [
                'entidad_tipo' => $tipo, 'entidad_id' => $destino->id,
            ])->assertNotFound();
        }
        $this->assertNull($propias[1]->fresh()->entidad_id);
        $this->api('PATCH', "integraciones/dialpad/llamadas/{$propias[1]->id}/clasificar", [
            'entidad_tipo' => 'cliente', 'entidad_id' => $this->c1->id,
        ])->assertOk();
    }

    // ── Gerencia y apagado ────────────────────────────────────────────────

    public function test_gerencia_sigue_viendo_todo(): void
    {
        $this->gerencia();
        $this->actividad($this->c2);
        $this->evento($this->c2);

        $this->api('GET', 'contactos')->assertOk()->assertJsonPath('meta.total', 5);
        $this->api('GET', "contactos/{$this->contactos['c2']->id}")->assertOk();
        $this->api('GET', "whatsapp/destinatarios?entidad_tipo=cliente&entidad_id={$this->c2->id}")->assertOk();
        $this->api('GET', 'actividades')->assertOk()->assertJsonCount(1, 'data');
        $this->api('GET', "cliente/{$this->c2->id}/historial")->assertOk()->assertJsonCount(1, 'data');
        $this->api('GET', "agenda?vendedor_id={$this->propio->id}")->assertOk()->assertJsonCount(1, 'data');
        $this->api('POST', 'oportunidades/rapida', ['cliente_id' => $this->c3->id])->assertCreated();
    }

    public function test_apagado_como_hoy(): void
    {
        $this->interruptor(false);
        $actividad = $this->actividad($this->c2);
        $evento = $this->evento($this->c2);
        $oportunidad = $this->oportunidad($this->c2);

        $this->api('GET', "whatsapp/destinatarios?entidad_tipo=cliente&entidad_id={$this->c2->id}")
            ->assertOk()->assertJsonCount(2, 'data.destinatarios');
        $this->api('GET', "whatsapp/destinatarios?entidad_tipo=oportunidad&entidad_id={$oportunidad->id}")
            ->assertOk()->assertJsonCount(2, 'data.destinatarios');
        $this->api('GET', 'contactos')->assertOk()->assertJsonPath('meta.total', 5);
        $this->api('PUT', "contactos/{$this->contactos['c2']->id}", ['cargo' => 'x'])->assertOk();
        $this->api('POST', 'contactos', ['entidad_tipo' => 'cliente', 'entidad_id' => $this->c2->id, 'nombre' => 'x'])->assertCreated();
        $this->assertIds([$actividad], $this->api('GET', 'actividades'));
        $this->api('GET', "actividades/{$actividad->id}")->assertOk();
        $this->api('GET', "cliente/{$this->c2->id}/historial")->assertOk();
        $this->api('GET', 'cliente/999999/historial')->assertOk();
        $this->assertIds([$evento], $this->api('GET', "agenda?vendedor_id={$this->propio->id}"));
        $this->api('PUT', "agenda/{$evento->id}", ['titulo' => 'x'])->assertOk();
        $this->api('POST', 'seguimientos', [
            'entidad_tipo' => 'cliente', 'entidad_id' => $this->c2->id,
            'actividad' => ['tipo' => 'nota', 'descripcion' => 'x'],
        ])->assertStatus(422);
        // Un pendiente por asignar se abre como hoy.
        $this->api('POST', 'oportunidades/rapida', ['cliente_id' => $this->c3->id])->assertCreated();
        $this->api('POST', 'oportunidades', ['cliente_id' => $this->c3->id, 'vendedor_id' => $this->propio->id, 'nombre' => 'x'])->assertCreated();
        $this->api('POST', 'mi-dia/actividades', [
            'cliente_id' => $this->c3->id,
            'actividad' => ['tipo' => 'nota', 'descripcion' => 'x', 'etiqueta_id' => $this->etiqueta->id],
        ])->assertCreated();
    }
}
