<?php

namespace Tests\Feature\CRM;

use App\Models\CRM\CrmConfiguracionComercial;
use App\Models\Enterprise;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesCrmFixtures;
use Tests\TestCase;

/**
 * Interruptor por empresa `clientes_por_vendedor` (cartera por vendedor,
 * solo Splendid by Porvenir). Nace apagado y solo una migración lo enciende.
 */
class ClientesPorVendedorInterruptorTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCrmFixtures;

    private const CONFIG_URL = '/api/crm/configuracion-comercial';

    private const MIGRACION = 'database/migrations/2026_12_02_100000_add_clientes_por_vendedor_crm.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCrmFixtures();
        Sanctum::actingAs($this->actingUser);
    }

    public function test_por_defecto_esta_apagado(): void
    {
        $this->assertFalse(CrmConfiguracionComercial::clientesPorVendedor($this->enterprise->id));

        $this->withHeaders($this->crmHeaders())->getJson(self::CONFIG_URL)
            ->assertOk()
            ->assertJsonPath('data.clientes_por_vendedor', false);
    }

    public function test_se_expone_encendido(): void
    {
        CrmConfiguracionComercial::paraEmpresa($this->enterprise->id)->update(['clientes_por_vendedor' => true]);

        $this->assertTrue(CrmConfiguracionComercial::clientesPorVendedor($this->enterprise->id));

        $this->withHeaders($this->crmHeaders())->getJson(self::CONFIG_URL)
            ->assertOk()
            ->assertJsonPath('data.clientes_por_vendedor', true);
    }

    public function test_put_no_lo_cambia(): void
    {
        $this->otorgarPermisosCrm('catalogos', 'configuracion-comercial', ['editar']);

        $this->withHeaders($this->crmHeaders())
            ->putJson(self::CONFIG_URL, ['clientes_por_vendedor' => true, 'moneda' => 'MXN'])
            ->assertOk();

        $this->assertFalse(CrmConfiguracionComercial::clientesPorVendedor($this->enterprise->id));
    }

    public function test_migracion_lo_enciende_solo_en_sbp(): void
    {
        $sbp = Enterprise::create([
            'name' => 'Splendid by Porvenir',
            'slug' => 'splendidbyporvenir',
            'description' => 'Empresa de prueba para la migración',
            'is_active' => true,
        ]);

        (require base_path(self::MIGRACION))->up();
        (require base_path(self::MIGRACION))->up();

        $this->assertTrue(CrmConfiguracionComercial::clientesPorVendedor($sbp->id));
        $this->assertFalse(CrmConfiguracionComercial::clientesPorVendedor($this->enterprise->id));
        $this->assertSame(1, CrmConfiguracionComercial::where('empresa_id', $sbp->id)->count());
    }

    /**
     * Ventana de despliegue: código nuevo y columna todavía sin crear. MySQL
     * rechaza toda consulta que la nombre; SQLite no siempre (un identificador
     * desconocido entre comillas lo toma como texto), así que se imita aquí.
     */
    private function sinLaColumna(): void
    {
        Schema::table('crm_configuraciones_comerciales', fn (Blueprint $table) => $table->dropColumn('clientes_por_vendedor'));

        DB::connection()->beforeExecuting(function (string $sql) {
            if (str_contains($sql, 'clientes_por_vendedor')) {
                throw new \RuntimeException("Unknown column 'clientes_por_vendedor': {$sql}");
            }
        });
    }

    public function test_sin_la_columna_esta_apagado_y_el_crm_responde(): void
    {
        CrmConfiguracionComercial::paraEmpresa($this->enterprise->id);
        $sinFila = $this->crearOtraEmpresa();
        $this->sinLaColumna();

        $this->assertFalse(CrmConfiguracionComercial::clientesPorVendedor($this->enterprise->id));
        $this->assertFalse(CrmConfiguracionComercial::clientesPorVendedor($sinFila->id));
        $this->assertFalse(CrmConfiguracionComercial::paraEmpresa($sinFila->id)->clientes_por_vendedor);
        $this->assertSame(1, CrmConfiguracionComercial::where('empresa_id', $sinFila->id)->count());

        $this->withHeaders($this->crmHeaders())->getJson('/api/crm/clientes')->assertOk();
        $this->withHeaders($this->crmHeaders())->getJson(self::CONFIG_URL)
            ->assertOk()
            ->assertJsonPath('data.clientes_por_vendedor', false);
    }

    public function test_la_fila_recien_creada_se_lee_apagada(): void
    {
        $config = CrmConfiguracionComercial::paraEmpresa($this->enterprise->id);

        $this->assertTrue($config->wasRecentlyCreated);
        $this->assertFalse($config->clientes_por_vendedor);
        $this->assertFalse($config->fresh()->clientes_por_vendedor);
    }
}
