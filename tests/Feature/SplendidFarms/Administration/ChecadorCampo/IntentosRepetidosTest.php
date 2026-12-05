<?php

namespace Tests\Feature\SplendidFarms\Administration\ChecadorCampo;

use App\Models\SfFieldCheck;
use App\Services\SplendidFarms\ChecadorCampo\DepuradorIntentosCampo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesSfPersonalFixtures;
use Tests\TestCase;

/**
 * Intentos fallidos que pasan a revisión cuando la persona sí logró checar
 * después: se quitan solos (estado superseded) y se pueden regresar.
 */
class IntentosRepetidosTest extends TestCase
{
    use RefreshDatabase, CreatesSfPersonalFixtures;

    private $user;
    private $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-03 07:10:00');
        [$this->user, $this->empresa] = $this->createAuthenticatedUserWithEnterprise();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function chequeo(array $datos): SfFieldCheck
    {
        return SfFieldCheck::create(array_merge([
            'client_uuid' => (string) Str::uuid(),
            'enterprise_id' => $this->empresa->id,
            'sf_employee_id' => null,
            'checked_by_user_id' => $this->user->id,
            'type' => SfFieldCheck::TYPE_CHECK_IN,
            'checked_at' => '2026-12-03 07:00:00',
            'evidence_photo_path' => 'private/sf-field-checks-evidence/x.jpg',
            'verification_status' => SfFieldCheck::STATUS_NO_TEMPLATE,
            'manual_override' => true,
        ], $datos));
    }

    private function depurador(): DepuradorIntentosCampo
    {
        return app(DepuradorIntentosCampo::class);
    }

    public function test_quita_los_intentos_sin_empleado_previos_al_exito_en_el_mismo_celular(): void
    {
        $emp = $this->createSfEmployee($this->empresa->id);
        $f1 = $this->chequeo(['checked_at' => '2026-12-03 07:01:46']);
        $f2 = $this->chequeo(['checked_at' => '2026-12-03 07:02:00']);
        $ok = $this->chequeo([
            'checked_at' => '2026-12-03 07:02:25',
            'sf_employee_id' => $emp->id,
            'verification_status' => SfFieldCheck::STATUS_VERIFIED,
            'manual_override' => false,
        ]);

        $this->assertSame(2, $this->depurador()->alResolver($ok));

        foreach ([$f1, $f2] as $f) {
            $f->refresh();
            $this->assertSame(SfFieldCheck::STATUS_SUPERSEDED, $f->verification_status);
            $this->assertSame($ok->id, $f->superseded_by_check_id);
            $this->assertSame(SfFieldCheck::STATUS_NO_TEMPLATE, $f->superseded_from_status);
            $this->assertNotNull($f->superseded_at);
        }
    }

    public function test_no_quita_lo_de_otro_celular_otro_tipo_ni_fuera_de_la_ventana(): void
    {
        $emp = $this->createSfEmployee($this->empresa->id);
        $otro = \App\Models\User::factory()->create();
        $otroCelular = $this->chequeo(['checked_at' => '2026-12-03 07:02:00', 'checked_by_user_id' => $otro->id]);
        $salida = $this->chequeo(['checked_at' => '2026-12-03 07:02:00', 'type' => SfFieldCheck::TYPE_CHECK_OUT]);
        $viejo = $this->chequeo(['checked_at' => '2026-12-03 06:58:00']); // 4.5 min antes
        $despues = $this->chequeo(['checked_at' => '2026-12-03 07:03:00']);
        $ok = $this->chequeo([
            'checked_at' => '2026-12-03 07:02:30',
            'sf_employee_id' => $emp->id,
            'verification_status' => SfFieldCheck::STATUS_VERIFIED,
        ]);

        $this->assertSame(0, $this->depurador()->alResolver($ok));
        foreach ([$otroCelular, $salida, $viejo, $despues] as $c) {
            $this->assertSame(SfFieldCheck::STATUS_NO_TEMPLATE, $c->fresh()->verification_status);
        }
    }

    public function test_un_exito_intermedio_corta_la_rafaga(): void
    {
        $a = $this->createSfEmployee($this->empresa->id);
        $b = $this->createSfEmployee($this->empresa->id);
        $fallaA = $this->chequeo(['checked_at' => '2026-12-03 07:00:10']);
        $okA = $this->chequeo(['checked_at' => '2026-12-03 07:00:30', 'sf_employee_id' => $a->id, 'verification_status' => SfFieldCheck::STATUS_VERIFIED]);
        $fallaB = $this->chequeo(['checked_at' => '2026-12-03 07:01:00']);
        $okB = $this->chequeo(['checked_at' => '2026-12-03 07:01:30', 'sf_employee_id' => $b->id, 'verification_status' => SfFieldCheck::STATUS_VERIFIED]);

        $this->depurador()->alResolver($okB);

        $this->assertSame($okB->id, $fallaB->fresh()->superseded_by_check_id);
        // fallaA corresponde al éxito de A, no al de B.
        $this->assertNotSame($okB->id, $fallaA->fresh()->superseded_by_check_id);
    }

