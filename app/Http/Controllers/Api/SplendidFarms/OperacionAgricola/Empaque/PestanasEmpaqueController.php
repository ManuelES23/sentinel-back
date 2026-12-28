<?php

namespace App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque;

use App\Http\Controllers\Controller;
use App\Models\Temporada;
use App\Services\Empaque\OrigenEmpaque;
use App\Services\Empaque\PeriodoEmpaque;
use Illuminate\Http\Request;

/** Las pestañas del dashboard de empaque: comparten temporada, empaque, periodo y origen. */
class PestanasEmpaqueController extends Controller
{
    /** @return array{0: Temporada, 1: ?int, 2: PeriodoEmpaque, 3: OrigenEmpaque} */
    protected function filtros(Request $request): array
    {
        $datos = $request->validate([
            'temporada_id' => 'required|integer|exists:temporadas,id',
            'entity_id' => 'nullable|integer|exists:entities,id',
            'periodo' => 'nullable|in:hoy,7d,temporada,personalizado',
            'from' => 'nullable|required_if:periodo,personalizado|date_format:Y-m-d',
            'to' => 'nullable|required_if:periodo,personalizado|date_format:Y-m-d|after_or_equal:from',
            'productor_id' => 'nullable|integer',
            'zona_cultivo_id' => 'nullable|integer',
            'lote_id' => 'nullable|integer',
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

        return [$temporada, $entityId, $periodo, OrigenEmpaque::desde($datos, $temporada->id, $entityId)];
    }
}
