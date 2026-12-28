<?php

namespace App\Services\Empaque\Pestanas;

use App\Models\ProduccionEmpaque as Pallet;
use App\Models\Temporada;
use App\Services\Empaque\EtiquetaGrupoEmpaque;
use App\Services\Empaque\MatrizCalibres;
use App\Services\Empaque\OrigenEmpaque;
use App\Services\Empaque\PartesDePallets;
use App\Services\Empaque\PeriodoEmpaque;
use App\Support\Empaque\EtiquetasEmpaque;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pestaña «Producción» del dashboard de empaque. Las cajas salen de las mismas filas que
 * Ejecutivo (`PartesDePallets`), así sin filtros dan sus números; los pallets y las colas,
 * de los registros de producción.
 */
class ProduccionEmpaque
{
    public function __construct(private EtiquetaGrupoEmpaque $etiquetaGrupo)
    {
    }

    /**
     * @return array{periodo: array, sin_origen: ?array{cajas: int}, datos: array}
     */
    public function de(Temporada $t, ?int $entityId, PeriodoEmpaque $p, OrigenEmpaque $origen): array
    {
        $partes = PartesDePallets::deTemporada($t->id);
        $registros = $this->registros($t->id, $entityId);
        $recepciones = $this->recepciones($t->id, $entityId);
        $suyas = fn (Collection $filas): Collection => $filas->filter(fn (object $f) => $origen->proceso($f->proceso_id));

        $delPeriodo = $partes->producidas($entityId, $p->desde, $p->hasta);
        $producidas = $suyas($delPeriodo);
        $cuartoFrio = $suyas($partes->cuartoFrio($entityId));
        [$colas, $pallets] = $this->entre($registros, $p->desde, $p->hasta)->partition('is_cola');
        $pallets = $this->palletsSuyos($pallets, $producidas, $origen);

        $sinOrigen = $origen->activo()
            ? ['cajas' => $delPeriodo->reject(fn (object $f) => $origen->tieneOrigen($f->proceso_id))->sum('cajas')]
            : null;

        [$matriz, $calibres, $presentaciones] = MatrizCalibres::armar($producidas, $cuartoFrio, collect());

        return [
            // Las fechas son las de Ejecutivo: no cambian con el filtro de origen.
            'periodo' => $p->aArreglo($recepciones->pluck('fecha')
                ->merge($registros->pluck('fecha'))
                ->merge($partes->embarcadas($entityId, $p->desde, $p->hasta)->pluck('fecha'))),
            'sin_origen' => $sinOrigen,
            'datos' => [
                'cifras' => [
                    'cajas' => $producidas->sum('cajas'),
                    'pallets' => $pallets->count(),
                    'colas_cajas' => $suyas($colas)->sum('cajas'),
                    'cuarto_frio_cajas' => $cuartoFrio->sum('cajas'),
                    'cuarto_frio_pallets' => $cuartoFrio->unique('produccion_id')->count(),
                    'anterior' => $p->comparado === null ? null : [
                        'cajas' => $suyas($partes->producidas($entityId, $p->comparado['desde'], $p->comparado['hasta']))->sum('cajas'),
                    ],
                ],
                'por_dia' => $this->porDia($producidas, $pallets),
                'matriz' => $matriz,
                'calibres' => $calibres,
                'presentaciones' => $presentaciones,
                'productores' => $this->productores($producidas),
                'etiquetas' => $this->porNombre($this->conEtiqueta($producidas), 'etiqueta'),
                'variedades' => $this->porNombre($producidas, 'variedad'),
                'kilos' => $this->kilos(
                    $producidas,
                    $this->entre($recepciones, $p->desde, $p->hasta)->filter(fn (object $r) => $origen->recepcion($r->id)),
                    // Con cajas sin origen, lo filtrado no se puede comparar contra lo recibido.
                    ($sinOrigen['cajas'] ?? 0) === 0,
                ),
            ],
        ];
    }

    /** Los registros de producción de la temporada, colas incluidas. */
    private function registros(int $temporadaId, ?int $entityId): Collection
    {
        return DB::table('produccion_empaque')
            ->whereNull('deleted_at')
            ->where('temporada_id', $temporadaId)
            ->when($entityId, fn ($q) => $q->where('entity_id', $entityId))
            ->get(['id', 'proceso_id', 'fecha_produccion', 'is_cola', 'total_cajas'])
            ->map(fn (object $r) => (object) [
                'id' => (int) $r->id,
                'proceso_id' => $r->proceso_id === null ? null : (int) $r->proceso_id,
                'fecha' => substr($r->fecha_produccion, 0, 10),
                'is_cola' => (bool) $r->is_cola,
                'cajas' => (int) $r->total_cajas,
            ]);
    }

