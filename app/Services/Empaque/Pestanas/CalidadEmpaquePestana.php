<?php

namespace App\Services\Empaque\Pestanas;

use App\Models\RecepcionEmpaque;
use App\Models\Temporada;
use App\Services\Empaque\OrigenEmpaque;
use App\Services\Empaque\PeriodoEmpaque;
use App\Support\Empaque\EtiquetasEmpaque;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pestaña «Calidad» del dashboard de empaque. La unidad es el muestreo, por su fecha de
 * evaluación; su % es el del encabezado (con el ajuste de cuarto frío), como en Ejecutivo.
 * Su origen son las recepciones de sus muestras y la recepción evaluada: con un filtro
 * cuenta si alguna pasa, y de sus muestras se suman solo las que pasan. Lo no capturado es
 * `null`, nunca 0.
 */
class CalidadEmpaquePestana
{
    private const TIPOS = ['recepcion' => 'Recepción', 'empacadores' => 'Empacadores', 'empacado' => 'Empacado'];

    /**
     * @return array{sin_origen: ?array{cantidad: int}, datos: array}
     */
    public function de(Temporada $t, ?int $entityId, PeriodoEmpaque $p, OrigenEmpaque $origen): array
    {
        $todos = $this->muestreos($t->id, $entityId, $p);
        $muestras = $this->muestras($todos->pluck('id')->all())->groupBy('calidad_id');
        $recepciones = $this->recepciones(
            $t->id,
            $todos->pluck('evaluada_id')->merge($muestras->flatten(1)->pluck('recepcion_id'))->filter()->unique(),
        );

        $muestreos = $todos->map(function (object $m) use ($muestras, $recepciones, $origen) {
            $evaluada = $recepciones->has($m->evaluada_id) ? $m->evaluada_id : null;
            $suyas = $muestras->get($m->id, collect())->each(function (object $x) use ($recepciones, $evaluada) {
                $x->origen = $recepciones->has($x->recepcion_id) ? $x->recepcion_id : $evaluada;
            });
            $pasan = $suyas->filter(fn (object $x) => $origen->recepcion($x->origen));

            $m->origenes = $suyas->pluck('origen')->push($evaluada)->filter()->unique()->values();
            $m->pasa = ! $origen->activo() || $m->origenes->contains(fn (int $id) => $origen->recepcion($id));
            $m->suyas = $pasan;
            // Sin filtro (o sin renglones que repartir), el total anotado en el encabezado.
            $m->muestra = ! $origen->activo() || $suyas->isEmpty() ? $m->muestra : (int) $pasan->sum('muestra');

            return $m;
        });

        $contados = $muestreos->where('pasa', true)->values();

        return [
            'sin_origen' => $this->sinOrigen($muestreos, $origen),
            'datos' => [
                'cifras' => $contados->isEmpty() ? null : $this->cifras($contados),
                'tipos' => $this->tipos($contados),
                'por_dia' => $this->porDia($contados),
                'productores' => $this->productores($contados, $recepciones, $origen),
                'empacadores' => $this->empacadores($contados),
                'lista' => $contados
                    ->sort(fn (object $a, object $b) => [$b->fecha, $b->id] <=> [$a->fecha, $a->id])
                    ->map(fn (object $m) => [
                        'id' => $m->id,
                        'fecha' => $m->fecha,
                        'folio' => $m->folio,
                        'tipo' => $m->tipo,
                        'responsable' => $m->responsable,
                        'muestra' => $m->muestra,
                        'cumple' => $m->cumple === null ? null : round($m->cumple, 1),
                        'resultado' => $m->resultado,
                    ])
                    ->values()
                    ->all(),
            ],
        ];
    }

    private function muestreos(int $temporadaId, ?int $entityId, PeriodoEmpaque $p): Collection
    {
        $recepcion = (new RecepcionEmpaque)->getMorphClass();

        return DB::table('calidad_empaque')
            ->whereNull('deleted_at')
            ->where('temporada_id', $temporadaId)
            ->when($entityId, fn ($q) => $q->where('entity_id', $entityId))
            ->when($p->desde, fn ($q) => $q->whereDate('fecha_evaluacion', '>=', $p->desde))
            ->when($p->hasta, fn ($q) => $q->whereDate('fecha_evaluacion', '<=', $p->hasta))
            ->get([
                'id', 'fecha_evaluacion', 'folio_evaluacion', 'tipo_evaluacion', 'responsable', 'resultado',
                'tamano_muestra_total', 'porcentaje_cumple', 'evaluable_type', 'evaluable_id',
            ])
            ->map(fn (object $m) => (object) [
                'id' => (int) $m->id,
                'fecha' => substr($m->fecha_evaluacion, 0, 10),
                'folio' => $m->folio_evaluacion,
                'tipo' => $m->tipo_evaluacion,
                'responsable' => trim((string) $m->responsable) ?: null,
                'resultado' => $m->resultado,
                'muestra' => $m->tamano_muestra_total === null ? null : (int) $m->tamano_muestra_total,
                'cumple' => $m->porcentaje_cumple === null ? null : (float) $m->porcentaje_cumple,
                'evaluada_id' => $m->evaluable_type === $recepcion && $m->evaluable_id !== null ? (int) $m->evaluable_id : null,
            ]);
    }

