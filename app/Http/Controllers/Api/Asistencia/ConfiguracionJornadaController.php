<?php

namespace App\Http\Controllers\Api\Asistencia;

use App\Http\Controllers\Controller;
use App\Models\Enterprise;
use App\Models\SfPositionGroup;
use App\Models\User;
use App\Models\UserEnterpriseAccess;
use App\Services\RH\AprobadorVacaciones;
use App\Services\RH\ConfiguracionJornada;
use App\Support\PermisoSubmodulo;
use App\Traits\AuthorizesEnterpriseAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Configuración de jornada de las dos pantallas de Asistencia. El ámbito (`sf`
 * o `rh`) lo fija la ruta. Leer exige acceso a la empresa; guardar, además, el
 * permiso de editar Asistencia.
 */
class ConfiguracionJornadaController extends Controller
{
    use AuthorizesEnterpriseAccess;

    public function __construct(private ConfiguracionJornada $configuracion)
    {
    }

    public function mostrar(Request $request, string $ambito): JsonResponse
    {
        $empresaId = $this->empresaPedida($request);

        return $this->responder($request->user(), $empresaId, $ambito);
    }

    public function guardar(Request $request, string $ambito): JsonResponse
    {
        $empresaId = $this->empresaPedida($request);

        abort_unless(
            $this->puedeEditar($request->user(), $empresaId, $ambito),
            403,
            'No tienes permiso para cambiar la configuración de jornada.'
        );

        $reglas = [
            'comida_minutos' => 'present|nullable|integer|between:0,240',
            'umbral_comida_minutos' => 'required|integer|between:0,1440',
            'jornada_minutos' => 'required|integer|between:1,1440',
            'dias_jornada' => 'present|array',
            'dias_jornada.*' => 'integer|distinct|between:1,7',
        ];

        // La comida por grupo solo existe en SF; en RH se ignora.
        if ($ambito === 'sf') {
            $reglas += [
                'grupos' => 'sometimes|array',
                'grupos.*.id' => [
                    'required', 'integer', 'distinct',
                    Rule::exists('sf_position_groups', 'id')
                        ->where('enterprise_id', $empresaId)
                        ->whereNull('deleted_at'),
                ],
                'grupos.*.comida_minutos' => 'nullable|integer|between:0,240',
            ];
        }

        $this->configuracion->guardar($empresaId, $ambito, $request->validate($reglas));

        return $this->responder($request->user(), $empresaId, $ambito);
    }

    /** Valida `enterprise_id` y el acceso activo del usuario a esa empresa. */
    private function empresaPedida(Request $request): int
    {
        $empresaId = (int) $request->validate([
            'enterprise_id' => 'required|integer|exists:enterprises,id',
        ])['enterprise_id'];

        $this->authorizeEnterpriseAccess($request, $empresaId);

        return $empresaId;
    }

    private function puedeEditar(User $user, int $empresaId, string $ambito): bool
    {
        if ($user->isSuperadmin()) {
            return true;
        }

        if ($ambito === 'sf') {
            return PermisoSubmodulo::tiene($user->id, $empresaId, 'administration', 'personal', 'asistencia', 'edit');
        }

        // RH es corporativo: el permiso vive en la empresa corporativa, sea cual sea la configurada.
        $corporativoId = (int) Enterprise::where('slug', AprobadorVacaciones::EMPRESA_CORPORATIVA)->value('id');

        return PermisoSubmodulo::tiene($user->id, $corporativoId, 'rh', 'asistencia', 'registros', 'edit');
    }

    private function responder(User $user, int $empresaId, string $ambito): JsonResponse
    {
        $config = $this->configuracion->para($empresaId, $ambito);

        $data = [
            'config' => [
                'enterprise_id' => $empresaId,
                'comida_minutos' => $config->comida_minutos,
                'umbral_comida_minutos' => $config->umbral_comida_minutos,
                'jornada_minutos' => $config->jornada_minutos,
                'dias_jornada' => $config->dias_jornada,
            ],
        ];

        if ($ambito === 'sf') {
            $propias = $config->grupos->pluck('comida_minutos', 'sf_position_group_id');

            $data['grupos'] = SfPositionGroup::forEnterprise($empresaId)->active()
                ->orderBy('code')
                ->get(['id', 'code', 'name'])
                ->map(fn (SfPositionGroup $g) => [
                    'id' => $g->id,
                    'nombre' => $g->display_name,
                    'comida_minutos' => $propias->get($g->id),
                ])
                ->all();
        } else {
            $data['empresas'] = Enterprise::whereIn(
                'id',
                UserEnterpriseAccess::where('user_id', $user->id)->where('is_active', true)->select('enterprise_id')
            )->orderBy('name')
                ->get(['id', 'name'])
                // Explícito: Enterprise agrega `logo_url` al serializarse.
                ->map(fn (Enterprise $e) => ['id' => $e->id, 'name' => $e->name])
                ->all();
        }

        $data['puede_editar'] = $this->puedeEditar($user, $empresaId, $ambito);

        return response()->json(['success' => true, 'data' => $data]);
    }
}
