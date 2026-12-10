<?php

namespace Tests\Feature\CRM;

use App\Events\CRM\AgendaUpdated;
use App\Events\CRM\OportunidadUpdated;
use App\Models\CRM\CrmActividad;
use App\Models\CRM\CrmAgenda;
use App\Models\CRM\CrmCliente;
use App\Models\CRM\CrmConfiguracionComercial;
use App\Models\CRM\CrmOportunidad;
use App\Models\CRM\CrmOutlookConexion;
use App\Models\CRM\CrmOutlookEventoMapeado;
use App\Models\CRM\CrmProspecto;
use App\Models\CRM\CrmVendedor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Concerns\CreatesCrmFixtures;
use Tests\TestCase;

/**
 * Traspaso de cartera (spec 2026-12-02 §4b): con `clientes_por_vendedor`
 * encendido, al cambiar el vendedor de un cliente o prospecto sus
 * oportunidades abiertas y sus pendientes futuros se van con el nuevo.
 */
class CarteraTraspasoTest extends TestCase
{
    use CreatesCrmFixtures;
    use RefreshDatabase;

    private CrmVendedor $a;

    private CrmVendedor $b;

    private CrmCliente $cliente;

    private CrmProspecto $prospecto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCrmFixtures();
        Sanctum::actingAs($this->actingUser);

        $this->a = CrmVendedor::create(['empresa_id' => $this->enterprise->id, 'nombre' => 'A', 'activo' => true]);
        $this->b = CrmVendedor::create(['empresa_id' => $this->enterprise->id, 'nombre' => 'B', 'activo' => true]);

        $this->cliente = $this->clienteDe($this->a, 'Comercial Uno');
        $this->prospecto = CrmProspecto::create([
            'empresa_id' => $this->enterprise->id, 'nombre' => 'Prospecto Uno', 'estatus' => 'nuevo',
            'vendedor_id' => $this->a->id,
        ]);

        $this->otorgarPermisosCrm('clientes', 'clientes', ['ver', 'crear', 'editar', 'asignar_vendedor']);
        $this->otorgarPermisosCrm('prospectos', 'prospectos', ['ver', 'editar', 'asignar_vendedor']);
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

    private function clienteDe(?CrmVendedor $vendedor, string $nombre): CrmCliente
    {
        return CrmCliente::create([
            'empresa_id' => $this->enterprise->id, 'nombre' => $nombre, 'estatus' => 'activo',
            'vendedor_id' => $vendedor?->id,
        ]);
    }

    private function oportunidad(Model $entidad, CrmVendedor $vendedor, string $etapa = 'propuesta'): CrmOportunidad
    {
        return CrmOportunidad::create([
            'empresa_id' => $this->enterprise->id,
            $entidad instanceof CrmCliente ? 'cliente_id' : 'prospecto_id' => $entidad->getKey(),
            'vendedor_id' => $vendedor->id,
            'nombre' => 'Oportunidad '.$etapa,
            'etapa' => $etapa,
        ]);
    }

    private function evento(Model $entidad, int $dias = 2, bool $completado = false): CrmAgenda
    {
        return CrmAgenda::create([
            'empresa_id' => $this->enterprise->id,
            'vendedor_id' => $this->a->id,
            'entidad_type' => $entidad::class,
            'entidad_id' => $entidad->getKey(),
            'tipo' => 'llamada',
            'titulo' => 'Seguimiento',
            'fecha_inicio' => now()->addDays($dias),
            'fecha_fin' => now()->addDays($dias)->addHour(),
            'completado' => $completado,
        ]);
    }

    /** @return array{futuro: CrmAgenda, pasado: CrmAgenda, completado: CrmAgenda} */
    private function agendaDe(Model $entidad): array
    {
        return [
            'futuro' => $this->evento($entidad),
            'pasado' => $this->evento($entidad, -2),
            'completado' => $this->evento($entidad, 3, true),
        ];
    }

