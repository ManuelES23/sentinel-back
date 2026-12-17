<?php

namespace App\Support\Biometria;

use Carbon\CarbonInterface;

/**
 * Cuánto se conserva la foto de evidencia de una checada (biométrico de campo de
 * Splendid Farms y checador de Grupo Espléndido).
 *
 * Reforma laboral 2027 (registro electrónico de jornada): al menos 5 años desde
 * que la checada llegó al servidor. BIOMETRICS_EVIDENCE_RETENTION_DAYS solo puede
 * alargar el plazo; un valor menor (el viejo de 90 días) no tiene efecto.
 */
class RetencionEvidencia
{
    public const MINIMO_ANIOS = 5;

    /**
     * Plazo que se usó hasta 2026-12: las fotos de checadas con más días que esto
     * pueden haberse borrado ya, así que una checada válida sin archivo es «vencida».
     */
    public const PLAZO_ANTERIOR_DIAS = 90;

    /** Las fotos de checadas creadas antes de esta fecha ya pueden borrarse. */
    public static function corte(): CarbonInterface
    {
        $minimo = now()->subYears(self::MINIMO_ANIOS);
        $configurado = now()->subDays((int) config('biometrics.evidence_retention_days'));

        return $configurado->lt($minimo) ? $configurado : $minimo;
    }
}
