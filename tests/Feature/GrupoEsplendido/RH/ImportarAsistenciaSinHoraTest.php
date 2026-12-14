<?php

namespace Tests\Feature\GrupoEsplendido\RH;

use App\Models\AttendanceRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Concerns\CreatesRhFixtures;
use Tests\TestCase;

/** Importar el Excel del checador en RH: una fila sin hora no deja un renglón en blanco. */
class ImportarAsistenciaSinHoraTest extends TestCase
{
    use RefreshDatabase, CreatesRhFixtures;

    private const URL = '/api/grupoesplendido/rh/asistencia/importar-excel';

    /** @param array<int, array{0: string, 1: string, 2: string}> $marcaciones [ID, Date, Time] */
    private function archivo(array $marcaciones): UploadedFile
    {
        $libro = new Spreadsheet();
        $hoja = $libro->getActiveSheet();
        $filas = [['ID', 'Date', 'Time', 'Device Name']];
        foreach ($marcaciones as [$id, $fecha, $hora]) {
            $filas[] = [$id, $fecha, $hora, 'Oficina'];
        }
        foreach ($filas as $i => $fila) {
            foreach ($fila as $j => $valor) {
                $hoja->setCellValueExplicit([$j + 1, $i + 1], $valor, DataType::TYPE_STRING);
            }
        }
        $ruta = tempnam(sys_get_temp_dir(), 'rhxl') . '.xlsx';
        (new Xlsx($libro))->save($ruta);

        return new UploadedFile($ruta, 'Transaction.xlsx', null, null, true);
    }

    public function test_no_guarda_filas_sin_hora_ni_borra_la_salida_ya_guardada(): void
    {
        [, $empresa] = $this->createAuthenticatedRhUser();
        $empleado = $this->createEmployee($empresa->id, ['checker_key' => '77']);

        $this->post(self::URL, [
            'file' => $this->archivo([['77', '2026-11-02', '07:00'], ['77', '2026-11-02', '16:00'], ['77', '2026-11-03', '--']]),
            'enterprise_id' => $empresa->id,
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.created', 1)
            ->assertJsonPath('data.without_time', 1);

        $this->post(self::URL, [
            'file' => $this->archivo([['77', '2026-11-02', '07:00']]),
            'enterprise_id' => $empresa->id,
        ], ['Accept' => 'application/json'])->assertOk();

        $registro = AttendanceRecord::where('employee_id', $empleado->id)->sole();
        $this->assertSame('2026-11-02', $registro->date->toDateString());
        $this->assertSame('16:00', $registro->check_out->format('H:i'));
    }
}
