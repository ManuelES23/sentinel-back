<?php

namespace App\Services\Combustible;

use App\Models\Combustible\CombustibleMovimiento;
use App\Models\Combustible\CombustibleTanque;
use Illuminate\Support\Facades\DB;

/**
 * Resumen de cada tanque a partir de su libro (sin los renglones cancelados; los «por revisar» sí
 * cuentan porque bajan la existencia). Lo usan los importadores para reportar lo que dejaron.
 */
class ReporteTanques
{
    /**
     * @param  array<int, CombustibleTanque|int>  $tanques  modelos o ids
     * @return list<array{tanque: string, entradas_litros: float, salidas_litros: float, existencia: float, costo_promedio: float, negativos: int}>
     */
    public static function porTanque(array $tanques): array
    {
        $ids = collect($tanques)->map(fn ($t) => $t instanceof CombustibleTanque ? $t->id : (int) $t)->unique()->sort()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        $modelos = CombustibleTanque::whereIn('id', $ids)->get()->keyBy('id');
        $sumas = CombustibleMovimiento::whereIn('tanque_id', $ids)
            ->where('estado', '!=', CombustibleMovimiento::ESTADO_CANCELADO)
            ->groupBy('tanque_id', 'tipo')
            ->select('tanque_id', 'tipo', DB::raw('SUM(litros) as litros'))
            ->get()
            ->groupBy('tanque_id');
        $negativos = CombustibleMovimiento::whereIn('tanque_id', $ids)
            ->where('estado', '!=', CombustibleMovimiento::ESTADO_CANCELADO)
            ->where('existencia_despues', '<', 0)
            ->groupBy('tanque_id')
            ->select('tanque_id', DB::raw('COUNT(*) as total'))
            ->pluck('total', 'tanque_id');

        $entradas = [CombustibleMovimiento::TIPO_RELLENO, CombustibleMovimiento::TIPO_TRASPASO_ENTRADA];
        $reporte = [];
        foreach ($ids as $id) {
            $tanque = $modelos->get($id);
            if (! $tanque) {
                continue;
            }
            $porTipo = ($sumas->get($id) ?? collect())->pluck('litros', 'tipo');
            $reporte[] = [
                'tanque' => $tanque->nombre,
                'entradas_litros' => round((float) $porTipo->only($entradas)->sum(), 3),
                'salidas_litros' => round((float) $porTipo->except($entradas)->sum(), 3),
                'existencia' => round((float) $tanque->existencia_litros, 3),
                'costo_promedio' => round((float) $tanque->costo_promedio, 4),
                'negativos' => (int) ($negativos[$id] ?? 0),
            ];
        }

        return $reporte;
    }
}
