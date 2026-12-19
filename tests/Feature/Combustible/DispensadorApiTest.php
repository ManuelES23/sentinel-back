<?php

namespace Tests\Feature\Combustible;

use App\Models\Combustible\CombustibleMovimiento;
use App\Models\Combustible\CombustibleSincronizacion;
use App\Models\Combustible\CombustibleTanque;
use App\Models\Combustible\CombustibleVinculoDispensador;
use App\Models\Enterprise;
use App\Models\FixedAsset;
use App\Models\Lote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesCombustibleFixtures;
use Tests\Concerns\OtorgaPermisos;
use Tests\TestCase;

/** Combustible plan 2, tarea 6: API del dispensador, vínculos y bandeja «por revisar». */
class DispensadorApiTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCombustibleFixtures;
    use OtorgaPermisos;

    private const BASE = '/api/splendidfarms/operacion-agricola/maquinaria/combustible';

    private const TOKEN = 'token-de-prueba';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCombustibleFixtures();

        config([
            'combustible.dispensador.url' => 'https://dispensario.test/api',
            'combustible.dispensador.token' => self::TOKEN,
            'combustible.dispensador.tanque_id' => (string) $this->taller->id,
            'combustible.dispensador.usuario_id' => (string) $this->usuario->id,
            'combustible.dispensador.habilitado' => true,
            'combustible.dispensador.margen_dias' => 2,
            'combustible.dispensador.dias_iniciales' => 7,
            'combustible.dispensador.ventana_dias' => 7,
            'combustible.dispensador.reintento_ms' => 0,
        ]);
        Sleep::fake();
        Carbon::setTestNow('2026-03-03 12:00:00');
        Sanctum::actingAs($this->usuario);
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

    /** El token configurado no sale en ninguna respuesta. */
    private function sinToken(TestResponse $r): TestResponse
    {
        $this->assertStringNotContainsString(self::TOKEN, $r->getContent());

        return $r;
    }

    private function fingir(array ...$cargas): void
    {
        Http::fake(['dispensario.test/*' => Http::response(['error' => false, 'data' => $cargas])]);
    }

    private function cargaApi(array $extra = []): array
    {
        return array_merge([
            'id' => 101, 'folio' => 'F-9', 'fecha_hora' => '2026-03-02 10:00:00', 'volumen' => '40',
            'vehiculo_id' => 15, 'vehiculo_nombre' => 'Tractor 15', 'lote_nombre' => 'Lote 7',
            'conductor_nombre' => 'Juan Pérez', 'kilometraje_final' => '1234.5',
        ], $extra);
    }

    /** Un despacho del dispensador por revisar, como lo deja la sincronización. */
    private function pendiente(string $idExterno, string $clave, array $extra = [], ?CombustibleTanque $tanque = null): CombustibleMovimiento
    {
        return $this->despachar($tanque ?? $this->taller, '2026-03-02 10:00:00', 50, array_merge([
            'origen' => CombustibleMovimiento::ORIGEN_DISPENSADOR,
            'id_externo' => $idExterno,
            'vehiculo_clave' => $clave,
            'vehiculo_externo' => 'Vehículo ' . $clave,
            'motivo_revision' => CombustibleMovimiento::MOTIVO_VEHICULO_SIN_LIGAR,
        ], $extra));
    }

    private function vinculo(string $tipo, string $clave, array $destino = [], ?Enterprise $empresa = null): CombustibleVinculoDispensador
    {
        return CombustibleVinculoDispensador::create([
            'enterprise_id' => ($empresa ?? $this->empresa)->id, 'tipo' => $tipo,
            'clave_externa' => $clave, 'nombre_externo' => 'Externo ' . $clave, 'created_by' => $this->usuario->id,
        ] + $destino);
    }

    /** @return array{0: Enterprise, 1: CombustibleTanque} */
    private function otraEmpresaConTanque(): array
    {
        $otra = Enterprise::create([
            'name' => 'Otra Empresa', 'slug' => 'otraempresa', 'description' => 'Otra',
            'is_active' => true, 'asset_code_prefix' => 'OT',
        ]);
        $activo = FixedAsset::create([
            'enterprise_id' => $otra->id, 'code' => 'OT-AF-000001', 'name' => 'Tanque ajeno',
            'category_id' => $this->categoriaMaquinaria->id, 'subcategory_id' => $this->subcategoriaTanque->id,
            'branch_id' => $this->sucursalCombustible->id, 'entity_id' => $this->entidadCombustible->id,
        ]);
        $tanque = CombustibleTanque::create([
            'enterprise_id' => $otra->id, 'fixed_asset_id' => $activo->id, 'nombre' => 'Tanque ajeno',
            'tipo_combustible' => 'diesel', 'capacidad_litros' => 1000,
        ]);

        return [$otra, $tanque];
    }

    private function otroLoteSinTemporada(): Lote
    {
        return Lote::create([
            'productor_id' => $this->lote->productor_id, 'zona_cultivo_id' => $this->lote->zona_cultivo_id,
            'nombre' => 'Lote sin temporada', 'is_active' => true,
        ]);
    }

    // ---------------------------------------------------------------- permisos

    public function test_sin_permiso_cada_ruta_da_403(): void
    {
        $this->getJson($this->url('dispensador/estado'))->assertForbidden();
        $this->postJson($this->url('dispensador/sincronizar'))->assertForbidden();
        $this->getJson($this->url('vinculos?tipo=vehiculo'))->assertForbidden();
        $this->postJson($this->url('vinculos'), [])->assertForbidden();
        $this->putJson($this->url('vinculos/1'), [])->assertForbidden();
        $this->deleteJson($this->url('vinculos/1'))->assertForbidden();
        $this->getJson($this->url('por-revisar'))->assertForbidden();
        $this->postJson($this->url('por-revisar/1/resolver'), [])->assertForbidden();
        $this->postJson($this->url('por-revisar/reintentar'))->assertForbidden();
    }

    public function test_view_no_abre_las_escrituras_ni_la_sincronizacion(): void
    {
        $this->dar('view', 'create', 'delete', 'repartir');
        $v = $this->vinculo('vehiculo', '15');
        $m = $this->pendiente('1', '15');

        $this->getJson($this->url('dispensador/estado'))->assertOk();
        $this->getJson($this->url('vinculos?tipo=vehiculo'))->assertOk();
        $this->getJson($this->url('por-revisar'))->assertOk();

        $this->postJson($this->url('dispensador/sincronizar'))->assertForbidden();
        $this->postJson($this->url('vinculos'), ['tipo' => 'vehiculo', 'clave_externa' => '9', 'fixed_asset_id' => $this->tractor->id])->assertForbidden();
        $this->putJson($this->url("vinculos/{$v->id}"), ['fixed_asset_id' => $this->tractor->id])->assertForbidden();
        $this->deleteJson($this->url("vinculos/{$v->id}"))->assertForbidden();
        $this->postJson($this->url("por-revisar/{$m->id}/resolver"), ['fixed_asset_id' => $this->tractor->id])->assertForbidden();
        $this->postJson($this->url('por-revisar/reintentar'))->assertForbidden();
    }

    public function test_permiso_en_otra_empresa_no_abre_nada(): void
    {
        [$otra] = $this->otraEmpresaConTanque();
        foreach (['view', 'edit', 'sincronizar', 'configurar'] as $p) {
            $this->otorgarPermisoEn($this->usuario, $otra, 'operacion-agricola', 'maquinaria', 'combustible', $p);
        }

        $this->getJson($this->url('dispensador/estado'))->assertForbidden();
        $this->postJson($this->url('dispensador/sincronizar'))->assertForbidden();
        $this->getJson($this->url('vinculos?tipo=lote'))->assertForbidden();
        $this->getJson($this->url('por-revisar'))->assertForbidden();
    }

    public function test_las_rutas_nuevas_van_tras_la_autenticacion(): void
    {
        $nombres = [
            'combustible.dispensador.estado', 'combustible.dispensador.sincronizar',
            'combustible.vinculos.index', 'combustible.vinculos.store', 'combustible.vinculos.update', 'combustible.vinculos.destroy',
            'combustible.por-revisar.index', 'combustible.por-revisar.resolver', 'combustible.por-revisar.reintentar',
        ];
        foreach ($nombres as $nombre) {
            $ruta = app('router')->getRoutes()->getByName($nombre);
            $this->assertNotNull($ruta, $nombre);
            $this->assertContains('auth:sanctum', $ruta->gatherMiddleware(), $nombre);
            $this->assertStringStartsWith('api/splendidfarms/operacion-agricola/maquinaria/combustible/', $ruta->uri());
        }
    }

    // ---------------------------------------------------------------- dispensador

    public function test_estado_sin_corridas(): void
    {
        $this->dar('view');

        $r = $this->getJson($this->url('dispensador/estado'))->assertOk()->assertJson(['success' => true, 'data' => [
            'habilitado' => true, 'configurado' => true,
            'tanque' => ['id' => $this->taller->id, 'nombre' => 'Tanque del taller'],
            'ultima' => null,
        ]]);
        $this->sinToken($r);
    }

    public function test_estado_apagado_sin_configurar_y_tanque_ajeno(): void
    {
        $this->dar('view');
        config(['combustible.dispensador.habilitado' => false]);
        $this->getJson($this->url('dispensador/estado'))->assertOk()
            ->assertJsonPath('data.habilitado', false)->assertJsonPath('data.configurado', true);

        config(['combustible.dispensador.token' => '']);
        $this->getJson($this->url('dispensador/estado'))->assertOk()
            ->assertJsonPath('data.habilitado', false)->assertJsonPath('data.configurado', false);

        // Un tanque de otra empresa nunca se muestra.
        [, $ajeno] = $this->otraEmpresaConTanque();
        config(['combustible.dispensador.token' => self::TOKEN, 'combustible.dispensador.tanque_id' => (string) $ajeno->id]);
        $r = $this->getJson($this->url('dispensador/estado'))->assertOk()->assertJsonPath('data.tanque', null);
        $this->assertStringNotContainsString('Tanque ajeno', $r->getContent());
    }

    public function test_sincronizar_apagado_da_422(): void
    {
        $this->dar('sincronizar');
        config(['combustible.dispensador.habilitado' => false]);

        $r = $this->postJson($this->url('dispensador/sincronizar'))->assertStatus(422)
            ->assertJsonValidationErrors(['dispensador'])
            ->assertJsonPath('errors.dispensador.0', 'La sincronización con el dispensador está apagada.');
        $this->sinToken($r);
        $this->assertSame(0, CombustibleSincronizacion::count());
    }

    public function test_sincronizar_sin_configurar_da_422(): void
    {
        $this->dar('sincronizar');
        config(['combustible.dispensador.url' => '']);

        $r = $this->postJson($this->url('dispensador/sincronizar'))->assertStatus(422)
            ->assertJsonPath('errors.dispensador.0', 'Falta configurar el dispensador.');
        $this->sinToken($r);
    }

    public function test_sincronizar_ocupado_da_409(): void
    {
        $this->dar('sincronizar');
        $this->fingir($this->cargaApi());
        $candado = Cache::lock('combustible:dispensador', 900);
        $this->assertTrue($candado->get());

        try {
            $r = $this->postJson($this->url('dispensador/sincronizar'))->assertStatus(409)
                ->assertExactJson(['status' => 'error', 'message' => 'Ya hay una sincronización en curso; intenta en unos minutos.']);
            $this->sinToken($r);
            Http::assertNothingSent();
        } finally {
            $candado->release();
        }
    }

    public function test_sincronizar_devuelve_la_corrida(): void
    {
        $this->dar('sincronizar', 'view');
        $this->fingir($this->cargaApi());

        $r = $this->postJson($this->url('dispensador/sincronizar'))->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.origen', 'manual')
            ->assertJsonPath('data.estado', 'ok')
            ->assertJsonPath('data.nuevas', 1)
            ->assertJsonPath('data.duplicadas', 0)
            ->assertJsonPath('data.por_revisar', 1)
            ->assertJsonPath('data.errores', 0)
            ->assertJsonPath('data.usuario.id', $this->usuario->id)
            ->assertJsonPath('data.usuario.name', $this->usuario->name);
        $this->sinToken($r);
        foreach (['id', 'desde', 'hasta', 'mensaje', 'started_at', 'finished_at'] as $k) {
            $this->assertArrayHasKey($k, $r->json('data'), $k);
        }
        $sync = CombustibleSincronizacion::sole();
        $this->assertSame($this->usuario->id, (int) $sync->user_id);
        $this->assertSame($this->empresa->id, (int) $sync->enterprise_id);
        $this->assertSame(1, CombustibleMovimiento::where('origen', 'dispensador')->count());
    }

    public function test_sincronizar_con_error_del_dispensador_responde_200_sin_token(): void
    {
        $this->dar('sincronizar');
        Http::fake(['*' => Http::response(['error' => true, 'message' => 'Fallo con token=' . self::TOKEN . ' en la consulta'])]);

        $r = $this->postJson($this->url('dispensador/sincronizar'))->assertOk()
            ->assertJsonPath('data.estado', 'error');
        $this->assertNotEmpty($r->json('data.mensaje'));
        $this->sinToken($r);
    }

    public function test_estado_muestra_la_ultima(): void
    {
        $this->dar('sincronizar', 'view');
        $this->fingir($this->cargaApi());
        $this->postJson($this->url('dispensador/sincronizar'))->assertOk();

        $r = $this->getJson($this->url('dispensador/estado'))->assertOk()
            ->assertJsonPath('data.ultima.estado', 'ok')
            ->assertJsonPath('data.ultima.nuevas', 1)
            ->assertJsonPath('data.ultima.origen', 'manual')
            ->assertJsonPath('data.ultima.usuario.id', $this->usuario->id);
        $this->assertStringNotContainsString(self::TOKEN, $r->getContent());
        $this->assertStringNotContainsString('dispensario.test', $r->getContent());
    }

    public function test_estado_no_muestra_la_ultima_de_otra_empresa(): void
    {
        $this->dar('view');
        [$otra] = $this->otraEmpresaConTanque();
        CombustibleSincronizacion::create([
            'enterprise_id' => $otra->id, 'origen' => 'programada', 'desde' => now()->subDay(), 'hasta' => now(),
            'estado' => 'ok', 'nuevas' => 9, 'started_at' => now(), 'finished_at' => now(),
        ]);

        $this->getJson($this->url('dispensador/estado'))->assertOk()->assertJsonPath('data.ultima', null);
    }

    public function test_estado_toma_la_corrida_mas_reciente(): void
    {
        $this->dar('view');
        foreach ([['2026-03-01 10:00:00', 1], ['2026-03-02 10:00:00', 2]] as [$inicio, $nuevas]) {
            CombustibleSincronizacion::create([
                'enterprise_id' => $this->empresa->id, 'origen' => 'programada', 'desde' => $inicio, 'hasta' => $inicio,
                'estado' => 'ok', 'nuevas' => $nuevas, 'started_at' => $inicio, 'finished_at' => $inicio,
            ]);
        }

        $this->getJson($this->url('dispensador/estado'))->assertOk()
            ->assertJsonPath('data.ultima.nuevas', 2)
            ->assertJsonPath('data.ultima.usuario', null);
    }

    // ---------------------------------------------------------------- vínculos: alta

    public function test_crear_vinculo_de_vehiculo_resuelve_pendientes(): void
    {
        $this->dar('configurar');
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $a = $this->pendiente('1', '15');
        $b = $this->pendiente('2', '15');
        $otro = $this->pendiente('3', '16');

        $r = $this->postJson($this->url('vinculos'), [
            'tipo' => 'vehiculo', 'clave_externa' => '15', 'nombre_externo' => 'Tractor 15',
            'fixed_asset_id' => $this->tractor->id,
        ])->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.resueltos', 2)
            ->assertJsonPath('data.vinculo.tipo', 'vehiculo')
            ->assertJsonPath('data.vinculo.clave_externa', '15')
            ->assertJsonPath('data.vinculo.nombre_externo', 'Tractor 15')
            ->assertJsonPath('data.vinculo.destino.tipo', 'maquina')
            ->assertJsonPath('data.vinculo.destino.id', $this->tractor->id)
            ->assertJsonPath('data.vinculo.destino.nombre', 'Tractor John Deere');
        $this->sinToken($r);

        foreach ([$a, $b] as $m) {
            $m->refresh();
            $this->assertSame('vigente', $m->estado);
            $this->assertSame($this->tractor->id, $m->fixed_asset_id);
        }
        $this->assertSame('por_revisar', $otro->fresh()->estado);
        $vinculo = CombustibleVinculoDispensador::sole();
        $this->assertSame($this->empresa->id, (int) $vinculo->enterprise_id);
        $this->assertSame($this->usuario->id, (int) $vinculo->created_by);
    }

    public function test_crear_vinculo_de_vehiculo_a_tanque_convierte_en_traspasos(): void
    {
        $this->dar('configurar');
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $m = $this->pendiente('1', '22');

        $this->postJson($this->url('vinculos'), [
            'tipo' => 'vehiculo', 'clave_externa' => '22', 'combustible_tanque_id' => $this->movil->id,
        ])->assertCreated()
            ->assertJsonPath('data.resueltos', 1)
            ->assertJsonPath('data.vinculo.destino.tipo', 'tanque')
            ->assertJsonPath('data.vinculo.destino.id', $this->movil->id)
            ->assertJsonPath('data.vinculo.destino.nombre', 'Tanque móvil');

        $this->assertSame('traspaso_salida', $m->fresh()->tipo);
        $this->assertEquals(50, (float) $this->movil->fresh()->existencia_litros);
    }

    public function test_crear_vinculo_de_lote_normaliza_la_clave_y_resuelve(): void
    {
        $this->dar('configurar');
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $m = $this->pendiente('1', '15', [
            'fixed_asset_id' => $this->tractor->id, 'lote_externo' => 'Lote  Ñandú 7',
            'motivo_revision' => CombustibleMovimiento::MOTIVO_LOTE_SIN_LIGAR,
        ]);
        $this->assertSame('por_revisar', $m->estado);

        $this->postJson($this->url('vinculos'), [
            'tipo' => 'lote', 'clave_externa' => '  LOTE Ñandú   7 ', 'nombre_externo' => 'Lote  Ñandú 7', 'lote_id' => $this->lote->id,
        ])->assertCreated()
            ->assertJsonPath('data.resueltos', 1)
            ->assertJsonPath('data.vinculo.clave_externa', 'lote nandu 7')
            ->assertJsonPath('data.vinculo.destino.tipo', 'lote')
            ->assertJsonPath('data.vinculo.destino.id', $this->lote->id)
            ->assertJsonPath('data.vinculo.destino.nombre', 'Lote 1');

        $m->refresh();
        $this->assertSame('vigente', $m->estado);
        $this->assertSame($this->lote->id, $m->lote_id);
        $this->assertSame('lote nandu 7', CombustibleVinculoDispensador::sole()->clave_externa);
    }

    public function test_crear_vinculo_de_lote_todos(): void
    {
        $this->dar('configurar');

        $this->postJson($this->url('vinculos'), ['tipo' => 'lote', 'clave_externa' => 'todos', 'es_todos' => true])
            ->assertCreated()
            ->assertJsonPath('data.resueltos', 0)
            ->assertJsonPath('data.vinculo.destino.tipo', 'todos')
            ->assertJsonPath('data.vinculo.destino.id', null);
        $this->assertTrue((bool) CombustibleVinculoDispensador::sole()->es_todos);
    }

    public function test_vinculo_a_un_tanque_configurado_como_maquina_da_422(): void
    {
        $this->dar('configurar');

        $this->postJson($this->url('vinculos'), [
            'tipo' => 'vehiculo', 'clave_externa' => '15', 'fixed_asset_id' => $this->tanqueMovil->id,
        ])->assertStatus(422)->assertJsonValidationErrors(['fixed_asset_id']);
        $this->assertSame(0, CombustibleVinculoDispensador::count());
    }

    public function test_vinculo_a_un_tanque_inactivo_ajeno_o_del_dispensador_da_422(): void
    {
        $this->dar('configurar');
        [, $ajeno] = $this->otraEmpresaConTanque();
        $this->movil->update(['is_active' => false]);

        foreach ([$this->movil->id, $ajeno->id, $this->taller->id, 999999] as $i => $tanqueId) {
            $this->postJson($this->url('vinculos'), [
                'tipo' => 'vehiculo', 'clave_externa' => "t{$i}", 'combustible_tanque_id' => $tanqueId,
            ])->assertStatus(422)->assertJsonValidationErrors(['combustible_tanque_id']);
        }
        $this->assertSame(0, CombustibleVinculoDispensador::count());
    }

    public function test_vinculo_a_una_maquina_ajena_da_422(): void
    {
        $this->dar('configurar');
        [$otra] = $this->otraEmpresaConTanque();
        $ajeno = FixedAsset::where('enterprise_id', $otra->id)->first();

        $this->postJson($this->url('vinculos'), [
            'tipo' => 'vehiculo', 'clave_externa' => '15', 'fixed_asset_id' => $ajeno->id,
        ])->assertStatus(422)->assertJsonValidationErrors(['fixed_asset_id']);
    }

    public function test_vinculo_de_vehiculo_exige_exactamente_un_destino(): void
    {
        $this->dar('configurar');

        // Ninguno.
        $this->postJson($this->url('vinculos'), ['tipo' => 'vehiculo', 'clave_externa' => '15'])
            ->assertStatus(422)->assertJsonValidationErrors(['fixed_asset_id']);
        // Máquina y tanque a la vez.
        $this->postJson($this->url('vinculos'), [
            'tipo' => 'vehiculo', 'clave_externa' => '15', 'fixed_asset_id' => $this->tractor->id, 'combustible_tanque_id' => $this->movil->id,
        ])->assertStatus(422)->assertJsonValidationErrors(['fixed_asset_id', 'combustible_tanque_id']);
        // Un lote no es destino de un vehículo.
        $this->postJson($this->url('vinculos'), [
            'tipo' => 'vehiculo', 'clave_externa' => '15', 'fixed_asset_id' => $this->tractor->id, 'lote_id' => $this->lote->id,
        ])->assertStatus(422)->assertJsonValidationErrors(['lote_id']);
        $this->assertSame(0, CombustibleVinculoDispensador::count());
    }

    public function test_vinculo_de_lote_con_lote_y_todos_a_la_vez_da_422(): void
    {
        $this->dar('configurar');

        $this->postJson($this->url('vinculos'), [
            'tipo' => 'lote', 'clave_externa' => 'lote 7', 'lote_id' => $this->lote->id, 'es_todos' => true,
        ])->assertStatus(422)->assertJsonValidationErrors(['lote_id', 'es_todos']);
        // Ninguno.
        $this->postJson($this->url('vinculos'), ['tipo' => 'lote', 'clave_externa' => 'lote 7'])
            ->assertStatus(422)->assertJsonValidationErrors(['lote_id']);
        // Una máquina no es destino de un lote.
        $this->postJson($this->url('vinculos'), [
            'tipo' => 'lote', 'clave_externa' => 'lote 7', 'lote_id' => $this->lote->id, 'fixed_asset_id' => $this->tractor->id,
        ])->assertStatus(422)->assertJsonValidationErrors(['fixed_asset_id']);
        // Lote inexistente.
        $this->postJson($this->url('vinculos'), ['tipo' => 'lote', 'clave_externa' => 'lote 7', 'lote_id' => 999999])
            ->assertStatus(422)->assertJsonValidationErrors(['lote_id']);
        $this->assertSame(0, CombustibleVinculoDispensador::count());
    }

    public function test_vinculo_duplicado_da_422(): void
    {
        $this->dar('configurar');
        $this->vinculo('vehiculo', '15', ['fixed_asset_id' => $this->tractor->id]);

        $this->postJson($this->url('vinculos'), ['tipo' => 'vehiculo', 'clave_externa' => '15', 'fixed_asset_id' => $this->tractor->id])
            ->assertStatus(422)->assertJsonPath('errors.clave_externa.0', 'Ya existe un vínculo para esa clave.');

        // Un lote duplica por su clave normalizada.
        $this->vinculo('lote', 'lote 7', ['lote_id' => $this->lote->id]);
        $this->postJson($this->url('vinculos'), ['tipo' => 'lote', 'clave_externa' => 'LOTE   7', 'es_todos' => true])
            ->assertStatus(422)->assertJsonValidationErrors(['clave_externa']);

        // La misma clave en otro tipo sí cabe.
        $this->postJson($this->url('vinculos'), ['tipo' => 'lote', 'clave_externa' => '15', 'es_todos' => true])->assertCreated();
        $this->assertSame(3, CombustibleVinculoDispensador::count());
    }

    public function test_la_misma_clave_en_otra_empresa_no_es_duplicado(): void
    {
        $this->dar('configurar');
        [$otra] = $this->otraEmpresaConTanque();
        $this->vinculo('vehiculo', '15', [], $otra);

        $this->postJson($this->url('vinculos'), ['tipo' => 'vehiculo', 'clave_externa' => '15', 'fixed_asset_id' => $this->tractor->id])
            ->assertCreated();
    }

    public function test_alta_de_vinculo_valida_los_campos_basicos(): void
    {
        $this->dar('configurar');

        $this->postJson($this->url('vinculos'), [])->assertStatus(422)->assertJsonValidationErrors(['tipo', 'clave_externa']);
        $this->postJson($this->url('vinculos'), ['tipo' => 'otro', 'clave_externa' => '1'])->assertStatus(422)->assertJsonValidationErrors(['tipo']);
        $this->postJson($this->url('vinculos'), ['tipo' => 'lote', 'clave_externa' => '   ', 'es_todos' => true])
            ->assertStatus(422)->assertJsonValidationErrors(['clave_externa']);
        $this->postJson($this->url('vinculos'), ['tipo' => 'vehiculo', 'clave_externa' => str_repeat('9', 192), 'fixed_asset_id' => $this->tractor->id])
            ->assertStatus(422)->assertJsonValidationErrors(['clave_externa']);
    }

    // ---------------------------------------------------------------- vínculos: edición y baja

    public function test_editar_vinculo_cambia_el_destino_y_resuelve_lo_pendiente(): void
    {
        $this->dar('configurar');
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $v = $this->vinculo('vehiculo', '15');   // sin ligar: sin destino
        $m = $this->pendiente('1', '15');

        $r = $this->putJson($this->url("vinculos/{$v->id}"), ['fixed_asset_id' => $this->tractor->id])
            ->assertOk()
            ->assertJsonPath('data.resueltos', 1)
            ->assertJsonPath('data.vinculo.id', $v->id)
            ->assertJsonPath('data.vinculo.destino.tipo', 'maquina');
        $this->sinToken($r);
        $this->assertSame($this->tractor->id, $m->fresh()->fixed_asset_id);

        // Cambiar de máquina a tanque reemplaza el destino por completo y no toca lo ya resuelto.
        $this->putJson($this->url("vinculos/{$v->id}"), ['combustible_tanque_id' => $this->movil->id, 'nombre_externo' => 'Nuevo nombre'])
            ->assertOk()
            ->assertJsonPath('data.resueltos', 0)
            ->assertJsonPath('data.vinculo.destino.tipo', 'tanque')
            ->assertJsonPath('data.vinculo.nombre_externo', 'Nuevo nombre');
        $v->refresh();
        $this->assertNull($v->fixed_asset_id);
        $this->assertSame($this->movil->id, (int) $v->combustible_tanque_id);
        $this->assertSame('15', $v->clave_externa);
        $this->assertSame($this->tractor->id, $m->fresh()->fixed_asset_id);
    }

    public function test_editar_vinculo_de_lote_a_todos(): void
    {
        $this->dar('configurar');
        $v = $this->vinculo('lote', 'lote 7', ['lote_id' => $this->lote->id]);

        $this->putJson($this->url("vinculos/{$v->id}"), ['es_todos' => true])->assertOk()
            ->assertJsonPath('data.vinculo.destino.tipo', 'todos');
        $v->refresh();
        $this->assertNull($v->lote_id);
        $this->assertTrue((bool) $v->es_todos);

        $this->putJson($this->url("vinculos/{$v->id}"), ['lote_id' => $this->lote->id])->assertOk()
            ->assertJsonPath('data.vinculo.destino.tipo', 'lote');
        $this->assertFalse((bool) $v->fresh()->es_todos);
    }

    public function test_editar_vinculo_exige_un_destino_valido_para_su_tipo(): void
    {
        $this->dar('configurar');
        $vehiculo = $this->vinculo('vehiculo', '15', ['fixed_asset_id' => $this->tractor->id]);
        $lote = $this->vinculo('lote', 'lote 7', ['lote_id' => $this->lote->id]);

        $this->putJson($this->url("vinculos/{$vehiculo->id}"), [])->assertStatus(422)->assertJsonValidationErrors(['fixed_asset_id']);
        $this->putJson($this->url("vinculos/{$vehiculo->id}"), ['lote_id' => $this->lote->id])->assertStatus(422);
        $this->putJson($this->url("vinculos/{$vehiculo->id}"), ['fixed_asset_id' => $this->tanqueTaller->id])->assertStatus(422)->assertJsonValidationErrors(['fixed_asset_id']);
        $this->putJson($this->url("vinculos/{$lote->id}"), ['fixed_asset_id' => $this->tractor->id])->assertStatus(422);
        $this->putJson($this->url("vinculos/{$lote->id}"), ['lote_id' => $this->lote->id, 'es_todos' => true])->assertStatus(422);
        // Ni el tipo ni la clave se editan: se ignoran.
        $this->putJson($this->url("vinculos/{$vehiculo->id}"), ['tipo' => 'lote', 'clave_externa' => '99', 'fixed_asset_id' => $this->tractor->id])->assertOk();
        $vehiculo->refresh();
        $this->assertSame('vehiculo', $vehiculo->tipo);
        $this->assertSame('15', $vehiculo->clave_externa);
    }

    public function test_borrar_vinculo_deja_lo_ya_resuelto(): void
    {
        $this->dar('configurar');
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $m = $this->pendiente('1', '15');
        $v = $this->vinculo('vehiculo', '15', ['fixed_asset_id' => $this->tractor->id]);
        $this->postJson($this->url('vinculos'), ['tipo' => 'vehiculo', 'clave_externa' => '16', 'fixed_asset_id' => $this->tractor->id])->assertCreated();
        $this->putJson($this->url("vinculos/{$v->id}"), ['fixed_asset_id' => $this->tractor->id])->assertOk();
        $this->assertSame('vigente', $m->fresh()->estado);

        $this->deleteJson($this->url("vinculos/{$v->id}"))->assertOk()->assertJsonPath('success', true);

        $this->assertNull(CombustibleVinculoDispensador::find($v->id));
        $m->refresh();
        $this->assertSame('vigente', $m->estado);
        $this->assertSame($this->tractor->id, $m->fixed_asset_id);
        $this->assertSame(1, CombustibleVinculoDispensador::count());
    }

    public function test_vinculo_de_otra_empresa_da_404(): void
    {
        $this->dar('configurar', 'view');
        [$otra] = $this->otraEmpresaConTanque();
        $ajeno = $this->vinculo('vehiculo', '15', [], $otra);

        $this->putJson($this->url("vinculos/{$ajeno->id}"), ['fixed_asset_id' => $this->tractor->id])->assertNotFound();
        $this->deleteJson($this->url("vinculos/{$ajeno->id}"))->assertNotFound();
        $this->putJson($this->url('vinculos/999999'), ['fixed_asset_id' => $this->tractor->id])->assertNotFound();
        $this->assertNotNull($ajeno->fresh());

        // Ni aparece en el listado.
        $this->getJson($this->url('vinculos?tipo=vehiculo'))->assertOk()->assertJsonCount(0, 'data.vinculos');
    }

    // ---------------------------------------------------------------- vínculos: listado

    public function test_lista_de_vinculos_trae_destino_y_pendientes(): void
    {
        $this->dar('view');
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $this->vinculo('vehiculo', '15', ['fixed_asset_id' => $this->tractor->id]);
        $this->vinculo('vehiculo', '22', ['combustible_tanque_id' => $this->movil->id]);
        $this->vinculo('vehiculo', '30');                                   // sin ligar (destinos borrados)
        $this->vinculo('lote', 'lote 7', ['lote_id' => $this->lote->id]);
        $this->pendiente('1', '30');
        $this->pendiente('2', '30');
        $this->pendiente('3', '99');                                        // sin vínculo: no es de esta lista

        $r = $this->getJson($this->url('vinculos?tipo=vehiculo'))->assertOk()->assertJsonPath('success', true);
        $this->sinToken($r);
        $filas = collect($r->json('data.vinculos'))->keyBy('clave_externa');

        $this->assertCount(3, $filas);
        $this->assertSame('maquina', $filas['15']['destino']['tipo']);
        $this->assertSame($this->tractor->id, $filas['15']['destino']['id']);
        $this->assertSame('Tractor John Deere', $filas['15']['destino']['nombre']);
        $this->assertSame('tanque', $filas['22']['destino']['tipo']);
        $this->assertSame('Tanque móvil', $filas['22']['destino']['nombre']);
        $this->assertNull($filas['30']['destino']);
        $this->assertSame(2, $filas['30']['pendientes']);
        $this->assertSame(0, $filas['15']['pendientes']);
        foreach (['id', 'tipo', 'clave_externa', 'nombre_externo', 'destino', 'pendientes'] as $k) {
            $this->assertArrayHasKey($k, $filas['15'], $k);
        }
        $this->assertArrayNotHasKey('lote 7', $filas->all());
    }

    public function test_lista_de_vinculos_de_lote(): void
    {
        $this->dar('view');
        $this->vinculo('lote', 'lote 7', ['lote_id' => $this->lote->id]);
        $this->vinculo('lote', 'todos', ['es_todos' => true]);
        $this->vinculo('vehiculo', '15', ['fixed_asset_id' => $this->tractor->id]);

        $filas = collect($this->getJson($this->url('vinculos?tipo=lote'))->assertOk()->json('data.vinculos'))->keyBy('clave_externa');

        $this->assertCount(2, $filas);
        $this->assertSame('lote', $filas['lote 7']['destino']['tipo']);
        $this->assertSame('Lote 1', $filas['lote 7']['destino']['nombre']);
        $this->assertSame('todos', $filas['todos']['destino']['tipo']);
        $this->assertNull($filas['todos']['destino']['id']);
    }

    public function test_lista_de_vinculos_exige_un_tipo_valido(): void
    {
        $this->dar('view');

        $this->getJson($this->url('vinculos'))->assertStatus(422)->assertJsonValidationErrors(['tipo']);
        $this->getJson($this->url('vinculos?tipo=otro'))->assertStatus(422)->assertJsonValidationErrors(['tipo']);
    }

    public function test_sin_ligar_agrupa_por_clave(): void
    {
        $this->dar('view');
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $this->pendiente('1', '15');
        $this->pendiente('2', '15');
        $this->pendiente('3', '16');

        $r = $this->getJson($this->url('vinculos?tipo=vehiculo'))->assertOk();
        $this->assertSame([], $r->json('data.vinculos'));
        $sin = collect($r->json('data.sin_ligar'))->keyBy('clave_externa');

        $this->assertCount(2, $sin);
        $this->assertSame(2, $sin['15']['pendientes']);
        $this->assertSame(1, $sin['16']['pendientes']);
        $this->assertSame('Vehículo 15', $sin['15']['nombre_externo']);
        // Primero el de más pendientes.
        $this->assertSame('15', $r->json('data.sin_ligar.0.clave_externa'));
    }

    public function test_sin_ligar_de_lotes_agrupa_por_nombre_normalizado(): void
    {
        $this->dar('view');
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $lote = ['fixed_asset_id' => $this->tractor->id, 'motivo_revision' => CombustibleMovimiento::MOTIVO_LOTE_SIN_LIGAR];
        $this->pendiente('1', '15', $lote + ['lote_externo' => 'Lote 7']);
        $this->pendiente('2', '15', $lote + ['lote_externo' => 'LOTE  7 ']);
        $this->pendiente('3', '15', $lote + ['lote_externo' => 'Lote Ñ']);
        // Un vehículo aún sin ligar no cuenta como lote pendiente.
        $this->pendiente('4', '16', ['lote_externo' => 'Lote 7']);
        // Un lote ya vinculado no aparece como sin ligar.
        $this->vinculo('lote', 'lote n', ['es_todos' => true]);

        $r = $this->getJson($this->url('vinculos?tipo=lote'))->assertOk();
        $sin = collect($r->json('data.sin_ligar'))->keyBy('clave_externa');

        $this->assertSame(['lote 7'], $sin->keys()->all());
        $this->assertSame(2, $sin['lote 7']['pendientes']);
        $this->assertNotEmpty($sin['lote 7']['nombre_externo']);
        $this->assertSame(1, collect($r->json('data.vinculos'))->firstWhere('clave_externa', 'lote n')['pendientes']);
    }

    public function test_sin_ligar_ignora_otras_empresas_y_cargas_ya_resueltas(): void
    {
        $this->dar('view');
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        [$otra, $ajeno] = $this->otraEmpresaConTanque();
        $this->rellenar($ajeno, '2026-03-01 08:00', 1000, 25000);
        $this->pendiente('1', '15');
        $this->pendiente('2', '77', [], $ajeno);
        $this->despachar($this->taller, '2026-03-02 11:00', 10, ['fixed_asset_id' => $this->tractor->id, 'vehiculo_clave' => '88']);

        $sin = collect($this->getJson($this->url('vinculos?tipo=vehiculo'))->assertOk()->json('data.sin_ligar'));

        $this->assertSame(['15'], $sin->pluck('clave_externa')->all());
    }

    // ---------------------------------------------------------------- bandeja

    public function test_por_revisar_lista_con_conteos_por_motivo(): void
    {
        $this->dar('view');
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $this->pendiente('1', '15');
        $this->pendiente('2', '16');
        $this->pendiente('3', '17', ['fixed_asset_id' => $this->tractor->id, 'lote_externo' => 'Lote 7', 'motivo_revision' => CombustibleMovimiento::MOTIVO_LOTE_SIN_LIGAR]);
        $sinTemporada = $this->despachar($this->taller, '2026-03-02 12:00', 40, ['fixed_asset_id' => $this->tractor->id, 'lote_id' => $this->otroLoteSinTemporada()->id]);
        $this->assertSame('sin_temporada', $sinTemporada->motivo_revision);
        // Un despacho vigente y un relleno no son de la bandeja.
        $this->despachar($this->taller, '2026-03-02 13:00', 10, ['fixed_asset_id' => $this->tractor->id]);

        $r = $this->getJson($this->url('por-revisar'))->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('meta.per_page', 25)
            ->assertJsonPath('meta.conteos.vehiculo_sin_ligar', 2)
            ->assertJsonPath('meta.conteos.lote_sin_ligar', 1)
            ->assertJsonPath('meta.conteos.sin_temporada', 1)
            ->assertJsonPath('meta.conteos.temporadas_empatadas', 0);
        $this->sinToken($r);
        $this->assertCount(4, $r->json('data'));
        foreach ($r->json('data') as $fila) {
            $this->assertSame('por_revisar', $fila['estado']);
            foreach (['id', 'tipo', 'fecha_hora', 'litros', 'tanque_nombre', 'vehiculo_externo', 'vehiculo_clave', 'lote_externo', 'motivo_revision', 'origen', 'operador', 'maquina_nombre'] as $k) {
                $this->assertArrayHasKey($k, $fila, $k);
            }
        }

        $filtrado = $this->getJson($this->url('por-revisar?motivo=vehiculo_sin_ligar'))->assertOk()
            ->assertJsonPath('meta.total', 2)
            // Los conteos no dependen del filtro.
            ->assertJsonPath('meta.conteos.lote_sin_ligar', 1);
        $this->assertSame(['vehiculo_sin_ligar'], collect($filtrado->json('data'))->pluck('motivo_revision')->unique()->values()->all());
    }

    public function test_por_revisar_se_pagina_y_acota_per_page(): void
    {
        $this->dar('view');
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        foreach (range(1, 5) as $i) {
            $this->pendiente((string) $i, '15');
        }

        $this->getJson($this->url('por-revisar?per_page=2&page=3'))->assertOk()
            ->assertJsonPath('meta.per_page', 2)->assertJsonPath('meta.last_page', 3)->assertJsonPath('meta.current_page', 3)
            ->assertJsonCount(1, 'data');
        $this->getJson($this->url('por-revisar?per_page=500'))->assertOk()->assertJsonPath('meta.per_page', 100);
        $this->getJson($this->url('por-revisar?per_page=0'))->assertStatus(422)->assertJsonValidationErrors(['per_page']);
        $this->getJson($this->url('por-revisar?motivo=' . str_repeat('x', 60)))->assertStatus(422)->assertJsonValidationErrors(['motivo']);
    }

    public function test_por_revisar_no_muestra_otra_empresa(): void
    {
        $this->dar('view');
        [, $ajeno] = $this->otraEmpresaConTanque();
        $this->rellenar($ajeno, '2026-03-01 08:00', 1000, 25000);
        $this->pendiente('1', '15', [], $ajeno);

        $this->getJson($this->url('por-revisar'))->assertOk()
            ->assertJsonPath('meta.total', 0)->assertJsonPath('meta.conteos.vehiculo_sin_ligar', 0)->assertJsonCount(0, 'data');
    }

    public function test_las_filas_de_movimientos_traen_las_claves_externas(): void
    {
        $this->dar('view');
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $this->pendiente('1', '15', ['lote_externo' => 'Lote 7']);

        $fila = $this->getJson($this->url('movimientos?estado=por_revisar'))->assertOk()->json('data.0');

        $this->assertSame('Vehículo 15', $fila['vehiculo_externo']);
        $this->assertSame('15', $fila['vehiculo_clave']);
        $this->assertSame('Lote 7', $fila['lote_externo']);
        $this->assertSame('vehiculo_sin_ligar', $fila['motivo_revision']);
    }

    // ---------------------------------------------------------------- resolver

    public function test_resolver_uno_y_luego_otra_vez_da_422(): void
    {
        $this->dar('edit');
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $m = $this->pendiente('1', '15');

        $r = $this->postJson($this->url("por-revisar/{$m->id}/resolver"), [
            'fixed_asset_id' => $this->tractor->id, 'lote_id' => $this->lote->id,
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $m->id)
            ->assertJsonPath('data.estado', 'vigente')
            ->assertJsonPath('data.fixed_asset_id', $this->tractor->id)
            ->assertJsonPath('data.lote_id', $this->lote->id)
            ->assertJsonPath('data.motivo_revision', null);
        $this->sinToken($r);

        $this->postJson($this->url("por-revisar/{$m->id}/resolver"), ['fixed_asset_id' => $this->tractor->id])
            ->assertStatus(422)->assertJsonPath('errors.movimiento.0', 'Ese movimiento ya se resolvió.');
        $this->assertSame($this->tractor->id, $m->fresh()->fixed_asset_id);
    }

    public function test_resolver_con_todos_los_lotes(): void
    {
        $this->dar('edit');
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $m = $this->pendiente('1', '15');

        $this->postJson($this->url("por-revisar/{$m->id}/resolver"), ['fixed_asset_id' => $this->tractor->id, 'es_todos' => true])
            ->assertOk()->assertJsonPath('data.es_todos', true)->assertJsonPath('data.lote_id', null);
    }

    public function test_resolver_a_un_tanque_lo_convierte_en_traspaso(): void
    {
        $this->dar('edit');
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $m = $this->pendiente('1', '15');

        $this->postJson($this->url("por-revisar/{$m->id}/resolver"), ['tanque_destino_id' => $this->movil->id])
            ->assertOk()
            ->assertJsonPath('data.tipo', 'traspaso_salida')
            ->assertJsonPath('data.tanque_contraparte_id', $this->movil->id);
        $this->assertEquals(50, (float) $this->movil->fresh()->existencia_litros);

        $this->postJson($this->url("por-revisar/{$m->id}/resolver"), ['tanque_destino_id' => $this->movil->id])
            ->assertStatus(422)->assertJsonValidationErrors(['movimiento']);
    }

    public function test_resolver_valida_el_destino(): void
    {
        $this->dar('edit');
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $m = $this->pendiente('1', '15');
        [$otra, $ajeno] = $this->otraEmpresaConTanque();
        $activoAjeno = FixedAsset::where('enterprise_id', $otra->id)->first();
        $url = $this->url("por-revisar/{$m->id}/resolver");

        $this->postJson($url, [])->assertStatus(422);
        $this->postJson($url, ['fixed_asset_id' => $this->tractor->id, 'tanque_destino_id' => $this->movil->id])->assertStatus(422);
        $this->postJson($url, ['fixed_asset_id' => $this->tanqueMovil->id])->assertStatus(422)->assertJsonValidationErrors(['fixed_asset_id']);
        $this->postJson($url, ['fixed_asset_id' => $activoAjeno->id])->assertStatus(422)->assertJsonValidationErrors(['fixed_asset_id']);
        $this->postJson($url, ['fixed_asset_id' => $this->tractor->id, 'lote_id' => 999999])->assertStatus(422)->assertJsonValidationErrors(['lote_id']);
        $this->postJson($url, ['fixed_asset_id' => $this->tractor->id, 'lote_id' => $this->lote->id, 'es_todos' => true])
            ->assertStatus(422)->assertJsonValidationErrors(['es_todos']);
        $this->postJson($url, ['tanque_destino_id' => $ajeno->id])->assertStatus(422)->assertJsonValidationErrors(['tanque_destino_id']);
        $this->postJson($url, ['tanque_destino_id' => $this->taller->id])->assertStatus(422)->assertJsonValidationErrors(['tanque_destino_id']);
        $this->movil->update(['is_active' => false]);
        $this->postJson($url, ['tanque_destino_id' => $this->movil->id])->assertStatus(422)->assertJsonValidationErrors(['tanque_destino_id']);

        $m->refresh();
        $this->assertSame('por_revisar', $m->estado);
        $this->assertSame('despacho', $m->tipo);
    }

    public function test_resolver_un_movimiento_de_otra_empresa_da_404(): void
    {
        $this->dar('edit');
        [, $ajeno] = $this->otraEmpresaConTanque();
        $this->rellenar($ajeno, '2026-03-01 08:00', 1000, 25000);
        $m = $this->pendiente('1', '15', [], $ajeno);

        $this->postJson($this->url("por-revisar/{$m->id}/resolver"), ['fixed_asset_id' => $this->tractor->id])->assertNotFound();
        $this->postJson($this->url('por-revisar/999999/resolver'), ['fixed_asset_id' => $this->tractor->id])->assertNotFound();
        $this->assertSame('por_revisar', $m->fresh()->estado);
    }

    public function test_resolver_un_movimiento_manual_o_vigente_da_422(): void
    {
        $this->dar('edit');
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $manual = $this->despachar($this->taller, '2026-03-02 10:00', 10, ['fixed_asset_id' => $this->tractor->id]);

        $this->postJson($this->url("por-revisar/{$manual->id}/resolver"), ['fixed_asset_id' => $this->tractor->id])
            ->assertStatus(422)->assertJsonPath('errors.movimiento.0', 'Ese movimiento ya se resolvió.');
    }

    public function test_resolver_por_maquina_un_movimiento_que_espera_temporada_da_422_claro(): void
    {
        $this->dar('edit');
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $m = $this->despachar($this->taller, '2026-03-02 12:00', 40, [
            'fixed_asset_id' => $this->tractor->id, 'lote_id' => $this->otroLoteSinTemporada()->id,
            'origen' => CombustibleMovimiento::ORIGEN_DISPENSADOR, 'id_externo' => '5',
        ]);
        $this->assertSame('sin_temporada', $m->motivo_revision);

        $this->postJson($this->url("por-revisar/{$m->id}/resolver"), ['fixed_asset_id' => $this->tractor->id])
            ->assertStatus(422)->assertJsonValidationErrors(['movimiento']);
    }

    public function test_reintentar_temporadas(): void
    {
        $this->dar('edit');
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $otroLote = $this->otroLoteSinTemporada();
        $m = $this->despachar($this->taller, '2026-03-02 10:00', 40, ['fixed_asset_id' => $this->tractor->id, 'lote_id' => $otroLote->id]);
        $this->assertSame('por_revisar', $m->estado);

        $r = $this->postJson($this->url('por-revisar/reintentar'))->assertOk()
            ->assertExactJson(['success' => true, 'data' => ['revisados' => 1, 'resueltos' => 0]]);
        $this->sinToken($r);

        $this->sembrarLoteEnTemporada($otroLote, $this->temporada);

        $this->postJson($this->url('por-revisar/reintentar'))->assertOk()
            ->assertExactJson(['success' => true, 'data' => ['revisados' => 1, 'resueltos' => 1]]);
        $this->assertSame('vigente', $m->fresh()->estado);
    }

    public function test_reintentar_no_toca_otra_empresa(): void
    {
        $this->dar('edit');
        [$otra, $ajeno] = $this->otraEmpresaConTanque();
        $this->rellenar($ajeno, '2026-03-01 08:00', 1000, 25000);
        $m = $this->despachar($ajeno, '2026-03-02 10:00', 40, ['fixed_asset_id' => $this->tractor->id, 'lote_id' => $this->otroLoteSinTemporada()->id]);
        $this->assertSame('por_revisar', $m->estado);

        $this->postJson($this->url('por-revisar/reintentar'))->assertOk()
            ->assertExactJson(['success' => true, 'data' => ['revisados' => 0, 'resueltos' => 0]]);
    }

    // ---------------------------------------------------------------- el token

    public function test_ninguna_respuesta_deja_ver_el_token(): void
    {
        $this->dar('view', 'edit', 'sincronizar', 'configurar');
        $this->rellenar($this->taller, '2026-03-01 08:00', 1000, 25000);
        $this->fingir($this->cargaApi());
        $this->pendiente('9', '15');

        $this->sinToken($this->getJson($this->url('dispensador/estado')));
        $this->sinToken($this->postJson($this->url('dispensador/sincronizar')));
        $this->sinToken($this->getJson($this->url('dispensador/estado')));
        $this->sinToken($this->getJson($this->url('vinculos?tipo=vehiculo')));
        $this->sinToken($this->getJson($this->url('vinculos?tipo=lote')));
        $this->sinToken($this->getJson($this->url('por-revisar')));
        $this->sinToken($this->getJson($this->url('movimientos')));
        $this->sinToken($this->postJson($this->url('vinculos'), []));
        $this->sinToken($this->postJson($this->url('por-revisar/reintentar')));
    }
}
