<?php

namespace Tests\Feature\CRM;

use App\Models\CRM\CrmConfiguracionComercial;
use App\Models\Enterprise;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
