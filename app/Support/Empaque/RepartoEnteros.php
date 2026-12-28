<?php

namespace App\Support\Empaque;

/** Reparto de cajas en enteros. */
final class RepartoEnteros
{
    /**
     * Reparte $cantidad cajas en enteros proporcionales a $partes (resto mayor), sobre
     * una base de $total cajas: si las partes suman menos que el pallet (un renglón de
     * un proceso borrado), lo que le tocaba a ese renglón no se asigna a nadie.
     *
     * @param  int[]  $partes
     * @return int[] con las mismas llaves que $partes
     */
    public static function repartir(int $cantidad, int $total, array $partes): array
    {
        $suma = array_sum($partes);
        $base = max($total, $suma);
        if ($base <= 0) {
            return array_map(fn () => 0, $partes);
        }

        $asignable = (int) round($cantidad * $suma / $base);
        $enteros = [];
        $restos = [];
        foreach ($partes as $i => $parte) {
            $exacto = $suma > 0 ? $asignable * $parte / $suma : 0;
            $enteros[$i] = (int) floor($exacto);
            $restos[$i] = $exacto - $enteros[$i];
        }
        arsort($restos);
        $falta = $asignable - array_sum($enteros);
        foreach (array_keys($restos) as $i) {
            if ($falta <= 0) {
                break;
            }
            $enteros[$i]++;
            $falta--;
        }

        return $enteros;
    }
}
