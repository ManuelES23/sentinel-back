<?php

namespace App\Services\Combustible;

use App\Models\ActivityLog;
use App\Models\Combustible\CombustibleMovimiento;
use App\Models\Combustible\CombustibleTanque;
use App\Models\Combustible\CombustibleVinculoDispensador;
use App\Models\FixedAsset;
use App\Models\Lote;
use App\Support\Combustible\ClaveExterna;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Resuelve lo que dejó pendiente la sincronización del dispensador: al ligar un vehículo o un
 * lote, a mano en la bandeja, o al reintentar las temporadas. No calcula costos: lo que cambia
 * de tanque lo hace LibroTanque (convertirEnTraspaso) y lo que cambia de máquina o lote lo
 * deja listo para que CosteoCombustible decida la temporada y rehaga las líneas.
 *
 * Cada movimiento es su propia transacción: uno que falla no revierte a los demás y queda en
 * errores() con un mensaje limpio (nunca la consulta ni datos de conexión).
 */
class ResolutorDispensador
{
    private const MOTIVOS_DEL_DISPENSADOR = [
        CombustibleMovimiento::MOTIVO_VEHICULO_SIN_LIGAR,
        CombustibleMovimiento::MOTIVO_LOTE_SIN_LIGAR,
    ];

    private const MOTIVOS_DE_TEMPORADA = [TemporadaDeLote::SIN_TEMPORADA, TemporadaDeLote::TEMPORADAS_EMPATADAS];

    private const TANDA = 200;

    /** @var list<array{id: ?int, mensaje: string}> */
    private array $errores = [];

    public function __construct(
        private readonly LibroTanque $libro,
        private readonly CosteoCombustible $costeo,
    ) {
    }

    /**
     * Fallos de la última llamada a un método de resolución masiva.
     *
     * @return list<array{id: ?int, mensaje: string}>
     */
    public function errores(): array
    {
        return $this->errores;
    }

    /**
     * Aplica un vínculo de vehículo a sus cargas `vehiculo_sin_ligar`. Con tanque las convierte en
     * traspasos; con máquina las vuelve despachos de esa máquina (y su lote, si ya está ligado).
     * Un vínculo sin destino (todo nulo) no resuelve nada.
     *
     * @return int cuántas resolvió
     */
    public function resolverVehiculo(CombustibleVinculoDispensador $v, int $userId): int
    {
        $this->errores = [];
        if ($v->tipo !== CombustibleVinculoDispensador::TIPO_VEHICULO || ! $v->ligado()) {
            return 0;
        }

        $candidatos = CombustibleMovimiento::where('enterprise_id', $v->enterprise_id)
            ->where('tipo', CombustibleMovimiento::TIPO_DESPACHO)
            ->where('estado', CombustibleMovimiento::ESTADO_POR_REVISAR)
            ->where('motivo_revision', CombustibleMovimiento::MOTIVO_VEHICULO_SIN_LIGAR)
            ->where('vehiculo_clave', (string) $v->clave_externa)
            ->ordenLibro()
            ->get(['id', 'tanque_id']);

        $destino = null;
        $resueltos = 0;
        foreach ($candidatos as $candidato) {
            try {
                // Igual que la sincronización: el tanque manda, salvo que sea el propio del movimiento.
                if ($v->combustible_tanque_id !== null && (int) $v->combustible_tanque_id !== (int) $candidato->tanque_id) {
                    $destino ??= CombustibleTanque::find($v->combustible_tanque_id)
                        ?? throw ValidationException::withMessages(['tanque_destino_id' => 'El tanque ligado al vehículo ya no existe.']);
                    $resuelto = $this->convertir((int) $candidato->id, $destino, $userId);
                } elseif ($v->fixed_asset_id !== null) {
                    $resuelto = $this->aplicarMaquina((int) $candidato->id, (int) $v->fixed_asset_id, null, $userId, false) !== null;
                } else {
                    $resuelto = false;
                }
                $resueltos += $resuelto ? 1 : 0;
            } catch (Throwable $e) {
                $this->registrarError((int) $candidato->id, $e);
            }
        }

        return $resueltos;
    }

