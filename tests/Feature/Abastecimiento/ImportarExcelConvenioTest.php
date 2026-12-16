<?php

namespace Tests\Feature\Abastecimiento;

use App\Events\AbastecimientoUpdated;
use App\Models\Abastecimiento\Convenio;
use App\Models\Abastecimiento\ConvenioPrecio;
use App\Models\Abastecimiento\Cultivo;
use App\Models\Abastecimiento\EquivalenciaImportacion;
use App\Models\Abastecimiento\Productor;
use App\Models\Abastecimiento\Recepcion;
use App\Models\Abastecimiento\RecepcionCalibre;
use App\Models\Abastecimiento\TipoCarga;
use App\Models\Abastecimiento\Variedad;
use App\Models\CRM\CrmProductoCalibre;
use App\Models\User;
use App\Services\Abastecimiento\ImportadorRecepcionesConvenio;
use App\Services\Abastecimiento\LectorExcelRecepcion;
use App\Services\Abastecimiento\PreviaImportacionConvenio;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesAbastecimientoFixtures;
use Tests\TestCase;

/**
 * Importar a un convenio el Excel del sistema de recepción: vista previa e importación por HTTP
 * con un .xlsx real. «Hoy» es el 29 de noviembre de 2026; el convenio va del 1 al 30.
 */
class ImportarExcelConvenioTest extends TestCase
{
    use RefreshDatabase;
    use CreatesAbastecimientoFixtures;

    private const ENCABEZADOS = [
        'Transaction Date', 'Transaction Type', 'Grower Name', 'Commodity Name', 'Pack Style Name',
        'Label Name', 'Size Name', 'Qty', 'Tag Document', 'Variety Name',
    ];

    /** Clave del grupo de las filas de `renglon()`: el Excel escribe otro nombre que el catálogo. */
    private const GRUPO = 'tavari peru sac|mangoes|kent export';

    private User $admin;

    private Productor $tavari;

    private Variedad $kent;

    private CrmProductoCalibre $c10;

    private CrmProductoCalibre $c12;

    private Convenio $convenio;

    private int $tipo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAbastecimiento();
        $this->admin = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($this->admin);

        $hoy = CarbonImmutable::parse('2026-11-29 10:00', 'America/Mazatlan');
        Carbon::setTestNow($hoy);
        CarbonImmutable::setTestNow($hoy);

        $this->tavari = Productor::create([
            'enterprise_id' => $this->sbp->id, 'nombre' => 'Grupo Tavari S.A.C', 'tipo' => 'productor', 'is_active' => true,
        ]);
        $cultivo = Cultivo::where('enterprise_id', $this->sbp->id)->where('nombre', 'Mango')->firstOrFail();
        $this->kent = Variedad::firstOrCreate(['cultivo_id' => $cultivo->id, 'nombre' => 'Kent']);
        $this->c10 = $this->crearCalibre($this->kent, 'Calibre 10', true, 1);
        $this->c12 = $this->crearCalibre($this->kent, 'Calibre 12', true, 2);
        $this->convenio = $this->crearConvenioPorCalibre(
            $this->sbp,
            [['calibre' => $this->c10], ['calibre' => $this->c12]],
            $this->datosConvenio(),
        );
        $this->tipo = (int) $this->convenio->precios->first()->tipo_carga_id;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function datosConvenio(array $over = []): array
    {
        return $over + [
            'productor_id' => $this->tavari->id,
            'cultivo_id' => $this->kent->cultivo_id,
            'variedad_id' => $this->kent->id,
            'fecha_inicio' => '2026-11-01',
            'fecha_fin' => '2026-11-30',
        ];
    }

    /** Renglón del Excel en el orden de ENCABEZADOS. */
    private function renglon(
        string $documento,
        string $calibre = '10´s',
        int|string $cajas = 100,
        string $fecha = '11/5/2026',
        string $productor = 'Tavari Peru SAC',
        string $variedad = 'Kent Export',
        string $producto = 'Mangoes',
        string $tipo = 'GWR',
    ): array {
        return [$fecha, $tipo, $productor, $producto, '252open Top Box', 'Generic', $calibre, $cajas, $documento, $variedad];
    }

    /** Dos documentos con dos calibres cada uno, más una fila de otro productor y otra que no es recepción. */
    private function filas(): array
    {
        return [
            $this->renglon('TAV-001-FL', '10´s', 100),
            $this->renglon('TAV-001-FL', '12´s', 50),
            $this->renglon('TAV-002-FL', "10's", 30, '11/6/2026'),
            $this->renglon('TAV-002-FL', '12`s', 15, '11/6/2026'),
            // Otro texto del Excel que se empareja con el mismo calibre: se suma en un renglón.
            $this->renglon('TAV-002-FL', '12/4s', 5, '11/6/2026'),
            $this->renglon('SFA-1', '48`s', 40, '11/6/2026', 'Splendid Farms SPR de RL', 'Yellow', 'Corn'),
            $this->renglon('TAV-003-FL', '10´s', 7, '11/6/2026', tipo: 'GSH'),
        ];
    }

