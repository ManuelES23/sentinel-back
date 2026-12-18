<?php

namespace App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\Concerns;

use Illuminate\Database\Eloquent\Builder;

/** Mensajes de validación en español y búsqueda de texto segura (sin comodines de LIKE) del módulo. */
trait ValidaCombustible
{
    /** @return array<string, string> */
    protected function mensajesCombustible(): array
    {
        return [
            'required' => 'El campo :attribute es obligatorio.',
            'string' => 'El campo :attribute debe ser texto.',
            'integer' => 'El campo :attribute debe ser un número entero.',
            'numeric' => 'El campo :attribute debe ser un número.',
            'boolean' => 'El campo :attribute debe ser verdadero o falso.',
            'date' => 'El campo :attribute no es una fecha válida.',
            'in' => 'El valor de :attribute no es válido.',
            'exists' => 'El valor de :attribute no es válido.',
            'unique' => 'El valor de :attribute ya está en uso.',
            'gt.numeric' => 'El campo :attribute debe ser mayor a :value.',
            'min.numeric' => 'El campo :attribute no puede ser menor a :min.',
            'max.numeric' => 'El campo :attribute no puede ser mayor a :max.',
            'max.string' => 'El campo :attribute no puede tener más de :max caracteres.',
            'before_or_equal' => 'El campo :attribute no puede ser posterior a :date.',
            'after_or_equal' => 'El campo :attribute no puede ser anterior a :date.',
        ];
    }

    /** @return array<string, string> */
    protected function atributosCombustible(): array
    {
        return [
            'tanque_id' => 'tanque',
            'tanque_origen_id' => 'tanque de origen',
            'tanque_destino_id' => 'tanque de destino',
            'fixed_asset_id' => 'activo',
            'fecha_hora' => 'fecha y hora',
            'litros' => 'litros',
            'importe' => 'importe',
            'factura_folio' => 'folio de factura',
            'proveedor' => 'proveedor',
            'observaciones' => 'observaciones',
            'lote_id' => 'lote',
            'es_todos' => 'todos los lotes',
            'operador_employee_id' => 'operador',
            'operador_nombre' => 'nombre del operador',
            'actividad' => 'actividad',
            'km_horas' => 'kilómetros u horas',
            'motivo' => 'motivo',
            'nombre' => 'nombre',
            'tipo_combustible' => 'tipo de combustible',
            'capacidad_litros' => 'capacidad',
            'locacion' => 'locación',
            'tiene_dispensador' => 'dispensador',
            'is_active' => 'activo',
            'va_a_lotes' => 'va a lotes',
            'per_page' => 'registros por página',
            'desde' => 'fecha inicial',
            'hasta' => 'fecha final',
        ];
    }

    /**
     * Agrega un filtro «alguna de las columnas contiene $texto». Los `%`, `_` y el escape
     * del texto se toman literales; el carácter de escape es `!`, que sirve igual en MySQL y SQLite.
     *
     * @param  list<string>  $columnas
     */
    protected function contiene(Builder $query, array $columnas, string $texto): Builder
    {
        $patron = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $texto) . '%';

        return $query->where(function (Builder $q) use ($columnas, $patron) {
            foreach ($columnas as $columna) {
                $q->orWhereRaw("{$columna} LIKE ? ESCAPE '!'", [$patron]);
            }
        });
    }
}
