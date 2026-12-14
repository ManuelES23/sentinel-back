<?php

namespace App\Console\Commands;

use App\Models\SfAttendanceRecord;
use App\Models\SfFieldCheck;
use App\Services\AttendanceConsolidationService;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Vuelve a armar la asistencia de los días con chequeos de campo resueltos,
 * con la regla de jornada de AttendanceConsolidationService (la salida de
 * madrugada cierra el turno del día anterior). Se corre una vez al desplegar;
 * lo nuevo ya se consolida así. Repetible.
 */
class ReconsolidarChecadorCampoCommand extends Command
{
    protected $signature = 'checador-campo:reconsolidar
        {--desde= : Primer día a revisar (AAAA-MM-DD); por omisión, todos}
        {--dry-run : Solo cuenta, no cambia nada}';

    protected $description = 'Corrige la asistencia de los turnos que cruzan la medianoche (checador de campo SF)';

    public function handle(AttendanceConsolidationService $consolidacion): int
    {
        $aplicar = ! $this->option('dry-run');
        $desde = $this->option('desde');

        $dias = [];
        SfFieldCheck::query()
            ->whereNotNull('sf_employee_id')
            ->whereIn('verification_status', [SfFieldCheck::STATUS_VERIFIED, SfFieldCheck::STATUS_MANUALLY_APPROVED])
            ->when($desde, fn ($q) => $q->where('checked_at', '>=', Carbon::parse($desde)->startOfDay()))
            ->select(['id', 'sf_employee_id', 'enterprise_id', 'checked_at'])
            ->chunkById(500, function ($checks) use (&$dias) {
                foreach ($checks as $check) {
                    $dia = $check->checked_at->copy()->startOfDay();
                    foreach ([$dia->copy()->subDay(), $dia] as $fecha) {
                        $dias[$check->sf_employee_id . '|' . $fecha->toDateString()] = $check->enterprise_id;
                    }
                }
            });

        ksort($dias);
        $corregidos = 0;
        foreach ($dias as $llave => $empresaId) {
            [$empleadoId, $fecha] = explode('|', $llave);
            // Lo importado de Excel después de las checadas se respeta.
            $importado = SfAttendanceRecord::where('sf_employee_id', $empleadoId)
                ->whereDate('date', $fecha)
                ->whereNotNull('source_file')
                ->exists();
            if (! $importado && $consolidacion->consolidarDia((int) $empleadoId, $fecha, $empresaId, $aplicar)) {
                $corregidos++;
                $this->line("  empleado {$empleadoId} · {$fecha}");
            }
        }

        $this->info(($aplicar ? 'Se corrigieron ' : 'Se corregirían ') . "{$corregidos} días.");

        return self::SUCCESS;
    }
}
