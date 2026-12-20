<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('solicitudes_cotizacion_proveedor')) {
            Schema::create('solicitudes_cotizacion_proveedor', function (Blueprint $table) {
                $table->id();
                $table->foreignId('requisicion_campo_id')->constrained('requisiciones_campo')->cascadeOnDelete();
                $table->foreignId('supplier_id')->constrained('suppliers');
                $table->char('token_hash', 64)->unique();
                $table->date('fecha_limite');
                $table->json('renglones_ids');
                $table->foreignId('created_by')->constrained('users');
                $table->string('correo_enviado_a', 190)->nullable();
                $table->timestamp('correo_enviado_at')->nullable();
                $table->timestamp('respondida_at')->nullable();
                $table->foreignId('cotizacion_id')->nullable()->constrained('requisicion_cotizaciones')->nullOnDelete();
                $table->timestamp('revocada_at')->nullable();
                $table->timestamps();

                $table->index(['requisicion_campo_id', 'supplier_id']);
            });
        }

        if (! Schema::hasColumn('requisicion_cotizaciones', 'solicitud_id')) {
            Schema::table('requisicion_cotizaciones', function (Blueprint $table) {
                // Sin llave foránea: la solicitud apunta a la cotización y la cotización solo guarda de dónde vino.
                $table->unsignedBigInteger('solicitud_id')->nullable()->after('created_by');
            });
        }

        if (! Schema::hasColumn('purchase_orders', 'sent_email_to')) {
            Schema::table('purchase_orders', function (Blueprint $table) {
                $table->string('sent_email_to', 190)->nullable()->after('sent_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('purchase_orders', 'sent_email_to')) {
            Schema::table('purchase_orders', fn (Blueprint $t) => $t->dropColumn('sent_email_to'));
        }
        if (Schema::hasColumn('requisicion_cotizaciones', 'solicitud_id')) {
            Schema::table('requisicion_cotizaciones', fn (Blueprint $t) => $t->dropColumn('solicitud_id'));
        }
        Schema::dropIfExists('solicitudes_cotizacion_proveedor');
    }
};
