<?php

namespace App\Services\Combustible;

use App\Models\Combustible\CombustibleMovimiento;
use App\Models\Combustible\CombustibleReparto;
use App\Models\CosteoAgricola;
use App\Models\Lote;
use App\Models\Temporada;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Reporte de combustible por temporada, lote y mes. Sale de las líneas vigentes de
 * `costeos_agricolas` que dejó el módulo: `combustible` (directo, `fuente_id` = despacho) y
 * `combustible_reparto` (repartido, `fuente_id` = reparto). Solo lee.
 *
 * Esas líneas no llevan empresa; se acotan a la empresa por su fuente (el despacho o el reparto
 * deben ser de ella), así que una línea ajena nunca entra.
 */
class ReporteLotesCombustible
{
    public function __construct(private readonly SuperficieDeLote $superficies)
    {
    }

    /**
     * @return array{lotes: list<array<string, mixed>>, detalle_lotes: list<array<string, mixed>>, totales: array<string, float>, fuera_de_lotes: array<string, array{litros: float, importe: float, despachos: int}>}
     */
    public function generar(int $empresaId, string $desde, string $hasta, ?int $temporadaId = null, ?int $loteId = null): array
    {
        $lotes = $this->filas($empresaId, $desde, $hasta, $temporadaId, $loteId);

        return [
            'lotes' => $lotes,
            'detalle_lotes' => $this->detalle($lotes, $empresaId, $desde, $hasta),
            'totales' => $this->totales($lotes),
            'fuera_de_lotes' => $this->fueraDeLotes($empresaId, $desde, $hasta),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function filas(int $empresaId, string $desde, string $hasta, ?int $temporadaId, ?int $loteId): array
    {
        $directo = CosteoAgricola::TIPO_FUENTE_COMBUSTIBLE;
        $repartido = CosteoAgricola::TIPO_FUENTE_COMBUSTIBLE_REPARTO;
        // La misma expresión en select, group by y order by (MySQL con ONLY_FULL_GROUP_BY).
        $mes = 'SUBSTR(costeos_agricolas.fecha, 1, 7)';
        $diaSiguiente = $this->diaSiguiente($hasta);

        $filas = CosteoAgricola::query() // SoftDeletes: solo líneas vigentes
            ->where(function (Builder $q) use ($empresaId, $directo, $repartido) {
                $q->where(fn (Builder $w) => $w->where('costeos_agricolas.tipo_fuente', $directo)
                    ->whereIn('costeos_agricolas.fuente_id', CombustibleMovimiento::query()
                        ->where('enterprise_id', $empresaId)->select('id')))
                    ->orWhere(fn (Builder $w) => $w->where('costeos_agricolas.tipo_fuente', $repartido)
                        ->whereIn('costeos_agricolas.fuente_id', CombustibleReparto::query()
                            ->where('enterprise_id', $empresaId)->select('id')));
            })
            ->where('costeos_agricolas.fecha', '>=', $desde)
            // `< hasta + 1 día` y no `<= hasta`: en SQLite (pruebas) la fecha puede guardarse con hora.
            ->where('costeos_agricolas.fecha', '<', $diaSiguiente)
            ->when($temporadaId !== null, fn (Builder $q) => $q->where('costeos_agricolas.temporada_id', $temporadaId))
            ->when($loteId !== null, fn (Builder $q) => $q->where('costeos_agricolas.lote_id', $loteId))
            ->selectRaw("costeos_agricolas.temporada_id as temporada_id, costeos_agricolas.lote_id as lote_id, {$mes} as mes")
            ->selectRaw('SUM(CASE WHEN costeos_agricolas.tipo_fuente = ? THEN costeos_agricolas.cantidad ELSE 0 END) as litros_directo', [$directo])
            ->selectRaw('SUM(CASE WHEN costeos_agricolas.tipo_fuente = ? THEN costeos_agricolas.costo_total ELSE 0 END) as importe_directo', [$directo])
            ->selectRaw('SUM(CASE WHEN costeos_agricolas.tipo_fuente = ? THEN costeos_agricolas.cantidad ELSE 0 END) as litros_repartido', [$repartido])
            ->selectRaw('SUM(CASE WHEN costeos_agricolas.tipo_fuente = ? THEN costeos_agricolas.costo_total ELSE 0 END) as importe_repartido', [$repartido])
            ->groupByRaw("costeos_agricolas.temporada_id, costeos_agricolas.lote_id, {$mes}")
            ->orderBy('costeos_agricolas.temporada_id')
            ->orderBy('costeos_agricolas.lote_id')
            ->orderByRaw($mes)
            ->get();

        // withTrashed: un lote o temporada borrado después sigue mostrando su nombre.
        $nombresTemporada = Temporada::withTrashed()->whereIn('id', $filas->pluck('temporada_id')->unique()->values())->pluck('nombre', 'id');
        $nombresLote = Lote::withTrashed()->whereIn('id', $filas->pluck('lote_id')->unique()->values())->pluck('nombre', 'id');

        return $filas->map(function ($f) use ($nombresTemporada, $nombresLote) {
            $litrosDirecto = round((float) $f->litros_directo, 3);
            $importeDirecto = round((float) $f->importe_directo, 2);
            $litrosRepartido = round((float) $f->litros_repartido, 3);
            $importeRepartido = round((float) $f->importe_repartido, 2);

            return [
                'temporada' => ['id' => (int) $f->temporada_id, 'nombre' => $nombresTemporada[$f->temporada_id] ?? null],
                'lote' => ['id' => (int) $f->lote_id, 'nombre' => $nombresLote[$f->lote_id] ?? null],
                'mes' => $f->mes,
                'litros_directo' => $litrosDirecto,
                'importe_directo' => $importeDirecto,
                'litros_repartido' => $litrosRepartido,
                'importe_repartido' => $importeRepartido,
                'litros_total' => round($litrosDirecto + $litrosRepartido, 3),
                'importe_total' => round($importeDirecto + $importeRepartido, 2),
            ];
        })->values()->all();
    }

    /**
     * Por cada temporada y lote de las filas: su superficie y qué máquinas cargaron directo (litros e importe de sus
     * líneas vigentes, de más a menos litros). Lo repartido no tiene máquina: es de camiones y «Todos los lotes».
     *
     * @param  list<array<string, mixed>>  $filas
     * @return list<array{temporada_id: int, lote_id: int, superficie: ?float, fuente_superficie: ?string, maquinas: list<array<string, mixed>>}>
     */
    private function detalle(array $filas, int $empresaId, string $desde, string $hasta): array
    {
        $pares = collect($filas)
            ->map(fn ($f) => ['lote_id' => $f['lote']['id'], 'temporada_id' => $f['temporada']['id']])
            ->unique(fn ($p) => SuperficieDeLote::llave($p['lote_id'], $p['temporada_id']))
            ->values();

        if ($pares->isEmpty()) {
            return [];
        }

        $maquinas = CosteoAgricola::query()
            ->join('combustible_movimientos as m', 'm.id', '=', 'costeos_agricolas.fuente_id')
            ->leftJoin('fixed_assets as a', 'a.id', '=', 'm.fixed_asset_id')
            ->where('costeos_agricolas.tipo_fuente', CosteoAgricola::TIPO_FUENTE_COMBUSTIBLE)
            ->where('m.enterprise_id', $empresaId)
            ->where('costeos_agricolas.fecha', '>=', $desde)
            ->where('costeos_agricolas.fecha', '<', $this->diaSiguiente($hasta))
            ->whereIn('costeos_agricolas.temporada_id', $pares->pluck('temporada_id')->unique()->values())
            ->whereIn('costeos_agricolas.lote_id', $pares->pluck('lote_id')->unique()->values())
            ->groupBy('costeos_agricolas.temporada_id', 'costeos_agricolas.lote_id', 'm.fixed_asset_id', 'a.code', 'a.name')
            ->selectRaw('costeos_agricolas.temporada_id, costeos_agricolas.lote_id, m.fixed_asset_id, a.code as codigo, a.name as nombre')
            ->selectRaw('SUM(costeos_agricolas.cantidad) as litros, SUM(costeos_agricolas.costo_total) as importe')
            ->orderByRaw('SUM(costeos_agricolas.cantidad) DESC')
            ->orderBy('m.fixed_asset_id')
            ->toBase()
            ->get()
            ->groupBy(fn ($f) => SuperficieDeLote::llave($f->lote_id, $f->temporada_id));

        $superficies = $this->superficies->para($pares);

        return $pares->map(function (array $p) use ($maquinas, $superficies) {
            $llave = SuperficieDeLote::llave($p['lote_id'], $p['temporada_id']);

            return [
                'temporada_id' => $p['temporada_id'],
                'lote_id' => $p['lote_id'],
                'superficie' => $superficies[$llave]['superficie'],
                'fuente_superficie' => $superficies[$llave]['fuente'],
                'maquinas' => ($maquinas[$llave] ?? collect())->map(fn ($f) => [
                    'id' => $f->fixed_asset_id !== null ? (int) $f->fixed_asset_id : null,
                    'codigo' => $f->codigo,
                    'nombre' => $f->nombre,
                    'litros' => round((float) $f->litros, 3),
                    'importe' => round((float) $f->importe, 2),
                ])->values()->all(),
            ];
        })->all();
    }

    private function diaSiguiente(string $fecha): string
    {
        return Carbon::createFromFormat('Y-m-d', $fecha, 'UTC')->addDay()->format('Y-m-d');
    }

    /**
     * Las seis sumas del conjunto filtrado, a partir de las filas ya redondeadas (así cuadran con la tabla).
     *
     * @param  list<array<string, mixed>>  $filas
     * @return array<string, float>
     */
    private function totales(array $filas): array
    {
        $suma = fn (string $campo, int $decimales) => round(array_sum(array_column($filas, $campo)), $decimales);

        return [
            'litros_directo' => $suma('litros_directo', 3),
            'importe_directo' => $suma('importe_directo', 2),
            'litros_repartido' => $suma('litros_repartido', 3),
            'importe_repartido' => $suma('importe_repartido', 2),
            'litros_total' => $suma('litros_total', 3),
            'importe_total' => $suma('importe_total', 2),
        ];
    }

    /**
     * Lo que no llega a ningún lote en el rango de fechas (ignora temporada y lote).
     *
     * @return array<string, array{litros: float, importe: float, despachos: int}>
     */
    private function fueraDeLotes(int $empresaId, string $desde, string $hasta): array
    {
        // [desde 00:00:00, hasta + 1 día 00:00:00) en la zona de la app, como RepartoCombustible::rango.
        $inicio = Carbon::createFromFormat('Y-m-d H:i:s', $desde . ' 00:00:00', config('app.timezone'));
        $fin = Carbon::createFromFormat('Y-m-d H:i:s', $hasta . ' 00:00:00', config('app.timezone'))->addDay();

        $despachos = fn () => CombustibleMovimiento::query()
            ->where('combustible_movimientos.enterprise_id', $empresaId)
            ->where('combustible_movimientos.tipo', CombustibleMovimiento::TIPO_DESPACHO)
            ->where('combustible_movimientos.fecha_hora', '>=', $inicio->format('Y-m-d H:i:s'))
            ->where('combustible_movimientos.fecha_hora', '<', $fin->format('Y-m-d H:i:s'));

        $otros = $despachos()
            ->where('combustible_movimientos.estado', CombustibleMovimiento::ESTADO_VIGENTE)
            ->whereExists(fn ($q) => $q->selectRaw('1')
                ->from('combustible_maquinas')
                ->whereColumn('combustible_maquinas.enterprise_id', 'combustible_movimientos.enterprise_id')
                ->whereColumn('combustible_maquinas.fixed_asset_id', 'combustible_movimientos.fixed_asset_id')
                ->where('combustible_maquinas.va_a_lotes', false));

        $porRepartir = $despachos()
            ->porRepartir()
            ->whereNull('combustible_movimientos.reparto_id');

        $porRevisar = $despachos()
            ->where('combustible_movimientos.estado', CombustibleMovimiento::ESTADO_POR_REVISAR);

        return [
            'otros_consumos' => $this->bloque($otros),
            'por_repartir' => $this->bloque($porRepartir),
            'por_revisar' => $this->bloque($porRevisar),
        ];
    }

    /** @return array{litros: float, importe: float, despachos: int} */
    private function bloque(Builder $consulta): array
    {
        $r = $consulta
            ->selectRaw('COALESCE(SUM(combustible_movimientos.litros), 0) as litros, COALESCE(SUM(combustible_movimientos.importe), 0) as importe, COUNT(*) as despachos')
            ->first();

        return [
            'litros' => round((float) $r->litros, 3),
            'importe' => round((float) $r->importe, 2),
            'despachos' => (int) $r->despachos,
        ];
    }
}
