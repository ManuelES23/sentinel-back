<?php

namespace App\Services\Empaque;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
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
     * Con `$origen`, solo la rezaga cuyo proceso lo pasa.
     *
     * @return array{kg: float, bins: int, tipos: list<array{tipo: string, nombre: string, kg: float, bins: int}>}
     */
    public function de(int $temporadaId, ?int $entityId, ?string $desde, ?string $hasta, ?OrigenEmpaque $origen = null): array
    {
        $filas = $this->filas($temporadaId, $entityId, $desde, $hasta);

        return $this->resumen($origen === null ? $filas : $filas->filter(fn (object $f) => $origen->proceso($f->proceso_id)));
    }

    /**
     * Lo generado, por fecha de la rezaga, proceso y tipo: lo que queda y lo que ya salió
     * van en filas aparte.
     *
     * @return Collection<int, object{fecha: string, proceso_id: ?int, tipo: string, kg: float, bins: int}>
     */
    public function filas(int $temporadaId, ?int $entityId, ?string $desde, ?string $hasta): Collection
    {
        $filtrar = fn (Builder $q) => $q
            ->whereNull('r.deleted_at')
            ->where('r.temporada_id', $temporadaId)
            ->when($entityId, fn ($q) => $q->where('r.entity_id', $entityId))
            ->when($desde, fn ($q) => $q->whereDate('r.fecha', '>=', $desde))
            ->when($hasta, fn ($q) => $q->whereDate('r.fecha', '<=', $hasta))
            ->groupBy('r.fecha', 'r.proceso_id', 'r.tipo_rezaga', 'r.subtipo_rezaga');

        $columnas = 'r.fecha, r.proceso_id, r.tipo_rezaga, r.subtipo_rezaga';

        $queda = $filtrar(DB::table('rezaga_empaque as r'))
            ->selectRaw("$columnas, COALESCE(SUM(r.cantidad_kg),0) as kg, COALESCE(SUM(r.cantidad_bins),0) as bins")
            ->get();

        $salio = $filtrar(DB::table('venta_rezaga_empaque_detalles as d')->join('rezaga_empaque as r', 'r.id', '=', 'd.rezaga_id'))
            ->selectRaw("$columnas, COALESCE(SUM(d.peso_kg),0) as kg, COALESCE(SUM(d.bins),0) as bins")
            ->get();

        return $queda->concat($salio)->map(fn (object $f) => (object) [
            'fecha' => substr($f->fecha, 0, 10),
            'proceso_id' => $f->proceso_id === null ? null : (int) $f->proceso_id,
            'tipo' => $this->tipo($f->tipo_rezaga, $f->subtipo_rezaga),
            'kg' => (float) $f->kg,
            'bins' => (int) $f->bins,
        ]);
    }

    /**
     * Total y desglose por tipo de unas `filas`.
     *
     * @return array{kg: float, bins: int, tipos: list<array{tipo: string, nombre: string, kg: float, bins: int}>}
     */
    public function resumen(Collection $filas): array
    {
        $porTipo = $filas->groupBy('tipo');

        $tipos = [];
        foreach (self::TIPOS as $tipo => $nombre) {
            $suyas = $porTipo->get($tipo, collect());
            $kg = round((float) $suyas->sum('kg'), 2);
            $bins = (int) $suyas->sum('bins');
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
