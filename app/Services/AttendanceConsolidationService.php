<?php
// sentinel-back/app/Services/AttendanceConsolidationService.php
namespace App\Services;

use App\Events\SfAttendanceRecordUpdated;
use App\Models\Enterprise;
use App\Models\SfAttendanceRecord;
use App\Models\SfFieldCheck;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AttendanceConsolidationService
{
    /** Una salida hasta 16 h después de la última entrada cierra el turno de esa entrada. */
    public const MAX_HORAS_TURNO = 16;

    /** Menos que esto entre una salida y la siguiente entrada es un descanso, no otro turno. */
    public const MIN_HORAS_ENTRE_TURNOS = 6;

    private const ORIGEN_CAMPO = 'field_biometric';

    /**
     * Recalcula la asistencia a partir de TODOS los chequeos verificados
     * (verified) o aprobados manualmente (manually_approved) del empleado —
     * idempotente sin importar el orden de procesamiento. Usado tanto por
     * VerifyFieldCheckJob (verificación automática) como por
     * SfFieldCheckController::review() (aprobación manual RH).
     *
     * Cada registro es una jornada: la entrada cuenta en su día y la salida en
     * el día de la última entrada de las 16 h anteriores (así la salida de
     * madrugada de un velador cierra el turno que empezó la tarde anterior,
     * igual que el importador de Excel). Por eso se recalculan el día del
     * chequeo y sus dos vecinos.
     */
    public function consolidate(SfFieldCheck $check): void
    {
        $dia = $check->checked_at->copy()->startOfDay();

        foreach ([$dia->copy()->subDay(), $dia, $dia->copy()->addDay()] as $fecha) {
            $this->consolidarDia($check->sf_employee_id, $fecha->toDateString(), $check->enterprise_id);
        }
    }

    /**
     * Deja el registro del día como dicen los chequeos de campo. Devuelve si
     * cambió algo. Con $aplicar = false solo lo calcula.
     */
    public function consolidarDia(int $empleadoId, string $fecha, int $enterpriseId, bool $aplicar = true): bool
    {
        [$checkIn, $checkOut] = $this->jornada($empleadoId, $fecha);

        $existingRecord = SfAttendanceRecord::where('sf_employee_id', $empleadoId)
            ->whereDate('date', $fecha)
            ->first();

        // Solo un registro que salió del campo (no importado de Excel) se
        // recalcula completo; en uno importado solo se llena lo que hay.
        $delCampo = ! $existingRecord
            || ($existingRecord->source_device === self::ORIGEN_CAMPO && ! $existingRecord->source_file);

        // Un día sin chequeos de campo solo se toca si su registro del campo
        // perdió la entrada o la salida (pasó al día anterior).
        if (! $checkIn && ! $checkOut
            && (! $existingRecord || ! $delCampo || (! $existingRecord->check_in && ! $existingRecord->check_out))) {
            return false;
        }

        // Se quedó sin ninguna checada (su salida pasó al día anterior): un
        // renglón en blanco no dice nada, se borra. Si RH le puso un estado
        // («no vino») o una nota, se conserva y solo se vacían las horas.
        if (! $checkIn && ! $checkOut && in_array($existingRecord->status, ['present', 'late'], true)
            && blank($existingRecord->notes)) {
            if ($aplicar) {
                $existingRecord->delete();
                $this->broadcastUpdate($existingRecord, $enterpriseId, false, 'deleted');
            }

            return true;
        }

        $payload = ['source_device' => self::ORIGEN_CAMPO];

        // No degradar una clasificación de RH ("el empleado no vino": absent,
        // sick_leave, holiday, half_day...) solo porque un chequeo biométrico
        // se resolvió ese mismo día. Solo se fija/mantiene 'present' cuando no
        // hay registro previo, o cuando el registro existente ya estaba en un
        // estado "sí vino" (present/late) — de lo contrario se conserva el
        // status actual tal cual.
        if (! $existingRecord || in_array($existingRecord->status, ['present', 'late'], true)) {
            $payload['status'] = 'present';
        }

        // Lo que vino del campo se reemplaza completo (una salida puede pasar
        // al día anterior); en un registro importado solo se llena lo que hay.
        if ($checkIn || $delCampo) {
            $payload['check_in'] = $checkIn;
        }
        if ($checkOut || $delCampo) {
            $payload['check_out'] = $checkOut;
        }
        $entrada = $payload['check_in'] ?? $existingRecord?->check_in;
        $salida = $payload['check_out'] ?? $existingRecord?->check_out;
        if ($entrada && $salida && $salida > $entrada) {
            $payload['hours_worked'] = round($entrada->diffInMinutes($salida) / 60, 2);
        } elseif ($delCampo) {
            $payload['hours_worked'] = null;
        }

        if ($existingRecord && ! $this->cambia($existingRecord, $payload)) {
            return false;
        }
        if (! $aplicar) {
            return true;
        }

        if ($existingRecord) {
            $existingRecord->update($payload);
            $record = $existingRecord;
        } else {
            $record = SfAttendanceRecord::create(['sf_employee_id' => $empleadoId, 'date' => $fecha] + $payload);
        }

        // Ver comentario original en VerifyFieldCheckJob (git blame) — normaliza
        // la columna DATE cruda para que updateOrCreate() sea idempotente sin
        // importar el motor de BD (SQLite en tests vs MySQL en producción).
        DB::table('sf_attendance_records')->where('id', $record->id)->update(['date' => $fecha]);

        $this->broadcastUpdate($record, $enterpriseId, $existingRecord === null);

        return true;
    }

    /**
     * Entrada y salida de la jornada que empieza en $fecha.
     *
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    private function jornada(int $empleadoId, string $fecha): array
    {
        $dia = Carbon::parse($fecha);

        // Desde el día anterior (sus entradas pueden llevarse las salidas de
        // la madrugada de $fecha) hasta el siguiente (sus salidas de madrugada
        // pueden ser de $fecha).
        $resueltos = SfFieldCheck::where('sf_employee_id', $empleadoId)
            ->whereIn('verification_status', [SfFieldCheck::STATUS_VERIFIED, SfFieldCheck::STATUS_MANUALLY_APPROVED])
            ->where('checked_at', '>=', $dia->copy()->subDay())
            ->where('checked_at', '<', $dia->copy()->addDays(2))
            ->orderBy('checked_at')
            ->get(['id', 'type', 'checked_at']);

        $entradas = $resueltos->where('type', SfFieldCheck::TYPE_CHECK_IN)->values();

        $checkIn = $entradas->filter(fn (SfFieldCheck $e) => $e->checked_at->toDateString() === $fecha)->min('checked_at');
        $checkOut = $resueltos->where('type', SfFieldCheck::TYPE_CHECK_OUT)
            ->filter(fn (SfFieldCheck $s) => $this->diaDeLaSalida($s, $entradas) === $fecha)
            ->max('checked_at');

        return [$checkIn, $checkOut];
    }

    /** @param Collection<int, SfFieldCheck> $entradas ordenadas por hora */
    private function diaDeLaSalida(SfFieldCheck $salida, Collection $entradas): string
    {
        $hora = $salida->checked_at;
        $entrada = $entradas->last(fn (SfFieldCheck $e) => $e->checked_at->lt($hora)
            && abs($e->checked_at->diffInMinutes($hora)) <= self::MAX_HORAS_TURNO * 60);
        if ($entrada) {
            return $entrada->checked_at->toDateString();
        }

        // Sin su entrada (quedó en revisión): si ese día se entra horas después,
        // la salida es del turno anterior (velador que sale en la mañana y
        // vuelve en la tarde), no de la entrada de la tarde.
        $despues = $entradas->first(fn (SfFieldCheck $e) => $e->checked_at->gt($hora)
            && $e->checked_at->isSameDay($hora));
        if ($despues && abs($hora->diffInMinutes($despues->checked_at)) >= self::MIN_HORAS_ENTRE_TURNOS * 60) {
            return $hora->copy()->subDay()->toDateString();
        }

        return $hora->toDateString();
    }

    private function cambia(SfAttendanceRecord $registro, array $payload): bool
    {
        foreach ($payload as $campo => $valor) {
            $actual = $registro->{$campo};
            if (in_array($campo, ['check_in', 'check_out'], true)) {
                if ($actual?->format('Y-m-d H:i:s') !== $valor?->format('Y-m-d H:i:s')) {
                    return true;
                }
            } elseif ($campo === 'hours_worked') {
                if (($actual === null) !== ($valor === null) || abs((float) $actual - (float) $valor) > 0.001) {
                    return true;
                }
            } elseif ($actual !== $valor) {
                return true;
            }
        }

        return false;
    }

    /**
     * Mejor esfuerzo: si no se puede resolver el slug de la empresa (dato
     * corrupto/borrado), no se rompe la consolidación por esto — solo se omite
     * el broadcast, la asistencia ya quedó guardada correctamente arriba.
     */
    private function broadcastUpdate(SfAttendanceRecord $record, int $enterpriseId, bool $wasCreated, ?string $accion = null): void
    {
        $enterpriseSlug = Enterprise::find($enterpriseId)?->slug;
        if (! $enterpriseSlug) {
            return;
        }

        $record->load('employee:id,code,checker_key,first_name,last_name,second_last_name');

        broadcast(new SfAttendanceRecordUpdated(
            $accion ?? ($wasCreated ? 'created' : 'updated'),
            $record->toArray(),
            $enterpriseSlug,
            'administration',
            'personal',
        ));
    }
}
