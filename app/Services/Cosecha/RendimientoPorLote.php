<?php

namespace App\Services\Cosecha;

use App\Support\Empaque\RepartoEnteros;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Lo recibido y lo empacado por lote y variedad, para las tarjetas de rendimiento de
 * los cultivos sin cierres de cosecha (mango): cajas por tonelada y % aprovechado.
 *
 * Los kilos son los de la recepción, no los del proceso: la fruta que vuelve a entrar
 * a proceso se sumaría dos veces. Las cajas se reparten como en los reportes de
 * empaque (un pallet mixto, por sus renglones) y van al lote y la variedad de la
 * recepción de cada proceso.
 */
class RendimientoPorLote
{
    public function __construct(private readonly ConsultasCosecha $consultas) {}

    /**
     * @return list<array{lote_id: int, lote_nombre: ?string, numero_lote: mixed, productor_nombre: ?string, variedad_id: ?int, variedad_nombre: ?string, kg_recibidos: float, kg_empacados: float, cajas: int, cajas_exportacion: int, cajas_nacional: int, ultima_actualizacion: ?string}>
     */
    public function paraTemporada(int $temporadaId): array
    {
        $filas = [];
        $sumar = function (object $origen, ?string $fecha) use (&$filas): string {
            $clave = $origen->lote_id.'-'.($origen->variedad_id ?? 'x');
            $filas[$clave] ??= [
                'lote_id' => (int) $origen->lote_id,
                'variedad_id' => $origen->variedad_id === null ? null : (int) $origen->variedad_id,
                'productor_id' => null,
                'kg_recibidos' => 0.0, 'kg_empacados' => 0.0,
                'cajas' => 0, 'cajas_exportacion' => 0, 'cajas_nacional' => 0,
                'ultima_actualizacion' => null,
            ];
            $filas[$clave]['productor_id'] ??= $origen->productor_id;
            $dia = $fecha === null ? null : substr($fecha, 0, 10);
            $filas[$clave]['ultima_actualizacion'] = max($filas[$clave]['ultima_actualizacion'], $dia);

            return $clave;
        };

        $recepciones = $this->conVariedad(DB::table('recepciones_empaque as r')
            ->where('r.temporada_id', $temporadaId)
            ->whereNull('r.deleted_at')
            ->whereNotNull('r.lote_id')
            ->orderBy('r.id'))
            ->addSelect(['r.lote_id', 'r.productor_id', 'r.fecha_recepcion', 'r.peso_recibido_kg'])
            ->get();
        foreach ($recepciones as $r) {
            $filas[$sumar($r, $r->fecha_recepcion)]['kg_recibidos'] += (float) $r->peso_recibido_kg;
        }

        // De qué lote y variedad es cada proceso: los de su recepción; sin ella, los suyos.
        $procesos = $this->conVariedad(DB::table('proceso_empaque as pr')
            ->leftJoin('recepciones_empaque as r', fn ($j) => $j->on('r.id', '=', 'pr.recepcion_id')->whereNull('r.deleted_at'))
            ->where('pr.temporada_id', $temporadaId)
            ->whereNull('pr.deleted_at'), 'COALESCE(r.etapa_id, pr.etapa_id)')
            ->addSelect('pr.id')
            ->selectRaw('COALESCE(r.lote_id, pr.lote_id) AS lote_id, COALESCE(r.productor_id, pr.productor_id) AS productor_id')
            ->get()->keyBy('id');

        // [produccion_id => ['total' => cajas del pallet, 'partes' => [[clave de la fila o null, cajas], …]]]
        $pallets = [];
        foreach ($this->consultas->partesDeProduccion([$temporadaId])->get() as $parte) {
            $origen = $procesos[$parte->proceso_id] ?? null;
            $clave = $origen?->lote_id === null ? null : $sumar($origen, $parte->fecha_produccion);
            $pallets[$parte->produccion_id]['total'] = (int) $parte->total_pallet;
            $pallets[$parte->produccion_id]['partes'][] = [$clave, (int) $parte->cajas];
            if ($clave !== null) {
                $filas[$clave]['cajas'] += (int) $parte->cajas;
                $filas[$clave]['kg_empacados'] += (float) $parte->kg;
            }
        }

        foreach ($this->consultas->embarcadoPorPallet($temporadaId) as $e) {
            $pallet = $pallets[$e->produccion_id] ?? null;
            if ($pallet === null) {
                continue; // pallet de un proceso borrado
            }
            $campo = $e->tipo_venta === 'exportacion' ? 'cajas_exportacion' : 'cajas_nacional';
            $reparto = RepartoEnteros::repartir((int) $e->cajas, $pallet['total'], array_column($pallet['partes'], 1));
            foreach ($pallet['partes'] as $i => [$clave]) {
                if ($clave !== null) {
                    $filas[$clave][$campo] += $reparto[$i];
                }
            }
        }

        return $this->conNombres(array_values($filas));
    }

    /** Agrega `variedad_id`: la de la recepción `r`; si falta, la de su salida y al final la de la etapa. */
    private function conVariedad(Builder $consulta, string $etapaId = 'r.etapa_id'): Builder
    {
        return $consulta
            ->leftJoin('salidas_campo_cosecha as s', 's.id', '=', 'r.salida_campo_id')
            ->leftJoin('etapas as et', 'et.id', '=', DB::raw($etapaId))
            ->selectRaw('COALESCE(r.variedad_id, s.variedad_id, et.variedad_id) AS variedad_id');
    }

    /** Cambia los ids por sus nombres; un lote o productor borrado conserva el suyo. */
    private function conNombres(array $filas): array
    {
        $ids = fn (string $campo) => array_values(array_unique(array_filter(array_column($filas, $campo))));
        $lotes = DB::table('lotes')->whereIn('id', $ids('lote_id'))->get(['id', 'nombre', 'numero_lote'])->keyBy('id');
        $productores = DB::table('productores')->whereIn('id', $ids('productor_id'))->get(['id', 'nombre', 'apellido'])->keyBy('id');
        $variedades = DB::table('variedades')->whereIn('id', $ids('variedad_id'))->pluck('nombre', 'id');

        return array_map(function (array $f) use ($lotes, $productores, $variedades) {
            $productor = $productores[$f['productor_id']] ?? null;
            unset($f['productor_id']);

            return [
                ...$f,
                'lote_nombre' => $lotes[$f['lote_id']]->nombre ?? null,
                'numero_lote' => $lotes[$f['lote_id']]->numero_lote ?? null,
                'productor_nombre' => $productor === null ? null : trim("{$productor->nombre} {$productor->apellido}"),
                'variedad_nombre' => $variedades[$f['variedad_id']] ?? null,
                'kg_recibidos' => round($f['kg_recibidos'], 2),
                'kg_empacados' => round($f['kg_empacados'], 2),
            ];
        }, $filas);
    }
}
