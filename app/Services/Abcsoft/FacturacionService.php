<?php

namespace App\Services\Abcsoft;

use Carbon\CarbonImmutable;

/**
 * Venta de una empresa que factura en ABCSoft: 24 meses de facturas y notas con sus renglones, una sola vez. El front los
 * filtra, compara y suma (unos 2,700 documentos).
 */
class FacturacionService
{
    private const ZONA = 'America/Mazatlan';

    /** Los 12 meses que se ven y los 12 con que se comparan. */
    private const MESES = 24;

    public function __construct(private readonly LectorFacturacion $lector) {}

    /** @return array{leido_en: string, hoy: string, desde: string, clientes: list<array<string, mixed>>, vendedores: list<array<string, mixed>>, productos: list<array<string, mixed>>, documentos: list<array<string, mixed>>} */
    public function resumen(int $clave): array
    {
        $ahora = CarbonImmutable::now(self::ZONA);
        $desde = $ahora->startOfMonth()->subMonths(self::MESES - 1)->toDateString();
        ['documentos' => $documentos, 'renglones' => $renglones] = $this->lector->documentos($clave, $desde, $ahora->toDateString());

        $productos = [];
        $porDocumento = [];
        foreach ($renglones as $r) {
            $productos[$r['producto_id']] ??= ['id' => $r['producto_id'], 'nombre' => $r['producto'], 'linea' => $r['linea'], 'unidad' => $r['unidad']];
            $porDocumento["{$r['tipo']}-{$r['folio']}"][] = $r;
        }

        $grupo = config('abcsoft.grupo')[$clave] ?? [];
        $clientes = [];
        $vendedores = [];
        $salida = [];
        foreach ($documentos as $d) {
            $clientes[$d['cliente_id']] ??= ['id' => $d['cliente_id'], 'nombre' => $d['cliente'], 'grupo' => in_array($d['cliente_id'], $grupo, true)];
            if ($d['vendedor'] !== null) {
                $vendedores[$d['vendedor_id']] ??= ['id' => $d['vendedor_id'], 'nombre' => $d['vendedor']];
            }
            $salida[] = [
                'tipo' => $d['tipo'], 'folio' => $d['folio'], 'clase' => $d['clase'], 'cliente_id' => $d['cliente_id'], 'vendedor_id' => $d['vendedor_id'], 'moneda' => $d['moneda'],
                'fecha' => $d['fecha'], 'vence' => $d['vence'], 'plazo' => $d['plazo'], 'contado' => $d['contado'], 'de' => $d['de'],
                'renglones' => $this->renglones($porDocumento["{$d['tipo']}-{$d['folio']}"] ?? [], $d['total'], $d['clase'] === 'nota' ? -1 : 1),
            ];
        }

        return [
            'leido_en' => $ahora->toIso8601String(), 'hoy' => $ahora->toDateString(), 'desde' => $desde,
            'clientes' => array_values($clientes), 'vendedores' => array_values($vendedores), 'productos' => array_values($productos), 'documentos' => $salida,
        ];
    }

    /**
     * Compactos: [producto, venta, costo, cantidad, es servicio]. La venta de un documento es la suma de sus renglones; si no
     * traen todo su importe (una bonificación no trae productos), lo que falta va en un renglón sin producto.
     *
     * @param  list<array<string, mixed>>  $renglones
     * @return list<array{?string, float, ?float, float, int}>
     */
    private function renglones(array $renglones, float $total, int $signo): array
    {
        $salida = array_map(fn (array $r) => [
            $r['producto_id'], $signo * $r['venta'], $r['costo'] === null ? null : $signo * $r['costo'], $signo * $r['cantidad'], (int) $r['servicio'],
        ], $renglones);
        $falta = round($total - array_sum(array_column($renglones, 'venta')), 2);
        // Hasta un peso es redondeo.
        if (abs($falta) > 1) {
            $salida[] = [null, $signo * $falta, null, 0.0, 0];
        }

        return $salida;
    }
}
