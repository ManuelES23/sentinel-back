<?php

namespace App\Services\Combustible;

use App\Models\Combustible\CombustibleMovimiento;
use App\Models\Combustible\CombustibleTanque;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Libro de cada tanque de combustible: único lugar donde se escriben sus
 * movimientos y donde se calculan la existencia, el valor y el costo promedio
 * ponderado. Cada escritura inserta el movimiento y vuelve a reproducir la
 * cadena del tanque desde ese punto (ver reproducir()).
 */
class LibroTanque
{
    /** Por debajo de este valor (en litros) la existencia se considera cero. */
    private const TOLERANCIA_LITROS = 0.0005;

    private const TIPOS_ENTRADA = [
        CombustibleMovimiento::TIPO_RELLENO,
        CombustibleMovimiento::TIPO_TRASPASO_ENTRADA,
    ];

    /**
     * @param  array{fecha_hora: string, litros: float|int|string, importe: float|int|string, factura_folio?: ?string, proveedor?: ?string, observaciones?: ?string, origen?: string, legacy_id?: ?string}  $d
     */
    public function registrarRelleno(CombustibleTanque $t, array $d, int $userId, bool $permitirNegativo = false): CombustibleMovimiento
    {
        $this->validarLitros($d);
        if (! isset($d['importe']) || ! is_numeric($d['importe']) || (float) $d['importe'] < 0) {
            throw ValidationException::withMessages(['importe' => 'El importe del relleno no puede ser negativo.']);
        }

        return $this->conRefrescoSiFalla([$t], fn () => DB::transaction(function () use ($t, $d, $userId, $permitirNegativo) {
            $tanque = $this->bloquear($t);

            $mov = CombustibleMovimiento::create([
                'enterprise_id' => $tanque->enterprise_id,
                'tanque_id' => $tanque->id,
                'tipo' => CombustibleMovimiento::TIPO_RELLENO,
                'fecha_hora' => $d['fecha_hora'],
                'litros' => $d['litros'],
                'costo_unitario' => $this->costoDeEntrada((float) $d['litros'], (float) $d['importe']),
                'importe' => round((float) $d['importe'], 2),
                'existencia_despues' => 0,
                'valor_despues' => 0,
                'costo_promedio_despues' => 0,
                'factura_folio' => $d['factura_folio'] ?? null,
                'proveedor' => $d['proveedor'] ?? null,
                'origen' => $d['origen'] ?? CombustibleMovimiento::ORIGEN_MANUAL,
                'legacy_id' => $d['legacy_id'] ?? null,
                'estado' => CombustibleMovimiento::ESTADO_VIGENTE,
                'observaciones' => $d['observaciones'] ?? null,
                'created_by' => $userId,
            ]);

            $this->reproducir($tanque, $this->texto($d['fecha_hora']), $permitirNegativo);
            $t->refresh();

            return $mov->refresh();
        }));
    }

