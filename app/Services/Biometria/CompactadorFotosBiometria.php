<?php

namespace App\Services\Biometria;

use App\Models\SfFieldCheck;
use App\Models\TimeClockCheck;
use Illuminate\Support\Facades\Storage;

/**
 * Achica las fotos de las checadas ya resueltas que pasaron cierto tiempo (90
 * días): 320 px de lado mayor y JPEG calidad 70, unas cuatro veces menos peso.
 * Siguen sirviendo para el reporte, el Excel y el visor; conservarlas 5 años
 * completas llenaría el disco.
 *
 * La foto compactada se guarda con el sufijo `.c.jpg`: así se sabe cuál ya se
 * procesó sin otra columna. Las pendientes y en revisión no se tocan (la
 * verificación facial y la revisión humana usan la foto completa).
 */
class CompactadorFotosBiometria
{
    public const SUFIJO = '.c.jpg';
    public const LADO = 320;
    public const CALIDAD = 70;
    public const LOTE = 200;

    /** Estados en que la checada ya no se vuelve a verificar ni a revisar. */
    private const RESUELTAS = [
        SfFieldCheck::class => [
            SfFieldCheck::STATUS_VERIFIED,
            SfFieldCheck::STATUS_MANUALLY_APPROVED,
            SfFieldCheck::STATUS_REJECTED,
            SfFieldCheck::STATUS_SUPERSEDED,
        ],
        TimeClockCheck::class => [
            TimeClockCheck::STATUS_VERIFIED,
            TimeClockCheck::STATUS_MANUALLY_APPROVED,
            TimeClockCheck::STATUS_REJECTED,
        ],
    ];

    public function __construct(private RespaldoFotosBiometria $respaldo) {}

    /**
     * @return array{compactadas: int, sin_cambio: int, faltantes: int}
     */
    public function compactar(): array
    {
        $conteo = ['compactadas' => 0, 'sin_cambio' => 0, 'faltantes' => 0];
        $corte = now()->subDays((int) config('biometrics.evidence_compact_after_days'));

        foreach (self::RESUELTAS as $modelo => $estados) {
            $modelo::query()
                ->whereIn('verification_status', $estados)
                ->whereNotNull('evidence_photo_path')
                ->where('evidence_photo_path', 'not like', '%' . self::SUFIJO)
                ->where('created_at', '<', $corte)
                ->select(['id', 'evidence_photo_path'])
                ->chunkById(self::LOTE, function ($checks) use ($modelo, &$conteo) {
                    foreach ($checks as $check) {
                        $resultado = $this->compactarUna($modelo, $check->id, $check->evidence_photo_path);
                        if ($resultado !== null) {
                            $conteo[$resultado]++;
                        }
                    }
                });
        }

        return $conteo;
    }

    /** @return 'compactadas'|'sin_cambio'|'faltantes'|null null si otra operación cambió la foto mientras tanto */
    private function compactarUna(string $modelo, int $id, string $ruta): ?string
    {
        $disco = Storage::disk('local');
        if (str_contains($ruta, '..') || ! $disco->exists($ruta)) {
            return 'faltantes';
        }

        $original = $disco->get($ruta);
        $reducida = $this->reducir($original);
        $achico = $reducida !== null && strlen($reducida) < strlen($original);
        $nueva = preg_replace('/\.jpe?g$/i', '', $ruta) . self::SUFIJO;

        $disco->put($nueva, $achico ? $reducida : $original);

        // Sin eventos de modelo: la bitácora no debe guardar rutas de fotos biométricas.
        $cambio = $modelo::query()
            ->whereKey($id)
            ->where('evidence_photo_path', $ruta)
            ->update(['evidence_photo_path' => $nueva]);
        if ($cambio === 0) {
            $disco->delete($nueva);

            return null;
        }

        $disco->delete($ruta);
        $this->respaldo->borrar($ruta);

        return $achico ? 'compactadas' : 'sin_cambio';
    }

    /** JPEG de LADO px de lado mayor (nunca agranda), o null si GD no puede leerla. */
    private function reducir(string $bytes): ?string
    {
        $imagen = @imagecreatefromstring($bytes);
        if ($imagen === false) {
            return null;
        }

        $ancho = imagesx($imagen);
        $alto = imagesy($imagen);
        $escala = min(self::LADO / $ancho, self::LADO / $alto, 1);
        $chica = imagescale($imagen, max(1, (int) round($ancho * $escala)), max(1, (int) round($alto * $escala)));
        imagedestroy($imagen);
        if ($chica === false) {
            return null;
        }

        ob_start();
        imagejpeg($chica, null, self::CALIDAD);
        imagedestroy($chica);

        return ob_get_clean() ?: null;
    }
}
