<?php

namespace Tests\Feature\Compras;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesComprasFixtures;
use Tests\TestCase;

class NoCompradoTest extends TestCase
{
    use RefreshDatabase, CreatesComprasFixtures;

    private $compras;
    private $req;
    private $d1;
    private $d2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpComprasFixtures();
        $this->compras = $this->crearUsuarioDeCampo();
        $this->otorgarCotizar($this->compras);
        $this->otorgarVerTodos($this->compras);
        $this->req = $this->crearRequisicion($this->crearUsuarioDeCampo([$this->almacenA]), $this->almacenA, 'enviada', 10);
        $this->req->detalles()->create(['product_id' => $this->insumo->id, 'nombre_producto' => 'Dos', 'cantidad' => 5, 'unit_id' => $this->unidad->id]);
        [$this->d1, $this->d2] = $this->req->detalles()->orderBy('id')->get()->all();
    }

    private function url($detalle): string
    {
        return "/api/splendidfarms/administration/compras/requisiciones/{$this->req->id}/renglones/{$detalle->id}/no-comprado";
    }

    public function test_marca_no_comprado_con_motivo_y_lo_reabre(): void
    {
        $this->actingAs($this->compras)->postJson($this->url($this->d1), ['motivo' => 'Ya se resolvió con inventario'], $this->headersEmpresa())
            ->assertOk()->assertJsonPath('data.status', 'enviada');

        $d = $this->d1->fresh();
        $this->assertSame('no_comprado', $d->estado);
        $this->assertSame($this->compras->id, $d->no_comprado_por);
        $this->assertSame('Ya se resolvió con inventario', $d->no_comprado_motivo);

        $this->actingAs($this->compras)->deleteJson($this->url($this->d1), [], $this->headersEmpresa())->assertOk();
        $this->assertSame('pendiente', $this->d1->fresh()->estado);
        $this->assertNull($this->d1->fresh()->no_comprado_motivo);
    }

    public function test_exige_motivo_y_renglon_pendiente_y_permiso(): void
    {
        $this->actingAs($this->compras)->postJson($this->url($this->d1), [], $this->headersEmpresa())->assertStatus(422);

        $this->d1->update(['purchase_order_id' => $this->crearOrden(['requisicion_campo_id' => $this->req->id])->id]);
        $this->actingAs($this->compras)->postJson($this->url($this->d1), ['motivo' => 'x'], $this->headersEmpresa())->assertStatus(422);
        $this->actingAs($this->compras)->deleteJson($this->url($this->d2), [], $this->headersEmpresa())->assertStatus(422); // no estaba marcado

        $ing = $this->crearUsuarioDeCampo([$this->almacenA]);
        $this->actingAs($ing)->postJson($this->url($this->d2), ['motivo' => 'x'], $this->headersEmpresa())->assertForbidden();
    }

    public function test_se_puede_reabrir_un_no_comprado_aunque_la_requisicion_ya_no_tenga_pendientes(): void
    {
        $oc = $this->crearOrden(['requisicion_campo_id' => $this->req->id, 'status' => 'approved']);
        $this->d1->update(['purchase_order_id' => $oc->id]);
        $this->req->update(['status' => 'orden_generada']);

        $this->actingAs($this->compras)->postJson($this->url($this->d2), ['motivo' => 'Por error'], $this->headersEmpresa())->assertOk();
        $this->assertSame('orden_generada', $this->req->fresh()->status);
        $this->assertSame(0, $this->req->fresh()->load('detalles')->productos_pendientes);

        // Sin pendientes ya no admite cotizar, pero sí corregir el «no comprado».
        $this->actingAs($this->compras)->deleteJson($this->url($this->d2), [], $this->headersEmpresa())->assertOk();
        $this->assertSame('pendiente', $this->d2->fresh()->estado);
    }

    public function test_marcar_borra_el_ganador_y_marcar_el_ultimo_pendiente_completa(): void
    {
        $oc = $this->crearOrden(['requisicion_campo_id' => $this->req->id, 'status' => 'completed']);
        $this->d1->update(['purchase_order_id' => $oc->id]);
        $this->req->update(['status' => 'orden_generada']);

        $this->actingAs($this->compras)->postJson($this->url($this->d2), ['motivo' => 'No se necesita'], $this->headersEmpresa())
            ->assertOk()->assertJsonPath('data.status', 'completada');

        // Reabrirlo la regresa a orden_generada.
        $this->actingAs($this->compras)->deleteJson($this->url($this->d2), [], $this->headersEmpresa())
            ->assertOk()->assertJsonPath('data.status', 'orden_generada');
    }
}
