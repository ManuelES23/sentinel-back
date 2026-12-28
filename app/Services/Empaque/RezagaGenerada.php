<?php

namespace App\Services\Empaque;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Rezaga generada = lo que queda en la rezaga (`cantidad_kg`) + lo que ya salió
 * (`venta_rezaga_empaque_detalles`), por la fecha de la rezaga. El desecho también
 * está en esos renglones, así que no se suma aparte lo «destruido»; una salida
 * borrada regresa sus kilos a la rezaga y borra sus renglones. En bins, lo mismo
 * con `cantidad_bins` + `bins`.
 */
class RezagaGenerada
{
    /** En el orden en que se muestran. */
    private const TIPOS = [
        'lavado' => 'Lavado',
        'hidrotermico' => 'Hidrotérmico',
        'hoja' => 'Hoja',
        'producto' => 'Producto',
        'cuarto_frio' => 'Cuarto frío',
    ];

    /**
     * @return array{kg: float, bins: int, tipos: list<array{tipo: string, nombre: string, kg: float, bins: int}>}
     */
    public function de(int $temporadaId, ?int $entityId, ?string $desde, ?string $hasta): array
    {
        $filtrar = fn (Builder $q) => $q
            ->whereNull('r.deleted_at')
            ->where('r.temporada_id', $temporadaId)
            ->when($entityId, fn ($q) => $q->where('r.entity_id', $entityId))
            ->when($desde, fn ($q) => $q->whereDate('r.fecha', '>=', $desde))
            ->when($hasta, fn ($q) => $q->whereDate('r.fecha', '<=', $hasta))
            ->groupBy('r.tipo_rezaga', 'r.subtipo_rezaga');

        $queda = $filtrar(DB::table('rezaga_empaque as r'))
            ->selectRaw('r.tipo_rezaga, r.subtipo_rezaga, COALESCE(SUM(r.cantidad_kg),0) as kg, COALESCE(SUM(r.cantidad_bins),0) as bins')
            ->get();

        $salio = $filtrar(DB::table('venta_rezaga_empaque_detalles as d')->join('rezaga_empaque as r', 'r.id', '=', 'd.rezaga_id'))
            ->selectRaw('r.tipo_rezaga, r.subtipo_rezaga, COALESCE(SUM(d.peso_kg),0) as kg, COALESCE(SUM(d.bins),0) as bins')
            ->get();

        $sumas = array_fill_keys(array_keys(self::TIPOS), ['kg' => 0.0, 'bins' => 0]);
        foreach ($queda->concat($salio) as $fila) {
            $tipo = $this->tipo($fila->tipo_rezaga, $fila->subtipo_rezaga);
            $sumas[$tipo]['kg'] += (float) $fila->kg;
            $sumas[$tipo]['bins'] += (int) $fila->bins;
        }

        $tipos = [];
        foreach (self::TIPOS as $tipo => $nombre) {
            $kg = round($sumas[$tipo]['kg'], 2);
            $bins = $sumas[$tipo]['bins'];
            if ($kg != 0 || $bins !== 0) {
                $tipos[] = compact('tipo', 'nombre', 'kg', 'bins');
            }
        }

        return [
            'kg' => round((float) array_sum(array_column($tipos, 'kg')), 2),
            'bins' => (int) array_sum(array_column($tipos, 'bins')),
            'tipos' => $tipos,
        ];
    }

    /** `produccion` se parte en hoja y producto; un tipo viejo (merma, descarte…) cae en producto. */
    private function tipo(?string $tipo, ?string $subtipo): string
    {
        if (in_array($tipo, ['lavado', 'hidrotermico', 'cuarto_frio'], true)) {
            return $tipo;
        }

        return $tipo === 'produccion' && $subtipo === 'hoja' ? 'hoja' : 'producto';
    }
}