    private function elecciones(array $over = []): array
    {
        return $over + [
            'grupos' => [self::GRUPO],
            'calibres' => ["10's" => $this->c10->id, "12's" => $this->c12->id, '12/4s' => $this->c12->id],
            'tipo_carga_id' => null,
        ];
    }

    private function url(?Convenio $convenio = null, bool $previa = false, ?int $id = null): string
    {
        $id ??= ($convenio ?? $this->convenio)->id;

        return "/api/splendidbyporvenir/administration/abastecimiento/convenios/{$id}/recepciones-excel"
            .($previa ? '/vista-previa' : '');
    }

    private function excel(array $filas): UploadedFile
    {
        return $this->crearXlsx($filas, self::ENCABEZADOS, 'recepcion.xlsx');
    }

    /** @param  array<string, mixed>|string|null  $elecciones */
    private function enviar(string $url, array $filas, array|string|null $elecciones = null): TestResponse
    {
        $cuerpo = ['archivo' => $this->excel($filas)];
        if ($elecciones !== null) {
            $cuerpo['elecciones'] = is_string($elecciones) ? $elecciones : json_encode((object) $elecciones);
        }

        return $this->withHeader('Accept', 'application/json')->post($url, $cuerpo);
    }

    private function previa(array $filas, array|string|null $elecciones = null, ?Convenio $convenio = null): TestResponse
    {
        return $this->enviar($this->url($convenio, true), $filas, $elecciones);
    }

    private function importar(array $filas, array|string|null $elecciones = null, ?Convenio $convenio = null): TestResponse
    {
        return $this->enviar($this->url($convenio), $filas, $elecciones);
    }

    /** Lo que se escribiría: recepciones, renglones, equivalencias y contador de folios. */
    private function huella(): array
    {
        return [
            Recepcion::withTrashed()->count(),
            RecepcionCalibre::count(),
            EquivalenciaImportacion::count(),
            DB::table('abs_folios')->where('prefijo', 'RC')->value('ultimo'),
        ];
    }

    public function test_sin_permiso_importar_es_403_y_convenio_ajeno_es_404(): void
    {
        $this->otorgarAbs($this->captor, $this->sbp, 'recepciones', ['view', 'create', 'edit', 'delete']);
        Sanctum::actingAs($this->captor);
        $antes = $this->huella();

        $this->previa($this->filas(), $this->elecciones())->assertForbidden();
        $this->importar($this->filas(), $this->elecciones())->assertForbidden();
        $this->assertSame($antes, $this->huella());

        $this->otorgarAbs($this->captor, $this->sbp, 'recepciones', ['importar']);
        $ajeno = $this->crearConvenio($this->otra);
        $borrado = $this->crearConvenio($this->sbp, $this->datosConvenio());
        $borrado->delete();

        foreach ([$ajeno->id, $borrado->id, 999999] as $id) {
            $this->enviar($this->url(previa: true, id: $id), $this->filas())->assertNotFound();
            $this->enviar($this->url(id: $id), $this->filas())->assertNotFound();
        }
        $this->assertSame(0, Recepcion::count());

        $this->previa($this->filas(), $this->elecciones())->assertOk();
        $this->importar($this->filas(), $this->elecciones())->assertCreated();
        $this->assertSame([$this->captor->id], Recepcion::pluck('created_by')->unique()->values()->all());
    }

    public function test_sin_archivo_o_con_uno_que_no_es_excel_es_422(): void
    {
        $json = ['Accept' => 'application/json'];

        foreach ([$this->url(), $this->url(previa: true)] as $url) {
            $this->withHeaders($json)->post($url, [])->assertStatus(422)
                ->assertJsonPath('errors.archivo.0', 'Sube el archivo de Excel con las recepciones.');
            $this->withHeaders($json)->post($url, ['archivo' => UploadedFile::fake()->create('datos.pdf', 10, 'application/pdf')])
                ->assertStatus(422)->assertJsonValidationErrors('archivo');
            $this->withHeaders($json)->post($url, ['archivo' => UploadedFile::fake()->create('grande.xlsx', 6000)])
                ->assertStatus(422)->assertJsonValidationErrors('archivo');
            $this->withHeaders($json)->post($url, ['archivo' => UploadedFile::fake()->createWithContent('falso.xlsx', 'no es un excel')])
                ->assertStatus(422)->assertJsonValidationErrors('archivo');
        }
        $this->assertSame(0, Recepcion::count());
    }

