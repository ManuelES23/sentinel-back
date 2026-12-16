<?php

namespace Tests\Feature\SplendidFarms\OperacionAgricola\EloteBins;

use App\Models\ProcesoEmpaque;
use App\Models\RezagaEmpaque;
use App\Models\SalidaRezagaEmpaque;
use App\Models\SalidaRezagaEmpaqueDetalle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesEloteBinsFixtures;
use Tests\TestCase;

/**
 * Venta de rezaga en bins: el kg de cada renglón sale de la propia rezaga,
 * una venta mezcla clases con un precio por clase, nada se escribe si algo no cuadra, borrar
 * devuelve exacto y una temporada sin el interruptor sigue igual que hoy.
 */
class VentaRezagaBinsTest extends TestCase
{
    use CreatesEloteBinsFixtures;
    use RefreshDatabase;

    private const URL = '/api/splendidfarms/operacion-agricola/empaque/salida-rezaga';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpEloteBinsFixtures();
        $this->concederPermisosSalidaRezaga();
        Sanctum::actingAs($this->actingUser);
    }

    private function cuerpoVenta(array $extra = []): array
    {
        return array_merge([
            'temporada_id' => $this->temporadaBins->id,
            'entity_id' => $this->entity->id,
            'tipo_salida' => 'venta',
            'fecha_venta' => '2026-02-10',
            'comprador' => 'Forrajera del Valle',
            'precio_bin' => 100,
            'autorizado_por' => 'Gerente',
            'solicitado_por' => 'Comprador',
            'chofer' => 'Juan Pérez',
            'placa' => 'ABC-123',
        ], $extra);
    }

    /** @return array{0: RezagaEmpaque, 1: RezagaEmpaque} hoja de 5 bins/750 kg y de 2 bins/300 kg */
    private function dosRezagasHoja(): array
    {
        $proceso = $this->crearProcesoBins(10);

        return [
            $this->crearRezagaBins($proceso, ['cantidad_bins' => 5, 'cantidad_kg' => 750]),
            $this->crearRezagaBins($proceso, ['cantidad_bins' => 2, 'cantidad_kg' => 300]),
        ];
    }

    private function ventaDeCincoBins(RezagaEmpaque $a, RezagaEmpaque $b): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(self::URL, $this->cuerpoVenta([
            'detalles' => [
                ['rezaga_id' => $a->id, 'bins' => 3],
                ['rezaga_id' => $b->id, 'bins' => 2],
            ],
        ]));
    }

    private function estadoRezaga(RezagaEmpaque $r): array
    {
        $r = $r->fresh();

        return [(int) $r->cantidad_bins, round((float) $r->cantidad_kg, 2), $r->status];
    }

    public function test_venta_en_bins(): void
    {
        [$a, $b] = $this->dosRezagasHoja();

        $resp = $this->ventaDeCincoBins($a, $b)->assertCreated();

        $data = $resp->json('data');
        $this->assertSame(5, (int) $data['total_bins']);
        $this->assertEquals(100, $data['precio_bin']);
        $this->assertEquals(500, $data['monto_total']);
        $this->assertEquals(750, $data['total_peso_kg']);
        $this->assertEquals(0, $data['precio_kg']);
        $this->assertCount(2, $data['detalles']);

        $porRezaga = collect($data['detalles'])->keyBy('rezaga_id');
        $this->assertSame(3, (int) $porRezaga[$a->id]['bins']);
        $this->assertEquals(100, $porRezaga[$a->id]['precio_bin']);
        $this->assertEquals(450, $porRezaga[$a->id]['peso_kg']);
        $this->assertEquals(300, $porRezaga[$a->id]['monto']);
        $this->assertSame(2, (int) $porRezaga[$b->id]['bins']);
        $this->assertEquals(300, $porRezaga[$b->id]['peso_kg']);
        $this->assertEquals(200, $porRezaga[$b->id]['monto']);

        $this->assertSame([2, 300.0, 'pendiente'], $this->estadoRezaga($a));
        $this->assertSame([0, 0.0, 'vendida'], $this->estadoRezaga($b));
    }

    public function test_peso_por_bin_sale_de_la_rezaga(): void
    {
        $rezaga = $this->crearRezagaBins($this->crearProcesoBins(10), ['cantidad_bins' => 4, 'cantidad_kg' => 600]);

        // El catálogo cambia después de capturar: no debe afectar la venta.
        $this->binHoja->update(['peso_estimado_kg' => 999]);

        $resp = $this->postJson(self::URL, $this->cuerpoVenta([
            'detalles' => [['rezaga_id' => $rezaga->id, 'bins' => 1]],
        ]))->assertCreated();

        $this->assertEquals(150, $resp->json('data.detalles.0.peso_kg'));
        $this->assertEquals(150, $resp->json('data.total_peso_kg'));
        $this->assertSame([3, 450.0, 'pendiente'], $this->estadoRezaga($rezaga));
    }

    public function test_kg_con_centavos_cuadran_al_vender_y_al_borrar(): void
    {
        // 100 kg / 3 bins no es exacto: vendido + restante debe sumar 100.00 y borrar devuelve 100.00.
        $rezaga = $this->crearRezagaBins($this->crearProcesoBins(10), ['cantidad_bins' => 3, 'cantidad_kg' => 100]);

        $resp = $this->postJson(self::URL, $this->cuerpoVenta([
            'detalles' => [['rezaga_id' => $rezaga->id, 'bins' => 1]],
        ]))->assertCreated();

        $this->assertEquals(33.33, $resp->json('data.detalles.0.peso_kg'));
        $this->assertSame([2, 66.67, 'pendiente'], $this->estadoRezaga($rezaga));

        $this->deleteJson(self::URL.'/'.$resp->json('data.id'))->assertOk();
        $this->assertSame([3, 100.0, 'pendiente'], $this->estadoRezaga($rezaga));
    }

    public function test_venta_excede_bins(): void
    {
        $rezaga = $this->crearRezagaBins($this->crearProcesoBins(10), ['cantidad_bins' => 5, 'cantidad_kg' => 750]);

        $this->postJson(self::URL, $this->cuerpoVenta([
            'detalles' => [['rezaga_id' => $rezaga->id, 'bins' => 6]],
        ]))->assertStatus(422)->assertJsonValidationErrors(['detalles']);

        $this->assertSame([5, 750.0, 'pendiente'], $this->estadoRezaga($rezaga));
        $this->assertSame(0, SalidaRezagaEmpaque::count());
        $this->assertSame(0, SalidaRezagaEmpaqueDetalle::count());
    }

    public function test_venta_excede_bins_en_el_segundo_renglon_no_escribe_nada(): void
    {
        [$a, $b] = $this->dosRezagasHoja();

        $this->postJson(self::URL, $this->cuerpoVenta([
            'detalles' => [
                ['rezaga_id' => $a->id, 'bins' => 3],
                ['rezaga_id' => $b->id, 'bins' => 3],
            ],
        ]))->assertStatus(422)->assertJsonValidationErrors(['detalles']);

        $this->assertSame([5, 750.0, 'pendiente'], $this->estadoRezaga($a));
        $this->assertSame([2, 300.0, 'pendiente'], $this->estadoRezaga($b));
        $this->assertSame(0, SalidaRezagaEmpaque::count());
        $this->assertSame(0, SalidaRezagaEmpaqueDetalle::count());
    }

    /** @return array{0: RezagaEmpaque, 1: RezagaEmpaque, 2: RezagaEmpaque} hoja 3/450, producto 2/600 y cuarto frío 2/500 */
    private function rezagasDeTresTipos(): array
    {
        $proceso = $this->crearProcesoBins(10);

        return [
            $this->crearRezagaBins($proceso, ['cantidad_bins' => 3, 'cantidad_kg' => 450]),
            $this->crearRezagaBins($proceso, [
                'subtipo_rezaga' => 'producto',
                'tipo_carga_id' => $this->binFresco->id,
                'cantidad_bins' => 2,
                'cantidad_kg' => 600,
            ]),
            $this->crearRezagaBins($proceso, [
                'tipo_rezaga' => 'cuarto_frio',
                'subtipo_rezaga' => 'producto',
                'tipo_carga_id' => $this->binCuartoFrio->id,
                'cantidad_bins' => 2,
                'cantidad_kg' => 500,
            ]),
        ];
    }

    /** Hoja 100 (2 bins), producto 150 (1 bin) y cuarto frío 80 (1 bin) = 430. */
    private function ventaMezclada(array $extra = []): \Illuminate\Testing\TestResponse
    {
        [$hoja, $producto, $frio] = $this->rezagasDeTresTipos();

        return $this->postJson(self::URL, $this->cuerpoVenta(array_merge([
            'precio_bin' => null,
            'precios_bin' => ['hoja' => 100, 'fresco' => 150, 'cuarto_frio' => 80],
            'detalles' => [
                ['rezaga_id' => $hoja->id, 'bins' => 2],
                ['rezaga_id' => $producto->id, 'bins' => 1],
                ['rezaga_id' => $frio->id, 'bins' => 1],
            ],
        ], $extra)));
    }

    private function columnaDetalles(\Illuminate\Testing\TestResponse $resp, string $campo): array
    {
        return collect($resp->json('data.detalles'))->pluck($campo)->map(fn ($v) => (float) $v)->all();
    }

    public function test_venta_mezclada_cobra_el_precio_de_cada_tipo(): void
    {
        $resp = $this->ventaMezclada()->assertCreated();

        $this->assertSame(4, (int) $resp->json('data.total_bins'));
        $this->assertEquals(430, $resp->json('data.monto_total'));
        $this->assertArrayNotHasKey('precio_bin', $resp->json('data'));
        $this->assertEquals([100, 150, 80], $this->columnaDetalles($resp, 'precio_bin'));
        $this->assertEquals([200, 150, 80], $this->columnaDetalles($resp, 'monto'));
    }

    public function test_venta_mezclada_sin_el_precio_de_un_tipo_no_escribe_nada(): void
    {
        $resp = $this->ventaMezclada(['precios_bin' => ['hoja' => 100, 'cuarto_frio' => 80]])->assertStatus(422);

        $this->assertSame(
            ['precios_bin.fresco' => ['Captura el precio por bin de Producto.']],
            $resp->json('errors'),
        );
        $this->assertSame(0, SalidaRezagaEmpaque::count());
        $this->assertSame(0, SalidaRezagaEmpaqueDetalle::count());
        $this->assertSame(0, RezagaEmpaque::where('status', '!=', 'pendiente')->count());
    }

    public function test_venta_mezclada_con_un_solo_precio_bin_lo_aplica_a_todos(): void
    {
        $resp = $this->ventaMezclada(['precio_bin' => 100, 'precios_bin' => null])->assertCreated();

        $this->assertEquals(400, $resp->json('data.monto_total'));
        $this->assertEquals(100, $resp->json('data.precio_bin'));
    }

    public function test_venta_mezclada_acepta_precio_cero_en_un_tipo(): void
    {
        $resp = $this->ventaMezclada(['precios_bin' => ['hoja' => 0, 'fresco' => 150, 'cuarto_frio' => 80]])
            ->assertCreated();

        $this->assertEquals(230, $resp->json('data.monto_total'));
        $this->assertArrayNotHasKey('precio_bin', $resp->json('data'));
    }

    public function test_precios_por_tipo_negativos_o_enormes_dan_422(): void
    {
        foreach ([-1, 99999999999] as $precio) {
            $this->ventaMezclada(['precios_bin' => ['hoja' => $precio, 'fresco' => 150, 'cuarto_frio' => 80]])
                ->assertStatus(422)->assertJsonValidationErrors(['precios_bin.hoja']);
        }

        $this->assertSame(0, SalidaRezagaEmpaque::count());
    }

    public function test_desecho_mezclado_no_cobra(): void
    {
        $resp = $this->ventaMezclada(['tipo_salida' => 'desecho', 'comprador' => null])->assertCreated();

        $this->assertEquals(0, $resp->json('data.monto_total'));
        $this->assertEquals(0, $resp->json('data.precio_bin'));
        $this->assertSame(4, (int) $resp->json('data.total_bins'));
    }

    public function test_update_precios_por_tipo_recalcula(): void
    {
        $id = $this->ventaMezclada()->assertCreated()->json('data.id');

        $resp = $this->putJson(self::URL.'/'.$id, [
            'precios_bin' => ['hoja' => 110, 'fresco' => 150, 'cuarto_frio' => 90],
        ])->assertOk();

        $this->assertEquals(460, $resp->json('data.monto_total'));
        $this->assertArrayNotHasKey('precio_bin', $resp->json('data'));
        $this->assertEquals([110, 150, 90], $this->columnaDetalles($resp, 'precio_bin'));

        // Igualar los tres deja un solo precio en el encabezado.
        $resp = $this->putJson(self::URL.'/'.$id, [
            'precios_bin' => ['hoja' => 100, 'fresco' => 100, 'cuarto_frio' => 100],
        ])->assertOk();

        $this->assertEquals(100, $resp->json('data.precio_bin'));
        $this->assertEquals(400, $resp->json('data.monto_total'));
    }

    public function test_update_solo_precio_bin_no_iguala_precios_distintos(): void
    {
        $id = $this->ventaMezclada()->assertCreated()->json('data.id');

        $this->putJson(self::URL.'/'.$id, ['precio_bin' => 100, 'chofer' => 'Otro'])
            ->assertStatus(422)->assertJsonValidationErrors(['precio_bin']);

        $this->assertEquals(430, SalidaRezagaEmpaque::find($id)->monto_total);
        $this->assertSame('Juan Pérez', SalidaRezagaEmpaque::find($id)->chofer);

        // Sin tocar precios sí se edita.
        $this->putJson(self::URL.'/'.$id, ['chofer' => 'Otro'])->assertOk()->assertJsonPath('data.chofer', 'Otro');
        $this->assertEquals(430, SalidaRezagaEmpaque::find($id)->monto_total);
    }

    public function test_update_de_regalia_a_venta_exige_el_precio_de_cada_tipo(): void
    {
        $id = $this->ventaMezclada(['tipo_salida' => 'regalia', 'comprador' => null])->assertCreated()->json('data.id');

        $this->putJson(self::URL.'/'.$id, ['tipo_salida' => 'venta', 'comprador' => 'Forrajera'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['precios_bin.hoja', 'precios_bin.fresco', 'precios_bin.cuarto_frio']);
        $this->assertSame('regalia', SalidaRezagaEmpaque::find($id)->tipo_salida);

        $resp = $this->putJson(self::URL.'/'.$id, [
            'tipo_salida' => 'venta',
            'comprador' => 'Forrajera',
            'precios_bin' => ['hoja' => 100, 'fresco' => 150, 'cuarto_frio' => 80],
        ])->assertOk();

        $this->assertEquals(430, $resp->json('data.monto_total'));
    }

    public function test_rezaga_sin_bin_ligado_no_se_vende(): void
    {
        // La clase ya no depende de que el bin tenga clase propia (ver
        // ClaseRezagaIndependienteTest: un bin de campo con la rezaga ya clasificada
        // sí se vende); una rezaga sin ningún bin ligado sigue sin poder venderse.
        $proceso = $this->crearProcesoBins(10);
        $sinTipo = $this->crearRezagaBins($proceso, ['tipo_carga_id' => null]);

        foreach ([$sinTipo] as $rezaga) {
            $this->postJson(self::URL, $this->cuerpoVenta([
                'detalles' => [['rezaga_id' => $rezaga->id, 'bins' => 1]],
            ]))->assertStatus(422)->assertJsonValidationErrors(['detalles']);

            $this->assertSame([3, 450.0, 'pendiente'], $this->estadoRezaga($rezaga));
        }

        $this->assertSame(0, SalidaRezagaEmpaque::count());
    }

    public function test_no_se_vende_rezaga_repetida_ni_en_kg_ni_de_otra_temporada(): void
    {
        $proceso = $this->crearProcesoBins(10);
        $rezaga = $this->crearRezagaBins($proceso);
        $enKg = $this->crearRezagaBins($proceso, ['cantidad_bins' => null, 'cantidad_kg' => 80]);

        $this->postJson(self::URL, $this->cuerpoVenta([
            'detalles' => [
                ['rezaga_id' => $rezaga->id, 'bins' => 1],
                ['rezaga_id' => $rezaga->id, 'bins' => 1],
            ],
        ]))->assertStatus(422)->assertJsonValidationErrors(['detalles']);

        $this->postJson(self::URL, $this->cuerpoVenta([
            'detalles' => [['rezaga_id' => $enKg->id, 'bins' => 1]],
        ]))->assertStatus(422)->assertJsonValidationErrors(['detalles']);

        $this->assertSame([3, 450.0, 'pendiente'], $this->estadoRezaga($rezaga));
        $this->assertSame(0, SalidaRezagaEmpaque::count());
    }

    public function test_venta_en_bins_exige_detalles_con_bins(): void
    {
        $rezaga = $this->crearRezagaBins($this->crearProcesoBins(10));

        $this->postJson(self::URL, $this->cuerpoVenta())->assertStatus(422)->assertJsonValidationErrors(['detalles']);
        $this->postJson(self::URL, $this->cuerpoVenta([
            'detalles' => [['rezaga_id' => $rezaga->id, 'bins' => 0]],
        ]))->assertStatus(422)->assertJsonValidationErrors(['detalles.0.bins']);
        $this->postJson(self::URL, $this->cuerpoVenta([
            'precio_bin' => null,
            'detalles' => [['rezaga_id' => $rezaga->id, 'bins' => 1]],
        ]))->assertStatus(422)->assertJsonValidationErrors(['precio_bin']);
    }

    public function test_desecho_en_bins_marca_destruida_y_no_cobra(): void
    {
        $rezaga = $this->crearRezagaBins($this->crearProcesoBins(10), ['cantidad_bins' => 2, 'cantidad_kg' => 300]);

        $resp = $this->postJson(self::URL, $this->cuerpoVenta([
            'tipo_salida' => 'desecho',
            'comprador' => null,
            'precio_bin' => 100,
            'detalles' => [['rezaga_id' => $rezaga->id, 'bins' => 2]],
        ]))->assertCreated();

        $this->assertSame(2, (int) $resp->json('data.total_bins'));
        $this->assertEquals(0, $resp->json('data.monto_total'));
        $this->assertEquals(0, $resp->json('data.precio_bin'));
        $this->assertSame([0, 0.0, 'destruida'], $this->estadoRezaga($rezaga));
    }

    public function test_borrar_venta_en_bins_devuelve(): void
    {
        [$a, $b] = $this->dosRezagasHoja();
        $id = $this->ventaDeCincoBins($a, $b)->assertCreated()->json('data.id');

        $this->deleteJson(self::URL.'/'.$id)->assertOk();

        $this->assertSame([5, 750.0, 'pendiente'], $this->estadoRezaga($a));
        $this->assertSame([2, 300.0, 'pendiente'], $this->estadoRezaga($b));
        $this->assertSame(0, SalidaRezagaEmpaque::count());
    }

    public function test_update_precio_bin_recalcula(): void
    {
        [$a, $b] = $this->dosRezagasHoja();
        $id = $this->ventaDeCincoBins($a, $b)->assertCreated()->json('data.id');

        $resp = $this->putJson(self::URL.'/'.$id, ['precio_bin' => 120])->assertOk();

        $this->assertEquals(600, $resp->json('data.monto_total'));
        $this->assertEquals(120, $resp->json('data.precio_bin'));
        $this->assertEquals(0, $resp->json('data.precio_kg'));
        foreach ($resp->json('data.detalles') as $det) {
            $this->assertEquals($det['bins'] * 120, $det['monto']);
            $this->assertEquals(120, $det['precio_bin']);
        }

        // Los kg y los bins vendidos no se tocan.
        $this->assertEquals(750, $resp->json('data.total_peso_kg'));
        $this->assertSame(5, (int) $resp->json('data.total_bins'));
        $this->assertSame([2, 300.0, 'pendiente'], $this->estadoRezaga($a));
    }

    public function test_update_en_bins_ignora_precio_kg(): void
    {
        [$a, $b] = $this->dosRezagasHoja();
        $id = $this->ventaDeCincoBins($a, $b)->assertCreated()->json('data.id');

        $resp = $this->putJson(self::URL.'/'.$id, ['precio_kg' => 50, 'chofer' => 'Otro'])->assertOk();

        $this->assertEquals(0, $resp->json('data.precio_kg'));
        $this->assertEquals(500, $resp->json('data.monto_total'));
        $this->assertSame('Otro', $resp->json('data.chofer'));
    }

    public function test_venta_sin_interruptor_igual_que_hoy(): void
    {
        $base = $this->crearRecepcionConProduccion($this->productorPrincipal, 'MANGO-VTA');
        $mango = fn (string $folio, float $kg) => RezagaEmpaque::create([
            'temporada_id' => $this->temporada->id,
            'entity_id' => $this->entity->id,
            'proceso_id' => $base['proceso']->id,
            'folio_rezaga' => $folio,
            'tipo_rezaga' => 'produccion',
            'fecha' => '2026-02-02',
            'cantidad_kg' => $kg,
            'modo_registro' => 'general',
            'status' => 'pendiente',
        ]);
        $a = $mango('REZ-MANGO-1', 100);
        $b = $mango('REZ-MANGO-2', 50);

        $mangoBody = fn (array $extra) => array_merge([
            'temporada_id' => $this->temporada->id,
            'entity_id' => $this->entity->id,
            'tipo_salida' => 'venta',
            'fecha_venta' => '2026-02-10',
            'comprador' => 'Comprador',
            'precio_kg' => 10,
            'autorizado_por' => 'Gerente',
            'solicitado_por' => 'Comprador',
            'chofer' => 'Juan',
            'placa' => 'XYZ-1',
        ], $extra);

        // Con detalles en kg.
        $resp = $this->postJson(self::URL, $mangoBody([
            'total_peso_kg' => 40,
            'detalles' => [['rezaga_id' => $a->id, 'peso_kg' => 40]],
        ]))->assertCreated();

        $data = $resp->json('data');
        $this->assertEquals(40, $data['total_peso_kg']);
        $this->assertEquals(10, $data['precio_kg']);
        $this->assertEquals(400, $data['monto_total']);
        $this->assertArrayNotHasKey('total_bins', $data);
        $this->assertArrayNotHasKey('precio_bin', $data);
        $this->assertArrayNotHasKey('bins', $data['detalles'][0]);
        $this->assertArrayNotHasKey('precio_bin', $data['detalles'][0]);
        $this->assertEquals(60, (float) $a->fresh()->cantidad_kg);
        $this->assertNull(SalidaRezagaEmpaque::first()->total_bins);

        // Sin detalles: descuento automático PEPS (primero a, luego b).
        $resp = $this->postJson(self::URL, $mangoBody(['total_peso_kg' => 80]))->assertCreated();

        $data = $resp->json('data');
        $this->assertEquals(800, $data['monto_total']);
        $this->assertArrayNotHasKey('total_bins', $data);
        $this->assertCount(2, $data['detalles']);
        $this->assertEquals([60, 20], collect($data['detalles'])->pluck('peso_kg')->map(fn ($v) => (float) $v)->all());
        $this->assertSame('vendida', $a->fresh()->status);
        $this->assertEquals(0, (float) $a->fresh()->cantidad_kg);
        $this->assertEquals(30, (float) $b->fresh()->cantidad_kg);
        $this->assertSame('pendiente', $b->fresh()->status);

        // Update y borrado en kg como hoy.
        $this->putJson(self::URL.'/'.$data['id'], ['precio_bin' => 5])->assertOk()
            ->assertJsonMissingPath('data.total_bins');
        $this->deleteJson(self::URL.'/'.$data['id'])->assertOk();
        $this->assertEquals(60, (float) $a->fresh()->cantidad_kg);
        $this->assertSame('pendiente', $a->fresh()->status);
        $this->assertEquals(50, (float) $b->fresh()->cantidad_kg);
    }

    // --- Ola de correcciones: la clase de la rezaga viaja en el detalle de la venta en bins ---

    public function test_venta_en_bins_trae_subtipo_y_tipo_de_carga_de_la_rezaga_hoja(): void
    {
        [$a, $b] = $this->dosRezagasHoja();

        $resp = $this->ventaDeCincoBins($a, $b)->assertCreated();

        $resp->assertJsonPath('data.detalles.0.rezaga.subtipo_rezaga', 'hoja')
            ->assertJsonPath('data.detalles.0.rezaga.tipo_carga_id', $this->binHoja->id)
            ->assertJsonPath('data.detalles.0.rezaga.tipo_rezaga', 'produccion');

        // Mismo cuerpo en show e index.
        $id = $resp->json('data.id');
        $this->getJson(self::URL.'/'.$id)->assertOk()
            ->assertJsonPath('data.detalles.0.rezaga.subtipo_rezaga', 'hoja')
            ->assertJsonPath('data.detalles.1.rezaga.tipo_carga_id', $this->binHoja->id);

        $fila = collect($this->getJson(self::URL)->assertOk()->json('data'))->firstWhere('id', $id);
        $this->assertSame('hoja', $fila['detalles'][0]['rezaga']['subtipo_rezaga']);
        $this->assertSame($this->binHoja->id, $fila['detalles'][0]['rezaga']['tipo_carga_id']);
    }

    public function test_venta_en_bins_trae_subtipo_y_tipo_de_carga_de_la_rezaga_fresco(): void
    {
        $proceso = $this->crearProcesoBins(10);
        $fresco = $this->crearRezagaBins($proceso, [
            'subtipo_rezaga' => 'producto',
            'tipo_carga_id' => $this->binFresco->id,
            'cantidad_bins' => 4,
            'cantidad_kg' => 1200,
        ]);

        $resp = $this->postJson(self::URL, $this->cuerpoVenta([
            'detalles' => [['rezaga_id' => $fresco->id, 'bins' => 2]],
        ]))->assertCreated();

        $resp->assertJsonPath('data.detalles.0.rezaga.subtipo_rezaga', 'producto')
            ->assertJsonPath('data.detalles.0.rezaga.tipo_carga_id', $this->binFresco->id)
            ->assertJsonPath('data.detalles.0.rezaga.cantidad_bins', 2);
    }

    public function test_rezaga_clasificada_solo_por_su_bin_trae_la_clase_en_el_detalle(): void
    {
        // Sin subtipo, la clase sale del bin: la pantalla necesita verla igual que el back.
        $rezaga = $this->crearRezagaBins($this->crearProcesoBins(10), ['subtipo_rezaga' => null]);

        $resp = $this->postJson(self::URL, $this->cuerpoVenta([
            'precio_bin' => null,
            'precios_bin' => ['hoja' => 90],
            'detalles' => [['rezaga_id' => $rezaga->id, 'bins' => 1]],
        ]))->assertCreated();

        $resp->assertJsonPath('data.detalles.0.rezaga.tipo_carga.clase_rezaga', 'hoja');
        $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('data.0.detalles.0.rezaga.tipo_carga.clase_rezaga', 'hoja');
    }

    public function test_venta_en_kg_no_trae_subtipo_ni_tipo_de_carga_en_el_detalle(): void
    {
        $base = $this->crearRecepcionConProduccion($this->productorPrincipal, 'MANGO-SUBTIPO');
        $rezaga = RezagaEmpaque::create([
            'temporada_id' => $this->temporada->id,
            'entity_id' => $this->entity->id,
            'proceso_id' => $base['proceso']->id,
            'folio_rezaga' => 'REZ-MANGO-S1',
            'tipo_rezaga' => 'produccion',
            'subtipo_rezaga' => 'hoja',
            'fecha' => '2026-02-02',
            'cantidad_kg' => 100,
            'modo_registro' => 'general',
            'status' => 'pendiente',
        ]);

        $resp = $this->postJson(self::URL, [
            'temporada_id' => $this->temporada->id,
            'entity_id' => $this->entity->id,
            'tipo_salida' => 'venta',
            'fecha_venta' => '2026-02-10',
            'comprador' => 'Comprador',
            'precio_kg' => 10,
            'autorizado_por' => 'Gerente',
            'solicitado_por' => 'Comprador',
            'chofer' => 'Juan',
            'placa' => 'XYZ-1',
            'total_peso_kg' => 40,
            'detalles' => [['rezaga_id' => $rezaga->id, 'peso_kg' => 40]],
        ])->assertCreated();

        $resp->assertJsonMissingPath('data.detalles.0.rezaga.subtipo_rezaga')
            ->assertJsonMissingPath('data.detalles.0.rezaga.tipo_carga_id')
            ->assertJsonMissingPath('data.detalles.0.rezaga.cantidad_bins');

        // Las claves que hoy trae el detalle de una venta en kg no cambian.
        $this->assertEqualsCanonicalizing(
            ['id', 'folio_rezaga', 'tipo_rezaga', 'cantidad_kg', 'proceso_id', 'proceso'],
            array_keys($resp->json('data.detalles.0.rezaga')),
        );

        $id = $resp->json('data.id');
        $this->getJson(self::URL.'/'.$id)->assertOk()
            ->assertJsonMissingPath('data.detalles.0.rezaga.subtipo_rezaga')
            ->assertJsonMissingPath('data.detalles.0.rezaga.tipo_carga_id');

        $fila = collect($this->getJson(self::URL)->assertOk()->json('data'))->firstWhere('id', $id);
        $this->assertArrayNotHasKey('subtipo_rezaga', $fila['detalles'][0]['rezaga']);
        $this->assertArrayNotHasKey('tipo_carga_id', $fila['detalles'][0]['rezaga']);
    }
}
