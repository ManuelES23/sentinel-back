<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `costeos_agricolas.tipo_fuente` es un enum cerrado: sin este valor los despachos de
 * combustible no pueden crear su línea de costeo (fuente_id = id del despacho).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('costeos_agricolas', function (Blueprint $table) {
            $table->enum('tipo_fuente', ['requisicion', 'orden_compra', 'movimiento_inventario', 'manual', 'combustible'])->change();
        });
    }

    public function down(): void
    {
        // Las líneas de combustible no caben en el enum anterior: se quitan antes de reducirlo.
        DB::table('costeos_agricolas')->where('tipo_fuente', 'combustible')->delete();

        Schema::table('costeos_agricolas', function (Blueprint $table) {
            $table->enum('tipo_fuente', ['requisicion', 'orden_compra', 'movimiento_inventario', 'manual'])->change();
        });
    }
};
