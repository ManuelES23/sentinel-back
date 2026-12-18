<?php

namespace App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible;

use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\Concerns\PermisoCombustible;
use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\Concerns\ValidaCombustible;
use App\Http\Controllers\Controller;
use App\Models\Combustible\CombustibleMovimiento;
use App\Models\Combustible\CombustibleTanque;
use App\Services\Combustible\LibroTanque;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Libro de movimientos de combustible: listado y captura de rellenos, traspasos y despachos,
 * edición y cancelación. Toda la lógica del libro (existencia, costo promedio, costeo agrícola)
 * vive en LibroTanque; aquí solo se valida, se acota a Splendid Farms y se arman las respuestas
 * y los avisos de capacidad (que advierten, nunca bloquean).
 */
class MovimientoController extends Controller
{
    use PermisoCombustible;
    use ValidaCombustible;

    private const TIPOS = [
        CombustibleMovimiento::TIPO_RELLENO,
        CombustibleMovimiento::TIPO_TRASPASO_SALIDA,
        CombustibleMovimiento::TIPO_TRASPASO_ENTRADA,
        CombustibleMovimiento::TIPO_DESPACHO,
    ];

    private const ORIGENES = [
        CombustibleMovimiento::ORIGEN_MANUAL,
        CombustibleMovimiento::ORIGEN_DISPENSADOR,
        CombustibleMovimiento::ORIGEN_IMPORTACION,
    ];

    private const ESTADOS = [
        CombustibleMovimiento::ESTADO_VIGENTE,
        CombustibleMovimiento::ESTADO_POR_REVISAR,
        CombustibleMovimiento::ESTADO_CANCELADO,
    ];

    public function __construct(private readonly LibroTanque $libro)
    {
    }

    /** GET movimientos (view) */
    public function index(Request $request): JsonResponse
    {
        $this->exigirPermiso('view');

        $f = $request->validate([
            'tanque_id' => 'nullable|integer',
            'tipo' => ['nullable', Rule::in(self::TIPOS)],
            'origen' => ['nullable', Rule::in(self::ORIGENES)],
            'estado' => ['nullable', Rule::in(self::ESTADOS)],
            'fixed_asset_id' => 'nullable|integer',
            'lote_id' => 'nullable|integer',
            'desde' => 'nullable|date',
            'hasta' => 'nullable|date|after_or_equal:desde',
            'q' => 'nullable|string|max:100',
            'per_page' => 'nullable|integer|min:1',
        ], $this->mensajesCombustible(), $this->atributosCombustible());

        $query = CombustibleMovimiento::where('combustible_movimientos.enterprise_id', $this->empresaSf())
            ->with($this->relaciones());

        foreach (['tanque_id', 'tipo', 'origen', 'estado', 'fixed_asset_id', 'lote_id'] as $campo) {
            if (isset($f[$campo])) {
                $query->where("combustible_movimientos.$campo", $f[$campo]);
            }
        }
        if (! empty($f['desde'])) {
            $query->where('combustible_movimientos.fecha_hora', '>=', Carbon::parse($f['desde'])->startOfDay());
        }
        if (! empty($f['hasta'])) {
            $query->where('combustible_movimientos.fecha_hora', '<=', Carbon::parse($f['hasta'])->endOfDay());
        }
        if (isset($f['q']) && trim($f['q']) !== '') {
            $texto = trim($f['q']);
            $query->where(function (Builder $q) use ($texto) {
                $this->contiene($q, [
                    'combustible_movimientos.factura_folio',
                    'combustible_movimientos.id_externo',
                    'combustible_movimientos.operador_nombre',
                    'combustible_movimientos.observaciones',
                ], $texto);
                $q->orWhereHas('operador', fn (Builder $o) => $this->contiene($o, [
                    'sf_employees.first_name', 'sf_employees.last_name', 'sf_employees.second_last_name',
                ], $texto));
            });
        }

        $pagina = $query->orderByDesc('combustible_movimientos.fecha_hora')
            ->orderByDesc('combustible_movimientos.id')
            ->paginate(min((int) ($f['per_page'] ?? 25), 100));

        $nombres = $this->nombresDeTanques();

        return response()->json([
            'success' => true,
            'data' => $pagina->getCollection()->map(fn (CombustibleMovimiento $m) => $this->fila($m, $nombres))->values(),
            'meta' => [
                'current_page' => $pagina->currentPage(),
                'last_page' => $pagina->lastPage(),
                'per_page' => $pagina->perPage(),
                'total' => $pagina->total(),
                'from' => $pagina->firstItem(),
                'to' => $pagina->lastItem(),
            ],
        ]);
    }

