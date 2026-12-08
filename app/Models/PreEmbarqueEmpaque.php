<?php

namespace App\Models;

use App\Traits\Loggable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class PreEmbarqueEmpaque extends Model
{
    use HasFactory, Loggable, SoftDeletes;

    protected $table = 'pre_embarques_empaque';

    protected $fillable = [
        'temporada_id',
        'entity_id',
        'entity_actual_id',
        'folio_pre_embarque',
        'espacios_caja',
        'status',
        'observaciones',
        'created_by',
    ];

    protected $casts = [
        'espacios_caja' => 'integer',
    ];

    // ── Relaciones ──

    public function temporada()
    {
        return $this->belongsTo(Temporada::class);
    }

    public function entity()
    {
        return $this->belongsTo(Entity::class);
    }

    public function entityActual()
    {
        return $this->belongsTo(Entity::class, 'entity_actual_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function detalles()
    {
        return $this->hasMany(PreEmbarqueEmpaqueDetalle::class, 'pre_embarque_id');
    }

    // ── Scopes ──

    public function scopeAbiertos($query)
    {
        return $query->where('status', 'abierto');
    }

    // ── Helpers ──

    /** Empaque donde el tráiler está cargando ahora. */
    public function empaqueActualId(): int
    {
        return (int) ($this->entity_actual_id ?? $this->entity_id);
    }

    /**
     * Último empaque distinto al actual donde se cargó un pallet
     * (la parada anterior del tráiler), o null si no viene de otro.
     */
    public function empaqueAnteriorId(): ?int
    {
        $actual = $this->empaqueActualId();

        $anterior = $this->relationLoaded('detalles')
            ? $this->detalles->filter(fn ($d) => $d->entity_id !== null && (int) $d->entity_id !== $actual)->sortByDesc('id')->first()?->entity_id
            : $this->detalles()->whereNotNull('entity_id')->where('entity_id', '!=', $actual)->orderByDesc('id')->value('entity_id');

        return $anterior !== null ? (int) $anterior : null;
    }

    /**
     * Pre-embarque abierto que lleva ese pallet cargado en una parada
     * anterior (el tráiler ya está en otro empaque), o null.
     */
    public static function enCaminoDe(int $produccionId): ?self
    {
        return static::abiertos()
            ->whereHas('detalles', fn ($d) => $d->where('produccion_id', $produccionId)
                ->whereRaw('pre_embarque_empaque_detalles.entity_id <> COALESCE(pre_embarques_empaque.entity_actual_id, pre_embarques_empaque.entity_id)'))
            ->first();
    }

    /**
     * Siguiente posición libre. Si el tráiler trae pallets de una parada anterior, se busca
     * después de la última posición que ocupan (los huecos de atrás quedan detrás de esa carga);
     * solo si ya no hay lugar después se usa el primer hueco libre.
     */
    public function nextPosition(): int
    {
        $detalles = $this->detalles()->get(['posicion_carga', 'entity_id']);

        $occupiedPositions = $detalles
            ->pluck('posicion_carga')
            ->filter()
            ->map(fn ($position) => (int) $position)
            ->unique()
            ->sort()
            ->values();

        $actual = $this->empaqueActualId();
        $ultimaDeOtraParada = (int) $detalles
            ->filter(fn ($d) => $d->entity_id !== null && (int) $d->entity_id !== $actual && $d->posicion_carga)
            ->max(fn ($d) => (int) $d->posicion_carga);

        if ($ultimaDeOtraParada > 0) {
            for ($position = $ultimaDeOtraParada + 1; $position <= $this->espacios_caja; $position++) {
                if (!$occupiedPositions->contains($position)) {
                    return $position;
                }
            }
        }

        for ($position = 1; $position <= $this->espacios_caja; $position++) {
            if (!$occupiedPositions->contains($position)) {
                return $position;
            }
        }

        return ($occupiedPositions->last() ?? 0) + 1;
    }

    public function isFull(): bool
    {
        return $this->detalles()->count() >= $this->espacios_caja;
    }
}
