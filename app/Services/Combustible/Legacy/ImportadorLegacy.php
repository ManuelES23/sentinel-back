<?php

namespace App\Services\Combustible\Legacy;

use App\Models\Combustible\CombustibleMovimiento;
use App\Models\Combustible\CombustibleTanque;
use App\Models\Combustible\CombustibleVinculoDispensador;
use App\Models\FixedAsset;
use App\Models\Lote;
use App\Models\User;
use App\Services\Combustible\LibroTanque;
use App\Services\Combustible\ReporteTanques;
use App\Services\Combustible\ResolutorDispensador;
use App\Services\Combustible\TemporadaDeLote;
use App\Support\Combustible\ClaveExterna;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Exceptions\Combustible\LegacyNoDisponible;
use InvalidArgumentException;
use Throwable;

/**
 * Trae el historial de combustible de la versión vieja: lee todo (LectorLegacy), lo planifica
 * (PlanificadorLegacy), descarta lo que ya existe en la empresa y escribe el resto de una vez con
 * LibroTanque::registrarMasivo. Después reintenta los despachos sin temporada y arma el reporte.
 *
 * Idempotente: una fila planificada se descarta si su `legacy_id` o su `legacy_id_entrada` ya están en
 * la columna `legacy_id` de la empresa (la entrada de un traspaso guarda ahí su `legacy_id_entrada`), o si
 * su `id_externo` ya existe (la sincronización del dispensador ya trajo esa carga). Excepción: si de un
 * traspaso solo existe la entrada y su par es una salida real, la salida (capturada tarde) se importa sin
 * relleno propio; si su par es la salida automática de un relleno sin salida, no se importa (doble conteo).
 *
 * `--dry-run`: escribe dentro de una transacción, arma el mismo reporte y la revierte.
 */
class ImportadorLegacy
{
    public function __construct(
        private readonly LectorLegacy $lector,
        private readonly PlanificadorLegacy $planificador,
        private readonly LibroTanque $libro,
        private readonly ResolutorDispensador $resolutor,
    ) {
    }

    /**
     * @return array<string, mixed> el reporte del planificador más: nuevos, ya_importados, ya_sincronizados, traspasos_con_un_lado_importado
     *                              (rellenos tardíos del móvil no importados), salidas_tardias_importadas, salidas_tardias_de_relleno_sin_salida, por_tanque, despachos_sin_costo, existencias_negativas, por_revisar,
     *                              sin_temporada, meses_por_repartir y temporadas_reintentadas
     *
     * @throws InvalidArgumentException sin usuario válido o sin un único tanque con dispensador
     * @throws LegacyNoDisponible si no se pudo leer la base vieja (mensaje sin datos de conexión)
     * @throws \Illuminate\Validation\ValidationException si el libro rechaza las filas (no escribe nada)
     */
    public function importar(int $enterpriseId, int $userId, bool $dryRun): array
    {
        if ($userId <= 0 || ! User::whereKey($userId)->exists()) {
            throw new InvalidArgumentException('Falta un usuario válido para firmar lo importado.');
        }

        $contexto = $this->contexto($enterpriseId);
        $plan = $this->planificador->planificar($this->leer(), $contexto);
        [$nuevas, $yaImportados, $yaSincronizados, $unLado, $salidasTardias, $deRellenoSinSalida, $dobles] = $this->separarExistentes($plan['filas'], $enterpriseId);

        if ($dryRun) {
            DB::beginTransaction();
        }
        try {
            $creados = $this->libro->registrarMasivo($nuevas, $userId)['creados'];
            $reintentadas = $this->resolutor->reintentarTemporadas($enterpriseId);

            $reporte = $plan['reporte'] + [
                'nuevos' => $creados,
                'ya_importados' => $yaImportados,
                'ya_sincronizados' => $yaSincronizados,
                'traspasos_con_un_lado_importado' => $unLado,
                'salidas_tardias_importadas' => $salidasTardias,
                'salidas_tardias_de_relleno_sin_salida' => $deRellenoSinSalida,
                'cargas_dobles_ya_importadas' => $dobles,
                'por_tanque' => ReporteTanques::porTanque(array_values(array_unique($contexto['tanques']))),
                'despachos_sin_costo' => $this->despachosSinCosto($enterpriseId),
                'existencias_negativas' => $this->existenciasNegativas($enterpriseId),
                'por_revisar' => $this->porRevisar($enterpriseId),
                'sin_temporada' => $this->sinTemporada($enterpriseId),
                'meses_por_repartir' => $this->mesesPorRepartir($enterpriseId),
                'temporadas_reintentadas' => $reintentadas,
            ];
        } finally {
            if ($dryRun) {
                DB::rollBack();
            }
        }

        return $reporte;
    }

