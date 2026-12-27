<?php

namespace App\Services\Combustible;

use App\Models\Combustible\CombustibleMaquina;
use App\Models\Combustible\CombustibleMovimiento;
use App\Models\FixedAsset;
use App\Models\Lote;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Lo que cargó cada máquina y lo que se despachó cada día, a partir de los despachos no cancelados
 * del libro (también los que siguen por revisar: el diésel ya salió). Solo lee.
 */
class ConsumoMaquinas
{
    /**
     * @return array{maquinas: list<array<string, mixed>>, sin_identificar: array{cargas: int, litros: float}}
     */
    public function porMaquina(int $empresaId, string $desde, string $hasta): array
    {
        $totales = $this->despachos($empresaId, $desde, $hasta)
            ->selectRaw('fixed_asset_id, SUM(litros) as litros, SUM(importe) as importe, COUNT(*) as cargas, MAX(fecha_hora) as ultima')
            ->groupBy('fixed_asset_id')
            ->orderByRaw('SUM(litros) DESC')
            ->orderBy('fixed_asset_id')
            ->toBase()->get();

        $sinMaquina = $totales->firstWhere('fixed_asset_id', null);
        $totales = $totales->whereNotNull('fixed_asset_id')->values();
        $ids = $totales->pluck('fixed_asset_id')->all();

        // withTrashed: una máquina dada de baja después sigue mostrando su nombre.
        $activos = FixedAsset::withTrashed()->with('subcategory:id,name')
            ->whereIn('id', $ids)->get(['id', 'code', 'name', 'subcategory_id'])->keyBy('id');
        $ajustes = CombustibleMaquina::where('enterprise_id', $empresaId)->whereIn('fixed_asset_id', $ids)->pluck('va_a_lotes', 'fixed_asset_id');

        // La misma expresión en select, group by y order by (MySQL con ONLY_FULL_GROUP_BY).
        $mes = 'SUBSTR(fecha_hora, 1, 7)';
        $meses = $this->despachos($empresaId, $desde, $hasta)->whereNotNull('fixed_asset_id')
            ->selectRaw("fixed_asset_id, {$mes} as mes, SUM(litros) as litros")
            ->groupByRaw("fixed_asset_id, {$mes}")->orderByRaw($mes)
            ->toBase()->get()->groupBy('fixed_asset_id');

        $lotes = $this->despachos($empresaId, $desde, $hasta)->whereNotNull('fixed_asset_id')->whereNotNull('lote_id')
            ->selectRaw('fixed_asset_id, lote_id, SUM(litros) as litros')
            ->groupBy('fixed_asset_id', 'lote_id')->orderByRaw('SUM(litros) DESC')->orderBy('lote_id')
            ->toBase()->get();
        $nombresLote = Lote::withTrashed()->whereIn('id', $lotes->pluck('lote_id')->unique()->values())->pluck('nombre', 'id');
        $lotes = $lotes->groupBy('fixed_asset_id');

        return [
            'maquinas' => $totales->map(function ($t) use ($activos, $ajustes, $meses, $lotes, $nombresLote) {
                $id = (int) $t->fixed_asset_id;
                $activo = $activos[$id] ?? null;

                return [
                    'id' => $id,
                    'codigo' => $activo?->code,
                    'nombre' => $activo?->name,
                    'subcategoria' => $activo?->subcategory?->name,
                    // Una máquina sin ajuste propio sí va a lotes.
                    'va_a_lotes' => (bool) ($ajustes[$id] ?? true),
                    'litros' => round((float) $t->litros, 3),
                    'importe' => round((float) $t->importe, 2),
                    'cargas' => (int) $t->cargas,
                    'ultima_carga' => Carbon::parse($t->ultima, config('app.timezone'))->toIso8601String(),
                    'meses' => ($meses[$id] ?? collect())->map(fn ($m) => ['mes' => $m->mes, 'litros' => round((float) $m->litros, 3)])->values()->all(),
                    'lotes' => ($lotes[$id] ?? collect())->map(fn ($l) => [
                        'id' => (int) $l->lote_id,
                        'nombre' => $nombresLote[$l->lote_id] ?? null,
                        'litros' => round((float) $l->litros, 3),
                    ])->values()->all(),
                ];
            })->all(),
            'sin_identificar' => [
                'cargas' => (int) ($sinMaquina->cargas ?? 0),
                'litros' => round((float) ($sinMaquina->litros ?? 0), 3),
            ],
        ];
    }

    /**
     * Litros despachados por día (solo días con despachos).
     *
     * @return list<array{dia: string, litros: float, despachos: int}>
     */
    public function porDia(int $empresaId, string $desde, string $hasta): array
    {
        $dia = 'SUBSTR(fecha_hora, 1, 10)';

        return $this->despachos($empresaId, $desde, $hasta)
            ->selectRaw("{$dia} as dia, SUM(litros) as litros, COUNT(*) as despachos")
            ->groupByRaw($dia)->orderByRaw($dia)
            ->toBase()->get()
            ->map(fn ($d) => ['dia' => $d->dia, 'litros' => round((float) $d->litros, 3), 'despachos' => (int) $d->despachos])
            ->all();
    }

    /** Despachos no cancelados de [desde 00:00, hasta + 1 día 00:00) en la hora de la app. */
    private function despachos(int $empresaId, string $desde, string $hasta): Builder
    {
        return CombustibleMovimiento::vigentes()
            ->where('enterprise_id', $empresaId)
            ->where('tipo', CombustibleMovimiento::TIPO_DESPACHO)
            ->where('fecha_hora', '>=', $desde . ' 00:00:00')
            ->where('fecha_hora', '<', Carbon::createFromFormat('Y-m-d', $hasta, 'UTC')->addDay()->format('Y-m-d') . ' 00:00:00');
    }
}
