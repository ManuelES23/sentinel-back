<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Destino de venta del pallet (exportación / nacional). Nullable y sin default:
 * los pallets anteriores quedan «sin definir».
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('produccion_empaque', function (Blueprint $table) {
            $table->enum('tipo_venta', ['exportacion', 'nacional'])->nullable()->after('clasificacion');
            $table->index('tipo_venta');
        });
    }

    public function down(): void
    {
        Schema::table('produccion_empaque', function (Blueprint $table) {
            $table->dropIndex(['tipo_venta']);
            $table->dropColumn('tipo_venta');
        });
    }
};
