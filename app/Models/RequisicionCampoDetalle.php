<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RequisicionCampoDetalle extends Model
{
    use HasFactory;

    protected $table = 'requisicion_campo_detalles';

    protected $fillable = [
        'requisicion_campo_id',
        'product_id',
        'nombre_producto',
        'cantidad',
        'unit_id',
        'precio_estimado',
        'subtotal_estimado',
        'etapa_id',
        'lote_id',
        'visita_campo_recomendacion_id',
        'observaciones',
        'cotizacion_ganadora_id',
        'purchase_order_id',
        'no_comprado_at',
        'no_comprado_por',
        'no_comprado_motivo',
    ];

    protected $appends = ['estado'];

    const ESTADO_PENDIENTE = 'pendiente';
    const ESTADO_EN_OC = 'en_oc';
    const ESTADO_NO_COMPRADO = 'no_comprado';

    protected $casts = [
        'cantidad' => 'decimal:2',
        'precio_estimado' => 'decimal:2',
        'subtotal_estimado' => 'decimal:2',
        'no_comprado_at' => 'datetime',
    ];

    // ═══════ BOOT ═══════

    protected static function boot()
    {
        parent::boot();

        static::saving(function ($detalle) {
            if ($detalle->cantidad && $detalle->precio_estimado) {
                $detalle->subtotal_estimado = $detalle->cantidad * $detalle->precio_estimado;
            }
        });
    }

    // ═══════ ESTADO ═══════

    /** Pendiente: ni está en una OC ni se marcó «no comprado». */
    public function getEstadoAttribute(): string
    {
        if ($this->no_comprado_at) {
            return self::ESTADO_NO_COMPRADO;
        }

        return $this->purchase_order_id ? self::ESTADO_EN_OC : self::ESTADO_PENDIENTE;
    }

    public function scopePendientes($query)
    {
        return $query->whereNull('purchase_order_id')->whereNull('no_comprado_at');
    }

    // ═══════ RELACIONES ═══════

    public function ordenCompra(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    public function cotizacionGanadora(): BelongsTo
    {
        return $this->belongsTo(RequisicionCotizacion::class, 'cotizacion_ganadora_id')->withTrashed();
    }

    public function noCompradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'no_comprado_por');
    }

    public function requisicion(): BelongsTo
    {
        return $this->belongsTo(RequisicionCampo::class, 'requisicion_campo_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'unit_id');
    }

    public function etapa(): BelongsTo
    {
        return $this->belongsTo(Etapa::class);
    }

    public function lote(): BelongsTo
    {
        return $this->belongsTo(Lote::class);
    }
}
