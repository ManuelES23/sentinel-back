<?php

namespace App\Models;

use App\Traits\Loggable;
use Illuminate\Database\Eloquent\Model;

/** Comida propia de un grupo de puesto SF (0 = sin comida). Sin fila, usa la general. */
class AsistenciaJornadaGrupo extends Model
{
    use Loggable;

    protected $table = 'asistencia_jornada_grupos';

    protected $fillable = [
        'config_id',
        'sf_position_group_id',
        'comida_minutos',
    ];

    protected $casts = [
        'config_id' => 'integer',
        'sf_position_group_id' => 'integer',
        'comida_minutos' => 'integer',
    ];

    public function config()
    {
        return $this->belongsTo(AsistenciaJornadaConfig::class, 'config_id');
    }

    public function grupo()
    {
        return $this->belongsTo(SfPositionGroup::class, 'sf_position_group_id');
    }
}
