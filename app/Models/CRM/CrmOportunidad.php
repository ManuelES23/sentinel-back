<?php

namespace App\Models\CRM;

use App\Models\Enterprise;
use App\Observers\CRM\CrmOportunidadObserver;
use App\Traits\Loggable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

#[ObservedBy([CrmOportunidadObserver::class])]
class CrmOportunidad extends Model
{
    use HasFactory, Loggable, SoftDeletes;

    protected $table = 'crm_oportunidades';

    protected $attributes = [
        'etapa' => 'prospecto',
    ];

    /**
     * Orden numérico de etapas para validar avance unidireccional.
     * cerrado_perdido (-1) es la única regresión permitida desde una etapa activa.
     * OJO: este orden solo aplica mientras la oportunidad NO esté cerrada —
     * una vez en una etapa terminal no se sale de ella (ver estaCerrada()).
     */
    public const ORDEN_ETAPAS = [
        'prospecto'       => 0,
        'calificado'      => 1,
        'propuesta'       => 2,
        'negociacion'     => 3,
        'cerrado_ganado'  => 4,
        'cerrado_perdido' => -1,
    ];

    /**
     * Etapas terminales: una vez alcanzadas, la oportunidad queda cerrada
     * de forma definitiva (no se reabre ni se mueve a ninguna otra etapa).
     */
    public const ETAPAS_TERMINALES = ['cerrado_ganado', 'cerrado_perdido'];

    /**
     * Estado de cobro de una oportunidad ganada. Nulo mientras no se gana;
     * al ganarse el observer lo pone en `por_cobrar`.
     */
    public const ESTADOS_COBRO = ['por_cobrar', 'cobrada', 'rechazada'];

    /** Máximo que cabe en monto_esperado (decimal(12,2)). */
    public const MONTO_MAXIMO = 9999999999.99;

    /**
     * Las cotizaciones con estos estados ya no representan lo que se vende:
     * no cuentan como origen del monto.
     */
    private const COTIZACION_FUERA_DEL_MONTO = ['rechazado', 'superado'];

    /** Solo lo que necesita montoOrigen(): evita cargar líneas o impuestos. */
    public const CARGA_COTIZACIONES = 'cotizaciones:id,oportunidad_id,folio,estado,subtotal,descuento_global_pct,created_at';

    /**
     * Relaciones que la API expone junto a una oportunidad. Centralizado aquí
     * para que todos los emisores del evento OportunidadUpdated manden la
     * misma forma de payload (OportunidadController y CotizacionController).
     */
    public const RELACIONES_API = [
        'prospecto:id,nombre',
        'cliente:id,nombre',
        'vendedor:id,nombre',
        'productos.producto:id,nombre,commodity,unidad_medida',
        'motivoRechazo:id,categoria_id,nombre',
        'motivoRechazo.categoria:id,nombre',
        // Solo sirve para montoOrigen(); no sale en el JSON (ver conMontoOrigen()).
        self::CARGA_COTIZACIONES,
    ];

    protected $fillable = [
        'empresa_id',
        'prospecto_id',
        'cliente_id',
        'vendedor_id',
        'nombre',
        'monto_esperado',
        'probabilidad',
        'etapa',
        'fecha_cierre_esperada',
        'notas',
        'motivo_perdida',
        'motivo_rechazo_id',
        'fecha_cierre_real',
        'tipo_producto',
        'estado_cobro',
        'cobro_actualizado_at',
        'cobro_actualizado_por',
        'corregida_at',
        'corregida_por',
    ];

    protected $casts = [
        'cobro_actualizado_at'  => 'datetime',
        'corregida_at'          => 'datetime',
        'monto_esperado'        => 'decimal:2',
        'probabilidad'          => 'integer',
        'fecha_cierre_esperada' => 'date',
        'fecha_cierre_real'     => 'datetime',
    ];

