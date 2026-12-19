<?php

namespace App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible;

use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\Concerns\PermisoCombustible;
use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\Concerns\ValidaCombustible;
use App\Http\Controllers\Controller;
use App\Models\Combustible\CombustibleMovimiento;
use App\Models\Combustible\CombustibleTanque;
use App\Models\Combustible\CombustibleVinculoDispensador;
use App\Services\Combustible\ResolutorDispensador;
use App\Support\Combustible\ClaveExterna;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * Vínculos entre los vehículos y lotes del dispensador (por su clave externa) y las máquinas, tanques
 * y lotes del sistema. Al guardar un vínculo se aplica a las cargas que estaban esperándolo
 * (ResolutorDispensador); lo ya resuelto no cambia nunca, ni al editar ni al borrar el vínculo.
 */
class VinculoController extends Controller
{
    use PermisoCombustible;
    use ValidaCombustible;

    private const TIPOS = [CombustibleVinculoDispensador::TIPO_VEHICULO, CombustibleVinculoDispensador::TIPO_LOTE];

    public function __construct(private readonly ResolutorDispensador $resolutor)
    {
    }

    /** GET vinculos?tipo=vehiculo|lote (view): los vínculos y las claves que traen cargas sin ligar. */
    public function index(Request $request): JsonResponse
    {
        $this->exigirPermiso('view');

        $f = $request->validate(['tipo' => ['required', Rule::in(self::TIPOS)]], $this->mensajes(), $this->atributos());
        $tipo = $f['tipo'];

        $pendientes = $this->pendientes($tipo);
        $vinculos = $this->consulta($tipo)->orderBy('clave_externa')->orderBy('id')->get();
        $ligadas = $vinculos->pluck('clave_externa')->map(fn ($c) => (string) $c)->all();

        $sinLigar = collect($pendientes)
            ->reject(fn (array $p, string $clave) => in_array($clave, $ligadas, true))
            ->map(fn (array $p, string $clave) => [
                'clave_externa' => $clave,
                'nombre_externo' => $p['nombre'],
                'pendientes' => $p['total'],
            ])
            ->sortBy([['pendientes', 'desc'], ['clave_externa', 'asc']])
            ->values();

        return response()->json([
            'success' => true,
            'data' => [
                'vinculos' => $vinculos->map(fn (CombustibleVinculoDispensador $v) => $this->fila($v, $pendientes))->values(),
                'sin_ligar' => $sinLigar,
            ],
        ]);
    }

    /** POST vinculos (configurar) */
    public function store(Request $request): JsonResponse
    {
        $this->exigirPermiso('configurar');

        $tipo = $request->input('tipo');
        $clave = $request->input('clave_externa');
        if (is_string($clave) && in_array($tipo, self::TIPOS, true)) {
            // La clave del lote se guarda normalizada (como la compara el resolutor); la del vehículo, recortada.
            $limpia = $tipo === CombustibleVinculoDispensador::TIPO_LOTE ? ClaveExterna::lote($clave) : (trim($clave) === '' ? null : trim($clave));
            $request->merge(['clave_externa' => $limpia]);
        }

        $datos = $this->validar($request, $tipo, null);
        $guardado = $this->guardarYResolver(fn () => CombustibleVinculoDispensador::create($this->campos($datos['tipo'], $datos) + [
            'enterprise_id' => $this->empresaSf(),
            'tipo' => $datos['tipo'],
            'clave_externa' => $datos['clave_externa'],
            'nombre_externo' => $datos['nombre_externo'] ?? null,
            'created_by' => Auth::id(),
        ]));

        return response()->json([
            'success' => true,
            'message' => 'Vínculo guardado.',
            'data' => $guardado,
        ], 201);
    }

