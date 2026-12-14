<?php

namespace App\Services\RH;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\EmployeeIncident;
use App\Models\Holiday;
use App\Models\IncidentType;
use App\Models\SfAttendanceRecord;
use App\Models\SfEmployee;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Reporte de checador: una fila por empleado y, por día, entrada, salida y horas.
 * Las celdas salen ya formateadas (el front solo las dibuja e imprime).
 * Horas = salida − entrada, sin descontar comida.
 * Un día sin checadas que es festivo en el catálogo (EmpresaDeFestivos) dice FESTIVO.
 */
class ReporteChecador
{
    private const NO_CHECO = 'NO CHECÓ';

    private const MAX_DIAS = 31;

    private const MOTIVOS_DE_ESTADO = [
        'vacation' => 'VACACIONES',
        'sick_leave' => 'INCAPACIDAD',
        'holiday' => 'FESTIVO',
        'personal_leave' => 'PERMISO',
    ];

    public function __construct(private EmpresaDeFestivos $empresaDeFestivos) {}

    /** @return array{desde: string, hasta: string} más lo que pidan $reglas */
    public static function validar(Request $request, array $reglas = []): array
    {
        $datos = $request->validate([
            'desde' => 'required|date_format:Y-m-d',
            'hasta' => 'required|date_format:Y-m-d|after_or_equal:desde',
        ] + $reglas);

        if (Carbon::parse($datos['desde'])->addDays(self::MAX_DIAS - 1)->lt(Carbon::parse($datos['hasta']))) {
            throw ValidationException::withMessages(['hasta' => 'El rango máximo es de ' . self::MAX_DIAS . ' días.']);
        }

        return $datos;
    }

    /** Empleados de RH (todas las empresas). */
    public function grupoEsplendido(string $desde, string $hasta): array
    {
        return $this->armar(
            $desde,
            $hasta,
            Employee::query()->with(['enterprise:id,name', 'department:id,name', 'position:id,name']),
            AttendanceRecord::query(),
            'employee_id',
            fn (Employee $e) => [
                'departamento' => $e->department?->name ?? '',
                'puesto' => $e->position?->name ?? '',
                'empresa' => $e->enterprise?->name ?? '',
                'tipo' => '',
            ],
            fn (Employee $e) => $this->empresaDeFestivos->origen($e),
            fn (array $ids) => $this->motivosDeIncidencias($ids, $desde, $hasta),
        );
    }

    /** Personal de Splendid Farms de una empresa. El puesto es el fijo del alta. */
    public function splendidFarms(string $desde, string $hasta, int $enterpriseId): array
    {
        return $this->armar(
            $desde,
            $hasta,
            SfEmployee::query()->where('enterprise_id', $enterpriseId),
            SfAttendanceRecord::query(),
            'sf_employee_id',
            fn (SfEmployee $e) => [
                'departamento' => $e->department ?? '',
                'puesto' => $e->position ?? '',
                'empresa' => '',
                'tipo' => $e->employee_type ?? '',
            ],
            fn () => $enterpriseId,
        );
    }

