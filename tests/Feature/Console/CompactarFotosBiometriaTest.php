<?php

namespace Tests\Feature\Console;

use App\Models\SfFieldCheck;
use App\Models\TimeClockCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreaChecadasConFoto;
use Tests\Concerns\CreatesRhFixtures;
use Tests\Concerns\CreatesSfPersonalFixtures;
use Tests\TestCase;

class CompactarFotosBiometriaTest extends TestCase
{
    use RefreshDatabase, CreatesSfPersonalFixtures, CreatesRhFixtures, CreaChecadasConFoto;

    private string $respaldo;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->respaldo = storage_path('framework/testing/respaldo-fotos-' . uniqid());
        config(['biometrics.photo_backup_path' => null]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->respaldo);
        parent::tearDown();
    }

    public function test_compacta_la_foto_de_una_checada_resuelta_de_mas_de_90_dias(): void
    {
        $sf = $this->checadaSfConFoto('private/sf-field-checks-evidence/a.jpg', now()->subDays(91));
        $rh = $this->checadaRhConFoto('private/time-clock-evidence/b.jpg', now()->subDays(200), TimeClockCheck::STATUS_REJECTED);
        $antes = strlen(Storage::disk('local')->get('private/sf-field-checks-evidence/a.jpg'));

        $this->artisan('biometrics:compactar-fotos')->assertSuccessful();

        $this->assertSame('private/sf-field-checks-evidence/a.c.jpg', $sf->refresh()->evidence_photo_path);
        $this->assertSame('private/time-clock-evidence/b.c.jpg', $rh->refresh()->evidence_photo_path);
        $this->assertFalse(Storage::disk('local')->exists('private/sf-field-checks-evidence/a.jpg'));
        $this->assertFalse(Storage::disk('local')->exists('private/time-clock-evidence/b.jpg'));

        $nueva = Storage::disk('local')->get('private/sf-field-checks-evidence/a.c.jpg');
        [$ancho, $alto] = getimagesizefromstring($nueva);
        $this->assertSame([320, 240], [$ancho, $alto]);
        $this->assertLessThan($antes / 2, strlen($nueva));
    }

    public function test_no_toca_las_recientes_ni_las_que_esperan_revision(): void
    {
        $reciente = $this->checadaSfConFoto('private/sf-field-checks-evidence/reciente.jpg', now()->subDays(89));
        $revision = $this->checadaSfConFoto('private/sf-field-checks-evidence/revision.jpg', now()->subDays(200), SfFieldCheck::STATUS_LOW_CONFIDENCE);
        $pendiente = $this->checadaRhConFoto('private/time-clock-evidence/pendiente.jpg', now()->subDays(200), TimeClockCheck::STATUS_PENDING);

        $this->artisan('biometrics:compactar-fotos')->assertSuccessful();

        $this->assertSame('private/sf-field-checks-evidence/reciente.jpg', $reciente->refresh()->evidence_photo_path);
        $this->assertSame('private/sf-field-checks-evidence/revision.jpg', $revision->refresh()->evidence_photo_path);
        $this->assertSame('private/time-clock-evidence/pendiente.jpg', $pendiente->refresh()->evidence_photo_path);
    }

    public function test_una_foto_ilegible_se_conserva_y_no_se_reintenta(): void
    {
        $check = $this->checadaSfConFoto('private/sf-field-checks-evidence/rota.jpg', now()->subDays(100), bytes: 'no-es-jpeg');

        $this->artisan('biometrics:compactar-fotos')->assertSuccessful();
        $this->assertSame('private/sf-field-checks-evidence/rota.c.jpg', $check->refresh()->evidence_photo_path);
        $this->assertSame('no-es-jpeg', Storage::disk('local')->get('private/sf-field-checks-evidence/rota.c.jpg'));

        $this->artisan('biometrics:compactar-fotos')
            ->expectsOutputToContain('Fotos compactadas: 0')
            ->assertSuccessful();
        $this->assertSame('private/sf-field-checks-evidence/rota.c.jpg', $check->refresh()->evidence_photo_path);
    }

    public function test_una_foto_chica_no_crece(): void
    {
        $chica = $this->jpegDePrueba(120, 90);
        $check = $this->checadaSfConFoto('private/sf-field-checks-evidence/chica.jpg', now()->subDays(100), bytes: $chica);

        $this->artisan('biometrics:compactar-fotos')->assertSuccessful();

        $this->assertSame('private/sf-field-checks-evidence/chica.c.jpg', $check->refresh()->evidence_photo_path);
        $this->assertLessThanOrEqual(strlen($chica), strlen(Storage::disk('local')->get('private/sf-field-checks-evidence/chica.c.jpg')));
    }

    public function test_sin_archivo_no_cambia_la_ruta(): void
    {
        $check = $this->checadaSfConFoto('private/sf-field-checks-evidence/perdida.jpg', now()->subDays(100));
        Storage::disk('local')->delete('private/sf-field-checks-evidence/perdida.jpg');

        $this->artisan('biometrics:compactar-fotos')->assertSuccessful();

        $this->assertSame('private/sf-field-checks-evidence/perdida.jpg', $check->refresh()->evidence_photo_path);
    }

    public function test_quita_del_respaldo_la_foto_original(): void
    {
        config(['biometrics.photo_backup_path' => $this->respaldo]);
        $this->checadaSfConFoto('private/sf-field-checks-evidence/a.jpg', now()->subDays(100));
        File::ensureDirectoryExists($this->respaldo . '/private/sf-field-checks-evidence');
        File::put($this->respaldo . '/private/sf-field-checks-evidence/a.jpg', 'copia');

        $this->artisan('biometrics:compactar-fotos')->assertSuccessful();

        $this->assertFileDoesNotExist($this->respaldo . '/private/sf-field-checks-evidence/a.jpg');
    }
}
