<?php

namespace Tests\Feature\Empaque;

use App\Models\Lote;
use App\Models\ProcesoEmpaque;
use App\Models\RecepcionEmpaque;
use App\Models\TipoCarga;
use App\Models\Variedad;
use App\Models\ZonaCultivo;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesReporteEmpaqueFixtures;
use Tests\TestCase;

/** GET dashboard/entrada: lo recibido, en qué va la fruta y quién la trajo. */
class PestanaEntradaTest extends TestCase
{
    use CreatesReporteEmpaqueFixtures;
    use RefreshDatabase;

    private const BASE = '/api/splendidfarms/operacion-agricola/empaque/dashboard/';

    private const HOY = '2026-02-10';

    private const ETAPAS = ['por_pasar', 'lavando', 'lavado', 'hidrotermico', 'enfriando', 'listo_produccion', 'en_proceso', 'empacado'];

    private int $folio = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::HOY.' 12:00'));
        $this->setUpReporteEmpaqueFixtures();
        Sanctum::actingAs($this->actingUser);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        DB::statement('PRAGMA ignore_check_constraints = OFF');
        parent::tearDown();
    }

    private function recepcion(array $campos = []): RecepcionEmpaque
    {
        return RecepcionEmpaque::create($campos + [
            'temporada_id' => $this->temporada->id,
            'entity_id' => $this->entity->id,
            'folio_recepcion' => 'REC-'.++$this->folio,
            'fecha_recepcion' => self::HOY,
            'productor_id' => $this->productorPrincipal->id,
            'lote_id' => $this->lote->id,
            'variedad_id' => $this->variedad->id,
            'tipo_carga_id' => $this->tipoCarga->id,
            'cantidad_recibida' => 100,
            'peso_recibido_kg' => 2000,
            'status' => 'recibida',
        ]);
    }

    private function proceso(RecepcionEmpaque $r, string $status, int $entrada, int $disponible = 0): ProcesoEmpaque
    {
        // El enum de SQLite no trae los estados de lavado (la migración que los agrega es solo MySQL).
        DB::statement('PRAGMA ignore_check_constraints = ON');

        return ProcesoEmpaque::create([
            'temporada_id' => $this->temporada->id,
            'entity_id' => $r->entity_id,
            'recepcion_id' => $r->id,
            'folio_proceso' => 'PRO-'.++$this->folio,
            'cantidad_entrada' => $entrada,
            'cantidad_disponible' => $disponible,
            'fecha_entrada' => self::HOY,
            'status' => $status,
        ]);
    }

    private function tipo(string $nombre, float $kg): TipoCarga
    {
        return TipoCarga::create([
            'cultivo_id' => $this->cultivo->id,
            'nombre' => $nombre,
            'peso_estimado_kg' => $kg,
            'is_active' => true,
        ]);
    }

    private function datos(array $filtros = [], string $pestana = 'entrada'): array
    {
        $query = http_build_query($filtros + ['temporada_id' => $this->temporada->id]);

        return $this->getJson(self::BASE.$pestana.'?'.$query)->assertOk()->assertJson(['success' => true])->json('data');
    }

    /** clave => cantidad, en el orden en que llegan. */
    private function etapas(array $datos): array
    {
        return array_column($datos['etapas'], 'cantidad', 'clave');
    }

    public function test_cifras_en_los_tres_modos(): void
    {
        $this->recepcion(['cantidad_recibida' => 10, 'peso_bascula' => 3000]);
        $this->recepcion(['cantidad_recibida' => 5, 'productor_id' => $this->productorSecundario->id]);

        $d = $this->datos();

        $this->assertSame('cajas_campo', $d['modo']);
        $this->assertNull($d['sin_origen']);
        $this->assertEquals(15, $d['cifras']['recibido']);
        $this->assertSame(2, $d['cifras']['recepciones']);
        $this->assertSame(2, $d['cifras']['productores']);
        $this->assertEquals(7.5, $d['cifras']['promedio']);
        $this->assertEquals(5000, $d['cifras']['kilos']);
        $this->assertEquals(50, $d['cifras']['bascula_pct']);
        $this->assertNull($d['cifras']['anterior']);
        $this->assertEquals([['fecha' => self::HOY, 'cantidad' => 15, 'recepciones' => 2, 'kilos' => 5000]], $d['por_dia']);
        $this->assertSame([['id' => $this->lote->id, 'nombre' => 'Lote 1']], $d['opciones']['lotes']);

        $this->temporada->cultivo->update(['nombre' => 'Elote']);
        RecepcionEmpaque::query()->update(['tipo_carga_id' => $this->tipo('Bin', 290)->id]);
        $d = $this->datos();
        $this->assertSame('bins', $d['modo']);
        $this->assertEquals(15, $d['cifras']['recibido']);

        RecepcionEmpaque::query()->update(['tipo_carga_id' => $this->tipo('KG', 1)->id, 'cantidad_recibida' => 1500]);
        $d = $this->datos();
        $this->assertSame('kilos', $d['modo']);
        $this->assertEquals(3, $d['cifras']['recibido']);
        $this->assertEquals(1.5, $d['cifras']['promedio']);
        $this->assertEquals(3, $d['por_dia'][0]['cantidad']);
        $this->assertEquals(3, $this->etapas($d)['por_pasar']);
        $this->assertEquals(3, $d['por']['lote'][0]['cantidad']);
        $this->assertEquals(1.5, $d['lista'][0]['cantidad']);
    }

    public function test_recibido_igual_a_la_entrada_de_ejecutivo(): void
    {
        $this->recepcion(['cantidad_recibida' => 40, 'fecha_recepcion' => '2026-02-07']);
        $this->recepcion(['cantidad_recibida' => 10]);
        $this->recepcion(['cantidad_recibida' => 3, 'status' => 'rechazada']);
        $this->crearRecepcionConProduccion($this->productorPrincipal, 'P', ['cantidad_recibida' => 7]);

        foreach (['hoy', '7d', 'temporada'] as $periodo) {
            $entrada = $this->datos(['periodo' => $periodo]);
            $ejecutivo = $this->datos(['periodo' => $periodo], 'ejecutivo');

            $this->assertEquals($ejecutivo['linea']['entro'], $entrada['cifras']['recibido'], $periodo);
            $this->assertSame($ejecutivo['linea']['recepciones'], $entrada['cifras']['recepciones'], $periodo);
            $this->assertSame($ejecutivo['periodo'], $entrada['periodo'], $periodo);
            $this->assertSame($ejecutivo['modo'], $entrada['modo']);
        }
    }

    public function test_compara_con_el_periodo_anterior(): void
    {
        $antes = $this->crearRecepcionConProduccion($this->productorPrincipal, 'A', [
            'fecha_recepcion' => '2026-02-08', 'cantidad_recibida' => 40,
        ]);
        $antes['produccion']->update(['fecha_produccion' => '2026-02-08']);
        $this->recepcion(['cantidad_recibida' => 10]);

        $d = $this->datos();

        $this->assertEquals(10, $d['cifras']['recibido']);
        $this->assertEquals(['recibido' => 40], $d['cifras']['anterior']);
    }

    public function test_balance_suma_lo_recibido_con_proceso_parcial_y_sobrante(): void
    {
        // Cerrado: tomó 60, consumió 30 y el resto volvió a piso.
        $this->proceso($this->recepcion(), 'procesado', 60, 30);

        $d = $this->datos();

        $this->assertEquals(['por_pasar' => 70, 'listo_produccion' => 0, 'en_proceso' => 0, 'empacado' => 30], $this->etapas($d));
        $this->assertSame([1, 1], [$d['etapas'][0]['registros'], $d['etapas'][3]['registros']]);
        $this->assertEquals($d['cifras']['recibido'], array_sum($this->etapas($d)));
        $this->assertSame('Por pasar a proceso · Ya empacado', $d['lista'][0]['etapa']);
    }

    public function test_en_proceso_cuenta_en_su_etapa(): void
    {
        $r = $this->recepcion(['cantidad_recibida' => 200]);
        foreach (['lavando' => 10, 'lavado' => 20, 'hidrotermico' => 30, 'enfriando' => 40, 'listo_produccion' => 15, 'en_proceso' => 25] as $status => $cantidad) {
            $this->proceso($r, $status, $cantidad, $cantidad);
        }
        // Ni el borrado ni el que sigue en piso apartan nada.
        $this->proceso($r, 'en_proceso', 50)->delete();
        $this->proceso($r, 'en_piso', 50, 50);

        $d = $this->datos();

        $this->assertSame(self::ETAPAS, array_column($d['etapas'], 'clave'));
        $this->assertEquals([60, 10, 20, 30, 40, 15, 25, 0], array_column($d['etapas'], 'cantidad'));
        $this->assertSame([1, 1, 1, 1, 1, 1, 1, 0], array_column($d['etapas'], 'registros'));
        $this->assertSame('En línea', $d['etapas'][6]['nombre']);
    }

    public function test_el_balance_es_de_toda_la_temporada(): void
    {
        $this->recepcion(['cantidad_recibida' => 40, 'fecha_recepcion' => '2026-02-01']);
        $this->recepcion(['cantidad_recibida' => 10]);

        $d = $this->datos();

        $this->assertEquals(10, $d['cifras']['recibido']);
        $this->assertEquals(50, $this->etapas($d)['por_pasar']);
        $this->assertSame(2, $d['etapas'][0]['registros']);
        $this->assertCount(1, $d['lista']);
    }

    public function test_rechazada_no_cuenta(): void
    {
        $this->recepcion(['cantidad_recibida' => 10]);
        $this->proceso($this->recepcion(['status' => 'rechazada']), 'en_proceso', 80, 80);

        $d = $this->datos();

        $this->assertEquals(['por_pasar' => 10, 'listo_produccion' => 0, 'en_proceso' => 0, 'empacado' => 0], $this->etapas($d));
        $this->assertSame(0, $d['etapas'][2]['registros']);
        // Sí se recibió: cuenta en lo recibido, como en Ejecutivo.
        $this->assertEquals(110, $d['cifras']['recibido']);
        $this->assertSame('Rechazada', $d['lista'][0]['etapa']);
    }

    public function test_lo_consumido_de_mas_no_infla_el_balance(): void
    {
        // Recibe 100: hay 30 en línea y dos cerrados que consumieron 80 y 25.
        $r = $this->recepcion();
        $this->proceso($r, 'procesado', 80);
        $this->proceso($r, 'procesado', 25);
        $this->proceso($r, 'en_proceso', 30, 30);
        // La etapa activa sola ya rebasa lo recibido.
        $this->proceso($this->recepcion(['cantidad_recibida' => 10]), 'en_proceso', 12, 12);
        $this->recepcion(['cantidad_recibida' => 5]);

        $d = $this->datos();

        $this->assertEquals(['por_pasar' => 5, 'listo_produccion' => 0, 'en_proceso' => 40, 'empacado' => 70], $this->etapas($d));
        $this->assertEquals(['excedente' => 37, 'rechazado' => 0], $d['balance']);
        $this->assertEquals($d['cifras']['recibido'], array_sum($this->etapas($d)) + $d['balance']['rechazado']);
    }

    public function test_balance_mas_rechazado_es_lo_recibido_en_la_temporada(): void
    {
        $tipo = $this->tipo('KG', 1);
        $this->recepcion(['cantidad_recibida' => 1500, 'tipo_carga_id' => $tipo->id, 'fecha_recepcion' => '2026-02-01']);
        $this->proceso($this->recepcion(['cantidad_recibida' => 2000, 'tipo_carga_id' => $tipo->id]), 'procesado', 2400);
        $this->proceso(
            $this->recepcion(['cantidad_recibida' => 700, 'tipo_carga_id' => $tipo->id, 'status' => 'rechazada', 'fecha_recepcion' => '2026-02-01']),
            'en_proceso', 900, 900,
        );

        $d = $this->datos(['periodo' => 'temporada']);

        $this->assertEquals(['excedente' => 0.4, 'rechazado' => 0.7], $d['balance']);
        $this->assertEquals(4.2, $d['cifras']['recibido']);
        $this->assertEquals($d['cifras']['recibido'], array_sum($this->etapas($d)) + $d['balance']['rechazado']);
        // Como el balance, lo rechazado no depende del periodo.
        $this->assertSame($d['balance'], $this->datos()['balance']);
    }

    public function test_lavado_se_omite_sin_hidrotermico(): void
    {
        $r = $this->recepcion();
        $sinLavado = ['por_pasar', 'listo_produccion', 'en_proceso', 'empacado'];

        $this->assertSame($sinLavado, array_column($this->datos()['etapas'], 'clave'));

        $this->entity->forceFill(['usa_hidrotermico' => true])->save();
        $this->assertSame(self::ETAPAS, array_column($this->datos()['etapas'], 'clave'));
        $this->assertSame(self::ETAPAS, array_column($this->datos(['entity_id' => $this->entity->id])['etapas'], 'clave'));

        // Con algo dentro, su etapa aparece aunque el empaque no use hidrotérmico.
        $this->entity->forceFill(['usa_hidrotermico' => false])->save();
        $this->proceso($r, 'enfriando', 5, 5);
        $this->assertSame(
            ['por_pasar', 'enfriando', 'listo_produccion', 'en_proceso', 'empacado'],
            array_column($this->datos()['etapas'], 'clave'),
        );
    }

    public function test_cada_desglose_suma_lo_recibido(): void
    {
        $lote = Lote::create([
            'zona_cultivo_id' => ZonaCultivo::create(['nombre' => 'Zona Sur', 'is_active' => true])->id,
            'productor_id' => $this->productorSecundario->id,
            'nombre' => 'Lote 2',
            'is_active' => true,
        ]);
        $kent = Variedad::create(['cultivo_id' => $this->cultivo->id, 'nombre' => 'Kent', 'user_id' => $this->actingUser->id]);
        $this->recepcion(['cantidad_recibida' => 10]);
        $this->recepcion(['cantidad_recibida' => 25, 'lote_id' => $lote->id, 'productor_id' => $this->productorSecundario->id, 'variedad_id' => $kent->id]);
        $this->recepcion(['cantidad_recibida' => 4, 'lote_id' => null, 'productor_id' => null, 'variedad_id' => null]);

        $d = $this->datos();

        foreach (['productor', 'zona', 'lote', 'variedad'] as $campo) {
            $this->assertEquals($d['cifras']['recibido'], array_sum(array_column($d['por'][$campo], 'cantidad')), $campo);
            $this->assertSame(3, array_sum(array_column($d['por'][$campo], 'recepciones')), $campo);
        }
        $this->assertEquals([
            ['nombre' => 'María López', 'cantidad' => 25, 'recepciones' => 1],
            ['nombre' => 'Juan Pérez', 'cantidad' => 10, 'recepciones' => 1],
            ['nombre' => 'Sin productor', 'cantidad' => 4, 'recepciones' => 1],
        ], $d['por']['productor']);
        $this->assertSame(['Zona Sur', 'Zona Norte', 'Sin zona'], array_column($d['por']['zona'], 'nombre'));
        $this->assertSame(['Lote 2', 'Lote 1', 'Sin lote'], array_column($d['por']['lote'], 'nombre'));
        $this->assertSame(['Kent', 'Ataulfo', 'Sin variedad'], array_column($d['por']['variedad'], 'nombre'));
    }

    public function test_lista_completa_y_mas_reciente_primero(): void
    {
        $vieja = $this->recepcion(['fecha_recepcion' => '2026-02-01', 'peso_bascula' => 1990]);
        $nueva = $this->recepcion(['lote_id' => null]);

        $d = $this->datos(['periodo' => 'temporada']);

        $this->assertEquals([
            ['id' => $nueva->id, 'fecha' => self::HOY, 'folio' => $nueva->folio_recepcion, 'productor' => 'Juan Pérez', 'lote' => 'Sin lote', 'cantidad' => 100, 'kilos' => 2000, 'etapa' => 'Por pasar a proceso'],
            ['id' => $vieja->id, 'fecha' => '2026-02-01', 'folio' => $vieja->folio_recepcion, 'productor' => 'Juan Pérez', 'lote' => 'Lote 1', 'cantidad' => 100, 'kilos' => 1990, 'etapa' => 'Por pasar a proceso'],
        ], $d['lista']);
        $this->assertSame(['2026-02-01', self::HOY], array_column($d['por_dia'], 'fecha'));
    }

    public function test_filtro_por_zona(): void
    {
        $sur = ZonaCultivo::create(['nombre' => 'Zona Sur', 'is_active' => true]);
        $this->proceso($this->recepcion(['cantidad_recibida' => 10]), 'en_proceso', 4, 4);
        $this->proceso($this->recepcion(['cantidad_recibida' => 25, 'zona_cultivo_id' => $sur->id]), 'en_proceso', 5, 5);

        $d = $this->datos(['zona_cultivo_id' => $sur->id]);

        $this->assertNull($d['sin_origen']);
        $this->assertEquals(25, $d['cifras']['recibido']);
        $this->assertEquals(25, $d['por_dia'][0]['cantidad']);
        $this->assertEquals(20, $this->etapas($d)['por_pasar']);
        $this->assertEquals(5, $this->etapas($d)['en_proceso']);
        $this->assertSame(['Zona Sur'], array_column($d['por']['zona'], 'nombre'));
        $this->assertCount(1, $d['lista']);
        // Las opciones no se encogen con el filtro.
        $this->assertCount(2, $d['opciones']['zonas']);
    }

    public function test_sin_recepciones_y_consultas_fijas(): void
    {
        $d = $this->datos();

        $this->assertEquals(0, $d['cifras']['recibido']);
        $this->assertNull($d['cifras']['promedio']);
        $this->assertSame([], $d['lista']);
        $this->assertSame([], $d['por']['productor']);

        $consultas = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->datos(['periodo' => 'temporada']);

            return count(DB::getQueryLog());
        };
        $this->proceso($this->recepcion(), 'en_proceso', 1, 1);
        $una = $consultas();
        for ($i = 0; $i < 5; $i++) {
            $this->proceso($this->recepcion(), 'en_proceso', 1, 1);
        }

        $this->assertSame($una, $consultas());
    }
}
