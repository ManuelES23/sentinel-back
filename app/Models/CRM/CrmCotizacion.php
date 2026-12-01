<?php

namespace App\Models\CRM;

use App\Models\Enterprise;
use App\Traits\Loggable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class CrmCotizacion extends Model
{
    use HasFactory, Loggable, SoftDeletes;

    protected $table = 'crm_cotizaciones';

    protected $fillable = [
        'empresa_id', 'oportunidad_id', 'folio', 'estado',
        'fecha_emision', 'vigencia_dias', 'descuento_global_pct',
        'subtotal', 'total', 'notas', 'idioma',
    ];

    protected $casts = [
        'fecha_emision' => 'date',
        'descuento_global_pct' => 'decimal:2',
        'subtotal' => 'decimal:2',
        'total' => 'decimal:2',
    ];

    /** Idioma del PDF: cualquier valor guardado distinto de `en` es `es`. */
    protected function idioma(): Attribute
    {
        return Attribute::get(fn (?string $valor) => $valor === 'en' ? 'en' : 'es');
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Enterprise::class, 'empresa_id');
    }

    public function oportunidad(): BelongsTo
    {
        return $this->belongsTo(CrmOportunidad::class, 'oportunidad_id');
    }

    public function lineas(): HasMany
    {
        return $this->hasMany(CrmOportunidadProducto::class, 'cotizacion_id');
    }

    /** Versiones guardadas al enviar y en cada edición posterior (SBP), de la 1 en adelante. */
    public function versiones(): HasMany
    {
        return $this->hasMany(CrmCotizacionVersion::class, 'cotizacion_id')->orderBy('numero');
    }

    public function impuestos(): HasMany
    {
        return $this->hasMany(CrmCotizacionImpuesto::class, 'cotizacion_id');
    }

    /**
     * Base de la cotización después del descuento global y sin impuestos:
     * round(subtotal × (1 − descuento / 100), 2). Es el monto que toma la
     * oportunidad (`total` incluye impuestos y no se usa para eso).
     */
    public function baseConDescuento(): float
    {
        return round((float) $this->subtotal * (1 - (float) $this->descuento_global_pct / 100), 2);
    }
}