    public function test_no_quita_el_intento_de_otro_empleado_identificado(): void
    {
        $a = $this->createSfEmployee($this->empresa->id);
        $b = $this->createSfEmployee($this->empresa->id);
        $deA = $this->chequeo([
            'checked_at' => '2026-12-03 07:02:05',
            'sf_employee_id' => $a->id,
            'verification_status' => SfFieldCheck::STATUS_LOW_CONFIDENCE,
            'manual_override' => false,
        ]);
        $okB = $this->chequeo(['checked_at' => '2026-12-03 07:02:18', 'sf_employee_id' => $b->id, 'verification_status' => SfFieldCheck::STATUS_VERIFIED]);

        $this->assertSame(0, $this->depurador()->alResolver($okB));
        $this->assertSame(SfFieldCheck::STATUS_LOW_CONFIDENCE, $deA->fresh()->verification_status);
    }

    public function test_quita_intentos_del_mismo_empleado_ese_dia_aunque_sean_de_otro_celular(): void
    {
        $emp = $this->createSfEmployee($this->empresa->id);
        $otro = \App\Models\User::factory()->create();
        $mismo = $this->chequeo([
            'checked_at' => '2026-12-03 06:30:00',
            'checked_by_user_id' => $otro->id,
            'sf_employee_id' => $emp->id,
            'verification_status' => SfFieldCheck::STATUS_LOW_CONFIDENCE,
        ]);
        $ok = $this->chequeo(['checked_at' => '2026-12-03 07:02:18', 'sf_employee_id' => $emp->id, 'verification_status' => SfFieldCheck::STATUS_MANUALLY_APPROVED]);

        $this->assertSame(1, $this->depurador()->alResolver($ok));
        $this->assertSame(SfFieldCheck::STATUS_SUPERSEDED, $mismo->fresh()->verification_status);
    }

    public function test_un_no_coincide_previo_en_el_mismo_celular_se_quita(): void
    {
        $a = $this->createSfEmployee($this->empresa->id);
        $b = $this->createSfEmployee($this->empresa->id);
        $noCoincide = $this->chequeo([
            'checked_at' => '2026-12-03 07:02:00',
            'sf_employee_id' => $a->id,
            'verification_status' => SfFieldCheck::STATUS_MISMATCH,
        ]);
        $okB = $this->chequeo(['checked_at' => '2026-12-03 07:02:10', 'sf_employee_id' => $b->id, 'verification_status' => SfFieldCheck::STATUS_VERIFIED]);

        $this->assertSame(1, $this->depurador()->alResolver($okB));
        $this->assertSame(SfFieldCheck::STATUS_SUPERSEDED, $noCoincide->fresh()->verification_status);
    }

    public function test_no_toca_los_de_celular_revocado(): void
    {
        $emp = $this->createSfEmployee($this->empresa->id);
        $rescatado = $this->chequeo([
            'checked_at' => '2026-12-03 07:02:00',
            'sf_employee_id' => $emp->id,
            'verification_status' => SfFieldCheck::STATUS_LOW_CONFIDENCE,
            'review_reason' => SfFieldCheck::REVIEW_REASON_DISPOSITIVO_REVOCADO,
        ]);
        $ok = $this->chequeo(['checked_at' => '2026-12-03 07:02:10', 'sf_employee_id' => $emp->id, 'verification_status' => SfFieldCheck::STATUS_VERIFIED]);

        $this->assertSame(0, $this->depurador()->alResolver($ok));
        $this->assertSame(SfFieldCheck::STATUS_LOW_CONFIDENCE, $rescatado->fresh()->verification_status);
    }

    public function test_un_intento_que_llega_despues_del_exito_se_quita_al_caer_en_revision(): void
    {
        $emp = $this->createSfEmployee($this->empresa->id);
        $ok = $this->chequeo(['checked_at' => '2026-12-03 07:02:10', 'sf_employee_id' => $emp->id, 'verification_status' => SfFieldCheck::STATUS_VERIFIED]);
        // Sincronizado tarde: su verificación corre después de la del éxito.
        $tarde = $this->chequeo(['checked_at' => '2026-12-03 07:01:50']);

        $this->assertTrue($this->depurador()->alCaerEnRevision($tarde));
        $this->assertSame($ok->id, $tarde->fresh()->superseded_by_check_id);
    }

    public function test_aprobar_desde_revision_quita_los_intentos_previos(): void
    {
        $emp = $this->createSfEmployee($this->empresa->id);
        $f1 = $this->chequeo(['checked_at' => '2026-12-03 07:01:00']);
        $f2 = $this->chequeo(['checked_at' => '2026-12-03 07:01:30']);

        $this->postJson("/api/splendidfarms/administration/personal/field-checks/{$f2->id}/review", [
            'decision' => 'approve',
            'sfEmployeeId' => $emp->id,
            'sf_employee_id' => $emp->id,
        ])->assertOk();

        $this->assertSame(SfFieldCheck::STATUS_MANUALLY_APPROVED, $f2->fresh()->verification_status);
        $this->assertSame(SfFieldCheck::STATUS_SUPERSEDED, $f1->fresh()->verification_status);
    }

