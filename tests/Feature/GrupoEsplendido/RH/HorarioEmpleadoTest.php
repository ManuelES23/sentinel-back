<?php

namespace Tests\Feature\GrupoEsplendido\RH;

use App\Models\WorkSchedule;
use App\Services\RH\HorarioEmpleado;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesVacacionesFixtures;
use Tests\TestCase;

/** Horario que le toca a un empleado de RH: el propio o el predeterminado de su empresa. */
class HorarioEmpleadoTest extends TestCase
{
    use RefreshDatabase, CreatesVacacionesFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpVacaciones();
    }

    private function horario(string $nombre): WorkSchedule
    {
        return WorkSchedule::create(['name' => $nombre, 'is_active' => true, 'monday_start' => '08:00', 'monday_end' => '17:00']);
    }

    private function predeterminado($empresa, string $nombre = 'Predeterminado'): WorkSchedule
    {
        $horario = $this->horario($nombre);
        $horario->enterprises()->attach($empresa->id, ['is_default' => true]);

        return $horario;
    }

    public function test_el_horario_propio_gana_al_predeterminado(): void
    {
        $this->predeterminado($this->empresa);
        $propio = $this->horario('Propio');
        $empleado = $this->empleado($this->empresa, ['work_schedule_id' => $propio->id]);

        $this->assertSame($propio->id, app(HorarioEmpleado::class)->de($empleado)?->id);
    }

    public function test_sin_propio_usa_el_predeterminado_de_su_empresa(): void
    {
        $this->horario('No predeterminado')->enterprises()->attach($this->empresa->id, ['is_default' => false]);
        $suyo = $this->predeterminado($this->empresa);
        $this->predeterminado($this->corporativo, 'De otra empresa');

        $this->assertSame($suyo->id, app(HorarioEmpleado::class)->de($this->empleado($this->empresa))?->id);
    }

    public function test_si_su_horario_propio_se_borro_usa_el_predeterminado(): void
    {
        $predeterminado = $this->predeterminado($this->empresa);
        $propio = $this->horario('Borrado');
        $empleado = $this->empleado($this->empresa, ['work_schedule_id' => $propio->id]);
        $propio->delete();

        $this->assertSame($predeterminado->id, app(HorarioEmpleado::class)->de($empleado)?->id);
    }

    public function test_sin_propio_ni_predeterminado_no_tiene_horario(): void
    {
        $this->predeterminado($this->corporativo);

        $this->assertNull(app(HorarioEmpleado::class)->de($this->empleado($this->empresa)));
    }

    public function test_resuelve_varios_empleados_con_dos_consultas(): void
    {
        $deEmpresa = $this->predeterminado($this->empresa);
        $deCorporativo = $this->predeterminado($this->corporativo, 'Corporativo');
        $propio = $this->horario('Propio');
        $conPropio = $this->empleado($this->empresa, ['work_schedule_id' => $propio->id]);
        $sinPropio = $this->empleado($this->empresa);
        $otraEmpresa = $this->empleado($this->corporativo);
        $empleados = collect([$conPropio, $sinPropio, $otraEmpresa]);

        DB::enableQueryLog();
        $horarios = app(HorarioEmpleado::class)->paraVarios($empleados);

        $this->assertCount(2, DB::getQueryLog());
        $this->assertSame(
            [$conPropio->id => $propio->id, $sinPropio->id => $deEmpresa->id, $otraEmpresa->id => $deCorporativo->id],
            array_map(fn (?WorkSchedule $h) => $h?->id, $horarios),
        );
    }
}
