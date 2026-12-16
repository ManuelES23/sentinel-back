<?php

namespace Tests\Feature\Asistencia;

use App\Models\Application;
use App\Models\AsistenciaJornadaConfig;
use App\Models\Enterprise;
use App\Models\Module;
use App\Models\SfPositionGroup;
use App\Models\Submodule;
use App\Models\SubmodulePermissionType;
use App\Models\User;
use App\Models\UserEnterpriseAccess;
use App\Models\UserSubmodulePermission;
use App\Services\RH\ConfiguracionJornada;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesRhFixtures;
use Tests\Concerns\CreatesSfPersonalFixtures;
use Tests\TestCase;

class ConfiguracionJornadaTest extends TestCase
{
    use CreatesRhFixtures;
    use CreatesSfPersonalFixtures;
    use RefreshDatabase;

    private const SF = '/api/splendidfarms/administration/personal/asistencia/configuracion-jornada';

    private const RH = '/api/grupoesplendido/rh/asistencia/configuracion-jornada';

    public function test_sin_configuracion_devuelve_valores_por_omision(): void
    {
        [, $empresa] = $this->createAuthenticatedUserWithEnterprise();

        $this->getJson(self::SF . '?enterprise_id=' . $empresa->id)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.config.enterprise_id', $empresa->id)
            ->assertJsonPath('data.config.comida_minutos', null)
            ->assertJsonPath('data.config.umbral_comida_minutos', 360)
            ->assertJsonPath('data.config.jornada_minutos', 480)
            ->assertJsonPath('data.config.dias_jornada', [1, 2, 3, 4, 5, 6])
            ->assertJsonPath('data.grupos', [])
            ->assertJsonPath('data.puede_editar', false);

        $this->assertDatabaseCount('asistencia_jornada_configs', 0);
    }

    public function test_guarda_comida_general_y_por_grupo(): void
    {
        [$user, $empresa] = $this->createAuthenticatedUserWithEnterprise();
        $this->permisoSf($user, $empresa);
        $a = $this->grupo($empresa, 'A');
        $b = $this->grupo($empresa, 'B');
        $c = $this->grupo($empresa, 'C');
        $this->grupo($empresa, 'D', ['is_active' => false]);

        $this->putJson(self::SF, $this->cuerpo($empresa, [
            'grupos' => [
                ['id' => $a->id, 'comida_minutos' => 30],
                ['id' => $b->id, 'comida_minutos' => 0],
            ],
        ]))->assertOk()->assertJsonPath('data.puede_editar', true);

        $datos = $this->getJson(self::SF . '?enterprise_id=' . $empresa->id)->assertOk()->json('data');

        $this->assertSame(60, $datos['config']['comida_minutos']);
        $this->assertSame(
            [[$a->id, 'Grupo A', 30], [$b->id, 'Grupo B', 0], [$c->id, 'Grupo C', null]],
            array_map(fn ($g) => [$g['id'], $g['nombre'], $g['comida_minutos']], $datos['grupos'])
        );

        $this->putJson(self::SF, $this->cuerpo($empresa, [
            'grupos' => [
                ['id' => $a->id, 'comida_minutos' => null],
                ['id' => $b->id, 'comida_minutos' => 0],
            ],
        ]))->assertOk()
            ->assertJsonPath('data.grupos.0.comida_minutos', null)
            ->assertJsonPath('data.grupos.1.comida_minutos', 0);

        $this->assertDatabaseMissing('asistencia_jornada_grupos', ['sf_position_group_id' => $a->id]);
        $this->assertDatabaseCount('asistencia_jornada_grupos', 1);
        $this->assertDatabaseCount('asistencia_jornada_configs', 1);
    }

