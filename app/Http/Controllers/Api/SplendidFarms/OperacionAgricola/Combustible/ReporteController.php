<?php

namespace App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible;

use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\Concerns\PermisoCombustible;
use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\Concerns\ValidaCombustible;
use App\Http\Controllers\Controller;
use App\Services\Combustible\ReporteLotesCombustible;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/** Reporte de solo lectura del combustible por temporada, lote y mes. Las cuentas las hace ReporteLotesCombustible. */
class ReporteController extends Controller
{
    use PermisoCombustible;
    use ValidaCombustible;

    /** Máximo de días entre `desde` y `hasta` (dos años con un bisiesto). */
    private const MAX_DIAS = 731;

    public function __construct(private readonly ReporteLotesCombustible $reporte) {}

    /** GET reporte-lotes?desde=&hasta=&temporada_id=&lote_id= (view). */
    public function lotes(Request $request): JsonResponse
    {
        $this->exigirPermiso('view');

        $d = $request->validate([
            'desde' => 'required|date_format:Y-m-d',
            'hasta' => 'required|date_format:Y-m-d|after_or_equal:desde',
            'temporada_id' => 'nullable|integer|min:1',
            'lote_id' => 'nullable|integer|min:1',
        ], $this->mensajesCombustible() + ['date_format' => 'El campo :attribute no es una fecha válida.'], $this->atributosCombustible() + ['temporada_id' => 'temporada']);

        $dias = Carbon::createFromFormat('Y-m-d', $d['desde'], 'UTC')->startOfDay()
            ->diffInDays(Carbon::createFromFormat('Y-m-d', $d['hasta'], 'UTC')->startOfDay());
        if ((int) abs($dias) > self::MAX_DIAS) {
            throw ValidationException::withMessages(['hasta' => 'El rango no puede ser mayor a ' . self::MAX_DIAS . ' días.']);
        }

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
}
