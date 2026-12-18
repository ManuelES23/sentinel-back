<?php

namespace Tests\Feature\SplendidFarms\Administration\Planeacion;

use App\Mail\Planeacion\ProgramaSemanalMail;
use App\Models\ActivityLog;
use App\Models\Etapa;
use App\Models\Lote;
use App\Models\Planeacion\ProgramaEmbarque;
use App\Models\Productor;
use App\Models\Planeacion\ProgramaSemanal;
use App\Services\Planeacion\DestinatariosPrograma;
use App\Services\Planeacion\ExportadorProgramaExcel;
use App\Services\Planeacion\ImagenResumenPrograma;
use App\Services\Planeacion\ProgramaSemanalService;
use App\Services\Planeacion\ResumenProgramaSemanal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Hoja resumen del programa en imagen (propuesta A del correo): una PNG por
 * semana con el viernes y el sábado de la semana anterior, dentro del cuerpo
 * y adjunta, y el Excel completo solo si se pide (por omisión sí).
 */
class ResumenProgramaImagenTest extends TestCase
{
    use ConstruyePrograma;
    use RefreshDatabase;

    private const URL = '/api/splendidfarms/administration/planeacion/programa/envio';

    private ProgramaSemanal $wk48;

    protected function setUp(): void
    {
        parent::setUp();

        config(['mail.from.address' => 'sistema@sentinel.test', 'mail.from.name' => 'Sentinel']);
        $this->crearElote();
        Sanctum::actingAs($this->usuarioCon(['tablero-semanal' => ['view', 'enviar']]));
        (new DestinatariosPrograma)->guardar([['correo' => 'productor@campo.test', 'nombre' => 'Productor Uno']]);

        $this->wk48 = ProgramaSemanal::create(['lunes' => '2026-11-23']);
        $this->cargarWk48($this->wk48);
    }

    /** WK47 con cortes el viernes (2 ha) y el sábado (1 ha) de Bicolor y una carga sencilla a Texas el sábado. */
    private function semanaAnterior(): ProgramaSemanal
    {
        $wk47 = ProgramaSemanal::create(['lunes' => '2026-11-16']);
        $this->corte($wk47, 'Bicolor', 4, 2);
        $this->corte($wk47, 'Bicolor', 5, 1);
        $this->corte($wk47, 'Amarillo', 0, 9); // lunes: no sale en la hoja de WK48
        ProgramaEmbarque::create(['programa_id' => $wk47->id, 'cultivo_id' => $this->cultivo->id, 'bodega_id' => $this->bodega('Texas')->id, 'tipo' => 'sencillo', 'dia' => 5, 'cargas' => 1]);

        return $wk47;
    }

    private function resumen(?ProgramaSemanal $anterior): array
    {
        $servicio = app(ProgramaSemanalService::class);
        $previa = null;
        if ($anterior) {
            $previa = $servicio->semana($anterior, []);
            $servicio->olvidar();
        }
        $semana = $servicio->semana($this->wk48, []);

        return (new ResumenProgramaSemanal)->armar($semana, $previa, $this->cultivo->id, 'Elote Dulce');
    }

    private function fila(array $resumen, ?string $seccion, string $etiqueta): array
    {
        foreach ($resumen['secciones'] as $s) {
            if ($s['titulo'] === $seccion) {
                foreach ($s['filas'] as $f) {
                    if ($f['etiqueta'] === $etiqueta) {
                        return $f;
                    }
                }
            }
        }
        $this->fail("No hay fila «{$etiqueta}» en «{$seccion}».");
    }

