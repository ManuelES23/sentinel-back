<?php

namespace Tests\Feature\Abastecimiento;

use App\Services\Abastecimiento\LectorExcelRecepcion;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Concerns\CreatesAbastecimientoFixtures;
use Tests\TestCase;

/** Lector del Excel del sistema de recepción (el que se importa por convenio). */
class LectorExcelRecepcionTest extends TestCase
{
    use CreatesAbastecimientoFixtures;

    private const ENCABEZADOS = [
        'Transaction Date', 'Transaction Type', 'Grower Name', 'Commodity Name', 'Pack Style Name',
        'Label Name', 'Size Name', 'Qty', 'Tag Document', 'Variety Name',
    ];

    /** Renglón en el orden de ENCABEZADOS; las llaves de `$over` son las posiciones que cambian. */
    private function renglon(array $over = []): array
    {
        return array_replace([
            46331, 'GWR', 'Grupo Tavari S.A.C', 'Mangoes', '252open Top Box',
            'Generic', '10´s', 40, 'TAV-001-FL', 'Kent',
        ], $over);
    }

    private function leer(array $filas, ?array $encabezados = null): array
    {
        return $this->leerArchivo($this->crearXlsx($filas, $encabezados ?? self::ENCABEZADOS));
    }

    private function leerArchivo(UploadedFile $archivo): array
    {
        return (new LectorExcelRecepcion())->leer($archivo);
    }

    private function mensajeDe(callable $accion): string
    {
        try {
            $accion();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('archivo', $e->errors());

            return $e->errors()['archivo'][0];
        }
        $this->fail('Se esperaba una ValidationException en «archivo».');
    }

    public function test_lee_el_formato_del_sistema_de_recepcion(): void
    {
        $r = $this->leer([
            $this->renglon(),
            $this->renglon([0 => 46332, 2 => '  Splendid Farms SPR de RL ', 3 => 'Corn', 4 => '40 ', 6 => '48`s', 7 => 285, 8 => 1124, 9 => 'Yellow']),
        ]);

        $this->assertSame([
            'filas' => [
                ['fila' => 2, 'fecha' => '2026-11-05', 'fecha_original' => null, 'productor' => 'Grupo Tavari S.A.C',
                    'producto' => 'Mangoes', 'variedad' => 'Kent', 'calibre' => '10´s', 'cantidad' => '40', 'documento' => 'TAV-001-FL'],
                ['fila' => 3, 'fecha' => '2026-11-06', 'fecha_original' => null, 'productor' => 'Splendid Farms SPR de RL',
                    'producto' => 'Corn', 'variedad' => 'Yellow', 'calibre' => '48`s', 'cantidad' => '285', 'documento' => '1124'],
            ],
            'ignoradas_tipo' => 0,
            'tiene_calibre' => true,
        ], $r);
    }

    public function test_los_campos_en_blanco_quedan_nulos_y_la_cantidad_sale_sin_validar(): void
    {
        $filas = $this->leer([
            $this->renglon([0 => null, 2 => '   ', 6 => null, 7 => 'cuarenta', 8 => null]),
            $this->renglon([7 => 10.5]),
        ])['filas'];

        $this->assertNull($filas[0]['fecha']);
        $this->assertNull($filas[0]['fecha_original']);
        $this->assertNull($filas[0]['productor']);
        $this->assertNull($filas[0]['calibre']);
        $this->assertNull($filas[0]['documento']);
        $this->assertSame('cuarenta', $filas[0]['cantidad']);
        $this->assertSame('10.5', $filas[1]['cantidad']);
    }

    public function test_fecha_de_texto_es_mes_dia_anio(): void
    {
        $textos = ['11/5/2026', '11/05/2026', '1/12/2026', '2026-11-06', '2026-11-06 00:00:00', '46331'];
        $filas = $this->leer(array_map(fn (string $f) => $this->renglon([0 => $f]), $textos))['filas'];

        $this->assertSame(
            ['2026-11-05', '2026-11-05', '2026-01-12', '2026-11-06', '2026-11-06', '2026-11-05'],
            array_column($filas, 'fecha'),
        );
        $this->assertSame([null, null, null, null, null, null], array_column($filas, 'fecha_original'));
    }