    /** POST movimientos/rellenos (create) */
    public function storeRelleno(Request $request): JsonResponse
    {
        $this->exigirPermiso('create');

        $d = $request->validate([
            'tanque_id' => $this->reglaTanque(),
            'fecha_hora' => $this->reglaFecha(),
            'litros' => $this->reglaLitros(),
            'importe' => 'required|numeric|min:0|max:99999999999',
            'factura_folio' => 'nullable|string|max:255',
            'proveedor' => 'nullable|string|max:255',
            'observaciones' => 'nullable|string|max:2000',
        ], $this->mensajes(), $this->atributosCombustible());

        $tanque = $this->tanque((int) $d['tanque_id']);
        $mov = $this->libro->registrarRelleno($tanque, $d, Auth::id());

        return $this->respuestaUno($mov, [$tanque->id], $mov->fecha_hora, 201);
    }

    /** POST movimientos/traspasos (create) */
    public function storeTraspaso(Request $request): JsonResponse
    {
        $this->exigirPermiso('create');

        $d = $request->validate([
            'tanque_origen_id' => $this->reglaTanque(),
            'tanque_destino_id' => array_merge($this->reglaTanque(), ['different:tanque_origen_id']),
            'fecha_hora' => $this->reglaFecha(),
            'litros' => $this->reglaLitros(),
            'observaciones' => 'nullable|string|max:2000',
        ], $this->mensajes() + [
            'tanque_destino_id.different' => 'El traspaso debe ser entre tanques distintos.',
        ], $this->atributosCombustible());

        $origen = $this->tanque((int) $d['tanque_origen_id']);
        $destino = $this->tanque((int) $d['tanque_destino_id']);
        [$salida, $entrada] = $this->libro->registrarTraspaso($origen, $destino, $d, Auth::id());

        $this->cargar($salida);
        $this->cargar($entrada);
        $nombres = $this->nombresDeTanques();

        return response()->json([
            'success' => true,
            'message' => 'Traspaso registrado.',
            'data' => ['salida' => $this->fila($salida, $nombres), 'entrada' => $this->fila($entrada, $nombres)],
            'advertencias' => $this->advertenciasDeCapacidad([$origen->id, $destino->id], $salida->fecha_hora),
        ], 201);
    }

    /** POST movimientos/despachos (create) */
    public function storeDespacho(Request $request): JsonResponse
    {
        $this->exigirPermiso('create');

        $validador = validator($request->all(), [
            'tanque_id' => $this->reglaTanque(),
            'fecha_hora' => $this->reglaFecha(),
            'litros' => $this->reglaLitros(),
            'fixed_asset_id' => $this->reglaActivo(['required']),
            'lote_id' => $this->reglaLote(),
            'es_todos' => 'nullable|boolean',
            'operador_employee_id' => $this->reglaOperador(),
            'operador_nombre' => 'nullable|string|max:255',
            'actividad' => 'nullable|string|max:255',
            'km_horas' => 'nullable|numeric|min:0|max:9999999999',
            'observaciones' => 'nullable|string|max:2000',
        ], $this->mensajes(), $this->atributosCombustible());
        $validador->after(fn (Validator $v) => $this->excluirLoteYTodos($v));
        $d = $validador->validate();

        $tanque = $this->tanque((int) $d['tanque_id']);
        $mov = $this->libro->registrarDespacho($tanque, $d, Auth::id());

        return $this->respuestaUno($mov, [$tanque->id], $mov->fecha_hora, 201);
    }

