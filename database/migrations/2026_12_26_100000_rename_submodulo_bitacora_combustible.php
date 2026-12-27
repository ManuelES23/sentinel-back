<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * El submódulo «Combustible» de Maquinaria y equipo (Operación agrícola) se llama ahora «Bitácora de
 * combustible». Solo cambia el nombre: el slug, los permisos y las rutas siguen igual. Repetible, y no
 * pisa un nombre que alguien haya puesto a mano.
 */
return new class extends Migration
{
    private const ANTES = 'Combustible';

    private const AHORA = 'Bitácora de combustible';

    public function up(): void
    {
        $this->renombrar(self::ANTES, self::AHORA);
    }

    public function down(): void
    {
        $this->renombrar(self::AHORA, self::ANTES);
    }

    private function renombrar(string $de, string $a): void
    {
        $modulos = DB::table('modules')
            ->join('applications', 'applications.id', '=', 'modules.application_id')
            ->where('applications.slug', 'operacion-agricola')
            ->where('modules.slug', 'maquinaria')
            ->pluck('modules.id');

        DB::table('submodules')->whereIn('module_id', $modulos)->where('slug', 'combustible')->where('name', $de)
            ->update(['name' => $a, 'updated_at' => now()]);
    }
};
