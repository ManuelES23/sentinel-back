<?php

namespace App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque;

use App\Services\Empaque\EjecutivoEmpaque;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EjecutivoEmpaqueController extends PestanasEmpaqueController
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
            'alcance' => 'nullable|in:periodo',
            'campo' => 'required|in:dia,productor,presentacion,calibre',
            'valor' => ['required', 'string', ...match ($request->query('campo')) {
                'dia' => ['date_format:Y-m-d'],
                'productor' => ['regex:/^(sin|[0-9]+)$/'],
                default => [],
            }],
        ]);
        [$temporada, $entityId, $periodo, $origen] = $this->filtros($request);

        return response()->json([
            'success' => true,
            'data' => $ejecutivo->detalle(
                $temporada,
                $entityId,
                $periodo,
                $pedido['campo'],
                $pedido['valor'],
                $origen,
                isset($pedido['alcance']),
            ),
        ]);
    }
}
