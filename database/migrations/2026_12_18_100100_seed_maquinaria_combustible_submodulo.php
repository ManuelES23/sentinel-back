<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Menú de la bitácora de combustible: módulo «Maquinaria y equipo» (slug
 * `maquinaria`, orden 4) y submódulo «Combustible» (orden 1) en Operación
 * agrícola de Splendid Farms, con sus siete permisos. Los permisos se siembran
 * SIN concederlos a nadie: los asigna el administrador.
 *
 * Es repetible (firstOrCreate de cada pieza) y no hace nada si la empresa no
 * tiene la aplicación `operacion-agricola`.
 */
return new class extends Migration
{
    private const MODULO = 'maquinaria';

    private const SUBMODULO = 'combustible';

    private const PERMISOS = [
        ['slug' => 'view', 'name' => 'Ver', 'description' => 'Ver tanques y movimientos de combustible'],
        ['slug' => 'create', 'name' => 'Registrar', 'description' => 'Registrar rellenos, traspasos y despachos'],
        ['slug' => 'edit', 'name' => 'Editar', 'description' => 'Editar movimientos de combustible'],
        ['slug' => 'delete', 'name' => 'Cancelar', 'description' => 'Cancelar movimientos de combustible'],
        ['slug' => 'sincronizar', 'name' => 'Sincronizar', 'description' => 'Sincronizar los despachos del dispensador'],
        ['slug' => 'repartir', 'name' => 'Repartir', 'description' => 'Repartir el combustible entre lotes'],
        ['slug' => 'configurar', 'name' => 'Configurar', 'description' => 'Configurar tanques y máquinas'],
    ];

    public function up(): void
    {
        $aplicacionId = $this->aplicacion();
        if (! $aplicacionId) {
            return;
        }

        $moduloId = DB::table('modules')->where('application_id', $aplicacionId)->where('slug', self::MODULO)->value('id');
        if (! $moduloId) {
            $moduloId = DB::table('modules')->insertGetId([
                'application_id' => $aplicacionId,
                'slug' => self::MODULO,
                'name' => 'Maquinaria y equipo',
                'description' => 'Maquinaria y equipo agrícola',
                'icon' => 'Tractor',
                'path' => null,
                'order' => 4,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $submoduloId = DB::table('submodules')->where('module_id', $moduloId)->where('slug', self::SUBMODULO)->value('id');
        if (! $submoduloId) {
            $submoduloId = DB::table('submodules')->insertGetId([
                'module_id' => $moduloId,
                'slug' => self::SUBMODULO,
                'name' => 'Combustible',
                'description' => 'Tanques, rellenos, traspasos y despachos de combustible',
                'icon' => 'Fuel',
                'path' => null,
                'order' => 1,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        foreach (self::PERMISOS as $indice => $permiso) {
            $existe = DB::table('submodule_permission_types')
                ->where('submodule_id', $submoduloId)->where('slug', $permiso['slug'])->exists();
            if (! $existe) {
                DB::table('submodule_permission_types')->insert([
                    'submodule_id' => $submoduloId,
                    'slug' => $permiso['slug'],
                    'name' => $permiso['name'],
                    'description' => $permiso['description'],
                    'order' => $indice + 1,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    /** Quita lo sembrado solo si nadie tiene concesiones sobre el submódulo. */
    public function down(): void
    {
        $aplicacionId = $this->aplicacion();
        if (! $aplicacionId) {
            return;
        }

        $moduloId = DB::table('modules')->where('application_id', $aplicacionId)->where('slug', self::MODULO)->value('id');
        if (! $moduloId) {
            return;
        }

        $submoduloId = DB::table('submodules')->where('module_id', $moduloId)->where('slug', self::SUBMODULO)->value('id');
        if ($submoduloId) {
            $concedido = DB::table('user_submodule_permissions')->where('submodule_id', $submoduloId)->exists()
                || DB::table('user_submodule_access')->where('submodule_id', $submoduloId)->exists();
            if ($concedido) {
                return;
            }

            DB::table('submodule_permission_types')->where('submodule_id', $submoduloId)->delete();
            DB::table('submodules')->where('id', $submoduloId)->delete();
        }

        if (! DB::table('submodules')->where('module_id', $moduloId)->exists()
            && ! DB::table('user_module_access')->where('module_id', $moduloId)->exists()) {
            DB::table('modules')->where('id', $moduloId)->delete();
        }
    }

    private function aplicacion(): ?int
    {
        $id = DB::table('applications')
            ->join('enterprises', 'enterprises.id', '=', 'applications.enterprise_id')
            ->where('enterprises.slug', 'splendidfarms')
            ->where('applications.slug', 'operacion-agricola')
            ->value('applications.id');

        return $id ? (int) $id : null;
    }
};
