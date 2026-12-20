<?php

namespace App\Services\Combustible;

use App\Models\Combustible\CombustibleMovimiento;
use App\Models\Combustible\CombustibleReparto;
use App\Models\Combustible\CombustibleRepartoLote;
use App\Models\Combustible\CombustibleTanque;
use App\Models\CosteoAgricola;
use App\Models\Lote;
use App\Support\Combustible\RepartoAlCentavo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Reparto mensual del combustible sin lote (camiones, «Todos los lotes») de un tanque entre los
 * pares lote + temporada que recibieron diésel directo ese mes en la misma locación, en proporción
 * a su superficie. «Repartir» congela qué pares reciben y con qué superficie; `aplicar` recalcula
 * los importes con lo por repartir actual y deja al día las líneas `combustible_reparto` del costeo.
 *
 * Un movimiento es del mes si su `fecha_hora` (guardada en la zona de la app) cae en
 * [día 1 00:00:00, día 1 del mes siguiente).
 */
class RepartoCombustible
{
    public const SIN_SUPERFICIE = 'sin_superficie';

    /**
     * Lo que daría repartir hoy el tanque en ese mes. Solo lee.
     *
     * @return array{litros: float, importe: float, despachos: int, lotes: list<array{lote_id: int, temporada_id: int, superficie: float, fuente_superficie: string, litros: float, importe: float}>, excluidos: list<array{lote_id: int, temporada_id: int, motivo: string}>}
     *
     * @throws ValidationException `mes` si no es un mes válido
     */
    public function propuesta(CombustibleTanque $t, string $mes): array
    {
        $this->validarFormato($mes);

        return $this->calcular($t, $mes, false);
    }

    /**
     * Crea o reemplaza el reparto del tanque y mes con los pares de la propuesta y aplica sus importes.
     *
     * @throws ValidationException `mes` (422) si no se puede repartir; en ese caso no escribe nada
     */
    public function repartir(CombustibleTanque $t, string $mes, int $userId): CombustibleReparto
    {
        $this->validarFormato($mes);
        if ($mes >= Carbon::now(config('app.timezone'))->format('Y-m')) {
            throw ValidationException::withMessages(['mes' => 'Solo se reparten meses terminados.']);
        }

        return DB::transaction(function () use ($t, $mes, $userId) {
            $tanque = CandadoTanques::empresa($t->enterprise_id)->get($t->id) ?? $t;
            $propuesta = $this->calcular($tanque, $mes, true);

            if ($propuesta['despachos'] === 0) {
                throw ValidationException::withMessages([
                    'mes' => "No hay combustible por repartir de {$tanque->nombre} en {$mes}.",
                ]);
            }
            if ($propuesta['lotes'] === []) {
                $locacion = trim((string) $tanque->locacion) !== '' ? trim($tanque->locacion) : $tanque->nombre;
                throw ValidationException::withMessages([
                    'mes' => "Ningún lote con superficie recibió diésel directo en {$locacion} ese mes; no hay a quién repartir.",
                ]);
            }

            $reparto = CombustibleReparto::updateOrCreate(
                ['enterprise_id' => $tanque->enterprise_id, 'tanque_id' => $tanque->id, 'mes' => $mes . '-01'],
                ['repartido_por' => $userId, 'repartido_at' => Carbon::now()],
            );

            $reparto->lotes()->delete();
            foreach ($propuesta['lotes'] as $l) {
                $reparto->lotes()->create([
                    'lote_id' => $l['lote_id'],
                    'temporada_id' => $l['temporada_id'],
                    'superficie' => $l['superficie'],
                    'fuente_superficie' => $l['fuente_superficie'],
                ]);
            }

            $this->aplicar($reparto);

            return $reparto->fresh();
        });
    }

