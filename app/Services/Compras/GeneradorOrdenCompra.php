<?php

namespace App\Services\Compras;

use App\Models\PurchaseOrder;
use App\Models\RequisicionCampo;
use App\Models\RequisicionCampoDetalle;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Genera las OC (borrador) de una requisición: una por proveedor ganador,
 * con los renglones pendientes que tienen ganador, y registra el costeo
 * agrícola de cada OC. Lo que nadie ganó queda pendiente.
 */
class GeneradorOrdenCompra
{
    public function __construct(private CosteoRequisicion $costeo, private EstadoRequisicion $estado)
    {
    }

    /** @return Collection<int, PurchaseOrder> */
    public function desdeGanadores(RequisicionCampo $req, array $datos, User $user): Collection
    {
        return DB::transaction(function () use ($req, $datos, $user) {
            $req = RequisicionCampo::whereKey($req->id)->lockForUpdate()->firstOrFail();

            // Solo lo que se puede comprar: pendiente, con ganador, con producto y que la ganadora surta.
            $listos = RequisicionCampoDetalle::where('requisicion_campo_id', $req->id)->pendientes()
                ->whereNotNull('cotizacion_ganadora_id')->whereNotNull('product_id')
                ->with(['cotizacionGanadora.supplier'])->orderBy('id')->get()
                ->map(function ($renglon) {
                    $linea = $renglon->cotizacionGanadora?->detalles()->where('requisicion_detalle_id', $renglon->id)->first();

                    return $linea && $linea->disponible && (float) $linea->cantidad > 0 ? [$renglon, $linea] : null;
                })->filter()->values();

            if ($listos->isEmpty()) {
                throw ValidationException::withMessages(['requisicion' => 'Elige un proveedor ganador para al menos un producto pendiente.']);
            }

            $ordenes = $listos->groupBy(fn ($par) => $par[0]->cotizacionGanadora->supplier_id)->sortKeys()
                ->map(fn ($grupo) => $this->crearOrden($req, $grupo, $datos, $user))
                ->values();

            $this->estado->recalcular($req->fresh());

            return $ordenes;
        });
    }

    /** @param Collection<int, array{0:RequisicionCampoDetalle, 1:\App\Models\RequisicionCotizacionDetalle}> $grupo */
    private function crearOrden(RequisicionCampo $req, Collection $grupo, array $datos, User $user): PurchaseOrder
    {
        // La cotización más reciente del proveedor entre los renglones incluidos da las condiciones.
        $referencia = $grupo->map(fn ($par) => $par[0]->cotizacionGanadora)->sortByDesc('id')->first();
        $supplier = $referencia->supplier;
        $esperada = $datos['expected_date'] ?? ($referencia->dias_entrega !== null
            ? Carbon::parse($datos['order_date'])->addDays($referencia->dias_entrega)->toDateString()
            : null);

        $oc = PurchaseOrder::create([
            'order_number' => PurchaseOrder::generateOrderNumber(),
            'enterprise_id' => $req->enterprise_id,
            'almacen_destino_id' => $req->almacen_id,
            'requisicion_campo_id' => $req->id,
            'cotizacion_id' => $referencia->id,
            'supplier_id' => $supplier->id,
            'order_date' => $datos['order_date'],
            'expected_date' => $esperada,
            'status' => PurchaseOrder::STATUS_DRAFT,
            'currency_code' => 'MXN',
            'payment_terms' => $supplier->has_credit ? ($supplier->payment_terms ?? 0) : 0,
            'payment_conditions' => $referencia->condiciones_pago,
            'notes' => trim(($datos['notes'] ?? '') . "\nGenerada desde Requisición: {$req->numero_requisicion}"),
            'requested_by' => $req->solicitante?->name ?? '',
            'created_by' => $user->id,
            'metadata' => ['requisicion_campo_id' => $req->id, 'temporada_id' => $req->temporada_id],
        ]);

        $linea = 0;
        foreach ($grupo as [$renglon, $det]) {
            $oc->details()->create([
                'product_id' => $renglon->product_id,
                'quantity_ordered' => $det->cantidad,
                'unit_id' => $renglon->unit_id,
                'unit_price' => $det->precio_unitario,
                'tax_rate' => $det->tax_rate,
                'line_number' => ++$linea,
            ]);
            $renglon->update(['purchase_order_id' => $oc->id]);
        }

        $oc->recalculateTotals();
        $this->costeo->registrar($req, $oc, $user);

        return $oc->fresh(['supplier', 'details.product', 'details.unit']);
    }
}
