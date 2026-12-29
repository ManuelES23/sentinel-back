<?php

namespace Tests\Feature\Ventas;

use App\Models\Application;
use App\Models\Module;
use App\Models\Submodule;
use App\Models\SubmodulePermissionType;
use App\Models\User;
use App\Models\UserSubmodulePermission;
use Database\Seeders\VentasAbcsoftSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesAssetFixtures;
use Tests\TestCase;

class VentasAbcsoftSeederTest extends TestCase
{
    use CreatesAssetFixtures;
    use RefreshDatabase;

    public function test_donde_ya_habia_cartera_agrega_las_demas_y_respeta_lo_cambiado(): void
    {
        $canagro = $this->crearEmpresaActivos('canagro', 'CanAgro', 'CA');
        $app = Application::create(['enterprise_id' => $canagro->id, 'slug' => 'ventas', 'name' => 'Ventas', 'description' => 'Cartera leída de ABCSoft', 'icon' => 'TrendingUp', 'path' => '/canagro/ventas', 'is_active' => true]);
        Module::create(['application_id' => $app->id, 'slug' => 'cartera', 'name' => 'Cobranza', 'icon' => 'Wallet', 'order' => 1, 'is_active' => true]);

        $this->seed(VentasAbcsoftSeeder::class);

        $this->assertSame('Cartera, facturación, comisiones e inventario leídos de ABCSoft', $app->fresh()->description);
        $this->assertSame(['Cobranza', 'Facturación', 'Comisiones', 'Inventario'], Module::where('application_id', $app->id)->orderBy('order')->pluck('name')->all());

        $app->fresh()->update(['description' => 'Propia']);
        $this->seed(VentasAbcsoftSeeder::class);
        $this->assertSame('Propia', $app->fresh()->description);
    }

    public function test_crea_ventas_solo_en_empresas_con_clave_sin_duplicar_ni_conceder(): void
    {
        $canagro = $this->crearEmpresaActivos('canagro', 'CanAgro', 'CA');
        $this->crearEmpresaActivos('otra', 'Otra', 'OT');
        User::factory()->create(['email' => 'admin@sentinel.com']);

        $this->seed(VentasAbcsoftSeeder::class);
        $this->seed(VentasAbcsoftSeeder::class);

        $apps = Application::where('slug', 'ventas')->get();
        $this->assertSame([$canagro->id], $apps->pluck('enterprise_id')->all());
        $modulos = Module::where('application_id', $apps[0]->id)->orderBy('order')->get();
        $this->assertSame(['cartera', 'facturacion', 'comisiones', 'inventario'], $modulos->pluck('slug')->all());
        foreach ($modulos as $modulo) {
            $submodulo = Submodule::where('module_id', $modulo->id)->sole();
            $this->assertSame($modulo->slug, $submodulo->slug);
            $this->assertSame(['ver'], SubmodulePermissionType::where('submodule_id', $submodulo->id)->pluck('slug')->all());
            $this->assertSame(0, UserSubmodulePermission::where('submodule_id', $submodulo->id)->where('is_granted', true)->count());
        }
    }
}
