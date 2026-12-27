<?php

namespace Tests\Feature\Combustible;

use App\Models\ActivityLog;
use App\Models\Combustible\CombustibleMaquina;
use App\Models\Combustible\CombustibleMovimiento;
use App\Models\Combustible\CombustibleTanque;
use App\Models\CosteoAgricola;
use App\Models\Enterprise;
use App\Models\FixedAsset;
use App\Models\Lote;
use App\Models\SfEmployee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesCombustibleFixtures;
use Tests\Concerns\OtorgaPermisos;
use Tests\TestCase;

class CombustibleApiTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCombustibleFixtures;
    use OtorgaPermisos;

    private const BASE = '/api/splendidfarms/operacion-agricola/maquinaria/combustible';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCombustibleFixtures();
        Sanctum::actingAs($this->usuario);
    }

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

    /** Otra empresa con su propio tanque (activo + tanque de combustible). */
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

        return [$otra, $activo, $tanque];
    }

    // ---------------------------------------------------------------- permisos

    public function test_sin_permiso_view_las_lecturas_dan_403(): void
    {
        foreach (['tanques', 'movimientos', 'catalogos/maquinas', 'catalogos/activos-tanque', 'catalogos/lotes', 'catalogos/operadores'] as $r) {
            $this->getJson($this->url($r))->assertForbidden();
        }
    }

    public function test_todas_las_rutas_van_tras_la_autenticacion_y_con_nombre_combustible(): void
    {
        $rutas = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn ($r) => str_contains($r->uri(), 'maquinaria/combustible'));

        $this->assertCount(31, $rutas);
        foreach ($rutas as $ruta) {
            $this->assertStringStartsWith('api/splendidfarms/operacion-agricola/maquinaria/combustible/', $ruta->uri());
            $this->assertStringStartsWith('combustible.', $ruta->getName());
            $this->assertContains('auth:sanctum', $ruta->gatherMiddleware(), $ruta->uri());
        }
    }

    public function test_permiso_en_otra_empresa_no_abre_splendidfarms(): void
    {
        [$otra] = $this->otraEmpresaConTanque();
        // Mismo submódulo y mismo slug de permiso, pero en la aplicación operacion-agricola de OTRA empresa.
        foreach (['view', 'create', 'edit', 'delete', 'configurar'] as $p) {
            $this->otorgarPermisoEn($this->usuario, $otra, 'operacion-agricola', 'maquinaria', 'combustible', $p);
        }
        $m = $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);

        $this->getJson($this->url('tanques'))->assertForbidden();
        $this->getJson($this->url('movimientos'))->assertForbidden();
        $this->getJson($this->url('catalogos/maquinas'))->assertForbidden();
        $this->postJson($this->url('movimientos/rellenos'), [
            'tanque_id' => $this->taller->id, 'fecha_hora' => '2026-02-02 08:00', 'litros' => 10, 'importe' => 100,
        ])->assertForbidden();
        $this->putJson($this->url("movimientos/{$m->id}"), ['motivo' => 'x', 'litros' => 5])->assertForbidden();
        $this->postJson($this->url("movimientos/{$m->id}/cancelar"), ['motivo' => 'x'])->assertForbidden();
        $this->postJson($this->url('tanques'), ['fixed_asset_id' => $this->tractor->id, 'nombre' => 'X'])->assertForbidden();
        $this->putJson($this->url("maquinas/{$this->tractor->id}"), ['va_a_lotes' => false])->assertForbidden();
    }

    public function test_un_superadmin_sin_concesion_tampoco_pasa(): void
    {
        $this->usuario->forceFill(['role' => 'superadmin'])->save();
        $this->getJson($this->url('tanques'))->assertForbidden();
    }

    public function test_mis_permisos_refleja_las_concesiones(): void
    {
        $this->getJson($this->url('mis-permisos'))->assertOk()->assertExactJson(['success' => true, 'data' => [
            'view' => false, 'create' => false, 'edit' => false, 'delete' => false,
            'sincronizar' => false, 'repartir' => false, 'configurar' => false,
        ]]);

        $this->dar('view', 'configurar');
        // Una concesión en otra empresa no cuenta.
        [$otra] = $this->otraEmpresaConTanque();
        $this->otorgarPermisoEn($this->usuario, $otra, 'operacion-agricola', 'maquinaria', 'combustible', 'delete');

        $this->getJson($this->url('mis-permisos'))->assertOk()->assertExactJson(['success' => true, 'data' => [
            'view' => true, 'create' => false, 'edit' => false, 'delete' => false,
            'sincronizar' => false, 'repartir' => false, 'configurar' => true,
        ]]);
    }

    // ---------------------------------------------------------------- tanques

    public function test_lista_de_tanques_trae_existencia_costo_y_porcentaje(): void
    {
        $this->dar('view');
        $this->rellenar($this->taller, '2026-02-01 08:00', 10000, 250000);
        $this->despachar($this->taller, '2026-02-05 09:30', 2500, ['fixed_asset_id' => $this->tractor->id]);
        [, , $ajeno] = $this->otraEmpresaConTanque();

        $r = $this->getJson($this->url('tanques'))->assertOk();
        $r->assertJsonCount(2, 'data'); // el tanque de la otra empresa no aparece
        $this->assertNotContains($ajeno->id, array_column($r->json('data'), 'id'));

        $fila = collect($r->json('data'))->firstWhere('id', $this->taller->id);
        $this->assertSame('Tanque del taller', $fila['nombre']);
        $this->assertSame($this->tanqueTaller->id, $fila['fixed_asset_id']);
        $this->assertSame('SF-AF-900001', $fila['codigo_activo']);
        $this->assertSame('diesel', $fila['tipo_combustible']);
        $this->assertEquals(20000, $fila['capacidad_litros']);
        $this->assertSame('Los Mochis', $fila['locacion']);
        $this->assertTrue($fila['tiene_dispensador']);
        $this->assertEquals(7500, $fila['existencia_litros']);
        $this->assertEquals(25, $fila['costo_promedio']);
        $this->assertEquals(187500, $fila['valor_total']);
        $this->assertEquals(37.5, $fila['porcentaje_llenado']);
        $this->assertStringStartsWith('2026-02-05', $fila['ultimo_movimiento_at']);
        $this->assertTrue($fila['is_active']);

        $vacio = collect($r->json('data'))->firstWhere('id', $this->movil->id);
        $this->assertNull($vacio['ultimo_movimiento_at']);
        $this->assertEquals(0, $vacio['porcentaje_llenado']);
    }

    public function test_configurar_tanque_exige_configurar(): void
    {
        $this->dar('view', 'create', 'edit');
        $cuerpo = ['fixed_asset_id' => $this->tractor->id, 'nombre' => 'Tanque nuevo', 'tipo_combustible' => 'diesel'];

        $this->postJson($this->url('tanques'), $cuerpo)->assertForbidden();
        $this->putJson($this->url("tanques/{$this->taller->id}"), ['nombre' => 'Otro nombre'])->assertForbidden();
        $this->assertSame('Tanque del taller', $this->taller->fresh()->nombre);

        $this->dar('configurar');
        $this->putJson($this->url("tanques/{$this->taller->id}"), ['nombre' => 'Taller grande', 'capacidad_litros' => 30000])
            ->assertOk()->assertJsonPath('data.nombre', 'Taller grande');
        $this->assertEquals(30000, $this->taller->fresh()->capacidad_litros);
    }

    public function test_alta_de_tanque_valida_y_avisa_si_no_es_de_la_subcategoria(): void
    {
        $this->dar('view', 'configurar');
        $nuevoActivo = $this->crearActivoCombustible('SF-AF-900010', 'Tanque nuevo', $this->subcategoriaTanque);

        // Activo de tanque: sin aviso.
        $this->postJson($this->url('tanques'), [
            'fixed_asset_id' => $nuevoActivo->id, 'nombre' => 'Tanque nuevo', 'tipo_combustible' => 'gasolina',
            'capacidad_litros' => 2000, 'locacion' => 'Guasave', 'tiene_dispensador' => true,
        ])->assertCreated()
            ->assertJsonPath('data.nombre', 'Tanque nuevo')
            ->assertJsonPath('data.tipo_combustible', 'gasolina')
            ->assertJsonPath('data.codigo_activo', 'SF-AF-900010')
            ->assertJsonPath('advertencias', []);
        $this->assertDatabaseHas('combustible_tanques', [
            'fixed_asset_id' => $nuevoActivo->id, 'enterprise_id' => $this->empresa->id, 'tiene_dispensador' => 1,
        ]);

        // Activo que no es de la subcategoría de tanques: se guarda, con aviso.
        $r = $this->postJson($this->url('tanques'), ['fixed_asset_id' => $this->tractor->id, 'nombre' => 'Tractor tanque'])
            ->assertCreated();
        $this->assertStringContainsString('no está en la subcategoría', $r->json('advertencias.0'));
        $this->assertStringContainsString(config('combustible.subcategoria_tanque'), $r->json('advertencias.0'));
        $this->assertSame('diesel', $r->json('data.tipo_combustible'));
    }

    public function test_alta_de_tanque_rechaza_activo_ajeno_repetido_y_datos_malos(): void
    {
        $this->dar('view', 'configurar');
        [, $activoAjeno] = $this->otraEmpresaConTanque();

        $this->postJson($this->url('tanques'), ['fixed_asset_id' => $activoAjeno->id, 'nombre' => 'X'])
            ->assertStatus(422)->assertJsonValidationErrors('fixed_asset_id');
        $this->postJson($this->url('tanques'), ['fixed_asset_id' => $this->tanqueTaller->id, 'nombre' => 'Repetido'])
            ->assertStatus(422)->assertJsonValidationErrors('fixed_asset_id');
        $this->postJson($this->url('tanques'), ['fixed_asset_id' => $this->tractor->id, 'nombre' => ''])
            ->assertStatus(422)->assertJsonValidationErrors('nombre');
        $this->postJson($this->url('tanques'), ['fixed_asset_id' => $this->tractor->id, 'nombre' => 'X', 'tipo_combustible' => 'agua'])
            ->assertStatus(422)->assertJsonValidationErrors('tipo_combustible');
        $this->postJson($this->url('tanques'), ['fixed_asset_id' => $this->tractor->id, 'nombre' => 'X', 'capacidad_litros' => -5])
            ->assertStatus(422)->assertJsonValidationErrors('capacidad_litros');
    }

    public function test_editar_tanque_no_toca_existencia_ni_acepta_tanques_de_otra_empresa(): void
    {
        $this->dar('view', 'configurar');
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        [, , $ajeno] = $this->otraEmpresaConTanque();

        $this->putJson($this->url("tanques/{$this->taller->id}"), [
            'nombre' => 'Taller', 'is_active' => false, 'existencia_litros' => 99999, 'costo_promedio' => 1,
        ])->assertOk()->assertJsonPath('data.is_active', false);

        $t = $this->taller->fresh();
        $this->assertFalse($t->is_active);
        $this->assertEquals(1000, $t->existencia_litros);
        $this->assertEquals(25, $t->costo_promedio);

        $this->putJson($this->url("tanques/{$ajeno->id}"), ['nombre' => 'Robado'])->assertNotFound();
        $this->assertSame('Tanque ajeno', $ajeno->fresh()->nombre);
    }

    // ---------------------------------------------------------------- relleno / despacho / traspaso

    public function test_registrar_despacho_valida_y_responde_con_costo(): void
    {
        $this->dar('view', 'create');
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);

        $r = $this->postJson($this->url('movimientos/despachos'), [
            'tanque_id' => $this->taller->id, 'fecha_hora' => '2026-02-02 07:30', 'litros' => 40,
            'fixed_asset_id' => $this->tractor->id, 'lote_id' => $this->lote->id,
            'actividad' => 'Rastreo', 'km_horas' => 1234.5, 'operador_nombre' => 'Juan Pérez',
        ]);

        $r->assertCreated()
            ->assertJsonPath('data.tipo', 'despacho')
            ->assertJsonPath('data.costo_unitario', 25)
            ->assertJsonPath('data.importe', 1000)
            ->assertJsonPath('data.existencia_despues', 960)
            ->assertJsonPath('data.tanque_nombre', 'Tanque del taller')
            ->assertJsonPath('data.maquina_nombre', 'Tractor John Deere')
            ->assertJsonPath('data.lote_nombre', 'Lote 1')
            ->assertJsonPath('data.temporada_nombre', 'Elote Mochis')
            ->assertJsonPath('data.operador', 'Juan Pérez')
            ->assertJsonPath('data.estado', 'vigente')
            ->assertJsonPath('data.origen', 'manual')
            ->assertJsonPath('advertencias', []);

        $this->assertEquals(960, $this->taller->fresh()->existencia_litros);
        // El costeo lo rehace LibroTanque; el controlador no lo duplica.
        $this->assertSame(1, CosteoAgricola::where('tipo_fuente', 'combustible')->count());
        $this->assertSame($this->usuario->id, (int) CombustibleMovimiento::find($r->json('data.id'))->created_by);
    }

    public function test_despacho_valida_campos_de_entrada(): void
    {
        $this->dar('view', 'create');
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        $ok = [
            'tanque_id' => $this->taller->id, 'fecha_hora' => '2026-02-02 07:30', 'litros' => 40,
            'fixed_asset_id' => $this->tractor->id,
        ];
        $url = $this->url('movimientos/despachos');

        $sinMaquina = $ok;
        unset($sinMaquina['fixed_asset_id']);
        $this->postJson($url, $sinMaquina)->assertStatus(422)->assertJsonValidationErrors('fixed_asset_id');
        $this->postJson($url, array_merge($ok, ['litros' => 0]))->assertStatus(422)->assertJsonValidationErrors('litros');
        $this->postJson($url, array_merge($ok, ['litros' => -3]))->assertStatus(422)->assertJsonValidationErrors('litros');
        $this->postJson($url, array_merge($ok, ['fecha_hora' => now()->addDays(3)->toDateTimeString()]))
            ->assertStatus(422)->assertJsonValidationErrors('fecha_hora');
        $this->postJson($url, array_merge($ok, ['lote_id' => $this->lote->id, 'es_todos' => true]))
            ->assertStatus(422)->assertJsonValidationErrors('es_todos');
        $this->postJson($url, array_merge($ok, ['lote_id' => 999999]))->assertStatus(422)->assertJsonValidationErrors('lote_id');
        $this->postJson($url, array_merge($ok, ['tanque_id' => 999999]))->assertStatus(422)->assertJsonValidationErrors('tanque_id');

        // Referencias de otra empresa: tanque, máquina y operador.
        [$otra, $activoAjeno, $tanqueAjeno] = $this->otraEmpresaConTanque();
        $this->postJson($url, array_merge($ok, ['tanque_id' => $tanqueAjeno->id]))->assertStatus(422)->assertJsonValidationErrors('tanque_id');
        $this->postJson($url, array_merge($ok, ['fixed_asset_id' => $activoAjeno->id]))->assertStatus(422)->assertJsonValidationErrors('fixed_asset_id');
        $empleadoAjeno = SfEmployee::create([
            'enterprise_id' => $otra->id, 'code' => 'E-OT-1', 'first_name' => 'Ajeno', 'last_name' => 'Otro', 'status' => 'active', 'hire_date' => '2020-01-01',
        ]);
        $this->postJson($url, array_merge($ok, ['operador_employee_id' => $empleadoAjeno->id]))
            ->assertStatus(422)->assertJsonValidationErrors('operador_employee_id');

        $this->assertSame(0, CombustibleMovimiento::where('tipo', 'despacho')->count());
    }

    public function test_despacho_con_operador_de_nomina_y_todos_los_lotes(): void
    {
        $this->dar('view', 'create');
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        $emp = SfEmployee::create([
            'enterprise_id' => $this->empresa->id, 'code' => 'E-1', 'first_name' => 'María', 'last_name' => 'López', 'status' => 'active', 'hire_date' => '2020-01-01',
        ]);

        $this->postJson($this->url('movimientos/despachos'), [
            'tanque_id' => $this->taller->id, 'fecha_hora' => '2026-02-02 07:30', 'litros' => 10,
            'fixed_asset_id' => $this->tractor->id, 'es_todos' => true, 'operador_employee_id' => $emp->id,
        ])->assertCreated()
            ->assertJsonPath('data.es_todos', true)
            ->assertJsonPath('data.lote_id', null)
            ->assertJsonPath('data.operador_employee_id', $emp->id)
            ->assertJsonPath('data.operador', 'María López');
    }

    public function test_despacho_sin_existencia_responde_422_con_mensaje(): void
    {
        $this->taller->update(['tiene_dispensador' => false]);
        $this->dar('view', 'create');

        $r = $this->postJson($this->url('movimientos/despachos'), [
            'tanque_id' => $this->taller->id, 'fecha_hora' => '2026-02-02 07:30', 'litros' => 40,
            'fixed_asset_id' => $this->tractor->id,
        ])->assertStatus(422)->assertJsonValidationErrors('litros');

        $this->assertStringContainsString('Existencia insuficiente en Tanque del taller', $r->json('errors.litros.0'));
        $this->assertSame(0, CombustibleMovimiento::count());
        $this->assertEquals(0, $this->taller->fresh()->existencia_litros);
    }

    public function test_relleno_se_registra_con_costo_y_exige_create(): void
    {
        $this->dar('view');
        $cuerpo = [
            'tanque_id' => $this->taller->id, 'fecha_hora' => '2026-02-01 08:00', 'litros' => 1000, 'importe' => 25000,
            'factura_folio' => 'F-123', 'proveedor' => 'Gasolinera del Valle', 'observaciones' => 'Pipa completa',
        ];
        $this->postJson($this->url('movimientos/rellenos'), $cuerpo)->assertForbidden();
        $this->assertSame(0, CombustibleMovimiento::count());

        $this->dar('create');
        $this->postJson($this->url('movimientos/rellenos'), $cuerpo)->assertCreated()
            ->assertJsonPath('data.tipo', 'relleno')
            ->assertJsonPath('data.costo_unitario', 25)
            ->assertJsonPath('data.importe', 25000)
            ->assertJsonPath('data.factura_folio', 'F-123')
            ->assertJsonPath('data.proveedor', 'Gasolinera del Valle')
            ->assertJsonPath('data.existencia_despues', 1000)
            ->assertJsonPath('advertencias', []);

        $this->postJson($this->url('movimientos/rellenos'), array_merge($cuerpo, ['importe' => -1]))
            ->assertStatus(422)->assertJsonValidationErrors('importe');
        $sinImporte = $cuerpo;
        unset($sinImporte['importe']);
        $this->postJson($this->url('movimientos/rellenos'), $sinImporte)->assertStatus(422)->assertJsonValidationErrors('importe');
    }

    public function test_relleno_en_tanque_inactivo_o_ajeno_se_rechaza(): void
    {
        $this->dar('view', 'create');
        [, , $ajeno] = $this->otraEmpresaConTanque();
        $cuerpo = ['fecha_hora' => '2026-02-01 08:00', 'litros' => 10, 'importe' => 100];

        $this->postJson($this->url('movimientos/rellenos'), $cuerpo + ['tanque_id' => $ajeno->id])
            ->assertStatus(422)->assertJsonValidationErrors('tanque_id');

        $this->movil->update(['is_active' => false]);
        $this->postJson($this->url('movimientos/rellenos'), $cuerpo + ['tanque_id' => $this->movil->id])
            ->assertStatus(422)->assertJsonValidationErrors('tanque_id');
        $this->assertSame(0, CombustibleMovimiento::count());
    }

    public function test_relleno_que_rebasa_la_capacidad_se_guarda_con_advertencia(): void
    {
        $this->dar('view', 'create');
        $this->taller->update(['capacidad_litros' => 1000]);

        $r = $this->postJson($this->url('movimientos/rellenos'), [
            'tanque_id' => $this->taller->id, 'fecha_hora' => '2026-02-01 08:00', 'litros' => 1200, 'importe' => 30000,
        ])->assertCreated();

        $this->assertCount(1, $r->json('advertencias'));
        $this->assertSame(
            'El tanque Tanque del taller quedaría en 1,200 L, arriba de su capacidad de 1,000 L.',
            $r->json('advertencias.0')
        );
        $this->assertStringContainsString('arriba de su capacidad de 1,000', $r->json('advertencias.0'));
        $this->assertEquals(1200, $this->taller->fresh()->existencia_litros);
    }

    public function test_sin_capacidad_no_hay_advertencia(): void
    {
        $this->dar('view', 'create');
        $this->taller->update(['capacidad_litros' => null]);

        $this->postJson($this->url('movimientos/rellenos'), [
            'tanque_id' => $this->taller->id, 'fecha_hora' => '2026-02-01 08:00', 'litros' => 99999, 'importe' => 1,
        ])->assertCreated()->assertJsonPath('advertencias', []);
    }

    public function test_relleno_atrasado_avisa_si_un_movimiento_posterior_rebasa_la_capacidad(): void
    {
        $this->dar('view', 'create');
        $this->taller->update(['capacidad_litros' => 1500]);
        $this->rellenar($this->taller, '2026-02-10 08:00', 1000, 25000);
        $this->rellenar($this->taller, '2026-02-12 08:00', 400, 10000); // 1,400: aún dentro

        // Relleno atrasado de 300: el del 12 pasa a 1,700 y el del 10 a 1,300.
        $r = $this->postJson($this->url('movimientos/rellenos'), [
            'tanque_id' => $this->taller->id, 'fecha_hora' => '2026-02-05 08:00', 'litros' => 300, 'importe' => 7500,
        ])->assertCreated();

        $this->assertCount(1, $r->json('advertencias'));
        $this->assertStringContainsString('quedaría en 1,700 L, arriba de su capacidad de 1,500 L', $r->json('advertencias.0'));
    }

    public function test_traspaso_responde_con_salida_y_entrada_y_avisa_por_el_destino(): void
    {
        $this->dar('view', 'create');
        $this->rellenar($this->taller, '2026-02-01 08:00', 10000, 250000);
        // El móvil tiene 5,000 L de capacidad.

        $r = $this->postJson($this->url('movimientos/traspasos'), [
            'tanque_origen_id' => $this->taller->id, 'tanque_destino_id' => $this->movil->id,
            'fecha_hora' => '2026-02-02 08:00', 'litros' => 6000, 'observaciones' => 'Carga del móvil',
        ])->assertCreated()
            ->assertJsonPath('data.salida.tipo', 'traspaso_salida')
            ->assertJsonPath('data.salida.tanque_nombre', 'Tanque del taller')
            ->assertJsonPath('data.salida.tanque_contraparte_nombre', 'Tanque móvil')
            ->assertJsonPath('data.salida.costo_unitario', 25)
            ->assertJsonPath('data.entrada.tipo', 'traspaso_entrada')
            ->assertJsonPath('data.entrada.tanque_nombre', 'Tanque móvil')
            ->assertJsonPath('data.entrada.existencia_despues', 6000);

        $this->assertCount(1, $r->json('advertencias'));
        $this->assertSame(
            'El tanque Tanque móvil quedaría en 6,000 L, arriba de su capacidad de 5,000 L.',
            $r->json('advertencias.0')
        );
        $this->assertEquals(4000, $this->taller->fresh()->existencia_litros);
        $this->assertEquals(6000, $this->movil->fresh()->existencia_litros);
    }

    public function test_traspaso_valida_tanques(): void
    {
        $this->taller->update(['tiene_dispensador' => false]);
        $this->dar('view', 'create');
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        [, , $ajeno] = $this->otraEmpresaConTanque();
        $base = ['fecha_hora' => '2026-02-02 08:00', 'litros' => 10];
        $url = $this->url('movimientos/traspasos');

        $this->postJson($url, $base + ['tanque_origen_id' => $this->taller->id, 'tanque_destino_id' => $this->taller->id])
            ->assertStatus(422)->assertJsonValidationErrors('tanque_destino_id');
        $this->postJson($url, $base + ['tanque_origen_id' => $this->taller->id, 'tanque_destino_id' => $ajeno->id])
            ->assertStatus(422)->assertJsonValidationErrors('tanque_destino_id');
        $this->postJson($url, $base + ['tanque_origen_id' => $ajeno->id, 'tanque_destino_id' => $this->movil->id])
            ->assertStatus(422)->assertJsonValidationErrors('tanque_origen_id');
        $this->postJson($url, ['tanque_origen_id' => $this->taller->id, 'tanque_destino_id' => $this->movil->id, 'fecha_hora' => '2026-02-02 08:00', 'litros' => 5000])
            ->assertStatus(422)->assertJsonValidationErrors('litros');
        $this->assertSame(1, CombustibleMovimiento::count());
    }

    // ---------------------------------------------------------------- editar / cancelar

    public function test_editar_exige_permiso_edit_y_motivo(): void
    {
        $this->dar('view');
        $m = $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        $url = $this->url("movimientos/{$m->id}");

        $this->putJson($url, ['motivo' => 'Captura mal', 'litros' => 900])->assertForbidden();
        $this->dar('edit');
        $this->putJson($url, ['litros' => 900])->assertStatus(422)->assertJsonValidationErrors('motivo');
        $this->putJson($url, ['motivo' => '   ', 'litros' => 900])->assertStatus(422)->assertJsonValidationErrors('motivo');
        $this->assertEquals(1000, $m->fresh()->litros);

        $this->putJson($url, ['motivo' => 'Captura mal', 'litros' => 900, 'importe' => 22500])
            ->assertOk()
            ->assertJsonPath('data.litros', 900)
            ->assertJsonPath('data.importe', 22500)
            ->assertJsonPath('data.costo_unitario', 25)
            ->assertJsonPath('advertencias', []);
        $this->assertEquals(900, $this->taller->fresh()->existencia_litros);
        $this->assertTrue(ActivityLog::where('model', 'CombustibleMovimiento')->where('model_id', $m->id)->where('action', 'update')->where('user_id', $this->usuario->id)->exists());
    }

    public function test_editar_rechaza_campos_que_no_van_con_el_tipo_y_cambios_vacios(): void
    {
        $this->dar('view', 'edit');
        $m = $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        $url = $this->url("movimientos/{$m->id}");

        // Un relleno no tiene máquina.
        $this->putJson($url, ['motivo' => 'x', 'fixed_asset_id' => $this->tractor->id])
            ->assertStatus(422)->assertJsonValidationErrors('fixed_asset_id');
        // Sin ningún campo a cambiar.
        $this->putJson($url, ['motivo' => 'x'])->assertStatus(422)->assertJsonValidationErrors('cambios');
        // El tanque y el tipo no se editan.
        $this->putJson($url, ['motivo' => 'x', 'tanque_id' => $this->movil->id, 'tipo' => 'despacho', 'litros' => 900])->assertOk();
        $fresh = $m->fresh();
        $this->assertSame($this->taller->id, $fresh->tanque_id);
        $this->assertSame('relleno', $fresh->tipo);
    }

    public function test_editar_sin_cambios_reales_no_falla_ni_reescribe(): void
    {
        $this->dar('view', 'edit');
        $m = $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        $antes = ActivityLog::count();

        $this->putJson($this->url("movimientos/{$m->id}"), ['motivo' => 'Igual', 'litros' => 1000, 'importe' => 25000])
            ->assertOk()->assertJsonPath('data.id', $m->id)->assertJsonPath('data.litros', 1000);
        $this->assertSame($antes, ActivityLog::count());
    }

    public function test_editar_un_despacho_cambia_maquina_y_lote_y_valida(): void
    {
        $this->dar('view', 'edit');
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        $d = $this->despachar($this->taller, '2026-02-02 08:00', 40, ['fixed_asset_id' => $this->tractor->id, 'lote_id' => $this->lote->id]);
        $url = $this->url("movimientos/{$d->id}");

        $this->putJson($url, ['motivo' => 'x', 'es_todos' => true, 'lote_id' => $this->lote->id])
            ->assertStatus(422)->assertJsonValidationErrors('es_todos');
        $this->putJson($url, ['motivo' => 'x', 'fixed_asset_id' => null])->assertStatus(422)->assertJsonValidationErrors('fixed_asset_id');

        // Pasar a «Todos los lotes» quita el lote y borra el costeo.
        $this->putJson($url, ['motivo' => 'Era para todos', 'es_todos' => true])
            ->assertOk()->assertJsonPath('data.es_todos', true)->assertJsonPath('data.lote_id', null);
        $this->assertSame(0, CosteoAgricola::where('tipo_fuente', 'combustible')->count());

        // Y de regreso a un lote concreto.
        $this->putJson($url, ['motivo' => 'Corrección', 'lote_id' => $this->lote->id])
            ->assertOk()->assertJsonPath('data.es_todos', false)->assertJsonPath('data.lote_id', $this->lote->id);
        $this->assertSame(1, CosteoAgricola::where('tipo_fuente', 'combustible')->count());
    }

    public function test_editar_litros_que_dejan_negativo_da_422_y_no_cambia_nada(): void
    {
        $this->taller->update(['tiene_dispensador' => false]);
        $this->dar('view', 'edit');
        $rell = $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        $this->despachar($this->taller, '2026-02-02 08:00', 800, ['fixed_asset_id' => $this->tractor->id]);

        $this->putJson($this->url("movimientos/{$rell->id}"), ['motivo' => 'x', 'litros' => 500, 'importe' => 12500])
            ->assertStatus(422)->assertJsonValidationErrors('litros');
        $this->assertEquals(1000, $rell->fresh()->litros);
        $this->assertEquals(200, $this->taller->fresh()->existencia_litros);
    }

    public function test_editar_un_traspaso_avisa_por_el_destino(): void
    {
        $this->dar('view', 'create', 'edit');
        $this->rellenar($this->taller, '2026-02-01 08:00', 10000, 250000);
        $r = $this->postJson($this->url('movimientos/traspasos'), [
            'tanque_origen_id' => $this->taller->id, 'tanque_destino_id' => $this->movil->id,
            'fecha_hora' => '2026-02-02 08:00', 'litros' => 3000,
        ])->assertCreated()->assertJsonPath('advertencias', []);
        $salidaId = $r->json('data.salida.id');

        $e = $this->putJson($this->url("movimientos/$salidaId"), ['motivo' => 'Eran más litros', 'litros' => 5500])
            ->assertOk()
            ->assertJsonPath('data.litros', 5500)
            ->assertJsonPath('data.tipo', 'traspaso_salida');
        $this->assertCount(1, $e->json('advertencias'));
        $this->assertStringContainsString('El tanque Tanque móvil quedaría en 5,500 L, arriba de su capacidad de 5,000 L', $e->json('advertencias.0'));
        $this->assertEquals(5500, $this->movil->fresh()->existencia_litros);
        $this->assertEquals(4500, $this->taller->fresh()->existencia_litros);

        // Editarlo desde el lado de la entrada también avisa, y corregirlo quita el aviso.
        $entradaId = CombustibleMovimiento::find($salidaId)->traspaso_par_id;
        $this->putJson($this->url("movimientos/$entradaId"), ['motivo' => 'Bajar', 'litros' => 1000])
            ->assertOk()->assertJsonPath('advertencias', []);
    }

    public function test_cancelar_exige_permiso_delete_y_motivo(): void
    {
        $this->dar('view', 'edit');
        $m = $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        $url = $this->url("movimientos/{$m->id}/cancelar");

        $this->postJson($url, ['motivo' => 'Duplicado'])->assertForbidden();
        $this->dar('delete');
        $this->postJson($url, [])->assertStatus(422)->assertJsonValidationErrors('motivo');
        $this->postJson($url, ['motivo' => ''])->assertStatus(422)->assertJsonValidationErrors('motivo');
        $this->assertSame('vigente', $m->fresh()->estado);

        $this->postJson($url, ['motivo' => 'Duplicado'])->assertOk()
            ->assertJsonPath('data.estado', 'cancelado')
            ->assertJsonPath('data.cancelado_motivo', 'Duplicado');
        $this->assertEquals(0, $this->taller->fresh()->existencia_litros);

        // Ya cancelado: 422 de LibroTanque.
        $this->postJson($url, ['motivo' => 'Otra vez'])->assertStatus(422)->assertJsonValidationErrors('movimiento');
    }

    public function test_cancelar_un_relleno_que_ya_se_gasto_da_422_y_no_cambia_nada(): void
    {
        $this->taller->update(['tiene_dispensador' => false]);
        $this->dar('view', 'delete');
        $rell = $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        $this->despachar($this->taller, '2026-02-02 08:00', 600, ['fixed_asset_id' => $this->tractor->id]);

        $this->postJson($this->url("movimientos/{$rell->id}/cancelar"), ['motivo' => 'Error'])
            ->assertStatus(422)->assertJsonValidationErrors('litros');
        $this->assertSame('vigente', $rell->fresh()->estado);
        $this->assertEquals(400, $this->taller->fresh()->existencia_litros);
    }

    public function test_cancelar_un_despacho_borra_su_costeo(): void
    {
        $this->dar('view', 'delete');
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        $d = $this->despachar($this->taller, '2026-02-02 08:00', 40, ['fixed_asset_id' => $this->tractor->id, 'lote_id' => $this->lote->id]);
        $this->assertSame(1, CosteoAgricola::where('tipo_fuente', 'combustible')->count());

        $this->postJson($this->url("movimientos/{$d->id}/cancelar"), ['motivo' => 'Se capturó dos veces'])->assertOk();
        $this->assertSame(0, CosteoAgricola::where('tipo_fuente', 'combustible')->count());
        $this->assertEquals(1000, $this->taller->fresh()->existencia_litros);
    }

    public function test_cancelar_avisa_si_devolver_litros_rebasa_la_capacidad(): void
    {
        $this->dar('view', 'delete');
        $this->taller->update(['capacidad_litros' => 1000]);
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        $d = $this->despachar($this->taller, '2026-02-02 08:00', 300, ['fixed_asset_id' => $this->tractor->id]);
        $this->rellenar($this->taller, '2026-02-03 08:00', 300, 7500); // vuelve a 1,000

        // Cancelar el despacho: el relleno del 3 queda en 1,300.
        $r = $this->postJson($this->url("movimientos/{$d->id}/cancelar"), ['motivo' => 'No salió'])->assertOk();
        $this->assertStringContainsString('quedaría en 1,300 L, arriba de su capacidad de 1,000 L', $r->json('advertencias.0'));
    }

    public function test_movimientos_de_otra_empresa_dan_404(): void
    {
        $this->dar('view', 'create', 'edit', 'delete', 'configurar');
        [$otra, , $tanqueAjeno] = $this->otraEmpresaConTanque();
        $ajeno = CombustibleMovimiento::create([
            'enterprise_id' => $otra->id, 'tanque_id' => $tanqueAjeno->id, 'tipo' => 'relleno',
            'fecha_hora' => '2026-02-01 08:00', 'litros' => 100, 'costo_unitario' => 20, 'importe' => 2000,
            'existencia_despues' => 100, 'valor_despues' => 2000, 'costo_promedio_despues' => 20,
            'origen' => 'manual', 'estado' => 'vigente',
        ]);

        $this->putJson($this->url("movimientos/{$ajeno->id}"), ['motivo' => 'x', 'litros' => 1])->assertNotFound();
        $this->postJson($this->url("movimientos/{$ajeno->id}/cancelar"), ['motivo' => 'x'])->assertNotFound();
        $this->assertSame('vigente', $ajeno->fresh()->estado);

        // Y el listado no lo muestra ni filtrando por su tanque.
        $this->getJson($this->url('movimientos'))->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($this->url("movimientos?tanque_id={$tanqueAjeno->id}"))->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_despacho_a_un_tanque_configurado_da_422_al_crear_y_al_editar(): void
    {
        $this->dar('view', 'create', 'edit');
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        $url = $this->url('movimientos/despachos');
        $cuerpo = ['tanque_id' => $this->taller->id, 'fecha_hora' => '2026-02-02 07:30', 'litros' => 40];

        $r = $this->postJson($url, $cuerpo + ['fixed_asset_id' => $this->tanqueMovil->id])
            ->assertStatus(422)->assertJsonValidationErrors('fixed_asset_id');
        $this->assertSame('Para llenar otro tanque usa un traspaso', $r->json('errors.fixed_asset_id.0'));
        // También el tanque de origen como destino del despacho.
        $this->postJson($url, $cuerpo + ['fixed_asset_id' => $this->tanqueTaller->id])->assertStatus(422)->assertJsonValidationErrors('fixed_asset_id');
        $this->assertSame(1, CombustibleMovimiento::count());
        $this->assertEquals(1000, $this->taller->fresh()->existencia_litros);

        // Editar un despacho a una máquina real hacia un tanque configurado.
        $d = $this->despachar($this->taller, '2026-02-03 08:00', 40, ['fixed_asset_id' => $this->tractor->id]);
        $e = $this->putJson($this->url("movimientos/{$d->id}"), ['motivo' => 'Corrección', 'fixed_asset_id' => $this->tanqueMovil->id])
            ->assertStatus(422)->assertJsonValidationErrors('fixed_asset_id');
        $this->assertSame('Para llenar otro tanque usa un traspaso', $e->json('errors.fixed_asset_id.0'));
        $this->assertSame($this->tractor->id, $d->fresh()->fixed_asset_id);

        // Un activo de tanque que NO está configurado como tanque sigue siendo un activo cualquiera de la empresa.
        $libre = $this->crearActivoCombustible('SF-AF-900050', 'Tanque libre', $this->subcategoriaTanque);
        $this->postJson($url, $cuerpo + ['fixed_asset_id' => $libre->id])->assertCreated();
    }

    public function test_hasta_no_puede_ser_anterior_a_desde(): void
    {
        $this->dar('view');
        $this->getJson($this->url('movimientos?desde=2026-02-10&hasta=2026-02-09'))
            ->assertStatus(422)->assertJsonValidationErrors('hasta');
        $this->getJson($this->url('movimientos?desde=2026-02-10&hasta=2026-02-10'))->assertOk();
        $this->getJson($this->url('movimientos?hasta=2026-02-09'))->assertOk();
    }

    // ---------------------------------------------------------------- listado de movimientos

    public function test_movimientos_filtra_por_tanque_estado_y_fechas(): void
    {
        $this->dar('view');
        $this->rellenar($this->taller, '2026-02-01 08:00', 5000, 125000);
        $this->rellenar($this->movil, '2026-02-02 08:00', 1000, 26000);
        $d1 = $this->despachar($this->taller, '2026-02-10 08:00', 50, ['fixed_asset_id' => $this->tractor->id, 'lote_id' => $this->lote->id]);
        $d2 = $this->despachar($this->taller, '2026-02-20 08:00', 70, ['fixed_asset_id' => $this->tractor->id, 'es_todos' => true]);
        app(\App\Services\Combustible\LibroTanque::class)->cancelar($d2, 'Duplicado', $this->usuario->id);

        $ids = fn ($r) => array_column($r->json('data'), 'id');

        $todos = $this->getJson($this->url('movimientos'))->assertOk();
        $this->assertCount(4, $todos->json('data'));
        // Más reciente primero.
        $this->assertSame($d2->id, $todos->json('data.0.id'));

        $porTanque = $this->getJson($this->url("movimientos?tanque_id={$this->movil->id}"))->assertOk();
        $this->assertCount(1, $porTanque->json('data'));
        $this->assertSame('Tanque móvil', $porTanque->json('data.0.tanque_nombre'));

        $this->assertSame([$d2->id], $ids($this->getJson($this->url('movimientos?estado=cancelado'))));
        $vigentes = $this->getJson($this->url('movimientos?estado=vigente'));
        $this->assertCount(3, $vigentes->json('data'));

        $this->assertCount(2, $this->getJson($this->url('movimientos?tipo=despacho'))->json('data'));
        $this->assertCount(2, $this->getJson($this->url('movimientos?tipo=relleno'))->json('data'));
        $this->assertCount(4, $this->getJson($this->url('movimientos?origen=manual'))->json('data'));
        $this->assertCount(0, $this->getJson($this->url('movimientos?origen=dispensador'))->json('data'));

        // Fechas inclusivas: «hasta» llega al final de ese día.
        $this->assertSame([$d1->id], $ids($this->getJson($this->url('movimientos?desde=2026-02-10&hasta=2026-02-10'))));
        $this->assertCount(3, $this->getJson($this->url('movimientos?desde=2026-02-02'))->json('data'));
        $this->assertCount(2, $this->getJson($this->url('movimientos?hasta=2026-02-05'))->json('data'));

        $this->assertSame([$d1->id], $ids($this->getJson($this->url("movimientos?lote_id={$this->lote->id}"))));
        $this->assertCount(2, $this->getJson($this->url("movimientos?fixed_asset_id={$this->tractor->id}"))->json('data'));

        $fila = collect($todos->json('data'))->firstWhere('id', $d1->id);
        $this->assertSame('Lote 1', $fila['lote_nombre']);
        $this->assertSame('Elote Mochis', $fila['temporada_nombre']);
        $this->assertSame('Tractor John Deere', $fila['maquina_nombre']);
        $this->assertSame('SF-AF-900003', $fila['maquina_codigo']);

        $this->getJson($this->url('movimientos?tipo=cualquiera'))->assertStatus(422)->assertJsonValidationErrors('tipo');
        $this->getJson($this->url('movimientos?desde=no-es-fecha'))->assertStatus(422)->assertJsonValidationErrors('desde');
    }

    public function test_movimientos_busca_por_folio_operador_y_observaciones_y_pagina(): void
    {
        $this->dar('view', 'create');
        $this->postJson($this->url('movimientos/rellenos'), [
            'tanque_id' => $this->taller->id, 'fecha_hora' => '2026-02-01 08:00', 'litros' => 5000, 'importe' => 125000,
            'factura_folio' => 'FAC-777', 'observaciones' => 'Pipa de la mañana',
        ])->assertCreated();
        $this->postJson($this->url('movimientos/despachos'), [
            'tanque_id' => $this->taller->id, 'fecha_hora' => '2026-02-02 08:00', 'litros' => 10,
            'fixed_asset_id' => $this->tractor->id, 'operador_nombre' => 'Rigoberto Soto',
        ])->assertCreated();
        $emp = SfEmployee::create([
            'enterprise_id' => $this->empresa->id, 'code' => 'E-9', 'first_name' => 'Cuauhtémoc', 'last_name' => 'Ibarra', 'status' => 'active', 'hire_date' => '2020-01-01',
        ]);
        $this->postJson($this->url('movimientos/despachos'), [
            'tanque_id' => $this->taller->id, 'fecha_hora' => '2026-02-03 08:00', 'litros' => 10,
            'fixed_asset_id' => $this->tractor->id, 'operador_employee_id' => $emp->id,
        ])->assertCreated();

        $this->assertCount(1, $this->getJson($this->url('movimientos?q=FAC-777'))->json('data'));
        $this->assertCount(1, $this->getJson($this->url('movimientos?q=Rigoberto'))->json('data'));
        $this->assertCount(1, $this->getJson($this->url('movimientos?q=mañana'))->json('data'));
        $this->assertCount(1, $this->getJson($this->url('movimientos?q=Ibarra'))->json('data'));
        $this->assertCount(0, $this->getJson($this->url('movimientos?q=zzz'))->json('data'));
        // Los comodines de LIKE no se interpretan.
        $this->assertCount(0, $this->getJson($this->url('movimientos?q=' . urlencode('%')))->json('data'));

        $p = $this->getJson($this->url('movimientos?per_page=2'))->assertOk();
        $this->assertCount(2, $p->json('data'));
        $this->assertSame(['current_page' => 1, 'last_page' => 2, 'per_page' => 2, 'total' => 3, 'from' => 1, 'to' => 2], $p->json('meta'));
        $p2 = $this->getJson($this->url('movimientos?per_page=2&page=2'))->assertOk();
        $this->assertCount(1, $p2->json('data'));
        $this->assertSame(2, $p2->json('meta.current_page'));

        $this->getJson($this->url('movimientos?per_page=500'))->assertOk()->assertJsonPath('meta.per_page', 100);
        $this->getJson($this->url('movimientos'))->assertOk()->assertJsonPath('meta.per_page', 25);
    }

    // ---------------------------------------------------------------- catálogos

    public function test_catalogo_de_maquinas_trae_va_a_lotes_y_respeta_empresa_y_busqueda(): void
    {
        $this->dar('view');
        CombustibleMaquina::create(['enterprise_id' => $this->empresa->id, 'fixed_asset_id' => $this->tractor->id, 'va_a_lotes' => false]);
        $otraCat = \App\Models\AssetCategory::create(['code' => 'TAC-950', 'name' => 'Mobiliario', 'is_active' => true]);
        FixedAsset::create([
            'enterprise_id' => $this->empresa->id, 'code' => 'SF-AF-900020', 'name' => 'Escritorio', 'category_id' => $otraCat->id,
            'branch_id' => $this->sucursalCombustible->id, 'entity_id' => $this->entidadCombustible->id,
        ]);
        $this->otraEmpresaConTanque();

        $r = $this->getJson($this->url('catalogos/maquinas'))->assertOk();
        $porId = collect($r->json('data'))->keyBy('id');
        $this->assertTrue($porId->has($this->tractor->id));
        $this->assertFalse($porId[$this->tractor->id]['va_a_lotes']);
        $this->assertSame('SF-AF-900003', $porId[$this->tractor->id]['code']);
        $this->assertSame('Tractor John Deere', $porId[$this->tractor->id]['name']);
        // Los tanques configurados no son máquinas (se llenan con traspasos); el escritorio y lo de otra empresa tampoco.
        $this->assertFalse($porId->has($this->tanqueTaller->id));
        $this->assertFalse($porId->has($this->tanqueMovil->id));
        $this->assertCount(1, $r->json('data'));
        // Una máquina sin ajuste propio sí va a lotes.
        $otra = $this->crearActivoCombustible('SF-AF-900041', 'Camioneta', $this->subcategoriaTractor);
        $this->assertTrue(collect($this->getJson($this->url('catalogos/maquinas?q=900041'))->json('data'))->firstWhere('id', $otra->id)['va_a_lotes']);

        $this->assertCount(1, $this->getJson($this->url('catalogos/maquinas?q=deere'))->json('data'));
        $this->assertCount(1, $this->getJson($this->url('catalogos/maquinas?q=900003'))->json('data'));
        $this->assertCount(0, $this->getJson($this->url('catalogos/maquinas?q=escritorio'))->json('data'));
    }

    public function test_catalogo_de_activos_tanque_marca_los_que_ya_son_tanque(): void
    {
        $this->dar('view');
        $libre = $this->crearActivoCombustible('SF-AF-900030', 'Tanque sin configurar', $this->subcategoriaTanque);

        $r = $this->getJson($this->url('catalogos/activos-tanque'))->assertOk();
        $porId = collect($r->json('data'))->keyBy('id');
        $this->assertCount(3, $r->json('data')); // dos tanques + el libre; el tractor no
        $this->assertTrue($porId[$this->tanqueTaller->id]['ya_es_tanque']);
        $this->assertFalse($porId[$libre->id]['ya_es_tanque']);
        $this->assertFalse($porId->has($this->tractor->id));

        $this->assertCount(1, $this->getJson($this->url('catalogos/activos-tanque?q=sin configurar'))->json('data'));
    }

    public function test_catalogo_de_lotes_y_operadores(): void
    {
        $this->dar('view');
        Lote::create(['productor_id' => $this->lote->productor_id, 'zona_cultivo_id' => $this->lote->zona_cultivo_id, 'nombre' => 'Lote Norte', 'is_active' => true]);
        Lote::create(['productor_id' => $this->lote->productor_id, 'zona_cultivo_id' => $this->lote->zona_cultivo_id, 'nombre' => 'Lote Inactivo', 'is_active' => false]);

        $lotes = $this->getJson($this->url('catalogos/lotes'))->assertOk();
        $this->assertSame(['Lote 1', 'Lote Norte'], array_column($lotes->json('data'), 'nombre'));
        $this->assertSame(['Lote Norte'], array_column($this->getJson($this->url('catalogos/lotes?q=norte'))->json('data'), 'nombre'));

        $activo = SfEmployee::create(['enterprise_id' => $this->empresa->id, 'code' => 'E-1', 'first_name' => 'Pedro', 'last_name' => 'Páramo', 'status' => 'active', 'hire_date' => '2020-01-01']);
        SfEmployee::create(['enterprise_id' => $this->empresa->id, 'code' => 'E-2', 'first_name' => 'Baja', 'last_name' => 'Persona', 'status' => 'inactive', 'hire_date' => '2020-01-01']);
        [$otra] = $this->otraEmpresaConTanque();
        SfEmployee::create(['enterprise_id' => $otra->id, 'code' => 'E-3', 'first_name' => 'Pedro', 'last_name' => 'Ajeno', 'status' => 'active', 'hire_date' => '2020-01-01']);

        $ops = $this->getJson($this->url('catalogos/operadores'))->assertOk();
        $this->assertCount(1, $ops->json('data'));
        $this->assertSame($activo->id, $ops->json('data.0.id'));
        $this->assertSame('Pedro Páramo', $ops->json('data.0.nombre'));
        $this->assertCount(1, $this->getJson($this->url('catalogos/operadores?q=pedro'))->json('data'));
        $this->assertCount(0, $this->getJson($this->url('catalogos/operadores?q=ajeno'))->json('data'));
    }

    // ---------------------------------------------------------------- máquinas

    public function test_cambiar_va_a_lotes_rehace_el_costeo_de_esa_maquina(): void
    {
        $this->dar('view', 'configurar');
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 25000);
        $conTractor = $this->despachar($this->taller, '2026-02-02 08:00', 40, ['fixed_asset_id' => $this->tractor->id, 'lote_id' => $this->lote->id]);
        $camioneta = $this->crearActivoCombustible('SF-AF-900040', 'Camioneta', $this->subcategoriaTractor);
        $conOtra = $this->despachar($this->taller, '2026-02-03 08:00', 20, ['fixed_asset_id' => $camioneta->id, 'lote_id' => $this->lote->id]);
        $cancelado = $this->despachar($this->taller, '2026-02-04 08:00', 10, ['fixed_asset_id' => $this->tractor->id, 'lote_id' => $this->lote->id]);
        app(\App\Services\Combustible\LibroTanque::class)->cancelar($cancelado, 'x', $this->usuario->id);
        $lineas = fn () => CosteoAgricola::where('tipo_fuente', 'combustible')->pluck('fuente_id')->sort()->values()->all();
        $this->assertSame([$conTractor->id, $conOtra->id], $lineas());

        $this->putJson($this->url("maquinas/{$this->tractor->id}"), ['va_a_lotes' => false])
            ->assertOk()->assertJsonPath('data.va_a_lotes', false)->assertJsonPath('data.fixed_asset_id', $this->tractor->id);
        $this->assertDatabaseHas('combustible_maquinas', ['enterprise_id' => $this->empresa->id, 'fixed_asset_id' => $this->tractor->id, 'va_a_lotes' => 0]);
        $this->assertSame([$conOtra->id], $lineas());
        $this->assertSame('vigente', $conTractor->fresh()->estado);

        // De regreso: la línea reaparece; sigue habiendo una sola fila de ajuste.
        $this->putJson($this->url("maquinas/{$this->tractor->id}"), ['va_a_lotes' => true])->assertOk()->assertJsonPath('data.va_a_lotes', true);
        $this->assertSame([$conTractor->id, $conOtra->id], $lineas());
        $this->assertSame(1, CombustibleMaquina::where('fixed_asset_id', $this->tractor->id)->count());
        // El despacho cancelado no revive.
        $this->assertSame('cancelado', $cancelado->fresh()->estado);
    }

    public function test_configurar_maquina_exige_permiso_valida_y_respeta_empresa(): void
    {
        $this->dar('view', 'edit');
        $this->putJson($this->url("maquinas/{$this->tractor->id}"), ['va_a_lotes' => false])->assertForbidden();

        $this->dar('configurar');
        $this->putJson($this->url("maquinas/{$this->tractor->id}"), [])->assertStatus(422)->assertJsonValidationErrors('va_a_lotes');
        $this->putJson($this->url("maquinas/{$this->tractor->id}"), ['va_a_lotes' => 'quizá'])->assertStatus(422)->assertJsonValidationErrors('va_a_lotes');

        [, $activoAjeno] = $this->otraEmpresaConTanque();
        $this->putJson($this->url("maquinas/{$activoAjeno->id}"), ['va_a_lotes' => false])->assertNotFound();
        $this->putJson($this->url('maquinas/999999'), ['va_a_lotes' => false])->assertNotFound();
        $this->assertSame(0, CombustibleMaquina::count());
    }

    public function test_una_maquina_dada_de_baja_se_puede_seguir_configurando(): void
    {
        $this->dar('configurar');
        $this->tractor->delete();

        $this->putJson($this->url("maquinas/{$this->tractor->id}"), ['va_a_lotes' => false])->assertOk();
        $this->assertDatabaseHas('combustible_maquinas', ['fixed_asset_id' => $this->tractor->id, 'va_a_lotes' => 0]);
    }
}