    public function test_el_resumen_pone_viernes_y_sabado_anteriores_sin_sumarlos_al_total(): void
    {
        ProgramaEmbarque::create(['programa_id' => $this->wk48->id, 'cultivo_id' => $this->cultivo->id, 'bodega_id' => $this->bodega('Texas')->id, 'tipo' => 'full', 'dia' => 0, 'cargas' => 2]);
        $r = $this->resumen($this->semanaAnterior());

        $this->assertSame(48, $r['semana']);
        $this->assertSame('23 – 29 nov 2026', $r['rango']);
        $this->assertTrue($r['con_previas']);
        $this->assertCount(9, $r['columnas']); // V y S de WK47 + lunes a domingo
        $this->assertSame(['letra' => 'V', 'dia' => '20', 'fecha' => '2026-11-20', 'previa' => true], $r['columnas'][0]);
        $this->assertSame(['letra' => 'S', 'dia' => '21', 'fecha' => '2026-11-21', 'previa' => true], $r['columnas'][1]);
        $this->assertSame(['letra' => 'L', 'dia' => '23', 'fecha' => '2026-11-23', 'previa' => false], $r['columnas'][2]);

        $bicolor = $this->fila($r, 'Campo · hectáreas', 'Bicolor');
        $this->assertEquals([2, 1, 10, 3, 1.5, 10, 3, 5, 0], $bicolor['valores']);
        $this->assertEquals(32.5, $bicolor['total']);
        $this->assertEquals([0, 0, 7, 5, 5, 0, 3, 1, 0], $this->fila($r, 'Campo · hectáreas', 'Amarillo')['valores']);

        // Totales de la semana = las cuatro cifras = el balance del Tablero.
        $this->assertSame($r['kpis']['produccion'], $this->fila($r, 'Cajas producidas', 'Total')['total']);
        $this->assertSame($r['kpis']['necesidad'], $this->fila($r, 'Necesidad de empaque', 'Total')['total']);
        $this->assertSame($r['kpis']['disponible'], $this->fila($r, 'Disponible para venta', 'Disponible')['total']);
        // Sin programa manual de empaque la sección solo trae el total disponible.
        $this->assertSame(['Disponible'], array_column(collect($r['secciones'])->firstWhere('titulo', 'Disponible para venta')['filas'], 'etiqueta'));
        $this->assertSame($r['kpis']['produccion'] - $r['kpis']['necesidad'], $r['kpis']['disponible']);
        $this->assertSame(36483, $r['kpis']['necesidad']);
        $this->assertGreaterThan(0, $this->fila($r, 'Cajas producidas', 'Total')['valores'][0]); // viernes anterior con cajas

        // Necesidad por presentación y tipo de empaque (sin destino ni cliente); lo sin empaque también sale
        // y las filas suman el total.
        $necesidad = collect($r['secciones'])->firstWhere('titulo', 'Necesidad de empaque')['filas'];
        $etiquetas = array_column($necesidad, 'etiqueta');
        $this->assertSame('Total', end($etiquetas));
        $this->assertEqualsCanonicalizing(['Bulk · RPC', 'Bulk · Cartón', 'Bulk · Sin empaque', 'Tray · RPC', 'Minicobs · RPC', 'Total'], $etiquetas);
        $this->assertSame(1000, $this->fila($r, 'Necesidad de empaque', 'Bulk · Sin empaque')['total']);
        $this->assertSame(
            $this->fila($r, 'Necesidad de empaque', 'Total')['total'],
            array_sum(array_column(array_slice($necesidad, 0, -1), 'total')),
        );

        // Embarques: celdas [full, sencillo]; la del sábado anterior viene de WK47 y no suma.
        $texas = $this->fila($r, 'Embarques · cargas', 'Texas');
        $this->assertSame([0, 1], $texas['valores'][1]);
        $this->assertSame([2, 0], $texas['valores'][2]);
        $this->assertSame([2, 0], $texas['total']);
        $this->assertSame(2, $r['kpis']['full']);
        $this->assertSame(0, $r['kpis']['sencillo']);

        // Balance por color: grupos del cultivo más el total.
        $total = end($r['por_color']);
        $this->assertSame('Total', $total['nombre']);
        $this->assertSame($r['kpis']['disponible'], $total['disponible']);

        foreach ($r['faltantes'] as $f) {
            $this->assertLessThan(0, $f['cajas']);
        }
    }

