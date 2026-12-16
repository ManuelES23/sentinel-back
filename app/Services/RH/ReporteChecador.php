<?php

namespace App\Services\RH;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\EmployeeIncident;
use App\Models\Holiday;
use App\Models\IncidentType;
use App\Models\SfAttendanceRecord;
use App\Models\SfEmployee;
use App\Models\SfPositionAssignment;
use App\Services\SplendidFarms\SfDailyPositionService;
use App\Services\SplendidFarms\SfPayrollCalculator;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Reporte de checador: una fila por empleado y, por día, entrada, salida, horas y
 * horas extra. Las celdas salen ya formateadas (el front solo las dibuja e imprime).
 * Cada día trae además las fotos del biométrico de la entrada y la salida (FotosChecadas).
 * Horas = salida − entrada, menos la comida configurada; extra = lo que pase de la
 * jornada del día (ver JornadaAsistencia).
 * Un día sin checadas que es festivo en el catálogo (EmpresaDeFestivos) dice FESTIVO.
 */
class ReporteChecador
{
    private const NO_CHECO = 'NO CHECÓ';

    private const SIN_HORARIO = 'SIN HORARIO';

    private const MAX_DIAS = 31;

    private const MOTIVOS_DE_ESTADO = [
        'vacation' => 'VACACIONES',
        'sick_leave' => 'INCAPACIDAD',
        'holiday' => 'FESTIVO',
        'personal_leave' => 'PERMISO',
    ];

    public function __construct(
        private EmpresaDeFestivos $empresaDeFestivos,
        private ConfiguracionJornada $configuracion,
        private HorarioEmpleado $horarios,
        private SfDailyPositionService $puestos,
        private FotosChecadas $fotos,
    ) {}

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

    /**
     * Empleados de RH (todas las empresas). Las fotos solo salen de las empresas
     * de $empresasConAcceso.
     */
    public function grupoEsplendido(string $desde, string $hasta, array $empresasConAcceso): array
    {
        return $this->armar(
            desde: $desde,
            hasta: $hasta,
            empleados: Employee::query()->with(['enterprise:id,name', 'department:id,name', 'position:id,name']),
            registros: AttendanceRecord::query(),
            llave: 'employee_id',
            ficha: fn (Employee $e) => [
                'departamento' => $e->department?->name ?? '',
                'puesto' => $e->position?->name ?? '',
                'empresa' => $e->enterprise?->name ?? '',
                'tipo' => '',
            ],
            origenFestivos: fn (Employee $e) => $this->empresaDeFestivos->origen($e),
            jornadas: fn (Collection $lista) => $this->jornadasDeRh($lista),
            fotos: fn (Collection $marcas, Collection $lista) => $this->fotos->paraRh($marcas, $lista, $empresasConAcceso),
            motivosPorDia: fn (array $ids) => $this->motivosDeIncidencias($ids, $desde, $hasta),
        );
    }

    /** Personal de Splendid Farms de una empresa. La columna puesto es la del alta. */
    public function splendidFarms(string $desde, string $hasta, int $enterpriseId, array $empresasConAcceso): array
    {
        return $this->armar(
            desde: $desde,
            hasta: $hasta,
            empleados: SfEmployee::query()->where('enterprise_id', $enterpriseId),
            registros: SfAttendanceRecord::query(),
            llave: 'sf_employee_id',
            ficha: fn (SfEmployee $e) => [
                'departamento' => $e->department ?? '',
                'puesto' => $e->position ?? '',
                'empresa' => '',
                'tipo' => $e->employee_type ?? '',
            ],
            origenFestivos: fn () => $enterpriseId,
            jornadas: fn (Collection $lista) => $this->jornadasDeSf($lista, $enterpriseId, $desde, $hasta),
            fotos: fn (Collection $marcas) => $this->fotos->paraSf($marcas, $empresasConAcceso),
        );
    }

