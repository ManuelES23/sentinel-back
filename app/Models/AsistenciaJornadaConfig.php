<?php

namespace App\Models;

use App\Traits\Loggable;
use Illuminate\Database\Eloquent\Model;

/** Configuración de jornada de una empresa en una pantalla de Asistencia (`sf` o `rh`). */
class AsistenciaJornadaConfig extends Model
{
    use Loggable;

    protected $table = 'asistencia_jornada_configs';

    protected $fillable = [
        'enterprise_id',
        'ambito',
        'comida_minutos',
        'umbral_comida_minutos',
        'jornada_minutos',
        'dias_jornada',
    ];

    protected $casts = [
        'enterprise_id' => 'integer',
        'comida_minutos' => 'integer',
        'umbral_comida_minutos' => 'integer',
        'jornada_minutos' => 'integer',
        'dias_jornada' => 'array',
    ];

    public function enterprise()
    {
        return $this->belongsTo(Enterprise::class);
    }

    public function grupos()
    {
        return $this->hasMany(AsistenciaJornadaGrupo::class, 'config_id');
    }
}
