<?php

namespace App\Services\Combustible;

use Illuminate\Support\Facades\DB;

/**
 * Temporada a la que pertenece un lote en una fecha. Cuentan las filas activas de
 * `temporada_lote` cuya temporada (no borrada) cubre la fecha, sin importar si ya
 * está cerrada. Gana la de `fecha_inicio` más reciente; si hay empate arriba, o no
 * hay ninguna, se devuelve el motivo y el despacho queda por revisar.
 */
class TemporadaDeLote
{
    public const SIN_TEMPORADA = 'sin_temporada';

    public const TEMPORADAS_EMPATADAS = 'temporadas_empatadas';

    /** @return array{temporada_id: ?int, motivo: ?string} */
    public function para(int $loteId, string $fecha): array
    {
        $dia = substr($fecha, 0, 10);

        $candidatas = DB::table('temporada_lote as tl')
            ->join('temporadas as t', 't.id', '=', 'tl.temporada_id')
            ->where('tl.lote_id', $loteId)
            ->where('tl.is_active', true)
            ->whereNull('t.deleted_at')
            ->whereDate('t.fecha_inicio', '<=', $dia)
            ->whereDate('t.fecha_fin', '>=', $dia)
            ->orderByDesc('t.fecha_inicio')
            ->orderBy('t.id')
            ->get(['t.id', 't.fecha_inicio']);

        if ($candidatas->isEmpty()) {
            return ['temporada_id' => null, 'motivo' => self::SIN_TEMPORADA];
        }

        $inicio = fn ($c) => substr((string) $c->fecha_inicio, 0, 10);
        if ($candidatas->count() > 1 && $inicio($candidatas[0]) === $inicio($candidatas[1])) {
            return ['temporada_id' => null, 'motivo' => self::TEMPORADAS_EMPATADAS];
        }

        return ['temporada_id' => (int) $candidatas[0]->id, 'motivo' => null];
    }
}