    /**
     * $jornadas recibe la lista de empleados, carga de una vez lo que necesite y
     * devuelve fn (object $empleado, string $fecha, bool $festivo):
     * array{comida: ?int, umbral: int, jornada: ?int}, sin consultar más.
     * $fotos recibe los registros del rango y los empleados y devuelve
     * [empleado][fecha] => ['entrada' => ?array, 'salida' => ?array].
     */
    private function armar(
        string $desde,
        string $hasta,
        Builder $empleados,
        Builder $registros,
        string $llave,
        Closure $ficha,
        Closure $origenFestivos,
        Closure $jornadas,
        Closure $fotos,
        ?Closure $motivosPorDia = null,
    ): array {
        $fechas = array_map(
            fn (Carbon $dia) => $dia->toDateString(),
            iterator_to_array(CarbonPeriod::create($desde, $hasta), false),
        );

        $delRango = $registros
            ->whereIn($llave, (clone $empleados)->withTrashed()->select('id'))
            ->whereDate('date', '>=', $desde)
            ->whereDate('date', '<=', $hasta)
            ->get([$llave, 'date', 'check_in', 'check_out', 'status']);
        $porEmpleado = $delRango->groupBy($llave);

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
        $jornadaDelDia = $jornadas($lista);
        $fotosPorDia = $fotos($delRango, $lista);

        $festivos = $this->festivosPorOrigen($lista->map($origenFestivos)->unique()->all(), $desde, $hasta);

        $filas = $lista->map(function ($empleado) use ($fechas, $porEmpleado, $motivos, $ficha, $festivos, $origenFestivos, $jornadaDelDia, $fotosPorDia) {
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
                'dias' => array_map(function (string $fecha) use ($suyos, $motivos, $empleado, $ingreso, $baja, $susFestivos, $jornadaDelDia, $fotosPorDia) {
                    $registro = $suyos[$fecha] ?? null;
                    $motivo = self::MOTIVOS_DE_ESTADO[$registro?->status] ?? $motivos[$empleado->id][$fecha] ?? null;

                    $festivo = isset($susFestivos[$fecha]);

                    $jornada = $jornadaDelDia($empleado, $fecha, $festivo);

                    return [
                        'fecha' => $fecha,
                        ...$this->celda($fecha, $registro, $motivo, $festivo, $ingreso, $baja, $jornada),
                        'foto_entrada' => $fotosPorDia[$empleado->id][$fecha]['entrada'] ?? null,
                        'foto_salida' => $fotosPorDia[$empleado->id][$fecha]['salida'] ?? null,
                    ];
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
     * @param  array{comida: ?int, umbral: int, jornada: ?int}  $jornada
     * @return array{entrada: string, salida: string, horas: string, extra: string}
     */
    private function celda(string $fecha, ?object $registro, ?string $motivo, bool $festivo, ?string $ingreso, ?string $baja, array $jornada): array
    {
        $hoy = today()->toDateString();
        $entrada = $registro?->check_in;
        $salida = FotosChecadas::salidaVigente($entrada, $registro?->check_out);
        $sinChecadas = ! $entrada && ! $salida;
        $fueraDeContrato = ($ingreso && $fecha < $ingreso) || ($baja && $fecha > $baja);
        // El festivo no tapa otro motivo, ni la checada que le falte a quien sí trabajó.
        if ($festivo && $sinChecadas) {
            $motivo ??= 'FESTIVO';
        }

        if ($sinChecadas && ($fueraDeContrato || $fecha > $hoy || ($fecha === $hoy && ! $motivo))) {
            return ['entrada' => '', 'salida' => '', 'horas' => '', 'extra' => ''];
        }

        // Hoy, con una sola checada, la otra puede faltar todavía.
        $falta = $motivo ?? ($fecha < $hoy ? self::NO_CHECO : '');

        if ($entrada && $salida) {
            // Sin segundos, para que las horas cuadren con la entrada y la salida que se ven.
            $bruto = (int) $entrada->copy()->startOfMinute()->diffInMinutes($salida->copy()->startOfMinute(), false);
            $minutos = JornadaAsistencia::horas($bruto, $jornada['comida'], $jornada['umbral']);
            $horas = JornadaAsistencia::formato($minutos);
            $extra = $jornada['jornada'] === null
                ? self::SIN_HORARIO
                : JornadaAsistencia::formato(JornadaAsistencia::extra($minutos, $jornada['jornada']));
        } else {
            // Sin las dos checadas no hay extra: acompaña a las horas (0:00 o en blanco).
            $horas = $extra = $fecha < $hoy || $sinChecadas ? '0:00' : '';
        }

        return [
            'entrada' => $entrada ? $entrada->format('H:i') : $falta,
            'salida' => $salida ? $salida->format('H:i') : $falta,
            'horas' => $horas,
            'extra' => $extra,
        ];
    }

    /** RH: contra el horario de cada quien, con la comida general de su empresa. */
    private function jornadasDeRh(Collection $empleados): Closure
    {
        $configs = $this->configuracion->paraVarias($empleados->pluck('enterprise_id')->unique()->values()->all(), 'rh');
        $horarios = $this->horarios->paraVarios($empleados);

        return function (Employee $empleado, string $fecha, bool $festivo) use ($configs, $horarios): array {
            $config = $configs[$empleado->enterprise_id];

            return [
                'comida' => $config->comida_minutos,
                'umbral' => $config->umbral_comida_minutos,
                'jornada' => $festivo ? 0 : JornadaAsistencia::jornadaDeHorario(
                    $horarios[$empleado->id],
                    Carbon::parse($fecha),
                    $config->comida_minutos,
                    $config->umbral_comida_minutos,
                ),
            ];
        };
    }

    /**
     * SF: jornada fija de la empresa; la comida es la del grupo del puesto de ese
     * día (la asignación; si no hay, el puesto del alta de los permanentes).
     */
    private function jornadasDeSf(Collection $empleados, int $enterpriseId, string $desde, string $hasta): Closure
    {
        $config = $this->configuracion->para($enterpriseId, 'sf');
        $fijos = $this->puestos->fixedPositions($empleados, $this->puestos->positions($enterpriseId));
        // Incluye puestos dados de baja después: el día trabajado conserva su grupo.
        $asignaciones = SfPayrollCalculator::withPositionAndGroup(SfPositionAssignment::query())
            ->whereIn('sf_employee_id', $empleados->modelKeys())
            ->whereDate('assignment_date', '>=', $desde)
            ->whereDate('assignment_date', '<=', $hasta)
            ->get()
            ->keyBy(fn (SfPositionAssignment $a) => $a->sf_employee_id . '|' . $a->assignment_date->toDateString());

        return function (SfEmployee $empleado, string $fecha, bool $festivo) use ($config, $fijos, $asignaciones): array {
            $puesto = $asignaciones->get($empleado->id . '|' . $fecha)?->position ?? $fijos[$empleado->id] ?? null;

            return [
                'comida' => $this->configuracion->comidaDeGrupo($config, $puesto?->sf_position_group_id),
                'umbral' => $config->umbral_comida_minutos,
                'jornada' => $festivo
                    ? 0
                    : JornadaAsistencia::jornadaFija(Carbon::parse($fecha), $config->jornada_minutos, $config->dias_jornada),
            ];
        };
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
