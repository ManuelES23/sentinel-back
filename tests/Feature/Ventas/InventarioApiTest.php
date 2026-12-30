<?php

namespace Tests\Feature\Ventas;

use App\Models\Enterprise;
use App\Models\Submodule;
use App\Models\SubmodulePermissionType;
use App\Models\User;
use App\Models\UserEnterpriseAccess;
use App\Models\UserSubmodulePermission;
use App\Services\Abcsoft\AbcsoftNoDisponible;
use App\Services\Abcsoft\LectorInventario;
use Database\Seeders\VentasAbcsoftSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesAssetFixtures;
use Tests\TestCase;

class InventarioApiTest extends TestCase
{
    use CreatesAssetFixtures;
    use RefreshDatabase;

    private const URL = '/api/canagro/ventas/inventario';

    private Enterprise $canagro;

    protected function setUp(): void
    {
        parent::setUp();
        $this->canagro = $this->crearEmpresaActivos('canagro', 'CanAgro', 'CA');
        $this->seed(VentasAbcsoftSeeder::class);
        $this->app->instance(LectorInventario::class, new LectorInventarioFalso);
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

    public function test_recibe_las_existencias_sin_ningun_dato_de_dinero(): void
    {
        Sanctum::actingAs($this->usuario($this->canagro, 'inventario'));

        $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.almacenes', [['id' => 1, 'nombre' => 'General']])
            ->assertJsonPath('data.productos', [['id' => 'A1', 'nombre' => 'Herbicida', 'linea' => null, 'marca' => 'SYNGENTA', 'unidad' => 'L', 'ultima_venta' => '2026-12-01', 'existencias' => [[1, 2]]]]);
        $this->getJson(self::URL.'/movimientos?producto=A1')->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.movimientos.0', ['documento' => 'EC-2', 'tipo' => 'Compra', 'entra' => true, 'almacen' => 'General', 'fecha' => '2026-12-01', 'cantidad' => 5, 'saldo' => 5]);

        foreach ([self::URL, self::URL.'/movimientos?producto=A1'] as $url) {
            $this->assertDoesNotMatchRegularExpression('/costo|precio|importe|valor|total_?mn|subtotal|utilidad/i', $this->getJson($url)->getContent());
        }
    }

    public function test_movimientos_de_un_producto_que_no_esta_o_sin_decir_cual(): void
    {
        Sanctum::actingAs($this->usuario($this->canagro, 'inventario'));

        $this->getJson(self::URL.'/movimientos?producto=Z9')->assertNotFound()->assertJsonPath('message', 'El producto ya no existe en ABCSoft.');
        $this->getJson(self::URL.'/movimientos')->assertStatus(422);
        $this->getJson(self::URL.'/movimientos?producto[]=A1')->assertStatus(422);
    }

    public function test_el_permiso_de_facturacion_no_alcanza_ni_ser_admin(): void
    {
        Sanctum::actingAs($this->usuario($this->canagro, 'facturacion'));
        $this->getJson(self::URL)->assertForbidden()->assertJsonPath('message', 'No tienes permiso para ver el inventario.');
        $this->getJson(self::URL.'/movimientos?producto=A1')->assertForbidden();

        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->getJson(self::URL)->assertForbidden();
    }

    public function test_otra_empresa_o_sin_acceso(): void
    {
        $otra = $this->crearEmpresaActivos('otra', 'Otra', 'OT');
        Sanctum::actingAs($this->usuario($otra, 'inventario'));

        $this->getJson(self::URL)->assertForbidden();
        $this->getJson('/api/otra/ventas/inventario')->assertNotFound();
    }

    public function test_abcsoft_caido_responde_503_sin_detalles_aun_con_debug(): void
    {
        config(['app.debug' => true]);
        $this->app->instance(LectorInventario::class, new LectorInventarioFalso(caido: true));
        Sanctum::actingAs($this->usuario($this->canagro, 'inventario'));

        $this->getJson(self::URL)->assertStatus(503)
            ->assertExactJson(['status' => 'error', 'message' => 'ABCSoft no responde. Inténtalo de nuevo en un momento.']);
        $this->getJson(self::URL.'/movimientos?producto=A1')->assertStatus(503);
    }
}

class LectorInventarioFalso implements LectorInventario
{
    public function __construct(private readonly bool $caido = false) {}

    public function existencias(int $clave, array $fuera): array
    {
        if ($this->caido) {
            throw new AbcsoftNoDisponible;
        }

        return [['producto_id' => 'A1', 'producto' => 'Herbicida', 'linea' => null, 'marca' => 'SYNGENTA', 'unidad' => 'L', 'almacen_id' => 1, 'almacen' => 'General', 'existencia' => (float) $clave, 'ultima_venta' => '2026-12-01']];
    }

    public function movimientos(int $clave, string $producto): ?array
    {
        if ($this->caido) {
            throw new AbcsoftNoDisponible;
        }

        return $producto === 'A1' ? [['entra' => true, 'tipo' => 'EC', 'folio' => $clave, 'almacen' => 'General', 'fecha' => '2026-12-01', 'cantidad' => 5.0]] : null;
    }
}
