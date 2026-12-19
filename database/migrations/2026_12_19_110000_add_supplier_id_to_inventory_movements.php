<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Proveedor opcional en los movimientos de inventario (entradas manuales y
 * entradas que nacen de una recepción de compra).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('inventory_movements', 'supplier_id')) {
            return;
        }

        Schema::table('inventory_movements', function (Blueprint $table) {
            $table->foreignId('supplier_id')->nullable()->after('reference_number')
                ->constrained('suppliers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('inventory_movements', 'supplier_id')) {
            return;
        }

        Schema::table('inventory_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('supplier_id');
        });
    }
};
