<?php

namespace App\Services\Combustible;

use App\Exceptions\Combustible\DispensadorNoDisponible;
use App\Exceptions\Combustible\SincronizacionOcupada;
use App\Models\Combustible\CombustibleMovimiento;
use App\Models\Combustible\CombustibleSincronizacion;
use App\Models\Combustible\CombustibleTanque;
use App\Models\Combustible\CombustibleVinculoDispensador;
use App\Models\Enterprise;
use App\Models\User;
use App\Support\Combustible\ClaveExterna;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

/**
 * Convierte las cargas del dispensador (Triton) en movimientos del libro del tanque
 * del taller. No calcula nada de costos: todo se escribe con LibroTanque, que además
 * rehace el costeo. Cada carga es su propia transacción y su propio manejo de errores:
 * una carga mala se cuenta y se sigue; una carga ya registrada no se vuelve a crear.
 */
class SincronizadorDispensador
{
    private const CANDADO = 'combustible:dispensador';

    private const CANDADO_SEGUNDOS = 900;

    /** Errores por carga que se guardan en la bitácora (los demás solo se cuentan). */
    private const MAX_DETALLE = 50;

    private const RESULTADO_NUEVA = 'nueva';

    private const RESULTADO_POR_REVISAR = 'por_revisar';

    private const RESULTADO_DUPLICADA = 'duplicada';

    public function __construct(
        private readonly DispensadorTriton $triton,
        private readonly LibroTanque $libro,
    ) {
    }

    /**
     * @param  string  $origen  `programada` o `manual`
     *
     * @throws DispensadorNoDisponible  apagado, sin configurar o tanque configurado inválido
     * @throws SincronizacionOcupada    ya hay otra corrida en curso
     */
    public function sincronizar(string $origen, ?int $userId = null, ?Carbon $desde = null, ?Carbon $hasta = null): CombustibleSincronizacion
    {
        $tanque = $this->tanqueDelDispensador();

        $candado = Cache::lock(self::CANDADO, self::CANDADO_SEGUNDOS);
        if (! $candado->get()) {
            throw new SincronizacionOcupada('Ya hay una sincronización con el dispensador en curso.');
        }

        try {
            return $this->correr($tanque, $origen, $userId, $desde, $hasta);
        } finally {
            $candado->release();
        }
    }

    private function tanqueDelDispensador(): CombustibleTanque
    {
        if (! $this->triton->habilitado()) {
            throw new DispensadorNoDisponible(
                $this->triton->configurado()
                    ? 'La sincronización con el dispensador está apagada.'
                    : 'Falta configurar el dispensador.'
            );
        }

        $tanque = CombustibleTanque::find((int) config('combustible.dispensador.tanque_id'));
        $empresaId = Enterprise::where('slug', 'splendidfarms')->value('id');

        if (! $tanque || $empresaId === null || (int) $tanque->enterprise_id !== (int) $empresaId) {
            throw new DispensadorNoDisponible('El tanque configurado para el dispensador no existe o no es de Splendid Farms.');
        }
        if (! $tanque->tiene_dispensador) {
            throw new DispensadorNoDisponible('El tanque configurado para el dispensador no está marcado con dispensador.');
        }

        return $tanque;
    }

