<?php

namespace App\Services\Compras;

use App\Models\CosteoAgricola;
use App\Models\PurchaseOrder;
use App\Models\RequisicionCampo;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Genera la OC (borrador) a partir de la cotización ganadora de una
 * requisición y registra el costeo agrícola de sus líneas.
 */
class GeneradorOrdenCompra
{
    public function __construct(private CosteoRequisicion $costeo)
    {
    }

    public function desdeCotizacion(RequisicionCampo $req, array $datos, User $user): PurchaseOrder
    {
        $ganadora = $req->cotizacionGanadora()->with(['supplier', 'detalles.requisicionDetalle'])->first();
        if ($req->status !== RequisicionCampo::STATUS_COTIZADA || ! $ganadora) {
            throw ValidationException::withMessages(['requisicion' => 'Primero elige la cotización ganadora.']);
        }

        return DB::transaction(function () use ($req, $datos, $user, $ganadora) {
            $supplier = $ganadora->supplier;
            $esperada = $datos['expected_date'] ?? ($ganadora->dias_entrega !== null
                ? Carbon::parse($datos['order_date'])->addDays($ganadora->dias_entrega)->toDateString()
                : null);

            $oc = PurchaseOrder::create([
                'order_number' => PurchaseOrder::generateOrderNumber(),
                'enterprise_id' => $req->enterprise_id,
                'almacen_destino_id' => $req->almacen_id,
                'requisicion_campo_id' => $req->id,
                'cotizacion_id' => $ganadora->id,
                'supplier_id' => $supplier->id,
                'order_date' => $datos['order_date'],
                'expected_date' => $esperada,
                'status' => PurchaseOrder::STATUS_DRAFT,
                'currency_code' => 'MXN',
                'payment_terms' => $supplier->has_credit ? ($supplier->payment_terms ?? 0) : 0,
                'payment_conditions' => $ganadora->condiciones_pago,
                'notes' => trim(($datos['notes'] ?? '') . "\nGenerada desde Requisición: {$req->numero_requisicion}"),
                'requested_by' => $req->solicitante?->name ?? '',
                'created_by' => $user->id,
                'metadata' => ['requisicion_campo_id' => $req->id, 'temporada_id' => $req->temporada_id],
            ]);

            $linea = 0;
            foreach ($ganadora->detalles as $det) {
                $renglon = $det->requisicionDetalle;
                if (! $det->disponible || (float) $det->cantidad <= 0 || ! $renglon?->product_id) {
                    continue;
                }
                $oc->details()->create([
                    'product_id' => $renglon->product_id,
                    'quantity_ordered' => $det->cantidad,
                    'unit_id' => $renglon->unit_id,
                    'unit_price' => $det->precio_unitario,
                    'tax_rate' => $det->tax_rate,
                    'line_number' => ++$linea,
                ]);
            }

            $oc->recalculateTotals();
            $req->update(['status' => RequisicionCampo::STATUS_ORDEN_GENERADA, 'purchase_order_id' => $oc->id]);
            $this->costeo->registrar($req, $oc, $user);

            return $oc->fresh(['supplier', 'details.product', 'details.unit']);
        });
    }
}