    public function test_una_fecha_ilegible_queda_nula_con_el_texto_original(): void
    {
        $textos = ['13/45/2026', '25/11/2026', '2/29/2026', '2026-13-01', '11-05-2026', '11/5/26', 'ayer'];
        $filas = $this->leer(array_map(fn (string $f) => $this->renglon([0 => $f]), $textos))['filas'];

        $this->assertSame(array_fill(0, count($textos), null), array_column($filas, 'fecha'));
        $this->assertSame($textos, array_column($filas, 'fecha_original'));
    }

    public function test_un_csv_tambien_lee_la_fecha_como_mes_dia_anio(): void
    {
        $ruta = tempnam(sys_get_temp_dir(), 'csv').'.csv';
        file_put_contents($ruta, implode("\n", [
            implode(',', self::ENCABEZADOS),
            '11/5/2026,GWR,Grupo Tavari S.A.C,Mangoes,252open Top Box,Generic,10\'s,40,TAV-001-FL,Kent',
        ])."\n");
        $this->beforeApplicationDestroyed(fn () => @unlink($ruta));

        $fila = $this->leerArchivo(new UploadedFile($ruta, 'recepcion.csv', null, null, true))['filas'][0];

        $this->assertSame('2026-11-05', $fila['fecha']);
        $this->assertSame("10's", $fila['calibre']);
        $this->assertSame('40', $fila['cantidad']);
    }

    public function test_solo_cuenta_gwr_y_reporta_las_ignoradas(): void
    {
        $r = $this->leer([
            $this->renglon(),
            $this->renglon([1 => 'ADJ']),
            $this->renglon([1 => ' gwr ']),
            $this->renglon([1 => 'ADJ']),
            $this->renglon([1 => 'GWR']),
        ]);

        $this->assertSame([2, 4, 6], array_column($r['filas'], 'fila'));
        $this->assertSame(2, $r['ignoradas_tipo']);

        // Con la columna presente, una fila sin tipo tampoco es una recepción.
        $sinTipo = $this->leer([$this->renglon(), $this->renglon([1 => null])]);
        $this->assertCount(1, $sinTipo['filas']);
        $this->assertSame(1, $sinTipo['ignoradas_tipo']);
    }

    public function test_si_ninguna_fila_es_gwr_no_es_error_y_se_cuentan(): void
    {
        $r = $this->leer([$this->renglon([1 => 'ADJ']), $this->renglon([1 => 'SHP'])]);

        $this->assertSame([], $r['filas']);
        $this->assertSame(2, $r['ignoradas_tipo']);
    }

    public function test_sin_la_columna_de_tipo_todas_las_filas_cuentan(): void
    {
        $r = $this->leer(
            [[46331, 'Grupo Tavari S.A.C', 'Mangoes', 'Kent', 40], [46332, 'Otro', 'Mangoes', 'Kent', 5]],
            ['Transaction Date', 'Grower Name', 'Commodity Name', 'Variety Name', 'Qty'],
        );

        $this->assertCount(2, $r['filas']);
        $this->assertSame(0, $r['ignoradas_tipo']);
        $this->assertNull($r['filas'][0]['documento']);
    }

    public function test_encabezados_sin_importar_mayusculas_espacios_ni_fila(): void
    {
        $r = $this->leer([
            [],
            ['  grower name', 'QTY', ' transaction   DATE ', 'commodity name', 'VARIETY NAME', 'size name', 'tag document', 'Transaction type'],
            ['Grupo Tavari S.A.C', 40, 46331, 'Mangoes', 'Kent', '10´s', 'TAV-001-FL', 'GWR'],
            [],
            ['  ', null, null, '', null, null, null, null],
            ['Otro productor', 5, 46332, 'Mangoes', 'Kent', '12´s', 'TAV-002-FL', 'GWR'],
        ], []);

        $this->assertSame([4, 7], array_column($r['filas'], 'fila'));
        $this->assertSame(['40', '5'], array_column($r['filas'], 'cantidad'));
        $this->assertSame(['TAV-001-FL', 'TAV-002-FL'], array_column($r['filas'], 'documento'));
        $this->assertSame(0, $r['ignoradas_tipo']);
    }