    /** PUT movimientos/{id} (edit; motivo obligatorio) */
    public function update(Request $request, int $id): JsonResponse
    {
        $this->exigirPermiso('edit');

        $mov = $this->movimiento($id);

        $validador = validator($request->all(), [
            'motivo' => 'required|string|max:255',
            'fecha_hora' => ['sometimes', ...$this->reglaFecha()],
            'litros' => ['sometimes', ...$this->reglaLitros()],
            'importe' => 'sometimes|required|numeric|min:0|max:99999999999',
            'factura_folio' => 'sometimes|nullable|string|max:255',
            'proveedor' => 'sometimes|nullable|string|max:255',
            'observaciones' => 'sometimes|nullable|string|max:2000',
            'fixed_asset_id' => ['sometimes', ...$this->reglaActivo(['required'])],
            'lote_id' => ['sometimes', ...$this->reglaLote()],
            'es_todos' => 'sometimes|nullable|boolean',
            'operador_employee_id' => ['sometimes', ...$this->reglaOperador()],
            'operador_nombre' => 'sometimes|nullable|string|max:255',
            'actividad' => 'sometimes|nullable|string|max:255',
            'km_horas' => 'sometimes|nullable|numeric|min:0|max:9999999999',
        ], $this->mensajes(), $this->atributosCombustible());
        $validador->after(fn (Validator $v) => $this->excluirLoteYTodos($v));
        $d = $validador->validate();

        // Solo cambios: el tanque y el tipo no se editan, y cada tipo acepta únicamente sus campos
        // (LibroTanque rechaza con 422 los que no le tocan).
        $motivo = $d['motivo'];
        unset($d['motivo']);
        $cambios = $d;

        // «Todos los lotes» y un lote concreto se excluyen: elegir uno limpia el otro.
        if ($mov->tipo === CombustibleMovimiento::TIPO_DESPACHO) {
            if (! empty($cambios['es_todos']) && ! array_key_exists('lote_id', $cambios)) {
                $cambios['lote_id'] = null;
            }
            if (! empty($cambios['lote_id']) && ! array_key_exists('es_todos', $cambios)) {
                $cambios['es_todos'] = false;
            }
            if (array_key_exists('es_todos', $cambios) && $cambios['es_todos'] === null) {
                $cambios['es_todos'] = false;
            }
        }

        $par = $mov->traspaso_par_id ? CombustibleMovimiento::find($mov->traspaso_par_id) : null;
        $fechaVieja = $par ? $mov->fecha_hora->min($par->fecha_hora) : $mov->fecha_hora;
        $tanques = array_filter([$mov->tanque_id, $par?->tanque_id]);

        $this->libro->editar($mov, $cambios, $motivo, (int) Auth::id());

        $mov = $this->movimiento($id);
        $parNuevo = $mov->traspaso_par_id ? CombustibleMovimiento::find($mov->traspaso_par_id) : null;
        $fechaNueva = $parNuevo ? $mov->fecha_hora->min($parNuevo->fecha_hora) : $mov->fecha_hora;

        return $this->respuestaUno($mov, $tanques, $fechaVieja->min($fechaNueva), 200, 'Movimiento actualizado.');
    }

    /** POST movimientos/{id}/cancelar (delete; motivo obligatorio) */
    public function cancelar(Request $request, int $id): JsonResponse
    {
        $this->exigirPermiso('delete');

        $mov = $this->movimiento($id);
        $d = $request->validate(['motivo' => 'required|string|max:255'], $this->mensajesCombustible(), $this->atributosCombustible());

        $par = $mov->traspaso_par_id ? CombustibleMovimiento::find($mov->traspaso_par_id) : null;
        $desde = $par ? $mov->fecha_hora->min($par->fecha_hora) : $mov->fecha_hora;
        $tanques = array_filter([$mov->tanque_id, $par?->tanque_id]);

        $this->libro->cancelar($mov, $d['motivo'], (int) Auth::id());

        return $this->respuestaUno($this->movimiento($id), $tanques, $desde, 200, 'Movimiento cancelado.');
    }

    // ------------------------------------------------------------------ apoyo

    /** Movimiento de Splendid Farms; 404 si no existe o es de otra empresa. */
    private function movimiento(int $id): CombustibleMovimiento
    {
        return CombustibleMovimiento::where('enterprise_id', $this->empresaSf())
            ->with(['tanque', ...$this->relaciones()])
            ->findOrFail($id);
    }

    private function tanque(int $id): CombustibleTanque
    {
        return CombustibleTanque::where('enterprise_id', $this->empresaSf())->findOrFail($id);
    }

