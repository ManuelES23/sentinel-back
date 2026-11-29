<?php

namespace App\Services\Abastecimiento;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Reader\IReader;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Throwable;

/**
 * Lectura acotada de un Excel o CSV subido, compartida por los lectores de recepciones.
 * Los errores de formato salen como `ValidationException` en `archivo`.
 *
 * La clase que lo usa define las constantes `FILAS_CARGADAS` (filas, desde la 1, que se cargan en memoria),
 * `COLUMNAS_CARGADAS` (columnas desde la A) y `COLUMNAS` (campo => [encabezado, alias normalizados, ...]).
 */
trait LeeHojaDeCalculo
{
    /**
     * La hoja que se leerá.
     *
     * @param  array<int, array<string, mixed>>  $hojas  resultado de `listWorksheetInfo`
     * @return array{worksheetName: string, totalRows: int}|null
     */
    abstract private function nombreDeHoja(array $hojas): ?array;

    /**
     * Carga solo la hoja elegida, las filas 1..FILAS_CARGADAS y las primeras COLUMNAS_CARGADAS columnas.
     *
     * @return array{0: Spreadsheet, 1: int, 2: IReader} libro, filas que declara la hoja y el lector usado
     */
    private function abrir(UploadedFile $archivo): array
    {
        try {
            // Solo Excel y CSV: nada de autodetectar HTML, XML u otros formatos.
            $tipo = IOFactory::identify($archivo->getRealPath(), [IOFactory::READER_XLSX, IOFactory::READER_XLS, IOFactory::READER_CSV]);
            $lector = IOFactory::createReader($tipo);
            if ($lector instanceof Csv) {
                $lector->setInputEncoding(Csv::GUESS_ENCODING);
            }
            $lector->setReadDataOnly(true);

            // Antes de cargar nada: cuántos renglones declara la hoja elegida (lectura en flujo, sin cargarla).
            $elegida = $this->nombreDeHoja($lector->listWorksheetInfo($archivo->getRealPath()));
            // Solo la hoja elegida: las demás (instrucciones, otros libros de trabajo) no se cargan.
            if ($elegida !== null && ! $lector instanceof Csv) {
                $lector->setLoadSheetsOnly([$elegida['worksheetName']]);
            }
            $lector->setReadFilter($this->filtro(1, self::FILAS_CARGADAS, null));

            return [$lector->load($archivo->getRealPath()), $elegida['totalRows'] ?? 0, $lector];
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable) {
            throw $this->error('No se pudo leer el archivo. Sube un Excel (.xlsx, .xls) o un CSV.');
        }
    }

    /**
     * Filtro de lectura: filas desde..hasta y, si se da una letra, solo esa columna (si no, las primeras
     * COLUMNAS_CARGADAS).
     */
    private function filtro(int $desde, int $hasta, ?string $columna): IReadFilter
    {
        return new class($desde, $hasta, $columna, self::COLUMNAS_CARGADAS) implements IReadFilter
        {
            public function __construct(private int $desde, private int $hasta, private ?string $columna, private int $maxColumnas)
            {
            }

            public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
            {
                if ($row < $this->desde || $row > $this->hasta) {
                    return false;
                }

                return $this->columna !== null
                    ? $columnAddress === $this->columna
                    : Coordinate::columnIndexFromString($columnAddress) <= $this->maxColumnas;
            }
        };
    }

