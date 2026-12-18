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

    public function operador(): BelongsTo
    {
        return $this->belongsTo(SfEmployee::class, 'operador_employee_id');
    }

    public function scopeVigentes(Builder $query): Builder
    {
        return $query->where('estado', '!=', self::ESTADO_CANCELADO);
    }

    /** Orden del libro: cronológico y, a igual fecha, por id. */
    public function scopeOrdenLibro(Builder $query): Builder
    {
        return $query->orderBy('fecha_hora')->orderBy('id');
    }
}
