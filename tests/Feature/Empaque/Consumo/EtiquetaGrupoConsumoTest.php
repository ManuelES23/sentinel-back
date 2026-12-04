<?php

namespace Tests\Feature\Empaque\Consumo;

use App\Models\Brand;
use App\Models\EmbarqueEmpaque;
use App\Models\EmbarqueEmpaqueDetalle;
use App\Models\ProduccionEmpaque;
use App\Models\ProduccionEmpaqueConsumo;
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

    /** La receta como estaba antes de crear el grupo: la etiqueta era un ingrediente fijo y no había alterna. */
    private function recetaSinGrupoEtiqueta(): void
    {
        $this->itemEtiqueta->update(['group_key' => null, 'is_default' => false]);
        $this->itemEtiquetaAlterna->delete();
    }

    /** Se crea el grupo «Etiqueta» en la receta, con los pallets ya hechos. */
    private function crearGrupoEtiqueta(): void
    {
        $this->itemEtiqueta->update(['group_key' => 'Etiqueta', 'is_default' => true]);
        $this->itemEtiquetaAlterna = $this->renglonReceta($this->etiquetaAlterna, 242, RecipeItem::CONSUMO_POR_CAJA, ['group_key' => 'Etiqueta', 'is_default' => false]);
    }

    /** Lo que manda el formulario al editar: la elección de CADA grupo de la receta. */
    private function formulario(RecipeItem $etiqueta): array
    {
        return [
            ['grupo' => 'Etiqueta', 'recipe_item_id' => $etiqueta->id],
            ['grupo' => 'Caja', 'recipe_item_id' => $this->itemCaja->id],
        ];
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
    public function test_un_pallet_hecho_antes_del_grupo_guarda_la_etiqueta_elegida(): void
    {
        $this->recetaSinGrupoEtiqueta();
        $id = $this->crear()->assertCreated()->json('data.id');
        $this->crearGrupoEtiqueta();

        $this->putJson(self::URL."/{$id}", ['alternativas' => $this->formulario($this->itemEtiquetaAlterna)])
            ->assertOk()
            ->assertJsonPath('data.etiqueta_grupo', 'Splendid Farms');

        $this->assertEqualsWithDelta(0, $this->neto($this->etiqueta), 0.0001);
        $this->assertEqualsWithDelta(-242, $this->neto($this->etiquetaAlterna), 0.0001);
        $this->assertEqualsWithDelta(-240, $this->neto($this->cajaB15), 0.0001);
        $listado = collect($this->getJson(self::URL)->assertOk()->json('data'))->firstWhere('id', $id);
        $this->assertSame('Splendid Farms', $listado['etiqueta_grupo']);
    }

    public function test_editar_otro_dato_de_un_pallet_previo_al_grupo_no_mueve_el_inventario(): void
    {
        $this->recetaSinGrupoEtiqueta();
        $id = $this->crear()->assertCreated()->json('data.id');
        $this->crearGrupoEtiqueta();
        $renglones = ProduccionEmpaqueConsumo::where('produccion_id', $id)->orderBy('id')->get(['id', 'product_id', 'cantidad', 'cantidad_devuelta'])->toArray();

        // El formulario manda la predeterminada del grupo nuevo aunque nadie la tocó.
        $this->putJson(self::URL."/{$id}", ['peso_neto_kg' => 980, 'alternativas' => $this->formulario($this->itemEtiqueta)])
            ->assertOk()
            ->assertJsonPath('data.etiqueta_grupo', 'Etiqueta térmica 4x2');

        $this->assertSame($renglones, ProduccionEmpaqueConsumo::where('produccion_id', $id)->orderBy('id')->get(['id', 'product_id', 'cantidad', 'cantidad_devuelta'])->toArray());
        $this->assertEqualsWithDelta(-242, $this->neto($this->etiqueta), 0.0001);
    }

    public function test_una_entrada_hecha_antes_del_grupo_guarda_la_etiqueta_elegida(): void
    {
        $this->recetaSinGrupoEtiqueta();
        $cola = ProduccionEmpaque::findOrFail($this->crear(['total_cajas' => 60, 'is_cola' => true])->assertCreated()->json('data.id'));
        $this->postJson(self::URL."/{$cola->id}/completar-cola", [
            'proceso_id' => $this->procesoId,
            'fecha_produccion' => '2026-02-04',
            'total_cajas' => 180,
            'peso_neto_kg' => 720,
        ])->assertOk();
        $this->crearGrupoEtiqueta();
        $entrada = $cola->detalles()->where('total_cajas', 180)->firstOrFail();

        $this->patchJson(self::URL."/{$cola->id}/detalle/{$entrada->id}", ['alternativas' => $this->formulario($this->itemEtiquetaAlterna)])
            ->assertOk();

        $this->assertEqualsWithDelta(-60.5, $this->neto($this->etiqueta), 0.0001);
        $this->assertEqualsWithDelta(-181.5, $this->neto($this->etiquetaAlterna), 0.0001);
        $listado = collect($this->getJson(self::URL)->assertOk()->json('data'))->firstWhere('id', $cola->id);
        $this->assertSame('Splendid Farms', collect($listado['detalles'])->firstWhere('id', $entrada->id)['etiqueta_grupo']);
    }
    // ---- pallets sin registro de consumos (anteriores al descuento de insumos) ----

    public function test_un_pallet_sin_registro_descuenta_solo_la_etiqueta_elegida(): void
    {
        $pallet = $this->crearPallet(['total_cajas' => 240]);
        $this->assertTrue($pallet->congelado());

        $this->putJson(self::URL."/{$pallet->id}", ['alternativas' => $this->formulario($this->itemEtiquetaAlterna)])
            ->assertOk()
            ->assertJsonPath('data.etiqueta_grupo', 'Splendid Farms');

        $this->assertEqualsWithDelta(-242, $this->neto($this->etiquetaAlterna), 0.0001);
        foreach ([$this->etiqueta, $this->cajaB15, $this->tarima, $this->esquineros, $this->fleje, $this->grapa] as $insumo) {
            $this->assertEqualsWithDelta(0, $this->neto($insumo), 0.0001, $insumo->name);
        }
        // Lo demás del pallet sigue sin registro.
        $this->assertTrue($pallet->fresh()->congelado());
        $listado = collect($this->getJson(self::URL)->assertOk()->json('data'))->firstWhere('id', $pallet->id);
        $this->assertSame('Splendid Farms', $listado['etiqueta_grupo']);
    }

    public function test_un_pallet_sin_registro_editado_sin_tocar_la_etiqueta_no_descuenta(): void
    {
        $pallet = $this->crearPallet(['total_cajas' => 240]);

        $this->putJson(self::URL."/{$pallet->id}", ['peso_neto_kg' => 950, 'total_cajas' => 200, 'alternativas' => $this->formulario($this->itemEtiqueta)])
            ->assertOk()
            ->assertJsonPath('data.etiqueta_grupo', 'Etiqueta térmica 4x2');

        $this->assertSame(0, ProduccionEmpaqueConsumo::where('produccion_id', $pallet->id)->count());
    }

    public function test_la_etiqueta_de_un_pallet_sin_registro_sigue_sus_cajas_y_se_devuelve(): void
    {
        $pallet = $this->crearPallet(['total_cajas' => 240]);
        $this->putJson(self::URL."/{$pallet->id}", ['alternativas' => $this->formulario($this->itemEtiquetaAlterna)])->assertOk();

        // Cambian las cajas: la etiqueta registrada se ajusta (con su excedente) y lo demás sigue sin descontar.
        $this->putJson(self::URL."/{$pallet->id}", ['total_cajas' => 120, 'alternativas' => $this->formulario($this->itemEtiquetaAlterna)])->assertOk();
        $this->assertEqualsWithDelta(-121, $this->neto($this->etiquetaAlterna), 0.0001);
        $this->assertEqualsWithDelta(0, $this->neto($this->cajaB15), 0.0001);

        // Volver a la predeterminada: se devuelve la elegida y se descuenta la predeterminada.
        $this->putJson(self::URL."/{$pallet->id}", ['alternativas' => $this->formulario($this->itemEtiqueta)])
            ->assertOk()
            ->assertJsonPath('data.etiqueta_grupo', 'Etiqueta térmica 4x2');
        $this->assertEqualsWithDelta(0, $this->neto($this->etiquetaAlterna), 0.0001);
        $this->assertEqualsWithDelta(-121, $this->neto($this->etiqueta), 0.0001);

        // Borrar el pallet devuelve la etiqueta.
        $this->deleteJson(self::URL."/{$pallet->id}")->assertOk();
        $this->assertEqualsWithDelta(0, $this->neto($this->etiqueta), 0.0001);
        $this->assertEqualsWithDelta(0, $this->neto($this->cajaB15), 0.0001);
    }

    public function test_una_entrada_de_un_pallet_sin_registro_descuenta_solo_su_etiqueta(): void
    {
        $pallet = $this->crearPallet(['total_cajas' => 240, 'is_mixto' => true]);
        $primera = $this->crearEntrada($pallet, 1, 120);
        $segunda = $this->crearEntrada($pallet, 2, 120);

        $this->patchJson(self::URL."/{$pallet->id}/detalle/{$segunda->id}", ['alternativas' => $this->formulario($this->itemEtiquetaAlterna)])
            ->assertOk();

        $this->assertEqualsWithDelta(-121, $this->neto($this->etiquetaAlterna), 0.0001);
        foreach ([$this->etiqueta, $this->cajaB15, $this->tarima] as $insumo) {
            $this->assertEqualsWithDelta(0, $this->neto($insumo), 0.0001, $insumo->name);
        }
        $detalles = collect(collect($this->getJson(self::URL)->assertOk()->json('data'))->firstWhere('id', $pallet->id)['detalles']);
        $this->assertSame('Splendid Farms', $detalles->firstWhere('id', $segunda->id)['etiqueta_grupo']);
        $this->assertSame('Etiqueta térmica 4x2', $detalles->firstWhere('id', $primera->id)['etiqueta_grupo']);
    }
}
