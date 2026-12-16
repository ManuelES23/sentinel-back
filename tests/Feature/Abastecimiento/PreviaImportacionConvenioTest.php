<?php

namespace Tests\Feature\Abastecimiento;

use App\Models\Abastecimiento\Convenio;
use App\Models\Abastecimiento\ConvenioPrecio;
use App\Models\Abastecimiento\Cultivo;
use App\Models\Abastecimiento\Productor;
use App\Models\Abastecimiento\Recepcion;
use App\Models\Abastecimiento\TipoCarga;
use App\Models\Abastecimiento\Variedad;
use App\Models\CRM\CrmProductoCalibre;
use App\Services\Abastecimiento\PreviaImportacionConvenio;
use App\Services\Abastecimiento\ReglasRecepcion;
use App\Services\Abastecimiento\ReglasRenglonesRecepcion;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreatesAbastecimientoFixtures;
use Tests\TestCase;

/**
 * Vista previa de la importación del Excel de recepción a un convenio. Las filas se pasan como
 * las entrega LectorExcelRecepcion. «Hoy» es el 29 de noviembre de 2026.
 */
class PreviaImportacionConvenioTest extends TestCase
{
    use RefreshDatabase;
    use CreatesAbastecimientoFixtures;

    private const TAVARI = 'grupo tavari sac|mangoes|kent';

    private const SPLENDID = 'splendid farms spr de rl|corn|yellow';

    private Productor $tavari;

    private Productor $splendid;

    private Variedad $kent;

    private CrmProductoCalibre $c10;

    private CrmProductoCalibre $c12;

    private Convenio $convenio;

    private int $tipo;

    private int $siguienteFila = 2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAbastecimiento();

        $hoy = CarbonImmutable::parse('2026-11-29 10:00', 'America/Mazatlan');
        Carbon::setTestNow($hoy);
        CarbonImmutable::setTestNow($hoy);

        $this->tavari = $this->productor('Grupo Tavari S.A.C');
        $this->splendid = $this->productor('Splendid Farms SPR de RL');
        $this->kent = $this->variedad('Mango', 'Kent');
        $this->c10 = $this->crearCalibre($this->kent, 'Calibre 10', true, 1);
        $this->c12 = $this->crearCalibre($this->kent, 'Calibre 12', true, 2);
        $this->convenio = $this->porCalibre([$this->c10, $this->c12]);
        $this->tipo = (int) $this->convenio->precios->first()->tipo_carga_id;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function productor(string $nombre, ?int $empresaId = null): Productor
    {
        return Productor::create([
            'enterprise_id' => $empresaId ?? $this->sbp->id, 'nombre' => $nombre, 'tipo' => 'productor', 'is_active' => true,
        ]);
    }

    private function variedad(string $cultivo, string $nombre): Variedad
    {
        $c = Cultivo::firstOrCreate(['enterprise_id' => $this->sbp->id, 'nombre' => $cultivo]);

        return Variedad::firstOrCreate(['cultivo_id' => $c->id, 'nombre' => $nombre]);
    }

    private function datosConvenio(array $over = []): array
    {
        return array_merge([
            'productor_id' => $this->tavari->id,
            'cultivo_id' => $this->kent->cultivo_id,
            'variedad_id' => $this->kent->id,
            'fecha_inicio' => '2026-11-01',
            'fecha_fin' => '2026-11-30',
        ], $over);
    }

    private function porCalibre(array $calibres, array $over = []): Convenio
    {
        return $this->crearConvenioPorCalibre(
            $this->sbp,
            array_map(fn (CrmProductoCalibre $c) => ['calibre' => $c], $calibres),
            $this->datosConvenio($over),
        );
    }

    private function clasico(array $over = []): Convenio
    {
        return $this->crearConvenio($this->sbp, $this->datosConvenio($over + ['metas' => []]));
    }

