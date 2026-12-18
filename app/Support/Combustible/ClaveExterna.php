<?php

namespace App\Support\Combustible;

use Illuminate\Support\Str;

/** Claves con las que se empatan los datos del dispensador (Triton) con los vínculos del sistema. */
class ClaveExterna
{
    /** Nombre de lote normalizado: sin acentos, en minúsculas y con los espacios colapsados. */
    public static function lote(?string $nombre): ?string
    {
        if ($nombre === null) {
            return null;
        }

        $limpio = trim(preg_replace('/\s+/u', ' ', mb_strtolower(Str::ascii($nombre))) ?? '');

        return $limpio === '' ? null : $limpio;
    }

    /**
     * Clave del vehículo de una carga: `vehiculo_id` y, si no trae, `implemento_id`.
     * Vacío o «0» cuentan como ausente.
     *
     * @param  array<string, mixed>  $carga
     */
    public static function vehiculo(array $carga): ?string
    {
        foreach (['vehiculo_id', 'implemento_id'] as $campo) {
            $valor = $carga[$campo] ?? null;
            if (! is_scalar($valor)) {
                continue;
            }
            $valor = trim((string) $valor);
            if ($valor !== '' && $valor !== '0') {
                return $valor;
            }
        }

        return null;
    }
}
