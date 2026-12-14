<?php

namespace App\Console\Commands;

use App\Models\SfAttendanceRecord;
use Illuminate\Console\Command;

/**
 * Quita de Asistencia SF los registros que no dicen nada: sin entrada, sin
 * salida, «presente» y sin nota (los dejaban filas del Excel sin hora legible).
 * Los que tienen un estado de RH (falta, incapacidad…) o una nota se quedan.
 * Se corre una vez al desplegar; el importador ya no los crea. Repetible.
 */
class QuitarAsistenciasVaciasCommand extends Command
{
    protected $signature = 'asistencia-sf:quitar-vacios {--dry-run : Solo cuenta, no borra nada}';

    protected $description = 'Quita los registros de asistencia SF sin entrada, sin salida y sin estado ni nota';

    public function handle(): int
    {
        $vacios = SfAttendanceRecord::query()
            ->whereNull('check_in')
            ->whereNull('check_out')
            ->whereIn('status', ['present', 'late'])
            ->where(fn ($q) => $q->whereNull('notes')->orWhere('notes', ''));

        $cuantos = (clone $vacios)->count();

        if ($this->option('dry-run')) {
            $this->info("Se quitarían {$cuantos} registros sin entrada ni salida.");

            return self::SUCCESS;
        }

        $vacios->delete();
        $this->info("Se quitaron {$cuantos} registros sin entrada ni salida.");

        return self::SUCCESS;
    }
}
