<?php

namespace App\Services\Abcsoft;

use Carbon\CarbonImmutable;

/**
 * Comisiones de los últimos 12 meses: cada factura paga una sola vez, cuando se captura el pago que la liquida, sobre su utilidad sin
 * impuestos y sin lo devuelto. El front las filtra y suma; aquí se decide cuánto paga cada una, ya redondeado a centavos.
 */
class ComisionesService
{
    private const ZONA = 'America/Mazatlan';

    private const MESES = 12;

    public function __construct(private readonly LectorComisiones $lector) {}

    /** @return array{leido_en: string, hoy: string, desde: string, reglas: array<string, mixed>, clientes: list<array<string, mixed>>, vendedores: list<array<string, mixed>>, productos: list<array<string, mixed>>, movimientos: list<array<string, mixed>>, pendientes: list<array<string, mixed>>} */
    public function resumen(int $clave): array
    {
        $ahora = CarbonImmutable::now(self::ZONA);
        $hoy = $ahora->toDateString();
        $desde = $ahora->startOfMonth()->subMonths(self::MESES - 1)->toDateString();
        $reglas = new ReglasComision(config('abcsoft.comisiones')[$clave], config('abcsoft.grupo')[$clave] ?? []);

        // Lo que se ve: lo liquidado en la ventana, lo devuelto en ella (aunque se haya liquidado antes) y lo que falta.
        $facturas = [];
        foreach ($this->lector->facturas($clave, $hoy) as $f) {
            $f['liquidacion'] = $reglas->liquidacion($f['total'], $f['forma'] === 'PUE', $f['fecha'], $f['abonos']);
            $devuelta = array_filter($f['notas'], fn (array $n) => $n['fecha'] >= $desde) !== [];
            if (match ($f['liquidacion']['estado']) {
                'liquidada' => $f['liquidacion']['cuenta'] >= $desde || $devuelta,
                'pendiente' => $reglas->comisiona($f['vendedor_id']),
                default => false,
            }) {
                $facturas[] = $f;
            }
        }
        $renglones = $this->lector->renglones($clave, array_column($facturas, 'folio'));

        $clientes = $vendedores = $productos = $movimientos = $pendientes = [];
        foreach ($facturas as $f) {
            $suyos = $renglones[$f['folio']] ?? [];
            $propios = $f['liquidacion']['estado'] === 'pendiente'
                ? $this->pendiente($reglas, $f, $suyos, $hoy)
                : $this->movimientos($reglas, $f, $suyos, $desde);
            if ($propios === []) {
                continue;
            }
            if ($f['liquidacion']['estado'] === 'pendiente') {
                array_push($pendientes, ...$propios);
            } else {
                array_push($movimientos, ...$propios);
                foreach ($suyos as $r) {
                    $productos[$r['producto_id']] ??= ['id' => $r['producto_id'], 'nombre' => $r['producto'], 'linea' => $r['linea'], 'unidad' => $r['unidad']];
                }
            }
            $clientes[$f['cliente_id']] ??= ['id' => $f['cliente_id'], 'nombre' => $f['cliente']];
            if ($f['vendedor'] !== null && $f['vendedor_id'] !== null) {
                $vendedores[$f['vendedor_id']] ??= ['id' => $f['vendedor_id'], 'nombre' => $f['vendedor'], 'comisiona' => $reglas->comisiona($f['vendedor_id'])];
            }
        }

        return [
            'leido_en' => $ahora->toIso8601String(), 'hoy' => $hoy, 'desde' => $desde, 'reglas' => $reglas->publicas(),
            'clientes' => array_values($clientes), 'vendedores' => array_values($vendedores), 'productos' => array_values($productos),
            'movimientos' => $movimientos, 'pendientes' => $pendientes,
        ];
    }

