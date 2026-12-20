<?php

namespace App\Services\Compras;

use App\Models\RequisicionCampo;
use App\Models\RequisicionCampoDetalle;
use App\Models\RequisicionCotizacion;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CotizacionService
{
    public function __construct(private EstadoRequisicion $estado)
    {
    }

    public function guardar(RequisicionCampo $req, array $datos, User $user, ?RequisicionCotizacion $cot = null): RequisicionCotizacion
    {
        return DB::transaction(function () use ($req, $datos, $user, $cot) {
            // Mismo orden de bloqueo que generar-orden y elegir ganadores: primero la requisición.
            RequisicionCampo::whereKey($req->id)->lockForUpdate()->first();
            if ($cot) {
                $this->exigirSinRenglonesEnOc($cot, 'editar');
            }

            $cot ??= new RequisicionCotizacion(['requisicion_campo_id' => $req->id, 'created_by' => $user->id]);
            $cot->fill(Arr::only($datos, [
                'supplier_id', 'folio_proveedor', 'fecha', 'vigencia', 'dias_entrega', 'condiciones_pago', 'notas',
            ]))->save();

            $cot->detalles()->delete();
            foreach ($datos['detalles'] as $d) {
                $disponible = (bool) ($d['disponible'] ?? true);
                $cantidad = (float) $d['cantidad'];
                $precio = (float) ($d['precio_unitario'] ?? 0);
                $cot->detalles()->create([
                    'requisicion_detalle_id' => $d['requisicion_detalle_id'],
                    'disponible' => $disponible,
                    'cantidad' => $cantidad,
                    'precio_unitario' => $precio,
                    'tax_rate' => $d['tax_rate'] ?? 16,
                    'subtotal' => $disponible ? round($cantidad * $precio, 4) : 0,
                ]);
            }

            $this->recalcular($cot);

            // Un renglón pendiente que esta cotización ganaba y ya no surte pierde su ganador.
            $surte = $cot->detalles()->where('disponible', true)->where('cantidad', '>', 0)->pluck('requisicion_detalle_id');
            RequisicionCampoDetalle::where('requisicion_campo_id', $req->id)
                ->where('cotizacion_ganadora_id', $cot->id)->pendientes()
                ->whereNotIn('id', $surte)->update(['cotizacion_ganadora_id' => null]);

            $this->estado->recalcular($req->fresh());

            return $cot->fresh(['supplier', 'detalles']);
        });
    }

    public function recalcular(RequisicionCotizacion $cot): void
    {
        $disponibles = $cot->detalles()->where('disponible', true)->get();
        $subtotal = $disponibles->sum(fn ($d) => (float) $d->subtotal);
        $iva = $disponibles->sum(fn ($d) => (float) $d->subtotal * (float) $d->tax_rate / 100);

        $cot->update([
            'subtotal' => round($subtotal, 4),
            'iva' => round($iva, 4),
            'total' => round($subtotal + $iva, 4),
        ]);
    }

    /**
     * Elige (o quita, con null) la cotización que gana cada renglón pendiente.
     * Todo o nada: si una elección no vale, no se guarda ninguna.
     *
     * @param  array<int, array{requisicion_detalle_id:int, cotizacion_id:?int}>  $elecciones
     */
    public function elegirGanadores(RequisicionCampo $req, array $elecciones): void
    {
        DB::transaction(function () use ($req, $elecciones) {
            RequisicionCampo::whereKey($req->id)->lockForUpdate()->first();

            $errores = [];
            $aplicar = [];
            foreach (array_values($elecciones) as $i => $e) {
                $renglon = RequisicionCampoDetalle::where('requisicion_campo_id', $req->id)->find($e['requisicion_detalle_id']);
                if (! $renglon) {
                    $errores["ganadores.$i"] = 'El producto no es de esta requisición.';
                    continue;
                }
                if ($renglon->estado !== RequisicionCampoDetalle::ESTADO_PENDIENTE) {
                    $errores["ganadores.$i"] = "{$renglon->nombre_producto}: ya está en una orden de compra o se marcó como no comprado.";
                    continue;
                }
                $cotId = $e['cotizacion_id'] ?? null;
                if ($cotId !== null) {
                    $surte = RequisicionCotizacion::where('requisicion_campo_id', $req->id)->whereKey($cotId)
                        ->whereHas('detalles', fn ($q) => $q->where('requisicion_detalle_id', $renglon->id)->where('disponible', true)->where('cantidad', '>', 0))
                        ->exists();
                    if (! $surte) {
                        $errores["ganadores.$i"] = "{$renglon->nombre_producto}: esa cotización no lo surte.";
                        continue;
                    }
                }
                $aplicar[] = [$renglon, $cotId];
            }

            if ($errores) {
                throw ValidationException::withMessages($errores);
            }

            foreach ($aplicar as [$renglon, $cotId]) {
                $renglon->update(['cotizacion_ganadora_id' => $cotId]);
            }

            $this->estado->recalcular($req->fresh());
        });
    }

    /**
     * Compatibilidad con el front anterior («elegir ganadora» de toda la
     * requisición): esta cotización gana los renglones pendientes que surte y
     * el resto de los pendientes queda sin ganador.
     */
    public function marcarGanadora(RequisicionCotizacion $cot): void
    {
        DB::transaction(function () use ($cot) {
            $req = RequisicionCampo::whereKey($cot->requisicion_campo_id)->lockForUpdate()->firstOrFail();
            $surte = $cot->detalles()->where('disponible', true)->where('cantidad', '>', 0)->pluck('requisicion_detalle_id');

            RequisicionCampoDetalle::where('requisicion_campo_id', $req->id)->pendientes()
                ->update(['cotizacion_ganadora_id' => null]);
            RequisicionCampoDetalle::where('requisicion_campo_id', $req->id)->pendientes()
                ->whereIn('id', $surte)->update(['cotizacion_ganadora_id' => $cot->id]);

            $this->estado->recalcular($req->fresh());
        });
    }

    public function eliminar(RequisicionCotizacion $cot): void
    {
        DB::transaction(function () use ($cot) {
            $req = RequisicionCampo::whereKey($cot->requisicion_campo_id)->lockForUpdate()->firstOrFail();
            $this->exigirSinRenglonesEnOc($cot, 'eliminar');
            RequisicionCampoDetalle::where('requisicion_campo_id', $req->id)
                ->where('cotizacion_ganadora_id', $cot->id)->pendientes()
                ->update(['cotizacion_ganadora_id' => null]);
            $cot->delete();

            $this->estado->recalcular($req->fresh());
        });
    }

    /** Una cotización con renglones ya en una OC es el respaldo de esa compra: no se toca. */
    private function exigirSinRenglonesEnOc(RequisicionCotizacion $cot, string $accion): void
    {
        $enOc = RequisicionCampoDetalle::where('cotizacion_ganadora_id', $cot->id)->whereNotNull('purchase_order_id')->exists();
        if ($enOc) {
            throw ValidationException::withMessages([
                'cotizacion' => "No se puede {$accion} esta cotización: ya tiene productos en una orden de compra.",
            ]);
        }
    }
}
