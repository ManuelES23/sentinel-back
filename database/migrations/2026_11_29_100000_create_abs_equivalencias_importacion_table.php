<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Equivalencias entre los nombres libres del Excel de recepción (productor, variedad,
 * calibre) y los registros del catálogo, por empresa. `ambito_id` acota el nombre
 * (la variedad, en los calibres) y es nulo en productor y variedad.
 *
 * Como en un índice único los nulos nunca chocan entre sí, la columna virtual
 * `ambito_clave` (`ifnull(ambito_id, 0)`) hace que dos filas sin ámbito iguales
 * sigan chocando. Re-ejecutable sin duplicar (guarda con hasTable/hasColumn/hasIndex).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('abs_equivalencias_importacion')) {
            Schema::create('abs_equivalencias_importacion', function (Blueprint $table) {
                $table->id();
                $table->foreignId('enterprise_id')->constrained('enterprises')->cascadeOnDelete();
                $table->string('tipo', 20);
                $table->unsignedBigInteger('ambito_id')->nullable();
                $table->string('texto', 150);
                $table->string('clave', 150);
                $table->unsignedBigInteger('destino_id');
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('abs_equivalencias_importacion', 'ambito_clave')) {
            Schema::table('abs_equivalencias_importacion', function (Blueprint $table) {
                $table->unsignedBigInteger('ambito_clave')->virtualAs('ifnull(ambito_id, 0)');
            });
        }

        if (! Schema::hasIndex('abs_equivalencias_importacion', 'abs_equivalencias_importacion_unica')) {
            Schema::table('abs_equivalencias_importacion', function (Blueprint $table) {
                $table->unique(['enterprise_id', 'tipo', 'ambito_clave', 'clave'], 'abs_equivalencias_importacion_unica');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('abs_equivalencias_importacion');
    }
};
