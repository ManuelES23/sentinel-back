<?php

namespace Tests\Feature\Asistencia;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\Enterprise;
use App\Models\SfAttendanceRecord;
use App\Models\SfEmployee;
use App\Models\SfFieldCheck;
use App\Models\TimeClockCheck;
use App\Models\User;
use App\Models\UserEnterpriseAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesRhFixtures;
use Tests\Concerns\CreatesSfPersonalFixtures;
use Tests\Concerns\OtorgaPermisos;
use Tests\TestCase;

/** Fotos del biométrico en el reporte de checador (RH y SF) y sus miniaturas. */
class FotosReporteChecadorTest extends TestCase
{
    use CreatesRhFixtures;
    use CreatesSfPersonalFixtures;
    use OtorgaPermisos;
    use RefreshDatabase;

    private const SF = '/api/splendidfarms/administration/personal/asistencia';

    private const RH = '/api/grupoesplendido/rh/asistencia';

    private User $user;

    private Enterprise $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-04 12:00:00');
        Storage::fake('local');
        [$this->user, $this->empresa] = $this->createAuthenticatedUserWithEnterprise();
        $this->permisoDeAsistencia();
    }

    /** Las dos pantallas de Asistencia: la de RH vive en la empresa corporativa. */
    private function permisoDeAsistencia(): void
    {
        $corporativo = Enterprise::create([
            'name' => 'Grupo Esplendido', 'slug' => 'grupoesplendido', 'description' => 'x', 'is_active' => true,
        ]);
        $this->asignarPantalla($this->user, $this->empresa, 'administration', 'personal', 'asistencia');
        $this->asignarPantalla($this->user, $corporativo, 'rh', 'asistencia', 'registros');
    }

    // ── Fixtures ─────────────────────────────────────────

    private function empresaAjena(): Enterprise
    {
        return Enterprise::create([
            'name' => 'Ajena ' . Str::random(6), 'slug' => 'ajena-' . Str::random(8),
            'description' => 'x', 'is_active' => true,
        ]);
    }

    private function empleado(string $ambito, ?Enterprise $empresa = null, array $overrides = []): SfEmployee|Employee
    {
        $empresa ??= $this->empresa;
        $overrides += ['hire_date' => '2025-01-01'];

        return $ambito === 'sf'
            ? $this->createSfEmployee($empresa->id, $overrides)
            : $this->createEmployee($empresa->id, $overrides);
    }

    /** Las horas van completas: 'Y-m-d H:i[:s]'. */
    private function registro(SfEmployee|Employee $empleado, string $fecha, ?string $entrada, ?string $salida): void
    {
        $datos = ['date' => $fecha, 'check_in' => $entrada, 'check_out' => $salida, 'status' => 'present'];

        $empleado instanceof SfEmployee
            ? SfAttendanceRecord::create(['sf_employee_id' => $empleado->id] + $datos)
            : AttendanceRecord::create(['employee_id' => $empleado->id] + $datos);
    }

    private function fotoFalsa(): string
    {
        $imagen = imagecreatetruecolor(320, 240);
        imagefill($imagen, 0, 0, imagecolorallocate($imagen, 40, 120, 200));
        ob_start();
        imagejpeg($imagen);
        $contenido = ob_get_clean();
        imagedestroy($imagen);

        $ruta = 'evidencias/' . Str::uuid() . '.jpg';
        Storage::disk('local')->put($ruta, $contenido);

        return $ruta;
    }

    /** Checada verificada y con foto, salvo lo que diga $overrides. */
    private function checada(SfEmployee|Employee $empleado, string $tipo, string $cuando, array $overrides = []): SfFieldCheck|TimeClockCheck
    {
        $datos = array_merge([
            'client_uuid' => (string) Str::uuid(),
            'type' => $tipo,
            'checked_at' => $cuando,
            'verification_status' => 'verified',
            'created_at' => now(),
        ], $overrides);
        if (! array_key_exists('evidence_photo_path', $datos)) {
            $datos['evidence_photo_path'] = $this->fotoFalsa();
        }

        return $empleado instanceof SfEmployee
            ? SfFieldCheck::forceCreate($datos + [
                'sf_employee_id' => $empleado->id,
                'enterprise_id' => $empleado->enterprise_id,
                'checked_by_user_id' => $this->user->id,
            ])
            : TimeClockCheck::forceCreate($datos + ['employee_id' => $empleado->id]);
    }

    private function urlReporte(string $ambito, string $desde, string $hasta, ?Enterprise $empresa = null): string
    {
        $empresa ??= $this->empresa;
        $rango = "reporte-checador?desde={$desde}&hasta={$hasta}";

        return $ambito === 'sf' ? self::SF . "/{$rango}&enterprise_id={$empresa->id}" : self::RH . "/{$rango}";
    }

    private function dia(SfEmployee|Employee $empleado, string $fecha): array
    {
        $ambito = $empleado instanceof SfEmployee ? 'sf' : 'rh';
        $empresa = Enterprise::find($empleado->enterprise_id);

        $data = $this->getJson($this->urlReporte($ambito, $fecha, $fecha, $empresa))->assertOk()->json('data');
        $fila = collect($data['empleados'])->firstWhere('id', $empleado->id);
        $this->assertNotNull($fila, 'El empleado no salió en el reporte');

        return $fila['dias'][0];
    }

    private function disponible(SfFieldCheck|TimeClockCheck $check): array
    {
        return ['id' => $check->id, 'estado' => 'disponible'];
    }

    private function miniaturas(string $ambito, array $ids): array
    {
        $base = $ambito === 'sf' ? self::SF : self::RH;

        return $this->getJson($base . '/fotos-miniatura?ids=' . implode(',', $ids))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->json('data');
    }

    public static function ambitos(): array
    {
        return ['sf' => ['sf'], 'rh' => ['rh']];
    }

    // ── Emparejamiento ───────────────────────────────────

    #[DataProvider('ambitos')]
    public function test_la_foto_de_entrada_y_salida_es_la_de_la_hora_que_se_ve(string $ambito): void
    {
        $empleado = $this->empleado($ambito);
        $this->registro($empleado, '2026-12-01', '2026-12-01 07:05:00', '2026-12-01 16:00:00');
        $this->checada($empleado, 'check_in', '2026-12-01 07:00:10');
        $entrada = $this->checada($empleado, 'check_in', '2026-12-01 07:05:42');
        $salida = $this->checada($empleado, 'check_out', '2026-12-01 16:00:05', ['verification_status' => 'manually_approved']);
        $this->checada($empleado, 'check_out', '2026-12-01 18:00:00');

        $dia = $this->dia($empleado, '2026-12-01');

        $this->assertSame($this->disponible($entrada), $dia['foto_entrada']);
        $this->assertSame($this->disponible($salida), $dia['foto_salida']);
    }

    #[DataProvider('ambitos')]
    public function test_sin_checada_en_ese_minuto_toma_la_primera_entrada_y_la_ultima_salida_del_dia(string $ambito): void
    {
        $empleado = $this->empleado($ambito);
        $this->registro($empleado, '2026-12-01', '2026-12-01 08:00:00', '2026-12-01 17:00:00');
        $entrada = $this->checada($empleado, 'check_in', '2026-12-01 07:00:00');
        $this->checada($empleado, 'check_in', '2026-12-01 07:30:00');
        $this->checada($empleado, 'check_out', '2026-12-01 15:00:00');
        $salida = $this->checada($empleado, 'check_out', '2026-12-01 16:00:00');

        $dia = $this->dia($empleado, '2026-12-01');

        $this->assertSame($this->disponible($entrada), $dia['foto_entrada']);
        $this->assertSame($this->disponible($salida), $dia['foto_salida']);
    }

    #[DataProvider('ambitos')]
    public function test_solo_checadas_validas(string $ambito): void
    {
        $empleado = $this->empleado($ambito);
        $this->registro($empleado, '2026-12-01', '2026-12-01 07:00:00', '2026-12-01 16:00:00');
        $this->checada($empleado, 'check_in', '2026-12-01 07:00:00', ['verification_status' => 'rejected']);
        $this->checada($empleado, 'check_out', '2026-12-01 16:00:00', ['verification_status' => 'low_confidence']);

        $dia = $this->dia($empleado, '2026-12-01');

        $this->assertNull($dia['foto_entrada']);
        $this->assertNull($dia['foto_salida']);
    }

    #[DataProvider('ambitos')]
    public function test_velador_toma_la_salida_de_madrugada(string $ambito): void
    {
        $empleado = $this->empleado($ambito);
        $this->registro($empleado, '2026-12-01', '2026-12-01 19:00:00', '2026-12-02 06:00:00');
        $this->checada($empleado, 'check_out', '2026-12-01 06:00:00'); // salida del turno anterior
        $entrada = $this->checada($empleado, 'check_in', '2026-12-01 19:00:00');
        $salida = $this->checada($empleado, 'check_out', '2026-12-02 06:00:00');

        $dia = $this->dia($empleado, '2026-12-01');

        $this->assertSame($this->disponible($entrada), $dia['foto_entrada']);
        $this->assertSame($this->disponible($salida), $dia['foto_salida']);
    }

    #[DataProvider('ambitos')]
    public function test_velador_sin_el_mismo_minuto_busca_en_la_fecha_de_la_salida(string $ambito): void
    {
        $empleado = $this->empleado($ambito);
        $this->registro($empleado, '2026-12-01', '2026-12-01 19:00:00', '2026-12-02 06:00:00');
        $this->checada($empleado, 'check_out', '2026-12-01 06:00:00');
        $salida = $this->checada($empleado, 'check_out', '2026-12-02 06:07:00');

        $this->assertSame($this->disponible($salida), $this->dia($empleado, '2026-12-01')['foto_salida']);
    }

    #[DataProvider('ambitos')]
    public function test_la_salida_por_doble_toque_no_lleva_foto(string $ambito): void
    {
        $empleado = $this->empleado($ambito);
        $this->registro($empleado, '2026-12-01', '2026-12-01 06:50:00', '2026-12-01 06:50:40');
        $this->checada($empleado, 'check_in', '2026-12-01 06:50:00');
        $this->checada($empleado, 'check_out', '2026-12-01 06:50:40');

        $dia = $this->dia($empleado, '2026-12-01');

        $this->assertNotNull($dia['foto_entrada']);
        $this->assertNull($dia['foto_salida']);
    }

    #[DataProvider('ambitos')]
    public function test_foto_vencida_y_sin_foto(string $ambito): void
    {
        $vencido = $this->empleado($ambito);
        $this->registro($vencido, '2026-12-01', '2026-12-01 07:00:00', '2026-12-01 16:00:00');
        $vieja = $this->checada($vencido, 'check_in', '2026-12-01 07:00:00', [
            // Borrada con el plazo anterior de 90 días: sigue diciendo «vencida» con el mínimo de 5 años.
            'evidence_photo_path' => null, 'created_at' => now()->subDays(100),
        ]);
        $this->checada($vencido, 'check_out', '2026-12-01 16:00:00', ['evidence_photo_path' => null]);

        $excel = $this->empleado($ambito);
        $this->registro($excel, '2026-12-01', '2026-12-01 07:00:00', '2026-12-01 16:00:00');

        $dia = $this->dia($vencido, '2026-12-01');
        $this->assertSame(['id' => $vieja->id, 'estado' => 'vencida'], $dia['foto_entrada']);
        $this->assertNull($dia['foto_salida']);

        $dia = $this->dia($excel, '2026-12-01');
        $this->assertArrayHasKey('foto_entrada', $dia);
        $this->assertNull($dia['foto_entrada']);
        $this->assertNull($dia['foto_salida']);
    }

    // ── Acceso ───────────────────────────────────────────

    public function test_rh_sin_acceso_a_la_empresa(): void
    {
        $empleado = $this->empleado('rh', $this->empresaAjena());
        $this->registro($empleado, '2026-12-01', '2026-12-01 07:00:00', '2026-12-01 16:00:00');
        $check = $this->checada($empleado, 'check_in', '2026-12-01 07:00:00');

        $dia = $this->dia($empleado, '2026-12-01');

        $this->assertSame(['id' => null, 'estado' => 'sin_acceso'], $dia['foto_entrada']);
        // No se dice si hubo o no checada: toda hora de ese empleado va igual.
        $this->assertSame(['id' => null, 'estado' => 'sin_acceso'], $dia['foto_salida']);
        $this->assertSame('9:00', $dia['horas']);
        $this->assertSame([['id' => $check->id, 'uri' => null]], $this->miniaturas('rh', [$check->id]));
    }

    public function test_sf_sin_acceso_a_la_empresa(): void
    {
        $ajena = $this->empresaAjena();
        $empleado = $this->empleado('sf', $ajena);
        $this->registro($empleado, '2026-12-01', '2026-12-01 07:00:00', null);
        $check = $this->checada($empleado, 'check_in', '2026-12-01 07:00:00');

        $this->getJson($this->urlReporte('sf', '2026-12-01', '2026-12-01', $ajena))->assertForbidden();
        $this->assertSame([['id' => $check->id, 'uri' => null]], $this->miniaturas('sf', [$check->id]));
    }

    #[DataProvider('ambitos')]
    public function test_con_el_acceso_desactivado_no_hay_fotos(string $ambito): void
    {
        $empleado = $this->empleado($ambito);
        $this->registro($empleado, '2026-12-01', '2026-12-01 07:00:00', null);
        $check = $this->checada($empleado, 'check_in', '2026-12-01 07:00:00');
        UserEnterpriseAccess::where('user_id', $this->user->id)->update(['is_active' => false]);

        if ($ambito === 'sf') {
            $this->getJson($this->urlReporte('sf', '2026-12-01', '2026-12-01'))->assertForbidden();
        } else {
            $this->assertSame('sin_acceso', $this->dia($empleado, '2026-12-01')['foto_entrada']['estado']);
        }
        $this->assertSame([['id' => $check->id, 'uri' => null]], $this->miniaturas($ambito, [$check->id]));
    }

    // ── Miniaturas ───────────────────────────────────────

    #[DataProvider('ambitos')]
    public function test_miniaturas_devuelven_data_uri(string $ambito): void
    {
        $empleado = $this->empleado($ambito);
        $uno = $this->checada($empleado, 'check_in', '2026-12-01 07:00:00');
        $dos = $this->checada($empleado, 'check_out', '2026-12-01 16:00:00', ['verification_status' => 'manually_approved']);
        $baja = $this->empleado($ambito);
        $deBaja = $this->checada($baja, 'check_in', '2026-12-01 07:00:00');
        $baja->delete();

        $data = $this->miniaturas($ambito, [$dos->id, $uno->id, $deBaja->id]);

        // Biometría: ni el navegador ni un intermediario deben guardarlas.
        $this->getJson(($ambito === 'sf' ? self::SF : self::RH) . '/fotos-miniatura?ids=' . $uno->id)
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->assertSame([$dos->id, $uno->id, $deBaja->id], array_column($data, 'id'));
        foreach ($data as $foto) {
            $this->assertStringStartsWith('data:image/jpeg;base64,', (string) $foto['uri']);
        }
        $imagen = imagecreatefromstring(base64_decode(Str::after($data[0]['uri'], 'base64,')));
        $this->assertSame(96, imagesx($imagen));
    }

    #[DataProvider('ambitos')]
    public function test_miniaturas_no_sueltan_fotos_no_validas_inexistentes_ni_ajenas(string $ambito): void
    {
        $empleado = $this->empleado($ambito);
        $ids = [];
        foreach (['pending', 'low_confidence', 'no_template', 'rejected'] as $i => $estado) {
            $ids[] = $this->checada($empleado, 'check_in', "2026-12-01 07:0{$i}:00", ['verification_status' => $estado])->id;
        }
        $ids[] = $this->checada($empleado, 'check_in', '2026-12-01 08:00:00', ['evidence_photo_path' => null])->id;
        $ids[] = $this->checada($empleado, 'check_in', '2026-12-01 09:00:00', ['evidence_photo_path' => 'evidencias/no-existe.jpg'])->id;
        $ids[] = $this->checada($this->empleado($ambito, $this->empresaAjena()), 'check_in', '2026-12-01 07:00:00')->id;
        $ids[] = 999999;

        $this->assertSame(
            array_map(fn (int $id) => ['id' => $id, 'uri' => null], $ids),
            $this->miniaturas($ambito, $ids),
        );
    }

    public function test_sf_no_suelta_la_foto_si_el_empleado_es_de_una_empresa_sin_acceso(): void
    {
        $ajeno = $this->empleado('sf', $this->empresaAjena());
        $cruzada = $this->checada($ajeno, 'check_in', '2026-12-01 07:00:00', ['enterprise_id' => $this->empresa->id]);
        $sinEmpleado = $this->checada($this->empleado('sf'), 'check_in', '2026-12-01 07:00:00', ['sf_employee_id' => null]);

        $this->assertSame(
            [['id' => $cruzada->id, 'uri' => null], ['id' => $sinEmpleado->id, 'uri' => null]],
            $this->miniaturas('sf', [$cruzada->id, $sinEmpleado->id]),
        );
    }

    #[DataProvider('ambitos')]
    public function test_miniaturas_validan_los_ids_en_espanol(string $ambito): void
    {
        $url = ($ambito === 'sf' ? self::SF : self::RH) . '/fotos-miniatura';

        $this->getJson($url . '?ids=' . implode(',', range(1, 101)))
            ->assertStatus(422)
            ->assertJsonPath('message', 'No se pueden pedir más de 100 fotos a la vez.');
        $this->getJson($url)->assertStatus(422)->assertJsonPath('message', 'Indica las fotos que quieres ver.');
        foreach (['1,abc', '1,,2', '0'] as $malos) {
            $this->getJson($url . '?ids=' . $malos)
                ->assertStatus(422)
                ->assertJsonPath('message', 'Los identificadores de foto deben ser números enteros.');
        }
        $this->assertCount(100, $this->miniaturas($ambito, range(1, 100)));
    }

    #[DataProvider('ambitos')]
    public function test_miniaturas_exigen_sesion(string $ambito): void
    {
        $this->app['auth']->forgetGuards();

        $this->getJson(($ambito === 'sf' ? self::SF : self::RH) . '/fotos-miniatura?ids=1')->assertUnauthorized();
    }

    // ── Rendimiento ──────────────────────────────────────

    #[DataProvider('ambitos')]
    public function test_sin_consultas_por_empleado(string $ambito): void
    {
        $crear = function () use ($ambito): void {
            $empleado = $this->empleado($ambito);
            $this->registro($empleado, '2026-12-01', '2026-12-01 07:00:00', '2026-12-01 16:00:00');
            $this->checada($empleado, 'check_in', '2026-12-01 07:00:00');
            $this->checada($empleado, 'check_out', '2026-12-01 16:00:00');
        };
        $tabla = $ambito === 'sf' ? 'sf_field_checks' : 'time_clock_checks';
        $url = $this->urlReporte($ambito, '2026-12-01', '2026-12-01');

        $consultas = function () use ($url, $tabla): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson($url)->assertOk();
            $hechas = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();

            return [count($hechas), count(array_filter($hechas, fn (string $sql) => str_contains($sql, $tabla)))];
        };

        $crear();
        $crear();
        [$conDos, $aChecadas] = $consultas();
        $this->assertSame(1, $aChecadas);

        for ($i = 0; $i < 18; $i++) {
            $crear();
        }

        $this->assertSame([$conDos, 1], $consultas());
    }
}