    private function assertVendedor(CrmVendedor $esperado, Model ...$registros): void
    {
        foreach ($registros as $registro) {
            $this->assertSame($esperado->id, $registro->fresh()->vendedor_id, $registro::class." #{$registro->getKey()}");
        }
    }

    private function assertAgendaTraspasada(array $agenda): void
    {
        $this->assertVendedor($this->b, $agenda['futuro']);
        $this->assertVendedor($this->a, $agenda['pasado'], $agenda['completado']);
    }

    /** @return list<string> notas de sistema de la oportunidad */
    private function notasDe(CrmOportunidad $oportunidad): array
    {
        return CrmActividad::where('entidad_type', CrmOportunidad::class)
            ->where('entidad_id', $oportunidad->id)
            ->where('tipo', 'nota')
            ->where('fuente', 'sistema')
            ->pluck('descripcion')
            ->all();
    }

    private function asignarCliente(?CrmCliente $cliente = null): TestResponse
    {
        $id = ($cliente ?? $this->cliente)->id;

        return $this->api('PATCH', "clientes/{$id}/asignar-vendedor", ['vendedor_id' => $this->b->id])->assertOk();
    }

    private function asignarLote(CrmCliente ...$clientes): TestResponse
    {
        return $this->api('PATCH', 'clientes/asignar-vendedor', [
            'cliente_ids' => array_map(fn ($c) => $c->id, $clientes),
            'vendedor_id' => $this->b->id,
        ])->assertOk();
    }

    private function asignarProspecto(): TestResponse
    {
        return $this->api('PATCH', "prospectos/{$this->prospecto->id}/asignar-vendedor", ['vendedor_id' => $this->b->id])->assertOk();
    }

    /** Importa un Excel que reconoce al cliente por nombre y le empareja el vendedor B. */
    private function importarConVendedor(CrmCliente $cliente): TestResponse
    {
        Storage::fake('local');
        $libro = new Spreadsheet;
        $libro->getActiveSheet()->fromArray([['Clave', 'Razón Social', 'Vendedor'], [7, $cliente->nombre, '002 Vendedor B']], null, 'A1');
        $ruta = tempnam(sys_get_temp_dir(), 'cli').'.xlsx';
        (new Xlsx($libro))->save($ruta);

        $token = $this->withHeaders($this->crmHeaders())->post(
            '/api/crm/clientes/importar/revisar',
            ['archivo' => new UploadedFile($ruta, 'clientes.xlsx', null, null, true)],
            ['Accept' => 'application/json'],
        )->assertOk()->json('data.token');

        return $this->api('POST', 'clientes/importar', [
            'token' => $token,
            'vendedores' => [['texto' => '002 Vendedor B', 'vendedor_id' => $this->b->id]],
        ])->assertOk();
    }

    // ── Rutas de asignar ──────────────────────────────────────────────────

    public function test_reasignar_cliente_mueve_abiertas(): void
    {
        $o1 = $this->oportunidad($this->cliente, $this->a);
        $o2 = $this->oportunidad($this->cliente, $this->a, 'cerrado_ganado');
        $o3 = $this->oportunidad($this->cliente, $this->a, 'cerrado_perdido');
        $ajena = $this->oportunidad($this->clienteDe($this->a, 'Otro Cliente'), $this->a);

        $this->asignarCliente();

        $this->assertVendedor($this->b, $o1);
        $this->assertVendedor($this->a, $o2, $o3, $ajena);
        $this->assertSame(['Pasó de A a B al reasignar el cliente'], $this->notasDe($o1));
        $this->assertSame([], array_merge($this->notasDe($o2), $this->notasDe($o3), $this->notasDe($ajena)));
    }

    public function test_agenda_futura_pasa_pasada_se_queda(): void
    {
        $agenda = $this->agendaDe($this->oportunidad($this->cliente, $this->a));
        $deCerrada = $this->evento($this->oportunidad($this->cliente, $this->a, 'cerrado_ganado'));

        $this->asignarCliente();

        $this->assertAgendaTraspasada($agenda);
        $this->assertVendedor($this->a, $deCerrada);
    }

