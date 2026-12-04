<?php

namespace Tests\Feature\SplendidFarms\OperacionAgricola\Empaque;

use App\Models\ProduccionEmpaque;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesProduccionEmpaqueFixtures;
use Tests\TestCase;

/** Destino de venta del pallet (`tipo_venta`: exportación / nacional) en Producción de Empaque. */
class DestinoPalletTest extends TestCase
{
    use RefreshDatabase, CreatesProduccionEmpaqueFixtures;

    private const URL = '/api/splendidfarms/operacion-agricola/empaque/produccion';

    private int $procesoId;
    private int $consecutivoApi = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProduccionEmpaqueFixtures();
        Sanctum::actingAs($this->actingUser);
        $this->procesoId = $this->crearRecepcionConProduccion($this->productorPrincipal, 'DST')['proceso']->id;
    }

    /** Cada petición HTTP empieza con el servicio Scoped vacío, como en producción. */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $this->app->forgetScopedInstances();

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    // ---- helpers ----

    private function crear(array $datos = []): TestResponse
    {
        $n = ++$this->consecutivoApi;

        return $this->postJson(self::URL, array_merge([
            'temporada_id' => $this->temporada->id,
            'entity_id' => $this->entity->id,
            'proceso_id' => $this->procesoId,
            'recipe_id' => $this->receta->id,
            'numero_pallet' => sprintf('DST-%04d', $n),
            'fecha_produccion' => '2026-02-03',
            'total_cajas' => 240,
            'peso_neto_kg' => 1000,
            'clasificacion' => 'convencional',
            'is_cola' => false,
        ], $datos));
    }

    private function crearOk(array $datos = []): ProduccionEmpaque
    {
        $response = $this->crear($datos);
        $response->assertCreated();

        return ProduccionEmpaque::findOrFail($response->json('data.id'));
    }

    private function completar(ProduccionEmpaque $cola, int $cajas, array $datos = []): TestResponse
    {
        return $this->postJson(self::URL."/{$cola->id}/completar-cola", array_merge([
            'proceso_id' => $this->procesoId,
            'fecha_produccion' => '2026-02-04',
            'total_cajas' => $cajas,
            'peso_neto_kg' => $cajas * 4,
        ], $datos));
    }

    // ---- store ----

    public function test_store_sin_campo_guarda_exportacion(): void
    {
        $response = $this->crear();

        $response->assertCreated()->assertJsonPath('data.tipo_venta', 'exportacion');
        $this->assertSame('exportacion', ProduccionEmpaque::findOrFail($response->json('data.id'))->tipo_venta);
    }

    public function test_store_nacional(): void
    {
        $response = $this->crear(['tipo_venta' => 'nacional']);

        $response->assertCreated()->assertJsonPath('data.tipo_venta', 'nacional');
        $this->assertSame('nacional', ProduccionEmpaque::findOrFail($response->json('data.id'))->tipo_venta);
    }

    public function test_store_valor_invalido_da_422(): void
    {
        $this->crear(['tipo_venta' => 'local'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('tipo_venta');
    }

    // ---- update ----

    public function test_update_cambia_destino(): void
    {
        $pallet = $this->crearOk();

        $this->putJson(self::URL."/{$pallet->id}", ['tipo_venta' => 'nacional'])
            ->assertOk()
            ->assertJsonPath('data.tipo_venta', 'nacional');

        $this->assertSame('nacional', $pallet->fresh()->tipo_venta);

        $this->putJson(self::URL."/{$pallet->id}", ['tipo_venta' => 'local'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('tipo_venta');
        $this->assertSame('nacional', $pallet->fresh()->tipo_venta);
    }

    public function test_update_sin_campo_no_cambia_destino(): void
    {
        $pallet = $this->crearOk();
        // Pallet anterior a la columna: sin destino.
        DB::table('produccion_empaque')->where('id', $pallet->id)->update(['tipo_venta' => null]);

        $this->putJson(self::URL."/{$pallet->id}", ['observaciones' => 'x'])
            ->assertOk()
            ->assertJsonPath('data.tipo_venta', null);

        $this->assertNull($pallet->fresh()->tipo_venta);
    }

    // ---- completarCola ----

    public function test_completar_cola_conserva_o_cambia_destino(): void
    {
        $cola = $this->crearOk(['total_cajas' => 60, 'is_cola' => true, 'tipo_venta' => 'nacional']);

        $this->completar($cola, 40)->assertOk()->assertJsonPath('data.tipo_venta', 'nacional');
        $this->assertSame('nacional', $cola->fresh()->tipo_venta);

        $this->completar($cola, 40, ['tipo_venta' => 'local'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('tipo_venta');

        $this->completar($cola, 40, ['tipo_venta' => 'exportacion'])
            ->assertOk()
            ->assertJsonPath('data.tipo_venta', 'exportacion');
        $this->assertSame('exportacion', $cola->fresh()->tipo_venta);
    }

    // ---- listado ----

    public function test_index_incluye_tipo_venta(): void
    {
        $pallet = $this->crearOk(['tipo_venta' => 'nacional']);
        $consulta = self::URL."?temporada_id={$this->temporada->id}";
        $hoy = Carbon::now('America/Mexico_City')->toDateString();

        foreach ([$consulta, "{$consulta}&as_of_date={$hoy}"] as $url) {
            $listado = collect($this->getJson($url)->assertOk()->json('data'))->keyBy('id');

            $this->assertSame('nacional', $listado[$pallet->id]['tipo_venta'] ?? null, $url);
        }
    }
}
