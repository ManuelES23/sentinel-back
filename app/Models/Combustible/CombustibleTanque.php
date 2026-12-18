<?php

namespace App\Models\Combustible;

use App\Models\FixedAsset;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Tanque de combustible: un activo fijo con existencia, valor y costo promedio. */
class CombustibleTanque extends Model
{
    protected $table = 'combustible_tanques';

    protected $fillable = [
        'enterprise_id',
        'fixed_asset_id',
        'nombre',
        'tipo_combustible',
        'capacidad_litros',
        'locacion',
        'tiene_dispensador',
        'existencia_litros',
        'valor_total',
        'costo_promedio',
        'is_active',
    ];

    protected $casts = [
        'capacidad_litros' => 'decimal:3',
        'tiene_dispensador' => 'boolean',
        'existencia_litros' => 'decimal:3',
        'valor_total' => 'decimal:4',
        'costo_promedio' => 'decimal:4',
        'is_active' => 'boolean',
    ];

    public const TIPO_DIESEL = 'diesel';

    public const TIPO_GASOLINA = 'gasolina';

    public function movimientos(): HasMany
    {
        return $this->hasMany(CombustibleMovimiento::class, 'tanque_id');
    }

    public function activo(): BelongsTo
    {
        return $this->belongsTo(FixedAsset::class, 'fixed_asset_id');
    }
}
