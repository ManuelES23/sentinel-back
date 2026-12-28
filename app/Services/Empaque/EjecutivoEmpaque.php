<?php

namespace App\Services\Empaque;

use App\Models\CalidadEmpaque;
use App\Models\EmbarqueEmpaque;
use App\Models\Temporada;
use App\Support\Empaque\EtiquetasEmpaque;
use App\Support\Empaque\ModoEmpaque;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * El dashboard ejecutivo de empaque, contado en cajas. Lee una sola vez la temporada
 * (pallets, recepciones y producción por día) y de ahí arma cada bloque, para que la
 * línea, la tabla, la gráfica y los productores cuadren entre sí.
 */
class EjecutivoEmpaque
{
    /** Debajo de esta fracción de lo recibido en la temporada, la rezaga se da por no capturada. */
    public const REZAGA_MINIMA = 0.01;

    private const DIAS_GRAFICA = 30;

    public function __construct(private RezagaGenerada $rezagaGenerada)
    {
    }

    public function resumen(Temporada $t, ?int $entityId, PeriodoEmpaque $p): array
    {
        $modo = ModoEmpaque::de($t, $entityId);
        $partes = PartesDePallets::deTemporada($t->id);
        $recepciones = $this->recepciones($t->id, $entityId);
        $produccion = $this->produccionPorDia($t->id, $entityId);

        $producidas = $partes->producidas($entityId, $p->desde, $p->hasta);
        $cuartoFrio = $partes->cuartoFrio($entityId);
        $embarcadas = $partes->embarcadas($entityId, $p->desde, $p->hasta);
        $deTemporada = $partes->producidas($entityId, null, null);

        $delPeriodo = $this->entre($recepciones, $p->desde, $p->hasta);
        $produccionPeriodo = $this->entre($produccion, $p->desde, $p->hasta);
        $entro = $this->entro($modo, $delPeriodo);
        $cajas = $producidas->sum('cajas');
        $recibidos = (float) $delPeriodo->sum('kilos');

        $anterior = null;
        if ($p->comparado !== null) {
            ['desde' => $desde, 'hasta' => $hasta] = $p->comparado;
            $anterior = [
                'entro' => $this->entro($modo, $this->entre($recepciones, $desde, $hasta)),
                'cajas' => $partes->producidas($entityId, $desde, $hasta)->sum('cajas'),
                'embarcadas' => $partes->embarcadas($entityId, $desde, $hasta)->sum('cajas'),
            ];
        }

        [$matriz, $calibres, $presentaciones] = $this->matriz($producidas, $cuartoFrio, $embarcadas);

        return [
            'modo' => $modo,
            'periodo' => $this->periodo($p, $recepciones, $produccion, $embarcadas),
            'linea' => [
                'entro' => $entro,
                'recepciones' => $delPeriodo->count(),
                'cajas' => $cajas,
                'pallets' => (int) $produccionPeriodo->where('is_cola', false)->sum('pallets'),
                'colas_cajas' => (int) $produccionPeriodo->where('is_cola', true)->sum('cajas'),
                'cuarto_frio_cajas' => $cuartoFrio->sum('cajas'),
                'cuarto_frio_pallets' => $cuartoFrio->unique('produccion_id')->count(),
                'embarcadas' => $embarcadas->sum('cajas'),
                'embarcadas_exportacion' => $embarcadas->where('destino', 'exportacion')->sum('cajas'),
                'embarcadas_nacional' => $embarcadas->where('destino', 'nacional')->sum('cajas'),
                'embarques' => $this->embarques($t->id, $entityId, $p),
                'anterior' => $anterior,
            ],
            'rendimiento' => [
                'periodo' => $this->entre2($cajas, $entro),
                'temporada' => $this->entre2($deTemporada->sum('cajas'), $this->entro($modo, $recepciones)),
            ],
            'matriz' => $matriz,
            'calibres' => $calibres,
            'presentaciones' => $presentaciones,
            'por_dia' => $this->porDia(
                $modo,
                $recepciones,
                $produccion,
                $deTemporada,
                $partes->embarcadas($entityId, null, null),
            ),
            'productores' => $this->productores($modo, $recepciones, $deTemporada),
            'rezaga' => $this->rezaga($t->id, $entityId, $p, $recepciones, $recibidos),
            'calidad' => $this->calidad($t->id, $entityId, $p),
            'kilos' => $this->kilos($delPeriodo, $producidas),
        ];
    }

