<?php

namespace Tests\Feature\SplendidFarms\Administration;

use App\Models\Enterprise;
use App\Models\Holiday;
use App\Models\SfAttendanceRecord;
use App\Models\SfEmployee;
use App\Models\SfPosition;
use App\Models\SfPositionAssignment;
use App\Models\SfPositionGroup;
use App\Services\RH\ConfiguracionJornada;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesSfPersonalFixtures;
use Tests\TestCase;

/** Reporte de checador (formato del Excel) en Asistencia de Splendid Farms. */
class SfReporteChecadorTest extends TestCase
{
    use RefreshDatabase, CreatesSfPersonalFixtures;

    private const URL = '/api/splendidfarms/administration/personal/asistencia/reporte-checador';

    public function test_solo_la_empresa_pedida_con_tipo_departamento_y_puesto(): void
    {
        $this->travelTo('2026-12-04 12:00:00');
        [, $empresa] = $this->createAuthenticatedUserWithEnterprise();
        $otra = Enterprise::create(['name' => 'Otra', 'slug' => 'otra', 'description' => 'x', 'is_active' => true]);

        $empleado = $this->createSfEmployee($empresa->id, [
            'checker_key' => '23', 'department' => 'EMPAQUE', 'position' => 'SELECCIÓN',
            'employee_type' => 'temporary', 'hire_date' => '2025-01-01',
        ]);
        $this->createSfEmployee($otra->id);

        SfAttendanceRecord::create([
            'sf_employee_id' => $empleado->id,
            'date' => '2026-12-01',
            'check_in' => '2026-12-01 06:30:00',
            'check_out' => '2026-12-01 15:45:00',
            'status' => 'present',
        ]);

        $empleados = $this->getJson(self::URL . "?desde=2026-11-30&hasta=2026-12-02&enterprise_id={$empresa->id}")
            ->assertOk()
            ->json('data.empleados');

        $this->assertCount(1, $empleados);
        $this->assertSame('23', $empleados[0]['clave']);
        $this->assertSame('EMPAQUE', $empleados[0]['departamento']);
        $this->assertSame('SELECCIÓN', $empleados[0]['puesto']);
        $this->assertSame('temporary', $empleados[0]['tipo']);
        $this->assertSame(
            ['fecha' => '2026-12-01', 'entrada' => '06:30', 'salida' => '15:45', 'horas' => '9:15', 'extra' => '1:15', 'foto_entrada' => null, 'foto_salida' => null],
            $empleados[0]['dias'][1],
        );
    }

    public function test_festivos_de_la_empresa_o_de_la_que_sigue(): void
    {
        $this->travelTo('2026-12-04 12:00:00');
        [, $empresa] = $this->createAuthenticatedUserWithEnterprise();
        $otra = Enterprise::create(['name' => 'Otra', 'slug' => 'otra', 'description' => 'x', 'is_active' => true]);
        $this->createSfEmployee($empresa->id, ['hire_date' => '2025-01-01']);

        Holiday::create(['date' => '2026-11-30', 'name' => 'Propio', 'enterprise_id' => $empresa->id]);
        Holiday::create(['date' => '2026-12-01', 'name' => 'Ajeno', 'enterprise_id' => $otra->id]);

        $url = self::URL . "?desde=2026-11-30&hasta=2026-12-01&enterprise_id={$empresa->id}";
        $this->assertSame(['FESTIVO', 'NO CHECÓ'], array_column($this->getJson($url)->json('data.empleados.0.dias'), 'entrada'));

        Enterprise::whereKey($empresa->id)->update(['holiday_source_enterprise_id' => $otra->id]);
        $this->assertSame(['NO CHECÓ', 'FESTIVO'], array_column($this->getJson($url)->json('data.empleados.0.dias'), 'entrada'));
    }

    public function test_una_doble_checada_en_el_mismo_minuto_no_cuenta_como_salida(): void
    {
        $this->travelTo('2026-12-04 12:00:00');
        [, $empresa] = $this->createAuthenticatedUserWithEnterprise();
        $empleado = $this->createSfEmployee($empresa->id, ['hire_date' => '2025-01-01']);

        SfAttendanceRecord::create([
            'sf_employee_id' => $empleado->id,
            'date' => '2026-12-01',
            'check_in' => '2026-12-01 06:50:00',
            'check_out' => '2026-12-01 06:50:40',
            'status' => 'present',
        ]);

        $dia = $this->getJson(self::URL . "?desde=2026-12-01&hasta=2026-12-01&enterprise_id={$empresa->id}")
            ->assertOk()
            ->json('data.empleados.0.dias.0');

        $this->assertSame(
            ['fecha' => '2026-12-01', 'entrada' => '06:50', 'salida' => 'NO CHECÓ', 'horas' => '0:00', 'extra' => '0:00', 'foto_entrada' => null, 'foto_salida' => null],
            $dia,
        );
    }