    /**
     * La comisión de una factura liquidada y, aparte, un descuento por cada nota que llegó después.
     *
     * @param  array<string, mixed>  $f
     * @param  array<int, array<string, mixed>>  $renglones
     * @return list<array<string, mixed>>
     */
    private function movimientos(ReglasComision $reglas, array $f, array $renglones, string $desde): array
    {
        ['fecha' => $pago, 'contado' => $contado, 'cuenta' => $cuenta] = $f['liquidacion'];
        $dias = $contado ? 0 : $reglas->atraso($f['vence'], $pago);
        $vendedor = $reglas->vendedor($f['vendedor_id'], $f['cliente_id'], $dias);
        $cobranza = $reglas->cobranza($f['forma'] === 'PPD', $f['cliente_id'], $dias);
        $movimiento = fn (?string $nota, string $cuando, string $cuenta, array $neto) => [
            'folio' => $f['folio'], 'nota' => $nota, 'cliente_id' => $f['cliente_id'], 'vendedor_id' => $f['vendedor_id'], 'moneda' => $f['moneda'],
            'fecha' => $f['fecha'], 'vence' => $f['vence'], 'pago' => $cuando, 'cuenta' => $cuenta, 'dias' => $dias, 'contado' => $contado,
            'tramo' => $vendedor['tramo'], 'pct' => $vendedor['pct'], 'utilidad' => $neto['utilidad'], 'comision' => $this->parte($neto['utilidad'], $vendedor['pct']),
            'cobranza_pct' => $cobranza, 'cobranza' => $this->parte($neto['utilidad'], $cobranza), 'sin_costo' => $neto['sin_costo'], 'renglones' => $neto['renglones'],
        ];

        $antes = array_filter($f['notas'], fn (array $n) => $n['fecha'] <= $cuenta);
        $neto = $this->neto($renglones, $antes);
        $salida = $cuenta >= $desde && $neto['venta'] > 1 ? [$movimiento(null, $pago, $cuenta, $neto)] : [];

        foreach ($f['notas'] as $n) {
            if ($n['fecha'] <= $cuenta || $n['fecha'] < $desde) {
                continue;
            }
            $quita = $this->devuelto($renglones, $n);
            if ($quita['utilidad'] !== 0.0) {
                $salida[] = $movimiento($n['nota'], $n['fecha'], $n['fecha'], $quita);
            }
        }

        return $salida;
    }

    /**
     * Lo que pagaría una factura sin liquidar si se terminara de pagar hoy.
     *
     * @param  array<string, mixed>  $f
     * @param  array<int, array<string, mixed>>  $renglones
     * @return list<array<string, mixed>>
     */
    private function pendiente(ReglasComision $reglas, array $f, array $renglones, string $hoy): array
    {
        $neto = $this->neto($renglones, $f['notas']);
        if ($neto['venta'] <= 1) {
            return [];
        }
        $dias = $reglas->atraso($f['vence'], $hoy);
        ['tramo' => $tramo, 'pct' => $pct] = $reglas->vendedor($f['vendedor_id'], $f['cliente_id'], $dias);

        return [[
            'folio' => $f['folio'], 'cliente_id' => $f['cliente_id'], 'vendedor_id' => $f['vendedor_id'], 'vence' => $f['vence'], 'dias' => $dias,
            'tramo' => $tramo, 'pct' => $pct, 'utilidad' => $neto['utilidad'], 'comision' => $this->parte($neto['utilidad'], $pct), 'sin_costo' => $neto['sin_costo'],
        ]];
    }

