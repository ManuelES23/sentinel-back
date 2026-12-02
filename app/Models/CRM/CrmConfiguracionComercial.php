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

    /**
     * Una fila recién creada no trae la columna (ver paraEmpresa): se lee
     * apagada, igual que el default de la BD.
     */
    public function getClientesPorVendedorAttribute(mixed $valor): bool
    {
        return (bool) $valor;
    }

    /**
     * Obtiene (o crea con el default) la configuración de una empresa.
     * `clientes_por_vendedor` se deja al default de la BD: nombrarla aquí
     * rompería el alta de la fila antes de correr su migración.
     */
    public static function paraEmpresa(int $empresaId): self
    {
        return self::firstOrCreate(
            ['empresa_id' => $empresaId],
            ['descuento_global_habilitado' => true, 'moneda' => 'MXN', 'productos_en_oportunidad' => false, 'cotizacion_por_caja' => false, 'catalogo_por_lineas' => false, 'prospecto_como_empresa' => false]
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
        // Fila completa y no value(): así la consulta no nombra la columna y, entre
        // el `git pull` y la migración, responde false en vez de fallar.
        return (bool) self::where('empresa_id', $empresaId)->first()?->clientes_por_vendedor;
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
