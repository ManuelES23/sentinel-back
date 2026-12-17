<?php

namespace App\Services\Biometria;

use App\Models\SfFieldCheck;
use App\Models\TimeClockCheck;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Copia de las fotos de las checadas en otro disco (BIOMETRICS_PHOTO_BACKUP_PATH),
 * con la misma ruta relativa que en el disco `local`. Restaurar = copiar esa
 * carpeta de vuelta a storage/app/private.
 *
 * La copia nunca borra por su cuenta (un disco de origen vacío no la vacía): solo
 * se quita una foto cuando el sistema la descarta, al compactarla o al cumplirse
 * su plazo de conservación (borrar()).
 */
class RespaldoFotosBiometria
{
    public const LOTE = 500;

    public function destino(): ?string
    {
        $destino = trim((string) config('biometrics.photo_backup_path'));

        return $destino === '' ? null : rtrim($destino, '/\\');
    }

    /**
     * @return array{copiadas: int, al_dia: int, faltantes: int, fallidas: int}
     */
    public function respaldar(): array
    {
        $conteo = ['copiadas' => 0, 'al_dia' => 0, 'faltantes' => 0, 'fallidas' => 0];
        $destino = $this->destino();
        if ($destino === null) {
            return $conteo;
        }

        foreach ([SfFieldCheck::class, TimeClockCheck::class] as $modelo) {
            $modelo::query()
                ->whereNotNull('evidence_photo_path')
                ->select(['id', 'evidence_photo_path'])
                ->chunkById(self::LOTE, function ($checks) use ($destino, &$conteo) {
                    foreach ($checks as $check) {
                        $conteo[$this->copiar($check->evidence_photo_path, $destino)]++;
                    }
                });
        }

        if ($conteo['fallidas'] > 0) {
            // Solo conteos: las rutas son de fotos biométricas.
            Log::error('Respaldo de fotos del biométrico con errores', ['fallidas' => $conteo['fallidas']]);
        }

        return $conteo;
    }

    /** Quita la copia de una foto que el sistema ya descartó. */
    public function borrar(string $ruta): void
    {
        $destino = $this->destino();
        if ($destino !== null && self::rutaSegura($ruta)) {
            $archivo = $destino . '/' . $ruta;
            if (is_file($archivo)) {
                @unlink($archivo);
            }
        }
    }

    /** @return 'copiadas'|'al_dia'|'faltantes'|'fallidas' */
    private function copiar(string $ruta, string $destino): string
    {
        if (! self::rutaSegura($ruta)) {
            return 'fallidas';
        }

        $disco = Storage::disk('local');
        if (! $disco->exists($ruta)) {
            return 'faltantes';
        }

        $archivo = $destino . '/' . $ruta;
        if (is_file($archivo) && filesize($archivo) === $disco->size($ruta)) {
            return 'al_dia';
        }

        $carpeta = dirname($archivo);
        if (! is_dir($carpeta) && ! @mkdir($carpeta, 0750, true) && ! is_dir($carpeta)) {
            return 'fallidas';
        }

        // Se escribe aparte y se renombra: un corte a la mitad no deja una copia cortada con el nombre bueno.
        $temporal = $archivo . '.tmp';
        $bytes = $disco->get($ruta);
        if ($bytes === null || @file_put_contents($temporal, $bytes) !== strlen($bytes) || ! @rename($temporal, $archivo)) {
            @unlink($temporal);

            return 'fallidas';
        }

        return 'copiadas';
    }

    /** Ruta relativa sin «..» ni raíz: nunca sale de la carpeta del respaldo. */
    private static function rutaSegura(string $ruta): bool
    {
        return $ruta !== ''
            && ! str_starts_with($ruta, '/')
            && ! str_starts_with($ruta, '\\')
            && ! preg_match('#(^|[/\\\\])\.\.([/\\\\]|$)#', $ruta)
            && ! preg_match('#^[A-Za-z]:#', $ruta);
    }
}