    public function test_vista_previa_no_escribe_nada(): void
    {
        Event::fake([AbastecimientoUpdated::class]);
        $antes = $this->huella();

        $r = $this->previa($this->filas(), $this->elecciones());

        $r->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.convenio', ['id' => $this->convenio->id, 'folio' => $this->convenio->folio, 'usa_calibres' => true])
            ->assertJsonPath('data.puede_importar', true)
            ->assertJsonPath('data.pendientes', [])
            ->assertJsonPath('data.tipo_carga_id', $this->tipo)
            ->assertJsonPath('data.resumen.nuevas', 2)
            ->assertJsonPath('data.resumen.cajas_nuevas', 200)
            ->assertJsonPath('data.resumen.ignoradas_tipo', 1)
            ->assertJsonPath('data.resumen.ignoradas_otro', 1)
            ->assertJsonPath('data.recepciones.0.clave', 'doc:tav-001-fl')
            ->assertJsonPath('data.recepciones.0.fecha', '2026-11-05')
            ->assertJsonPath('data.recepciones.0.ticket', 'TAV-001-FL');
        $this->assertSame([
            'convenio', 'grupos', 'calibres', 'opciones_calibre', 'tipos_carga', 'tipo_carga_id', 'recepciones',
            'errores_filas', 'otros_convenios', 'resumen', 'advertencias', 'pendientes', 'puede_importar',
        ], array_keys($r->json('data')));
        $this->assertSame($antes, $this->huella());
        Event::assertNotDispatched(AbastecimientoUpdated::class);
    }

    public function test_sin_elecciones_usa_lo_preseleccionado_y_con_grupos_vacios_no_marca_nada(): void
    {
        $filas = [$this->renglon('TAV-001-FL', 'Calibre 10', 10, productor: 'Grupo Tavari S.A.C', variedad: 'Kent')];

        $sinCorregir = ['{"corregir":[]}', '{"corregir":null}', '{"corregir":["no|esta|aqui"]}'];
        foreach ([null, '', '{}', '{"grupos":null,"calibres":{},"tipo_carga_id":null}', '{"calibres":[]}', ...$sinCorregir] as $elecciones) {
            $this->previa($filas, $elecciones)->assertOk()
                ->assertJsonPath('data.grupos.0.marcado', true)
                ->assertJsonPath('data.puede_importar', true);
        }
        $this->previa($filas, '{"grupos":[]}')->assertOk()
            ->assertJsonPath('data.grupos.0.marcado', false)
            ->assertJsonPath('data.puede_importar', false);
        // Los ids también llegan como texto.
        $this->previa($filas, ['calibres' => ['calibre 10' => (string) $this->c12->id], 'tipo_carga_id' => (string) $this->tipo])
            ->assertOk()
            ->assertJsonPath('data.calibres.0.calibre_id', $this->c12->id)
            ->assertJsonPath('data.calibres.0.origen', 'eleccion')
            ->assertJsonPath('data.tipo_carga_id', $this->tipo);
    }

