<?php

namespace App\Services\Compras;

use App\Models\CosteoAgricola;
use App\Models\PurchaseOrder;
use App\Models\RequisicionCampo;
use App\Models\User;

/**
 * Costeo agrícola estimado de una requisición (tipo_fuente «requisicion»).
 * Se registra por OC al generarla (columna purchase_order_id); si esa OC se
 * cancela, se anula (no llegó nada) o se ajusta a lo que sí se recibió, sin
 * tocar el costeo de las otras OC de la misma requisición.
 */
class CosteoRequisicion
{
    /** Borra (lógico) el costeo estimado de la OC (o, sin OC, todo el de la requisición). */
    public function anular(RequisicionCampo $req, ?PurchaseOrder $oc = null): void
    {
        $req->costeos()
            ->when($oc, fn ($q) => $q->where('purchase_order_id', $oc->id))
            ->get()->each->delete();
    }

    /** Reemplaza el costeo estimado por el de lo que sí se recibió de la OC. */
    public function ajustarARecibido(RequisicionCampo $req, PurchaseOrder $oc, User $user): void
    {
        $this->anular($req, $oc);
        $this->registrar($req, $oc, $user, true);
    }

    /**
     * Costeo a partir de las líneas reales de la OC (no de la requisición:
     * un cambio de cantidades o precios dejaba el costeo desfasado).
     */
    public function registrar(RequisicionCampo $req, PurchaseOrder $oc, User $user, bool $soloRecibido = false): void
    {
        $oc->load(['details.product.category']);
        // Los renglones que tomó esta OC dan el lote y la etapa; si no hay ligados (datos anteriores), todos.
        $detallesRequisicion = $req->detalles()->where('purchase_order_id', $oc->id)->with('product.category')->get();
        if ($detallesRequisicion->isEmpty()) {
            $detallesRequisicion = $req->detalles()->with('product.category')->get();
        }

        // Renglones de la requisición por producto, en orden: se van
        // consumiendo para que dos partidas del mismo producto en etapas
        // distintas no acaben atribuidas a la misma etapa.
        $pendientesPorProducto = $detallesRequisicion->groupBy('product_id')
            ->map(fn ($grupo) => $grupo->values()->all())
            ->all();

        foreach ($oc->details as $linea) {
            $impuesto = 1 + ((float) ($linea->tax_rate ?? 0) / 100);
            $cantidad = (float) ($soloRecibido ? $linea->quantity_received : $linea->quantity_ordered);
            $costoTotal = $cantidad * (float) $linea->unit_price * $impuesto;
            if ($costoTotal <= 0) {
                continue;
            }

            $det = null;
            if (! empty($pendientesPorProducto[$linea->product_id])) {
                $det = array_shift($pendientesPorProducto[$linea->product_id]);
            }

            CosteoAgricola::create([
                'temporada_id' => $req->temporada_id,
                'lote_id' => $det?->lote_id,
                'etapa_id' => $det?->etapa_id,
                'tipo_fuente' => CosteoAgricola::TIPO_FUENTE_REQUISICION,
                'fuente_id' => $req->id,
                'purchase_order_id' => $oc->id,
                'product_id' => $linea->product_id,
                'descripcion' => $det?->nombre_producto ?? $linea->product?->name,
                'categoria' => $this->mapearCategoria($linea->product?->category?->name),
                'cantidad' => $cantidad,
                'unit_id' => $linea->unit_id ?? $det?->unit_id,
                'costo_unitario' => $linea->unit_price,
                'costo_total' => $costoTotal,
                'fecha' => $req->fecha_solicitud,
                'user_id' => $user->id,
                'notas' => "Requisición {$req->numero_requisicion} → OC {$oc->order_number}" . ($soloRecibido ? ' (solo lo recibido; OC cancelada)' : ''),
            ]);
        }
    }

    /**
     * Traduce el nombre de la categoría del producto a una clave de
     * CosteoAgricola::CATEGORIAS.
     */
    private function mapearCategoria(?string $nombreCategoria): string
    {
        if (! $nombreCategoria) {
            return 'otro';
        }

        $normalizado = str_replace(
            ['á', 'é', 'í', 'ó', 'ú', 'ñ'],
            ['a', 'e', 'i', 'o', 'u', 'n'],
            strtolower(trim($nombreCategoria))
        );

        $equivalencias = [
            'fertilizante' => 'fertilizante',
            'agroquimico' => 'agroquimico',
            'semilla' => 'semilla',
            'mano de obra' => 'mano_de_obra',
            'maquinaria' => 'maquinaria',
            'riego' => 'riego',
            'transporte' => 'transporte',
            'empaque' => 'empaque',
        ];

        foreach ($equivalencias as $aguja => $clave) {
            if (str_contains($normalizado, $aguja)) {
                return $clave;
            }
        }

        return 'otro';
    }
}