    public function test_agenda_directa_del_cliente_pasa(): void
    {
        Event::fake([AgendaUpdated::class]);
        $agenda = $this->agendaDe($this->cliente);
        $ajeno = $this->evento($this->clienteDe($this->a, 'Otro Cliente'));

        $this->asignarCliente();

        $this->assertAgendaTraspasada($agenda);
        $this->assertVendedor($this->a, $ajeno);
        Event::assertDispatchedTimes(AgendaUpdated::class, 1);
        Event::assertDispatched(AgendaUpdated::class, fn (AgendaUpdated $e) => $e->action === 'updated'
            && $e->data['id'] === $agenda['futuro']->id
            && $e->data['vendedor']['nombre'] === 'B');
    }

    /**
     * Un pendiente no tenía dueño: lo que alguien ya trabaja en él se queda con
     * quien lo trabaja (spec 2026-12-10 §4).
     */
    public function test_lote_pendientes_no_mueve_lo_que_otros_trabajan(): void
    {
        $sinVendedor = $this->clienteDe(null, 'Pendiente Uno');
        $otroPendiente = $this->clienteDe(null, 'Pendiente Dos');
        $o4 = $this->oportunidad($sinVendedor, $this->a);
        $o5 = $this->oportunidad($otroPendiente, $this->a);
        $agenda = $this->agendaDe($sinVendedor);
        // Ya tiene vendedor: el lote lo omite y no le mueve nada.
        $omitida = $this->oportunidad($this->cliente, $this->a);
        Event::fake([OportunidadUpdated::class, AgendaUpdated::class]);

        $this->asignarLote($sinVendedor, $otroPendiente, $this->cliente)->assertJsonPath('data.asignados', 2);

        $this->assertVendedor($this->b, $sinVendedor, $otroPendiente);
        $this->assertVendedor($this->a, $o4, $o5, $omitida, ...array_values($agenda));
        $this->assertSame([], $this->notasDe($o4));
        Event::assertNotDispatched(OportunidadUpdated::class);
        Event::assertNotDispatched(AgendaUpdated::class);
    }

    /** Solo pasa lo del dueño anterior; lo que otro vendedor trabaja sobre el cliente se queda con él. */
    public function test_reasignar_no_mueve_las_oportunidades_de_otro_vendedor(): void
    {
        $c = CrmVendedor::create(['empresa_id' => $this->enterprise->id, 'nombre' => 'C', 'activo' => true]);
        foreach ([[$this->cliente, 'asignarCliente'], [$this->prospecto, 'asignarProspecto']] as [$entidad, $asignar]) {
            $deA = $this->oportunidad($entidad, $this->a);
            $deC = $this->oportunidad($entidad, $c);
            $eventoDeC = $this->evento($deC);
            $eventoDeC->update(['vendedor_id' => $c->id]);
            $directoDeC = $this->evento($entidad);
            $directoDeC->update(['vendedor_id' => $c->id]);

            $this->{$asignar}();

            $this->assertVendedor($this->b, $deA);
            $this->assertVendedor($c, $deC, $eventoDeC, $directoDeC);
            $this->assertSame([], $this->notasDe($deC));
        }
    }

    public function test_reasignar_prospecto_mueve_abiertas(): void
    {
        $abierta = $this->oportunidad($this->prospecto, $this->a);
        $cerrada = $this->oportunidad($this->prospecto, $this->a, 'cerrado_perdido');
        $agendaOportunidad = $this->agendaDe($abierta);
        $agendaDirecta = $this->agendaDe($this->prospecto);
        // Mismo id en otra tabla: no es del prospecto.
        $deCliente = $this->oportunidad($this->cliente, $this->a);

        $this->asignarProspecto();

        $this->assertVendedor($this->b, $abierta);
        $this->assertVendedor($this->a, $cerrada, $deCliente);
        $this->assertAgendaTraspasada($agendaOportunidad);
        $this->assertAgendaTraspasada($agendaDirecta);
        $this->assertSame(['Pasó de A a B al reasignar el prospecto'], $this->notasDe($abierta));
    }

