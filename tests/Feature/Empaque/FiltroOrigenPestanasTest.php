<?php

namespace Tests\Feature\Empaque;

use App\Models\EmbarqueEmpaque;
use App\Models\EmbarqueEmpaqueDetalle;
use App\Models\RecepcionEmpaque;
use App\Models\RezagaEmpaque;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesReporteEmpaqueFixtures;
use Tests\Concerns\PideDashboardEmpaque;
use Tests\TestCase;

/**
 * Los filtros de productor, zona y lote con recepciones y procesos de distinto número, como en
 * producción: hay recepciones que aún no pasan a proceso y otras con varios.
 */
class FiltroOrigenPestanasTest extends TestCase
{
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

    public function test_cada_filtro_trae_lo_suyo_en_todas_las_pestanas(): void
    {
        $lote = $this->otroLote();
        $deMaria = ['productor_id' => $this->productorSecundario->id, 'lote_id' => $lote->id];
        // Sin proceso todavía: desde aquí el número del proceso ya no es el de su recepción.
        $espera = $this->dia(recepcion: $deMaria);
        $espera['produccion']->forceDelete();
        $espera['proceso']->forceDelete();
        RecepcionEmpaque::create(['folio_recepcion' => 'REC-ESPERA'] + $espera['recepcion']->only([
            'temporada_id', 'entity_id', 'fecha_recepcion', 'productor_id', 'lote_id', 'variedad_id',
            'tipo_carga_id', 'cantidad_recibida', 'peso_recibido_kg', 'status',
        ]));
        $this->movimiento(50, 30, 200);
        $this->movimiento(70, 40, 90, $deMaria);

        foreach ([
            'productor_id' => [$this->productorPrincipal->id, $this->productorSecundario->id],
            'zona_cultivo_id' => [$this->lote->zona_cultivo_id, $lote->zona_cultivo_id],
            'lote_id' => [$this->lote->id, $lote->id],
        ] as $filtro => [$uno, $dos]) {
            $this->assertSame([50, 30, 200.0], $this->cifras([$filtro => $uno]), "$filtro, el primero");
            $this->assertSame([70, 40, 90.0], $this->cifras([$filtro => $dos]), "$filtro, el segundo");
        }
        $this->assertSame([120, 70, 290.0], $this->cifras([]));
    }

    /** Una recepción procesada, con su pallet, su embarque y su rezaga. */
    private function movimiento(int $cajas, int $embarcadas, float $rezaga, array $recepcion = []): void
    {
        $dia = $this->dia(recepcion: $recepcion, pallet: ['total_cajas' => $cajas]);
        $this->assertNotSame($dia['recepcion']->id, $dia['proceso']->id);
        $planta = ['temporada_id' => $this->temporada->id, 'entity_id' => $this->entity->id];
        $embarque = EmbarqueEmpaque::create($planta + [
            'folio_embarque' => "EMB-{$cajas}", 'tipo_venta' => 'exportacion',
            'fecha_embarque' => self::HOY, 'status' => 'en_transito',
        ]);
        EmbarqueEmpaqueDetalle::create([
            'embarque_id' => $embarque->id, 'produccion_id' => $dia['produccion']->id,
            'cajas' => $embarcadas, 'peso_kg' => $embarcadas * 10,
        ]);
        RezagaEmpaque::create($planta + [
            'proceso_id' => $dia['proceso']->id, 'folio_rezaga' => "REZ-{$cajas}", 'tipo_rezaga' => 'produccion',
            'subtipo_rezaga' => 'producto', 'fecha' => self::HOY, 'cantidad_kg' => $rezaga, 'status' => 'pendiente',
        ]);
    }

    /** @return array{0: int, 1: int, 2: float} cajas producidas, embarcadas y kilos de rezaga */
    private function cifras(array $filtro): array
    {
        return [
            $this->pedir('produccion', $filtro)['cifras']['cajas'],
            $this->pedir('embarques', $filtro)['cifras']['cajas'],
            (float) $this->pedir('rezaga', $filtro)['generada']['kg'],
        ];
    }
}
