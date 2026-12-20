<?php

namespace App\Console\Commands;

use App\Models\Combustible\CombustibleMovimiento;
use App\Models\Combustible\CombustibleTanque;
use App\Models\Enterprise;
use App\Models\User;
use App\Services\Combustible\RepartoCombustible;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Reparte el combustible sin lote de un mes terminado entre los lotes, tanque por tanque.
 * Nunca manda correo. Un tanque que no se puede repartir (422) se reporta en su línea y no
 * cambia el código de salida.
 */
class RepartirMesCombustible extends Command
{
    protected $signature = 'combustible:repartir-mes
        {mes : Mes a repartir, YYYY-MM}
        {--tanque=* : Id de un tanque (se puede repetir); por omisión, los que tengan despachos por repartir ese mes}
        {--usuario= : Id del usuario que firma el reparto (obligatorio)}';

    protected $description = 'Reparte el combustible sin lote de un mes terminado entre los lotes que recibieron diésel directo';

    public function handle(RepartoCombustible $servicio): int
    {
        $usuarioId = $this->option('usuario');
        $usuario = filled($usuarioId) && ctype_digit((string) $usuarioId) ? User::find((int) $usuarioId) : null;
        if (! $usuario) {
            $this->error('Indica un usuario existente con --usuario=ID.');

            return self::FAILURE;
        }

        $mes = (string) $this->argument('mes');
        try {
            $servicio->validarFormato($mes);
        } catch (ValidationException $e) {
            $this->error($e->errors()['mes'][0] ?? 'Mes inválido.');

            return self::FAILURE;
        }

        $empresaId = Enterprise::where('slug', 'splendidfarms')->value('id');
        if (! $empresaId) {
            $this->error('No existe la empresa Splendid Farms.');

            return self::FAILURE;
        }

        $falloInesperado = false;
        foreach ($this->tanques((int) $empresaId, $mes, $servicio) as $tanque) {
            try {
                $servicio->repartir($tanque, $mes, $usuario->id);
                $this->line("{$tanque->nombre}: repartido");
            } catch (ValidationException $e) {
                $this->line("{$tanque->nombre}: " . ($e->errors()['mes'][0] ?? $e->getMessage()));
            } catch (Throwable $e) {
                report($e);
                $this->error("{$tanque->nombre}: error inesperado ({$e->getMessage()})");
                $falloInesperado = true;
            }
        }

        return $falloInesperado ? self::FAILURE : self::SUCCESS;
    }

    /** @return iterable<CombustibleTanque> */
    private function tanques(int $empresaId, string $mes, RepartoCombustible $servicio): iterable
    {
        $indicados = collect((array) $this->option('tanque'))
            ->filter(fn ($id) => ctype_digit((string) $id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($indicados->isNotEmpty()) {
            $tanques = CombustibleTanque::where('enterprise_id', $empresaId)
                ->whereIn('id', $indicados)->orderBy('nombre')->orderBy('id')->get();
            foreach ($indicados->diff($tanques->pluck('id')) as $faltante) {
                $this->line("Tanque {$faltante}: no existe en Splendid Farms.");
            }

            return $tanques;
        }

        [$desde, $hasta] = $servicio->rango($mes);
        $ids = CombustibleMovimiento::porRepartir()
            ->where('combustible_movimientos.enterprise_id', $empresaId)
            ->whereNull('combustible_movimientos.reparto_id')
            ->where('combustible_movimientos.fecha_hora', '>=', $desde)
            ->where('combustible_movimientos.fecha_hora', '<', $hasta)
            ->groupBy('combustible_movimientos.tanque_id')
            ->pluck('combustible_movimientos.tanque_id');

        return CombustibleTanque::where('enterprise_id', $empresaId)
            ->whereIn('id', $ids)->orderBy('nombre')->orderBy('id')->get();
    }
}
