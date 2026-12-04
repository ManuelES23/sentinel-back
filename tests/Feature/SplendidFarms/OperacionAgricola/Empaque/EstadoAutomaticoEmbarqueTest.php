<?php

namespace Tests\Feature\SplendidFarms\OperacionAgricola\Empaque;

use App\Models\DestinoEmbarque;
use App\Models\EmbarqueEmpaque;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesEloteBinsFixtures;
use Tests\TestCase;

/**
 * Estado automático del embarque: al registrarse (con o sin manifiesto) queda
 * «En tránsito»; a mano solo se marca «Entregado» o se regresa a «En tránsito».
 * «Programado» y «Cargando» viven en el pre-embarque (el front los muestra).
 */
class EstadoAutomaticoEmbarqueTest extends TestCase
{
    use CreatesEloteBinsFixtures;
    use RefreshDatabase;

    private const EMBARQUES = '/api/splendidfarms/operacion-agricola/empaque/embarques';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpEloteBinsFixtures();
        Sanctum::actingAs($this->actingUser);
    }

    private function embarcar(array $extra = []): TestResponse
    {
        $pallet = $this->crearProduccionBins(['en_cuarto_frio' => true, 'peso_neto_kg' => 500]);
        $destino = DestinoEmbarque::create(['enterprise_id' => $this->enterprise->id, 'nombre' => 'McAllen', 'is_active' => true]);

        return $this->postJson(self::EMBARQUES, array_merge([
            'temporada_id' => $this->temporadaBins->id,
            'entity_id' => $this->entity->id,
            'tipo_venta' => 'exportacion',
            'fecha_embarque' => '2026-02-10',
            'destino_embarque_id' => $destino->id,
            'pallets' => [['id' => $pallet->id, 'posicion_carga' => 1]],
        ], $extra));
    }

    private function embarque(string $status): EmbarqueEmpaque
    {
        static $n = 0;
        $n++;

        return EmbarqueEmpaque::create([
            'temporada_id' => $this->temporadaBins->id,
            'entity_id' => $this->entity->id,
            'folio_embarque' => 'EMB-PRUEBA-'.$n,
            'tipo_venta' => 'exportacion',
            'fecha_embarque' => '2026-02-10',
            'status' => $status,
        ]);
    }

    public function test_al_registrar_queda_en_transito_con_o_sin_manifiesto(): void
    {
        $this->embarcar(['genera_manifiesto' => true, 'manifiesto' => 'MAN-1'])
            ->assertCreated()->assertJsonPath('data.status', 'en_transito');
        $this->embarcar(['genera_manifiesto' => false])
            ->assertCreated()->assertJsonPath('data.status', 'en_transito');
    }

    public function test_ignora_el_estado_que_manda_un_front_viejo_al_registrar(): void
    {
        $this->embarcar(['status' => 'programado'])
            ->assertCreated()->assertJsonPath('data.status', 'en_transito');
    }

    public function test_editar_el_embarque_no_cambia_su_estado(): void
    {
        $embarque = $this->embarque('entregado');

        $this->putJson(self::EMBARQUES.'/'.$embarque->id, ['status' => 'programado', 'observaciones' => 'Nota'])
            ->assertOk()->assertJsonPath('data.status', 'entregado');

        $this->assertSame('entregado', $embarque->fresh()->status);
        $this->assertSame('Nota', $embarque->fresh()->observaciones);
    }

    public function test_a_mano_solo_entregado_o_regresar_a_en_transito(): void
    {
        $embarque = $this->embarque('en_transito');

        $this->patchJson(self::EMBARQUES.'/'.$embarque->id.'/estado', ['status' => 'entregado'])
            ->assertOk()->assertJsonPath('data.status', 'entregado');
        $this->patchJson(self::EMBARQUES.'/'.$embarque->id.'/estado', ['status' => 'en_transito'])
            ->assertOk()->assertJsonPath('data.status', 'en_transito');

        foreach (['programado', 'cargando'] as $estado) {
            $this->patchJson(self::EMBARQUES.'/'.$embarque->id.'/estado', ['status' => $estado])
                ->assertStatus(422)
                ->assertJsonPath('errors.status.0', 'Ese estado lo pone el sistema: un embarque registrado va «En tránsito» y solo se marca «Entregado».');
        }
        $this->patchJson(self::EMBARQUES.'/'.$embarque->id.'/estado', ['status' => 'cancelado'])
            ->assertStatus(422)
            ->assertJsonPath('errors.status.0', 'Ese estado no se puede elegir. Para cancelar un embarque, elimínalo.');

        $this->assertSame('en_transito', $embarque->fresh()->status);
    }

    public function test_la_migracion_pasa_los_programados_y_cargando_a_en_transito(): void
    {
        $programado = $this->embarque('programado');
        $cargando = $this->embarque('cargando');
        $entregado = $this->embarque('entregado');
        $cancelado = $this->embarque('cancelado');
        $borrado = $this->embarque('programado');
        $borrado->delete();

        $migracion = require database_path('migrations/2026_12_03_100000_embarques_registrados_en_transito.php');
        $migracion->up();
        $migracion->up(); // repetible

        $this->assertSame('en_transito', $programado->fresh()->status);
        $this->assertSame('en_transito', $cargando->fresh()->status);
        $this->assertSame('entregado', $entregado->fresh()->status);
        $this->assertSame('cancelado', $cancelado->fresh()->status);
        $this->assertSame('en_transito', EmbarqueEmpaque::withTrashed()->find($borrado->id)->status);
    }
}
