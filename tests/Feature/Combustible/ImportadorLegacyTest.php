<?php

namespace Tests\Feature\Combustible;

use App\Models\ActivityLog;
use App\Models\Combustible\CombustibleMovimiento;
use App\Models\Combustible\CombustibleVinculoDispensador;
use App\Models\CosteoAgricola;
use App\Models\Lote;
use App\Models\Temporada;
use App\Services\Combustible\Legacy\ImportadorLegacy;
use App\Services\Combustible\Legacy\LectorLegacy;
use App\Services\Combustible\ResolutorDispensador;
use App\Services\Combustible\SincronizadorDispensador;
use App\Services\Combustible\VerificadorTanques;
use App\Support\Combustible\ClaveExterna;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Concerns\CreatesCombustibleFixtures;
use Tests\TestCase;

/** Importación del historial de la versión vieja (plan 4, tarea 5). */
class ImportadorLegacyTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCombustibleFixtures;

    private const TALLER = 'SF-AF-900001';

    private const MOVIL = 'SF-AF-900002';

    private const TRACTOR = 'SF-AF-900003';

    /** @var list<array<string, mixed>> filas que devuelve el lector falso */
    private array $filasViejas = [];

    private int $lecturas = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCombustibleFixtures();

        $prueba = $this;
        $this->app->instance(LectorLegacy::class, new class($prueba) implements LectorLegacy
        {
            public function __construct(private ImportadorLegacyTest $prueba) {}

            public function leer(): array
            {
                return $this->prueba->leerFilasFalsas();
            }
        });

        // El «Lote 1» viejo ya está ligado al lote del sistema.
        $this->vinculoLote('Lote 1', $this->lote->id);
    }

    /** Lo usa el lector falso. @return list<array<string, mixed>> */
    public function leerFilasFalsas(): array
    {
        $this->lecturas++;

        return $this->filasViejas;
    }

    private function vieja(int $id, string $tipo, string $fechaHora, string $tanque, float $litros, array $extra = []): array
    {
        return array_merge([
            'id' => $id, 'tipo' => $tipo, 'fecha_hora' => $fechaHora, 'tanque_codigo' => $tanque,
            'maquina_codigo' => null, 'maquina_nombre' => null, 'lote_id' => null, 'lote_nombre' => null,
            'operador' => null, 'actividad' => null, 'litros' => $litros, 'observaciones' => null,
            'origen_sync' => 'MANUAL', 'id_externo' => null,
        ], $extra);
    }

    private function despachoViejo(int $id, string $fechaHora, string $tanque, float $litros, ?string $lote = 'Lote 1', array $extra = []): array
    {
        return $this->vieja($id, 'DESPACHO', $fechaHora, $tanque, $litros, array_merge([
            'maquina_codigo' => self::TRACTOR, 'maquina_nombre' => 'Tractor John Deere', 'lote_nombre' => $lote,
            'operador' => 'Juan Pérez', 'actividad' => 'Rastreo',
        ], $extra));
    }

    private function vinculoLote(string $nombre, ?int $loteId): CombustibleVinculoDispensador
    {
        return CombustibleVinculoDispensador::create([
            'enterprise_id' => $this->empresa->id, 'tipo' => CombustibleVinculoDispensador::TIPO_LOTE,
            'clave_externa' => ClaveExterna::lote($nombre), 'nombre_externo' => $nombre, 'lote_id' => $loteId,
        ]);
    }

    private function otroLote(string $nombre): Lote
    {
        return Lote::create([
            'productor_id' => $this->lote->productor_id, 'zona_cultivo_id' => $this->lote->zona_cultivo_id,
            'nombre' => $nombre, 'is_active' => true,
        ]);
    }

    private function importar(bool $dryRun = false): array
    {
        return app(ImportadorLegacy::class)->importar($this->empresa->id, $this->usuario->id, $dryRun);
    }

    private function legacy(int $id): CombustibleMovimiento
    {
        return CombustibleMovimiento::where('legacy_id', (string) $id)->sole();
    }

    private function lineaDe(CombustibleMovimiento $m): ?CosteoAgricola
    {
        return CosteoAgricola::where('tipo_fuente', CosteoAgricola::TIPO_FUENTE_COMBUSTIBLE)->where('fuente_id', $m->id)->first();
    }

    /** Factura (relleno ya importado) + despacho a lote + traspaso al móvil empatado con su relleno + despacho del móvil. */
    private function historialBasico(): void
    {
        $this->rellenar($this->taller, '2026-03-01 00:00:00', 1000, 25000);
        $this->filasViejas = [
            $this->vieja(1, 'RELLENO', '2026-03-01 07:00:00', self::TALLER, 1000),
            $this->despachoViejo(2, '2026-03-02 08:00:00', self::TALLER, 100),
            $this->vieja(3, 'DESPACHO', '2026-03-02 09:00:00', self::TALLER, 200, ['maquina_codigo' => self::MOVIL, 'maquina_nombre' => 'Tanque móvil']),
            $this->vieja(4, 'RELLENO', '2026-03-02 09:30:00', self::MOVIL, 200.2),
            $this->despachoViejo(5, '2026-03-03 10:00:00', self::MOVIL, 50),
            // Relleno del móvil sin salida del taller: entra como traspaso nuevo con solo legacy_id_entrada.
            $this->vieja(6, 'RELLENO', '2026-03-04 07:00:00', self::MOVIL, 300),
        ];
    }

    public function test_importa_rellenos_despachos_y_traspasos_con_su_costo(): void
    {
        $this->historialBasico();

        $r = $this->importar();

        $this->assertSame(4, $r['nuevos']);
        $this->assertSame(0, $r['ya_importados']);
        $this->assertSame([1], $r['rellenos_ignorados']);
        $this->assertSame(1, $r['traspasos_empatados']);
        $this->assertSame([6], $r['rellenos_sin_salida']);

        $d2 = $this->legacy(2);
        $this->assertSame(CombustibleMovimiento::TIPO_DESPACHO, $d2->tipo);
        $this->assertSame(CombustibleMovimiento::ORIGEN_IMPORTACION, $d2->origen);
        $this->assertSame($this->tractor->id, $d2->fixed_asset_id);
        $this->assertSame($this->lote->id, $d2->lote_id);
        $this->assertSame('vigente', $d2->estado);
        $this->assertSame('Juan Pérez', $d2->operador_nombre);
        $this->assertEquals(2500.00, $d2->importe);
        $this->assertEquals(2500.00, $this->lineaDe($d2)->costo_total);
        $this->assertSame($this->temporada->id, $this->lineaDe($d2)->temporada_id);

        $salida = $this->legacy(3);
        $entrada = $this->legacy(4);
        $this->assertSame(CombustibleMovimiento::TIPO_TRASPASO_SALIDA, $salida->tipo);
        $this->assertSame(CombustibleMovimiento::TIPO_TRASPASO_ENTRADA, $entrada->tipo);
        $this->assertSame($entrada->id, $salida->traspaso_par_id);
        $this->assertSame($this->movil->id, $entrada->tanque_id);
        $this->assertEquals(5000.00, $salida->importe);

        $d5 = $this->legacy(5);
        $this->assertSame($this->movil->id, $d5->tanque_id);
        $this->assertEquals(1250.00, $d5->importe);
        $this->assertEquals(1250.00, $this->lineaDe($d5)->costo_total);

        $entrada6 = $this->legacy(6);
        $this->assertSame(CombustibleMovimiento::TIPO_TRASPASO_ENTRADA, $entrada6->tipo);
        $this->assertSame($this->taller->id, $entrada6->par->tanque_id);
        $this->assertNull($entrada6->par->legacy_id);

        $this->assertSame([], app(VerificadorTanques::class)->verificar(false));
        $this->assertSame(['Tanque del taller', 'Tanque móvil'], array_column($r['por_tanque'], 'tanque'));
        $this->assertSame([], $r['existencias_negativas']);
        $this->assertSame([], $r['despachos_sin_costo']);
    }

    public function test_importar_dos_veces_no_duplica_nada(): void
    {
        $this->historialBasico();
        $this->importar();
        $antes = [
            'mov' => CombustibleMovimiento::count(),
            'lineas' => CosteoAgricola::withTrashed()->count(),
            'logs' => ActivityLog::count(),
        ];
        $existencias = [$this->taller->refresh()->existencia_litros, $this->movil->refresh()->existencia_litros];

        $r = $this->importar();

        $this->assertSame(0, $r['nuevos']);
        $this->assertSame(4, $r['ya_importados']);
        $this->assertSame(0, $r['ya_sincronizados']);
        $this->assertSame($antes['mov'], CombustibleMovimiento::count());
        $this->assertSame($antes['lineas'], CosteoAgricola::withTrashed()->count());
        $this->assertSame($antes['logs'], ActivityLog::count());
        $this->assertSame(1, CombustibleMovimiento::where('legacy_id', '4')->count());
        $this->assertSame(1, CombustibleMovimiento::where('legacy_id', '6')->count());
        $this->assertEquals($existencias, [$this->taller->refresh()->existencia_litros, $this->movil->refresh()->existencia_litros]);
    }

    public function test_dispensador_conserva_id_externo_y_la_sincronizacion_no_lo_duplica(): void
    {
        $this->rellenar($this->taller, '2026-03-01 00:00:00', 1000, 25000);
        $this->filasViejas = [
            $this->despachoViejo(7, '2026-03-02 10:00:00', self::TALLER, 40, 'Lote 1', [
                'origen_sync' => 'DISPENSADOR', 'id_externo' => '101',
            ]),
        ];

        $r = $this->importar();

        $this->assertSame(1, $r['nuevos']);
        $m = $this->legacy(7);
        $this->assertSame(CombustibleMovimiento::ORIGEN_DISPENSADOR, $m->origen);
        $this->assertSame('101', $m->id_externo);

        config([
            'combustible.dispensador.url' => 'https://dispensario.test/api',
            'combustible.dispensador.token' => 'token-de-prueba',
            'combustible.dispensador.tanque_id' => (string) $this->taller->id,
            'combustible.dispensador.usuario_id' => (string) $this->usuario->id,
            'combustible.dispensador.habilitado' => true,
            'combustible.dispensador.margen_dias' => 2,
            'combustible.dispensador.dias_iniciales' => 7,
            'combustible.dispensador.ventana_dias' => 7,
            'combustible.dispensador.reintento_ms' => 0,
        ]);
        Sleep::fake();
        Carbon::setTestNow('2026-03-03 12:00:00');
        Http::fake(['dispensario.test/*' => Http::response(['error' => false, 'data' => [[
            'id' => 101, 'folio' => 'F-9', 'fecha_hora' => '2026-03-02 10:00:00', 'volumen' => '40',
            'vehiculo_id' => 15, 'vehiculo_nombre' => 'Tractor 15', 'lote_nombre' => 'Lote 1',
        ]]])]);

        try {
            $sync = app(SincronizadorDispensador::class)->sincronizar('manual');
        } finally {
            Carbon::setTestNow();
        }

        $this->assertSame(0, $sync->nuevas);
        $this->assertSame(1, $sync->duplicadas);
        $this->assertSame(1, CombustibleMovimiento::where('id_externo', '101')->count());
    }

    public function test_una_carga_que_ya_trajo_la_sincronizacion_no_se_vuelve_a_importar(): void
    {
        $this->rellenar($this->taller, '2026-03-01 00:00:00', 1000, 25000);
        $this->despachar($this->taller, '2026-03-02 10:00:00', 40, [
            'origen' => CombustibleMovimiento::ORIGEN_DISPENSADOR, 'id_externo' => '101',
        ]);
        $this->filasViejas = [
            $this->despachoViejo(7, '2026-03-02 10:00:00', self::TALLER, 40, 'Lote 1', ['origen_sync' => 'DISPENSADOR', 'id_externo' => '101']),
            $this->despachoViejo(8, '2026-03-02 11:00:00', self::TALLER, 10),
        ];

        $r = $this->importar();

        $this->assertSame(1, $r['nuevos']);
        $this->assertSame(0, $r['ya_importados']);
        $this->assertSame(1, $r['ya_sincronizados']);
        $this->assertSame(1, CombustibleMovimiento::where('id_externo', '101')->count());
        $this->assertSame(0, CombustibleMovimiento::where('legacy_id', '7')->count());
        $this->assertSame(1, CombustibleMovimiento::where('legacy_id', '8')->count());
    }

    public function test_despacho_sin_lote_ligado_queda_por_revisar_y_se_resuelve_al_ligar(): void
    {
        $this->rellenar($this->taller, '2026-03-01 00:00:00', 1000, 25000);
        $this->filasViejas = [$this->despachoViejo(9, '2026-03-02 08:00:00', self::TALLER, 100, 'Lote  Norte')];

        $r = $this->importar();

        $m = $this->legacy(9);
        $this->assertSame('por_revisar', $m->estado);
        $this->assertSame(CombustibleMovimiento::MOTIVO_LOTE_SIN_LIGAR, $m->motivo_revision);
        $this->assertSame('Lote  Norte', $m->lote_externo);
        $this->assertNull($this->lineaDe($m));
        $this->assertSame([['nombre' => 'Lote  Norte', 'despachos' => 1]], $r['lotes_sin_ligar']);
        $this->assertSame(['lote_sin_ligar' => 1], $r['por_revisar']);

        $vinculo = $this->vinculoLote('lote norte', $this->lote->id);
        $resueltos = app(ResolutorDispensador::class)->resolverLote($vinculo, $this->usuario->id);

        $this->assertSame(1, $resueltos);
        $m->refresh();
        $this->assertSame('vigente', $m->estado);
        $this->assertSame($this->lote->id, $m->lote_id);
        $this->assertEquals(2500.00, $this->lineaDe($m)->costo_total);

        $r2 = $this->importar();
        $this->assertSame(0, $r2['nuevos']);
        $this->assertSame([], $r2['por_revisar']);
    }

    public function test_despacho_sin_temporada_se_resuelve_al_dar_de_alta_la_temporada(): void
    {
        $this->rellenar($this->taller, '2026-03-01 00:00:00', 1000, 25000);
        $lote2 = $this->otroLote('Lote 2');
        $lote3 = $this->otroLote('Lote 3');
        $this->vinculoLote('Lote 2', $lote2->id);
        $this->vinculoLote('Lote 3', $lote3->id);
        $this->filasViejas = [
            $this->despachoViejo(10, '2026-03-02 08:00:00', self::TALLER, 100, 'Lote 2'),
            $this->despachoViejo(11, '2026-03-02 09:00:00', self::TALLER, 100, 'Lote 3'),
        ];

        $r = $this->importar();

        foreach ([10, 11] as $id) {
            $m = $this->legacy($id);
            $this->assertSame('por_revisar', $m->estado);
            $this->assertSame('sin_temporada', $m->motivo_revision);
            $this->assertNull($this->lineaDe($m));
        }
        $this->assertSame(['sin_temporada' => 2], $r['por_revisar']);

        // Lote 2 entra a la temporada abierta; Lote 3 a una temporada ya cerrada que cubre la fecha.
        $this->sembrarLoteEnTemporada($lote2, $this->temporada);
        $cerrada = Temporada::create([
            'cultivo_id' => $this->cultivoCombustible->id, 'nombre' => 'Elote Mochis vieja', 'locacion' => 'Los Mochis',
            'folio_temporada' => $this->cultivoCombustible->id . '-002', 'año_inicio' => 2026, 'año_fin' => 2026,
            'fecha_inicio' => '2026-02-01', 'fecha_fin' => '2026-06-30', 'user_id' => $this->usuario->id,
            'estado' => 'cerrada',
        ]);
        $this->sembrarLoteEnTemporada($lote3, $cerrada);

        $r2 = $this->importar();

        $this->assertSame(0, $r2['nuevos']);
        $this->assertSame(['revisados' => 2, 'resueltos' => 2], $r2['temporadas_reintentadas']);
        $this->assertSame([], $r2['por_revisar']);
        $this->assertSame([], $r2['sin_temporada']);
        $m10 = $this->legacy(10);
        $m11 = $this->legacy(11);
        $this->assertSame('vigente', $m10->estado);
        $this->assertSame($this->temporada->id, $this->lineaDe($m10)->temporada_id);
        $this->assertSame('vigente', $m11->estado);
        $this->assertSame($cerrada->id, $this->lineaDe($m11)->temporada_id);
        $this->assertEquals(2500.00, $this->lineaDe($m11)->costo_total);
    }

    public function test_despacho_antes_de_su_factura_queda_negativo_y_se_corrige(): void
    {
        $this->filasViejas = [$this->despachoViejo(12, '2026-03-02 08:00:00', self::TALLER, 100)];

        $r = $this->importar();

        $this->assertSame(1, $r['nuevos']);
        $this->assertSame([[
            'tanque' => 'Tanque del taller', 'primera_fecha' => '2026-03-02 08:00:00', 'minimo' => -100.0,
        ]], $r['existencias_negativas']);
        $this->assertSame([['tanque' => 'Tanque del taller', 'despachos' => 1, 'litros' => 100.0]], $r['despachos_sin_costo']);
        $this->assertEquals(0, $this->legacy(12)->importe);

        // Llega después la factura anterior al despacho.
        $this->rellenar($this->taller, '2026-03-01 00:00:00', 1000, 25000);
        $r2 = $this->importar();

        $this->assertSame(0, $r2['nuevos']);
        $this->assertEquals(2500.00, $this->legacy(12)->importe);
        $this->assertEquals(2500.00, $this->lineaDe($this->legacy(12))->costo_total);
        $this->assertSame([], $r2['existencias_negativas']);
        $this->assertSame([], $r2['despachos_sin_costo']);
    }

    public function test_dry_run_no_deja_rastro_y_reporta_lo_mismo_que_la_corrida_real(): void
    {
        $this->temporada->update(['estado' => 'cerrada']);
        $this->historialBasico();
        $this->filasViejas[] = $this->despachoViejo(13, '2026-03-05 08:00:00', self::TALLER, 30, 'Lote Fantasma');
        $antes = [
            'mov' => CombustibleMovimiento::count(),
            'lineas' => CosteoAgricola::withTrashed()->count(),
            'logs' => ActivityLog::count(),
        ];
        $existencia = $this->taller->refresh()->existencia_litros;

        $seco = $this->importar(true);

        $this->assertSame(5, $seco['nuevos']);
        $this->assertSame($antes['mov'], CombustibleMovimiento::count());
        $this->assertSame($antes['lineas'], CosteoAgricola::withTrashed()->count());
        $this->assertSame($antes['logs'], ActivityLog::count());
        $this->assertEquals($existencia, $this->taller->refresh()->existencia_litros);
        $this->assertEquals(0, $this->movil->refresh()->existencia_litros);

        $real = $this->importar();

        $this->assertSame($seco, $real);
        $this->assertSame($antes['lineas'] + 2, CosteoAgricola::withTrashed()->count());
        $this->assertGreaterThan($antes['logs'], ActivityLog::count());
    }

    public function test_reporta_las_temporadas_que_faltan_por_mes_y_lote(): void
    {
        $this->rellenar($this->taller, '2026-03-01 00:00:00', 1000, 25000);
        $lote2 = $this->otroLote('Lote 2');
        $lote3 = $this->otroLote('Lote 3');
        $this->vinculoLote('Lote 2', $lote2->id);
        $this->vinculoLote('Lote 3', $lote3->id);
        $this->filasViejas = [
            $this->despachoViejo(20, '2026-03-02 08:00:00', self::TALLER, 10, 'Lote 2'),
            $this->despachoViejo(21, '2026-03-20 08:00:00', self::TALLER, 10, 'Lote 2'),
            $this->despachoViejo(22, '2026-03-21 08:00:00', self::TALLER, 10, 'Lote 3'),
            $this->despachoViejo(23, '2026-04-02 08:00:00', self::TALLER, 10, 'Lote 2'),
            $this->despachoViejo(24, '2026-04-03 08:00:00', self::TALLER, 10, 'Lote 1'),
        ];

        $r = $this->importar();

        $this->assertSame([
            ['mes' => '2026-03', 'lote_id' => $lote2->id, 'lote' => 'Lote 2', 'despachos' => 2],
            ['mes' => '2026-03', 'lote_id' => $lote3->id, 'lote' => 'Lote 3', 'despachos' => 1],
            ['mes' => '2026-04', 'lote_id' => $lote2->id, 'lote' => 'Lote 2', 'despachos' => 1],
        ], $r['sin_temporada']);
        $this->assertSame(['sin_temporada' => 4], $r['por_revisar']);
    }

    public function test_los_meses_con_despachos_sin_lote_quedan_por_repartir(): void
    {
        $this->rellenar($this->taller, '2026-03-01 00:00:00', 1000, 25000);
        $this->filasViejas = [
            $this->despachoViejo(30, '2026-03-02 08:00:00', self::TALLER, 10, null),
            $this->despachoViejo(31, '2026-03-03 08:00:00', self::TALLER, 20, null),
            $this->despachoViejo(32, '2026-04-03 08:00:00', self::TALLER, 5, null),
        ];

        $r = $this->importar();

        $this->assertSame([
            ['tanque' => 'Tanque del taller', 'mes' => '2026-03', 'despachos' => 2, 'litros' => 30.0],
            ['tanque' => 'Tanque del taller', 'mes' => '2026-04', 'despachos' => 1, 'litros' => 5.0],
        ], $r['meses_por_repartir']);
    }

    public function test_un_relleno_viejo_del_taller_no_se_importa_y_se_lista(): void
    {
        $this->filasViejas = [$this->vieja(40, 'RELLENO', '2026-03-01 07:00:00', self::TALLER, 1000)];

        $r = $this->importar();

        $this->assertSame(0, $r['nuevos']);
        $this->assertSame([40], $r['rellenos_ignorados']);
        $this->assertSame(0, CombustibleMovimiento::count());
    }

    // ---- Comando ----

    public function test_comando_falla_sin_usuario(): void
    {
        config(['combustible.dispensador.usuario_id' => null]);
        $this->filasViejas = [$this->despachoViejo(50, '2026-03-02 08:00:00', self::TALLER, 10)];

        $this->artisan('combustible:importar-legacy')
            ->expectsOutputToContain('usuario')
            ->assertExitCode(1);

        $this->assertSame(0, $this->lecturas);
        $this->assertSame(0, CombustibleMovimiento::count());
    }

    public function test_comando_imprime_el_reporte(): void
    {
        $this->historialBasico();

        $this->artisan('combustible:importar-legacy', ['--usuario' => $this->usuario->id, '--empresa' => 'splendidfarms'])
            ->expectsOutputToContain('Nuevos: 4')
            ->expectsOutputToContain('Tanque del taller')
            ->assertExitCode(0);

        $this->assertSame(1, CombustibleMovimiento::where('legacy_id', '2')->count());

        $this->artisan('combustible:importar-legacy', ['--usuario' => $this->usuario->id, '--dry-run' => true])
            ->expectsOutputToContain('simulación')
            ->expectsOutputToContain('Ya importados: 4')
            ->assertExitCode(0);
    }

    public function test_comando_sin_conexion_legacy_da_un_mensaje_claro_sin_datos_de_conexion(): void
    {
        $this->app->instance(LectorLegacy::class, new class implements LectorLegacy
        {
            public function leer(): array
            {
                throw new \PDOException('SQLSTATE[08001]: no se pudo abrir host=servidor-secreto;Database=BaseSecreta usuario-secreto clave-secreta');
            }
        });

        $this->artisan('combustible:importar-legacy', ['--usuario' => $this->usuario->id])
            ->expectsOutputToContain('No se pudo leer el historial de la versión vieja')
            ->doesntExpectOutputToContain('servidor-secreto')
            ->doesntExpectOutputToContain('usuario-secreto')
            ->doesntExpectOutputToContain('clave-secreta')
            ->doesntExpectOutputToContain('SQLSTATE')
            ->assertExitCode(1);

        $this->assertSame(0, CombustibleMovimiento::count());
    }

    public function test_sin_tanque_con_dispensador_falla_en_espanol(): void
    {
        $this->historialBasico();
        \Illuminate\Support\Facades\DB::table('combustible_tanques')->update(['tiene_dispensador' => false]);

        try {
            $this->importar();
            $this->fail('Debió lanzar InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('No hay un tanque con dispensador en la empresa: márcalo antes de importar.', $e->getMessage());
        }
        $this->assertSame(1, CombustibleMovimiento::count()); // solo la factura de historialBasico()

        $this->artisan('combustible:importar-legacy', ['--usuario' => $this->usuario->id])
            ->expectsOutputToContain('No hay un tanque con dispensador')
            ->assertExitCode(1);
    }

    public function test_con_dos_tanques_con_dispensador_falla_en_espanol(): void
    {
        $this->historialBasico();
        \Illuminate\Support\Facades\DB::table('combustible_tanques')->update(['tiene_dispensador' => true]);

        try {
            $this->importar();
            $this->fail('Debió lanzar InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Hay varios tanques con dispensador en la empresa: deja marcado solo uno antes de importar.', $e->getMessage());
        }

        $this->artisan('combustible:importar-legacy', ['--usuario' => $this->usuario->id])
            ->expectsOutputToContain('Hay varios tanques con dispensador')
            ->assertExitCode(1);
        $this->assertSame(1, CombustibleMovimiento::count());
    }

    public function test_un_error_inesperado_da_un_mensaje_generico_y_solo_registra_la_clase(): void
    {
        \Illuminate\Support\Facades\Log::spy();
        $this->mock(ImportadorLegacy::class, function ($mock) {
            $mock->shouldReceive('importar')->andThrow(new \RuntimeException('secreto-de-prueba'));
        });

        $this->artisan('combustible:importar-legacy', ['--usuario' => $this->usuario->id])
            ->expectsOutputToContain('La importación falló por un error inesperado. Revisa el registro de la aplicación.')
            ->doesntExpectOutputToContain('secreto-de-prueba')
            ->assertExitCode(1);

        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')->once()->withArgs(
            fn ($mensaje, $contexto = []) => ! str_contains((string) $mensaje, 'secreto-de-prueba')
                && $contexto === ['excepcion' => \RuntimeException::class]
        );
    }

    public function test_un_relleno_tardio_del_movil_que_empata_con_una_salida_ya_importada_se_reporta(): void
    {
        $this->rellenar($this->taller, '2026-03-01 00:00:00', 1000, 25000);
        $this->filasViejas = [
            $this->vieja(3, 'DESPACHO', '2026-03-02 09:00:00', self::TALLER, 200, ['maquina_codigo' => self::MOVIL, 'maquina_nombre' => 'Tanque móvil']),
        ];
        $primera = $this->importar();
        $this->assertSame(1, $primera['nuevos']);
        $this->assertSame(0, $primera['traspasos_con_un_lado_importado']);
        $this->assertSame([], $primera['rellenos_sin_salida']);

        // Aparece después el relleno del móvil: ahora el planificador lo junta con la salida ya importada.
        $this->filasViejas[] = $this->vieja(4, 'RELLENO', '2026-03-02 09:30:00', self::MOVIL, 200.0);
        $movimientos = CombustibleMovimiento::count();

        $r = $this->importar();

        $this->assertSame(0, $r['nuevos']);
        $this->assertSame(1, $r['ya_importados']);
        $this->assertSame(1, $r['traspasos_con_un_lado_importado']);
        $this->assertSame(0, $r['salidas_tardias_importadas']);
        $this->assertSame($movimientos, CombustibleMovimiento::count());
        $this->assertSame(0, CombustibleMovimiento::where('legacy_id', '4')->count());

        $this->artisan('combustible:importar-legacy', ['--usuario' => $this->usuario->id])
            ->expectsOutputToContain('1 relleno(s) tardío(s) del móvil no se importaron')
            ->doesntExpectOutputToContain('salida(s) del tanque con dispensador capturada(s) tarde')
            ->assertExitCode(0);
    }

    public function test_una_salida_del_taller_capturada_tarde_se_importa_aunque_su_relleno_ya_este_ligado(): void
    {
        $this->rellenar($this->taller, '2026-03-01 00:00:00', 1000, 25000);
        $salida = fn (int $id, string $fechaHora) => $this->vieja($id, 'DESPACHO', $fechaHora, self::TALLER, 100, [
            'maquina_codigo' => self::MOVIL, 'maquina_nombre' => 'Tanque móvil',
        ]);
        // Corrida 1: el relleno R1 (4) empata con la salida D1 (3).
        $this->filasViejas = [
            $salida(3, '2026-03-10 09:00:00'),
            $this->vieja(4, 'RELLENO', '2026-03-10 10:00:00', self::MOVIL, 100),
        ];
        $primera = $this->importar();
        $this->assertSame(1, $primera['nuevos']);
        $this->assertSame('4', $this->legacy(3)->par->legacy_id);

        // Se captura tarde la salida D2 (5), más temprana: el planificador ahora junta R1 con D2 y deja D1 sola.
        $this->filasViejas[] = $salida(5, '2026-03-10 08:00:00');

        $r = $this->importar();

        $this->assertSame(1, $r['nuevos']);
        $this->assertSame(1, $r['salidas_tardias_importadas']);
        $this->assertSame(0, $r['traspasos_con_un_lado_importado']);
        $this->assertSame(1, $r['ya_importados']); // (D1, sin relleno)
        $d2 = $this->legacy(5);
        $this->assertSame(CombustibleMovimiento::TIPO_TRASPASO_SALIDA, $d2->tipo);
        $this->assertSame($this->movil->id, $d2->par->tanque_id);
        $this->assertNull($d2->par->legacy_id);
        $this->assertSame(1, CombustibleMovimiento::where('legacy_id', '4')->count());
        $this->assertEquals(800, $this->taller->refresh()->existencia_litros);
        $this->assertEquals(200, $this->movil->refresh()->existencia_litros);
        $this->assertSame([], app(VerificadorTanques::class)->verificar(false));

        $movimientos = CombustibleMovimiento::count();
        $tercera = $this->importar();

        $this->assertSame(0, $tercera['nuevos']);
        $this->assertSame(0, $tercera['salidas_tardias_importadas']);
        $this->assertSame(0, $tercera['traspasos_con_un_lado_importado']);
        $this->assertSame($movimientos, CombustibleMovimiento::count());
        $this->assertEquals(800, $this->taller->refresh()->existencia_litros);
        $this->assertEquals(200, $this->movil->refresh()->existencia_litros);
    }

    public function test_la_salida_tardia_de_un_relleno_sin_salida_no_se_cuenta_doble(): void
    {
        $this->rellenar($this->taller, '2026-03-01 00:00:00', 1000, 25000);
        // Corrida 1: solo el relleno del móvil → traspaso automático desde el taller (salida sin legacy_id).
        $this->filasViejas = [$this->vieja(4, 'RELLENO', '2026-03-10 10:00:00', self::MOVIL, 100)];
        $primera = $this->importar();
        $this->assertSame([4], $primera['rellenos_sin_salida']);
        $this->assertNull($this->legacy(4)->par->legacy_id);
        $saldos = [$this->taller->refresh()->existencia_litros, $this->movil->refresh()->existencia_litros];
        $movimientos = CombustibleMovimiento::count();

        // Se captura tarde la salida real del taller, mismo día y litros: el planificador la junta con el relleno 4.
        $this->filasViejas[] = $this->vieja(5, 'DESPACHO', '2026-03-10 09:00:00', self::TALLER, 100, [
            'maquina_codigo' => self::MOVIL, 'maquina_nombre' => 'Tanque móvil',
        ]);

        $r = $this->importar();

        $this->assertSame(0, $r['nuevos']);
        $this->assertSame(1, $r['salidas_tardias_de_relleno_sin_salida']);
        $this->assertSame(0, $r['salidas_tardias_importadas']);
        $this->assertSame(0, $r['traspasos_con_un_lado_importado']);
        $this->assertSame($movimientos, CombustibleMovimiento::count());
        $this->assertSame(0, CombustibleMovimiento::where('legacy_id', '5')->count());
        $this->assertEquals($saldos, [$this->taller->refresh()->existencia_litros, $this->movil->refresh()->existencia_litros]);
        $this->assertSame([], app(VerificadorTanques::class)->verificar(false));

        $tercera = $this->importar();
        $this->assertSame(0, $tercera['nuevos']);
        $this->assertSame(1, $tercera['salidas_tardias_de_relleno_sin_salida']);
        $this->assertSame($movimientos, CombustibleMovimiento::count());
        $this->assertEquals($saldos, [$this->taller->refresh()->existencia_litros, $this->movil->refresh()->existencia_litros]);

        $this->artisan('combustible:importar-legacy', ['--usuario' => $this->usuario->id])
            ->expectsOutputToContain('1 salida(s) real(es) del tanque con dispensador no se importaron')
            ->doesntExpectOutputToContain('se importaron como traspaso')
            ->assertExitCode(0);
        $this->assertSame($movimientos, CombustibleMovimiento::count());
    }

    public function test_una_carga_en_partes_no_se_cuenta_doble_ni_al_repetir(): void
    {
        $this->rellenar($this->taller, '2026-03-01 00:00:00', 1000, 25000);
        $this->filasViejas = [
            $this->vieja(3, 'DESPACHO', '2026-03-10 05:47:56', self::TALLER, 465.21, ['maquina_codigo' => self::MOVIL, 'maquina_nombre' => 'Tanque móvil']),
            $this->vieja(4, 'RELLENO', '2026-03-10 05:47:00', self::MOVIL, 200),
            $this->vieja(5, 'RELLENO', '2026-03-10 05:47:00', self::MOVIL, 265.21),
        ];

        $this->assertSame(1, $this->importar()['nuevos']);
        $this->assertEquals(465.21, $this->movil->refresh()->existencia_litros);
        $this->assertEquals(534.79, $this->taller->refresh()->existencia_litros);

        $segunda = $this->importar();
        $this->assertSame(0, $segunda['nuevos']);
        $this->assertSame(1, $segunda['ya_importados']);
        $this->assertSame(0, $segunda['traspasos_con_un_lado_importado']);
        $this->assertSame([], $segunda['cargas_dobles_ya_importadas']);
        $this->assertEquals(465.21, $this->movil->refresh()->existencia_litros);
    }

    public function test_avisa_si_una_parte_ya_se_habia_importado_con_salida_automatica(): void
    {
        $this->rellenar($this->taller, '2026-03-01 00:00:00', 1000, 25000);
        // Corrida 1: la primera parte aún no cuadra con la salida (es menos de la mitad y a otra hora del día siguiente).
        $this->filasViejas = [
            $this->vieja(3, 'DESPACHO', '2026-03-10 05:47:56', self::TALLER, 465.21, ['maquina_codigo' => self::MOVIL, 'maquina_nombre' => 'Tanque móvil']),
            $this->vieja(4, 'RELLENO', '2026-03-11 05:47:00', self::MOVIL, 200),
        ];
        $this->assertSame([4], $this->importar()['rellenos_sin_salida']);

        $this->filasViejas[] = $this->vieja(5, 'RELLENO', '2026-03-11 05:47:00', self::MOVIL, 265.21);
        $r = $this->importar();
        $this->assertSame(0, $r['nuevos']);
        $this->assertSame([4], $r['cargas_dobles_ya_importadas']);

        $this->artisan('combustible:importar-legacy', ['--usuario' => $this->usuario->id])
            ->expectsOutputToContain('Cancela en pantalla el traspaso automático de las filas viejas #4.')
            ->assertExitCode(0);

        CombustibleMovimiento::where('legacy_id', '4')->update(['estado' => CombustibleMovimiento::ESTADO_CANCELADO]);
        $this->assertSame([], $this->importar()['cargas_dobles_ya_importadas']);
    }

    public function test_el_comando_avisa_de_las_salidas_tardias_importadas(): void
    {
        $this->rellenar($this->taller, '2026-03-01 00:00:00', 1000, 25000);
        $salida = fn (int $id, string $fechaHora) => $this->vieja($id, 'DESPACHO', $fechaHora, self::TALLER, 100, [
            'maquina_codigo' => self::MOVIL, 'maquina_nombre' => 'Tanque móvil',
        ]);
        $this->filasViejas = [$salida(3, '2026-03-10 09:00:00'), $this->vieja(4, 'RELLENO', '2026-03-10 10:00:00', self::MOVIL, 100)];
        $this->importar();
        $this->filasViejas[] = $salida(5, '2026-03-10 08:00:00');

        $this->artisan('combustible:importar-legacy', ['--usuario' => $this->usuario->id])
            ->expectsOutputToContain('1 salida(s) del tanque con dispensador capturada(s) tarde')
            ->expectsOutputToContain('si es un duplicado de otra salida, cancélala en pantalla')
            ->doesntExpectOutputToContain('relleno(s) tardío(s)')
            ->doesntExpectOutputToContain('no se importaron para no contar')
            ->assertExitCode(0);
    }

    public function test_la_empresa_por_omision_del_comando_sale_de_la_configuracion(): void
    {
        $this->historialBasico();
        config(['combustible.legacy.empresa' => 'empresa-que-no-existe']);

        $this->artisan('combustible:importar-legacy', ['--usuario' => $this->usuario->id])
            ->expectsOutputToContain('No existe la empresa «empresa-que-no-existe»')
            ->assertExitCode(1);

        // --empresa explícita gana sobre la configuración.
        $this->artisan('combustible:importar-legacy', ['--usuario' => $this->usuario->id, '--empresa' => 'splendidfarms'])
            ->expectsOutputToContain('Nuevos: 4')
            ->assertExitCode(0);
    }

    public function test_el_comando_no_menciona_los_traspasos_a_medias_si_no_hay(): void
    {
        $this->historialBasico();

        $this->artisan('combustible:importar-legacy', ['--usuario' => $this->usuario->id])
            ->doesntExpectOutputToContain('un solo lado')
            ->assertExitCode(0);
    }
}
