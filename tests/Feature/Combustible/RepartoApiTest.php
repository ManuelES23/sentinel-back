<?php

namespace Tests\Feature\Combustible;

use App\Models\Combustible\CombustibleReparto;
use App\Models\Combustible\CombustibleTanque;
use App\Models\Enterprise;
use App\Models\FixedAsset;
use App\Models\Lote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesCombustibleFixtures;
use Tests\Concerns\OtorgaPermisos;
use Tests\TestCase;

/** Combustible plan 3, tarea 4: API del reparto mensual y comando combustible:repartir-mes. */
class RepartoApiTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCombustibleFixtures;
    use OtorgaPermisos;

    private const BASE = '/api/splendidfarms/operacion-agricola/maquinaria/combustible';

    private Lote $loteB;

    private FixedAsset $camion;

    private int $consecutivo = 900100;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-03-10 12:00');
        $this->setUpCombustibleFixtures();
        Sanctum::actingAs($this->usuario);

        DB::table('temporada_lote')->where('lote_id', $this->lote->id)->update(['superficie_sembrada' => 30]);
        $this->loteB = $this->crearLote('Lote B', 10);
        $this->camion = $this->crearActivoCombustible('SF-AF-900010', 'Camión Kenworth', $this->subcategoriaTractor);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- apoyo

    private function dar(string ...$permisos): void
    {
        foreach ($permisos as $p) {
            $this->otorgarPermisoEn($this->usuario, $this->empresa, 'operacion-agricola', 'maquinaria', 'combustible', $p);
        }
    }

    private function url(string $ruta): string
    {
        return self::BASE . '/' . $ruta;
    }

    private function crearLote(string $nombre, ?float $superficie): Lote
    {
        $lote = Lote::create([
            'productor_id' => $this->lote->productor_id, 'zona_cultivo_id' => $this->lote->zona_cultivo_id,
            'nombre' => $nombre, 'superficie' => $superficie, 'is_active' => true,
        ]);
        $this->sembrarLoteEnTemporada($lote, $this->temporada);

        return $lote;
    }

    private function crearTanque(string $nombre, string $locacion): CombustibleTanque
    {
        $activo = $this->crearActivoCombustible('SF-AF-' . $this->consecutivo++, $nombre, $this->subcategoriaTanque);

        return CombustibleTanque::create([
            'enterprise_id' => $this->empresa->id, 'fixed_asset_id' => $activo->id,
            'nombre' => $nombre, 'tipo_combustible' => CombustibleTanque::TIPO_DIESEL,
            'capacidad_litros' => 5000, 'locacion' => $locacion,
        ]);
    }

    private function directo(CombustibleTanque $tanque, Lote $lote, string $fecha = '2026-02-05 08:00', float $litros = 10): void
    {
        $this->despachar($tanque, $fecha, $litros, ['fixed_asset_id' => $this->tractor->id, 'lote_id' => $lote->id]);
    }

    private function camionSinLote(CombustibleTanque $tanque, string $fecha = '2026-02-10 09:00', float $litros = 16): void
    {
        $this->despachar($tanque, $fecha, $litros, ['fixed_asset_id' => $this->camion->id]);
    }

    /** Taller (Los Mochis): relleno, directos a A y B y camión de 16 L ($400.00) en febrero. */
    private function escenarioTaller(): void
    {
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        $this->directo($this->taller, $this->lote);
        $this->directo($this->taller, $this->loteB);
        $this->camionSinLote($this->taller);
    }

    private function filaDe(array $data, int $tanqueId): array
    {
        foreach ($data as $fila) {
            if ($fila['tanque']['id'] === $tanqueId) {
                return $fila;
            }
        }
        $this->fail("El tanque {$tanqueId} no está en la respuesta.");
    }

    // ---------------------------------------------------------------- permisos

    public function test_get_sin_view_da_403(): void
    {
        $this->dar('repartir');

        $this->getJson($this->url('reparto?mes=2026-02'))->assertForbidden();
        $this->getJson($this->url('reparto/pendientes'))->assertForbidden();
    }

    public function test_post_sin_repartir_da_403(): void
    {
        $this->dar('view', 'create', 'edit', 'configurar');
        $this->escenarioTaller();

        $this->postJson($this->url('reparto'), ['tanque_id' => $this->taller->id, 'mes' => '2026-02'])->assertForbidden();
        $this->assertSame(0, CombustibleReparto::count());
    }

    public function test_el_permiso_de_otra_empresa_no_abre_nada(): void
    {
        $otra = Enterprise::create([
            'name' => 'Otra Empresa', 'slug' => 'otraempresa', 'description' => 'Otra',
            'is_active' => true, 'asset_code_prefix' => 'OT',
        ]);
        $this->otorgarPermisoEn($this->usuario, $otra, 'operacion-agricola', 'maquinaria', 'combustible', 'view');

        $this->getJson($this->url('reparto?mes=2026-02'))->assertForbidden();
    }

    // ---------------------------------------------------------------- GET reparto

    public function test_get_lista_los_cuatro_estados(): void
    {
        $this->dar('view');

        // 1. por_repartir: el taller (Los Mochis).
        $this->escenarioTaller();

        // 2. sin_lotes: Culiacán tiene un camión pero ningún lote recibió diésel directo ahí.
        $culiacan = $this->crearTanque('Tanque Culiacán', 'Culiacán');
        $this->rellenar($culiacan, '2026-02-01 08:00', 500, 12500);
        $this->camionSinLote($culiacan);

        // 3. repartido: Navolato, ya repartido y sin cambios.
        $navolato = $this->crearTanque('Tanque Navolato', 'Navolato');
        $this->rellenar($navolato, '2026-02-01 08:00', 500, 12500);
        $this->directo($navolato, $this->lote);
        $this->camionSinLote($navolato, '2026-02-11 09:00', 8);
        $this->app->make(\App\Services\Combustible\RepartoCombustible::class)->repartir($navolato, '2026-02', $this->usuario->id);

        // 4. desactualizado: Guasave, repartido y después otro lote recibió diésel directo.
        $guasave = $this->crearTanque('Tanque Guasave', 'Guasave');
        $this->rellenar($guasave, '2026-02-01 08:00', 500, 12500);
        $this->directo($guasave, $this->lote);
        $this->camionSinLote($guasave, '2026-02-12 09:00', 8);
        $this->app->make(\App\Services\Combustible\RepartoCombustible::class)->repartir($guasave, '2026-02', $this->usuario->id);
        $this->directo($guasave, $this->loteB, '2026-02-20 08:00');

        // Un tanque sin nada ese mes no aparece.
        $vacio = $this->crearTanque('Tanque Vacío', 'Eldorado');

        $r = $this->getJson($this->url('reparto?mes=2026-02'))->assertOk();
        $r->assertJsonPath('success', true)
            ->assertJsonPath('meta.mes', '2026-02')
            ->assertJsonPath('meta.mes_terminado', true)
            ->assertJsonCount(4, 'data');
        $data = $r->json('data');
        $this->assertNotContains($vacio->id, array_map(fn ($f) => $f['tanque']['id'], $data));

        // por_repartir
        $taller = $this->filaDe($data, $this->taller->id);
        $this->assertSame('por_repartir', $taller['estado']);
        $this->assertSame(['id' => $this->taller->id, 'nombre' => 'Tanque del taller', 'locacion' => 'Los Mochis'], $taller['tanque']);
        $this->assertSame('2026-02', $taller['mes']);
        $this->assertEquals(['litros' => 16.0, 'importe' => 400.0, 'despachos' => 1], $taller['por_repartir']);
        $this->assertNull($taller['reparto']);
        $this->assertTrue($taller['puede_repartir']);
        $this->assertCount(2, $taller['lotes']);
        $a = $taller['lotes'][0];
        $this->assertSame(['id' => $this->lote->id, 'nombre' => 'Lote 1'], $a['lote']);
        $this->assertSame(['id' => $this->temporada->id, 'nombre' => 'Elote Mochis'], $a['temporada']);
        $this->assertEquals(30.0, $a['superficie']);
        $this->assertSame('sembrada', $a['fuente_superficie']);
        $this->assertEquals(75.0, $a['porcentaje']);
        $this->assertEquals(12.0, $a['litros']);
        $this->assertEquals(300.0, $a['importe']);
        $b = $taller['lotes'][1];
        $this->assertEquals(25.0, $b['porcentaje']);
        $this->assertSame('lote', $b['fuente_superficie']);
        $this->assertSame([], $taller['excluidos']);

        // sin_lotes
        $c = $this->filaDe($data, $culiacan->id);
        $this->assertSame('sin_lotes', $c['estado']);
        $this->assertSame([], $c['lotes']);
        $this->assertSame(1, $c['por_repartir']['despachos']);
        $this->assertFalse($c['puede_repartir']);
        $this->assertNull($c['reparto']);

        // repartido
        $n = $this->filaDe($data, $navolato->id);
        $this->assertSame('repartido', $n['estado']);
        $this->assertSame(1, $n['reparto']['despachos']);
        $this->assertEquals(8.0, $n['reparto']['litros']);
        $this->assertEquals(200.0, $n['reparto']['importe']);
        $this->assertSame(['id' => $this->usuario->id, 'name' => $this->usuario->name], $n['reparto']['repartido_por']);
        $this->assertNotNull($n['reparto']['repartido_at']);
        $this->assertNotNull($n['reparto']['id']);
        $this->assertCount(1, $n['lotes']);
        $this->assertEquals(100.0, $n['lotes'][0]['porcentaje']);
        $this->assertEquals(200.0, $n['lotes'][0]['importe']);
        $this->assertTrue($n['puede_repartir']);

        // desactualizado: muestra los lotes guardados (solo A), no la propuesta de hoy.
        $g = $this->filaDe($data, $guasave->id);
        $this->assertSame('desactualizado', $g['estado']);
        $this->assertNotNull($g['reparto']);
        $this->assertSame([$this->lote->id], array_map(fn ($l) => $l['lote']['id'], $g['lotes']));
    }

    public function test_desactualizado_trae_los_lotes_propuestos_de_hoy(): void
    {
        $this->dar('view');
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        $this->directo($this->taller, $this->lote);
        $this->camionSinLote($this->taller); // 16 L, $400.00
        $this->app->make(\App\Services\Combustible\RepartoCombustible::class)->repartir($this->taller, '2026-02', $this->usuario->id);

        // Antes de cambiar nada: repartido, sin propuestos.
        $f = $this->filaDe($this->getJson($this->url('reparto?mes=2026-02'))->assertOk()->json('data'), $this->taller->id);
        $this->assertSame('repartido', $f['estado']);
        $this->assertSame([], $f['lotes_propuestos']);

        // Entra un lote nuevo (B) con diésel directo.
        $this->directo($this->taller, $this->loteB, '2026-02-20 08:00');

        $f = $this->filaDe($this->getJson($this->url('reparto?mes=2026-02'))->assertOk()->json('data'), $this->taller->id);
        $this->assertSame('desactualizado', $f['estado']);
        $this->assertSame([$this->lote->id], array_map(fn ($l) => $l['lote']['id'], $f['lotes']));
        $this->assertSame([$this->lote->id, $this->loteB->id], array_map(fn ($l) => $l['lote']['id'], $f['lotes_propuestos']));

        $b = $f['lotes_propuestos'][1];
        $this->assertSame(['id' => $this->loteB->id, 'nombre' => 'Lote B'], $b['lote']);
        $this->assertSame(['id' => $this->temporada->id, 'nombre' => 'Elote Mochis'], $b['temporada']);
        $this->assertSame('lote', $b['fuente_superficie']);
        $this->assertEquals(10.0, $b['superficie']);
        $this->assertEquals(25.0, $b['porcentaje']);
        $this->assertEquals(75.0, $f['lotes_propuestos'][0]['porcentaje']);

        $this->assertEqualsWithDelta($f['por_repartir']['importe'], array_sum(array_column($f['lotes_propuestos'], 'importe')), 0.001);
        $this->assertEqualsWithDelta($f['por_repartir']['litros'], array_sum(array_column($f['lotes_propuestos'], 'litros')), 0.0001);
        $this->assertEquals(400.0, array_sum(array_column($f['lotes_propuestos'], 'importe')));
    }

    public function test_get_muestra_los_excluidos_por_falta_de_superficie(): void
    {
        $this->dar('view');
        $loteC = $this->crearLote('Lote C', null);
        $this->escenarioTaller();
        $this->directo($this->taller, $loteC);

        $fila = $this->getJson($this->url('reparto?mes=2026-02'))->assertOk()->json('data.0');

        $this->assertSame([[
            'lote' => ['id' => $loteC->id, 'nombre' => 'Lote C'],
            'temporada' => ['id' => $this->temporada->id, 'nombre' => 'Elote Mochis'],
            'motivo' => 'sin_superficie',
        ]], $fila['excluidos']);
    }

    public function test_get_el_mes_en_curso_se_consulta_pero_no_se_puede_repartir(): void
    {
        $this->dar('view');
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $this->directo($this->taller, $this->lote, '2026-03-02 08:00');
        $this->camionSinLote($this->taller, '2026-03-03 09:00');

        $r = $this->getJson($this->url('reparto?mes=2026-03'))->assertOk();

        $r->assertJsonPath('meta.mes_terminado', false)
            ->assertJsonPath('data.0.estado', 'por_repartir')
            ->assertJsonPath('data.0.puede_repartir', false);
    }

    public function test_get_con_mes_invalido_da_422_en_mes(): void
    {
        $this->dar('view');

        foreach (['2026-13', '2019-12', 'febrero', '2026-2'] as $mes) {
            $this->getJson($this->url('reparto?mes=' . $mes))
                ->assertStatus(422)
                ->assertJsonValidationErrors('mes');
        }
        $this->getJson($this->url('reparto'))->assertStatus(422)->assertJsonValidationErrors('mes');
    }

    public function test_get_no_mezcla_datos_de_otra_empresa(): void
    {
        $this->dar('view');
        $this->escenarioTaller();

        $otra = Enterprise::create([
            'name' => 'Otra Empresa', 'slug' => 'otraempresa', 'description' => 'Otra',
            'is_active' => true, 'asset_code_prefix' => 'OT',
        ]);
        $activo = FixedAsset::create([
            'enterprise_id' => $otra->id, 'code' => 'OT-AF-000001', 'name' => 'Tanque ajeno',
            'category_id' => $this->categoriaMaquinaria->id, 'subcategory_id' => $this->subcategoriaTanque->id,
            'branch_id' => $this->sucursalCombustible->id, 'entity_id' => $this->entidadCombustible->id,
        ]);
        $ajeno = CombustibleTanque::create([
            'enterprise_id' => $otra->id, 'fixed_asset_id' => $activo->id, 'nombre' => 'Tanque ajeno',
            'tipo_combustible' => 'diesel', 'capacidad_litros' => 1000, 'locacion' => 'Los Mochis',
        ]);
        $this->rellenar($ajeno, '2026-02-01 08:00', 100, 2500);
        $this->camionSinLote($ajeno);

        $this->getJson($this->url('reparto?mes=2026-02'))->assertOk()->assertJsonCount(1, 'data');
        $this->getJson($this->url('reparto/pendientes'))->assertOk()->assertJsonCount(1, 'data');
    }

    // ---------------------------------------------------------------- POST reparto

    public function test_post_reparte_y_devuelve_la_fila_del_tanque(): void
    {
        $this->dar('view', 'repartir');
        $this->escenarioTaller();

        $r = $this->postJson($this->url('reparto'), ['tanque_id' => $this->taller->id, 'mes' => '2026-02'])->assertOk();

        $r->assertJsonPath('success', true)
            ->assertJsonPath('data.estado', 'repartido')
            ->assertJsonPath('data.tanque.id', $this->taller->id)
            ->assertJsonPath('data.reparto.despachos', 1)
            ->assertJsonPath('data.reparto.importe', 400)
            ->assertJsonPath('data.reparto.repartido_por.id', $this->usuario->id)
            ->assertJsonCount(2, 'data.lotes');
        $this->assertEqualsWithDelta(300.0, $r->json('data.lotes.0.importe'), 0.001);
        $this->assertSame(1, CombustibleReparto::where('tanque_id', $this->taller->id)->count());
    }

    public function test_post_de_un_tanque_de_otra_empresa_da_404(): void
    {
        $this->dar('view', 'repartir');
        $otra = Enterprise::create([
            'name' => 'Otra Empresa', 'slug' => 'otraempresa', 'description' => 'Otra',
            'is_active' => true, 'asset_code_prefix' => 'OT',
        ]);
        $activo = FixedAsset::create([
            'enterprise_id' => $otra->id, 'code' => 'OT-AF-000001', 'name' => 'Tanque ajeno',
            'category_id' => $this->categoriaMaquinaria->id, 'subcategory_id' => $this->subcategoriaTanque->id,
            'branch_id' => $this->sucursalCombustible->id, 'entity_id' => $this->entidadCombustible->id,
        ]);
        $ajeno = CombustibleTanque::create([
            'enterprise_id' => $otra->id, 'fixed_asset_id' => $activo->id, 'nombre' => 'Tanque ajeno',
            'tipo_combustible' => 'diesel', 'capacidad_litros' => 1000,
        ]);

        $this->postJson($this->url('reparto'), ['tanque_id' => $ajeno->id, 'mes' => '2026-02'])->assertNotFound();
        $this->postJson($this->url('reparto'), ['tanque_id' => 999999, 'mes' => '2026-02'])->assertNotFound();
    }

    public function test_post_del_mes_en_curso_da_422_en_mes(): void
    {
        $this->dar('view', 'repartir');
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $this->directo($this->taller, $this->lote, '2026-03-02 08:00');
        $this->camionSinLote($this->taller, '2026-03-03 09:00');

        $this->postJson($this->url('reparto'), ['tanque_id' => $this->taller->id, 'mes' => '2026-03'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('mes');
        $this->assertSame(0, CombustibleReparto::count());
    }

    public function test_post_con_datos_incompletos_o_sin_a_quien_repartir_da_422_en_mes(): void
    {
        $this->dar('view', 'repartir');

        $this->postJson($this->url('reparto'), ['tanque_id' => $this->taller->id])
            ->assertStatus(422)->assertJsonValidationErrors('mes');
        $this->postJson($this->url('reparto'), ['tanque_id' => $this->taller->id, 'mes' => '2026-13'])
            ->assertStatus(422)->assertJsonValidationErrors('mes');
        $this->postJson($this->url('reparto'), ['mes' => '2026-02'])
            ->assertStatus(422)->assertJsonValidationErrors('tanque_id');

        // Sin nada por repartir.
        $this->postJson($this->url('reparto'), ['tanque_id' => $this->taller->id, 'mes' => '2026-02'])
            ->assertStatus(422)->assertJsonValidationErrors('mes');
    }

    // ---------------------------------------------------------------- GET reparto/pendientes

    public function test_pendientes_deja_de_listar_el_mes_al_repartirlo(): void
    {
        $this->dar('view', 'repartir');
        $this->escenarioTaller();
        // Enero (más antiguo) en otro tanque y un camión de marzo (mes en curso, no cuenta).
        $navolato = $this->crearTanque('Tanque Navolato', 'Navolato');
        $this->rellenar($navolato, '2026-01-01 08:00', 500, 12500);
        $this->camionSinLote($navolato, '2026-01-15 09:00', 4);
        $this->camionSinLote($this->taller, '2026-03-02 09:00', 5);

        $r = $this->getJson($this->url('reparto/pendientes'))->assertOk();
        $r->assertJsonPath('success', true)->assertJsonCount(2, 'data');
        $this->assertEquals([
            ['mes' => '2026-01', 'tanque' => ['id' => $navolato->id, 'nombre' => 'Tanque Navolato'], 'litros' => 4.0, 'importe' => 100.0, 'despachos' => 1],
            ['mes' => '2026-02', 'tanque' => ['id' => $this->taller->id, 'nombre' => 'Tanque del taller'], 'litros' => 16.0, 'importe' => 400.0, 'despachos' => 1],
        ], $r->json('data'));

        $this->postJson($this->url('reparto'), ['tanque_id' => $this->taller->id, 'mes' => '2026-02'])->assertOk();

        $r = $this->getJson($this->url('reparto/pendientes'))->assertOk();
        $r->assertJsonCount(1, 'data')->assertJsonPath('data.0.mes', '2026-01');
    }

    // ---------------------------------------------------------------- comando

    public function test_el_comando_reparte_dos_tanques_y_reporta_el_que_no_tiene_a_quien(): void
    {
        $this->escenarioTaller();
        $navolato = $this->crearTanque('Tanque Navolato', 'Navolato');
        $this->rellenar($navolato, '2026-02-01 08:00', 500, 12500);
        $this->directo($navolato, $this->lote);
        $this->camionSinLote($navolato, '2026-02-11 09:00', 8);
        $culiacan = $this->crearTanque('Tanque Culiacán', 'Culiacán');
        $this->rellenar($culiacan, '2026-02-01 08:00', 500, 12500);
        $this->camionSinLote($culiacan);
        // Sin nada por repartir: ni se intenta.
        $this->crearTanque('Tanque Vacío', 'Eldorado');

        $this->artisan('combustible:repartir-mes', ['mes' => '2026-02', '--usuario' => $this->usuario->id])
            ->expectsOutputToContain('Tanque del taller: repartido')
            ->expectsOutputToContain('Tanque Navolato: repartido')
            ->expectsOutputToContain('Tanque Culiacán: Ningún lote con superficie recibió diésel directo en Culiacán ese mes; no hay a quién repartir.')
            ->doesntExpectOutputToContain('Tanque Vacío')
            ->assertExitCode(0);

        $this->assertSame(2, CombustibleReparto::count());
        $this->assertSame($this->usuario->id, CombustibleReparto::where('tanque_id', $this->taller->id)->value('repartido_por'));

        // Segunda corrida: ya no hay nada pendiente, no repite ni cambia nada.
        $this->artisan('combustible:repartir-mes', ['mes' => '2026-02', '--usuario' => $this->usuario->id])
            ->expectsOutputToContain('Tanque Culiacán')
            ->doesntExpectOutputToContain('Tanque del taller')
            ->assertExitCode(0);
        $this->assertSame(2, CombustibleReparto::count());
    }

    public function test_el_comando_acepta_tanques_indicados(): void
    {
        $this->escenarioTaller();
        $navolato = $this->crearTanque('Tanque Navolato', 'Navolato');
        $this->rellenar($navolato, '2026-02-01 08:00', 500, 12500);
        $this->directo($navolato, $this->lote);
        $this->camionSinLote($navolato, '2026-02-11 09:00', 8);

        $this->artisan('combustible:repartir-mes', [
            'mes' => '2026-02', '--usuario' => $this->usuario->id, '--tanque' => [$navolato->id],
        ])
            ->expectsOutputToContain('Tanque Navolato: repartido')
            ->doesntExpectOutputToContain('Tanque del taller')
            ->assertExitCode(0);

        $this->assertSame([$navolato->id], CombustibleReparto::pluck('tanque_id')->all());
    }

    public function test_el_comando_exige_un_usuario_existente(): void
    {
        $this->escenarioTaller();

        $this->artisan('combustible:repartir-mes', ['mes' => '2026-02'])->assertExitCode(1);
        $this->artisan('combustible:repartir-mes', ['mes' => '2026-02', '--usuario' => 999999])->assertExitCode(1);
        $this->assertSame(0, CombustibleReparto::count());
        $this->assertNotNull(User::find($this->usuario->id));
    }

    public function test_el_comando_rechaza_un_mes_invalido(): void
    {
        $this->artisan('combustible:repartir-mes', ['mes' => 'febrero', '--usuario' => $this->usuario->id])
            ->assertExitCode(1);
    }
}