    /** @return array<string, \Closure> */
    private function relaciones(): array
    {
        // withTrashed: un activo, lote o temporada borrado después sigue mostrando su nombre.
        return [
            'maquina' => fn ($q) => $q->withTrashed()->select('id', 'code', 'name'),
            'lote' => fn ($q) => $q->withTrashed()->select('id', 'nombre'),
            'temporada' => fn ($q) => $q->withTrashed()->select('id', 'nombre'),
            'operador' => fn ($q) => $q->withTrashed()->select('id', 'first_name', 'last_name', 'second_last_name'),
        ];
    }

    private function cargar(CombustibleMovimiento $m): void
    {
        $m->load($this->relaciones());
    }

    /** @return array<int, string> id del tanque => nombre */
    private function nombresDeTanques(): array
    {
        return CombustibleTanque::where('enterprise_id', $this->empresaSf())->pluck('nombre', 'id')->all();
    }

    /** @param list<int> $tanqueIds */
    private function respuestaUno(CombustibleMovimiento $mov, array $tanqueIds, Carbon $desde, int $codigo, string $mensaje = 'Movimiento registrado.'): JsonResponse
    {
        $this->cargar($mov);

        return response()->json([
            'success' => true,
            'message' => $mensaje,
            'data' => $this->fila($mov, $this->nombresDeTanques()),
            'advertencias' => $this->advertenciasDeCapacidad($tanqueIds, $desde),
        ], $codigo);
    }

    /**
     * Avisos de capacidad (no bloquean): por cada tanque con capacidad, si algún movimiento vigente
     * desde `$desde` quedó con más litros que su capacidad, un aviso con el mayor valor alcanzado.
     *
     * @param  list<int>  $tanqueIds
     * @return list<string>
     */
    private function advertenciasDeCapacidad(array $tanqueIds, Carbon $desde): array
    {
        $avisos = [];
        $tanques = CombustibleTanque::where('enterprise_id', $this->empresaSf())
            ->whereIn('id', array_unique($tanqueIds))
            ->whereNotNull('capacidad_litros')
            ->orderBy('id')
            ->get();

        foreach ($tanques as $tanque) {
            $capacidad = (float) $tanque->capacidad_litros;
            $maximo = (float) CombustibleMovimiento::vigentes()
                ->where('tanque_id', $tanque->id)
                ->where('fecha_hora', '>=', $desde->format('Y-m-d H:i:s'))
                ->max('existencia_despues');

            if ($capacidad > 0 && $maximo > $capacidad + 0.0005) {
                $avisos[] = sprintf(
                    'El tanque %s quedaría en %s L, arriba de su capacidad de %s L.',
                    $tanque->nombre,
                    $this->litros($maximo),
                    $this->litros($capacidad),
                );
            }
        }

        return $avisos;
    }

    /** 1200 → «1,200»; 1200.5 → «1,200.5» (hasta 3 decimales, sin ceros de sobra). */
    private function litros(float $valor): string
    {
        return rtrim(rtrim(number_format($valor, 3, '.', ','), '0'), '.');
    }