    /**
     * Segunda pasada ligera sobre las filas que no se cargaron: solo la columna indicada (una que todo renglón con
     * datos trae). Hay datos si alguna celda de esa columna, debajo de lo cargado, trae algo (una nota suelta en
     * otra columna no cuenta).
     */
    private function hayDatosMasAbajo(IReader $lector, UploadedFile $archivo, string $hoja, string $columna): bool
    {
        try {
            $lector->setReadFilter($this->filtro(self::FILAS_CARGADAS + 1, PHP_INT_MAX, $columna));
            $libro = $lector->load($archivo->getRealPath());
            $coleccion = ($libro->getSheetByName($hoja) ?? $libro->getSheet(0))->getCellCollection();
            foreach ($coleccion->getCoordinates() as $coordenada) {
                $celda = $coleccion->get($coordenada);
                if ($celda !== null && $this->texto($this->valor($celda)) !== null) {
                    return true;
                }
            }

            return false;
        } catch (Throwable) {
            throw $this->error('No se pudo leer el archivo. Sube un Excel (.xlsx, .xls) o un CSV.');
        }
    }

    /**
     * Celdas que existen en la hoja, agrupadas por número de renglón (ascendente) y por letra
     * de columna. No crea celdas ni recorre renglones vacíos.
     *
     * @return array<int, array<string, Cell>>
     */
    private function celdasPorFila(Worksheet $hoja): array
    {
        $coleccion = $hoja->getCellCollection();
        $porFila = [];
        foreach ($coleccion->getCoordinates() as $coordenada) {
            if (($celda = $coleccion->get($coordenada)) === null) {
                continue;
            }
            [$columna, $fila] = Coordinate::coordinateFromString($coordenada);
            $porFila[(int) $fila][$columna] = $celda;
        }
        ksort($porFila);

        return $porFila;
    }

    /**
     * @param  array<int, array<string, Cell>>  $celdas
     * @return array{0: array<string, string>, 1: int} letra de columna por campo y número de la fila de encabezados
     */
    private function columnas(array $celdas): array
    {
        // El encabezado está en una de las primeras 5 filas; gana la que reconoce más columnas.
        $mejor = [[], 1];
        foreach ($celdas as $fila => $delRenglon) {
            if ($fila > 5) {
                break;
            }
            $encontradas = [];
            foreach ($delRenglon as $columna => $celda) {
                $titulo = self::normalizar((string) $this->valor($celda));
                foreach (self::COLUMNAS as $campo => [, $alias]) {
                    if (! isset($encontradas[$campo]) && in_array($titulo, $alias, true)) {
                        $encontradas[$campo] = $columna;
                    }
                }
            }
            if (count($encontradas) > count($mejor[0])) {
                $mejor = [$encontradas, $fila];
            }
        }

        return $mejor;
    }

    /** Minúsculas, sin acentos y con los espacios colapsados. */
    private static function normalizar(string $texto): string
    {
        return trim(preg_replace('/\s+/u', ' ', mb_strtolower(Str::ascii($texto))));
    }

    /** Valor de la celda; en fórmulas, el que Excel dejó calculado. */
    private function valor(Cell $celda): mixed
    {
        $valor = $celda->getValue();
        if (is_string($valor) && str_starts_with($valor, '=')) {
            return $celda->getOldCalculatedValue();
        }

        return $valor;
    }

    private function texto(mixed $valor): ?string
    {
        if ($valor === null || is_bool($valor)) {
            return null;
        }
        if ($valor instanceof \DateTimeInterface) {
            return $valor->format('Y-m-d');
        }
        if (is_float($valor)) {
            // El ruido binario de Excel (12.100000000000001) no es un dato: se deja en 15 cifras significativas (las
            // que Excel garantiza; 1234567.89 sigue siendo 1234567.89). `%G` no depende del `precision` del php.ini y
            // quita los ceros finales; solo la notación científica (muy grande o muy chico) pasa a decimal fijo.
            $texto = sprintf('%.15G', $valor);
            if (str_contains($texto, 'E')) {
                $texto = rtrim(rtrim(number_format((float) $texto, 10, '.', ''), '0'), '.');
            }

            return in_array($texto, ['', '-0'], true) ? '0' : $texto;
        }
        $texto = trim((string) $valor);

        return $texto === '' ? null : $texto;
    }

    private function error(string $mensaje): ValidationException
    {
        return ValidationException::withMessages(['archivo' => $mensaje]);
    }
}
