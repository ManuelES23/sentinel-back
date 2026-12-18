<?php

namespace App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible;

use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\Concerns\PermisoCombustible;
use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\Concerns\ValidaCombustible;
use App\Http\Controllers\Controller;
use App\Models\Combustible\CombustibleMaquina;
use App\Models\Combustible\CombustibleTanque;
use App\Models\FixedAsset;
use App\Models\Lote;
use App\Models\SfEmployee;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Catálogos de apoyo de las capturas de combustible (todo acotado a Splendid Farms, máx. 100 filas). */
class CatalogoController extends Controller
{
    use PermisoCombustible;
    use ValidaCombustible;

    private const LIMITE = 100;

    /** GET catalogos/maquinas?q= (view): activos de la categoría de maquinaria, con su ajuste «va a lotes». */
    public function maquinas(Request $request): JsonResponse
    {
        $this->exigirPermiso('view');

        // Los tanques configurados no son máquinas: se llenan con traspasos, no con despachos.
        $activos = $this->activosDe(config('combustible.categoria_maquinaria'), $request)
            ->whereNotIn('fixed_assets.id', CombustibleTanque::where('enterprise_id', $this->empresaSf())->select('fixed_asset_id'))
            ->get();
        $ajustes = CombustibleMaquina::where('enterprise_id', $this->empresaSf())
            ->whereIn('fixed_asset_id', $activos->pluck('id'))
            ->pluck('va_a_lotes', 'fixed_asset_id');

        return $this->responder($activos->map(fn (FixedAsset $a) => [
            'id' => $a->id,
            'code' => $a->code,
            'name' => $a->name,
            'categoria' => $a->category?->name,
            'subcategoria' => $a->subcategory?->name,
            // Una máquina sin ajuste propio sí va a lotes.
            'va_a_lotes' => (bool) ($ajustes[$a->id] ?? true),
        ]));
    }

    /** GET catalogos/activos-tanque?q= (view): activos de la subcategoría de tanques, y si ya están configurados. */
    public function activosTanque(Request $request): JsonResponse
    {
        $this->exigirPermiso('view');

        $activos = $this->activosDe(config('combustible.subcategoria_tanque'), $request)->get();
        $configurados = CombustibleTanque::where('enterprise_id', $this->empresaSf())
            ->whereIn('fixed_asset_id', $activos->pluck('id'))
            ->pluck('id', 'fixed_asset_id');

        return $this->responder($activos->map(fn (FixedAsset $a) => [
            'id' => $a->id,
            'code' => $a->code,
            'name' => $a->name,
            'categoria' => $a->category?->name,
            'subcategoria' => $a->subcategory?->name,
            'ya_es_tanque' => $configurados->has($a->id),
            'tanque_id' => $configurados[$a->id] ?? null,
        ]));
    }

    /** GET catalogos/lotes?q= (view): lotes activos. Los lotes no pertenecen a una empresa. */
    public function lotes(Request $request): JsonResponse
    {
        $this->exigirPermiso('view');
        $q = $this->texto($request);

        $query = Lote::where('is_active', true);
        if ($q !== '') {
            $this->contiene($query, ['lotes.nombre', 'lotes.codigo'], $q);
        }

        return $this->responder($query->orderBy('nombre')->orderBy('id')->limit(self::LIMITE)
            ->get(['id', 'nombre', 'codigo', 'numero_lote'])
            ->map(fn (Lote $l) => [
                'id' => $l->id,
                'nombre' => $l->nombre,
                'codigo' => $l->codigo,
                'numero_lote' => $l->numero_lote,
            ]));
    }

    /** GET catalogos/operadores?q= (view): empleados activos de Splendid Farms. */
    public function operadores(Request $request): JsonResponse
    {
        $this->exigirPermiso('view');
        $q = $this->texto($request);

        $query = SfEmployee::active()->where('enterprise_id', $this->empresaSf());
        if ($q !== '') {
            $this->contiene($query, [
                'sf_employees.first_name', 'sf_employees.last_name', 'sf_employees.second_last_name', 'sf_employees.code',
            ], $q);
        }

        return $this->responder($query->orderBy('first_name')->orderBy('last_name')->orderBy('id')->limit(self::LIMITE)
            ->get(['id', 'code', 'first_name', 'last_name', 'second_last_name'])
            ->map(fn (SfEmployee $e) => [
                'id' => $e->id,
                'code' => $e->code,
                'nombre' => $e->full_name,
            ]));
    }

    // ------------------------------------------------------------------ apoyo

    /** Activos de SF cuya categoría o subcategoría se llama `$nombre`, filtrados por `q` (nombre o código). */
    private function activosDe(string $nombre, Request $request): Builder
    {
        $q = $this->texto($request);

        $query = FixedAsset::where('fixed_assets.enterprise_id', $this->empresaSf())
            ->where('fixed_assets.is_active', true)
            ->where(fn (Builder $w) => $w
                ->whereHas('category', fn (Builder $c) => $c->where('name', $nombre))
                ->orWhereHas('subcategory', fn (Builder $c) => $c->where('name', $nombre)))
            ->with(['category:id,name', 'subcategory:id,name']);

        if ($q !== '') {
            $this->contiene($query, ['fixed_assets.name', 'fixed_assets.code'], $q);
        }

        return $query->select('fixed_assets.id', 'fixed_assets.code', 'fixed_assets.name', 'fixed_assets.category_id', 'fixed_assets.subcategory_id')
            ->orderBy('fixed_assets.name')->orderBy('fixed_assets.id')->limit(self::LIMITE);
    }

    private function texto(Request $request): string
    {
        $request->validate(['q' => 'nullable|string|max:100'], $this->mensajesCombustible(), $this->atributosCombustible());

        return trim((string) $request->query('q', ''));
    }

    private function responder($filas): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $filas->values()]);
    }
}
