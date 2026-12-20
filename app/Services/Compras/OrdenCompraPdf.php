<?php

namespace App\Services\Compras;

use App\Models\PurchaseOrder;
use Barryvdh\DomPDF\Facade\Pdf;

/**
 * PDF de la orden de compra (versión única: la descarga y el correo al proveedor
 * usan este mismo documento). Datos de la empresa de la OC, no fijos en código.
 */
class OrdenCompraPdf
{
    public function html(PurchaseOrder $oc): string
    {
        return view('pdf.compras.orden-compra', $this->datos($oc))->render();
    }

    public function contenido(PurchaseOrder $oc): string
    {
        return Pdf::loadHTML($this->html($oc))->setPaper('letter')->output();
    }

    public function nombreArchivo(PurchaseOrder $oc): string
    {
        return preg_replace('/[^A-Za-z0-9._-]+/', '-', $oc->order_number ?: 'orden') . '.pdf';
    }

    private function datos(PurchaseOrder $oc): array
    {
        $oc->loadMissing(['empresa', 'supplier', 'details.product', 'details.unit']);

        $renglones = $oc->details->map(function ($d) {
            $base = (float) $d->quantity_ordered * (float) $d->unit_price;
            $descuento = $base * ((float) $d->discount_percent / 100);
            $iva = ($base - $descuento) * ((float) $d->tax_rate / 100);

            return [
                'producto' => $d->product?->name ?: ($d->product_name ?? 'Producto'),
                'cantidad' => (float) $d->quantity_ordered,
                'unidad' => $d->unit?->abbreviation ?: $d->unit?->name,
                'precio' => (float) $d->unit_price,
                'descuento_pct' => (float) $d->discount_percent,
                'iva_pct' => (float) $d->tax_rate,
                'base' => $base, 'descuento' => $descuento, 'iva' => $iva,
                'total' => $base - $descuento + $iva,
            ];
        });

        return [
            'oc' => $oc,
            'empresa' => $oc->empresa,
            'proveedor' => $oc->supplier,
            'renglones' => $renglones,
            'moneda' => $oc->currency_code ?: 'MXN',
            'subtotal' => $renglones->sum('base'),
            'descuento' => $renglones->sum('descuento') + (float) $oc->discount_amount,
            'iva' => $renglones->sum('iva'),
            'total' => $renglones->sum('total') - (float) $oc->discount_amount,
        ];
    }
}
