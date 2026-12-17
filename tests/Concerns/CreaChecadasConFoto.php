<?php

namespace Tests\Concerns;

use App\Models\SfFieldCheck;
use App\Models\TimeClockCheck;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Checadas del biométrico (Splendid Farms y Grupo Espléndido) con su foto en el
 * disco local falso. Usar con CreatesSfPersonalFixtures y CreatesRhFixtures.
 */
trait CreaChecadasConFoto
{
    protected function checadaSfConFoto(string $ruta, ?\DateTimeInterface $creada = null, string $estado = SfFieldCheck::STATUS_VERIFIED, ?string $bytes = null): SfFieldCheck
    {
        $creada ??= now();
        [$user, $enterprise] = $this->createAuthenticatedUserWithEnterprise();
        $employee = $this->createSfEmployee($enterprise->id, ['status' => 'active']);
        Storage::disk('local')->put($ruta, $bytes ?? $this->jpegDePrueba());
        $check = SfFieldCheck::create([
            'enterprise_id' => $enterprise->id,
            'client_uuid' => (string) Str::uuid(),
            'sf_employee_id' => $employee->id,
            'checked_by_user_id' => $user->id,
            'type' => 'check_in',
            'checked_at' => $creada,
            'evidence_photo_path' => $ruta,
            'verification_status' => $estado,
            'clock_skew_seconds' => 0,
        ]);
        $check->forceFill(['created_at' => $creada])->save();

        return $check;
    }

    protected function checadaRhConFoto(string $ruta, ?\DateTimeInterface $creada = null, string $estado = TimeClockCheck::STATUS_VERIFIED, ?string $bytes = null): TimeClockCheck
    {
        $creada ??= now();
        [, $enterprise] = $this->createAuthenticatedRhUser();
        $employee = $this->createEmployee($enterprise->id);
        Storage::disk('local')->put($ruta, $bytes ?? $this->jpegDePrueba());
        $check = TimeClockCheck::create([
            'client_uuid' => (string) Str::uuid(),
            'employee_id' => $employee->id,
            'type' => 'check_in',
            'checked_at' => $creada,
            'evidence_photo_path' => $ruta,
            'verification_status' => $estado,
            'clock_skew_seconds' => 0,
        ]);
        $check->forceFill(['created_at' => $creada])->save();

        return $check;
    }

    /** JPEG como el del checador: 640×480, calidad 85, con detalle para que pese. */
    protected function jpegDePrueba(int $ancho = 640, int $alto = 480): string
    {
        $img = imagecreatetruecolor($ancho, $alto);
        mt_srand(7);
        for ($y = 0; $y < $alto; $y += 4) {
            for ($x = 0; $x < $ancho; $x += 4) {
                imagefilledrectangle($img, $x, $y, $x + 3, $y + 3, imagecolorallocate($img, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255)));
            }
        }
        ob_start();
        imagejpeg($img, null, 85);
        imagedestroy($img);

        return ob_get_clean();
    }
}
