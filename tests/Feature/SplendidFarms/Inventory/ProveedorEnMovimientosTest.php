<?php

namespace Tests\Feature\SplendidFarms\Inventory;

use App\Models\InventoryMovement;
use App\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesAlmacenFixtures;
use Tests\TestCase;

class ProveedorEnMovimientosTest extends TestCase
{
    use RefreshDatabase;
    use CreatesAlmacenFixtures;

    private const URL = '/api/splendidfarms/inventario/operaciones/movimientos';

    private Supplier $proveedor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAlmacenFixtures();
        $this->insumo->update(['track_lots' => false, 'track_expiry' => false]);
        $this->proveedor = Supplier::create(['code' => 'PRV-1', 'business_name' => 'Agroquímicos del Norte', 'is_active' => true]);
        Sanctum::actingAs($this->crearUsuarioDeCampo([$this->almacenA, $this->almacenB]));
    }

    private function entrada(array $extra = [], array $detalle = [])
    {
        return $this->postJson(self::URL, array_merge([
            'movement_type_id' => $this->tipoEntrada->id,
            'destination_entity_id' => $this->almacenA->id,
            'details' => [array_merge(['product_id' => $this->insumo->id, 'quantity' => 1], $detalle)],
        ], $extra), $this->headersEmpresa());
    }

    public function test_entrada_guarda_proveedor_y_lo_devuelve_en_listado_y_detalle(): void
    {
        $id = $this->entrada(['supplier_id' => $this->proveedor->id])->assertCreated()->json('data.id');

        $this->assertSame($this->proveedor->id, InventoryMovement::find($id)->supplier_id);
        $this->getJson(self::URL . "/{$id}", $this->headersEmpresa())
            ->assertOk()->assertJsonPath('data.supplier.id', $this->proveedor->id);

        $fila = collect($this->getJson(self::URL, $this->headersEmpresa())->assertOk()->json('data.data'))
            ->firstWhere('id', $id);
        $this->assertSame('Agroquímicos del Norte', $fila['supplier']['business_name']);
    }

    public function test_entrada_sin_proveedor_es_valida(): void
    {
        $id = $this->entrada()->assertCreated()->json('data.id');

        $this->assertNull(InventoryMovement::find($id)->supplier_id);
    }

    public function test_proveedor_inexistente_da_422(): void
    {
        $this->entrada(['supplier_id' => 999999])
            ->assertStatus(422)->assertJsonValidationErrors(['supplier_id']);
    }

    public function test_editar_con_null_quita_el_proveedor_y_omitirlo_no_lo_toca(): void
    {
        $id = $this->entrada(['supplier_id' => $this->proveedor->id])->assertCreated()->json('data.id');

        $this->putJson(self::URL . "/{$id}", ['description' => 'solo nota'], $this->headersEmpresa())->assertOk();
        $this->assertSame($this->proveedor->id, InventoryMovement::find($id)->supplier_id);

        $this->putJson(self::URL . "/{$id}", ['supplier_id' => null], $this->headersEmpresa())->assertOk();
        $this->assertNull(InventoryMovement::find($id)->supplier_id);
    }

    public function test_entrada_redondea_cantidad_y_costo_a_dos_decimales(): void
    {
        $id = $this->entrada([], ['quantity' => 1.236, 'unit_cost' => 10.456])->assertCreated()->json('data.id');

        $detalle = InventoryMovement::find($id)->details()->first();
        $this->assertEquals(1.24, (float) $detalle->quantity);
        $this->assertEquals(10.46, (float) $detalle->unit_cost);
    }

    public function test_el_pdf_del_movimiento_se_genera_con_proveedor(): void
    {
        $id = $this->entrada(['supplier_id' => $this->proveedor->id], ['quantity' => 2.5])->assertCreated()->json('data.id');

        $respuesta = $this->get(self::URL . "/{$id}/pdf", $this->headersEmpresa());
        $respuesta->assertOk();
        $this->assertSame('application/pdf', $respuesta->headers->get('Content-Type'));
    }

    public function test_salida_no_redondea(): void
    {
        $this->darStock($this->almacenA, $this->insumo, 5);

        $id = $this->postJson(self::URL, [
            'movement_type_id' => $this->tipoSalida->id,
            'source_entity_id' => $this->almacenA->id,
            'details' => [['product_id' => $this->insumo->id, 'quantity' => 0.125]],
        ], $this->headersEmpresa())->assertCreated()->json('data.id');

        $this->assertEquals(0.125, (float) InventoryMovement::find($id)->details()->first()->quantity);
    }
}
