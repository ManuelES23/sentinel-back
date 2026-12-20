<?php

namespace Tests\Feature\Combustible;

use App\Models\ActivityLog;
use App\Models\Combustible\CombustibleMovimiento;
use App\Models\CosteoAgricola;
use App\Services\Combustible\ImportadorFacturas;
use App\Services\Combustible\LibroTanque;
use App\Services\Combustible\ReporteTanques;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Concerns\CreatesCombustibleFixtures;
use Tests\TestCase;

/** Importación de facturas de la pipa desde Excel (plan 4, tarea 3). */
class ImportadorFacturasTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCombustibleFixtures;

    /** @var list<string> */
    private array $archivos = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCombustibleFixtures();
    }

    protected function tearDown(): void
    {
        foreach ($this->archivos as $archivo) {
            @unlink($archivo);
        }
        parent::tearDown();
    }

    /**
     * Arma un Excel en memoria y lo guarda en un archivo temporal.
     *
     * @param  list<list<mixed>>  $filas  la primera es el encabezado; un valor ['fecha' => 'Y-m-d'] se guarda como fecha de Excel
     */
    private function excel(array $filas): string
    {
        $hoja = new Spreadsheet();
        $sheet = $hoja->getActiveSheet();
        foreach ($filas as $r => $fila) {
            foreach ($fila as $c => $valor) {
                if (is_array($valor)) {
                    $sheet->setCellValueExplicit([$c + 1, $r + 1], Date::PHPToExcel(new \DateTime($valor['fecha'])), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_NUMERIC);
                    $sheet->getStyle([$c + 1, $r + 1])->getNumberFormat()->setFormatCode('dd/mm/yyyy');
                } elseif ($valor !== null) {
                    $sheet->setCellValueExplicit([$c + 1, $r + 1], $valor, is_string($valor)
                        ? \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING
                        : \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_NUMERIC);
                }
            }
        }
        $ruta = tempnam(sys_get_temp_dir(), 'fac') . '.xlsx';
        (new Xlsx($hoja))->save($ruta);
        $this->archivos[] = $ruta;

        return $ruta;
    }

    /** @return list<list<mixed>> */
    private function tresFacturas(): array
    {
        return [
            ['Fecha', 'Folio', 'Litros', 'Importe', 'Proveedor'],
            ['2026-03-01', 'F-100', 1000, 25000, 'Pemex'],
            ['2026-03-05', 'F-101', 500, 14000, 'Pemex'],
            ['2026-03-10', 'F-102', 2000, 52000, 'Gasolinera X'],
        ];
    }

    private function importar(string $archivo, bool $dryRun = false, $tanque = null): array
    {
        return app(ImportadorFacturas::class)->importar($archivo, $tanque ?? $this->taller, $this->usuario->id, $dryRun);
    }

    public function test_importa_las_facturas_como_rellenos_del_tanque_del_dispensador(): void
    {
        $r = $this->importar($this->excel($this->tresFacturas()));

        $this->assertSame(3, $r['nuevas']);
        $this->assertSame(0, $r['ya_existian']);
        $this->assertSame([], $r['errores']);
        $this->assertSame([], $r['distintas']);

        $rellenos = CombustibleMovimiento::where('tipo', 'relleno')->orderBy('fecha_hora')->get();
        $this->assertCount(3, $rellenos);
        foreach ($rellenos as $m) {
            $this->assertSame($this->taller->id, $m->tanque_id);
            $this->assertSame(CombustibleMovimiento::ORIGEN_IMPORTACION, $m->origen);
            $this->assertSame($this->usuario->id, $m->created_by);
        }
        $primero = $rellenos[0];
        $this->assertSame('F-100', $primero->factura_folio);
        $this->assertSame('Pemex', $primero->proveedor);
        $this->assertSame('2026-03-01 00:00:00', $primero->fecha_hora->format('Y-m-d H:i:s'));
        $this->assertEquals(25.0, $primero->costo_unitario);
        $this->assertEquals(26.0, $rellenos[2]->costo_unitario);

        $this->taller->refresh();
        $this->assertEquals(3500, $this->taller->existencia_litros);
        $this->assertEquals(91000.0, $this->taller->valor_total);
        $this->assertEquals(26.0, $this->taller->costo_promedio);

        $this->assertCount(1, $r['tanques']);
        $this->assertSame('Tanque del taller', $r['tanques'][0]['tanque']);
        $this->assertEquals(3500, $r['tanques'][0]['entradas_litros']);
        $this->assertEquals(0, $r['tanques'][0]['salidas_litros']);
        $this->assertEquals(3500, $r['tanques'][0]['existencia']);
        $this->assertEquals(26.0, $r['tanques'][0]['costo_promedio']);
        $this->assertSame(0, $r['tanques'][0]['negativos']);
    }

    public function test_reimportar_el_mismo_archivo_no_duplica(): void
    {
        $archivo = $this->excel($this->tresFacturas());
        $this->importar($archivo);
        $logs = ActivityLog::count();

        $r = $this->importar($archivo);

        $this->assertSame(0, $r['nuevas']);
        $this->assertSame(3, $r['ya_existian']);
        $this->assertSame([], $r['distintas']);
        $this->assertSame(3, CombustibleMovimiento::count());
        $this->assertSame($logs, ActivityLog::count());
        $this->assertEquals(3500, $this->taller->refresh()->existencia_litros);
    }

    public function test_folio_ya_importado_con_datos_distintos_se_lista_y_no_se_cambia(): void
    {
        $this->importar($this->excel($this->tresFacturas()));

        $cambiado = $this->tresFacturas();
        $cambiado[2][2] = 600;       // F-101: litros distintos
        $cambiado[2][3] = 14500;
        $r = $this->importar($this->excel($cambiado));

        $this->assertSame(0, $r['nuevas']);
        $this->assertSame(2, $r['ya_existian']);
        $this->assertCount(1, $r['distintas']);
        $this->assertSame('F-101', $r['distintas'][0]['folio']);
        $this->assertSame(3, $r['distintas'][0]['fila']);

        $m = CombustibleMovimiento::where('factura_folio', 'F-101')->sole();
        $this->assertEquals(500, $m->litros);
        $this->assertEquals(14000.0, $m->importe);
        $this->assertSame(3, CombustibleMovimiento::count());
    }

    public function test_una_fila_mala_no_escribe_nada_y_las_lista_todas(): void
    {
        $r = $this->importar($this->excel([
            ['Fecha', 'Folio', 'Litros', 'Importe'],
            ['2026-03-01', 'F-1', 1000, 25000],        // fila 2: buena
            ['2026-03-02', 'F-1', 500, 12000],         // fila 3: folio repetido
            ['2026-03-03', 'F-2', 0, 12000],           // fila 4: litros 0
            ['2026-03-04', 'F-3', 'abc', 12000],       // fila 5: litros texto
            ['31/02/2026', 'F-4', 500, 12000],         // fila 6: fecha imposible
            ['2026-03-06', 'F-5', 500, -1],            // fila 7: importe negativo
            ['2026-03-07', null, 500, 12000],          // fila 8: folio vacío
        ]));

        $this->assertSame(0, $r['nuevas']);
        $filas = array_column($r['errores'], 'fila');
        $this->assertSame([3, 4, 5, 6, 7, 8], $filas);
        foreach ($r['errores'] as $e) {
            $this->assertNotSame('', $e['mensaje']);
        }
        $this->assertStringContainsString('repetido', $r['errores'][0]['mensaje']);
        $this->assertSame(0, CombustibleMovimiento::count());
        $this->assertEquals(0, $this->taller->refresh()->existencia_litros);
    }

    public function test_acepta_importes_con_signo_de_pesos_y_comas_y_fechas_de_excel(): void
    {
        $r = $this->importar($this->excel([
            ['Fecha', 'Folio', 'Litros', 'Importe'],
            [['fecha' => '2026-03-01'], 'F-1', ' 1,000.5 ', '$1,234.50'],
            ['05/03/2026', 'F-2', 500, ' $ 14,000 '],
        ]));

        $this->assertSame([], $r['errores']);
        $this->assertSame(2, $r['nuevas']);
        $a = CombustibleMovimiento::where('factura_folio', 'F-1')->sole();
        $this->assertSame('2026-03-01', $a->fecha_hora->format('Y-m-d'));
        $this->assertEquals(1000.5, $a->litros);
        $this->assertEquals(1234.50, $a->importe);
        $b = CombustibleMovimiento::where('factura_folio', 'F-2')->sole();
        $this->assertSame('2026-03-05', $b->fecha_hora->format('Y-m-d'));
        $this->assertEquals(14000.0, $b->importe);
    }

    public function test_ignora_filas_vacias_al_final_y_acepta_encabezados_con_acentos_y_hora(): void
    {
        $r = $this->importar($this->excel([
            [],
            ['FECHA', ' Folio ', 'Litros', 'Importe', 'Hora'],
            ['2026-03-01', 'F-1', 1000, 25000, '08:30'],
            [null, null, null, null],
            ['', ' ', null],
        ]));

        $this->assertSame([], $r['errores']);
        $this->assertSame(1, $r['nuevas']);
        $m = CombustibleMovimiento::where('factura_folio', 'F-1')->sole();
        $this->assertSame('2026-03-01 08:30:00', $m->fecha_hora->format('Y-m-d H:i:s'));
    }

    public function test_tanque_por_columna_o_por_opcion(): void
    {
        $r = $this->importar($this->excel([
            ['Fecha', 'Folio', 'Litros', 'Importe', 'Tanque'],
            ['2026-03-01', 'F-1', 1000, 25000, null],                 // por omisión: taller
            ['2026-03-02', 'F-2', 500, 12500, 'Tanque móvil'],        // por nombre
            ['2026-03-03', 'F-3', 300, 7500, 'SF-AF-900002'],         // por código del activo
        ]));

        $this->assertSame(3, $r['nuevas']);
        $this->assertSame($this->taller->id, CombustibleMovimiento::where('factura_folio', 'F-1')->sole()->tanque_id);
        $this->assertSame($this->movil->id, CombustibleMovimiento::where('factura_folio', 'F-2')->sole()->tanque_id);
        $this->assertSame($this->movil->id, CombustibleMovimiento::where('factura_folio', 'F-3')->sole()->tanque_id);
        $this->assertCount(2, $r['tanques']);

        $mal = $this->importar($this->excel([
            ['Fecha', 'Folio', 'Litros', 'Importe', 'Tanque'],
            ['2026-03-04', 'F-9', 100, 2500, 'Tanque fantasma'],
        ]));
        $this->assertSame(0, $mal['nuevas']);
        $this->assertSame([2], array_column($mal['errores'], 'fila'));
        $this->assertStringContainsString('Tanque fantasma', $mal['errores'][0]['mensaje']);
        $this->assertSame(0, CombustibleMovimiento::where('factura_folio', 'F-9')->count());
    }

    public function test_el_mismo_folio_en_otro_tanque_no_es_duplicado(): void
    {
        $this->importar($this->excel([
            ['Fecha', 'Folio', 'Litros', 'Importe', 'Tanque'],
            ['2026-03-01', 'F-1', 1000, 25000, null],
            ['2026-03-01', 'F-1', 1000, 25000, 'Tanque móvil'],
        ]));

        $this->assertSame(2, CombustibleMovimiento::where('factura_folio', 'F-1')->count());
    }

    public function test_un_folio_cancelado_se_puede_volver_a_importar(): void
    {
        $this->importar($this->excel($this->tresFacturas()));
        $m = CombustibleMovimiento::where('factura_folio', 'F-101')->sole();
        app(LibroTanque::class)->cancelar($m, 'Capturada por error', $this->usuario->id);

        $r = $this->importar($this->excel($this->tresFacturas()));

        $this->assertSame(1, $r['nuevas']);
        $this->assertSame(2, $r['ya_existian']);
    }

    public function test_dry_run_no_deja_rastro_pero_reporta_los_mismos_numeros(): void
    {
        $archivo = $this->excel($this->tresFacturas());
        // Despacho con lote en la temporada: genera línea de costeo (con importe 0 mientras no hay factura).
        $despacho = app(LibroTanque::class)->registrarDespacho($this->taller, [
            'fecha_hora' => '2026-03-20 10:00:00', 'litros' => 100,
            'fixed_asset_id' => $this->tractor->id, 'lote_id' => $this->lote->id,
        ], $this->usuario->id, true);
        $this->assertEquals(0, $despacho->importe);
        $antes = [
            'mov' => CombustibleMovimiento::count(),
            'lineas' => CosteoAgricola::withTrashed()->count(),
            'logs' => ActivityLog::count(),
        ];
        $this->assertSame(1, $antes['lineas']);
        $existencia = $this->taller->refresh()->existencia_litros;

        $seco = $this->importar($archivo, true);

        $this->assertSame($antes['mov'], CombustibleMovimiento::count());
        $this->assertSame($antes['lineas'], CosteoAgricola::withTrashed()->count());
        $this->assertSame($antes['logs'], ActivityLog::count());
        $this->assertEquals(0, $despacho->refresh()->importe);
        $this->assertEquals($existencia, $this->taller->refresh()->existencia_litros);
        $this->assertSame(3, $seco['nuevas']);

        $real = $this->importar($archivo);
        $this->assertSame($real, $seco);
        $this->assertEquals(3400, $this->taller->refresh()->existencia_litros);
        $this->assertEquals(2600.0, $despacho->refresh()->importe);
    }

    public function test_importe_y_litros_con_formula_se_importan_con_el_valor_calculado(): void
    {
        $texto = \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING;
        $formula = \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_FORMULA;
        $hoja = new Spreadsheet();
        $sheet = $hoja->getActiveSheet();
        foreach (['Fecha', 'Folio', 'Litros', 'Precio', 'Importe'] as $c => $titulo) {
            $sheet->setCellValueExplicit([$c + 1, 1], $titulo, $texto);
        }
        $sheet->setCellValueExplicit([1, 2], '2026-03-01', $texto);
        $sheet->setCellValueExplicit([2, 2], 'F-FORM', $texto);
        $sheet->setCellValueExplicit([3, 2], '=400+600', $formula);
        $sheet->setCellValueExplicit([4, 2], 25, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_NUMERIC);
        $sheet->setCellValueExplicit([5, 2], '=C2*D2', $formula);
        $ruta = tempnam(sys_get_temp_dir(), 'fac') . '.xlsx';
        (new Xlsx($hoja))->save($ruta);
        $this->archivos[] = $ruta;

        $r = $this->importar($ruta);

        $this->assertSame([], $r['errores']);
        $this->assertSame(1, $r['nuevas']);
        $m = CombustibleMovimiento::where('tipo', 'relleno')->firstOrFail();
        $this->assertEquals(1000, $m->litros);
        $this->assertEquals(25000.0, $m->importe);
    }

    public function test_un_archivo_que_no_es_hoja_de_calculo_falla_con_mensaje_limpio(): void
    {
        // Un .xlsx real cortado a la mitad (zip dañado): el lector de PhpSpreadsheet lanza su excepción.
        $completo = $this->excel($this->tresFacturas());
        $ruta = tempnam(sys_get_temp_dir(), 'fac') . '.xlsx';
        file_put_contents($ruta, substr((string) file_get_contents($completo), 0, 600));
        $this->archivos[] = $ruta;

        try {
            $this->importar($ruta);
            $this->fail('Debió lanzar InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('El archivo no es una hoja de cálculo válida.', $e->getMessage());
        }
        $this->assertSame(0, CombustibleMovimiento::count());

        $this->artisan('combustible:importar-facturas', ['archivo' => $ruta, '--usuario' => $this->usuario->id])
            ->expectsOutput('El archivo no es una hoja de cálculo válida.')
            ->assertExitCode(1);
    }

    public function test_despachos_viejos_antes_de_la_factura_se_corrigen_al_importarla(): void
    {
        $despacho = app(LibroTanque::class)->registrarDespacho($this->taller, [
            'fecha_hora' => '2026-03-02 10:00:00', 'litros' => 100,
        ], $this->usuario->id, true);
        $this->assertEquals(0, $despacho->importe);

        $r = $this->importar($this->excel([
            ['Fecha', 'Folio', 'Litros', 'Importe'],
            ['2026-03-01', 'F-1', 1000, 25000],
        ]));

        $this->assertSame(1, $r['nuevas']);
        $this->assertEquals(2500.00, $despacho->refresh()->importe);
        $this->assertEquals(900, $this->taller->refresh()->existencia_litros);
        $this->assertSame(0, $r['tanques'][0]['negativos']);
        $this->assertEquals(100, $r['tanques'][0]['salidas_litros']);
    }

    public function test_sin_usuario_valido_falla_antes_de_leer_el_archivo(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/usuario/');

        app(ImportadorFacturas::class)->importar('no-existe.xlsx', $this->taller, 999999, false);
    }

    public function test_faltan_encabezados_obligatorios(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Importe/');

        $this->importar($this->excel([['Fecha', 'Folio', 'Litros'], ['2026-03-01', 'F-1', 10]]));
    }

    public function test_reporte_por_tanque_cuenta_traspasos_despachos_y_negativos(): void
    {
        $this->rellenar($this->taller, '2026-03-01 08:00:00', 1000, 25000);
        $this->despachar($this->taller, '2026-03-01 09:00:00', 100);
        app(LibroTanque::class)->registrarTraspaso($this->taller, $this->movil, [
            'fecha_hora' => '2026-03-01 10:00:00', 'litros' => 200,
        ], $this->usuario->id);
        app(LibroTanque::class)->registrarDespacho($this->movil, [
            'fecha_hora' => '2026-03-01 11:00:00', 'litros' => 300,
        ], $this->usuario->id, true);
        $cancelado = $this->despachar($this->taller, '2026-03-01 12:00:00', 50);
        app(LibroTanque::class)->cancelar($cancelado, 'Error', $this->usuario->id);

        [$taller, $movil] = ReporteTanques::porTanque([$this->taller, $this->movil->id]);

        $this->assertSame('Tanque del taller', $taller['tanque']);
        $this->assertEquals(1000, $taller['entradas_litros']);
        $this->assertEquals(300, $taller['salidas_litros']);   // despacho 100 + traspaso 200; el cancelado no cuenta
        $this->assertEquals(700, $taller['existencia']);
        $this->assertSame(0, $taller['negativos']);

        $this->assertSame('Tanque móvil', $movil['tanque']);
        $this->assertEquals(200, $movil['entradas_litros']);
        $this->assertEquals(300, $movil['salidas_litros']);
        $this->assertEquals(-100, $movil['existencia']);
        $this->assertSame(1, $movil['negativos']);
    }

    // ---- Comando ----

    public function test_comando_falla_sin_usuario_y_no_toca_nada(): void
    {
        config(['combustible.dispensador.usuario_id' => null]);

        $this->artisan('combustible:importar-facturas', ['archivo' => 'no-existe.xlsx'])
            ->expectsOutputToContain('usuario')
            ->assertExitCode(1);

        $this->assertSame(0, CombustibleMovimiento::count());
    }

    public function test_comando_imprime_el_reporte_por_tanque(): void
    {
        $archivo = $this->excel($this->tresFacturas());

        $this->artisan('combustible:importar-facturas', [
            'archivo' => $archivo, '--usuario' => $this->usuario->id, '--empresa' => 'splendidfarms',
        ])
            ->expectsOutputToContain('Nuevas: 3')
            ->expectsOutputToContain('Tanque del taller')
            ->assertExitCode(0);

        $this->assertSame(3, CombustibleMovimiento::count());
    }

    public function test_comando_con_errores_falla_y_no_escribe(): void
    {
        $archivo = $this->excel([
            ['Fecha', 'Folio', 'Litros', 'Importe'],
            ['2026-03-01', 'F-1', 0, 100],
        ]);

        $this->artisan('combustible:importar-facturas', ['archivo' => $archivo, '--usuario' => $this->usuario->id])
            ->expectsOutputToContain('Fila 2')
            ->assertExitCode(1);

        $this->assertSame(0, CombustibleMovimiento::count());
    }

    public function test_comando_dry_run_no_escribe(): void
    {
        $archivo = $this->excel($this->tresFacturas());

        $this->artisan('combustible:importar-facturas', [
            'archivo' => $archivo, '--usuario' => $this->usuario->id, '--dry-run' => true,
        ])
            ->expectsOutputToContain('simulación')
            ->assertExitCode(0);

        $this->assertSame(0, CombustibleMovimiento::count());
    }

    public function test_comando_con_error_inesperado_da_un_mensaje_generico_y_solo_registra_la_clase(): void
    {
        \Illuminate\Support\Facades\Log::spy();
        $this->mock(\App\Services\Combustible\ImportadorFacturas::class, function ($mock) {
            $mock->shouldReceive('importar')->andThrow(new \RuntimeException('secreto-de-prueba'));
        });

        $this->artisan('combustible:importar-facturas', ['archivo' => 'facturas.xlsx', '--usuario' => $this->usuario->id])
            ->expectsOutputToContain('La importación falló por un error inesperado. Revisa el registro de la aplicación.')
            ->doesntExpectOutputToContain('secreto-de-prueba')
            ->assertExitCode(1);

        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')->once()->withArgs(
            fn ($mensaje, $contexto = []) => ! str_contains((string) $mensaje, 'secreto-de-prueba')
                && $contexto === ['excepcion' => \RuntimeException::class]
        );
        $this->assertSame(0, CombustibleMovimiento::count());
    }
}