    public function test_eventos_realtime(): void
    {
        $o1 = $this->oportunidad($this->cliente, $this->a);
        $o2 = $this->oportunidad($this->cliente, $this->a, 'prospeccion');
        $this->oportunidad($this->cliente, $this->a, 'cerrado_ganado');
        // Ya era del nuevo vendedor: no se mueve ni se anuncia.
        $yaDeB = $this->oportunidad($this->cliente, $this->b);
        Event::fake([OportunidadUpdated::class]);

        $this->asignarCliente();

        Event::assertDispatchedTimes(OportunidadUpdated::class, 2);
        foreach ([$o1, $o2] as $movida) {
            Event::assertDispatched(OportunidadUpdated::class, fn (OportunidadUpdated $e) => $e->action === 'updated'
                && $e->data['id'] === $movida->id
                && $e->data['vendedor']['nombre'] === 'B');
        }
        $this->assertSame([], $this->notasDe($yaDeB));
    }

    // ── Outlook ───────────────────────────────────────────────────────────

    private function conexionOutlook(CrmVendedor $vendedor): CrmOutlookConexion
    {
        return CrmOutlookConexion::create([
            'empresa_id' => $this->enterprise->id,
            'crm_vendedor_id' => $vendedor->id,
            'email_outlook' => "{$vendedor->nombre}@example.com",
            'access_token' => "token-{$vendedor->nombre}",
            'refresh_token' => 'refresh',
            'token_expires_at' => now()->addHour(),
        ]);
    }

    private function mapeo(CrmAgenda $evento, CrmOutlookConexion $conexion, string $idOutlook): CrmOutlookEventoMapeado
    {
        return CrmOutlookEventoMapeado::create([
            'crm_agenda_id' => $evento->id,
            'crm_outlook_conexion_id' => $conexion->id,
            'outlook_event_id' => $idOutlook,
            'ultima_actualizacion_enviada_at' => now(),
        ]);
    }

    public function test_la_copia_de_outlook_pasa_al_calendario_del_nuevo(): void
    {
        $deA = $this->conexionOutlook($this->a);
        $deB = $this->conexionOutlook($this->b);
        $agenda = $this->agendaDe($this->cliente);
        $movido = $this->mapeo($agenda['futuro'], $deA, 'evt-futuro');
        $quieto = $this->mapeo($agenda['pasado'], $deA, 'evt-pasado');
        Http::fake(['graph.microsoft.com/*' => Http::response(['id' => 'evt-de-b'], 201)]);

        $this->asignarCliente();

        $this->assertNull($movido->fresh()->crm_agenda_id);
        $this->assertSame($agenda['pasado']->id, $quieto->fresh()->crm_agenda_id);

        $this->artisan('agenda:sincronizar-outlook')->assertExitCode(0);

        // La copia del anterior se borra y la del nuevo se crea en su cuenta.
        Http::assertSent(fn ($r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/me/events/evt-futuro')
            && $r->hasHeader('Authorization', 'Bearer token-A'));
        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/me/events')
            && $r->hasHeader('Authorization', 'Bearer token-B'));
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
        $this->assertNull($movido->fresh());
        $this->assertDatabaseHas('crm_outlook_eventos_mapeados', [
            'crm_agenda_id' => $agenda['futuro']->id,
            'crm_outlook_conexion_id' => $deB->id,
            'outlook_event_id' => 'evt-de-b',
        ]);
    }

    // ── Otras rutas que cambian el vendedor ───────────────────────────────

    public function test_editar_cambiando_vendedor_mueve_abiertas(): void
    {
        foreach (['clientes' => [$this->cliente, 'el cliente'], 'prospectos' => [$this->prospecto, 'el prospecto']] as $url => [$entidad, $quien]) {
            $abierta = $this->oportunidad($entidad, $this->a);
            $agenda = $this->agendaDe($entidad);
            Event::fake([OportunidadUpdated::class]);

            $this->api('PUT', "{$url}/{$entidad->id}", ['nombre' => $entidad->nombre, 'vendedor_id' => $this->b->id])->assertOk();

            $this->assertVendedor($this->b, $entidad, $abierta);
            $this->assertAgendaTraspasada($agenda);
            $this->assertSame(["Pasó de A a B al reasignar {$quien}"], $this->notasDe($abierta));
            Event::assertDispatchedTimes(OportunidadUpdated::class, 1);
        }
    }