    /** Los ids de las filas no coinciden con los de los grupos: se borra por grupo. */
    public function test_grupos_reemplaza_por_grupo_y_sin_la_llave_no_los_toca(): void
    {
        [$user, $empresa] = $this->createAuthenticatedUserWithEnterprise();
        $this->permisoSf($user, $empresa);
        $a = $this->grupo($empresa, 'A');
        $this->grupo($empresa, 'B');
        $c = $this->grupo($empresa, 'C');

        $this->putJson(self::SF, $this->cuerpo($empresa, ['grupos' => [['id' => $c->id, 'comida_minutos' => 10]]]))->assertOk();
        $this->putJson(self::SF, $this->cuerpo($empresa, ['grupos' => [['id' => $a->id, 'comida_minutos' => 5]]]))->assertOk();

        $this->assertDatabaseMissing('asistencia_jornada_grupos', ['sf_position_group_id' => $c->id]);
        $this->assertDatabaseHas('asistencia_jornada_grupos', ['sf_position_group_id' => $a->id, 'comida_minutos' => 5]);

        $this->putJson(self::SF, $this->cuerpo($empresa))->assertOk();
        $this->assertDatabaseCount('asistencia_jornada_grupos', 1);

        $this->putJson(self::SF, $this->cuerpo($empresa, ['grupos' => []]))->assertOk();
        $this->assertDatabaseCount('asistencia_jornada_grupos', 0);
    }

    public function test_queda_en_bitacora(): void
    {
        [$user, $empresa] = $this->createAuthenticatedUserWithEnterprise();
        $this->permisoSf($user, $empresa);
        $a = $this->grupo($empresa, 'A');

        $this->putJson(self::SF, $this->cuerpo($empresa, ['grupos' => [['id' => $a->id, 'comida_minutos' => 30]]]))->assertOk();
        $this->putJson(self::SF, $this->cuerpo($empresa, ['grupos' => [['id' => $a->id, 'comida_minutos' => null]]]))->assertOk();

        $this->assertDatabaseHas('activity_logs', ['model' => 'AsistenciaJornadaConfig', 'action' => 'create', 'user_id' => $user->id]);
        $this->assertDatabaseHas('activity_logs', ['model' => 'AsistenciaJornadaGrupo', 'action' => 'create']);
        $this->assertDatabaseHas('activity_logs', ['model' => 'AsistenciaJornadaGrupo', 'action' => 'delete']);
    }

    public function test_sin_permiso_de_editar_no_guarda(): void
    {
        [$user, $empresa] = $this->createAuthenticatedUserWithEnterprise();
        // Permiso en otra empresa y permiso de solo ver en esta: ninguno abre.
        $this->otorgarPermisoEn($user, Enterprise::create($this->datosEmpresa('otra')), 'administration', 'personal', 'asistencia', 'edit');
        $this->otorgarPermisoEn($user, $empresa, 'administration', 'personal', 'asistencia', 'view');

        $this->putJson(self::SF, $this->cuerpo($empresa))
            ->assertForbidden()
            ->assertJsonPath('message', 'No tienes permiso para cambiar la configuración de jornada.');

        $this->assertDatabaseCount('asistencia_jornada_configs', 0);
    }

    public function test_sf_exige_acceso_a_la_empresa_aunque_tenga_permiso(): void
    {
        [$user] = $this->createAuthenticatedUserWithEnterprise();
        $ajena = Enterprise::create($this->datosEmpresa('ajena'));
        $this->permisoSf($user, $ajena);

        $this->getJson(self::SF . '?enterprise_id=' . $ajena->id)->assertForbidden();
        $this->putJson(self::SF, $this->cuerpo($ajena))->assertForbidden();
        $this->assertDatabaseCount('asistencia_jornada_configs', 0);
    }

    public function test_superadmin_con_acceso_puede_editar(): void
    {
        [$user, $empresa] = $this->createAuthenticatedUserWithEnterprise();
        $user->forceFill(['role' => 'superadmin'])->save();
        Sanctum::actingAs($user);

        $this->putJson(self::SF, $this->cuerpo($empresa))
            ->assertOk()
            ->assertJsonPath('data.puede_editar', true);
    }

