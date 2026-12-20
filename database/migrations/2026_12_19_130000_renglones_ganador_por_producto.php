<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Compras SF · Entrega 2: el ganador y la OC pasan de la requisición al
 * renglón (varios proveedores por requisición) y el costeo estimado se liga
 * a su OC. Repetible: cada columna y cada dato se revisa antes de escribir.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('requisicion_campo_detalles', function (Blueprint $table) {
            if (! Schema::hasColumn('requisicion_campo_detalles', 'cotizacion_ganadora_id')) {
                $table->foreignId('cotizacion_ganadora_id')->nullable()->constrained('requisicion_cotizaciones')->nullOnDelete();
            }
            if (! Schema::hasColumn('requisicion_campo_detalles', 'purchase_order_id')) {
                $table->foreignId('purchase_order_id')->nullable()->constrained('purchase_orders')->nullOnDelete();
            }
            if (! Schema::hasColumn('requisicion_campo_detalles', 'no_comprado_at')) {
                $table->timestamp('no_comprado_at')->nullable();
            }
            if (! Schema::hasColumn('requisicion_campo_detalles', 'no_comprado_por')) {
                $table->foreignId('no_comprado_por')->nullable()->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('requisicion_campo_detalles', 'no_comprado_motivo')) {
                $table->string('no_comprado_motivo', 500)->nullable();
            }
        });

        Schema::table('costeos_agricolas', function (Blueprint $table) {
            if (! Schema::hasColumn('costeos_agricolas', 'purchase_order_id')) {
                $table->foreignId('purchase_order_id')->nullable()->constrained('purchase_orders')->nullOnDelete();
            }
        });

        $this->migrarDatos();
    }

    /** Pública para poder probarla con datos (la prueba la llama a mano). */
    public function migrarDatos(): void
    {
        // Renglones que la cotización ganadora surtía → su ganador.
        DB::table('requisicion_cotizaciones')->where('es_ganadora', true)->whereNull('deleted_at')->orderBy('id')->each(function ($cot) {
            $renglones = DB::table('requisicion_cotizacion_detalles')
                ->where('cotizacion_id', $cot->id)->where('disponible', true)->where('cantidad', '>', 0)
                ->pluck('requisicion_detalle_id');
            if ($renglones->isNotEmpty()) {
                DB::table('requisicion_campo_detalles')
                    ->whereIn('id', $renglones)->whereNull('cotizacion_ganadora_id')
                    ->update(['cotizacion_ganadora_id' => $cot->id]);
            }
        });

        // Renglones que tomó la OC de la requisición (los productos de sus líneas) y su costeo.
        DB::table('requisiciones_campo')->whereNotNull('purchase_order_id')->orderBy('id')->each(function ($req) {
            // Una OC borrada, o cancelada sin recibir nada, no compró nada: la requisición vuelve a
            // tener sus renglones pendientes (con su ganador) y el costeo de esa OC no cuenta.
            $oc = DB::table('purchase_orders')->where('id', $req->purchase_order_id)->first();
            $recibido = $oc ? (float) DB::table('purchase_order_details')->where('purchase_order_id', $oc->id)->sum('quantity_received') : 0;
            if (! $oc || $oc->deleted_at !== null || ($oc->status === 'cancelled' && $recibido <= 0)) {
                DB::table('costeos_agricolas')
                    ->where('tipo_fuente', 'requisicion')->where('fuente_id', $req->id)->whereNull('deleted_at')
                    ->update(['deleted_at' => now()]);
                DB::table('requisiciones_campo')->where('id', $req->id)->update([
                    'purchase_order_id' => null,
                    'status' => $req->status === 'orden_generada' ? 'cotizada' : $req->status,
                ]);

                return;
            }

            $productos = DB::table('purchase_order_details')->where('purchase_order_id', $req->purchase_order_id)->pluck('product_id');
            if ($productos->isNotEmpty()) {
                DB::table('requisicion_campo_detalles')
                    ->where('requisicion_campo_id', $req->id)->whereIn('product_id', $productos)->whereNull('purchase_order_id')
                    ->update(['purchase_order_id' => $req->purchase_order_id]);
            }
            DB::table('costeos_agricolas')
                ->where('tipo_fuente', 'requisicion')->where('fuente_id', $req->id)->whereNull('purchase_order_id')
                ->update(['purchase_order_id' => $req->purchase_order_id]);

            // Antes una requisición tenía una sola OC: lo que no quedó en ella (p. ej. un renglón sin
            // producto) no se compró; si no, la requisición quedaría con «productos pendientes» para siempre.
            DB::table('requisicion_campo_detalles')
                ->where('requisicion_campo_id', $req->id)->whereNull('purchase_order_id')->whereNull('no_comprado_at')
                ->update([
                    'no_comprado_at' => now(),
                    'no_comprado_motivo' => 'No quedó en la orden de compra de la requisición (anterior al cambio de varios proveedores).',
                ]);
        });
    }

    public function down(): void
    {
        Schema::table('costeos_agricolas', function (Blueprint $table) {
            if (Schema::hasColumn('costeos_agricolas', 'purchase_order_id')) {
                $table->dropConstrainedForeignId('purchase_order_id');
            }
        });
        Schema::table('requisicion_campo_detalles', function (Blueprint $table) {
            foreach (['cotizacion_ganadora_id', 'purchase_order_id', 'no_comprado_por'] as $c) {
                if (Schema::hasColumn('requisicion_campo_detalles', $c)) {
                    $table->dropConstrainedForeignId($c);
                }
            }
            foreach (['no_comprado_at', 'no_comprado_motivo'] as $c) {
                if (Schema::hasColumn('requisicion_campo_detalles', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
    }
};
