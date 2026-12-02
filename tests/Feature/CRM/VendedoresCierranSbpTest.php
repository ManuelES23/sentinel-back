<?php

namespace Tests\Feature\CRM;

use App\Models\Application;
use App\Models\CRM\CrmConfiguracionComercial;
use App\Models\CRM\CrmOportunidad;
use App\Models\CRM\CrmVendedor;
use App\Models\Enterprise;
use App\Models\Submodule;
use App\Models\User;
use App\Models\UserApplicationAccess;
use App\Models\UserEnterpriseAccess;
use App\Models\UserModuleAccess;
use App\Models\UserSubmoduleAccess;
use App\Models\UserSubmodulePermission;
use App\Services\CRM\CrmPerfilPermisosService;
use App\Services\CRM\DeduccionRolesCrm;
use App\Support\PermisoSubmodulo;
use Database\Seeders\CrmPermisosSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\Concerns\CreatesCrmFixtures;
use Tests\TestCase;

/**
 * Con la cartera por vendedor encendida (Splendid by Porvenir), el vendedor
 * cierra sus oportunidades: Vende incluye `oportunidades.cerrar` y una
 * migración lo concede a quienes ya venden. En las demás empresas no cambia.
 */
class VendedoresCierranSbpTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCrmFixtures;

    private const MIGRACION = 'database/migrations/2026_12_02_110000_grant_crm_cerrar_vendedores_sbp.php';

    private Enterprise $sbp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCrmFixtures();
        $this->sbp = Enterprise::create([
            'name' => 'Splendid by Porvenir',
            'slug' => 'splendidbyporvenir',
            'description' => 'Empresa de prueba para la migración',
            'is_active' => true,
        ]);
        (new CrmPermisosSeeder())->run();
    }

    // ── Auxiliares ────────────────────────────────────────────────────────

    private function encender(Enterprise $empresa): void
    {
        CrmConfiguracionComercial::paraEmpresa($empresa->id)->update(['clientes_por_vendedor' => true]);
    }

    private function usuario(Enterprise $empresa): User
    {
        $usuario = User::factory()->create();
        UserEnterpriseAccess::create([
            'user_id' => $usuario->id,
            'enterprise_id' => $empresa->id,
            'is_active' => true,
            'granted_at' => now(),
        ]);

        return $usuario;
    }

    private function ficha(Enterprise $empresa, ?User $usuario, bool $activo = true): CrmVendedor
    {
        return CrmVendedor::create([
            'empresa_id' => $empresa->id,
            'user_id' => $usuario?->id,
            'nombre' => $usuario?->name ?? 'Sin usuario',
            'email' => $usuario?->email ?? 'sin-usuario-'.uniqid().'@example.com',
            'activo' => $activo,
        ]);
    }

    private function puedeCerrar(User $usuario, Enterprise $empresa): bool
    {
        return PermisoSubmodulo::tiene($usuario->id, $empresa->id, 'crm', 'oportunidades', 'oportunidades', 'cerrar');
    }

    private function aplicarRoles(User $usuario, Enterprise $empresa, array $roles): void
    {
        (new CrmPerfilPermisosService())->aplicarRoles($usuario, $empresa, $roles);
    }

    private function deducir(User $usuario, Enterprise $empresa): array
    {
        return (new DeduccionRolesCrm())->dePersona($usuario, $empresa);
    }

    private function migrar(): void
    {
        (require base_path(self::MIGRACION))->up();
    }

    private function submoduloOportunidades(Enterprise $empresa): Submodule
    {
        return PermisoSubmodulo::submodulo($empresa->id, 'crm', 'oportunidades', 'oportunidades');
    }

    // ── Definiciones y perfiles ───────────────────────────────────────────

    public function test_vende_incluye_cerrar_con_interruptor(): void
    {
        $cerrarEn = fn (array $d) => in_array('cerrar', $d['oportunidades']['oportunidades'], true);

        $this->assertFalse($cerrarEn(CrmPerfilPermisosService::definicionRoles(['vende'], $this->sbp->id)));
        $this->assertFalse($cerrarEn(CrmPerfilPermisosService::definiciones($this->sbp->id)['vendedor']));

        $this->encender($this->sbp);

        $this->assertTrue($cerrarEn(CrmPerfilPermisosService::definicionRoles(['vende'], $this->sbp->id)));
        $this->assertTrue($cerrarEn(CrmPerfilPermisosService::definiciones($this->sbp->id)['vendedor']));
        $this->assertFalse($cerrarEn(CrmPerfilPermisosService::definicionRoles(['vende'])));
        $this->assertFalse($cerrarEn(CrmPerfilPermisosService::definicionRoles(['vende'], $this->enterprise->id)));
    }

    public function test_aplicar_roles_vende_concede_cerrar_en_sbp(): void
    {
        $this->encender($this->sbp);
        $enSbp = $this->usuario($this->sbp);
        $enOtra = $this->usuario($this->enterprise);

        $this->aplicarRoles($enSbp, $this->sbp, ['vende']);
        $this->aplicarRoles($enOtra, $this->enterprise, ['vende']);

        $this->assertTrue($this->puedeCerrar($enSbp, $this->sbp));
        $this->assertFalse($this->puedeCerrar($enOtra, $this->enterprise));
    }

    public function test_aplicar_perfil_vendedor_no_revoca_cerrar_en_sbp(): void
    {
        $this->encender($this->sbp);
        $usuario = $this->usuario($this->sbp);
        $perfiles = new CrmPerfilPermisosService();

        $perfiles->aplicar($usuario, $this->sbp, 'vendedor');
        $this->assertTrue($this->puedeCerrar($usuario, $this->sbp));

        $perfiles->aplicar($usuario, $this->sbp, 'vendedor');
        $this->assertTrue($this->puedeCerrar($usuario, $this->sbp));
    }

    // ── Deducción ─────────────────────────────────────────────────────────

    public function test_deduccion_no_marca_ajustado(): void
    {
        $this->encender($this->sbp);
        $usuario = $this->usuario($this->sbp);
        $this->ficha($this->sbp, $usuario);
        $this->aplicarRoles($usuario, $this->sbp, ['vende']);

        $r = $this->deducir($usuario, $this->sbp);

        $this->assertSame(['vende' => true, 'gerencia' => false, 'catalogos' => false], $r['roles']);
        $this->assertFalse($r['ajustado']);
    }

    /** Vendedor aplicado antes del interruptor: tras la migración queda limpio. */
    public function test_vendedor_existente_queda_limpio_tras_la_migracion(): void
    {
        $usuario = $this->usuario($this->sbp);
        $this->ficha($this->sbp, $usuario);
        $this->aplicarRoles($usuario, $this->sbp, ['vende']);
        $this->assertFalse($this->puedeCerrar($usuario, $this->sbp));

        $this->encender($this->sbp);
        $this->migrar();

        $this->assertTrue($this->puedeCerrar($usuario, $this->sbp));
        $r = $this->deducir($usuario, $this->sbp);
        $this->assertSame(['vende' => true, 'gerencia' => false, 'catalogos' => false], $r['roles']);
        $this->assertFalse($r['ajustado']);
    }

    /** Perfil Vendedor sin ficha: la migración no lo toca y no debe volverse «ajustado». */
    public function test_perfil_vendedor_sin_ficha_sigue_avisando_falta_ficha(): void
    {
        $anterior = $this->usuario($this->sbp);
        $this->aplicarRoles($anterior, $this->sbp, ['vende']);
        $this->encender($this->sbp);
        $this->migrar();
        $nuevo = $this->usuario($this->sbp);
        $this->aplicarRoles($nuevo, $this->sbp, ['vende']);

        foreach ([$anterior, $nuevo] as $usuario) {
            $r = $this->deducir($usuario, $this->sbp);
            $this->assertFalse($r['ajustado']);
            $this->assertSame('falta_ficha', $r['aviso']);
        }
    }

    // ── Migración ─────────────────────────────────────────────────────────

    public function test_migracion_concede_a_vendedores_activos_sbp(): void
    {
        $activo = $this->usuario($this->sbp);
        $inactivo = $this->usuario($this->sbp);
        $sinFicha = $this->usuario($this->sbp);
        $deOtra = $this->usuario($this->enterprise);
        $this->ficha($this->sbp, $activo);
        $this->ficha($this->sbp, $inactivo, false);
        $this->ficha($this->sbp, null);
        $this->ficha($this->enterprise, $deOtra);
        foreach ([$activo, $inactivo, $sinFicha] as $usuario) {
            $this->aplicarRoles($usuario, $this->sbp, ['vende']);
        }
        $this->aplicarRoles($deOtra, $this->enterprise, ['vende']);
        $this->encender($this->sbp);

        $this->migrar();
        $this->migrar();

        $this->assertTrue($this->puedeCerrar($activo, $this->sbp));
        $this->assertFalse($this->puedeCerrar($inactivo, $this->sbp));
        $this->assertFalse($this->puedeCerrar($sinFicha, $this->sbp));
        $this->assertFalse($this->puedeCerrar($deOtra, $this->enterprise));
        $submodulo = $this->submoduloOportunidades($this->sbp);
        $this->assertSame(1, UserSubmodulePermission::where('user_id', $activo->id)
            ->where('submodule_id', $submodulo->id)
            ->whereHas('permissionType', fn ($q) => $q->where('slug', 'cerrar'))
            ->count());
    }

    public function test_migracion_crea_los_accesos_que_faltan(): void
    {
        $usuario = $this->usuario($this->sbp);
        $this->ficha($this->sbp, $usuario);

        $this->migrar();
        $this->migrar();

        $submodulo = $this->submoduloOportunidades($this->sbp);
        $appId = Application::where('enterprise_id', $this->sbp->id)->where('slug', 'crm')->value('id');
        $accesos = [
            UserApplicationAccess::where('user_id', $usuario->id)->where('application_id', $appId),
            UserModuleAccess::where('user_id', $usuario->id)->where('module_id', $submodulo->module_id),
            UserSubmoduleAccess::where('user_id', $usuario->id)->where('submodule_id', $submodulo->id),
        ];
        foreach ($accesos as $acceso) {
            $this->assertSame([true], $acceso->get()->pluck('is_active')->all());
        }
        $this->assertTrue($this->puedeCerrar($usuario, $this->sbp));
    }

    /** Un acceso apagado a propósito no se vuelve a encender. */
    public function test_migracion_no_reactiva_accesos_apagados(): void
    {
        $usuario = $this->usuario($this->sbp);
        $this->ficha($this->sbp, $usuario);
        $this->aplicarRoles($usuario, $this->sbp, []);

        $this->migrar();

        $this->assertFalse((bool) UserApplicationAccess::where('user_id', $usuario->id)->value('is_active'));
        $submodulo = $this->submoduloOportunidades($this->sbp);
        $this->assertFalse((bool) UserSubmoduleAccess::where('user_id', $usuario->id)
            ->where('submodule_id', $submodulo->id)->value('is_active'));
    }

    // ── Orden de las migraciones ──────────────────────────────────────────

    /** Migraciones que toman `oportunidades.cerrar` como señal de gerencia. */
    private const PREVIAS = [
        '2026_10_09_100000_add_crm_oportunidades_equipo_permission',
        '2026_10_11_100000_add_crm_agenda_equipo_permission',
        '2026_10_30_100400_add_crm_etiquetas_y_cobro_permisos',
    ];

    private function vendedorSinAccesos(): User
    {
        $usuario = $this->usuario($this->sbp);
        $this->ficha($this->sbp, $usuario);

        return $usuario;
    }

    /** Corre la migración esperando que se niegue sin escribir nada; devuelve su mensaje. */
    private function migracionRechazada(User $vendedor): string
    {
        try {
            $this->migrar();
        } catch (RuntimeException $e) {
            $this->assertSame(0, UserSubmodulePermission::where('user_id', $vendedor->id)->count());
            $this->assertSame(0, UserApplicationAccess::where('user_id', $vendedor->id)->count());
            $this->assertSame(0, UserModuleAccess::where('user_id', $vendedor->id)->count());
            $this->assertSame(0, UserSubmoduleAccess::where('user_id', $vendedor->id)->count());

            return $e->getMessage();
        }

        $this->fail('La migración debió negarse a conceder.');
    }

    public function test_migracion_exige_cada_migracion_anterior(): void
    {
        $vendedor = $this->vendedorSinAccesos();

        foreach (self::PREVIAS as $previa) {
            $fila = (array) DB::table('migrations')->where('migration', $previa)->first();
            $this->assertNotEmpty($fila, "Falta {$previa} en la tabla migrations de pruebas.");
            DB::table('migrations')->where('migration', $previa)->delete();

            $mensaje = $this->migracionRechazada($vendedor);

            $this->assertStringContainsString($previa, $mensaje);
            foreach (array_diff(self::PREVIAS, [$previa]) as $presente) {
                $this->assertStringNotContainsString($presente, $mensaje);
            }
            DB::table('migrations')->insert($fila);
        }

        $this->migrar();
        $this->assertTrue($this->puedeCerrar($vendedor, $this->sbp));
    }

    public function test_migracion_lista_todas_las_que_faltan(): void
    {
        $vendedor = $this->vendedorSinAccesos();
        DB::table('migrations')->whereIn('migration', self::PREVIAS)->delete();

        $mensaje = $this->migracionRechazada($vendedor);

        foreach (self::PREVIAS as $previa) {
            $this->assertStringContainsString($previa, $mensaje);
        }
    }

    public function test_migracion_exige_la_columna_del_interruptor(): void
    {
        $vendedor = $this->vendedorSinAccesos();
        Schema::table('crm_configuraciones_comerciales', fn (Blueprint $table) => $table->dropColumn('clientes_por_vendedor'));

        $mensaje = $this->migracionRechazada($vendedor);

        $this->assertStringContainsString('2026_12_02_100000_add_clientes_por_vendedor_crm', $mensaje);
    }

    public function test_migracion_sin_sbp_no_exige_nada(): void
    {
        $this->sbp->update(['slug' => 'otra-sin-sbp']);
        DB::table('migrations')->whereIn('migration', self::PREVIAS)->delete();

        $this->migrar();

        $this->assertSame(0, UserSubmodulePermission::count());
    }

    // ── Punta a punta ─────────────────────────────────────────────────────

    public function test_vendedor_gana_su_oportunidad(): void
    {
        $usuario = $this->usuario($this->sbp);
        $ficha = $this->ficha($this->sbp, $usuario);
        $this->aplicarRoles($usuario, $this->sbp, ['vende']);
        $this->encender($this->sbp);
        $oportunidad = CrmOportunidad::create([
            'empresa_id' => $this->sbp->id, 'vendedor_id' => $ficha->id,
            'nombre' => 'Oportunidad', 'etapa' => 'negociacion',
        ]);
        Sanctum::actingAs($usuario);
        $ganar = fn () => $this->withHeaders($this->crmHeaders($this->sbp->id))->patchJson(
            "/api/crm/oportunidades/{$oportunidad->id}/cambiar-etapa",
            ['etapa' => 'cerrado_ganado', 'forzar' => true],
        );

        $ganar()->assertForbidden();

        $this->migrar();

        $ganar()->assertOk()->assertJsonPath('data.etapa', 'cerrado_ganado');
    }
}
