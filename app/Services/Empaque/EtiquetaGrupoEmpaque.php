<?php

namespace App\Services\Empaque;

use App\Models\ProduccionEmpaqueConsumo;
use App\Models\RecipeItem;
use App\Support\Empaque\EtiquetasOmitidas;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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

    /**
     * Lo mismo que `exponer` para quien solo necesita los nombres de muchos pallets (el dashboard):
     * lee sin modelos, y de los consumos solo los del grupo «Etiqueta».
     *
     * @return array{0: Collection<int, FilaEtiqueta>, 1: Collection<int, FilaEtiqueta>} pallets y
     *         entradas por id, con `etiqueta_grupo`, `etiqueta_plu`, `etiqueta` y `marca`
     */
    public function leer(Collection $ids): array
    {
        $ids = $ids->values()->all();
        $filas = fn (Collection $f): Collection => $f->map(fn (object $fila) => new FilaEtiqueta($fila));

        $entradas = $filas(DB::table('produccion_empaque_detalles')
            ->whereIn('produccion_id', $ids)
            ->orderBy('numero_entrada')
            ->get(['id', 'produccion_id', 'recipe_id', 'calibre', 'etiquetas_omitidas', 'etiqueta', 'marca']));
        $porPallet = $entradas->groupBy('produccion_id');

        $pallets = $filas(DB::table('produccion_empaque')
            ->whereNull('deleted_at')
            ->whereIn('id', $ids)
            ->get(['id', 'recipe_id', 'calibre', 'etiquetas_omitidas', 'etiqueta', 'marca']));
        foreach ($pallets as $pallet) {
            $pallet->detalles = $porPallet->get($pallet->id, collect());
        }

        if ($pallets->isNotEmpty()) {
            $this->exponer($pallets, $this->registradaDesdeConsumos($pallets, soloEtiqueta: true));
        }

        $dePlu = $this->marcaDePlu($pallets->concat($entradas)->pluck('recipe_id'));
        foreach ($pallets->concat($entradas) as $fila) {
            $fila->etiqueta_plu = $dePlu($fila->recipe_id, $fila->calibre);
        }

        return [$pallets->keyBy('id'), $entradas->keyBy('id')];
    }

    /**
     * fn($recetaId, $calibre): ?string — la marca del PLU (primero el no orgánico) del calibre en
     * la receta: lo que Producción muestra como etiqueta cuando la receta no tiene el grupo. Lo
     * mismo que `getRecipeEtiquetaByCalibre` en el front.
     */
    private function marcaDePlu(Collection $recetaIds): callable
    {
        $llave = fn ($texto): string => mb_strtolower(trim(Str::ascii((string) $texto)));

        $marcas = [];
        $filas = DB::table('recipe_calibres as rc')
            ->join('calibres as c', 'c.id', '=', 'rc.calibre_id')
            ->join('recipe_calibre_plus as rp', 'rp.recipe_calibre_id', '=', 'rc.id')
            ->join('products as p', fn ($j) => $j->on('p.id', '=', 'rp.product_id')->whereNull('p.deleted_at'))
            ->join('brands as b', fn ($j) => $j->on('b.id', '=', 'p.brand_id')->whereNull('b.deleted_at'))
            ->whereIn('rc.recipe_id', $recetaIds->filter()->unique()->values()->all())
            ->orderBy('rp.is_organic')
            ->orderBy('rp.id')
            ->get(['rc.recipe_id', 'c.nombre', 'c.valor', 'b.name', 'b.code']);
        foreach ($filas as $f) {
            foreach (array_filter([$llave($f->nombre), $llave($f->valor)], 'strlen') as $calibre) {
                $marcas[$f->recipe_id][$calibre] ??= $f->name ?: $f->code;
            }
        }

        return fn ($recetaId, $calibre): ?string => $marcas[$recetaId ?? 0][$llave($calibre)] ?? null;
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
            // Sin nada desmarcado no hay qué comparar (y es el caso de casi todos).
            if ($omitidas === []) {
                return false;
            }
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
    private function registradaDesdeConsumos(Collection $producciones, bool $soloEtiqueta = false): callable
    {
        $elegidos = [];
        foreach ($producciones->pluck('id')->filter()->unique()->chunk(500) as $ids) {
            ProduccionEmpaqueConsumo::whereIn('produccion_id', $ids->all())
                ->whereNotNull('group_key')
                ->vigentes()
                ->orderBy('id')
                // Con muchos pallets: que la base deje solo las etiquetas y sin armar modelos.
                ->when($soloEtiqueta, fn ($q) => $q->deEtiqueta()->toBase())
                ->get(['id', 'produccion_id', 'detalle_id', 'group_key', 'product_id'])
                ->each(function (object $c) use (&$elegidos) {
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
