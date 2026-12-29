<?php

namespace App\Services\Empaque\Pestanas;

use App\Models\Temporada;
use App\Services\Empaque\MatrizCalibres;
use App\Services\Empaque\OrigenEmpaque;
use App\Services\Empaque\PartesDePallets;
use App\Services\Empaque\PeriodoEmpaque;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pestaña «Embarques» del dashboard de empaque. Cajas, pallets y kilos salen de las mismas
 * filas que «embarcadas» de Ejecutivo y son del empaque que cargó cada renglón; `embarques`
 * y `manifiestos` son del empaque que cierra. Sin cancelados ni borrados.
 *
 * Con un filtro de origen, los embarques que cuentan son los que llevan fruta suya.
 */
class EmbarquesEmpaque
{
    use AgrupaCajas;

    private const DESTINO_POR_MANIFIESTO = [
        'TX' => 'Texas (según manifiesto)',
        'NG' => 'Nogales (según manifiesto)',
    ];

    /**
     * @return array{periodo: array, sin_origen: ?array{cajas: int}, datos: array}
     */
    public function de(Temporada $t, ?int $entityId, PeriodoEmpaque $p, OrigenEmpaque $origen): array
    {
        $partes = PartesDePallets::deTemporada($t->id);
        $suyas = fn (Collection $filas): Collection => $filas->filter(fn (object $f) => $origen->proceso($f->proceso_id));

        $delPeriodo = $partes->embarcadas($entityId, $p->desde, $p->hasta);
        $filas = $suyas($delPeriodo);
        $embarques = $this->embarques($t->id);

        $cerrados = $this->entre($embarques, $p->desde, $p->hasta)
            ->when($entityId, fn (Collection $c) => $c->where('entity_id', $entityId));
        if ($origen->activo()) {
            // La fruta pudo cargarse en otro empaque: se buscan las filas de todos.
            $conFruta = $suyas($partes->embarcadas(null, $p->desde, $p->hasta))->pluck('embarque_id')->flip();
            $cerrados = $cerrados->filter(fn (object $e) => $conFruta->has($e->id));
        }

        // Cada fila con el consignatario y el destino de su embarque.
        $conEncabezado = $filas->map(fn (object $f) => (object) [
            'consignatario' => $embarques[$f->embarque_id]->consignatario,
            'destino' => $embarques[$f->embarque_id]->destino,
            'cajas' => $f->cajas,
        ]);

        [$matriz, $calibres, $presentaciones] = MatrizCalibres::armar(collect(), collect(), $filas);
        $fuera = $origen->activo()
            ? $delPeriodo->reject(fn (object $f) => $origen->tieneOrigen($f->proceso_id))->sum('cajas')
            : 0;

        return [
            'periodo' => $p->aArregloDeTemporada($t->id, $entityId, $partes),
            'sin_origen' => $fuera ? ['cajas' => $fuera] : null,
            'datos' => [
                'cifras' => $this->sumas($filas) + [
                    'embarques' => $cerrados->count(),
                    'pallets' => $this->pallets($filas),
                    'manifiestos' => $this->manifiestos($cerrados),
                    'kilos' => round($filas->sum('kg'), 2),
                    'anterior' => $p->comparado === null ? null : [
                        'cajas' => $suyas($partes->embarcadas($entityId, $p->comparado['desde'], $p->comparado['hasta']))->sum('cajas'),
                    ],
                ],
                'por_dia' => $this->porDia($filas, $cerrados),
                'matriz' => $matriz,
                'calibres' => $calibres,
                'presentaciones' => $presentaciones,
                'consignatarios' => $this->porNombre($conEncabezado, 'consignatario'),
                'destinos' => $this->porNombre($conEncabezado, 'destino'),
                'lista' => $this->lista($filas, $embarques),
            ],
        ];
    }