    public function test_importa_las_nuevas_con_renglones_folios_y_equivalencias(): void
    {
        // Ya capturada a mano: se omite y gasta el RC-0001.
        $this->crearRecepcionConRenglones($this->convenio, [['calibre_id' => $this->c10->id, 'cantidad' => 9]], [
            'fecha' => '2026-11-04', 'ticket_proveedor' => 'TAV-000-FL',
        ]);
        $filas = [...$this->filas(), $this->renglon('tav-000-fl', '10´s', 9, '11/4/2026')];

        $r = $this->importar($filas, $this->elecciones());

        $r->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Se importaron 2 recepciones.');
        $this->assertSame(
            ['importadas' => 2, 'ya_registradas' => 1, 'folios' => ['primero' => 'RC-0002', 'ultimo' => 'RC-0003']],
            $r->json('data'),
        );

        $nuevas = Recepcion::where('folio', '!=', 'RC-0001')->orderBy('id')->get();
        $this->assertSame(['RC-0002', 'RC-0003'], $nuevas->pluck('folio')->all());
        $this->assertSame(['TAV-001-FL', 'TAV-002-FL'], $nuevas->pluck('ticket_proveedor')->all());
        $this->assertSame(['2026-11-05', '2026-11-06'], $nuevas->map(fn ($n) => $n->fecha->format('Y-m-d'))->all());
        $this->assertSame(['150.00', '50.00'], $nuevas->pluck('cantidad')->all());
        foreach ($nuevas as $recepcion) {
            $this->assertNull($recepcion->kilos);
            $this->assertNull($recepcion->rezaga_kg);
            $this->assertNull($recepcion->notas);
            $this->assertSame($this->admin->id, $recepcion->created_by);
            $this->assertSame($this->sbp->id, $recepcion->enterprise_id);
            $this->assertSame($this->convenio->id, $recepcion->convenio_id);
            $this->assertSame($this->tipo, $recepcion->tipo_carga_id);
        }
        $renglones = fn (Recepcion $x) => $x->renglones()->get()
            ->map(fn (RecepcionCalibre $g) => [$g->calibre_id, $g->cantidad, $g->kilos, $g->rezaga_kg])->all();
        $this->assertSame([[$this->c10->id, '100.00', null, null], [$this->c12->id, '50.00', null, null]], $renglones($nuevas[0]));
        $this->assertSame([[$this->c10->id, '30.00', null, null], [$this->c12->id, '20.00', null, null]], $renglones($nuevas[1]));

        $guardadas = EquivalenciaImportacion::where('enterprise_id', $this->sbp->id)->orderBy('tipo')->orderBy('clave')->get()
            ->map(fn ($e) => [$e->tipo, $e->ambito_id, $e->clave, $e->destino_id, $e->updated_by])->all();
        $this->assertSame([
            ['calibre', $this->kent->id, "10's", $this->c10->id, $this->admin->id],
            ['calibre', $this->kent->id, "12's", $this->c12->id, $this->admin->id],
            ['calibre', $this->kent->id, '12/4s', $this->c12->id, $this->admin->id],
            ['productor', null, 'tavari peru sac', $this->tavari->id, $this->admin->id],
            ['variedad', null, 'mangoes|kent export', $this->kent->id, $this->admin->id],
        ], $guardadas);
    }

    public function test_la_segunda_carga_del_mismo_formato_entra_sola(): void
    {
        $this->importar($this->filas(), $this->elecciones())->assertCreated();
        $filas = [
            $this->renglon('TAV-009-FL', '10’s', 25, '11/10/2026'),
            $this->renglon('TAV-009-FL', '12/4s', 5, '11/10/2026'),
        ];

        $this->previa($filas)->assertOk()
            ->assertJsonPath('data.grupos.0.estado', 'del_convenio')
            ->assertJsonPath('data.grupos.0.marcado', true)
            ->assertJsonPath('data.calibres.0.origen', 'equivalencia')
            ->assertJsonPath('data.calibres.0.calibre_id', $this->c10->id)
            ->assertJsonPath('data.calibres.1.origen', 'equivalencia')
            ->assertJsonPath('data.calibres.1.calibre_id', $this->c12->id)
            ->assertJsonPath('data.pendientes', [])
            ->assertJsonPath('data.puede_importar', true);

        $this->importar($filas)->assertCreated()
            ->assertJsonPath('message', 'Se importó 1 recepción.')
            ->assertJsonPath('data.importadas', 1)
            ->assertJsonPath('data.folios', ['primero' => 'RC-0003', 'ultimo' => 'RC-0003']);
        $this->assertSame(3, Recepcion::count());
        $this->assertSame(5, EquivalenciaImportacion::count());
    }

    public function test_el_mismo_archivo_dos_veces_queda_todo_ya_registrado(): void
    {
        $this->importar($this->filas(), $this->elecciones())->assertCreated();
        $antes = $this->huella();

        $previa = $this->previa($this->filas())->assertOk()
            ->assertJsonPath('data.puede_importar', false)
            ->assertJsonPath('data.pendientes', ['No hay recepciones nuevas en el archivo.']);
        $this->assertSame(['ya_registrada', 'ya_registrada'], array_column($previa->json('data.recepciones'), 'estado'));

        $this->importar($this->filas())->assertStatus(422)
            ->assertJsonPath('message', 'No se importó nada: No hay recepciones nuevas en el archivo.')
            ->assertJsonPath('errors.recepciones', [])
            ->assertJsonPath('errors.filas', []);
        $this->assertSame($antes, $this->huella());
    }

