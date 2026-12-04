<?php

namespace Tests\Feature\Empaque\Consumo;

use App\Models\Brand;
use App\Models\EmbarqueEmpaque;
use App\Models\EmbarqueEmpaqueDetalle;
use App\Models\ProduccionEmpaque;
use App\Models\Product;
use App\Models\RecipeItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesProduccionEmpaqueFixtures;
use Tests\TestCase;

/**
 * Grupo intercambiable «Etiqueta» en la receta de empaque: la etiqueta elegida en el pallet
 * (o la predeterminada) es la que sale del inventario, y `etiqueta_grupo` muestra su MARCA
 * (o su nombre, si el producto no tiene marca).
 */
class EtiquetaGrupoConsumoTest extends TestCase
{
    use RefreshDatabase, CreatesProduccionEmpaqueFixtures;

    private const URL = '/api/splendidfarms/operacion-agricola/empaque/produccion';
    private const INICIAL = 1000.0;

    private int $procesoId;
    private int $consecutivo = 0;
    private Product $etiquetaAlterna;
    private RecipeItem $itemEtiquetaAlterna;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProduccionEmpaqueFixtures();
        Sanctum::actingAs($this->actingUser);
        $this->procesoId = $this->crearRecepcionConProduccion($this->productorPrincipal, 'ETQ')['proceso']->id;

        // La etiqueta fija de la receta pasa a ser la predeterminada del grupo «Etiqueta».
        $this->itemEtiqueta->update(['group_key' => 'Etiqueta', 'is_default' => true]);
        // La alterna tiene marca (se muestra la marca); la predeterminada no (se muestra su nombre).
        $this->etiquetaAlterna = $this->insumoEmpaque('INS-ETI2', 'Etiqueta Splendid Farms');
        $this->etiquetaAlterna->update(['brand_id' => Brand::create(['code' => 'MRC-SF', 'name' => 'Splendid Farms'])->id]);
        $this->itemEtiquetaAlterna = $this->renglonReceta($this->etiquetaAlterna, 242, RecipeItem::CONSUMO_POR_CAJA, ['group_key' => 'Etiqueta', 'is_default' => false]);

