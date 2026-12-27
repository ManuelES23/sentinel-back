<?php

namespace Tests\Feature\Ventas;

use App\Models\Enterprise;
use App\Models\Submodule;
use App\Models\SubmodulePermissionType;
use App\Models\User;
use App\Models\UserSubmodulePermission;
use App\Services\Abcsoft\AbcsoftNoDisponible;
use App\Services\Abcsoft\LectorCartera;
use Database\Seeders\VentasAbcsoftSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesAssetFixtures;
use Tests\TestCase;

class CarteraApiTest extends TestCase
{
    use CreatesAssetFixtures;
    use RefreshDatabase;

    private const URL = '/api/canagro/ventas/cartera';

    private Enterprise $canagro;

    private User $direccion;

    protected function setUp(): void
    {
        parent::setUp();
        $this->canagro = $this->crearEmpresaActivos('canagro', 'CanAgro', 'CA');
        $this->seed(VentasAbcsoftSeeder::class);
        $this->direccion = $this->usuario($this->canagro, true);
        $this->app->instance(LectorCartera::class, new LectorFalso);
    }

    private function usuario(Enterprise $empresa, bool $conPermiso): User
    {
        $user = User::factory()->create(['role' => 'user']);
        \App\Models\UserEnterpriseAccess::create(['user_id' => $user->id, 'enterprise_id' => $empresa->id, 'is_active' => true, 'granted_at' => now()]);
        if ($conPermiso) {
            $sub = Submodule::where('slug', 'cartera')->firstOrFail();
            UserSubmodulePermission::create(['user_id' => $user->id, 'submodule_id' => $sub->id, 'permission_type_id' => SubmodulePermissionType::where('submodule_id', $sub->id)->where('slug', 'ver')->value('id'), 'is_granted' => true]);
        }

        return $user;
    }

    public function test_direccion_recibe_la_cartera_de_su_clave(): void
    {
        Sanctum::actingAs($this->direccion);

        $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.clientes.0', ['id' => 7, 'nombre' => 'Agrícola Uno', 'limite_credito' => null])
            ->assertJsonPath('data.cargos.0.folio', 2)
            ->assertJsonStructure(['data' => ['leido_en', 'hoy', 'cargos' => [['tipo', 'folio', 'clase', 'cliente_id', 'vendedor', 'moneda', 'fecha', 'vence', 'dias', 'total_mn', 'saldo', 'saldo_mn']]]]);
    }

    public function test_detalle_y_detalle_inexistente(): void
    {
        Sanctum::actingAs($this->direccion);

        $this->getJson(self::URL.'/facturas/FE/2')->assertOk()->assertJsonPath('data.total', 100);
        $this->getJson(self::URL.'/facturas/FE/404')->assertNotFound()->assertJsonPath('message', 'La factura ya no existe o se canceló en ABCSoft.');
        $this->getJson(self::URL.'/facturas/FEE/2')->assertNotFound();
    }

    public function test_sin_permiso_o_sin_acceso_responde_403(): void
    {
        Sanctum::actingAs($this->usuario($this->canagro, false));
        $this->getJson(self::URL)->assertForbidden();
        $this->getJson(self::URL.'/facturas/FE/2')->assertForbidden();

        $otra = $this->crearEmpresaActivos('otra', 'Otra', 'OT');
        Sanctum::actingAs($this->usuario($otra, true));
        $this->getJson(self::URL)->assertForbidden();
        $this->getJson('/api/otra/ventas/cartera')->assertNotFound();
    }

    public function test_un_admin_tambien_necesita_el_permiso(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

        $this->getJson(self::URL)->assertForbidden();
    }

    public function test_abcsoft_caido_responde_503_sin_detalles_aun_con_debug(): void
    {
        config(['app.debug' => true]);
        $this->app->instance(LectorCartera::class, new LectorFalso(caido: true));
        Sanctum::actingAs($this->direccion);

        $this->getJson(self::URL)->assertStatus(503)
            ->assertExactJson(['status' => 'error', 'message' => 'ABCSoft no responde. Inténtalo de nuevo en un momento.']);
        $this->getJson(self::URL.'/facturas/FE/2')->assertStatus(503);
    }
}

class LectorFalso implements LectorCartera
{
    public function __construct(private readonly bool $caido = false) {}

    public function cargos(int $clave): array
    {
        if ($this->caido) {
            throw new AbcsoftNoDisponible;
        }

        return [['tipo' => 'FE', 'folio' => $clave, 'indice' => 1, 'cliente_id' => 7, 'cliente' => 'Agrícola Uno', 'limite_credito' => null, 'vendedor' => null, 'moneda' => 'MN', 'fecha' => '2026-11-01', 'vence' => '2026-12-01', 'total' => 100.0, 'total_mn' => 100.0, 'saldo' => 100.0, 'saldo_mn' => 100.0]];
    }

    public function detalle(int $clave, string $tipo, int $folio): ?array
    {
        if ($this->caido) {
            throw new AbcsoftNoDisponible;
        }

        return $folio === 2 ? ['moneda' => 'MN', 'total' => 100, 'total_mn' => 100, 'productos' => [], 'abonos' => []] : null;
    }
}