    /**
     * Aplica un vínculo de lote a las cargas `lote_sin_ligar` cuyo nombre de lote (normalizado) es su clave.
     *
     * @return int cuántas resolvió
     */
    public function resolverLote(CombustibleVinculoDispensador $v, int $userId): int
    {
        $this->errores = [];
        $destinoLote = $v->tipo === CombustibleVinculoDispensador::TIPO_LOTE ? $v->destinoDeLote() : null;
        if ($destinoLote === null) {
            return 0;
        }

        $resueltos = 0;
        CombustibleMovimiento::where('enterprise_id', $v->enterprise_id)
            ->where('tipo', CombustibleMovimiento::TIPO_DESPACHO)
            ->where('estado', CombustibleMovimiento::ESTADO_POR_REVISAR)
            ->where('motivo_revision', CombustibleMovimiento::MOTIVO_LOTE_SIN_LIGAR)
            ->whereNotNull('lote_externo')
            ->select(['id', 'lote_externo'])
            ->chunkById(self::TANDA, function ($tanda) use ($v, $destinoLote, $userId, &$resueltos) {
                foreach ($tanda as $candidato) {
                    // El nombre se normaliza en PHP (acentos, mayúsculas, espacios): no se puede filtrar en SQL.
                    if (ClaveExterna::lote($candidato->lote_externo) !== (string) $v->clave_externa) {
                        continue;
                    }
                    try {
                        $resueltos += $this->aplicarLote((int) $candidato->id, $destinoLote, $userId) ? 1 : 0;
                    } catch (Throwable $e) {
                        $this->registrarError((int) $candidato->id, $e);
                    }
                }
            });

        return $resueltos;
    }

    /**
     * Resuelve a mano un movimiento por revisar (sin clave, o un caso suelto de la bandeja).
     *
     * @param  array{fixed_asset_id?: int, lote_id?: ?int, es_todos?: ?bool, tanque_destino_id?: int}  $destino
     *
     * @throws ValidationException  si el movimiento ya no está por revisar o el destino no sirve
     */
    public function resolverUno(CombustibleMovimiento $m, array $destino, int $userId): CombustibleMovimiento
    {
        if (isset($destino['tanque_destino_id'])) {
            $tanque = CombustibleTanque::where('enterprise_id', $m->enterprise_id)->find((int) $destino['tanque_destino_id']);
            if (! $tanque) {
                throw ValidationException::withMessages(['tanque_destino_id' => 'El tanque de destino no existe.']);
            }
            $this->convertir($m->id, $tanque, $userId, true);

            return $m->refresh();
        }

        if (! isset($destino['fixed_asset_id'])) {
            throw ValidationException::withMessages(['destino' => 'Indica la máquina o el tanque al que se resuelve.']);
        }
        $fixedAssetId = (int) $destino['fixed_asset_id'];
        if (! FixedAsset::where('enterprise_id', $m->enterprise_id)->whereKey($fixedAssetId)->exists()) {
            throw ValidationException::withMessages(['fixed_asset_id' => 'La máquina no existe.']);
        }

        $lote = null;
        if (! empty($destino['es_todos'])) {
            $lote = ['lote_id' => null, 'es_todos' => true];
        } elseif (! empty($destino['lote_id'])) {
            if (! Lote::whereKey((int) $destino['lote_id'])->exists()) {
                throw ValidationException::withMessages(['lote_id' => 'El lote no existe.']);
            }
            $lote = ['lote_id' => (int) $destino['lote_id'], 'es_todos' => false];
        }

        $this->aplicarMaquina($m->id, $fixedAssetId, $lote, $userId, true);

        return $m->refresh();
    }

