<?php

namespace Tests\Feature\Abastecimiento;

use App\Models\Abastecimiento\Convenio;
use App\Models\Abastecimiento\Cultivo;
use App\Models\Abastecimiento\Productor;
use App\Models\Abastecimiento\Variedad;
use App\Models\CRM\CrmProductoCalibre;
use App\Services\Abastecimiento\PreviaImportacionConvenio;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesAbastecimientoFixtures;
use Tests\TestCase;

/**
 * Filas del Excel que pertenecen a otro convenio (spec §6.5). «Hoy» es el 29 de noviembre de 2026;
 * el convenio importado es de Grupo Tavari, Kent, por calibre, del 1 al 30 de noviembre.
 */
class OtrosConveniosImportacionTest extends TestCase
{
    use RefreshDatabase;
    use CreatesAbastecimientoFixtures;

    private Productor $tavari;

    private Productor $empaque;

    private Variedad $kent;

    private CrmProductoCalibre $c10;

    private Convenio $convenio;

    private int $siguienteFila = 2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAbastecimiento();

        $hoy = CarbonImmutable::parse('2026-11-29 10:00', 'America/Mazatlan');
        Carbon::setTestNow($hoy);
        CarbonImmutable::setTestNow($hoy);

        $this->tavari = $this->productor('Grupo Tavari S.A.C');
        $this->empaque = $this->productor('Empacadora del Norte', 'empaque');
        $this->kent = $this->variedad('Mango', 'Kent');
        $this->c10 = $this->crearCalibre($this->kent, 'Calibre 10', true, 1);
        $this->convenio = $this->crearConvenioPorCalibre($this->sbp, [['calibre' => $this->c10]], [
            'productor_id' => $this->tavari->id,
            'cultivo_id' => $this->kent->cultivo_id,
            'variedad_id' => $this->kent->id,
            'fecha_inicio' => '2026-11-01',
            'fecha_fin' => '2026-11-30',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function productor(string $nombre, string $tipo = 'productor'): Productor
    {
        return Productor::create(['enterprise_id' => $this->sbp->id, 'nombre' => $nombre, 'tipo' => $tipo, 'is_active' => true]);
    }

    private function variedad(string $cultivo, string $nombre): Variedad
    {
        $c = Cultivo::firstOrCreate(['enterprise_id' => $this->sbp->id, 'nombre' => $cultivo]);

        return Variedad::firstOrCreate(['cultivo_id' => $c->id, 'nombre' => $nombre]);
    }

    /** Otro convenio por caja de la empresa (por omisión del empaque, Kent, todo noviembre). */
    private function otro(array $over = []): Convenio
    {
        $variedad = isset($over['variedad_id']) ? Variedad::findOrFail($over['variedad_id']) : $this->kent;

        return $this->crearConvenio($this->sbp, $over + [
            'productor_id' => $this->empaque->id,
            'cultivo_id' => $variedad->cultivo_id,
            'variedad_id' => $variedad->id,
            'fecha_inicio' => '2026-11-01',
            'fecha_fin' => '2026-11-30',
            'metas' => [],
        ]);
    }

    /** Fila del convenio como la entrega el lector. */
    private function fila(array $over = []): array
    {
        return array_merge([
            'fila' => $this->siguienteFila++,
            'fecha' => '2026-11-06',
            'fecha_original' => null,
            'productor' => 'Grupo Tavari S.A.C',
            'producto' => 'Mangoes',
            'variedad' => 'Kent',
            'calibre' => 'Calibre 10',
            'cantidad' => '100',
            'documento' => 'TAV-001-FL',
        ], $over);
    }

    private function delEmpaque(array $over = []): array
    {
        return $this->fila($over + ['productor' => 'Empacadora del Norte', 'cantidad' => '40', 'documento' => 'EMP-1']);
    }

    private function armar(array $filas, array $elecciones = []): array
    {
        return app(PreviaImportacionConvenio::class)->armar(
            Convenio::findOrFail($this->convenio->id),
            ['filas' => $filas, 'ignoradas_tipo' => 0, 'tiene_calibre' => true],
            array_merge(['grupos' => null, 'calibres' => [], 'tipo_carga_id' => null], $elecciones),
        );
    }

    public function test_un_grupo_de_otro_productor_sale_en_el_convenio_que_cubre_su_fecha(): void
    {
        $otro = $this->otro();

        $r = $this->armar([
            $this->fila(),
            $this->delEmpaque(['fecha' => '2026-11-08', 'cantidad' => '60']),
            $this->delEmpaque(),
        ]);

        $this->assertSame([[
            'convenio_id' => $otro->id, 'folio' => $otro->folio, 'productor' => 'Empacadora del Norte',
            'productor_tipo' => 'empaque', 'variedad' => 'Kent', 'status' => 'activo', 'unidad' => 'caja',
            'filas' => 2, 'cajas' => 100, 'desde' => '2026-11-06', 'hasta' => '2026-11-08',
            'importable' => true, 'motivo' => null,
        ]], $r['otros_convenios']);
        $this->assertSame(2, $r['resumen']['en_otro_convenio']);
        $this->assertSame(2, $r['resumen']['ignoradas_otro']);
        // Son de un grupo sin marcar: no se apartan, solo no se toman.
        $this->assertSame(0, $r['resumen']['apartadas']);
        $this->assertSame(1, $r['resumen']['incluidas']);
        $this->assertTrue($r['puede_importar']);
        $this->assertSame([], array_values(array_filter(array_keys($r['otros_convenios'][0]), fn ($k) => str_starts_with($k, '_'))));
    }

    public function test_sin_un_convenio_que_cubra_la_fecha_no_se_lista(): void
    {
        $this->otro(['fecha_inicio' => '2026-11-10']);
        $this->otro(['variedad_id' => $this->variedad('Mango', 'Ataulfo')->id]);

        $r = $this->armar([
            $this->fila(),
            $this->delEmpaque(),
            $this->delEmpaque(['variedad' => 'Ataulfo', 'fecha' => '2026-11-07']),
            // Sin reconocer: no se busca aunque haya convenios ese día.
            $this->fila(['productor' => 'Productor Desconocido', 'documento' => 'X-1']),
        ]);

        // La de Kent del 6 no tiene convenio vigente ese día; la de Ataulfo sí.
        $this->assertSame(['Ataulfo'], array_column($r['otros_convenios'], 'variedad'));
        $this->assertSame(['2026-11-07'], array_column($r['otros_convenios'], 'desde'));
        $this->assertSame(1, $r['resumen']['en_otro_convenio']);
    }

    public function test_una_fila_del_convenio_fuera_de_fechas_cubierta_por_otro_se_aparta(): void
    {
        $this->convenio->update(['fecha_inicio' => '2026-11-10']);
        $anterior = $this->otro(['productor_id' => $this->tavari->id, 'fecha_inicio' => '2026-10-15', 'fecha_fin' => '2026-11-09']);

        $r = $this->armar([
            $this->fila(['fecha' => '2026-11-06', 'documento' => 'TAV-001-FL']),
            $this->fila(['fecha' => '2026-11-12', 'documento' => 'TAV-002-FL']),
        ]);

        $this->assertSame(['TAV-002-FL'], array_column($r['recepciones'], 'ticket'));
        $this->assertSame(['nueva'], array_column($r['recepciones'], 'estado'));
        $this->assertSame(['TAV-002-FL'], array_column($r['_nuevas'], 'ticket'));
        $this->assertSame([], $r['errores_filas']);
        $this->assertTrue($r['puede_importar']);
        $this->assertCount(1, $r['otros_convenios']);
        $this->assertSame($anterior->id, $r['otros_convenios'][0]['convenio_id']);
        $this->assertSame('Grupo Tavari S.A.C', $r['otros_convenios'][0]['productor']);
        $this->assertSame(['filas' => 1, 'cajas' => 100, 'desde' => '2026-11-06', 'hasta' => '2026-11-06'], [
            'filas' => $r['otros_convenios'][0]['filas'], 'cajas' => $r['otros_convenios'][0]['cajas'],
            'desde' => $r['otros_convenios'][0]['desde'], 'hasta' => $r['otros_convenios'][0]['hasta'],
        ]);
        $this->assertSame(['ignoradas_otro' => 1, 'en_otro_convenio' => 1, 'apartadas' => 1, 'incluidas' => 1], [
            'ignoradas_otro' => $r['resumen']['ignoradas_otro'],
            'en_otro_convenio' => $r['resumen']['en_otro_convenio'],
            'apartadas' => $r['resumen']['apartadas'],
            'incluidas' => $r['resumen']['incluidas'],
        ]);
    }

    public function test_un_documento_que_conserva_una_fila_aqui_no_aparta_ninguna(): void
    {
        $this->convenio->update(['fecha_inicio' => '2026-11-10']);
        $anterior = $this->otro(['productor_id' => $this->tavari->id, 'fecha_inicio' => '2026-10-15', 'fecha_fin' => '2026-11-09']);

        $r = $this->armar([
            // El mismo documento dentro y fuera de las fechas: se queda completo y sale el error de siempre.
            $this->fila(['fecha' => '2026-11-06', 'documento' => 'TAV-001-FL']),
            $this->fila(['fecha' => '2026-11-12', 'documento' => 'tav-001-fl']),
            // Sin documento se decide fila por fila: esta se aparta.
            $this->fila(['fecha' => '2026-11-05', 'documento' => null, 'cantidad' => '7']),
        ]);

        $this->assertCount(1, $r['recepciones']);
        $this->assertSame('error', $r['recepciones'][0]['estado']);
        $this->assertStringContainsString('varias fechas', implode(' ', $r['recepciones'][0]['errores']));
        $this->assertFalse($r['puede_importar']);
        // Solo la fila sin documento sale en el otro convenio.
        $this->assertSame([$anterior->id], array_column($r['otros_convenios'], 'convenio_id'));
        $this->assertSame([1], array_column($r['otros_convenios'], 'filas'));
        $this->assertSame([7], array_column($r['otros_convenios'], 'cajas'));
        $this->assertSame(1, $r['resumen']['apartadas']);
        $this->assertSame(1, $r['resumen']['en_otro_convenio']);
        $this->assertSame(2, $r['resumen']['incluidas']);
    }

    public function test_un_grupo_sin_reconocer_marcado_fuera_de_fechas_se_aparta(): void
    {
        $this->convenio->update(['fecha_inicio' => '2026-11-10']);
        $anterior = $this->otro(['productor_id' => $this->tavari->id, 'fecha_inicio' => '2026-10-15', 'fecha_fin' => '2026-11-09']);
        $grupo = 'tavari peru|mangoes|kent';

        $r = $this->armar([
            $this->fila(['productor' => 'Tavari Peru', 'fecha' => '2026-11-06', 'documento' => 'TP-1']),
            $this->fila(['productor' => 'Tavari Peru', 'fecha' => '2026-11-12', 'documento' => 'TP-2']),
        ], ['grupos' => [$grupo]]);

        $this->assertSame('sin_reconocer', collect($r['grupos'])->firstWhere('clave', $grupo)['estado']);
        $this->assertSame(['TP-2'], array_column($r['recepciones'], 'ticket'));
        $this->assertSame([$anterior->id], array_column($r['otros_convenios'], 'convenio_id'));
        $this->assertSame(1, $r['resumen']['apartadas']);
        $this->assertTrue($r['puede_importar']);
    }

    public function test_un_grupo_de_otro_por_equivalencia_guardada_sale_en_el_convenio_de_ese_productor(): void
    {
        $otro = $this->otro();
        DB::table('abs_equivalencias_importacion')->insert([
            'enterprise_id' => $this->sbp->id, 'tipo' => 'productor', 'ambito_id' => null,
            'texto' => 'Empacadora Sur SA', 'clave' => 'empacadora sur sa', 'destino_id' => $this->empaque->id,
        ]);

        $r = $this->armar([$this->fila(), $this->fila(['productor' => 'Empacadora Sur SA', 'documento' => 'ES-1'])]);

        $grupo = collect($r['grupos'])->firstWhere('clave', 'empacadora sur sa|mangoes|kent');
        $this->assertSame(['de_otro', true, false], [$grupo['estado'], $grupo['corregible'], $grupo['marcado']]);
        $this->assertSame([$otro->id], array_column($r['otros_convenios'], 'convenio_id'));
        $this->assertSame(['Empacadora del Norte'], array_column($r['otros_convenios'], 'productor'));
        $this->assertSame(0, $r['resumen']['apartadas']);
    }

    public function test_un_convenio_de_otra_empresa_no_se_lista(): void
    {
        $this->crearConvenio($this->otra, [
            'productor_id' => $this->empaque->id,
            'cultivo_id' => $this->kent->cultivo_id,
            'variedad_id' => $this->kent->id,
            'fecha_inicio' => '2026-11-01',
            'fecha_fin' => '2026-11-30',
            'metas' => [],
        ]);

        $r = $this->armar([$this->fila(), $this->delEmpaque()]);

        $this->assertSame([], $r['otros_convenios']);
        $this->assertSame(0, $r['resumen']['en_otro_convenio']);
    }

    public function test_sin_otro_convenio_que_la_cubra_sigue_el_error_de_fecha(): void
    {
        $this->convenio->update(['fecha_inicio' => '2026-11-10']);
        // Ni un convenio cancelado ni uno borrado cuentan.
        $this->otro(['productor_id' => $this->tavari->id, 'fecha_fin' => '2026-11-09', 'status' => 'cancelado']);
        $this->otro(['productor_id' => $this->tavari->id, 'fecha_fin' => '2026-11-09'])->delete();

        $r = $this->armar([$this->fila(['fecha' => '2026-11-06'])]);

        $this->assertSame([], $r['otros_convenios']);
        $this->assertSame(0, $r['resumen']['en_otro_convenio']);
        $this->assertSame('error', $r['recepciones'][0]['estado']);
        $this->assertStringContainsString('La fecha está fuera del convenio', implode(' ', $r['recepciones'][0]['errores']));
        $this->assertFalse($r['puede_importar']);
    }

    public function test_una_fila_del_convenio_dentro_de_sus_fechas_es_de_aqui_aunque_otro_la_cubra(): void
    {
        $this->otro(['productor_id' => $this->tavari->id]);

        $r = $this->armar([$this->fila()]);

        $this->assertSame([], $r['otros_convenios']);
        $this->assertSame(['nueva'], array_column($r['recepciones'], 'estado'));

        // Desmarcado, el grupo se busca con lo que resuelve (el mismo productor y variedad).
        $r = $this->armar([$this->fila()], ['grupos' => []]);
        $this->assertSame([1], array_column($r['otros_convenios'], 'filas'));
    }

    public function test_varios_convenios_que_la_cubren_y_los_que_no_se_pueden_importar(): void
    {
        $activo = $this->otro();
        $suspendido = $this->otro(['status' => 'suspendido']);
        $porKilo = $this->otro(['unidad' => 'kg']);

        $r = $this->armar([$this->fila(), $this->delEmpaque()]);

        $this->assertSame(
            [$activo->folio, $suspendido->folio, $porKilo->folio],
            array_column($r['otros_convenios'], 'folio'),
        );
        $this->assertSame([true, false, false], array_column($r['otros_convenios'], 'importable'));
        $this->assertSame([null, 'No está activo.', 'Se paga por kilo.'], array_column($r['otros_convenios'], 'motivo'));
        $this->assertSame(['activo', 'suspendido', 'activo'], array_column($r['otros_convenios'], 'status'));
        $this->assertSame(['caja', 'caja', 'kg'], array_column($r['otros_convenios'], 'unidad'));
        // La misma fila sale en los tres pero cuenta una vez.
        $this->assertSame([1, 1, 1], array_column($r['otros_convenios'], 'filas'));
        $this->assertSame(1, $r['resumen']['en_otro_convenio']);
    }

    public function test_una_variedad_de_otro_cultivo_sale_en_su_convenio(): void
    {
        $hass = $this->variedad('Aguacate', 'Hass');
        $otro = $this->otro(['productor_id' => $this->tavari->id, 'variedad_id' => $hass->id]);

        $r = $this->armar([$this->fila(), $this->fila(['producto' => 'Avocados', 'variedad' => 'Hass', 'documento' => 'TAV-H1'])]);

        $this->assertSame([$otro->id], array_column($r['otros_convenios'], 'convenio_id'));
        $this->assertSame(['Hass'], array_column($r['otros_convenios'], 'variedad'));
        $this->assertSame(['TAV-001-FL'], array_column($r['recepciones'], 'ticket'));
    }

    public function test_las_consultas_no_crecen_con_las_filas(): void
    {
        $this->otro();
        $this->otro(['status' => 'suspendido']);

        $consultas = function (int $n): int {
            $filas = [$this->fila()];
            for ($i = 1; $i <= $n; $i++) {
                $filas[] = $this->delEmpaque(['documento' => "EMP-{$i}", 'fecha' => '2026-11-'.str_pad((string) (1 + $i % 28), 2, '0', STR_PAD_LEFT)]);
            }
            DB::flushQueryLog();
            DB::enableQueryLog();
            $r = $this->armar($filas);
            $total = count(DB::getQueryLog());
            DB::disableQueryLog();
            $this->assertSame($n, $r['resumen']['en_otro_convenio']);

            return $total;
        };

        $this->assertSame($consultas(30), $consultas(300));
    }
}
