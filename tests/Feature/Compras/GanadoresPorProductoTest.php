<?php

namespace Tests\Feature\Compras;

use App\Models\RequisicionCotizacion;
use App\Services\Compras\CotizacionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesComprasFixtures;
use Tests\TestCase;

class GanadoresPorProductoTest extends TestCase
{
    use RefreshDatabase, CreatesComprasFixtures;

    private $compras;
    private $req;
    private $d1;
    private $d2;
    private $d3;
    private RequisicionCotizacion $a;
    private RequisicionCotizacion $b;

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

        // A surte los tres; B solo el 1 y el 2 (no surte el 3).
        $this->a = $this->cotizar($this->proveedor, [$this->d1->id => 100, $this->d2->id => 50, $this->d3->id => 20]);
        $this->b = $this->cotizar($this->proveedor2, [$this->d1->id => 90, $this->d2->id => 60]);
    }

    private function cotizar($proveedor, array $precios): RequisicionCotizacion
    {
        $detalles = [];
        foreach ($this->req->detalles()->orderBy('id')->get() as $d) {
            $surte = isset($precios[$d->id]);
            $detalles[] = ['requisicion_detalle_id' => $d->id, 'disponible' => $surte, 'cantidad' => (float) $d->cantidad, 'precio_unitario' => $precios[$d->id] ?? 0, 'tax_rate' => 16];
        }

        return app(CotizacionService::class)->guardar($this->req, [
            'supplier_id' => $proveedor->id, 'fecha' => now()->toDateString(), 'dias_entrega' => 3, 'detalles' => $detalles,
        ], $this->compras);
    }

    private function elegir(array $ganadores, $usuario = null)
    {
        return $this->actingAs($usuario ?? $this->compras)->putJson(
            "/api/splendidfarms/administration/compras/requisiciones/{$this->req->id}/ganadores",
            ['ganadores' => $ganadores],
            $this->headersEmpresa()
        );
    }

    private function par($detalle, $cot): array
    {
        return ['requisicion_detalle_id' => $detalle->id, 'cotizacion_id' => $cot?->id];
    }

    public function test_elige_un_proveedor_distinto_por_producto(): void
    {
        $this->elegir([$this->par($this->d1, $this->b), $this->par($this->d2, $this->a), $this->par($this->d3, $this->a)])->assertOk();

        $this->assertSame($this->b->id, $this->d1->fresh()->cotizacion_ganadora_id);
        $this->assertSame($this->a->id, $this->d2->fresh()->cotizacion_ganadora_id);
        $this->assertSame($this->a->id, $this->d3->fresh()->cotizacion_ganadora_id);
        $this->assertTrue($this->a->fresh()->es_ganadora);
        $this->assertTrue($this->b->fresh()->es_ganadora);
        $this->assertSame('cotizada', $this->req->fresh()->status);
    }

    public function test_null_quita_el_ganador_y_sin_ninguno_vuelve_a_en_cotizacion(): void
    {
        $this->elegir([$this->par($this->d1, $this->a)])->assertOk();
        $this->assertSame('cotizada', $this->req->fresh()->status);

        $this->elegir([$this->par($this->d1, null)])->assertOk();
        $this->assertNull($this->d1->fresh()->cotizacion_ganadora_id);
        $this->assertFalse($this->a->fresh()->es_ganadora);
        $this->assertSame('en_cotizacion', $this->req->fresh()->status);
    }

    public function test_cotizacion_que_no_surte_el_renglon_da_422_y_no_guarda_nada(): void
    {
        $this->elegir([$this->par($this->d1, $this->a), $this->par($this->d3, $this->b)])
            ->assertStatus(422)->assertJsonValidationErrors(['ganadores.1']);
        $this->assertNull($this->d1->fresh()->cotizacion_ganadora_id);
    }

    public function test_renglon_en_oc_o_no_comprado_no_se_puede_cambiar(): void
    {
        $this->d1->update(['purchase_order_id' => $this->crearOrden(['requisicion_campo_id' => $this->req->id])->id]);
        $this->d2->update(['no_comprado_at' => now()]);

        $this->elegir([$this->par($this->d1, $this->a)])->assertStatus(422)->assertJsonValidationErrors(['ganadores.0']);
        $this->elegir([$this->par($this->d2, $this->a)])->assertStatus(422)->assertJsonValidationErrors(['ganadores.0']);
    }

    public function test_cotizacion_o_renglon_de_otra_requisicion_da_422(): void
    {
        $otra = $this->crearRequisicion($this->crearUsuarioDeCampo([$this->almacenA]), $this->almacenA, 'enviada', 1);
        $ajeno = $otra->detalles()->first();

        $this->elegir([['requisicion_detalle_id' => $ajeno->id, 'cotizacion_id' => $this->a->id]])->assertStatus(422);
        $cotAjena = app(CotizacionService::class)->guardar($otra, [
            'supplier_id' => $this->proveedor->id, 'fecha' => now()->toDateString(),
            'detalles' => [['requisicion_detalle_id' => $ajeno->id, 'disponible' => true, 'cantidad' => 1, 'precio_unitario' => 1, 'tax_rate' => 16]],
        ], $this->compras);
        $this->elegir([$this->par($this->d1, $cotAjena)])->assertStatus(422);
    }

    public function test_sin_permiso_de_cotizar_da_403(): void
    {
        $ing = $this->crearUsuarioDeCampo([$this->almacenA]);
        $this->elegir([$this->par($this->d1, $this->a)], $ing)->assertForbidden();
    }

    public function test_marcar_ganadora_toma_los_pendientes_que_esa_cotizacion_surte(): void
    {
        $this->elegir([$this->par($this->d3, $this->a)])->assertOk();

        $this->actingAs($this->compras)->postJson(
            "/api/splendidfarms/administration/compras/requisiciones/{$this->req->id}/cotizaciones/{$this->b->id}/ganadora",
            [], $this->headersEmpresa()
        )->assertOk();

        $this->assertSame($this->b->id, $this->d1->fresh()->cotizacion_ganadora_id);
        $this->assertSame($this->b->id, $this->d2->fresh()->cotizacion_ganadora_id);
        $this->assertNull($this->d3->fresh()->cotizacion_ganadora_id); // B no lo surte
    }

    public function test_no_se_edita_ni_se_borra_una_cotizacion_con_renglones_en_oc(): void
    {
        $this->d1->update(['cotizacion_ganadora_id' => $this->a->id, 'purchase_order_id' => $this->crearOrden(['requisicion_campo_id' => $this->req->id])->id]);
        $this->req->update(['status' => 'orden_generada']);

        $base = "/api/splendidfarms/administration/compras/requisiciones/{$this->req->id}/cotizaciones/{$this->a->id}";
        $this->actingAs($this->compras)->deleteJson($base, [], $this->headersEmpresa())->assertStatus(422)->assertJsonValidationErrors(['cotizacion']);
        $this->actingAs($this->compras)->putJson($base, [
            'supplier_id' => $this->proveedor->id, 'fecha' => now()->toDateString(),
            'detalles' => [['requisicion_detalle_id' => $this->d2->id, 'disponible' => true, 'cantidad' => 5, 'precio_unitario' => 1, 'tax_rate' => 16]],
        ], $this->headersEmpresa())->assertStatus(422)->assertJsonValidationErrors(['cotizacion']);
        $this->assertNotNull($this->a->fresh());
    }

    public function test_editar_una_cotizacion_para_dejar_de_surtir_un_renglon_le_quita_el_ganador(): void
    {
        $this->elegir([$this->par($this->d1, $this->a), $this->par($this->d3, $this->a)])->assertOk();

        $this->actingAs($this->compras)->putJson(
            "/api/splendidfarms/administration/compras/requisiciones/{$this->req->id}/cotizaciones/{$this->a->id}",
            [
                'supplier_id' => $this->proveedor->id, 'fecha' => now()->toDateString(),
                'detalles' => [
                    ['requisicion_detalle_id' => $this->d1->id, 'disponible' => true, 'cantidad' => 10, 'precio_unitario' => 100, 'tax_rate' => 16],
                    ['requisicion_detalle_id' => $this->d3->id, 'disponible' => false, 'cantidad' => 5, 'precio_unitario' => 0, 'tax_rate' => 16],
                ],
            ], $this->headersEmpresa()
        )->assertOk();

        $this->assertSame($this->a->id, $this->d1->fresh()->cotizacion_ganadora_id);
        $this->assertNull($this->d3->fresh()->cotizacion_ganadora_id);
    }

    public function test_eliminar_una_cotizacion_limpia_los_ganadores_pendientes_que_tenia(): void
    {
        $this->elegir([$this->par($this->d1, $this->a), $this->par($this->d2, $this->b)])->assertOk();

        $this->actingAs($this->compras)->deleteJson(
            "/api/splendidfarms/administration/compras/requisiciones/{$this->req->id}/cotizaciones/{$this->a->id}",
            [], $this->headersEmpresa()
        )->assertOk();

        $this->assertNull($this->d1->fresh()->cotizacion_ganadora_id);
        $this->assertSame($this->b->id, $this->d2->fresh()->cotizacion_ganadora_id);
        $this->assertSame('cotizada', $this->req->fresh()->status);
    }

    public function test_la_bandeja_por_cotizar_incluye_las_que_tienen_oc_y_productos_pendientes(): void
    {
        $url = "/api/splendidfarms/administration/compras/requisiciones?bandeja=por_cotizar";
        $ids = fn () => collect($this->actingAs($this->compras)->getJson($url, $this->headersEmpresa())->assertOk()->json("data"))->pluck("id")->all();

        $oc = $this->crearOrden(["requisicion_campo_id" => $this->req->id]);
        $this->d1->update(["purchase_order_id" => $oc->id]);
        $this->req->update(["status" => "orden_generada"]);
        $this->assertContains($this->req->id, $ids()); // quedan 2 pendientes

        $this->d2->update(["purchase_order_id" => $oc->id]);
        $this->d3->update(["no_comprado_at" => now()]);
        $this->assertNotContains($this->req->id, $ids()); // ya no queda nada por cotizar
    }

    public function test_con_orden_generada_y_pendientes_se_puede_seguir_cotizando_y_sin_pendientes_no(): void
    {
        $oc = $this->crearOrden(['requisicion_campo_id' => $this->req->id]);
        $this->d1->update(['purchase_order_id' => $oc->id]);
        $this->req->update(['status' => 'orden_generada']);

        $this->elegir([$this->par($this->d2, $this->b)])->assertOk();
        $this->assertSame('orden_generada', $this->req->fresh()->status);

        $this->d2->update(['no_comprado_at' => now()]);
        $this->d3->update(['purchase_order_id' => $oc->id]);
        $this->elegir([$this->par($this->d2, $this->b)])->assertStatus(422);
    }
}
