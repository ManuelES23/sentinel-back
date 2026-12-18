<?php

namespace App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\Concerns;

use App\Models\Enterprise;
use App\Models\UserSubmodulePermission;
use App\Support\PermisoSubmodulo;
use Illuminate\Support\Facades\Auth;

/**
 * Permisos de Operación agrícola → Maquinaria y equipo → Combustible (solo Splendid Farms).
 * Cada endpoint exige un permiso del submódulo `combustible` de la empresa `splendidfarms`:
 * una concesión en el submódulo del mismo nombre de otra empresa no abre nada, y tampoco
 * hay atajo para el superadmin (igual que Planeación y Abastecimiento): el acceso se concede.
 */
trait PermisoCombustible
{
    private ?int $empresaSfId = null;

    private const APLICACION = 'operacion-agricola';

    private const MODULO = 'maquinaria';

    private const SUBMODULO = 'combustible';

    /** Permisos del submódulo, en el orden del contrato de `mis-permisos`. */
    private const PERMISOS_COMBUSTIBLE = ['view', 'create', 'edit', 'delete', 'sincronizar', 'repartir', 'configurar'];

    private const MENSAJE_SIN_PERMISO = 'No tienes permiso para esta acción de Combustible.';

    /** Id de la empresa Splendid Farms; 403 si no existe. Todo lo del módulo se acota a ella. */
    protected function empresaSf(): int
    {
        if ($this->empresaSfId === null) {
            $id = Enterprise::where('slug', 'splendidfarms')->value('id');
            abort_unless($id, 403, self::MENSAJE_SIN_PERMISO);
            $this->empresaSfId = (int) $id;
        }

        return $this->empresaSfId;
    }

    /** 403 si el usuario no tiene `$permiso` en el submódulo Combustible de Splendid Farms. */
    protected function exigirPermiso(string $permiso): void
    {
        abort_unless(
            PermisoSubmodulo::tiene(Auth::id(), $this->empresaSf(), self::APLICACION, self::MODULO, self::SUBMODULO, $permiso),
            403,
            self::MENSAJE_SIN_PERMISO,
        );
    }

    /**
     * Permisos del usuario en el submódulo, con la forma del payload de `mis-permisos`.
     * Cuenta solo concesiones vigentes cuyo tipo de permiso pertenece al mismo submódulo.
     *
     * @return array<string, bool>
     */
    protected function permisosUsuario(): array
    {
        $concedidos = [];
        $submodulo = Auth::id()
            ? PermisoSubmodulo::submodulo($this->empresaSf(), self::APLICACION, self::MODULO, self::SUBMODULO)
            : null;

        if ($submodulo) {
            $concedidos = UserSubmodulePermission::where('user_id', Auth::id())
                ->where('submodule_id', $submodulo->id)
                ->where('is_granted', true)
                ->with('permissionType:id,slug,submodule_id')
                ->get()
                ->filter(fn (UserSubmodulePermission $p) => $p->permissionType
                    && (int) $p->permissionType->submodule_id === (int) $submodulo->id)
                ->map(fn (UserSubmodulePermission $p) => $p->permissionType->slug)
                ->all();
        }

        $salida = [];
        foreach (self::PERMISOS_COMBUSTIBLE as $permiso) {
            $salida[$permiso] = in_array($permiso, $concedidos, true);
        }

        return $salida;
    }
}
