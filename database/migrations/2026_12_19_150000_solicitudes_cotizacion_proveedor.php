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
                $table->char('token_hash', 64);
                $table->date('fecha_limite');
                $table->json('renglones_ids');
                $table->foreignId('created_by')->constrained('users');
                $table->string('correo_enviado_a', 190)->nullable();
                $table->timestamp('correo_enviado_at')->nullable();
                $table->timestamp('respondida_at')->nullable();
                $table->foreignId('cotizacion_id')->nullable()->constrained('requisicion_cotizaciones')->nullOnDelete();
                $table->timestamp('revocada_at')->nullable();
                $table->timestamps();
            });
        }

        // Índices con nombre corto (MySQL admite 64 caracteres) y fuera del create: si una corrida se
        // interrumpe a medias (MySQL no revierte DDL), volver a correrla completa lo que falte.
        if (! Schema::hasIndex('solicitudes_cotizacion_proveedor', 'sol_cot_token_hash_unique')) {
            Schema::table('solicitudes_cotizacion_proveedor', fn (Blueprint $t) => $t->unique('token_hash', 'sol_cot_token_hash_unique'));
        }
        if (! Schema::hasIndex('solicitudes_cotizacion_proveedor', 'sol_cot_req_sup_index')) {
            Schema::table('solicitudes_cotizacion_proveedor', fn (Blueprint $t) => $t->index(['requisicion_campo_id', 'supplier_id'], 'sol_cot_req_sup_index'));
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