    public function test_grupo_de_otra_empresa_da_422(): void
    {
        [$user, $empresa] = $this->createAuthenticatedUserWithEnterprise();
        $this->permisoSf($user, $empresa);
        $ajeno = $this->grupo(Enterprise::create($this->datosEmpresa('ajena')), 'A');

        $this->putJson(self::SF, $this->cuerpo($empresa, ['grupos' => [['id' => $ajeno->id, 'comida_minutos' => 30]]]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('grupos.0.id')
            ->assertJsonPath('message', 'El grupo de puesto no pertenece a esta empresa.');

        $this->assertDatabaseCount('asistencia_jornada_configs', 0);
        $this->assertDatabaseCount('asistencia_jornada_grupos', 0);
    }

    public function test_valida_rangos(): void
    {
        [$user, $empresa] = $this->createAuthenticatedUserWithEnterprise();
        $this->permisoSf($user, $empresa);
        $a = $this->grupo($empresa, 'A');

        $this->putJson(self::SF, $this->cuerpo($empresa, [
            'comida_minutos' => 241,
            'umbral_comida_minutos' => 1441,
            'jornada_minutos' => 0,
            'dias_jornada' => [1, 1, 8],
            'grupos' => [['id' => $a->id, 'comida_minutos' => 241], ['id' => $a->id, 'comida_minutos' => 10]],
        ]))->assertUnprocessable()
            ->assertJsonPath('message', 'El campo comida general debe estar entre 0 y 240.')
            ->assertJsonValidationErrors([
            'comida_minutos', 'umbral_comida_minutos', 'jornada_minutos',
            'dias_jornada.0', 'dias_jornada.2', 'grupos.0.id', 'grupos.0.comida_minutos',
        ]);

        // Sin días de jornada y sin comida son configuraciones válidas.
        $this->putJson(self::SF, $this->cuerpo($empresa, ['comida_minutos' => null, 'dias_jornada' => []]))
            ->assertOk()
            ->assertJsonPath('data.config.comida_minutos', null)
            ->assertJsonPath('data.config.dias_jornada', []);
    }

    public function test_los_errores_422_salen_en_espanol(): void
    {
        [$user, $empresa] = $this->createAuthenticatedUserWithEnterprise();
        $this->permisoSf($user, $empresa);
        $ajeno = $this->grupo(Enterprise::create($this->datosEmpresa('ajena')), 'A');
        $propio = $this->grupo($empresa, 'A');

        $errores = fn (array $cuerpo) => array_map(
            fn (array $mensajes) => $mensajes[0],
            $this->putJson(self::SF, $cuerpo)->assertUnprocessable()->json('errors')
        );

        $this->assertSame(
            ['enterprise_id' => 'El campo empresa es obligatorio.'],
            $errores([])
        );
        $this->assertSame(
            ['enterprise_id' => 'La empresa no existe.'],
            $errores(['enterprise_id' => 999999])
        );
        $this->assertSame([
            'comida_minutos' => 'Falta el campo comida general.',
            'umbral_comida_minutos' => 'El campo umbral de comida es obligatorio.',
            'jornada_minutos' => 'El campo jornada es obligatorio.',
            'dias_jornada' => 'Falta el campo días de la jornada.',
        ], $errores(['enterprise_id' => $empresa->id]));
        $this->assertSame([
            'comida_minutos' => 'El campo comida general debe ser un número entero.',
            'dias_jornada' => 'El campo días de la jornada debe ser una lista.',
            'grupos' => 'El campo grupos de puesto debe ser una lista.',
        ], $errores($this->cuerpo($empresa, ['comida_minutos' => 'x', 'dias_jornada' => 'x', 'grupos' => 'x'])));
        $this->assertSame([
            'umbral_comida_minutos' => 'El campo umbral de comida debe estar entre 0 y 1440.',
            'dias_jornada.0' => 'El campo día de la jornada está repetido.',
            'dias_jornada.1' => 'El campo día de la jornada está repetido.',
            'grupos.0.id' => 'El grupo de puesto no pertenece a esta empresa.',
            'grupos.1.id' => 'El campo grupo de puesto está repetido.',
            'grupos.2.id' => 'El campo grupo de puesto está repetido.',
            'grupos.1.comida_minutos' => 'El campo comida del grupo debe estar entre 0 y 240.',
        ], $errores($this->cuerpo($empresa, [
            'umbral_comida_minutos' => -1,
            'dias_jornada' => [1, 1],
            'grupos' => [
                ['id' => $ajeno->id],
                ['id' => $propio->id, 'comida_minutos' => 999],
                ['id' => $propio->id],
            ],
        ])));

        // El resumen tampoco agrega «(and N more errors)».
        $this->putJson(self::SF, ['enterprise_id' => $empresa->id])
            ->assertJsonPath('message', 'Falta el campo comida general.');
    }

    public function test_rh_lista_solo_empresas_con_acceso_y_exige_acceso_a_la_pedida(): void
    {
        [$user, $empresa] = $this->createAuthenticatedRhUser(['name' => 'B con acceso']);
        $segunda = Enterprise::create($this->datosEmpresa('segunda', 'A con acceso'));
        $inactiva = Enterprise::create($this->datosEmpresa('inactiva'));
        $ajena = Enterprise::create($this->datosEmpresa('ajena'));
        UserEnterpriseAccess::create(['user_id' => $user->id, 'enterprise_id' => $segunda->id, 'is_active' => true]);
        UserEnterpriseAccess::create(['user_id' => $user->id, 'enterprise_id' => $inactiva->id, 'is_active' => false]);

        $this->getJson(self::RH . '?enterprise_id=' . $ajena->id)->assertForbidden();
        $this->getJson(self::RH . '?enterprise_id=' . $inactiva->id)->assertForbidden();

        $respuesta = $this->getJson(self::RH . '?enterprise_id=' . $empresa->id)
            ->assertOk()
            ->assertJsonPath('data.puede_editar', false)
            ->assertJsonMissingPath('data.grupos');

        $this->assertSame(
            [['id' => $segunda->id, 'name' => 'A con acceso'], ['id' => $empresa->id, 'name' => 'B con acceso']],
            $respuesta->json('data.empresas')
        );
    }

    public function test_rh_edita_con_el_permiso_de_la_empresa_corporativa(): void
    {
        [$user, $empresa] = $this->createAuthenticatedRhUser();
        $corporativo = Enterprise::create($this->datosEmpresa('grupoesplendido'));

        // El permiso en la propia empresa no cuenta: manda el corporativo.
        $this->otorgarPermisoEn($user, $empresa, 'rh', 'asistencia', 'registros', 'edit');
        $this->putJson(self::RH, $this->cuerpo($empresa))->assertForbidden();

        $this->otorgarPermisoEn($user, $corporativo, 'rh', 'asistencia', 'registros', 'edit');
        $this->putJson(self::RH, $this->cuerpo($empresa))
            ->assertOk()
            ->assertJsonPath('data.puede_editar', true)
            ->assertJsonPath('data.config.comida_minutos', 60);

        $this->assertDatabaseHas('asistencia_jornada_configs', ['enterprise_id' => $empresa->id, 'ambito' => 'rh']);
    }

    public function test_cada_pantalla_guarda_lo_suyo(): void
    {
        [$user, $empresa] = $this->createAuthenticatedUserWithEnterprise();
        $this->permisoSf($user, $empresa);
        $corporativo = Enterprise::create($this->datosEmpresa('grupoesplendido'));
        $this->otorgarPermisoEn($user, $corporativo, 'rh', 'asistencia', 'registros', 'edit');

        $this->putJson(self::SF, $this->cuerpo($empresa, ['comida_minutos' => 30]))->assertOk();
        $this->putJson(self::RH, $this->cuerpo($empresa, ['comida_minutos' => 45]))->assertOk();

        $this->getJson(self::SF . '?enterprise_id=' . $empresa->id)->assertJsonPath('data.config.comida_minutos', 30);
        $this->getJson(self::RH . '?enterprise_id=' . $empresa->id)->assertJsonPath('data.config.comida_minutos', 45);
        $this->assertDatabaseCount('asistencia_jornada_configs', 2);
    }

    public function test_servicio_para_varias_y_comida_de_grupo(): void
    {
        $con = Enterprise::create($this->datosEmpresa('con'));
        $sin = Enterprise::create($this->datosEmpresa('sin'));
        $a = $this->grupo($con, 'A');
        $b = $this->grupo($con, 'B');
        $ajeno = $this->grupo($sin, 'A');
        $servicio = app(ConfiguracionJornada::class);

        // Aunque alguien se salte la validación, un grupo ajeno no se guarda.
        $servicio->guardar($con->id, 'sf', [
            'comida_minutos' => 60,
            'umbral_comida_minutos' => 300,
            'jornada_minutos' => 450,
            'dias_jornada' => [1, 2],
            'grupos' => [['id' => $a->id, 'comida_minutos' => 0], ['id' => $ajeno->id, 'comida_minutos' => 15]],
        ]);
        $this->assertDatabaseCount('asistencia_jornada_grupos', 1);

        $configs = $servicio->paraVarias([$con->id, $sin->id], 'sf');

        $this->assertSame([$con->id, $sin->id], array_keys($configs));
        $this->assertSame(450, $configs[$con->id]->jornada_minutos);
        $this->assertSame([1, 2], $configs[$con->id]->dias_jornada);
        $this->assertInstanceOf(AsistenciaJornadaConfig::class, $configs[$sin->id]);
        $this->assertFalse($configs[$sin->id]->exists);
        $this->assertSame(480, $configs[$sin->id]->jornada_minutos);
        $this->assertTrue($configs[$sin->id]->relationLoaded('grupos'));
        $this->assertCount(0, $configs[$sin->id]->grupos);

        $this->assertSame(0, $servicio->comidaDeGrupo($configs[$con->id], $a->id));
        $this->assertSame(60, $servicio->comidaDeGrupo($configs[$con->id], $b->id));
        $this->assertSame(60, $servicio->comidaDeGrupo($configs[$con->id], null));
        $this->assertNull($servicio->comidaDeGrupo($configs[$sin->id], $ajeno->id));
        $this->assertFalse($servicio->para($con->id, 'rh')->exists);
    }

    private function cuerpo(Enterprise $empresa, array $cambios = []): array
    {
        return array_merge([
            'enterprise_id' => $empresa->id,
            'comida_minutos' => 60,
            'umbral_comida_minutos' => 360,
            'jornada_minutos' => 480,
            'dias_jornada' => [1, 2, 3, 4, 5, 6],
        ], $cambios);
    }

    private function datosEmpresa(string $slug, ?string $nombre = null): array
    {
        return ['name' => $nombre ?? Str::headline($slug), 'slug' => $slug, 'description' => $slug, 'is_active' => true];
    }

    private function grupo(Enterprise $empresa, string $codigo, array $cambios = []): SfPositionGroup
    {
        return SfPositionGroup::create(array_merge([
            'enterprise_id' => $empresa->id, 'code' => $codigo, 'salary' => 300, 'is_active' => true,
        ], $cambios));
    }

    private function permisoSf(User $user, Enterprise $empresa): void
    {
        $this->otorgarPermisoEn($user, $empresa, 'administration', 'personal', 'asistencia', 'edit');
    }

    /** Equivalente de CreatesComprasFixtures::otorgarPermiso con la empresa explícita. */
    private function otorgarPermisoEn(User $user, Enterprise $empresa, string $app, string $modulo, string $sub, string $slug): void
    {
        $aplicacion = Application::firstOrCreate(
            ['enterprise_id' => $empresa->id, 'slug' => $app],
            ['name' => Str::headline($app), 'path' => "/{$empresa->slug}/$app", 'description' => $app],
        );
        $mod = Module::firstOrCreate(['application_id' => $aplicacion->id, 'slug' => $modulo], ['name' => Str::headline($modulo)]);
        $submodulo = Submodule::firstOrCreate(['module_id' => $mod->id, 'slug' => $sub], ['name' => Str::headline($sub)]);
        $tipo = SubmodulePermissionType::firstOrCreate(
            ['submodule_id' => $submodulo->id, 'slug' => $slug],
            ['name' => Str::headline($slug), 'is_active' => true],
        );

        UserSubmodulePermission::create([
            'user_id' => $user->id,
            'submodule_id' => $submodulo->id,
            'permission_type_id' => $tipo->id,
            'is_granted' => true,
        ]);
    }
}
