<?php

namespace App\Services\Compras;

use App\Models\PurchaseOrder;
use App\Models\RequisicionCampo;
use App\Models\User;

/**
 * Deja la requisición de campo (y su costeo estimado) de acuerdo con el
 * estado de su OC. Se llama dentro de la transacción de quien cambió la OC
 * (cancelarla o deshacer una recepción).
 *
 *   OC cancelada sin nada recibido → requisición «cotizada» (se puede volver
 *                                    a generar la OC) y costeo anulado.
 *   OC cancelada con algo recibido → requisición «completada» y costeo
 *                                    ajustado a lo recibido.
 *   OC completada                  → «completada».
 *   Cualquier otro estado          → «orden_generada».
 */
class SincronizadorRequisicion
{
    public function __construct(private CosteoRequisicion $costeo)
    {
    }

    public function sincronizar(PurchaseOrder $oc, User $user): void
    {
        if (! $oc->requisicion_campo_id) {
            return;
        }

        $req = RequisicionCampo::whereKey($oc->requisicion_campo_id)->lockForUpdate()->first();
        // Solo la requisición que sigue ligada a esta OC (no la que ya pasó a otra).
        if (! $req
            || ! in_array($req->status, [RequisicionCampo::STATUS_ORDEN_GENERADA, RequisicionCampo::STATUS_COMPLETADA], true)
            || ($req->purchase_order_id && (int) $req->purchase_order_id !== (int) $oc->id)) {
            return;
        }

        $recibido = (float) $oc->details()->sum('quantity_received');

        if ($oc->status === PurchaseOrder::STATUS_CANCELLED) {
            if ($recibido > 0) {
                $req->update(['status' => RequisicionCampo::STATUS_COMPLETADA]);
                $this->costeo->ajustarARecibido($req, $oc, $user);
            } else {
                $req->update(['status' => RequisicionCampo::STATUS_COTIZADA, 'purchase_order_id' => null]);
                $this->costeo->anular($req);
            }

            return;
        }

        $req->update(['status' => $oc->status === PurchaseOrder::STATUS_COMPLETED
            ? RequisicionCampo::STATUS_COMPLETADA
            : RequisicionCampo::STATUS_ORDEN_GENERADA]);
    }
}