    private function correr(CombustibleTanque $tanque, string $origen, ?int $userId, ?Carbon $desde, ?Carbon $hasta): CombustibleSincronizacion
    {
        $zona = (string) config('app.timezone');
        $inicio = now();
        $hasta = $hasta ? $hasta->copy()->timezone($zona) : $inicio->copy();
        $desde = $desde ? $desde->copy()->timezone($zona) : $this->desdeAutomatico($tanque, $inicio, $hasta, $zona);
        // Toda corrida lleva un usuario: quien la pidió o, si es programada, el configurado. Sin él no se lee nada.
        $usuario = $userId ?? $this->usuarioConfigurado();

        $cuenta = ['nuevas' => 0, 'duplicadas' => 0, 'por_revisar' => 0, 'errores' => 0];
        $detalle = [];
        $mensaje = null;
        $estado = CombustibleSincronizacion::ESTADO_OK;

        try {
            if ($usuario === null) {
                throw new DispensadorNoDisponible('Falta configurar un usuario válido para el dispensador (DISPENSADOR_USUARIO_ID).');
            }

            $contexto = $this->contexto($tanque, $usuario);
            $ventana = max(1, (int) config('combustible.dispensador.ventana_dias', 7));

            $cursor = $desde->copy();
            while ($cursor < $hasta) {
                $fin = $cursor->copy()->addDays($ventana);
                if ($fin > $hasta) {
                    $fin = $hasta->copy();
                }

                foreach ($this->ordenar($this->triton->cargas($cursor, $fin), $zona) as $carga) {
                    $this->procesar($carga, $contexto, $cuenta, $detalle);
                }

                $cursor = $fin;
            }
        } catch (Throwable $e) {
            // Lo ya registrado se queda (cada carga es su transacción). El mensaje nunca lleva el token.
            $estado = CombustibleSincronizacion::ESTADO_ERROR;
            $mensaje = $this->mensajeLimpio($e, $e instanceof DispensadorNoDisponible ? '' : 'Error inesperado: ');
        }

        return CombustibleSincronizacion::create([
            'enterprise_id' => $tanque->enterprise_id,
            'origen' => $origen,
            'user_id' => $userId,
            'desde' => $desde,
            'hasta' => $hasta,
            'estado' => $estado,
            'nuevas' => $cuenta['nuevas'],
            'duplicadas' => $cuenta['duplicadas'],
            'por_revisar' => $cuenta['por_revisar'],
            'errores' => $cuenta['errores'],
            'mensaje' => $mensaje,
            'detalle' => $detalle === [] ? null : $detalle,
            'started_at' => $inicio,
            'finished_at' => now(),
        ]);
    }

    /** Última carga del dispensador en el tanque (también sus traspasos de salida) menos el margen; sin ninguna, los días iniciales. */
    private function desdeAutomatico(CombustibleTanque $tanque, Carbon $ahora, Carbon $hasta, string $zona): Carbon
    {
        $ultima = CombustibleMovimiento::where('enterprise_id', $tanque->enterprise_id)
            ->where('tanque_id', $tanque->id)
            ->where('origen', CombustibleMovimiento::ORIGEN_DISPENSADOR)
            ->max('fecha_hora');

        if ($ultima !== null) {
            $margen = max(0, (int) config('combustible.dispensador.margen_dias', 2));

            // Un último movimiento con fecha futura no deja la ventana al revés: nunca pasa de hasta menos el margen.
            return Carbon::parse($ultima, $zona)->subDays($margen)->min($hasta->copy()->subDays($margen));
        }

        return $ahora->copy()->subDays(max(1, (int) config('combustible.dispensador.dias_iniciales', 7)));
    }

    /**
     * @return array{tanque: CombustibleTanque, user_id: int, zona: string, vehiculos: Collection, lotes: Collection, destinos: array<int, ?CombustibleTanque>}
     */
    private function contexto(CombustibleTanque $tanque, int $userId): array
    {
        $vinculos = CombustibleVinculoDispensador::where('enterprise_id', $tanque->enterprise_id)->get();

        return [
            'tanque' => $tanque,
            'user_id' => $userId,
            'zona' => (string) config('app.timezone'),
            'vehiculos' => $vinculos->where('tipo', CombustibleVinculoDispensador::TIPO_VEHICULO)->keyBy(fn ($v) => (string) $v->clave_externa),
            'lotes' => $vinculos->where('tipo', CombustibleVinculoDispensador::TIPO_LOTE)->keyBy(fn ($v) => (string) $v->clave_externa),
            'destinos' => [],
        ];
    }

    /**
     * En orden de fecha e id. Lo que no se puede ordenar (sin fecha válida) va primero:
     * igual se procesa y cuenta como error de esa carga.
     *
     * @param  array<int, mixed>  $cargas
     * @return list<mixed>
     */
    private function ordenar(array $cargas, string $zona): array
    {
        $llaves = [];
        foreach (array_values($cargas) as $i => $carga) {
            $fecha = '';
            if (is_array($carga) && is_string($carga['fecha_hora'] ?? null)) {
                try {
                    $fecha = Carbon::parse($carga['fecha_hora'], $zona)->timezone($zona)->format('Y-m-d H:i:s');
                } catch (Throwable) {
                    $fecha = '';
                }
            }
            // Las que no se pueden ordenar conservan su lugar original entre ellas.
            $id = $fecha !== '' && is_scalar($carga['id'] ?? null) ? (string) $carga['id'] : '';
            $llaves[] = [$fecha, $id, $i, $carga];
        }

        usort($llaves, function (array $a, array $b) {
            return [$a[0], $a[1] !== '' && ctype_digit($a[1]) ? (int) $a[1] : 0, $a[1], $a[2]]
                <=> [$b[0], $b[1] !== '' && ctype_digit($b[1]) ? (int) $b[1] : 0, $b[1], $b[2]];
        });

        return array_map(fn (array $l) => $l[3], $llaves);
    }

