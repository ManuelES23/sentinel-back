<?php

namespace Tests\Feature\Compras;

use App\Models\CosteoAgricola;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReceipt;
use App\Services\Compras\CotizacionService;
use App\Services\Compras\GeneradorOrdenCompra;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesComprasFixtures;
use Tests\TestCase;

/**
 * Una requisición con dos OC (dos proveedores ganadores): cada OC se cancela,
 * se recibe y se deshace sin tocar a la otra.
 */
class DosOrdenesUnaRequisicionTest extends TestCase
{
    use RefreshDatabase, CreatesComprasFixtures;

    private const URL = '/api/splendidfarms/administration/compras/recepciones';
    private const URL_OC = '/api/splendidfarms/administration/compras/ordenes';

    private $encargado;
    private $compras;
    private $req;
    private PurchaseOrder $ocA;
    private PurchaseOrder $ocB;
    private $d1;
    private $d2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpComprasFixtures();
        $this->encargado = $this->crearUsuarioDeCampo([$this->almacenA]);
        $this->compras = $this->crearUsuarioDeCampo();
        $this->otorgarConfirmar($this->compras);
        $this->otorgarCotizar($this->compras);
        $this->otorgarVerTodos($this->compras);

        $this->req = $this->crearRequisicion($this->encargado, $this->almacenA, 'enviada', 10);
        $this->req->detalles()->create(['product_id' => $this->insumo->id, 'nombre_producto' => 'Dos', 'cantidad' => 5, 'unit_id' => $this->unidad->id]);
        [$this->d1, $this->d2] = $this->req->detalles()->orderBy('id')->get()->all();

        $servicio = app(CotizacionService::class);
        $cot = fn ($proveedor, $detalle, $cantidad, $precio) => $servicio->guardar($this->req->fresh(), [
            'supplier_id' => $proveedor->id, 'fecha' => now()->toDateString(), 'dias_entrega' => 2,
            'detalles' => [['requisicion_detalle_id' => $detalle->id, 'disponible' => true, 'cantidad' => $cantidad, 'precio_unitario' => $precio, 'tax_rate' => 16]],
        ], $this->compras);
        $a = $cot($this->proveedor, $this->d1, 10, 100);
        $b = $cot($this->proveedor2, $this->d2, 5, 40);
        $servicio->elegirGanadores($this->req->fresh(), [
            ['requisicion_detalle_id' => $this->d1->id, 'cotizacion_id' => $a->id],
            ['requisicion_detalle_id' => $this->d2->id, 'cotizacion_id' => $b->id],
        ]);

