<?php

namespace Tests\Feature\Ventas;

use App\Models\Enterprise;
use App\Models\Submodule;
use App\Models\SubmodulePermissionType;
use App\Models\User;
use App\Models\UserEnterpriseAccess;
use App\Models\UserSubmodulePermission;
use App\Services\Abcsoft\AbcsoftNoDisponible;
use App\Services\Abcsoft\LectorComisiones;
use Database\Seeders\VentasAbcsoftSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesAssetFixtures;
use Tests\TestCase;

class ComisionesApiTest extends TestCase
{
    use CreatesAssetFixtures;
    use RefreshDatabase;

    private const URL = '/api/canagro/ventas/comisiones';

    private Enterprise $canagro;

    protected function setUp(): void
    {
        parent::setUp();
        $this->canagro = $this->crearEmpresaActivos('canagro', 'CanAgro', 'CA');
        $this->seed(VentasAbcsoftSeeder::class);
        $this->app->instance(LectorComisiones::class, new LectorComisionesFalso);
    }

    private function usuario(Enterprise $empresa, ?string $permiso): User
    {
        $user = User::factory()->create(['role' => 'user']);
        UserEnterpriseAccess::create(['user_id' => $user->id, 'enterprise_id' => $empresa->id, 'is_active' => true, 'granted_at' => now()]);
        if ($permiso !== null) {
            $sub = Submodule::where('slug', $permiso)->firstOrFail();
            UserSubmodulePermission::create(['user_id' => $user->id, 'submodule_id' => $sub->id, 'permission_type_id' => SubmodulePermissionType::where('submodule_id', $sub->id)->where('slug', 'ver')->value('id'), 'is_granted' => true]);
        }

        return $user;
    }

    public function test_direccion_recibe_las_comisiones_de_su_clave(): void
    {
        Sanctum::actingAs($this->usuario($this->canagro, 'comisiones'));

        $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.reglas', ['tramos' => [['hasta' => 0, 'pct' => 8], ['hasta' => 15, 'pct' => 7], ['hasta' => 45, 'pct' => 6], ['hasta' => null, 'pct' => 3]], 'grupo' => 4, 'cobranza' => ['tiempo' => 1, 'vencida' => 0.5]])
            ->assertJsonPath('data.movimientos.0.folio', 2)
            ->assertJsonPath('data.movimientos.0.comision', 1.6)
            ->assertJsonPath('data.movimientos.0.renglones', [['A1', 1, 100, 80]])
            ->assertJsonStructure(['data' => ['leido_en', 'hoy', 'desde', 'clientes', 'vendedores', 'productos', 'pendientes']]);
    }

    public function test_el_permiso_de_facturacion_no_alcanza_ni_ser_admin(): void
    {
        Sanctum::actingAs($this->usuario($this->canagro, 'facturacion'));
        $this->getJson(self::URL)->assertForbidden()->assertJsonPath('message', 'No tienes permiso para ver las comisiones.');

        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->getJson(self::URL)->assertForbidden();
    }

    public function test_otra_empresa_o_sin_acceso(): void
    {
        $otra = $this->crearEmpresaActivos('otra', 'Otra', 'OT');
        Sanctum::actingAs($this->usuario($otra, 'comisiones'));

        $this->getJson(self::URL)->assertForbidden();
        $this->getJson('/api/otra/ventas/comisiones')->assertNotFound()->assertJsonPath('message', 'Esta empresa no lleva las comisiones en ABCSoft.');
    }

    public function test_abcsoft_caido_responde_503_sin_detalles_aun_con_debug(): void
    {
        config(['app.debug' => true]);
        $this->app->instance(LectorComisiones::class, new LectorComisionesFalso(caido: true));
        Sanctum::actingAs($this->usuario($this->canagro, 'comisiones'));

        $this->getJson(self::URL)->assertStatus(503)
            ->assertExactJson(['status' => 'error', 'message' => 'ABCSoft no responde. Inténtalo de nuevo en un momento.']);
    }
}

class LectorComisionesFalso implements LectorComisiones
{
    public function __construct(private readonly bool $caido = false) {}

    public function facturas(int $clave, string $hasta): array
    {
        if ($this->caido) {
            throw new AbcsoftNoDisponible;
        }

        return [['folio' => $clave, 'cliente_id' => 7, 'cliente' => 'Agrícola Uno', 'vendedor_id' => 5, 'vendedor' => 'Ana', 'moneda' => 'MN', 'fecha' => $hasta, 'vence' => $hasta, 'forma' => 'PUE', 'total' => 116.0, 'abonos' => [], 'notas' => []]];
    }

    public function renglones(int $clave, array $folios): array
    {
        return array_fill_keys($folios, [1 => ['producto_id' => 'A1', 'producto' => 'Herbicida', 'linea' => null, 'unidad' => 'L', 'servicio' => false, 'cantidad' => 1.0, 'venta' => 100.0, 'costo' => 80.0]]);
    }
}
