<?php

namespace Tests\Feature\Empaque;

use App\Models\Entity;
use App\Models\EmbarqueEmpaque;
use App\Models\EmbarqueEmpaqueDetalle;
use App\Models\PreEmbarqueEmpaque;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesEloteBinsFixtures;
use Tests\TestCase;

/**
 * Un tráiler puede empezar a cargar en un empaque y terminar en otro:
 * cada renglón recuerda en qué empaque se cargó y el pre-embarque sabe
 * dónde está cargando ahora.
 */
class PreEmbarqueVariosEmpaquesTest extends TestCase
{
    use CreatesEloteBinsFixtures;
    use RefreshDatabase;

    private const BASE = '/api/splendidfarms/operacion-agricola/empaque/pre-embarques';

    private Entity $empaqueB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpEloteBinsFixtures();
        Sanctum::actingAs($this->actingUser);

        $this->empaqueB = Entity::create([
            'branch_id' => $this->entity->branch_id,
            'entity_type_id' => $this->entity->entity_type_id,
            'code' => 'EMP-002',
            'name' => 'Empaque Norte',
            'slug' => 'empaque-norte',
            'is_active' => true,
        ]);
    }

    private function crearPre(Entity $entity, ?Entity $actual = null): PreEmbarqueEmpaque
    {
        return PreEmbarqueEmpaque::create([
            'temporada_id' => $this->temporadaBins->id,
            'entity_id' => $entity->id,
            'entity_actual_id' => ($actual ?? $entity)->id,
            'folio_pre_embarque' => 'PRE-TEST-'.uniqid(),
            'espacios_caja' => 22,
            'status' => 'abierto',
            'created_by' => $this->actingUser->id,
        ]);
    }

    private function palletEn(Entity $entity)
    {
        return $this->crearProduccionBins([
            'entity_id' => $entity->id,
            'en_cuarto_frio' => true,
            'pallet_qr_id' => (string) \Illuminate\Support\Str::uuid(),
        ]);
    }

    public function test_al_crear_queda_cargando_en_su_empaque(): void
    {
        $this->postJson(self::BASE, [
            'temporada_id' => $this->temporadaBins->id,
            'entity_id' => $this->entity->id,
        ])->assertCreated();

        $pre = PreEmbarqueEmpaque::firstOrFail();
        $this->assertSame($this->entity->id, $pre->entity_actual_id);
        $this->assertSame($this->entity->id, $pre->empaqueActualId());
    }

    public function test_escanear_guarda_el_empaque_de_carga(): void
    {
        $pre = $this->crearPre($this->entity);
        $pallet = $this->palletEn($this->entity);

        $this->postJson(self::BASE."/{$pre->id}/scan", ['qr_code' => $pallet->pallet_qr_id])->assertOk();

        $this->assertSame($this->entity->id, $pre->detalles()->first()->entity_id);
    }

    public function test_no_escanea_un_pallet_de_otro_empaque(): void
    {
        $pre = $this->crearPre($this->entity);
        $pallet = $this->palletEn($this->empaqueB);

        $this->postJson(self::BASE."/{$pre->id}/scan", ['qr_code' => $pallet->pallet_qr_id])
            ->assertStatus(422)
            ->assertJsonPath('message', "El pallet {$pallet->numero_pallet} es de Empaque Norte. Para cargarlo ahí, pasa el pre-embarque a ese empaque con «Continuar en otro empaque».");

        $this->assertSame(0, $pre->detalles()->count());
    }

    public function test_la_migracion_rellena_el_empaque_de_carga(): void
    {
        $pre = $this->crearPre($this->entity);
        DB::table('pre_embarques_empaque')->where('id', $pre->id)->update(['entity_actual_id' => null]);

        $palletB = $this->palletEn($this->empaqueB);
        $detConPallet = $pre->detalles()->create(['produccion_id' => $palletB->id, 'posicion_carga' => 1]);
        // Pallet que ya no existe: cae al empaque del encabezado.
        DB::statement('PRAGMA defer_foreign_keys = ON'); // la prueba se revierte, nunca se llega al commit
        $detSinPallet = $pre->detalles()->create(['produccion_id' => 999999, 'posicion_carga' => 2]);

        $embarque = EmbarqueEmpaque::create([
            'temporada_id' => $this->temporadaBins->id,
            'entity_id' => $this->entity->id,
            'folio_embarque' => 'EMB-TEST-1',
            'fecha_embarque' => '2026-02-03',
            'status' => 'registrado',
        ]);
        $embConPallet = EmbarqueEmpaqueDetalle::create([
            'embarque_id' => $embarque->id, 'produccion_id' => $palletB->id, 'numero_pallet' => 'X1',
        ]);
        $embSinPallet = EmbarqueEmpaqueDetalle::create([
            'embarque_id' => $embarque->id, 'produccion_id' => 999998, 'numero_pallet' => 'X2',
        ]);
        DB::table('pre_embarque_empaque_detalles')->update(['entity_id' => null]);
        DB::table('embarque_empaque_detalles')->update(['entity_id' => null]);

        $migracion = require database_path('migrations/2026_12_07_200000_add_carga_por_empaque_to_embarques.php');
        $migracion->rellenar();

        $this->assertSame($this->entity->id, $pre->fresh()->entity_actual_id);
        $this->assertSame($this->empaqueB->id, $detConPallet->fresh()->entity_id);
        $this->assertSame($this->entity->id, $detSinPallet->fresh()->entity_id);
        $this->assertSame($this->empaqueB->id, $embConPallet->fresh()->entity_id);
        $this->assertSame($this->entity->id, $embSinPallet->fresh()->entity_id);
    }

    public function test_el_listado_de_un_empaque_incluye_los_que_cargan_ahi_y_los_que_mando(): void
    {
        $nace_en_a_carga_en_a = $this->crearPre($this->entity);
        $nace_en_a_ahora_en_b = $this->crearPre($this->entity, $this->empaqueB);
        $nace_en_b_carga_en_b = $this->crearPre($this->empaqueB);

        $idsEn = fn (Entity $e) => collect(
            $this->getJson(self::BASE.'?entity_id='.$e->id)->assertOk()->json('data')
        )->pluck('id')->sort()->values()->all();

        // A ve el que carga ahí y el que mandó a B (nació en A y tiene o tuvo pallets de A).
        $palletA = $this->palletEn($this->entity);
        $nace_en_a_ahora_en_b->detalles()->create([
            'produccion_id' => $palletA->id, 'posicion_carga' => 1, 'entity_id' => $this->entity->id,
        ]);

        $this->assertSame(
            collect([$nace_en_a_carga_en_a->id, $nace_en_a_ahora_en_b->id])->sort()->values()->all(),
            $idsEn($this->entity)
        );
        // B ve el que carga ahí ahora (aunque nació en A) y el que nació en B.
        $this->assertSame(
            collect([$nace_en_a_ahora_en_b->id, $nace_en_b_carga_en_b->id])->sort()->values()->all(),
            $idsEn($this->empaqueB)
        );

        $fila = collect($this->getJson(self::BASE.'?entity_id='.$this->entity->id)->json('data'))
            ->firstWhere('id', $nace_en_a_ahora_en_b->id);
        $this->assertSame('Empaque Norte', $fila['entity_actual']['name']);
        $this->assertSame($this->entity->id, $fila['detalles'][0]['entity_id']);
    }

    public function test_show_trae_el_empaque_actual_y_el_de_cada_renglon(): void
    {
        $pre = $this->crearPre($this->entity, $this->empaqueB);
        $pallet = $this->palletEn($this->entity);
        $pre->detalles()->create(['produccion_id' => $pallet->id, 'posicion_carga' => 1, 'entity_id' => $this->entity->id]);

        $this->getJson(self::BASE."/{$pre->id}")
            ->assertOk()
            ->assertJsonPath('data.entity_actual.name', 'Empaque Norte')
            ->assertJsonPath('data.detalles.0.entity.name', 'Empaque Principal');
    }
}