    private function armar(
        string $desde,
        string $hasta,
        Builder $empleados,
        Builder $registros,
        string $llave,
        Closure $ficha,
        Closure $origenFestivos,
        ?Closure $motivosPorDia = null,
    ): array {
        $fechas = array_map(
            fn (Carbon $dia) => $dia->toDateString(),
            iterator_to_array(CarbonPeriod::create($desde, $hasta), false),
        );

        $porEmpleado = $registros
            ->whereIn($llave, (clone $empleados)->withTrashed()->select('id'))
            ->whereDate('date', '>=', $desde)
            ->whereDate('date', '<=', $hasta)
            ->get([$llave, 'date', 'check_in', 'check_out', 'status'])
            ->groupBy($llave);

        $conChecadas = $porEmpleado
            ->filter(fn ($filas) => $filas->contains(fn ($r) => $r->check_in || $r->check_out))
            ->keys()
            ->all();

        /** @var Collection $lista */
        $lista = $empleados
            ->withTrashed()
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $vigente) => $vigente->whereIn('status', ['active', 'on_leave'])->whereNull('deleted_at'))
                ->orWhereIn('id', $conChecadas))
            ->get();

        $motivos = $motivosPorDia ? $motivosPorDia($lista->modelKeys()) : [];

        $festivos = $this->festivosPorOrigen($lista->map($origenFestivos)->unique()->all(), $desde, $hasta);

        $filas = $lista->map(function ($empleado) use ($fechas, $porEmpleado, $motivos, $ficha, $festivos, $origenFestivos) {
            $susFestivos = $festivos[$origenFestivos($empleado)];
            $suyos = ($porEmpleado[$empleado->id] ?? collect())->keyBy(fn ($r) => $r->date->toDateString());
            $ingreso = $empleado->hire_date ? Carbon::parse($empleado->hire_date)->toDateString() : null;
            // Un recontratado puede conservar la fecha de baja anterior: solo cuenta si sigue de baja.
            $deBaja = $empleado->trashed() || ! in_array($empleado->status, ['active', 'on_leave'], true);
            $baja = $deBaja && $empleado->termination_date
                ? Carbon::parse($empleado->termination_date)->toDateString()
                : null;

            return [
                'id' => $empleado->id,
                'nombre' => $empleado->full_name,
                'clave' => trim((string) $empleado->checker_key) ?: 'N/A',
                ...$ficha($empleado),
                'dias' => array_map(function (string $fecha) use ($suyos, $motivos, $empleado, $ingreso, $baja, $susFestivos) {
                    $registro = $suyos[$fecha] ?? null;
                    $motivo = self::MOTIVOS_DE_ESTADO[$registro?->status] ?? $motivos[$empleado->id][$fecha] ?? null;

                    $festivo = isset($susFestivos[$fecha]);

                    return ['fecha' => $fecha, ...$this->celda($fecha, $registro, $motivo, $festivo, $ingreso, $baja)];
                }, $fechas),
            ];
        });

        return [
            'desde' => $desde,
            'hasta' => $hasta,
            'dias' => $fechas,
            'empleados' => $filas->sortBy(fn (array $f) => Str::lower(Str::ascii($f['nombre'])))->values()->all(),
        ];
    }

    /**
     * Lo que se escribe en un día. Cadena vacía = en blanco (aún no pasa, o la
     * persona no estaba contratada).
     *
     * @return array{entrada: string, salida: string, horas: string}
     */
    private function celda(string $fecha, ?object $registro, ?string $motivo, bool $festivo, ?string $ingreso, ?string $baja): array
    {
        $hoy = today()->toDateString();
        $entrada = $registro?->check_in;
        $salida = $registro?->check_out;
        // Dos checadas en el mismo minuto (doble toque) son una sola: la entrada.
        if ($entrada && $salida && $entrada->format('Y-m-d H:i') === $salida->format('Y-m-d H:i')) {
            $salida = null;
        }
        $sinChecadas = ! $entrada && ! $salida;
        $fueraDeContrato = ($ingreso && $fecha < $ingreso) || ($baja && $fecha > $baja);
        // El festivo no tapa otro motivo, ni la checada que le falte a quien sí trabajó.
        if ($festivo && $sinChecadas) {
            $motivo ??= 'FESTIVO';
        }

        if ($sinChecadas && ($fueraDeContrato || $fecha > $hoy || ($fecha === $hoy && ! $motivo))) {
            return ['entrada' => '', 'salida' => '', 'horas' => ''];
        }

        // Hoy, con una sola checada, la otra puede faltar todavía.
        $falta = $motivo ?? ($fecha < $hoy ? self::NO_CHECO : '');

        if ($entrada && $salida) {
            // Sin segundos, para que las horas cuadren con la entrada y la salida que se ven.
            $minutos = max(0, (int) $entrada->copy()->startOfMinute()->diffInMinutes($salida->copy()->startOfMinute(), false));
            $horas = sprintf('%d:%02d', intdiv($minutos, 60), $minutos % 60);
        } else {
            $horas = $fecha < $hoy || $sinChecadas ? '0:00' : '';
        }

        return [
            'entrada' => $entrada ? $entrada->format('H:i') : $falta,
            'salida' => $salida ? $salida->format('H:i') : $falta,
            'horas' => $horas,
        ];
    }

    /** @return array<int, array<string, int>> [empresa de origen][fecha] */
    private function festivosPorOrigen(array $origenes, string $desde, string $hasta): array
    {
        $porOrigen = [];
        foreach ($origenes as $origen) {
            $porOrigen[$origen] = Holiday::paraEmpresa($this->empresaDeFestivos->deEmpresa($origen))
                ->whereBetween('date', [$desde, $hasta])
                ->get(['date'])
                ->pluck('date')
                ->flip()
                ->all();
        }

        return $porOrigen;
    }

    /** @return array<int, array<string, string>> [empleado][fecha] => motivo */
    private function motivosDeIncidencias(array $ids, string $desde, string $hasta): array
    {
        $incidencias = EmployeeIncident::query()
            ->approved()
            ->whereIn('employee_id', $ids)
            ->whereDate('start_date', '<=', $hasta)
            ->whereDate('end_date', '>=', $desde)
            ->whereHas('incidentType', fn (Builder $q) => $q->where('affects_attendance', true))
            ->with('incidentType')
            ->get();

        $motivos = [];
        foreach ($incidencias as $incidencia) {
            if (! $motivo = $this->motivoDeIncidencia($incidencia->incidentType)) {
                continue;
            }
            $inicio = max($incidencia->start_date->toDateString(), $desde);
            $fin = min($incidencia->end_date->toDateString(), $hasta);
            foreach (CarbonPeriod::create($inicio, $fin) as $dia) {
                $motivos[$incidencia->employee_id][$dia->toDateString()] = $motivo;
            }
        }

        return $motivos;
    }

    /** Una «falta» no justifica nada: ese día se queda como NO CHECÓ. */
    private function motivoDeIncidencia(IncidentType $tipo): ?string
    {
        if (str_contains(Str::lower(Str::ascii($tipo->name)), 'vacaci')) {
            return 'VACACIONES';
        }

        return match ($tipo->category) {
            'illness', 'maternity' => 'INCAPACIDAD',
            'absence' => null,
            default => 'PERMISO',
        };
    }
}