    /**
     * @param  array<string, mixed>  $contexto
     * @param  array<string, int>  $cuenta
     * @param  list<array{id_externo: ?string, mensaje: string}>  $detalle
     */
    private function procesar(mixed $carga, array &$contexto, array &$cuenta, array &$detalle): void
    {
        $idExterno = is_array($carga) && is_scalar($carga['id'] ?? null) ? trim((string) $carga['id']) : null;

        try {
            $resultado = $this->registrar($carga, $contexto);
        } catch (Throwable $e) {
            $cuenta['errores']++;
            if (count($detalle) < self::MAX_DETALLE) {
                $detalle[] = ['id_externo' => $idExterno === '' ? null : $idExterno, 'mensaje' => $this->mensajeLimpio($e)];
            }

            return;
        }

        if ($resultado === self::RESULTADO_DUPLICADA) {
            $cuenta['duplicadas']++;

            return;
        }

        $cuenta['nuevas']++;
        if ($resultado === self::RESULTADO_POR_REVISAR) {
            $cuenta['por_revisar']++;
        }
    }

    /**
     * @param  array<string, mixed>  $contexto
     * @return self::RESULTADO_*
     */
    private function registrar(mixed $carga, array &$contexto): string
    {
        if (! is_array($carga)) {
            throw new InvalidArgumentException('La carga no tiene el formato esperado.');
        }

        $id = is_scalar($carga['id'] ?? null) ? trim((string) $carga['id']) : '';
        if ($id === '' || mb_strlen($id) > 255) {
            throw new InvalidArgumentException('La carga no trae un id válido.');
        }

        $volumen = $carga['volumen'] ?? null;
        if (! is_numeric($volumen) || (float) $volumen <= 0 || (float) $volumen >= 1e8) {
            throw new InvalidArgumentException('El volumen de la carga no es válido.');
        }
        $litros = round((float) $volumen, 3);
        if ($litros <= 0) {
            throw new InvalidArgumentException('El volumen de la carga no es válido.');
        }

        $fechaTexto = $carga['fecha_hora'] ?? null;
        if (! is_string($fechaTexto) || trim($fechaTexto) === '') {
            throw new InvalidArgumentException('La carga no trae una fecha y hora válidas.');
        }
        try {
            // El dispensador reporta la hora local de pared: se interpreta en la zona de la aplicación.
            // Si trae zona explícita (Z, +00:00) se convierte a la de la aplicación antes de guardar.
            $fecha = Carbon::parse($fechaTexto, $contexto['zona'])->timezone($contexto['zona'])->format('Y-m-d H:i:s');
        } catch (Throwable) {
            throw new InvalidArgumentException('La fecha y hora de la carga no son válidas.');
        }

        $tanque = $contexto['tanque'];
        $existe = fn () => CombustibleMovimiento::where('enterprise_id', $tanque->enterprise_id)
            ->where('id_externo', $id)
            ->exists();
        if ($existe()) {
            return self::RESULTADO_DUPLICADA;
        }

        $vehiculoClave = ClaveExterna::vehiculo($carga);
        $vehiculoClave = $vehiculoClave === null ? null : mb_substr($vehiculoClave, 0, 191);
        $loteNombre = $this->texto($carga['lote_nombre'] ?? null);
        $folio = $this->texto($carga['folio'] ?? null);
        $km = $carga['kilometraje_final'] ?? null;

        $comunes = [
            'fecha_hora' => $fecha,
            'litros' => $litros,
            'observaciones' => trim('Triton folio ' . ($folio ?? '')),
            'origen' => CombustibleMovimiento::ORIGEN_DISPENSADOR,
            'id_externo' => $id,
        ];

        $vinculo = $vehiculoClave === null ? null : $contexto['vehiculos']->get($vehiculoClave);
        $tanqueDestino = $this->tanqueDestino($vinculo, $tanque, $contexto);
        $usuario = $contexto['user_id'];

        try {
            if ($tanqueDestino) {
                $this->libro->registrarTraspaso($tanque, $tanqueDestino, $comunes, $usuario, permitirNegativo: true);

                return self::RESULTADO_NUEVA;
            }

            $despacho = $comunes + [
                'fixed_asset_id' => null,
                'lote_id' => null,
                'es_todos' => false,
                'operador_nombre' => $this->texto($carga['conductor_nombre'] ?? null),
                'km_horas' => is_numeric($km) && (float) $km >= 0 && (float) $km < 1e9 ? $km : null,
                'vehiculo_externo' => $this->texto($carga['vehiculo_nombre'] ?? null),
                'vehiculo_clave' => $vehiculoClave,
                'lote_externo' => $loteNombre,
                'motivo_revision' => null,
            ];

            if ($vinculo?->fixed_asset_id === null) {
                $despacho['motivo_revision'] = CombustibleMovimiento::MOTIVO_VEHICULO_SIN_LIGAR;
            } else {
                $despacho['fixed_asset_id'] = $vinculo->fixed_asset_id;
                if ($loteNombre !== null) {
                    $destinoLote = $contexto['lotes']->get((string) ClaveExterna::lote($loteNombre))?->destinoDeLote();
                    if ($destinoLote !== null) {
                        $despacho['lote_id'] = $destinoLote['lote_id'];
                        $despacho['es_todos'] = $destinoLote['es_todos'];
                    } else {
                        $despacho['motivo_revision'] = CombustibleMovimiento::MOTIVO_LOTE_SIN_LIGAR;
                    }
                }
            }

            $movimiento = $this->libro->registrarDespacho($tanque, $despacho, $usuario, permitirNegativo: true);

            // El costeo puede dejarlo por revisar (p. ej. el lote no tenía temporada ese día).
            return $movimiento->estado === CombustibleMovimiento::ESTADO_POR_REVISAR
                ? self::RESULTADO_POR_REVISAR
                : self::RESULTADO_NUEVA;
        } catch (UniqueConstraintViolationException $e) {
            // Otra corrida (o un alta manual) registró ese id_externo entre la consulta y el insert.
            if (str_contains($e->getMessage(), 'id_externo')) {
                return self::RESULTADO_DUPLICADA;
            }

            throw $e;
        }
    }

