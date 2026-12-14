<?php

namespace Tests\Feature\SplendidFarms\Administration\ChecadorCampo;

use App\Models\SfAttendanceRecord;
use App\Models\SfFieldCheck;
use App\Services\AttendanceConsolidationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesSfPersonalFixtures;
use Tests\TestCase;

/**
 * La salida de madrugada de quien entra en la tarde (velador) es del turno
 * que empezó el día anterior, no del día en que se checó.
 */
class TurnoNocturnoTest extends TestCase
{
    use RefreshDatabase, CreatesSfPersonalFixtures;

    private int $empresaId;

    private int $usuarioId;

    private int $empleadoId;

    protected function setUp(): void
    {
        parent::setUp();
        [$usuario, $empresa] = $this->createAuthenticatedUserWithEnterprise();
        $this->empresaId = $empresa->id;
        $this->usuarioId = $usuario->id;
        $this->empleadoId = $this->createSfEmployee($empresa->id, ['status' => 'active', 'hire_date' => '2025-01-01'])->id;
    }

    private function checada(string $tipo, string $cuando, string $estado = SfFieldCheck::STATUS_VERIFIED): SfFieldCheck
    {
        $check = SfFieldCheck::create([
            'client_uuid' => (string) Str::uuid(),
            'enterprise_id' => $this->empresaId,
            'sf_employee_id' => $this->empleadoId,
            'checked_by_user_id' => $this->usuarioId,
            'type' => $tipo,
            'checked_at' => $cuando,
            'synced_at' => $cuando,
            'evidence_photo_path' => 'private/x.jpg',
            'client_confidence' => 0.1,
            'verification_status' => $estado,
            'manual_override' => false,
            'clock_skew_seconds' => 0,
        ]);

        if (in_array($estado, [SfFieldCheck::STATUS_VERIFIED, SfFieldCheck::STATUS_MANUALLY_APPROVED], true)) {
            app(AttendanceConsolidationService::class)->consolidate($check);
        }

        return $check;
    }

    private function registro(string $fecha): ?SfAttendanceRecord
    {
        return SfAttendanceRecord::where('sf_employee_id', $this->empleadoId)->whereDate('date', $fecha)->first();
    }

    private function hora(?Carbon $valor): ?string
    {
        return $valor?->format('Y-m-d H:i');
    }

    public function test_la_salida_de_madrugada_cierra_el_turno_del_dia_anterior(): void
    {
        $this->checada(SfFieldCheck::TYPE_CHECK_IN, '2026-12-01 17:40:00');
        $this->checada(SfFieldCheck::TYPE_CHECK_OUT, '2026-12-02 07:05:00');
        $this->checada(SfFieldCheck::TYPE_CHECK_IN, '2026-12-02 18:00:00');

        $primero = $this->registro('2026-12-01');
        $this->assertSame('2026-12-01 17:40', $this->hora($primero->check_in));
        $this->assertSame('2026-12-02 07:05', $this->hora($primero->check_out));
        $this->assertEqualsWithDelta(13.42, (float) $primero->hours_worked, 0.01);

        $segundo = $this->registro('2026-12-02');
        $this->assertSame('2026-12-02 18:00', $this->hora($segundo->check_in));
        $this->assertNull($segundo->check_out);
    }

    public function test_si_la_entrada_se_aprueba_despues_la_salida_se_mueve_al_dia_anterior(): void
    {
        $entrada = $this->checada(SfFieldCheck::TYPE_CHECK_IN, '2026-12-01 17:40:00', SfFieldCheck::STATUS_LOW_CONFIDENCE);
        $this->checada(SfFieldCheck::TYPE_CHECK_OUT, '2026-12-02 07:05:00');
        $this->assertSame('2026-12-02 07:05', $this->hora($this->registro('2026-12-02')->check_out));

        // RH aprueba la entrada desde la revisión.
        $entrada->update(['verification_status' => SfFieldCheck::STATUS_MANUALLY_APPROVED]);
        app(AttendanceConsolidationService::class)->consolidate($entrada->fresh());

        $this->assertSame('2026-12-02 07:05', $this->hora($this->registro('2026-12-01')->check_out));
        // El 2 se quedó sin checadas: no queda un renglón en blanco.
        $this->assertNull($this->registro('2026-12-02'));
    }

    public function test_si_rh_le_puso_un_estado_el_registro_vacio_se_conserva(): void
    {
        $entrada = $this->checada(SfFieldCheck::TYPE_CHECK_IN, '2026-12-01 17:40:00', SfFieldCheck::STATUS_LOW_CONFIDENCE);
        $this->checada(SfFieldCheck::TYPE_CHECK_OUT, '2026-12-02 07:05:00');
        $this->registro('2026-12-02')->update(['status' => 'sick_leave']);

        $entrada->update(['verification_status' => SfFieldCheck::STATUS_MANUALLY_APPROVED]);
        app(AttendanceConsolidationService::class)->consolidate($entrada->fresh());

        $registro = $this->registro('2026-12-02');
        $this->assertSame('sick_leave', $registro->status);
        $this->assertNull($registro->check_out);
    }

