<?php

namespace App\Services\Empaque;

use App\Support\Empaque\EtiquetasEmpaque;
use App\Support\Empaque\RepartoEnteros;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Cajas de una temporada de empaque por presentación, calibre, variedad y productor.
 *
 * Un pallet con renglones se reparte según ellos (sea o no mixto) y las partes siempre
 * suman sus `total_cajas`. El mismo reparto sirve para lo producido, lo que hay en
 * cuarto frío y lo embarcado, así una caja no cambia de celda entre medidas.
 *
 * Cada fila trae `produccion_id`, `fecha` (Y-m-d), `presentacion`, `calibre`, `variedad`,
 * `productor_id`, `productor`, `proceso_id`, `etiqueta`, `cajas`, `kg_catalogo` y `kg`; las de
 * `embarcadas`, además, `embarque_id` y `destino`. `proceso_id` es el del renglón (o el del pallet,
 * si no tiene renglones o le faltan cajas); las copiadas del embarque no lo tienen, ni `etiqueta`.
 * `etiqueta` es la etiqueta o marca del renglón y, si no trae, la del pallet.
 */
class PartesDePallets
{
    private const SIN_PRODUCTOR = 'Sin productor';

    private const SIN_VARIEDAD = 'Sin variedad';

    /**
     * @param  array<int, object>  $pallets  por id, con `partes` ya armadas
     * @param  Collection<int, object>  $embarques  renglones de embarques vigentes
     */
    private function __construct(private array $pallets, private Collection $embarques)
    {
    }

    public static function deTemporada(int $temporadaId): self
    {
        $pallets = DB::table('produccion_empaque as p')
            ->leftJoin('variedades as v', 'v.id', '=', 'p.variedad_id')
            ->where('p.temporada_id', $temporadaId)
            ->whereNull('p.deleted_at')
            ->get([
                'p.id', 'p.entity_id', 'p.proceso_id', 'p.fecha_produccion', 'p.total_cajas', 'p.peso_neto_kg',
                'p.peso_bascula_kg', 'p.presentacion', 'p.calibre', 'p.etiqueta', 'p.marca', 'p.is_cola', 'p.en_cuarto_frio', 'p.status',
                'v.nombre as variedad',
            ]);

        $renglones = DB::table('produccion_empaque_detalles as d')
            ->join('produccion_empaque as p', 'p.id', '=', 'd.produccion_id')
            ->where('p.temporada_id', $temporadaId)
            ->whereNull('p.deleted_at')
            ->orderBy('d.numero_entrada')
            ->get(['d.produccion_id', 'd.proceso_id', 'd.total_cajas', 'd.peso_neto_kg', 'd.presentacion', 'd.calibre', 'd.etiqueta', 'd.marca']);

        $procesos = self::procesos($pallets->pluck('proceso_id')->merge($renglones->pluck('proceso_id')));
        $porPallet = $renglones->groupBy('produccion_id');

        $mapa = [];
        foreach ($pallets as $pallet) {
            $pallet->partes = self::partes($pallet, $porPallet->get($pallet->id, collect()), $procesos);
            $mapa[$pallet->id] = $pallet;
        }

        $embarques = DB::table('embarque_empaque_detalles as d')
            ->join('embarques_empaque as e', 'e.id', '=', 'd.embarque_id')
            ->where('e.temporada_id', $temporadaId)
            ->whereNull('e.deleted_at')
            ->where('e.status', '<>', 'cancelado')
            ->orderBy('d.id')
            ->selectRaw('d.produccion_id, d.embarque_id, d.cajas, d.peso_kg, d.peso_bascula_kg, d.presentacion, '
                .'d.calibre, d.variedad, d.productor, e.fecha_embarque, e.tipo_venta, '
                .'COALESCE(d.entity_id, e.entity_id) AS entity_id')
            ->get();

        return new self($mapa, $embarques);
    }

    /** Lo empacado por fecha de producción del pallet, sin colas. */
    public function producidas(?int $entityId, ?string $desde, ?string $hasta): Collection
    {
        return $this->delPallet(fn (object $p) => ($entityId === null || (int) $p->entity_id === $entityId)
            && self::enPeriodo(substr($p->fecha_produccion, 0, 10), $desde, $hasta));
    }

    /** Foto de lo que hay ahora en cuarto frío: no depende del periodo. */
    public function cuartoFrio(?int $entityId): Collection
    {
        return $this->delPallet(fn (object $p) => ($entityId === null || (int) $p->entity_id === $entityId)
            && $p->en_cuarto_frio
            && ! in_array($p->status, ['embarcado', 'eliminado'], true));
    }

