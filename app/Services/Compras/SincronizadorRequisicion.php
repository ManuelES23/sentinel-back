<?php

namespace App\Services\Compras;

use App\Models\PurchaseOrder;
use App\Models\RequisicionCampo;
use App\Models\User;

/**
 * Deja la requisición de campo (sus renglones y su costeo estimado) de acuerdo
 * con el estado de UNA de sus OC. Se llama dentro de la transacción de quien
 * cambió la OC (cancelarla o deshacer una recepción). Las otras OC de la
 * misma requisición no se tocan.
 *
 *   OC cancelada sin nada recibido → sus renglones vuelven a pendientes (sin
 *                                    ganador) y su costeo se anula.
 *   OC cancelada con algo recibido → sus renglones quedan cerrados con lo
 *                                    recibido y su costeo se ajusta a eso.
 *   Cualquier otro estado          → solo se recalcula el estado de la requisición.
 */
class SincronizadorRequisicion
{
    public function __construct(private CosteoRequisicion $costeo, private EstadoRequisicion $estado)
    {
    }

    /**
     * Una OC en borrador se borra: sus renglones vuelven a pendientes (sin ganador)
     * y su costeo estimado se anula, igual que al cancelarla sin recibir.
     */
    public function liberar(PurchaseOrder $oc): void
    {
        if (! $oc->requisicion_campo_id) {
            return;
        }

        $req = RequisicionCampo::whereKey($oc->requisicion_campo_id)->lockForUpdate()->first();
        if (! $req) {
            return;
        }

        $req->detalles()->where('purchase_order_id', $oc->id)
            ->update(['purchase_order_id' => null, 'cotizacion_ganadora_id' => null]);
        $this->costeo->anular($req, $oc);
        $this->estado->recalcular($req->fresh());
    }

    public function sincronizar(PurchaseOrder $oc, User $user): void
    {
        if (! $oc->requisicion_campo_id) {
            return;
        }

        $req = RequisicionCampo::whereKey($oc->requisicion_campo_id)->lockForUpdate()->first();
        if (! $req || ! in_array($req->status, [RequisicionCampo::STATUS_ORDEN_GENERADA, RequisicionCampo::STATUS_COMPLETADA], true)) {
            return;
        }

        if ($oc->status === PurchaseOrder::STATUS_CANCELLED) {
            if ((float) $oc->details()->sum('quantity_received') > 0) {
                $this->costeo->ajustarARecibido($req, $oc, $user);
            } else {
                $req->detalles()->where('purchase_order_id', $oc->id)
                    ->update(['purchase_order_id' => null, 'cotizacion_ganadora_id' => null]);
                $this->costeo->anular($req, $oc);
            }
        }

        $this->estado->recalcular($req->fresh());
    }
}
