<?php

namespace Tests\Feature\Empaque;

use App\Models\Brand;
use App\Models\Calibre;
use App\Models\ProduccionEmpaque;
use App\Models\ProduccionEmpaqueConsumo;
use App\Models\ProduccionEmpaqueDetalle;
use App\Models\RecipeCalibre;
use App\Models\RecipeCalibrePlu;
use App\Services\Empaque\EtiquetaGrupoEmpaque;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesProduccionEmpaqueFixtures;
use Tests\Concerns\PideDashboardEmpaque;
use Tests\TestCase;

/** GET dashboard/produccion: las cajas, colas, cuarto frío y kilos de lo producido. */
class PestanaProduccionTest extends TestCase
{
    use CreatesProduccionEmpaqueFixtures;
    use PideDashboardEmpaque;
    use RefreshDatabase;

    private const HOY = '2026-02-10';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::HOY.' 12:00'));
        $this->setUpProduccionEmpaqueFixtures();
        Sanctum::actingAs($this->actingUser);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function produccion(array $filtros = []): array
    {
        return $this->pedir('produccion', $filtros);
    }

    public function test_cajas_igual_a_ejecutivo(): void
    {
        $this->dia('2026-02-07', pallet: ['calibre' => '8', 'presentacion' => 'RPC', 'total_cajas' => 30]);
        $this->dia(pallet: ['calibre' => '10', 'en_cuarto_frio' => true]);
        $this->dia(pallet: ['calibre' => '8', 'total_cajas' => 0]);
        $this->dia(pallet: ['total_cajas' => 12, 'is_cola' => true]);

        foreach ([['periodo' => 'hoy'], ['periodo' => '7d'], ['periodo' => 'temporada']] as $filtros) {
            $d = $this->produccion($filtros);
            $e = $this->pedir('ejecutivo', $filtros);

            foreach (['cajas', 'pallets', 'colas_cajas', 'cuarto_frio_cajas', 'cuarto_frio_pallets'] as $cifra) {
                $this->assertSame($e['linea'][$cifra], $d['cifras'][$cifra], $cifra);
            }
            $this->assertSame($e['linea']['anterior']['cajas'] ?? null, $d['cifras']['anterior']['cajas'] ?? null);
            foreach (['periodo', 'matriz', 'calibres', 'presentaciones'] as $bloque) {
                $this->assertSame($e[$bloque], $d[$bloque], $bloque);
            }
            $this->assertSame($e['kilos']['en_cajas'], $d['kilos']['en_cajas']);
            $this->assertSame($e['kilos']['por_caja'], $d['kilos']['por_caja']);
            $this->assertSame($e['kilos']['aprovechamiento'], $d['kilos']['aprovechamiento']);
            $this->assertNull($d['sin_origen']);
        }

        $d = $this->produccion(['periodo' => 'temporada']);
        $this->assertSame([
            ['fecha' => '2026-02-07', 'cajas' => 30, 'pallets' => 1, 'kilos' => 500],
            ['fecha' => self::HOY, 'cajas' => 50, 'pallets' => 2, 'kilos' => 500],
        ], $d['por_dia']);
        $this->assertSame(0, array_sum(array_column($d['matriz'], 'embarcadas')));
    }

    public function test_colas_aparte(): void
    {
        $lote = $this->otroLote();
        $this->dia();
        $this->dia(pallet: ['total_cajas' => 12, 'is_cola' => true]);
        $this->dia(recepcion: ['lote_id' => $lote->id], pallet: ['total_cajas' => 7, 'is_cola' => true]);

        $d = $this->produccion();
        $this->assertSame(50, $d['cifras']['cajas']);
        $this->assertSame(1, $d['cifras']['pallets']);
        $this->assertSame(19, $d['cifras']['colas_cajas']);
        $this->assertSame(50, array_sum(array_column($d['matriz'], 'producidas')));

        $this->assertSame(7, $this->produccion(['lote_id' => $lote->id])['cifras']['colas_cajas']);
    }

    public function test_productores_etiquetas_y_variedades_suman_las_cajas(): void
    {
        $this->dia(pallet: ['etiqueta' => 'Premium', 'marca' => 'Marca A']);
        $this->dia(pallet: ['etiqueta' => null, 'marca' => 'premium', 'total_cajas' => 30]);
        $this->dia(pallet: ['etiqueta' => '', 'marca' => 'Marca B', 'total_cajas' => 20]);
        $this->dia(pallet: ['total_cajas' => 5])['proceso']->delete();
        // Renglones: la etiqueta o marca del renglón manda; sin ninguna, la del pallet.
        $mixto = $this->crearRecepcionConProduccionMultiEntrada($this->productorPrincipal, 'M', $this->productorSecundario);
        $mixto['produccion']->update(['fecha_produccion' => self::HOY, 'etiqueta' => 'Premium']);
        ProduccionEmpaqueDetalle::where('numero_entrada', 2)->update(['marca' => 'Marca B']);

        $d = $this->produccion();

        $this->assertSame(155, $d['cifras']['cajas']);
        $this->assertSame([
            ['nombre' => 'Premium', 'cajas' => 110],
            ['nombre' => 'Marca B', 'cajas' => 40],
            ['nombre' => 'Sin etiqueta', 'cajas' => 5],
        ], $d['etiquetas']);
        $this->assertSame([['nombre' => 'Ataulfo', 'cajas' => 155]], $d['variedades']);
        $this->assertSame([
            ['id' => $this->productorPrincipal->id, 'nombre' => 'Juan Pérez', 'cajas' => 130, 'kilos' => 1800],
            ['id' => $this->productorSecundario->id, 'nombre' => 'María López', 'cajas' => 20, 'kilos' => 200],
            ['id' => null, 'nombre' => 'Sin productor', 'cajas' => 5, 'kilos' => 500],
        ], $d['productores']);
        $this->assertSame($d['cifras']['cajas'], array_sum(array_column($d['por_dia'], 'cajas')));
        $this->assertSame($d['cifras']['pallets'], array_sum(array_column($d['por_dia'], 'pallets')));
        $this->assertEquals($d['kilos']['en_cajas'], array_sum(array_column($d['productores'], 'kilos')));
    }

    public function test_la_etiqueta_del_grupo_de_la_receta_manda(): void
    {
        // Predeterminada del grupo sin marca (se muestra su nombre) y una alterna con marca.
        $this->itemEtiqueta->update(['group_key' => 'Etiqueta', 'is_default' => true]);
        $alterna = $this->insumoEmpaque('INS-ETI2', 'Etiqueta Splendid Farms');
        $alterna->update(['brand_id' => Brand::create(['code' => 'MRC-SF', 'name' => 'Splendid Farms'])->id]);
        $this->renglonReceta($alterna, 242, 'por_caja', ['group_key' => 'Etiqueta', 'is_default' => false]);
        $texto = ['etiqueta' => 'Capturada', 'marca' => 'Marca A'];

        $this->dia(pallet: $texto + ['recipe_id' => $this->receta->id]);
        // La elegida al producir (su consumo) gana a la predeterminada.
        $elegida = $this->dia(pallet: $texto + ['recipe_id' => $this->receta->id, 'total_cajas' => 40])['produccion'];
        ProduccionEmpaqueConsumo::create([
            'produccion_id' => $elegida->id, 'entity_id' => $this->entity->id, 'product_id' => $alterna->id,
            'recipe_id' => $this->receta->id, 'group_key' => 'Etiqueta', 'tipo' => 'por_caja',
            'cajas' => 40, 'cantidad' => 40, 'costo_total' => 0, 'cantidad_devuelta' => 0,
        ]);
        // Mixto: un renglón con receta y otro sin ella, que se queda con su propia marca.
        $mixto = $this->crearRecepcionConProduccionMultiEntrada($this->productorPrincipal, 'M', $this->productorSecundario);
        $mixto['produccion']->update(['fecha_produccion' => self::HOY] + $texto);
        ProduccionEmpaqueDetalle::where('numero_entrada', 1)->update(['recipe_id' => $this->receta->id]);
        ProduccionEmpaqueDetalle::where('numero_entrada', 2)->update(['marca' => 'Marca B']);

        $this->assertSame([
            ['nombre' => 'Etiqueta térmica 4x2', 'cajas' => 80],
            ['nombre' => 'Splendid Farms', 'cajas' => 40],
            ['nombre' => 'Marca B', 'cajas' => 20],
        ], $this->produccion()['etiquetas']);
    }

    /** Sin grupo «Etiqueta» manda la marca del PLU del calibre, como en la pantalla de Producción. */
    public function test_sin_grupo_la_etiqueta_es_la_marca_del_plu(): void
    {
        $marca = fn (string $nombre) => tap($this->insumoEmpaque('PLU-'.$nombre, 'PLU '.$nombre))
            ->update(['brand_id' => Brand::create(['code' => $nombre, 'name' => $nombre])->id]);
        $calibre = RecipeCalibre::create([
            'recipe_id' => $this->receta->id,
            'calibre_id' => Calibre::create([
                'cultivo_id' => $this->cultivo->id, 'nombre' => 'Calibre Único', 'valor' => '8', 'is_active' => true,
            ])->id,
        ]);
        foreach (['Orgánica' => true, 'Keitt Kong' => false] as $nombre => $organico) {
            RecipeCalibrePlu::create([
                'recipe_calibre_id' => $calibre->id, 'product_id' => $marca($nombre)->id, 'is_organic' => $organico,
            ]);
        }
        $pallet = ['recipe_id' => $this->receta->id, 'marca' => 'Splendid', 'etiqueta' => null];

        $this->dia(pallet: $pallet + ['calibre' => 'CALIBRE UNICO', 'total_cajas' => 30]);
        $this->dia(pallet: $pallet + ['calibre' => '8', 'total_cajas' => 10]);
        $this->dia(pallet: $pallet + ['calibre' => '12', 'total_cajas' => 5]);

        $this->assertSame([
            ['nombre' => 'Keitt Kong', 'cajas' => 40],
            ['nombre' => 'Splendid', 'cajas' => 5],
        ], $this->produccion()['etiquetas']);
    }

    /** La lectura ligera del dashboard nombra igual que la de las pantallas de empaque. */
    public function test_la_lectura_ligera_de_etiquetas_nombra_igual_que_las_pantallas(): void
    {
        $this->itemEtiqueta->update(['group_key' => ' ETIQUETA ', 'is_default' => true]);
        $alterna = $this->insumoEmpaque('INS-ETI2', 'Etiqueta alterna');
        $this->renglonReceta($alterna, 242, 'por_caja', ['group_key' => 'Etiqueta', 'is_default' => false]);
        $omitida = ['etiquetas_omitidas' => ['grupo:por_caja']];

        $this->crearPallet();
        $this->crearPallet($omitida);
        $this->crearPallet(['recipe_id' => null]);
        $conConsumo = $this->crearPallet();
        $mixto = $this->crearPallet();
        $this->crearEntrada($mixto, 1, 100, $omitida);
        $entrada = $this->crearEntrada($mixto, 2, 140);
        foreach ([[$conConsumo->id, null, 'Etiqueta'], [$mixto->id, $entrada->id, ' etiqueta']] as [$pallet, $detalle, $grupo]) {
            ProduccionEmpaqueConsumo::create([
                'produccion_id' => $pallet, 'detalle_id' => $detalle, 'entity_id' => $this->entity->id,
                'product_id' => $alterna->id, 'recipe_id' => $this->receta->id, 'group_key' => $grupo,
                'tipo' => 'por_caja', 'cajas' => 1, 'cantidad' => 1, 'costo_total' => 0, 'cantidad_devuelta' => 0,
            ]);
        }

        $servicio = app(EtiquetaGrupoEmpaque::class);
        $modelos = ProduccionEmpaque::with('detalles')->orderBy('id')->get();
        $servicio->exponer($modelos);
        [$pallets, $renglones] = $servicio->leer($modelos->pluck('id'));

        $nombres = fn ($filas) => collect($filas)->mapWithKeys(fn ($f) => [$f->id => $f->etiqueta_grupo])->sortKeys()->all();
        $this->assertSame($nombres($modelos), $nombres($pallets));
        $this->assertSame($nombres($modelos->flatMap->detalles), $nombres($renglones));
        $this->assertContains('Sin etiqueta', $nombres($pallets));
        $this->assertContains('Etiqueta alterna', $nombres($pallets));
    }

    public function test_pallet_mixto_reparte_por_renglon_con_filtro_de_lote(): void
    {
        $lote = $this->otroLote();
        $mixto = $this->crearRecepcionConProduccionMultiEntrada($this->productorPrincipal, 'M', $this->productorSecundario);
        $mixto['produccion']->update(['fecha_produccion' => self::HOY, 'en_cuarto_frio' => true]);
        $mixto['recepcionSecundaria']->update(['lote_id' => $lote->id]);

        $d = $this->produccion(['lote_id' => $lote->id, 'periodo' => 'temporada']);

        $this->assertSame(20, $d['cifras']['cajas']);
        $this->assertSame(1, $d['cifras']['pallets']);
        $this->assertSame(20, $d['cifras']['cuarto_frio_cajas']);
        $this->assertSame(1, $d['cifras']['cuarto_frio_pallets']);
        $this->assertSame(20, array_sum(array_column($d['matriz'], 'producidas')));
        $this->assertSame([['id' => $this->productorSecundario->id, 'nombre' => 'María López', 'cajas' => 20, 'kilos' => 200]], $d['productores']);
        $this->assertNull($d['sin_origen']);
        // 200 kg en cajas contra los 1000 recibidos de ese lote.
        $this->assertEquals(20, $d['kilos']['aprovechamiento']);
    }

    public function test_sin_origen_mas_filtrados_igual_total(): void
    {
        $lote = $this->otroLote();
        $this->dia();
        $this->dia(recepcion: ['lote_id' => $lote->id], pallet: ['total_cajas' => 30]);
        $this->dia(pallet: ['total_cajas' => 7])['proceso']->delete();

        $uno = $this->produccion(['lote_id' => $this->lote->id]);
        $dos = $this->produccion(['lote_id' => $lote->id]);
        $todo = $this->produccion();

        $this->assertSame(['cajas' => 7], $uno['sin_origen']);
        $this->assertSame(87, $todo['cifras']['cajas']);
        $this->assertSame(
            $todo['cifras']['cajas'],
            $uno['cifras']['cajas'] + $dos['cifras']['cajas'] + $uno['sin_origen']['cajas'],
        );
        $this->assertNull($uno['kilos']['aprovechamiento']);
        $this->assertNotNull($todo['kilos']['aprovechamiento']);
    }

    public function test_el_renglon_del_productor_cuadra_con_su_detalle(): void
    {
        $lote = $this->otroLote();
        $this->dia('2026-02-07');
        $this->dia(pallet: ['total_cajas' => 20]);
        $this->dia(recepcion: ['lote_id' => $lote->id], pallet: ['total_cajas' => 30]);
        $this->dia(pallet: ['total_cajas' => 5])['proceso']->delete();

        foreach ([[], ['lote_id' => $this->lote->id], ['zona_cultivo_id' => $lote->zona_cultivo_id]] as $filtros) {
            $productores = $this->produccion($filtros)['productores'];
            $this->assertNotEmpty($productores);

            foreach ($productores as $fila) {
                $detalle = $this->pedir('ejecutivo/detalle?campo=productor&alcance=periodo&valor='.($fila['id'] ?? 'sin'), $filtros);

                $this->assertSame($fila['cajas'], $detalle['cajas']);
                $this->assertSame($fila['nombre'], $detalle['titulo']);
            }
        }
    }

    public function test_temporada_vacia(): void
    {
        $d = $this->produccion();

        $this->assertSame(0, $d['cifras']['cajas']);
        $this->assertNull($d['cifras']['anterior']);
        foreach (['por_dia', 'matriz', 'calibres', 'presentaciones', 'productores', 'etiquetas', 'variedades'] as $lista) {
            $this->assertSame([], $d[$lista], $lista);
        }
        $this->assertEquals(0, $d['kilos']['en_cajas']);
        $this->assertNull($d['kilos']['por_caja']);
        $this->assertNull($d['kilos']['aprovechamiento']);
    }
}
