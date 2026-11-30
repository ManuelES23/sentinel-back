<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Idioma del PDF de cada cotización (es|en); las existentes quedan en español.
 * Re-ejecutable sin duplicar (guarda con hasColumn).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('crm_cotizaciones', 'idioma')) {
            Schema::table('crm_cotizaciones', function (Blueprint $table) {
                $table->string('idioma', 5)->default('es')->after('estado');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('crm_cotizaciones', 'idioma')) {
            Schema::table('crm_cotizaciones', function (Blueprint $table) {
                $table->dropColumn('idioma');
            });
        }
    }
};