    /**
     * Lo que abre una celda, un día o un productor. Sale de las mismas filas que el
     * resumen, así su total es el de la celda tocada. `dia` y `productor` traen sus
     * datos completos (ese día; toda la temporada); `presentacion` y `calibre`, los del
     * periodo sobre lo producido. Con `$soloPeriodo`, también el productor trae solo el
     * periodo. `$origen` deja fuera la fruta de otro productor, zona o lote.
     */
    public function detalle(
        Temporada $t,
        ?int $entityId,
        PeriodoEmpaque $p,
        string $campo,
        string $valor,
        OrigenEmpaque $origen,
        bool $soloPeriodo = false,
    ): array {
        $partes = PartesDePallets::deTemporada($t->id);
        $recepciones = $this->recepciones($t->id, $entityId);
        $pctTotal = $entro = $rendimiento = $recibido = null;
        // El reparto por destino necesita el pallet completo: se filtra después de `conDestinos`.
        $producidas = fn (?string $de, ?string $a): Collection => $partes
            ->conDestinos($partes->producidas($entityId, $de, $a))
            ->filter(fn (object $f) => $origen->proceso($f->proceso_id));
        $suyas = $recepciones->filter(fn (object $r) => $origen->recepcion($r->id));
        // Las fechas que se muestran no cambian con el filtro de origen.
        $fechas = fn (PeriodoEmpaque $de): array => $this->periodo(
            $de,
            $recepciones,
            $this->produccionPorDia($t->id, $entityId),
            $partes->embarcadas($entityId, $de->desde, $de->hasta),
        );

        if ($campo === 'dia') {
            $desde = $hasta = $valor;
            $filas = $producidas($valor, $valor);
            $recibido = $this->entre($suyas, $valor, $valor);
            $titulo = Str::ucfirst(Carbon::parse($valor)->locale('es')->isoFormat('dddd, D [de] MMMM'));
        } elseif ($campo === 'productor') {
            $id = $valor === 'sin' ? null : (int) $valor;
            $de = $soloPeriodo ? $p : PeriodoEmpaque::resolver('temporada', null, null, $t->id, $entityId);
            $filas = $producidas($de->desde, $de->hasta)->whereStrict('productor_id', $id);
            $recibido = $this->entre($suyas, $de->desde, $de->hasta)->whereStrict('productor_id', $id);
            $titulo = $this->nombreProductor($id, $filas);
            ['desde' => $desde, 'hasta' => $hasta] = $fechas($de);
        } else {
            $etiqueta = $campo === 'calibre'
                ? EtiquetasEmpaque::calibre($valor)
                : EtiquetasEmpaque::presentacion($valor);
            $clave = EtiquetasEmpaque::clave($etiqueta);
            $todas = $producidas($p->desde, $p->hasta);
            $filas = $todas->filter(fn (object $f) => EtiquetasEmpaque::clave($f->$campo) === $clave);
            $titulo = $this->agrupar($filas, $campo)[0]['nombre'] ?? $etiqueta;
            $pctTotal = $this->entre2($filas->sum('cajas') * 100, $todas->sum('cajas'));
            ['desde' => $desde, 'hasta' => $hasta] = $fechas($p);
        }

        $cajas = $filas->sum('cajas');
        if ($recibido !== null) {
            $entro = $this->entro(ModoEmpaque::de($t, $entityId), $recibido);
            $rendimiento = $filas->isEmpty() ? null : $this->entre2($cajas, $entro);
        }

        $exportacion = $filas->sum('exportacion');
        $nacional = $filas->sum('nacional');

        return [
            'campo' => $campo,
            'titulo' => $titulo,
            'desde' => $desde,
            'hasta' => $hasta,
            'cajas' => $cajas,
            'pct_total' => $pctTotal,
            'entro' => $entro,
            'rendimiento' => $rendimiento,
            'desglose' => [
                'presentaciones' => $this->agrupar($filas, 'presentacion'),
                'calibres' => $this->agrupar($filas, 'calibre'),
                'productores' => $this->agrupar($filas, 'productor', 'productor_id'),
                'destinos' => $this->porCajas(collect([
                    ['nombre' => 'Exportación', 'cajas' => $exportacion],
                    ['nombre' => 'Nacional', 'cajas' => $nacional],
                    ['nombre' => 'Por embarcar', 'cajas' => $cajas - $exportacion - $nacional],
                ])->where('cajas', '>', 0)),
            ],
        ];
    }

