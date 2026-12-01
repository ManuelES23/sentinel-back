<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Varias recetas pueden dar la misma presentación + tipo de empaque (+ variedad):
 * p. ej. «Pallet Carton Euro Tray 45» y «… 40» son ambas Tray Cartón. El único
 * pasa de (presentación, empaque, variedad) a incluir la receta. El índice nuevo
 * se crea ANTES de quitar el viejo: en MySQL la llave foránea de presentacion_id
 * se apoya en él.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_recetas_combinacion', function (Blueprint $table) {
            $table->unique(['presentacion_id', 'tipo_empaque_id', 'variedad_id', 'recipe_id'], 'plan_recetas_combinacion_receta_unica');
        });
        Schema::table('plan_recetas_combinacion', function (Blueprint $table) {
            $table->dropUnique('plan_recetas_combinacion_unica');
        });
    }

    /** Falla si ya hay dos recetas en la misma combinación: hay que quitar una antes. */
    public function down(): void
    {
        Schema::table('plan_recetas_combinacion', function (Blueprint $table) {
            $table->unique(['presentacion_id', 'tipo_empaque_id', 'variedad_id'], 'plan_recetas_combinacion_unica');
        });
        Schema::table('plan_recetas_combinacion', function (Blueprint $table) {
            $table->dropUnique('plan_recetas_combinacion_receta_unica');
        });
    }
};