    public function test_con_errores_o_pendientes_responde_422_y_no_escribe(): void
    {
        Event::fake([AbastecimientoUpdated::class]);
        $antes = $this->huella();

        // Una recepción buena, una fuera de la vigencia y otra con una fila ilegible.
        $filas = [
            $this->renglon('TAV-001-FL'),
            $this->renglon('TAV-OCT', '10´s', 10, '10/30/2026'),
            $this->renglon('TAV-MAL', '10´s', 'diez'),
        ];
        $r = $this->importar($filas, $this->elecciones(['calibres' => ["10's" => $this->c10->id]]));

        $r->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'No se importó nada: 2 recepciones tienen errores.')
            ->assertJsonPath('errors.pendientes', ['Corrige los errores del archivo.'])
            ->assertJsonPath('errors.filas.0.fila', 4);
        $this->assertSame(['recepciones', 'filas', 'pendientes'], array_keys($r->json('errors')));
        $this->assertSame(['doc:tav-oct', 'doc:tav-mal'], array_column($r->json('errors.recepciones'), 'clave'));
        $this->assertSame(['clave', 'errores'], array_keys($r->json('errors.recepciones.0')));
        $this->assertNotEmpty($r->json('errors.recepciones.0.errores'));

        // Una sola con error: en singular.
        $this->importar(
            [$this->renglon('TAV-001-FL'), $this->renglon('TAV-OCT', '10´s', 10, '10/30/2026')],
            $this->elecciones(['calibres' => ["10's" => $this->c10->id]]),
        )->assertStatus(422)->assertJsonPath('message', 'No se importó nada: 1 recepción tiene errores.');

        // Falta emparejar un calibre: el mensaje es el primer pendiente.
        $this->importar($this->filas(), $this->elecciones(['calibres' => ["10's" => $this->c10->id, "12's" => $this->c12->id]]))
            ->assertStatus(422)
            ->assertJsonPath('message', 'No se importó nada: Empareja 1 calibre del Excel.')
            ->assertJsonPath('errors.recepciones', []);

        // Solo una fila ilegible que no entra a ninguna recepción.
        $this->importar(
            [$this->renglon('TAV-001-FL'), $this->renglon('', '10´s', 10, '13/45/2026')],
            $this->elecciones(['calibres' => ["10's" => $this->c10->id]]),
        )->assertStatus(422)
            ->assertJsonPath('message', 'No se importó nada: Corrige los errores del archivo.')
            ->assertJsonPath('errors.filas.0.fila', 3);

