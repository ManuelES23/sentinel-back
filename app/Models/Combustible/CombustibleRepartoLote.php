<?php

namespace App\Models\Combustible;

use App\Models\Lote;
use App\Models\Temporada;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lote + temporada que recibe parte de un reparto, con la superficie usada como peso. */
class CombustibleRepartoLote extends Model
{
    protected $table = 'combustible_reparto_lotes';

    public const FUENTE_SEMBRADA = 'sembrada';

    public const FUENTE_LOTE = 'lote';

    protected $fillable = [
        'reparto_id',
        'lote_id',
        'temporada_id',
        'superficie',
        'fuente_superficie',
        'litros',
        'importe',
    ];

    protected $casts = [
        'reparto_id' => 'integer',
        'lote_id' => 'integer',
        'temporada_id' => 'integer',
        'superficie' => 'decimal:4',
        'litros' => 'decimal:3',
        'importe' => 'decimal:2',
    ];

    public function reparto(): BelongsTo
    {
        return $this->belongsTo(CombustibleReparto::class, 'reparto_id');
    }

    public function lote(): BelongsTo
    {
        return $this->belongsTo(Lote::class);
    }

    public function temporada(): BelongsTo
    {
        return $this->belongsTo(Temporada::class);
    }
}