    /**
     * Renglones menos sus notas.
     *
     * @param  array<int, array<string, mixed>>  $renglones
     * @param  array<array<string, mixed>>  $notas
     * @return array{venta: float, utilidad: float, sin_costo: float, renglones: list<array{?string, float, float, ?float}>}
     */
    private function neto(array $renglones, array $notas): array
    {
        $partes = array_map(fn (array $r) => [$r['producto_id'], $r['cantidad'], $r['venta'], $r['costo'], $r['servicio']], $renglones);
        $sueltos = [];
        foreach ($notas as $n) {
            foreach ($this->partesDe($renglones, $n) as [$i, $p]) {
                if ($i === null) {
                    $sueltos[] = $p;

                    continue;
                }
                $partes[$i][1] += $p[1];
                $partes[$i][2] += $p[2];
                $partes[$i][3] = $partes[$i][3] === null ? null : $partes[$i][3] + $p[3];
            }
        }

        return $this->cerrar([...array_values($partes), ...$sueltos]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $renglones
     * @param  array<string, mixed>  $nota
     * @return array{venta: float, utilidad: float, sin_costo: float, renglones: list<array{?string, float, float, ?float}>}
     */
    private function devuelto(array $renglones, array $nota): array
    {
        return $this->cerrar(array_column($this->partesDe($renglones, $nota), 1));
    }

    /**
     * Lo que una nota le quita a cada renglón de la factura, en negativo. El costo es la parte proporcional del de la factura:
     * el de la nota es el del día en que se devolvió y dejaría utilidad donde ya no hay venta. Lo que la nota no reparte (una
     * bonificación no trae productos) baja la utilidad en la parte que toca a lo que ya tiene costo.
     *
     * @param  array<int, array<string, mixed>>  $renglones
     * @param  array<string, mixed>  $nota
     * @return list<array{?int, array{?string, float, float, ?float, bool}}> índice del renglón de la factura (null: de ninguno) y lo que quita
     */
    private function partesDe(array $renglones, array $nota): array
    {
        $partes = [];
        $repartido = 0.0;
        foreach ($nota['renglones'] as $i => $q) {
            $r = $renglones[$i] ?? null;
            if ($r === null || $r['venta'] <= 0) {
                continue;
            }
            $repartido += $q['venta'];
            $partes[] = [$i, [$r['producto_id'], -$q['cantidad'], -$q['venta'], $r['costo'] === null ? null : -$r['costo'] * $q['venta'] / $r['venta'], $r['servicio']]];
        }

        $suelto = $nota['total'] - $repartido;
        $venta = array_sum(array_column($renglones, 'venta'));
        // Hasta un peso es redondeo.
        if (abs($suelto) > 1 && $venta > 0) {
            $conCosto = array_sum(array_column(array_filter($renglones, fn (array $r) => $r['costo'] !== null), 'venta'));
            $partes[] = [null, [null, 0.0, -$suelto * $conCosto / $venta, 0.0, false]];
            // El resto baja la venta, pero todavía no hay utilidad de donde quitarlo.
            $partes[] = [null, [null, 0.0, -$suelto * (1 - $conCosto / $venta), null, true]];
        }

        return $partes;
    }

    /**
     * @param  list<array{?string, float, float, ?float, bool}>  $partes
     * @return array{venta: float, utilidad: float, sin_costo: float, renglones: list<array{?string, float, float, ?float}>}
     */
    private function cerrar(array $partes): array
    {
        $venta = $utilidad = $sinCosto = 0.0;
        $renglones = [];
        foreach ($partes as [$producto, $cantidad, $v, $costo, $servicio]) {
            [$v, $costo] = [round($v, 2), $costo === null ? null : round($costo, 2)];
            if ($v === 0.0 && (float) $costo === 0.0) {
                continue;
            }
            $venta += $v;
            if ($costo !== null) {
                $utilidad += $v - $costo;
            } elseif (! $servicio) {
                $sinCosto += $v;
            }
            $renglones[] = [$producto, round($cantidad, 3), $v, $costo];
        }

        // `+ 0.0` quita el −0 que deja restar.
        return ['venta' => round($venta, 2), 'utilidad' => round($utilidad, 2) + 0.0, 'sin_costo' => max(0.0, round($sinCosto, 2)), 'renglones' => $renglones];
    }

    private function parte(float $utilidad, float $pct): float
    {
        return round($utilidad * $pct / 100, 2) + 0.0;
    }
}
