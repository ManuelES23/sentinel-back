<?php

namespace App\Models\Combustible;

use App\Models\FixedAsset;
use App\Models\Lote;
use App\Models\SfEmployee;
use App\Models\Temporada;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Renglón del libro de un tanque: relleno, traspaso (salida/entrada) o despacho. */
class CombustibleMovimiento extends Model
{
    protected $table = 'combustible_movimientos';

    public const TIPO_RELLENO = 'relleno';

    public const TIPO_TRASPASO_SALIDA = 'traspaso_salida';

    public const TIPO_TRASPASO_ENTRADA = 'traspaso_entrada';

    public const TIPO_DESPACHO = 'despacho';

    public const ESTADO_VIGENTE = 'vigente';

    public const ESTADO_POR_REVISAR = 'por_revisar';

    public const ESTADO_CANCELADO = 'cancelado';

    public const ORIGEN_MANUAL = 'manual';

    public const ORIGEN_DISPENSADOR = 'dispensador';

    public const ORIGEN_IMPORTACION = 'importacion';

    /** Motivos de «por revisar» que pone el dispensador (los de temporada los pone el costeo). */
    public const MOTIVO_VEHICULO_SIN_LIGAR = 'vehiculo_sin_ligar';

    public const MOTIVO_LOTE_SIN_LIGAR = 'lote_sin_ligar';

    protected $fillable = [
        'enterprise_id',
        'tanque_id',
        'tipo',
        'fecha_hora',
        'litros',
        'costo_unitario',
        'importe',
        'existencia_despues',
        'valor_despues',
        'costo_promedio_despues',
        'factura_folio',
        'proveedor',
        'traspaso_par_id',
        'tanque_contraparte_id',
        'fixed_asset_id',
        'lote_id',
        'es_todos',
        'temporada_id',
        'reparto_id',
        'operador_employee_id',
        'operador_nombre',
        'actividad',
        'km_horas',
        'vehiculo_externo',
        'vehiculo_clave',
        'lote_externo',
        'origen',
        'id_externo',
        'legacy_id',
        'estado',
        'motivo_revision',
        'cancelado_motivo',
        'cancelado_por',
        'cancelado_at',
        'observaciones',
        'created_by',
    ];

    protected $casts = [
        'fecha_hora' => 'datetime',
        'litros' => 'decimal:3',
        'costo_unitario' => 'decimal:4',
        'importe' => 'decimal:2',
        'existencia_despues' => 'decimal:3',
        'valor_despues' => 'decimal:4',
        'costo_promedio_despues' => 'decimal:4',
        'es_todos' => 'boolean',
        'reparto_id' => 'integer',
        'km_horas' => 'decimal:2',
        'cancelado_at' => 'datetime',
    ];

    public function tanque(): BelongsTo
    {
        return $this->belongsTo(CombustibleTanque::class, 'tanque_id');
    }

    /** El otro renglón de un traspaso (la entrada de una salida y viceversa). */
    public function par(): BelongsTo
    {
        return $this->belongsTo(self::class, 'traspaso_par_id');
    }

    /** Máquina (activo fijo) que recibió el despacho. */
    public function maquina(): BelongsTo
    {
        return $this->belongsTo(FixedAsset::class, 'fixed_asset_id');
    }

    public function lote(): BelongsTo
    {
        return $this->belongsTo(Lote::class);
    }

    public function temporada(): BelongsTo
    {
        return $this->belongsTo(Temporada::class);
    }

    /** Reparto mensual en el que entró este despacho (solo los que van sin lote o a «Todos los lotes»). */
    public function reparto(): BelongsTo
    {
        return $this->belongsTo(CombustibleReparto::class, 'reparto_id');
    }

    public function operador(): BelongsTo
    {
        return $this->belongsTo(SfEmployee::class, 'operador_employee_id');
    }

    public function scopeVigentes(Builder $query): Builder
    {
        return $query->where('estado', '!=', self::ESTADO_CANCELADO);
    }

    /**
     * Despachos que se reparten entre los lotes: vigentes, sin lote o a «Todos los lotes», y cuya
     * máquina no está configurada con `va_a_lotes = false` (sin máquina o sin ajuste sí entran).
     * Los por revisar y los cancelados nunca entran.
     */
    public function scopePorRepartir(Builder $query): Builder
    {
        $tabla = $query->getModel()->getTable();

        return $query->where("{$tabla}.tipo", self::TIPO_DESPACHO)
            ->where("{$tabla}.estado", self::ESTADO_VIGENTE)
            ->where(fn (Builder $q) => $q->whereNull("{$tabla}.lote_id")->orWhere("{$tabla}.es_todos", true))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from('combustible_maquinas')
                ->whereColumn('combustible_maquinas.enterprise_id', "{$tabla}.enterprise_id")
                ->whereColumn('combustible_maquinas.fixed_asset_id', "{$tabla}.fixed_asset_id")
                ->where('combustible_maquinas.va_a_lotes', false));
    }

    /** Orden del libro: cronológico y, a igual fecha, por id. */
    public function scopeOrdenLibro(Builder $query): Builder
    {
        return $query->orderBy('fecha_hora')->orderBy('id');
    }
}
