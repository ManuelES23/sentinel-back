<?php

namespace App\Services\Abastecimiento;

use App\Models\Abastecimiento\Convenio;
use App\Models\Abastecimiento\Liquidacion;
use App\Models\Abastecimiento\Recepcion;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Convierte las filas incluidas en recepciones (una por documento; sin documento, una por fecha)
 * y decide su estado: ya registrada, con error o nueva. Las reglas de negocio son las de
 * ReglasRecepcion. Número constante de consultas: recepciones con ticket del convenio (con sus
 * renglones), liquidación y las capturadas en las fechas de las nuevas. Requiere `precios` y
 * `calibres` cargados en el convenio.
 */
class RecepcionesImportacion
{
    private const MAX_TICKET = 60;

    private const MAX_CANTIDAD = 999999999999;

    /**
     * @param  array<array-key, ?int>  $calibres  clave del calibre del Excel => calibre_id
     * @param  array<int, string>  $nombres  calibre_id => nombre
     * @param  ?int  $tipoReglas  tipo de carga con el que validar; nulo = aún sin elegir
     */
    public function __construct(
        private Convenio $convenio,
        private array $calibres,
        private array $nombres,
        private ?int $tipoReglas,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $filas  filas incluidas, de FilasImportacion::preparar
     * @return list<array<string, mixed>> recepciones como las pide el contrato de la vista previa
     */
    public function armar(array $filas): array
    {
        $registradas = $this->registradas();
        $liquidados = Liquidacion::where('convenio_id', $this->convenio->id)->where('status', 'liquidada')->exists()
            ? [(int) $this->convenio->id]
            : [];
        $precios = $this->preciosEnMemoria();

        $grupos = [];
        foreach ($filas as $fila) {
            // Un documento con error de Excel no identifica nada: la fila no se junta con ninguna otra.
            if ($fila['documento_roto'] || ($fila['ticket_clave'] === null && $fila['fecha'] === null)) {
                continue;
            }
            $clave = $fila['ticket_clave'] === null ? "fecha:{$fila['fecha']}" : "doc:{$fila['ticket_clave']}";
            $grupos[$clave][] = $fila;
        }

        $recepciones = [];
        foreach ($grupos as $clave => $delGrupo) {
            $recepciones[] = $this->recepcion((string) $clave, collect($delGrupo), $registradas, $precios, $liquidados);
        }

        return $recepciones;
    }

    private function recepcion(string $clave, Collection $filas, array $registradas, PrecioVigente $precios, array $liquidados): array
    {
        $primera = $filas->first();
        $fechas = $filas->pluck('fecha')->filter()->unique()->sort()->values();
        $renglones = ! $this->convenio->usa_calibres ? [] : $filas
            ->where('calibre_clave', '!==', '')
            ->groupBy('calibre_clave')
            ->map(function (Collection $delCalibre, int|string $calibre) {
                $id = $this->calibres[$calibre] ?? null;

                return [
                    'clave' => (string) $calibre,
                    'calibre_id' => $id,
                    'calibre' => $id === null ? null : $this->nombres[$id],
                    'cantidad' => (int) $delCalibre->sum('piezas'),
                ];
            })->values()->all();

        $recepcion = [
            'clave' => $clave,
            'fecha' => $fechas->first(),
            'ticket' => $primera['ticket'],
            'filas' => $filas->pluck('fila')->all(),
            'cantidad' => (int) $filas->sum('piezas'),
            'renglones' => $renglones,
            'estado' => 'nueva',
            'errores' => [],
            'registrada' => null,
            'diferencias' => [],
        ];

        $existente = $primera['ticket_clave'] === null ? null : ($registradas[$primera['ticket_clave']] ?? null);
        if ($existente !== null) {
            // Se omite al importar; si alguna fila viene mal, ya lo dice `errores_filas`.
            $completa = $filas->every(fn (array $f) => $f['errores'] === []);

            return array_merge($recepcion, [
                'estado' => 'ya_registrada',
                'registrada' => $this->presentarRegistrada($existente),
                'diferencias' => $this->diferencias($recepcion, $existente, $completa),
            ]);
        }

        $errores = $this->erroresDeLectura($recepcion, $filas, $fechas);
        // Las reglas del negocio solo con todo interpretado: si no, repetirían o confundirían.
        if ($errores === [] && $this->tipoReglas !== null && $this->resuelta($recepcion)) {
            $errores = $this->reglas($recepcion, $precios, $liquidados);
        }

        return array_merge($recepcion, ['estado' => $errores === [] ? 'nueva' : 'error', 'errores' => $errores]);
    }

    /**
     * Recepciones vivas del convenio en las fechas de las nuevas cuyo ticket no es el de ningún
     * documento ya registrado del archivo. Una consulta (ninguna si no hay nuevas).
     *
     * @param  list<array<string, mixed>>  $recepciones  resultado de `armar`
     * @return array<string, list<array{folio: string, sin_ticket: bool}>> fecha (de menor a mayor) => sus recepciones
     */
    public function capturadasSinCasar(array $recepciones): array
    {
        $fechas = [];
        $casados = [];
        foreach ($recepciones as $r) {
            if ($r['estado'] === 'nueva') {
                $fechas[$r['fecha']] = true;
            } elseif ($r['estado'] === 'ya_registrada') {
                $casados[ValidadorImportacionRecepciones::normalizarTicket($r['ticket'])] = true;
            }
        }
        if ($fechas === []) {
            return [];
        }

        $delConvenio = Recepcion::where('convenio_id', $this->convenio->id)
            // `date()` porque SQLite guarda la columna con hora.
            ->whereIn(DB::raw('date(fecha)'), array_keys($fechas))
            ->orderBy('fecha')->orderBy('id')
            ->get(['id', 'folio', 'fecha', 'ticket_proveedor']);

        $porFecha = [];
        foreach ($delConvenio as $r) {
            $ticket = ValidadorImportacionRecepciones::normalizarTicket((string) $r->ticket_proveedor);
            if ($ticket !== '' && isset($casados[$ticket])) {
                continue;
            }
            $porFecha[$r->fecha->format('Y-m-d')][] = ['folio' => $r->folio, 'sin_ticket' => $ticket === ''];
        }

        return $porFecha;
    }

    /** ¿Todos sus calibres están emparejados? */
    public function resuelta(array $recepcion): bool
    {
        return ! in_array(null, array_column($recepcion['renglones'], 'calibre_id'), true);
    }

    /**
     * Renglones por calibre del sistema: dos calibres del Excel que van al mismo se suman.
     *
     * @return list<array{calibre_id: int, cantidad: int}>
     */
    public function renglonesPorCalibre(array $recepcion): array
    {
        $suma = [];
        foreach ($recepcion['renglones'] as $renglon) {
            if ($renglon['calibre_id'] !== null) {
                $suma[$renglon['calibre_id']] = ($suma[$renglon['calibre_id']] ?? 0) + $renglon['cantidad'];
            }
        }

        return array_map(fn (int $id, int $cantidad) => ['calibre_id' => $id, 'cantidad' => $cantidad], array_keys($suma), $suma);
    }

    /** @return list<string> */
    private function erroresDeLectura(array $recepcion, Collection $filas, Collection $fechas): array
    {
        $errores = [];
        $malas = $filas->filter(fn (array $f) => $f['errores'] !== [])->pluck('fila');
        if ($malas->isNotEmpty()) {
            $errores[] = ($malas->count() === 1 ? 'Revisa la fila ' : 'Revisa las filas ').$malas->implode(', ').'.';
        }

        $ticket = $recepcion['ticket'];
        if ($ticket !== null && $fechas->count() > 1) {
            $errores[] = 'El documento '.ValidadorImportacionRecepciones::corto($ticket).' trae varias fechas: '
                .$fechas->map(fn (string $f) => ReglasRecepcion::corta($f))->implode(', ').'.';
        }
        if ($ticket !== null && mb_strlen($ticket) > self::MAX_TICKET) {
            $errores[] = 'El ticket no puede pasar de '.self::MAX_TICKET.' caracteres.';
        }
        // La columna es decimal(14,2); en los convenios por calibre ya lo revisan sus reglas.
        if (! $this->convenio->usa_calibres && $recepcion['cantidad'] > self::MAX_CANTIDAD) {
            $errores[] = ReglasRenglonesRecepcion::MENSAJE_SUMA;
        }

        return $errores;
    }

    /** @return list<string> */
    private function reglas(array $recepcion, PrecioVigente $precios, array $liquidados): array
    {
        $datos = ['fecha' => $recepcion['fecha'], 'tipo_carga_id' => $this->tipoReglas]
            + ($this->convenio->usa_calibres
                ? ['renglones' => $this->renglonesPorCalibre($recepcion)]
                : ['cantidad' => $recepcion['cantidad']]);

        try {
            ReglasRecepcion::validar($this->convenio, $datos, null, $precios, $liquidados);
        } catch (ValidationException $e) {
            return array_values(array_unique(array_map(fn (array $mensajes) => $mensajes[0], $e->errors())));
        }

        return [];
    }

    /** @return array<string, Recepcion> ticket normalizado => la primera recepción no borrada con él */
    private function registradas(): array
    {
        $mapa = [];
        Recepcion::where('convenio_id', $this->convenio->id)
            ->whereNotNull('ticket_proveedor')
            ->with('renglones')
            ->orderBy('id')
            ->get(['id', 'folio', 'ticket_proveedor', 'cantidad'])
            ->each(function (Recepcion $r) use (&$mapa) {
                $mapa[ValidadorImportacionRecepciones::normalizarTicket($r->ticket_proveedor)] ??= $r;
            });

        return $mapa;
    }

    private function presentarRegistrada(Recepcion $r): array
    {
        return [
            'folio' => $r->folio,
            'cantidad' => $this->numero($r->cantidad),
            'renglones' => $r->renglones->map(fn ($renglon) => [
                'calibre_id' => $renglon->calibre_id,
                'cantidad' => $this->numero($renglon->cantidad),
            ])->values()->all(),
        ];
    }

    /**
     * Lo que el archivo trae distinto de lo capturado: el total y, con todos los renglones del
     * archivo completos y emparejados, cada calibre. Solo informa.
     *
     * @return list<string>
     */
    private function diferencias(array $recepcion, Recepcion $registrada, bool $completa): array
    {
        $lineas = [];
        $total = $this->numero($registrada->cantidad);
        if ($recepcion['cantidad'] != $total) {
            $lineas[] = 'El archivo trae '.$this->cajas($recepcion['cantidad']).' y el sistema tiene '.number_format($total).'.';
        }

        if (! $this->convenio->usa_calibres || ! $completa || ! $this->resuelta($recepcion)) {
            return $lineas;
        }

        $archivo = array_column($this->renglonesPorCalibre($recepcion), 'cantidad', 'calibre_id');
        $sistema = $registrada->renglones->mapWithKeys(fn ($r) => [$r->calibre_id => $this->numero($r->cantidad)])->all();
        // En el orden de los calibres del convenio.
        foreach (array_keys($this->nombres + $sistema) as $id) {
            $trae = $archivo[$id] ?? 0;
            $tiene = $sistema[$id] ?? 0;
            if ($trae != $tiene) {
                $nombre = $this->nombres[$id] ?? "Calibre #{$id}";
                $lineas[] = "{$nombre}: el archivo trae ".$this->cajas($trae).' y el sistema tiene '.number_format($tiene).'.';
            }
        }

        return $lineas;
    }

    private function cajas(int|float $cantidad): string
    {
        return number_format($cantidad).($cantidad == 1 ? ' caja' : ' cajas');
    }

    /** Las piezas son enteras: «5600.00» sale como 5600. */
    private function numero(mixed $decimal): int|float
    {
        $numero = (float) $decimal;

        return $numero == floor($numero) ? (int) $numero : $numero;
    }

    /** PrecioVigente sobre los precios ya cargados del convenio, sin consultar la base. */
    private function preciosEnMemoria(): PrecioVigente
    {
        return new class extends PrecioVigente
        {
            protected function precios(Convenio $convenio): Collection
            {
                return $convenio->precios;
            }
        };
    }
}
