<?php

namespace App\Services\Combustible;

use App\Models\Combustible\CombustibleMaquina;
use App\Models\Combustible\CombustibleMovimiento;
use App\Models\Combustible\CombustibleReparto;
use App\Models\CosteoAgricola;
use Illuminate\Support\Str;

/**
 * Líneas de `costeos_agricolas` de los despachos de combustible. Por cada despacho
 * deja sus líneas como le tocan según su estado actual, sin recrear la que ya está igual
 * (ver rehacer() y LineasCosteo). Es derivado:
 * el costo sale del propio movimiento, que ya dejó calculado LibroTanque.
 *
 * Solo escribe `estado`, `temporada_id` y `motivo_revision` del movimiento, con un
 * update directo, para no pisar la existencia, el valor y el promedio que dejó el libro.
 */
class CosteoCombustible
{
    /**
     * Ids por consulta `whereIn` (MySQL limita los marcadores de una sentencia). Solo las pruebas
     * lo bajan, y lo restauran en tearDown.
     */
    public static int $tanda = 5000;

    public function __construct(
        private readonly TemporadaDeLote $temporadas,
        private readonly RepartoCombustible $repartos,
    ) {
    }

    /**
     * Debe llamarse dentro de la transacción de la escritura que cambió los despachos.
     * Los ids que no sean despachos no llevan línea propia, pero si estaban en un reparto
     * (p. ej. un despacho que se convirtió en traspaso) ese reparto también se re-aplica.
     *
     * Además de las líneas propias, re-aplica (RepartoCombustible::aplicar) cada reparto afectado:
     * el que cada movimiento tenía en `reparto_id` antes de re-aplicar y el de su (tanque, mes) si
     * hoy está por repartir. Cada reparto una sola vez, al final, en orden de id del reparto.
     *
     * Volumen: las consultas por ids van en tandas de self::$tanda.
     *
     * Candados: todo bloqueo de movimientos, ajustes de máquina y repartos ocurre con
     * CandadoTanques::empresa ya tomado (exclusión mutua por empresa). Dentro de eso, aquí el orden
     * es movimientos → ajuste de máquina (vaALotes) → repartos. Se toma aquí el candado de tanques
     * (primero, en orden de empresa) aunque el libro, MaquinaController y ResolutorDispensador ya lo
     * tomaron: repetirlo en la misma transacción no cambia nada y protege a cualquier otro llamador.
     *
     * @param  list<int>  $despachoIds
     */
    public function rehacer(array $despachoIds): void
    {
        $ids = array_values(array_unique(array_map('intval', $despachoIds)));
        if ($ids === []) {
            return;
        }

        $tandas = array_chunk($ids, max(1, self::$tanda));

        $empresas = [];
        foreach ($tandas as $tanda) {
            foreach (CombustibleMovimiento::whereIn('id', $tanda)->distinct()->pluck('enterprise_id') as $empresaId) {
                $empresas[(int) $empresaId] = true;
            }
        }
        $empresas = array_keys($empresas);
        sort($empresas);
        foreach ($empresas as $empresaId) {
            CandadoTanques::empresa($empresaId);
        }

        // Primero se bloquean todos los movimientos (tanda por tanda) y se juntan los repartos donde
        // estaban antes de re-aplicar (un movimiento movido de mes o de tanque, cancelado o convertido
        // sale de ahí al re-aplicarlo). Así el orden sigue siendo movimientos → ajustes → repartos.
        $repartoIds = [];
        foreach ($tandas as $tanda) {
            $previos = CombustibleMovimiento::whereIn('id', $tanda)
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('reparto_id');
            foreach ($previos as $repartoId) {
                if ($repartoId) {
                    $repartoIds[(int) $repartoId] = true;
                }
            }
        }

        foreach ($tandas as $tanda) {
            $this->rehacerTanda($tanda);
            foreach ($this->repartosDondeEntran($tanda) as $repartoId) {
                $repartoIds[$repartoId] = true;
            }
        }

        // Cada reparto afectado se re-aplica una sola vez, al final, en orden de id.
        $repartoIds = array_keys($repartoIds);
        sort($repartoIds);
        foreach (array_chunk($repartoIds, max(1, self::$tanda)) as $tanda) {
            foreach (CombustibleReparto::whereIn('id', $tanda)->orderBy('id')->get() as $reparto) {
                $this->repartos->aplicar($reparto);
            }
        }
    }

    /**
     * Líneas propias de una tanda de ids. Los que no son despachos (o ya no existen) se quedan sin línea.
     *
     * @param  list<int>  $ids
     */
    private function rehacerTanda(array $ids): void
    {
        $lineas = CosteoAgricola::where('tipo_fuente', CosteoAgricola::TIPO_FUENTE_COMBUSTIBLE)
            ->whereIn('fuente_id', $ids)
            ->orderBy('id')
            ->get()
            ->groupBy('fuente_id');

        $movimientos = CombustibleMovimiento::with(['maquina:id,name', 'tanque:id,nombre'])
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->get();

        foreach ($movimientos as $m) {
            $propias = $lineas->pull($m->id) ?? collect();
            $deseada = $m->tipo === CombustibleMovimiento::TIPO_DESPACHO ? $this->rehacerUno($m) : null;
            LineasCosteo::sincronizar($propias, $deseada ? [$deseada] : []);
        }

        $huerfanas = $lineas->flatten(1)->pluck('id')->all();
        if ($huerfanas !== []) {
            CosteoAgricola::whereIn('id', $huerfanas)->delete();
        }
    }

