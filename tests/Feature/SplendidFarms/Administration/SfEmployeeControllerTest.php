<?php

namespace Tests\Feature\SplendidFarms\Administration;

use App\Models\SfEmployeeFaceTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesSfPersonalFixtures;
use Tests\TestCase;

class SfEmployeeControllerTest extends TestCase
{
    use RefreshDatabase, CreatesSfPersonalFixtures;

    public function test_destroy_revokes_active_face_template(): void
    {
        Storage::fake('local');
        [$user, $enterprise] = $this->createAuthenticatedUserWithEnterprise();
        $employee = $this->createSfEmployee($enterprise->id, ['status' => 'active']);
        $template = SfEmployeeFaceTemplate::create([
            'sf_employee_id' => $employee->id,
            'embedding' => array_fill(0, 128, 0.1),
            'photo_path' => 'private/sf-face-templates/x.jpg',
            'model_version' => 'faceapi-v1',
            'enrolled_at' => now(),
            'consent_signed_at' => now(),
            'status' => SfEmployeeFaceTemplate::STATUS_ACTIVE,
        ]);

        $this->deleteJson("/api/splendidfarms/administration/personal/empleados/{$employee->id}")
            ->assertStatus(200);

        $template->refresh();
        $this->assertSame('revoked', $template->status);
        $this->assertNotNull($template->revoked_at);
    }

    public function test_index_filtra_solo_empleados_con_biometria_activa(): void
    {
        [$user, $enterprise] = $this->createAuthenticatedUserWithEnterprise();
        $conBio = $this->createSfEmployee($enterprise->id, ['status' => 'active', 'last_name' => 'Zuniga']);
        $this->createSfEmployee($enterprise->id, ['status' => 'active', 'last_name' => 'Alvarez']);
        $revocada = $this->createSfEmployee($enterprise->id, ['status' => 'active', 'last_name' => 'Beltran']);

        $plantilla = fn ($empleado, $status) => SfEmployeeFaceTemplate::create([
            'sf_employee_id' => $empleado->id,
            'embedding' => array_fill(0, 128, 0.1),
            'photo_path' => 'private/sf-face-templates/x.jpg',
            'model_version' => 'faceapi-v1',
            'enrolled_at' => now(),
            'consent_signed_at' => now(),
            'status' => $status,
        ]);
        $plantilla($conBio, SfEmployeeFaceTemplate::STATUS_ACTIVE);
        $plantilla($revocada, SfEmployeeFaceTemplate::STATUS_REVOKED);

        $ids = $this->getJson("/api/splendidfarms/administration/personal/empleados?enterprise_id={$enterprise->id}&has_face_template=1&per_page=500")
            ->assertOk()
            ->json('data.data.*.id');

        $this->assertSame([$conBio->id], $ids);
    }

    public function test_destroy_does_not_fail_without_face_template(): void
    {
        [$user, $enterprise] = $this->createAuthenticatedUserWithEnterprise();
        $employee = $this->createSfEmployee($enterprise->id, ['status' => 'active']);

        $this->deleteJson("/api/splendidfarms/administration/personal/empleados/{$employee->id}")
            ->assertStatus(200);
    }
}
