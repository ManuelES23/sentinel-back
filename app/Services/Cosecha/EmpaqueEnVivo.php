<?php

namespace App\Services\Cosecha;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Qué se está empacando ahora y qué espera en piso, por lote, para las tarjetas
 * del Dashboard de cosecha. Solo entran los procesos abiertos con movimiento
 * reciente: uno viejo sin cerrar no deja un lote «empacando» para siempre.
 * Un pallet sin desglose cuenta en el proceso de su `proceso_id`; uno con renglones
 * en `produccion_empaque_detalles` (mixto o cola completada) se reparte por el
 * proceso de cada renglón, como en los reportes de empaque. Quién está en línea y
 * quién en piso lo decide el front con `ultimo_pallet_at` y el umbral.
 */
class EmpaqueEnVivo
{
    /** Minutos desde el último pallet en los que un proceso se considera en línea. */
    public const UMBRAL_LINEA_MIN = 45;

    /** Horas hacia atrás en las que un proceso debe haberse creado, actualizado o sacado pallet. */
    public const VENTANA_HORAS = 24;

    /** Pallets que viajan por proceso (los más nuevos); los totales son de todos. */
    public const MAX_PALLETS = 50;

    /**
     * Hora en que las cajas de un renglón `d` entraron a su pallet `p`. La entrada 1
     * nace con el pallet: al completar una cola se escribe después, con las cajas
     * que ya estaban, así que vale la hora del pallet.
     */
    private const HORA_ENTRADA = 'CASE WHEN d.numero_entrada = 1 THEN p.created_at ELSE d.created_at END';

    /**
     * @return array{generado_at: string, umbral_linea_min: int, ventana_horas: int, lotes: array<int, array>}
     */
    public function paraTemporada(int $temporadaId): array
    {
        $ahora = now();
        $procesos = $this->procesosConMovimiento($temporadaId, $ahora->copy()->subHours(self::VENTANA_HORAS));
        $pallets = $this->palletsPorProceso($procesos->pluck('id')->all());

        $lotes = [];
        foreach ($procesos as $p) {
            $lotes[$p->lote_id] ??= [
                'lote_id' => (int) $p->lote_id,
                'lote_nombre' => $p->lote_nombre,
                'procesos' => [],
            ];

            $suyos = $pallets[$p->id] ?? [];
            $lotes[$p->lote_id]['procesos'][] = [
                'id' => (int) $p->id,
                'folio' => $p->folio_proceso,
                'status' => $p->status,
                'empaque' => ['id' => (int) $p->entity_id, 'nombre' => $p->empaque_nombre],
                'etapa' => $p->etapa_id === null ? null : ['id' => (int) $p->etapa_id, 'nombre' => $p->etapa_nombre],
                'variedad' => $this->variedad($p),
                'cantidad' => (int) $p->cantidad_entrada,
                'unidad' => $p->unidad,
                'peso_kg' => (float) $p->peso_entrada_kg,
                'entrada_at' => $this->fecha($p->created_at),
                'ultimo_pallet_at' => $this->fecha($suyos[0]['creado_at'] ?? null),
                'pallets_total' => count($suyos),
                'cajas_total' => array_sum(array_column($suyos, 'cajas')),
                'pallets' => array_map(
                    fn (array $pallet) => ['creado_at' => $this->fecha($pallet['creado_at'])] + $pallet,
                    array_slice($suyos, 0, self::MAX_PALLETS),
                ),
            ];
        }

        return [
            'generado_at' => $ahora->toIso8601String(),
            'umbral_linea_min' => self::UMBRAL_LINEA_MIN,
            'ventana_horas' => self::VENTANA_HORAS,
            'lotes' => array_values($lotes),
        ];
    }

    /** Procesos abiertos de la temporada, con lote y movimiento desde $desde, en orden de nombre de lote. */
    private function procesosConMovimiento(int $temporadaId, Carbon $desde): Collection
    {
        return DB::table('proceso_empaque as pr')
            ->join('lotes as l', 'l.id', '=', 'pr.lote_id')
            ->join('entities as en', 'en.id', '=', 'pr.entity_id')
            ->leftJoin('etapas as et', 'et.id', '=', 'pr.etapa_id')
            ->leftJoin('tipos_carga as tc', 'tc.id', '=', 'pr.tipo_carga_id')
            ->leftJoin('recepciones_empaque as r', 'r.id', '=', 'pr.recepcion_id')
            ->leftJoin('variedades as ve', fn ($join) => $join
                ->on('ve.id', '=', 'et.variedad_id')->whereNull('ve.deleted_at'))
            ->leftJoin('variedades as vr', fn ($join) => $join
                ->on('vr.id', '=', 'r.variedad_id')->whereNull('vr.deleted_at'))
            ->where('pr.temporada_id', $temporadaId)
            ->where('pr.status', '!=', 'procesado')
            ->whereNull('pr.deleted_at')
            ->where(fn ($q) => $q
                ->where('pr.created_at', '>=', $desde)
                ->orWhere('pr.updated_at', '>=', $desde)
                ->orWhereExists(fn ($pallet) => $pallet
                    ->selectRaw('1')
                    ->from('produccion_empaque as p')
                    ->whereColumn('p.proceso_id', 'pr.id')
                    ->whereNull('p.deleted_at')
                    ->where('p.created_at', '>=', $desde)
                    ->whereNotExists(fn ($d) => $this->desgloseDe($d)))
                ->orWhereExists(fn ($entrada) => $entrada
                    ->selectRaw('1')
                    ->from('produccion_empaque_detalles as d')
                    ->join('produccion_empaque as p', 'p.id', '=', 'd.produccion_id')
                    ->whereColumn('d.proceso_id', 'pr.id')
                    ->whereNull('p.deleted_at')
                    ->whereRaw(self::HORA_ENTRADA.' >= ?', [$desde])))
            ->orderBy('l.nombre')
            ->orderBy('l.id')
            ->orderBy('pr.created_at')
            ->orderBy('pr.id')
            ->get([
                'pr.id', 'pr.folio_proceso', 'pr.status', 'pr.lote_id', 'pr.entity_id', 'pr.etapa_id',
                'pr.cantidad_entrada', 'pr.peso_entrada_kg', 'pr.created_at',
                'l.nombre as lote_nombre', 'en.name as empaque_nombre',
                'et.nombre as etapa_nombre', 'tc.nombre as unidad',
                've.id as variedad_etapa_id', 've.nombre as variedad_etapa_nombre',
                'vr.id as variedad_recepcion_id', 'vr.nombre as variedad_recepcion_nombre',
            ]);
    }

