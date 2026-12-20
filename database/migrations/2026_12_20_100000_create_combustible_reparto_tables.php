<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reparto mensual del combustible sin lote (plan 3): un reparto por tanque y mes con los lotes
 * que reciben y su superficie congelada; cada despacho repartido apunta a su reparto; y el enum
 * `costeos_agricolas.tipo_fuente` suma `combustible_reparto` (una línea por lote y reparto,
 * `fuente_id` = id del reparto). Repetible: cada paso revisa si ya está.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('combustible_repartos')) {
            Schema::create('combustible_repartos', function (Blueprint $table) {
                $table->id();
                $table->foreignId('enterprise_id')->constrained()->cascadeOnDelete();
                $table->foreignId('tanque_id')->constrained('combustible_tanques');
                $table->date('mes'); // siempre el día 1
                $table->decimal('litros', 12, 3)->default(0);
                $table->decimal('importe', 14, 2)->default(0);
                $table->unsignedInteger('despachos')->default(0);
                $table->foreignId('repartido_por')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('repartido_at')->nullable();
                $table->timestamps();

                $table->unique(['enterprise_id', 'tanque_id', 'mes'], 'combustible_reparto_mes_uq');
            });
        }

        if (! Schema::hasTable('combustible_reparto_lotes')) {
            Schema::create('combustible_reparto_lotes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('reparto_id')->constrained('combustible_repartos')->cascadeOnDelete();
                $table->foreignId('lote_id')->constrained('lotes');
                $table->foreignId('temporada_id')->constrained('temporadas');
                $table->decimal('superficie', 12, 4);
                $table->string('fuente_superficie', 10); // sembrada | lote
                $table->decimal('litros', 12, 3)->default(0);
                $table->decimal('importe', 14, 2)->default(0);
                $table->timestamps();

                $table->unique(['reparto_id', 'lote_id', 'temporada_id'], 'combustible_reparto_lote_uq');
            });
        }

        if (! Schema::hasColumn('combustible_movimientos', 'reparto_id')) {
            Schema::table('combustible_movimientos', function (Blueprint $table) {
                $table->foreignId('reparto_id')->nullable()->after('temporada_id')
                    ->constrained('combustible_repartos')->nullOnDelete();
            });
        }

        Schema::table('costeos_agricolas', function (Blueprint $table) {
            $table->enum('tipo_fuente', [
                'requisicion', 'orden_compra', 'movimiento_inventario', 'manual', 'combustible', 'combustible_reparto',
            ])->change();
        });
    }

    public function down(): void
    {
        // Las líneas repartidas no caben en el enum anterior: se quitan antes de reducirlo.
        DB::table('costeos_agricolas')->where('tipo_fuente', 'combustible_reparto')->delete();

        Schema::table('costeos_agricolas', function (Blueprint $table) {
            $table->enum('tipo_fuente', ['requisicion', 'orden_compra', 'movimiento_inventario', 'manual', 'combustible'])->change();
        });

        if (Schema::hasColumn('combustible_movimientos', 'reparto_id')) {
            Schema::table('combustible_movimientos', function (Blueprint $table) {
                $table->dropConstrainedForeignId('reparto_id');
            });
        }

        Schema::dropIfExists('combustible_reparto_lotes');
        Schema::dropIfExists('combustible_repartos');
    }
};