        foreach ([$this->tarima, $this->esquineros, $this->fleje, $this->grapa, $this->etiqueta, $this->etiquetaAlterna, $this->cajaB15, $this->cajaAlterna] as $insumo) {
            $this->darExistencia($insumo, self::INICIAL);
        }
    }

    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $this->app->forgetScopedInstances();

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    private function neto(Product $insumo): float
    {
        return round($this->existencia($insumo) - self::INICIAL, 4);
    }

    private function crear(array $datos = []): TestResponse
    {
        return $this->postJson(self::URL, array_merge([
            'temporada_id' => $this->temporada->id,
            'entity_id' => $this->entity->id,
            'proceso_id' => $this->procesoId,
            'recipe_id' => $this->receta->id,
            'numero_pallet' => sprintf('ETQ-%04d', ++$this->consecutivo),
            'fecha_produccion' => '2026-02-03',
            'total_cajas' => 240,
            'peso_neto_kg' => 1000,
            'clasificacion' => 'convencional',
            'is_cola' => false,
        ], $datos));
    }

    private function eligeEtiqueta(RecipeItem $item): array
    {
        return [['grupo' => 'Etiqueta', 'recipe_item_id' => $item->id]];
    }

    public function test_etiqueta_elegida_se_descuenta_y_se_muestra(): void
    {
        $response = $this->crear(['alternativas' => $this->eligeEtiqueta($this->itemEtiquetaAlterna)]);

        $response->assertCreated()->assertJsonPath('data.etiqueta_grupo', 'Splendid Farms');
        $this->assertEqualsWithDelta(-242, $this->neto($this->etiquetaAlterna), 0.0001);
        $this->assertEqualsWithDelta(0, $this->neto($this->etiqueta), 0.0001);
        // La caja sigue con su predeterminada: elegir la etiqueta no toca otros grupos.
        $this->assertEqualsWithDelta(-240, $this->neto($this->cajaB15), 0.0001);
        $this->assertContains(['grupo' => 'Etiqueta', 'product_id' => $this->etiquetaAlterna->id], $response->json('data.alternativas'));
    }

    public function test_sin_eleccion_descuenta_la_predeterminada(): void
    {
        $this->crear()->assertCreated()->assertJsonPath('data.etiqueta_grupo', 'Etiqueta térmica 4x2');

        $this->assertEqualsWithDelta(-242, $this->neto($this->etiqueta), 0.0001);
        $this->assertEqualsWithDelta(0, $this->neto($this->etiquetaAlterna), 0.0001);
    }

    public function test_cambiar_la_etiqueta_devuelve_la_anterior_y_descuenta_la_nueva(): void
    {
        $id = $this->crear()->assertCreated()->json('data.id');

        $this->putJson(self::URL."/{$id}", ['alternativas' => $this->eligeEtiqueta($this->itemEtiquetaAlterna)])
            ->assertOk()
            ->assertJsonPath('data.etiqueta_grupo', 'Splendid Farms');

        $this->assertEqualsWithDelta(0, $this->neto($this->etiqueta), 0.0001);
        $this->assertEqualsWithDelta(-242, $this->neto($this->etiquetaAlterna), 0.0001);
    }

    public function test_cada_entrada_de_la_cola_descuenta_su_etiqueta(): void
    {
        $cola = ProduccionEmpaque::findOrFail($this->crear(['total_cajas' => 60, 'is_cola' => true])->assertCreated()->json('data.id'));

        $this->postJson(self::URL."/{$cola->id}/completar-cola", [
            'proceso_id' => $this->procesoId,
            'fecha_produccion' => '2026-02-04',
            'total_cajas' => 180,
            'peso_neto_kg' => 720,
            'alternativas' => $this->eligeEtiqueta($this->itemEtiquetaAlterna),
        ])->assertOk();

        // 60 cajas con la predeterminada (+0.5 de excedente por caja de la receta) y 180 con la elegida.
        $this->assertEqualsWithDelta(-60.5, $this->neto($this->etiqueta), 0.0001);
        $this->assertEqualsWithDelta(-181.5, $this->neto($this->etiquetaAlterna), 0.0001);

        $listado = collect($this->getJson(self::URL)->assertOk()->json('data'))->firstWhere('id', $cola->id);
        $this->assertEqualsCanonicalizing(
            ['Etiqueta térmica 4x2', 'Splendid Farms'],
            collect($listado['detalles'])->pluck('etiqueta_grupo')->all(),
        );
    }
    public function test_los_pallets_de_un_embarque_traen_la_etiqueta_del_grupo(): void
    {
        $elegida = $this->crear(['alternativas' => $this->eligeEtiqueta($this->itemEtiquetaAlterna)])->assertCreated()->json('data.id');
        $predeterminada = $this->crear()->assertCreated()->json('data.id');

        $embarque = EmbarqueEmpaque::create([
            'temporada_id' => $this->temporada->id,
            'entity_id' => $this->entity->id,
            'folio_embarque' => 'EMB-ETQ-1',
            'tipo_venta' => 'exportacion',
            'fecha_embarque' => '2026-02-05',
            'status' => 'programado',
        ]);
        foreach ([$elegida, $predeterminada] as $produccionId) {
            EmbarqueEmpaqueDetalle::create(['embarque_id' => $embarque->id, 'produccion_id' => $produccionId, 'cajas' => 240, 'peso_kg' => 1000]);
        }

        $esperado = [$elegida => 'Splendid Farms', $predeterminada => 'Etiqueta térmica 4x2'];
        $porPallet = fn (array $e) => collect($e['detalles'])->mapWithKeys(fn ($d) => [$d['produccion']['id'] => $d['produccion']['etiqueta_grupo']])->all();

        $listado = collect($this->getJson('/api/splendidfarms/operacion-agricola/empaque/embarques')->assertOk()->json('data'))->firstWhere('id', $embarque->id);
        $this->assertEquals($esperado, $porPallet($listado));
        $this->assertEquals($esperado, $porPallet($this->getJson("/api/splendidfarms/operacion-agricola/empaque/embarques/{$embarque->id}")->assertOk()->json('data')));
    }
}