    public function test_bajo_las_cajas_van_los_bins_estimados_de_cada_dia(): void
    {
        \App\Models\Planeacion\RendimientoVariedad::where('variedad_id', $this->variedades['Amarillo']->id)->update(['bins_por_hectarea' => 45.5]);
        $r = $this->resumen(null);

        // Amarillo: 7, 5, 5, 0, 3, 1 ha × 45.5, redondeado por día (columnas: V y S previas vacías + L a D).
        $amarillo = $this->fila($r, 'Cajas producidas', 'Amarillo');
        $this->assertSame([null, null, '319 bins', '228 bins', '228 bins', null, '137 bins', '46 bins', null], $amarillo['debajo']);
        $this->assertSame('958 bins', $amarillo['debajo_total']);
        // Un color sin bins/ha no lleva línea; el Total suma los bins y lo dice bajo su etiqueta.
        $this->assertNull($this->fila($r, 'Cajas producidas', 'Bicolor')['debajo']);
        $total = $this->fila($r, 'Cajas producidas', 'Total');
        $this->assertSame('958 bins', $total['debajo_total']);
        $this->assertSame('Total bins', $total['debajo_etiqueta']);
        // Las cajas no cambian.
        $this->assertSame($r['kpis']['produccion'], $total['total']);

        $png = (new ImagenResumenPrograma)->png($r, '2026-11-23 10:00');
        $this->assertStringStartsWith("\x89PNG", $png);
    }

    public function test_sin_bins_por_hectarea_las_cajas_no_llevan_linea_de_bins(): void
    {
        $r = $this->resumen(null);

        foreach (collect($r['secciones'])->firstWhere('titulo', 'Cajas producidas')['filas'] as $f) {
            $this->assertNull($f['debajo']);
            $this->assertArrayNotHasKey('debajo_total', $f);
        }
    }

    public function test_sin_programa_anterior_las_columnas_previas_van_vacias(): void
    {
        $r = $this->resumen(null);

        $this->assertFalse($r['con_previas']);
        $amarillo = $this->fila($r, 'Campo · hectáreas', 'Amarillo');
        $this->assertNull($amarillo['valores'][0]);
        $this->assertNull($amarillo['valores'][1]);
        $this->assertEquals(21, $amarillo['total']);
    }

    public function test_lo_programado_a_mano_en_el_programa_de_empaque_es_disponible_para_venta_no_necesidad(): void
    {
        // WK48 trae Minicobs · RPC = 150 de venta el lunes; el Programa de empaque empaca 75 Minicobs · RPC el viernes y 40 Tray · Cartón el miércoles.
        $this->crearSobrante($this->wk48, [
            'bodega_id' => $this->bodega('Nogales')->id,
            'presentacion_id' => $this->presentacion('Minicobs')->id,
            'tipo_empaque_id' => $this->tipoEmpaque('RPC')->id,
            'cajas_4' => 75,
        ], [$this->variedades['Bicolor']->id]);
        $this->crearSobrante($this->wk48, [
            'bodega_id' => $this->bodega('Texas')->id,
            'presentacion_id' => $this->presentacion('Tray')->id,
            'tipo_empaque_id' => $this->tipoEmpaque('Cartón')->id,
            'cajas_2' => 40,
        ], [$this->variedades['Blanco']->id]);

        $r = $this->resumen(null);

        // Necesidad = solo ventas: lo programado a mano no entra.
        $necesidad = collect($r['secciones'])->firstWhere('titulo', 'Necesidad de empaque')['filas'];
        $this->assertNotContains('Tray · Cartón', array_column($necesidad, 'etiqueta'));
        $this->assertSame(150, $this->fila($r, 'Necesidad de empaque', 'Minicobs · RPC')['total']);
        $this->assertSame(36483, $this->fila($r, 'Necesidad de empaque', 'Total')['total']);
        $this->assertSame(36483, $r['kpis']['necesidad']);

        // Disponible para venta: lo empacado sin pedido por presentación y empaque, lo sin programar y el total.
        $disponible = collect($r['secciones'])->firstWhere('titulo', 'Disponible para venta')['filas'];
        $this->assertSame(['Tray · Cartón', 'Minicobs · RPC', 'Sin programar', 'Disponible'], array_column($disponible, 'etiqueta'));
        $minicobs = $this->fila($r, 'Disponible para venta', 'Minicobs · RPC');
        $this->assertSame(75, $minicobs['total']);
        $this->assertSame(75, $minicobs['valores'][6]); // viernes 27 (2 previas + índice 4)
        $this->assertSame(40, $this->fila($r, 'Disponible para venta', 'Tray · Cartón')['total']);
        $total = $this->fila($r, 'Disponible para venta', 'Disponible')['total'];
        $this->assertSame($r['kpis']['produccion'] - 36483, $total);
        $this->assertSame($total, 75 + 40 + $this->fila($r, 'Disponible para venta', 'Sin programar')['total']);
        $this->assertSame($total, $r['kpis']['disponible']);
        $this->assertSame(115, $r['kpis']['empacado_sin_venta']);
        $this->assertSame($total, end($r['por_color'])['disponible']);
    }

