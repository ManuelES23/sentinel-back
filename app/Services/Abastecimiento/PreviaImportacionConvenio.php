<?php

namespace App\Services\Abastecimiento;

use App\Models\Abastecimiento\Convenio;
use App\Models\Abastecimiento\Recepcion;
use App\Models\Abastecimiento\TipoCarga;
use Illuminate\Validation\ValidationException;

/**
 * Vista previa de la importación del Excel de recepción a UN convenio. No escribe nada.
 * Reparte el trabajo: FilasImportacion (cada renglón), GruposImportacion (qué es del convenio),
 * OtrosConveniosImportacion (filas de otro convenio), CalibresImportacion (emparejar calibres) y
 * RecepcionesImportacion (agrupar y validar).
 * El número de consultas no depende de cuántas filas o recepciones traiga el archivo.
 */
class PreviaImportacionConvenio
{
    public const MENSAJE_KG = 'Este convenio se paga por kilo y el Excel no trae kilos; captura sus recepciones a mano.';

    public const MENSAJE_SIN_CALIBRE = 'Faltan columnas obligatorias: Size Name.';

    /** Avisos que se listan uno por uno de cada tipo; el resto se resume en una línea. */
    private const MAX_AVISOS = 5;

    public function __construct(
        private EquivalenciasImportacion $equivalencias,
        private OtrosConveniosImportacion $otrosConvenios,
    ) {}

