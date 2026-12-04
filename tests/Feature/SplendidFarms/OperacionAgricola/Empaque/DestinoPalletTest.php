<?php

namespace Tests\Feature\SplendidFarms\OperacionAgricola\Empaque;

use App\Models\DestinoEmbarque;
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

    /** Cola creada por la API; con `null` simula un pallet anterior a la columna. */
    private function cola(int $cajas, ?string $tipoVenta): ProduccionEmpaque
    {
        $cola = $this->crearOk(['total_cajas' => $cajas, 'is_cola' => true, 'tipo_venta' => $tipoVenta]);
        if ($tipoVenta === null) {
            // El alta sin destino guarda exportación; el null solo existe en filas viejas.
            DB::table('produccion_empaque')->where('id', $cola->id)->update(['tipo_venta' => null]);
        }

        return $cola->fresh();
    }

    /** @param array<int, int> $tomas cola_id => cajas */
    private function mixtearRespuesta(array $tomas): TestResponse
    {
        return $this->postJson(self::URL.'/mixtear-colas', [
            'mix_items' => collect($tomas)->map(fn ($cajas, $id) => ['cola_id' => $id, 'cajas' => $cajas])->values()->all(),
        ]);
    }

    /** @param array<int, int> $tomas cola_id => cajas */
    private function mixtear(array $tomas): ProduccionEmpaque
    {
        $response = $this->mixtearRespuesta($tomas);
        $response->assertOk();

        return ProduccionEmpaque::findOrFail($response->json('data.id'));
    }

    private function marcarMasivo(array $datos): TestResponse
    {
        return $this->postJson(self::URL.'/tipo-venta-masivo', $datos);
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

    // ---- cola-pallets ----

    public function test_cola_pallets_incluye_tipo_venta(): void
    {
        $nacional = $this->cola(60, 'nacional');
        $vieja = $this->cola(60, null);

        $colas = collect($this->getJson(self::URL."/cola-pallets?temporada_id={$this->temporada->id}")
            ->assertOk()->json('data'))->keyBy('id');

        $this->assertSame('nacional', $colas[$nacional->id]['tipo_venta'] ?? null);
        $this->assertArrayHasKey('tipo_venta', $colas[$vieja->id]);
        $this->assertNull($colas[$vieja->id]['tipo_venta']);
    }

    // ---- mixteo ----

    public function test_mixteo_hereda_destino_comun(): void
    {
        $a = $this->cola(60, 'nacional');
        $b = $this->cola(60, 'nacional');

        $mixto = $this->mixtear([$a->id => 60, $b->id => 60]);

        $this->assertSame('nacional', $mixto->tipo_venta);
        $origenes = json_decode($mixto->observaciones, true)['mixteo_colas'];
        $this->assertSame(['nacional', 'nacional'], array_column($origenes, 'tipo_venta'));
    }

    public function test_mixteo_con_null_hereda_el_definido(): void
    {
        // La cola sin destino va primero: es la base de la que el mixto copia otros campos.
        $vieja = $this->cola(60, null);
        $exportacion = $this->cola(60, 'exportacion');

        $response = $this->mixtearRespuesta([$vieja->id => 60, $exportacion->id => 60]);

        $response->assertStatus(200)->assertJsonPath('data.tipo_venta', 'exportacion');
        $this->assertSame('exportacion', ProduccionEmpaque::findOrFail($response->json('data.id'))->tipo_venta);
    }

    public function test_mixteo_todas_null_queda_null(): void
    {
        $a = $this->cola(60, null);
        $b = $this->cola(60, null);

        $this->assertNull($this->mixtear([$a->id => 60, $b->id => 60])->tipo_venta);
    }

    public function test_mixteo_destinos_distintos_da_422(): void
    {
        $exportacion = $this->cola(60, 'exportacion');
        $nacional = $this->cola(60, 'nacional');
        $pallets = ProduccionEmpaque::withTrashed()->count();

        $this->mixtearRespuesta([$exportacion->id => 30, $nacional->id => 30])
            ->assertStatus(422)
            ->assertJsonPath('message', 'No se pueden juntar colas de exportación y nacional; cambia el destino de una primero');

        $this->assertSame(60, (int) $exportacion->fresh()->total_cajas);
        $this->assertSame(60, (int) $nacional->fresh()->total_cajas);
        $this->assertSame($pallets, ProduccionEmpaque::withTrashed()->count());
    }

    public function test_revertir_mixteo_restaura_colas_con_su_destino(): void
    {
        $a = $this->cola(60, 'nacional');
        $b = $this->cola(60, 'nacional');
        // Una se vacía (se borra y luego se restaura) y la otra queda con sobrante.
        $mixto = $this->mixtear([$a->id => 60, $b->id => 30]);

        $this->postJson(self::URL."/{$mixto->id}/revertir-mixteo")->assertOk();

        foreach ([$a, $b] as $cola) {
            $restaurada = ProduccionEmpaque::findOrFail($cola->id);
            $this->assertSame(60, (int) $restaurada->total_cajas);
            $this->assertSame('nacional', $restaurada->tipo_venta);
        }
    }

    // ---- asignación en lote ----

    public function test_tipo_venta_masivo_actualiza(): void
    {
        [$a, $b, $c] = [$this->crearOk(), $this->crearOk(), $this->crearOk()];

        $this->marcarMasivo(['ids' => [$a->id, $b->id], 'tipo_venta' => 'nacional'])
            ->assertOk()
            ->assertExactJson([
                'success' => true,
                'actualizados' => 2,
                'message' => '2 pallet(s) marcados como Nacional',
            ]);

        $this->assertSame('nacional', $a->fresh()->tipo_venta);
        $this->assertSame('nacional', $b->fresh()->tipo_venta);
        $this->assertSame('exportacion', $c->fresh()->tipo_venta);
    }

    public function test_tipo_venta_masivo_solo_toca_ids_enviados(): void
    {
        $embarcado = $this->crearOk(['tipo_venta' => 'nacional']);
        DB::table('produccion_empaque')->where('id', $embarcado->id)->update(['status' => 'embarcado']);
        $fuera = $this->crearOk(['tipo_venta' => 'nacional']);

        // El destino es informativo: un pallet ya embarcado también se puede corregir.
        $this->marcarMasivo(['ids' => [$embarcado->id], 'tipo_venta' => 'exportacion'])
            ->assertOk()
            ->assertJsonPath('actualizados', 1)
            ->assertJsonPath('message', '1 pallet(s) marcados como Exportación');

        $this->assertSame('exportacion', $embarcado->fresh()->tipo_venta);
        $this->assertSame('nacional', $fuera->fresh()->tipo_venta);
    }

    public function test_tipo_venta_masivo_invalido_da_422(): void
    {
        $pallet = $this->crearOk(['tipo_venta' => 'nacional']);

        $this->marcarMasivo(['ids' => [$pallet->id]])
            ->assertStatus(422)->assertJsonValidationErrors('tipo_venta');
        $this->marcarMasivo(['ids' => [$pallet->id], 'tipo_venta' => 'local'])
            ->assertStatus(422)->assertJsonValidationErrors('tipo_venta');
        $this->marcarMasivo(['ids' => [], 'tipo_venta' => 'exportacion'])
            ->assertStatus(422)->assertJsonValidationErrors('ids');
        $this->marcarMasivo(['ids' => [$pallet->id, 999999], 'tipo_venta' => 'exportacion'])
            ->assertStatus(422)->assertJsonValidationErrors('ids.1');

        $this->assertSame('nacional', $pallet->fresh()->tipo_venta);
    }

    // ---- pre-embarque y embarque ----

    private const EMPAQUE = '/api/splendidfarms/operacion-agricola/empaque';

    /** Pallet nacional en cuarto frío, listo para escanear o embarcar. */
    private function palletEnCuartoFrio(): ProduccionEmpaque
    {
        $pallet = $this->crearOk(['tipo_venta' => 'nacional']);
        DB::table('produccion_empaque')->where('id', $pallet->id)->update(['en_cuarto_frio' => true]);

        return $pallet->fresh();
    }

    public function test_pre_embarque_incluye_tipo_venta_en_todas_sus_respuestas(): void
    {
        $pallet = $this->palletEnCuartoFrio();
        $consulta = "?temporada_id={$this->temporada->id}&entity_id={$this->entity->id}";

        $disponibles = collect($this->getJson(self::EMPAQUE."/embarques/pallets-disponibles{$consulta}")
            ->assertOk()->json('data'))->keyBy('id');
        $this->assertSame('nacional', $disponibles[$pallet->id]['tipo_venta'] ?? null, 'pallets-disponibles');

        $id = $this->postJson(self::EMPAQUE.'/pre-embarques', [
            'temporada_id' => $this->temporada->id,
            'entity_id' => $this->entity->id,
            'espacios_caja' => 4,
        ])->assertCreated()->json('data.id');
        $url = self::EMPAQUE."/pre-embarques/{$id}";

        $this->postJson("{$url}/scan", ['qr_code' => $pallet->pallet_qr_id])
            ->assertOk()
            ->assertJsonPath('data.pallet.tipo_venta', 'nacional');

        $this->getJson(self::EMPAQUE."/pre-embarques{$consulta}")
            ->assertOk()
            ->assertJsonPath('data.0.detalles.0.produccion.tipo_venta', 'nacional');

        $this->getJson($url)
            ->assertOk()
            ->assertJsonPath('data.detalles.0.produccion.tipo_venta', 'nacional');

        $this->getJson("{$url}/convertir-datos")
            ->assertOk()
            ->assertJsonPath('data.pallets.0.pallet.tipo_venta', 'nacional');
    }

    public function test_embarque_incluye_tipo_venta_del_pallet(): void
    {
        $pallet = $this->palletEnCuartoFrio();
        $destino = DestinoEmbarque::create(['enterprise_id' => $this->enterprise->id, 'nombre' => 'McAllen', 'is_active' => true]);
        $ruta = 'detalles.0.produccion.tipo_venta';

        // El embarque es de exportación: el destino del pallet se informa tal cual, sin bloquear.
        $id = $this->postJson(self::EMPAQUE.'/embarques', [
            'temporada_id' => $this->temporada->id,
            'entity_id' => $this->entity->id,
            'tipo_venta' => 'exportacion',
            'fecha_embarque' => '2026-02-10',
            'destino_embarque_id' => $destino->id,
            'pallets' => [['id' => $pallet->id, 'posicion_carga' => 1]],
        ])->assertCreated()->assertJsonPath("data.{$ruta}", 'nacional')->json('data.id');
        $url = self::EMPAQUE."/embarques/{$id}";

        $this->getJson($url)->assertOk()->assertJsonPath("data.{$ruta}", 'nacional');

        $this->getJson(self::EMPAQUE."/embarques?temporada_id={$this->temporada->id}")
            ->assertOk()
            ->assertJsonPath("data.0.{$ruta}", 'nacional');

        $this->putJson($url, ['observaciones' => 'x'])->assertOk()->assertJsonPath("data.{$ruta}", 'nacional');
    }
}
