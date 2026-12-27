<?php

namespace App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\Concerns;

use App\Models\Combustible\CombustibleMovimiento;
use App\Models\Combustible\CombustibleTanque;

/**
 * Forma de una fila de movimiento del libro: la misma en el libro de movimientos y en la bandeja
 * «por revisar». Requiere PermisoCombustible en el controlador que lo usa (empresaSf()).
 */
trait FilaDeMovimiento
{
    /** @return array<string, \Closure> */
    protected function relaciones(): array
    {
        // withTrashed: un activo, lote o temporada borrado después sigue mostrando su nombre.
        return [
            'maquina' => fn ($q) => $q->withTrashed()->select('id', 'code', 'name', 'subcategory_id')->with('subcategory:id,name'),
            'lote' => fn ($q) => $q->withTrashed()->select('id', 'nombre'),
            'temporada' => fn ($q) => $q->withTrashed()->select('id', 'nombre'),
            'operador' => fn ($q) => $q->withTrashed()->select('id', 'first_name', 'last_name', 'second_last_name'),
        ];
    }

    /** @return array<int, string> id del tanque => nombre */
    protected function nombresDeTanques(): array
    {
        return CombustibleTanque::where('enterprise_id', $this->empresaSf())->pluck('nombre', 'id')->all();
    }

    /**
     * @param  array<int, string>  $nombres  id del tanque => nombre
     * @return array<string, mixed>
     */
    protected function fila(CombustibleMovimiento $m, array $nombres): array
    {
        $empleado = $m->operador;

        return [
            'id' => $m->id,
            'tipo' => $m->tipo,
            'fecha_hora' => $m->fecha_hora?->toIso8601String(),
            'litros' => (float) $m->litros,
            'costo_unitario' => (float) $m->costo_unitario,
            'importe' => (float) $m->importe,
            'existencia_despues' => (float) $m->existencia_despues,
            'valor_despues' => (float) $m->valor_despues,
            'costo_promedio_despues' => (float) $m->costo_promedio_despues,
            'tanque_id' => $m->tanque_id,
            'tanque_nombre' => $nombres[$m->tanque_id] ?? null,
            'tanque_contraparte_id' => $m->tanque_contraparte_id,
            'tanque_contraparte_nombre' => $m->tanque_contraparte_id ? ($nombres[$m->tanque_contraparte_id] ?? null) : null,
            'traspaso_par_id' => $m->traspaso_par_id,
            'factura_folio' => $m->factura_folio,
            'proveedor' => $m->proveedor,
            'fixed_asset_id' => $m->fixed_asset_id,
            'maquina_nombre' => $m->maquina?->name,
            'maquina_codigo' => $m->maquina?->code,
            'maquina_subcategoria' => $m->maquina?->subcategory?->name,
            'lote_id' => $m->lote_id,
            'lote_nombre' => $m->lote?->nombre,
            'es_todos' => (bool) $m->es_todos,
            'temporada_id' => $m->temporada_id,
            'temporada_nombre' => $m->temporada?->nombre,
            'operador_employee_id' => $m->operador_employee_id,
            'operador_nombre' => $m->operador_nombre,
            'operador' => $empleado ? $empleado->full_name : $m->operador_nombre,
            'actividad' => $m->actividad,
            'km_horas' => $m->km_horas !== null ? (float) $m->km_horas : null,
            'vehiculo_externo' => $m->vehiculo_externo,
            'vehiculo_clave' => $m->vehiculo_clave,
            'lote_externo' => $m->lote_externo,
            'origen' => $m->origen,
            'estado' => $m->estado,
            'motivo_revision' => $m->motivo_revision,
            'cancelado_motivo' => $m->cancelado_motivo,
            'cancelado_at' => $m->cancelado_at?->toIso8601String(),
            'observaciones' => $m->observaciones,
            'created_by' => $m->created_by,
            'created_at' => $m->created_at?->toIso8601String(),
        ];
    }
}