    public function test_regresar_a_revision_restaura_el_estado_anterior(): void
    {
        $emp = $this->createSfEmployee($this->empresa->id);
        $f = $this->chequeo(['checked_at' => '2026-12-03 07:01:00']);
        $ok = $this->chequeo(['checked_at' => '2026-12-03 07:01:30', 'sf_employee_id' => $emp->id, 'verification_status' => SfFieldCheck::STATUS_VERIFIED]);
        $this->depurador()->alResolver($ok);

        $this->postJson("/api/splendidfarms/administration/personal/field-checks/{$f->id}/regresar-a-revision")
            ->assertOk();

        $f->refresh();
        $this->assertSame(SfFieldCheck::STATUS_NO_TEMPLATE, $f->verification_status);
        $this->assertNull($f->superseded_by_check_id);
        $this->assertNull($f->superseded_from_status);

        // Uno que no está quitado no se puede «regresar».
        $this->postJson("/api/splendidfarms/administration/personal/field-checks/{$ok->id}/regresar-a-revision")
            ->assertStatus(422);
    }

    public function test_el_listado_acepta_el_estado_superseded_con_quien_lo_sustituyo(): void
    {
        $emp = $this->createSfEmployee($this->empresa->id);
        $f = $this->chequeo(['checked_at' => '2026-12-03 07:01:00']);
        $ok = $this->chequeo(['checked_at' => '2026-12-03 07:01:30', 'sf_employee_id' => $emp->id, 'verification_status' => SfFieldCheck::STATUS_VERIFIED]);
        $this->depurador()->alResolver($ok);

        $fila = $this->getJson("/api/splendidfarms/administration/personal/field-checks?enterprise_id={$this->empresa->id}&verification_status=superseded")
            ->assertOk()
            ->json('data.data.0');

        $this->assertSame($f->id, $fila['id']);
        $this->assertSame($emp->id, $fila['superseded_by']['employee']['id']);
    }

    public function test_la_verificacion_automatica_quita_los_intentos_previos(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        \Illuminate\Support\Facades\Storage::disk('local')->put('private/sf-field-checks-evidence/ok.jpg', 'jpeg');
        $emp = $this->createSfEmployee($this->empresa->id, ['status' => 'active']);
        $embedding = array_fill(0, 128, 0.2);
        \App\Models\SfEmployeeFaceTemplate::create([
            'sf_employee_id' => $emp->id,
            'embedding' => $embedding,
            'photo_path' => 'private/sf-face-templates/x.jpg',
            'model_version' => 'faceapi-v1',
            'enrolled_at' => now(),
            'consent_signed_at' => now(),
            'status' => \App\Models\SfEmployeeFaceTemplate::STATUS_ACTIVE,
        ]);
        \Illuminate\Support\Facades\Http::fake([
            '*/embed' => \Illuminate\Support\Facades\Http::response(['embedding' => $embedding, 'model_version' => 'faceapi-v1'], 200),
        ]);

        $falla = $this->chequeo(['checked_at' => '2026-12-03 07:01:00']);
        $ok = $this->chequeo([
            'checked_at' => '2026-12-03 07:01:30',
            'sf_employee_id' => $emp->id,
            'verification_status' => SfFieldCheck::STATUS_PENDING,
            'manual_override' => false,
            'clock_skew_seconds' => 5,
            'evidence_photo_path' => 'private/sf-field-checks-evidence/ok.jpg',
        ]);

        (new \App\Jobs\VerifyFieldCheckJob($ok->id))->handle();

        $this->assertSame(SfFieldCheck::STATUS_VERIFIED, $ok->fresh()->verification_status);
        $this->assertSame($ok->id, $falla->fresh()->superseded_by_check_id);
    }

    public function test_el_comando_depura_lo_que_ya_estaba_en_revision(): void
    {
        $emp = $this->createSfEmployee($this->empresa->id);
        $f = $this->chequeo(['checked_at' => '2026-12-03 07:01:00']);
        $this->chequeo(['checked_at' => '2026-12-03 07:01:30', 'sf_employee_id' => $emp->id, 'verification_status' => SfFieldCheck::STATUS_VERIFIED]);

        $this->artisan('checador-campo:depurar-intentos', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(SfFieldCheck::STATUS_NO_TEMPLATE, $f->fresh()->verification_status);

        $this->artisan('checador-campo:depurar-intentos')->assertSuccessful();
        $this->assertSame(SfFieldCheck::STATUS_SUPERSEDED, $f->fresh()->verification_status);
    }
}