    /**
     * Vuelve a costear los despachos por revisar por falta de temporada (o temporadas empatadas):
     * si ya se dio de alta la temporada, el costeo los resuelve solo.
     *
     * @return array{revisados: int, resueltos: int}
     */
    public function reintentarTemporadas(int $enterpriseId): array
    {
        $this->errores = [];
        $revisados = 0;
        $resueltos = 0;

        CombustibleMovimiento::where('enterprise_id', $enterpriseId)
            ->where('tipo', CombustibleMovimiento::TIPO_DESPACHO)
            ->where('estado', CombustibleMovimiento::ESTADO_POR_REVISAR)
            ->whereIn('motivo_revision', self::MOTIVOS_DE_TEMPORADA)
            ->select(['id'])
            ->chunkById(self::TANDA, function ($tanda) use ($enterpriseId, &$revisados, &$resueltos) {
                $ids = $tanda->pluck('id')->map(fn ($id) => (int) $id)->all();
                $revisados += count($ids);

                try {
                    DB::transaction(function () use ($enterpriseId, $ids) {
                        CandadoTanques::empresa($enterpriseId);
                        $this->costeo->rehacer($ids);
                    });
                } catch (Throwable $e) {
                    $this->registrarError(null, $e);

                    return;
                }

                $resueltos += CombustibleMovimiento::whereIn('id', $ids)
                    ->where('estado', CombustibleMovimiento::ESTADO_VIGENTE)
                    ->count();
            });

        return ['revisados' => $revisados, 'resueltos' => $resueltos];
    }

    /**
     * Convierte el despacho en traspaso hacia `$destino`. En la resolución masiva un movimiento que
     * otro usuario ya resolvió se salta sin error (devuelve false); en la individual se rechaza.
     */
    private function convertir(int $movimientoId, CombustibleTanque $destino, int $userId, bool $estricto = false): bool
    {
        try {
            DB::transaction(function () use ($movimientoId, $destino, $userId) {
                $despacho = CombustibleMovimiento::findOrFail($movimientoId);
                $viejo = ['estado' => $despacho->estado, 'motivo_revision' => $despacho->motivo_revision];

                $this->libro->convertirEnTraspaso($despacho, $destino, $userId, true);

                $this->registrar($movimientoId, $viejo, ['tipo' => CombustibleMovimiento::TIPO_TRASPASO_SALIDA, 'tanque_destino_id' => $destino->id], $userId);
            });
        } catch (ValidationException $e) {
            if (! $estricto && isset($e->errors()['movimiento'])) {
                return false;
            }
            throw $e;
        }

        return true;
    }

    /**
     * Deja el despacho en la máquina. El lote sale del indicado o del vínculo del nombre que trae de
     * Triton; con nombre y sin vínculo queda por revisar (`lote_sin_ligar`). El costeo decide la temporada.
     *
     * @param  array{lote_id: ?int, es_todos: bool}|null  $lote
     */
    private function aplicarMaquina(int $movimientoId, int $fixedAssetId, ?array $lote, int $userId, bool $estricto): ?CombustibleMovimiento
    {
        return DB::transaction(function () use ($movimientoId, $fixedAssetId, $lote, $userId, $estricto) {
            $m = $this->bloquearPendiente($movimientoId, $estricto);
            if ($m === null) {
                return null;
            }

            $lote ??= $this->loteDeVinculo($m);
            $motivo = $lote === null && $m->lote_externo !== null ? CombustibleMovimiento::MOTIVO_LOTE_SIN_LIGAR : null;

            $nuevos = [
                'fixed_asset_id' => $fixedAssetId,
                'lote_id' => $lote['lote_id'] ?? null,
                'es_todos' => $lote['es_todos'] ?? false,
                'temporada_id' => null,
                'estado' => $motivo === null ? CombustibleMovimiento::ESTADO_VIGENTE : CombustibleMovimiento::ESTADO_POR_REVISAR,
                'motivo_revision' => $motivo,
            ];

            return $this->guardar($m, $nuevos, $userId);
        });
    }

    /**
     * Pone el lote a un despacho `lote_sin_ligar`.
     *
     * @param  array{lote_id: ?int, es_todos: bool}  $lote
     */
    private function aplicarLote(int $movimientoId, array $lote, int $userId): bool
    {
        return DB::transaction(function () use ($movimientoId, $lote, $userId) {
            $m = $this->bloquearPendiente($movimientoId, false, CombustibleMovimiento::MOTIVO_LOTE_SIN_LIGAR);
            if ($m === null) {
                return false;
            }

            $this->guardar($m, [
                'lote_id' => $lote['lote_id'],
                'es_todos' => $lote['es_todos'],
                'temporada_id' => null,
                'estado' => CombustibleMovimiento::ESTADO_VIGENTE,
                'motivo_revision' => null,
            ], $userId);

            return true;
        });
    }