    public function test_lee_la_primera_hoja_del_libro(): void
    {
        $libro = new Spreadsheet();
        $libro->getActiveSheet()->setTitle('Table')->fromArray([self::ENCABEZADOS, $this->renglon()]);
        $libro->createSheet()->setTitle('Recepciones')->fromArray([self::ENCABEZADOS, $this->renglon([2 => 'Otro'])]);
        $libro->setActiveSheetIndex(1);
        $ruta = tempnam(sys_get_temp_dir(), 'xlsx').'.xlsx';
        (new Xlsx($libro))->save($ruta);
        $this->beforeApplicationDestroyed(fn () => @unlink($ruta));

        $filas = $this->leerArchivo(new UploadedFile($ruta, 'Libro2.xlsx', null, null, true))['filas'];

        $this->assertSame(['Grupo Tavari S.A.C'], array_column($filas, 'productor'));
    }

    public function test_faltan_columnas_obligatorias(): void
    {
        $mensaje = $this->mensajeDe(fn () => $this->leer(
            [[46331, 'Mangoes', 'Kent']],
            ['Transaction Date', 'Commodity Name', 'Variety Name'],
        ));

        $this->assertStringContainsString('Grower Name, Qty', $mensaje);
        $this->assertStringNotContainsString('Size Name', $mensaje);
        $this->assertStringNotContainsString('Transaction Type', $mensaje);

        $todas = $this->mensajeDe(fn () => $this->leer([['x']], ['Algo']));
        $this->assertStringContainsString('Transaction Date, Grower Name, Commodity Name, Variety Name, Qty', $todas);
    }

    public function test_sin_columna_de_calibre(): void
    {
        $r = $this->leer(
            [[46331, 'Grupo Tavari S.A.C', 'Mangoes', 'Kent', 40]],
            ['Transaction Date', 'Grower Name', 'Commodity Name', 'Variety Name', 'Qty'],
        );

        $this->assertFalse($r['tiene_calibre']);
        $this->assertNull($r['filas'][0]['calibre']);
    }

    public function test_se_leen_hasta_5000_filas(): void
    {
        $this->assertSame(5000, LectorExcelRecepcion::MAX_FILAS);

        $r = $this->leer(array_fill(0, LectorExcelRecepcion::MAX_FILAS, $this->renglon()));

        $this->assertCount(5000, $r['filas']);
        $this->assertSame(5001, $r['filas'][4999]['fila']);
    }

    public function test_mas_de_5000_filas_se_rechaza(): void
    {
        $mensaje = $this->mensajeDe(fn () => $this->leer(
            array_fill(0, LectorExcelRecepcion::MAX_FILAS + 1, $this->renglon()),
        ));

        $this->assertStringContainsString('5000', $mensaje);
    }

    public function test_las_filas_ignoradas_por_tipo_tambien_cuentan_para_el_maximo(): void
    {
        $filas = array_fill(0, LectorExcelRecepcion::MAX_FILAS, $this->renglon([1 => 'ADJ']));
        $filas[] = $this->renglon();

        $this->assertStringContainsString('5000', $this->mensajeDe(fn () => $this->leer($filas)));
    }

    public function test_datos_mas_abajo_de_lo_cargado_se_rechazan_y_una_nota_suelta_no(): void
    {
        $lejos = array_merge([$this->renglon()], array_fill(0, 5998, []));

        $mensaje = $this->mensajeDe(fn () => $this->leer(array_merge($lejos, [$this->renglon()])));
        $this->assertStringContainsString('5000', $mensaje);

        // Una nota en otra columna, muy abajo, no es una fila de recepción.
        $nota = array_merge($lejos, [array_merge(array_fill(0, 15, null), ['nota suelta'])]);
        $this->assertSame([2], array_column($this->leer($nota)['filas'], 'fila'));
    }

    public function test_archivo_sin_filas_debajo_de_los_encabezados(): void
    {
        $mensaje = $this->mensajeDe(fn () => $this->leer([]));

        $this->assertStringContainsString('no tiene filas con datos', $mensaje);
    }

    public function test_un_archivo_que_no_es_excel_se_rechaza(): void
    {
        $falso = UploadedFile::fake()->createWithContent('falso.xlsx', "<html><body>no soy un excel</body></html>");

        $this->mensajeDe(fn () => $this->leerArchivo($falso));
    }
}
