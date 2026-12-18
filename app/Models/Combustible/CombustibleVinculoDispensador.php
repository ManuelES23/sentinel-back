<?php

namespace App\Models\Combustible;

use App\Models\FixedAsset;
use App\Models\Lote;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Liga un vehículo o un lote del dispensador (por su clave externa) con una máquina,
 * un tanque o un lote del sistema. `es_todos` marca el lote «TODOS» (se reparte).
 */
class CombustibleVinculoDispensador extends Model
{
    protected $table = 'combustible_vinculos_dispensador';

    public const TIPO_VEHICULO = 'vehiculo';

    public const TIPO_LOTE = 'lote';

    protected $fillable = [
        'enterprise_id',
        'tipo',
        'clave_externa',
        'nombre_externo',
        'fixed_asset_id',
        'combustible_tanque_id',
        'lote_id',
        'es_todos',
        'created_by',
    ];

    protected $casts = [
        'es_todos' => 'boolean',
    ];

    /** ¿Apunta a algo? Un vínculo cuyos destinos se borraron (todo nulo) cuenta como sin ligar. */
    public function ligado(): bool
    {
        return $this->fixed_asset_id !== null || $this->combustible_tanque_id !== null
            || $this->lote_id !== null || $this->es_todos;
    }

    /**
     * Lote al que apunta un vínculo de lote: `es_todos` (se reparte) o un `lote_id`; null si no apunta a ninguno.
     *
     * @return array{lote_id: ?int, es_todos: bool}|null
     */
    public function destinoDeLote(): ?array
    {
        if ($this->es_todos) {
            return ['lote_id' => null, 'es_todos' => true];
        }

        return $this->lote_id !== null ? ['lote_id' => (int) $this->lote_id, 'es_todos' => false] : null;
    }

    public function maquina(): BelongsTo
    {
        return $this->belongsTo(FixedAsset::class, 'fixed_asset_id');
    }

    public function tanque(): BelongsTo
    {
        return $this->belongsTo(CombustibleTanque::class, 'combustible_tanque_id');
    }

    public function lote(): BelongsTo
    {
        return $this->belongsTo(Lote::class);
    }
}