    /**
     * Recalcula los importes del reparto con lo por repartir ACTUAL de su tanque y mes, según las
     * superficies guardadas, y deja sus líneas de costeo al día sin recrear las que no cambian
     * (LineasCosteo). Debe llamarse dentro de una transacción
     * con los tanques de la empresa ya bloqueados (CandadoTanques::empresa).
     */
    public function aplicar(CombustibleReparto $r): void
    {
        $tanque = CombustibleTanque::findOrFail($r->tanque_id);
        $despachos = $this->porRepartir($tanque, $r->mesTexto(), true);

        $reparto = CombustibleReparto::whereKey($r->id)->lockForUpdate()->firstOrFail();
        // Quien repartió firma las líneas; si ya no existe (usuario borrado), quien hace la escritura
        // que re-aplica el reparto; sin sesión (corridas programadas), el usuario de corridas (si existe).
        $responsable = $reparto->repartido_por
            ?? auth()->id()
            ?? SincronizadorDispensador::usuarioConfigurado();
        if ($responsable === null) {
            throw ValidationException::withMessages(['mes' => 'No se puede aplicar el reparto: falta un usuario responsable.']);
        }
        $lotes = CombustibleRepartoLote::where('reparto_id', $reparto->id)
            ->orderBy('lote_id')->orderBy('temporada_id')
            ->lockForUpdate()
            ->get();

        $ids = $despachos->pluck('id')->all();
        $milesimas = $despachos->sum(fn ($d) => $this->milesimas($d->litros));
        $centavos = $despachos->sum(fn ($d) => $this->centavos($d->importe));

        $pesos = [];
        foreach ($lotes as $l) {
            $pesos[$this->llave($l->lote_id, $l->temporada_id)] = (float) $l->superficie;
        }
        $litrosPorLote = RepartoAlCentavo::repartir($milesimas, $pesos);
        $importePorLote = RepartoAlCentavo::repartir($centavos, $pesos);

        CombustibleReparto::whereKey($reparto->id)->update([
            'litros' => $milesimas / 1000,
            'importe' => $centavos / 100,
            'despachos' => count($ids),
        ]);

        CombustibleMovimiento::where('reparto_id', $reparto->id)
            ->when($ids !== [], fn ($q) => $q->whereNotIn('id', $ids))
            ->update(['reparto_id' => null]);
        if ($ids !== []) {
            CombustibleMovimiento::whereIn('id', $ids)->update(['reparto_id' => $reparto->id]);
        }

        $existentes = CosteoAgricola::where('tipo_fuente', CosteoAgricola::TIPO_FUENTE_COMBUSTIBLE_REPARTO)
            ->where('fuente_id', $reparto->id)
            ->orderBy('id')
            ->get();
        $deseadas = [];

        $mes = $reparto->mesTexto();
        $nombreTanque = $tanque->nombre;
        $fecha = Carbon::createFromFormat('Y-m-d', $mes . '-01')->endOfMonth()->toDateString();
        $descripcion = Str::limit("Combustible repartido {$mes} — {$nombreTanque} (" . count($ids) . ' despachos)', 300, '');

        foreach ($lotes as $l) {
            $llave = $this->llave($l->lote_id, $l->temporada_id);
            $litros = $litrosPorLote[$llave] / 1000;
            $importe = $importePorLote[$llave] / 100;

            CombustibleRepartoLote::whereKey($l->id)->update(['litros' => $litros, 'importe' => $importe]);

            // Un lote con litros pero importe 0 (tanque a costo 0, o su parte redondea a 0 centavos)
            // sí lleva línea: si no, sus litros desaparecerían del reporte. Solo se salta si no recibe nada.
            if ($importePorLote[$llave] === 0 && $litrosPorLote[$llave] === 0) {
                continue;
            }

            $deseadas[] = [
                'temporada_id' => $l->temporada_id,
                'lote_id' => $l->lote_id,
                'etapa_id' => null,
                'tipo_fuente' => CosteoAgricola::TIPO_FUENTE_COMBUSTIBLE_REPARTO,
                'fuente_id' => $reparto->id,
                'product_id' => null,
                'descripcion' => $descripcion,
                'categoria' => 'combustible',
                'cantidad' => $litros,
                'unit_id' => null,
                'costo_unitario' => $litros > 0 ? round($importe / $litros, 4) : 0,
                'costo_total' => $importe,
                'fecha' => $fecha,
                'user_id' => $responsable,
            ];
        }

        // Una línea por lote: la que ya está igual no se toca; solo se reemplaza la del lote que cambió.
        LineasCosteo::sincronizar($existentes, $deseadas);
    }

