<?php

namespace App\Services\Empaque\Pestanas;

use App\Support\Empaque\EtiquetasEmpaque;
use Illuminate\Support\Collection;

/** Cortes y sumas que comparten las pestañas del dashboard de empaque. */
trait AgrupaCajas
{
    /** Las filas con `fecha` dentro del periodo; `null` es sin límite. */
    private function entre(Collection $filas, ?string $desde, ?string $hasta): Collection
    {
        return $filas->filter(fn (object $f) => ($desde === null || $f->fecha >= $desde)
            && ($hasta === null || $f->fecha <= $hasta));
    }

    /**
     * Cajas por nombre, sin distinguir mayúsculas y con la escritura que lleva más.
     *
     * @return list<array{nombre: string, cajas: int}>
     */
    private function porNombre(Collection $filas, string $campo): array
    {
        return $this->porCajas($filas
            ->groupBy(fn (object $f) => EtiquetasEmpaque::clave($f->$campo))
            ->map(fn (Collection $g) => [
                'nombre' => (string) $g->groupBy($campo)->map->sum('cajas')->sortDesc()->keys()->first(),
                'cajas' => $g->sum('cajas'),
            ]));
    }

    private function porCajas(Collection $lista): array
    {
        return $lista
            ->sort(fn (array $a, array $b) => $b['cajas'] <=> $a['cajas'] ?: strnatcasecmp($a['nombre'], $b['nombre']))
            ->values()
            ->all();
    }
}
