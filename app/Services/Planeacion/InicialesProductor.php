<?php

namespace App\Services\Planeacion;

use App\Models\Productor;

/**
 * Iniciales de un productor para Planeación (Plan de corte, Tablero e imagen
 * del correo): la primera letra de cada palabra del nombre completo, sin
 * conectores ni razón social (de, la, y, SPR, RL, SA, CV…), hasta cuatro
 * letras. Un nombre de una sola palabra da sus tres primeras letras
 * («Jualve» → «JUA»), para no quedar en una letra suelta.
 */
final class InicialesProductor
{
    private const MAXIMO = 4;

    private const UNA_PALABRA = 3;

    /** Palabras que no dan inicial (comparadas en minúsculas y sin puntos). */
    private const IGNORADAS = ['de', 'del', 'la', 'las', 'los', 'el', 'y', 'e', 'spr', 'rl', 'sa', 'cv', 'sc', 'sapi', 'srl', 'sas'];

    /**
     * Abreviaturas pedidas por el usuario, por el nombre sin razón social, en minúsculas y sin
     * espacios («Splendid Farms», «SPLENDID FARMS S.P.R. de R.L.» y «SplendidFarms» → «SFA»).
     */
    private const FIJAS = ['splendidfarms' => 'SFA'];

    /** «Juan Pérez»: nombre y apellido del productor (null si no hay productor o queda vacío). */
    public static function nombre(?Productor $productor): ?string
    {
        return $productor ? (trim("{$productor->nombre} {$productor->apellido}") ?: null) : null;
    }

    public static function de(?string $nombreCompleto): ?string
    {
        $palabras = [];
        foreach (preg_split('/\s+/u', trim((string) $nombreCompleto)) as $palabra) {
            // Solo letras y números: «S.P.R.» → «SPR», «Roberto's» → «Robertos».
            $limpia = preg_replace('/[^\p{L}\p{N}]/u', '', $palabra);
            if ($limpia !== '' && $limpia !== null) {
                $palabras[] = $limpia;
            }
        }
        if ($palabras === []) {
            return null;
        }

        $utiles = array_values(array_filter($palabras, fn (string $p) => ! in_array(mb_strtolower($p), self::IGNORADAS, true)));
        if ($utiles === []) {
            $utiles = $palabras;
        }

        // Abreviaturas fijas por nombre (sin razón social, mayúsculas ni espacios).
        $fija = self::FIJAS[mb_strtolower(implode('', $utiles))] ?? null;
        if ($fija !== null) {
            return $fija;
        }

        if (count($utiles) === 1) {
            return mb_strtoupper(mb_substr($utiles[0], 0, self::UNA_PALABRA));
        }

        $iniciales = array_map(fn (string $p) => mb_substr($p, 0, 1), array_slice($utiles, 0, self::MAXIMO));

        return mb_strtoupper(implode('', $iniciales));
    }
}
