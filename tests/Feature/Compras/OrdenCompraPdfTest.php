<?php

namespace Tests\Feature\Compras;

use App\Services\Compras\OrdenCompraPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesComprasFixtures;
use Tests\TestCase;

class OrdenCompraPdfTest extends TestCase
{
    use RefreshDatabase, CreatesComprasFixtures;

    private $compras;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpComprasFixtures();
        $this->compras = $this->crearUsuarioDeCampo();
        $this->otorgarCotizar($this->compras);
        $this->otorgarVerTodos($this->compras);
        $this->empresa->update(['razon_social' => 'Splendid Farms SA de CV', 'rfc' => 'SFA010101AAA', 'direccion' => 'Carretera 15 km 4', 'ciudad' => 'Culiacán', 'telefono' => '667 000 0000']);
        $this->proveedor->update(['business_name' => 'Agroquímicos del Norte SA', 'tax_id' => 'AGN990101XYZ']);
    }

    public function test_descarga_un_pdf_real(): void
    {
        $oc = $this->crearOrden(['status' => 'approved']);

        $r = $this->actingAs($this->compras)->get("/api/splendidfarms/administration/compras/ordenes/{$oc->id}/pdf", $this->headersEmpresa())->assertOk();

        $this->assertStringContainsString('application/pdf', $r->headers->get('Content-Type'));
        $this->assertStringContainsString($oc->order_number, $r->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF', $r->getContent());
    }

    public function test_sin_acceso_a_la_oc_responde_403(): void
    {
        $oc = $this->crearOrden(['status' => 'approved']);

        $this->actingAs($this->crearUsuarioDeCampo([$this->almacenB]))
            ->get("/api/splendidfarms/administration/compras/ordenes/{$oc->id}/pdf", $this->headersEmpresa())->assertForbidden();
    }

    public function test_la_vista_trae_empresa_proveedor_producto_totales_y_firmas(): void
    {
        $oc = $this->crearOrden(['status' => 'approved'], 10, 100);

        $html = app(OrdenCompraPdf::class)->html($oc);

        foreach (['Splendid Farms SA de CV', 'SFA010101AAA', 'Culiacán', $oc->order_number, 'Agroquímicos del Norte SA', 'AGN990101XYZ',
            $this->insumo->name, '1,000.00', '160.00', '1,160.00', 'Solicitado por', 'Autorizado por'] as $esperado) {
            $this->assertStringContainsString($esperado, $html, $esperado);
        }
    }

    public function test_quien_ve_la_oc_sin_ser_de_compras_puede_descargar_el_pdf(): void
    {
        $oc = $this->crearOrden(['status' => 'approved']);

        $this->actingAs($this->crearUsuarioDeCampo([$this->almacenA]))
            ->get("/api/splendidfarms/administration/compras/ordenes/{$oc->id}/pdf", $this->headersEmpresa())->assertOk();
    }

    public function test_el_pdf_resta_el_descuento_general_de_la_orden(): void
    {
        $oc = $this->crearOrden(['status' => 'approved', 'discount_amount' => 100], 10, 100);
        $oc->recalculateTotals();

        $html = app(OrdenCompraPdf::class)->html($oc->fresh());

        $this->assertStringContainsString('1,060.00', $html); // 1,000 + 160 de IVA − 100 de descuento general
        $this->assertStringContainsString('-$100.00', $html);
    }
}
