<?php

namespace Tests\Feature\Empaque;

use App\Models\EmbarqueEmpaque;
use App\Models\EmbarqueEmpaqueDetalle;
use App\Models\Entity;
use App\Models\ProduccionEmpaque;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesDestinoEmbarque;
use Tests\Concerns\CreatesReporteEmpaqueFixtures;
use Tests\Concerns\PideDashboardEmpaque;
use Tests\TestCase;

/** GET dashboard/embarques: lo embarcado en cajas, a dónde fue y la lista. */
class PestanaEmbarquesTest extends TestCase
{
    use CreatesDestinoEmbarque;
    use CreatesReporteEmpaqueFixtures;
    use PideDashboardEmpaque;
    use RefreshDatabase;

    private const HOY = '2026-02-10';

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
        parent::tearDown();
    }

    private function embarques(array $filtros = []): array
    {
        return $this->pedir('embarques', $filtros);
    }

    /** Un embarque sin renglones; hoy, de exportación y cerrado en el empaque principal. */
    private function embarque(array $datos = []): EmbarqueEmpaque
    {
        return EmbarqueEmpaque::create($datos + [
            'temporada_id' => $this->temporada->id,
            'entity_id' => $this->entity->id,
            'folio_embarque' => 'EMB-'.++$this->folio,
            'tipo_venta' => 'exportacion',
            'fecha_embarque' => self::HOY,
            'status' => 'en_transito',
        ]);
    }

    private function cargar(EmbarqueEmpaque $e, ProduccionEmpaque $pallet, int $cajas, ?Entity $empaque = null): void
    {
        EmbarqueEmpaqueDetalle::create([
            'embarque_id' => $e->id,
            'produccion_id' => $pallet->id,
            'entity_id' => $empaque?->id,
            'cajas' => $cajas,
            'peso_kg' => $cajas * 10,
        ]);
    }

    private function otroEmpaque(): Entity
    {
        return Entity::create([
            'branch_id' => $this->entity->branch_id,
            'entity_type_id' => $this->entity->entity_type_id,
            'code' => 'EMP-002',
            'name' => 'Empaque B',
            'slug' => 'empaque-b',
            'is_active' => true,
        ]);
    }

    public function test_cajas_igual_a_embarcadas_de_ejecutivo(): void
    {
        $sabado = $this->dia('2026-02-07', pallet: ['calibre' => '8', 'presentacion' => 'RPC'])['produccion'];
        $hoy = $this->dia(pallet: ['calibre' => '10'])['produccion'];
        $this->cargar($this->embarque(['fecha_embarque' => '2026-02-07', 'genera_manifiesto' => false]), $sabado, 20);
        $this->cargar($this->embarque(), $sabado, 30);
        $this->cargar($this->embarque(['tipo_venta' => 'nacional', 'manifiesto' => 'MAN-9']), $hoy, 15);
        $this->embarque(); // cerrado sin renglones: cuenta como embarque

        foreach ([['periodo' => 'hoy'], ['periodo' => '7d'], ['periodo' => 'temporada']] as $filtros) {
            $d = $this->embarques($filtros);
            $e = $this->pedir('ejecutivo', $filtros);

            $this->assertSame($e['linea']['embarcadas'], $d['cifras']['cajas']);
            $this->assertSame($e['linea']['embarcadas_exportacion'], $d['cifras']['exportacion']);
            $this->assertSame($e['linea']['embarcadas_nacional'], $d['cifras']['nacional']);
            $this->assertSame($e['linea']['embarques'], $d['cifras']['embarques']);
            $this->assertSame($e['linea']['anterior']['embarcadas'] ?? null, $d['cifras']['anterior']['cajas'] ?? null);
            $this->assertSame($e['periodo'], $d['periodo']);
            $this->assertSame($d['cifras']['cajas'], array_sum(array_column($d['matriz'], 'embarcadas')));
            $this->assertSame(0, array_sum(array_column($d['matriz'], 'producidas')));
            $this->assertSame($d['cifras']['embarques'], array_sum(array_column($d['por_dia'], 'embarques')));
            $this->assertSame($d['cifras']['exportacion'], array_sum(array_column($d['por_dia'], 'exportacion')));
            $this->assertSame($d['cifras']['nacional'], array_sum(array_column($d['por_dia'], 'nacional')));
            $this->assertEquals($d['cifras']['kilos'], array_sum(array_column($d['por_dia'], 'kilos')));
            $this->assertNull($d['sin_origen']);
        }

        $d = $this->embarques();
        $this->assertSame(
            ['cajas' => 45, 'exportacion' => 30, 'nacional' => 15, 'embarques' => 3, 'pallets' => 2, 'manifiestos' => 1],
            array_intersect_key($d['cifras'], array_flip(['cajas', 'exportacion', 'nacional', 'embarques', 'pallets', 'manifiestos'])),
        );
        $this->assertEquals(450, $d['cifras']['kilos']);
        $this->assertSame(['cajas' => 20], $d['cifras']['anterior']);
        $this->assertEquals(
            [['fecha' => self::HOY, 'exportacion' => 30, 'nacional' => 15, 'embarques' => 3, 'pallets' => 2, 'kilos' => 450]],
            $d['por_dia'],
        );
    }

    public function test_dos_empaques_cajas_donde_se_cargo_y_embarque_donde_cerro(): void
    {
        $b = $this->otroEmpaque();
        $pallet = $this->dia()['produccion'];
        $e = $this->embarque(['entity_id' => $b->id, 'manifiesto' => 'MAN-9']);
        $this->cargar($e, $pallet, 30, $this->entity);
        $this->cargar($e, $this->dia(pallet: ['entity_id' => $b->id])['produccion'], 50, $b);

        $a = $this->embarques(['entity_id' => $this->entity->id]);
        $this->assertSame(30, $a['cifras']['cajas']);
        $this->assertSame(1, $a['cifras']['pallets']);
        $this->assertSame(0, $a['cifras']['embarques']);
        $this->assertSame(0, $a['cifras']['manifiestos']);
        $this->assertSame([$e->id], array_column($a['lista'], 'id'));
        $this->assertSame(30, $a['lista'][0]['cajas']);
        $this->assertSame(1, $a['lista'][0]['pallets']);

        $cierre = $this->embarques(['entity_id' => $b->id]);
        $this->assertSame(50, $cierre['cifras']['cajas']);
        $this->assertSame(1, $cierre['cifras']['embarques']);
        $this->assertSame(1, $cierre['cifras']['manifiestos']);
        $this->assertSame(50, $cierre['lista'][0]['cajas']);

        $todo = $this->embarques();
        $this->assertSame(80, $todo['cifras']['cajas']);
        $this->assertSame(1, $todo['cifras']['embarques']);
        $this->assertSame(80, $todo['lista'][0]['cajas']);
    }

    public function test_cancelado_no_cuenta(): void
    {
        $pallet = $this->dia()['produccion'];
        $this->cargar($this->embarque(['status' => 'cancelado', 'genera_manifiesto' => true]), $pallet, 10);
        $borrado = $this->embarque();
        $this->cargar($borrado, $pallet, 10);
        $borrado->delete();

        $d = $this->embarques();

        foreach (['cajas', 'exportacion', 'nacional', 'embarques', 'pallets', 'manifiestos'] as $cifra) {
            $this->assertSame(0, $d['cifras'][$cifra], $cifra);
        }
        foreach (['por_dia', 'matriz', 'consignatarios', 'destinos', 'lista'] as $lista) {
            $this->assertSame([], $d[$lista], $lista);
        }
    }

    public function test_consignatarios_destinos_y_lista_suman_las_cajas(): void
    {
        $pallet = $this->dia()['produccion'];
        $uno = $this->embarque([
            'fecha_embarque' => '2026-02-07', 'consigne_nombre' => 'Fresh Co', 'cliente' => 'Otro',
            'destino' => 'Texto viejo', 'destino_embarque_id' => $this->destinoEmbarqueId('McAllen'),
            'manifiesto' => 'MAN-1',
        ]);
        $dos = $this->embarque(['tipo_venta' => 'nacional', 'consigne_nombre' => '', 'cliente' => 'fresh co', 'destino' => 'Guadalajara']);
        $tres = $this->embarque();
        $this->cargar($uno, $pallet, 25);
        $this->cargar($dos, $pallet, 15);
        $this->cargar($tres, $pallet, 10);

        $d = $this->embarques(['periodo' => 'temporada']);

        $this->assertSame([
            ['nombre' => 'Fresh Co', 'cajas' => 40],
            ['nombre' => 'Sin consignatario', 'cajas' => 10],
        ], $d['consignatarios']);
        $this->assertSame([
            ['nombre' => 'McAllen', 'cajas' => 25],
            ['nombre' => 'Guadalajara', 'cajas' => 15],
            ['nombre' => 'Sin destino', 'cajas' => 10],
        ], $d['destinos']);
        $this->assertSame([$tres->id, $dos->id, $uno->id], array_column($d['lista'], 'id'));
        $this->assertEquals([
            'id' => $uno->id, 'fecha' => '2026-02-07', 'folio' => $uno->folio_embarque, 'manifiesto' => 'MAN-1',
            'consignatario' => 'Fresh Co', 'destino' => 'McAllen', 'tipo_venta' => 'exportacion',
            'pallets' => 1, 'cajas' => 25, 'kilos' => 250, 'status' => 'en_transito',
        ], $d['lista'][2]);
        $this->assertSame('fresh co', $d['lista'][1]['consignatario']);
        $this->assertSame($d['cifras']['cajas'], array_sum(array_column($d['lista'], 'cajas')));
        $this->assertEquals($d['cifras']['kilos'], array_sum(array_column($d['lista'], 'kilos')));
        // Un pallet repartido en tres embarques es un solo pallet.
        $this->assertSame(1, $d['cifras']['pallets']);
    }

    /** Los embarques viejos no traen destino, pero su manifiesto dice a dónde fue. */
    public function test_sin_destino_capturado_lo_dice_el_manifiesto(): void
    {
        $pallet = $this->dia()['produccion'];
        foreach ([
            ['SFA-1120 TX', null, 20], ['SFA-2501-NG', null, 12], ['DAN-2001 tx', 'Reynosa', 5],
            ['NAC-101', null, 3], [null, null, 1],
        ] as [$manifiesto, $destino, $cajas]) {
            $this->cargar($this->embarque([
                'manifiesto' => $manifiesto, 'destino' => $destino, 'consigne_ciudad' => 'NOGALES, AZ',
            ]), $pallet, $cajas);
        }

        $this->assertSame([
            ['nombre' => 'Texas (según manifiesto)', 'cajas' => 20],
            ['nombre' => 'Nogales (según manifiesto)', 'cajas' => 12],
            ['nombre' => 'Reynosa', 'cajas' => 5],
            ['nombre' => 'Sin destino', 'cajas' => 4],
        ], $this->embarques()['destinos']);
    }

    /** Como la pantalla de Embarques: números distintos, se genere o no el PDF. */
    public function test_manifiestos_son_numeros_distintos(): void
    {
        foreach (['SFA-1 TX', 'SFA-1 TX', ' SFA-2 TX ', '', null] as $manifiesto) {
            $this->embarque(['manifiesto' => $manifiesto, 'genera_manifiesto' => false]);
        }

        $cifras = $this->embarques()['cifras'];
        $this->assertSame(5, $cifras['embarques']);
        $this->assertSame(2, $cifras['manifiestos']);
    }

    public function test_filtro_por_productor_reparte_el_pallet(): void
    {
        $mixto = $this->crearRecepcionConProduccionMultiEntrada($this->productorPrincipal, 'M', $this->productorSecundario);
        $lote = $this->otroLote();
        $mixto['recepcionSecundaria']->update(['lote_id' => $lote->id]);
        $this->cargar($this->embarque(['manifiesto' => 'MAN-9', 'consigne_nombre' => 'Fresh Co']), $mixto['produccion'], 50);
        $soloPrincipal = $this->dia()['produccion'];
        $this->cargar($this->embarque(['genera_manifiesto' => true]), $soloPrincipal, 50);
        $sinProceso = $this->dia();
        $sinProceso['proceso']->delete();
        $this->cargar($this->embarque(), $sinProceso['produccion'], 7);

        $d = $this->embarques(['productor_id' => $this->productorSecundario->id]);

        $this->assertSame(
            ['cajas' => 20, 'exportacion' => 20, 'nacional' => 0, 'embarques' => 1, 'pallets' => 1, 'manifiestos' => 1],
            array_intersect_key($d['cifras'], array_flip(['cajas', 'exportacion', 'nacional', 'embarques', 'pallets', 'manifiestos'])),
        );
        $this->assertEquals(200, $d['cifras']['kilos']);
        $this->assertSame(['cajas' => 7], $d['sin_origen']);
        $this->assertSame([['nombre' => 'Fresh Co', 'cajas' => 20]], $d['consignatarios']);
        $this->assertSame(20, array_sum(array_column($d['matriz'], 'embarcadas')));
        $this->assertSame([20], array_column($d['lista'], 'cajas'));
        $this->assertSame(1, array_sum(array_column($d['por_dia'], 'embarques')));
        $this->assertSame(20, $this->embarques(['lote_id' => $lote->id])['cifras']['cajas']);
    }

    public function test_filtro_que_no_excluye_nada_no_reporta_sin_origen(): void
    {
        $this->cargar($this->embarque(), $this->dia()['produccion'], 50);

        $this->assertNull($this->embarques(['productor_id' => $this->productorPrincipal->id])['sin_origen']);
    }
}
