<?php

namespace App\Observers;

use App\Events\EmpaqueEnVivoUpdated;
use App\Models\ProcesoEmpaque;
use App\Models\ProduccionEmpaque;
use App\Models\ProduccionEmpaqueDetalle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Avisa en tiempo real cuando cambia algo que se ve en «empaque en vivo»
 * (ProcesoEmpaque, ProduccionEmpaque y su desglose). Las escrituras masivas por
 * query builder no pasan por aquí.
 */
class EmpaqueEnVivoObserver
{
    /** Campos del proceso cuyo cambio se ve en el tablero. */
    private const CAMPOS_PROCESO = ['status', 'cantidad_entrada', 'lote_id', 'entity_id'];

    public function created(ProcesoEmpaque|ProduccionEmpaque|ProduccionEmpaqueDetalle $modelo): void
    {
        $this->avisarDe($modelo);
    }

    public function updated(ProcesoEmpaque|ProduccionEmpaque|ProduccionEmpaqueDetalle $modelo): void
    {
        if ($modelo instanceof ProcesoEmpaque) {
            if ($modelo->wasChanged(self::CAMPOS_PROCESO)) {
                $this->avisarDe($modelo);
            }

            return;
        }

        if ($modelo->wasChanged('proceso_id')) {
            $this->avisarDeProceso($modelo->getOriginal('proceso_id'));
            $this->avisarDeProceso($modelo->proceso_id);
        }
    }

    public function deleted(ProcesoEmpaque|ProduccionEmpaque|ProduccionEmpaqueDetalle $modelo): void
    {
        // Un pallet con desglose es de los procesos de sus renglones (el mixto no trae el suyo).
        if ($modelo instanceof ProduccionEmpaque) {
            ProduccionEmpaqueDetalle::where('produccion_id', $modelo->id)
                ->pluck('proceso_id')
                ->push($modelo->proceso_id)
                ->filter()
                ->unique()
                ->each(fn ($procesoId) => $this->avisarDeProceso($procesoId));

            return;
        }

        $this->avisarDe($modelo);
    }

    private function avisarDe(ProcesoEmpaque|ProduccionEmpaque|ProduccionEmpaqueDetalle $modelo): void
    {
        if ($modelo instanceof ProcesoEmpaque) {
            self::avisar($modelo->lote_id, $modelo->id);

            return;
        }

        $this->avisarDeProceso($modelo->proceso_id);
    }

    /** Para un pallet o un renglón: el lote sale de su proceso. Sin proceso no hay nada que avisar. */
    private function avisarDeProceso(int|string|null $procesoId): void
    {
        if ($procesoId === null) {
            return;
        }

        // Consulta directa: la relación `proceso` del pallet puede venir cargada con el anterior.
        $loteId = ProcesoEmpaque::withTrashed()->whereKey($procesoId)->value('lote_id');

        self::avisar($loteId === null ? null : (int) $loteId, (int) $procesoId);
    }

    /** Después del commit y sin tirar el guardado si el servidor de tiempo real no responde. */
    private static function avisar(?int $loteId, int $procesoId): void
    {
        DB::afterCommit(function () use ($loteId, $procesoId) {
            try {
                broadcast(new EmpaqueEnVivoUpdated(
                    'updated',
                    ['lote_id' => $loteId, 'proceso_id' => $procesoId],
                    'splendidfarms',
                    'operacion-agricola',
                    'cosecha',
                ));
            } catch (\Throwable $e) {
                Log::warning('Empaque en vivo: no se pudo avisar', [
                    'lote_id' => $loteId,
                    'proceso_id' => $procesoId,
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }
}