    private function muestras(array $muestreoIds): Collection
    {
        return DB::table('calidad_empaque_muestras as x')
            ->leftJoin('employees as e', 'e.id', '=', 'x.empleado_id')
            ->whereIn('x.calidad_id', $muestreoIds)
            ->orderBy('x.id')
            ->get([
                'x.calidad_id', 'x.recepcion_id', 'x.empleado_id', 'x.empacador_nombre', 'x.muestra',
                'x.porcentaje_cumple', 'e.first_name', 'e.last_name', 'e.second_last_name',
            ])
            ->map(fn (object $x) => (object) [
                'calidad_id' => (int) $x->calidad_id,
                'recepcion_id' => $x->recepcion_id === null ? null : (int) $x->recepcion_id,
                'empleado_id' => $x->empleado_id === null ? null : (int) $x->empleado_id,
                'empleado' => trim(implode(' ', array_filter([$x->first_name, $x->last_name, $x->second_last_name]))),
                'empacador' => trim((string) $x->empacador_nombre),
                'muestra' => (int) $x->muestra,
                'cumple' => $x->porcentaje_cumple === null ? null : (float) $x->porcentaje_cumple,
            ]);
    }

    /** Recepciones vigentes de la temporada entre las pedidas, con su productor, por id. */
    private function recepciones(int $temporadaId, Collection $ids): Collection
    {
        return DB::table('recepciones_empaque as r')
            ->leftJoin('productores as pd', 'pd.id', '=', 'r.productor_id')
            ->where('r.temporada_id', $temporadaId)
            ->whereNull('r.deleted_at')
            ->whereIn('r.id', $ids->values()->all())
            ->get(['r.id', 'pd.id as productor_id', 'pd.nombre', 'pd.apellido'])
            ->keyBy('id');
    }

    private function sinOrigen(Collection $muestreos, OrigenEmpaque $origen): ?array
    {
        if (! $origen->activo()) {
            return null;
        }

        $cantidad = $muestreos->filter(fn (object $m) => $m->origenes->isEmpty())->count();

        return $cantidad === 0 ? null : compact('cantidad');
    }

    private function cifras(Collection $muestreos): array
    {
        return [
            'cumple' => $this->promedio($muestreos),
            'muestreos' => $muestreos->count(),
            'muestras' => $this->muestrasDe($muestreos),
        ];
    }

    private function tipos(Collection $muestreos): array
    {
        $orden = array_keys(self::TIPOS);

        return $muestreos->groupBy('tipo')
            ->sortBy(fn (Collection $g, string $tipo) => array_search($tipo, $orden))
            ->map(fn (Collection $g, string $tipo) => ['tipo' => $tipo, 'nombre' => self::TIPOS[$tipo] ?? $tipo]
                + $this->cifras($g))
            ->values()
            ->all();
    }

    private function porDia(Collection $muestreos): array
    {
        return $muestreos->groupBy('fecha')
            ->sortKeys()
            ->map(fn (Collection $g, string $fecha) => [
                'fecha' => $fecha,
                'recepcion' => $this->promedio($g->where('tipo', 'recepcion')),
                'empacadores' => $this->promedio($g->where('tipo', 'empacadores')),
                'muestras' => $this->muestrasDe($g),
            ])
            ->values()
            ->all();
    }

    /** Las evaluaciones de recepción donde cada productor tiene fruta; una mezclada cuenta para todos. */
    private function productores(Collection $muestreos, Collection $recepciones, OrigenEmpaque $origen): array
    {
        $filas = $muestreos->where('tipo', 'recepcion')->flatMap(fn (object $m) => $m->origenes
            ->filter(fn (int $id) => $origen->recepcion($id))
            ->map(fn (int $id) => $recepciones->get($id))
            ->whereNotNull('productor_id')
            ->unique('productor_id')
            ->map(fn (object $r) => (object) [
                'id' => (int) $r->productor_id,
                'nombre' => trim($r->nombre.' '.$r->apellido),
                'cumple' => $m->cumple,
            ]));

        return $this->dePeorAMejor($filas->groupBy('id')->map(fn (Collection $g, int $id) => [
            'id' => $id,
            'nombre' => $g->first()->nombre,
            'cumple' => $this->promedio($g),
            'muestreos' => $g->count(),
        ]));
    }

    /** Por empleado y, sin él, por el nombre anotado. */
    private function empacadores(Collection $muestreos): array
    {
        return $this->dePeorAMejor($muestreos->where('tipo', 'empacadores')
            ->flatMap(fn (object $m) => $m->suyas)
            ->groupBy(fn (object $x) => $x->empleado_id !== null
                ? 'e'.$x->empleado_id
                : 'n'.EtiquetasEmpaque::clave($x->empacador))
            ->map(function (Collection $g) {
                $x = $g->first();
                $nombre = $x->empleado_id !== null && $x->empleado !== ''
                    ? $x->empleado
                    // La escritura que lleva más muestras.
                    : (string) $g->groupBy('empacador')->map->sum('muestra')->sortDesc()->keys()->first();

                return [
                    'nombre' => $nombre !== '' ? $nombre : 'Sin empacador',
                    'cumple' => $this->promedio($g),
                    'muestras' => (int) $g->sum('muestra'),
                ];
            }));
    }

    /** Sin % van al final. */
    private function dePeorAMejor(Collection $lista): array
    {
        return $lista
            ->sort(fn (array $a, array $b) => [$a['cumple'] === null, $a['cumple']] <=> [$b['cumple'] === null, $b['cumple']]
                ?: strnatcasecmp($a['nombre'], $b['nombre']))
            ->values()
            ->all();
    }

    /** Promedio de los % capturados; `null` si no hay ninguno. */
    private function promedio(Collection $filas): ?float
    {
        $pct = $filas->pluck('cumple')->reject(fn (?float $v) => $v === null);

        return $pct->isEmpty() ? null : round((float) $pct->avg(), 1);
    }

    private function muestrasDe(Collection $muestreos): ?int
    {
        $muestras = $muestreos->pluck('muestra')->reject(fn (?int $v) => $v === null);

        return $muestras->isEmpty() ? null : (int) $muestras->sum();
    }
}
