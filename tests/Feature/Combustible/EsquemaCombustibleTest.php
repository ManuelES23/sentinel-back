<?php

namespace Tests\Feature\Combustible;

use App\Models\Application;
use App\Models\CosteoAgricola;
use App\Models\Enterprise;
use App\Models\Module;
use App\Models\Submodule;
use App\Models\SubmodulePermissionType;
use App\Models\UserSubmodulePermission;
use App\Support\PermisoSubmodulo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EsquemaCombustibleTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRACION = __DIR__ . '/../../../database/migrations/2026_12_18_100100_seed_maquinaria_combustible_submodulo.php';

    private function empresaConAplicacion(): Enterprise
    {
        $empresa = Enterprise::create(['name' => 'Splendid Farms', 'slug' => 'splendidfarms', 'description' => 'x', 'is_active' => true]);
        Application::create([
            'enterprise_id' => $empresa->id,
            'slug' => 'operacion-agricola',
            'name' => 'Operación agrícola',
            'description' => 'x',
            'path' => '/splendidfarms/operacion-agricola',
        ]);

        return $empresa;
    }

    private function sembrar(): void
    {
        (require self::MIGRACION)->up();
    }

    public function test_crea_las_tablas_de_combustible(): void
    {
        foreach (['combustible_tanques', 'combustible_movimientos', 'combustible_maquinas'] as $t) {
            $this->assertTrue(Schema::hasTable($t), $t);
        }
        $this->assertTrue(Schema::hasColumns('combustible_movimientos', ['id_externo', 'legacy_id', 'es_todos', 'valor_despues', 'motivo_revision']));
    }

    public function test_siembra_modulo_maquinaria_y_submodulo_combustible_con_siete_permisos_sin_concederlos(): void
    {
        $empresa = $this->empresaConAplicacion();
        $this->sembrar();

        $sub = PermisoSubmodulo::submodulo($empresa->id, 'operacion-agricola', 'maquinaria', 'combustible');
        $this->assertNotNull($sub);
        $this->assertSame(
            ['configurar', 'create', 'delete', 'edit', 'repartir', 'sincronizar', 'view'],
            SubmodulePermissionType::where('submodule_id', $sub->id)->orderBy('slug')->pluck('slug')->all()
        );
        $this->assertSame(0, UserSubmodulePermission::where('submodule_id', $sub->id)->count());

        $modulo = Module::find($sub->module_id);
        $this->assertSame('Maquinaria y equipo', $modulo->name);
        $this->assertSame('Tractor', $modulo->icon);
        $this->assertSame(4, (int) $modulo->order);
        $this->assertSame('Fuel', $sub->icon);
        $this->assertSame(1, (int) $sub->order);
    }

    public function test_siembra_es_repetible_y_no_hace_nada_sin_la_aplicacion(): void
    {
        // Sin la aplicación no truena ni siembra nada.
        $this->sembrar();
        $this->assertSame(0, Module::where('slug', 'maquinaria')->count());

        $this->empresaConAplicacion();
        $this->sembrar();
        $this->sembrar();

        $this->assertSame(1, Module::where('slug', 'maquinaria')->count());
        $this->assertSame(1, Submodule::where('slug', 'combustible')->count());
        $this->assertSame(7, SubmodulePermissionType::count());
    }

    public function test_costeo_conoce_la_categoria_combustible(): void
    {
        $this->assertSame('Combustible', CosteoAgricola::CATEGORIAS['combustible']);
        $this->assertSame('combustible', CosteoAgricola::TIPO_FUENTE_COMBUSTIBLE);
    }

    public function test_configuracion_de_categorias_de_maquinaria(): void
    {
        $this->assertSame('Maquinaria y equipos', config('combustible.categoria_maquinaria'));
        $this->assertSame('Tanque de combustible', config('combustible.subcategoria_tanque'));
    }
}
