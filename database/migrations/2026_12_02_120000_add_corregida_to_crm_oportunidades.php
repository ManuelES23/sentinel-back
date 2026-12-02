<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marca de «ganada por error»: quién y cuándo corrigió una oportunidad ganada a
 * perdida (spec 2026-12-02 §6). Repetible y desplegable por --path.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('crm_oportunidades', 'corregida_at')) {
            Schema::table('crm_oportunidades', function (Blueprint $table) {
                $table->timestamp('corregida_at')->nullable();
            });
        }

        if (! Schema::hasColumn('crm_oportunidades', 'corregida_por')) {
            Schema::table('crm_oportunidades', function (Blueprint $table) {
                $table->foreignId('corregida_por')->nullable()->constrained('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('crm_oportunidades', 'corregida_por')) {
            Schema::table('crm_oportunidades', function (Blueprint $table) {
                $table->dropForeign(['corregida_por']);
                $table->dropColumn('corregida_por');
            });
        }

        if (Schema::hasColumn('crm_oportunidades', 'corregida_at')) {
            Schema::table('crm_oportunidades', function (Blueprint $table) {
                $table->dropColumn('corregida_at');
            });
        }
    }
};
