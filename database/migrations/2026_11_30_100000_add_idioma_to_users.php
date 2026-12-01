<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Idioma de cada usuario (es|en). Re-ejecutable sin duplicar (guarda con hasColumn).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'idioma')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('idioma', 5)->default('es')->after('role');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'idioma')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('idioma');
            });
        }
    }
};
