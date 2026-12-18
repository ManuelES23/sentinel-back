<?php

namespace App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible;

use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\Concerns\FilaDeMovimiento;
use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\Concerns\PermisoCombustible;
use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\Concerns\ValidaCombustible;
use App\Http\Controllers\Controller;
use App\Models\Combustible\CombustibleMovimiento;
use App\Models\Combustible\CombustibleTanque;
use App\Services\Combustible\ResolutorDispensador;
use App\Services\Combustible\TemporadaDeLote;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * Bandeja de despachos «por revisar»: los que el dispensador dejó sin ligar (vehículo o lote) y los que
 * el costeo no pudo asignar a una temporada. Aquí se listan, se resuelven uno a uno o se reintentan
 * las temporadas; la lógica vive en ResolutorDispensador y LibroTanque.
 */
class PorRevisarController extends Controller
{
    use FilaDeMovimiento;
    use PermisoCombustible;
    use ValidaCombustible;

    private const MOTIVOS = [
        CombustibleMovimiento::MOTIVO_VEHICULO_SIN_LIGAR,
        CombustibleMovimiento::MOTIVO_LOTE_SIN_LIGAR,
        TemporadaDeLote::SIN_TEMPORADA,
        TemporadaDeLote::TEMPORADAS_EMPATADAS,
    ];

    private const MOTIVOS_DE_TEMPORADA = [TemporadaDeLote::SIN_TEMPORADA, TemporadaDeLote::TEMPORADAS_EMPATADAS];

    public function __construct(private readonly ResolutorDispensador $resolutor)
    {
    }

    /** GET por-revisar?motivo=&page=&per_page= (view) */
    public function index(Request $request): JsonResponse
    {
        $this->exigirPermiso('view');

        $f = $request->validate([
            'motivo' => 'nullable|string|max:50',
            'per_page' => 'nullable|integer|min:1',
        ], $this->mensajesCombustible(), $this->atributosCombustible() + ['motivo' => 'motivo']);

        $base = fn () => CombustibleMovimiento::where('combustible_movimientos.enterprise_id', $this->empresaSf())
            ->where('combustible_movimientos.tipo', CombustibleMovimiento::TIPO_DESPACHO)
            ->where('combustible_movimientos.estado', CombustibleMovimiento::ESTADO_POR_REVISAR);

        $conteos = array_fill_keys(self::MOTIVOS, 0);
        foreach ($base()->selectRaw('combustible_movimientos.motivo_revision as motivo, COUNT(*) as total')->groupBy('combustible_movimientos.motivo_revision')->get() as $fila) {
            $conteos[(string) $fila->motivo] = (int) $fila->total;
        }

        $query = $base()->with($this->relaciones());
        if (isset($f['motivo']) && $f['motivo'] !== '') {
            $query->where('combustible_movimientos.motivo_revision', $f['motivo']);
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
                'conteos' => $conteos,
            ],
        ]);
    }

    /**
     * POST por-revisar/{id}/resolver (edit): `{fixed_asset_id, lote_id?, es_todos?}` lo deja como despacho de esa
     * máquina; `{tanque_destino_id}` lo convierte en traspaso a ese tanque.
     */
    public function resolver(Request $request, int $id): JsonResponse
    {
        $this->exigirPermiso('edit');

        $mov = CombustibleMovimiento::where('enterprise_id', $this->empresaSf())->findOrFail($id);
        if ($mov->estado !== CombustibleMovimiento::ESTADO_POR_REVISAR || $mov->tipo !== CombustibleMovimiento::TIPO_DESPACHO) {
            throw ValidationException::withMessages(['movimiento' => 'Ese movimiento ya se resolvió.']);
        }

        $d = $this->validar($request);

        if (isset($d['tanque_destino_id'])) {
            $destino = ['tanque_destino_id' => (int) $d['tanque_destino_id']];
        } else {
            if (in_array($mov->motivo_revision, self::MOTIVOS_DE_TEMPORADA, true)) {
                // La máquina y el lote ya están: lo que falta es la temporada del lote, que se resuelve dándola de alta.
                throw ValidationException::withMessages(['movimiento' => 'Ese movimiento espera una temporada para su lote: da de alta la temporada y usa «Reintentar».']);
            }
            $destino = [
                'fixed_asset_id' => (int) $d['fixed_asset_id'],
                'lote_id' => isset($d['lote_id']) ? (int) $d['lote_id'] : null,
                'es_todos' => (bool) ($d['es_todos'] ?? false),
            ];
        }

        $this->resolutor->resolverUno($mov, $destino, (int) Auth::id());

        $resuelto = CombustibleMovimiento::where('enterprise_id', $this->empresaSf())->with($this->relaciones())->findOrFail($id);

        return response()->json([
            'success' => true,
            'message' => 'Movimiento resuelto.',
            'data' => $this->fila($resuelto, $this->nombresDeTanques()),
        ]);
    }

    /** POST por-revisar/reintentar (edit): vuelve a costear los que esperan una temporada. */
    public function reintentar(): JsonResponse
    {
        $this->exigirPermiso('edit');

        return response()->json(['success' => true, 'data' => $this->resolutor->reintentarTemporadas($this->empresaSf())]);
    }

    // ------------------------------------------------------------ validación

    /**
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validar(Request $request): array
    {
        $validador = validator($request->all(), [
            'fixed_asset_id' => [
                'nullable', 'integer',
                Rule::exists('fixed_assets', 'id')->where('enterprise_id', $this->empresaSf())->whereNull('deleted_at'),
                function (string $atributo, mixed $valor, \Closure $fallar) {
                    // Llenar otro tanque es un traspaso, no un despacho a una «máquina».
                    if (CombustibleTanque::where('enterprise_id', $this->empresaSf())->where('fixed_asset_id', $valor)->exists()) {
                        $fallar('Para llenar otro tanque usa «tanque de destino».');
                    }
                },
            ],
            'lote_id' => ['nullable', 'integer', Rule::exists('lotes', 'id')->whereNull('deleted_at')],
            'es_todos' => 'nullable|boolean',
            'tanque_destino_id' => [
                'nullable', 'integer',
                Rule::exists('combustible_tanques', 'id')->where('enterprise_id', $this->empresaSf())->where('is_active', true),
            ],
        ], $this->mensajesCombustible() + [
            'fixed_asset_id.exists' => 'La máquina no existe o no es de Splendid Farms.',
            'lote_id.exists' => 'El lote no existe.',
            'tanque_destino_id.exists' => 'El tanque de destino no existe o está inactivo.',
        ], $this->atributosCombustible());

        $validador->after(function (Validator $v) {
            $d = $v->getData();
            $maquina = ! empty($d['fixed_asset_id']);
            $tanque = ! empty($d['tanque_destino_id']);
            $lote = ! empty($d['lote_id']);
            $todos = filter_var($d['es_todos'] ?? false, FILTER_VALIDATE_BOOLEAN);

            if ($maquina === $tanque) {
                $v->errors()->add($maquina ? 'fixed_asset_id' : 'tanque_destino_id', $maquina
                    ? 'Elige una máquina o un tanque de destino, no los dos.'
                    : 'Indica la máquina o el tanque al que se resuelve.');
            }
            if ($tanque && ($lote || $todos)) {
                $v->errors()->add($lote ? 'lote_id' : 'es_todos', 'El lote solo se indica al resolver con una máquina.');
            }
            if ($lote && $todos) {
                $v->errors()->add('es_todos', 'Elige un lote o «Todos los lotes», no los dos.');
            }
        });

        return $validador->validate();
    }
}
