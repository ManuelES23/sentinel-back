<?php

namespace Tests\Feature\Empaque;

use App\Models\Entity;
use App\Models\EntityType;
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

        // Los dos empaques son de tipo EMPAQUE (el único destino válido al continuar).
        $tipoEmpaque = EntityType::firstOrCreate(
            ['code' => 'EMPAQUE'],
            ['name' => 'Empaque', 'slug' => 'empaque', 'is_active' => true]
        );
        $this->entity->update(['entity_type_id' => $tipoEmpaque->id]);

        $this->empaqueB = Entity::create([
            'branch_id' => $this->entity->branch_id,
            'entity_type_id' => $tipoEmpaque->id,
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

    private function cargar(PreEmbarqueEmpaque $pre, Entity $empaque, int $n = 1): array
    {
        $pallets = [];
        for ($i = 0; $i < $n; $i++) {
            $p = $this->palletEn($empaque);
            $this->postJson(self::BASE."/{$pre->id}/scan", ['qr_code' => $p->pallet_qr_id])->assertOk();
            $pallets[] = $p;
        }

        return $pallets;
    }

    public function test_continuar_pasa_el_pre_embarque_y_saca_del_cuarto_frio_lo_cargado(): void
    {
        $pre = $this->crearPre($this->entity);
        [$p1, $p2] = $this->cargar($pre, $this->entity, 2);
        $statusAntes = $p1->fresh()->status;

        $this->postJson(self::BASE."/{$pre->id}/continuar", [
            'entity_destino_id' => $this->empaqueB->id,
            'nota' => 'Faltaba una tarima',
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', "Pre-embarque {$pre->folio_pre_embarque} en camino a Empaque Norte")
            ->assertJsonPath('data.entity_actual.name', 'Empaque Norte')
            ->assertJsonPath('data.empaque_anterior.name', 'Empaque Principal');

        $pre->refresh();
        $this->assertSame($this->empaqueB->id, $pre->entity_actual_id);
        $this->assertSame('abierto', $pre->status);
        $this->assertFalse($p1->fresh()->en_cuarto_frio);
        $this->assertFalse($p2->fresh()->en_cuarto_frio);
        $this->assertSame($statusAntes, $p1->fresh()->status);
        $this->assertStringContainsString('Pasó de Empaque Principal a Empaque Norte el ', $pre->observaciones);
        $this->assertStringContainsString($this->actingUser->name, $pre->observaciones);
        $this->assertStringContainsString('Nota: Faltaba una tarima', $pre->observaciones);
    }

    public function test_continuar_valida(): void
    {
        $url = fn (PreEmbarqueEmpaque $p) => self::BASE."/{$p->id}/continuar";

        $pre = $this->crearPre($this->entity);
        $this->postJson($url($pre), ['entity_destino_id' => $this->empaqueB->id])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Escanea al menos un pallet antes de pasarlo a otro empaque.');

        $this->cargar($pre, $this->entity);
        $this->postJson($url($pre), ['entity_destino_id' => $this->entity->id])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Elige un empaque distinto al que está cargando.');

        $planta = Entity::create([
            'branch_id' => $this->entity->branch_id,
            'entity_type_id' => EntityType::create(['code' => 'PLANTA2', 'name' => 'Planta 2', 'slug' => 'planta-2'])->id,
            'code' => 'PL-2', 'name' => 'Planta', 'slug' => 'planta', 'is_active' => true,
        ]);
        $this->postJson($url($pre), ['entity_destino_id' => $planta->id])->assertStatus(422)->assertJsonValidationErrors('entity_destino_id');

        $this->empaqueB->update(['is_active' => false]);
        $this->postJson($url($pre), ['entity_destino_id' => $this->empaqueB->id])->assertStatus(422)->assertJsonValidationErrors('entity_destino_id');
        $this->empaqueB->update(['is_active' => true]);

        $this->postJson($url($pre), [])->assertStatus(422)->assertJsonValidationErrors('entity_destino_id');

        $pre->update(['status' => 'completado']);
        $this->postJson($url($pre), ['entity_destino_id' => $this->empaqueB->id])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Este pre-embarque ya no está abierto');
        $this->assertSame($this->entity->id, $pre->fresh()->empaqueActualId());
    }

    public function test_b_escanea_despues_de_lo_cargado_en_a_no_en_sus_huecos(): void
    {
        $pre = $this->crearPre($this->entity);
        [, $pA2] = $this->cargar($pre, $this->entity, 3); // posiciones 1, 2, 3
        $this->deleteJson(self::BASE."/{$pre->id}/pallets/{$pA2->id}")->assertOk(); // hueco en 2
        $this->postJson(self::BASE."/{$pre->id}/continuar", ['entity_destino_id' => $this->empaqueB->id])->assertOk();

        $pallet = $this->palletEn($this->empaqueB);
        $this->postJson(self::BASE."/{$pre->id}/scan", ['qr_code' => $pallet->pallet_qr_id])
            ->assertOk()
            ->assertJsonPath('data.posicion', 4);
    }

    public function test_b_usa_un_hueco_de_a_solo_si_no_queda_lugar_despues(): void
    {
        $pre = $this->crearPre($this->entity);
        $pre->update(['espacios_caja' => 3]);
        [, $pA2] = $this->cargar($pre, $this->entity, 3); // 1, 2, 3: lleno
        $this->deleteJson(self::BASE."/{$pre->id}/pallets/{$pA2->id}")->assertOk(); // hueco en 2
        $this->postJson(self::BASE."/{$pre->id}/continuar", ['entity_destino_id' => $this->empaqueB->id])->assertOk();

        $pallet = $this->palletEn($this->empaqueB);
        $this->postJson(self::BASE."/{$pre->id}/scan", ['qr_code' => $pallet->pallet_qr_id])
            ->assertOk()
            ->assertJsonPath('data.posicion', 2);
    }

    public function test_b_escanea_en_las_posiciones_libres(): void
    {
        $pre = $this->crearPre($this->entity);
        $this->cargar($pre, $this->entity, 2);
        $this->postJson(self::BASE."/{$pre->id}/continuar", ['entity_destino_id' => $this->empaqueB->id])->assertOk();

        $pallet = $this->palletEn($this->empaqueB);
        $this->postJson(self::BASE."/{$pre->id}/scan", ['qr_code' => $pallet->pallet_qr_id])
            ->assertOk()
            ->assertJsonPath('data.posicion', 3);

        $this->assertSame($this->empaqueB->id, $pre->detalles()->where('posicion_carga', 3)->first()->entity_id);
    }

    public function test_b_no_quita_ni_mueve_pallets_de_a(): void
    {
        $pre = $this->crearPre($this->entity);
        [$pA1, $pA2] = $this->cargar($pre, $this->entity, 2);
        $this->postJson(self::BASE."/{$pre->id}/continuar", ['entity_destino_id' => $this->empaqueB->id])->assertOk();
        [$pB1, $pB2] = $this->cargar($pre, $this->empaqueB, 2);

        $texto = "El pallet {$pA1->numero_pallet} se cargó en Empaque Principal; ya va en el tráiler y no se puede quitar ni mover aquí.";

        $this->deleteJson(self::BASE."/{$pre->id}/pallets/{$pA1->id}")
            ->assertStatus(422)
            ->assertJsonPath('message', $texto);
        $this->assertSame(4, $pre->detalles()->count());

        $this->postJson(self::BASE."/{$pre->id}/swap-pallets", ['produccion_id_1' => $pA1->id, 'produccion_id_2' => $pB1->id])
            ->assertStatus(422)
            ->assertJsonPath('message', $texto);
        $this->postJson(self::BASE."/{$pre->id}/swap-pallets", ['produccion_id_1' => $pB1->id, 'produccion_id_2' => $pA2->id])
            ->assertStatus(422);
        $this->assertSame(1, (int) $pre->detalles()->where('produccion_id', $pA1->id)->value('posicion_carga'));

        $this->postJson(self::BASE."/{$pre->id}/swap-pallets", ['produccion_id_1' => $pB1->id, 'produccion_id_2' => $pB2->id])->assertOk();
        $this->assertSame(4, (int) $pre->detalles()->where('produccion_id', $pB1->id)->value('posicion_carga'));

        $this->deleteJson(self::BASE."/{$pre->id}/pallets/{$pB1->id}")->assertOk();
        $this->assertSame(3, $pre->detalles()->count());
    }

    public function test_regresar(): void
    {
        $pre = $this->crearPre($this->entity);
        $this->postJson(self::BASE."/{$pre->id}/regresar")
            ->assertStatus(422)
            ->assertJsonPath('message', 'Este pre-embarque no viene de otro empaque.');

        [$pA1, $pA2] = $this->cargar($pre, $this->entity, 2);
        $this->postJson(self::BASE."/{$pre->id}/continuar", ['entity_destino_id' => $this->empaqueB->id])->assertOk();
        [$pB] = $this->cargar($pre, $this->empaqueB);

        $this->postJson(self::BASE."/{$pre->id}/regresar")
            ->assertStatus(422)
            ->assertJsonPath('message', 'Ya se escanearon pallets en Empaque Norte; quítalos antes de regresar el pre-embarque.');
        $this->assertSame($this->empaqueB->id, $pre->fresh()->entity_actual_id);

        $this->deleteJson(self::BASE."/{$pre->id}/pallets/{$pB->id}")->assertOk();

        $this->postJson(self::BASE."/{$pre->id}/regresar")
            ->assertOk()
            ->assertJsonPath('message', "Pre-embarque {$pre->folio_pre_embarque} regresó a Empaque Principal")
            ->assertJsonPath('data.entity_actual.name', 'Empaque Principal');

        $this->assertSame($this->entity->id, $pre->fresh()->entity_actual_id);
        $this->assertTrue($pA1->fresh()->en_cuarto_frio);
        $this->assertTrue($pA2->fresh()->en_cuarto_frio);
    }

    public function test_cancelar_en_camino_regresa_cada_pallet_a_su_cuarto_frio(): void
    {
        $pre = $this->crearPre($this->entity);
        [$pA1, $pA2] = $this->cargar($pre, $this->entity, 2);
        $this->postJson(self::BASE."/{$pre->id}/continuar", ['entity_destino_id' => $this->empaqueB->id])->assertOk();
        [$pB] = $this->cargar($pre, $this->empaqueB);
        $this->assertFalse($pA1->fresh()->en_cuarto_frio);

        $this->deleteJson(self::BASE."/{$pre->id}")->assertOk();

        foreach ([$pA1, $pA2, $pB] as $p) {
            $this->assertTrue($p->fresh()->en_cuarto_frio, "pallet {$p->numero_pallet}");
        }
        $this->assertSame(0, DB::table('pre_embarque_empaque_detalles')->where('pre_embarque_id', $pre->id)->count());
    }

    public function test_cancelar_no_regresa_al_cuarto_frio_pallets_embarcados_ni_de_la_parada_actual(): void
    {
        $pre = $this->crearPre($this->entity);
        [$pA1, $pA2] = $this->cargar($pre, $this->entity, 2);
        $this->postJson(self::BASE."/{$pre->id}/continuar", ['entity_destino_id' => $this->empaqueB->id])->assertOk();
        [$pB] = $this->cargar($pre, $this->empaqueB);

        // pA2 ya se embarcó por otro lado; pB se sacó a mano del cuarto frío en B.
        $pA2->update(['status' => 'embarcado']);
        $pB->update(['en_cuarto_frio' => false]);

        $this->deleteJson(self::BASE."/{$pre->id}")->assertOk();

        $this->assertTrue($pA1->fresh()->en_cuarto_frio, 'el de la parada anterior vuelve a su cuarto frío');
        $this->assertFalse($pA2->fresh()->en_cuarto_frio, 'un pallet embarcado no vuelve al cuarto frío');
        $this->assertSame('embarcado', $pA2->fresh()->status);
        $this->assertFalse($pB->fresh()->en_cuarto_frio, 'el de la parada actual no se toca');
    }

    public function test_cancelar_un_pre_viejo_con_pallets_embarcados_no_los_regresa_al_cuarto_frio(): void
    {
        // Huérfano del flujo anterior: pre abierto en A con un pallet ya embarcado.
        $pre = $this->crearPre($this->entity);
        [$p] = $this->cargar($pre, $this->entity);
        $p->update(['status' => 'embarcado', 'en_cuarto_frio' => false]);

        $this->deleteJson(self::BASE."/{$pre->id}")->assertOk();

        $this->assertFalse($p->fresh()->en_cuarto_frio);
        $this->assertSame('embarcado', $p->fresh()->status);
    }

    public function test_cancelar_decide_con_el_status_releido_no_el_de_la_ruta(): void
    {
        $pre = $this->crearPre($this->entity);
        $this->cargar($pre, $this->entity);
        $obsoleto = PreEmbarqueEmpaque::findOrFail($pre->id); // status abierto
        $pre->update(['status' => 'completado']);

        $controlador = app(\App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\PreEmbarqueEmpaqueController::class);
        $resp = $controlador->destroy($obsoleto);

        $this->assertSame(422, $resp->getStatusCode());
        $this->assertNotNull(PreEmbarqueEmpaque::find($pre->id));
        $this->assertSame(1, $pre->detalles()->count());
    }

    public function test_regresar_no_toca_un_pallet_embarcado(): void
    {
        $pre = $this->crearPre($this->entity);
        [$pA1, $pA2] = $this->cargar($pre, $this->entity, 2);
        $this->postJson(self::BASE."/{$pre->id}/continuar", ['entity_destino_id' => $this->empaqueB->id])->assertOk();
        $pA2->update(['status' => 'embarcado']);

        $this->postJson(self::BASE."/{$pre->id}/regresar")->assertOk();

        $this->assertTrue($pA1->fresh()->en_cuarto_frio);
        $this->assertFalse($pA2->fresh()->en_cuarto_frio);
        $this->assertSame('embarcado', $pA2->fresh()->status);
    }

    public function test_b_sube_posiciones_con_el_pre_lleno(): void
    {
        $pre = $this->crearPre($this->entity);
        $pre->update(['espacios_caja' => 2]);
        $this->cargar($pre, $this->entity, 2);
        $this->postJson(self::BASE."/{$pre->id}/continuar", ['entity_destino_id' => $this->empaqueB->id])->assertOk();

        $pallet = $this->palletEn($this->empaqueB);
        $this->postJson(self::BASE."/{$pre->id}/scan", ['qr_code' => $pallet->pallet_qr_id])->assertStatus(422);

        $this->patchJson(self::BASE."/{$pre->id}/espacios", ['espacios_caja' => 4])->assertOk();
        $this->postJson(self::BASE."/{$pre->id}/scan", ['qr_code' => $pallet->pallet_qr_id])
            ->assertOk()
            ->assertJsonPath('data.posicion', 3);
    }

    public function test_pallet_en_camino_no_vuelve_al_cuarto_frio(): void
    {
        $pre = $this->crearPre($this->entity);
        [$pA] = $this->cargar($pre, $this->entity);
        $this->postJson(self::BASE."/{$pre->id}/continuar", ['entity_destino_id' => $this->empaqueB->id])->assertOk();

        $toggle = '/api/splendidfarms/operacion-agricola/empaque/produccion/';
        $this->postJson($toggle."{$pA->id}/toggle-cuarto-frio", ['peso_bascula_kg' => 500])
            ->assertStatus(422)
            ->assertJsonPath('message', "El pallet {$pA->numero_pallet} va en el tráiler del pre-embarque {$pre->folio_pre_embarque} (en camino a Empaque Norte); no puede volver al cuarto frío.");
        $this->assertFalse($pA->fresh()->en_cuarto_frio);

        // Uno normal sigue funcionando.
        $normal = $this->palletEn($this->entity);
        $this->postJson($toggle."{$normal->id}/toggle-cuarto-frio")->assertOk();
        $this->assertFalse($normal->fresh()->en_cuarto_frio);
    }

    public function test_el_masivo_no_regresa_al_cuarto_frio_un_pallet_en_camino(): void
    {
        $pre = $this->crearPre($this->entity);
        [$pA] = $this->cargar($pre, $this->entity);
        $this->postJson(self::BASE."/{$pre->id}/continuar", ['entity_destino_id' => $this->empaqueB->id])->assertOk();

        $normal = $this->palletEn($this->entity);
        $normal->update(['en_cuarto_frio' => false]);

        $url = '/api/splendidfarms/operacion-agricola/empaque/produccion/toggle-cuarto-frio-masivo';
        $this->postJson($url, ['ids' => [$normal->id, $pA->id], 'en_cuarto_frio' => true])
            ->assertStatus(422)
            ->assertJsonPath('message', "El pallet {$pA->numero_pallet} va en el tráiler del pre-embarque {$pre->folio_pre_embarque} (en camino a Empaque Norte); no puede volver al cuarto frío.");
        $this->assertFalse($normal->fresh()->en_cuarto_frio);
        $this->assertFalse($pA->fresh()->en_cuarto_frio);

        // Sacar del cuarto frío sigue permitido.
        $this->postJson($url, ['ids' => [$pA->id], 'en_cuarto_frio' => false])->assertOk();
    }

    public function test_continuar_a_un_empaque_que_ya_cargo_se_rechaza(): void
    {
        $pre = $this->crearPre($this->entity);
        $this->cargar($pre, $this->entity);
        $this->postJson(self::BASE."/{$pre->id}/continuar", ['entity_destino_id' => $this->empaqueB->id])->assertOk();
        $this->cargar($pre, $this->empaqueB);

        $this->postJson(self::BASE."/{$pre->id}/continuar", ['entity_destino_id' => $this->entity->id])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Este pre-embarque ya cargó en Empaque Principal; si el tráiler volvió ahí, usa «Regresar».');
        $this->assertSame($this->empaqueB->id, $pre->fresh()->entity_actual_id);
    }

    /**
     * Pantalla vieja: el modelo ligado a la ruta se leyó antes de que el pre-embarque
     * pasara de empaque. SQLite no simula concurrencia real, así que se llama al
     * controlador con la instancia desactualizada y se comprueba que decide con la fila releída.
     */
    public function test_escanear_y_quitar_deciden_con_el_empaque_vigente_no_el_de_la_ruta(): void
    {
        $pre = $this->crearPre($this->entity);
        [$pA] = $this->cargar($pre, $this->entity);
        $obsoleto = PreEmbarqueEmpaque::findOrFail($pre->id); // entity_actual = A

        $this->postJson(self::BASE."/{$pre->id}/continuar", ['entity_destino_id' => $this->empaqueB->id])->assertOk();
        $this->assertSame($this->entity->id, $obsoleto->empaqueActualId());

        $controlador = app(\App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\PreEmbarqueEmpaqueController::class);

        $otroA = $this->palletEn($this->entity);
        $resp = $controlador->scanPallet(
            \Illuminate\Http\Request::create('/x', 'POST', ['qr_code' => $otroA->pallet_qr_id]),
            $obsoleto
        );
        $this->assertSame(422, $resp->getStatusCode());
        $this->assertSame(1, $pre->detalles()->count());
        $this->assertTrue($otroA->fresh()->en_cuarto_frio);

        $resp = $controlador->removePallet($obsoleto, $pA->id);
        $this->assertSame(422, $resp->getStatusCode());
        $this->assertSame(1, $pre->detalles()->count());
        $this->assertFalse($pA->fresh()->en_cuarto_frio);

        $pre->update(['status' => 'completado']);
        $resp = $controlador->removePallet($obsoleto, $pA->id); // ruta aún dice «abierto»
        $this->assertSame(422, $resp->getStatusCode());
        $this->assertSame(1, $pre->detalles()->count());
    }
}
