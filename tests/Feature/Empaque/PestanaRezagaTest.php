<?php

namespace Tests\Feature\Empaque;

use App\Models\ProcesoEmpaque;
use App\Models\RecepcionEmpaque;
use App\Models\SalidaRezagaEmpaque;
use App\Models\SalidaRezagaEmpaqueDetalle;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesEloteBinsFixtures;
use Tests\Concerns\PideDashboardEmpaque;
use Tests\TestCase;

/** GET dashboard/rezaga: lo generado, cómo salió (venta, regalía, desecho) y lo que queda. */
class PestanaRezagaTest extends TestCase
{
    use CreatesEloteBinsFixtures;
    use PideDashboardEmpaque;
    use RefreshDatabase;

    private const HOY = '2026-02-10';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::HOY.' 12:00'));
        $this->setUpEloteBinsFixtures();
        Sanctum::actingAs($this->actingUser);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function rezaga(array $filtros = []): array
    {
        return $this->pedir('rezaga', $filtros + ['temporada_id' => $this->temporadaBins->id, 'periodo' => 'temporada']);
    }

    /** Un proceso de 10 bins (4000 kg) del productor secundario. */
    private function procesoDeMaria(): ProcesoEmpaque
    {
        $proceso = $this->crearProcesoBins(10);
        $proceso->update(['productor_id' => $this->productorSecundario->id]);
        RecepcionEmpaque::find($proceso->recepcion_id)->update(['productor_id' => $this->productorSecundario->id]);

        return $proceso;
    }

    /** Una salida con un renglón por cada [rezaga, kg, bins, monto]; el encabezado es su suma. */
    private function salida(array $datos, array ...$renglones): SalidaRezagaEmpaque
    {
        $salida = SalidaRezagaEmpaque::create($datos + [
            'temporada_id' => $this->temporadaBins->id,
            'entity_id' => $this->entity->id,
            'folio_venta' => 'SAL-'.++$this->folio,
            'comprador' => 'Comprador',
            'fecha_venta' => '2026-02-03',
            'tipo_salida' => 'venta',
            'total_peso_kg' => array_sum(array_column($renglones, 1)),
            'total_bins' => array_sum(array_column($renglones, 2)),
            'monto_total' => array_sum(array_column($renglones, 3)),
        ]);
        foreach ($renglones as [$rezaga, $kg, $bins, $monto]) {
            SalidaRezagaEmpaqueDetalle::create([
                'venta_rezaga_id' => $salida->id,
                'rezaga_id' => $rezaga->id,
                'peso_kg' => $kg,
                'bins' => $bins,
                'precio_kg' => 0,
                'monto' => $monto,
            ]);
        }

        return $salida;
    }

    public function test_generada_igual_a_ejecutivo(): void
    {
        $juan = $this->crearProcesoBins(10);
        $vieja = $this->crearRezagaBins($juan, ['fecha' => '2026-02-01', 'cantidad_bins' => 1, 'cantidad_kg' => 150]);
        $this->crearRezagaBins($this->procesoDeMaria(), ['subtipo_rezaga' => 'producto', 'fecha' => '2026-02-09', 'cantidad_bins' => 2, 'cantidad_kg' => 300.25]);
        // El día de la venta ya tiene movimiento: si no, `periodo` sería más ancho que el de Ejecutivo.
        $this->salida(['fecha_venta' => '2026-02-01'], [$vieja, 50, 1, 100]);

        foreach (['hoy', '7d', 'temporada'] as $periodo) {
            $d = $this->rezaga(['periodo' => $periodo]);
            $e = $this->pedir('ejecutivo', ['temporada_id' => $this->temporadaBins->id, 'periodo' => $periodo]);

            $this->assertSame($e['rezaga'], $d['generada'], $periodo);
            $this->assertSame($e['periodo'], $d['periodo']);
            $this->assertSame('bins', $d['modo']);
            $this->assertNull($d['sin_origen']);
        }
    }

    public function test_tipos_productores_y_dias_suman_generada(): void
    {
        $juan = $this->crearProcesoBins(10);
        $hoja = $this->crearRezagaBins($juan, ['fecha' => '2026-02-02']);
        $this->crearRezagaBins($juan, ['subtipo_rezaga' => 'producto', 'fecha' => '2026-02-04', 'cantidad_bins' => 2, 'cantidad_kg' => 300]);
        $this->crearRezagaBins($this->procesoDeMaria(), ['fecha' => '2026-02-04', 'cantidad_bins' => 1, 'cantidad_kg' => 1000]);
        $this->crearRezagaBins($juan, ['proceso_id' => null, 'fecha' => '2026-02-05', 'cantidad_bins' => 1, 'cantidad_kg' => 80]);
        $this->crearRezagaBins($juan, ['fecha' => '2026-02-06', 'cantidad_bins' => 0, 'cantidad_kg' => 0]);
        $this->salida([], [$hoja, 100, 1, 0]);

        $d = $this->rezaga();

        $this->assertEquals(1930, $d['generada']['kg']);
        foreach (['tipos' => $d['generada']['tipos'], 'productores' => $d['productores']] as $lista => $filas) {
            $this->assertEquals($d['generada']['kg'], array_sum(array_column($filas, 'kg')), $lista);
            $this->assertSame($d['generada']['bins'], array_sum(array_column($filas, 'bins')), $lista);
        }
        $this->assertEquals($d['generada']['kg'], array_sum(array_column($d['por_dia'], 'generada_kg')));
        $this->assertSame($d['generada']['bins'], array_sum(array_column($d['por_dia'], 'generada_bins')));
        $this->assertSame(['2026-02-02', '2026-02-04', '2026-02-05'], array_column($d['por_dia'], 'fecha'));

        // Juan recibió en un proceso 4000 kg y María otros 4000; sin proceso no hay contra qué.
        $this->assertEquals([
            ['id' => $this->productorSecundario->id, 'nombre' => 'María López', 'kg' => 1000, 'bins' => 1, 'recibido_kg' => 4000, 'pct' => 25],
            ['id' => $this->productorPrincipal->id, 'nombre' => 'Juan Pérez', 'kg' => 850, 'bins' => 6, 'recibido_kg' => 4000, 'pct' => 21.25],
            ['id' => null, 'nombre' => 'Sin productor', 'kg' => 80, 'bins' => 1, 'recibido_kg' => null, 'pct' => null],
        ], $d['productores']);
    }

    public function test_venta_regalia_y_desecho_separados_y_monto_solo_de_venta(): void
    {
        $this->concederPermisosSalidaRezaga(['view']);
        $r = $this->crearRezagaBins($this->crearProcesoBins(10));
        $this->salida(['fecha_venta' => '2026-02-03'], [$r, 100, 1, 300]);
        $this->salida(['fecha_venta' => '2026-02-04'], [$r, 50, 1, 101]);
        $this->salida(['fecha_venta' => '2026-02-04', 'tipo_salida' => 'regalia', 'comprador' => ''], [$r, 70, 2, 0]);
        $this->salida(['fecha_venta' => '2026-02-05', 'tipo_salida' => 'desecho'], [$r, 30, 0, 0]);
        $this->salida(['fecha_venta' => '2026-02-05'], [$r, 999, 9, 999])->delete();

        $d = $this->rezaga();

        $this->assertEquals([
            'venta' => ['kg' => 150, 'bins' => 2, 'n' => 2],
            'regalia' => ['kg' => 70, 'bins' => 2, 'n' => 1],
            'desecho' => ['kg' => 30, 'bins' => 0, 'n' => 1],
            'monto' => 401,
            'ticket_promedio' => 200.5,
        ], $d['salidas']);
        $this->assertEquals([
            ['fecha' => '2026-02-03', 'venta_kg' => 100, 'regalia_kg' => 0, 'desecho_kg' => 0, 'monto' => 300],
            ['fecha' => '2026-02-04', 'venta_kg' => 50, 'regalia_kg' => 70, 'desecho_kg' => 0, 'monto' => 101],
            ['fecha' => '2026-02-05', 'venta_kg' => 0, 'regalia_kg' => 0, 'desecho_kg' => 30, 'monto' => 0],
        ], $d['salidas_por_dia']);
        $this->assertSame(['desecho', 'regalia', 'venta', 'venta'], array_column($d['lista'], 'tipo'));
        $this->assertNull($d['lista'][1]['comprador']);

        // Las salidas van por su fecha, no por la de la rezaga.
        $dia = $this->rezaga(['periodo' => 'personalizado', 'from' => '2026-02-05', 'to' => '2026-02-05']);
        $this->assertEquals(0, $dia['generada']['kg']);
        $this->assertEquals(30, $dia['salidas']['desecho']['kg']);
        $this->assertNull($dia['salidas']['ticket_promedio']);
        $this->assertCount(1, $dia['lista']);
    }

    public function test_salida_cancelada_no_cuenta(): void
    {
        $this->concederPermisosSalidaRezaga(['view']);
        $r = $this->crearRezagaBins($this->crearProcesoBins(10));
        $this->salida(['fecha_venta' => '2026-02-03'], [$r, 100, 1, 300]);
        $this->salida(['fecha_venta' => '2026-02-04', 'status' => 'cancelada'], [$r, 999, 9, 999]);

        foreach ([[], ['productor_id' => $this->productorPrincipal->id]] as $filtro) {
            $d = $this->rezaga($filtro);

            $this->assertEquals(['kg' => 100, 'bins' => 1, 'n' => 1], $d['salidas']['venta']);
            $this->assertEquals(300, $d['salidas']['monto']);
            $this->assertEquals(300, $d['salidas']['ticket_promedio']);
            $this->assertSame(['2026-02-03'], array_column($d['salidas_por_dia'], 'fecha'));
            $this->assertCount(1, $d['lista']);
        }
    }

    public function test_periodo_de_temporada_cubre_las_salidas(): void
    {
        $r = $this->crearRezagaBins($this->crearProcesoBins(10));
        $this->salida(['fecha_venta' => '2025-12-01'], [$r, 10, 1, 30]);
        $this->salida(['fecha_venta' => '2026-03-15'], [$r, 10, 1, 30]);
        $this->salida(['fecha_venta' => '2026-04-01', 'status' => 'cancelada'], [$r, 10, 1, 30]);
        $this->salida(['fecha_venta' => '2026-05-01'], [$r, 10, 1, 30])->delete();

        foreach ([[], ['productor_id' => $this->productorSecundario->id]] as $filtro) {
            $d = $this->rezaga($filtro);

            $this->assertSame('2025-12-01', $d['periodo']['desde']);
            $this->assertSame('2026-03-15', $d['periodo']['hasta']);
        }
    }

    public function test_almacen_es_lo_que_queda(): void
    {
        $proceso = $this->crearProcesoBins(10);
        $this->crearRezagaBins($proceso, ['fecha' => '2026-02-01', 'cantidad_bins' => 2, 'cantidad_kg' => 300]);
        $vendida = $this->crearRezagaBins($proceso, ['cantidad_bins' => 0, 'cantidad_kg' => 0, 'status' => 'vendida']);
        $this->salida([], [$vendida, 450, 3, 0]);
        $this->crearRezagaBins($proceso, ['cantidad_kg' => 500])->delete();
        // Ya salió, aunque conserve sus kilos: no está en almacén.
        $this->crearRezagaBins($proceso, ['cantidad_bins' => 4, 'cantidad_kg' => 610, 'status' => 'vendida']);
        $this->crearRezagaBins($proceso, ['cantidad_bins' => 1, 'cantidad_kg' => 90, 'status' => 'destruida']);

        $d = $this->rezaga(['periodo' => 'personalizado', 'from' => '2026-02-09', 'to' => '2026-02-09']);

        $this->assertEquals(['kg' => 300, 'bins' => 2], $d['almacen']);
    }

    public function test_salida_con_rezagas_de_dos_productores_filtrada(): void
    {
        $this->concederPermisosSalidaRezaga(['view']);
        $juan = $this->crearRezagaBins($this->crearProcesoBins(10));
        $maria = $this->crearRezagaBins($this->procesoDeMaria(), ['cantidad_bins' => 1, 'cantidad_kg' => 200]);
        $suelta = $this->crearRezagaBins($this->crearProcesoBins(10), ['proceso_id' => null, 'cantidad_bins' => 4, 'cantidad_kg' => 90]);
        $this->salida([], [$juan, 100, 1, 300], [$maria, 40, 2, 80], [$suelta, 10, 1, 5]);
        $this->salida(['tipo_salida' => 'regalia'], [$juan, 20, 1, 0]);

        $d = $this->rezaga(['productor_id' => $this->productorSecundario->id]);

        $this->assertEquals([
            'venta' => ['kg' => 40, 'bins' => 2, 'n' => 1],
            'regalia' => ['kg' => 0, 'bins' => 0, 'n' => 0],
            'desecho' => ['kg' => 0, 'bins' => 0, 'n' => 0],
            'monto' => 80,
            'ticket_promedio' => 80,
        ], $d['salidas']);
        $this->assertCount(1, $d['lista']);
        $this->assertEquals([40, 2, 80], [$d['lista'][0]['kg'], $d['lista'][0]['bins'], $d['lista'][0]['monto']]);
        // Lo que queda de su rezaga más lo que ya salió de ella.
        $this->assertEquals(240, $d['generada']['kg']);
        $this->assertEquals(['kg' => 200, 'bins' => 1], $d['almacen']);
        $this->assertSame([$this->productorSecundario->id], array_column($d['productores'], 'id'));
        $this->assertEquals(100, $d['sin_origen']['kg']);
        $this->assertSame(5, $d['sin_origen']['bins']);

        $todo = $this->rezaga();
        $this->assertEquals(150, $todo['salidas']['venta']['kg']);
        $this->assertNull($todo['sin_origen']);
    }

    public function test_filtro_sin_nada_sin_origen(): void
    {
        $this->crearRezagaBins($this->crearProcesoBins(10));

        $this->assertNull($this->rezaga(['productor_id' => $this->productorPrincipal->id])['sin_origen']);
    }

    public function test_modo_bins_suma_bins(): void
    {
        $proceso = $this->crearProcesoBins(10);
        $r = $this->crearRezagaBins($proceso, ['cantidad_bins' => 2, 'cantidad_kg' => 300]);
        $this->crearRezagaBins($proceso, ['subtipo_rezaga' => 'producto', 'cantidad_bins' => 4, 'cantidad_kg' => 600]);
        $this->salida([], [$r, 150, 1, 0]);

        $d = $this->rezaga();

        $this->assertSame('bins', $d['modo']);
        $this->assertSame(7, $d['generada']['bins']);
        $this->assertSame(1, $d['salidas']['venta']['bins']);
        $this->assertSame(6, $d['almacen']['bins']);
    }

    public function test_lista_con_permiso_de_ver_salidas(): void
    {
        $this->concederPermisosSalidaRezaga(['view']);

        $this->assertSame([], $this->rezaga()['lista']);

        $salida = $this->salida([], [$this->crearRezagaBins($this->crearProcesoBins(10)), 100, 1, 300]);

        $this->assertSame([$salida->id], array_column($this->rezaga()['lista'], 'id'));
    }

    public function test_sin_permiso_de_ver_salidas_no_hay_lista_pero_si_totales(): void
    {
        // Poder capturar no es poder ver.
        $this->concederPermisosSalidaRezaga(['create']);
        $this->salida([], [$this->crearRezagaBins($this->crearProcesoBins(10)), 100, 1, 300]);

        $d = $this->rezaga();

        $this->assertNull($d['lista']);
        $this->assertEquals(100, $d['salidas']['venta']['kg']);
        $this->assertEquals(300, $d['salidas']['monto']);
        $this->assertCount(1, $d['salidas_por_dia']);
    }

    public function test_lista_no_expone_revision_privada(): void
    {
        $this->concederPermisosSalidaRezaga(['view']);
        $r = $this->crearRezagaBins($this->crearProcesoBins(10));
        $salida = $this->salida([
            'ticket_transferencia_path' => 'tickets/secreto.pdf',
            'revision_kilos_ok' => true,
            'revision_importe_ok' => false,
            'revision_observaciones' => 'Falta dinero',
        ], [$r, 100, 1, 300]);

        $d = $this->rezaga();

        $this->assertEquals([[
            'id' => $salida->id,
            'fecha' => '2026-02-03',
            'folio' => $salida->folio_venta,
            'tipo' => 'venta',
            'comprador' => 'Comprador',
            'kg' => 100,
            'bins' => 1,
            'monto' => 300,
            'revision_estado' => 'con_diferencias',
        ]], $d['lista']);
        $this->assertStringNotContainsString('secreto', json_encode($d));
        $this->assertStringNotContainsString('Falta dinero', json_encode($d));
    }
}