    /** Lo cargado por fecha de embarque, en el empaque donde se cargó cada renglón. */
    public function embarcadas(?int $entityId, ?string $desde, ?string $hasta): Collection
    {
        $filas = [];
        foreach ($this->embarques as $d) {
            $fecha = substr($d->fecha_embarque, 0, 10);
            if (($entityId !== null && (int) $d->entity_id !== $entityId) || ! self::enPeriodo($fecha, $desde, $hasta)) {
                continue;
            }

            $extra = [
                'embarque_id' => (int) $d->embarque_id,
                'destino' => $d->tipo_venta === 'exportacion' ? 'exportacion' : 'nacional',
            ];
            $pallet = $this->pallets[$d->produccion_id] ?? null;

            // Pallet borrado, de otra temporada o sin cajas: quedan los textos copiados al embarcar.
            if ($pallet === null || $pallet->total_cajas <= 0) {
                if ($d->cajas > 0) {
                    $filas[] = self::copiaDelEmbarque($d, $fecha, $extra);
                }

                continue;
            }

            $cajas = RepartoEnteros::repartir(
                (int) $d->cajas,
                (int) $pallet->total_cajas,
                array_column($pallet->partes, 'cajas'),
            );
            foreach ($pallet->partes as $i => $parte) {
                if ($cajas[$i] > 0) {
                    $filas[] = self::fila($pallet, $parte, $cajas[$i], $fecha, $extra);
                }
            }
        }

        return collect($filas);
    }

    /**
     * A cada fila de `producidas` le anota cuántas de sus cajas ya se embarcaron en
     * `exportacion` y en `nacional`, sin importar la fecha ni el empaque que las cargó.
     * El total del pallet se reparte entre sus partes, así nunca se pasan de sus cajas.
     *
     * @param  Collection<int, object>  $producidas  pallets completos, con todas sus partes
     */
    public function conDestinos(Collection $producidas): Collection
    {
        $porPallet = $this->embarques->groupBy('produccion_id');

        return $producidas->groupBy('produccion_id')->flatMap(function (Collection $filas, int $id) use ($porPallet) {
            $suyos = $porPallet->get($id, collect());
            $partes = $filas->pluck('cajas')->all();
            $total = array_sum($partes);
            $exportacion = min($total, (int) $suyos->where('tipo_venta', 'exportacion')->sum('cajas'));
            $nacional = min($total - $exportacion, (int) $suyos->where('tipo_venta', '!==', 'exportacion')->sum('cajas'));

            $deExportacion = RepartoEnteros::repartir($exportacion, $total, $partes);
            $libres = array_map(fn (int $cajas, int $fuera) => $cajas - $fuera, $partes, $deExportacion);
            $deNacional = RepartoEnteros::repartir($nacional, $total - $exportacion, $libres);

            return $filas->values()->map(fn (object $f, int $i) => (object) ((array) $f + [
                'exportacion' => $deExportacion[$i],
                'nacional' => $deNacional[$i],
            ]));
        });
    }

    private function delPallet(callable $filtro): Collection
    {
        $filas = [];
        foreach ($this->pallets as $pallet) {
            if ($pallet->is_cola || ! $filtro($pallet)) {
                continue;
            }
            $fecha = substr($pallet->fecha_produccion, 0, 10);
            foreach ($pallet->partes as $parte) {
                $filas[] = self::fila($pallet, $parte, $parte['cajas'], $fecha);
            }
        }

        return collect($filas);
    }

    /** Procesos vigentes por id, con su productor y la variedad de su recepción. */
    private static function procesos(Collection $ids): Collection
    {
        return DB::table('proceso_empaque as pr')
            ->leftJoin('productores as pd', 'pd.id', '=', 'pr.productor_id')
            ->leftJoin('recepciones_empaque as r', fn ($j) => $j->on('r.id', '=', 'pr.recepcion_id')->whereNull('r.deleted_at'))
            ->leftJoin('variedades as v', 'v.id', '=', 'r.variedad_id')
            ->whereIn('pr.id', $ids->filter()->unique()->values()->all())
            ->whereNull('pr.deleted_at')
            ->get(['pr.id', 'pd.id as productor_id', 'pd.nombre', 'pd.apellido', 'v.nombre as variedad'])
            ->keyBy('id');
    }

