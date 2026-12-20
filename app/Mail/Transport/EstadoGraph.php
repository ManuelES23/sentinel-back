<?php

namespace App\Mail\Transport;

use App\Services\SettingsService;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Recuerda en system_settings (estado_correo.graph_falla) que Graph falló,
 * para que la pantalla de ajustes avise cuando entró el respaldo SMTP.
 */
class EstadoGraph
{
    /** Minutos tras los que un fallo con el mismo motivo se vuelve a escribir. */
    private const REFRESCO_MINUTOS = 5;

    public function __construct(private readonly SettingsService $settings) {}

    /** Escribe el fallo si no hay uno, si cambió el motivo o si el anterior tiene más de 5 minutos. */
    public function fallo(string $motivo): void
    {
        $actual = $this->settings->graphFalla();

        if ($actual !== null
            && ($actual['motivo'] ?? null) === $motivo
            && ! $this->esViejo($actual['at'] ?? null)) {
            return;
        }

        $this->settings->guardarGraphFalla(['at' => now()->toIso8601String(), 'motivo' => $motivo]);
    }

    /** Borra el fallo pendiente; si no hay ninguno, no escribe nada. */
    public function exito(): void
    {
        if ($this->settings->graphFalla() !== null) {
            $this->settings->guardarGraphFalla(null);
        }
    }

    private function esViejo(mixed $at): bool
    {
        if (! is_string($at)) {
            return true;
        }

        try {
            return Carbon::parse($at)->lt(now()->subMinutes(self::REFRESCO_MINUTOS));
        } catch (Throwable) {
            return true;
        }
    }
}
