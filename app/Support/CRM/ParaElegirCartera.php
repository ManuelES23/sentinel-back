<?php

namespace App\Support\CRM;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Buscador de captura de clientes y prospectos (`elegir=1`, spec 2026-12-10
 * §1): con la cartera por vendedor, cualquier vendedor puede elegir un cliente
 * o prospecto de otro para abrirle una oportunidad. Por eso NO aplica la
 * cartera y solo devuelve lo necesario para elegir: id, nombre y vendedor. La
 * ficha, los datos de contacto y el historial siguen cerrados.
 */
final class ParaElegirCartera
{
    /** @param  Builder  $query  consulta de CrmCliente o CrmProspecto ya filtrada por empresa y búsqueda */
    public static function paginar(Builder $query, int $porPagina): LengthAwarePaginator
    {
        $paginado = $query
            ->setEagerLoads([])
            ->with('vendedor:id,nombre')
            ->select($query->getModel()->qualifyColumns(['id', 'nombre', 'vendedor_id']))
            ->paginate($porPagina);

        $paginado->getCollection()->transform(fn ($registro) => [
            'id' => (int) $registro->id,
            'nombre' => $registro->nombre,
            'vendedor_id' => $registro->vendedor_id === null ? null : (int) $registro->vendedor_id,
            'vendedor' => $registro->vendedor ? ['id' => (int) $registro->vendedor->id, 'nombre' => $registro->vendedor->nombre] : null,
        ]);

        return $paginado;
    }
}
