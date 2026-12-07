<?php

namespace Tests\Feature\Empaque\Consumo;

use App\Models\ProduccionEmpaque;
use App\Models\ProduccionEmpaqueConsumo;
use App\Models\Product;
use App\Models\RecipeItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesDestinoEmbarque;
use Tests\Concerns\CreatesProduccionEmpaqueFixtures;
use Tests\TestCase;

/**
 * Pallets sin alguna etiqueta: lo desmarcado al capturar (`etiquetas_omitidas`) no se descuenta,
 * y se respeta al editar, completar colas, mixtear, embarcar y en el reporte.
 *
 * La receta de prueba: etiqueta térmica 242 por 240 cajas (por caja) y 2 al cerrar el pallet.
 */
class EtiquetasOmitidasTest extends TestCase
{
    use RefreshDatabase, CreatesProduccionEmpaqueFixtures, CreatesDestinoEmbarque;

    private const URL = '/api/splendidfarms/operacion-agricola/empaque/produccion';
    private const EMBARQUES = '/api/splendidfarms/operacion-agricola/empaque/embarques';
    private const INICIAL = 1000.0;

    private int $procesoId;
    private int $consecutivo = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProduccionEmpaqueFixtures();
        Sanctum::actingAs($this->actingUser);
        $this->procesoId = $this->crearRecepcionConProduccion($this->productorPrincipal, 'SIN')['proceso']->id;
        $this->renglonReceta($this->etiqueta, 2, RecipeItem::CONSUMO_AL_CERRAR);

