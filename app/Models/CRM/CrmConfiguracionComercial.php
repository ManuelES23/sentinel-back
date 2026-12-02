<?php

namespace App\Models\CRM;

use App\Models\Enterprise;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CrmConfiguracionComercial extends Model
{
    public const MONEDAS = ['MXN', 'USD'];

    protected $table = 'crm_configuraciones_comerciales';

    protected $fillable = ['empresa_id', 'descuento_global_habilitado', 'moneda', 'productos_en_oportunidad', 'cotizacion_por_caja', 'catalogo_por_lineas', 'prospecto_como_empresa', 'clientes_por_vendedor'];

    protected $casts = [
        'descuento_global_habilitado' => 'boolean',
        'productos_en_oportunidad' => 'boolean',
        'cotizacion_por_caja' => 'boolean',
        'catalogo_por_lineas' => 'boolean',
        'prospecto_como_empresa' => 'boolean',
        'clientes_por_vendedor' => 'boolean',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Enterprise::class, 'empresa_id');
    }

    /** Obtiene (o crea con el default) la configuración de una empresa. */
    public static function paraEmpresa(int $empresaId): self
    {
        return self::firstOrCreate(
            ['empresa_id' => $empresaId],
            ['descuento_global_habilitado' => true, 'moneda' => 'MXN', 'productos_en_oportunidad' => false, 'cotizacion_por_caja' => false, 'catalogo_por_lineas' => false, 'prospecto_como_empresa' => false, 'clientes_por_vendedor' => false]
        );
    }

    /** ¿La empresa captura al prospecto como empresa con varios contactos? Apagada por defecto. */
    public static function prospectoComoEmpresa(int $empresaId): bool
    {
        return (bool) self::paraEmpresa($empresaId)->prospecto_como_empresa;
    }

    /** ¿Cada vendedor ve y trabaja solo su cartera de clientes y prospectos? Apagada por defecto. */
    public static function clientesPorVendedor(int $empresaId): bool
    {
        // Se consulta en casi toda lectura del CRM: no crea la fila (sin ella, apagado).
        return (bool) self::where('empresa_id', $empresaId)->value('clientes_por_vendedor');
    }

    /** Moneda de la empresa ('MXN' | 'USD'). */
    public static function monedaDe(int $empresaId): string
    {
        return self::paraEmpresa($empresaId)->moneda;
    }

    /** ¿La empresa captura productos en la oportunidad? */
    public static function productosEnOportunidad(int $empresaId): bool
    {
        return (bool) self::paraEmpresa($empresaId)->productos_en_oportunidad;
    }

    /** ¿La empresa cotiza por caja (producto → variedad → renglones)? Solo lo enciende una migración. */
    public static function cotizacionPorCaja(int $empresaId): bool
    {
        return (bool) self::paraEmpresa($empresaId)->cotizacion_por_caja;
    }

    /** ¿La empresa usa el catálogo por líneas (clave/marca/línea/sublínea)? Gana cotizacion_por_caja. */
    public static function catalogoPorLineas(int $empresaId): bool
    {
        $config = self::paraEmpresa($empresaId);

        return (bool) $config->catalogo_por_lineas && ! $config->cotizacion_por_caja;
    }
}
