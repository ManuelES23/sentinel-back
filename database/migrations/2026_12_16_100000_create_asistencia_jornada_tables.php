<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Configuración de jornada del Reporte de checador: comida que se descuenta y
 * jornada fija, por empresa y por pantalla (`sf` = personal SF, `rh` = RH de
 * Grupo Espléndido), y la comida por grupo de puesto (solo SF).
 * Sin fila, el servicio ConfiguracionJornada aplica los valores por omisión.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asistencia_jornada_configs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('enterprise_id')->constrained()->cascadeOnDelete();
            $table->string('ambito', 10); // sf | rh
            $table->unsignedSmallInteger('comida_minutos')->nullable();
            $table->unsignedSmallInteger('umbral_comida_minutos')->default(360);
            $table->unsignedSmallInteger('jornada_minutos')->default(480);
            $table->json('dias_jornada'); // 1 = lunes … 7 = domingo
            $table->timestamps();

            $table->unique(['enterprise_id', 'ambito']);
        });

        Schema::create('asistencia_jornada_grupos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('config_id')->constrained('asistencia_jornada_configs')->cascadeOnDelete();
            $table->foreignId('sf_position_group_id')->constrained('sf_position_groups')->cascadeOnDelete();
            $table->unsignedSmallInteger('comida_minutos'); // 0 = sin comida
            $table->timestamps();

            $table->unique(['config_id', 'sf_position_group_id'], 'asist_jornada_grupo_unico');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asistencia_jornada_grupos');
        Schema::dropIfExists('asistencia_jornada_configs');
    }
};