    /**
     * @param  array{filas: list<array<string, mixed>>, ignoradas_tipo: int, tiene_calibre: bool}  $lectura  de LectorExcelRecepcion::leer
     * @param  array{grupos: ?list<string>, corregir?: list<string>, calibres: array<array-key, int>, tipo_carga_id: ?int}  $elecciones  ya validadas de forma
     * @return array<string, mixed> el `data` de la vista previa más `_nuevas` y `_equivalencias`, que es lo que
     *         guarda el importador y no se responde al cliente
     */
    public function armar(Convenio $convenio, array $lectura, array $elecciones): array
    {
        if ($convenio->unidad === 'kg') {
            throw ValidationException::withMessages(['convenio' => self::MENSAJE_KG]);
        }
        $usaCalibres = (bool) $convenio->usa_calibres;
        if ($usaCalibres && ! $lectura['tiene_calibre']) {
            throw ValidationException::withMessages(['archivo' => self::MENSAJE_SIN_CALIBRE]);
        }

        $convenio->load(['precios', 'calibres.calibre']);
        // calibre_id => nombre, en el orden del catálogo.
        $pactados = ! $usaCalibres ? [] : $convenio->calibres
            ->sortBy([fn ($a, $b) => ($a->calibre?->orden ?? 0) <=> ($b->calibre?->orden ?? 0), ['calibre_id', 'asc']])
            ->mapWithKeys(fn ($c) => [$c->calibre_id => $c->calibre?->nombre ?? "Calibre #{$c->calibre_id}"])
            ->all();
        $guardadas = $this->equivalencias->cargar($convenio->enterprise_id);

        $filas = FilasImportacion::preparar($lectura['filas'], $usaCalibres);
        $grupos = (new GruposImportacion($convenio, $guardadas))
            ->armar($filas, $elecciones['grupos'] ?? null, $elecciones['corregir'] ?? []);
        // Las filas marcadas fuera de la vigencia que otro convenio cubre se apartan: son de allá (§6.5).
        $otros = $this->otrosConvenios->buscar($convenio, $filas, $grupos['resueltos'], $grupos['marcados']);
        $incluidas = array_values(array_filter(
            $filas,
            fn (array $f) => isset($grupos['marcados'][$f['grupo']]) && ! isset($otros['apartadas'][$f['fila']]),
        ));

        // En un convenio sin calibres no hay nada que emparejar (y cualquier elección es ajena a él).
        $calibres = (new CalibresImportacion($convenio->variedad_id, $pactados, $guardadas['calibre'][$convenio->variedad_id] ?? []))
            ->armar($usaCalibres ? $incluidas : [], $elecciones['calibres'] ?? []);

        $tipos = $this->tiposDeCarga($convenio, $incluidas);
        $tipo = $this->tipoElegido($tipos, $elecciones['tipo_carga_id'] ?? null);

        // Sin ningún tipo posible se valida con 0, para que cada recepción diga por qué (fecha o precio).
        $armador = new RecepcionesImportacion($convenio, $calibres['ids'], $pactados, $tipos === [] ? 0 : $tipo);
        $recepciones = $armador->armar($incluidas);

        $erroresFilas = array_values(array_map(
            fn (array $f) => ['fila' => $f['fila'], 'errores' => $f['errores']],
            array_filter($incluidas, fn (array $f) => $f['errores'] !== []),
        ));
        $nuevas = array_values(array_filter($recepciones, fn (array $r) => $r['estado'] === 'nueva'));
        $porEstado = array_count_values(array_column($recepciones, 'estado'));

        $resumen = [
            'filas' => count($filas) + $lectura['ignoradas_tipo'],
            'ignoradas_tipo' => $lectura['ignoradas_tipo'],
            // Todo grupo sin marcar (de otro o sin reconocer) y las filas apartadas a otro convenio.
            'ignoradas_otro' => count($filas) - count($incluidas),
            // Filas distintas que salen en `otros_convenios` (una fila cubierta por dos cuenta una vez).
            'en_otro_convenio' => $otros['en_otro_convenio'],
            // Filas de grupos marcados que se apartaron a otro convenio (ya cuentan en `ignoradas_otro`).
            'apartadas' => count($otros['apartadas']),
            'incluidas' => count($incluidas),
            'nuevas' => count($nuevas),
            'ya_registradas' => $porEstado['ya_registrada'] ?? 0,
            'con_error' => $porEstado['error'] ?? 0,
            'calibres_pendientes' => count(array_filter($calibres['calibres'], fn (array $c) => $c['calibre_id'] === null)),
            'cajas_nuevas' => array_sum(array_column($nuevas, 'cantidad')),
        ];
        $pendientes = $this->pendientes($resumen, $tipos, $tipo, $erroresFilas !== []);

        return [
            'convenio' => ['id' => $convenio->id, 'folio' => $convenio->folio, 'usa_calibres' => $usaCalibres],
            'grupos' => $grupos['grupos'],
            'calibres' => $calibres['calibres'],
            'opciones_calibre' => array_map(
                fn (int $id, string $nombre) => ['id' => $id, 'nombre' => $nombre],
                array_keys($pactados),
                array_values($pactados),
            ),
            'tipos_carga' => $tipos,
            'tipo_carga_id' => $tipo,
            'recepciones' => $recepciones,
            'errores_filas' => $erroresFilas,
            'otros_convenios' => $otros['otros_convenios'],
            'resumen' => $resumen,
            'advertencias' => array_merge(
                $this->cambiosDeEmparejamiento($grupos['grupos'], $grupos['antes']),
                $this->registradasEnOtroConvenio($convenio, array_filter(
                    $incluidas,
                    fn (array $f) => isset($grupos['antes'][$f['grupo']]),
                )),
                $this->advertencias($lectura['ignoradas_tipo'], $incluidas),
                $nuevas === [] ? [] : $this->avisoRezaga($convenio),
                $this->documentosPartidos($filas, $grupos['grupos'], $incluidas),
                $this->posiblesDuplicados($armador->capturadasSinCasar($recepciones)),
            ),
            'pendientes' => $pendientes,
            // Cada condición que lo impide deja su pendiente.
            'puede_importar' => $pendientes === [],
            '_nuevas' => $tipo === null ? [] : array_values(array_map(
                fn (array $r) => [
                    'fecha' => $r['fecha'],
                    'ticket' => $r['ticket'],
                    'cantidad' => $r['cantidad'],
                    'renglones' => $armador->renglonesPorCalibre($r),
                    'tipo_carga_id' => $tipo,
                ],
                array_filter($nuevas, fn (array $r) => $armador->resuelta($r)),
            )),
            '_equivalencias' => array_merge($grupos['equivalencias'], $calibres['equivalencias']),
        ];
    }

    /**
     * Tipos de carga con algún precio del convenio vigente a la última fecha del archivo (todos los
     * del convenio si ninguna fila incluida trae fecha).
     *
     * @return list<array{id: int, nombre: string}>
     */
    private function tiposDeCarga(Convenio $convenio, array $incluidas): array
    {
        $fechas = array_filter(array_column($incluidas, 'fecha'));
        $ultima = $fechas === [] ? null : max($fechas);

        $ids = $convenio->precios
            ->filter(fn ($p) => $ultima === null || $p->vigencia_inicio->format('Y-m-d') <= $ultima)
            ->pluck('tipo_carga_id')->unique()->sort()->values()->all();

        // También los dados de baja: el convenio los sigue pactando.
        return TipoCarga::withTrashed()->whereIn('id', $ids)->orderBy('id')->get(['id', 'nombre'])
            ->map(fn (TipoCarga $t) => ['id' => (int) $t->id, 'nombre' => $t->nombre])
            ->all();
    }

