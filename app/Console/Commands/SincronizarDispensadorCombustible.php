<?php

namespace App\Console\Commands;

use App\Exceptions\Combustible\DispensadorNoDisponible;
use App\Exceptions\Combustible\SincronizacionOcupada;
use App\Models\Combustible\CombustibleSincronizacion;
use App\Services\Combustible\DispensadorTriton;
use App\Services\Combustible\SincronizadorDispensador;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/** Trae las cargas del dispensador (Triton) al libro de combustible. Lo programa routes/console.php cada 15 minutos. */
class SincronizarDispensadorCombustible extends Command
{
    protected $signature = 'combustible:sincronizar-dispensador
        {--desde= : Inicio de la ventana (por omisión, la última carga sincronizada menos el margen)}
        {--hasta= : Fin de la ventana (por omisión, ahora)}';

    protected $description = 'Sincroniza las cargas del dispensador de combustible con el libro del tanque';

    public function handle(DispensadorTriton $triton, SincronizadorDispensador $sincronizador): int
    {
        if (! $triton->habilitado()) {
            $this->line('La sincronización con el dispensador está apagada.');

            return self::SUCCESS;
        }

        try {
            $desde = $this->fecha('desde');
            $hasta = $this->fecha('hasta');
        } catch (Throwable) {
            $this->error('Las fechas --desde y --hasta no son válidas.');

            return self::FAILURE;
        }
        if ($desde && $hasta && $desde > $hasta) {
            $this->error('--desde no puede ser posterior a --hasta.');

            return self::FAILURE;
        }

        try {
            $sync = $sincronizador->sincronizar(CombustibleSincronizacion::ORIGEN_PROGRAMADA, null, $desde, $hasta);
        } catch (SincronizacionOcupada) {
            $this->warn('Ya hay una sincronización con el dispensador en curso.');

            return self::SUCCESS;
        } catch (DispensadorNoDisponible $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($sync->estado === CombustibleSincronizacion::ESTADO_ERROR) {
            $this->error("La sincronización con el dispensador falló: {$sync->mensaje}");
        }
        $this->line(sprintf(
            'Sincronización con el dispensador (%s a %s): nuevas: %d, duplicadas: %d, por revisar: %d, errores: %d.',
            $sync->desde->format('Y-m-d H:i'),
            $sync->hasta->format('Y-m-d H:i'),
            $sync->nuevas,
            $sync->duplicadas,
            $sync->por_revisar,
            $sync->errores,
        ));

        return $sync->estado === CombustibleSincronizacion::ESTADO_ERROR ? self::FAILURE : self::SUCCESS;
    }

    private function fecha(string $opcion): ?Carbon
    {
        $valor = $this->option($opcion);

        return $valor === null || trim((string) $valor) === ''
            ? null
            : Carbon::parse((string) $valor, config('app.timezone'));
    }
}
