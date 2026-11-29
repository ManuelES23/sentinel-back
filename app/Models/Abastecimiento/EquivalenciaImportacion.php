<?php

namespace App\Models\Abastecimiento;

use App\Traits\Loggable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Nombre del Excel de recepción emparejado con un registro del catálogo.
 * Se sobrescribe al volver a emparejar: sin borrado lógico.
 */
class EquivalenciaImportacion extends Model
{
    use HasFactory, Loggable;

    protected $table = 'abs_equivalencias_importacion';

    /** Columna virtual de la base (ifnull(ambito_id, 0)) para el índice único: nunca se escribe ni se expone. */
    protected $hidden = ['ambito_clave'];

    protected $fillable = [
        'enterprise_id',
        'tipo',
        'ambito_id',
        'texto',
        'clave',
        'destino_id',
        'updated_by',
    ];

    protected $casts = [
        'enterprise_id' => 'integer',
        'ambito_id' => 'integer',
        'destino_id' => 'integer',
        'updated_by' => 'integer',
    ];
}
