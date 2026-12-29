<?php

namespace App\Services\Empaque\Pestanas;

use App\Models\SalidaRezagaEmpaque;
use App\Models\Temporada;
use App\Services\Empaque\EjecutivoEmpaque;
use App\Services\Empaque\OrigenEmpaque;
use App\Services\Empaque\PeriodoEmpaque;
use App\Services\Empaque\RezagaGenerada;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pestaña «Rezaga» del dashboard de empaque. Lo generado va por la fecha de la rezaga, con la
 * misma cuenta que Ejecutivo; las salidas, por su fecha de salida; lo que queda en almacén no
 * depende del periodo. Con un filtro de origen, cada renglón de una salida cuenta por su rezaga.
 */
class RezagaEmpaquePestana
{
    use AgrupaCajas;

    private const TIPOS_SALIDA = ['venta', 'regalia', 'desecho'];

    public function __construct(private RezagaGenerada $generada)
    {
    }

    /**
     * @return array{periodo: array, sin_origen: ?array{kg: float, bins: int}, datos: array}
     */
    public function de(Temporada $t, ?int $entityId, PeriodoEmpaque $p, OrigenEmpaque $origen, bool $conLista): array
    {
        $todas = $this->generada->filas($t->id, $entityId, null, null);
        $suyas = $todas->filter(fn (object $f) => $origen->proceso($f->proceso_id));
        $delPeriodo = $this->entre($suyas, $p->desde, $p->hasta);
        $recepciones = $this->recepciones($t->id, $entityId);
        $recibidas = $recepciones->filter(fn (object $r) => $origen->recepcion($r->id));
        $recibidasPeriodo = $this->entre($recibidas, $p->desde, $p->hasta);
        $salidas = $this->salidas($t->id, $entityId, $p, $origen);

        return [
            // En `temporada` las fechas cubren también las de las salidas; el origen no las cambia.
            'periodo' => $p->aArregloDeTemporada($t->id, $entityId, null, $this->fechasDeSalida($t->id, $entityId)),
            'sin_origen' => $this->sinOrigen($this->entre($todas, $p->desde, $p->hasta), $origen),
            'datos' => [
                'generada' => $this->generadaConPct(
                    $delPeriodo,
                    (float) $recibidasPeriodo->sum('kilos'),
                    $suyas,
                    (float) $recibidas->sum('kilos'),
                    // Si se captura o no es cosa de toda la planta, no del origen filtrado.
                    $this->capturada($todas, (float) $recepciones->sum('kilos')),
                ),
                'salidas' => $this->totales($salidas),
                'almacen' => $this->almacen($t->id, $entityId, $origen),
                'por_dia' => $this->porDia($delPeriodo),
                'salidas_por_dia' => $this->salidasPorDia($salidas),
                'productores' => $this->productores($delPeriodo, $recibidasPeriodo),
                // Sin permiso va en null, que no es lo mismo que no tener salidas.
                'lista' => ! $conLista ? null : $salidas
                    ->sort(fn (array $a, array $b) => [$b['fecha'], $b['id']] <=> [$a['fecha'], $a['id']])
                    ->values()
                    ->all(),
            ],
        ];
    }

    /** Las llaves de `rezaga` de Ejecutivo. */
    private function generadaConPct(
        Collection $delPeriodo,
        float $recibidos,
        Collection $deTemporada,
        float $recibidosTemporada,
        bool $capturada,
    ): array {
        $periodo = $this->generada->resumen($delPeriodo);

        return [
            'capturada' => $capturada,
            'pct' => $this->pct($periodo['kg'], $recibidos),
            'pct_temporada' => $this->pct($this->generada->resumen($deTemporada)['kg'], $recibidosTemporada),
        ] + $periodo;
    }

    private function capturada(Collection $todas, float $recibidos): bool
    {
        return $recibidos > 0 && $this->generada->resumen($todas)['kg'] / $recibidos >= EjecutivoEmpaque::REZAGA_MINIMA;
    }

    private function pct(float $kg, float $recibidos): ?float
    {
        return $recibidos > 0 ? round($kg * 100 / $recibidos, 2) : null;
    }

    /** Lo generado en el periodo que el filtro deja fuera por no tener recepción detrás. */
    private function sinOrigen(Collection $delPeriodo, OrigenEmpaque $origen): ?array
    {
        if (! $origen->activo()) {
            return null;
        }

        $fuera = $delPeriodo->reject(fn (object $f) => $origen->tieneOrigen($f->proceso_id));
        $kg = round((float) $fuera->sum('kg'), 2);
        $bins = (int) $fuera->sum('bins');

        return $kg == 0 && $bins === 0 ? null : compact('kg', 'bins');
    }