        foreach ([$this->tarima, $this->esquineros, $this->fleje, $this->grapa, $this->etiqueta, $this->cajaB15, $this->cajaAlterna] as $insumo) {
            $this->darExistencia($insumo, self::INICIAL);
        }
    }

    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $this->app->forgetScopedInstances();

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    // ---- helpers ----

    private function porCaja(?Product $p = null): string
    {
        return ($p ?? $this->etiqueta)->id.':por_caja';
    }

    private function alCerrar(?Product $p = null): string
    {
        return ($p ?? $this->etiqueta)->id.':al_cerrar';
    }

    private function assertNeto(float $esperado, Product $insumo): void
    {
        $this->assertEqualsWithDelta($esperado, round($this->existencia($insumo) - self::INICIAL, 4), 0.001, $insumo->name);
    }

    private function datos(array $extra = []): array
    {
        return array_merge([
            'temporada_id' => $this->temporada->id,
            'entity_id' => $this->entity->id,
            'proceso_id' => $this->procesoId,
            'recipe_id' => $this->receta->id,
            'numero_pallet' => sprintf('SIN-%04d', ++$this->consecutivo),
            'fecha_produccion' => '2026-02-03',
            'total_cajas' => 240,
            'peso_neto_kg' => 960,
            'clasificacion' => 'convencional',
            'is_cola' => false,
        ], $extra);
    }

    private function crear(array $extra = []): TestResponse
    {
        return $this->postJson(self::URL, $this->datos($extra));
    }

    private function pallet(array $extra = []): ProduccionEmpaque
    {
        return ProduccionEmpaque::findOrFail($this->crear($extra)->assertCreated()->json('data.id'));
    }

    private function completar(ProduccionEmpaque $cola, int $cajas, array $extra = []): TestResponse
    {
        return $this->postJson(self::URL."/{$cola->id}/completar-cola", array_merge([
            'proceso_id' => $this->procesoId,
            'recipe_id' => $this->receta->id,
            'fecha_produccion' => '2026-02-03',
            'total_cajas' => $cajas,
        ], $extra));
    }

    private function grupoEtiqueta(): RecipeItem
    {
        // La receta queda con grupo «Etiqueta»: la térmica de siempre (predeterminada) y una de marca.
        $this->itemEtiqueta->update(['group_key' => 'Etiqueta', 'is_default' => true]);
        $marca = $this->insumoEmpaque('INS-MAR', 'Etiqueta Splendid');
        $this->darExistencia($marca, self::INICIAL);

        return $this->renglonReceta($marca, 242, RecipeItem::CONSUMO_POR_CAJA, ['group_key' => 'Etiqueta', 'is_default' => false]);
    }

    // ---- captura ----

    public function test_la_etiqueta_desmarcada_no_se_descuenta_y_lo_demas_si(): void
    {
        $this->crear(['etiquetas_omitidas' => [$this->porCaja()]])
            ->assertCreated()
            ->assertJsonPath('data.etiquetas_omitidas', [$this->porCaja()]);

        $this->assertNeto(-2, $this->etiqueta);
        $this->assertNeto(-240, $this->cajaB15);
        $this->assertNeto(-1, $this->tarima);
        $this->assertNeto(-4, $this->esquineros);
    }

    public function test_se_puede_desmarcar_solo_la_del_pallet(): void
    {
        $this->crear(['etiquetas_omitidas' => [$this->alCerrar()]])->assertCreated();

        $this->assertNeto(-242, $this->etiqueta);
    }

    public function test_una_clave_que_no_es_etiqueta_no_omite_nada(): void
    {
        $this->crear(['etiquetas_omitidas' => [
            $this->porCaja($this->cajaB15), $this->tarima->id.':al_armar', $this->alCerrar($this->fleje),
        ]])->assertCreated();

        $this->assertNeto(-240, $this->cajaB15);
        $this->assertNeto(-1, $this->tarima);
        $this->assertNeto(-40, $this->fleje);
        $this->assertNeto(-244, $this->etiqueta);
    }

    public function test_el_nombre_cuenta_sin_distinguir_mayusculas_ni_acentos(): void
    {
        $this->etiqueta->update(['name' => 'ETIQUÉTA Térmica']);

        $this->crear(['etiquetas_omitidas' => [$this->porCaja(), $this->alCerrar()]])->assertCreated();

        $this->assertNeto(0, $this->etiqueta);
    }

    public function test_formato_invalido_responde_422(): void
    {
        $this->crear(['etiquetas_omitidas' => ['todas']])
            ->assertStatus(422)
            ->assertJsonValidationErrors('etiquetas_omitidas.0');
    }

    public function test_editar_sin_el_campo_conserva_y_con_lista_vacia_vuelve_a_descontar(): void
    {
        $pallet = $this->pallet(['etiquetas_omitidas' => [$this->porCaja()]]);

        $this->putJson(self::URL."/{$pallet->id}", ['total_cajas' => 120])->assertOk();
        $this->assertNeto(-2, $this->etiqueta);
        $this->assertNeto(-120, $this->cajaB15);

        $this->putJson(self::URL."/{$pallet->id}", ['etiquetas_omitidas' => []])
            ->assertOk()
            ->assertJsonPath('data.etiquetas_omitidas', null);
        $this->assertNeto(-123, $this->etiqueta);
    }

    public function test_desmarcar_al_editar_regresa_al_inventario(): void
    {
        $pallet = $this->pallet();
        $this->assertNeto(-244, $this->etiqueta);

        $this->putJson(self::URL."/{$pallet->id}", ['etiquetas_omitidas' => [$this->porCaja(), $this->alCerrar()]])->assertOk();

        $this->assertNeto(0, $this->etiqueta);
        $this->assertNeto(-240, $this->cajaB15);
        $this->artisan('inventario:verificar-capas')->assertExitCode(0);
    }

    public function test_marca_omitida_con_otra_alternativa_elegida_no_descuenta_ni_repite_movimientos(): void
    {
        $alterna = $this->grupoEtiqueta();
        $datos = [
            'alternativas' => [['grupo' => 'Etiqueta', 'recipe_item_id' => $alterna->id]],
            'etiquetas_omitidas' => ['grupo:por_caja'],
        ];

        $id = $this->crear($datos)->assertCreated()->assertJsonPath('data.etiqueta_grupo', 'Sin etiqueta')->json('data.id');
        $this->assertEqualsWithDelta(self::INICIAL, $this->existencia($alterna->product), 0.001);
        $renglones = ProduccionEmpaqueConsumo::count();

        $this->putJson(self::URL."/{$id}", $datos)->assertOk()->assertJsonPath('data.etiqueta_grupo', 'Sin etiqueta');

        $this->assertSame($renglones, ProduccionEmpaqueConsumo::count());
    }

    // ---- colas y entradas ----

    public function test_completar_cola_cada_entrada_lleva_lo_suyo(): void
    {
        $cola = $this->pallet(['total_cajas' => 60, 'is_cola' => true, 'etiquetas_omitidas' => [$this->porCaja()]]);
        $this->assertNeto(0, $this->etiqueta);

        $respuesta = $this->completar($cola, 180)->assertOk();

        // 180 cajas nuevas (181.5) + 2 del cierre; las 60 de la cola siguen sin etiqueta.
        $this->assertNeto(-183.5, $this->etiqueta);
        $this->assertSame([$this->porCaja()], $respuesta->json('data.detalles.0.etiquetas_omitidas'));
        $this->assertNull($respuesta->json('data.detalles.1.etiquetas_omitidas'));
    }

    public function test_completar_cola_puede_desmarcar_la_del_cierre(): void
    {
        $cola = $this->pallet(['total_cajas' => 60, 'is_cola' => true]);

        $this->completar($cola, 180, ['etiquetas_omitidas' => [$this->alCerrar()]])->assertOk();

        // 60.5 de la cola + 181.5 de la entrada nueva; nada al cerrar.
        $this->assertNeto(-242, $this->etiqueta);
        $this->assertNeto(-4, $this->esquineros);
    }

    public function test_editar_una_entrada_desmarca_solo_esa_entrada_y_las_del_pallet(): void
    {
        $cola = $this->pallet(['total_cajas' => 60, 'is_cola' => true]);
        $this->completar($cola, 180)->assertOk();
        $this->assertNeto(-244, $this->etiqueta);
        $segunda = $cola->detalles()->where('numero_entrada', 2)->firstOrFail();

        $this->patchJson(self::URL."/{$cola->id}/detalle/{$segunda->id}", [
            'etiquetas_omitidas' => [$this->porCaja(), $this->alCerrar()],
        ])->assertOk();

        $this->assertNeto(-60.5, $this->etiqueta);
        $this->assertNeto(-240, $this->cajaB15);
        $this->assertNeto(-4, $this->esquineros);
        $this->artisan('inventario:verificar-capas')->assertExitCode(0);
    }

    public function test_mixtear_y_deshacer_conservan_lo_omitido(): void
    {
        $sin = $this->pallet(['total_cajas' => 60, 'is_cola' => true, 'etiquetas_omitidas' => [$this->porCaja(), $this->alCerrar()]]);
        $con = $this->pallet(['total_cajas' => 60, 'is_cola' => true]);

        $mixtoId = $this->postJson(self::URL.'/mixtear-colas', [
            'mix_items' => [['cola_id' => $sin->id, 'cajas' => 60], ['cola_id' => $con->id, 'cajas' => 60]],
        ])->assertOk()->json('data.id');
        $mixto = ProduccionEmpaque::with('detalles')->findOrFail($mixtoId);

        // Solo una cola omitía la del cierre: el mixto sí la lleva (60.5 de $con + 2).
        $this->assertNeto(-62.5, $this->etiqueta);
        $this->assertEqualsCanonicalizing([$this->porCaja(), $this->alCerrar()], $mixto->detalles[0]->etiquetas_omitidas);
        $this->assertNull($mixto->etiquetas_omitidas);

        $this->postJson(self::URL."/{$mixtoId}/revertir-mixteo")->assertOk();

        $this->assertNeto(-60.5, $this->etiqueta);
        $restaurada = ProduccionEmpaque::with('detalles')->findOrFail($sin->id);
        $this->assertEqualsCanonicalizing([$this->porCaja(), $this->alCerrar()], $restaurada->detalles[0]->etiquetas_omitidas);
    }

    public function test_embarcar_una_cola_respeta_la_etiqueta_del_cierre(): void
    {
        $cola = $this->pallet(['total_cajas' => 60, 'is_cola' => true, 'etiquetas_omitidas' => [$this->alCerrar()]]);

        $embarque = $this->postJson(self::EMBARQUES, [
            'temporada_id' => $this->temporada->id,
            'entity_id' => $this->entity->id,
            'tipo_venta' => 'nacional',
            'fecha_embarque' => '2026-02-10',
            'destino_embarque_id' => $this->destinoEmbarqueId(),
            'pallets' => [['id' => $cola->id, 'posicion_carga' => 1]],
        ])->assertCreated();

        $this->assertNeto(-60.5, $this->etiqueta);
        $this->assertNeto(-4, $this->esquineros);
        $this->deleteJson(self::EMBARQUES.'/'.$embarque->json('data.id'))->assertOk();
        $this->assertNeto(-60.5, $this->etiqueta);
    }

    public function test_la_lista_de_colas_trae_lo_desmarcado_para_continuarlas(): void
    {
        $this->pallet(['total_cajas' => 60, 'is_cola' => true, 'etiquetas_omitidas' => [$this->alCerrar()]]);

        $this->getJson(self::URL.'/cola-pallets?temporada_id='.$this->temporada->id.'&entity_id='.$this->entity->id)
            ->assertOk()
            ->assertJsonPath('data.0.etiquetas_omitidas', [$this->alCerrar()]);
    }

    public function test_editar_una_entrada_sin_cambiar_etiquetas_no_mueve_inventario(): void
    {
        $cola = $this->pallet(['total_cajas' => 60, 'is_cola' => true, 'etiquetas_omitidas' => [$this->alCerrar()]]);
        $this->completar($cola, 180, ['etiquetas_omitidas' => [$this->alCerrar()]])->assertOk();
        $primera = $cola->detalles()->where('numero_entrada', 1)->firstOrFail();
        $renglones = ProduccionEmpaqueConsumo::count();

        $this->patchJson(self::URL."/{$cola->id}/detalle/{$primera->id}", [
            'turno' => 'vespertino',
            'etiquetas_omitidas' => [$this->alCerrar()],
        ])->assertOk();

        $this->assertSame($renglones, ProduccionEmpaqueConsumo::count());
    }

    public function test_una_marca_omitida_de_otra_receta_no_dice_sin_etiqueta(): void
    {
        // Se desmarcó en una receta con grupo y se guardó con otra que no lo tiene.
        $this->crear(['etiquetas_omitidas' => ['grupo:por_caja']])
            ->assertCreated()->assertJsonPath('data.etiqueta_grupo', null);

        $this->assertNeto(-244, $this->etiqueta);
    }

    // ---- lo que se ve ----

    public function test_sin_grupo_dice_sin_etiqueta_solo_si_no_lleva_ninguna(): void
    {
        $this->crear(['etiquetas_omitidas' => [$this->porCaja()]])
            ->assertCreated()->assertJsonPath('data.etiqueta_grupo', null);

        $pallet = $this->pallet(['etiquetas_omitidas' => [$this->porCaja(), $this->alCerrar()]]);

        $this->getJson(self::URL.'?temporada_id='.$this->temporada->id)
            ->assertOk()
            ->assertJsonFragment(['id' => $pallet->id, 'etiqueta_grupo' => 'Sin etiqueta']);
    }

    public function test_el_embarque_muestra_sin_etiqueta(): void
    {
        $this->grupoEtiqueta();
        $pallet = $this->pallet(['etiquetas_omitidas' => ['grupo:por_caja']]);

        $this->postJson(self::EMBARQUES, [
            'temporada_id' => $this->temporada->id,
            'entity_id' => $this->entity->id,
            'tipo_venta' => 'nacional',
            'fecha_embarque' => '2026-02-10',
            'destino_embarque_id' => $this->destinoEmbarqueId(),
            'pallets' => [['id' => $pallet->id, 'posicion_carga' => 1]],
        ])->assertCreated()->assertJsonPath('data.detalles.0.produccion.etiqueta_grupo', 'Sin etiqueta');
    }

    public function test_el_reporte_teorico_de_un_pallet_sin_registro_omite_lo_desmarcado(): void
    {
        $this->crearPallet(['etiquetas_omitidas' => [$this->porCaja(), $this->alCerrar()]]);

        $filas = collect($this->getJson('/api/splendidfarms/inventario/reportes/gasto-produccion', ['X-Enterprise-Slug' => 'splendidfarms'])
            ->assertOk()->json('data.rows'));

        $this->assertEqualsWithDelta(0, (float) $filas->where('product_id', $this->etiqueta->id)->sum('consumed_quantity'), 0.001);
        $this->assertEqualsWithDelta(240, (float) $filas->where('product_id', $this->cajaB15->id)->sum('consumed_quantity'), 0.001);
    }
}