    /** PUT vinculos/{id} (configurar): reemplaza el destino; el tipo y la clave no se editan. */
    public function update(Request $request, int $id): JsonResponse
    {
        $this->exigirPermiso('configurar');

        $vinculo = $this->consulta(null)->findOrFail($id);
        $datos = $this->validar($request, $vinculo->tipo, $vinculo);

        $guardado = $this->guardarYResolver(function () use ($vinculo, $datos) {
            $cambios = $this->campos($vinculo->tipo, $datos);
            if (array_key_exists('nombre_externo', $datos)) {
                $cambios['nombre_externo'] = $datos['nombre_externo'];
            }
            $vinculo->update($cambios);

            return $vinculo;
        });

        return response()->json(['success' => true, 'message' => 'Vínculo actualizado.', 'data' => $guardado]);
    }

    /** DELETE vinculos/{id} (configurar): las cargas ya resueltas se quedan como están. */
    public function destroy(int $id): JsonResponse
    {
        $this->exigirPermiso('configurar');

        $this->consulta(null)->findOrFail($id)->delete();

        return response()->json(['success' => true, 'message' => 'Vínculo eliminado.']);
    }

    // ------------------------------------------------------------------ apoyo

    /** Vínculos de Splendid Farms (de un tipo o de todos), con los nombres de sus destinos. */
    private function consulta(?string $tipo)
    {
        return CombustibleVinculoDispensador::where('enterprise_id', $this->empresaSf())
            ->when($tipo !== null, fn ($q) => $q->where('tipo', $tipo))
            ->with([
                'maquina' => fn ($q) => $q->withTrashed()->select('id', 'code', 'name'),
                'tanque' => fn ($q) => $q->select('id', 'nombre'),
                'lote' => fn ($q) => $q->withTrashed()->select('id', 'nombre'),
            ]);
    }

    /**
     * Guarda, aplica el vínculo a lo que esperaba y arma la respuesta `{vinculo, resueltos}`.
     *
     * @param  \Closure(): CombustibleVinculoDispensador  $guardar
     * @return array{vinculo: array<string, mixed>, resueltos: int}
     */
    private function guardarYResolver(\Closure $guardar): array
    {
        try {
            $vinculo = $guardar();
        } catch (UniqueConstraintViolationException) {
            // Otro usuario lo creó entre la validación y el insert.
            throw ValidationException::withMessages(['clave_externa' => 'Ya existe un vínculo para esa clave.']);
        }

        $resueltos = $vinculo->tipo === CombustibleVinculoDispensador::TIPO_VEHICULO
            ? $this->resolutor->resolverVehiculo($vinculo, (int) Auth::id())
            : $this->resolutor->resolverLote($vinculo, (int) Auth::id());

        $vinculo = $this->consulta(null)->findOrFail($vinculo->id);

        return [
            'vinculo' => $this->fila($vinculo, $this->pendientes($vinculo->tipo)),
            'resueltos' => $resueltos,
        ];
    }

    /**
     * Cargas por revisar que esperan un vínculo de este tipo, por clave externa. Son exactamente las
     * que el resolutor atiende: despachos `vehiculo_sin_ligar` (clave del vehículo) o `lote_sin_ligar`
     * (clave = nombre de lote normalizado, que no se puede agrupar en SQL).
     *
     * @return array<string, array{total: int, nombre: ?string}>
     */
    private function pendientes(string $tipo): array
    {
        $base = CombustibleMovimiento::where('enterprise_id', $this->empresaSf())
            ->where('tipo', CombustibleMovimiento::TIPO_DESPACHO)
            ->where('estado', CombustibleMovimiento::ESTADO_POR_REVISAR);

        $salida = [];
        if ($tipo === CombustibleVinculoDispensador::TIPO_VEHICULO) {
            $filas = $base->where('motivo_revision', CombustibleMovimiento::MOTIVO_VEHICULO_SIN_LIGAR)
                ->whereNotNull('vehiculo_clave')
                ->groupBy('vehiculo_clave')
                ->selectRaw('vehiculo_clave as clave, COUNT(*) as total, MAX(vehiculo_externo) as nombre')
                ->get();
            foreach ($filas as $fila) {
                $salida[(string) $fila->clave] = ['total' => (int) $fila->total, 'nombre' => $fila->nombre];
            }

            return $salida;
        }

        $filas = $base->where('motivo_revision', CombustibleMovimiento::MOTIVO_LOTE_SIN_LIGAR)
            ->whereNotNull('lote_externo')
            ->groupBy('lote_externo')
            ->selectRaw('lote_externo as nombre, COUNT(*) as total')
            ->orderByDesc('total')
            ->get();
        foreach ($filas as $fila) {
            $clave = ClaveExterna::lote($fila->nombre);
            if ($clave === null) {
                continue;
            }
            $salida[$clave]['total'] = ($salida[$clave]['total'] ?? 0) + (int) $fila->total;
            // El nombre que se muestra es el más frecuente de los que normalizan a la misma clave.
            $salida[$clave]['nombre'] ??= $fila->nombre;
        }

        return $salida;
    }