    private function recepciones(int $temporadaId, ?int $entityId): Collection
    {
        return DB::table('recepciones_empaque')
            ->whereNull('deleted_at')
            ->where('temporada_id', $temporadaId)
            ->when($entityId, fn ($q) => $q->where('entity_id', $entityId))
            ->get(['id', 'fecha_recepcion', 'productor_id', 'peso_recibido_kg', 'peso_bascula'])
            ->map(fn (object $r) => (object) [
                'id' => (int) $r->id,
                'fecha' => substr($r->fecha_recepcion, 0, 10),
                'productor_id' => $r->productor_id === null ? null : (int) $r->productor_id,
                'kilos' => (float) ($r->peso_bascula > 0 ? $r->peso_bascula : $r->peso_recibido_kg),
            ]);
    }

    /**
     * Las salidas del periodo como van en la lista. Sin filtro, las cantidades son las del
     * encabezado; con filtro, las de sus renglones que pasan (sin ninguno, la salida no está).
     * El dinero es solo de las ventas.
     */
    private function salidas(int $temporadaId, ?int $entityId, PeriodoEmpaque $p, OrigenEmpaque $origen): Collection
    {
        $vigentes = fn (Builder $q): Builder => $this->vigentes($q, $temporadaId, $entityId)
            ->when($p->desde, fn ($q) => $q->whereDate('v.fecha_venta', '>=', $p->desde))
            ->when($p->hasta, fn ($q) => $q->whereDate('v.fecha_venta', '<=', $p->hasta));

        $renglones = ! $origen->activo() ? null : $vigentes(DB::table('venta_rezaga_empaque_detalles as d')
            ->join('venta_rezaga_empaque as v', 'v.id', '=', 'd.venta_rezaga_id')
            ->join('rezaga_empaque as r', 'r.id', '=', 'd.rezaga_id'))
            ->get(['d.venta_rezaga_id', 'd.peso_kg', 'd.bins', 'd.monto', 'r.proceso_id'])
            ->filter(fn (object $d) => $origen->proceso($d->proceso_id === null ? null : (int) $d->proceso_id))
            ->groupBy('venta_rezaga_id');

        return $vigentes(DB::table('venta_rezaga_empaque as v'))
            ->get([
                'v.id', 'v.fecha_venta', 'v.folio_venta', 'v.tipo_salida', 'v.comprador',
                'v.total_peso_kg', 'v.total_bins', 'v.monto_total', 'v.revision_kilos_ok', 'v.revision_importe_ok',
            ])
            ->filter(fn (object $v) => $renglones === null || $renglones->has($v->id))
            ->map(function (object $v) use ($renglones) {
                $suyos = $renglones?->get($v->id);
                $tipo = in_array($v->tipo_salida, self::TIPOS_SALIDA, true) ? $v->tipo_salida : 'venta';
                $monto = $suyos === null ? $v->monto_total : $suyos->sum('monto');

                return [
                    'id' => (int) $v->id,
                    'fecha' => substr($v->fecha_venta, 0, 10),
                    'folio' => $v->folio_venta,
                    'tipo' => $tipo,
                    'comprador' => trim((string) $v->comprador) ?: null,
                    'kg' => round((float) ($suyos === null ? $v->total_peso_kg : $suyos->sum('peso_kg')), 2),
                    'bins' => (int) ($suyos === null ? $v->total_bins : $suyos->sum('bins')),
                    'monto' => $tipo === 'venta' ? round((float) $monto, 2) : 0.0,
                    'revision_estado' => SalidaRezagaEmpaque::estadoRevision($v->revision_kilos_ok, $v->revision_importe_ok),
                ];
            })
            ->values();
    }

    /** Las salidas que cuentan (ni borradas ni canceladas), sobre el alias `v`. */
    private function vigentes(Builder $q, int $temporadaId, ?int $entityId): Builder
    {
        return $q->whereNull('v.deleted_at')
            ->where('v.status', '<>', 'cancelada')
            ->where('v.temporada_id', $temporadaId)
            ->when($entityId, fn ($q) => $q->where('v.entity_id', $entityId));
    }

    private function fechasDeSalida(int $temporadaId, ?int $entityId): Collection
    {
        return $this->vigentes(DB::table('venta_rezaga_empaque as v'), $temporadaId, $entityId)
            ->distinct()
            ->pluck('v.fecha_venta')
            ->map(fn (string $f) => substr($f, 0, 10));
    }

