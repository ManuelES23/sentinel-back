<?php

namespace App\Support\Empaque;

use App\Models\RecipeItem;
use Illuminate\Support\Str;

/**
 * Etiquetas que un pallet (o una entrada) NO lleva: se desmarcan al capturar y no se descuentan.
 *
 * Cada clave es «{etiqueta}:{momento}», con etiqueta = `grupo` (el grupo intercambiable «Etiqueta»,
 * aunque cambie la marca elegida) o el id del producto, y momento = por_caja | al_armar | al_cerrar.
 * No se usa el id del renglón: el editor de recetas los borra y recrea.
 *
 * Solo una etiqueta puede omitirse: una clave que apunte a cajas, tarima, etc. no hace nada.
 */
class EtiquetasOmitidas
{
    public const GRUPO = 'etiqueta';

    public const FORMATO = '/^(grupo|[0-9]+):(por_caja|al_armar|al_cerrar)$/';

    /** Del grupo «Etiqueta», o producto cuyo nombre (sin mayúsculas ni acentos) empieza con «etiqueta». */
    public static function esEtiqueta(?string $grupo, ?string $nombre): bool
    {
        return self::delGrupo($grupo)
            || str_starts_with(Str::lower(Str::ascii(trim((string) $nombre))), self::GRUPO);
    }

    /** Clave con la que se omite el renglón; null si no es una etiqueta. */
    public static function clave(?string $grupo, int $productId, ?string $nombre, ?string $consumo): ?string
    {
        if (! self::esEtiqueta($grupo, $nombre)) {
            return null;
        }

        return (self::delGrupo($grupo) ? 'grupo' : $productId).':'.($consumo ?: RecipeItem::CONSUMO_POR_CAJA);
    }

    /** El renglón de receta está desmarcado. Necesita `product` cargado (o lo carga). */
    public static function omite(RecipeItem $item, ?array $omitidas): bool
    {
        if (empty($omitidas)) {
            return false;
        }

        $clave = self::clave($item->group_key, (int) $item->product_id,
            self::delGrupo($item->group_key) ? null : $item->product?->name, $item->consumo);

        return $clave !== null && in_array($clave, $omitidas, true);
    }

    /** Sin repetidos y en orden estable (para comparar); null si no hay ninguna. */
    public static function normalizar(?array $claves): ?array
    {
        $claves = array_values(array_unique(array_filter($claves ?? [], 'is_string')));
        sort($claves);

        return $claves ?: null;
    }

    /** Las que son de cada captura (pallet sin desglose o entrada). */
    public static function porCaja(?array $claves): array
    {
        return array_values(array_filter($claves ?? [], fn (string $c) => str_ends_with($c, ':'.RecipeItem::CONSUMO_POR_CAJA)));
    }

    /** Las que son del pallet completo (al armar / al cerrar). */
    public static function dePallet(?array $claves): array
    {
        return array_values(array_filter($claves ?? [], fn (string $c) => ! str_ends_with($c, ':'.RecipeItem::CONSUMO_POR_CAJA)));
    }

    private static function delGrupo(?string $grupo): bool
    {
        return mb_strtolower(trim((string) $grupo)) === self::GRUPO;
    }
}
