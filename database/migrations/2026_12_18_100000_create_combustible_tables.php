<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bitácora de combustible de Splendid Farms: tanques (cada uno ligado a un
 * activo fijo), movimientos del libro de cada tanque (rellenos, traspasos y
 * despachos, con existencia, valor y costo promedio posteriores) y máquinas
 * que reciben combustible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('combustible_tanques', function (Blueprint $table) {
            $table->id();
            $table->foreignId('enterprise_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fixed_asset_id')->unique()->constrained('fixed_assets');
            $table->string('nombre');
            $table->string('tipo_combustible', 20)->default('diesel'); // diesel | gasolina
            $table->decimal('capacidad_litros', 12, 3)->nullable();
            $table->string('locacion')->nullable();
            $table->boolean('tiene_dispensador')->default(false);
            $table->decimal('existencia_litros', 12, 3)->default(0);
            $table->decimal('valor_total', 14, 4)->default(0);
            $table->decimal('costo_promedio', 12, 4)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('combustible_movimientos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('enterprise_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tanque_id')->constrained('combustible_tanques');
            $table->string('tipo', 20); // relleno | traspaso_salida | traspaso_entrada | despacho
            $table->dateTime('fecha_hora');
            $table->decimal('litros', 12, 3);
            $table->decimal('costo_unitario', 12, 4)->default(0);
            $table->decimal('importe', 14, 2)->default(0);
            $table->decimal('existencia_despues', 12, 3);
            $table->decimal('valor_despues', 14, 4);
            $table->decimal('costo_promedio_despues', 12, 4);

            // Relleno
            $table->string('factura_folio')->nullable();
            $table->string('proveedor')->nullable();

            // Traspaso
            $table->foreignId('traspaso_par_id')->nullable()->constrained('combustible_movimientos')->nullOnDelete();
            $table->foreignId('tanque_contraparte_id')->nullable()->constrained('combustible_tanques')->nullOnDelete();

            // Despacho
            $table->foreignId('fixed_asset_id')->nullable()->constrained('fixed_assets')->nullOnDelete();
            $table->foreignId('lote_id')->nullable()->constrained('lotes')->nullOnDelete();
            $table->boolean('es_todos')->default(false);
            $table->foreignId('temporada_id')->nullable()->constrained('temporadas')->nullOnDelete();
            $table->foreignId('operador_employee_id')->nullable()->constrained('sf_employees')->nullOnDelete();
            $table->string('operador_nombre')->nullable();
            $table->string('actividad')->nullable();
            $table->decimal('km_horas', 12, 2)->nullable();
            $table->string('vehiculo_externo')->nullable();

            // Origen
            $table->string('origen', 20)->default('manual'); // manual | dispensador | importacion
            $table->string('id_externo')->nullable();
            $table->string('legacy_id')->nullable();

            // Estado
            $table->string('estado', 20)->default('vigente'); // vigente | por_revisar | cancelado
            $table->string('motivo_revision')->nullable();
            $table->string('cancelado_motivo')->nullable();
            $table->unsignedBigInteger('cancelado_por')->nullable();
            $table->timestamp('cancelado_at')->nullable();
            $table->text('observaciones')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['tanque_id', 'fecha_hora', 'id'], 'combustible_mov_libro_idx');
            $table->unique(['enterprise_id', 'id_externo'], 'combustible_mov_id_externo_uq');
            $table->unique(['enterprise_id', 'legacy_id'], 'combustible_mov_legacy_id_uq');
        });

        Schema::create('combustible_maquinas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('enterprise_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fixed_asset_id')->unique()->constrained('fixed_assets');
            $table->boolean('va_a_lotes')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('combustible_maquinas');
        Schema::dropIfExists('combustible_movimientos');
        Schema::dropIfExists('combustible_tanques');
    }
};
