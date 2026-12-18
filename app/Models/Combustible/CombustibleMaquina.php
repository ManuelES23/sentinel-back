<?php

namespace App\Models\Combustible;

use App\Models\FixedAsset;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Máquina que recibe combustible; `va_a_lotes` indica si su consumo se costea a los lotes. */
class CombustibleMaquina extends Model
{
    protected $table = 'combustible_maquinas';

    protected $fillable = [
        'enterprise_id',
        'fixed_asset_id',
        'va_a_lotes',
    ];

    protected $casts = [
        'va_a_lotes' => 'boolean',
    ];

    public function activo(): BelongsTo
    {
        return $this->belongsTo(FixedAsset::class, 'fixed_asset_id');
    }
}
