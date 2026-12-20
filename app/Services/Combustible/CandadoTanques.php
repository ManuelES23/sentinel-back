<?php

namespace App\Services\Combustible;

use App\Models\Combustible\CombustibleTanque;
use Illuminate\Support\Collection;

/**
 * Candado de los tanques de una empresa. Toda escritura del libro (y del reparto mensual) lo toma
 * PRIMERO dentro de su transacción: así los tanques siempre se bloquean en el mismo orden (por id)
 * y dos escrituras que recorren tanques distintos no se interbloquean. Todo bloqueo de movimientos,
 * ajustes de máquina (combustible_maquinas) y repartos ocurre con este candado ya tomado: es la
 * exclusión mutua por empresa. Dentro de eso, el orden habitual es movimientos → ajuste de máquina →
 * repartos (MaquinaController bloquea el ajuste antes que los movimientos, protegido por este candado).
 *
 * Debe llamarse dentro de una transacción; repetirlo en la misma no cambia nada.
 */
class CandadoTanques
{
    /**
     * @return Collection<int, CombustibleTanque> los tanques de la empresa, bloqueados, por id
     */
    public static function empresa(int $enterpriseId): Collection
    {
        return CombustibleTanque::where('enterprise_id', $enterpriseId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }
}
