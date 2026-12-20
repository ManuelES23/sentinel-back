<?php

namespace App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible;

use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\Concerns\PermisoCombustible;
use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\Concerns\ValidaCombustible;
use App\Http\Controllers\Controller;
use App\Models\Combustible\CombustibleMovimiento;
use App\Models\Combustible\CombustibleReparto;
use App\Models\Combustible\CombustibleTanque;
use App\Models\Lote;
use App\Models\Temporada;
use App\Services\Combustible\RepartoCombustible;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Reparto mensual del combustible sin lote (camiones, «Todos los lotes») entre los lotes que
 * recibieron diésel directo. Las cuentas las hace RepartoCombustible; aquí solo se arma la respuesta.
 */
class RepartoController extends Controller
{
    use PermisoCombustible;
    use ValidaCombustible;

    public function __construct(private readonly RepartoCombustible $reparto) {}

    /** GET reparto?mes=YYYY-MM (view): una fila por tanque con algo por repartir o con reparto ese mes. */
    public function index(Request $request): JsonResponse
    {
        $this->exigirPermiso('view');

        $mes = $request->query('mes');
        $mes = is_string($mes) ? $mes : '';
        $this->reparto->validarFormato($mes);

        [$desde, $hasta] = $this->reparto->rango($mes);

        // Tanques que tienen despachos por repartir ese mes o un reparto de ese mes (dos consultas,
        // en lugar de calcular la propuesta de cada tanque de la empresa).
        $conDespachos = CombustibleMovimiento::porRepartir()
            ->where('combustible_movimientos.enterprise_id', $this->empresaSf())
            ->where('combustible_movimientos.fecha_hora', '>=', $desde)
            ->where('combustible_movimientos.fecha_hora', '<', $hasta)
            ->groupBy('combustible_movimientos.tanque_id')
            ->pluck('combustible_movimientos.tanque_id');
        $conReparto = CombustibleReparto::where('enterprise_id', $this->empresaSf())
            ->where('mes', $mes . '-01')
            ->pluck('tanque_id');

        $tanques = CombustibleTanque::where('enterprise_id', $this->empresaSf())
            ->whereIn('id', $conDespachos->merge($conReparto)->unique()->values())
            ->orderBy('nombre')
            ->orderBy('id')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $this->filas($tanques, $mes),
            'meta' => ['mes' => $mes, 'mes_terminado' => $this->mesTerminado($mes)],
        ]);
    }

    /** GET reparto/pendientes (view): meses terminados con despachos por repartir sin reparto, por tanque. */
    public function pendientes(): JsonResponse
    {
        $this->exigirPermiso('view');

        $inicioMesEnCurso = Carbon::now(config('app.timezone'))->startOfMonth()->format('Y-m-d H:i:s');

        $filas = CombustibleMovimiento::porRepartir()
            ->where('combustible_movimientos.enterprise_id', $this->empresaSf())
            ->whereNull('combustible_movimientos.reparto_id')
            ->where('combustible_movimientos.fecha_hora', '<', $inicioMesEnCurso)
            ->selectRaw('combustible_movimientos.tanque_id as tanque_id, SUBSTR(combustible_movimientos.fecha_hora, 1, 7) as mes, SUM(combustible_movimientos.litros) as total_litros, SUM(combustible_movimientos.importe) as total_importe, COUNT(*) as total_despachos')
            ->groupBy('combustible_movimientos.tanque_id', 'mes')
            ->orderBy('mes')
            ->orderBy('tanque_id')
            ->get();

        $nombres = CombustibleTanque::where('enterprise_id', $this->empresaSf())
            ->whereIn('id', $filas->pluck('tanque_id')->unique()->values())
            ->pluck('nombre', 'id');

        return response()->json([
            'success' => true,
            'data' => $filas->map(fn ($f) => [
                'mes' => $f->mes,
                'tanque' => ['id' => (int) $f->tanque_id, 'nombre' => $nombres[$f->tanque_id] ?? null],
                'litros' => round((float) $f->total_litros, 3),
                'importe' => round((float) $f->total_importe, 2),
                'despachos' => (int) $f->total_despachos,
            ])->values(),
        ]);
    }

    /** POST reparto {tanque_id, mes} (repartir): reparte el mes del tanque y devuelve su fila. */
    public function store(Request $request): JsonResponse
    {
        $this->exigirPermiso('repartir');

        $datos = $request->validate([
            'tanque_id' => 'required|integer',
            'mes' => 'required|string',
        ], $this->mensajesCombustible(), $this->atributosCombustible() + ['mes' => 'mes']);

        $tanque = CombustibleTanque::where('enterprise_id', $this->empresaSf())->findOrFail($datos['tanque_id']);

        // El servicio toma los candados de los tanques; aquí no se bloquea nada antes.
        $this->reparto->repartir($tanque, $datos['mes'], (int) $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => 'Reparto guardado.',
            'data' => $this->filas(collect([$tanque]), $datos['mes'])[0] ?? throw ValidationException::withMessages(['mes' => 'No se pudo armar el reparto.']),
        ]);
    }

    // ─────────────────────────── armado de la respuesta ───────────────────────────

    private function mesTerminado(string $mes): bool
    {
        return $mes < Carbon::now(config('app.timezone'))->format('Y-m');
    }

    /**
     * Una fila por tanque, en el orden recibido. Los tanques sin reparto y sin nada por repartir
     * se omiten. Los repartos, lotes, usuarios y nombres se traen en bloque.
     *
     * @param  Collection<int, CombustibleTanque>  $tanques
     * @return list<array<string, mixed>>
     */
    private function filas(Collection $tanques, string $mes): array
    {
        $repartos = CombustibleReparto::where('enterprise_id', $this->empresaSf())
            ->where('mes', $mes . '-01')
            ->whereIn('tanque_id', $tanques->pluck('id'))
            ->with(['lotes' => fn ($q) => $q->orderBy('lote_id')->orderBy('temporada_id'), 'repartidoPor:id,name'])
            ->get()
            ->keyBy('tanque_id');

        $armadas = [];
        foreach ($tanques as $tanque) {
            $propuesta = $this->reparto->propuesta($tanque, $mes);
            $reparto = $repartos->get($tanque->id);
            $propuestos = [];

            if (! $reparto && $propuesta['despachos'] === 0) {
                continue;
            }

            if ($reparto) {
                $estado = $this->reparto->desactualizado($reparto) ? 'desactualizado' : 'repartido';
                // Desactualizado: «Volver a repartir» creará los lotes de HOY, no los guardados.
                if ($estado === 'desactualizado') {
                    $propuestos = $propuesta['lotes'];
                }
                $lotes = $reparto->lotes->map(fn ($l) => [
                    'lote_id' => (int) $l->lote_id,
                    'temporada_id' => (int) $l->temporada_id,
                    'superficie' => (float) $l->superficie,
                    'fuente_superficie' => $l->fuente_superficie,
                    'litros' => (float) $l->litros,
                    'importe' => (float) $l->importe,
                ])->all();
            } else {
                $estado = $propuesta['lotes'] === [] ? 'sin_lotes' : 'por_repartir';
                $lotes = $propuesta['lotes'];
            }

            $armadas[] = compact('tanque', 'propuesta', 'reparto', 'estado', 'lotes', 'propuestos');
        }

        $loteIds = collect($armadas)->flatMap(fn ($a) => array_merge(
            array_column($a['lotes'], 'lote_id'),
            array_column($a['propuestos'], 'lote_id'),
            array_column($a['propuesta']['excluidos'], 'lote_id'),
        ))->unique()->values();
        $temporadaIds = collect($armadas)->flatMap(fn ($a) => array_merge(
            array_column($a['lotes'], 'temporada_id'),
            array_column($a['propuestos'], 'temporada_id'),
            array_column($a['propuesta']['excluidos'], 'temporada_id'),
        ))->unique()->values();

        // withTrashed: un lote o temporada borrado después sigue mostrando su nombre.
        $nombresLote = Lote::withTrashed()->whereIn('id', $loteIds)->pluck('nombre', 'id');
        $nombresTemporada = Temporada::withTrashed()->whereIn('id', $temporadaIds)->pluck('nombre', 'id');
        $lote = fn (int $id) => ['id' => $id, 'nombre' => $nombresLote[$id] ?? null];
        $temporada = fn (int $id) => ['id' => $id, 'nombre' => $nombresTemporada[$id] ?? null];

        $terminado = $this->mesTerminado($mes);

        // Renglones de lotes (los del reparto o de la propuesta); el porcentaje es sobre su propio total.
        $renglones = function (array $lotes) use ($lote, $temporada): array {
            $superficieTotal = array_sum(array_column($lotes, 'superficie'));

            return array_map(fn (array $l) => [
                'lote' => $lote($l['lote_id']),
                'temporada' => $temporada($l['temporada_id']),
                'superficie' => (float) $l['superficie'],
                'fuente_superficie' => $l['fuente_superficie'],
                'porcentaje' => $superficieTotal > 0 ? round($l['superficie'] / $superficieTotal * 100, 2) : 0.0,
                'litros' => (float) $l['litros'],
                'importe' => (float) $l['importe'],
            ], $lotes);
        };

        return array_map(function (array $a) use ($mes, $lote, $temporada, $terminado, $renglones) {
            /** @var CombustibleTanque $tanque */
            $tanque = $a['tanque'];
            $reparto = $a['reparto'];
            $propuesta = $a['propuesta'];

            return [
                'tanque' => ['id' => $tanque->id, 'nombre' => $tanque->nombre, 'locacion' => $tanque->locacion],
                'mes' => $mes,
                'estado' => $a['estado'],
                'por_repartir' => [
                    'litros' => (float) $propuesta['litros'],
                    'importe' => (float) $propuesta['importe'],
                    'despachos' => $propuesta['despachos'],
                ],
                'reparto' => $reparto ? [
                    'id' => $reparto->id,
                    'litros' => (float) $reparto->litros,
                    'importe' => (float) $reparto->importe,
                    'despachos' => (int) $reparto->despachos,
                    'repartido_at' => $reparto->repartido_at?->toIso8601String(),
                    'repartido_por' => $reparto->repartidoPor
                        ? ['id' => $reparto->repartidoPor->id, 'name' => $reparto->repartidoPor->name]
                        : null,
                ] : null,
                'lotes' => $renglones($a['lotes']),
                // Solo con estado desactualizado: los lotes que tomaría «Volver a repartir» hoy (vacío en otro caso).
                'lotes_propuestos' => $renglones($a['propuestos']),
                'excluidos' => array_map(fn (array $x) => [
                    'lote' => $lote($x['lote_id']),
                    'temporada' => $temporada($x['temporada_id']),
                    'motivo' => $x['motivo'],
                ], $propuesta['excluidos']),
                // Hay a quién repartir: la propuesta de hoy trae al menos un lote con superficie.
                'puede_repartir' => $terminado && $propuesta['lotes'] !== [],
            ];
        }, $armadas);
    }
}