    private function grupo(int $empresaId, string $codigo): SfPositionGroup
    {
        return SfPositionGroup::create([
            'enterprise_id' => $empresaId, 'code' => $codigo, 'salary' => 300, 'is_active' => true,
        ]);
    }

    private function puesto(SfPositionGroup $grupo, string $nombre): SfPosition
    {
        return SfPosition::create([
            'enterprise_id' => $grupo->enterprise_id,
            'code' => "P-{$grupo->enterprise_id}-{$nombre}",
            'name' => $nombre,
            'sf_position_group_id' => $grupo->id,
            'is_active' => true,
        ]);
    }

    private function asignacion(SfEmployee $empleado, SfPosition $puesto, string $fecha): void
    {
        SfPositionAssignment::create([
            'sf_employee_id' => $empleado->id,
            'sf_position_id' => $puesto->id,
            'assignment_date' => $fecha,
        ]);
    }

    /** @param array<int, int> $grupos minutos de comida por id de grupo */
    private function comida(int $empresaId, ?int $general, array $grupos = []): void
    {
        app(ConfiguracionJornada::class)->guardar($empresaId, 'sf', [
            'comida_minutos' => $general,
            'umbral_comida_minutos' => 360,
            'jornada_minutos' => 480,
            'dias_jornada' => [1, 2, 3, 4, 5, 6],
            'grupos' => array_map(
                fn (int $id, int $minutos) => ['id' => $id, 'comida_minutos' => $minutos],
                array_keys($grupos),
                array_values($grupos),
            ),
        ]);
    }

    private function jornadaCompleta(SfEmployee $empleado, string $fecha): void
    {
        SfAttendanceRecord::create([
            'sf_employee_id' => $empleado->id,
            'date' => $fecha,
            'check_in' => "$fecha 07:00:00",
            'check_out' => "$fecha 16:30:00",
            'status' => 'present',
        ]);
    }

    /** Lunes 30 de noviembre a viernes 4, con «hoy» el viernes. */
    private function escenario(): int
    {
        $this->travelTo('2026-12-04 12:00:00');
        [, $empresa] = $this->createAuthenticatedUserWithEnterprise();

        return $empresa->id;
    }

    private function reporte(int $empresaId, string $desde = '2026-11-30', string $hasta = '2026-12-04'): array
    {
        return $this->getJson(self::URL . "?desde=$desde&hasta=$hasta&enterprise_id=$empresaId")
            ->assertOk()
            ->json('data.empleados');
    }

    /** @return array{0: string, 1: string} horas y extra de ese día */
    private function horasYExtra(array $fila, string $fecha): array
    {
        $dia = collect($fila['dias'])->firstWhere('fecha', $fecha);

        return [$dia['horas'], $dia['extra'] ?? null];
    }

    public function test_comida_del_grupo_del_puesto_del_dia(): void
    {
        $empresaId = $this->escenario();
        $grupoC = $this->grupo($empresaId, 'C');
        $this->comida($empresaId, null, [$grupoC->id => 60]);
        $empleado = $this->createSfEmployee($empresaId, ['employee_type' => 'temporary', 'hire_date' => '2025-01-01']);
        $puesto = $this->puesto($grupoC, 'CORTADOR');
        $this->asignacion($empleado, $puesto, '2026-11-30');
        $puesto->delete(); // dado de baja después: el día conserva su grupo
        $this->jornadaCompleta($empleado, '2026-11-30');
        $this->jornadaCompleta($empleado, '2026-12-01'); // sin puesto ese día

        $fila = $this->reporte($empresaId)[0];
        $this->assertSame(['8:30', '0:30'], $this->horasYExtra($fila, '2026-11-30'));
        $this->assertSame(['9:30', '1:30'], $this->horasYExtra($fila, '2026-12-01'));
    }