    /**
     * @param  array<string, array{total: int, nombre: ?string}>  $pendientes
     * @return array<string, mixed>
     */
    private function fila(CombustibleVinculoDispensador $v, array $pendientes): array
    {
        return [
            'id' => $v->id,
            'tipo' => $v->tipo,
            'clave_externa' => (string) $v->clave_externa,
            'nombre_externo' => $v->nombre_externo,
            'destino' => $this->destino($v),
            'pendientes' => $pendientes[(string) $v->clave_externa]['total'] ?? 0,
        ];
    }

    /** @return array{tipo: string, id: ?int, nombre: ?string}|null null = vínculo sin ligar (destinos borrados) */
    private function destino(CombustibleVinculoDispensador $v): ?array
    {
        if ($v->fixed_asset_id !== null) {
            return ['tipo' => 'maquina', 'id' => (int) $v->fixed_asset_id, 'nombre' => $v->maquina?->name];
        }
        if ($v->combustible_tanque_id !== null) {
            return ['tipo' => 'tanque', 'id' => (int) $v->combustible_tanque_id, 'nombre' => $v->tanque?->nombre];
        }
        if ($v->lote_id !== null) {
            return ['tipo' => 'lote', 'id' => (int) $v->lote_id, 'nombre' => $v->lote?->nombre];
        }
        if ($v->es_todos) {
            return ['tipo' => 'todos', 'id' => null, 'nombre' => 'Todos los lotes'];
        }

        return null;
    }

