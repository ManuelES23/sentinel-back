<?php

namespace App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque;

use App\Http\Controllers\Controller;
use App\Models\Temporada;
use App\Services\Empaque\EjecutivoEmpaque;
use App\Services\Empaque\PeriodoEmpaque;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EjecutivoEmpaqueController extends Controller
{
    public function ejecutivo(Request $request, EjecutivoEmpaque $ejecutivo): JsonResponse
    {
        [$temporada, $entityId, $periodo] = $this->filtros($request);

        return response()->json([
            'success' => true,
            'data' => $ejecutivo->resumen($temporada, $entityId, $periodo),
        ]);
    }

    public function detalle(Request $request, EjecutivoEmpaque $ejecutivo): JsonResponse
    {
        $pedido = $request->validate([
            'campo' => 'required|in:dia,productor,presentacion,calibre',
            'valor' => ['required', 'string', ...match ($request->query('campo')) {
                'dia' => ['date_format:Y-m-d'],
                'productor' => ['regex:/^(sin|[0-9]+)$/'],
                default => [],
            }],
        ]);
        [$temporada, $entityId, $periodo] = $this->filtros($request);

        return response()->json([
            'success' => true,
            'data' => $ejecutivo->detalle($temporada, $entityId, $periodo, $pedido['campo'], $pedido['valor']),
        ]);
    }

    /** @return array{0: Temporada, 1: ?int, 2: PeriodoEmpaque} */
    private function filtros(Request $request): array
    {
        $datos = $request->validate([
            'temporada_id' => 'required|integer|exists:temporadas,id',
            'entity_id' => 'nullable|integer|exists:entities,id',
            'periodo' => 'nullable|in:hoy,7d,temporada,personalizado',
            'from' => 'nullable|required_if:periodo,personalizado|date_format:Y-m-d',
            'to' => 'nullable|required_if:periodo,personalizado|date_format:Y-m-d|after_or_equal:from',
        ]);

        $temporada = Temporada::findOrFail($datos['temporada_id']);
        $entityId = isset($datos['entity_id']) ? (int) $datos['entity_id'] : null;
        $periodo = PeriodoEmpaque::resolver(
            $datos['periodo'] ?? 'hoy',
            $datos['from'] ?? null,
            $datos['to'] ?? null,
            $temporada->id,
            $entityId,
        );

        return [$temporada, $entityId, $periodo];
    }
}
