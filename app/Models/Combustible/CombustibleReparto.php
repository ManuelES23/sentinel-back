<?php

namespace App\Models\Combustible;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Reparto mensual de un tanque: qué lotes reciben el combustible sin lote del mes y con qué
 * superficie (congelada al repartir). Los importes los recalcula RepartoCombustible::aplicar.
 *
 * `mes` es el día 1 del mes como texto `Y-m-d`: sin cast de fecha a propósito, para que se guarde
 * y se compare igual en MySQL y en SQLite (el cast lo guardaría con hora y no empataría la llave).
 */
class CombustibleReparto extends Model
{
    protected $table = 'combustible_repartos';

    protected $fillable = [
        'enterprise_id',
        'tanque_id',
        'mes',
        'litros',
        'importe',
        'despachos',
        'repartido_por',
        'repartido_at',
    ];

    protected $casts = [
        'litros' => 'decimal:3',
        'importe' => 'decimal:2',
        'despachos' => 'integer',
        'repartido_por' => 'integer',
        'repartido_at' => 'datetime',
    ];

    public function tanque(): BelongsTo
    {
        return $this->belongsTo(CombustibleTanque::class, 'tanque_id');
    }

    public function lotes(): HasMany
    {
        return $this->hasMany(CombustibleRepartoLote::class, 'reparto_id');
    }

    /** Despachos que entraron en este reparto. */
    public function despachosRepartidos(): HasMany
    {
        return $this->hasMany(CombustibleMovimiento::class, 'reparto_id');
    }

    public function repartidoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'repartido_por');
    }

    /** El mes como `YYYY-MM`. */
    public function mesTexto(): string
    {
        return substr((string) $this->mes, 0, 7);
    }
}
