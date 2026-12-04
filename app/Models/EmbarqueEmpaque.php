<?php

namespace App\Models;

use App\Traits\Loggable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class EmbarqueEmpaque extends Model
{
    use HasFactory, SoftDeletes, Loggable;

    protected $table = 'embarques_empaque';

    /**
     * El estado lo pone el sistema: «Programado» y «Cargando» son del pre-embarque (sin tarimas /
     * con tarimas escaneadas) y un embarque registrado, con o sin manifiesto, nace «En tránsito».
     */
    public const ESTADO_AL_REGISTRAR = 'en_transito';

    /** Lo único que se elige a mano desde la acción «Estado» (cancelar = eliminar el embarque). */
    public const ESTADOS_EDITABLES = ['en_transito', 'entregado'];

    /** Estados que solo pone el sistema (el pre-embarque); un embarque ya no los toma. */
    public const ESTADOS_DEL_SISTEMA = ['programado', 'cargando'];

    protected $fillable = [
        'temporada_id', 'entity_id', 'folio_embarque', 'manifiesto', 'genera_manifiesto',
        // Datos empresa (snapshot)
        'empresa_razon_social', 'empresa_rfc', 'empresa_direccion',
        'empresa_ciudad', 'empresa_pais', 'empresa_agente_aduana_mx',
        // Factura
        'factura',
        // Consignatario
        'consignatario_id', 'consigne_nombre', 'consigne_rfc',
        'consigne_direccion', 'consigne_ciudad', 'consigne_pais',
        'consigne_agente_aduana_eua', 'consigne_bodega',
        // Base
        'tipo_venta', 'cliente', 'destino', 'destino_consignatario_id', 'destino_embarque_id',
        'fecha_embarque', 'total_pallets', 'total_cajas', 'peso_total_kg', 'peso_bascula_total_kg',
        'codigo_rastreo', 'espacios_caja',
        // Transporte
        'transportista', 'vehiculo', 'chofer', 'rfc_chofer',
        'numero_contenedor', 'marca_caja', 'placa_caja',
        'placa_tracto', 'marca_tracto', 'scac',
        'sello', 'temperatura', 'capacidad_volumen',
        'status', 'observaciones', 'created_by',
    ];

    protected $casts = [
        'total_pallets' => 'integer',
        'total_cajas' => 'integer',
        'peso_total_kg' => 'decimal:2',
        'peso_bascula_total_kg' => 'decimal:2',
        'temperatura' => 'decimal:1',
        'fecha_embarque' => 'date:Y-m-d',
        'genera_manifiesto' => 'boolean',
        'espacios_caja' => 'integer',
        'destino_embarque_id' => 'integer',
    ];

    public function temporada() { return $this->belongsTo(Temporada::class); }
    public function entity() { return $this->belongsTo(Entity::class); }
    public function creador() { return $this->belongsTo(User::class, 'created_by'); }
    public function detalles()
    {
        return $this->hasMany(EmbarqueEmpaqueDetalle::class, 'embarque_id')
            ->orderByRaw('CASE WHEN posicion_carga IS NULL THEN 1 ELSE 0 END, posicion_carga ASC');
    }
    public function consignatario() { return $this->belongsTo(Consignatario::class); }
    public function destinoConsignatario() { return $this->belongsTo(Consignatario::class, 'destino_consignatario_id'); }
    public function destinoEmbarque() { return $this->belongsTo(DestinoEmbarque::class, 'destino_embarque_id'); }

    public function scopeByTemporada($query, $id) { return $query->where('temporada_id', $id); }
    public function scopeByStatus($query, $s) { return $query->where('status', $s); }
}