    /**
     * Cajas por etiqueta (sin distinguir mayúsculas, con la escritura que lleva más) o,
     * con `$llave`, por ese id.
     *
     * @return array<int, array{nombre: string, cajas: int}>
     */
    private function agrupar(Collection $filas, string $campo, ?string $llave = null): array
    {
        return $this->porCajas($filas
            ->groupBy(fn (object $f) => $llave ? ($f->$llave ?? 0) : EtiquetasEmpaque::clave($f->$campo))
            ->map(fn (Collection $g) => [
                'nombre' => (string) $g->groupBy($campo)->map->sum('cajas')->sortDesc()->keys()->first(),
                'cajas' => $g->sum('cajas'),
            ]));
    }

    private function porCajas(Collection $lista): array
    {
        return $lista
            ->sort(fn (array $a, array $b) => $b['cajas'] <=> $a['cajas'] ?: strnatcasecmp($a['nombre'], $b['nombre']))
            ->values()
            ->all();
    }

    private function nombreProductor(?int $id, Collection $filas): string
    {
        $productor = $id === null ? null : DB::table('productores')->where('id', $id)->first(['nombre', 'apellido']);

        return $productor === null
            ? ($filas->first()->productor ?? 'Sin productor')
            : trim($productor->nombre.' '.$productor->apellido);
    }

    /** Recepciones de la temporada; `kilos` son los de báscula donde la hay. */
    private function recepciones(int $temporadaId, ?int $entityId): Collection
    {
        return DB::table('recepciones_empaque')
            ->whereNull('deleted_at')
            ->where('temporada_id', $temporadaId)
            ->when($entityId, fn ($q) => $q->where('entity_id', $entityId))
            ->get(['id', 'fecha_recepcion', 'productor_id', 'cantidad_recibida', 'peso_recibido_kg', 'peso_bascula'])
            ->map(fn (object $r) => (object) [
                'id' => (int) $r->id,
                'fecha' => substr($r->fecha_recepcion, 0, 10),
                'productor_id' => $r->productor_id === null ? null : (int) $r->productor_id,
                'cantidad' => (float) $r->cantidad_recibida,
                'con_bascula' => (float) $r->peso_bascula > 0,
                'kilos' => (float) ($r->peso_bascula > 0 ? $r->peso_bascula : $r->peso_recibido_kg),
            ]);
    }

    /** Registros de pallet y cajas por día, separando las colas. */
    private function produccionPorDia(int $temporadaId, ?int $entityId): Collection
    {
        return DB::table('produccion_empaque')
            ->whereNull('deleted_at')
            ->where('temporada_id', $temporadaId)
            ->when($entityId, fn ($q) => $q->where('entity_id', $entityId))
            ->groupBy('fecha_produccion', 'is_cola')
            ->selectRaw('fecha_produccion, is_cola, COUNT(*) as pallets, COALESCE(SUM(total_cajas),0) as cajas')
            ->get()
            ->map(fn (object $p) => (object) [
                'fecha' => substr($p->fecha_produccion, 0, 10),
                'is_cola' => (bool) $p->is_cola,
                'pallets' => (int) $p->pallets,
                'cajas' => (int) $p->cajas,
            ]);
    }

    private function entre(Collection $filas, ?string $desde, ?string $hasta): Collection
    {
        return $filas->filter(fn (object $f) => ($desde === null || $f->fecha >= $desde)
            && ($hasta === null || $f->fecha <= $hasta));
    }

    private function entro(string $modo, Collection $recepciones): float
    {
        return round(ModoEmpaque::unidades($modo, (float) $recepciones->sum('cantidad')), 3);
    }

    /** `$a ÷ $b` a dos decimales; sin divisor no hay dato. */
    private function entre2(float $a, float $b): ?float
    {
        return $b > 0 ? round($a / $b, 2) : null;
    }

    /** En el JSON el periodo siempre lleva fechas; en `temporada`, las del primer y último movimiento, embarques incluidos. */
    private function periodo(
        PeriodoEmpaque $p,
        Collection $recepciones,
        Collection $produccion,
        Collection $embarcadas,
    ): array {
        $fechas = $recepciones->pluck('fecha')
            ->merge($produccion->pluck('fecha'))
            ->merge($embarcadas->pluck('fecha'));
        $hoy = Carbon::today()->toDateString();

        return [
            'clave' => $p->clave,
            'desde' => $p->desde ?? $fechas->min() ?? $hoy,
            'hasta' => $p->hasta ?? $fechas->max() ?? $hoy,
            'ultimo_movimiento' => $p->ultimoMovimiento,
            'comparado' => $p->comparado,
        ];
    }

