<?php

namespace App\Observers;

use App\Events\EmpaqueEnVivoUpdated;
use App\Models\ProcesoEmpaque;
use App\Models\ProduccionEmpaque;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Avisa en tiempo real cuando cambia algo que se ve en «empaque en vivo»
 * (ProcesoEmpaque y ProduccionEmpaque). Las escrituras masivas por query
 * builder no pasan por aquí.
 */
class EmpaqueEnVivoObserver
{
    /** Campos del proceso cuyo cambio se ve en el tablero. */
    private const CAMPOS_PROCESO = ['status', 'cantidad_entrada', 'lote_id', 'entity_id'];

    public function created(ProcesoEmpaque|ProduccionEmpaque $modelo): void
    {
        $this->avisarDe($modelo);
    }

    public function updated(ProcesoEmpaque|ProduccionEmpaque $modelo): void
    {
        if ($modelo instanceof ProcesoEmpaque) {
            if ($modelo->wasChanged(self::CAMPOS_PROCESO)) {
                $this->avisarDe($modelo);
            }

            return;
        }

        if ($modelo->wasChanged('proceso_id')) {
            $this->avisarDeProceso($modelo->getOriginal('proceso_id'));
            $this->avisarDe($modelo);
        }
    }

    public function deleted(ProcesoEmpaque|ProduccionEmpaque $modelo): void
    {
        $this->avisarDe($modelo);
    }

    private function avisarDe(ProcesoEmpaque|ProduccionEmpaque $modelo): void
    {
        if ($modelo instanceof ProcesoEmpaque) {
            self::avisar($modelo->lote_id, $modelo->id);

            return;
        }

        $this->avisarDeProceso($modelo->proceso_id);
    }

    /** Para un pallet: el lote sale de su proceso. Sin proceso no hay nada que avisar. */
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
