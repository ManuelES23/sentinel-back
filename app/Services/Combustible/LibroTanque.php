<?php

namespace App\Services\Combustible;

use App\Models\ActivityLog;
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

    /** Fecha anterior a cualquier movimiento: reproducir desde el primer renglón del tanque. */
    private const DESDE_EL_PRINCIPIO = '1000-01-01 00:00:00';

    /** Campos que se pueden cambiar a un movimiento vigente, por tipo (no el tanque ni el tipo). */
    private const CAMPOS_EDITABLES = [
        CombustibleMovimiento::TIPO_RELLENO => ['fecha_hora', 'litros', 'importe', 'factura_folio', 'proveedor', 'observaciones'],
        CombustibleMovimiento::TIPO_TRASPASO_SALIDA => ['fecha_hora', 'litros', 'observaciones'],
        CombustibleMovimiento::TIPO_TRASPASO_ENTRADA => ['fecha_hora', 'litros', 'observaciones'],
        CombustibleMovimiento::TIPO_DESPACHO => [
            'fecha_hora', 'litros', 'fixed_asset_id', 'lote_id', 'es_todos', 'operador_employee_id',
            'operador_nombre', 'actividad', 'km_horas', 'observaciones',
        ],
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

            $this->costear($this->reproducir($tanque, $this->texto($d['fecha_hora']), $permitirNegativo));
            $t->refresh();

            return $mov->refresh();
        }, 3));
    }

    /**
     * Mueve litros de un tanque a otro al costo promedio del origen.
     *
     * @param  array{fecha_hora: string, litros: float|int|string, observaciones?: ?string, origen?: string, id_externo?: ?string, legacy_id?: ?string}  $d
     * @return array{0: CombustibleMovimiento, 1: CombustibleMovimiento} salida (origen) y entrada (destino)
     */
    public function registrarTraspaso(CombustibleTanque $origen, CombustibleTanque $destino, array $d, ?int $userId, bool $permitirNegativo = false): array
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
            $this->costear($this->reproducir($tanqueOrigen, $this->texto($d['fecha_hora']), $permitirNegativo));
            $origen->refresh();
            $destino->refresh();

            return [$salida->refresh(), $entrada->refresh()];
        }, 3));
    }

    /**
     * @param  array{fecha_hora: string, litros: float|int|string, fixed_asset_id?: ?int, lote_id?: ?int, es_todos?: bool, operador_employee_id?: ?int, operador_nombre?: ?string, actividad?: ?string, km_horas?: float|int|string|null, observaciones?: ?string, origen?: string, id_externo?: ?string, vehiculo_externo?: ?string, vehiculo_clave?: ?string, lote_externo?: ?string, motivo_revision?: ?string, legacy_id?: ?string}  $d
     */
    public function registrarDespacho(CombustibleTanque $t, array $d, ?int $userId, bool $permitirNegativo = false): CombustibleMovimiento
    {
        $this->validarLitros($d);
        // Con motivo, el despacho nace por revisar: baja la existencia pero no se costea.
        $motivoRevision = ($d['motivo_revision'] ?? null) ?: null;

        return $this->conRefrescoSiFalla([$t], fn () => DB::transaction(function () use ($t, $d, $userId, $permitirNegativo, $motivoRevision) {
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
                'vehiculo_clave' => $d['vehiculo_clave'] ?? null,
                'lote_externo' => $d['lote_externo'] ?? null,
                'origen' => $d['origen'] ?? CombustibleMovimiento::ORIGEN_MANUAL,
                'id_externo' => $d['id_externo'] ?? null,
                'legacy_id' => $d['legacy_id'] ?? null,
                'estado' => $motivoRevision === null ? CombustibleMovimiento::ESTADO_VIGENTE : CombustibleMovimiento::ESTADO_POR_REVISAR,
                'motivo_revision' => $motivoRevision,
                'observaciones' => $d['observaciones'] ?? null,
                'created_by' => $userId,
            ]);

            $this->costear([...$this->reproducir($tanque, $this->texto($d['fecha_hora']), $permitirNegativo), $mov->id]);
            $t->refresh();

            return $mov->refresh();
        }, 3));
    }

    /**
     * Convierte un despacho del dispensador en traspaso hacia otro tanque: el MISMO renglón pasa a
     * `traspaso_salida` (conserva id, `id_externo` y `origen`, así la sincronización lo sigue
     * reconociendo) y se crea la entrada pareada en el destino. Reproduce el origen y, por la
     * cola de traspasos, el destino; el despacho deja de tener líneas de costeo.
     *
     * @param  bool  $soloPorRevisar  la resolución de pendientes lo pide: si entre tanto otro usuario ya lo
     *                                resolvió (ya no está por revisar) se rechaza en vez de convertirlo
     * @return array{0: CombustibleMovimiento, 1: CombustibleMovimiento} salida (origen) y entrada (destino)
     *
     * @throws ValidationException  `movimiento` si no es un despacho vigente o por revisar del dispensador;
     *                              `tanque_destino_id` si el destino no sirve
     */
    public function convertirEnTraspaso(CombustibleMovimiento $despacho, CombustibleTanque $destino, int $userId, bool $soloPorRevisar = false): array
    {
        $origen = $despacho->tanque ?? CombustibleTanque::findOrFail($despacho->tanque_id);

        return $this->conRefrescoSiFalla([$origen, $destino], fn () => DB::transaction(function () use ($despacho, $origen, $destino, $userId, $soloPorRevisar) {
            // Se bloquean en orden de id (como registrarTraspaso) y recién entonces se relee el despacho.
            $porId = [$origen->id => $origen, $destino->id => $destino];
            ksort($porId);
            foreach ($porId as $tanque) {
                $this->bloquear($tanque);
            }

            $mov = CombustibleMovimiento::whereKey($despacho->id)->lockForUpdate()->firstOrFail();
            if ($mov->estado === CombustibleMovimiento::ESTADO_CANCELADO) {
                throw ValidationException::withMessages(['movimiento' => 'El movimiento ya está cancelado.']);
            }
            if ($mov->origen !== CombustibleMovimiento::ORIGEN_DISPENSADOR) {
                throw ValidationException::withMessages(['movimiento' => 'Solo las cargas del dispensador se pueden convertir en traspaso.']);
            }
            if ($mov->tipo !== CombustibleMovimiento::TIPO_DESPACHO) {
                throw ValidationException::withMessages(['movimiento' => 'Solo un despacho se puede convertir en traspaso.']);
            }
            if ($soloPorRevisar && $mov->estado !== CombustibleMovimiento::ESTADO_POR_REVISAR) {
                throw ValidationException::withMessages(['movimiento' => 'El movimiento ya no está por revisar.']);
            }
            if ((int) $mov->tanque_id !== $origen->id) {
                throw ValidationException::withMessages(['movimiento' => 'El movimiento cambió de tanque; vuelve a intentarlo.']);
            }
            if ($destino->id === $origen->id) {
                throw ValidationException::withMessages(['tanque_destino_id' => 'El tanque de destino debe ser distinto al del despacho.']);
            }
            if ($destino->enterprise_id !== $origen->enterprise_id) {
                throw ValidationException::withMessages(['tanque_destino_id' => 'El traspaso debe ser entre tanques de la misma empresa.']);
            }
            if (! $destino->is_active) {
                throw ValidationException::withMessages(['tanque_destino_id' => 'El tanque de destino está inactivo.']);
            }

            $viejos = [
                'tipo' => $mov->tipo, 'estado' => $mov->estado, 'motivo_revision' => $mov->motivo_revision,
                'fixed_asset_id' => $mov->fixed_asset_id, 'lote_id' => $mov->lote_id, 'es_todos' => $mov->es_todos,
            ];

            // El mismo renglón pasa a salida de traspaso: ya no es de una máquina ni de un lote.
            $mov->forceFill([
                'tipo' => CombustibleMovimiento::TIPO_TRASPASO_SALIDA,
                'tanque_contraparte_id' => $destino->id,
                'fixed_asset_id' => null,
                'lote_id' => null,
                'es_todos' => false,
                'temporada_id' => null,
                'estado' => CombustibleMovimiento::ESTADO_VIGENTE,
                'motivo_revision' => null,
            ])->save();

            $entrada = CombustibleMovimiento::create([
                'enterprise_id' => $mov->enterprise_id,
                'tanque_id' => $destino->id,
                'tipo' => CombustibleMovimiento::TIPO_TRASPASO_ENTRADA,
                'fecha_hora' => $mov->fecha_hora,
                'litros' => $mov->litros,
                'existencia_despues' => 0,
                'valor_despues' => 0,
                'costo_promedio_despues' => 0,
                'tanque_contraparte_id' => $origen->id,
                'traspaso_par_id' => $mov->id,
                'origen' => $mov->origen,
                'estado' => CombustibleMovimiento::ESTADO_VIGENTE,
                'observaciones' => $mov->observaciones,
                'created_by' => $userId,
            ]);
            $mov->update(['traspaso_par_id' => $entrada->id]);

            // Un movimiento del dispensador nunca se rechaza por existencia; el costo de la salida lo
            // calcula la reproducción y pasa a la entrada. El id convertido se costea para borrar sus líneas.
            $despachos = $this->reproducir($origen, $this->texto($mov->fecha_hora), true);
            $this->costear([...$despachos, $mov->id]);

            ActivityLog::log(
                'convertir_traspaso',
                'CombustibleMovimiento',
                $mov->id,
                $viejos,
                ['tipo' => CombustibleMovimiento::TIPO_TRASPASO_SALIDA, 'tanque_destino_id' => $destino->id,
                    'traspaso_par_id' => $entrada->id, 'usuario_id' => $userId],
            );

            $origen->refresh();
            $destino->refresh();
            $despacho->refresh();

            return [$mov->refresh(), $entrada->refresh()];
        }, 3));
    }

    /**
     * Cancela un movimiento (y los dos lados si es un traspaso) y vuelve a reproducir
     * la cadena de los tanques afectados desde su fecha. Si algún despacho o traspaso
     * manual posterior quedara peor en negativo se lanza el 422 y no cambia nada.
     *
     * @return list<int> ids de los despachos tocados (incluido el cancelado, si lo es)
     */
    public function cancelar(CombustibleMovimiento $m, string $motivo, int $userId): array
    {
        $motivo = $this->exigirMotivo($motivo);
        $tanques = $this->tanquesDe($m);

        $tocados = $this->conRefrescoSiFalla(array_values($tanques), fn () => DB::transaction(function () use ($m, $motivo, $userId, $tanques) {
            $this->bloquearEnOrden($tanques);
            [$mov, $par] = $this->recargarVigentes($m);

            $estadoAntes = $mov->estado;
            $datosCancelacion = [
                'estado' => CombustibleMovimiento::ESTADO_CANCELADO,
                'cancelado_motivo' => $motivo,
                'cancelado_por' => $userId,
                'cancelado_at' => now(),
            ];
            foreach (array_filter([$mov, $par]) as $lado) {
                $lado->forceFill($datosCancelacion)->save();
            }

            $desde = $this->texto($par ? min($mov->fecha_hora, $par->fecha_hora) : $mov->fecha_hora);
            $tocados = $this->reproducirLados($this->ladosEnOrden($mov, $par), $tanques, $desde);
            if ($mov->tipo === CombustibleMovimiento::TIPO_DESPACHO) {
                $tocados[] = $mov->id;
            }

            $this->costear($tocados);

            ActivityLog::log(
                'cancel',
                'CombustibleMovimiento',
                $mov->id,
                ['estado' => $estadoAntes],
                ['estado' => CombustibleMovimiento::ESTADO_CANCELADO, 'motivo' => $motivo, 'usuario_id' => $userId]
                    + ($par ? ['traspaso_par_id' => $par->id] : []),
            );

            return array_values(array_unique($tocados));
        }, 3));

        $m->refresh();

        return $tocados;
    }

    /**
     * Edita un movimiento vigente y reproduce desde la fecha menor entre la vieja y la nueva.
     * En un traspaso, `fecha_hora` y `litros` cambian en los dos lados. El movimiento editado
     * se valida sin tomar en cuenta su existencia guardada (si es una salida manual y termina
     * en negativo: 422); los demás se comparan contra la suya.
     *
     * @param  array<string, mixed>  $cambios
     * @return list<int> ids de los despachos tocados (incluido el editado, si lo es)
     */
    public function editar(CombustibleMovimiento $m, array $cambios, string $motivo, int $userId): array
    {
        $motivo = $this->exigirMotivo($motivo);
        $cambios = $this->validarCambios($m, $cambios);
        $tanques = $this->tanquesDe($m);

        $tocados = $this->conRefrescoSiFalla(array_values($tanques), fn () => DB::transaction(function () use ($m, $cambios, $motivo, $userId, $tanques) {
            $this->bloquearEnOrden($tanques);
            [$mov, $par] = $this->recargarVigentes($m);

            // Lo que se reenvía igual que como está guardado no es un cambio: ni reproduce ni queda en la bitácora.
            $cambios = array_filter($cambios, fn ($valor, $campo) => ! $this->igualAlGuardado($mov, $campo, $valor), ARRAY_FILTER_USE_BOTH);
            if ($cambios === []) {
                return [];
            }

            $viejos = [];
            foreach (array_keys($cambios) as $campo) {
                $viejos[$campo] = $mov->getRawOriginal($campo);
            }

            $fechaVieja = $par ? min($mov->fecha_hora, $par->fecha_hora) : $mov->fecha_hora;
            $mov->fill($cambios);
            if ($mov->tipo === CombustibleMovimiento::TIPO_RELLENO && (isset($cambios['litros']) || isset($cambios['importe']))) {
                $mov->importe = round((float) $mov->importe, 2);
                $mov->costo_unitario = $this->costoDeEntrada((float) $mov->litros, (float) $mov->importe);
            }

            // Cambia la existencia o el costo: hay que reproducir. Cambiar fecha o litros además
            // quita el valor guardado del movimiento para validarlo sin tolerancia.
            $cambiaLibro = array_intersect_key($cambios, array_flip(['fecha_hora', 'litros', 'importe'])) !== [];
            $cambiaExistencia = array_intersect_key($cambios, array_flip(['fecha_hora', 'litros'])) !== [];

            if ($par) {
                $par->fill(array_intersect_key($cambios, array_flip(['fecha_hora', 'litros'])));
            }
            foreach (array_filter([$mov, $par]) as $lado) {
                if ($cambiaExistencia) {
                    $lado->existencia_despues = 0;
                }
                $lado->save();
            }

            $tocados = [];
            if ($cambiaLibro) {
                $fechaNueva = $par ? min($mov->fecha_hora, $par->fecha_hora) : $mov->fecha_hora;
                $desde = $this->texto(min($fechaVieja, $fechaNueva));
                $tocados = $this->reproducirLados($this->ladosEnOrden($mov, $par), $tanques, $desde);
            }
            if ($mov->tipo === CombustibleMovimiento::TIPO_DESPACHO) {
                $tocados[] = $mov->id;
            }

            $this->costear($tocados);

            ActivityLog::log(
                'update',
                'CombustibleMovimiento',
                $mov->id,
                $viejos,
                $cambios + ['motivo' => $motivo, 'usuario_id' => $userId],
            );

            return array_values(array_unique($tocados));
        }, 3));

        $m->refresh();

        return $tocados;
    }

    /**
     * Revisa cada tanque contra lo que daría reproducir su libro desde el principio y
     * lista las diferencias (existencia, valor, promedio y el cálculo de cada movimiento).
     * Con `$corregir` deja guardado el resultado de la reproducción; sin él lo deshace.
     * Usa reproducir() para todo el cálculo: aquí solo se compara antes contra después.
     *
     * @return list<string> una línea por diferencia, con el nombre del tanque
     */
    public function verificar(bool $corregir): array
    {
        DB::beginTransaction();
        $cerrada = false;
        try {
            $tanques = CombustibleTanque::orderBy('id')->get();
            $bloqueados = $tanques->map(fn (CombustibleTanque $t) => $this->bloquear($t));
            $antes = $this->fotoLibro();

            $despachos = [];
            foreach ($bloqueados as $tanque) {
                array_push($despachos, ...$this->reproducir($tanque, self::DESDE_EL_PRINCIPIO, true));
            }

            $diferencias = $this->compararFotos($antes, $this->fotoLibro());

            if ($corregir) {
                $this->costear($despachos);
            }

            $cerrada = true;
            $corregir ? DB::commit() : DB::rollBack();

            return $diferencias;
        } catch (\Throwable $e) {
            if (! $cerrada) {
                DB::rollBack();
            }
            throw $e;
        }
    }

    /** @return array{tanques: \Illuminate\Support\Collection, movimientos: \Illuminate\Support\Collection} */
    private function fotoLibro(): array
    {
        return [
            'tanques' => DB::table('combustible_tanques')
                ->select('id', 'nombre', 'existencia_litros', 'valor_total', 'costo_promedio')
                ->get()->keyBy('id'),
            'movimientos' => DB::table('combustible_movimientos')
                ->where('estado', '!=', CombustibleMovimiento::ESTADO_CANCELADO)
                ->select('id', 'tanque_id', 'tipo', 'fecha_hora', 'costo_unitario', 'importe', 'existencia_despues', 'valor_despues', 'costo_promedio_despues')
                ->orderBy('id')
                ->get()->keyBy('id'),
        ];
    }

    /** @return list<string> */
    private function compararFotos(array $antes, array $despues): array
    {
        $diferencias = [];
        $nombre = fn (int $id) => $despues['tanques']->get($id)->nombre ?? "#{$id}";

        // [columna, etiqueta, decimales mostrados, tolerancia]
        $camposTanque = [
            ['existencia_litros', 'existencia', 3, 0.0005],
            ['valor_total', 'valor', 4, 0.00005],
            ['costo_promedio', 'costo promedio', 4, 0.00005],
        ];
        foreach ($despues['tanques'] as $id => $tanque) {
            $previo = $antes['tanques']->get($id);
            foreach ($camposTanque as [$campo, $etiqueta, $dec, $tol]) {
                if (abs((float) $previo->$campo - (float) $tanque->$campo) > $tol) {
                    $diferencias[] = sprintf('%s: %s guardado %s, correcto %s.', $tanque->nombre, $etiqueta,
                        number_format((float) $previo->$campo, $dec, '.', ''), number_format((float) $tanque->$campo, $dec, '.', ''));
                }
            }
        }

        $camposMov = [
            ['costo_unitario', 'costo unitario', 4, 0.00005],
            ['importe', 'importe', 2, 0.005],
            ['existencia_despues', 'existencia después', 3, 0.0005],
            ['valor_despues', 'valor después', 4, 0.00005],
            ['costo_promedio_despues', 'promedio después', 4, 0.00005],
        ];
        foreach ($despues['movimientos'] as $id => $mov) {
            $previo = $antes['movimientos']->get($id);
            if (! $previo) {
                continue;
            }
            foreach ($camposMov as [$campo, $etiqueta, $dec, $tol]) {
                if (abs((float) $previo->$campo - (float) $mov->$campo) > $tol) {
                    $diferencias[] = sprintf('%s: %s #%d del %s: %s guardado %s, correcto %s.', $nombre($mov->tanque_id), $mov->tipo, $id,
                        Carbon::parse($mov->fecha_hora)->format('d/m/Y H:i'), $etiqueta,
                        number_format((float) $previo->$campo, $dec, '.', ''), number_format((float) $mov->$campo, $dec, '.', ''));
                }
            }
        }

        return $diferencias;
    }

    /**
     * Reproduce cada tanque de los lados recibidos (la salida de un traspaso primero).
     *
     * @param  list<CombustibleMovimiento>  $lados
     * @param  array<int, CombustibleTanque>  $tanques  por id
     * @return list<int>
     */
    private function reproducirLados(array $lados, array $tanques, string $desde): array
    {
        $despachos = [];
        foreach ($lados as $lado) {
            foreach ($this->reproducir($tanques[$lado->tanque_id], $desde, false) as $id) {
                $despachos[] = $id;
            }
        }

        return $despachos;
    }

    /** @return list<CombustibleMovimiento> la salida del traspaso antes que su entrada */
    private function ladosEnOrden(CombustibleMovimiento $mov, ?CombustibleMovimiento $par): array
    {
        if (! $par) {
            return [$mov];
        }

        return $mov->tipo === CombustibleMovimiento::TIPO_TRASPASO_SALIDA ? [$mov, $par] : [$par, $mov];
    }

    /**
     * Tanques que toca un movimiento (los dos si es un traspaso), por id. Usa los modelos ya
     * cargados en el movimiento para que, si falla, queden como en la base.
     *
     * @return array<int, CombustibleTanque>
     */
    private function tanquesDe(CombustibleMovimiento $m): array
    {
        $tanques = [$m->tanque_id => $m->tanque ?? CombustibleTanque::findOrFail($m->tanque_id)];
        if ($m->traspaso_par_id) {
            $par = $m->par ?? CombustibleMovimiento::findOrFail($m->traspaso_par_id);
            $tanques[$par->tanque_id] = $par->tanque ?? CombustibleTanque::findOrFail($par->tanque_id);
        }
        ksort($tanques);

        return $tanques;
    }

    /** @param array<int, CombustibleTanque> $tanques por id, ya en orden */
    private function bloquearEnOrden(array $tanques): void
    {
        foreach ($tanques as $tanque) {
            $this->bloquear($tanque);
        }
    }

    /**
     * Relee el movimiento (y su par) ya con los tanques bloqueados y exige que sigan vigentes.
     *
     * @return array{0: CombustibleMovimiento, 1: ?CombustibleMovimiento}
     */
    private function recargarVigentes(CombustibleMovimiento $m): array
    {
        $mov = CombustibleMovimiento::findOrFail($m->id);
        $par = $mov->traspaso_par_id ? CombustibleMovimiento::findOrFail($mov->traspaso_par_id) : null;

        if ($mov->estado === CombustibleMovimiento::ESTADO_CANCELADO || $par?->estado === CombustibleMovimiento::ESTADO_CANCELADO) {
            throw ValidationException::withMessages(['movimiento' => 'El movimiento ya está cancelado.']);
        }

        return [$mov, $par];
    }

    /** Si `$valor` es el que el movimiento ya tiene guardado en ese campo (comparado ya casteado). */
    private function igualAlGuardado(CombustibleMovimiento $mov, string $campo, mixed $valor): bool
    {
        $actual = $mov->getAttribute($campo);

        return match ($campo) {
            'fecha_hora' => $this->texto($valor) === $this->texto($actual),
            'litros' => round((float) $valor, 3) === round((float) $actual, 3),
            'importe', 'km_horas' => ($valor === null || $valor === '') === ($actual === null)
                && ($actual === null || round((float) $valor, 2) === round((float) $actual, 2)),
            'es_todos' => (bool) $valor === (bool) $actual,
            default => (string) ($valor ?? '') === (string) ($actual ?? ''),
        };
    }

    private function exigirMotivo(string $motivo): string
    {
        $motivo = trim($motivo);
        if ($motivo === '') {
            throw ValidationException::withMessages(['motivo' => 'El motivo es obligatorio.']);
        }

        return $motivo;
    }

    /**
     * @param  array<string, mixed>  $cambios
     * @return array<string, mixed>
     */
    private function validarCambios(CombustibleMovimiento $m, array $cambios): array
    {
        if ($cambios === []) {
            throw ValidationException::withMessages(['cambios' => 'No hay cambios que guardar.']);
        }

        $permitidos = self::CAMPOS_EDITABLES[$m->tipo] ?? [];
        $errores = [];
        foreach (array_keys($cambios) as $campo) {
            if (! in_array($campo, $permitidos, true)) {
                $errores[$campo] = "El campo {$campo} no se puede editar en un movimiento de tipo {$m->tipo}.";
            }
        }
        if (array_key_exists('fecha_hora', $cambios)) {
            try {
                if (empty($cambios['fecha_hora'])) {
                    throw new \InvalidArgumentException;
                }
                Carbon::parse($cambios['fecha_hora']);
            } catch (\Throwable) {
                $errores['fecha_hora'] = 'La fecha y hora no son válidas.';
            }
        }
        if (array_key_exists('litros', $cambios) && (! is_numeric($cambios['litros']) || (float) $cambios['litros'] <= 0)) {
            $errores['litros'] = 'Los litros deben ser mayores a cero.';
        }
        if (array_key_exists('importe', $cambios) && (! is_numeric($cambios['importe']) || (float) $cambios['importe'] < 0)) {
            $errores['importe'] = 'El importe del relleno no puede ser negativo.';
        }
        if ($errores) {
            throw ValidationException::withMessages($errores);
        }

        return $cambios;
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
            ->lockForUpdate()
            ->first();

        $existencia = $previo ? (float) $previo->existencia_despues : 0.0;
        $valor = $previo ? (float) $previo->valor_despues : 0.0;
        $promedio = $previo ? (float) $previo->costo_promedio_despues : 0.0;

        $despachos = [];
        $movimientos = CombustibleMovimiento::where('tanque_id', $tanque->id)
            ->vigentes()
            ->where('fecha_hora', '>=', $desde)
            ->ordenLibro()
            ->lockForUpdate()
            ->get();

        foreach ($movimientos as $mov) {
            // Valor guardado antes de esta reproducción.
            $existenciaPrevia = (float) $mov->existencia_despues;
            $litros = (float) $mov->litros;
            $esEntrada = in_array($mov->tipo, self::TIPOS_ENTRADA, true);

            if ($esEntrada) {
                $valor = round($valor + (float) $mov->importe, 4);
                $existencia = round($existencia + $litros, 3);
                // Con residuo NEGATIVO el cociente saldría < 0: el promedio se queda en el último conocido
                // (nunca hay importes negativos) y el residuo lo cubren las entradas siguientes. Con valor 0
                // (carga sin precio) el promedio sí pasa a 0.
                if ($existencia > 0 && $valor >= 0) {
                    $promedio = round($valor / $existencia, 4);
                }
            } else {
                $existenciaAntes = $existencia;
                $valorAntes = $valor;
                $existencia = round($existencia - $litros, 3);

                $mov->costo_unitario = $promedio;
                // La última salida se lleva el resto: si vacía el tanque, el importe es todo el valor
                // que quedaba (no litros × promedio), para que no se pierdan ni sobren centavos.
                $vaciaElTanque = $existenciaAntes > self::TOLERANCIA_LITROS
                    && abs($existencia) < self::TOLERANCIA_LITROS
                    && $valorAntes > 0;
                $mov->importe = $vaciaElTanque ? round($valorAntes, 2) : round($litros * $promedio, 2);
                $valor = round($valor - (float) $mov->importe, 4);

                if ($mov->tipo === CombustibleMovimiento::TIPO_TRASPASO_SALIDA && $mov->traspaso_par_id) {
                    $par = CombustibleMovimiento::vigentes()->lockForUpdate()->find($mov->traspaso_par_id);
                    if ($par) {
                        $par->update(['costo_unitario' => $mov->costo_unitario, 'importe' => $mov->importe]);
                        $cola[] = [$par->tanque_id, $this->texto($par->fecha_hora)];
                    }
                }
            }

            // La existencia se redondea a 0 dentro de la tolerancia, pero el valor nunca se descarta:
            // el residuo (positivo o negativo) se arrastra y lo absorbe la siguiente entrada.
            if (abs($existencia) < self::TOLERANCIA_LITROS) {
                $existencia = 0.0;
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

        // Se escribe con un update directo: un modelo del tanque cargado antes de otra pasada
        // de la reproducción tiene valores originales obsoletos, y con save() los campos que
        // «no cambian» respecto a ese original no se guardarían y quedaría el valor de la pasada previa.
        $nuevos = ['existencia_litros' => $existencia, 'valor_total' => $valor, 'costo_promedio' => $promedio];
        CombustibleTanque::whereKey($tanque->id)->update($nuevos);
        $tanque->forceFill($nuevos)->syncOriginal();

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

    /** Rehace las líneas de costeo de los despachos tocados, en la transacción de la escritura. */
    private function costear(array $despachoIds): void
    {
        app(CosteoCombustible::class)->rehacer($despachoIds);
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
