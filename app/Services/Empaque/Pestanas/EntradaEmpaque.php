<?php

namespace App\Services\Empaque\Pestanas;

use App\Models\Temporada;
use App\Services\Empaque\OrigenEmpaque;
use App\Services\Empaque\PeriodoEmpaque;
use App\Support\Empaque\ModoEmpaque;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pestaña «Entrada» del dashboard de empaque. Lee una vez las recepciones de la temporada
 * con sus procesos; las cifras y los desgloses son del periodo, y «en qué va la fruta»
 * es de toda la temporada.
 */
class EntradaEmpaque
{
    /** Balance de lo recibido, en el orden del recorrido. */
    private const ETAPAS = [
        'por_pasar' => 'Por pasar a proceso',
        'lavando' => 'Lavando',
        'lavado' => 'Lavado',
        'hidrotermico' => 'Hidrotérmico',
        'enfriando' => 'Enfriando',
        'listo_produccion' => 'Listo para producción',
        'en_proceso' => 'En línea',
        'empacado' => 'Ya empacado',
    ];

    /** Solo se muestran si el empaque usa hidrotérmico o hay algo en ellas. */
    private const DE_LAVADO = ['lavando', 'lavado', 'hidrotermico', 'enfriando'];

    public function de(Temporada $t, ?int $entityId, PeriodoEmpaque $p, OrigenEmpaque $origen): array
    {
        $modo = ModoEmpaque::de($t, $entityId);
        $todas = $this->recepciones($t->id, $entityId)->filter(fn (object $r) => $origen->recepcion($r->id));
        $this->repartir($todas, $this->procesos($t->id, $entityId));

        $delPeriodo = $this->entre($todas, $p->desde, $p->hasta);
        $recibido = $this->cantidad($modo, $delPeriodo);
        // El balance es de toda la temporada y sin las rechazadas.
        $aceptadas = $todas->where('rechazada', false);

        return [
            'cifras' => [
                'recibido' => $recibido,
                'recepciones' => $delPeriodo->count(),
                'productores' => $delPeriodo->pluck('productor_id')->filter()->unique()->count(),
                'promedio' => $delPeriodo->isEmpty() ? null : round($recibido / $delPeriodo->count(), 2),
                'kilos' => round($delPeriodo->sum('kilos'), 2),
                'bascula_pct' => $delPeriodo->isEmpty()
                    ? null
                    : round($delPeriodo->where('con_bascula', true)->count() * 100 / $delPeriodo->count(), 2),
                'anterior' => $p->comparado === null ? null : [
                    'recibido' => $this->cantidad($modo, $this->entre($todas, $p->comparado['desde'], $p->comparado['hasta'])),
                ],
            ],
            'por_dia' => $delPeriodo->groupBy('fecha')
                ->sortKeys()
                ->map(fn (Collection $g, string $fecha) => [
                    'fecha' => $fecha,
                    'cantidad' => $this->cantidad($modo, $g),
                    'recepciones' => $g->count(),
                    'kilos' => round($g->sum('kilos'), 2),
                ])
                ->values()
                ->all(),
            'etapas' => $this->etapas($modo, $aceptadas, $this->usaHidrotermico($t->id, $entityId)),
            // Lo que suman las etapas, más `rechazado`, es todo lo recibido en la temporada.
            'balance' => [
                'excedente' => $this->unidades($modo, $aceptadas->sum('excedente')),
                'rechazado' => $this->cantidad($modo, $todas->where('rechazada', true)),
            ],
            'por' => [
                'productor' => $this->por($modo, $delPeriodo, 'productor'),
                'zona' => $this->por($modo, $delPeriodo, 'zona'),
                'lote' => $this->por($modo, $delPeriodo, 'lote'),
                'variedad' => $this->por($modo, $delPeriodo, 'variedad'),
            ],
            'lista' => $delPeriodo
                ->sort(fn (object $a, object $b) => [$b->fecha, $b->id] <=> [$a->fecha, $a->id])
                ->map(fn (object $r) => [
                    'id' => $r->id,
                    'fecha' => $r->fecha,
                    'folio' => $r->folio,
                    'productor' => $r->productor,
                    'lote' => $r->lote,
                    'cantidad' => $this->unidades($modo, $r->cantidad),
                    'kilos' => round($r->kilos, 2),
                    'etapa' => $this->dondeVa($r),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Recepciones de la temporada, rechazadas incluidas (cuentan como recibidas, igual que
     * en Ejecutivo). La variedad es la de la etapa, la salida de campo o la recepción, en
     * ese orden, como en la pantalla de Proceso.
     */
    private function recepciones(int $temporadaId, ?int $entityId): Collection
    {
        $variedad = fn (string $alias, string $de) => fn ($join) => $join
            ->on("{$alias}.id", '=', "{$de}.variedad_id")
            ->whereNull("{$alias}.deleted_at");

        return DB::table('recepciones_empaque as r')
            ->leftJoin('productores as pd', 'pd.id', '=', 'r.productor_id')
            ->leftJoin('lotes as l', 'l.id', '=', 'r.lote_id')
            ->leftJoin('zonas_cultivo as z', 'z.id', '=', DB::raw('COALESCE(r.zona_cultivo_id, l.zona_cultivo_id)'))
            ->leftJoin('etapas as et', fn ($join) => $join->on('et.id', '=', 'r.etapa_id')->whereNull('et.deleted_at'))
            ->leftJoin('salidas_campo_cosecha as s', 's.id', '=', 'r.salida_campo_id')
            ->leftJoin('variedades as ve', $variedad('ve', 'et'))
            ->leftJoin('variedades as vs', $variedad('vs', 's'))
            ->leftJoin('variedades as vr', $variedad('vr', 'r'))
            ->where('r.temporada_id', $temporadaId)
            ->whereNull('r.deleted_at')
            ->when($entityId, fn ($q) => $q->where('r.entity_id', $entityId))
            ->select([
                'r.id', 'r.folio_recepcion', 'r.fecha_recepcion', 'r.status',
                'r.cantidad_recibida', 'r.peso_recibido_kg', 'r.peso_bascula',
                'r.productor_id', 'pd.nombre as productor_nombre', 'pd.apellido as productor_apellido',
                'r.lote_id', 'l.nombre as lote', 'z.id as zona_id', 'z.nombre as zona',
            ])
            ->selectRaw('COALESCE(ve.id, vs.id, vr.id) as variedad_id, COALESCE(ve.nombre, vs.nombre, vr.nombre) as variedad')
            ->get()
            ->map(fn (object $r) => (object) [
                'id' => (int) $r->id,
                'folio' => $r->folio_recepcion,
                'fecha' => substr($r->fecha_recepcion, 0, 10),
                'rechazada' => $r->status === 'rechazada',
                'cantidad' => (int) $r->cantidad_recibida,
                'con_bascula' => (float) $r->peso_bascula > 0,
                'kilos' => (float) ($r->peso_bascula > 0 ? $r->peso_bascula : $r->peso_recibido_kg),
                'productor_id' => $r->productor_id,
                'productor' => trim($r->productor_nombre.' '.$r->productor_apellido) ?: 'Sin productor',
                'lote_id' => $r->lote_id,
                'lote' => $r->lote ?? 'Sin lote',
                'zona_id' => $r->zona_id,
                'zona' => $r->zona ?? 'Sin zona',
                'variedad_id' => $r->variedad_id,
                'variedad' => $r->variedad ?? 'Sin variedad',
            ]);
    }

    /** Procesos de las recepciones de la temporada, sumados por recepción y estado. */
    private function procesos(int $temporadaId, ?int $entityId): Collection
    {
        return DB::table('proceso_empaque as pr')
            ->join('recepciones_empaque as r', 'r.id', '=', 'pr.recepcion_id')
            ->where('r.temporada_id', $temporadaId)
            ->whereNull('r.deleted_at')
            ->whereNull('pr.deleted_at')
            ->when($entityId, fn ($q) => $q->where('r.entity_id', $entityId))
            ->groupBy('pr.recepcion_id', 'pr.status')
            ->selectRaw('pr.recepcion_id, pr.status, COUNT(*) as registros,
                SUM(pr.cantidad_entrada) as entrada,
                SUM(CASE WHEN pr.cantidad_entrada > pr.cantidad_disponible
                    THEN pr.cantidad_entrada - pr.cantidad_disponible ELSE 0 END) as consumido')
            ->get()
            ->groupBy('recepcion_id');
    }

    /**
     * Pone a cada recepción su balance (`partes` y `registros` por etapa), con la cuenta de
     * `ProcesoEmpaqueController::pisoFromRecepciones`: lo que está en una etapa aparta todo
     * lo que entró; lo procesado, solo lo consumido; el resto sigue por pasar.
     *
     * Las partes nunca suman más que lo recibido: se llenan primero las etapas activas y
     * luego lo empacado, y lo que ya no cabe queda en `excedente`.
     */
    private function repartir(Collection $recepciones, Collection $procesos): void
    {
        foreach ($recepciones as $r) {
            $partes = $registros = array_fill_keys(array_keys(self::ETAPAS), 0);
            foreach ($procesos->get($r->id, []) as $pr) {
                $etapa = $pr->status === 'procesado' ? 'empacado' : $pr->status;
                // `en_piso` y `agotado` no apartan nada.
                if ($etapa === 'por_pasar' || ! isset($partes[$etapa])) {
                    continue;
                }
                $partes[$etapa] += (int) ($etapa === 'empacado' ? $pr->consumido : $pr->entrada);
                $registros[$etapa] += (int) $pr->registros;
            }
            $saldo = $r->cantidad;
            $excedente = 0;
            // El orden de ETAPAS pone las activas antes que `empacado`.
            foreach ($partes as $etapa => $tomado) {
                $partes[$etapa] = max(0, min($tomado, $saldo));
                $saldo -= $partes[$etapa];
                $excedente += $tomado - $partes[$etapa];
            }
            $partes['por_pasar'] = max(0, $saldo);
            // Sin proceso propio: se cuentan las recepciones con algo pendiente.
            $registros['por_pasar'] = $partes['por_pasar'] > 0 ? 1 : 0;

            $r->partes = $partes;
            $r->registros = $registros;
            $r->excedente = $excedente;
        }
    }

    private function etapas(string $modo, Collection $recepciones, bool $hidrotermico): array
    {
        $etapas = [];
        foreach (self::ETAPAS as $clave => $nombre) {
            $cantidad = $recepciones->sum(fn (object $r) => $r->partes[$clave]);
            $registros = $recepciones->sum(fn (object $r) => $r->registros[$clave]);
            if (! $hidrotermico && $cantidad === 0 && $registros === 0 && in_array($clave, self::DE_LAVADO, true)) {
                continue;
            }
            $etapas[] = [
                'clave' => $clave,
                'nombre' => $nombre,
                'cantidad' => $this->unidades($modo, $cantidad),
                'registros' => $registros,
            ];
        }

        return $etapas;
    }

    /** Sin empaque elegido, basta con que lo use alguno de los que reciben en la temporada. */
    private function usaHidrotermico(int $temporadaId, ?int $entityId): bool
    {
        return DB::table('entities')
            ->where('usa_hidrotermico', true)
            ->when(
                $entityId,
                fn ($q) => $q->where('id', $entityId),
                fn ($q) => $q->whereIn('id', DB::table('recepciones_empaque')
                    ->whereNull('deleted_at')
                    ->where('temporada_id', $temporadaId)
                    ->select('entity_id')),
            )
            ->exists();
    }

    /** En qué etapas está lo de una recepción. */
    private function dondeVa(object $r): string
    {
        if ($r->rechazada) {
            return 'Rechazada';
        }

        $nombres = array_intersect_key(self::ETAPAS, array_filter($r->partes));

        return $nombres === [] ? self::ETAPAS['por_pasar'] : implode(' · ', $nombres);
    }

    /** Lo recibido por productor, zona, lote o variedad, de mayor a menor. */
    private function por(string $modo, Collection $recepciones, string $campo): array
    {
        return $recepciones
            ->groupBy(fn (object $r) => $r->{$campo.'_id'} ?? 0)
            ->map(fn (Collection $g) => [
                'nombre' => (string) $g->first()->$campo,
                'cantidad' => $this->cantidad($modo, $g),
                'recepciones' => $g->count(),
            ])
            ->sort(fn (array $a, array $b) => $b['cantidad'] <=> $a['cantidad'] ?: strnatcasecmp($a['nombre'], $b['nombre']))
            ->values()
            ->all();
    }

    private function entre(Collection $filas, ?string $desde, ?string $hasta): Collection
    {
        return $filas->filter(fn (object $f) => ($desde === null || $f->fecha >= $desde)
            && ($hasta === null || $f->fecha <= $hasta));
    }

    private function cantidad(string $modo, Collection $recepciones): float
    {
        return $this->unidades($modo, $recepciones->sum('cantidad'));
    }

    private function unidades(string $modo, int $cantidad): float
    {
        return round(ModoEmpaque::unidades($modo, $cantidad), 3);
    }
}