    public function test_una_semana_sin_domingo_no_trae_esa_columna(): void
    {
        $this->wk48->forceFill(['trabaja_domingo' => false, 'domingo_corte' => false, 'domingo_empaque' => false, 'domingo_embarques' => false])->save();

        $r = $this->resumen(null);

        $this->assertCount(8, $r['columnas']);
        $this->assertSame('S', end($r['columnas'])['letra']);
        $this->assertSame('23 – 28 nov 2026', $r['rango']);
    }

    public function test_campo_lleva_las_iniciales_de_los_productores_de_cada_dia_y_su_leyenda(): void
    {
        // Sin cortes con etapa no hay iniciales ni leyenda.
        $antes = $this->resumen(null);
        $this->assertNull($this->fila($antes, 'Campo · hectáreas', 'Amarillo')['debajo']);
        $this->assertSame([], $antes['productores']);
        $altoSin = getimagesizefromstring((new ImagenResumenPrograma)->png($antes, 'x'))[1];

        $otro = Productor::create(['nombre' => 'Agrícola', 'apellido' => 'Monichal', 'tipo' => Productor::TIPO_EXTERNO, 'is_active' => true]);
        $loteOtro = Lote::create(['productor_id' => $otro->id, 'nombre' => 'La Loma', 'superficie' => 100, 'is_active' => true]);
        $this->temporada->lotes()->attach($loteOtro->id, ['cultivo_id' => $this->cultivo->id, 'is_active' => true]);
        $deJuan = $this->crearEtapa('Amarillo', 40);
        $deMonichal = Etapa::create(['lote_id' => $loteOtro->id, 'nombre' => 'E1', 'codigo' => 'LL-E1', 'superficie' => 40,
            'variedad_id' => $this->variedades['Amarillo']->id, 'orden' => 1, 'is_active' => true, 'fecha_siembra_estimada' => '2026-08-20']);

        // Martes: más hectáreas de Monichal (va primero); miércoles solo Juan; el viernes anterior, Monichal.
        $this->corte($this->wk48, 'Amarillo', 1, 2, $deJuan);
        $this->corte($this->wk48, 'Amarillo', 1, 6, $deMonichal);
        $this->corte($this->wk48, 'Amarillo', 2, 4, $deJuan);
        $wk47 = ProgramaSemanal::create(['lunes' => '2026-11-16']);
        $this->corte($wk47, 'Amarillo', 4, 3, $deMonichal);

        $r = $this->resumen($wk47);

        $amarillo = $this->fila($r, 'Campo · hectáreas', 'Amarillo');
        // V y S de WK47, luego L–D de WK48. Los cortes sin etapa no tienen productor.
        $this->assertSame(['AM', null, null, 'AM · JP', 'JP', null, null, null, null], $amarillo['debajo']);
        $this->assertNull($this->fila($r, 'Campo · hectáreas', 'Bicolor')['debajo']);
        $this->assertNull($this->fila($r, 'Cajas producidas', 'Amarillo')['debajo']);

        $this->assertSame([
            ['iniciales' => 'AM', 'nombre' => 'Agrícola Monichal'],
            ['iniciales' => 'JP', 'nombre' => 'Juan Pérez'],
        ], $r['productores']);

        // La fila con iniciales es más alta: la imagen crece.
        $altoCon = getimagesizefromstring((new ImagenResumenPrograma)->png($r, 'x'))[1];
        $this->assertGreaterThan($altoSin, $altoCon);
    }

