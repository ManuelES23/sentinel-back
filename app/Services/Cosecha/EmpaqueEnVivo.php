<?php

namespace App\Services\Cosecha;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Qué se está empacando ahora y qué espera en piso, por lote, para las tarjetas
 * del Dashboard de cosecha. Solo entran los procesos abiertos con movimiento
 * reciente: uno viejo sin cerrar no deja un lote «empacando» para siempre.
 * Un pallet cuenta en el proceso de su `proceso_id`. Quién está en línea y quién
 * en piso lo decide el front con `ultimo_pallet_at` y el umbral.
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
     * @return array{generado_at: string, umbral_linea_min: int, ventana_horas: int, lotes: array<int, array>}
     */
    public function paraTemporada(int $temporadaId): array
    {
        $ahora = now();
        $procesos = $this->procesosConMovimiento($temporadaId, $ahora->copy()->subHours(self::VENTANA_HORAS));
        $ids = $procesos->pluck('id')->all();
        $totales = $this->totalesPorProceso($ids);
        $pallets = $this->ultimosPalletsPorProceso($ids);

        $lotes = [];
        foreach ($procesos as $p) {
            $lotes[$p->lote_id] ??= [
                'lote_id' => (int) $p->lote_id,
                'lote_nombre' => $p->lote_nombre,
                'procesos' => [],
            ];

            $total = $totales->get($p->id);
            $lotes[$p->lote_id]['procesos'][] = [
                'id' => (int) $p->id,
                'folio' => $p->folio_proceso,
                'status' => $p->status,
                'empaque' => ['id' => (int) $p->entity_id, 'nombre' => $p->empaque_nombre],
                'etapa' => $p->etapa_id === null ? null : ['id' => (int) $p->etapa_id, 'nombre' => $p->etapa_nombre],
                'cantidad' => (int) $p->cantidad_entrada,
                'unidad' => $p->unidad,
                'peso_kg' => (float) $p->peso_entrada_kg,
                'entrada_at' => $this->fecha($p->created_at),
                'ultimo_pallet_at' => $this->fecha($total?->ultimo_at),
                'pallets_total' => (int) ($total->pallets ?? 0),
                'cajas_total' => (int) ($total->cajas ?? 0),
                'pallets' => $pallets[$p->id] ?? [],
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
                    ->where('p.created_at', '>=', $desde)))
            ->orderBy('l.nombre')
            ->orderBy('l.id')
            ->orderBy('pr.created_at')
            ->orderBy('pr.id')
            ->get([
                'pr.id', 'pr.folio_proceso', 'pr.status', 'pr.lote_id', 'pr.entity_id', 'pr.etapa_id',
                'pr.cantidad_entrada', 'pr.peso_entrada_kg', 'pr.created_at',
                'l.nombre as lote_nombre', 'en.name as empaque_nombre',
                'et.nombre as etapa_nombre', 'tc.nombre as unidad',
            ]);
    }

    /**
     * @param  int[]  $procesoIds
     * @return Collection filas `proceso_id`, `pallets`, `cajas`, `ultimo_at`, con el proceso como llave.
     */
    private function totalesPorProceso(array $procesoIds): Collection
    {
        return DB::table('produccion_empaque')
            ->whereIn('proceso_id', $procesoIds)
            ->whereNull('deleted_at')
            ->selectRaw('proceso_id, COUNT(*) AS pallets, COALESCE(SUM(total_cajas), 0) AS cajas, MAX(created_at) AS ultimo_at')
            ->groupBy('proceso_id')
            ->get()
            ->keyBy('proceso_id');
    }

    /**
     * Los MAX_PALLETS más nuevos de cada proceso.
     *
     * @param  int[]  $procesoIds
     * @return array<int, array<int, array>>
     */
    private function ultimosPalletsPorProceso(array $procesoIds): array
    {
        $porProceso = [];
        $filas = DB::table('produccion_empaque')
            ->whereIn('proceso_id', $procesoIds)
            ->whereNull('deleted_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get(['proceso_id', 'numero_pallet', 'total_cajas', 'calibre', 'presentacion', 'created_at']);

        foreach ($filas as $p) {
            if (count($porProceso[$p->proceso_id] ?? []) >= self::MAX_PALLETS) {
                continue;
            }
            $porProceso[$p->proceso_id][] = [
                'numero_pallet' => $p->numero_pallet,
                'cajas' => (int) $p->total_cajas,
                'calibre' => $p->calibre,
                'presentacion' => $p->presentacion,
                'creado_at' => $this->fecha($p->created_at),
            ];
        }

        return $porProceso;
    }

    /** Fecha de la BD (hora de la app) a ISO 8601 con zona. */
    private function fecha(?string $valor): ?string
    {
        return $valor === null ? null : Carbon::parse($valor)->toIso8601String();
    }
}