    /** Fila como la entrega el lector. */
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
            'cantidad' => '285',
            'documento' => 'TAV-001-FL',
        ], $over);
    }

    private function deSplendid(array $over = []): array
    {
        return $this->fila($over + [
            'productor' => 'Splendid Farms SPR de RL', 'producto' => 'Corn', 'variedad' => 'Yellow',
            'calibre' => '48`s', 'cantidad' => '40', 'documento' => 'SFA-1124-TX',
        ]);
    }

    private function armar(array $filas, array $elecciones = [], ?Convenio $convenio = null, array $lectura = []): array
    {
        return app(PreviaImportacionConvenio::class)->armar(
            $convenio ?? $this->convenio,
            array_merge(['filas' => $filas, 'ignoradas_tipo' => 0, 'tiene_calibre' => true], $lectura),
            array_merge(['grupos' => null, 'calibres' => [], 'tipo_carga_id' => null], $elecciones),
        );
    }

    private function errores422(callable $accion): array
    {
        try {
            $accion();
        } catch (ValidationException $e) {
            return $e->errors();
        }
        $this->fail('Se esperaba una ValidationException.');
    }

    private function grupo(array $previa, string $clave): array
    {
        $grupo = collect($previa['grupos'])->firstWhere('clave', $clave);
        $this->assertNotNull($grupo, "No está el grupo {$clave}.");

        return $grupo;
    }

    private function equivalencia(string $tipo, ?int $ambito, string $clave, int $destino): void
    {
        DB::table('abs_equivalencias_importacion')->insert([
            'enterprise_id' => $this->sbp->id, 'tipo' => $tipo, 'ambito_id' => $ambito,
            'texto' => $clave, 'clave' => $clave, 'destino_id' => $destino,
        ]);
    }

    // --- Grupos ---------------------------------------------------------------

    public function test_toma_solo_los_grupos_del_convenio_y_cuenta_los_demas(): void
    {
        $r = $this->armar(
            [$this->fila(), $this->deSplendid(), $this->fila(['calibre' => 'Calibre 12', 'cantidad' => '100']), $this->deSplendid()],
            lectura: ['ignoradas_tipo' => 3],
        );

        $this->assertSame(['id' => $this->convenio->id, 'folio' => $this->convenio->folio, 'usa_calibres' => true], $r['convenio']);
        $this->assertSame([
            'clave' => self::TAVARI, 'productor' => 'Grupo Tavari S.A.C', 'producto' => 'Mangoes', 'variedad' => 'Kent',
            'filas' => 2, 'cajas' => 385, 'estado' => 'del_convenio', 'motivo' => null,
            'corregible' => false, 'corregir' => false, 'marcado' => true,
        ], $this->grupo($r, self::TAVARI));

        $otro = $this->grupo($r, self::SPLENDID);
        $this->assertSame('de_otro', $otro['estado']);
        $this->assertFalse($otro['marcado']);
        $this->assertSame('Es de otro productor (Splendid Farms SPR de RL).', $otro['motivo']);
        $this->assertSame(80, $otro['cajas']);

        $this->assertSame([
            'filas' => 7, 'ignoradas_tipo' => 3, 'ignoradas_otro' => 2, 'en_otro_convenio' => 0, 'apartadas' => 0, 'incluidas' => 2, 'nuevas' => 1,
            'ya_registradas' => 0, 'con_error' => 0, 'calibres_pendientes' => 0, 'cajas_nuevas' => 385,
        ], $r['resumen']);
        $this->assertSame(['Calibre 10', 'Calibre 12'], array_column($r['calibres'], 'texto'));
        $this->assertContains('3 filas no son recepción y se ignoran.', $r['advertencias']);
        $this->assertSame([], $r['pendientes']);
        $this->assertTrue($r['puede_importar']);
    }

    public function test_un_grupo_sin_reconocer_entra_solo_si_se_marca_y_deja_las_equivalencias(): void
    {
        $filas = [$this->fila(['productor' => 'Tavari Group'])];
        $clave = 'tavari group|mangoes|kent';

        $sin = $this->armar($filas);
        $this->assertSame('sin_reconocer', $this->grupo($sin, $clave)['estado']);
        $this->assertNull($this->grupo($sin, $clave)['motivo']);
        $this->assertFalse($this->grupo($sin, $clave)['marcado']);
        $this->assertSame([], $sin['recepciones']);
        $this->assertSame([], $sin['calibres']);
        $this->assertSame([], $sin['_equivalencias']);
        $this->assertFalse($sin['puede_importar']);
        $this->assertContains('No hay recepciones nuevas en el archivo.', $sin['pendientes']);

        $con = $this->armar($filas, ['grupos' => [$clave, 'no|esta|en-el-archivo']]);
        $this->assertTrue($this->grupo($con, $clave)['marcado']);
        $this->assertCount(1, $con['recepciones']);
        $this->assertTrue($con['puede_importar']);
        $this->assertEqualsCanonicalizing([
            ['tipo' => 'productor', 'ambito_id' => null, 'texto' => 'Tavari Group', 'destino_id' => $this->tavari->id],
            ['tipo' => 'variedad', 'ambito_id' => null, 'texto' => 'Mangoes|Kent', 'destino_id' => $this->kent->id],
        ], $con['_equivalencias']);
    }

    public function test_un_arreglo_de_grupos_vacio_no_marca_nada(): void
    {
        $r = $this->armar([$this->fila()], ['grupos' => []]);

        $this->assertFalse($this->grupo($r, self::TAVARI)['marcado']);
        $this->assertSame(1, $r['resumen']['ignoradas_otro']);
        $this->assertSame([], $r['_nuevas']);
        $this->assertFalse($r['puede_importar']);
    }

    public function test_marcar_un_grupo_de_otro_es_422(): void
    {
        $filas = [$this->fila(), $this->deSplendid()];

        $errores = $this->errores422(fn () => $this->armar($filas, ['grupos' => [self::TAVARI, self::SPLENDID]]));

        $this->assertArrayHasKey('elecciones.grupos', $errores);
        $this->assertStringContainsString('Es de otro productor', $errores['elecciones.grupos'][0]);
    }

    public function test_otra_variedad_del_mismo_cultivo_es_de_otro(): void
    {
        $r = $this->armar([$this->fila(['variedad' => 'Ataulfo'])]);

        $grupo = $this->grupo($r, 'grupo tavari sac|mangoes|ataulfo');
        $this->assertSame('de_otro', $grupo['estado']);
        $this->assertSame('Es de otra variedad (Ataulfo).', $grupo['motivo']);
        $this->assertFalse($grupo['marcado']);
    }

    public function test_una_variedad_que_por_nombre_es_de_otro_cultivo_no_se_puede_marcar(): void
    {
        $this->variedad('Elote', 'Amarillo');
        $filas = [$this->fila(['producto' => 'Corn', 'variedad' => 'Amarillo'])];
        $clave = 'grupo tavari sac|corn|amarillo';

        $r = $this->armar($filas);

        $grupo = $this->grupo($r, $clave);
        $this->assertSame('de_otro', $grupo['estado']);
        $this->assertSame('Es de otra variedad (Amarillo).', $grupo['motivo']);
        $this->assertFalse($grupo['corregible']);
        $this->assertFalse($grupo['marcado']);
        $this->assertSame([], $r['_equivalencias']);

        foreach (['grupos', 'corregir'] as $eleccion) {
            $errores = $this->errores422(fn () => $this->armar($filas, [$eleccion => [$clave]]));
            $this->assertSame(["elecciones.{$eleccion}"], array_keys($errores));
        }
    }

    public function test_un_productor_sin_reconocer_con_variedad_de_otro_cultivo_es_de_otro(): void
    {
        $this->variedad('Elote', 'Amarillo');

        $r = $this->armar([$this->fila(['productor' => 'Tavari Group', 'producto' => 'Corn', 'variedad' => 'Amarillo'])]);

        $grupo = $this->grupo($r, 'tavari group|corn|amarillo');
        $this->assertSame(['de_otro', 'Es de otra variedad (Amarillo).'], [$grupo['estado'], $grupo['motivo']]);
    }

    public function test_el_nombre_de_la_variedad_del_convenio_repetido_en_otro_cultivo_sigue_siendo_del_convenio(): void
    {
        $this->variedad('Elote', 'Kent');

        $r = $this->armar([$this->fila()]);

        $this->assertSame('del_convenio', $this->grupo($r, self::TAVARI)['estado']);
    }

    public function test_una_equivalencia_hacia_el_convenio_gana_sobre_un_nombre_de_otro_cultivo(): void
    {
        $this->variedad('Elote', 'Amarillo');
        $this->equivalencia('variedad', null, 'corn|amarillo', $this->kent->id);

        $r = $this->armar([$this->fila(['producto' => 'Corn', 'variedad' => 'Amarillo'])]);

        $this->assertSame('del_convenio', $this->grupo($r, 'grupo tavari sac|corn|amarillo')['estado']);
    }

    public function test_una_equivalencia_hacia_otro_gana_sobre_el_nombre(): void
    {
        $this->equivalencia('productor', null, 'grupo tavari sac', $this->splendid->id);

        $r = $this->armar([$this->fila()]);

        $this->assertSame('de_otro', $this->grupo($r, self::TAVARI)['estado']);
        $this->assertSame('Emparejado antes con otro productor (Splendid Farms SPR de RL).', $this->grupo($r, self::TAVARI)['motivo']);
    }

    public function test_una_equivalencia_de_variedad_de_otro_cultivo_es_de_otro(): void
    {
        $amarillo = $this->variedad('Elote', 'Amarillo');
        $this->equivalencia('variedad', null, 'corn|yellow', $amarillo->id);

        $r = $this->armar([$this->fila(['producto' => 'Corn', 'variedad' => 'Yellow'])]);

        $grupo = $this->grupo($r, 'grupo tavari sac|corn|yellow');
        $this->assertSame('de_otro', $grupo['estado']);
        $this->assertSame('Emparejado antes con otra variedad (Amarillo).', $grupo['motivo']);
    }

    public function test_las_equivalencias_hacia_el_convenio_lo_reconocen_y_no_se_guardan_otra_vez(): void
    {
        $this->equivalencia('productor', null, 'tavari group', $this->tavari->id);
        $this->equivalencia('variedad', null, 'mango|kent r2e2', $this->kent->id);

        $r = $this->armar([$this->fila(['productor' => 'Tavari Group', 'producto' => 'Mango', 'variedad' => 'Kent R2E2'])]);

        $this->assertSame('del_convenio', $this->grupo($r, 'tavari group|mango|kent r2e2')['estado']);
        $this->assertSame([], $r['_equivalencias']);
    }

    public function test_una_equivalencia_hacia_un_registro_borrado_no_cuenta(): void
    {
        $borrado = $this->productor('Viejo productor');
        $this->equivalencia('productor', null, 'tavari group', $borrado->id);
        $borrado->delete();
        $clave = 'tavari group|mangoes|kent';

        $r = $this->armar([$this->fila(['productor' => 'Tavari Group'])], ['grupos' => [$clave]]);

        $this->assertSame('sin_reconocer', $this->grupo($r, $clave)['estado']);
        $this->assertContains(
            ['tipo' => 'productor', 'ambito_id' => null, 'texto' => 'Tavari Group', 'destino_id' => $this->tavari->id],
            $r['_equivalencias'],
        );
    }

    public function test_un_nombre_repetido_resuelve_al_del_convenio(): void
    {
        // El homónimo tiene id menor que el del convenio.
        $primero = $this->productor('Frutas del Sur');
        $segundo = $this->productor('FRUTAS DEL SUR.');
        $convenio = $this->porCalibre([$this->c10], ['productor_id' => $segundo->id]);

        $r = $this->armar([$this->fila(['productor' => 'Frutas del Sur'])], convenio: $convenio);

        $this->assertLessThan($segundo->id, $primero->id);
        $this->assertSame('del_convenio', $this->grupo($r, 'frutas del sur|mangoes|kent')['estado']);
    }

    public function test_un_productor_de_otra_empresa_no_cuenta_como_otro(): void
    {
        $this->productor('Ajeno SA', $this->otra->id);

        $r = $this->armar([$this->fila(['productor' => 'Ajeno SA'])]);

        $this->assertSame('sin_reconocer', $this->grupo($r, 'ajeno sa|mangoes|kent')['estado']);
    }

    public function test_los_nombres_en_blanco_no_se_resuelven_ni_se_guardan(): void
    {
        $clave = '||kent';
        $r = $this->armar([$this->fila(['productor' => null, 'producto' => '.'])], ['grupos' => [$clave]]);

        $this->assertSame('sin_reconocer', $this->grupo($r, $clave)['estado']);
        $this->assertSame('', $this->grupo($r, $clave)['productor']);
        $this->assertSame([], $r['_equivalencias']);
    }

    public function test_un_documento_compartido_con_un_grupo_no_marcado_no_se_mezcla(): void
    {
        $r = $this->armar([$this->fila(), $this->deSplendid(['documento' => 'TAV-001-FL'])]);

        $this->assertSame(285, $r['recepciones'][0]['cantidad']);
        $this->assertSame([2], $r['recepciones'][0]['filas']);
        $this->assertSame(['calibre 10'], array_column($r['calibres'], 'clave'));
    }

    // --- Corregir un grupo emparejado por error ---------------------------------

    private const MAL = 'tavari group|mangoes|kent';

    /** El caso del error: «Tavari Group» quedó emparejado con otro productor. */
    private function malEmparejado(): void
    {
        $this->equivalencia('productor', null, 'tavari group', $this->splendid->id);
    }

    private function deTavariGroup(array $over = []): array
    {
        return $this->fila($over + ['productor' => 'Tavari Group']);
    }

    private function cambio(string $grupo, string $antes): string
    {
        return "Al importar se cambia el emparejamiento de «{$grupo}» (antes: {$antes}). Se usará en los siguientes archivos.";
    }

    private function enOtroConvenio(string $documento, Convenio $convenio, Recepcion $recepcion): string
    {
        return "El documento {$documento} ya está registrado en el convenio {$convenio->folio}"
            ." (recepción {$recepcion->folio}): si fue un error, revísala allá.";
    }

    private function estadoDe(array $grupo): array
    {
        return [$grupo['estado'], $grupo['motivo'], $grupo['corregible'], $grupo['corregir'], $grupo['marcado']];
    }

    private function assertCorregible(array $grupo, string $motivo): void
    {
        $this->assertSame(['de_otro', $motivo, true, false, false], $this->estadoDe($grupo));
    }

    private function assertNoCorregible(array $filas, string $clave, string $motivo): void
    {
        $grupo = $this->grupo($this->armar($filas), $clave);
        $this->assertSame(['de_otro', $motivo, false, false, false], $this->estadoDe($grupo));

        $errores = $this->errores422(fn () => $this->armar($filas, ['corregir' => [$clave]]));
        $this->assertSame(['elecciones.corregir'], array_keys($errores));
        $this->assertStringContainsString($motivo, $errores['elecciones.corregir'][0]);
    }

    public function test_es_corregible_si_el_otro_productor_viene_de_una_equivalencia(): void
    {
        $this->malEmparejado();
        // El nombre del catálogo es el del convenio: la equivalencia es lo único que lo manda a otro.
        $this->equivalencia('productor', null, 'grupo tavari sac', $this->splendid->id);

        $r = $this->armar([$this->deTavariGroup(), $this->fila()]);

        foreach ([self::MAL, self::TAVARI] as $clave) {
            $this->assertCorregible($this->grupo($r, $clave), 'Emparejado antes con otro productor (Splendid Farms SPR de RL).');
        }
        $this->assertSame([], $r['recepciones']);
        $this->assertSame([], $r['_equivalencias']);
        $this->assertSame([], $r['advertencias']);
    }

    public function test_es_corregible_si_la_otra_variedad_viene_de_una_equivalencia(): void
    {
        $ataulfo = $this->variedad('Mango', 'Ataulfo');
        $this->equivalencia('variedad', null, 'mangoes|kent export', $ataulfo->id);
        $this->equivalencia('variedad', null, 'mangoes|kent', $ataulfo->id);

        $r = $this->armar([$this->fila(['variedad' => 'Kent Export']), $this->fila()]);

        foreach (['grupo tavari sac|mangoes|kent export', self::TAVARI] as $clave) {
            $this->assertCorregible($this->grupo($r, $clave), 'Emparejado antes con otra variedad (Ataulfo).');
        }
    }

    public function test_con_los_dos_lados_mal_emparejados_el_motivo_y_el_aviso_nombran_ambos(): void
    {
        $this->malEmparejado();
        $ataulfo = $this->variedad('Mango', 'Ataulfo');
        $this->equivalencia('variedad', null, 'mangoes|kent', $ataulfo->id);

        $this->assertCorregible(
            $this->grupo($this->armar([$this->deTavariGroup()]), self::MAL),
            'Emparejado antes con otro productor (Splendid Farms SPR de RL) y otra variedad (Ataulfo).',
        );

        $r = $this->armar([$this->deTavariGroup()], ['corregir' => [self::MAL]]);

        $this->assertSame(
            [$this->cambio('Tavari Group · Mangoes · Kent', 'Splendid Farms SPR de RL, Ataulfo')],
            $r['advertencias'],
        );
        $this->assertContains(
            ['tipo' => 'productor', 'ambito_id' => null, 'texto' => 'Tavari Group', 'destino_id' => $this->tavari->id],
            $r['_equivalencias'],
        );
        $this->assertContains(
            ['tipo' => 'variedad', 'ambito_id' => null, 'texto' => 'Mangoes|Kent', 'destino_id' => $this->kent->id],
            $r['_equivalencias'],
        );
    }

    public function test_no_es_corregible_un_productor_que_por_nombre_es_otro(): void
    {
        $clave = 'splendid farms spr de rl|mangoes|kent';
        $filas = [$this->fila(['productor' => 'Splendid Farms SPR de RL'])];
        $motivo = 'Es de otro productor (Splendid Farms SPR de RL).';

        $this->assertNoCorregible($filas, $clave, $motivo);

        // Ni con una equivalencia que además diga lo mismo, ni con una hacia un tercero.
        $this->equivalencia('productor', null, 'splendid farms spr de rl', $this->splendid->id);
        $this->assertNoCorregible($filas, $clave, $motivo);

        $tercero = $this->productor('Tercero SA');
        DB::table('abs_equivalencias_importacion')->update(['destino_id' => $tercero->id]);
        $this->assertNoCorregible($filas, $clave, 'Es de otro productor (Tercero SA).');
    }

    public function test_no_es_corregible_una_variedad_que_por_nombre_es_otra_del_cultivo(): void
    {
        $ataulfo = $this->variedad('Mango', 'Ataulfo');
        $clave = 'grupo tavari sac|mangoes|ataulfo';
        $filas = [$this->fila(['variedad' => 'Ataulfo'])];

        $this->assertNoCorregible($filas, $clave, 'Es de otra variedad (Ataulfo).');

        $this->equivalencia('variedad', null, 'mangoes|ataulfo', $ataulfo->id);
        $this->assertNoCorregible($filas, $clave, 'Es de otra variedad (Ataulfo).');
    }

    public function test_no_es_corregible_una_variedad_que_por_nombre_es_de_otro_cultivo(): void
    {
        $amarillo = $this->variedad('Elote', 'Amarillo');
        $this->equivalencia('variedad', null, 'corn|amarillo', $amarillo->id);

        $this->assertNoCorregible(
            [$this->fila(['producto' => 'Corn', 'variedad' => 'Amarillo'])],
            'grupo tavari sac|corn|amarillo',
            'Es de otra variedad (Amarillo).',
        );
    }

    public function test_corregir_el_productor_no_mete_una_variedad_que_por_nombre_es_de_otro_cultivo(): void
    {
        $this->variedad('Elote', 'Amarillo');
        $this->malEmparejado();

        // La variedad no tiene equivalencia y por nombre solo existe en otro cultivo.
        $this->assertNoCorregible(
            [$this->deTavariGroup(['producto' => 'Corn', 'variedad' => 'Amarillo'])],
            'tavari group|corn|amarillo',
            'Es de otro productor (Splendid Farms SPR de RL).',
        );
    }

    public function test_un_homonimo_de_la_variedad_del_convenio_en_otro_cultivo_sigue_siendo_corregible(): void
    {
        $homonimo = $this->variedad('Elote', 'Kent');
        $this->equivalencia('variedad', null, 'mangoes|kent', $homonimo->id);

        $this->assertCorregible(
            $this->grupo($this->armar([$this->fila()]), self::TAVARI),
            'Emparejado antes con otra variedad (Kent).',
        );

        $r = $this->armar([$this->fila()], ['corregir' => [self::TAVARI]]);

        $this->assertTrue($r['puede_importar']);
        $this->assertContains(
            ['tipo' => 'variedad', 'ambito_id' => null, 'texto' => 'Mangoes|Kent', 'destino_id' => $this->kent->id],
            $r['_equivalencias'],
        );
    }

    public function test_no_es_corregible_si_cualquiera_de_los_lados_es_de_otro_por_nombre(): void
    {
        $ataulfo = $this->variedad('Mango', 'Ataulfo');

        // Productor por equivalencia, variedad por nombre.
        $this->malEmparejado();
        $this->assertNoCorregible(
            [$this->deTavariGroup(['variedad' => 'Ataulfo'])],
            'tavari group|mangoes|ataulfo',
            'Es de otro productor (Splendid Farms SPR de RL).',
        );

        // Productor por nombre, variedad por equivalencia.
        $this->equivalencia('variedad', null, 'mangoes|kent export', $ataulfo->id);
        $this->assertNoCorregible(
            [$this->fila(['productor' => 'Splendid Farms SPR de RL', 'variedad' => 'Kent Export'])],
            'splendid farms spr de rl|mangoes|kent export',
            'Es de otro productor (Splendid Farms SPR de RL).',
        );
    }

    public function test_marcar_la_casilla_de_un_corregible_sigue_siendo_422(): void
    {
        $this->malEmparejado();
        $filas = [$this->deTavariGroup()];

        foreach ([['grupos' => [self::MAL]], ['grupos' => [self::MAL], 'corregir' => [self::MAL]]] as $elecciones) {
            $errores = $this->errores422(fn () => $this->armar($filas, $elecciones));
            $this->assertSame(['elecciones.grupos'], array_keys($errores));
        }
    }

    public function test_corregir_un_grupo_que_no_es_de_otro_es_422(): void
    {
        $filas = [$this->fila(), $this->deTavariGroup()];

        foreach ([self::TAVARI, self::MAL] as $clave) {
            $errores = $this->errores422(fn () => $this->armar($filas, ['corregir' => [$clave]]));
            $this->assertSame(['elecciones.corregir'], array_keys($errores));
        }
    }

    public function test_corregir_incluye_el_grupo_y_deja_las_equivalencias_y_el_aviso(): void
    {
        $this->malEmparejado();
        $filas = [$this->fila(['documento' => 'A']), $this->deTavariGroup(['documento' => 'B'])];

        // Entra aunque `grupos` venga vacío o no lo traiga; una clave ajena al archivo se ignora.
        foreach ([null, [], [self::TAVARI]] as $grupos) {
            $r = $this->armar($filas, ['grupos' => $grupos, 'corregir' => [self::MAL, 'no|esta|en-el-archivo']]);

            $this->assertSame(
                ['de_otro', 'Emparejado antes con otro productor (Splendid Farms SPR de RL).', true, true, true],
                $this->estadoDe($this->grupo($r, self::MAL)),
            );
            $this->assertContains('B', array_column($r['_nuevas'], 'ticket'));
            $this->assertContains(
                ['tipo' => 'productor', 'ambito_id' => null, 'texto' => 'Tavari Group', 'destino_id' => $this->tavari->id],
                $r['_equivalencias'],
            );
            $this->assertContains(
                ['tipo' => 'variedad', 'ambito_id' => null, 'texto' => 'Mangoes|Kent', 'destino_id' => $this->kent->id],
                $r['_equivalencias'],
            );
            $this->assertSame(
                [$this->cambio('Tavari Group · Mangoes · Kent', 'Splendid Farms SPR de RL')],
                $r['advertencias'],
            );
            $this->assertTrue($r['puede_importar']);
        }
    }

    public function test_el_aviso_de_correccion_recorta_los_textos_y_se_topa_en_cinco(): void
    {
        $nombre = fn (int $i) => "Grower {$i} ".str_repeat('x', 70);
        for ($i = 1; $i <= 8; $i++) {
            $this->equivalencia('productor', null, mb_strtolower($nombre($i)), $this->splendid->id);
        }

        $armar = function (int $grupos) use ($nombre): array {
            $filas = $claves = [];
            for ($i = 1; $i <= $grupos; $i++) {
                $filas[] = $this->fila(['productor' => $nombre($i), 'documento' => "DOC-{$i}"]);
                $claves[] = mb_strtolower($nombre($i)).'|mangoes|kent';
            }

            return $this->armar($filas, ['corregir' => $claves])['advertencias'];
        };

        $cinco = $armar(5);
        $this->assertCount(5, $cinco);
        $this->assertSame(
            $this->cambio(mb_substr($nombre(1), 0, 60).'… · Mangoes · Kent', 'Splendid Farms SPR de RL'),
            $cinco[0],
        );
        $this->assertSame('Y 1 grupo más cambia su emparejamiento al importar.', $armar(6)[5]);
        $this->assertSame('Y 3 grupos más cambian su emparejamiento al importar.', $armar(8)[5]);
    }

    public function test_avisa_los_documentos_del_grupo_corregido_registrados_en_otro_convenio(): void
    {
        $this->malEmparejado();
        $otro = $this->porCalibre([$this->c10], ['productor_id' => $this->splendid->id]);
        $ajeno = $this->crearConvenio($this->otra);
        $borrado = $this->porCalibre([$this->c10], ['productor_id' => $this->splendid->id]);

        $en = fn (Convenio $c, string $ticket) => $this->crearRecepcion($c, ['ticket_proveedor' => $ticket]);
        $registrada = $en($otro, '  tav-001-fl ');
        // Ninguna de estas cuenta: de otra empresa, borrada, de un convenio borrado, de este convenio
        // o de un documento que no es del grupo corregido.
        $en($ajeno, 'TAV-002-FL');
        $en($otro, 'TAV-003-FL')->delete();
        $en($borrado, 'TAV-004-FL');
        $borrado->delete();
        $en($this->convenio, 'TAV-005-FL');
        $en($otro, 'NORMAL-1');

        $filas = [$this->fila(['documento' => 'NORMAL-1'])];
        foreach (range(1, 5) as $i) {
            $filas[] = $this->deTavariGroup(['documento' => "TAV-00{$i}-FL"]);
        }
        // Dos filas del mismo documento: un solo aviso.
        $filas[] = $this->deTavariGroup(['documento' => 'tav-001-fl', 'calibre' => 'Calibre 12']);
        $deDocumento = fn (array $r) => array_values(array_filter(
            $r['advertencias'],
            fn (string $a) => str_starts_with($a, 'El documento'),
        ));

        $r = $this->armar($filas, ['corregir' => [self::MAL]]);

        $this->assertSame([$this->enOtroConvenio('TAV-001-FL', $otro, $registrada)], $deDocumento($r));
        $this->assertTrue($r['puede_importar']);

        // Sin pedir la corrección no se avisa.
        $this->assertSame([], $deDocumento($this->armar($filas)));
    }

    public function test_los_avisos_de_documentos_en_otro_convenio_se_topan_en_cinco_y_se_recortan(): void
    {
        $this->malEmparejado();
        $otro = $this->porCalibre([$this->c10], ['productor_id' => $this->splendid->id]);
        $documento = fn (int $i) => "{$i}-".str_repeat('D', 70);
        $registradas = [];
        for ($i = 1; $i <= 8; $i++) {
            $registradas[$i] = $this->crearRecepcion($otro, ['ticket_proveedor' => $documento($i)]);
        }

        $armar = function (int $documentos) use ($documento): array {
            $filas = [];
            for ($i = 1; $i <= $documentos; $i++) {
                $filas[] = $this->deTavariGroup(['documento' => $documento($i)]);
            }

            return array_values(array_filter(
                $this->armar($filas, ['corregir' => [self::MAL]])['advertencias'],
                fn (string $a) => ! str_starts_with($a, 'Al importar'),
            ));
        };

        $cinco = $armar(5);
        $this->assertCount(5, $cinco);
        $this->assertSame(
            $this->enOtroConvenio(mb_substr($documento(1), 0, 60).'…', $otro, $registradas[1]),
            $cinco[0],
        );
        $this->assertSame('Y 1 recepción más con estos documentos en otros convenios: revísala allá.', $armar(6)[5]);
        $this->assertSame('Y 3 recepciones más con estos documentos en otros convenios: revísalas allá.', $armar(8)[5]);
    }

    public function test_corregir_hace_una_sola_consulta_mas_sin_importar_cuantos_documentos(): void
    {
        $this->malEmparejado();
        $otro = $this->porCalibre([$this->c10], ['productor_id' => $this->splendid->id]);
        $this->crearRecepcion($otro, ['ticket_proveedor' => 'DOC-1']);
        $this->crearRecepcion($otro, ['ticket_proveedor' => 'DOC-2']);

        $consultas = function (string $productor, int $documentos, array $elecciones): int {
            $filas = [];
            for ($i = 1; $i <= $documentos; $i++) {
                $filas[] = $this->fila(['documento' => "DOC-{$i}", 'productor' => $productor]);
            }
            $convenio = Convenio::findOrFail($this->convenio->id);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $r = $this->armar($filas, $elecciones, $convenio);
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();
            $this->assertCount($documentos, $r['recepciones']);

            return $n;
        };
        $corregir = ['corregir' => [self::MAL]];

        $pocas = $consultas('Tavari Group', 30, $corregir);
        $this->assertSame($pocas, $consultas('Tavari Group', 300, $corregir));
        $this->assertSame($consultas('Grupo Tavari S.A.C', 30, []) + 1, $pocas);
    }

    // --- Recepciones y calibres ------------------------------------------------

    public function test_una_recepcion_por_documento_con_renglones_por_calibre(): void
    {
        $filas = [];
        foreach (['10´s', '12´s'] as $calibre) {
            for ($i = 0; $i < 10; $i++) {
                $filas[] = $this->fila(['calibre' => $calibre]);
            }
        }

        $r = $this->armar($filas, ['calibres' => ["10's" => $this->c10->id, "12's" => $this->c12->id]]);

        $this->assertSame([
            ['clave' => "10's", 'texto' => '10´s', 'calibre_id' => $this->c10->id, 'calibre' => 'Calibre 10', 'origen' => 'eleccion', 'filas' => 10, 'cajas' => 2850],
            ['clave' => "12's", 'texto' => '12´s', 'calibre_id' => $this->c12->id, 'calibre' => 'Calibre 12', 'origen' => 'eleccion', 'filas' => 10, 'cajas' => 2850],
        ], $r['calibres']);
        $this->assertSame([
            ['id' => $this->c10->id, 'nombre' => 'Calibre 10'],
            ['id' => $this->c12->id, 'nombre' => 'Calibre 12'],
        ], $r['opciones_calibre']);
        $this->assertSame([['id' => $this->tipo, 'nombre' => TipoCarga::find($this->tipo)->nombre]], $r['tipos_carga']);
        $this->assertSame($this->tipo, $r['tipo_carga_id']);
        $this->assertSame([[
            'clave' => 'doc:tav-001-fl', 'fecha' => '2026-11-06', 'ticket' => 'TAV-001-FL', 'filas' => range(2, 21),
            'cantidad' => 5700,
            'renglones' => [
                ['clave' => "10's", 'calibre_id' => $this->c10->id, 'calibre' => 'Calibre 10', 'cantidad' => 2850],
                ['clave' => "12's", 'calibre_id' => $this->c12->id, 'calibre' => 'Calibre 12', 'cantidad' => 2850],
            ],
            'estado' => 'nueva', 'errores' => [], 'registrada' => null, 'diferencias' => [],
        ]], $r['recepciones']);
        $this->assertSame([[
            'fecha' => '2026-11-06', 'ticket' => 'TAV-001-FL', 'cantidad' => 5700,
            'renglones' => [
                ['calibre_id' => $this->c10->id, 'cantidad' => 2850],
                ['calibre_id' => $this->c12->id, 'cantidad' => 2850],
            ],
            'tipo_carga_id' => $this->tipo,
        ]], $r['_nuevas']);
        $this->assertContains(
            ['tipo' => 'calibre', 'ambito_id' => $this->kent->id, 'texto' => '10´s', 'destino_id' => $this->c10->id],
            $r['_equivalencias'],
        );
        $this->assertContains(
            ['tipo' => 'calibre', 'ambito_id' => $this->kent->id, 'texto' => '12´s', 'destino_id' => $this->c12->id],
            $r['_equivalencias'],
        );
        $this->assertSame(5700, $r['resumen']['cajas_nuevas']);
        $this->assertTrue($r['puede_importar']);
    }

    public function test_calibre_con_el_mismo_nombre_se_resuelve_solo(): void
    {
        $diez = $this->crearCalibre($this->kent, '10´s');
        $convenio = $this->porCalibre([$diez]);

        $r = $this->armar([$this->fila(['calibre' => "10's"])], convenio: $convenio);

        $this->assertSame($diez->id, $r['calibres'][0]['calibre_id']);
        $this->assertSame('nombre', $r['calibres'][0]['origen']);
        $this->assertTrue($r['puede_importar']);
        $this->assertNotContains('calibre', array_column($r['_equivalencias'], 'tipo'));
    }

    public function test_dos_calibres_del_convenio_con_el_mismo_nombre_quedan_pendientes(): void
    {
        $a = $this->crearCalibre($this->kent, '10´s');
        $b = $this->crearCalibre($this->kent, "10's");
        $convenio = $this->porCalibre([$a, $b]);

        $r = $this->armar([$this->fila(['calibre' => "10's"])], convenio: $convenio);

        $this->assertNull($r['calibres'][0]['calibre_id']);
        $this->assertSame(1, $r['resumen']['calibres_pendientes']);
    }

    public function test_apostrofes_distintos_son_el_mismo_calibre_del_excel(): void
    {
        $r = $this->armar([
            $this->fila(['calibre' => '10´s']),
            $this->fila(['calibre' => "10's"]),
            $this->fila(['calibre' => '10`s']),
            $this->fila(['calibre' => '10’s']),
        ], ['calibres' => ["10's" => $this->c10->id]]);

        $this->assertCount(1, $r['calibres']);
        $this->assertSame(4, $r['calibres'][0]['filas']);
        $this->assertSame(1140, $r['calibres'][0]['cajas']);
        $this->assertCount(1, $r['recepciones'][0]['renglones']);
        $this->assertCount(1, array_filter($r['_equivalencias'], fn ($e) => $e['tipo'] === 'calibre'));
    }

    public function test_calibre_sin_emparejar_deja_pendiente_y_no_se_puede_importar(): void
    {
        $r = $this->armar([$this->fila(['calibre' => "7's"]), $this->fila()]);

        $this->assertSame(
            ['clave' => "7's", 'texto' => "7's", 'calibre_id' => null, 'calibre' => null, 'origen' => null, 'filas' => 1, 'cajas' => 285],
            $r['calibres'][0],
        );
        $this->assertSame(1, $r['resumen']['calibres_pendientes']);
        $this->assertSame('nueva', $r['recepciones'][0]['estado']);
        $this->assertNull($r['recepciones'][0]['renglones'][0]['calibre_id']);
        $this->assertSame(['Empareja 1 calibre del Excel.'], $r['pendientes']);
        $this->assertSame([], $r['_nuevas']);
        $this->assertFalse($r['puede_importar']);
    }

    public function test_un_calibre_numerico_se_empareja_y_su_clave_sigue_siendo_texto(): void
    {
        $this->equivalencia('calibre', $this->kent->id, '48', $this->c12->id);

        $r = $this->armar([$this->fila(['calibre' => '48']), $this->fila(['calibre' => '36'])], ['calibres' => [36 => $this->c10->id]]);

        $this->assertSame(['48', '36'], array_column($r['calibres'], 'clave'));
        $this->assertSame(['equivalencia', 'eleccion'], array_column($r['calibres'], 'origen'));
        $this->assertSame(['48', '36'], array_column($r['recepciones'][0]['renglones'], 'clave'));
        $this->assertTrue($r['puede_importar']);
    }

    public function test_equivalencia_guardada_resuelve_sola_y_fuera_del_convenio_no_cuenta(): void
    {
        $ajeno = $this->crearCalibre($this->kent, 'Calibre 7');
        $this->equivalencia('calibre', $this->kent->id, "10's", $this->c10->id);
        $this->equivalencia('calibre', $this->kent->id, "7's", $ajeno->id);
        // De otra variedad: no aplica a esta.
        $this->equivalencia('calibre', $this->kent->id + 999, "12's", $this->c12->id);

        $r = $this->armar([
            $this->fila(['calibre' => '10´s']),
            $this->fila(['calibre' => '7´s']),
            $this->fila(['calibre' => '12´s']),
        ]);

        $this->assertSame([$this->c10->id, null, null], array_column($r['calibres'], 'calibre_id'));
        $this->assertSame(['equivalencia', null, null], array_column($r['calibres'], 'origen'));
        $this->assertSame(2, $r['resumen']['calibres_pendientes']);
        $this->assertContains('Empareja 2 calibres del Excel.', $r['pendientes']);
    }

    public function test_la_eleccion_gana_a_la_equivalencia_y_la_igual_no_se_guarda(): void
    {
        $this->equivalencia('calibre', $this->kent->id, "10's", $this->c10->id);
        $filas = [$this->fila(['calibre' => '10´s'])];

        $igual = $this->armar($filas, ['calibres' => ["10's" => $this->c10->id]]);
        $this->assertSame('eleccion', $igual['calibres'][0]['origen']);
        $this->assertNotContains('calibre', array_column($igual['_equivalencias'], 'tipo'));

        $cambio = $this->armar($filas, ['calibres' => ["10's" => $this->c12->id]]);
        $this->assertSame($this->c12->id, $cambio['calibres'][0]['calibre_id']);
        $this->assertContains(
            ['tipo' => 'calibre', 'ambito_id' => $this->kent->id, 'texto' => '10´s', 'destino_id' => $this->c12->id],
            $cambio['_equivalencias'],
        );
    }

    public function test_dos_calibres_del_excel_al_mismo_calibre_se_suman_en_un_renglon(): void
    {
        $r = $this->armar(
            [$this->fila(['calibre' => '10´s']), $this->fila(['calibre' => 'diez', 'cantidad' => '15'])],
            ['calibres' => ["10's" => $this->c10->id, 'diez' => $this->c10->id]],
        );

        $this->assertSame('nueva', $r['recepciones'][0]['estado']);
        $this->assertCount(2, $r['recepciones'][0]['renglones']);
        $this->assertSame([['calibre_id' => $this->c10->id, 'cantidad' => 300]], $r['_nuevas'][0]['renglones']);
        $this->assertTrue($r['puede_importar']);
    }

    public function test_elegir_un_calibre_que_no_es_del_convenio_es_422(): void
    {
        $ajeno = $this->crearCalibre($this->kent, 'Calibre 7');

        $errores = $this->errores422(fn () => $this->armar([$this->fila()], ['calibres' => ['calibre 10' => $ajeno->id]]));

        $this->assertArrayHasKey('elecciones.calibres', $errores);
    }

    public function test_documento_con_varias_fechas_es_error(): void
    {
        $r = $this->armar([$this->fila(['fecha' => '2026-11-06']), $this->fila(['fecha' => '2026-11-05'])]);

        $this->assertCount(1, $r['recepciones']);
        $this->assertSame('error', $r['recepciones'][0]['estado']);
        $this->assertSame(['El documento TAV-001-FL trae varias fechas: 5 nov, 6 nov.'], $r['recepciones'][0]['errores']);
        $this->assertSame(1, $r['resumen']['con_error']);
        $this->assertSame(0, $r['resumen']['nuevas']);
        $this->assertSame([], $r['_nuevas']);
        $this->assertFalse($r['puede_importar']);
    }

    public function test_el_documento_se_compara_como_ticket(): void
    {
        $r = $this->armar([$this->fila(['documento' => 'TAV-001-FL']), $this->fila(['documento' => ' tav-001-fl '])]);

        $this->assertCount(1, $r['recepciones']);
        $this->assertSame('TAV-001-FL', $r['recepciones'][0]['ticket']);
        $this->assertSame(570, $r['recepciones'][0]['cantidad']);
    }

    public function test_sin_documento_agrupa_por_fecha_y_advierte(): void
    {
        $r = $this->armar([
            $this->fila(['documento' => null, 'fecha' => '2026-11-05']),
            $this->fila(['documento' => null, 'fecha' => '2026-11-06']),
            $this->fila(['documento' => null, 'fecha' => '2026-11-05']),
        ]);

        $this->assertSame(['fecha:2026-11-05', 'fecha:2026-11-06'], array_column($r['recepciones'], 'clave'));
        $this->assertSame([null, null], array_column($r['recepciones'], 'ticket'));
        $this->assertSame([570, 285], array_column($r['recepciones'], 'cantidad'));
        $this->assertNull($r['_nuevas'][0]['ticket']);
        $this->assertStringStartsWith('3 filas no traen documento', $r['advertencias'][0]);
        $this->assertTrue($r['puede_importar']);
    }

    public function test_ya_registrada_se_omite_y_muestra_diferencias(): void
    {
        $existente = $this->crearRecepcionConRenglones($this->convenio, [
            ['calibre_id' => $this->c10->id, 'cantidad' => 2750],
            ['calibre_id' => $this->c12->id, 'cantidad' => 2850],
        ], ['ticket_proveedor' => 'tav-001-fl ', 'fecha' => '2026-11-06']);

        $r = $this->armar([
            $this->fila(['cantidad' => '2850']),
            $this->fila(['cantidad' => '2850', 'calibre' => 'Calibre 12']),
            $this->fila(['documento' => 'TAV-002-FL']),
        ]);

        $recepcion = $r['recepciones'][0];
        $this->assertSame('ya_registrada', $recepcion['estado']);
        $this->assertSame([], $recepcion['errores']);
        $this->assertSame([
            'folio' => $existente->folio, 'cantidad' => 5600,
            'renglones' => [
                ['calibre_id' => $this->c10->id, 'cantidad' => 2750],
                ['calibre_id' => $this->c12->id, 'cantidad' => 2850],
            ],
        ], $recepcion['registrada']);
        $this->assertSame([
            'El archivo trae 5,700 cajas y el sistema tiene 5,600.',
            'Calibre 10: el archivo trae 2,850 cajas y el sistema tiene 2,750.',
        ], $recepcion['diferencias']);
        $this->assertSame(1, $r['resumen']['ya_registradas']);
        $this->assertSame(1, $r['resumen']['nuevas']);
        $this->assertSame(285, $r['resumen']['cajas_nuevas']);
        $this->assertSame(['TAV-002-FL'], array_column($r['_nuevas'], 'ticket'));
        $this->assertTrue($r['puede_importar']);
    }

    public function test_el_mismo_total_con_otro_reparto_muestra_la_diferencia_por_calibre(): void
    {
        $this->crearRecepcionConRenglones($this->convenio, [['calibre_id' => $this->c12->id, 'cantidad' => 285]], ['ticket_proveedor' => 'TAV-001-FL']);

        $r = $this->armar([$this->fila()]);

        $this->assertSame([
            'Calibre 10: el archivo trae 285 cajas y el sistema tiene 0.',
            'Calibre 12: el archivo trae 0 cajas y el sistema tiene 285.',
        ], $r['recepciones'][0]['diferencias']);
    }

    public function test_todo_ya_registrado_no_se_puede_importar(): void
    {
        $this->crearRecepcionConRenglones($this->convenio, [['calibre_id' => $this->c10->id, 'cantidad' => 285]], ['ticket_proveedor' => 'TAV-001-FL']);

        $r = $this->armar([$this->fila()]);

        $this->assertSame('ya_registrada', $r['recepciones'][0]['estado']);
        $this->assertSame([], $r['recepciones'][0]['diferencias']);
        $this->assertSame(['No hay recepciones nuevas en el archivo.'], $r['pendientes']);
        $this->assertSame([], $r['_nuevas']);
        $this->assertFalse($r['puede_importar']);
    }

    public function test_una_recepcion_borrada_o_de_otro_convenio_no_cuenta_como_registrada(): void
    {
        $otro = $this->porCalibre([$this->c10]);
        $this->crearRecepcionConRenglones($otro, [['calibre_id' => $this->c10->id, 'cantidad' => 285]], ['ticket_proveedor' => 'TAV-001-FL']);
        $this->crearRecepcionConRenglones($this->convenio, [['calibre_id' => $this->c10->id, 'cantidad' => 285]], ['ticket_proveedor' => 'TAV-001-FL'])->delete();

        $r = $this->armar([$this->fila()]);

        $this->assertSame('nueva', $r['recepciones'][0]['estado']);
    }

    public function test_fecha_fuera_de_vigencia_y_calibre_sin_precio_son_error_de_la_recepcion(): void
    {
        // El precio del calibre 12 empieza a media vigencia.
        ConvenioPrecio::where('convenio_id', $this->convenio->id)->where('calibre_id', $this->c12->id)
            ->update(['vigencia_inicio' => '2026-11-20']);

        $r = $this->armar([
            $this->fila(['calibre' => 'Calibre 12', 'documento' => 'A']),
            $this->fila(['documento' => 'B', 'fecha' => '2026-10-31']),
            $this->fila(['documento' => 'C']),
        ]);

        $this->assertSame(['error', 'error', 'nueva'], array_column($r['recepciones'], 'estado'));
        $this->assertSame([ReglasRenglonesRecepcion::MENSAJE_PRECIO], $r['recepciones'][0]['errores']);
        $this->assertSame(['La fecha está fuera del convenio (1 nov a 30 nov).'], $r['recepciones'][1]['errores']);
        $this->assertSame(2, $r['resumen']['con_error']);
        $this->assertFalse($r['puede_importar']);
        $this->assertNotSame([], $r['pendientes']);
    }

    public function test_sin_ningun_precio_a_la_fecha_las_recepciones_explican_el_motivo(): void
    {
        $r = $this->armar([$this->fila(['fecha' => '2026-10-31'])]);

        $this->assertSame([], $r['tipos_carga']);
        $this->assertNull($r['tipo_carga_id']);
        $this->assertSame('error', $r['recepciones'][0]['estado']);
        $this->assertSame(['La fecha está fuera del convenio (1 nov a 30 nov).'], $r['recepciones'][0]['errores']);
        $this->assertContains('El convenio no tiene precio vigente para las fechas del archivo.', $r['pendientes']);
        $this->assertFalse($r['puede_importar']);
    }

    public function test_un_convenio_liquidado_da_error_en_la_recepcion(): void
    {
        $this->crearLiquidacion($this->convenio);

        $r = $this->armar([$this->fila()]);

        $this->assertSame([ReglasRecepcion::MENSAJE_CONVENIO_LIQUIDADO], $r['recepciones'][0]['errores']);
    }

    public function test_cantidad_no_entera_o_cero_es_error_de_fila(): void
    {
        $r = $this->armar([
            $this->fila(),
            $this->fila(['cantidad' => '0']),
            $this->fila(['cantidad' => '12.5']),
            $this->fila(['cantidad' => '1,200']),
            $this->fila(['cantidad' => null]),
            $this->fila(['documento' => 'TAV-002-FL']),
        ]);

        $this->assertSame([3, 4, 5, 6], array_column($r['errores_filas'], 'fila'));
        $this->assertSame(['La cantidad debe ser mayor a cero.'], $r['errores_filas'][0]['errores']);
        $this->assertSame(['La cantidad va en números enteros.'], $r['errores_filas'][1]['errores']);
        $this->assertSame(['La cantidad «1,200» no es válida: use un número entero, sin comas ni puntos.'], $r['errores_filas'][2]['errores']);
        $this->assertSame(['Falta la cantidad.'], $r['errores_filas'][3]['errores']);
        $this->assertSame(['error', 'nueva'], array_column($r['recepciones'], 'estado'));
        $this->assertSame(['Revisa las filas 3, 4, 5, 6.'], $r['recepciones'][0]['errores']);
        $this->assertSame(285, $r['recepciones'][0]['cantidad']);
        $this->assertFalse($r['puede_importar']);
    }

    public function test_fecha_ilegible_es_error_de_fila(): void
    {
        $r = $this->armar([
            $this->fila(),
            $this->fila(['fecha' => null, 'fecha_original' => '13/45/2026']),
            $this->fila(['fecha' => null, 'documento' => null]),
        ]);

        $this->assertSame([
            ['fila' => 3, 'errores' => ['La fecha «13/45/2026» no se entiende; usa m/d/aaaa.']],
            ['fila' => 4, 'errores' => ['Falta la fecha.']],
        ], $r['errores_filas']);
        // La del documento se marca; la que no tiene ni documento ni fecha no forma recepción.
        $this->assertCount(1, $r['recepciones']);
        $this->assertSame('error', $r['recepciones'][0]['estado']);
        $this->assertSame(['Revisa la fila 3.'], $r['recepciones'][0]['errores']);
        $this->assertFalse($r['puede_importar']);
    }

    public function test_un_documento_de_mas_de_60_caracteres_es_error(): void
    {
        $r = $this->armar([$this->fila(['documento' => str_repeat('A', 61)])]);

        $this->assertSame(['El ticket no puede pasar de 60 caracteres.'], $r['recepciones'][0]['errores']);
    }

    public function test_un_total_que_no_cabe_es_error_sin_calibres(): void
    {
        $convenio = $this->clasico();

        $r = $this->armar([$this->fila(['cantidad' => '999999999999']), $this->fila(['cantidad' => '5'])], convenio: $convenio);

        $this->assertSame([ReglasRenglonesRecepcion::MENSAJE_SUMA], $r['recepciones'][0]['errores']);
    }

    public function test_los_errores_de_excel_son_errores_de_fila_y_no_juntan_recepciones(): void
    {
        $r = $this->armar([
            $this->fila(['documento' => '#N/A']),
            $this->fila(['documento' => '#N/A', 'fecha' => '2026-11-07']),
            $this->fila(['calibre' => '#REF!', 'documento' => 'B']),
            $this->fila(['cantidad' => '#VALUE!', 'documento' => 'C']),
        ]);

        $this->assertSame(['doc:b', 'doc:c'], array_column($r['recepciones'], 'clave'));
        $this->assertSame(['error', 'error'], array_column($r['recepciones'], 'estado'));
        $this->assertSame(['La celda de documento trae un error de Excel (#N/A).'], $r['errores_filas'][0]['errores']);
        $this->assertSame(['La celda de calibre trae un error de Excel (#REF!).'], $r['errores_filas'][2]['errores']);
        $this->assertSame(['La celda de cantidad trae un error de Excel (#VALUE!).'], $r['errores_filas'][3]['errores']);
        $this->assertSame(['calibre 10'], array_column($r['calibres'], 'clave'));
        $this->assertSame([], $r['_nuevas']);
        $this->assertFalse($r['puede_importar']);
    }

    public function test_un_error_de_excel_en_el_nombre_no_se_reconoce_ni_se_guarda(): void
    {
        $clave = '#n/a|mangoes|kent';
        $r = $this->armar([$this->fila(['productor' => '#N/A'])], ['grupos' => [$clave]]);

        $this->assertSame('sin_reconocer', $this->grupo($r, $clave)['estado']);
        $this->assertSame(['La celda de productor trae un error de Excel (#N/A).'], $r['errores_filas'][0]['errores']);
        $this->assertNotContains('productor', array_column($r['_equivalencias'], 'tipo'));
        $this->assertFalse($r['puede_importar']);
    }

    public function test_solo_se_reportan_errores_de_filas_de_grupos_marcados(): void
    {
        $r = $this->armar([
            $this->fila(),
            $this->deSplendid(['cantidad' => 'abc', 'fecha' => null, 'calibre' => null]),
        ]);

        $this->assertSame([], $r['errores_filas']);
        $this->assertTrue($r['puede_importar']);
    }

    public function test_sin_columna_de_calibre_un_convenio_por_calibre_es_422(): void
    {
        $errores = $this->errores422(fn () => $this->armar([$this->fila(['calibre' => null])], lectura: ['tiene_calibre' => false]));

        $this->assertSame(['Faltan columnas obligatorias: Size Name.'], $errores['archivo']);
    }

    public function test_una_fila_sin_calibre_es_error_en_un_convenio_por_calibre(): void
    {
        $r = $this->armar([$this->fila(), $this->fila(['calibre' => null])]);

        $this->assertSame([['fila' => 3, 'errores' => ['Falta el calibre.']]], $r['errores_filas']);
        $this->assertSame('error', $r['recepciones'][0]['estado']);
        $this->assertCount(1, $r['calibres']);
        $this->assertFalse($r['puede_importar']);
    }

    public function test_convenio_por_kilo_es_422(): void
    {
        $convenio = $this->clasico(['unidad' => 'kg']);

        $errores = $this->errores422(fn () => $this->armar([$this->fila()], convenio: $convenio));

        $this->assertSame(
            ['Este convenio se paga por kilo y el Excel no trae kilos; captura sus recepciones a mano.'],
            $errores['convenio'],
        );
    }

    public function test_convenio_sin_calibres_suma_en_la_cabecera(): void
    {
        $convenio = $this->clasico();

        $r = $this->armar(
            [$this->fila(['calibre' => null]), $this->fila(['calibre' => '10´s', 'cantidad' => '15'])],
            convenio: $convenio,
            lectura: ['tiene_calibre' => false],
        );

        $this->assertFalse($r['convenio']['usa_calibres']);
        $this->assertSame([], $r['calibres']);
        $this->assertSame([], $r['opciones_calibre']);
        $this->assertSame([], $r['recepciones'][0]['renglones']);
        $this->assertSame(300, $r['recepciones'][0]['cantidad']);
        $this->assertSame('nueva', $r['recepciones'][0]['estado']);
        $this->assertSame([], $r['_nuevas'][0]['renglones']);
        $this->assertSame(300, $r['_nuevas'][0]['cantidad']);
        $this->assertTrue($r['puede_importar']);
        $this->assertSame(['productor', 'variedad'], array_column($r['_equivalencias'], 'tipo'));
    }

    public function test_un_convenio_sin_calibres_ya_registrado_compara_solo_el_total(): void
    {
        $convenio = $this->clasico();
        $existente = $this->crearRecepcion($convenio, ['ticket_proveedor' => 'TAV-001-FL', 'cantidad' => 1]);

        $r = $this->armar([$this->fila()], convenio: $convenio);

        $this->assertSame(['folio' => $existente->folio, 'cantidad' => 1, 'renglones' => []], $r['recepciones'][0]['registrada']);
        $this->assertSame(['El archivo trae 285 cajas y el sistema tiene 1.'], $r['recepciones'][0]['diferencias']);
    }

    public function test_varios_tipos_de_carga_piden_elegir(): void
    {
        $otro = TipoCarga::create(['enterprise_id' => $this->sbp->id, 'nombre' => 'Bin de prueba']);
        $futuro = TipoCarga::create(['enterprise_id' => $this->sbp->id, 'nombre' => 'Tipo futuro']);
        foreach ([[$otro->id, '2026-11-01'], [$futuro->id, '2026-11-07']] as [$tipo, $desde]) {
            ConvenioPrecio::create([
                'convenio_id' => $this->convenio->id, 'tipo_carga_id' => $tipo, 'precio' => 90, 'vigencia_inicio' => $desde,
            ]);
        }
        $filas = [$this->fila()];

        $sin = $this->armar($filas);
        $this->assertSame([$this->tipo, $otro->id], array_column($sin['tipos_carga'], 'id'));
        $this->assertNull($sin['tipo_carga_id']);
        $this->assertSame(['Elige el tipo de carga.'], $sin['pendientes']);
        $this->assertSame('nueva', $sin['recepciones'][0]['estado']);
        $this->assertSame([], $sin['_nuevas']);
        $this->assertFalse($sin['puede_importar']);

        $con = $this->armar($filas, ['tipo_carga_id' => $otro->id]);
        $this->assertSame($otro->id, $con['tipo_carga_id']);
        $this->assertSame($otro->id, $con['_nuevas'][0]['tipo_carga_id']);
        $this->assertTrue($con['puede_importar']);

        $errores = $this->errores422(fn () => $this->armar($filas, ['tipo_carga_id' => $futuro->id]));
        $this->assertArrayHasKey('elecciones.tipo_carga_id', $errores);
    }

    public function test_sin_filas_de_recepcion_no_se_puede_importar(): void
    {
        $r = $this->armar([], lectura: ['ignoradas_tipo' => 4]);

        $this->assertSame([], $r['grupos']);
        $this->assertSame([], $r['recepciones']);
        $this->assertSame(4, $r['resumen']['filas']);
        $this->assertSame($this->tipo, $r['tipo_carga_id']);
        $this->assertSame(['No hay recepciones nuevas en el archivo.'], $r['pendientes']);
        $this->assertFalse($r['puede_importar']);
    }

    // --- Avisos ------------------------------------------------------------------

    private function avisoRezaga(string $porcentaje): string
    {
        return "Las recepciones se importan sin kilos ni rezaga: este convenio acepta {$porcentaje} % de rezaga"
            .' y no se podrán pagar ni liquidar hasta capturarlos en cada una.';
    }

    public function test_avisa_la_rezaga_pactada_sin_ceros_de_sobra(): void
    {
        foreach (['3' => 3, '2.5' => 2.5, '10' => 10] as $texto => $porcentaje) {
            $convenio = $this->porCalibre([$this->c10], ['porcentaje_rezaga' => $porcentaje]);

            $r = $this->armar([$this->fila()], convenio: $convenio);

            $this->assertSame([$this->avisoRezaga((string) $texto)], $r['advertencias']);
            $this->assertTrue($r['puede_importar']);
        }
    }

    public function test_sin_rezaga_pactada_o_sin_recepciones_nuevas_no_avisa(): void
    {
        $this->assertSame([], $this->armar([$this->fila()])['advertencias']);

        $convenio = $this->porCalibre([$this->c10], ['porcentaje_rezaga' => 3]);
        $this->crearRecepcionConRenglones($convenio, [['calibre_id' => $this->c10->id, 'cantidad' => 285]], ['ticket_proveedor' => 'TAV-001-FL']);

        $this->assertSame([], $this->armar([$this->fila()], convenio: $convenio)['advertencias']);
    }

    public function test_un_documento_con_filas_de_grupos_sin_reconocer_sin_marcar_avisa(): void
    {
        $r = $this->armar([
            $this->fila(),
            $this->fila(['productor' => 'Tavari Group', 'documento' => ' tav-001-fl ']),
            $this->fila(['productor' => 'Tavari Group']),
            $this->fila(['documento' => 'TAV-002-FL']),
            $this->fila(['productor' => 'Otro Grower', 'documento' => 'TAV-002-FL']),
            // Su documento no entra: no hay nada partido.
            $this->fila(['productor' => 'Otro Grower', 'documento' => 'ZZZ']),
            $this->fila(['productor' => 'Otro Grower', 'documento' => null]),
        ]);

        $this->assertSame([
            'El documento TAV-001-FL también trae 2 filas de grupos no marcados.',
            'El documento TAV-002-FL también trae 1 fila de grupos no marcados.',
        ], $r['advertencias']);
        $this->assertTrue($r['puede_importar']);
    }

    public function test_un_documento_compartido_con_un_grupo_de_otro_o_ya_marcado_no_avisa(): void
    {
        $filas = [
            $this->fila(),
            $this->deSplendid(['documento' => 'TAV-001-FL']),
            $this->fila(['productor' => 'Tavari Group']),
        ];

        $r = $this->armar($filas, ['grupos' => [self::TAVARI, 'tavari group|mangoes|kent']]);

        $this->assertSame([], $r['advertencias']);
    }

    public function test_los_avisos_de_documentos_partidos_se_topan_en_cinco(): void
    {
        $armar = function (int $documentos): array {
            $filas = [];
            for ($i = 1; $i <= $documentos; $i++) {
                $filas[] = $this->fila(['documento' => "DOC-{$i}"]);
                $filas[] = $this->fila(['documento' => "DOC-{$i}", 'productor' => 'Tavari Group']);
            }

            return $this->armar($filas)['advertencias'];
        };

        $this->assertCount(5, $armar(5));

        $seis = $armar(6);
        $this->assertCount(6, $seis);
        $this->assertSame('El documento DOC-5 también trae 1 fila de grupos no marcados.', $seis[4]);
        $this->assertSame('Y 1 documento más con filas de grupos no marcados.', $seis[5]);

        $this->assertSame('Y 3 documentos más con filas de grupos no marcados.', $armar(8)[5]);
    }

    public function test_el_documento_del_aviso_se_recorta(): void
    {
        $largo = str_repeat('A', 61);

        $r = $this->armar([$this->fila(['documento' => $largo]), $this->fila(['documento' => $largo, 'productor' => 'Tavari Group'])]);

        $this->assertSame(
            ['El documento '.str_repeat('A', 60).'… también trae 1 fila de grupos no marcados.'],
            $r['advertencias'],
        );
    }

    private function capturada(array $over = [], ?Convenio $convenio = null): string
    {
        return $this->crearRecepcionConRenglones(
            $convenio ?? $this->convenio,
            [['calibre_id' => $this->c10->id, 'cantidad' => 285]],
            $over + ['fecha' => '2026-11-06'],
        )->folio;
    }

    public function test_avisa_recepciones_ya_capturadas_en_las_fechas_de_las_nuevas(): void
    {
        $sinTicket = $this->capturada();
        $conOtroTicket = $this->capturada(['ticket_proveedor' => 'A MANO']);
        $otroDia = $this->capturada(['fecha' => '2026-11-05']);
        // Ninguna de estas cuenta: ya casada con un documento, borrada, de otro convenio o de otra fecha.
        $this->capturada(['ticket_proveedor' => 'tav-009-fl ']);
        $this->capturada(['ticket_proveedor' => 'TAV-009-FL']);
        $this->crearRecepcion($this->convenio, ['fecha' => '2026-11-06'])->delete();
        $this->capturada(convenio: $this->porCalibre([$this->c10]));
        $this->capturada(['fecha' => '2026-11-07']);

        $r = $this->armar([
            $this->fila(),
            $this->fila(['documento' => null, 'fecha' => '2026-11-05']),
            $this->fila(['documento' => 'TAV-009-FL']),
        ]);

        $this->assertSame(['nueva', 'nueva', 'ya_registrada'], array_column($r['recepciones'], 'estado'));
        $this->assertSame([
            "El convenio ya tiene recepciones el 5 nov ({$otroDia} sin ticket): revisa que no se dupliquen.",
            "El convenio ya tiene recepciones el 6 nov ({$sinTicket} sin ticket, {$conOtroTicket}): revisa que no se dupliquen.",
        ], array_values(array_filter($r['advertencias'], fn (string $a) => str_starts_with($a, 'El convenio'))));
        $this->assertTrue($r['puede_importar']);
    }

    public function test_las_fechas_sin_recepciones_nuevas_no_avisan_duplicados(): void
    {
        $this->capturada(['ticket_proveedor' => 'TAV-001-FL']);
        $this->capturada(['fecha' => '2026-11-07']);

        // Ya registrada el día 6; con error el día 7.
        $r = $this->armar([$this->fila(), $this->fila(['documento' => 'B', 'fecha' => '2026-11-07', 'cantidad' => '0'])]);

        $this->assertSame(['ya_registrada', 'error'], array_column($r['recepciones'], 'estado'));
        $this->assertSame([], $r['advertencias']);
    }

    public function test_los_avisos_de_posibles_duplicados_se_topan_en_cinco_fechas(): void
    {
        $armar = function (int $dias): array {
            $filas = [];
            for ($dia = 1; $dia <= $dias; $dia++) {
                $filas[] = $this->fila(['documento' => "DOC-{$dia}", 'fecha' => sprintf('2026-11-%02d', $dia)]);
            }

            return $this->armar($filas)['advertencias'];
        };
        for ($dia = 1; $dia <= 8; $dia++) {
            $this->capturada(['fecha' => sprintf('2026-11-%02d', $dia)]);
        }

        $this->assertCount(5, $armar(5));

        $seis = $armar(6);
        $this->assertCount(6, $seis);
        $this->assertStringStartsWith('El convenio ya tiene recepciones el 5 nov (', $seis[4]);
        $this->assertSame('Y 1 fecha más con recepciones ya capturadas: revisa que no se dupliquen.', $seis[5]);

        $this->assertSame('Y 3 fechas más con recepciones ya capturadas: revisa que no se dupliquen.', $armar(8)[5]);
    }

    public function test_un_convenio_sin_calibres_ignora_los_errores_de_excel_en_size_name(): void
    {
        $convenio = $this->clasico();

        $r = $this->armar([$this->fila(['calibre' => '#N/A']), $this->fila(['calibre' => '#REF!'])], convenio: $convenio);

        $this->assertSame([], $r['errores_filas']);
        $this->assertSame('nueva', $r['recepciones'][0]['estado']);
        $this->assertSame(570, $r['recepciones'][0]['cantidad']);
        $this->assertTrue($r['puede_importar']);
    }

    public function test_trescientas_recepciones_no_hacen_una_consulta_por_recepcion(): void
    {
        $this->crearRecepcionConRenglones($this->convenio, [['calibre_id' => $this->c10->id, 'cantidad' => 285]], ['ticket_proveedor' => 'DOC-1']);

        $consultas = function (int $documentos): int {
            $filas = [];
            for ($i = 1; $i <= $documentos; $i++) {
                $filas[] = $this->fila(['documento' => "DOC-{$i}"]);
            }
            $convenio = Convenio::findOrFail($this->convenio->id);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $r = $this->armar($filas, convenio: $convenio);
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();
            $this->assertCount($documentos, $r['recepciones']);

            return $n;
        };

        $pocas = $consultas(30);
        $this->assertSame($pocas, $consultas(300));
        $this->assertLessThan(15, $pocas);
    }
}