    public function test_la_imagen_es_un_png_del_ancho_de_sus_columnas(): void
    {
        $r = $this->resumen($this->semanaAnterior());
        $imagen = new ImagenResumenPrograma;

        $png = $imagen->png($r, 'Proyección al 24 nov 2026, 13:20');

        $medidas = getimagesizefromstring($png);
        $this->assertSame('image/png', $medidas['mime']);
        $this->assertSame(2 * (16 * 2 + 176 + 9 * 62 + 80), $medidas[0]);
        $this->assertGreaterThan(600, $medidas[1]);
        $this->assertSame('Programa_WK48_2026-11-23.png', $imagen->nombreArchivo($r));
    }

    public function test_el_correo_lleva_una_imagen_por_semana_y_el_excel_por_omision(): void
    {
        Mail::fake();
        $this->semanaAnterior();
        $this->corte(ProgramaSemanal::create(['lunes' => '2026-11-30']), 'Blanco', 0, 5);

        $this->postJson(self::URL, ['lunes' => ['2026-11-23', '2026-11-30'], 'destinatarios' => ['productor@campo.test']])->assertOk();

        $correo = Mail::sent(ProgramaSemanalMail::class)->sole();
        $this->assertCount(2, $correo->imagenes);
        $this->assertSame(['Programa_WK48_2026-11-23.png', 'Programa_WK49_2026-11-30.png'], array_column($correo->imagenes, 'nombre'));
        foreach ($correo->imagenes as $i) {
            $correo->assertHasAttachedData($i['png'], $i['nombre'], ['mime' => 'image/png']);
        }
        $this->assertNotNull($correo->contenidoExcel);
        $correo->assertHasAttachedData($correo->contenidoExcel, 'Programa_WK48-WK49_2026-11-23.xlsx', ['mime' => ExportadorProgramaExcel::TIPO_MIME]);

        // WK49 trae como previas el viernes y el sábado de WK48.
        $this->assertTrue($correo->imagenes[1]['resumen']['con_previas']);
        $this->assertSame('2026-11-27', $correo->imagenes[1]['resumen']['columnas'][0]['fecha']);

        $html = $correo->render();
        $this->assertStringContainsString('Producción <b>', $html);
        $this->assertStringContainsString('Necesidad <b>36,483</b>', $html);
        $this->assertStringContainsString('WK48 · 23–29 nov', $html);
        $this->assertStringContainsString('El detalle completo va en el Excel adjunto', $html);
        $this->assertStringContainsString('<img', $html);

        $this->assertTrue(ActivityLog::where('action', 'programa_enviado')->sole()->new_values['excel']);
    }

    public function test_sin_excel_solo_van_las_imagenes_y_no_se_genera_el_libro(): void
    {
        Mail::fake();
        $llamadas = new \ArrayObject;
        $this->app->bind(ExportadorProgramaExcel::class, fn () => new class($llamadas) extends ExportadorProgramaExcel
        {
            public function __construct(private \ArrayObject $llamadas) {}

            public function generarVarias(array $semanas, ?int $cultivoId, ?string $cultivoNombre = null): string
            {
                $this->llamadas[] = true;

                return parent::generarVarias($semanas, $cultivoId, $cultivoNombre);
            }
        });

        $this->postJson(self::URL, ['lunes' => ['2026-11-23'], 'destinatarios' => ['productor@campo.test'], 'incluir_excel' => false])->assertOk();

        $correo = Mail::sent(ProgramaSemanalMail::class)->sole();
        $this->assertNull($correo->contenidoExcel);
        $this->assertNull($correo->nombreArchivo);
        $this->assertCount(1, $correo->attachments());
        $this->assertCount(0, $llamadas);
        $this->assertStringNotContainsString('Excel adjunto', $correo->render());
        $this->assertFalse(ActivityLog::where('action', 'programa_enviado')->sole()->new_values['excel']);
    }

    public function test_incluir_excel_debe_ser_booleano(): void
    {
        Mail::fake();

        $this->postJson(self::URL, ['lunes' => ['2026-11-23'], 'destinatarios' => ['productor@campo.test'], 'incluir_excel' => 'quizá'])
            ->assertStatus(422)->assertJsonValidationErrors('incluir_excel');
        Mail::assertNothingSent();
    }
}
