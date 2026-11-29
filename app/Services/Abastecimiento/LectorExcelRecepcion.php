<?php

namespace App\Services\Abastecimiento;

use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Shared\Date as FechaExcel;

/**
 * Lee el Excel (o CSV) que exporta el sistema de recepción, para importarlo a un convenio.
 * Solo lee: no valida el negocio ni guarda nada; todos los valores salen como texto
 * recortado (o null). Las fechas de texto vienen en formato estadounidense (mes/día/año).
 */
class LectorExcelRecepcion
{
    use LeeHojaDeCalculo;

    public const MAX_FILAS = 5000;

    /** Filas (desde la 1) y columnas (A..Z) que se cargan en memoria; ver LectorRecepciones::FILAS_CARGADAS. */
    private const FILAS_CARGADAS = self::MAX_FILAS + 100;

    private const COLUMNAS_CARGADAS = 26;

    /** El único `Transaction Type` que es una recepción de productor. */
    private const TIPO_RECEPCION = 'GWR';

    /** Campo => [encabezado del sistema de recepción, alias normalizados, obligatorio]. */
    private const COLUMNAS = [
        'fecha' => ['Transaction Date', ['transaction date'], true],
        'tipo' => ['Transaction Type', ['transaction type'], false],
        'productor' => ['Grower Name', ['grower name'], true],
        'producto' => ['Commodity Name', ['commodity name'], true],
        'variedad' => ['Variety Name', ['variety name'], true],
        'calibre' => ['Size Name', ['size name'], false],
        'cantidad' => ['Qty', ['qty'], true],
        'documento' => ['Tag Document', ['tag document'], false],
    ];

    /**
     * `filas` trae solo las recepciones (`Transaction Type` = GWR; todas si no existe la columna) y
     * `ignoradas_tipo` cuántas se dejaron fuera por su tipo. `fila` es el número real del renglón en el
     * Excel. Una fecha ilegible queda `null` y `fecha_original` trae el texto que venía.
     *
     * @return array{filas: list<array{fila: int, fecha: ?string, fecha_original: ?string, productor: ?string, producto: ?string, variedad: ?string, calibre: ?string, cantidad: ?string, documento: ?string}>, ignoradas_tipo: int, tiene_calibre: bool}
     */
    public function leer(UploadedFile $archivo): array
    {
        [$libro, $totalFilas, $lector] = $this->abrir($archivo);
        $hoja = $libro->getSheet(0);
        $celdas = $this->celdasPorFila($hoja);
        [$columnas, $filaEncabezado] = $this->columnas($celdas);

        $faltan = [];
        foreach (self::COLUMNAS as $campo => [$titulo, , $obligatoria]) {
            if ($obligatoria && ! isset($columnas[$campo])) {
                $faltan[] = $titulo;
            }
        }
        if ($faltan !== []) {
            throw $this->error('Faltan columnas obligatorias en la hoja «'.$hoja->getTitle().'»: '.implode(', ', $faltan).'. Sube el Excel del sistema de recepción con sus encabezados.');
        }

        $demasiadas = 'El archivo tiene más de '.self::MAX_FILAS.' filas con datos. Divídelo en partes.';
        if ($totalFilas > self::FILAS_CARGADAS && $this->hayDatosMasAbajo($lector, $archivo, $hoja->getTitle(), $columnas['productor'])) {
            throw $this->error($demasiadas);
        }

        $filas = [];
        $conDatos = 0;
        $ignoradas = 0;
        foreach ($celdas as $numero => $delRenglon) {
            if ($numero <= $filaEncabezado) {
                continue;
            }
            $crudo = [];
            foreach (array_keys(self::COLUMNAS) as $campo) {
                $celda = isset($columnas[$campo]) ? ($delRenglon[$columnas[$campo]] ?? null) : null;
                $crudo[$campo] = $celda ? $this->valor($celda) : null;
            }
            $textos = array_map(fn ($v) => $this->texto($v), $crudo);
            if (array_filter($textos, fn (?string $t) => $t !== null) === []) {
                continue;
            }
            // El máximo cuenta toda fila con datos, también las que se ignoran por su tipo.
            if (++$conDatos > self::MAX_FILAS) {
                throw $this->error($demasiadas);
            }
            if (isset($columnas['tipo']) && mb_strtoupper((string) $textos['tipo']) !== self::TIPO_RECEPCION) {
                $ignoradas++;

                continue;
            }

            $fecha = $this->fecha($crudo['fecha']);
            $filas[] = [
                'fila' => $numero,
                'fecha' => $fecha,
                'fecha_original' => $fecha === null ? $textos['fecha'] : null,
                'productor' => $textos['productor'],
                'producto' => $textos['producto'],
                'variedad' => $textos['variedad'],
                'calibre' => $textos['calibre'],
                'cantidad' => $textos['cantidad'],
                'documento' => $textos['documento'],
            ];
        }

        if ($conDatos === 0) {
            throw $this->error('El archivo no tiene filas con datos debajo de los encabezados.');
        }

        return ['filas' => $filas, 'ignoradas_tipo' => $ignoradas, 'tiene_calibre' => isset($columnas['calibre'])];
    }

    /**
     * Siempre la primera hoja del libro.
     *
     * @param  array<int, array<string, mixed>>  $hojas  resultado de `listWorksheetInfo`
     * @return array{worksheetName: string, totalRows: int}|null
     */
    private function nombreDeHoja(array $hojas): ?array
    {
        $primera = $hojas[0] ?? null;

        return $primera === null ? null : ['worksheetName' => (string) $primera['worksheetName'], 'totalRows' => (int) ($primera['totalRows'] ?? 0)];
    }

    /** Fecha de Excel (número de serie), objeto o texto (11/5/2026 = 5 de noviembre, o 2026-11-05) → Y-m-d, o null. */
    private function fecha(mixed $valor): ?string
    {
        if ($valor instanceof \DateTimeInterface) {
            return $valor->format('Y-m-d');
        }
        if (is_int($valor) || is_float($valor) || (is_string($valor) && is_numeric(trim($valor)))) {
            $serie = (float) $valor;

            return $serie >= 20000 && $serie < 80000 ? FechaExcel::excelToDateTimeObject($serie)->format('Y-m-d') : null;
        }

        $texto = $this->texto($valor);
        if ($texto === null) {
            return null;
        }
        // m/d/aaaa (mes primero) e ISO con hora opcional (se ignora la hora).
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $texto, $m)) {
            [$mes, $dia, $anio] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('#^(\d{4})-(\d{1,2})-(\d{1,2})(?:[ T].*)?$#', $texto, $m)) {
            [$anio, $mes, $dia] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            return null;
        }

        return checkdate($mes, $dia, $anio) ? sprintf('%04d-%02d-%02d', $anio, $mes, $dia) : null;
    }
}