    /**
     * Ids de los repartos existentes del (tanque, mes) de los despachos que hoy están por repartir.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function repartosDondeEntran(array $ids): array
    {
        $llaves = CombustibleMovimiento::porRepartir()
            ->whereIn('id', $ids)
            ->get(['tanque_id', 'fecha_hora'])
            ->map(fn ($d) => ['tanque_id' => (int) $d->tanque_id, 'mes' => $d->fecha_hora->format('Y-m') . '-01'])
            ->unique(fn ($k) => $k['tanque_id'] . '|' . $k['mes']);

        if ($llaves->isEmpty()) {
            return [];
        }

        return CombustibleReparto::query()
            ->where(function ($q) use ($llaves) {
                foreach ($llaves as $k) {
                    $q->orWhere(fn ($w) => $w->where('tanque_id', $k['tanque_id'])->where('mes', $k['mes']));
                }
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Deja el estado del despacho al día y devuelve los atributos de la línea que le toca, o null si
     * no lleva línea. Quien llama compara contra la línea guardada (LineasCosteo::sincronizar).
     *
     * @return array<string, mixed>|null
     */
    private function rehacerUno(CombustibleMovimiento $d): ?array
    {
        if ($d->estado === CombustibleMovimiento::ESTADO_CANCELADO) {
            return null;
        }

        // Un por revisar por otra causa (p. ej. vehículo sin ligar) no lo resuelve el costeo.
        if ($d->estado === CombustibleMovimiento::ESTADO_POR_REVISAR && ! in_array($d->motivo_revision, [
            TemporadaDeLote::SIN_TEMPORADA, TemporadaDeLote::TEMPORADAS_EMPATADAS, null,
        ], true)) {
            return null;
        }

        if (! $this->vaALotes($d) || ! $d->lote_id || $d->es_todos) {
            $this->marcar($d, CombustibleMovimiento::ESTADO_VIGENTE, null, null);

            return null;
        }

        $fecha = $d->fecha_hora->format('Y-m-d');
        $resultado = $this->temporadas->para((int) $d->lote_id, $fecha);

        if ($resultado['temporada_id'] === null) {
            $this->marcar($d, CombustibleMovimiento::ESTADO_POR_REVISAR, null, $resultado['motivo']);

            return null;
        }

        $this->marcar($d, CombustibleMovimiento::ESTADO_VIGENTE, $resultado['temporada_id'], null);

        $litros = rtrim(rtrim(number_format((float) $d->litros, 3, '.', ''), '0'), '.');
        $maquina = $d->maquina?->name ?? 'sin máquina';
        $tanque = $d->tanque?->nombre ?? 'sin tanque';

        return [
            'temporada_id' => $resultado['temporada_id'],
            'lote_id' => $d->lote_id,
            'etapa_id' => null,
            'tipo_fuente' => CosteoAgricola::TIPO_FUENTE_COMBUSTIBLE,
            'fuente_id' => $d->id,
            'product_id' => null,
            'descripcion' => Str::limit("Combustible {$litros} L — {$maquina} ({$tanque})", 300, ''),
            'categoria' => 'combustible',
            'cantidad' => $d->litros,
            'unit_id' => null,
            'costo_unitario' => $d->costo_unitario,
            'costo_total' => $d->importe,
            'fecha' => $fecha,
            'user_id' => $d->created_by,
        ];
    }

    /**
     * Una máquina sin ajuste propio (o un despacho sin máquina) sí va a lotes. Bloquea el ajuste
     * con CandadoTanques::empresa ya tomado (ver rehacer), por eso no choca con MaquinaController,
     * que bloquea el ajuste antes que los movimientos.
     */
    private function vaALotes(CombustibleMovimiento $d): bool
    {
        if (! $d->fixed_asset_id) {
            return true;
        }

        $ajuste = CombustibleMaquina::where('enterprise_id', $d->enterprise_id)
            ->where('fixed_asset_id', $d->fixed_asset_id)
            ->lockForUpdate()
            ->first();

        return $ajuste ? (bool) $ajuste->va_a_lotes : true;
    }

    /** Update directo de sus tres columnas, solo si algo cambió. */
    private function marcar(CombustibleMovimiento $d, string $estado, ?int $temporadaId, ?string $motivo): void
    {
        if ($d->estado === $estado && $d->temporada_id === $temporadaId && $d->motivo_revision === $motivo) {
            return;
        }

        CombustibleMovimiento::whereKey($d->id)
            ->where('estado', '!=', CombustibleMovimiento::ESTADO_CANCELADO)
            ->update(['estado' => $estado, 'temporada_id' => $temporadaId, 'motivo_revision' => $motivo]);
    }
}