    /**
     * Mueve litros de un tanque a otro al costo promedio del origen.
     *
     * @param  array{fecha_hora: string, litros: float|int|string, observaciones?: ?string, origen?: string, id_externo?: ?string, legacy_id?: ?string}  $d
     * @return array{0: CombustibleMovimiento, 1: CombustibleMovimiento} salida (origen) y entrada (destino)
     */
    public function registrarTraspaso(CombustibleTanque $origen, CombustibleTanque $destino, array $d, int $userId, bool $permitirNegativo = false): array
    {
        $this->validarLitros($d);
        if ($origen->id === $destino->id) {
            throw ValidationException::withMessages(['tanque_destino' => 'El traspaso debe ser entre tanques distintos.']);
        }
        if ($origen->enterprise_id !== $destino->enterprise_id) {
            throw ValidationException::withMessages(['tanque_destino' => 'El traspaso debe ser entre tanques de la misma empresa.']);
        }

        return $this->conRefrescoSiFalla([$origen, $destino], fn () => DB::transaction(function () use ($origen, $destino, $d, $userId, $permitirNegativo) {
            // Se bloquean en orden de id para que dos traspasos cruzados no se interbloqueen.
            $bloqueados = [];
            foreach ([$origen->id, $destino->id] as $id) {
                $bloqueados[$id] = null;
            }
            ksort($bloqueados);
            foreach (array_keys($bloqueados) as $id) {
                $bloqueados[$id] = $this->bloquear($id === $origen->id ? $origen : $destino);
            }
            $tanqueOrigen = $bloqueados[$origen->id];
            $tanqueDestino = $bloqueados[$destino->id];

            $base = [
                'enterprise_id' => $tanqueOrigen->enterprise_id,
                'fecha_hora' => $d['fecha_hora'],
                'litros' => $d['litros'],
                'existencia_despues' => 0,
                'valor_despues' => 0,
                'costo_promedio_despues' => 0,
                'origen' => $d['origen'] ?? CombustibleMovimiento::ORIGEN_MANUAL,
                'estado' => CombustibleMovimiento::ESTADO_VIGENTE,
                'observaciones' => $d['observaciones'] ?? null,
                'created_by' => $userId,
            ];

            $salida = CombustibleMovimiento::create($base + [
                'tanque_id' => $tanqueOrigen->id,
                'tipo' => CombustibleMovimiento::TIPO_TRASPASO_SALIDA,
                'tanque_contraparte_id' => $tanqueDestino->id,
                'id_externo' => $d['id_externo'] ?? null,
                'legacy_id' => $d['legacy_id'] ?? null,
            ]);
            $entrada = CombustibleMovimiento::create($base + [
                'tanque_id' => $tanqueDestino->id,
                'tipo' => CombustibleMovimiento::TIPO_TRASPASO_ENTRADA,
                'tanque_contraparte_id' => $tanqueOrigen->id,
                'traspaso_par_id' => $salida->id,
            ]);
            $salida->update(['traspaso_par_id' => $entrada->id]);

            // reproducir() del origen calcula el costo de la salida, se lo pasa a la entrada
            // y reproduce el destino desde esa fecha.
            $this->reproducir($tanqueOrigen, $this->texto($d['fecha_hora']), $permitirNegativo);
            $origen->refresh();
            $destino->refresh();

            return [$salida->refresh(), $entrada->refresh()];
        }));
    }

    /**
     * @param  array{fecha_hora: string, litros: float|int|string, fixed_asset_id?: ?int, lote_id?: ?int, es_todos?: bool, operador_employee_id?: ?int, operador_nombre?: ?string, actividad?: ?string, km_horas?: float|int|string|null, observaciones?: ?string, origen?: string, id_externo?: ?string, vehiculo_externo?: ?string, legacy_id?: ?string}  $d
     */
    public function registrarDespacho(CombustibleTanque $t, array $d, int $userId, bool $permitirNegativo = false): CombustibleMovimiento
    {
        $this->validarLitros($d);

        return $this->conRefrescoSiFalla([$t], fn () => DB::transaction(function () use ($t, $d, $userId, $permitirNegativo) {
            $tanque = $this->bloquear($t);

            $mov = CombustibleMovimiento::create([
                'enterprise_id' => $tanque->enterprise_id,
                'tanque_id' => $tanque->id,
                'tipo' => CombustibleMovimiento::TIPO_DESPACHO,
                'fecha_hora' => $d['fecha_hora'],
                'litros' => $d['litros'],
                'existencia_despues' => 0,
                'valor_despues' => 0,
                'costo_promedio_despues' => 0,
                'fixed_asset_id' => $d['fixed_asset_id'] ?? null,
                'lote_id' => $d['lote_id'] ?? null,
                'es_todos' => (bool) ($d['es_todos'] ?? false),
                'operador_employee_id' => $d['operador_employee_id'] ?? null,
                'operador_nombre' => $d['operador_nombre'] ?? null,
                'actividad' => $d['actividad'] ?? null,
                'km_horas' => $d['km_horas'] ?? null,
                'vehiculo_externo' => $d['vehiculo_externo'] ?? null,
                'origen' => $d['origen'] ?? CombustibleMovimiento::ORIGEN_MANUAL,
                'id_externo' => $d['id_externo'] ?? null,
                'legacy_id' => $d['legacy_id'] ?? null,
                'estado' => CombustibleMovimiento::ESTADO_VIGENTE,
                'observaciones' => $d['observaciones'] ?? null,
                'created_by' => $userId,
            ]);

            $this->reproducir($tanque, $this->texto($d['fecha_hora']), $permitirNegativo);
            $t->refresh();

            return $mov->refresh();
        }));
    }

