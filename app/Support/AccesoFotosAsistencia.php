<?php

namespace App\Support;

use App\Models\Enterprise;
use App\Models\User;
use App\Models\UserSubmoduleAccess;
use App\Services\RH\AprobadorVacaciones;

/**
 * Quién puede ver las fotos del biométrico, además de tener acceso a la empresa:
 * quien tiene asignada en su menú (user_submodule_access, lo mismo que mira el
 * front) una de las pantallas que las muestran: Asistencia o Revisión. No bastan
 * los permisos sueltos: quitar la pantalla en el modal no los borra.
 */
final class AccesoFotosAsistencia
{
    /** ámbito => [aplicación, módulo, submódulos cuyas pantallas muestran fotos] */
    private const PANTALLAS = [
        'sf' => ['administration', 'personal', ['asistencia', 'revision-asistencia']],
        'rh' => ['rh', 'asistencia', ['registros', 'revision-checador']],
    ];

    public static function permite(User $user, string $ambito, int $empresaId): bool
    {
        if ($user->isSuperadmin()) {
            return true;
        }

        // RH es corporativo: el permiso vive en la empresa corporativa, sea cual sea la del empleado.
        if ($ambito === 'rh') {
            $empresaId = (int) Enterprise::where('slug', AprobadorVacaciones::EMPRESA_CORPORATIVA)->value('id');
        }

        [$aplicacion, $modulo, $submodulos] = self::PANTALLAS[$ambito];

        foreach ($submodulos as $slug) {
            $submodulo = PermisoSubmodulo::submodulo($empresaId, $aplicacion, $modulo, $slug);

            if ($submodulo === null) {
                continue;
            }

            $asignada = UserSubmoduleAccess::where('user_id', $user->id)
                ->where('submodule_id', $submodulo->id)
                ->where('is_active', true)
                ->exists();

            if ($asignada) {
                return true;
            }
        }

        return false;
    }
}