    /** `true` si los pares (lote, temporada, superficie) de la propuesta de hoy no son los guardados. */
    public function desactualizado(CombustibleReparto $r): bool
    {
        $tanque = CombustibleTanque::findOrFail($r->tanque_id);
        $propuesta = $this->calcular($tanque, $r->mesTexto(), false);

        $actual = array_map(
            fn ($l) => $this->firma($l['lote_id'], $l['temporada_id'], $l['superficie']),
            $propuesta['lotes']
        );
        $guardado = CombustibleRepartoLote::where('reparto_id', $r->id)->get()
            ->map(fn ($l) => $this->firma($l->lote_id, $l->temporada_id, $l->superficie))
            ->all();

        sort($actual);
        sort($guardado);

        return $actual !== $guardado;
    }

    // ─────────────────────────── cálculo ───────────────────────────

    private function calcular(CombustibleTanque $t, string $mes, bool $bloquear): array
    {
        $despachos = $this->porRepartir($t, $mes, $bloquear);
        $milesimas = $despachos->sum(fn ($d) => $this->milesimas($d->litros));
        $centavos = $despachos->sum(fn ($d) => $this->centavos($d->importe));

        $lotes = [];
        $excluidos = [];
        foreach ($this->reciben($t, $mes) as $par) {
            if ($par['superficie'] === null) {
                $excluidos[] = ['lote_id' => $par['lote_id'], 'temporada_id' => $par['temporada_id'], 'motivo' => self::SIN_SUPERFICIE];

                continue;
            }
            $lotes[] = $par;
        }

        $pesos = [];
        foreach ($lotes as $l) {
            $pesos[$this->llave($l['lote_id'], $l['temporada_id'])] = $l['superficie'];
        }
        $litrosPorLote = RepartoAlCentavo::repartir($milesimas, $pesos);
        $importePorLote = RepartoAlCentavo::repartir($centavos, $pesos);

        foreach ($lotes as $i => $l) {
            $llave = $this->llave($l['lote_id'], $l['temporada_id']);
            $lotes[$i]['litros'] = $litrosPorLote[$llave] / 1000;
            $lotes[$i]['importe'] = $importePorLote[$llave] / 100;
        }

        return [
            'litros' => $milesimas / 1000,
            'importe' => $centavos / 100,
            'despachos' => $despachos->count(),
            'lotes' => $lotes,
            'excluidos' => $excluidos,
        ];
    }

    /** Despachos por repartir del tanque en el mes, por id. */
    private function porRepartir(CombustibleTanque $t, string $mes, bool $bloquear): Collection
    {
        [$desde, $hasta] = $this->rango($mes);

        return CombustibleMovimiento::porRepartir()
            ->where('tanque_id', $t->id)
            ->where('fecha_hora', '>=', $desde)
            ->where('fecha_hora', '<', $hasta)
            ->orderBy('id')
            ->when($bloquear, fn ($q) => $q->lockForUpdate())
            ->get(['id', 'litros', 'importe']);
    }

