<?php

namespace App\Services\Compras;

use App\Models\PurchaseOrder;
use App\Models\RequisicionCampo;
use App\Models\RequisicionCotizacion;

/**
 * Deja la requisición coherente con sus renglones. Nadie escribe el `status`
 * de Compras a mano: se calcula aquí cada vez que cambia un ganador, una OC
 * o un renglón «no comprado».
 *
 *   todo renglón cerrado (no comprado, o en una OC completada/cancelada) → completada
 *   algún renglón en una OC                                              → orden_generada
 *   algún renglón con ganador                                            → cotizada
 *   hay cotizaciones                                                     → en_cotizacion
 *   si no                                                                → enviada
 *
 * Una OC cancelada sin nada recibido ya soltó sus renglones (lo hace
 * SincronizadorRequisicion antes de llamar aquí), así que un renglón ligado a
 * una OC cancelada es uno que sí recibió algo y queda cerrado.
 */
class EstadoRequisicion
{
    private const ESTADOS_DE_COMPRAS = [
        RequisicionCampo::STATUS_ENVIADA,
        RequisicionCampo::STATUS_EN_COTIZACION,
        RequisicionCampo::STATUS_COTIZADA,
        RequisicionCampo::STATUS_ORDEN_GENERADA,
        RequisicionCampo::STATUS_COMPLETADA,
    ];

    public function recalcular(RequisicionCampo $req): void
    {
        $this->sincronizarGanadoras($req);

        if (! in_array($req->status, self::ESTADOS_DE_COMPRAS, true)) {
            return;
        }

        $detalles = $req->detalles()->with('ordenCompra:id,status')->get();
        if ($detalles->isEmpty()) {
            return;
        }

        $cerrado = fn ($d) => $d->no_comprado_at !== null
            || ($d->purchase_order_id && in_array($d->ordenCompra?->status, [PurchaseOrder::STATUS_COMPLETED, PurchaseOrder::STATUS_CANCELLED], true));

        if ($detalles->every($cerrado)) {
            $status = RequisicionCampo::STATUS_COMPLETADA;
        } elseif ($detalles->contains(fn ($d) => $d->purchase_order_id)) {
            $status = RequisicionCampo::STATUS_ORDEN_GENERADA;
        } elseif ($detalles->contains(fn ($d) => $d->cotizacion_ganadora_id)) {
            $status = RequisicionCampo::STATUS_COTIZADA;
        } elseif ($req->cotizaciones()->exists()) {
            $status = RequisicionCampo::STATUS_EN_COTIZACION;
        } else {
            $status = RequisicionCampo::STATUS_ENVIADA;
        }

        $req->update([
            'status' => $status,
            'purchase_order_id' => $this->ordenMasReciente($req),
        ]);
    }

    /** `es_ganadora` es derivada: true en la cotización que ganó al menos un renglón. */
    private function sincronizarGanadoras(RequisicionCampo $req): void
    {
        $ganadoras = $req->detalles()->whereNotNull('cotizacion_ganadora_id')->distinct()->pluck('cotizacion_ganadora_id');

        RequisicionCotizacion::where('requisicion_campo_id', $req->id)->whereNotIn('id', $ganadoras)->where('es_ganadora', true)->update(['es_ganadora' => false]);
        if ($ganadoras->isNotEmpty()) {
            RequisicionCotizacion::where('requisicion_campo_id', $req->id)->whereIn('id', $ganadoras)->where('es_ganadora', false)->update(['es_ganadora' => true]);
        }
    }

    /** Dato histórico para el front viejo: la OC más reciente que no se canceló vacía. */
    private function ordenMasReciente(RequisicionCampo $req): ?int
    {
        return $req->ordenes()->withSum('details as recibido', 'quantity_received')->orderByDesc('id')->get()
            ->first(fn ($oc) => $oc->status !== PurchaseOrder::STATUS_CANCELLED || (float) $oc->recibido > 0)?->id;
    }
}
