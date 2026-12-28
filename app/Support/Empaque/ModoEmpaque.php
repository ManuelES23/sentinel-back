<?php

namespace App\Support\Empaque;

use App\Models\RecepcionEmpaque;
use App\Models\Temporada;

/**
 * En qué unidad se cuenta lo que recibe el empaque. Depende de toda la temporada
 * (no del periodo) para que la pantalla no cambie de unidad al filtrar.
 */
final class ModoEmpaque
{
    public const BINS = 'bins';

    public const CAJAS_CAMPO = 'cajas_campo';

    public const KILOS = 'kilos';

    public static function de(Temporada $temporada, ?int $entityId): string
    {
        if ($temporada->operaEnBins()) {
            return self::BINS;
        }

        // El tipo de carga con más recepciones (del empaque elegido, si hay).
        $tipo = RecepcionEmpaque::query()
            ->join('tipos_carga', 'tipos_carga.id', '=', 'recepciones_empaque.tipo_carga_id')
            ->where('recepciones_empaque.temporada_id', $temporada->id)
            ->when($entityId, fn ($q) => $q->where('recepciones_empaque.entity_id', $entityId))
            ->groupBy('tipos_carga.id', 'tipos_carga.nombre', 'tipos_carga.peso_estimado_kg')
            ->orderByRaw('COUNT(*) DESC')
            ->orderBy('tipos_carga.id')
            ->select('tipos_carga.nombre', 'tipos_carga.peso_estimado_kg')
            ->toBase()
            ->first();

        if ($tipo === null) {
            $cultivo = mb_strtolower((string) $temporada->cultivo?->nombre);

            return str_contains($cultivo, 'mango') ? self::CAJAS_CAMPO : self::BINS;
        }

        // Elote Bajío y Chihuahua reciben con el tipo «KG», de 1 kg.
        if ((float) $tipo->peso_estimado_kg <= 1) {
            return self::KILOS;
        }

        // Temporadas viejas en bins, sin el interruptor.
        return str_starts_with(mb_strtolower(trim($tipo->nombre)), 'bin') ? self::BINS : self::CAJAS_CAMPO;
    }

    /** Lo recibido en la unidad del modo: en `kilos` se muestran toneladas. */
    public static function unidades(string $modo, float $cantidad): float
    {
        return $modo === self::KILOS ? $cantidad / 1000 : $cantidad;
    }
}