    /**
     * El folio (OPP-0001) lo asigna el modelo al crear —nunca viene del
     * request, no es fillable— y no cambia después.
     */
    protected static function booted(): void
    {
        static::creating(function (self $oportunidad) {
            if (blank($oportunidad->folio)) {
                $oportunidad->folio = self::siguienteFolio((int) $oportunidad->empresa_id);
            }
        });

        static::updating(function (self $oportunidad) {
            if ($oportunidad->isDirty('folio')) {
                $oportunidad->folio = $oportunidad->getOriginal('folio');
            }
        });
    }

    /**
     * Folio consecutivo POR EMPRESA (como las cotizaciones). Cuenta también
     * las borradas para no reutilizar un número. Dentro de una transacción
     * bloquea la fila de la empresa para que dos altas simultáneas no tomen el
     * mismo; la unicidad en BD es el índice (empresa_id, folio).
     */
    public static function siguienteFolio(int $empresaId): string
    {
        if (DB::transactionLevel() > 0) {
            DB::table('enterprises')->where('id', $empresaId)->lockForUpdate()->value('id');
        }

        $ultimo = self::withTrashed()
            ->where('empresa_id', $empresaId)
            ->where('folio', 'like', 'OPP-%')
            ->pluck('folio')
            ->map(fn ($folio) => (int) substr($folio, 4))
            ->max() ?? 0;

        return 'OPP-'.str_pad((string) ($ultimo + 1), 4, '0', STR_PAD_LEFT);
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Enterprise::class, 'empresa_id');
    }

    public function vendedor(): BelongsTo
    {
        return $this->belongsTo(CrmVendedor::class, 'vendedor_id');
    }

    public function prospecto(): BelongsTo
    {
        return $this->belongsTo(CrmProspecto::class, 'prospecto_id');
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(CrmCliente::class, 'cliente_id');
    }

    public function motivoRechazo(): BelongsTo
    {
        return $this->belongsTo(CrmMotivoRechazo::class, 'motivo_rechazo_id');
    }

    public function historialEtapas(): HasMany
    {
        return $this->hasMany(CrmOportunidadEtapa::class, 'oportunidad_id');
    }

    /**
     * Líneas de producto de la OPORTUNIDAD (cotizacion_id nulo). Las líneas de
     * cada cotización viven en la misma tabla pero se leen con CrmCotizacion::lineas().
     */
    public function productos(): HasMany
    {
        return $this->hasMany(CrmOportunidadProducto::class, 'oportunidad_id')->whereNull('cotizacion_id');
    }

    public function cotizaciones(): HasMany
    {
        return $this->hasMany(CrmCotizacion::class, 'oportunidad_id');
    }

    /** La venta registrada vigente (una sola por oportunidad, solo SBP). */
    public function ventaVigente(): HasOne
    {
        return $this->hasOne(CrmOportunidadVenta::class, 'oportunidad_id')->where('vigente', true);
    }

    /** Ajustes posteriores a la venta (rechazos y cambios de precio), vigentes y anulados. */
    public function ajustes(): HasMany
    {
        return $this->hasMany(CrmOportunidadAjuste::class, 'oportunidad_id')->orderBy('id');
    }

    public function actividades(): MorphMany
    {
        return $this->morphMany(CrmActividad::class, 'entidad');
    }

    public function scopeActivas($query)
    {
        return $query->whereNotIn('etapa', self::ETAPAS_TERMINALES);
    }

    public function scopePorVendedor($query, int $vendedorId)
    {
        return $query->where('vendedor_id', $vendedorId);
    }

    public function scopeCerradasGanadas($query)
    {
        return $query->where('etapa', 'cerrado_ganado');
    }

    /**
     * Indica si la oportunidad ya llegó a una etapa terminal (cerrada).
     * Fuente única de verdad para OportunidadController::cambiarEtapa() y
     * CotizacionController::store()/aprobar().
     */
    public function estaCerrada(): bool
    {
        return in_array($this->etapa, self::ETAPAS_TERMINALES, true);
    }

    /**
     * Indica si la oportunidad se cerró como PERDIDA.
     *
     * Se distingue de estaCerrada() porque las dos etapas terminales no son
     * simétricas frente a la aprobación de cotizaciones:
     *  - cerrado_perdido: aprobar una cotización la reabriría como ganada
     *    (dejando además un motivo_perdida obsoleto) → se rechaza.
     *  - cerrado_ganado: aprobar otra cotización NO cambia de etapa, es el
     *    flujo de "supersede" que exige el spec (la anterior pasa a superado).
     */
    public function estaPerdida(): bool
    {
        return $this->etapa === 'cerrado_perdido';
    }

    /**
     * Indica si el cambio de etapa propuesto es válido.
     */
    public function puedeAvanzarA(string $nuevaEtapa): bool
    {
        // Terminal es terminal: desde cerrado_ganado/cerrado_perdido no se
        // avanza ni se retrocede a ninguna etapa, tampoco a la otra terminal.
        if ($this->estaCerrada()) {
            return false;
        }

        if ($nuevaEtapa === 'cerrado_perdido') {
            return true;
        }

        $ordenActual = self::ORDEN_ETAPAS[$this->etapa] ?? -1;
        $ordenNuevo  = self::ORDEN_ETAPAS[$nuevaEtapa] ?? -1;

        return $ordenNuevo > $ordenActual;
    }

    /**
     * Cotización de la que viene `monto_esperado`: la más reciente que no esté
     * rechazada ni superada y cuya base (después de descuento, sin impuestos)
     * coincida con el monto a menos de medio centavo. Nulo si el monto es un
     * estimado (nunca hubo cotización, o ya no coincide con ninguna vigente).
     * Usa la relación `cotizaciones` si ya está cargada (sin consulta extra).
     */
    public function cotizacionDelMonto(): ?CrmCotizacion
    {
        $cotizaciones = $this->relationLoaded('cotizaciones')
            ? $this->cotizaciones
            : $this->cotizaciones()->get(['id', 'oportunidad_id', 'folio', 'estado', 'subtotal', 'descuento_global_pct', 'created_at']);

        $monto = (float) $this->monto_esperado;

        return $cotizaciones
            ->reject(fn (CrmCotizacion $c) => in_array($c->estado, self::COTIZACION_FUERA_DEL_MONTO, true))
            ->sort(fn (CrmCotizacion $a, CrmCotizacion $b) => [$b->created_at?->getTimestamp(), $b->id] <=> [$a->created_at?->getTimestamp(), $a->id])
            ->first(fn (CrmCotizacion $c) => abs($c->baseConDescuento() - $monto) < 0.005);
    }

    /**
     * Origen del monto, fuente única para el panel de la oportunidad y Mi día:
     * `['tipo' => 'cotizacion', 'folio' => …]`, `['tipo' => 'estimado']` o
     * `['tipo' => 'sin_monto']` (monto nulo o 0 sin cotización que lo explique).
     *
     * @return array{tipo: string, folio?: string}
     */
    public function montoOrigen(): array
    {
        $cotizacion = $this->cotizacionDelMonto();
        if ($cotizacion !== null) {
            return ['tipo' => 'cotizacion', 'folio' => $cotizacion->folio];
        }

        return (float) $this->monto_esperado > 0 ? ['tipo' => 'estimado'] : ['tipo' => 'sin_monto'];
    }

    /** Atributo `monto_origen`: solo sale en el JSON tras conMontoOrigen(). */
    public function getMontoOrigenAttribute(): array
    {
        return $this->montoOrigen();
    }

    /**
     * Prepara la oportunidad para salir por la API o por un evento: carga las
     * cotizaciones que falten (columnas mínimas), agrega `monto_origen` al JSON
     * y oculta la relación `cotizaciones`, que solo sirve para calcularlo.
     */
    public function conMontoOrigen(): static
    {
        $this->loadMissing(self::CARGA_COTIZACIONES);

        return $this->append('monto_origen')->makeHidden('cotizaciones');
    }
}
