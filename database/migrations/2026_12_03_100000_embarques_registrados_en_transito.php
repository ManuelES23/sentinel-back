<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * El estado del embarque pasa a ser automático: registrado = «En tránsito». Los embarques que
 * quedaron «Programado» o «Cargando» (el formulario los dejaba en «Programado») ya salieron de la
 * planta, así que pasan a «En tránsito»; «Entregado» y «Cancelado» no se tocan. Repetible.
 *
 * Efecto: desde aquí cuentan como reales en Planeación → Avance de embarques.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('embarques_empaque')
            ->whereIn('status', ['programado', 'cargando'])
            ->update(['status' => 'en_transito']);
    }

    public function down(): void
    {
        // Sin vuelta atrás: no se sabe cuáles estaban «Programado» y cuáles «Cargando».
    }
};
