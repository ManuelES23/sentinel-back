<?php

namespace App\Console\Commands;

use App\Services\Biometria\RespaldoFotosBiometria;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class RespaldarFotosBiometriaCommand extends Command
{
    protected $signature = 'biometrics:respaldar-fotos';

    protected $description = 'Copia las fotos de las checadas a la carpeta de respaldo (BIOMETRICS_PHOTO_BACKUP_PATH)';

    public function handle(RespaldoFotosBiometria $respaldo): int
    {
        if ($respaldo->destino() === null) {
            $aviso = 'Respaldo de fotos del biométrico apagado: falta BIOMETRICS_PHOTO_BACKUP_PATH en el .env.';
            Log::warning($aviso);
            $this->warn($aviso);

            return self::SUCCESS;
        }

        $conteo = $respaldo->respaldar();

        $this->info("Fotos copiadas: {$conteo['copiadas']}");
        $this->info("Fotos ya respaldadas: {$conteo['al_dia']}");
        $this->info("Fotos sin archivo en el servidor: {$conteo['faltantes']}");
        if ($conteo['fallidas'] > 0) {
            $this->error("Fotos que no se pudieron copiar: {$conteo['fallidas']}");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
