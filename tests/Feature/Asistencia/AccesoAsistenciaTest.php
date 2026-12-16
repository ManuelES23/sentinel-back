<?php

namespace Tests\Feature\Asistencia;

use App\Models\Enterprise;
use App\Models\SfFieldCheck;
use App\Models\Submodule;
use App\Models\TimeClockCheck;
use App\Models\User;
use App\Models\UserSubmoduleAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesRhFixtures;
use Tests\Concerns\CreatesSfPersonalFixtures;
use Tests\Concerns\OtorgaPermisos;
use Tests\TestCase;

/**
 * Quién puede ver las fotos del biométrico (además del acceso a la empresa) y a
 * qué empresa puede pedir el reporte de checador de Splendid Farms.
 */
class AccesoAsistenciaTest extends TestCase
{
    use CreatesRhFixtures;
    use CreatesSfPersonalFixtures;
    use OtorgaPermisos;
    use RefreshDatabase;

    private const SF = '/api/splendidfarms/administration/personal';

    private const RH = '/api/grupoesplendido/rh/asistencia';

    private User $user;

    private Enterprise $empresa;

    private Enterprise $corporativo;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        [$this->user, $this->empresa] = $this->createAuthenticatedUserWithEnterprise();
        $this->corporativo = $this->otraEmpresa('grupoesplendido');
    }

    private function otraEmpresa(string $slug): Enterprise
    {
        return Enterprise::create(['name' => Str::headline($slug), 'slug' => $slug, 'description' => 'x', 'is_active' => true]);
    }

    private function checada(string $ambito): SfFieldCheck|TimeClockCheck
    {
        $imagen = imagecreatetruecolor(64, 64);
        ob_start();
        imagejpeg($imagen);
        $ruta = 'evidencias/' . Str::uuid() . '.jpg';
        Storage::disk('local')->put($ruta, ob_get_clean());

        $datos = [
            'client_uuid' => (string) Str::uuid(), 'type' => 'check_in', 'checked_at' => '2026-12-01 07:00:00',
            'verification_status' => 'verified', 'evidence_photo_path' => $ruta, 'created_at' => now(),
        ];

        if ($ambito === 'sf') {
            $empleado = $this->createSfEmployee($this->empresa->id);

            return SfFieldCheck::forceCreate($datos + [
                'sf_employee_id' => $empleado->id, 'enterprise_id' => $this->empresa->id,
                'checked_by_user_id' => $this->user->id,
            ]);
        }

        $empleado = $this->createEmployee($this->empresa->id, ['hire_date' => '2025-01-01']);

        return TimeClockCheck::forceCreate($datos + ['employee_id' => $empleado->id]);
    }

    /** [empresa donde vive el permiso, aplicación, módulo] de cada ámbito. */
    private function arbol(string $ambito): array
    {
        return $ambito === 'sf'
            ? [$this->empresa, 'administration', 'personal']
            : [$this->corporativo, 'rh', 'asistencia'];
    }

    private function permiso(string $ambito, string $submodulo, string $slug = 'view', ?Enterprise $empresa = null): void
    {
        [$deLaPantalla, $app, $modulo] = $this->arbol($ambito);
        $this->otorgarPermisoEn($this->user, $empresa ?? $deLaPantalla, $app, $modulo, $submodulo, $slug);
    }

    /** La pantalla asignada en el menú, sin permiso de ver (así está Revisión de Checador de RH). */
    private function pantalla(string $ambito, string $submodulo, bool $activa = true): void
    {
        $this->permiso($ambito, $submodulo, 'create');
        UserSubmoduleAccess::create([
            'user_id' => $this->user->id,
            'submodule_id' => Submodule::where('slug', $submodulo)->value('id'),
            'is_active' => $activa,
            'granted_at' => now(),
        ]);
    }

    private function assertVeLaFoto(string $ambito, SfFieldCheck|TimeClockCheck $check): void
    {
        $this->get($this->urlFoto($ambito, $check))->assertOk();
        $this->assertStringStartsWith('data:image/jpeg;base64,', (string) $this->miniatura($ambito, $check));
    }

    private function assertNoVeLaFoto(string $ambito, SfFieldCheck|TimeClockCheck $check): void
    {
        $this->getJson($this->urlFoto($ambito, $check))->assertForbidden();
        $this->assertNull($this->miniatura($ambito, $check));
    }

    private function urlFoto(string $ambito, SfFieldCheck|TimeClockCheck $check): string
    {
        $base = $ambito === 'sf' ? self::SF . '/field-checks' : self::RH . '/checador';

        return "{$base}/{$check->id}/evidence-photo";
    }

    private function miniatura(string $ambito, SfFieldCheck|TimeClockCheck $check): ?string
    {
        $base = $ambito === 'sf' ? self::SF . '/asistencia' : self::RH;

        return $this->getJson("{$base}/fotos-miniatura?ids={$check->id}")->assertOk()->json('data.0.uri');
    }

    public static function ambitos(): array
    {
        return ['sf' => ['sf'], 'rh' => ['rh']];
    }

    public static function pantallasConFotos(): array
    {
        return [
            'sf asistencia' => ['sf', 'asistencia'],
            'sf revisión' => ['sf', 'revision-asistencia'],
            'rh registros' => ['rh', 'registros'],
            'rh revisión' => ['rh', 'revision-checador'],
        ];
    }

    #[DataProvider('ambitos')]
    public function test_el_acceso_a_la_empresa_solo_no_basta_para_ver_fotos(string $ambito): void
    {
        $this->assertNoVeLaFoto($ambito, $this->checada($ambito));
    }

    #[DataProvider('pantallasConFotos')]
    public function test_con_permiso_de_ver_la_pantalla_ve_las_fotos(string $ambito, string $submodulo): void
    {
        $this->permiso($ambito, $submodulo);

        $this->assertVeLaFoto($ambito, $this->checada($ambito));
    }

    #[DataProvider('pantallasConFotos')]
    public function test_con_la_pantalla_asignada_ve_las_fotos(string $ambito, string $submodulo): void
    {
        $this->pantalla($ambito, $submodulo);

        $this->assertVeLaFoto($ambito, $this->checada($ambito));
    }

    #[DataProvider('ambitos')]
    public function test_la_pantalla_desactivada_no_abre_las_fotos(string $ambito): void
    {
        $this->pantalla($ambito, $ambito === 'sf' ? 'asistencia' : 'registros', false);

        $this->assertNoVeLaFoto($ambito, $this->checada($ambito));
    }

    #[DataProvider('ambitos')]
    public function test_el_permiso_de_otra_pantalla_o_de_otra_empresa_no_abre_las_fotos(string $ambito): void
    {
        $this->permiso($ambito, $ambito === 'sf' ? 'empleados' : 'checador-fijo');
        $this->permiso($ambito, $ambito === 'sf' ? 'asistencia' : 'registros', 'view', $this->otraEmpresa('ajena'));

        $this->assertNoVeLaFoto($ambito, $this->checada($ambito));
    }

    #[DataProvider('ambitos')]
    public function test_el_superadmin_ve_las_fotos(string $ambito): void
    {
        $this->user->forceFill(['role' => 'superadmin'])->save();

        $this->assertVeLaFoto($ambito, $this->checada($ambito));
    }

    public function test_el_reporte_de_sf_exige_acceso_a_la_empresa_pedida(): void
    {
        $url = self::SF . '/asistencia/reporte-checador?desde=2026-12-01&hasta=2026-12-01&enterprise_id=';

        $this->getJson($url . $this->otraEmpresa('ajena')->id)->assertForbidden();
        $this->getJson($url . $this->empresa->id)->assertOk();
    }
}
