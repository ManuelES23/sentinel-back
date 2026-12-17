<?php

namespace Tests\Feature\Console;

use App\Models\TimeClockCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreaChecadasConFoto;
use Tests\Concerns\CreatesRhFixtures;
use Tests\Concerns\CreatesSfPersonalFixtures;
use Tests\TestCase;

class RespaldarFotosBiometriaTest extends TestCase
{
    use RefreshDatabase, CreatesSfPersonalFixtures, CreatesRhFixtures, CreaChecadasConFoto;

    private string $respaldo;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->respaldo = storage_path('framework/testing/respaldo-fotos-' . uniqid());
        config(['biometrics.photo_backup_path' => $this->respaldo]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->respaldo);
        parent::tearDown();
    }

    public function test_copia_las_fotos_con_la_misma_ruta_y_la_segunda_vez_no_copia_nada(): void
    {
        $this->checadaSfConFoto('private/sf-field-checks-evidence/a.jpg');
        $this->checadaRhConFoto('private/time-clock-evidence/b.jpg', now()->subDays(10), TimeClockCheck::STATUS_PENDING);

        $this->artisan('biometrics:respaldar-fotos')
            ->expectsOutputToContain('Fotos copiadas: 2')
            ->assertSuccessful();

        $this->assertSame(Storage::disk('local')->get('private/sf-field-checks-evidence/a.jpg'), File::get($this->respaldo . '/private/sf-field-checks-evidence/a.jpg'));
        $this->assertSame(Storage::disk('local')->get('private/time-clock-evidence/b.jpg'), File::get($this->respaldo . '/private/time-clock-evidence/b.jpg'));

        $this->artisan('biometrics:respaldar-fotos')
            ->expectsOutputToContain('Fotos copiadas: 0')
            ->assertSuccessful();
    }

    public function test_vuelve_a_copiar_si_la_copia_quedo_incompleta(): void
    {
        $this->checadaSfConFoto('private/sf-field-checks-evidence/a.jpg');
        File::ensureDirectoryExists($this->respaldo . '/private/sf-field-checks-evidence');
        File::put($this->respaldo . '/private/sf-field-checks-evidence/a.jpg', 'cortada');

        $this->artisan('biometrics:respaldar-fotos')->assertSuccessful();

        $this->assertSame(Storage::disk('local')->get('private/sf-field-checks-evidence/a.jpg'), File::get($this->respaldo . '/private/sf-field-checks-evidence/a.jpg'));
    }

    public function test_si_falta_el_original_la_copia_no_se_toca(): void
    {
        $this->checadaSfConFoto('private/sf-field-checks-evidence/a.jpg');
        $this->artisan('biometrics:respaldar-fotos')->assertSuccessful();
        Storage::disk('local')->delete('private/sf-field-checks-evidence/a.jpg');

        $this->artisan('biometrics:respaldar-fotos')
            ->expectsOutputToContain('Fotos sin archivo en el servidor: 1')
            ->assertSuccessful();

        $this->assertFileExists($this->respaldo . '/private/sf-field-checks-evidence/a.jpg');
    }

    public function test_sin_destino_configurado_no_hace_nada_y_avisa(): void
    {
        config(['biometrics.photo_backup_path' => null]);
        $this->checadaSfConFoto('private/sf-field-checks-evidence/a.jpg');

        $this->artisan('biometrics:respaldar-fotos')
            ->expectsOutputToContain('BIOMETRICS_PHOTO_BACKUP_PATH')
            ->assertSuccessful();

        $this->assertDirectoryDoesNotExist($this->respaldo);
    }

    public function test_el_borrado_de_los_5_anios_tambien_quita_la_copia(): void
    {
        $this->checadaSfConFoto('private/sf-field-checks-evidence/vieja.jpg', now()->subYears(5)->subDay());
        $this->artisan('biometrics:respaldar-fotos')->assertSuccessful();
        $this->assertFileExists($this->respaldo . '/private/sf-field-checks-evidence/vieja.jpg');

        $this->artisan('biometrics:purge')->assertSuccessful();

        $this->assertFileDoesNotExist($this->respaldo . '/private/sf-field-checks-evidence/vieja.jpg');
    }

    public function test_no_sale_de_la_carpeta_del_respaldo(): void
    {
        $this->checadaSfConFoto('private/sf-field-checks-evidence/a.jpg');
        \App\Models\SfFieldCheck::query()->update(['evidence_photo_path' => '../fuera.jpg']);

        $this->artisan('biometrics:respaldar-fotos')->assertFailed();

        $this->assertFileDoesNotExist(dirname($this->respaldo) . '/fuera.jpg');
    }
}
