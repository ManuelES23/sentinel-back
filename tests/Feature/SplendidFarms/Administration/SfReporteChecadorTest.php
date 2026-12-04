<?php

namespace Tests\Feature\SplendidFarms\Administration;

use App\Models\Enterprise;
use App\Models\SfAttendanceRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
            ['fecha' => '2026-12-01', 'entrada' => '06:30', 'salida' => '15:45', 'horas' => '9:15'],
            $empleados[0]['dias'][1],
        );
    }

    public function test_exige_la_empresa(): void
    {
        $this->createAuthenticatedUserWithEnterprise();

        $this->getJson(self::URL . '?desde=2026-11-30&hasta=2026-12-02')
            ->assertStatus(422)
            ->assertJsonValidationErrors('enterprise_id');
    }
}
