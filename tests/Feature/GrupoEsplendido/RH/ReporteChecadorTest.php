<?php

namespace Tests\Feature\GrupoEsplendido\RH;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\EmployeeIncident;
use App\Models\Enterprise;
use App\Models\Holiday;
use App\Models\IncidentType;
use App\Models\WorkSchedule;
use App\Services\RH\ConfiguracionJornada;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesRhFixtures;
use Tests\TestCase;

/** Reporte de checador (formato del Excel) en RH Grupo Espléndido. */
class ReporteChecadorTest extends TestCase
{
    use RefreshDatabase, CreatesRhFixtures;

    private const URL = '/api/grupoesplendido/rh/asistencia/reporte-checador';

    // Lunes a domingo; «hoy» es viernes 4.
    private const RANGO = '?desde=2026-11-30&hasta=2026-12-06';

    private int $empresaId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-04 12:00:00');
        [, $empresa] = $this->createAuthenticatedRhUser();
        $this->empresaId = $empresa->id;
    }

    private function empleado(array $overrides = []): Employee
    {
        return $this->createEmployee($this->empresaId, array_merge(['hire_date' => '2025-01-01'], $overrides));
    }

    private function registro(Employee $empleado, string $fecha, ?string $entrada, ?string $salida, string $status = 'present'): void
    {
        AttendanceRecord::create([
            'employee_id' => $empleado->id,
            'date' => $fecha,
            'check_in' => $entrada ? "$fecha $entrada" : null,
            'check_out' => $salida ? (strlen($salida) > 5 ? $salida : "$fecha $salida") : null,
            'status' => $status,
        ]);
    }

    private function incidencia(Employee $empleado, string $categoria, string $desde, string $hasta, string $status = 'approved', ?string $nombre = null): void
    {
        $tipo = IncidentType::create([
            'enterprise_id' => $this->empresaId,
            'name' => $nombre ?? "Tipo $categoria",
            'code' => substr(md5($categoria . $status . $desde . $nombre), 0, 10),
            'category' => $categoria,
            'affects_attendance' => true,
        ]);

        EmployeeIncident::create([
            'employee_id' => $empleado->id,
            'enterprise_id' => $this->empresaId,
            'incident_type_id' => $tipo->id,
            'start_date' => $desde,
            'end_date' => $hasta,
            'days' => 1,
            'status' => $status,
            'reason' => 'Prueba',
        ]);
    }

    /** @return array<string, array<string, string>> celdas por fecha */
    private function celdas(Employee $empleado, string $rango = self::RANGO): array
    {
        $data = $this->getJson(self::URL . $rango)->assertOk()->json('data');
        $fila = collect($data['empleados'])->firstWhere('id', $empleado->id);
        $this->assertNotNull($fila, 'El empleado no salió en el reporte');

        return collect($fila['dias'])->keyBy('fecha')->all();
    }

    private function assertCelda(array $celdas, string $fecha, array $esperado): void
    {
        $celda = $celdas[$fecha];
        $this->assertSame($esperado, [$celda['entrada'], $celda['salida'], $celda['horas']], "Fecha $fecha");
    }

    public function test_arma_las_celdas_como_el_excel(): void
    {
        $empleado = $this->empleado();
        $this->registro($empleado, '2026-11-30', '08:00', '17:00');
        $this->registro($empleado, '2026-12-01', null, '17:00');
        $this->registro($empleado, '2026-12-03', '22:00', '2026-12-04 06:00');
        $this->registro($empleado, '2026-12-04', '08:00', null);

        $data = $this->getJson(self::URL . self::RANGO)->assertOk()->json('data');
        $this->assertSame('2026-11-30', $data['dias'][0]);
        $this->assertCount(7, $data['dias']);

        $celdas = $this->celdas($empleado);
        $this->assertCelda($celdas, '2026-11-30', ['08:00', '17:00', '9:00']);
        $this->assertCelda($celdas, '2026-12-01', ['NO CHECÓ', '17:00', '0:00']);
        $this->assertCelda($celdas, '2026-12-02', ['NO CHECÓ', 'NO CHECÓ', '0:00']);
        $this->assertCelda($celdas, '2026-12-03', ['22:00', '06:00', '8:00']);
        $this->assertCelda($celdas, '2026-12-04', ['08:00', '', '']);
        $this->assertCelda($celdas, '2026-12-05', ['', '', '']);
    }

    public function test_motivos_en_lugar_de_no_checo(): void
    {
        $empleado = $this->empleado();
        $this->registro($empleado, '2026-11-30', null, null, 'vacation');
        $this->incidencia($empleado, 'illness', '2026-12-01', '2026-12-01');
        $this->incidencia($empleado, 'permission', '2026-12-02', '2026-12-02', 'pending');
        $this->incidencia($empleado, 'other', '2026-12-03', '2026-12-04', 'approved', 'Vacaciones adelantadas');

        $celdas = $this->celdas($empleado);
        $this->assertCelda($celdas, '2026-11-30', ['VACACIONES', 'VACACIONES', '0:00']);
        $this->assertCelda($celdas, '2026-12-01', ['INCAPACIDAD', 'INCAPACIDAD', '0:00']);
        $this->assertCelda($celdas, '2026-12-02', ['NO CHECÓ', 'NO CHECÓ', '0:00']);
        $this->assertCelda($celdas, '2026-12-03', ['VACACIONES', 'VACACIONES', '0:00']);
        // Hoy sin checadas pero con motivo: se muestra.
        $this->assertCelda($celdas, '2026-12-04', ['VACACIONES', 'VACACIONES', '0:00']);
    }

    public function test_antes_del_ingreso_y_despues_de_la_baja_en_blanco(): void
    {
        $empleado = $this->empleado([
            'hire_date' => '2026-12-01',
            'termination_date' => '2026-12-02',
            'status' => Employee::STATUS_TERMINATED,
        ]);
        // Dado de baja: solo sale porque tiene una checada en el rango.
        $this->registro($empleado, '2026-12-02', '08:00', '17:00');

        $celdas = $this->celdas($empleado);
        $this->assertCelda($celdas, '2026-11-30', ['', '', '']);
        $this->assertCelda($celdas, '2026-12-01', ['NO CHECÓ', 'NO CHECÓ', '0:00']);
        $this->assertCelda($celdas, '2026-12-03', ['', '', '']);
    }

    public function test_quien_sale_y_con_que_datos(): void
    {
        $activo = $this->empleado(['first_name' => 'Álvaro', 'last_name' => 'Zeta', 'checker_key' => '157']);
        $baja = $this->empleado(['status' => Employee::STATUS_TERMINATED]);
        $bajaConChecada = $this->empleado(['status' => Employee::STATUS_TERMINATED, 'first_name' => 'Beto']);
        $eliminado = $this->empleado(['first_name' => 'Carla']);
        $this->registro($bajaConChecada, '2026-12-01', '08:00', null);
        $this->registro($eliminado, '2026-12-01', '08:00', null);
        $eliminado->delete();

        $empleados = $this->getJson(self::URL . self::RANGO)->assertOk()->json('data.empleados');
        $ids = array_column($empleados, 'id');

        $this->assertNotContains($baja->id, $ids);
        // Orden por nombre sin acentos: Álvaro va con la A.
        $this->assertSame([$activo->id, $bajaConChecada->id, $eliminado->id], $ids);
        $this->assertSame('157', $empleados[0]['clave']);
        $this->assertSame('N/A', $empleados[1]['clave']);
        $this->assertNotSame('', $empleados[0]['empresa']);
    }

    public function test_las_horas_cuadran_con_lo_que_se_ve_aunque_haya_segundos(): void
    {
        $empleado = $this->empleado();
        $this->registro($empleado, '2026-12-01', '08:00:40', '2026-12-01 17:00:10');

        $this->assertCelda($this->celdas($empleado), '2026-12-01', ['08:00', '17:00', '9:00']);
    }

    public function test_un_recontratado_con_fecha_de_baja_vieja_no_queda_en_blanco(): void
    {
        $empleado = $this->empleado(['termination_date' => '2026-01-15', 'status' => Employee::STATUS_ACTIVE]);

        $this->assertCelda($this->celdas($empleado), '2026-12-01', ['NO CHECÓ', 'NO CHECÓ', '0:00']);
    }

    private function festivo(string $fecha, ?int $empresaId): void
    {
        Holiday::create(['date' => $fecha, 'name' => "Festivo $fecha", 'enterprise_id' => $empresaId]);
    }

    private function otraEmpresa(string $slug): Enterprise
    {
        return Enterprise::create(['name' => $slug, 'slug' => $slug, 'description' => 'x', 'is_active' => true]);
    }

    public function test_el_festivo_del_catalogo_sustituye_a_no_checo(): void
    {
        $empleado = $this->empleado();
        $this->festivo('2026-11-30', $this->empresaId);
        $this->festivo('2026-12-01', null); // general: aplica a todas
        $this->festivo('2026-12-02', $this->otraEmpresa('ajena')->id);
        $this->festivo('2026-12-04', $this->empresaId); // hoy
        $this->festivo('2026-12-05', $this->empresaId); // futuro

        $celdas = $this->celdas($empleado);
        $this->assertCelda($celdas, '2026-11-30', ['FESTIVO', 'FESTIVO', '0:00']);
        $this->assertCelda($celdas, '2026-12-01', ['FESTIVO', 'FESTIVO', '0:00']);
        $this->assertCelda($celdas, '2026-12-02', ['NO CHECÓ', 'NO CHECÓ', '0:00']);
        $this->assertCelda($celdas, '2026-12-04', ['FESTIVO', 'FESTIVO', '0:00']);
        $this->assertCelda($celdas, '2026-12-05', ['', '', '']);
    }

    public function test_el_festivo_no_tapa_checadas_ni_otros_motivos(): void
    {
        $empleado = $this->empleado(['hire_date' => '2026-12-01']);
        foreach (['2026-11-30', '2026-12-01', '2026-12-02', '2026-12-03'] as $fecha) {
            $this->festivo($fecha, $this->empresaId);
        }
        $this->registro($empleado, '2026-12-01', '08:00', '14:00');
        $this->registro($empleado, '2026-12-02', '08:00', null);
        $this->incidencia($empleado, 'illness', '2026-12-03', '2026-12-03');

        $celdas = $this->celdas($empleado);
        $this->assertCelda($celdas, '2026-11-30', ['', '', '']); // aún no ingresaba
        $this->assertCelda($celdas, '2026-12-01', ['08:00', '14:00', '6:00']);
        // Trabajó el festivo y le faltó una checada: se sigue viendo que faltó.
        $this->assertCelda($celdas, '2026-12-02', ['08:00', 'NO CHECÓ', '0:00']);
        $this->assertCelda($celdas, '2026-12-03', ['INCAPACIDAD', 'INCAPACIDAD', '0:00']);
    }

    public function test_los_festivos_salen_de_la_empresa_que_sigue_cada_quien(): void
    {
        $seguida = $this->otraEmpresa('seguida');
        $excepcion = $this->otraEmpresa('excepcion');
        Enterprise::whereKey($this->empresaId)->update(['holiday_source_enterprise_id' => $seguida->id]);

        $normal = $this->empleado();
        $conExcepcion = $this->empleado();
        $conExcepcion->forceFill(['holiday_source_enterprise_id' => $excepcion->id])->save();

        $this->festivo('2026-11-30', $seguida->id);
        $this->festivo('2026-12-01', $excepcion->id);
        $this->festivo('2026-12-02', $this->empresaId); // su empresa sigue a otra: no cuenta

        $celdas = $this->celdas($normal);
        $this->assertSame('FESTIVO', $celdas['2026-11-30']['entrada']);
        $this->assertSame('NO CHECÓ', $celdas['2026-12-01']['entrada']);
        $this->assertSame('NO CHECÓ', $celdas['2026-12-02']['entrada']);

        $celdas = $this->celdas($conExcepcion);
        $this->assertSame('NO CHECÓ', $celdas['2026-11-30']['entrada']);
        $this->assertSame('FESTIVO', $celdas['2026-12-01']['entrada']);
    }

    /** Horario de lunes a domingo 08:00–18:00. */
    private function horario(): WorkSchedule
    {
        $dias = [];
        foreach (WorkSchedule::DAYS as $dia) {
            $dias[$dia . '_start'] = '08:00';
            $dias[$dia . '_end'] = '18:00';
        }

        return WorkSchedule::create(['name' => 'Corrido', 'is_active' => true] + $dias);
    }

    private function comida(int $minutos): void
    {
        app(ConfiguracionJornada::class)->guardar($this->empresaId, 'rh', [
            'comida_minutos' => $minutos,
            'umbral_comida_minutos' => 360,
            'jornada_minutos' => 480,
            'dias_jornada' => [1, 2, 3, 4, 5, 6],
        ]);
    }

    // Domingo 29 de noviembre a viernes 4.
    private const CON_DOMINGO = '?desde=2026-11-29&hasta=2026-12-04';

    public function test_horas_descuentan_comida_y_calculan_extra_contra_el_horario(): void
    {
        $this->comida(60);
        $empleado = $this->empleado(['work_schedule_id' => $this->horario()->id]);
        $this->registro($empleado, '2026-11-30', '08:00', '19:30');

        $celda = $this->celdas($empleado)['2026-11-30'];
        $this->assertSame('10:30', $celda['horas']);
        $this->assertSame('1:30', $celda['extra']);
    }

    public function test_domingo_y_festivo_todo_es_extra(): void
    {
        $this->comida(60);
        $empleado = $this->empleado(['work_schedule_id' => $this->horario()->id]);
        $this->festivo('2026-12-01', $this->empresaId);
        $this->registro($empleado, '2026-11-29', '09:00', '13:00');
        $this->registro($empleado, '2026-12-01', '09:00', '13:00');

        $celdas = $this->celdas($empleado, self::CON_DOMINGO);
        $this->assertSame('4:00', $celdas['2026-11-29']['extra']);
        $this->assertSame('4:00', $celdas['2026-12-01']['extra']);
    }

    public function test_sin_horario_dice_sin_horario(): void
    {
        $empleado = $this->empleado();
        $this->registro($empleado, '2026-11-29', '09:00', '13:00');
        $this->registro($empleado, '2026-12-01', '09:00', '13:00');
        $this->registro($empleado, '2026-12-04', '08:00', null); // hoy, sin salida todavía

        $celdas = $this->celdas($empleado, '?desde=2026-11-29&hasta=2026-12-05');
        $this->assertSame('SIN HORARIO', $celdas['2026-12-01']['extra']);
        $this->assertSame('4:00', $celdas['2026-11-29']['extra']);
        $this->assertSame('0:00', $celdas['2026-12-02']['extra']); // no checó
        $this->assertSame('', $celdas['2026-12-04']['extra']);
        $this->assertSame('', $celdas['2026-12-05']['extra']);
    }

    public function test_usa_el_horario_predeterminado_y_la_comida_de_la_empresa_de_cada_quien(): void
    {
        $this->comida(60);
        $this->horario()->enterprises()->attach($this->empresaId, ['is_default' => true]);
        $propio = $this->empleado();
        $sinNada = $this->createEmployee($this->otraEmpresa('sin-configuracion')->id, ['hire_date' => '2025-01-01']);
        $this->registro($propio, '2026-11-30', '08:00', '19:30');
        $this->registro($sinNada, '2026-11-30', '08:00', '19:30');

        $this->assertSame(['10:30', '1:30'], array_values(array_intersect_key(
            $this->celdas($propio)['2026-11-30'],
            ['horas' => 0, 'extra' => 0],
        )));
        $this->assertSame(['11:30', 'SIN HORARIO'], array_values(array_intersect_key(
            $this->celdas($sinNada)['2026-11-30'],
            ['horas' => 0, 'extra' => 0],
        )));
    }

    public function test_sin_configuracion_las_horas_no_cambian(): void
    {
        $empleado = $this->empleado(['work_schedule_id' => $this->horario()->id]);
        $this->registro($empleado, '2026-11-30', '08:00', '17:00');

        $this->assertSame('9:00', $this->celdas($empleado)['2026-11-30']['horas']);
    }

    public function test_doble_toque_sin_extra(): void
    {
        $empleado = $this->empleado(['work_schedule_id' => $this->horario()->id]);
        $this->registro($empleado, '2026-12-01', '08:00:00', '2026-12-01 08:00:40');

        $celda = $this->celdas($empleado)['2026-12-01'];
        $this->assertSame('0:00', $celda['horas']);
        $this->assertSame('0:00', $celda['extra']);
    }

    public function test_las_consultas_no_crecen_con_los_empleados(): void
    {
        $this->comida(60);
        $this->horario()->enterprises()->attach($this->empresaId, ['is_default' => true]);
        $this->registro($this->empleado(), '2026-11-30', '08:00', '17:00');
        $conUno = $this->consultasDelReporte();

        foreach (range(1, 3) as $i) {
            $this->registro($this->empleado(), '2026-11-30', '08:00', '17:00');
        }

        $this->assertSame($conUno, $this->consultasDelReporte());
    }

    private function consultasDelReporte(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson(self::URL . self::RANGO)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    public function test_rechaza_rango_invalido(): void
    {
        $this->getJson(self::URL . '?desde=2026-11-01&hasta=2026-12-02')->assertStatus(422)->assertJsonValidationErrors('hasta');
        $this->getJson(self::URL . '?desde=2026-12-02&hasta=2026-12-01')->assertStatus(422)->assertJsonValidationErrors('hasta');
        $this->getJson(self::URL . '?desde=2026-11-01&hasta=2026-12-01')->assertOk();
    }
}
