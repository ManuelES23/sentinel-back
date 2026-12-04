<?php

namespace Tests\Feature\Empaque;

use App\Models\PreEmbarqueEmpaque;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesEloteBinsFixtures;
use Tests\TestCase;

/**
 * Mientras se escanea un pre-embarque pueden pedir más (o menos) posiciones.
 * El número de espacios se puede cambiar con el pre-embarque abierto, pero
 * nunca por debajo de una posición que ya tiene pallet.
 */
class PreEmbarqueEspaciosTest extends TestCase
{
    use CreatesEloteBinsFixtures;
    use RefreshDatabase;

    private const BASE = '/api/splendidfarms/operacion-agricola/empaque/pre-embarques';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpEloteBinsFixtures();
        Sanctum::actingAs($this->actingUser);
    }

    private function crearPreEmbarque(int $espacios, array $posicionesOcupadas = []): PreEmbarqueEmpaque
    {
        $pre = PreEmbarqueEmpaque::create([
            'temporada_id' => $this->temporadaBins->id,
            'entity_id' => $this->entity->id,
            'folio_pre_embarque' => 'PRE-TEST-'.uniqid(),
            'espacios_caja' => $espacios,
            'status' => 'abierto',
            'created_by' => $this->actingUser->id,
        ]);

        foreach ($posicionesOcupadas as $posicion) {
            $pallet = $this->crearProduccionBins(['en_cuarto_frio' => true]);
            $pre->detalles()->create(['produccion_id' => $pallet->id, 'posicion_carga' => $posicion]);
        }

        return $pre;
    }

    private function cambiar(PreEmbarqueEmpaque $pre, $espacios)
    {
        return $this->patchJson(self::BASE."/{$pre->id}/espacios", ['espacios_caja' => $espacios]);
    }

    public function test_un_pre_embarque_lleno_acepta_dos_posiciones_mas_y_sigue_escaneando(): void
    {
        $pre = $this->crearPreEmbarque(2, [1, 2]);
        $this->assertTrue($pre->isFull());

        $this->cambiar($pre, 4)
            ->assertOk()
            ->assertJsonPath('data.espacios_caja', 4);

        $pre->refresh();
        $this->assertSame(4, $pre->espacios_caja);
        $this->assertFalse($pre->isFull());
        $this->assertSame(3, $pre->nextPosition());
    }

    public function test_se_puede_bajar_mientras_no_haya_pallet_en_las_posiciones_que_se_quitan(): void
    {
        $pre = $this->crearPreEmbarque(22, [1, 2, 3]);

        $this->cambiar($pre, 3)->assertOk();

        $this->assertSame(3, $pre->fresh()->espacios_caja);
    }

    public function test_no_se_puede_bajar_por_debajo_de_una_posicion_ocupada(): void
    {
        // Pallets en 1 y 5 (la 2-4 se liberaron al quitar pallets).
        $pre = $this->crearPreEmbarque(10, [1, 5]);

        $this->cambiar($pre, 4)
            ->assertStatus(422)
            ->assertJsonPath('message', 'No se puede bajar a 4 posiciones: la posición 5 tiene un pallet. Quítalo o cámbialo de lugar primero.');

        $this->assertSame(10, $pre->fresh()->espacios_caja);
        $this->cambiar($pre, 5)->assertOk();
    }

    public function test_valida_el_rango_de_posiciones(): void
    {
        $pre = $this->crearPreEmbarque(22);

        $this->cambiar($pre, 0)->assertStatus(422)->assertJsonValidationErrors('espacios_caja');
        $this->cambiar($pre, 51)->assertStatus(422)->assertJsonValidationErrors('espacios_caja');
        $this->cambiar($pre, 'x')->assertStatus(422)->assertJsonValidationErrors('espacios_caja');
        $this->assertSame(22, $pre->fresh()->espacios_caja);
    }

    public function test_no_se_cambia_un_pre_embarque_que_ya_no_esta_abierto(): void
    {
        $pre = $this->crearPreEmbarque(22);
        $pre->update(['status' => 'completado']);

        $this->cambiar($pre, 24)->assertStatus(422);

        $this->assertSame(22, $pre->fresh()->espacios_caja);
    }
}
