<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLAS = ['produccion_empaque', 'produccion_empaque_detalles'];

    public function up(): void
    {
        foreach (self::TABLAS as $tabla) {
            if (! Schema::hasColumn($tabla, 'etiquetas_omitidas')) {
                Schema::table($tabla, fn (Blueprint $t) => $t->json('etiquetas_omitidas')->nullable()->after('etiqueta'));
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLAS as $tabla) {
            if (Schema::hasColumn($tabla, 'etiquetas_omitidas')) {
                Schema::table($tabla, fn (Blueprint $t) => $t->dropColumn('etiquetas_omitidas'));
            }
        }
    }
};
