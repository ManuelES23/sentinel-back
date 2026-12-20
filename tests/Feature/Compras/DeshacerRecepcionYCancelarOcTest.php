<?php

namespace Tests\Feature\Compras;

use App\Models\AccountPayable;
use App\Models\CapaCosto;
use App\Models\CosteoAgricola;
use App\Models\InventoryMovement;
use App\Models\InventoryStock;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReceipt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesComprasFixtures;
use Tests\TestCase;

/**
 * Deshacer una entrada confirmada y cancelar una OC dejan coherentes stock,
 * OC, requisición, costeo estimado y cuenta por pagar.
 */
class DeshacerRecepcionYCancelarOcTest extends TestCase
{
    use RefreshDatabase, CreatesComprasFixtures;

    private const URL = '/api/splendidfarms/administration/compras/recepciones';
    private const URL_OC = '/api/splendidfarms/administration/compras/ordenes';

    private $encargado;
    private $compras;
    private $oc;
    private $req;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpComprasFixtures();
        $this->encargado = $this->crearUsuarioDeCampo([$this->almacenA]);
        $this->compras = $this->crearUsuarioDeCampo();
        $this->otorgarConfirmar($this->compras);
        $this->otorgarCotizar($this->compras);
        $this->otorgarVerTodos($this->compras);
        $this->req = $this->crearRequisicion($this->encargado, $this->almacenA, 'orden_generada');
        $this->oc = $this->crearOrden(['status' => 'approved', 'requisicion_campo_id' => $this->req->id], 10, 100);
        $this->req->update(['purchase_order_id' => $this->oc->id]);
        $this->req->detalles()->update(['purchase_order_id' => $this->oc->id]);
        CosteoAgricola::create([
            'purchase_order_id' => $this->oc->id,
            'temporada_id' => $this->temporada->id, 'tipo_fuente' => CosteoAgricola::TIPO_FUENTE_REQUISICION,
            'fuente_id' => $this->req->id, 'product_id' => $this->insumo->id, 'descripcion' => 'Insumo',
            'categoria' => 'otro', 'cantidad' => 10, 'costo_unitario' => 100, 'costo_total' => 1160,
            'fecha' => now()->toDateString(), 'user_id' => $this->compras->id,
        ]);
    }

    private function capturar(float $cantidad, string $lote = 'L-100', bool $enviar = true): int
    {
        $id = $this->actingAs($this->encargado)->postJson(self::URL, [
            'purchase_order_id' => $this->oc->id,
            'receipt_date' => now()->toDateString(),
            'details' => [[
                'purchase_order_detail_id' => $this->oc->details->first()->id,
                'quantity_received' => $cantidad, 'lot_number' => $lote, 'expiry_date' => now()->addYear()->toDateString(),
            ]],
        ], $this->headersEmpresa())->assertCreated()->json('data.id');
        if ($enviar) {
            $this->actingAs($this->encargado)->postJson(self::URL . "/$id/submit", [], $this->headersEmpresa())->assertOk();
        }

        return $id;
    }

    private function confirmada(float $cantidad, string $lote = 'L-100'): int
    {
        $id = $this->capturar($cantidad, $lote);
        $this->actingAs($this->compras)->postJson(self::URL . "/$id/confirmar", [], $this->headersEmpresa())->assertOk();

        return $id;
    }

    private function stock(string $lote = 'L-100'): float
    {
        return (float) InventoryStock::where('entity_id', $this->almacenA->id)->where('lot_number', $lote)->value('quantity');
    }

    private function costeoVigente(): float
    {
        return (float) CosteoAgricola::where('tipo_fuente', 'requisicion')->where('fuente_id', $this->req->id)->sum('cantidad');
    }

    public function test_deshacer_revierte_stock_oc_requisicion_y_cuenta_por_pagar(): void
    {
        $id = $this->confirmada(10);
        $this->assertSame('completed', $this->oc->fresh()->status);
        $this->assertSame('completada', $this->req->fresh()->status);

        $this->actingAs($this->encargado)->postJson(self::URL . "/$id/deshacer", ['motivo' => 'Error'], $this->headersEmpresa())->assertForbidden();
        $this->actingAs($this->compras)->postJson(self::URL . "/$id/deshacer", [], $this->headersEmpresa())->assertStatus(422);
        $this->actingAs($this->compras)->postJson(self::URL . "/$id/deshacer", ['motivo' => 'Capturada en la OC equivocada'], $this->headersEmpresa())->assertOk();

        $rec = PurchaseReceipt::find($id);
        $this->assertSame('cancelled', $rec->status);
        $this->assertSame('Capturada en la OC equivocada', $rec->cancellation_reason);
        $this->assertSame('cancelled', InventoryMovement::find($rec->inventory_movement_id)->status);
        $this->assertEquals(0, $this->stock());
        $this->assertSame(0, CapaCosto::count());

        $oc = $this->oc->fresh();
        $this->assertSame('approved', $oc->status);
        $this->assertEquals(0, (float) $oc->details()->first()->quantity_received);
        $this->assertSame('orden_generada', $this->req->fresh()->status);
        $this->assertEquals(10, $this->costeoVigente());

        $cxp = AccountPayable::where('purchase_receipt_id', $id)->first();
        $this->assertSame('cancelled', $cxp->status);
        $this->assertEquals(0, (float) $cxp->balance);

        // Ya no está confirmada: no se deshace dos veces, y la OC se puede volver a recibir.
        $this->actingAs($this->compras)->postJson(self::URL . "/$id/deshacer", ['motivo' => 'Otra vez'], $this->headersEmpresa())->assertStatus(422);
        $this->confirmada(10, 'L-200');
        $this->assertSame('completed', $this->oc->fresh()->status);
    }

    public function test_deshacer_una_de_dos_entradas_deja_la_oc_parcial(): void
    {
        $id1 = $this->confirmada(6);
        $this->confirmada(4, 'L-200');

        $this->actingAs($this->compras)->postJson(self::URL . "/$id1/deshacer", ['motivo' => 'Error'], $this->headersEmpresa())->assertOk();

        $this->assertSame('partial', $this->oc->fresh()->status);
        $this->assertEquals(4, (float) $this->oc->details()->first()->quantity_received);
        $this->assertSame('orden_generada', $this->req->fresh()->status);
        $this->assertEquals(0, $this->stock('L-100'));
        $this->assertEquals(4, $this->stock('L-200'));
    }

    public function test_no_se_deshace_si_la_cuenta_por_pagar_tiene_pagos(): void
    {
        $id = $this->confirmada(6);
        AccountPayable::where('purchase_receipt_id', $id)->update(['amount_paid' => 100, 'status' => 'partial']);

        $this->actingAs($this->compras)->postJson(self::URL . "/$id/deshacer", ['motivo' => 'Error'], $this->headersEmpresa())
            ->assertStatus(422)->assertJsonValidationErrors('recepcion');

        $this->assertSame('completed', PurchaseReceipt::find($id)->status);
        $this->assertEquals(6, $this->stock());
        $this->assertEquals(6, (float) $this->oc->details()->first()->quantity_received);
    }

    public function test_no_se_deshace_si_ya_se_uso_parte_de_la_entrada_y_no_cambia_nada(): void
    {
        $id = $this->confirmada(6);
        CapaCosto::query()->update(['cantidad_restante' => 2]);

        $this->actingAs($this->compras)->postJson(self::URL . "/$id/deshacer", ['motivo' => 'Error'], $this->headersEmpresa())
            ->assertStatus(422);

        $rec = PurchaseReceipt::find($id);
        $this->assertSame('completed', $rec->status);
        $this->assertSame('approved', InventoryMovement::find($rec->inventory_movement_id)->status);
        $this->assertSame('partial', $this->oc->fresh()->status);
        $this->assertSame('pending', AccountPayable::where('purchase_receipt_id', $id)->value('status'));
    }

    public function test_si_el_movimiento_ya_se_cancelo_desde_inventario_solo_corrige_oc_y_cuenta(): void
    {
        $id = $this->confirmada(6);
        $rec = PurchaseReceipt::find($id);
        // Dato heredado: se canceló el movimiento antes de que Inventario lo bloqueara.
        InventoryMovement::whereKey($rec->inventory_movement_id)->update(['status' => 'cancelled']);
        InventoryStock::query()->update(['quantity' => 0]);
        CapaCosto::query()->delete();

        $this->actingAs($this->compras)->postJson(self::URL . "/$id/deshacer", ['motivo' => 'Reparar'], $this->headersEmpresa())->assertOk();

        $this->assertEquals(0, $this->stock());
        $this->assertEquals(0, (float) $this->oc->details()->first()->quantity_received);
        $this->assertSame('approved', $this->oc->fresh()->status);
        $this->assertSame('cancelled', AccountPayable::where('purchase_receipt_id', $id)->value('status'));
    }

    public function test_el_movimiento_de_compra_no_se_cancela_desde_inventario(): void
    {
        $id = $this->confirmada(6);
        $mov = PurchaseReceipt::find($id)->inventory_movement_id;

        $this->actingAs($this->encargado)
            ->postJson("/api/splendidfarms/inventario/operaciones/movimientos/$mov/cancel", ['reason' => 'x'], $this->headersEmpresa())
            ->assertStatus(422)->assertJsonValidationErrors('movement');

        $this->assertSame('approved', InventoryMovement::find($mov)->status);
        $this->assertEquals(6, $this->stock());
    }

    public function test_cancelar_oc_sin_recibir_libera_los_renglones_sin_ganador_y_anula_el_costeo(): void
    {
        $this->actingAs($this->compras)->postJson(self::URL_OC . "/{$this->oc->id}/cancel", ['reason' => 'Proveedor sin existencia'], $this->headersEmpresa())
            ->assertOk();

        $this->assertSame('cancelled', $this->oc->fresh()->status);
        $req = $this->req->fresh();
        // Los renglones vuelven a pendientes con su ganador borrado (sin cotizaciones en este caso: «enviada»).
        $this->assertSame('enviada', $req->status);
        $this->assertNull($req->purchase_order_id);
        $this->assertSame('pendiente', $req->detalles()->first()->estado);
        $this->assertNull($req->detalles()->first()->cotizacion_ganadora_id);
        $this->assertSame(0, CosteoAgricola::where('fuente_id', $req->id)->count());
        $this->assertSame(1, CosteoAgricola::onlyTrashed()->where('fuente_id', $req->id)->count());
    }

    public function test_cancelar_oc_parcial_completa_la_requisicion_con_costeo_de_lo_recibido(): void
    {
        $this->confirmada(6);

        $this->actingAs($this->compras)->postJson(self::URL_OC . "/{$this->oc->id}/cancel", ['reason' => 'Ya no llega el resto'], $this->headersEmpresa())
            ->assertOk();

        $this->assertSame('cancelled', $this->oc->fresh()->status);
        $this->assertSame('completada', $this->req->fresh()->status);
        $this->assertEquals(6, $this->costeoVigente());
        $this->assertEquals(6 * 100 * 1.16, (float) CosteoAgricola::where('fuente_id', $this->req->id)->sum('costo_total'));
    }

    public function test_deshacer_la_unica_entrada_de_una_oc_cancelada_regresa_la_requisicion(): void
    {
        $id = $this->confirmada(6);
        $this->actingAs($this->compras)->postJson(self::URL_OC . "/{$this->oc->id}/cancel", ['reason' => 'Ya no llega el resto'], $this->headersEmpresa())->assertOk();

        $this->actingAs($this->compras)->postJson(self::URL . "/$id/deshacer", ['motivo' => 'Se devolvió'], $this->headersEmpresa())->assertOk();

        $this->assertSame(PurchaseOrder::STATUS_CANCELLED, $this->oc->fresh()->status);
        $this->assertSame('enviada', $this->req->fresh()->status);
        $this->assertEquals(0, $this->costeoVigente());
    }

    public function test_no_se_cancela_una_oc_con_entradas_abiertas(): void
    {
        $this->capturar(6, 'L-100', false);

        $this->actingAs($this->compras)->postJson(self::URL_OC . "/{$this->oc->id}/cancel", ['reason' => 'x'], $this->headersEmpresa())
            ->assertStatus(422);

        $this->assertSame('approved', $this->oc->fresh()->status);
        $this->assertSame('orden_generada', $this->req->fresh()->status);
        $this->assertEquals(10, $this->costeoVigente());
    }
}
