<?php

namespace App\Services\Empaque;

use App\Models\ProduccionEmpaqueConsumo;
use App\Models\RecipeItem;
use App\Support\Empaque\EtiquetasOmitidas;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * `etiqueta_grupo` de pallets de empaque y de sus entradas: la MARCA del producto elegido en el
 * grupo intercambiable «Etiqueta» de la receta (lo registrado en el consumo); si el producto no
 * tiene marca, su nombre. Si no hay registro (pallet anterior al grupo o sin consumo aún), la de la
 * alternativa predeterminada del grupo en la receta, o la única. Sin grupo «Etiqueta» queda null y
 * el front usa la marca del PLU.
 *
 * Con la etiqueta desmarcada al capturar es «Sin etiqueta»: la del grupo o, en recetas sin ese
 * grupo, todas las etiquetas de la receta.
 *
 * Lo usan el listado y las respuestas de Producción y los pallets de cada embarque, para que la
 * etiqueta diga lo mismo en todas las pantallas. Los pallets deben traer `detalles` cargados
 * (con `id` y `recipe_id`).
 */
class EtiquetaGrupoEmpaque
{
    private const GRUPO = 'etiqueta';

    public const SIN_ETIQUETA = 'Sin etiqueta';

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

        $sinEtiqueta = $this->detectorSinEtiqueta($producciones);

        $deModelo = function ($modelo) use ($registrada, $nombres, $porReceta, $sinEtiqueta) {
            if ($sinEtiqueta($modelo)) {
                return self::SIN_ETIQUETA;
            }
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
            // Con entradas, lo desmarcado vive en ellas: gana la primera que sí lleve etiqueta.
            if ($detalles->isNotEmpty() && $detalles->contains(fn ($d) => $d->etiqueta_grupo === self::SIN_ETIQUETA)) {
                $conEtiqueta = collect($etiquetasEntradas)->reject(fn ($e) => $e === self::SIN_ETIQUETA);
                $p->setAttribute('etiqueta_grupo',
                    $conEtiqueta->isEmpty() ? self::SIN_ETIQUETA : $conEtiqueta->filter()->first());

                continue;
            }
            if ($detalles->isEmpty() && $sinEtiqueta($p)) {
                $p->setAttribute('etiqueta_grupo', self::SIN_ETIQUETA);

                continue;
            }

            // Pallet: lo registrado en el pallet o en sus entradas gana a la predeterminada de la receta.
            $id = $registrada($p);
            $p->setAttribute('etiqueta_grupo', ($id ? $nombres->get($id) : null)
                ?? $detalles->map(fn ($d) => ($i = $registrada($d)) ? $nombres->get($i) : null)->filter()->first()
                ?? $porReceta->get($p->recipe_id)
                ?? collect($etiquetasEntradas)->filter()->first());
        }
    }

    /** fn($palletOEntrada): bool — se desmarcó su etiqueta. Solo consulta recetas si alguien desmarcó algo. */
    private function detectorSinEtiqueta(Collection $producciones): callable
    {
        $recetaIds = $producciones
            ->flatMap(fn ($p) => collect($p->detalles ?? [])->push($p))
            ->filter(fn ($m) => ! empty($m->etiquetas_omitidas))
            ->pluck('recipe_id')->filter()->unique()->values()->all();

        $etiquetas = $recetaIds === [] ? collect() : RecipeItem::query()
            ->whereIn('recipe_id', $recetaIds)
            ->where('is_optional', false)
            ->with(['product' => fn ($q) => $q->withTrashed()])
            ->get()
            ->map(fn (RecipeItem $i) => ['recipe_id' => $i->recipe_id, 'clave' => EtiquetasOmitidas::clave(
                $i->group_key, (int) $i->product_id, $i->product?->name, $i->consumo)])
            ->filter(fn (array $e) => $e['clave'] !== null)
            ->groupBy('recipe_id');

        return function ($modelo) use ($etiquetas): bool {
            $omitidas = $modelo->etiquetas_omitidas ?? [];
            $claves = collect($etiquetas->get($modelo->recipe_id))->pluck('clave')->unique();
            // Una entrada solo responde de las suyas (por caja); las del pallet viven en el pallet.
            if ($modelo->getAttribute('produccion_id')) {
                $claves = collect(EtiquetasOmitidas::porCaja($claves->all()));
            }

            // Con grupo «Etiqueta» manda la marca; sin él, solo si no lleva ninguna. Una clave
            // «grupo:» que quedó de otra receta no cuenta.
            $deMarca = $claves->filter(fn (string $c) => str_starts_with($c, 'grupo:'));
            if ($deMarca->isNotEmpty()) {
                return $deMarca->intersect($omitidas)->isNotEmpty();
            }

            return $omitidas !== [] && $claves->isNotEmpty() && $claves->diff($omitidas)->isEmpty();
        };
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
