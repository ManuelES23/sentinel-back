<?php

namespace Tests\Feature\Empaque;

use App\Models\Entity;
use App\Models\EntityType;
use App\Models\EmbarqueEmpaque;
use App\Models\PreEmbarqueEmpaque;
use App\Models\ProduccionEmpaque;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesDestinoEmbarque;
use Tests\Concerns\CreatesEloteBinsFixtures;
use Tests\TestCase;

/**
 * Un embarque cerrado en el empaque B puede traer pallets cargados en A
 * (pre-embarque que pasó de A a B): cada renglón recuerda su empaque.
 */
class EmbarqueVariosEmpaquesTest extends TestCase
{
    use CreatesDestinoEmbarque;
    use CreatesEloteBinsFixtures;
    use RefreshDatabase;

    private const EMBARQUES = '/api/splendidfarms/operacion-agricola/empaque/embarques';
    private const DASHBOARD = '/api/splendidfarms/operacion-agricola/empaque/dashboard/kpis';

    private Entity $empaqueB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpEloteBinsFixtures();
        Sanctum::actingAs($this->actingUser);

        $tipo = EntityType::firstOrCreate(
            ['code' => 'EMPAQUE'],
            ['name' => 'Empaque', 'slug' => 'empaque', 'is_active' => true]
        );
        $this->entity->update(['entity_type_id' => $tipo->id]);
        $this->empaqueB = Entity::create([
            'branch_id' => $this->entity->branch_id,
            'entity_type_id' => $tipo->id,
            'code' => 'EMP-002',
            'name' => 'Empaque Norte',
            'slug' => 'empaque-norte',
            'is_active' => true,
        ]);
    }

    private function pallet(Entity $entity, bool $frio = true): ProduccionEmpaque
    {
        return $this->crearProduccionBins([
            'entity_id' => $entity->id,
            'en_cuarto_frio' => $frio,
            'pallet_qr_id' => (string) Str::uuid(),
        ]);
    }

    /** Pre-embarque abierto que pasó de A a B con un pallet de cada uno. */
    private function preAaB(array $palletsA, array $palletsB): PreEmbarqueEmpaque
    {
        $pre = PreEmbarqueEmpaque::create([
            'temporada_id' => $this->temporadaBins->id,
            'entity_id' => $this->entity->id,
            'entity_actual_id' => $this->empaqueB->id,
            'folio_pre_embarque' => 'PRE-TEST-'.uniqid(),
            'espacios_caja' => 22,
            'status' => 'abierto',
            'created_by' => $this->actingUser->id,
        ]);
        $pos = 1;
        foreach ($palletsA as $p) {
            $pre->detalles()->create(['produccion_id' => $p->id, 'posicion_carga' => $pos++, 'entity_id' => $this->entity->id]);
            $p->update(['en_cuarto_frio' => false]);
        }
        foreach ($palletsB as $p) {
            $pre->detalles()->create(['produccion_id' => $p->id, 'posicion_carga' => $pos++, 'entity_id' => $this->empaqueB->id]);
        }

        return $pre;
    }

    private function cuerpo(Entity $entity, array $pallets, ?int $preId = null): array
    {
        $cuerpo = [
            'temporada_id' => $this->temporadaBins->id,
            'entity_id' => $entity->id,
            'tipo_venta' => 'exportacion',
            'fecha_embarque' => '2026-02-10',
            'destino_embarque_id' => $this->destinoEmbarqueId(),
            'pallets' => collect($pallets)->values()->map(fn ($p, $i) => ['id' => $p->id, 'posicion_carga' => $i + 1])->all(),
        ];
        if ($preId) {
            $cuerpo['pre_embarque_id'] = $preId;
        }

        return $cuerpo;
    }

    public function test_registra_un_embarque_con_pallets_de_dos_empaques(): void
    {
        $a = $this->pallet($this->entity, false);
        $b = $this->pallet($this->empaqueB);
        $pre = $this->preAaB([$a], [$b]);

        $this->postJson(self::EMBARQUES, $this->cuerpo($this->empaqueB, [$a, $b], $pre->id))
            ->assertCreated()
            ->assertJsonPath('data.entity_id', $this->empaqueB->id);

        $embarque = EmbarqueEmpaque::firstOrFail();
        $this->assertStringContainsString(str_pad((string) $this->empaqueB->id, 2, '0', STR_PAD_LEFT), $embarque->folio_embarque);
        $porPallet = $embarque->detalles()->pluck('entity_id', 'produccion_id');
        $this->assertSame($this->entity->id, $porPallet[$a->id]);
        $this->assertSame($this->empaqueB->id, $porPallet[$b->id]);
        foreach ([$a, $b] as $p) {
            $p->refresh();
            $this->assertSame('embarcado', $p->status);
            $this->assertFalse((bool) $p->en_cuarto_frio);
        }
        $this->assertSame('completado', $pre->fresh()->status);
    }

    public function test_rechaza_pallet_ajeno_sin_pre_embarque(): void
    {
        $a = $this->pallet($this->entity);
        $b = $this->pallet($this->empaqueB);

        $this->postJson(self::EMBARQUES, $this->cuerpo($this->empaqueB, [$a, $b]))
            ->assertStatus(422)
            ->assertJsonPath('message', "El pallet {$a->numero_pallet} es de {$this->entity->name} y no viene en el pre-embarque de este embarque.");

        $this->assertSame(0, EmbarqueEmpaque::count());
        $this->assertSame('en_almacen', $a->fresh()->status);
        $this->assertTrue((bool) $a->fresh()->en_cuarto_frio);
    }

    public function test_rechaza_pallet_ajeno_con_un_pre_que_no_lo_trae(): void
    {
        $a = $this->pallet($this->entity);
        $b = $this->pallet($this->empaqueB);
        $pre = $this->preAaB([], [$b]);

        $this->postJson(self::EMBARQUES, $this->cuerpo($this->empaqueB, [$a, $b], $pre->id))
            ->assertStatus(422)
            ->assertJsonPath('message', "El pallet {$a->numero_pallet} es de {$this->entity->name} y no viene en el pre-embarque de este embarque.");

        $this->assertSame(0, EmbarqueEmpaque::count());
        $this->assertSame('abierto', $pre->fresh()->status);
    }

    public function test_rechaza_pre_embarque_que_no_carga_en_ese_empaque(): void
    {
        $a = $this->pallet($this->entity, false);
        $pre = $this->preAaB([$a], []);

        // El pre-embarque está cargando en B; se intenta cerrar en A.
        $this->postJson(self::EMBARQUES, $this->cuerpo($this->entity, [$a], $pre->id))
            ->assertStatus(422);

        $this->assertSame(0, EmbarqueEmpaque::count());
        $this->assertSame('abierto', $pre->fresh()->status);
    }

    public function test_rechaza_pre_embarque_no_abierto(): void
    {
        $b = $this->pallet($this->empaqueB);
        $pre = $this->preAaB([], [$b]);
        $pre->update(['status' => 'completado']);

        $this->postJson(self::EMBARQUES, $this->cuerpo($this->empaqueB, [$b], $pre->id))
            ->assertStatus(422);

        $this->assertSame(0, EmbarqueEmpaque::count());
    }

    public function test_rechaza_embarque_en_otra_temporada_que_su_pre_embarque(): void
    {
        $a = $this->pallet($this->entity, false);
        $b = $this->pallet($this->empaqueB);
        $pre = $this->preAaB([$a], [$b]);
        $otra = $this->temporadaBins->replicate();
        $otra->nombre = 'Elote Dulce Otra 2027';
        $otra->folio_temporada = '2-999';
        $otra->save();

        $cuerpo = $this->cuerpo($this->empaqueB, [$a, $b], $pre->id);
        $cuerpo['temporada_id'] = $otra->id;

        $this->postJson(self::EMBARQUES, $cuerpo)
            ->assertStatus(422)
            ->assertJsonPath('message', "Este pre-embarque es de la temporada {$this->temporadaBins->nombre}; el embarque debe registrarse en esa temporada.");

        $this->assertSame(0, EmbarqueEmpaque::count());
        $this->assertSame('abierto', $pre->fresh()->status);
        $this->assertSame('en_almacen', $b->fresh()->status);
        $this->assertFalse((bool) $a->fresh()->en_cuarto_frio);
    }

    public function test_sin_pre_embarque_funciona_como_hoy(): void
    {
        $p1 = $this->pallet($this->entity);
        $p2 = $this->pallet($this->entity);

        $this->postJson(self::EMBARQUES, $this->cuerpo($this->entity, [$p1, $p2]))->assertCreated();

        $embarque = EmbarqueEmpaque::firstOrFail();
        $this->assertSame([$this->entity->id, $this->entity->id], $embarque->detalles()->pluck('entity_id')->all());
        $this->assertSame('embarcado', $p1->fresh()->status);
    }

    public function test_eliminar_embarque_consolidado(): void
    {
        $a = $this->pallet($this->entity, false);
        $b = $this->pallet($this->empaqueB);
        $pre = $this->preAaB([$a], [$b]);
        $this->postJson(self::EMBARQUES, $this->cuerpo($this->empaqueB, [$a, $b], $pre->id))->assertCreated();
        $embarque = EmbarqueEmpaque::firstOrFail();

        $res = $this->deleteJson(self::EMBARQUES.'/'.$embarque->id)->assertOk();

        $nuevo = PreEmbarqueEmpaque::findOrFail($res->json('data.pre_embarque_id'));
        $this->assertSame($this->empaqueB->id, $nuevo->entity_id);
        $this->assertSame($this->empaqueB->id, $nuevo->entity_actual_id);
        $this->assertSame('abierto', $nuevo->status);
        $porPallet = $nuevo->detalles()->pluck('entity_id', 'produccion_id');
        $this->assertSame($this->entity->id, $porPallet[$a->id]);
        $this->assertSame($this->empaqueB->id, $porPallet[$b->id]);

        $a->refresh();
        $b->refresh();
        $this->assertSame('en_almacen', $a->status);
        $this->assertFalse((bool) $a->en_cuarto_frio);
        $this->assertSame('en_almacen', $b->status);
        $this->assertTrue((bool) $b->en_cuarto_frio);
    }

    public function test_listado_de_a_incluye_el_embarque_que_cerro_b(): void
    {
        $a = $this->pallet($this->entity, false);
        $b = $this->pallet($this->empaqueB);
        $pre = $this->preAaB([$a], [$b]);
        $this->postJson(self::EMBARQUES, $this->cuerpo($this->empaqueB, [$a, $b], $pre->id))->assertCreated();

        $deA = $this->getJson(self::EMBARQUES.'?entity_id='.$this->entity->id)->assertOk();
        $this->assertCount(1, $deA->json('data'));
        $this->assertContains($this->entity->id, collect($deA->json('data.0.detalles'))->pluck('entity.id')->all());

        $this->assertCount(1, $this->getJson(self::EMBARQUES.'?entity_id='.$this->empaqueB->id)->json('data'));
    }

    public function test_dashboard_cuenta_pallets_por_empaque_de_carga(): void
    {
        $as = [$this->pallet($this->entity, false), $this->pallet($this->entity, false)];
        $bs = [$this->pallet($this->empaqueB), $this->pallet($this->empaqueB), $this->pallet($this->empaqueB)];
        $pre = $this->preAaB($as, $bs);
        $this->postJson(self::EMBARQUES, $this->cuerpo($this->empaqueB, array_merge($as, $bs), $pre->id))->assertCreated();

        // El tablero usa CONCAT de MySQL en otros bloques; SQLite no lo trae.
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$partes) => implode('', $partes));

        $kpis = fn (?int $entityId) => $this->getJson(self::DASHBOARD.'?temporada_id='.$this->temporadaBins->id
            .'&from=2026-02-01&to=2026-02-28'.($entityId ? '&entity_id='.$entityId : ''))->assertOk();

        $a = $kpis($this->entity->id);
        $this->assertSame(0, $a->json('data.acumulado.embarques.count'));
        $this->assertSame(2, $a->json('data.acumulado.embarques.pallets'));
        $this->assertEquals(1000, $a->json('data.acumulado.embarques.kg'));

        $b = $kpis($this->empaqueB->id);
        $this->assertSame(1, $b->json('data.acumulado.embarques.count'));
        $this->assertSame(3, $b->json('data.acumulado.embarques.pallets'));

        $todos = $kpis(null);
        $this->assertSame(1, $todos->json('data.acumulado.embarques.count'));
        $this->assertSame(5, $todos->json('data.acumulado.embarques.pallets'));
    }

    public function test_rechaza_quitar_un_pallet_de_una_parada_anterior(): void
    {
        $a = $this->pallet($this->entity, false);
        $a->update(["numero_pallet" => "P-77"]);
        $b = $this->pallet($this->empaqueB);
        $pre = $this->preAaB([$a], [$b]);

        $this->postJson(self::EMBARQUES, $this->cuerpo($this->empaqueB, [$b], $pre->id))
            ->assertStatus(422)
            ->assertJsonPath('message', "El pallet {$a->numero_pallet} se cargó en {$this->entity->name}; ya va en el tráiler y no se puede quitar ni mover aquí.");

        $this->assertSame(0, EmbarqueEmpaque::count());
        $this->assertSame('abierto', $pre->fresh()->status);
        foreach ([$a, $b] as $p) {
            $this->assertSame('en_almacen', $p->fresh()->status);
        }
        $this->assertFalse((bool) $a->fresh()->en_cuarto_frio);
        $this->assertTrue((bool) $b->fresh()->en_cuarto_frio);
    }

    public function test_no_embarca_en_a_un_pallet_que_va_en_el_trailer_hacia_b(): void
    {
        $a = $this->pallet($this->entity, false);
        $b = $this->pallet($this->empaqueB);
        $pre = $this->preAaB([$a], [$b]);
        $texto = "El pallet {$a->numero_pallet} va en el tráiler del pre-embarque {$pre->folio_pre_embarque} (en camino a {$this->empaqueB->name}); no se puede embarcar aquí.";

        // Sin pre-embarque, desde A.
        $this->postJson(self::EMBARQUES, $this->cuerpo($this->entity, [$a]))
            ->assertStatus(422)
            ->assertJsonPath('message', $texto);

        // Con otro pre-embarque de A.
        $otro = PreEmbarqueEmpaque::create([
            'temporada_id' => $this->temporadaBins->id,
            'entity_id' => $this->entity->id,
            'entity_actual_id' => $this->entity->id,
            'folio_pre_embarque' => 'PRE-OTRO-'.uniqid(),
            'espacios_caja' => 22,
            'status' => 'abierto',
            'created_by' => $this->actingUser->id,
        ]);
        $this->postJson(self::EMBARQUES, $this->cuerpo($this->entity, [$a], $otro->id))
            ->assertStatus(422)
            ->assertJsonPath('message', $texto);

        $this->assertSame(0, EmbarqueEmpaque::count());
        $this->assertSame('en_almacen', $a->fresh()->status);
        $this->assertSame('abierto', $pre->fresh()->status);
        $this->assertSame('abierto', $otro->fresh()->status);
    }

    public function test_no_embarca_un_pallet_ya_embarcado(): void
    {
        $p1 = $this->pallet($this->entity);
        $p2 = $this->pallet($this->entity);
        $p2->update(['status' => 'embarcado', 'en_cuarto_frio' => false]);

        $this->postJson(self::EMBARQUES, $this->cuerpo($this->entity, [$p1, $p2]))
            ->assertStatus(422)
            ->assertJsonPath('message', "El pallet {$p2->numero_pallet} ya está embarcado.");

        $this->assertSame(0, EmbarqueEmpaque::count());
        $this->assertSame('en_almacen', $p1->fresh()->status);
        $this->assertTrue((bool) $p1->fresh()->en_cuarto_frio);
    }

    public function test_puede_dejar_fuera_un_pallet_del_empaque_que_cierra(): void
    {
        $a = $this->pallet($this->entity, false);
        $b1 = $this->pallet($this->empaqueB);
        $b2 = $this->pallet($this->empaqueB);
        $pre = $this->preAaB([$a], [$b1, $b2]);

        $this->postJson(self::EMBARQUES, $this->cuerpo($this->empaqueB, [$a, $b1], $pre->id))->assertCreated();

        $b2->refresh();
        $this->assertSame('en_almacen', $b2->status);
        $this->assertTrue((bool) $b2->en_cuarto_frio);
        $this->assertSame('embarcado', $b1->fresh()->status);
    }
}
