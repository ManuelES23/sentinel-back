<?php

namespace App\Services\Empaque;

use App\Models\ProduccionEmpaqueConsumo;
use App\Models\RecipeItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * `etiqueta_grupo` de pallets de empaque y de sus entradas: la MARCA del producto elegido en el
 * grupo intercambiable «Etiqueta» de la receta (lo registrado en el consumo); si el producto no
 * tiene marca, su nombre. Si no hay registro (pallet anterior al grupo o sin consumo aún), la de la
 * alternativa predeterminada del grupo en la receta, o la única. Sin grupo «Etiqueta» queda null y
 * el front usa la marca del PLU.
 *
 * Lo usan el listado y las respuestas de Producción y los pallets de cada embarque, para que la
 * etiqueta diga lo mismo en todas las pantallas. Los pallets deben traer `detalles` cargados
 * (con `id` y `recipe_id`).
 */
class EtiquetaGrupoEmpaque
{
    private const GRUPO = 'etiqueta';

    /**
     * @param  Collection  $producciones  Pallets (ProduccionEmpaque) con sus `detalles`.
     * @param  callable|null  $registrada  fn($palletOEntrada): ?int con el producto elegido en el
     *                                      grupo; sin él se lee de los consumos vigentes (una consulta
     *                                      por bloque de 500 pallets).
     */
    public function exponer(Collection $producciones, ?callable $registrada = null): void
    {
        $producciones = $producciones->filter()->values();
        if ($producciones->isEmpty()) {
            return;
        }

        $registrada ??= $this->registradaDesdeConsumos($producciones);

        $productoIds = collect();
        $recetaIds = collect();
        foreach ($producciones as $p) {
            $productoIds->push($registrada($p));
            $recetaIds->push($p->recipe_id);
            foreach ($p->detalles ?? [] as $d) {
                $productoIds->push($registrada($d));
                $recetaIds->push($d->recipe_id);
            }
        }

        // Lo que se muestra de cada producto de etiqueta: su marca o, sin marca, su nombre.
        $marcaONombre = 'COALESCE(brands.name, products.name)';
        $conMarca = fn ($q) => $q->leftJoin('brands', function ($j) {
            $j->on('brands.id', '=', 'products.brand_id')->whereNull('brands.deleted_at');
        });

        $nombres = $conMarca(DB::table('products'))
            ->whereIn('products.id', $productoIds->filter()->unique()->values()->all())
            ->selectRaw("products.id, {$marcaONombre} as etiqueta")
            ->pluck('etiqueta', 'id');

        $porReceta = $conMarca(RecipeItem::query()
            ->whereIn('recipe_id', $recetaIds->filter()->unique()->values()->all())
            ->whereRaw('LOWER(TRIM(group_key)) = ?', [self::GRUPO])
            ->join('products', 'products.id', '=', 'recipe_items.product_id'))
            ->orderByDesc('recipe_items.is_default')
            ->orderBy('recipe_items.sort_order')
            ->orderBy('recipe_items.id')
            ->selectRaw("recipe_items.recipe_id, recipe_items.is_default, {$marcaONombre} as producto")
            ->get()
            ->groupBy('recipe_id')
            ->map(function (Collection $items) {
                $primero = $items->first();

                return ($primero->is_default || $items->count() === 1) ? $primero->producto : null;
            });

        $deModelo = function ($modelo) use ($registrada, $nombres, $porReceta) {
            $id = $registrada($modelo);

            return ($id ? $nombres->get($id) : null) ?? $porReceta->get($modelo->recipe_id);
        };

        foreach ($producciones as $p) {
            $detalles = collect($p->detalles ?? []);
            $etiquetasEntradas = [];
            foreach ($detalles as $d) {
                $d->setAttribute('etiqueta_grupo', $etiquetaEntrada = $deModelo($d));
                $etiquetasEntradas[] = $etiquetaEntrada;
            }
            // Pallet: lo registrado en el pallet o en sus entradas gana a la predeterminada de la receta.
            $id = $registrada($p);
            $p->setAttribute('etiqueta_grupo', ($id ? $nombres->get($id) : null)
                ?? $detalles->map(fn ($d) => ($i = $registrada($d)) ? $nombres->get($i) : null)->filter()->first()
                ?? $porReceta->get($p->recipe_id)
                ?? collect($etiquetasEntradas)->filter()->first());
        }
    }

    /** Producto elegido en el grupo «Etiqueta» por pallet (sin entrada) y por entrada, según los consumos vigentes. */
    private function registradaDesdeConsumos(Collection $producciones): callable
    {
        $elegidos = [];
        foreach ($producciones->pluck('id')->filter()->unique()->chunk(500) as $ids) {
            ProduccionEmpaqueConsumo::whereIn('produccion_id', $ids->all())
                ->whereNotNull('group_key')
                ->vigentes()
                ->orderBy('id')
                ->get(['id', 'produccion_id', 'detalle_id', 'group_key', 'product_id'])
                ->each(function (ProduccionEmpaqueConsumo $c) use (&$elegidos) {
                    if (mb_strtolower(trim((string) $c->group_key)) !== self::GRUPO) {
                        return;
                    }
                    $elegidos[$c->produccion_id.':'.($c->detalle_id ?? '')] ??= (int) $c->product_id;
                });
        }

        // Una entrada de pallet trae `produccion_id`; el pallet no.
        return fn ($modelo) => $modelo->getAttribute('produccion_id')
            ? ($elegidos[$modelo->produccion_id.':'.$modelo->id] ?? null)
            : ($elegidos[$modelo->id.':'] ?? null);
    }
}
