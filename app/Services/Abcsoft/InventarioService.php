<?php

namespace App\Services\Abcsoft;

use Carbon\CarbonImmutable;

/** Lo que hay en bodega de una empresa que usa ABCSoft: productos, cantidades y almacenes. Nunca dinero (diseño 2026-12-29). */
class InventarioService
{
    /** Salidas que son venta: remisión, factura y nota de factura. */
    public const VENTAS = ['RM', 'FE', 'NF'];

    private const ZONA = 'America/Mazatlan';

    /** Saldos más chicos son redondeo. */
    private const MINIMO = 0.001;

    private const MESES = 12;

    /** Movimientos que se mandan de un producto; hay quien pasa de 800. */
    private const ULTIMOS = 50;

    private const ENTRADAS = [
        'EC' => 'Compra', 'DR' => 'Devolución de remisión', 'DV' => 'Devolución de factura', 'EA' => 'Ajuste', 'EJ' => 'Ajuste', 'IF' => 'Ajuste por conteo',
        'ST' => 'Traspaso', 'TR' => 'Traspaso',
    ];

    private const SALIDAS = [
        'RM' => 'Remisión', 'FE' => 'Factura', 'NF' => 'Factura', 'DC' => 'Devolución a proveedor', 'SR' => 'Devolución a proveedor', 'SJ' => 'Ajuste',
        'SF' => 'Ajuste por conteo', 'ST' => 'Traspaso', 'TR' => 'Traspaso',
    ];

    public function __construct(private readonly LectorInventario $lector) {}

    /** @return array{leido_en: string, hoy: string, almacenes: list<array{id: int, nombre: string}>, productos: list<array{id: string, nombre: string, linea: ?string, marca: ?string, unidad: ?string, ultima_venta: ?string, existencias: list<array{int, float}>}>} */
    public function resumen(int $clave): array
    {
        $ahora = CarbonImmutable::now(self::ZONA);
        $productos = $almacenes = [];
        foreach ($this->lector->existencias($clave, $this->fuera($clave)) as $e) {
            $p = &$productos[$e['producto_id']];
            $p ??= ['id' => $e['producto_id'], 'nombre' => $e['producto'], 'linea' => $e['linea'], 'marca' => $e['marca'], 'unidad' => $e['unidad'], 'ultima_venta' => null, 'existencias' => []];
            // La última venta es la del producto, aunque haya salido de un almacén donde ya no queda.
            $p['ultima_venta'] = max($p['ultima_venta'], $e['ultima_venta']);
            if (abs($e['existencia']) > self::MINIMO) {
                $p['existencias'][] = [$e['almacen_id'], $e['existencia']];
                $almacenes[$e['almacen_id']] = ['id' => $e['almacen_id'], 'nombre' => $e['almacen']];
            }
            unset($p);
        }
        ksort($almacenes);

        return [
            'leido_en' => $ahora->toIso8601String(), 'hoy' => $ahora->toDateString(), 'almacenes' => array_values($almacenes),
            'productos' => array_values(array_filter($productos, fn (array $p) => $p['existencias'] !== [])),
        ];
    }

    /**
     * Lo que salió por ventas en cada uno de los últimos 12 meses y sus últimos movimientos, del más nuevo al más viejo, con lo
     * que quedó en su almacén después de cada uno.
     *
     * @return array{meses: list<array{mes: string, salidas: float}>, movimientos: list<array{documento: string, tipo: string, entra: bool, almacen: string, fecha: string, cantidad: float, saldo: float}>, total: int}|null
     */
    public function movimientos(int $clave, string $producto): ?array
    {
        if (in_array(mb_strtoupper(trim($producto)), $this->fuera($clave), true)) {
            return null;
        }
        $todos = $this->lector->movimientos($clave, $producto);
        if ($todos === null) {
            return null;
        }

        $primero = CarbonImmutable::now(self::ZONA)->startOfMonth()->subMonths(self::MESES - 1);
        $meses = [];
        for ($i = 0; $i < self::MESES; $i++) {
            $meses[$primero->addMonths($i)->format('Y-m')] = 0.0;
        }
        $saldos = [];
        $salida = [];
        foreach ($todos as $m) {
            $saldos[$m['almacen']] = round(($saldos[$m['almacen']] ?? 0) + ($m['entra'] ? 1 : -1) * $m['cantidad'], 3) + 0.0;
            $mes = substr($m['fecha'], 0, 7);
            if (! $m['entra'] && in_array($m['tipo'], self::VENTAS, true) && isset($meses[$mes])) {
                $meses[$mes] = round($meses[$mes] + $m['cantidad'], 3);
            }
            $salida[] = [
                'documento' => "{$m['tipo']}-{$m['folio']}",
                'tipo' => $m['entra'] ? (self::ENTRADAS[$m['tipo']] ?? 'Entrada') : (self::SALIDAS[$m['tipo']] ?? 'Salida'),
                'entra' => $m['entra'], 'almacen' => $m['almacen'], 'fecha' => $m['fecha'], 'cantidad' => $m['cantidad'], 'saldo' => $saldos[$m['almacen']],
            ];
        }

        return [
            'meses' => array_map(fn (string $mes, float $salidas) => ['mes' => $mes, 'salidas' => $salidas], array_keys($meses), $meses),
            'movimientos' => array_slice(array_reverse($salida), 0, self::ULTIMOS),
            'total' => count($salida),
        ];
    }

    /** @return list<string> */
    private function fuera(int $clave): array
    {
        return config('abcsoft.fuera_de_inventario')[$clave] ?? [];
    }
}
