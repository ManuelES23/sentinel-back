<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Enlace que Compras le manda a un proveedor para que capture sus precios de una
 * requisición. Del token solo se guarda el sha256.
 */
class SolicitudCotizacionProveedor extends Model
{
    protected $table = 'solicitudes_cotizacion_proveedor';

    protected $fillable = [
        'requisicion_campo_id', 'supplier_id', 'token_hash', 'fecha_limite', 'renglones_ids', 'created_by',
        'correo_enviado_a', 'correo_enviado_at', 'respondida_at', 'cotizacion_id', 'revocada_at',
    ];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'fecha_limite' => 'date',
        'renglones_ids' => 'array',
        'correo_enviado_at' => 'datetime',
        'respondida_at' => 'datetime',
        'revocada_at' => 'datetime',
    ];

    public function esVigente(): bool
    {
        return $this->revocada_at === null;
    }

    public function scopeVigentes(Builder $query): Builder
    {
        return $query->whereNull('revocada_at');
    }

    public function requisicion(): BelongsTo
    {
        return $this->belongsTo(RequisicionCampo::class, 'requisicion_campo_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function cotizacion(): BelongsTo
    {
        return $this->belongsTo(RequisicionCotizacion::class, 'cotizacion_id');
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