    /**
     * Vuelve a calcular, desde `$desdeFechaHora`, la existencia, el valor y el costo
     * promedio de cada movimiento vigente del tanque, y deja el último estado en el
     * tanque. Las salidas de traspaso pasan su costo a la entrada del destino y el
     * destino se reproduce a su vez. Es el ÚNICO lugar donde se calculan esos valores.
     *
     * Debe llamarse dentro de una transacción y con el tanque ya bloqueado.
     *
     * @return list<int> ids de los despachos recalculados (incluye los de tanques destino)
     */
    public function reproducir(CombustibleTanque $t, string $desdeFechaHora, bool $permitirNegativo): array
    {
        $despachos = [];
        $cola = [[$t->id, $this->texto($desdeFechaHora)]];
        $visitados = [];

        while ($cola) {
            [$tanqueId, $desde] = array_shift($cola);
            $clave = $tanqueId . '|' . $desde;
            if (isset($visitados[$clave])) {
                continue;
            }
            $visitados[$clave] = true;

            $tanque = $tanqueId === $t->id ? $t : $this->bloquear($tanqueId);
            foreach ($this->reproducirTanque($tanque, $desde, $permitirNegativo, $cola) as $id) {
                $despachos[$id] = $id;
            }
        }

        $t->refresh();

        return array_values($despachos);
    }

