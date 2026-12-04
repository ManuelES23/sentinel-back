<?php

namespace App\Services\Compras;

use App\Models\AccountPayable;
use App\Models\InventoryMovement;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderDetail;
use App\Models\PurchaseReceipt;
use App\Models\User;
use App\Services\ActivosFijos\UnidadesVigentes;
use App\Services\Inventory\AplicadorStock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Deshace una recepción ya confirmada, el inverso de ConfirmadorRecepcion,
 * en una sola transacción: saca el stock (si sus capas siguen intactas),
 * cancela el movimiento COMPRA, resta lo recibido de la OC y recalcula su
 * estado, regresa la requisición y cancela la cuenta por pagar.
 *
 * Si el movimiento ya se había cancelado desde Inventario (antes de que
 * eso se bloqueara), no vuelve a tocar el stock: solo pone en orden la OC,
 * la requisición y la cuenta por pagar.
 */
class ReversorRecepcion
{
    public function __construct(
        private AplicadorStock $stock,
        private UnidadesVigentes $unidades,
        private SincronizadorRequisicion $requisicion,
    ) {
    }

    public function deshacer(PurchaseReceipt $recepcion, User $user, string $motivo): PurchaseReceipt
    {
        return DB::transaction(function () use ($recepcion, $user, $motivo) {
            $rec = PurchaseReceipt::whereKey($recepcion->id)->lockForUpdate()->firstOrFail();
            if ($rec->status !== PurchaseReceipt::STATUS_COMPLETED) {
                throw ValidationException::withMessages(['recepcion' => 'Solo se deshace una entrada ya confirmada.']);
            }

            $oc = PurchaseOrder::whereKey($rec->purchase_order_id)->lockForUpdate()->first();
            $rec->load('details');

            $cxp = AccountPayable::where('purchase_receipt_id', $rec->id)->lockForUpdate()->get();
            if ($cxp->contains(fn (AccountPayable $c) => $c->status !== AccountPayable::STATUS_CANCELLED
                && ((float) $c->amount_paid > 0 || in_array($c->status, [AccountPayable::STATUS_PAID, AccountPayable::STATUS_PARTIAL], true)))) {
                throw ValidationException::withMessages(['recepcion' => 'La cuenta por pagar de esta entrada ya tiene pagos; cancélalos primero en Contabilidad.']);
            }

            if ($this->unidades->hayVigentesEnRecepcion((int) $rec->id)) {
                throw ValidationException::withMessages(['recepcion' => 'Esta entrada respalda activos fijos vigentes o por dar de alta. '
                    . 'Descarta las unidades pendientes o da de baja los activos primero.']);
            }

            $this->sacarStock($rec, $user, $motivo);

            if ($oc) {
                foreach ($rec->details as $d) {
                    $cantidad = (float) $d->quantity_accepted;
                    if ($d->purchase_order_detail_id && $cantidad > 0) {
                        $linea = PurchaseOrderDetail::whereKey($d->purchase_order_detail_id)->lockForUpdate()->first();
                        $linea?->update(['quantity_received' => max(0, round((float) $linea->quantity_received - $cantidad, 4))]);
                    }
                }
                $oc->refresh();
                $oc->updateStatusFromReceipts();
                $this->requisicion->sincronizar($oc, $user);
            }

            foreach ($cxp as $c) {
                if ($c->status !== AccountPayable::STATUS_CANCELLED) {
                    $c->update([
                        'status' => AccountPayable::STATUS_CANCELLED,
                        'balance' => 0,
                        'cancelled_by' => $user->id,
                        'cancelled_at' => now(),
                        'cancellation_reason' => "Entrada {$rec->receipt_number} deshecha: {$motivo}",
                    ]);
                }
            }

            $rec->update([
                'status' => PurchaseReceipt::STATUS_CANCELLED,
                'cancelled_by' => $user->id,
                'cancelled_at' => now(),
                'cancellation_reason' => $motivo,
            ]);

            return $rec->fresh(['inventoryMovement', 'accountPayable', 'purchaseOrder']);
        });
    }

    private function sacarStock(PurchaseReceipt $rec, User $user, string $motivo): void
    {
        $mov = $rec->inventory_movement_id
            ? InventoryMovement::whereKey($rec->inventory_movement_id)->lockForUpdate()->first()
            : null;

        if (! $mov || $mov->status === 'cancelled') {
            return; // Ya se había sacado desde Inventario.
        }

        foreach ($mov->details as $detalle) {
            // Si parte de la entrada ya se usó (salida, aplicación, producción), el motor lanza un 422.
            $this->stock->revertirEntrada($detalle, (int) $mov->destination_entity_id, $mov->destination_entity_type, $mov);
        }

        $mov->update([
            'status' => 'cancelled',
            'cancelled_at' => now(),
            'cancelled_by' => $user->id,
            'cancellation_reason' => "Entrada {$rec->receipt_number} deshecha desde Compras: {$motivo}",
        ]);
    }
}