    /** Por el empaque que cierra el embarque. */
    private function embarques(int $temporadaId, ?int $entityId, PeriodoEmpaque $p): int
    {
        return EmbarqueEmpaque::query()
            ->where('temporada_id', $temporadaId)
            ->where('status', '<>', 'cancelado')
            ->when($entityId, fn ($q) => $q->where('entity_id', $entityId))
            ->when($p->desde, fn ($q) => $q->whereDate('fecha_embarque', '>=', $p->desde))
            ->when($p->hasta, fn ($q) => $q->whereDate('fecha_embarque', '<=', $p->hasta))
            ->count();
    }

    /**
     * La tabla de presentación × calibre × variedad. Las etiquetas se agrupan sin
     * distinguir mayúsculas y se muestran con la escritura que lleva más cajas.
     *
     * @return array{0: array, 1: string[], 2: array} renglones, calibres y presentaciones
     */
    private function matriz(Collection $producidas, Collection $cuartoFrio, Collection $embarcadas): array
    {
        $medidas = ['producidas' => $producidas, 'cuarto_frio' => $cuartoFrio, 'embarcadas' => $embarcadas];
        $todas = collect()->concat($producidas)->concat($cuartoFrio)->concat($embarcadas);

        $escrituras = [];
        foreach (['presentacion', 'calibre', 'variedad'] as $campo) {
            $escrituras[$campo] = $todas
                ->groupBy(fn (object $f) => EtiquetasEmpaque::clave($f->$campo))
                ->map(fn (Collection $g) => (string) $g->groupBy($campo)->map->sum('cajas')->sortDesc()->keys()->first())
                ->all();
        }
        $nombre = fn (string $campo, object $f) => $escrituras[$campo][EtiquetasEmpaque::clave($f->$campo)];

        $celdas = [];
        foreach ($medidas as $medida => $filas) {
            foreach ($filas as $f) {
                $celda = [
                    'presentacion' => $nombre('presentacion', $f),
                    'calibre' => $nombre('calibre', $f),
                    'variedad' => $nombre('variedad', $f),
                ];
                $llave = implode("\0", $celda);
                $celdas[$llave] ??= $celda + ['producidas' => 0, 'cuarto_frio' => 0, 'embarcadas' => 0];
                $celdas[$llave][$medida] += $f->cajas;
            }
        }
        $celdas = collect(array_values($celdas));

        $calibres = EtiquetasEmpaque::ordenarCalibres($celdas->pluck('calibre')->unique(null, true)->values()->all());

        $presentaciones = $todas
            ->groupBy(fn (object $f) => $nombre('presentacion', $f))
            ->map(fn (Collection $g, $n) => [
                'nombre' => (string) $n,
                'kg_catalogo' => round($g->sum('kg_catalogo') / $g->sum('cajas'), 2),
                'producidas' => $celdas->whereStrict('presentacion', (string) $n)->sum('producidas'),
            ])
            ->sort(fn (array $a, array $b) => $b['producidas'] <=> $a['producidas']
                ?: strnatcasecmp($a['nombre'], $b['nombre']))
            ->values();

        $ordenPresentacion = array_flip($presentaciones->pluck('nombre')->all());
        $ordenCalibre = array_flip($calibres);
        $matriz = $celdas->sort(fn (array $a, array $b) => [$ordenPresentacion[$a['presentacion']], $ordenCalibre[$a['calibre']]]
            <=> [$ordenPresentacion[$b['presentacion']], $ordenCalibre[$b['calibre']]]
            ?: strnatcasecmp($a['variedad'], $b['variedad']))->values()->all();

        return [
            $matriz,
            $calibres,
            $presentaciones->map(fn (array $p) => ['nombre' => $p['nombre'], 'kg_catalogo' => $p['kg_catalogo']])->all(),
        ];
    }