    /** @return list<array<string, mixed>> */
    private function leer(): array
    {
        try {
            return $this->lector->leer();
        } catch (Throwable $e) {
            // Solo la clase: el mensaje del driver puede traer servidor, base o usuario.
            Log::warning('Combustible: no se pudo leer el historial de la versión vieja.', ['excepcion' => $e::class]);

            throw new LegacyNoDisponible(
                'No se pudo leer el historial de la versión vieja. Revisa la conexión legacy_sqlsrv (variables LEGACY_DB_*) '
                . 'y que PHP tenga el controlador pdo_sqlsrv.'
            );
        }
    }

    /**
     * @return array{tanques: array<string, int>, tanque_con_dispensador_id: int, maquinas: array<string, int>, lotes: array<string, array{lote_id: ?int, es_todos: bool}>}
     */
    private function contexto(int $enterpriseId): array
    {
        $tanques = [];
        $conDispensador = [];
        foreach (CombustibleTanque::where('enterprise_id', $enterpriseId)->with('activo:id,code')->orderBy('id')->get() as $tanque) {
            $codigo = trim((string) $tanque->activo?->code);
            if ($codigo !== '') {
                $tanques[$codigo] ??= (int) $tanque->id;
            }
            if ($tanque->tiene_dispensador) {
                $conDispensador[] = (int) $tanque->id;
            }
        }
        if (count($conDispensador) !== 1) {
            throw new InvalidArgumentException($conDispensador === []
                ? 'No hay un tanque con dispensador en la empresa: márcalo antes de importar.'
                : 'Hay varios tanques con dispensador en la empresa: deja marcado solo uno antes de importar.');
        }

        $maquinas = [];
        foreach (FixedAsset::where('enterprise_id', $enterpriseId)->whereNotNull('code')->orderBy('id')->get(['id', 'code']) as $activo) {
            $codigo = trim((string) $activo->code);
            if ($codigo !== '') {
                $maquinas[$codigo] ??= (int) $activo->id;
            }
        }

        $lotes = [];
        $vinculos = CombustibleVinculoDispensador::where('enterprise_id', $enterpriseId)
            ->where('tipo', CombustibleVinculoDispensador::TIPO_LOTE)
            ->orderBy('id')
            ->get();
        foreach ($vinculos as $v) {
            $clave = ClaveExterna::lote($v->clave_externa);
            $destino = $v->destinoDeLote();
            if ($clave !== null && $destino !== null) {
                $lotes[$clave] ??= $destino;
            }
        }

        return [
            'tanques' => $tanques,
            'tanque_con_dispensador_id' => $conDispensador[0],
            'maquinas' => $maquinas,
            'lotes' => $lotes,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $filas
     * Un traspaso con los dos ids (`legacy_id` de la salida y `legacy_id_entrada` del relleno del móvil) del que
     * solo existe un lado:
     * - existe la entrada y falta la salida, y el par de esa entrada es una salida REAL (con legacy_id) → la salida se
     *   importa como traspaso sin relleno propio (`legacy_id_entrada` = null) y se cuenta en salidas tardías importadas;
     * - existe la entrada y falta la salida, y el par de esa entrada es la salida AUTOMÁTICA de un relleno sin salida
     *   (legacy_id NULL) → se descarta (importarla contaría los litros dos veces) y se cuenta aparte;
     * - existe la salida y falta la entrada → se descarta (el relleno tardío no se importa), cuenta en ya importadas
     *   y en traspasos con un lado importado.
     * Una carga capturada en partes trae más rellenos en `legacy_ids_entrada_extra`: no se guardan (la salida ya tiene su
     * entrada), pero cuentan para saber si alguno se importó antes con una salida automática. Si la salida real también
     * está importada, los litros ya están dos veces en el libro: se listan los rellenos para cancelar su traspaso.
     *
     * @return array{0: list<array<string, mixed>>, 1: int, 2: int, 3: int, 4: int, 5: int, 6: list<int>} nuevas, ya importadas, ya sincronizadas,
     *                                                                                       rellenos tardíos no importados, salidas tardías importadas
     *                                                                                       salidas tardías de relleno sin salida (descartadas)
     *                                                                                       y rellenos cuya carga ya está dos veces
     */
    private function separarExistentes(array $filas, int $enterpriseId): array
    {
        $legacy = array_flip(array_map('strval', CombustibleMovimiento::where('enterprise_id', $enterpriseId)
            ->whereNotNull('legacy_id')->pluck('legacy_id')->all()));
        $externos = array_flip(array_map('strval', CombustibleMovimiento::where('enterprise_id', $enterpriseId)
            ->whereNotNull('id_externo')->pluck('id_externo')->all()));
        // Entradas de traspaso importadas (con legacy_id) cuyo par es una salida automática (legacy_id NULL).
        $sinteticas = DB::table('combustible_movimientos as e')
            ->join('combustible_movimientos as s', 's.id', '=', 'e.traspaso_par_id')
            ->where('e.enterprise_id', $enterpriseId)
            ->where('e.tipo', CombustibleMovimiento::TIPO_TRASPASO_ENTRADA)
            ->whereNotNull('e.legacy_id')
            ->whereNull('s.legacy_id')
            ->pluck('e.estado', 'e.legacy_id')->all();

        $nuevas = [];
        $deRellenoSinSalida = 0;
        $yaImportados = 0;
        $yaSincronizados = 0;
        $unLado = 0;
        $salidasTardias = 0;
        $dobles = [];
        foreach ($filas as $fila) {
            $tardia = false;
            $salida = $fila['legacy_id'] ?? null;
            $entrada = $fila['legacy_id_entrada'] ?? null;
            $existeSalida = $salida !== null && isset($legacy[(string) $salida]);
            $existeEntrada = $entrada !== null && isset($legacy[(string) $entrada]);
            $entradas = $entrada === null ? [] : [$entrada, ...($fila['legacy_ids_entrada_extra'] ?? [])];
            $automaticas = array_values(array_filter($entradas, fn ($id) => isset($sinteticas[(string) $id])));
            unset($fila['legacy_ids_entrada_extra']);

            if ($salida !== null && ! $existeSalida && ($existeEntrada || $automaticas !== [])) {
                if ($automaticas !== []) {
                    // El relleno se importó con una salida AUTOMÁTICA del taller (relleno sin salida): esa salida ya
                    // movió los litros; importar la real los contaría dos veces. Se descarta y se avisa.
                    $deRellenoSinSalida++;

                    continue;
                }
                // Salida del taller capturada tarde en la vieja: el planificador le dio el relleno del móvil que ya
                // estaba importado con otra salida REAL. La salida es real: entra como traspaso sin relleno propio (la
                // entrada nueva lleva legacy_id null; el relleno sigue en el traspaso de la corrida anterior).
                $fila['legacy_id_entrada'] = null;
                $tardia = true;
            } elseif ($existeSalida || $existeEntrada) {
                $yaImportados++;
                if ($existeSalida) {
                    foreach ($automaticas as $id) {
                        if ($sinteticas[(string) $id] !== CombustibleMovimiento::ESTADO_CANCELADO) {
                            $dobles[] = (int) $id;
                        }
                    }
                }
                // Traspaso con dos ids del que solo existía la salida: el relleno tardío del móvil no se importa.
                if ($salida !== null && $entrada !== null && ! ($existeSalida && $existeEntrada)) {
                    $unLado++;
                }

                continue;
            }
            $externo = $fila['id_externo'] ?? null;
            if ($externo !== null && $externo !== '' && isset($externos[(string) $externo])) {
                $yaSincronizados++;

                continue;
            }
            $nuevas[] = $fila;
            $salidasTardias += $tardia ? 1 : 0;
        }

        return [$nuevas, $yaImportados, $yaSincronizados, $unLado, $salidasTardias, $deRellenoSinSalida, $dobles];
    }

    /** Despachos importados (no cancelados) que quedaron en $0, por tanque. @return list<array{tanque: string, despachos: int, litros: float}> */
    private function despachosSinCosto(int $enterpriseId): array
    {
        return $this->importados($enterpriseId)
            ->where('m.importe', 0)
            ->groupBy('m.tanque_id', 't.nombre')
            ->orderBy('m.tanque_id')
            ->get(['t.nombre', DB::raw('COUNT(*) as despachos'), DB::raw('SUM(m.litros) as litros')])
            ->map(fn ($r) => ['tanque' => $r->nombre, 'despachos' => (int) $r->despachos, 'litros' => round((float) $r->litros, 3)])
            ->all();
    }

    /** Tanques de la empresa con algún renglón (no cancelado) en negativo. @return list<array{tanque: string, primera_fecha: string, minimo: float}> */
    private function existenciasNegativas(int $enterpriseId): array
    {
        $reporte = [];
        foreach (CombustibleTanque::where('enterprise_id', $enterpriseId)->orderBy('id')->get(['id', 'nombre']) as $tanque) {
            $negativos = CombustibleMovimiento::where('tanque_id', $tanque->id)
                ->where('estado', '!=', CombustibleMovimiento::ESTADO_CANCELADO)
                ->where('existencia_despues', '<', 0);
            $primero = (clone $negativos)->ordenLibro()->first(['fecha_hora']);
            if (! $primero) {
                continue;
            }
            $reporte[] = [
                'tanque' => $tanque->nombre,
                'primera_fecha' => $primero->fecha_hora->format('Y-m-d H:i:s'),
                'minimo' => round((float) $negativos->min('existencia_despues'), 3),
            ];
        }

        return $reporte;
    }

    /** Despachos importados por revisar, por motivo. @return array<string, int> */
    private function porRevisar(int $enterpriseId): array
    {
        return $this->importados($enterpriseId)
            ->where('m.estado', CombustibleMovimiento::ESTADO_POR_REVISAR)
            ->groupBy('m.motivo_revision')
            ->orderBy('m.motivo_revision')
            ->get(['m.motivo_revision', DB::raw('COUNT(*) as total')])
            ->mapWithKeys(fn ($r) => [(string) $r->motivo_revision => (int) $r->total])
            ->all();
    }

    /**
     * Despachos importados sin temporada, por mes y lote: las temporadas que faltan dar de alta.
     *
     * @return list<array{mes: string, lote_id: int, lote: string, despachos: int}>
     */
    private function sinTemporada(int $enterpriseId): array
    {
        $grupos = [];
        $this->importados($enterpriseId)
            ->where('m.estado', CombustibleMovimiento::ESTADO_POR_REVISAR)
            ->where('m.motivo_revision', TemporadaDeLote::SIN_TEMPORADA)
            ->whereNotNull('m.lote_id')
            ->select(['m.id', 'm.lote_id', 'm.fecha_hora'])
            ->chunkById(5000, function ($tanda) use (&$grupos) {
                foreach ($tanda as $r) {
                    $mes = substr((string) $r->fecha_hora, 0, 7);
                    $grupos[$mes . '|' . $r->lote_id] ??= ['mes' => $mes, 'lote_id' => (int) $r->lote_id, 'despachos' => 0];
                    $grupos[$mes . '|' . $r->lote_id]['despachos']++;
                }
            }, 'm.id', 'id');

        $nombres = Lote::whereIn('id', array_unique(array_column($grupos, 'lote_id')))->pluck('nombre', 'id');
        $lista = array_map(fn ($g) => [
            'mes' => $g['mes'], 'lote_id' => $g['lote_id'], 'lote' => (string) ($nombres[$g['lote_id']] ?? "Lote #{$g['lote_id']}"),
            'despachos' => $g['despachos'],
        ], array_values($grupos));
        usort($lista, fn ($a, $b) => [$a['mes'], $a['lote'], $a['lote_id']] <=> [$b['mes'], $b['lote'], $b['lote_id']]);

        return $lista;
    }

    /**
     * Meses y tanques con despachos por repartir que todavía no están en un reparto (de toda la empresa,
     * no solo lo importado): lo que falta por «Repartir mes».
     *
     * @return list<array{tanque: string, mes: string, despachos: int, litros: float}>
     */
    private function mesesPorRepartir(int $enterpriseId): array
    {
        $grupos = [];
        CombustibleMovimiento::porRepartir()
            ->where('combustible_movimientos.enterprise_id', $enterpriseId)
            ->whereNull('combustible_movimientos.reparto_id')
            ->select(['combustible_movimientos.id', 'combustible_movimientos.tanque_id', 'combustible_movimientos.fecha_hora', 'combustible_movimientos.litros'])
            ->chunkById(5000, function ($tanda) use (&$grupos) {
                foreach ($tanda as $m) {
                    $mes = $m->fecha_hora->format('Y-m');
                    $llave = $m->tanque_id . '|' . $mes;
                    $grupos[$llave] ??= ['tanque_id' => (int) $m->tanque_id, 'mes' => $mes, 'despachos' => 0, 'litros' => 0.0];
                    $grupos[$llave]['despachos']++;
                    $grupos[$llave]['litros'] += (float) $m->litros;
                }
            }, 'combustible_movimientos.id', 'id');

        $nombres = CombustibleTanque::whereIn('id', array_unique(array_column($grupos, 'tanque_id')))->pluck('nombre', 'id');
        $lista = array_values($grupos);
        usort($lista, fn ($a, $b) => [$a['tanque_id'], $a['mes']] <=> [$b['tanque_id'], $b['mes']]);

        return array_map(fn ($g) => [
            'tanque' => (string) ($nombres[$g['tanque_id']] ?? ''), 'mes' => $g['mes'],
            'despachos' => $g['despachos'], 'litros' => round($g['litros'], 3),
        ], $lista);
    }

    /** Despachos importados del historial viejo (con `legacy_id`) y no cancelados, con su tanque. */
    private function importados(int $enterpriseId): \Illuminate\Database\Query\Builder
    {
        return DB::table('combustible_movimientos as m')
            ->join('combustible_tanques as t', 't.id', '=', 'm.tanque_id')
            ->where('m.enterprise_id', $enterpriseId)
            ->where('m.tipo', CombustibleMovimiento::TIPO_DESPACHO)
            ->whereNotNull('m.legacy_id')
            ->where('m.estado', '!=', CombustibleMovimiento::ESTADO_CANCELADO);
    }
}