    /**
     * Pares lote + temporada de los despachos directos del mes de cualquier tanque del grupo de
     * locación, por lote_id y temporada_id, con su superficie (null si no tiene ninguna).
     *
     * @return list<array{lote_id: int, temporada_id: int, superficie: ?float, fuente_superficie: ?string}>
     */
    private function reciben(CombustibleTanque $t, string $mes): array
    {
        [$desde, $hasta] = $this->rango($mes);

        $pares = CombustibleMovimiento::query()
            ->whereIn('tanque_id', $this->grupoDeLocacion($t))
            ->where('tipo', CombustibleMovimiento::TIPO_DESPACHO)
            ->where('estado', CombustibleMovimiento::ESTADO_VIGENTE)
            ->whereNotNull('lote_id')
            ->where('es_todos', false)
            ->whereNotNull('temporada_id')
            ->where('fecha_hora', '>=', $desde)
            ->where('fecha_hora', '<', $hasta)
            ->groupBy('lote_id', 'temporada_id')
            ->orderBy('lote_id')
            ->orderBy('temporada_id')
            ->get(['lote_id', 'temporada_id']);

        if ($pares->isEmpty()) {
            return [];
        }

        $loteIds = $pares->pluck('lote_id')->unique()->values()->all();

        $sembradas = DB::table('temporada_lote')
            ->whereIn('lote_id', $loteIds)
            ->where('is_active', true)
            ->groupBy('lote_id', 'temporada_id')
            ->selectRaw('lote_id, temporada_id, MAX(superficie_sembrada) as superficie')
            ->get()
            ->keyBy(fn ($row) => $this->llave($row->lote_id, $row->temporada_id));

        $deLote = Lote::withTrashed()
            ->whereIn('id', $loteIds)
            ->get(['id', 'superficie', 'superficie_calculada'])
            ->keyBy('id');

        $resultado = [];
        foreach ($pares as $par) {
            $loteId = (int) $par->lote_id;
            $temporadaId = (int) $par->temporada_id;
            $superficie = null;
            $fuente = null;

            $sembrada = (float) ($sembradas->get($this->llave($loteId, $temporadaId))?->superficie ?? 0);
            $efectiva = (float) ($deLote->get($loteId)?->superficie_efectiva ?? 0);
            if ($sembrada > 0) {
                [$superficie, $fuente] = [round($sembrada, 4), CombustibleRepartoLote::FUENTE_SEMBRADA];
            } elseif ($efectiva > 0) {
                [$superficie, $fuente] = [round($efectiva, 4), CombustibleRepartoLote::FUENTE_LOTE];
            }

            $resultado[] = [
                'lote_id' => $loteId,
                'temporada_id' => $temporadaId,
                'superficie' => $superficie,
                'fuente_superficie' => $fuente,
            ];
        }

        return $resultado;
    }

    /**
     * Ids de los tanques de la empresa con la misma locación (sin importar mayúsculas ni espacios,
     * activos o no). Un tanque sin locación forma grupo solo.
     *
     * @return list<int>
     */
    private function grupoDeLocacion(CombustibleTanque $t): array
    {
        $clave = $this->claveLocacion($t->locacion);
        if ($clave === '') {
            return [(int) $t->id];
        }

        return CombustibleTanque::where('enterprise_id', $t->enterprise_id)
            ->get(['id', 'locacion'])
            ->filter(fn ($otro) => $this->claveLocacion($otro->locacion) === $clave)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    private function claveLocacion(?string $locacion): string
    {
        return mb_strtolower(trim((string) $locacion));
    }

    // ─────────────────────────── utilidades ───────────────────────────

    /** @throws ValidationException `mes` si no es un mes válido (YYYY-MM desde 2020-01) */
    public function validarFormato(string $mes): void
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $mes) || $mes < '2020-01') {
            throw ValidationException::withMessages(['mes' => 'Mes inválido.']);
        }
    }

    /** @return array{0: string, 1: string} día 1 del mes y día 1 del siguiente, 00:00:00 */
    public function rango(string $mes): array
    {
        $inicio = Carbon::createFromFormat('Y-m-d H:i:s', $mes . '-01 00:00:00', config('app.timezone'));

        return [$inicio->format('Y-m-d H:i:s'), $inicio->copy()->addMonthNoOverflow()->format('Y-m-d H:i:s')];
    }

    private function milesimas($litros): int
    {
        return (int) round((float) $litros * 1000);
    }

    private function centavos($importe): int
    {
        return (int) round((float) $importe * 100);
    }

    private function llave($loteId, $temporadaId): string
    {
        return (int) $loteId . ':' . (int) $temporadaId;
    }

    private function firma($loteId, $temporadaId, $superficie): string
    {
        return $this->llave($loteId, $temporadaId) . ':' . number_format((float) $superficie, 4, '.', '');
    }
}
