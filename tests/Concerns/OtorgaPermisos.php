<?php

namespace Tests\Concerns;

use App\Models\Application;
use App\Models\Enterprise;
use App\Models\Module;
use App\Models\Submodule;
use App\Models\SubmodulePermissionType;
use App\Models\User;
use App\Models\UserSubmoduleAccess;
use App\Models\UserSubmodulePermission;
use Illuminate\Support\Str;

trait OtorgaPermisos
{
    /** Equivalente de CreatesComprasFixtures::otorgarPermiso con la empresa explícita. */
    protected function otorgarPermisoEn(User $user, Enterprise $empresa, string $app, string $modulo, string $sub, string $slug): void
    {
        $submodulo = $this->submoduloDe($empresa, $app, $modulo, $sub);
        $tipo = SubmodulePermissionType::firstOrCreate(
            ['submodule_id' => $submodulo->id, 'slug' => $slug],
            ['name' => Str::headline($slug), 'is_active' => true],
        );

        UserSubmodulePermission::create([
            'user_id' => $user->id,
            'submodule_id' => $submodulo->id,
            'permission_type_id' => $tipo->id,
            'is_granted' => true,
        ]);
    }

    /** La pantalla en el menú del usuario (lo que asigna el modal de permisos). */
    protected function asignarPantalla(User $user, Enterprise $empresa, string $app, string $modulo, string $sub, bool $activa = true): void
    {
        UserSubmoduleAccess::create([
            'user_id' => $user->id,
            'submodule_id' => $this->submoduloDe($empresa, $app, $modulo, $sub)->id,
            'is_active' => $activa,
            'granted_at' => now(),
        ]);
    }

    private function submoduloDe(Enterprise $empresa, string $app, string $modulo, string $sub): Submodule
    {
        $aplicacion = Application::firstOrCreate(
            ['enterprise_id' => $empresa->id, 'slug' => $app],
            ['name' => Str::headline($app), 'path' => "/{$empresa->slug}/$app", 'description' => $app],
        );
        $mod = Module::firstOrCreate(['application_id' => $aplicacion->id, 'slug' => $modulo], ['name' => Str::headline($modulo)]);

        return Submodule::firstOrCreate(['module_id' => $mod->id, 'slug' => $sub], ['name' => Str::headline($sub)]);
    }
}
