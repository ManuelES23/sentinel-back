<?php

namespace App\Services\Combustible;

use App\Models\Combustible\CombustibleRepartoLote;
use App\Models\Lote;
use Illuminate\Support\Facades\DB;

/**
 * Superficie de un lote en una temporada para el combustible: la sembrada en esa temporada y, si no hay, la
 * del lote. La comparten el reparto mensual (peso de cada lote) y el reporte (costo por hectárea).
 */
class SuperficieDeLote
{
    /**
     * @param  iterable<object|array{lote_id: int, temporada_id: int}>  $pares
     * @return array<string, array{superficie: ?float, fuente: ?string}> con llave `lote|temporada` (ver `llave`)
     */
    public function para(iterable $pares): array
    {
        $pares = collect($pares)->map(fn ($p) => [(int) data_get($p, 'lote_id'), (int) data_get($p, 'temporada_id')]);
        $loteIds = $pares->pluck(0)->unique()->values()->all();

        if ($loteIds === []) {
            return [];
        }

        $sembradas = DB::table('temporada_lote')
            ->whereIn('lote_id', $loteIds)
            ->where('is_active', true)
            ->groupBy('lote_id', 'temporada_id')
            ->selectRaw('lote_id, temporada_id, MAX(superficie_sembrada) as superficie')
            ->get()
            ->keyBy(fn ($f) => self::llave($f->lote_id, $f->temporada_id));

        $deLote = Lote::withTrashed()
            ->whereIn('id', $loteIds)
            ->get(['id', 'superficie', 'superficie_calculada'])
            ->keyBy('id');

        $resultado = [];
        foreach ($pares as [$loteId, $temporadaId]) {
            $llave = self::llave($loteId, $temporadaId);
            $sembrada = (float) ($sembradas->get($llave)?->superficie ?? 0);
            $efectiva = (float) ($deLote->get($loteId)?->superficie_efectiva ?? 0);

            $resultado[$llave] = match (true) {
                $sembrada > 0 => ['superficie' => round($sembrada, 4), 'fuente' => CombustibleRepartoLote::FUENTE_SEMBRADA],
                $efectiva > 0 => ['superficie' => round($efectiva, 4), 'fuente' => CombustibleRepartoLote::FUENTE_LOTE],
                default => ['superficie' => null, 'fuente' => null],
            };
        }

        return $resultado;
    }

    public static function llave(mixed $loteId, mixed $temporadaId): string
    {
        return (int) $loteId . '|' . (int) $temporadaId;
    }
}
