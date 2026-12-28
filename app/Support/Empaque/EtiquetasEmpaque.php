<?php

namespace App\Support\Empaque;

/** Calibres y presentaciones como se muestran y agrupan, sin tocar la base. */
final class EtiquetasEmpaque
{
    public const SIN_CALIBRE = 'Sin calibre';

    public const SIN_PRESENTACION = 'Sin presentación';

    public const SIN_ETIQUETA = 'Sin etiqueta';

    /** Sin el prefijo «Calibre», «8 x 6» → «8×6» y solo la primera letra en mayúscula. */
    public static function calibre(?string $v): string
    {
        $v = preg_replace('/^calibre(?![a-záéíóúñ])[\s:.]*/iu', '', self::limpiar($v));
        $v = preg_replace('/(?<=\d)\s*[x×]\s*(?=\d)/iu', '×', $v);
        if ($v === '') {
            return self::SIN_CALIBRE;
        }
        $v = mb_strtolower($v);

        return mb_strtoupper(mb_substr($v, 0, 1)).mb_substr($v, 1);
    }

    /** Conserva la escritura original; solo recorta y junta espacios. */
    public static function presentacion(?string $v): string
    {
        $v = self::limpiar($v);

        return $v === '' ? self::SIN_PRESENTACION : $v;
    }

    /** La primera que no esté vacía (etiqueta y, si no, marca). */
    public static function etiqueta(?string ...$textos): string
    {
        foreach ($textos as $texto) {
            if (($v = self::limpiar($texto)) !== '') {
                return $v;
            }
        }

        return self::SIN_ETIQUETA;
    }

    /** Llave para agrupar etiquetas sin distinguir mayúsculas. */
    public static function clave(string $etiqueta): string
    {
        return mb_strtolower($etiqueta);
    }

    /**
     * Primero los numéricos, luego los de texto y al final «Sin calibre».
     *
     * @param  string[]  $nombres  calibres ya normalizados
     * @return string[]
     */
    public static function ordenarCalibres(array $nombres): array
    {
        $grupo = fn (string $n) => $n === self::SIN_CALIBRE ? 2 : (preg_match('/^\d/', $n) ? 0 : 1);

        usort($nombres, fn (string $a, string $b) => $grupo($a) <=> $grupo($b) ?: strnatcasecmp($a, $b));

        return $nombres;
    }

    private static function limpiar(?string $v): string
    {
        return trim(preg_replace('/\s+/u', ' ', (string) $v));
    }
}