        $this->assertSame($antes, $this->huella());
        Event::assertNotDispatched(AbastecimientoUpdated::class);
    }

    public function test_con_varios_tipos_de_carga_hay_que_elegir_y_se_usa_el_elegido(): void
    {
        $otroTipo = TipoCarga::create(['enterprise_id' => $this->sbp->id, 'nombre' => 'Bin de prueba', 'is_active' => true]);
        foreach ([$this->c10, $this->c12] as $calibre) {
            ConvenioPrecio::create([
                'convenio_id' => $this->convenio->id, 'tipo_carga_id' => $otroTipo->id, 'calibre_id' => $calibre->id,
                'precio' => 50, 'vigencia_inicio' => '2026-11-01', 'es_principal' => false,
            ]);
        }

        $this->importar($this->filas(), $this->elecciones())->assertStatus(422)
            ->assertJsonPath('message', 'No se importó nada: Elige el tipo de carga.');
        $this->assertSame(0, Recepcion::count());

        $this->importar($this->filas(), $this->elecciones(['tipo_carga_id' => $otroTipo->id]))->assertCreated();
        $this->assertSame([$otroTipo->id], Recepcion::pluck('tipo_carga_id')->unique()->values()->all());
    }

    public function test_un_convenio_sin_calibres_guarda_solo_la_cabecera(): void
    {
        $clasico = $this->crearConvenio($this->sbp, $this->datosConvenio(['metas' => []]));

        $this->previa($this->filas(), ['grupos' => [self::GRUPO]], $clasico)->assertOk()
            ->assertJsonPath('data.calibres', [])
            ->assertJsonPath('data.opciones_calibre', [])
            ->assertJsonPath('data.recepciones.0.renglones', []);
        $this->importar($this->filas(), ['grupos' => [self::GRUPO], 'calibres' => []], $clasico)->assertCreated()
            ->assertJsonPath('data.importadas', 2);

        $recepciones = Recepcion::where('convenio_id', $clasico->id)->orderBy('id')->get();
        $this->assertSame(['150.00', '50.00'], $recepciones->pluck('cantidad')->all());
        $this->assertSame([null], $recepciones->pluck('kilos')->unique()->values()->all());
        $this->assertSame(0, RecepcionCalibre::count());
        $this->assertSame(['productor', 'variedad'], EquivalenciaImportacion::orderBy('tipo')->pluck('tipo')->all());
    }

    public function test_convenio_por_kilo_es_422(): void
    {
        $porKilo = $this->crearConvenio($this->sbp, $this->datosConvenio(['unidad' => 'kg', 'metas' => []]));

        foreach ([$this->previa($this->filas(), null, $porKilo), $this->importar($this->filas(), null, $porKilo)] as $r) {
            $r->assertStatus(422)->assertJsonPath('errors.convenio.0', PreviaImportacionConvenio::MENSAJE_KG);
        }
        $this->assertSame(0, Recepcion::count());
    }

    public function test_elecciones_mal_formadas_son_422(): void
    {
        $this->productor('Splendid Farms SPR de RL');
        $casos = [
            'elecciones' => ['no es json', '[]', '[1,2]', '"grupos"', 'null', '5', '{"grupos":'],
            'elecciones.grupos' => ['{"grupos":"x"}', '{"grupos":[1]}', '{"grupos":{"a":"b"}}', '{"grupos":[null]}', '{"grupos":false}'],
            'elecciones.calibres' => [
                '{"calibres":[1]}', '{"calibres":"x"}', '{"calibres":{"10\'s":"abc"}}', '{"calibres":{"10\'s":1.5}}',
                '{"calibres":{"10\'s":null}}', '{"calibres":{"10\'s":[1]}}', '{"calibres":{"10\'s":999999}}',
            ],
            'elecciones.corregir' => [
                '{"corregir":"x"}', '{"corregir":[1]}', '{"corregir":{"a":"b"}}', '{"corregir":{}}', '{"corregir":[null]}',
                '{"corregir":false}',
                // Presentes en el archivo y no corregibles: de otro por nombre y sin reconocer.
                '{"corregir":["splendid farms spr de rl|corn|yellow"]}', '{"corregir":["tavari peru sac|mangoes|kent export"]}',
            ],
            'elecciones.tipo_carga_id' => ['{"tipo_carga_id":"x"}', '{"tipo_carga_id":true}', '{"tipo_carga_id":[1]}', '{"tipo_carga_id":999999}'],
        ];

        foreach ($casos as $campo => $textos) {
            foreach ($textos as $texto) {
                foreach ([$this->previa($this->filas(), $texto), $this->importar($this->filas(), $texto)] as $r) {
                    $this->assertSame(422, $r->status(), "{$campo}: {$texto}");
                    $this->assertSame([$campo], array_keys($r->json('errors')), "{$campo}: {$texto}");
                }
            }
        }
        // Un arreglo del formulario en lugar de texto JSON.
        $this->withHeader('Accept', 'application/json')
            ->post($this->url(), ['archivo' => $this->excel($this->filas()), 'elecciones' => ['grupos' => ['a']]])
            ->assertStatus(422)->assertJsonValidationErrors('elecciones');
        $this->assertSame(0, Recepcion::count());
    }

    /** Lo que el controlador le pasa al importador, armado antes de que otro cambie los datos. */
    private function armada(): array
    {
        $convenio = Convenio::findOrFail($this->convenio->id);
        $previa = app(PreviaImportacionConvenio::class)->armar(
            $convenio,
            app(LectorExcelRecepcion::class)->leer($this->excel($this->filas())),
            $this->elecciones(),
        );
        $this->assertTrue($previa['puede_importar']);

        return [$convenio, $previa['_nuevas'], $previa['_equivalencias']];
    }

    private function rechazo(array $armada): string
    {
        [$convenio, $nuevas, $equivalencias] = $armada;
        try {
            app(ImportadorRecepcionesConvenio::class)->importar($this->sbp, $this->admin, $convenio, $nuevas, $equivalencias);
        } catch (ValidationException $e) {
            $this->assertSame(['archivo'], array_keys($e->errors()));

            return $e->errors()['archivo'][0];
        }
        $this->fail('Se esperaba una ValidationException en «archivo».');
    }

    public function test_ticket_registrado_mientras_se_importaba_es_422(): void
    {
        $armada = $this->armada();
        $this->crearRecepcionConRenglones($this->convenio, [['calibre_id' => $this->c10->id, 'cantidad' => 1]], [
            'fecha' => '2026-11-06', 'ticket_proveedor' => 'tav-002-fl',
        ]);
        $antes = $this->huella();

        $this->assertSame(
            'El documento «TAV-002-FL» se registró mientras se importaba; vuelve a subir el archivo.',
            $this->rechazo($armada),
        );
        $this->assertSame($antes, $this->huella());
    }

    public function test_un_ticket_borrado_o_de_otro_convenio_no_estorba(): void
    {
        $armada = $this->armada();
        $otro = $this->crearConvenio($this->sbp, $this->datosConvenio(['metas' => []]));
        $this->crearRecepcion($otro, ['ticket_proveedor' => 'TAV-001-FL']);
        $this->crearRecepcion($this->convenio, [
            'ticket_proveedor' => 'TAV-002-FL', 'tipo_carga_id' => $this->tipo,
        ])->delete();

        [$convenio, $nuevas, $equivalencias] = $armada;
        $r = app(ImportadorRecepcionesConvenio::class)->importar($this->sbp, $this->admin, $convenio, $nuevas, $equivalencias);

        $this->assertSame(['importadas' => 2, 'folios' => ['primero' => 'RC-0003', 'ultimo' => 'RC-0004']], $r);
    }

    public function test_convenio_suspendido_al_importar_es_422(): void
    {
        $cambios = [
            'suspendido' => fn () => Convenio::whereKey($this->convenio->id)->update(['status' => 'suspendido']),
            'liquidado' => fn () => $this->crearLiquidacion($this->convenio),
            'sin calibres' => fn () => Convenio::whereKey($this->convenio->id)->update(['usa_calibres' => false]),
            'por kilo' => fn () => Convenio::whereKey($this->convenio->id)->update(['unidad' => 'kg']),
            'borrado' => fn () => Convenio::whereKey($this->convenio->id)->delete(),
        ];

        foreach ($cambios as $caso => $cambiar) {
            // Cada caso parte del convenio intacto.
            DB::beginTransaction();
            try {
                $armada = $this->armada();
                $cambiar();
                $antes = $this->huella();

                $this->assertSame(
                    "El convenio {$this->convenio->folio} cambió mientras se importaba; vuelve a subir el archivo.",
                    $this->rechazo($armada),
                    $caso,
                );
                $this->assertSame($antes, $this->huella(), $caso);
            } finally {
                DB::rollBack();
            }
        }
    }

    private function productor(string $nombre): Productor
    {
        return Productor::create([
            'enterprise_id' => $this->sbp->id, 'nombre' => $nombre, 'tipo' => 'productor', 'is_active' => true,
        ]);
    }

    /** El error a corregir: el archivo de Tavari se importó al convenio de otro productor. */
    private function importadoAlConvenioEquivocado(): Convenio
    {
        $otro = $this->crearConvenioPorCalibre(
            $this->sbp,
            [['calibre' => $this->c10], ['calibre' => $this->c12]],
            $this->datosConvenio(['productor_id' => $this->productor('Splendid Farms SPR de RL')->id]),
        );
        $this->importar($this->filas(), $this->elecciones(), $otro)->assertCreated();

        return $otro;
    }

    /** @return array<string, int> clave => destino de las equivalencias de productor y variedad */
    private function emparejamientos(): array
    {
        return EquivalenciaImportacion::whereIn('tipo', ['productor', 'variedad'])->orderBy('clave')
            ->pluck('destino_id', 'clave')->all();
    }

    public function test_corregir_al_importar_cambia_el_emparejamiento_y_el_convenio_anterior_lo_ve_de_otro(): void
    {
        $otro = $this->importadoAlConvenioEquivocado();
        $this->assertSame($otro->productor_id, $this->emparejamientos()['tavari peru sac']);
        $filas = [$this->renglon('TAV-001-FL', '10´s', 100), $this->renglon('TAV-004-FL', '10´s', 4)];

        $this->previa($filas)->assertOk()
            ->assertJsonPath('data.grupos.0.estado', 'de_otro')
            ->assertJsonPath('data.grupos.0.motivo', 'Emparejado antes con otro productor (Splendid Farms SPR de RL).')
            ->assertJsonPath('data.grupos.0.corregible', true)
            ->assertJsonPath('data.grupos.0.corregir', false)
            ->assertJsonPath('data.grupos.0.marcado', false)
            ->assertJsonPath('data.puede_importar', false);
        $this->importar($filas, ['grupos' => [self::GRUPO]])->assertStatus(422)->assertJsonValidationErrors('elecciones.grupos');

        $corregir = ['grupos' => [], 'corregir' => [self::GRUPO]];
        $antes = $this->huella();
        $previa = $this->previa($filas, $corregir)->assertOk()
            ->assertJsonPath('data.grupos.0.corregir', true)
            ->assertJsonPath('data.grupos.0.marcado', true)
            ->assertJsonPath('data.puede_importar', true);
        $registrada = Recepcion::where('convenio_id', $otro->id)->where('ticket_proveedor', 'TAV-001-FL')->firstOrFail();
        $this->assertContains(
            "El documento TAV-001-FL ya está registrado en el convenio {$otro->folio}"
                ." (recepción {$registrada->folio}): si fue un error, revísala allá.",
            $previa->json('data.advertencias'),
        );
        // La vista previa no cambia nada.
        $this->assertSame($antes, $this->huella());
        $this->assertSame($otro->productor_id, $this->emparejamientos()['tavari peru sac']);

        $this->importar($filas, $corregir)->assertCreated()->assertJsonPath('data.importadas', 2);

        $this->assertSame(
            ['mangoes|kent export' => $this->kent->id, 'tavari peru sac' => $this->tavari->id],
            $this->emparejamientos(),
        );
        $this->assertSame(2, Recepcion::where('convenio_id', $this->convenio->id)->count());
        // No borra ni mueve nada del otro convenio.
        $this->assertSame(2, Recepcion::where('convenio_id', $otro->id)->count());
        $this->previa($filas)->assertOk()->assertJsonPath('data.grupos.0.estado', 'del_convenio');
        $this->previa($filas, null, $otro)->assertOk()
            ->assertJsonPath('data.grupos.0.estado', 'de_otro')
            ->assertJsonPath('data.grupos.0.motivo', 'Emparejado antes con otro productor (Grupo Tavari S.A.C).')
            ->assertJsonPath('data.grupos.0.corregible', true);
    }

    public function test_si_la_importacion_responde_422_el_emparejamiento_no_cambia(): void
    {
        $otro = $this->importadoAlConvenioEquivocado();
        $antes = [$this->huella(), $this->emparejamientos()];
        $corregir = $this->elecciones(['grupos' => [], 'corregir' => [self::GRUPO]]);

        // Una recepción fuera de la vigencia bloquea todo el archivo.
        $this->importar([...$this->filas(), $this->renglon('TAV-OCT', '10´s', 10, '10/30/2026')], $corregir)
            ->assertStatus(422)->assertJsonPath('message', 'No se importó nada: 1 recepción tiene errores.');
        $this->assertSame($antes, [$this->huella(), $this->emparejamientos()]);

        // Todo ya registrado en este convenio: no hay nada que importar y la equivalencia sigue igual.
        foreach (['TAV-001-FL' => '2026-11-05', 'TAV-002-FL' => '2026-11-06'] as $ticket => $fecha) {
            $this->crearRecepcionConRenglones($this->convenio, [['calibre_id' => $this->c10->id, 'cantidad' => 1]], [
                'fecha' => $fecha, 'ticket_proveedor' => $ticket,
            ]);
        }
        $antes = [$this->huella(), $this->emparejamientos()];
        $this->importar($this->filas(), $corregir)->assertStatus(422)
            ->assertJsonPath('message', 'No se importó nada: No hay recepciones nuevas en el archivo.');
        $this->assertSame($antes, [$this->huella(), $this->emparejamientos()]);
        $this->assertSame($otro->productor_id, $this->emparejamientos()['tavari peru sac']);
    }

    public function test_difunde_recepcion_imported(): void
    {
        Event::fake([AbastecimientoUpdated::class]);

        $this->importar($this->filas(), $this->elecciones())->assertCreated();

        Event::assertDispatchedTimes(AbastecimientoUpdated::class, 1);
        Event::assertDispatched(AbastecimientoUpdated::class, function ($e) {
            $this->assertSame('imported', $e->action);
            $this->assertEquals(
                ['cantidad' => 2, 'convenio_ids' => [$this->convenio->id], 'entidad' => 'recepcion'],
                $e->data,
            );

            return true;
        });
    }

    public function test_las_filas_fuera_de_fechas_de_otro_convenio_se_apartan_tambien_al_importar(): void
    {
        $this->convenio->update(['fecha_inicio' => '2026-11-03']);
        $anterior = $this->crearConvenio($this->sbp, $this->datosConvenio([
            'fecha_inicio' => '2026-10-20', 'fecha_fin' => '2026-11-02', 'metas' => [],
        ]));
        $filas = [
            $this->renglon('TAV-001-FL', '10´s', 100, '11/2/2026'),
            $this->renglon('TAV-002-FL', '10´s', 30, '11/5/2026'),
        ];

        $this->previa($filas, $this->elecciones())->assertOk()
            ->assertJsonPath('data.puede_importar', true)
            ->assertJsonPath('data.resumen.en_otro_convenio', 1)
            ->assertJsonPath('data.otros_convenios.0.convenio_id', $anterior->id)
            ->assertJsonPath('data.otros_convenios.0.folio', $anterior->folio)
            ->assertJsonPath('data.otros_convenios.0.cajas', 100)
            ->assertJsonPath('data.otros_convenios.0.importable', true);

        $this->importar($filas, $this->elecciones())->assertCreated()
            ->assertJsonPath('data.importadas', 1);
        $this->assertSame(['TAV-002-FL'], Recepcion::where('convenio_id', $this->convenio->id)->pluck('ticket_proveedor')->all());
        $this->assertSame(0, Recepcion::where('ticket_proveedor', 'TAV-001-FL')->count());
    }
}
