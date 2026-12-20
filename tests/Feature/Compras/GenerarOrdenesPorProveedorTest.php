<?php

namespace Tests\Feature\Compras;

use App\Models\CosteoAgricola;
use App\Models\PurchaseOrder;
use App\Models\RequisicionCotizacion;
use App\Services\Compras\CotizacionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesComprasFixtures;
use Tests\TestCase;

class GenerarOrdenesPorProveedorTest extends TestCase
{
    use RefreshDatabase, CreatesComprasFixtures;

    private $compras;
    private $req;
    private $d1;
    private $d2;
    private $d3;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpComprasFixtures();
        $this->compras = $this->crearUsuarioDeCampo();
        $this->otorgarCotizar($this->compras);
        $this->otorgarVerTodos($this->compras);
        $this->req = $this->crearRequisicion($this->crearUsuarioDeCampo([$this->almacenA]), $this->almacenA, 'enviada', 10);
        foreach (['Dos', 'Tres'] as $n) {
            $this->req->detalles()->create(['product_id' => $this->insumo->id, 'nombre_producto' => $n, 'cantidad' => 5, 'unit_id' => $this->unidad->id]);
        }
        [$this->d1, $this->d2, $this->d3] = $this->req->detalles()->orderBy('id')->get()->all();
    }

    private function cotizar($proveedor, array $precios, ?int $dias = 3, ?string $condiciones = null): RequisicionCotizacion
    {
        $detalles = [];
        foreach ($this->req->detalles()->orderBy('id')->get() as $d) {
            $surte = isset($precios[$d->id]);
            $detalles[] = ['requisicion_detalle_id' => $d->id, 'disponible' => $surte, 'cantidad' => (float) $d->cantidad, 'precio_unitario' => $precios[$d->id] ?? 0, 'tax_rate' => 16];
        }

        return app(CotizacionService::class)->guardar($this->req->fresh(), [
            'supplier_id' => $proveedor->id, 'fecha' => now()->toDateString(), 'dias_entrega' => $dias,
            'condiciones_pago' => $condiciones, 'detalles' => $detalles,
        ], $this->compras);
    }

    private function elegir(array $pares): void
    {
        app(CotizacionService::class)->elegirGanadores($this->req->fresh(), collect($pares)->map(fn ($p) => ['requisicion_detalle_id' => $p[0]->id, 'cotizacion_id' => $p[1]?->id])->all());
    }

    private function generar(array $extra = [])
    {
        return $this->actingAs($this->compras)->postJson(
            "/api/splendidfarms/administration/compras/requisiciones/{$this->req->id}/generar-orden",
            ['order_date' => now()->toDateString()] + $extra,
            $this->headersEmpresa()
        );
    }

    public function test_genera_una_oc_por_proveedor_con_sus_renglones_precios_y_costeo(): void
    {
        $a = $this->cotizar($this->proveedor, [$this->d1->id => 100, $this->d2->id => 50, $this->d3->id => 20], 4, '15 días');
        $b = $this->cotizar($this->proveedor2, [$this->d1->id => 90, $this->d2->id => 60], 7, 'Contado');
        $this->elegir([[$this->d1, $b], [$this->d2, $a], [$this->d3, $a]]);

        $res = $this->generar()->assertOk();

        $this->assertCount(2, $res->json('data.purchase_orders'));
        $ocA = PurchaseOrder::with('details')->where('supplier_id', $this->proveedor->id)->firstOrFail();
        $ocB = PurchaseOrder::with('details')->where('supplier_id', $this->proveedor2->id)->firstOrFail();

        $this->assertCount(2, $ocA->details);
        $this->assertEqualsCanonicalizing([50, 20], $ocA->details->pluck('unit_price')->map(fn ($p) => (float) $p)->all());
        $this->assertSame($a->id, $ocA->cotizacion_id);
        $this->assertSame('15 días', $ocA->payment_conditions);
        $this->assertSame(now()->addDays(4)->toDateString(), $ocA->expected_date->toDateString());

        $this->assertCount(1, $ocB->details);
        $this->assertEquals(90, (float) $ocB->details->first()->unit_price);
        $this->assertEquals(10, (float) $ocB->details->first()->quantity_ordered);
        $this->assertSame($b->id, $ocB->cotizacion_id);
        $this->assertSame(now()->addDays(7)->toDateString(), $ocB->expected_date->toDateString());

        foreach ([$ocA, $ocB] as $oc) {
            $this->assertSame('draft', $oc->status);
            $this->assertSame($this->req->id, $oc->requisicion_campo_id);
            $this->assertSame($this->almacenA->id, $oc->almacen_destino_id);
        }

        $this->assertSame($ocB->id, $this->d1->fresh()->purchase_order_id);
        $this->assertSame($ocA->id, $this->d2->fresh()->purchase_order_id);
        $this->assertSame($ocA->id, $this->d3->fresh()->purchase_order_id);
        $this->assertSame('orden_generada', $this->req->fresh()->status);
        $this->assertSame(2, CosteoAgricola::where('purchase_order_id', $ocA->id)->count());
        $this->assertSame(1, CosteoAgricola::where('purchase_order_id', $ocB->id)->count());
        $this->assertStringContainsString($ocA->order_number, $res->json('message'));
        $this->assertStringContainsString($ocB->order_number, $res->json('message'));
    }

    public function test_lo_que_no_tiene_ganador_queda_pendiente_y_se_puede_generar_despues(): void
    {
        $a = $this->cotizar($this->proveedor, [$this->d1->id => 100, $this->d2->id => 50, $this->d3->id => 20]);
        $this->elegir([[$this->d1, $a]]);

        $this->generar()->assertOk();
        $this->assertSame('orden_generada', $this->req->fresh()->status);
        $this->assertSame(2, $this->req->fresh()->load('detalles')->productos_pendientes);

        $b = $this->cotizar($this->proveedor2, [$this->d2->id => 45]);
        $this->elegir([[$this->d2, $b]]);
        $res = $this->generar()->assertOk();

        $this->assertCount(1, $res->json('data.purchase_orders'));
        $this->assertSame(2, PurchaseOrder::count());
        $this->assertSame(1, $this->req->fresh()->load('detalles')->productos_pendientes);
    }

    public function test_mismo_proveedor_con_dos_cotizaciones_da_una_sola_oc_con_la_mas_reciente(): void
    {
        $vieja = $this->cotizar($this->proveedor, [$this->d1->id => 100, $this->d2->id => 50]);
        $nueva = $this->cotizar($this->proveedor, [$this->d3->id => 20]);
        $this->elegir([[$this->d1, $vieja], [$this->d2, $vieja], [$this->d3, $nueva]]);

        $this->generar()->assertOk();

        $this->assertSame(1, PurchaseOrder::count());
        $oc = PurchaseOrder::with('details')->first();
        $this->assertCount(3, $oc->details);
        $this->assertSame($nueva->id, $oc->cotizacion_id);
    }

    public function test_sin_ganadores_responde_422_y_no_crea_nada(): void
    {
        $this->cotizar($this->proveedor, [$this->d1->id => 100]);

        $this->generar()->assertStatus(422);
        $this->assertSame(0, PurchaseOrder::count());
        $this->assertSame('en_cotizacion', $this->req->fresh()->status);
    }

    public function test_un_renglon_sin_producto_con_ganador_se_queda_pendiente(): void
    {
        $this->d3->update(['product_id' => null]);
        $a = $this->cotizar($this->proveedor, [$this->d1->id => 100, $this->d3->id => 20]);
        $this->elegir([[$this->d1, $a], [$this->d3, $a]]);

        $this->generar()->assertOk();

        $this->assertCount(1, PurchaseOrder::with('details')->first()->details);
        $this->assertNull($this->d3->fresh()->purchase_order_id);
    }

    public function test_fecha_esperada_capturada_aplica_a_todas_y_solo_compras_genera(): void
    {
        $a = $this->cotizar($this->proveedor, [$this->d1->id => 100]);
        $b = $this->cotizar($this->proveedor2, [$this->d2->id => 50]);
        $this->elegir([[$this->d1, $a], [$this->d2, $b]]);

        $ing = $this->crearUsuarioDeCampo([$this->almacenA]);
        $this->actingAs($ing)->postJson("/api/splendidfarms/administration/compras/requisiciones/{$this->req->id}/generar-orden", ['order_date' => now()->toDateString()], $this->headersEmpresa())->assertForbidden();

        $fecha = now()->addDays(20)->toDateString();
        $this->generar(['expected_date' => $fecha])->assertOk();
        $this->assertSame([$fecha, $fecha], PurchaseOrder::orderBy('id')->get()->map(fn ($o) => $o->expected_date->toDateString())->all());
    }

    public function test_front_viejo_ganadora_y_generar_orden_da_una_oc(): void
    {
        $a = $this->cotizar($this->proveedor, [$this->d1->id => 100, $this->d2->id => 50, $this->d3->id => 20]);
        $this->actingAs($this->compras)->postJson(
            "/api/splendidfarms/administration/compras/requisiciones/{$this->req->id}/cotizaciones/{$a->id}/ganadora",
            [], $this->headersEmpresa()
        )->assertOk();

        $res = $this->generar()->assertOk();

        $this->assertSame(1, PurchaseOrder::count());
        $this->assertNotNull($res->json('data.purchase_order.id'));
        $this->assertSame('orden_generada', $this->req->fresh()->status);
        $this->assertSame(0, $this->req->fresh()->load('detalles')->productos_pendientes);
    }
}
