<?php

namespace Tests\Feature\SplendidFarms\Administration;

use App\Models\Enterprise;
use App\Models\SfAttendanceRecord;
use App\Models\SfEmployee;
use App\Models\SfPosition;
use App\Models\SfPositionAssignment;
use App\Models\SfPositionGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesSfPersonalFixtures;
use Tests\TestCase;

/** Asistencia SF no lee ni escribe en una empresa a la que el usuario no tiene acceso. */
class SfAsistenciaAccesoEmpresaTest extends TestCase
{
    use CreatesSfPersonalFixtures;
    use RefreshDatabase;

    private const URL = '/api/splendidfarms/administration/personal/asistencia';

    private Enterprise $propia;

    private Enterprise $ajena;

    private SfEmployee $deLaAjena;

    protected function setUp(): void
    {
        parent::setUp();
        [, $this->propia] = $this->createAuthenticatedUserWithEnterprise();
        $this->ajena = Enterprise::create([
            'name' => 'Ajena', 'slug' => 'ajena-' . Str::random(8), 'description' => 'x', 'is_active' => true,
        ]);
        $this->deLaAjena = $this->createSfEmployee($this->ajena->id, [
            'employee_type' => SfEmployee::TYPE_TEMPORARY, 'checker_key' => '77',
        ]);
    }

    private function registro(SfEmployee $empleado, string $fecha): SfAttendanceRecord
    {
        return SfAttendanceRecord::create([
            'sf_employee_id' => $empleado->id, 'date' => $fecha,
            'check_in' => "$fecha 07:00:00", 'status' => 'present',
        ]);
    }

    private function asignacion(SfEmployee $empleado, string $fecha): SfPositionAssignment
    {
        $grupo = SfPositionGroup::firstOrCreate(
            ['enterprise_id' => $empleado->enterprise_id, 'code' => 'A'],
            ['name' => 'GRUPO A', 'salary' => 300, 'is_active' => true],
        );
        $puesto = SfPosition::create([
            'enterprise_id' => $empleado->enterprise_id, 'code' => 'P-' . Str::random(6),
            'name' => 'PEON ' . Str::random(4), 'sf_position_group_id' => $grupo->id, 'is_active' => true,
        ]);

        return SfPositionAssignment::create([
            'sf_employee_id' => $empleado->id, 'sf_position_id' => $puesto->id,
            'assignment_date' => $fecha, 'assigned_at' => now(),
        ]);
    }

    public function test_no_lista_ni_resume_otra_empresa(): void
    {
        $this->registro($this->deLaAjena, '2026-12-01');
        $rango = 'start_date=2026-12-01&end_date=2026-12-02';

        foreach ([
            '?' . $rango,
            '/nomina-resumen?' . $rango,
            '/puestos-del-dia?date=2026-12-01',
        ] as $ruta) {
            $this->getJson(self::URL . $ruta . '&enterprise_id=' . $this->ajena->id)->assertForbidden();
            $this->getJson(self::URL . $ruta . '&enterprise_id=' . $this->propia->id)->assertOk();
        }
    }

    public function test_sin_empresa_la_lista_solo_trae_las_suyas(): void
    {
        $this->registro($this->deLaAjena, '2026-12-01');
        $empleado = $this->createSfEmployee($this->propia->id);
        $propio = $this->registro($empleado, '2026-12-01');
        $deBaja = $this->createSfEmployee($this->propia->id);
        $delDadoDeBaja = $this->registro($deBaja, '2026-12-01');
        $deBaja->delete();

        $ids = $this->getJson(self::URL)->assertOk()->json('data.data.*.id');

        $this->assertEqualsCanonicalizing([$propio->id, $delDadoDeBaja->id], $ids);
        $this->getJson(self::URL . '?enterprise_id[]=' . $this->ajena->id)->assertStatus(422);
    }

    public function test_no_asigna_ni_quita_puestos_en_otra_empresa(): void
    {
        $asignacion = $this->asignacion($this->deLaAjena, '2026-12-01');

        $this->postJson(self::URL . '/puestos-del-dia/asignar', [
            'enterprise_id' => $this->ajena->id, 'date' => '2026-12-01',
            'employee_ids' => [$this->deLaAjena->id], 'sf_position_id' => null,
        ])->assertForbidden();

        $this->assertNotNull($asignacion->fresh());
    }

    public function test_no_copia_puestos_en_otra_empresa(): void
    {
        $this->asignacion($this->deLaAjena, '2026-12-01');

        $this->postJson(self::URL . '/puestos-del-dia/copiar-anterior', [
            'enterprise_id' => $this->ajena->id, 'date' => '2026-12-02',
        ])->assertForbidden();

        $this->assertSame(1, SfPositionAssignment::count());
    }

    public function test_no_importa_excel_en_otra_empresa(): void
    {
        $csv = UploadedFile::fake()->createWithContent('t.csv', "ID,Date,Time\n77,2026-12-01,06:00\n77,2026-12-01,15:00\n");

        $this->post(self::URL . '/importar-excel', ['file' => $csv, 'enterprise_id' => $this->ajena->id], [
            'Accept' => 'application/json',
        ])->assertForbidden();

        $this->assertSame(0, SfAttendanceRecord::count());
    }
}
