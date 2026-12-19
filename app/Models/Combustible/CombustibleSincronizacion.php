<?php

namespace App\Models\Combustible;

use Illuminate\Database\Eloquent\Model;

/** Bitácora de una sincronización con el dispensador: ventana pedida, contadores y errores. */
class CombustibleSincronizacion extends Model
{
    protected $table = 'combustible_sincronizaciones';

    public const ORIGEN_PROGRAMADA = 'programada';

    public const ORIGEN_MANUAL = 'manual';

    public const ESTADO_OK = 'ok';

    public const ESTADO_ERROR = 'error';

    protected $fillable = [
        'enterprise_id',
        'origen',
        'user_id',
        'desde',
        'hasta',
        'estado',
        'nuevas',
        'duplicadas',
        'por_revisar',
        'errores',
        'mensaje',
        'detalle',
        'started_at',
        'finished_at',
    ];

    protected $casts = [
        'desde' => 'datetime',
        'hasta' => 'datetime',
        'nuevas' => 'integer',
        'duplicadas' => 'integer',
        'por_revisar' => 'integer',
        'errores' => 'integer',
        'detalle' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];
}
