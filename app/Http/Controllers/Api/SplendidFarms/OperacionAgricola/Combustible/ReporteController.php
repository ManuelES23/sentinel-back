<?php

namespace App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible;

use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\Concerns\PermisoCombustible;
use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\Concerns\ValidaCombustible;
use App\Http\Controllers\Controller;
use App\Services\Combustible\ConsumoMaquinas;
use App\Services\Combustible\ReporteLotesCombustible;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/** Reportes de solo lectura: por temporada, lote y mes (ReporteLotesCombustible) y por máquina y por día (ConsumoMaquinas). */
class ReporteController extends Controller
{
    use PermisoCombustible;
    use ValidaCombustible;

    /** Máximo de días entre `desde` y `hasta` (dos años con un bisiesto). */
    private const MAX_DIAS = 731;

    /** Máximo de días del resumen diario. */
    private const MAX_DIAS_DIARIO = 62;

    public function __construct(private readonly ReporteLotesCombustible $reporte) {}

    /** GET reporte-lotes?desde=&hasta=&temporada_id=&lote_id= (view). */
    public function lotes(Request $request): JsonResponse
    {
        $this->exigirPermiso('view');

        $d = $this->rango($request, self::MAX_DIAS, [
            'temporada_id' => 'nullable|integer|min:1',
            'lote_id' => 'nullable|integer|min:1',
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->reporte->generar(
                $this->empresaSf(),
                $d['desde'],
                $d['hasta'],
                isset($d['temporada_id']) ? (int) $d['temporada_id'] : null,
                isset($d['lote_id']) ? (int) $d['lote_id'] : null,
            ),
            'meta' => ['desde' => $d['desde'], 'hasta' => $d['hasta']],
        ]);
    }

    /** GET maquinas?desde=&hasta= (view): cuánto cargó cada máquina, por mes y por lote. */
    public function maquinas(Request $request, ConsumoMaquinas $consumo): JsonResponse
    {
        $this->exigirPermiso('view');
        $d = $this->rango($request, self::MAX_DIAS);

        return response()->json([
            'success' => true,
            'data' => $consumo->porMaquina($this->empresaSf(), $d['desde'], $d['hasta']),
            'meta' => ['desde' => $d['desde'], 'hasta' => $d['hasta']],
        ]);
    }

    /** GET resumen-diario?desde=&hasta= (view): litros despachados por día. */
    public function diario(Request $request, ConsumoMaquinas $consumo): JsonResponse
    {
        $this->exigirPermiso('view');
        $d = $this->rango($request, self::MAX_DIAS_DIARIO);

        return response()->json([
            'success' => true,
            'data' => $consumo->porDia($this->empresaSf(), $d['desde'], $d['hasta']),
            'meta' => ['desde' => $d['desde'], 'hasta' => $d['hasta']],
        ]);
    }

    /**
     * Valida `desde` y `hasta` (más lo de `$extra`) y que no pasen de `$maximo` días.
     *
     * @param  array<string, string>  $extra
     * @return array<string, mixed>
     */
    private function rango(Request $request, int $maximo, array $extra = []): array
    {
        $d = $request->validate([
            'desde' => 'required|date_format:Y-m-d',
            'hasta' => 'required|date_format:Y-m-d|after_or_equal:desde',
        ] + $extra, $this->mensajesCombustible() + ['date_format' => 'El campo :attribute no es una fecha válida.'], $this->atributosCombustible() + ['temporada_id' => 'temporada']);

        $dias = Carbon::createFromFormat('Y-m-d', $d['desde'], 'UTC')->startOfDay()
            ->diffInDays(Carbon::createFromFormat('Y-m-d', $d['hasta'], 'UTC')->startOfDay());
        if ((int) abs($dias) > $maximo) {
            throw ValidationException::withMessages(['hasta' => "El rango no puede ser mayor a {$maximo} días."]);
        }

        return $d;
    }
}
