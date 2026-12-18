<?php

namespace App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible;

use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\Concerns\PermisoCombustible;
use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\Concerns\ValidaCombustible;
use App\Http\Controllers\Controller;
use App\Models\Combustible\CombustibleMovimiento;
use App\Models\Combustible\CombustibleTanque;
use App\Models\FixedAsset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** Tanques de combustible de Splendid Farms: tarjetas con su existencia y configuración. */
class TanqueController extends Controller
{
    use PermisoCombustible;
    use ValidaCombustible;

    /** GET tanques (view) */
    public function index(): JsonResponse
    {
        $this->exigirPermiso('view');

        $tanques = CombustibleTanque::where('enterprise_id', $this->empresaSf())
            ->with(['activo' => fn ($q) => $q->withTrashed()->select('id', 'code', 'name')])
            ->orderBy('nombre')
            ->orderBy('id')
            ->get();

        $ultimos = CombustibleMovimiento::vigentes()
            ->where('enterprise_id', $this->empresaSf())
            ->whereIn('tanque_id', $tanques->pluck('id'))
            ->groupBy('tanque_id')
            ->selectRaw('tanque_id, MAX(fecha_hora) as ultimo')
            ->pluck('ultimo', 'tanque_id');

        return response()->json([
            'success' => true,
            'data' => $tanques->map(fn (CombustibleTanque $t) => $this->fila($t, $ultimos[$t->id] ?? null))->values(),
        ]);
    }

    /** POST tanques (configurar) */
    public function store(Request $request): JsonResponse
    {
        $this->exigirPermiso('configurar');

        $datos = $this->validar($request, null);
        $tanque = CombustibleTanque::create($datos + ['enterprise_id' => $this->empresaSf()])->refresh();

        return response()->json([
            'success' => true,
            'message' => 'Tanque guardado.',
            'data' => $this->fila($tanque->load('activo:id,code,name'), null),
            'advertencias' => $this->advertenciasDeActivo($datos['fixed_asset_id']),
        ], 201);
    }

    /** PUT tanques/{id} (configurar). No toca existencia, valor ni costo: eso solo lo escribe el libro. */
    public function update(Request $request, int $id): JsonResponse
    {
        $this->exigirPermiso('configurar');

        $tanque = CombustibleTanque::where('enterprise_id', $this->empresaSf())->findOrFail($id);
        $datos = $this->validar($request, $tanque);
        $tanque->update($datos);

        $ultimo = CombustibleMovimiento::vigentes()->where('tanque_id', $tanque->id)->max('fecha_hora');

        return response()->json([
            'success' => true,
            'message' => 'Tanque actualizado.',
            'data' => $this->fila($tanque->load('activo:id,code,name'), $ultimo),
            'advertencias' => array_key_exists('fixed_asset_id', $datos) ? $this->advertenciasDeActivo($tanque->fixed_asset_id) : [],
        ]);
    }

    /** @return array<string, mixed> solo los campos de configuración (nunca existencia, valor ni costo) */
    private function validar(Request $request, ?CombustibleTanque $tanque): array
    {
        // En el alta los datos básicos son obligatorios; al editar solo si vienen en la petición.
        $obligatorio = $tanque === null ? ['required'] : ['sometimes', 'required'];

        return $request->validate([
            'fixed_asset_id' => [
                ...$obligatorio, 'integer',
                Rule::exists('fixed_assets', 'id')->where('enterprise_id', $this->empresaSf())->whereNull('deleted_at'),
                Rule::unique('combustible_tanques', 'fixed_asset_id')->ignore($tanque?->id),
            ],
            'nombre' => [...$obligatorio, 'string', 'max:255'],
            'tipo_combustible' => ['sometimes', 'required', Rule::in([CombustibleTanque::TIPO_DIESEL, CombustibleTanque::TIPO_GASOLINA])],
            'capacidad_litros' => 'sometimes|nullable|numeric|min:0|max:999999999',
            'locacion' => 'sometimes|nullable|string|max:255',
            'tiene_dispensador' => 'sometimes|boolean',
            'is_active' => 'sometimes|boolean',
        ], $this->mensajesCombustible() + [
            'fixed_asset_id.exists' => 'El activo no existe o no es de Splendid Farms.',
            'fixed_asset_id.unique' => 'Ese activo ya está configurado como tanque.',
        ], $this->atributosCombustible());
    }

    /** Aviso (no bloquea) si el activo no es de la subcategoría de tanques. */
    private function advertenciasDeActivo(int $fixedAssetId): array
    {
        $activo = FixedAsset::with('subcategory:id,name')->find($fixedAssetId);
        $esperada = config('combustible.subcategoria_tanque');

        if ($activo && $activo->subcategory?->name !== $esperada) {
            return ["El activo {$activo->code} no está en la subcategoría «{$esperada}»; se guardó como tanque de todos modos."];
        }

        return [];
    }

    /** @return array<string, mixed> */
    private function fila(CombustibleTanque $t, mixed $ultimoMovimiento): array
    {
        $capacidad = $t->capacidad_litros !== null ? (float) $t->capacidad_litros : null;
        $existencia = (float) $t->existencia_litros;

        return [
            'id' => $t->id,
            'nombre' => $t->nombre,
            'fixed_asset_id' => $t->fixed_asset_id,
            'codigo_activo' => $t->activo?->code,
            'nombre_activo' => $t->activo?->name,
            'tipo_combustible' => $t->tipo_combustible,
            'capacidad_litros' => $capacidad,
            'locacion' => $t->locacion,
            'tiene_dispensador' => (bool) $t->tiene_dispensador,
            'existencia_litros' => $existencia,
            'costo_promedio' => (float) $t->costo_promedio,
            'valor_total' => (float) $t->valor_total,
            'porcentaje_llenado' => $capacidad ? round($existencia / $capacidad * 100, 1) : null,
            'ultimo_movimiento_at' => $ultimoMovimiento ? Carbon::parse($ultimoMovimiento)->toIso8601String() : null,
            'is_active' => (bool) $t->is_active,
        ];
    }
}