    /**
     * Columnas de destino de un vínculo de este tipo (las demás quedan en null: el PUT reemplaza el destino).
     *
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    private function campos(string $tipo, array $datos): array
    {
        if ($tipo === CombustibleVinculoDispensador::TIPO_VEHICULO) {
            return [
                'fixed_asset_id' => $datos['fixed_asset_id'] ?? null,
                'combustible_tanque_id' => $datos['combustible_tanque_id'] ?? null,
                'lote_id' => null,
                'es_todos' => false,
            ];
        }

        $todos = (bool) ($datos['es_todos'] ?? false);

        return [
            'fixed_asset_id' => null,
            'combustible_tanque_id' => null,
            'lote_id' => $todos ? null : ($datos['lote_id'] ?? null),
            'es_todos' => $todos,
        ];
    }

    // ------------------------------------------------------------ validación

    /**
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validar(Request $request, mixed $tipo, ?CombustibleVinculoDispensador $existente): array
    {
        $alta = $existente === null;

        $reglas = [
            'nombre_externo' => [...($alta ? [] : ['sometimes']), 'nullable', 'string', 'max:255'],
            'fixed_asset_id' => [
                'nullable', 'integer',
                Rule::exists('fixed_assets', 'id')->where('enterprise_id', $this->empresaSf())->whereNull('deleted_at'),
                function (string $atributo, mixed $valor, \Closure $fallar) {
                    // Un tanque configurado no es una máquina: se liga como tanque (y se traspasa).
                    if (CombustibleTanque::where('enterprise_id', $this->empresaSf())->where('fixed_asset_id', $valor)->exists()) {
                        $fallar('Ese activo es un tanque; liga el vehículo al tanque, no como máquina.');
                    }
                },
            ],
            'combustible_tanque_id' => [
                'nullable', 'integer',
                Rule::exists('combustible_tanques', 'id')->where('enterprise_id', $this->empresaSf())->where('is_active', true),
                function (string $atributo, mixed $valor, \Closure $fallar) {
                    if ((int) $valor === (int) config('combustible.dispensador.tanque_id')) {
                        $fallar('El tanque del dispensador no puede ser el destino de sus propias cargas.');
                    }
                },
            ],
            'lote_id' => ['nullable', 'integer', Rule::exists('lotes', 'id')->whereNull('deleted_at')],
            'es_todos' => 'nullable|boolean',
        ];

        if ($alta) {
            $reglas += [
                'tipo' => ['required', Rule::in(self::TIPOS)],
                'clave_externa' => [
                    'required', 'string', 'max:191',
                    Rule::unique('combustible_vinculos_dispensador', 'clave_externa')
                        ->where(fn ($q) => $q->where('enterprise_id', $this->empresaSf())->where('tipo', $tipo)),
                ],
            ];
        }

        $validador = validator($request->all(), $reglas, $this->mensajes(), $this->atributos());
        $validador->after(fn (Validator $v) => $this->exigirUnDestino($v, $existente?->tipo ?? $tipo));

        return $validador->validate();
    }

    /** Vehículo: exactamente una máquina o un tanque. Lote: exactamente un lote o «todos». */
    private function exigirUnDestino(Validator $v, mixed $tipo): void
    {
        $d = $v->getData();
        $maquina = ! empty($d['fixed_asset_id']);
        $tanque = ! empty($d['combustible_tanque_id']);
        $lote = ! empty($d['lote_id']);
        $todos = filter_var($d['es_todos'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($tipo === CombustibleVinculoDispensador::TIPO_VEHICULO) {
            if ($lote || $todos) {
                $v->errors()->add($lote ? 'lote_id' : 'es_todos', 'Un vehículo se liga a una máquina o a un tanque, no a un lote.');
            }
            if ($maquina && $tanque) {
                $v->errors()->add('fixed_asset_id', 'Elige una máquina o un tanque, no los dos.');
                $v->errors()->add('combustible_tanque_id', 'Elige una máquina o un tanque, no los dos.');
            } elseif (! $maquina && ! $tanque) {
                $v->errors()->add('fixed_asset_id', 'Elige la máquina o el tanque al que se liga el vehículo.');
            }
        } elseif ($tipo === CombustibleVinculoDispensador::TIPO_LOTE) {
            if ($maquina || $tanque) {
                $v->errors()->add($maquina ? 'fixed_asset_id' : 'combustible_tanque_id', 'Un lote se liga a un lote del sistema o a «Todos los lotes», no a una máquina ni a un tanque.');
            }
            if ($lote && $todos) {
                $v->errors()->add('lote_id', 'Elige un lote o «Todos los lotes», no los dos.');
                $v->errors()->add('es_todos', 'Elige un lote o «Todos los lotes», no los dos.');
            } elseif (! $lote && ! $todos) {
                $v->errors()->add('lote_id', 'Elige el lote o «Todos los lotes» al que se liga el lote del dispensador.');
            }
        }
    }

    /** @return array<string, string> */
    private function mensajes(): array
    {
        return $this->mensajesCombustible() + [
            'clave_externa.unique' => 'Ya existe un vínculo para esa clave.',
            'clave_externa.required' => 'La clave del dispensador es obligatoria.',
            'fixed_asset_id.exists' => 'La máquina no existe o no es de Splendid Farms.',
            'combustible_tanque_id.exists' => 'El tanque no existe, está inactivo o no es de Splendid Farms.',
            'lote_id.exists' => 'El lote no existe.',
        ];
    }

    /** @return array<string, string> */
    private function atributos(): array
    {
        return $this->atributosCombustible() + [
            'tipo' => 'tipo',
            'clave_externa' => 'clave',
            'nombre_externo' => 'nombre en el dispensador',
            'combustible_tanque_id' => 'tanque',
        ];
    }
}
