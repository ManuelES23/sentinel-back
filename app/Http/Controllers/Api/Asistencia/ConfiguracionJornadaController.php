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
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Configuración de jornada de las dos pantallas de Asistencia. El ámbito (`sf`
 * o `rh`) lo fija la ruta. Leer exige acceso a la empresa; guardar, además, el
 * permiso de editar Asistencia.
 */
class ConfiguracionJornadaController extends Controller
{
    use AuthorizesEnterpriseAccess;

    /** APP_LOCALE es `en` y no hay lang/es: los 422 de esta pantalla traen su texto. */
    private const MENSAJES = [
        'required' => 'El campo :attribute es obligatorio.',
        'present' => 'Falta el campo :attribute.',
        'integer' => 'El campo :attribute debe ser un número entero.',
        'array' => 'El campo :attribute debe ser una lista.',
        'between' => 'El campo :attribute debe estar entre :min y :max.',
        'distinct' => 'El campo :attribute está repetido.',
        'exists' => 'El campo :attribute no es válido.',
        'enterprise_id.exists' => 'La empresa no existe.',
        'grupos.*.id.exists' => 'El grupo de puesto no pertenece a esta empresa.',
    ];

    private const ATRIBUTOS = [
        'enterprise_id' => 'empresa',
        'comida_minutos' => 'comida general',
        'umbral_comida_minutos' => 'umbral de comida',
        'jornada_minutos' => 'jornada',
        'dias_jornada' => 'días de la jornada',
        'dias_jornada.*' => 'día de la jornada',
        'grupos' => 'grupos de puesto',
        'grupos.*.id' => 'grupo de puesto',
        'grupos.*.comida_minutos' => 'comida del grupo',
    ];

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

        $this->configuracion->guardar($empresaId, $ambito, $this->validar($request, $reglas));

        return $this->responder($request->user(), $empresaId, $ambito);
    }

    /**
     * Valida con textos en español. La respuesta se arma aquí porque el resumen
     * de Laravel agrega «(and N more errors)»: `message` es el primer error.
     */
    private function validar(Request $request, array $reglas): array
    {
        $validador = Validator::make($request->all(), $reglas, self::MENSAJES, self::ATRIBUTOS);

        if ($validador->fails()) {
            throw new ValidationException($validador, response()->json([
                'message' => $validador->errors()->first(),
                'errors' => $validador->errors(),
            ], 422));
        }

        return $validador->validated();
    }

    /** Valida `enterprise_id` y el acceso activo del usuario a esa empresa. */
    private function empresaPedida(Request $request): int
    {
        $empresaId = (int) $this->validar($request, [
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
