<?php

namespace Tests\Feature\SplendidFarms\OperacionAgricola;

use App\Events\EmpaqueEnVivoUpdated;
use App\Models\ProcesoEmpaque;
use App\Models\ProduccionEmpaque;
use App\Models\ProduccionEmpaqueDetalle;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Tests\Concerns\CreatesEloteBinsFixtures;
use Tests\TestCase;

/**
 * Aviso en vivo al dashboard de cosecha cuando cambian procesos o pallets de
 * empaque: el front vuelve a consultar «empaque en vivo».
 */
class EmpaqueEnVivoEventoTest extends TestCase
{
    use CreatesEloteBinsFixtures;
    use RefreshDatabase;

    private int $contadorPallets = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpEloteBinsFixtures();
    }

    private function pallet(?ProcesoEmpaque $proceso): ProduccionEmpaque
    {
        $this->contadorPallets++;

        return ProduccionEmpaque::create([
            'temporada_id' => $this->temporadaBins->id,
            'entity_id' => $this->entity->id,
            'proceso_id' => $proceso?->id,
            'folio_produccion' => "PDN-EVT-{$this->contadorPallets}",
            'fecha_produccion' => '2026-12-07',
            'total_cajas' => 40,
            'peso_neto_kg' => 400,
            'status' => 'en_almacen',
        ]);
    }

    private function assertAvisado(?int $loteId, int $procesoId): void
    {
        Event::assertDispatched(
            EmpaqueEnVivoUpdated::class,
            fn (EmpaqueEnVivoUpdated $e) => $e->data === ['lote_id' => $loteId, 'proceso_id' => $procesoId],
        );
    }

    private function escucharAvisos(): void
    {
        Event::fake([EmpaqueEnVivoUpdated::class]);
    }

    public function test_crear_pallet_avisa_con_lote_y_proceso(): void
    {
        $proceso = $this->crearProcesoBins();
        $this->escucharAvisos();

        $this->pallet($proceso);

        Event::assertDispatchedTimes(EmpaqueEnVivoUpdated::class, 1);
        $this->assertAvisado($this->lote->id, $proceso->id);
    }

    public function test_pallet_sin_proceso_no_avisa(): void
    {
        $this->escucharAvisos();

        $this->pallet(null)->delete();

        Event::assertNotDispatched(EmpaqueEnVivoUpdated::class);
    }

    public function test_crear_proceso_avisa(): void
    {
        $this->escucharAvisos();

        $proceso = $this->crearProcesoBins();

        Event::assertDispatchedTimes(EmpaqueEnVivoUpdated::class, 1);
        $this->assertAvisado($this->lote->id, $proceso->id);
    }

    public function test_cerrar_proceso_avisa(): void
    {
        $proceso = $this->crearProcesoBins();
        $this->escucharAvisos();

        $proceso->update(['status' => 'procesado']);

        Event::assertDispatchedTimes(EmpaqueEnVivoUpdated::class, 1);
        $this->assertAvisado($this->lote->id, $proceso->id);
    }

    public function test_cambiar_cantidad_o_lote_del_proceso_avisa(): void
    {
        $proceso = $this->crearProcesoBins();
        $this->escucharAvisos();

        $proceso->update(['cantidad_entrada' => 25]);
        $proceso->update(['lote_id' => null]);

        Event::assertDispatchedTimes(EmpaqueEnVivoUpdated::class, 2);
        $this->assertAvisado(null, $proceso->id);
    }

    public function test_borrar_proceso_avisa(): void
    {
        $proceso = $this->crearProcesoBins();
        $this->escucharAvisos();

        $proceso->delete();

        Event::assertDispatchedTimes(EmpaqueEnVivoUpdated::class, 1);
        $this->assertAvisado($this->lote->id, $proceso->id);
    }

    public function test_cambio_irrelevante_no_avisa(): void
    {
        $proceso = $this->crearProcesoBins();
        $pallet = $this->pallet($proceso);
        $this->escucharAvisos();

        $proceso->update(['observaciones' => 'Solo una nota']);
        $pallet->update(['observaciones' => 'Solo una nota']);

        Event::assertNotDispatched(EmpaqueEnVivoUpdated::class);
    }

    public function test_borrar_pallet_avisa(): void
    {
        $proceso = $this->crearProcesoBins();
        $pallet = $this->pallet($proceso);
        $this->escucharAvisos();

        $pallet->delete();

        Event::assertDispatchedTimes(EmpaqueEnVivoUpdated::class, 1);
        $this->assertAvisado($this->lote->id, $proceso->id);
    }

    public function test_mover_pallet_de_proceso_avisa_al_nuevo_y_al_anterior(): void
    {
        $anterior = $this->crearProcesoBins();
        $nuevo = $this->crearProcesoBins();
        $pallet = $this->pallet($anterior);
        // La relación ya cargada no debe dar el lote del proceso anterior.
        $pallet->load('proceso');
        $nuevo->update(['lote_id' => null]);
        $this->escucharAvisos();

        $pallet->update(['proceso_id' => $nuevo->id]);

        Event::assertDispatchedTimes(EmpaqueEnVivoUpdated::class, 2);
        $this->assertAvisado($this->lote->id, $anterior->id);
        $this->assertAvisado(null, $nuevo->id);
    }

    private function entrada(ProduccionEmpaque $pallet, ProcesoEmpaque $proceso, int $numero): ProduccionEmpaqueDetalle
    {
        return $pallet->detalles()->create([
            'numero_entrada' => $numero,
            'proceso_id' => $proceso->id,
            'fecha_produccion' => '2026-12-07',
            'total_cajas' => 20,
        ]);
    }

    public function test_pallet_mixto_nuevo_avisa_a_los_procesos_de_su_desglose(): void
    {
        $a = $this->crearProcesoBins();
        $b = $this->crearProcesoBins();
        $this->escucharAvisos();

        DB::transaction(function () use ($a, $b) {
            $mixto = $this->pallet(null);
            $this->entrada($mixto, $a, 1);
            $this->entrada($mixto, $b, 2);
            Event::assertNotDispatched(EmpaqueEnVivoUpdated::class);
        });

        Event::assertDispatchedTimes(EmpaqueEnVivoUpdated::class, 2);
        $this->assertAvisado($this->lote->id, $a->id);
        $this->assertAvisado($this->lote->id, $b->id);
    }

    public function test_borrar_pallet_mixto_avisa_una_vez_a_cada_proceso(): void
    {
        $a = $this->crearProcesoBins();
        $b = $this->crearProcesoBins();
        $mixto = $this->pallet(null);
        $this->entrada($mixto, $a, 1);
        $this->entrada($mixto, $b, 2);
        $this->entrada($mixto, $a, 3);
        $this->escucharAvisos();

        $mixto->delete();

        Event::assertDispatchedTimes(EmpaqueEnVivoUpdated::class, 2);
        $this->assertAvisado($this->lote->id, $a->id);
        $this->assertAvisado($this->lote->id, $b->id);
    }

    public function test_mover_o_borrar_una_entrada_avisa(): void
    {
        $a = $this->crearProcesoBins();
        $b = $this->crearProcesoBins();
        $entrada = $this->entrada($this->pallet(null), $a, 1);
        $this->escucharAvisos();

        $entrada->update(['total_cajas' => 25]);
        Event::assertNotDispatched(EmpaqueEnVivoUpdated::class);

        $entrada->update(['proceso_id' => $b->id]);
        Event::assertDispatchedTimes(EmpaqueEnVivoUpdated::class, 2);
        $this->assertAvisado($this->lote->id, $a->id);
        $this->assertAvisado($this->lote->id, $b->id);

        $entrada->delete();
        Event::assertDispatchedTimes(EmpaqueEnVivoUpdated::class, 3);
    }

    public function test_transaccion_revertida_no_avisa(): void
    {
        $proceso = $this->crearProcesoBins();
        $this->escucharAvisos();

        DB::beginTransaction();
        $this->pallet($proceso);
        Event::assertNotDispatched(EmpaqueEnVivoUpdated::class);
        DB::rollBack();

        Event::assertNotDispatched(EmpaqueEnVivoUpdated::class);
    }

    public function test_broadcast_caido_no_rompe_el_guardado(): void
    {
        $proceso = $this->crearProcesoBins();

        Broadcast::extend('falla', fn () => new class extends Broadcaster
        {
            public function auth($request) {}

            public function validAuthenticationResponse($request, $result) {}

            public function broadcast(array $channels, $event, array $payload = [])
            {
                throw new BroadcastException('Reverb no responde');
            }
        });
        config([
            'broadcasting.connections.falla' => ['driver' => 'falla'],
            'broadcasting.default' => 'falla',
        ]);
        Log::spy();

        $pallet = $this->pallet($proceso);

        $this->assertDatabaseHas('produccion_empaque', ['id' => $pallet->id, 'deleted_at' => null]);
        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $mensaje, array $contexto) => $mensaje === 'Empaque en vivo: no se pudo avisar'
                && $contexto['proceso_id'] === $proceso->id
                && $contexto['error'] === 'Reverb no responde');
    }

    public function test_evento_va_al_canal_de_cosecha(): void
    {
        $evento = new EmpaqueEnVivoUpdated(
            'updated',
            ['lote_id' => 7, 'proceso_id' => 9],
            'splendidfarms',
            'operacion-agricola',
            'cosecha',
        );

        $this->assertSame('private-module.splendidfarms.operacion-agricola.cosecha', $evento->broadcastOn()[0]->name);
        $this->assertSame('empaque-en-vivo.updated', $evento->broadcastAs());
        $this->assertSame(['lote_id' => 7, 'proceso_id' => 9], $evento->broadcastWith()['data']);
    }
}