    private function totales(Collection $salidas): array
    {
        $totales = [];
        foreach (self::TIPOS_SALIDA as $tipo) {
            $suyas = $salidas->where('tipo', $tipo);
            $totales[$tipo] = [
                'kg' => round((float) $suyas->sum('kg'), 2),
                'bins' => (int) $suyas->sum('bins'),
                'n' => $suyas->count(),
            ];
        }

        $monto = round((float) $salidas->sum('monto'), 2);
        $ventas = $totales['venta']['n'];

        return $totales + [
            'monto' => $monto,
            'ticket_promedio' => $ventas > 0 ? round($monto / $ventas, 2) : null,
        ];
    }

    /**
     * Lo que queda por salir hoy: la rezaga pendiente, que es la que Salidas de rezaga deja sacar.
     * Una ya vendida o destruida puede conservar sus kilos, pero ya no está.
     */
    private function almacen(int $temporadaId, ?int $entityId, OrigenEmpaque $origen): array
    {
        $queda = DB::table('rezaga_empaque')
            ->whereNull('deleted_at')
            ->where('status', 'pendiente')
            ->where('temporada_id', $temporadaId)
            ->when($entityId, fn ($q) => $q->where('entity_id', $entityId))
            ->groupBy('proceso_id')
            ->selectRaw('proceso_id, COALESCE(SUM(cantidad_kg),0) as kg, COALESCE(SUM(cantidad_bins),0) as bins')
            ->get()
            ->filter(fn (object $f) => $origen->proceso($f->proceso_id === null ? null : (int) $f->proceso_id));

        return ['kg' => round((float) $queda->sum('kg'), 2), 'bins' => (int) $queda->sum('bins')];
    }

    private function porDia(Collection $filas): array
    {
        return $filas->groupBy('fecha')
            ->sortKeys()
            ->map(fn (Collection $g, string $fecha) => [
                'fecha' => $fecha,
                'generada_kg' => round((float) $g->sum('kg'), 2),
                'generada_bins' => (int) $g->sum('bins'),
            ])
            ->filter(fn (array $d) => $d['generada_kg'] != 0 || $d['generada_bins'] !== 0)
            ->values()
            ->all();
    }

    private function salidasPorDia(Collection $salidas): array
    {
        return $salidas->groupBy('fecha')
            ->sortKeys()
            ->map(function (Collection $g, string $fecha) {
                $kg = fn (string $tipo): float => round((float) $g->where('tipo', $tipo)->sum('kg'), 2);

                return [
                    'fecha' => $fecha,
                    'venta_kg' => $kg('venta'),
                    'regalia_kg' => $kg('regalia'),
                    'desecho_kg' => $kg('desecho'),
                    'monto' => round((float) $g->sum('monto'), 2),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Lo generado por el productor del proceso, como Ejecutivo, contra lo que entregó en el
     * periodo. La rezaga sin proceso (bins de hoja, cuarto frío) no tiene contra qué medirse.
     */
    private function productores(Collection $filas, Collection $recepciones): array
    {
        $deProceso = DB::table('proceso_empaque as pr')
            ->join('productores as pd', 'pd.id', '=', 'pr.productor_id')
            ->whereIn('pr.id', $filas->pluck('proceso_id')->filter()->unique()->values()->all())
            ->whereNull('pr.deleted_at')
            ->get(['pr.id', 'pd.id as productor_id', 'pd.nombre', 'pd.apellido'])
            ->keyBy('id');
        $recibidos = $recepciones->whereNotNull('productor_id')->groupBy('productor_id')->map->sum('kilos');

        return $filas->groupBy(fn (object $f) => $deProceso->get($f->proceso_id)?->productor_id ?? 0)
            ->map(function (Collection $g, int $id) use ($deProceso, $recibidos) {
                $productor = $deProceso->get($g->first()->proceso_id);
                $kg = round((float) $g->sum('kg'), 2);
                $recibido = $recibidos->has($id) ? round((float) $recibidos->get($id), 2) : null;

                return [
                    'id' => $id ?: null,
                    'nombre' => $id ? trim($productor->nombre.' '.$productor->apellido) : 'Sin productor',
                    'kg' => $kg,
                    'bins' => (int) $g->sum('bins'),
                    'recibido_kg' => $recibido,
                    'pct' => $this->pct($kg, (float) $recibido),
                ];
            })
            ->filter(fn (array $p) => $p['kg'] != 0 || $p['bins'] !== 0)
            ->sort(fn (array $a, array $b) => [$b['kg'], $b['bins']] <=> [$a['kg'], $a['bins']]
                ?: strnatcasecmp($a['nombre'], $b['nombre']))
            ->values()
            ->all();
    }
}