    /**
     * Tanque al que se traspasa la carga si el vehículo está ligado a uno. Un vínculo cuyos
     * destinos se borraron (todo nulo) cuenta como sin ligar, y el propio tanque del dispensador
     * no puede ser destino: esa carga queda como despacho por revisar (el combustible sí salió).
     *
     * @param  array<string, mixed>  $contexto
     */
    private function tanqueDestino(?CombustibleVinculoDispensador $vinculo, CombustibleTanque $origen, array &$contexto): ?CombustibleTanque
    {
        $id = $vinculo?->combustible_tanque_id;
        if ($id === null || (int) $id === $origen->id) {
            return null;
        }

        if (! array_key_exists($id, $contexto['destinos'])) {
            $contexto['destinos'][$id] = CombustibleTanque::find($id);
        }

        return $contexto['destinos'][$id];
    }

    /**
     * Usuario configurado para las corridas programadas (DISPENSADOR_USUARIO_ID), solo si existe.
     * También lo usa RepartoCombustible::aplicar como último responsable de las líneas del reparto.
     */
    public static function usuarioConfigurado(): ?int
    {
        $id = (int) config('combustible.dispensador.usuario_id');

        return $id > 0 && User::whereKey($id)->exists() ? $id : null;
    }

    private function texto(mixed $valor): ?string
    {
        if (! is_scalar($valor)) {
            return null;
        }
        $texto = trim((string) $valor);

        return $texto === '' ? null : mb_substr($texto, 0, 255);
    }

    private function mensajeLimpio(Throwable $e, string $prefijo = ''): string
    {
        $mensaje = $e instanceof ValidationException
            ? (collect($e->errors())->flatten()->first() ?? $e->getMessage())
            : $e->getMessage();

        return mb_substr($this->triton->limpiar($prefijo . $mensaje), 0, 500);
    }
}
