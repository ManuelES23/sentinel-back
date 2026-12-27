<?php

namespace Tests\Feature\Ventas;

use App\Models\Enterprise;
use App\Models\Submodule;
use App\Models\SubmodulePermissionType;
use App\Models\User;
use App\Models\UserEnterpriseAccess;
use App\Models\UserSubmodulePermission;
use App\Services\Abcsoft\AbcsoftNoDisponible;
use App\Services\Abcsoft\LectorFacturacion;
use Database\Seeders\VentasAbcsoftSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesAssetFixtures;
use Tests\TestCase;

class FacturacionApiTest extends TestCase
{
    use CreatesAssetFixtures;
    use RefreshDatabase;

    private const URL = '/api/canagro/ventas/facturacion';

    private Enterprise $canagro;

    protected function setUp(): void
    {
        parent::setUp();
        $this->canagro = $this->crearEmpresaActivos('canagro', 'CanAgro', 'CA');
        $this->seed(VentasAbcsoftSeeder::class);
        $this->app->instance(LectorFacturacion::class, new LectorFacturacionFalso);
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

    public function test_direccion_recibe_la_venta_de_su_clave(): void
    {
        Sanctum::actingAs($this->usuario($this->canagro, 'facturacion'));

        $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.documentos.0.folio', 2)
            ->assertJsonPath('data.documentos.0.renglones', [['A1', 100, 80, 1, 0]])
            ->assertJsonStructure(['data' => ['leido_en', 'hoy', 'desde', 'clientes', 'vendedores', 'productos', 'documentos' => [['tipo', 'folio', 'clase', 'cliente_id', 'vendedor_id', 'moneda', 'fecha', 'vence', 'plazo', 'contado', 'de', 'renglones']]]]);
    }

    public function test_el_permiso_de_cartera_no_alcanza_ni_ser_admin(): void
    {
        Sanctum::actingAs($this->usuario($this->canagro, 'cartera'));
        $this->getJson(self::URL)->assertForbidden()->assertJsonPath('message', 'No tienes permiso para ver la facturación.');

        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->getJson(self::URL)->assertForbidden();
    }

    public function test_otra_empresa_o_sin_acceso(): void
    {
        $otra = $this->crearEmpresaActivos('otra', 'Otra', 'OT');
        Sanctum::actingAs($this->usuario($otra, 'facturacion'));

        $this->getJson(self::URL)->assertForbidden();
        $this->getJson('/api/otra/ventas/facturacion')->assertNotFound();
    }

    public function test_abcsoft_caido_responde_503_sin_detalles_aun_con_debug(): void
    {
        config(['app.debug' => true]);
        $this->app->instance(LectorFacturacion::class, new LectorFacturacionFalso(caido: true));
        Sanctum::actingAs($this->usuario($this->canagro, 'facturacion'));

        $this->getJson(self::URL)->assertStatus(503)
            ->assertExactJson(['status' => 'error', 'message' => 'ABCSoft no responde. Inténtalo de nuevo en un momento.']);
    }
}

class LectorFacturacionFalso implements LectorFacturacion
{
    public function __construct(private readonly bool $caido = false) {}

    public function documentos(int $clave, string $desde, string $hasta): array
    {
        if ($this->caido) {
            throw new AbcsoftNoDisponible;
        }

        return [
            'documentos' => [['tipo' => 'FE', 'folio' => $clave, 'clase' => 'factura', 'cliente_id' => 7, 'cliente' => 'Agrícola Uno', 'vendedor_id' => null, 'vendedor' => null, 'moneda' => 'MN', 'fecha' => $hasta, 'vence' => $hasta, 'plazo' => 0, 'contado' => true, 'de' => null, 'total' => 100.0]],
            'renglones' => [['tipo' => 'FE', 'folio' => $clave, 'producto_id' => 'A1', 'producto' => 'Herbicida', 'linea' => null, 'unidad' => 'L', 'servicio' => false, 'cantidad' => 1.0, 'venta' => 100.0, 'costo' => 80.0]],
        ];
    }
}