    /** La variedad de la etapa; sin ella, la de la recepción. */
    private function variedad(object $proceso): ?array
    {
        $id = $proceso->variedad_etapa_id ?? $proceso->variedad_recepcion_id;

        return $id === null ? null : [
            'id' => (int) $id,
            'nombre' => $proceso->variedad_etapa_id === null
                ? $proceso->variedad_recepcion_nombre
                : $proceso->variedad_etapa_nombre,
        ];
    }

    /** Subconsulta: los renglones de desglose del pallet `p`. */
    private function desgloseDe(Builder $consulta): void
    {
        $consulta->selectRaw('1')
            ->from('produccion_empaque_detalles as dd')
            ->whereColumn('dd.produccion_id', 'p.id');
    }

    /**
     * Los pallets de cada proceso, del más nuevo al más viejo, con las cajas que
     * son de ese proceso. De un pallet con desglose sale una fila por proceso.
     *
     * @param  int[]  $procesoIds
     * @return array<int, list<array{numero_pallet: ?string, cajas: int, calibre: ?string, presentacion: ?string, creado_at: string}>>
     */
    private function palletsPorProceso(array $procesoIds): array
    {
        $sinDesglose = DB::table('produccion_empaque as p')
            ->whereIn('p.proceso_id', $procesoIds)
            ->whereNull('p.deleted_at')
            ->whereNotExists(fn ($d) => $this->desgloseDe($d))
            ->select([
                'p.proceso_id', 'p.id as produccion_id', 'p.numero_pallet', 'p.total_cajas as cajas',
                'p.calibre', 'p.presentacion', 'p.created_at as creado_at',
            ]);

        $conDesglose = DB::table('produccion_empaque_detalles as d')
            ->join('produccion_empaque as p', 'p.id', '=', 'd.produccion_id')
            ->whereIn('d.proceso_id', $procesoIds)
            ->whereNull('p.deleted_at')
            ->select(['d.proceso_id', 'p.id as produccion_id', 'p.numero_pallet', 'd.total_cajas as cajas'])
            ->selectRaw("COALESCE(NULLIF(d.calibre, ''), p.calibre) AS calibre")
            ->selectRaw("COALESCE(NULLIF(d.presentacion, ''), p.presentacion) AS presentacion")
            ->selectRaw(self::HORA_ENTRADA.' AS creado_at');

        // Varios renglones del mismo proceso en un pallet son un solo pallet.
        $porProceso = [];
        foreach ($sinDesglose->unionAll($conDesglose)->get() as $fila) {
            $pallet = &$porProceso[$fila->proceso_id][$fila->produccion_id];
            $pallet ??= [
                'id' => (int) $fila->produccion_id, 'numero_pallet' => $fila->numero_pallet,
                'cajas' => 0, 'calibre' => [], 'presentacion' => [], 'creado_at' => '',
            ];
            $pallet['cajas'] += (int) $fila->cajas;
            $pallet['calibre'][] = $fila->calibre;
            $pallet['presentacion'][] = $fila->presentacion;
            $pallet['creado_at'] = max($pallet['creado_at'], (string) $fila->creado_at);
            unset($pallet);
        }

        $distintos = fn (array $valores) => implode(' / ', array_unique(array_filter($valores, 'filled'))) ?: null;

        return array_map(function (array $pallets) use ($distintos) {
            usort($pallets, fn (array $a, array $b) => [$b['creado_at'], $b['id']] <=> [$a['creado_at'], $a['id']]);

            return array_map(fn (array $pallet) => [
                'numero_pallet' => $pallet['numero_pallet'],
                'cajas' => $pallet['cajas'],
                'calibre' => $distintos($pallet['calibre']),
                'presentacion' => $distintos($pallet['presentacion']),
                'creado_at' => $pallet['creado_at'],
            ], $pallets);
        }, $porProceso);
    }

    /** Fecha de la BD (hora de la app) a ISO 8601 con zona. */
    private function fecha(?string $valor): ?string
    {
        return $valor === null ? null : Carbon::parse($valor)->toIso8601String();
    }
}