    private function recepciones(int $temporadaId, ?int $entityId): Collection
    {
        return DB::table('recepciones_empaque')
            ->whereNull('deleted_at')
            ->where('temporada_id', $temporadaId)
            ->when($entityId, fn ($q) => $q->where('entity_id', $entityId))
            ->get(['id', 'fecha_recepcion', 'peso_recibido_kg', 'peso_bascula'])
            ->map(fn (object $r) => (object) [
                'id' => (int) $r->id,
                'fecha' => substr($r->fecha_recepcion, 0, 10),
                'kilos' => (float) ($r->peso_bascula > 0 ? $r->peso_bascula : $r->peso_recibido_kg),
            ]);
    }

    /**
     * Un pallet es de un origen si alguna de sus partes lo es; sin cajas, por su propio
     * proceso. Sin filtro quedan todos, como en Ejecutivo.
     */
    private function palletsSuyos(Collection $pallets, Collection $producidas, OrigenEmpaque $origen): Collection
    {
        $conPartes = $producidas->pluck('produccion_id')->flip();

        return $pallets->filter(fn (object $r) => $r->cajas > 0
            ? $conPartes->has($r->id)
            : $origen->proceso($r->proceso_id));
    }

    private function porDia(Collection $producidas, Collection $pallets): array
    {
        $cajas = $producidas->groupBy('fecha');
        $registrados = $pallets->countBy('fecha');

        return $cajas->keys()->merge($registrados->keys())->unique()->sort()
            ->map(fn (string $fecha) => [
                'fecha' => $fecha,
                'cajas' => $cajas->get($fecha, collect())->sum('cajas'),
                'pallets' => $registrados->get($fecha, 0),
                'kilos' => round($cajas->get($fecha, collect())->sum('kg'), 2),
            ])
            ->values()
            ->all();
    }

    /**
     * A cada fila le pone su `etiqueta` como la nombran Producción, Cuarto Frío y Embarques (la
     * del grupo «Etiqueta» de su receta) y, sin ella, la etiqueta o la marca capturadas. Manda lo
     * del renglón y después lo del pallet.
     */
    private function conEtiqueta(Collection $producidas): Collection
    {
        $pallets = Pallet::query()
            ->whereIn('id', $producidas->pluck('produccion_id')->unique()->values()->all())
            ->with('detalles:id,produccion_id,numero_entrada,recipe_id,etiquetas_omitidas,etiqueta,marca')
            ->get(['id', 'recipe_id', 'etiquetas_omitidas', 'etiqueta', 'marca']);
        $this->etiquetaGrupo->exponer($pallets);

        $pallets = $pallets->keyBy('id');
        $renglones = $pallets->flatMap->detalles->keyBy('id');

        return $producidas->map(function (object $f) use ($pallets, $renglones) {
            $pallet = $pallets->get($f->produccion_id);
            $renglon = $renglones->get($f->detalle_id);

            return (object) ((array) $f + ['etiqueta' => EtiquetasEmpaque::etiqueta(
                $renglon?->etiqueta_grupo,
                $renglon?->etiqueta,
                $renglon?->marca,
                $pallet?->etiqueta_grupo,
                $pallet?->etiqueta,
                $pallet?->marca,
            )]);
        });
    }

    /** Con el productor del proceso, como Ejecutivo y su ventana de detalle. */
    private function productores(Collection $producidas): array
    {
        return $this->porCajas($producidas
            ->groupBy(fn (object $f) => $f->productor_id ?? 0)
            ->map(fn (Collection $g) => [
                'id' => $g->first()->productor_id,
                'nombre' => $g->first()->productor,
                'cajas' => $g->sum('cajas'),
                'kilos' => round($g->sum('kg'), 2),
            ]));
    }

    /** Sin distinguir mayúsculas, con la escritura que lleva más cajas. */
    private function porNombre(Collection $producidas, string $campo): array
    {
        return $this->porCajas($producidas
            ->groupBy(fn (object $f) => EtiquetasEmpaque::clave($f->$campo))
            ->map(fn (Collection $g) => [
                'nombre' => (string) $g->groupBy($campo)->map->sum('cajas')->sortDesc()->keys()->first(),
                'cajas' => $g->sum('cajas'),
            ]));
    }

    private function entre(Collection $filas, ?string $desde, ?string $hasta): Collection
    {
        return $filas->filter(fn (object $f) => ($desde === null || $f->fecha >= $desde)
            && ($hasta === null || $f->fecha <= $hasta));
    }

    private function porCajas(Collection $lista): array
    {
        return $lista
            ->sort(fn (array $a, array $b) => $b['cajas'] <=> $a['cajas'] ?: strnatcasecmp($a['nombre'], $b['nombre']))
            ->values()
            ->all();
    }

    private function kilos(Collection $producidas, Collection $recepciones, bool $comparable): array
    {
        $enCajas = (float) $producidas->sum('kg');
        $cajas = $producidas->sum('cajas');
        $recibidos = (float) $recepciones->sum('kilos');

        return [
            'en_cajas' => round($enCajas, 2),
            'por_caja' => $cajas > 0 ? round($enCajas / $cajas, 2) : null,
            'aprovechamiento' => $comparable && $recibidos > 0 ? round($enCajas * 100 / $recibidos, 2) : null,
        ];
    }
}
