<?php

namespace Tests\Unit\RH;

use App\Models\WorkSchedule;
use App\Services\RH\JornadaAsistencia;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

/** Horas con comida descontada, jornada del día y horas extra del Reporte de checador. */
class JornadaAsistenciaTest extends TestCase
{
    // Semana del lunes 30 nov al domingo 6 dic de 2026.
    private const LUNES = '2026-11-30';

    private const MARTES = '2026-12-01';

    private const SABADO = '2026-12-05';

    private const DOMINGO = '2026-12-06';

    private function horario(): WorkSchedule
    {
        return new WorkSchedule([
            'monday_start' => '08:00', 'monday_end' => '18:00',
            'saturday_start' => '09:00:00', 'saturday_end' => '13:00:00',
            'sunday_start' => '08:00', 'sunday_end' => '17:00',
        ]);
    }

    private function jornada(?WorkSchedule $horario, string $fecha, ?int $comida = 60): ?int
    {
        return JornadaAsistencia::jornadaDeHorario($horario, Carbon::parse($fecha), $comida, 360);
    }

    public function test_la_comida_solo_se_descuenta_si_el_bruto_pasa_del_umbral(): void
    {
        $this->assertSame(510, JornadaAsistencia::horas(570, 60, 360));
        $this->assertSame(240, JornadaAsistencia::horas(240, 60, 360));
        $this->assertSame(360, JornadaAsistencia::horas(360, 60, 360));
        $this->assertSame(570, JornadaAsistencia::horas(570, null, 360));
    }

    public function test_las_horas_nunca_son_negativas(): void
    {
        $this->assertSame(0, JornadaAsistencia::horas(30, 60, 0));
    }

    public function test_extra_es_lo_que_pasa_de_la_jornada(): void
    {
        $this->assertSame(90, JornadaAsistencia::extra(630, 540));
        $this->assertSame(0, JornadaAsistencia::extra(480, 480));
        $this->assertSame(0, JornadaAsistencia::extra(400, 480));
        $this->assertSame(300, JornadaAsistencia::extra(300, 0));
        $this->assertNull(JornadaAsistencia::extra(300, null));
    }

    public function test_formato_en_horas_y_minutos(): void
    {
        $this->assertSame('1:30', JornadaAsistencia::formato(90));
        $this->assertSame('0:00', JornadaAsistencia::formato(0));
        $this->assertSame('10:05', JornadaAsistencia::formato(605));
        $this->assertSame('', JornadaAsistencia::formato(null));
    }

    public function test_jornada_del_horario_menos_la_comida_si_pasa_del_umbral(): void
    {
        $this->assertSame(540, $this->jornada($this->horario(), self::LUNES));
        $this->assertSame(240, $this->jornada($this->horario(), self::SABADO));
        $this->assertSame(600, $this->jornada($this->horario(), self::LUNES, null));
    }

    public function test_el_domingo_no_hay_jornada_aunque_el_horario_lo_marque(): void
    {
        $this->assertSame(0, $this->jornada($this->horario(), self::DOMINGO));
    }

    public function test_un_dia_sin_inicio_o_sin_fin_no_tiene_jornada(): void
    {
        $this->assertSame(0, $this->jornada($this->horario(), self::MARTES));
        $this->assertSame(0, $this->jornada(new WorkSchedule(['tuesday_start' => '08:00']), self::MARTES));
    }

    public function test_sin_horario_no_se_sabe_la_jornada(): void
    {
        $this->assertNull($this->jornada(null, self::LUNES));
    }

    public function test_sin_horario_el_domingo_la_jornada_es_cero(): void
    {
        $this->assertSame(0, $this->jornada(null, self::DOMINGO));
    }

    public function test_un_turno_que_cruza_la_medianoche_dura_hasta_el_dia_siguiente(): void
    {
        $velador = new WorkSchedule(['monday_start' => '22:00', 'monday_end' => '06:00']);

        $this->assertSame(420, $this->jornada($velador, self::LUNES));
    }

    public function test_jornada_fija_en_los_dias_configurados_y_nunca_en_domingo(): void
    {
        $lunesASabado = [1, 2, 3, 4, 5, 6];

        $this->assertSame(480, JornadaAsistencia::jornadaFija(Carbon::parse(self::LUNES), 480, $lunesASabado));
        $this->assertSame(0, JornadaAsistencia::jornadaFija(Carbon::parse(self::DOMINGO), 480, [1, 7]));
        $this->assertSame(0, JornadaAsistencia::jornadaFija(Carbon::parse(self::SABADO), 480, [1, 2, 3, 4, 5]));
    }
}
