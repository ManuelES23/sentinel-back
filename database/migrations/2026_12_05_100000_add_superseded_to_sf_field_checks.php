<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Intentos del checador de campo que pasaron a revisión pero la persona sí
 * checó después: se marcan `superseded` y guardan qué chequeo los sustituyó y
 * su estado anterior, para poder regresarlos a revisión. Repetible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sf_field_checks', function (Blueprint $table) {
            if (! Schema::hasColumn('sf_field_checks', 'superseded_by_check_id')) {
                $table->foreignId('superseded_by_check_id')->nullable()->after('review_reason')
                    ->constrained('sf_field_checks')->nullOnDelete();
            }
            if (! Schema::hasColumn('sf_field_checks', 'superseded_from_status')) {
                $table->string('superseded_from_status', 30)->nullable()->after('superseded_by_check_id');
            }
            if (! Schema::hasColumn('sf_field_checks', 'superseded_at')) {
                $table->timestamp('superseded_at')->nullable()->after('superseded_from_status');
            }
        });
    }

    public function down(): void
    {
        Schema::table('sf_field_checks', function (Blueprint $table) {
            if (Schema::hasColumn('sf_field_checks', 'superseded_by_check_id')) {
                $table->dropConstrainedForeignId('superseded_by_check_id');
            }
            if (Schema::hasColumn('sf_field_checks', 'superseded_from_status')) {
                $table->dropColumn('superseded_from_status');
            }
            if (Schema::hasColumn('sf_field_checks', 'superseded_at')) {
                $table->dropColumn('superseded_at');
            }
        });
    }
};
