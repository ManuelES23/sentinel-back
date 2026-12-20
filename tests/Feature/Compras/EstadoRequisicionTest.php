<?php

namespace Tests\Feature\Compras;

use App\Models\RequisicionCampo;
use App\Models\RequisicionCotizacion;
use App\Services\Compras\CotizacionService;
use App\Services\Compras\EstadoRequisicion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesComprasFixtures;
use Tests\TestCase;

class EstadoRequisicionTest extends TestCase
{
    use RefreshDatabase, CreatesComprasFixtures;

    private RequisicionCampo $req;
    private $compras;
    private $d1;
    private $d2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpComprasFixtures();
        $this->compras = $this->crearUsuarioDeCampo();
        $this->req = $this->crearRequisicion($this->crearUsuarioDeCampo([$this->almacenA]), $this->almacenA, 'enviada', 10);
        $this->req->detalles()->create(['product_id' => $this->insumo->id, 'nombre_producto' => 'Otro', 'cantidad' => 3, 'unit_id' => $this->unidad->id]);
        [$this->d1, $this->d2] = $this->req->detalles()->orderBy('id')->get()->all();
    }

    private function recalcular(): string
    {
        app(EstadoRequisicion::class)->recalcular($this->req->fresh());

        return $this->req->fresh()->status;
    }

    private function cotizar($proveedor): RequisicionCotizacion
    {
        return app(CotizacionService::class)->guardar($this->req->fresh(), [
            'supplier_id' => $proveedor->id, 'fecha' => now()->toDateString(),
            'detalles' => [
                ['requisicion_detalle_id' => $this->d1->id, 'disponible' => true, 'cantidad' => 10, 'precio_unitario' => 50, 'tax_rate' => 16],
                ['requisicion_detalle_id' => $this->d2->id, 'disponible' => true, 'cantidad' => 3, 'precio_unitario' => 80, 'tax_rate' => 16],
            ],
        ], $this->compras);
    }

    public function test_sin_cotizaciones_es_enviada(): void
    {
        $this->assertSame('enviada', $this->recalcular());
    }

    public function test_con_cotizaciones_sin_ganador_es_en_cotizacion_y_con_ganador_cotizada(): void
    {
        $cot = $this->cotizar($this->proveedor);
        $this->assertSame('en_cotizacion', $this->recalcular());

        $this->d1->update(['cotizacion_ganadora_id' => $cot->id]);
        $this->assertSame('cotizada', $this->recalcular());
    }

    public function test_es_ganadora_es_derivada_de_los_renglones(): void
    {
        $a = $this->cotizar($this->proveedor);
        $b = $this->cotizar($this->proveedor2);
        $this->d1->update(['cotizacion_ganadora_id' => $a->id]);
        $this->d2->update(['cotizacion_ganadora_id' => $b->id]);
        $this->recalcular();
        $this->assertTrue($a->fresh()->es_ganadora);
        $this->assertTrue($b->fresh()->es_ganadora);

        $this->d2->update(['cotizacion_ganadora_id' => null]);
        $this->recalcular();
        $this->assertTrue($a->fresh()->es_ganadora);
        $this->assertFalse($b->fresh()->es_ganadora);
    }

    public function test_con_un_renglon_en_oc_activa_es_orden_generada_con_pendientes(): void
    {
        $this->d1->update(['purchase_order_id' => $this->crearOrden(['requisicion_campo_id' => $this->req->id])->id]);
        $this->assertSame('orden_generada', $this->recalcular());
        $this->assertSame(1, $this->req->fresh()->load('detalles')->productos_pendientes);
    }

    public function test_completada_cuando_todo_renglon_esta_cerrado(): void
    {
        $oc = $this->crearOrden(['requisicion_campo_id' => $this->req->id, 'status' => 'completed']);
        $this->d1->update(['purchase_order_id' => $oc->id]);
        $this->d2->update(['no_comprado_at' => now(), 'no_comprado_motivo' => 'Ya no se necesita']);
        $this->assertSame('completada', $this->recalcular());
    }

    public function test_oc_cancelada_con_recibido_cuenta_como_cerrada_y_oc_activa_no(): void
    {
        $cancelada = $this->crearOrden(['requisicion_campo_id' => $this->req->id, 'status' => 'cancelled']);
        $activa = $this->crearOrden(['requisicion_campo_id' => $this->req->id, 'status' => 'approved']);
        $this->d1->update(['purchase_order_id' => $cancelada->id]);
        $this->d2->update(['purchase_order_id' => $activa->id]);
        $this->assertSame('orden_generada', $this->recalcular());

        $activa->update(['status' => 'completed']);
        $this->assertSame('completada', $this->recalcular());
    }

    public function test_todo_no_comprado_sin_oc_se_completa(): void
    {
        $this->d1->update(['no_comprado_at' => now()]);
        $this->d2->update(['no_comprado_at' => now()]);
        $this->assertSame('completada', $this->recalcular());
    }

    public function test_estados_fuera_de_compras_no_se_tocan(): void
    {
        foreach (['borrador', 'rechazada', 'cancelada'] as $status) {
            $this->req->update(['status' => $status]);
            $this->assertSame($status, $this->recalcular());
        }
    }

    public function test_el_puntero_a_la_oc_apunta_a_la_mas_reciente_que_sigue_viva(): void
    {
        $vieja = $this->crearOrden(['requisicion_campo_id' => $this->req->id, 'status' => 'approved']);
        $vacia = $this->crearOrden(['requisicion_campo_id' => $this->req->id, 'status' => 'cancelled']);
        $this->d1->update(['purchase_order_id' => $vieja->id]);
        $this->recalcular();
        $this->assertSame($vieja->id, $this->req->fresh()->purchase_order_id);
        $this->assertNotSame($vacia->id, $this->req->fresh()->purchase_order_id);
    }
}
