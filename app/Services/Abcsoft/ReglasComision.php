<?php

namespace App\Services\Abcsoft;

use Carbon\CarbonImmutable;

/**
 * Cuándo se gana una comisión y cuánto paga (diseño 2026-12-27-canagro-comisiones). Sin datos ni consultas: los porcentajes
 * salen de config/abcsoft.php.
 */
class ReglasComision
{
    /** Tramo de las empresas del grupo: va después de los de atraso. */
    public const GRUPO = 4;

    /** Un saldo de un peso o un dólar, o menos, es redondeo. */
    private const SALDO_MINIMO = 1;

    /**
     * @param  array{tramos: list<array{?int, float|int}>, grupo: float|int, sin_comision: list<int>, cobranza: array{tiempo: float|int, vencida: float|int, excluidos: list<int>}}  $config
     * @param  list<int>  $grupo  clientes que son empresas del grupo
     */
    public function __construct(private readonly array $config, private readonly array $grupo) {}

    /** @return array{tramos: list<array{hasta: ?int, pct: float}>, grupo: float, cobranza: array{tiempo: float, vencida: float}} */
    public function publicas(): array
    {
        return [
            'tramos' => array_map(fn (array $t) => ['hasta' => $t[0], 'pct' => (float) $t[1]], $this->config['tramos']),
            'grupo' => (float) $this->config['grupo'],
            'cobranza' => ['tiempo' => (float) $this->config['cobranza']['tiempo'], 'vencida' => (float) $this->config['cobranza']['vencida']],
        ];
    }

    /**
     * El día en que la factura se terminó de pagar: el primero en que el saldo llega a un peso o menos. Los ajustes de
     * centavos que se capturan meses después no la mueven. Cuenta (se paga la comisión) cuando ABCSoft ya lo sabía: casi siempre
     * se captura días después, a veces con el mes ya terminado, y entonces quedaría fuera de los dos meses. De contado es la que se cobra al facturar (PUE) y no tiene pagos.
     *
     * @param  list<array{pago: bool, fecha: string, capturado?: ?string, importe: float}>  $abonos  del más viejo al más nuevo
     * @return array{estado: 'liquidada'|'pendiente'|'sin_pago', fecha: ?string, contado: bool, cuenta: ?string}
     */
    public function liquidacion(float $total, bool $pue, string $fecha, array $abonos): array
    {
        $pagado = array_sum(array_column(array_filter($abonos, fn (array $a) => $a['pago']), 'importe'));
        if ($pue && $pagado <= self::SALDO_MINIMO) {
            return ['estado' => 'liquidada', 'fecha' => $fecha, 'contado' => true, 'cuenta' => $fecha];
        }

        $saldo = $total;
        $cuenta = '';
        foreach ($abonos as $a) {
            $saldo -= $a['importe'];
            $cuenta = max($cuenta, $a['fecha'], $a['capturado'] ?? '');
            if (round($saldo, 2) <= self::SALDO_MINIMO) {
                // Saldada con puras notas de crédito, o perdonada: nadie la pagó.
                return $pagado > self::SALDO_MINIMO
                    ? ['estado' => 'liquidada', 'fecha' => $a['fecha'], 'contado' => false, 'cuenta' => $cuenta]
                    : ['estado' => 'sin_pago', 'fecha' => null, 'contado' => false, 'cuenta' => null];
            }
        }

        return ['estado' => 'pendiente', 'fecha' => null, 'contado' => false, 'cuenta' => null];
    }

    /** Días entre el vencimiento y el pago: negativo si se adelantó. */
    public function atraso(string $vence, string $pago): int
    {
        return (int) CarbonImmutable::parse($vence, 'UTC')->diffInDays(CarbonImmutable::parse($pago, 'UTC'), false);
    }

    /** ¿A alguien se le paga por esta venta? Sin vendedor no hay a quién. */
    public function comisiona(?int $vendedor): bool
    {
        return $vendedor !== null && ! in_array($vendedor, $this->config['sin_comision'], true);
    }

    /** @return array{tramo: ?int, pct: float} `tramo` null: no comisiona */
    public function vendedor(?int $vendedor, int $cliente, int $dias): array
    {
        if (! $this->comisiona($vendedor)) {
            return ['tramo' => null, 'pct' => 0.0];
        }
        if (in_array($cliente, $this->grupo, true)) {
            return ['tramo' => self::GRUPO, 'pct' => (float) $this->config['grupo']];
        }
        foreach ($this->config['tramos'] as $i => [$hasta, $pct]) {
            if ($hasta === null || $dias <= $hasta) {
                return ['tramo' => $i, 'pct' => (float) $pct];
            }
        }

        return ['tramo' => null, 'pct' => 0.0];
    }

    /** Porcentaje de cobranza: solo crédito (PPD) y sin los clientes excluidos. */
    public function cobranza(bool $ppd, int $cliente, int $dias): float
    {
        $c = $this->config['cobranza'];
        if (! $ppd || in_array($cliente, $c['excluidos'], true)) {
            return 0.0;
        }

        return (float) ($dias <= 0 ? $c['tiempo'] : $c['vencida']);
    }
}
