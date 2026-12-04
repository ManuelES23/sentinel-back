<?php

namespace App\Services\RH;

use App\Models\Employee;
use App\Models\Enterprise;

/**
 * De qué empresa salen los festivos de un empleado: su excepción (otra empresa) → la empresa que
 * sigue su propia empresa → su empresa. Una empresa sigue a otra a un solo nivel (la pantalla de
 * Festivos no deja encadenarlas), así que no hay recursión.
 */
class EmpresaDeFestivos
{
    public function deEmpleado(Employee $empleado): int
    {
        return $this->deEmpresa($this->origen($empleado));
    }

    /** La empresa de la que parte: su excepción o la suya (falta ver si esa sigue a otra). */
    public function origen(Employee $empleado): int
    {
        return (int) ($empleado->holiday_source_enterprise_id ?: $empleado->enterprise_id);
    }

    public function deEmpresa(int $empresaId): int
    {
        return (int) (Enterprise::whereKey($empresaId)->value('holiday_source_enterprise_id') ?: $empresaId);
    }
}
