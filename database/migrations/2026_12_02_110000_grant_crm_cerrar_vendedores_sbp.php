<?php

use App\Support\CRM\EmpresasCrm;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Los vendedores de Splendid by Porvenir cierran sus oportunidades: concede
 * `oportunidades.cerrar` del CRM de SBP a cada usuario con ficha de vendedor
 * ACTIVA en SBP. Los vendedores nuevos lo reciben del rol Vende
 * (CrmPerfilPermisosService, con `clientes_por_vendedor` encendido).
 *
 * El permiso solo cuenta con acceso a la aplicación, al módulo y al submódulo:
 * se crean los que falten. Uno que ya existe apagado no se vuelve a encender.
 *
 * ORDEN: tres migraciones anteriores toman `oportunidades.cerrar` como señal
 * de gerencia (PREVIAS). Si corrieran después de esta (despliegue por --path),
 * darían a cada vendedor ver las oportunidades y la agenda de todos y el
 * permiso de cobro. Con SBP presente, si falta alguna de ellas o la columna
 * del interruptor (2026_12_02_100000), lanza y no escribe nada.
 *
 * Idempotente y desplegable por --path. Sin SBP o sin su CRM no hace nada.
 */
return new class extends Migration
{
    private const PREVIAS = [
        '2026_10_09_100000_add_crm_oportunidades_equipo_permission',
        '2026_10_11_100000_add_crm_agenda_equipo_permission',
        '2026_10_30_100400_add_crm_etiquetas_y_cobro_permisos',
    ];

    public function up(): void
    {
        if (! $this->hayEstructura()) {
            return;
        }

        $sbpId = EmpresasCrm::idPorSlug(EmpresasCrm::SLUG_SBP);
        if ($sbpId === null) {
            return;
        }

        $this->exigirMigracionesPrevias();

        $submodulo = DB::table('submodules')
            ->join('modules', 'modules.id', '=', 'submodules.module_id')
            ->join('applications', 'applications.id', '=', 'modules.application_id')
            ->where('applications.enterprise_id', $sbpId)
            ->where('applications.slug', 'crm')
            ->where('modules.slug', 'oportunidades')
            ->where('submodules.slug', 'oportunidades')
            ->select('submodules.id', 'modules.id as module_id', 'applications.id as application_id')
            ->first();

        if (! $submodulo) {
            return;
        }

        $vendedores = DB::table('crm_vendedores')
            ->where('empresa_id', $sbpId)
            ->where('activo', true)
            ->whereNotNull('user_id')
            ->orderBy('user_id')
            ->distinct()
            ->pluck('user_id');

        if ($vendedores->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($submodulo, $vendedores) {
            $ahora = now();
            $cerrarId = $this->tipoCerrar((int) $submodulo->id);

            foreach ($vendedores as $userId) {
                $this->crearAccesoSiFalta('user_application_access', ['user_id' => $userId, 'application_id' => $submodulo->application_id]);
                $this->crearAccesoSiFalta('user_module_access', ['user_id' => $userId, 'module_id' => $submodulo->module_id]);
                $this->crearAccesoSiFalta('user_submodule_access', ['user_id' => $userId, 'submodule_id' => $submodulo->id]);

                // updateOrInsert: quien ya vende tiene la fila revocada
                // (aplicar un perfil escribe todos los tipos del submódulo).
                DB::table('user_submodule_permissions')->updateOrInsert(
                    ['user_id' => $userId, 'submodule_id' => $submodulo->id, 'permission_type_id' => $cerrarId],
                    fn (bool $existe) => ['is_granted' => true, 'updated_at' => $ahora] + ($existe ? [] : ['created_at' => $ahora]),
                );
            }
        });
    }

    /**
     * No revoca nada: no se puede distinguir a quien ya tenía `cerrar` antes
     * (gerencia, o concedido a mano) de quien lo recibió aquí. Si hay que
     * quitarlo, se hace desde el panel, persona por persona.
     */
    public function down(): void
    {
    }

    /** @throws RuntimeException antes de escribir nada si falta algo (ver ORDEN arriba). */
    private function exigirMigracionesPrevias(): void
    {
        $corridas = DB::table(config('database.migrations.table', 'migrations'))
            ->whereIn('migration', self::PREVIAS)
            ->pluck('migration')
            ->all();
        $faltan = array_values(array_diff(self::PREVIAS, $corridas));

        if (! Schema::hasColumn('crm_configuraciones_comerciales', 'clientes_por_vendedor')) {
            $faltan[] = '2026_12_02_100000_add_clientes_por_vendedor_crm';
        }

        if ($faltan !== []) {
            throw new RuntimeException(
                'No se concedió «cerrar» a los vendedores de Splendid by Porvenir y no se cambió nada. '
                .'Corre primero estas migraciones y después vuelve a correr esta: '.implode(', ', $faltan).'.'
            );
        }
    }

    private function tipoCerrar(int $submoduloId): int
    {
        $id = DB::table('submodule_permission_types')
            ->where('submodule_id', $submoduloId)
            ->where('slug', 'cerrar')
            ->value('id');

        return (int) ($id ?? DB::table('submodule_permission_types')->insertGetId([
            'submodule_id' => $submoduloId,
            'slug' => 'cerrar',
            'name' => 'Cerrar oportunidad',
            'order' => 5,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }

    /** @param  array<string, int>  $llave */
    private function crearAccesoSiFalta(string $tabla, array $llave): void
    {
        if (DB::table($tabla)->where($llave)->exists()) {
            return;
        }

        $ahora = now();
        DB::table($tabla)->insert($llave + [
            'is_active' => true,
            'granted_at' => $ahora,
            'created_at' => $ahora,
            'updated_at' => $ahora,
        ]);
    }

    private function hayEstructura(): bool
    {
        foreach (['applications', 'modules', 'submodules', 'submodule_permission_types', 'user_submodule_permissions', 'user_application_access', 'user_module_access', 'user_submodule_access', 'crm_vendedores'] as $tabla) {
            if (! Schema::hasTable($tabla)) {
                return false;
            }
        }

        return true;
    }
};
