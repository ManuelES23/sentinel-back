<?php

namespace App\Console\Commands;

use App\Services\SplendidFarms\ChecadorCampo\DepuradorIntentosCampo;
use Illuminate\Console\Command;

/**
 * Quita de la revisión del checador de campo los intentos acumulados de
 * personas que sí lograron checar (ver DepuradorIntentosCampo). Se corre una
 * vez al desplegar; lo nuevo se depura solo. Repetible.
 */
class DepurarIntentosCampoCommand extends Command
{
    protected $signature = 'checador-campo:depurar-intentos {--dry-run : Solo cuenta, no cambia nada}';

    protected $description = 'Quita de la revisión los intentos fallidos de quien sí checó (checador de campo SF)';

    public function handle(DepuradorIntentosCampo $depurador): int
    {
        $soloContar = (bool) $this->option('dry-run');
        $quitados = $depurador->depurarTodo(! $soloContar);

        $this->info(($soloContar ? 'Se quitarían ' : 'Se quitaron ') . $quitados->count() . ' intentos de la revisión.');

        return self::SUCCESS;
    }
}