    public function test_editar_sin_cambiar_vendedor_no_mueve(): void
    {
        foreach (['clientes' => $this->cliente, 'prospectos' => $this->prospecto] as $url => $entidad) {
            // Oportunidad de otro vendedor sobre la cartera de A.
            $deB = $this->oportunidad($entidad, $this->b);

            foreach ([['notas' => 'x', 'vendedor_id' => $this->a->id], ['notas' => 'y']] as $envio) {
                $this->api('PUT', "{$url}/{$entidad->id}", ['nombre' => $entidad->nombre] + $envio)->assertOk();
            }

            $this->assertVendedor($this->b, $deB);
            $this->assertSame([], $this->notasDe($deB));
        }
    }

    public function test_editar_quitando_vendedor_no_mueve(): void
    {
        $abierta = $this->oportunidad($this->cliente, $this->a);
        $evento = $this->evento($this->cliente);

        $this->api('PUT', "clientes/{$this->cliente->id}", ['vendedor_id' => null])->assertOk();

        // Sin vendedor nuevo no hay a quién pasarlas.
        $this->assertNull($this->cliente->fresh()->vendedor_id);
        $this->assertVendedor($this->a, $abierta, $evento);
    }

    /** La importación solo asigna pendientes: no había dueño anterior, así que no mueve nada. */
    public function test_importar_que_asigna_vendedor_no_mueve_lo_de_otros(): void
    {
        $this->interruptor(true);
        $sinVendedor = $this->clienteDe(null, 'Importado Uno');
        $abierta = $this->oportunidad($sinVendedor, $this->a);
        $agenda = $this->agendaDe($sinVendedor);
        Event::fake([OportunidadUpdated::class, AgendaUpdated::class]);

        $this->importarConVendedor($sinVendedor)->assertJsonPath('data.actualizados', 1);

        $this->assertVendedor($this->b, $sinVendedor);
        $this->assertVendedor($this->a, $abierta, ...array_values($agenda));
        $this->assertSame([], $this->notasDe($abierta));
        Event::assertNotDispatched(OportunidadUpdated::class);
        Event::assertNotDispatched(AgendaUpdated::class);
    }

    // ── Interruptor apagado ───────────────────────────────────────────────

    public function test_apagado_no_mueve(): void
    {
        $this->interruptor(false);
        $pendiente = $this->clienteDe(null, 'Pendiente Uno');
        $porImportar = $this->clienteDe(null, 'Importado Uno');
        $porEditar = $this->clienteDe($this->a, 'Editado Uno');
        $oportunidades = array_map(
            fn (Model $entidad) => $this->oportunidad($entidad, $this->a),
            [$this->cliente, $pendiente, $porImportar, $porEditar, $this->prospecto],
        );
        $eventos = array_map(fn (Model $entidad) => $this->evento($entidad), [$this->cliente, $this->prospecto, $oportunidades[0]]);
        Event::fake([OportunidadUpdated::class, AgendaUpdated::class]);

        $this->asignarCliente();
        $this->asignarLote($pendiente);
        $this->asignarProspecto();
        $this->importarConVendedor($porImportar);
        $this->api('PUT', "clientes/{$porEditar->id}", ['vendedor_id' => $this->b->id])->assertOk();

        $this->assertVendedor($this->b, $this->cliente, $pendiente, $porImportar, $porEditar, $this->prospecto);
        $this->assertVendedor($this->a, ...$oportunidades, ...$eventos);
        foreach ($oportunidades as $oportunidad) {
            $this->assertSame([], $this->notasDe($oportunidad));
        }
        Event::assertNotDispatched(OportunidadUpdated::class);
        Event::assertNotDispatched(AgendaUpdated::class);
    }
}