    public function test_temporal_sin_puesto_usa_la_comida_general(): void
    {
        $empresaId = $this->escenario();
        $grupoC = $this->grupo($empresaId, 'C');
        $this->puesto($grupoC, 'CORTADOR');
        $this->comida($empresaId, 30, [$grupoC->id => 60]);
        // El texto del alta de un temporal no le da puesto.
        $empleado = $this->createSfEmployee($empresaId, [
            'employee_type' => 'temporary', 'position' => 'CORTADOR', 'hire_date' => '2025-01-01',
        ]);
        $this->jornadaCompleta($empleado, '2026-11-30');

        $this->assertSame(['9:00', '1:00'], $this->horasYExtra($this->reporte($empresaId)[0], '2026-11-30'));
    }

    public function test_permanente_usa_el_grupo_de_su_puesto_del_alta(): void
    {
        $empresaId = $this->escenario();
        $grupoC = $this->grupo($empresaId, 'C');
        $grupoD = $this->grupo($empresaId, 'D');
        $this->puesto($grupoC, 'TRACTORISTA');
        $otro = $this->puesto($grupoD, 'REGADOR');
        $this->comida($empresaId, 30, [$grupoC->id => 60, $grupoD->id => 0]);
        $empleado = $this->createSfEmployee($empresaId, [
            'employee_type' => 'permanent', 'position' => '  tractorista ', 'hire_date' => '2025-01-01',
        ]);
        $this->jornadaCompleta($empleado, '2026-11-30');
        $this->jornadaCompleta($empleado, '2026-12-01');
        $this->asignacion($empleado, $otro, '2026-12-01');

        $fila = $this->reporte($empresaId)[0];
        $this->assertSame(['8:30', '0:30'], $this->horasYExtra($fila, '2026-11-30'));
        // El puesto de ese día gana sobre el del alta; la columna sigue siendo la del alta.
        $this->assertSame(['9:30', '1:30'], $this->horasYExtra($fila, '2026-12-01'));
        $this->assertSame('tractorista', trim($fila['puesto']));
    }

    public function test_grupo_sin_comida_no_descuenta(): void
    {
        $empresaId = $this->escenario();
        $grupoC = $this->grupo($empresaId, 'C');
        $this->comida($empresaId, 30, [$grupoC->id => 0]);
        $empleado = $this->createSfEmployee($empresaId, ['employee_type' => 'temporary', 'hire_date' => '2025-01-01']);
        $this->asignacion($empleado, $this->puesto($grupoC, 'CORTADOR'), '2026-11-30');
        $this->jornadaCompleta($empleado, '2026-11-30');

        $this->assertSame(['9:30', '1:30'], $this->horasYExtra($this->reporte($empresaId)[0], '2026-11-30'));
    }

    public function test_domingo_en_sf_todo_es_extra(): void
    {
        $empresaId = $this->escenario();
        $empleado = $this->createSfEmployee($empresaId, ['hire_date' => '2025-01-01']);
        Holiday::create(['date' => '2026-12-01', 'name' => 'Propio', 'enterprise_id' => $empresaId]);
        $this->jornadaCompleta($empleado, '2026-11-29');
        $this->jornadaCompleta($empleado, '2026-12-01');

        $fila = $this->reporte($empresaId, '2026-11-29', '2026-12-01')[0];
        $this->assertSame(['9:30', '9:30'], $this->horasYExtra($fila, '2026-11-29'));
        $this->assertSame(['9:30', '9:30'], $this->horasYExtra($fila, '2026-12-01'));
    }

    public function test_las_consultas_no_crecen_con_los_empleados(): void
    {
        $empresaId = $this->escenario();
        $grupoC = $this->grupo($empresaId, 'C');
        $puesto = $this->puesto($grupoC, 'CORTADOR');
        $this->comida($empresaId, 30, [$grupoC->id => 60]);
        $alta = function () use ($empresaId, $puesto) {
            $empleado = $this->createSfEmployee($empresaId, ['hire_date' => '2025-01-01']);
            $this->asignacion($empleado, $puesto, '2026-11-30');
            $this->jornadaCompleta($empleado, '2026-11-30');
        };
        $consultas = function () use ($empresaId) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->reporte($empresaId);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $alta();
        $conUno = $consultas();
        $alta();
        $alta();

        $this->assertSame($conUno, $consultas());
    }

    public function test_exige_la_empresa(): void
    {
        $this->createAuthenticatedUserWithEnterprise();

        $this->getJson(self::URL . '?desde=2026-11-30&hasta=2026-12-02')
            ->assertStatus(422)
            ->assertJsonValidationErrors('enterprise_id');
    }
}