    public function test_la_salida_de_madrugada_sin_su_entrada_no_se_pega_a_la_entrada_de_la_tarde(): void
    {
        // La entrada del 1 quedó en revisión; la salida del 2 en la mañana es de ese turno.
        $this->checada(SfFieldCheck::TYPE_CHECK_IN, '2026-12-01 17:40:00', SfFieldCheck::STATUS_MISMATCH);
        $this->checada(SfFieldCheck::TYPE_CHECK_OUT, '2026-12-02 07:05:00');
        $this->checada(SfFieldCheck::TYPE_CHECK_IN, '2026-12-02 17:30:00');

        $primero = $this->registro('2026-12-01');
        $this->assertNull($primero->check_in);
        $this->assertSame('2026-12-02 07:05', $this->hora($primero->check_out));

        $segundo = $this->registro('2026-12-02');
        $this->assertSame('2026-12-02 17:30', $this->hora($segundo->check_in));
        $this->assertNull($segundo->check_out);
    }

    public function test_la_salida_a_comer_sin_entrada_de_la_manana_se_queda_en_su_dia(): void
    {
        $this->checada(SfFieldCheck::TYPE_CHECK_OUT, '2026-12-02 12:00:00');
        $this->checada(SfFieldCheck::TYPE_CHECK_IN, '2026-12-02 13:00:00');
        $this->checada(SfFieldCheck::TYPE_CHECK_OUT, '2026-12-02 17:00:00');

        $this->assertNull($this->registro('2026-12-01'));
        $dia = $this->registro('2026-12-02');
        $this->assertSame('2026-12-02 13:00', $this->hora($dia->check_in));
        $this->assertSame('2026-12-02 17:00', $this->hora($dia->check_out));
    }

    public function test_el_turno_de_dia_no_cambia(): void
    {
        $this->checada(SfFieldCheck::TYPE_CHECK_IN, '2026-12-01 07:00:00');
        $this->checada(SfFieldCheck::TYPE_CHECK_OUT, '2026-12-01 16:00:00');
        $this->checada(SfFieldCheck::TYPE_CHECK_IN, '2026-12-02 07:02:00');

        $this->assertSame('2026-12-01 16:00', $this->hora($this->registro('2026-12-01')->check_out));
        $this->assertNull($this->registro('2026-12-02')->check_out);
    }

    public function test_una_salida_lejos_de_la_ultima_entrada_es_de_su_propio_dia(): void
    {
        // Olvidó checar la salida el 1; el 2 solo checó la salida.
        $this->checada(SfFieldCheck::TYPE_CHECK_IN, '2026-12-01 07:00:00');
        $this->checada(SfFieldCheck::TYPE_CHECK_OUT, '2026-12-02 16:00:00');

        $this->assertNull($this->registro('2026-12-01')->check_out);
        $this->assertSame('2026-12-02 16:00', $this->hora($this->registro('2026-12-02')->check_out));
    }

    public function test_no_toca_un_registro_importado_de_un_dia_vecino_sin_checadas_de_campo(): void
    {
        $importado = SfAttendanceRecord::create([
            'sf_employee_id' => $this->empleadoId,
            'date' => '2026-12-01',
            'check_in' => '2026-12-01 06:30:00',
            'check_out' => '2026-12-01 15:00:00',
            'status' => 'present',
            'source_device' => 'Empaque Charay',
        ]);
        DB::table('sf_attendance_records')->where('id', $importado->id)->update(['date' => '2026-12-01']);

        $this->checada(SfFieldCheck::TYPE_CHECK_IN, '2026-12-02 07:00:00');

        $importado->refresh();
        $this->assertSame('Empaque Charay', $importado->source_device);
        $this->assertSame('2026-12-01 15:00', $this->hora($importado->check_out));
    }

    public function test_el_comando_corrige_los_registros_ya_guardados(): void
    {
        // Como quedaba antes del arreglo: la salida de la madrugada en el día en que se checó.
        $this->checada(SfFieldCheck::TYPE_CHECK_IN, '2026-12-01 17:40:00');
        $this->checada(SfFieldCheck::TYPE_CHECK_OUT, '2026-12-02 07:05:00');
        DB::table('sf_attendance_records')->where('sf_employee_id', $this->empleadoId)->delete();
        foreach ([['2026-12-01', '2026-12-01 17:40:00', '2026-12-01 06:50:00'], ['2026-12-02', null, '2026-12-02 07:05:00']] as [$fecha, $entrada, $salida]) {
            DB::table('sf_attendance_records')->insert([
                'sf_employee_id' => $this->empleadoId, 'date' => $fecha, 'check_in' => $entrada, 'check_out' => $salida,
                'status' => 'present', 'source_device' => 'field_biometric', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->artisan('checador-campo:reconsolidar', ['--dry-run' => true])
            ->expectsOutputToContain('Se corregirían 2 días')
            ->assertSuccessful();
        $this->assertSame('2026-12-01 06:50', $this->hora($this->registro('2026-12-01')->check_out));

        $this->artisan('checador-campo:reconsolidar')
            ->expectsOutputToContain('Se corrigieron 2 días')
            ->assertSuccessful();

        $this->assertSame('2026-12-02 07:05', $this->hora($this->registro('2026-12-01')->check_out));
        $this->assertNull($this->registro('2026-12-02'));

        $this->artisan('checador-campo:reconsolidar')
            ->expectsOutputToContain('Se corrigieron 0 días')
            ->assertSuccessful();
    }
}
