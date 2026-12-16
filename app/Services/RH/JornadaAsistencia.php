<?php

namespace App\Services\RH;

use App\Models\WorkSchedule;
use Carbon\Carbon;

/**
 * Cuentas del Reporte de checador, todas en minutos: horas trabajadas con la
 * comida descontada, jornada del día y horas extra. El festivo no se decide
 * aquí: quien llama pasa jornada 0 ese día.
 */
class JornadaAsistencia
{
    /** La comida se resta solo si lo trabajado pasa del umbral. */
    public static function horas(int $brutoMin, ?int $comidaMin, int $umbralMin): int
    {
        $comida = $brutoMin > $umbralMin ? (int) $comidaMin : 0;

        return max(0, $brutoMin - $comida);
    }

    /** Null = no se sabe su jornada (sin horario). Con jornada 0 todo es extra. */
    public static function extra(int $horasMin, ?int $jornadaMin): ?int
    {
        return $jornadaMin === null ? null : max(0, $horasMin - $jornadaMin);
    }

    /**
     * Jornada según el horario del empleado. El domingo nunca se trabaja, haya
     * horario o no (igual que en WorkingDaysCalculator).
     */
    public static function jornadaDeHorario(?WorkSchedule $horario, Carbon $dia, ?int $comidaMin, int $umbralMin): ?int
    {
        if ($dia->isSunday()) {
            return 0;
        }

        if (! $horario) {
            return null;
        }

        $nombre = WorkSchedule::DAYS[$dia->dayOfWeek];
        $inicio = $horario->{$nombre.'_start'};
        $fin = $horario->{$nombre.'_end'};

        if (! $inicio || ! $fin) {
            return 0;
        }

        $duracion = self::minutosDelDia($fin) - self::minutosDelDia($inicio);
        // Turno que termina al día siguiente.
        if ($duracion < 0) {
            $duracion += 24 * 60;
        }

        return self::horas($duracion, $comidaMin, $umbralMin);
    }

    /**
     * Jornada igual todos los días configurados (ya sin comida).
     *
     * @param  array<int>  $dias  días ISO (1 = lunes)
     */
    public static function jornadaFija(Carbon $dia, int $jornadaMin, array $dias): int
    {
        return ! $dia->isSunday() && in_array($dia->dayOfWeekIso, $dias) ? $jornadaMin : 0;
    }

    /** h:mm; sin dato, en blanco. */
    public static function formato(?int $min): string
    {
        return $min === null ? '' : sprintf('%d:%02d', intdiv($min, 60), $min % 60);
    }

    /** `HH:MM` o `HH:MM:SS` a minutos desde la medianoche. */
    private static function minutosDelDia(string $hora): int
    {
        [$horas, $minutos] = explode(':', $hora);

        return (int) $horas * 60 + (int) $minutos;
    }
}
