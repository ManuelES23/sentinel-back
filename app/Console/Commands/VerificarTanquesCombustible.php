<?php

namespace App\Console\Commands;

use App\Services\Combustible\VerificadorTanques;
use Illuminate\Console\Command;

class VerificarTanquesCombustible extends Command
{
    protected $signature = 'combustible:verificar-tanques {--corregir : Guarda los valores que da reproducir cada tanque desde el principio}';

    protected $description = 'Compara existencia, valor y costo promedio de cada tanque de combustible contra su libro y lista diferencias';

    public function handle(VerificadorTanques $verificador): int
    {
        $corregir = (bool) $this->option('corregir');
        $diferencias = $verificador->verificar($corregir);

        if ($diferencias === []) {
            $this->info('Sin diferencias en los tanques de combustible.');

            return self::SUCCESS;
        }

        foreach ($diferencias as $linea) {
            $this->line($linea);
        }

        if ($corregir) {
            $this->info(count($diferencias) . ' diferencia(s) corregida(s).');

            return self::SUCCESS;
        }

        $this->error(count($diferencias) . ' diferencia(s). Corre el comando con --corregir para guardar los valores correctos.');

        return self::FAILURE;
    }
}