    /**
     * Relee el despacho con bloqueo y exige que siga por revisar por un motivo del dispensador.
     * Si ya no lo está (otro usuario lo resolvió) devuelve null, o rechaza si es una resolución individual.
     */
    private function bloquearPendiente(int $id, bool $estricto, ?string $motivo = null): ?CombustibleMovimiento
    {
        // Orden global de candados: tanques de la empresa (por id) → movimientos → ajuste de máquina
        // → repartos. Aquí no se pasa por el libro, así que el candado de tanques se toma antes de
        // bloquear el movimiento (rehacer lo repite sin efecto).
        $empresaId = CombustibleMovimiento::whereKey($id)->value('enterprise_id');
        if ($empresaId !== null) {
            CandadoTanques::empresa((int) $empresaId);
        }

        $m = CombustibleMovimiento::whereKey($id)->lockForUpdate()->first();

        $sirve = $m !== null
            && $m->tipo === CombustibleMovimiento::TIPO_DESPACHO
            && $m->estado === CombustibleMovimiento::ESTADO_POR_REVISAR
            && in_array($m->motivo_revision, $motivo === null ? self::MOTIVOS_DEL_DISPENSADOR : [$motivo], true);

        if ($sirve) {
            return $m;
        }
        if ($estricto) {
            throw ValidationException::withMessages(['movimiento' => 'El movimiento ya no está pendiente de ligar.']);
        }

        return null;
    }

    /**
     * Update directo de las columnas (sin tocar existencia ni costo), costeo en la misma transacción
     * —que decide la temporada— y bitácora.
     *
     * @param  array<string, mixed>  $nuevos
     */
    private function guardar(CombustibleMovimiento $m, array $nuevos, int $userId): CombustibleMovimiento
    {
        $viejos = array_intersect_key($m->getAttributes(), $nuevos);

        CombustibleMovimiento::whereKey($m->id)->update($nuevos);
        $this->costeo->rehacer([$m->id]);

        $m->refresh();
        $this->registrar($m->id, $viejos, array_intersect_key($m->getAttributes(), $nuevos), $userId);

        return $m;
    }

    /** @return array{lote_id: ?int, es_todos: bool}|null */
    private function loteDeVinculo(CombustibleMovimiento $m): ?array
    {
        $clave = $m->lote_externo === null ? null : ClaveExterna::lote($m->lote_externo);
        if ($clave === null) {
            return null;
        }

        return CombustibleVinculoDispensador::where('enterprise_id', $m->enterprise_id)
            ->where('tipo', CombustibleVinculoDispensador::TIPO_LOTE)
            ->where('clave_externa', $clave)
            ->first()
            ?->destinoDeLote();
    }

    /**
     * @param  array<string, mixed>  $antes
     * @param  array<string, mixed>  $despues
     */
    private function registrar(int $movimientoId, array $antes, array $despues, int $userId): void
    {
        ActivityLog::log('resolver_dispensador', 'CombustibleMovimiento', $movimientoId, $antes, $despues + ['usuario_id' => $userId]);
    }

    /** Guarda el fallo con un mensaje que nunca lleva la consulta ni datos de conexión. */
    private function registrarError(?int $id, Throwable $e): void
    {
        if ($e instanceof ValidationException) {
            $mensaje = (string) (collect($e->errors())->flatten()->first() ?? 'El movimiento no se pudo resolver.');
        } else {
            $mensaje = $id === null
                ? 'No se pudo reintentar una tanda de movimientos.'
                : "No se pudo resolver el movimiento #{$id}.";
            Log::warning('Combustible: falló la resolución de un movimiento del dispensador.', ['movimiento_id' => $id, 'excepcion' => $e::class]);
        }

        $this->errores[] = ['id' => $id, 'mensaje' => mb_substr($mensaje, 0, 300)];
    }
}
