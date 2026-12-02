<?php

namespace App\Support\CRM;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Qué clientes o prospectos puede ver el usuario. Lo arma
 * VisibilidadCartera::alcance(); nunca aborta.
 *
 * - Con `todos` (interruptor apagado o quien asigna): todos los de la empresa.
 * - Si no: solo los de su CrmVendedor activo; sin ficha, ninguno. Los
 *   pendientes por asignar (vendedor_id nulo) no son de nadie.
 */
final class AlcanceCartera
{
    public function __construct(
        public readonly int $empresaId,
        public readonly bool $todos,
        public readonly ?int $vendedorId,
    ) {}

    public function ninguno(): bool
    {
        return ! $this->todos && $this->vendedorId === null;
    }

    /** Si ESTE cliente o prospecto entra en el alcance. */
    public function incluye(Model $entidad): bool
    {
        if ($this->ninguno() || (int) $entidad->empresa_id !== $this->empresaId) {
            return false;
        }

        return $this->todos || (int) $entidad->vendedor_id === $this->vendedorId;
    }

    /**
     * Limita una consulta (o relación) de clientes o prospectos a la cartera.
     * No filtra por empresa: eso ya lo trae la consulta.
     *
     * @template T of Builder|Relation
     *
     * @param  T  $query
     * @return T
     */
    public function aplicar(Builder|Relation $query): Builder|Relation
    {
        if ($this->ninguno()) {
            $query->whereRaw('1 = 0');

            return $query;
        }

        if (! $this->todos) {
            $query->where($query->getModel()->getTable().'.vendedor_id', $this->vendedorId);
        }

        return $query;
    }
}