    /** Con un solo tipo, ese; con varios, el elegido o nulo. */
    private function tipoElegido(array $tipos, ?int $elegido): ?int
    {
        $ids = array_column($tipos, 'id');
        if ($elegido !== null && ! in_array($elegido, $ids, true)) {
            throw ValidationException::withMessages([
                'elecciones.tipo_carga_id' => 'El tipo de carga elegido no tiene precio en el convenio para las fechas del archivo.',
            ]);
        }

        return $elegido ?? (count($ids) === 1 ? $ids[0] : null);
    }

    /** @return list<string> lo que falta para poder importar */
    private function pendientes(array $resumen, array $tipos, ?int $tipo, bool $hayFilasMalas): array
    {
        $pendientes = [];
        $calibres = $resumen['calibres_pendientes'];
        if ($calibres > 0) {
            $pendientes[] = "Empareja {$calibres} ".($calibres === 1 ? 'calibre' : 'calibres').' del Excel.';
        }
        if ($tipo === null) {
            $pendientes[] = $tipos === []
                ? 'El convenio no tiene precio vigente para las fechas del archivo.'
                : 'Elige el tipo de carga.';
        }
        if ($hayFilasMalas || $resumen['con_error'] > 0) {
            $pendientes[] = 'Corrige los errores del archivo.';
        }
        if ($resumen['nuevas'] === 0 && $resumen['con_error'] === 0) {
            $pendientes[] = 'No hay recepciones nuevas en el archivo.';
        }

        return $pendientes;
    }

    /** @return list<string> */
    private function advertencias(int $ignoradasTipo, array $incluidas): array
    {
        $advertencias = [];
        if ($ignoradasTipo > 0) {
            $advertencias[] = $ignoradasTipo === 1
                ? '1 fila no es recepción y se ignora.'
                : "{$ignoradasTipo} filas no son recepción y se ignoran.";
        }
        $sinDocumento = count(array_filter(
            $incluidas,
            fn (array $f) => ! $f['documento_roto'] && $f['ticket_clave'] === null,
        ));
        if ($sinDocumento > 0) {
            $advertencias[] = ($sinDocumento === 1 ? '1 fila no trae documento: se agrupa' : "{$sinDocumento} filas no traen documento: se agrupan")
                .' por fecha y sin él no se puede detectar si el mismo archivo ya se importó antes.';
        }

        return $advertencias;
    }

    /**
     * Un aviso por grupo corregido: qué emparejamiento se sobrescribe al importar.
     *
     * @param  array<string, list<string>>  $antes  clave del grupo corregido => con quién estaba emparejado
     * @return list<string>
     */
    private function cambiosDeEmparejamiento(array $grupos, array $antes): array
    {
        $avisos = [];
        foreach ($grupos as $grupo) {
            if (! $grupo['corregir']) {
                continue;
            }
            $nombre = implode(' · ', array_map(
                fn (string $campo) => ValidadorImportacionRecepciones::corto($grupo[$campo]),
                ['productor', 'producto', 'variedad'],
            ));
            $avisos[] = "Al importar se cambia el emparejamiento de «{$nombre}» (antes: "
                .implode(', ', $antes[$grupo['clave']]).'). Se usará en los siguientes archivos.';
        }

        return $this->topar($avisos, fn (int $resto) => 'Y '
            .($resto === 1 ? '1 grupo más cambia' : "{$resto} grupos más cambian").' su emparejamiento al importar.');
    }

    /**
     * Documentos de los grupos corregidos que ya están en otro convenio de la empresa: ahí pudo quedar
     * lo que se importó mal. Solo informa. Una consulta, y ninguna sin grupos corregidos.
     *
     * @param  array<int, array<string, mixed>>  $filas  filas de los grupos corregidos
     * @return list<string>
     */
    private function registradasEnOtroConvenio(Convenio $convenio, array $filas): array
    {
        // ticket normalizado => como lo escribe el archivo, en el orden en que aparece.
        $documentos = [];
        foreach ($filas as $f) {
            if ($f['ticket_clave'] !== null) {
                $documentos[$f['ticket_clave']] ??= $f['ticket'];
            }
        }
        if ($documentos === []) {
            return [];
        }

        $registradas = [];
        // El ticket se compara en PHP (`normalizarTicket`): se recorren sin hidratar modelos.
        Recepcion::deEmpresa($convenio->enterprise_id)
            ->join('abs_convenios', 'abs_convenios.id', '=', 'abs_recepciones.convenio_id')
            ->whereNull('abs_convenios.deleted_at')
            ->where('abs_recepciones.convenio_id', '!=', $convenio->id)
            ->whereNotNull('abs_recepciones.ticket_proveedor')
            ->orderBy('abs_recepciones.id')
            ->toBase()
            ->select(['abs_recepciones.folio', 'abs_recepciones.ticket_proveedor', 'abs_convenios.folio as convenio'])
            ->cursor()
            ->each(function (object $r) use ($documentos, &$registradas) {
                $clave = ValidadorImportacionRecepciones::normalizarTicket($r->ticket_proveedor);
                if (isset($documentos[$clave])) {
                    $registradas[$clave][] = $r;
                }
            });

        $avisos = [];
        foreach ($documentos as $clave => $documento) {
            foreach ($registradas[$clave] ?? [] as $r) {
                $avisos[] = 'El documento '.ValidadorImportacionRecepciones::corto($documento)
                    ." ya está registrado en el convenio {$r->convenio} (recepción {$r->folio}): si fue un error, revísala allá.";
            }
        }

        return $this->topar($avisos, fn (int $resto) => 'Y '.($resto === 1
            ? '1 recepción más con estos documentos en otros convenios: revísala allá.'
            : "{$resto} recepciones más con estos documentos en otros convenios: revísalas allá."));
    }

