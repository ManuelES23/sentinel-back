<?php

namespace Tests\Feature\Compras;

use App\Models\CosteoAgricola;
use App\Models\PurchaseOrder;
use App\Models\RequisicionCampo;
use App\Models\RequisicionCampoDetalle;
use App\Services\Compras\CotizacionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesComprasFixtures;
use Tests\TestCase;

class GanadorPorRenglonEsquemaTest extends TestCase
{
    use RefreshDatabase, CreatesComprasFixtures;

    private function migracion(): object
    {
        return require database_path('migrations/2026_12_19_130000_renglones_ganador_por_producto.php');
    }

    public function test_columnas_nuevas_existen(): void
    {
        foreach (['cotizacion_ganadora_id', 'purchase_order_id', 'no_comprado_at', 'no_comprado_por', 'no_comprado_motivo'] as $c) {
            $this->assertTrue(Schema::hasColumn('requisicion_campo_detalles', $c), "requisicion_campo_detalles.$c");
        }
        $this->assertTrue(Schema::hasColumn('costeos_agricolas', 'purchase_order_id'));
    }

    public function test_estado_del_renglon(): void
    {
        $this->setUpComprasFixtures();
        $req = $this->crearRequisicion($this->crearUsuarioDeCampo([$this->almacenA]), $this->almacenA, 'enviada');
        $renglon = $req->detalles()->first()->fresh();
        $this->assertSame('pendiente', $renglon->estado);

        $renglon->update(['purchase_order_id' => $this->crearOrden()->id]);
        $this->assertSame('en_oc', $renglon->fresh()->estado);

        $renglon->update(['purchase_order_id' => null, 'no_comprado_at' => now()]);
        $this->assertSame('no_comprado', $renglon->fresh()->estado);
    }

    /** Requisición con cotización ganadora que apunta a una OC «muerta»: sus renglones siguen pendientes. */
    private function requisicionConOcMuerta(callable $matar): array
    {
        $this->setUpComprasFixtures();
        $compras = $this->crearUsuarioDeCampo();
        $req = $this->crearRequisicion($this->crearUsuarioDeCampo([$this->almacenA]), $this->almacenA, 'orden_generada', 10);
        $d1 = $req->detalles()->first();
        $cot = app(CotizacionService::class)->guardar($req, [
            'supplier_id' => $this->proveedor->id, 'fecha' => now()->toDateString(),
            'detalles' => [['requisicion_detalle_id' => $d1->id, 'disponible' => true, 'cantidad' => 10, 'precio_unitario' => 95, 'tax_rate' => 16]],
        ], $compras);
        $cot->update(['es_ganadora' => true]);
        $oc = $this->crearOrden(['requisicion_campo_id' => $req->id, 'cotizacion_id' => $cot->id]);
        $req->update(['purchase_order_id' => $oc->id]);
        $costeo = CosteoAgricola::create([
            'temporada_id' => $this->temporada->id, 'tipo_fuente' => 'requisicion', 'fuente_id' => $req->id,
            'product_id' => $this->insumo->id, 'descripcion' => 'x', 'categoria' => 'otro', 'cantidad' => 10,
            'costo_unitario' => 95, 'costo_total' => 1102, 'fecha' => now()->toDateString(), 'user_id' => $compras->id,
        ]);
        $matar($oc);

        $this->migracion()->migrarDatos();

        return [$req->fresh(), $d1->fresh(), $cot, $costeo];
    }

    public function test_migracion_no_toma_una_oc_borrada_como_comprada(): void
    {
        [$req, $d1, $cot] = $this->requisicionConOcMuerta(function ($oc) {
            $oc->details()->delete();
            $oc->delete();
        });

        $this->assertSame('pendiente', $d1->estado);
        $this->assertSame($cot->id, $d1->cotizacion_ganadora_id); // conserva el ganador
        $this->assertNull($req->purchase_order_id);
    }

    public function test_migracion_no_toma_una_oc_cancelada_sin_recibir_como_comprada_y_anula_su_costeo(): void
    {
        [$req, $d1, $cot, $costeo] = $this->requisicionConOcMuerta(fn ($oc) => $oc->update(['status' => 'cancelled']));

        $this->assertSame('pendiente', $d1->estado);
        $this->assertSame($cot->id, $d1->cotizacion_ganadora_id);
        $this->assertNull($req->purchase_order_id);
        $this->assertNotNull($costeo->fresh()->deleted_at);
    }

    public function test_migracion_de_datos_ligan_ganador_oc_y_costeo_y_es_repetible(): void
    {
        $this->setUpComprasFixtures();
        $compras = $this->crearUsuarioDeCampo();
        $req = $this->crearRequisicion($this->crearUsuarioDeCampo([$this->almacenA]), $this->almacenA, 'orden_generada', 10);
        $otro = $req->detalles()->create(['product_id' => null, 'nombre_producto' => 'Servicio', 'cantidad' => 1, 'unit_id' => $this->unidad->id]);
        $d1 = $req->detalles()->orderBy('id')->first();

        $cot = app(CotizacionService::class)->guardar($req, [
            'supplier_id' => $this->proveedor->id, 'fecha' => now()->toDateString(),
            'detalles' => [
                ['requisicion_detalle_id' => $d1->id, 'disponible' => true, 'cantidad' => 10, 'precio_unitario' => 95, 'tax_rate' => 16],
                ['requisicion_detalle_id' => $otro->id, 'disponible' => false, 'cantidad' => 1, 'precio_unitario' => 0, 'tax_rate' => 16],
            ],
        ], $compras);
        $cot->update(['es_ganadora' => true]);
        $oc = $this->crearOrden(['requisicion_campo_id' => $req->id, 'cotizacion_id' => $cot->id]);
        $req->update(['purchase_order_id' => $oc->id]);
        $costeo = CosteoAgricola::create([
            'temporada_id' => $this->temporada->id, 'tipo_fuente' => 'requisicion', 'fuente_id' => $req->id,
            'product_id' => $this->insumo->id, 'descripcion' => 'x', 'categoria' => 'otro', 'cantidad' => 10,
            'costo_unitario' => 95, 'costo_total' => 1102, 'fecha' => now()->toDateString(), 'user_id' => $compras->id,
        ]);

        $this->migracion()->migrarDatos();
        $this->migracion()->migrarDatos(); // repetible

        $this->assertSame($cot->id, $d1->fresh()->cotizacion_ganadora_id);
        $this->assertSame($oc->id, $d1->fresh()->purchase_order_id);
        // El renglón que la cotización no surte y que no está en la OC no se compró: queda cerrado,
        // para que la requisición no se quede con «productos pendientes» que nunca tuvieron cómo cumplirse.
        $this->assertNull($otro->fresh()->cotizacion_ganadora_id);
        $this->assertNull($otro->fresh()->purchase_order_id);
        $this->assertSame('no_comprado', $otro->fresh()->estado);
        $this->assertSame($oc->id, $costeo->fresh()->purchase_order_id);
    }
}
