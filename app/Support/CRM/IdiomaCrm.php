<?php

namespace App\Support\CRM;

/**
 * Idioma (es|en) de la petición del CRM en curso. Lo fija EstablecerIdiomaCrm
 * solo en las rutas de routes/crm.php; en todo lo demás es 'es'.
 *
 * No usa `__()`: el `fallback_locale` de la aplicación es `en` y filtraría el
 * inglés al español.
 *
 * No traducir lo que va a otras personas o al cliente (tiempo real, correos,
 * plantillas de WhatsApp) ni lo que se guarda en la base de datos.
 */
class IdiomaCrm
{
    private static string $actual = 'es';

    /** @var array<string, string>|null Diccionario de lang/crm/en.php, cargado al primer uso. */
    private static ?array $ingles = null;

    public static function actual(): string
    {
        return self::$actual;
    }

    /** Cualquier valor distinto de `en` es `es`. */
    public static function establecer(string $idioma): void
    {
        self::$actual = $idioma === 'en' ? 'en' : 'es';
    }

    /**
     * El texto en el idioma actual. La llave es el texto español exacto; sin
     * traducción se devuelve tal cual. En ambos idiomas reemplaza `:clave`.
     *
     * @param  array<string, string|int|float>  $reemplazos
     */
    public static function t(string $es, array $reemplazos = []): string
    {
        $texto = $es;
        if (self::$actual === 'en') {
            self::$ingles ??= require base_path('lang/crm/en.php');
            $texto = self::$ingles[$es] ?? $es;
        }

        $pares = [];
        foreach ($reemplazos as $clave => $valor) {
            $pares[':'.$clave] = (string) $valor;
        }

        // strtr prueba primero las claves más largas y no vuelve sobre lo reemplazado.
        return $pares === [] ? $texto : strtr($texto, $pares);
    }
}
