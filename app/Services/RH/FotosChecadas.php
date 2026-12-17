<?php

namespace App\Services\RH;

use App\Models\SfFieldCheck;
use App\Models\TimeClockCheck;
use App\Support\Biometria\RetencionEvidencia;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Fotos del biométrico que respaldan las horas del reporte de checador (dato
 * sensible, LFPDPPP). Solo cuentan las checadas verificadas o aprobadas a mano,
 * y sin acceso a la empresa no sale ni el id ni la foto.
 *
 * Una foto es null (sin foto) o ['id' => ?int, 'estado' => 'disponible'|'vencida'|'sin_acceso'].
 */
class FotosChecadas
{
    public const MINIATURAS_POR_LOTE = 100;

    /** Los dos modelos de checada usan los mismos valores. */
    private const VALIDAS = [SfFieldCheck::STATUS_VERIFIED, SfFieldCheck::STATUS_MANUALLY_APPROVED];

    private const SIN_ACCESO = ['id' => null, 'estado' => 'sin_acceso'];

    /** Dos checadas en el mismo minuto (doble toque) son una sola: la entrada. */
    public static function salidaVigente(?CarbonInterface $entrada, ?CarbonInterface $salida): ?CarbonInterface
    {
        return $entrada && $salida && $entrada->format('Y-m-d H:i') === $salida->format('Y-m-d H:i') ? null : $salida;
    }

    /**
     * El acceso se decide por la empresa de la checada.
     *
     * @return array<int, array<string, array{entrada: ?array, salida: ?array}>> [empleado][fecha]
     */
    public function paraSf(Collection $registros, array $empresasConAcceso): array
    {
        $checadas = $this->checadas(
            SfFieldCheck::query(),
            'sf_employee_id',
            $this->conHora($registros),
            ['enterprise_id'],
        );

        return $this->porDia(
            $registros,
            'sf_employee_id',
            fn (int $empleado, string $tipo, CarbonInterface $hora) => $this->foto(
                $check = $this->emparejada($checadas, $empleado, $tipo, $hora),
                $check === null || in_array($check->enterprise_id, $empresasConAcceso),
            ),
        );
    }

    /**
     * El acceso se decide por la empresa del empleado: sin él ni se consultan sus
     * checadas, y cada hora suya dice «sin acceso» (haya habido checada o no).
     *
     * @return array<int, array<string, array{entrada: ?array, salida: ?array}>> [empleado][fecha]
     */
    public function paraRh(Collection $registros, Collection $empleados, array $empresasConAcceso): array
    {
        $conAcceso = $empleados->whereIn('enterprise_id', $empresasConAcceso)->pluck('id')->flip();
        $checadas = $this->checadas(
            TimeClockCheck::query(),
            'employee_id',
            $this->conHora($registros)->filter(fn ($r) => $conAcceso->has($r->employee_id)),
        );

        return $this->porDia(
            $registros,
            'employee_id',
            fn (int $empleado, string $tipo, CarbonInterface $hora) => $conAcceso->has($empleado)
                ? $this->foto($this->emparejada($checadas, $empleado, $tipo, $hora), true)
                : self::SIN_ACCESO,
        );
    }

    /**
     * Ruta de la foto de las checadas que el usuario puede ver; lo demás (otro
     * estado, sin foto, otra empresa o inexistente) no aparece.
     *
     * @param  'sf'|'rh'  $ambito
     * @return array<int, string> [id de checada] => ruta en el disco privado
     */
    public function rutas(string $ambito, array $ids, array $empresasConAcceso): array
    {
        // Los empleados dados de baja siguen saliendo en el reporte.
        $delEmpleado = fn (Builder $q) => $q->withTrashed()->whereIn('enterprise_id', $empresasConAcceso);

        $query = $ambito === 'sf'
            ? SfFieldCheck::query()
                ->whereIn('enterprise_id', $empresasConAcceso)
                ->whereHas('employee', $delEmpleado)
            : TimeClockCheck::query()->whereHas('employee', $delEmpleado);

        return $query
            ->whereKey($ids)
            ->whereIn('verification_status', self::VALIDAS)
            ->whereNotNull('evidence_photo_path')
            ->pluck('evidence_photo_path', 'id')
            ->all();
    }

    private function conHora(Collection $registros): Collection
    {
        return $registros->filter(fn ($r) => $r->check_in || $r->check_out);
    }

    /**
     * Una sola consulta para toda la pantalla, agrupada por «empleado|tipo» y en
     * orden de hora. Va hasta el día siguiente por las salidas de madrugada.
     */
    private function checadas(Builder $query, string $llave, Collection $registros, array $columnas = []): Collection
    {
        if ($registros->isEmpty()) {
            return collect();
        }

        return $query
            ->whereIn($llave, $registros->pluck($llave)->unique()->values()->all())
            ->whereIn('verification_status', self::VALIDAS)
            ->whereBetween('checked_at', [
                $registros->min('date')->copy()->startOfDay(),
                $registros->max('date')->copy()->addDay()->endOfDay(),
            ])
            ->orderBy('checked_at')
            ->orderBy('id')
            ->get(['id', $llave, 'type', 'checked_at', 'created_at', 'evidence_photo_path', ...$columnas])
            ->toBase()
            ->groupBy(fn (Model $c) => $c->{$llave} . '|' . $c->type);
    }

    /** @param Closure(int, string, CarbonInterface): ?array $foto */
    private function porDia(Collection $registros, string $llave, Closure $foto): array
    {
        $fotos = [];
        foreach ($this->conHora($registros) as $registro) {
            $empleado = $registro->{$llave};
            $entrada = $registro->check_in;
            $salida = self::salidaVigente($entrada, $registro->check_out);

            $fotos[$empleado][$registro->date->toDateString()] = [
                'entrada' => $entrada ? $foto($empleado, SfFieldCheck::TYPE_CHECK_IN, $entrada) : null,
                'salida' => $salida ? $foto($empleado, SfFieldCheck::TYPE_CHECK_OUT, $salida) : null,
            ];
        }

        return $fotos;
    }

    /**
     * La checada que dio la hora que se ve (mismo minuto). Si no hay, en el día de
     * esa hora: la primera para la entrada y la última para la salida.
     */
    private function emparejada(Collection $checadas, int $empleado, string $tipo, CarbonInterface $hora): ?Model
    {
        $candidatas = $checadas->get($empleado . '|' . $tipo) ?? collect();
        if ($tipo === SfFieldCheck::TYPE_CHECK_OUT) {
            $candidatas = $candidatas->reverse();
        }
        $minuto = $hora->format('Y-m-d H:i');

        return $candidatas->first(fn (Model $c) => $c->checked_at->format('Y-m-d H:i') === $minuto)
            ?? $candidatas->first(fn (Model $c) => $c->checked_at->isSameDay($hora));
    }

    private function foto(?Model $check, bool $conAcceso): ?array
    {
        if (! $conAcceso) {
            return self::SIN_ACCESO;
        }
        if (! $check) {
            return null;
        }
        if ($check->evidence_photo_path !== null) {
            return ['id' => $check->id, 'estado' => 'disponible'];
        }

        // Sin archivo y con más días que el plazo más corto que se llegó a usar: la
        // purgó biometrics:purge (antes del mínimo de 5 años borraba a los 90 días).
        return $check->created_at->lt(now()->subDays(RetencionEvidencia::PLAZO_ANTERIOR_DIAS))
            ? ['id' => $check->id, 'estado' => 'vencida']
            : null;
    }
}