        [$this->ocA, $this->ocB] = app(GeneradorOrdenCompra::class)
            ->desdeGanadores($this->req->fresh(), ['order_date' => now()->toDateString()], $this->compras)->all();
        PurchaseOrder::whereIn('id', [$this->ocA->id, $this->ocB->id])->update(['status' => 'approved']);
    }

    private function recibir(PurchaseOrder $oc, float $cantidad, string $lote): int
    {
        $id = $this->actingAs($this->encargado)->postJson(self::URL, [
            'purchase_order_id' => $oc->id,
            'receipt_date' => now()->toDateString(),
            'details' => [[
                'purchase_order_detail_id' => $oc->details()->first()->id,
                'quantity_received' => $cantidad, 'lot_number' => $lote, 'expiry_date' => now()->addYear()->toDateString(),
            ]],
        ], $this->headersEmpresa())->assertCreated()->json('data.id');
        $this->actingAs($this->encargado)->postJson(self::URL . "/$id/submit", [], $this->headersEmpresa())->assertOk();
        $this->actingAs($this->compras)->postJson(self::URL . "/$id/confirmar", [], $this->headersEmpresa())->assertOk();

        return $id;
    }

    private function cancelar(PurchaseOrder $oc)
    {
        return $this->actingAs($this->compras)->postJson(self::URL_OC . "/{$oc->id}/cancel", ['reason' => 'Prueba'], $this->headersEmpresa());
    }

    public function test_cancelar_una_oc_sin_recibir_solo_libera_sus_renglones_y_su_costeo(): void
    {
        $this->cancelar($this->ocA)->assertOk();

        $this->assertNull($this->d1->fresh()->purchase_order_id);
        $this->assertNull($this->d1->fresh()->cotizacion_ganadora_id);
        $this->assertSame($this->ocB->id, $this->d2->fresh()->purchase_order_id);
        $this->assertNotNull($this->d2->fresh()->cotizacion_ganadora_id);
        $this->assertSame(0, CosteoAgricola::where('purchase_order_id', $this->ocA->id)->count());
        $this->assertSame(1, CosteoAgricola::where('purchase_order_id', $this->ocB->id)->count());
        $this->assertSame('orden_generada', $this->req->fresh()->status);
        $this->assertSame($this->ocB->id, $this->req->fresh()->purchase_order_id);
        $this->assertSame(1, $this->req->fresh()->load('detalles')->productos_pendientes);
    }

    public function test_cancelar_con_recibido_ajusta_solo_su_costeo_y_cierra_su_renglon(): void
    {
        $this->recibir($this->ocA, 6, 'L-A');
        $this->cancelar($this->ocA)->assertOk();

        $this->assertSame($this->ocA->id, $this->d1->fresh()->purchase_order_id);
        $this->assertEquals(6, (float) CosteoAgricola::where('purchase_order_id', $this->ocA->id)->sum('cantidad'));
        $this->assertEquals(5, (float) CosteoAgricola::where('purchase_order_id', $this->ocB->id)->sum('cantidad'));
        // La B sigue abierta: la requisición no se completa todavía.
        $this->assertSame('orden_generada', $this->req->fresh()->status);
    }

    public function test_la_requisicion_se_completa_solo_cuando_cierran_las_dos_oc_y_deshacer_la_reabre(): void
    {
        $idA = $this->recibir($this->ocA, 10, 'L-A');
        $this->assertSame('completed', $this->ocA->fresh()->status);
        $this->assertSame('orden_generada', $this->req->fresh()->status);

        $this->recibir($this->ocB, 5, 'L-B');
        $this->assertSame('completada', $this->req->fresh()->status);

        $this->actingAs($this->compras)->postJson(self::URL . "/$idA/deshacer", ['motivo' => 'Error de captura'], $this->headersEmpresa())->assertOk();
        $this->assertSame('orden_generada', $this->req->fresh()->status);
        $this->assertSame('completed', $this->ocB->fresh()->status); // la otra OC no se tocó
        $this->assertSame(1, CosteoAgricola::where('purchase_order_id', $this->ocA->id)->count());
        $this->assertSame(1, CosteoAgricola::where('purchase_order_id', $this->ocB->id)->count());
    }

    public function test_borrar_una_oc_en_borrador_libera_sus_renglones_y_su_costeo_sin_tocar_la_otra(): void
    {
        PurchaseOrder::whereKey($this->ocA->id)->update(["status" => "draft"]);

        $this->actingAs($this->compras)->deleteJson(self::URL_OC . "/{$this->ocA->id}", [], $this->headersEmpresa())->assertOk();

        $this->assertNull($this->d1->fresh()->purchase_order_id);
        $this->assertNull($this->d1->fresh()->cotizacion_ganadora_id);
        $this->assertSame($this->ocB->id, $this->d2->fresh()->purchase_order_id);
        $this->assertSame(0, CosteoAgricola::where('purchase_order_id', $this->ocA->id)->count());
        $this->assertSame(1, CosteoAgricola::where('purchase_order_id', $this->ocB->id)->count());
        $this->assertSame('orden_generada', $this->req->fresh()->status);
        $this->assertSame(1, $this->req->fresh()->load('detalles')->productos_pendientes);
    }

    public function test_seguimiento_lista_las_dos_oc_los_renglones_y_los_pendientes(): void
    {
        $this->req->detalles()->create(['product_id' => $this->insumo->id, 'nombre_producto' => 'Tres', 'cantidad' => 1, 'unit_id' => $this->unidad->id]);
        $res = $this->actingAs($this->encargado)->getJson(
            "/api/splendidfarms/administration/compras/requisiciones/{$this->req->id}/seguimiento", $this->headersEmpresa()
        )->assertOk();

        $this->assertCount(2, $res->json('data.ordenes'));
        $this->assertSame(1, $res->json('data.productos_pendientes'));
        $renglones = collect($res->json('data.renglones'));
        $this->assertCount(3, $renglones);
        $this->assertSame($this->ocA->order_number, $renglones->firstWhere('id', $this->d1->id)['orden']['order_number']);
        $this->assertSame('pendiente', $renglones->firstWhere('nombre_producto', 'Tres')['estado']);
        $this->assertCount(2, array_filter($res->json('data.eventos'), fn ($e) => $e['tipo'] === 'orden'));
    }
}
