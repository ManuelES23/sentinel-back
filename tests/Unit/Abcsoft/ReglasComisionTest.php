<?php

namespace Tests\Unit\Abcsoft;

use App\Services\Abcsoft\ReglasComision;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Cuándo y cuánto (diseño 2026-12-27-canagro-comisiones), con la configuración de verdad. */
class ReglasComisionTest extends TestCase
{
    private function reglas(): ReglasComision
    {
        $config = require __DIR__.'/../../../config/abcsoft.php';

        return new ReglasComision($config['comisiones'][2], $config['grupo'][2]);
    }

    /** @return array{pago: bool, fecha: string, capturado: ?string, importe: float} */
    private function abono(string $fecha, float $importe, bool $pago = true, ?string $capturado = null): array
    {
        return ['pago' => $pago, 'fecha' => $fecha, 'capturado' => $capturado, 'importe' => $importe];
    }

    /** @return array<string, array{int, int, float}> */
    public static function tramos(): array
    {
        return [
            'adelantada' => [-20, 0, 8.0], 'el día que vence' => [0, 0, 8.0], '1 día' => [1, 1, 7.0], '15 días' => [15, 1, 7.0],
            '16 días' => [16, 2, 6.0], '45 días' => [45, 2, 6.0], '46 días' => [46, 3, 3.0], 'dos años' => [730, 3, 3.0],
        ];
    }

    #[DataProvider('tramos')]
    public function test_porcentaje_segun_el_atraso(int $dias, int $tramo, float $pct): void
    {
        $this->assertSame(['tramo' => $tramo, 'pct' => $pct], $this->reglas()->vendedor(5, 7, $dias));
    }

    public function test_grupo_paga_siempre_lo_mismo_y_hay_quien_no_comisiona(): void
    {
        $r = $this->reglas();

        foreach ([34, 81] as $splendid) {
            $this->assertSame([['tramo' => 4, 'pct' => 4.0], ['tramo' => 4, 'pct' => 4.0]], [$r->vendedor(5, $splendid, -3), $r->vendedor(5, $splendid, 200)]);
        }
        $this->assertSame(['tramo' => null, 'pct' => 0.0], $r->vendedor(3, 7, 0));
        $this->assertSame(['tramo' => null, 'pct' => 0.0], $r->vendedor(3, 34, 0));
        $this->assertSame(['tramo' => null, 'pct' => 0.0], $r->vendedor(null, 7, 0));
    }

    public function test_cobranza_solo_credito_y_sin_los_excluidos(): void
    {
        $r = $this->reglas();

        $this->assertSame([1.0, 0.5, 0.0], [$r->cobranza(true, 7, 0), $r->cobranza(true, 7, 1), $r->cobranza(false, 7, 0)]);
        foreach ([2, 4, 34, 81] as $cliente) {
            $this->assertSame(0.0, $r->cobranza(true, $cliente, 0));
        }
    }

    public function test_se_liquida_con_el_abono_que_deja_el_saldo_en_un_peso(): void
    {
        $abonos = [$this->abono('2026-09-10', 400), $this->abono('2026-10-10', 599, true, '2026-11-02'), $this->abono('2026-12-01', 1)];

        $this->assertSame(['estado' => 'liquidada', 'fecha' => '2026-10-10', 'contado' => false, 'cuenta' => '2026-11-02'], $this->reglas()->liquidacion(1000, false, '2026-08-01', $abonos));
        $this->assertSame('pendiente', $this->reglas()->liquidacion(1000.01, false, '2026-08-01', array_slice($abonos, 0, 2))['estado']);
        $this->assertSame('pendiente', $this->reglas()->liquidacion(1000, false, '2026-08-01', [])['estado']);
    }

    public function test_cuenta_cuando_ya_estaba_capturado_todo_lo_que_la_liquida(): void
    {
        // El de agosto se capturó en septiembre, después del que la terminó de pagar.
        $abonos = [$this->abono('2026-08-28', 400, true, '2026-09-02'), $this->abono('2026-08-30', 600, true, '2026-08-30'), $this->abono('2026-10-05', 1, true, '2026-11-05')];
        $this->assertSame(['2026-08-30', '2026-09-02'], [$this->reglas()->liquidacion(1000, false, '2026-08-01', $abonos)['fecha'], $this->reglas()->liquidacion(1000, false, '2026-08-01', $abonos)['cuenta']]);
        // Capturado antes de su fecha: vale la fecha.
        $this->assertSame('2026-09-10', $this->reglas()->liquidacion(1000, false, '2026-08-01', [$this->abono('2026-09-10', 1000, true, '2026-08-20')])['cuenta']);
    }

    public function test_con_puras_notas_nadie_pago_y_con_pago_mas_nota_si(): void
    {
        $nota = $this->abono('2026-10-10', 600, false);

        $this->assertSame('sin_pago', $this->reglas()->liquidacion(600, false, '2026-08-01', [$nota])['estado']);
        $this->assertSame(['estado' => 'liquidada', 'fecha' => '2026-10-10', 'contado' => false, 'cuenta' => '2026-10-10'], $this->reglas()->liquidacion(1000, false, '2026-08-01', [$this->abono('2026-09-01', 400), $nota]));
    }

    public function test_contado_se_gana_al_facturar_aunque_tenga_una_nota(): void
    {
        $r = $this->reglas();
        $contado = ['estado' => 'liquidada', 'fecha' => '2026-08-01', 'contado' => true, 'cuenta' => '2026-08-01'];

        $this->assertSame($contado, $r->liquidacion(1000, true, '2026-08-01', []));
        $this->assertSame($contado, $r->liquidacion(1000, true, '2026-08-01', [$this->abono('2026-08-02', 200, false)]));
        // Con pagos registrados se lleva como las de crédito.
        $this->assertSame(['liquidada', '2026-09-05', false, '2026-09-05'], array_values($r->liquidacion(1000, true, '2026-08-01', [$this->abono('2026-09-05', 1000)])));
        $this->assertSame('pendiente', $r->liquidacion(1000, true, '2026-08-01', [$this->abono('2026-09-05', 500)])['estado']);
    }

    public function test_atraso_en_dias(): void
    {
        $r = $this->reglas();

        $this->assertSame([0, 1, -5, 60], [$r->atraso('2026-03-01', '2026-03-01'), $r->atraso('2026-02-28', '2026-03-01'), $r->atraso('2026-03-06', '2026-03-01'), $r->atraso('2026-03-15', '2026-05-14')]);
    }
}
