<?php

namespace App\Services\SplendidFarms\ChecadorCampo;

use App\Models\SfFieldCheck;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Quita de la revisión los intentos fallidos de quien sí logró checar.
 *
 * En campo es común intentar varias veces: los intentos que no se reconocen
 * caen en revisión (casi siempre sin empleado, `no_template`) y segundos
 * después uno sale bien. Esos intentos ya no hacen falta. Un intento en
 * revisión se marca `superseded` (con el chequeo que lo sustituyó y su estado
 * anterior, para poder regresarlo) cuando:
 *
 *  1. Trae empleado y ese empleado tiene ese día un chequeo del MISMO tipo ya
 *     resuelto (verificado o aprobado), en cualquier celular.
 *  2. No trae empleado, o el servidor dijo que no coincide con el que trae
 *     (`mismatch`), y en el MISMO celular, del MISMO tipo, dentro de los
 *     VENTANA_MINUTOS siguientes, hay un chequeo resuelto: se liga al primero.
 *
 * Nunca toca un intento con empleado propio que no coincide con el éxito
 * (`low_confidence` de otra persona) ni los que tienen motivo de revisión
 * (celular revocado): esos los decide RH.
 */
class DepuradorIntentosCampo
{
    public const VENTANA_MINUTOS = 3;

    private const RESUELTOS = [SfFieldCheck::STATUS_VERIFIED, SfFieldCheck::STATUS_MANUALLY_APPROVED];

    /**
     * Un chequeo acaba de resolverse: quita los intentos que sustituye.
     * Devuelve cuántos quitó.
     */
    public function alResolver(SfFieldCheck $resuelto): int
    {
        if (! in_array($resuelto->verification_status, self::RESUELTOS, true) || ! $resuelto->sf_employee_id) {
            return 0;
        }

        $desde = $resuelto->checked_at->copy()->subMinutes(self::VENTANA_MINUTOS);

        $candidatos = $this->enRevision()
            ->where('enterprise_id', $resuelto->enterprise_id)
            ->where('type', $resuelto->type)
            ->whereDate('checked_at', $resuelto->checked_at->toDateString())
            ->where(function (Builder $q) use ($resuelto, $desde) {
                $q->where('sf_employee_id', $resuelto->sf_employee_id)
                    ->orWhere(function (Builder $q) use ($resuelto, $desde) {
                        $this->mismoCelular($q, $resuelto)
                            ->where('checked_at', '>=', $desde)
                            ->where('checked_at', '<', $resuelto->checked_at);
                    });
            })
            ->get();

        return $this->quitarLosSustituidos($candidatos)->count();
    }

    /**
     * Un chequeo acaba de caer en revisión (también si llegó tarde, después
     * del éxito): si ya hay quien lo sustituye, se quita.
     */
    public function alCaerEnRevision(SfFieldCheck $intento): bool
    {
        return $this->quitarLosSustituidos(collect([$intento]))->isNotEmpty();
    }

    /**
     * Revisa todo lo que está en revisión (para lo acumulado antes de esta
     * regla). Con $aplicar = false solo cuenta. Devuelve los que quita.
     */
    public function depurarTodo(bool $aplicar = true): Collection
    {
        $quitados = collect();

        $this->enRevision()->orderBy('id')->chunkById(200, function ($intentos) use ($aplicar, $quitados) {
            foreach ($intentos as $intento) {
                $sustituto = $this->buscarSustituto($intento);
                if ($sustituto && (! $aplicar || $this->quitar($intento, $sustituto))) {
                    $quitados->push($intento);
                }
            }
        });

        return $quitados;
    }

    /**
     * El chequeo resuelto que vuelve innecesario este intento, o null.
     */
    public function buscarSustituto(SfFieldCheck $intento): ?SfFieldCheck
    {
        if (! in_array($intento->verification_status, SfFieldCheck::STATUSES_EN_REVISION, true)
            || $intento->review_reason !== null) {
            return null;
        }

        $resueltos = fn () => SfFieldCheck::query()
            ->whereIn('verification_status', self::RESUELTOS)
            ->whereNotNull('sf_employee_id')
            ->where('enterprise_id', $intento->enterprise_id)
            ->where('type', $intento->type)
            ->whereDate('checked_at', $intento->checked_at->toDateString())
            ->whereKeyNot($intento->id);

        // 1. El mismo empleado ya checó ese día.
        if ($intento->sf_employee_id) {
            $delMismo = $resueltos()->where('sf_employee_id', $intento->sf_employee_id)->orderBy('checked_at')->first();
            if ($delMismo) {
                return $delMismo;
            }
            if ($intento->verification_status !== SfFieldCheck::STATUS_MISMATCH) {
                return null; // Es de otra persona identificada: lo decide RH.
            }
        }

        // 2. Ráfaga en el mismo celular: el primer éxito dentro de la ventana.
        if (! $intento->device_pairing_id && ! $intento->checked_by_user_id) {
            return null;
        }

        return $this->mismoCelular($resueltos(), $intento)
            ->where('checked_at', '>', $intento->checked_at)
            ->where('checked_at', '<=', $intento->checked_at->copy()->addMinutes(self::VENTANA_MINUTOS))
            ->orderBy('checked_at')
            ->first();
    }

    private function quitarLosSustituidos(Collection $intentos): Collection
    {
        return $intentos->filter(function (SfFieldCheck $intento) {
            $sustituto = $this->buscarSustituto($intento);

            return $sustituto !== null && $this->quitar($intento, $sustituto);
        })->values();
    }

    /**
     * Cambio condicionado al estado leído: si RH lo resolvió mientras tanto,
     * no se pisa.
     */
    private function quitar(SfFieldCheck $intento, SfFieldCheck $sustituto): bool
    {
        $cambiadas = SfFieldCheck::whereKey($intento->id)
            ->where('verification_status', $intento->verification_status)
            ->update([
                'verification_status' => SfFieldCheck::STATUS_SUPERSEDED,
                'superseded_from_status' => $intento->verification_status,
                'superseded_by_check_id' => $sustituto->id,
                'superseded_at' => now(),
                'updated_at' => now(),
            ]);

        return $cambiadas === 1;
    }

    private function enRevision(): Builder
    {
        return SfFieldCheck::query()
            ->whereIn('verification_status', SfFieldCheck::STATUSES_EN_REVISION)
            ->whereNull('review_reason');
    }

    /**
     * Mismo celular: el emparejado si lo hay; si no, el usuario que checó
     * desde el navegador.
     */
    private function mismoCelular(Builder $q, SfFieldCheck $referencia): Builder
    {
        if ($referencia->device_pairing_id) {
            return $q->where('device_pairing_id', $referencia->device_pairing_id);
        }

        return $q->whereNull('device_pairing_id')->where('checked_by_user_id', $referencia->checked_by_user_id);
    }
}