    /**
     * @param  list<array{0: int, 1: string}>  $cola  destinos de traspasos por reproducir
     * @return list<int> ids de despachos recalculados en este tanque
     */
    private function reproducirTanque(CombustibleTanque $tanque, string $desde, bool $permitirNegativo, array &$cola): array
    {
        $previo = CombustibleMovimiento::where('tanque_id', $tanque->id)
            ->vigentes()
            ->where('fecha_hora', '<', $desde)
            ->orderByDesc('fecha_hora')
            ->orderByDesc('id')
            ->first();

        $existencia = $previo ? (float) $previo->existencia_despues : 0.0;
        $valor = $previo ? (float) $previo->valor_despues : 0.0;
        $promedio = $previo ? (float) $previo->costo_promedio_despues : 0.0;

        $despachos = [];
        $movimientos = CombustibleMovimiento::where('tanque_id', $tanque->id)
            ->vigentes()
            ->where('fecha_hora', '>=', $desde)
            ->ordenLibro()
            ->get();

        foreach ($movimientos as $mov) {
            // Valor guardado antes de esta reproducción.
            $existenciaPrevia = (float) $mov->existencia_despues;
            $litros = (float) $mov->litros;
            $esEntrada = in_array($mov->tipo, self::TIPOS_ENTRADA, true);

            if ($esEntrada) {
                $valor = round($valor + (float) $mov->importe, 4);
                $existencia = round($existencia + $litros, 3);
                if ($existencia > 0) {
                    $promedio = round($valor / $existencia, 4);
                }
            } else {
                $mov->costo_unitario = $promedio;
                $mov->importe = round($litros * $promedio, 2);
                $valor = round($valor - (float) $mov->importe, 4);
                $existencia = round($existencia - $litros, 3);

                if ($mov->tipo === CombustibleMovimiento::TIPO_TRASPASO_SALIDA && $mov->traspaso_par_id) {
                    $par = CombustibleMovimiento::vigentes()->find($mov->traspaso_par_id);
                    if ($par) {
                        $par->update(['costo_unitario' => $mov->costo_unitario, 'importe' => $mov->importe]);
                        $cola[] = [$par->tanque_id, $this->texto($par->fecha_hora)];
                    }
                }
            }

            if (abs($existencia) < self::TOLERANCIA_LITROS) {
                $existencia = 0.0;
                $valor = 0.0;
            }

            // Una salida manual solo se rechaza si queda en negativo y peor que como estaba guardada
            // (un movimiento recién insertado trae 0 provisional): un relleno parcial que mejora un
            // negativo ya existente no falla; un despacho nuevo o una cancelación que lo empeora, sí.
            if (
                ! $esEntrada && ! $permitirNegativo && $mov->origen === CombustibleMovimiento::ORIGEN_MANUAL
                && $existencia < 0 && $existencia < $existenciaPrevia - self::TOLERANCIA_LITROS
            ) {
                throw ValidationException::withMessages([
                    'litros' => sprintf(
                        'Existencia insuficiente en %s el %s: quedarían %s L.',
                        $tanque->nombre,
                        Carbon::parse($mov->fecha_hora)->format('d/m/Y H:i'),
                        number_format($existencia, 3, '.', ',')
                    ),
                ]);
            }

            $mov->existencia_despues = $existencia;
            $mov->valor_despues = $valor;
            $mov->costo_promedio_despues = $promedio;
            $mov->save();

            if ($mov->tipo === CombustibleMovimiento::TIPO_DESPACHO) {
                $despachos[] = $mov->id;
            }
        }

        $tanque->forceFill([
            'existencia_litros' => $existencia,
            'valor_total' => $valor,
            'costo_promedio' => $promedio,
        ])->save();

        return $despachos;
    }

    /**
     * Ejecuta la escritura; si la validación falla (la transacción ya se revirtió), deja los
     * tanques recibidos como están en la base y vuelve a lanzar el error.
     *
     * @param  list<CombustibleTanque>  $tanques
     */
    private function conRefrescoSiFalla(array $tanques, \Closure $escritura): mixed
    {
        try {
            return $escritura();
        } catch (ValidationException $e) {
            foreach ($tanques as $tanque) {
                $tanque->refresh();
            }
            throw $e;
        }
    }

    /** Relee el renglón del tanque con bloqueo de escritura y deja el modelo recibido al día. */
    private function bloquear(CombustibleTanque|int $tanque): CombustibleTanque
    {
        $id = $tanque instanceof CombustibleTanque ? $tanque->id : $tanque;
        $bloqueado = CombustibleTanque::whereKey($id)->lockForUpdate()->firstOrFail();

        if ($tanque instanceof CombustibleTanque) {
            $tanque->setRawAttributes($bloqueado->getAttributes(), true);

            return $tanque;
        }

        return $bloqueado;
    }

    private function validarLitros(array $d): void
    {
        if (empty($d['fecha_hora'])) {
            throw ValidationException::withMessages(['fecha_hora' => 'La fecha y hora son obligatorias.']);
        }
        if (! isset($d['litros']) || ! is_numeric($d['litros']) || (float) $d['litros'] <= 0) {
            throw ValidationException::withMessages(['litros' => 'Los litros deben ser mayores a cero.']);
        }
    }

    private function costoDeEntrada(float $litros, float $importe): float
    {
        return $litros > 0 ? round($importe / $litros, 4) : 0.0;
    }

    /** Fecha y hora en el mismo formato en que se guardan, para compararlas como texto. */
    private function texto(mixed $fechaHora): string
    {
        return Carbon::parse($fechaHora)->format('Y-m-d H:i:s');
    }
}
