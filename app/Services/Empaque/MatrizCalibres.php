<?php

namespace App\Services\Empaque;

use App\Support\Empaque\EtiquetasEmpaque;
use Illuminate\Support\Collection;

/** La tabla de calibres del dashboard de empaque: la misma en Ejecutivo y en las pestañas. */
final class MatrizCalibres
{
    /**
     * La tabla de presentación × calibre × variedad. Las etiquetas se agrupan sin
     * distinguir mayúsculas y se muestran con la escritura que lleva más cajas.
     *
     * @return array{0: array, 1: string[], 2: array} renglones, calibres y presentaciones
     */
    public static function armar(Collection $producidas, Collection $cuartoFrio, Collection $embarcadas): array
    {
        $medidas = ['producidas' => $producidas, 'cuarto_frio' => $cuartoFrio, 'embarcadas' => $embarcadas];
        $todas = collect()->concat($producidas)->concat($cuartoFrio)->concat($embarcadas);

        $escrituras = [];
        foreach (['presentacion', 'calibre', 'variedad'] as $campo) {
            $escrituras[$campo] = $todas
                ->groupBy(fn (object $f) => EtiquetasEmpaque::clave($f->$campo))
                ->map(fn (Collection $g) => (string) $g->groupBy($campo)->map->sum('cajas')->sortDesc()->keys()->first())
                ->all();
        }
        $nombre = fn (string $campo, object $f) => $escrituras[$campo][EtiquetasEmpaque::clave($f->$campo)];

        $celdas = [];
        foreach ($medidas as $medida => $filas) {
            foreach ($filas as $f) {
                $celda = [
                    'presentacion' => $nombre('presentacion', $f),
                    'calibre' => $nombre('calibre', $f),
                    'variedad' => $nombre('variedad', $f),
                ];
                $llave = implode("\0", $celda);
                $celdas[$llave] ??= $celda + ['producidas' => 0, 'cuarto_frio' => 0, 'embarcadas' => 0];
                $celdas[$llave][$medida] += $f->cajas;
            }
        }
        $celdas = collect(array_values($celdas));

        $calibres = EtiquetasEmpaque::ordenarCalibres($celdas->pluck('calibre')->unique(null, true)->values()->all());

        $presentaciones = $todas
            ->groupBy(fn (object $f) => $nombre('presentacion', $f))
            ->map(fn (Collection $g, $n) => [
                'nombre' => (string) $n,
                'kg_catalogo' => round($g->sum('kg_catalogo') / $g->sum('cajas'), 2),
                'producidas' => $celdas->whereStrict('presentacion', (string) $n)->sum('producidas'),
            ])
            ->sort(fn (array $a, array $b) => $b['producidas'] <=> $a['producidas']
                ?: strnatcasecmp($a['nombre'], $b['nombre']))
            ->values();

        $ordenPresentacion = array_flip($presentaciones->pluck('nombre')->all());
        $ordenCalibre = array_flip($calibres);
        $matriz = $celdas->sort(fn (array $a, array $b) => [$ordenPresentacion[$a['presentacion']], $ordenCalibre[$a['calibre']]]
            <=> [$ordenPresentacion[$b['presentacion']], $ordenCalibre[$b['calibre']]]
            ?: strnatcasecmp($a['variedad'], $b['variedad']))->values()->all();

        return [
            $matriz,
            $calibres,
            $presentaciones->map(fn (array $p) => ['nombre' => $p['nombre'], 'kg_catalogo' => $p['kg_catalogo']])->all(),
        ];
    }
}
