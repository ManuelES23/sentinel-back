<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sincronización con el dispensador (Triton): vínculos entre sus vehículos/lotes
 * y los activos, tanques y lotes del sistema; bitácora de cada sincronización; y
 * las claves externas que conserva cada despacho mientras está «por revisar».
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('combustible_vinculos_dispensador')) {
            Schema::create('combustible_vinculos_dispensador', function (Blueprint $table) {
                $table->id();
                $table->foreignId('enterprise_id')->constrained()->cascadeOnDelete();
                $table->string('tipo', 20); // vehiculo | lote
                $table->string('clave_externa', 191);
                $table->string('nombre_externo')->nullable();
                $table->foreignId('fixed_asset_id')->nullable()->constrained('fixed_assets')->nullOnDelete();
                $table->foreignId('combustible_tanque_id')->nullable()->constrained('combustible_tanques')->nullOnDelete();
                $table->foreignId('lote_id')->nullable()->constrained('lotes')->nullOnDelete();
                $table->boolean('es_todos')->default(false);
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                $table->unique(['enterprise_id', 'tipo', 'clave_externa'], 'combustible_vinculo_disp_uq');
            });
        }

        if (! Schema::hasTable('combustible_sincronizaciones')) {
            Schema::create('combustible_sincronizaciones', function (Blueprint $table) {
                $table->id();
                $table->foreignId('enterprise_id')->constrained()->cascadeOnDelete();
                $table->string('origen', 20); // programada | manual
                $table->unsignedBigInteger('user_id')->nullable();
                $table->dateTime('desde');
                $table->dateTime('hasta');
                $table->string('estado', 20); // ok | error
                $table->unsignedInteger('nuevas')->default(0);
                $table->unsignedInteger('duplicadas')->default(0);
                $table->unsignedInteger('por_revisar')->default(0);
                $table->unsignedInteger('errores')->default(0);
                $table->text('mensaje')->nullable();
                $table->json('detalle')->nullable(); // hasta 50 {id_externo, mensaje}
                $table->dateTime('started_at');
                $table->dateTime('finished_at')->nullable();
                $table->timestamps();

                $table->index(['enterprise_id', 'started_at'], 'combustible_sync_empresa_idx');
            });
        }

        if (! Schema::hasColumn('combustible_movimientos', 'vehiculo_clave')) {
            Schema::table('combustible_movimientos', function (Blueprint $table) {
                $table->string('vehiculo_clave', 191)->nullable()->after('vehiculo_externo');
                $table->index(['enterprise_id', 'vehiculo_clave'], 'combustible_mov_vehiculo_clave_idx');
            });
        }

        if (! Schema::hasColumn('combustible_movimientos', 'lote_externo')) {
            Schema::table('combustible_movimientos', function (Blueprint $table) {
                $table->string('lote_externo')->nullable()->after('vehiculo_clave');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('combustible_movimientos', 'lote_externo')) {
            Schema::table('combustible_movimientos', function (Blueprint $table) {
                $table->dropColumn('lote_externo');
            });
        }

        if (Schema::hasColumn('combustible_movimientos', 'vehiculo_clave')) {
            Schema::table('combustible_movimientos', function (Blueprint $table) {
                $table->dropIndex('combustible_mov_vehiculo_clave_idx');
                $table->dropColumn('vehiculo_clave');
            });
        }

        Schema::dropIfExists('combustible_sincronizaciones');
        Schema::dropIfExists('combustible_vinculos_dispensador');
    }
};
