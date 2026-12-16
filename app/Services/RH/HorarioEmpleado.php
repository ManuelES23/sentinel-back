<?php

namespace App\Services\RH;

use App\Models\Employee;
use App\Models\WorkSchedule;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Horario de un empleado de RH: el propio; si no tiene, el predeterminado de su
 * empresa (enterprise_work_schedule.is_default); si no hay, ninguno.
 */
class HorarioEmpleado
{
    public function de(Employee $empleado): ?WorkSchedule
    {
        return $this->paraVarios(collect([$empleado]))[$empleado->id];
    }

    /**
     * En dos consultas, sean cuantos sean.
     *
     * @param  Collection<int, Employee>  $empleados
     * @return array<int, ?WorkSchedule> por id de empleado
     */
    public function paraVarios(Collection $empleados): array
    {
        $predeterminados = DB::table('enterprise_work_schedule')
            ->whereIn('enterprise_id', $empleados->pluck('enterprise_id')->filter()->unique()->all())
            ->where('is_default', true)
            ->orderBy('work_schedule_id')
            ->get(['enterprise_id', 'work_schedule_id']);

        $horarios = WorkSchedule::findMany(
            $empleados->pluck('work_schedule_id')
                ->concat($predeterminados->pluck('work_schedule_id'))
                ->filter()
                ->unique()
                ->values()
        )->keyBy('id');

        // Un horario borrado no cuenta, ni como propio ni como predeterminado.
        $deEmpresa = [];
        foreach ($predeterminados as $fila) {
            $deEmpresa[$fila->enterprise_id] ??= $horarios->get($fila->work_schedule_id);
        }

        $resultado = [];
        foreach ($empleados as $empleado) {
            $resultado[$empleado->id] = $horarios->get($empleado->work_schedule_id)
                ?? $deEmpresa[$empleado->enterprise_id] ?? null;
        }

        return $resultado;
    }
}