    /** Los últimos 30 días con cajas de la temporada, sin importar el periodo. */
    private function porDia(
        string $modo,
        Collection $recepciones,
        Collection $produccion,
        Collection $producidas,
        Collection $embarcadas,
    ): array {
        $entradas = $recepciones->groupBy('fecha');
        $pallets = $produccion->where('is_cola', false)->groupBy('fecha')->map->sum('pallets');
        $cargadas = $embarcadas->groupBy('fecha')->map->sum('cajas');

        return $producidas->groupBy('fecha')
            ->map->sum('cajas')
            ->sortKeys()
            ->slice(-self::DIAS_GRAFICA)
            ->map(fn (int $cajas, string $fecha) => [
                'fecha' => $fecha,
                'entro' => $this->entro($modo, $entradas->get($fecha, collect())),
                'cajas' => $cajas,
                'pallets' => $pallets->get($fecha, 0),
                'embarcadas' => $cargadas->get($fecha, 0),
            ])
            ->values()
            ->all();
    }

    /** Toda la temporada, con «Sin productor» para que las cajas sumen el total. */
    private function productores(string $modo, Collection $recepciones, Collection $producidas): array
    {
        // El 0 junta lo que no tiene productor.
        $entradas = $recepciones->groupBy(fn (object $r) => $r->productor_id ?? 0);
        $cajas = $producidas->groupBy(fn (object $f) => $f->productor_id ?? 0);

        $nombres = DB::table('productores')
            ->whereIn('id', $entradas->keys()->all())
            ->get(['id', 'nombre', 'apellido'])
            ->mapWithKeys(fn (object $p) => [$p->id => trim($p->nombre.' '.$p->apellido)]);

        return $entradas->keys()->merge($cajas->keys())->unique()
            ->map(function ($id) use ($modo, $entradas, $cajas, $nombres) {
                $entro = $this->entro($modo, $entradas->get($id, collect()));
                $suyas = $cajas->get($id, collect());

                return [
                    'id' => $id ?: null,
                    'nombre' => $id ? ($nombres->get($id) ?? $suyas->first()->productor) : 'Sin productor',
                    'entro' => $entro,
                    'cajas' => $suyas->sum('cajas'),
                    'rendimiento' => $suyas->isEmpty() ? null : $this->entre2($suyas->sum('cajas'), $entro),
                ];
            })
            ->sort(fn (array $a, array $b) => $b['cajas'] <=> $a['cajas'] ?: strnatcasecmp($a['nombre'], $b['nombre']))
            ->values()
            ->all();
    }

    private function rezaga(
        int $temporadaId,
        ?int $entityId,
        PeriodoEmpaque $p,
        Collection $recepciones,
        float $recibidos,
    ): array {
        $periodo = $this->rezagaGenerada->de($temporadaId, $entityId, $p->desde, $p->hasta);
        $temporada = $p->desde === null && $p->hasta === null
            ? $periodo
            : $this->rezagaGenerada->de($temporadaId, $entityId, null, null);
        $recibidosTemporada = (float) $recepciones->sum('kilos');

        return [
            'capturada' => $recibidosTemporada > 0 && $temporada['kg'] / $recibidosTemporada >= self::REZAGA_MINIMA,
            'pct' => $this->entre2($periodo['kg'] * 100, $recibidos),
            'pct_temporada' => $this->entre2($temporada['kg'] * 100, $recibidosTemporada),
        ] + $periodo;
    }

    private function calidad(int $temporadaId, ?int $entityId, PeriodoEmpaque $p): ?array
    {
        $fila = CalidadEmpaque::query()
            ->where('temporada_id', $temporadaId)
            ->when($entityId, fn ($q) => $q->where('entity_id', $entityId))
            ->when($p->desde, fn ($q) => $q->whereDate('fecha_evaluacion', '>=', $p->desde))
            ->when($p->hasta, fn ($q) => $q->whereDate('fecha_evaluacion', '<=', $p->hasta))
            ->selectRaw('COUNT(*) as muestreos, COALESCE(AVG(porcentaje_cumple),0) as cumple')
            ->toBase()
            ->first();

        return (int) $fila->muestreos === 0
            ? null
            : ['muestreos' => (int) $fila->muestreos, 'cumple' => round((float) $fila->cumple, 1)];
    }

    private function kilos(Collection $recepciones, Collection $producidas): array
    {
        $recibidos = (float) $recepciones->sum('kilos');
        $enCajas = (float) $producidas->sum('kg');
        $cajas = $producidas->sum('cajas');

        return [
            'recibidos' => round($recibidos, 2),
            'en_cajas' => round($enCajas, 2),
            'aprovechamiento' => $this->entre2($enCajas * 100, $recibidos),
            'por_caja' => $this->entre2($enCajas, $cajas),
            'bascula_pct' => $this->entre2($recepciones->where('con_bascula', true)->count() * 100, $recepciones->count()),
        ];
    }
}
