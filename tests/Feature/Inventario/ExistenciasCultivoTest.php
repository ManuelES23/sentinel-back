<?php

namespace Tests\Feature\Inventario;

use App\Models\Cultivo;
use App\Models\Enterprise;
use App\Models\Recipe;
use App\Models\RecipeAgroDetail;
use App\Models\RecipeItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesProduccionEmpaqueFixtures;
use Tests\TestCase;

/** El reporte de existencias dice de qué cultivo es cada insumo según las recetas que lo usan. */
class ExistenciasCultivoTest extends TestCase
{
    use RefreshDatabase, CreatesProduccionEmpaqueFixtures;

    private const URL = '/api/splendidfarms/inventario/reportes/stock?sin_consumo=1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProduccionEmpaqueFixtures();
        // Admin por rol: ve todos los almacenes de la empresa.
        $this->actingUser->update(['role' => 'admin']);
        Sanctum::actingAs($this->actingUser);
        $this->withHeaders(['X-Enterprise-Slug' => $this->enterprise->slug]);
    }

    private function receta(string $codigo, ?Cultivo $cultivo, array $overrides = []): Recipe
    {
        $receta = Recipe::create(array_merge([
            'enterprise_id' => $this->enterprise->id,
            'code' => $codigo,
            'name' => $codigo,
            'recipe_type' => 'empaque',
            'output_quantity' => 1,
            'status' => 'active',
            'is_active' => true,
        ], $overrides));

        if ($cultivo) {
            RecipeAgroDetail::create(['recipe_id' => $receta->id, 'cultivo_id' => $cultivo->id]);
        }

        return $receta;
    }

    public function test_cada_renglon_trae_los_cultivos_de_sus_recetas(): void
    {
        $mango = Cultivo::create(['nombre' => 'Mango']);
        $elote = Cultivo::create(['nombre' => 'Elote Dulce']);

        // La receta del fixture (Mango) usa todos los insumos.
        RecipeAgroDetail::create(['recipe_id' => $this->receta->id, 'cultivo_id' => $mango->id]);

        // Tarima: además en una de Elote y en otra de Mango (no se repite).
        $this->renglonReceta($this->tarima, 1, RecipeItem::CONSUMO_AL_ARMAR, [], $this->receta('REC-ELO', $elote));
        $this->renglonReceta($this->tarima, 1, RecipeItem::CONSUMO_AL_ARMAR, [], $this->receta('REC-MAN2', $mango));

        // Nada de esto aporta cultivo: inactiva, borrada, de otra empresa y sin detalle agrícola.
        $this->renglonReceta($this->esquineros, 1, RecipeItem::CONSUMO_AL_CERRAR, [], $this->receta('REC-INA', $elote, ['is_active' => false]));
        $borrada = $this->receta('REC-BOR', $elote);
        $this->renglonReceta($this->fleje, 1, RecipeItem::CONSUMO_AL_CERRAR, [], $borrada);
        $borrada->delete();
        $otra = Enterprise::create(['slug' => 'otra-empresa', 'name' => 'Otra', 'description' => 'Otra', 'is_active' => true]);
        $this->renglonReceta($this->grapa, 1, RecipeItem::CONSUMO_AL_CERRAR, [], $this->receta('REC-OTR', $elote, ['enterprise_id' => $otra->id]));
        $this->renglonReceta($this->etiqueta, 1, RecipeItem::CONSUMO_POR_CAJA, [], $this->receta('REC-SIN', null));

        $suelto = $this->insumoEmpaque('INS-SUE', 'Suelto');

        foreach ([$this->tarima, $this->esquineros, $this->fleje, $this->grapa, $this->etiqueta, $suelto] as $producto) {
            $this->darExistencia($producto, 10);
        }

        $filas = collect($this->getJson(self::URL)->assertOk()->json('data.stock'))->keyBy('product_id');

        $soloMango = [['id' => $mango->id, 'nombre' => 'Mango']];
        $this->assertSame(
            [['id' => $elote->id, 'nombre' => 'Elote Dulce'], ['id' => $mango->id, 'nombre' => 'Mango']],
            $filas[$this->tarima->id]['cultivos'],
        );
        foreach ([$this->esquineros, $this->fleje, $this->grapa, $this->etiqueta] as $producto) {
            $this->assertSame($soloMango, $filas[$producto->id]['cultivos'], $producto->name);
        }
        $this->assertSame([], $filas[$suelto->id]['cultivos']);
    }

    public function test_solo_cuentan_recetas_de_empaque_y_cultivos_vigentes(): void
    {
        $mango = Cultivo::create(['nombre' => 'Mango']);
        $borrado = Cultivo::create(['nombre' => 'Chile']);
        $suelto = $this->insumoEmpaque('INS-SUE', 'Suelto');

        $this->renglonReceta($suelto, 1, RecipeItem::CONSUMO_AL_CERRAR, [], $this->receta('REC-CAMPO', $mango, ['recipe_type' => 'general']));
        $this->renglonReceta($suelto, 1, RecipeItem::CONSUMO_AL_CERRAR, [], $this->receta('REC-CHI', $borrado));
        $borrado->delete();
        $this->darExistencia($suelto, 10);

        $filas = collect($this->getJson(self::URL)->assertOk()->json('data.stock'))->keyBy('product_id');

        $this->assertSame([], $filas[$suelto->id]['cultivos']);
    }
}
