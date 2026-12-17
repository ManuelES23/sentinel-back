<?php

namespace App\Console\Commands;

use App\Services\Biometria\CompactadorFotosBiometria;
use Illuminate\Console\Command;

class CompactarFotosBiometriaCommand extends Command
{
    protected $signature = 'biometrics:compactar-fotos';

    protected $description = 'Achica las fotos de las checadas resueltas con más de 90 días (se conservan 5 años)';

    public function handle(CompactadorFotosBiometria $compactador): int
    {
        $conteo = $compactador->compactar();

        // Solo conteos, nunca rutas: dato biométrico sensible.
        $this->info("Fotos compactadas: {$conteo['compactadas']}");
        $this->info("Fotos que no se pudieron achicar (se conservan igual): {$conteo['sin_cambio']}");
        $this->info("Fotos sin archivo en el servidor: {$conteo['faltantes']}");

        return self::SUCCESS;
    }
}