    /** @return list<string> el Excel no trae kilos ni rezaga, y con rezaga pactada hacen falta para pagar */
    private function avisoRezaga(Convenio $convenio): array
    {
        $porcentaje = (float) $convenio->porcentaje_rezaga;
        if ($porcentaje <= 0) {
            return [];
        }
        // «3.00» sale como 3 y «2.50» como 2.5.
        $texto = rtrim(rtrim(number_format($porcentaje, 2, '.', ''), '0'), '.');

        return ["Las recepciones se importan sin kilos ni rezaga: este convenio acepta {$texto} % de rezaga"
            .' y no se podrán pagar ni liquidar hasta capturarlos en cada una.'];
    }

    /**
     * Documentos que entran incompletos: parte de sus filas está en un grupo sin reconocer que no se
     * marcó. Los grupos de otro no cuentan: un documento compartido con ellos puede ser legítimo.
     *
     * @return list<string>
     */
    private function documentosPartidos(array $filas, array $grupos, array $incluidas): array
    {
        $sinMarcar = [];
        foreach ($grupos as $grupo) {
            if (! $grupo['marcado'] && $grupo['estado'] === 'sin_reconocer') {
                $sinMarcar[$grupo['clave']] = true;
            }
        }
        $fuera = [];
        foreach ($filas as $f) {
            if (isset($sinMarcar[$f['grupo']]) && $f['ticket_clave'] !== null) {
                $fuera[$f['ticket_clave']] = ($fuera[$f['ticket_clave']] ?? 0) + 1;
            }
        }

        // En el orden en que entran y con el texto del documento que entra.
        $avisos = [];
        foreach ($incluidas as $f) {
            $clave = $f['ticket_clave'];
            if ($clave === null || ! isset($fuera[$clave])) {
                continue;
            }
            $cuantas = $fuera[$clave] === 1 ? '1 fila' : "{$fuera[$clave]} filas";
            $avisos[$clave] ??= 'El documento '.ValidadorImportacionRecepciones::corto($f['ticket'])
                ." también trae {$cuantas} de grupos no marcados.";
        }

        return $this->topar(array_values($avisos), fn (int $resto) => 'Y '
            .($resto === 1 ? '1 documento' : "{$resto} documentos").' más con filas de grupos no marcados.');
    }

    /**
     * Lo ya capturado en las fechas de las nuevas sin un documento del archivo que lo case (capturas a
     * mano o sin ticket): puede ser lo mismo que se está por importar.
     *
     * @param  array<string, list<array{folio: string, sin_ticket: bool}>>  $capturadas  por fecha
     * @return list<string>
     */
    private function posiblesDuplicados(array $capturadas): array
    {
        $avisos = [];
        foreach ($capturadas as $fecha => $delDia) {
            $folios = implode(', ', array_map(
                fn (array $r) => $r['folio'].($r['sin_ticket'] ? ' sin ticket' : ''),
                $delDia,
            ));
            $avisos[] = 'El convenio ya tiene recepciones el '.ReglasRecepcion::corta($fecha)
                ." ({$folios}): revisa que no se dupliquen.";
        }

        return $this->topar($avisos, fn (int $resto) => 'Y '.($resto === 1 ? '1 fecha' : "{$resto} fechas")
            .' más con recepciones ya capturadas: revisa que no se dupliquen.');
    }

    /**
     * @param  list<string>  $avisos
     * @param  callable(int): string  $resumen  la línea por los que no caben
     * @return list<string>
     */
    private function topar(array $avisos, callable $resumen): array
    {
        $resto = count($avisos) - self::MAX_AVISOS;

        return $resto <= 0 ? $avisos : [...array_slice($avisos, 0, self::MAX_AVISOS), $resumen($resto)];
    }
}