    /**
     * @param  array<int, string>  $nombres  id del tanque => nombre
     * @return array<string, mixed>
     */
    private function fila(CombustibleMovimiento $m, array $nombres): array
    {
        $empleado = $m->operador;

        return [
            'id' => $m->id,
            'tipo' => $m->tipo,
            'fecha_hora' => $m->fecha_hora?->toIso8601String(),
            'litros' => (float) $m->litros,
            'costo_unitario' => (float) $m->costo_unitario,
            'importe' => (float) $m->importe,
            'existencia_despues' => (float) $m->existencia_despues,
            'valor_despues' => (float) $m->valor_despues,
            'costo_promedio_despues' => (float) $m->costo_promedio_despues,
            'tanque_id' => $m->tanque_id,
            'tanque_nombre' => $nombres[$m->tanque_id] ?? null,
            'tanque_contraparte_id' => $m->tanque_contraparte_id,
            'tanque_contraparte_nombre' => $m->tanque_contraparte_id ? ($nombres[$m->tanque_contraparte_id] ?? null) : null,
            'traspaso_par_id' => $m->traspaso_par_id,
            'factura_folio' => $m->factura_folio,
            'proveedor' => $m->proveedor,
            'fixed_asset_id' => $m->fixed_asset_id,
            'maquina_nombre' => $m->maquina?->name,
            'maquina_codigo' => $m->maquina?->code,
            'lote_id' => $m->lote_id,
            'lote_nombre' => $m->lote?->nombre,
            'es_todos' => (bool) $m->es_todos,
            'temporada_id' => $m->temporada_id,
            'temporada_nombre' => $m->temporada?->nombre,
            'operador_employee_id' => $m->operador_employee_id,
            'operador_nombre' => $m->operador_nombre,
            'operador' => $empleado ? $empleado->full_name : $m->operador_nombre,
            'actividad' => $m->actividad,
            'km_horas' => $m->km_horas !== null ? (float) $m->km_horas : null,
            'vehiculo_externo' => $m->vehiculo_externo,
            'origen' => $m->origen,
            'estado' => $m->estado,
            'motivo_revision' => $m->motivo_revision,
            'cancelado_motivo' => $m->cancelado_motivo,
            'cancelado_at' => $m->cancelado_at?->toIso8601String(),
            'observaciones' => $m->observaciones,
            'created_by' => $m->created_by,
            'created_at' => $m->created_at?->toIso8601String(),
        ];
    }

    // ------------------------------------------------------------ validación

    private function mensajes(): array
    {
        return $this->mensajesCombustible() + [
            'tanque_id.exists' => 'El tanque no existe o está inactivo.',
            'tanque_origen_id.exists' => 'El tanque de origen no existe o está inactivo.',
            'tanque_destino_id.exists' => 'El tanque de destino no existe o está inactivo.',
            'fixed_asset_id.exists' => 'La máquina no existe o no es de Splendid Farms.',
            'operador_employee_id.exists' => 'El operador no existe o no es de Splendid Farms.',
            'lote_id.exists' => 'El lote no existe.',
            'fecha_hora.before_or_equal' => 'La fecha no puede ser más de un día posterior a hoy.',
        ];
    }

    /** Tanque activo de Splendid Farms. */
    private function reglaTanque(): array
    {
        return ['required', 'integer', Rule::exists('combustible_tanques', 'id')
            ->where('enterprise_id', $this->empresaSf())->where('is_active', true)];
    }

    private function reglaFecha(): array
    {
        return ['required', 'date', 'before_or_equal:' . now()->addDay()->format('Y-m-d H:i:s')];
    }

    private function reglaLitros(): array
    {
        return ['required', 'numeric', 'gt:0', 'max:999999999'];
    }

    /**
     * Máquina que recibe el despacho: activo de Splendid Farms que NO sea un tanque configurado.
     * Llenar otro tanque es un traspaso; como despacho bajaría un tanque y cobraría el combustible
     * a los lotes sin que el otro tanque reciba nada.
     *
     * @param list<string> $previas
     */
    private function reglaActivo(array $previas): array
    {
        return [...$previas, 'integer', Rule::exists('fixed_assets', 'id')
            ->where('enterprise_id', $this->empresaSf())->whereNull('deleted_at'),
            function (string $atributo, mixed $valor, \Closure $fallar) {
                if (CombustibleTanque::where('enterprise_id', $this->empresaSf())->where('fixed_asset_id', $valor)->exists()) {
                    $fallar('Para llenar otro tanque usa un traspaso');
                }
            },
        ];
    }

    private function reglaLote(): array
    {
        return ['nullable', 'integer', Rule::exists('lotes', 'id')->whereNull('deleted_at')];
    }

    private function reglaOperador(): array
    {
        return ['nullable', 'integer', Rule::exists('sf_employees', 'id')
            ->where('enterprise_id', $this->empresaSf())->whereNull('deleted_at')];
    }

    /** `lote_id` y `es_todos = true` no pueden venir juntos. */
    private function excluirLoteYTodos(Validator $v): void
    {
        $datos = $v->getData();
        if (! empty($datos['lote_id']) && filter_var($datos['es_todos'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $v->errors()->add('es_todos', 'Elige un lote o «Todos los lotes», no los dos.');
        }
    }
}