    /** Los embarques vigentes de la temporada, de todos los empaques, por id. */
    private function embarques(int $temporadaId): Collection
    {
        return DB::table('embarques_empaque as e')
            ->leftJoin('destinos_embarque as de', 'de.id', '=', 'e.destino_embarque_id')
            ->where('e.temporada_id', $temporadaId)
            ->whereNull('e.deleted_at')
            ->where('e.status', '<>', 'cancelado')
            ->get([
                'e.id', 'e.entity_id', 'e.fecha_embarque', 'e.folio_embarque', 'e.manifiesto',
                'e.consigne_nombre', 'e.cliente', 'e.destino', 'de.nombre as destino_catalogo',
                'e.tipo_venta', 'e.status',
            ])
            ->map(fn (object $e) => (object) [
                'id' => (int) $e->id,
                'entity_id' => (int) $e->entity_id,
                'fecha' => substr($e->fecha_embarque, 0, 10),
                'folio' => $e->folio_embarque,
                'manifiesto' => $e->manifiesto,
                'consignatario' => trim((string) $e->consigne_nombre) ?: trim((string) $e->cliente) ?: 'Sin consignatario',
                'destino' => $this->destino($e),
                'tipo_venta' => $e->tipo_venta,
                'status' => $e->status,
            ])
            ->keyBy('id');
    }

    /**
     * El capturado; si no lo hay (embarques de antes del catálogo de destinos), el que dice el
     * número de manifiesto: «SFA-030 TX» o «SFA-028 NG». La ciudad del consignatario no sirve:
     * es la de su domicilio, no la de adonde fue el tráiler.
     */
    private function destino(object $e): string
    {
        $capturado = trim((string) $e->destino_catalogo) ?: trim((string) $e->destino);
        if ($capturado !== '') {
            return $capturado;
        }

        return preg_match('/\d[\s-]*(TX|NG)$/i', trim((string) $e->manifiesto), $m) === 1
            ? self::DESTINO_POR_MANIFIESTO[strtoupper($m[1])]
            : 'Sin destino';
    }

    /** Números de manifiesto distintos, como los cuenta la pantalla de Embarques. */
    private function manifiestos(Collection $embarques): int
    {
        return $embarques->map(fn (object $e) => trim((string) $e->manifiesto))->filter(fn (string $m) => $m !== '')->unique()->count();
    }

    /** @return array{cajas: int, exportacion: int, nacional: int} */
    private function sumas(Collection $filas): array
    {
        return [
            'cajas' => $filas->sum('cajas'),
            'exportacion' => $filas->where('destino', 'exportacion')->sum('cajas'),
            'nacional' => $filas->where('destino', 'nacional')->sum('cajas'),
        ];
    }

    private function pallets(Collection $filas): int
    {
        return $filas->unique('produccion_id')->count();
    }

    private function porDia(Collection $filas, Collection $cerrados): array
    {
        $porFecha = $filas->groupBy('fecha');
        $embarques = $cerrados->countBy('fecha');

        return $porFecha->keys()->merge($embarques->keys())->unique()->sort()
            ->map(function (string $fecha) use ($porFecha, $embarques) {
                $delDia = $porFecha->get($fecha, collect());
                ['exportacion' => $exportacion, 'nacional' => $nacional] = $this->sumas($delDia);

                return [
                    'fecha' => $fecha,
                    'exportacion' => $exportacion,
                    'nacional' => $nacional,
                    'embarques' => $embarques->get($fecha, 0),
                    'pallets' => $this->pallets($delDia),
                    'kilos' => round($delDia->sum('kg'), 2),
                ];
            })
            ->values()
            ->all();
    }

    /** Los embarques con fruta en las filas, del más nuevo al más viejo. */
    private function lista(Collection $filas, Collection $embarques): array
    {
        return $filas->groupBy('embarque_id')
            ->map(function (Collection $g, int $id) use ($embarques) {
                $e = $embarques[$id];

                return [
                    'id' => $id,
                    'fecha' => $e->fecha,
                    'folio' => $e->folio,
                    'manifiesto' => $e->manifiesto,
                    'consignatario' => $e->consignatario,
                    'destino' => $e->destino,
                    'tipo_venta' => $e->tipo_venta,
                    'pallets' => $this->pallets($g),
                    'cajas' => $g->sum('cajas'),
                    'kilos' => round($g->sum('kg'), 2),
                    'status' => $e->status,
                ];
            })
            ->sort(fn (array $a, array $b) => [$b['fecha'], $b['id']] <=> [$a['fecha'], $a['id']])
            ->values()
            ->all();
    }
}