    /**
     * Partes de un pallet que suman exactamente sus cajas: sus renglones (o el pallet
     * entero si no tiene), lo que falte con los datos del pallet y, si sobran,
     * repartidas en proporción.
     *
     * @return array<int, array{proceso_id:?int, presentacion:string, calibre:string, variedad:string, productor_id:?int, productor:string, cajas:int, kg_por_caja:?float}>
     */
    private static function partes(object $pallet, Collection $renglones, Collection $procesos): array
    {
        $total = max(0, (int) $pallet->total_cajas);
        $crudas = $renglones->map(fn (object $r) => [
            'proceso_id' => $r->proceso_id,
            'presentacion' => trim((string) $r->presentacion) !== '' ? $r->presentacion : $pallet->presentacion,
            'calibre' => trim((string) $r->calibre) !== '' ? $r->calibre : $pallet->calibre,
            'etiqueta' => EtiquetasEmpaque::etiqueta($r->etiqueta, $r->marca, $pallet->etiqueta, $pallet->marca),
            'cajas' => max(0, (int) $r->total_cajas),
            // Peso de catálogo de sus cajas: un mismo pallet puede juntar cajas de distinto tamaño.
            'kg_por_caja' => $r->peso_neto_kg > 0 && $r->total_cajas > 0 ? $r->peso_neto_kg / $r->total_cajas : null,
        ])->values()->all();

        $suma = array_sum(array_column($crudas, 'cajas'));
        if ($suma < $total) {
            $crudas[] = [
                'proceso_id' => $pallet->proceso_id,
                'presentacion' => $pallet->presentacion,
                'calibre' => $pallet->calibre,
                'etiqueta' => EtiquetasEmpaque::etiqueta($pallet->etiqueta, $pallet->marca),
                'cajas' => $total - $suma,
                'kg_por_caja' => null,
            ];
        }

        $cajas = $suma > $total
            ? RepartoEnteros::repartir($total, $total, array_column($crudas, 'cajas'))
            : array_column($crudas, 'cajas');

        $partes = [];
        foreach ($crudas as $i => $cruda) {
            if ($cajas[$i] <= 0) {
                continue;
            }
            $proceso = $procesos->get($cruda['proceso_id']);
            $productor = trim(($proceso->nombre ?? '').' '.($proceso->apellido ?? ''));
            $partes[] = [
                'proceso_id' => $cruda['proceso_id'] === null ? null : (int) $cruda['proceso_id'],
                'presentacion' => EtiquetasEmpaque::presentacion($cruda['presentacion']),
                'calibre' => EtiquetasEmpaque::calibre($cruda['calibre']),
                'variedad' => $pallet->variedad ?: ($proceso->variedad ?? null) ?: self::SIN_VARIEDAD,
                'productor_id' => isset($proceso->productor_id) ? (int) $proceso->productor_id : null,
                'productor' => $productor !== '' ? $productor : self::SIN_PRODUCTOR,
                'etiqueta' => $cruda['etiqueta'],
                'cajas' => $cajas[$i],
                'kg_por_caja' => $cruda['kg_por_caja'],
            ];
        }

        return $partes;
    }

    /**
     * Los kilos del pallet se prorratean por las cajas de la fila; los de catálogo salen
     * del renglón cuando lo trae.
     */
    private static function fila(object $pallet, array $parte, int $cajas, string $fecha, array $extra = []): object
    {
        $fraccion = $cajas / $pallet->total_cajas;
        $porCaja = $parte['kg_por_caja'];
        unset($parte['kg_por_caja']);

        return (object) (['produccion_id' => (int) $pallet->id, 'fecha' => $fecha] + array_replace($parte, ['cajas' => $cajas]) + [
            'kg_catalogo' => (float) ($porCaja === null ? $pallet->peso_neto_kg * $fraccion : $porCaja * $cajas),
            'kg' => (float) ($pallet->peso_bascula_kg ?? $pallet->peso_neto_kg) * $fraccion,
        ] + $extra);
    }

    private static function copiaDelEmbarque(object $d, string $fecha, array $extra): object
    {
        return (object) ([
            'produccion_id' => (int) $d->produccion_id,
            'fecha' => $fecha,
            'presentacion' => EtiquetasEmpaque::presentacion($d->presentacion),
            'calibre' => EtiquetasEmpaque::calibre($d->calibre),
            'variedad' => trim((string) $d->variedad) ?: self::SIN_VARIEDAD,
            'productor_id' => null,
            'proceso_id' => null,
            'productor' => trim((string) $d->productor) ?: self::SIN_PRODUCTOR,
            'cajas' => (int) $d->cajas,
            'kg_catalogo' => (float) $d->peso_kg,
            'kg' => (float) ($d->peso_bascula_kg ?? $d->peso_kg),
        ] + $extra);
    }

    private static function enPeriodo(string $fecha, ?string $desde, ?string $hasta): bool
    {
        return ($desde === null || $fecha >= $desde) && ($hasta === null || $fecha <= $hasta);
    }
}
