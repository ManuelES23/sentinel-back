<?php

namespace Tests\Feature\SplendidFarms\OperacionAgricola;

use App\Models\Entity;
use App\Models\Etapa;
use App\Models\Lote;
use App\Models\ProcesoEmpaque;
use App\Models\ProduccionEmpaque;
use App\Models\Variedad;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesEloteBinsFixtures;
use Tests\TestCase;

/**
 * Empaque en vivo del dashboard de cosecha: por lote, los procesos abiertos con
 * movimiento en las últimas 24 h y sus pallets (máximo 50, los más nuevos).
 */
class EmpaqueEnVivoTest extends TestCase
{
    use CreatesEloteBinsFixtures;
    use RefreshDatabase;

    private const URL = '/api/splendidfarms/operacion-agricola/cosecha/dashboard/empaque-en-vivo';

    private int $contadorPallets = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-07 10:00:00'));
        $this->setUpEloteBinsFixtures();
        Sanctum::actingAs($this->actingUser);
    }

    private function pallet(ProcesoEmpaque $proceso, string $creadoAt, array $overrides = []): ProduccionEmpaque
    {
        $this->contadorPallets++;
        $n = str_pad((string) $this->contadorPallets, 3, '0', STR_PAD_LEFT);

        $pallet = ProduccionEmpaque::create(array_merge([
            'temporada_id' => $proceso->temporada_id,
            'entity_id' => $proceso->entity_id,
            'proceso_id' => $proceso->id,
            'folio_produccion' => "PDN-VIVO-{$n}",
            'numero_pallet' => "P-{$n}",
            'fecha_produccion' => '2026-12-07',
            'total_cajas' => 40,
            'peso_neto_kg' => 400,
            'calibre' => '48',
            'presentacion' => 'Caja 48',
            'status' => 'en_almacen',
        ], $overrides));

        DB::table('produccion_empaque')->where('id', $pallet->id)
            ->update(['created_at' => $creadoAt, 'updated_at' => $creadoAt]);

        return $pallet;
    }

    /** Renglón del desglose de un pallet (`produccion_empaque_detalles`). */
    private function entrada(
        ProduccionEmpaque $pallet,
        ?ProcesoEmpaque $proceso,
        int $numero,
        int $cajas,
        string $creadoAt,
        array $overrides = [],
    ): void {
        $detalle = $pallet->detalles()->create(array_merge([
            'numero_entrada' => $numero,
            'proceso_id' => $proceso?->id,
            'fecha_produccion' => '2026-12-07',
            'total_cajas' => $cajas,
        ], $overrides));

        DB::table('produccion_empaque_detalles')->where('id', $detalle->id)
            ->update(['created_at' => $creadoAt, 'updated_at' => $creadoAt]);
    }

    /** El proceso de la respuesta con ese id (de cualquier lote). */
    private function procesoDe($respuesta, ProcesoEmpaque $proceso): array
    {
        $procesos = array_merge([], ...array_column($respuesta->json('data.lotes'), 'procesos'));

        return array_column($procesos, null, 'id')[$proceso->id];
    }

    private function consultar(?string $hora = '2026-12-07 10:25:00')
    {
        $this->travelTo(Carbon::parse($hora));

        return $this->getJson(self::URL.'?temporada_id='.$this->temporadaBins->id)->assertOk();
    }

    private function procesoDeHace30Dias(): ProcesoEmpaque
    {
        $this->travelTo(Carbon::parse('2026-11-07 10:00:00'));
        $proceso = $this->crearProcesoBins();
        $this->travelTo(Carbon::parse('2026-12-07 10:00:00'));

        return $proceso;
    }

    public function test_proceso_con_pallet_reciente_sale_con_sus_pallets(): void
    {
        $proceso = $this->crearProcesoBins(16);
        $this->pallet($proceso, '2026-12-07 10:16:00');
        $ultimo = $this->pallet($proceso, '2026-12-07 10:23:00');

        $r = $this->consultar();

        $r->assertJsonPath('success', true);
        $r->assertJsonPath('data.umbral_linea_min', 45);
        $r->assertJsonPath('data.ventana_horas', 24);
        $this->assertStringContainsString('2026-12-07T10:25:00', $r->json('data.generado_at'));
        $r->assertJsonCount(1, 'data.lotes');
        $r->assertJsonPath('data.lotes.0.lote_id', $this->lote->id);
        $r->assertJsonPath('data.lotes.0.lote_nombre', 'Lote 1');
        $r->assertJsonCount(1, 'data.lotes.0.procesos');

        $p = 'data.lotes.0.procesos.0.';
        $r->assertJsonPath($p.'id', $proceso->id);
        $r->assertJsonPath($p.'folio', $proceso->folio_proceso);
        $r->assertJsonPath($p.'status', 'en_proceso');
        $r->assertJsonPath($p.'empaque', ['id' => $this->entity->id, 'nombre' => 'Empaque Principal']);
        $r->assertJsonPath($p.'etapa', null);
        $r->assertJsonPath($p.'cantidad', 16);
        $r->assertJsonPath($p.'unidad', 'Bin de campo');
        $r->assertJsonPath($p.'peso_kg', 6400);
        $this->assertStringContainsString('2026-12-07T10:00:00', $r->json($p.'entrada_at'));
        $this->assertStringContainsString('T10:23:00', $r->json($p.'ultimo_pallet_at'));
        $r->assertJsonPath($p.'pallets_total', 2);
        $r->assertJsonPath($p.'cajas_total', 80);
        $r->assertJsonCount(2, $p.'pallets');
        $r->assertJsonPath($p.'pallets.0.numero_pallet', $ultimo->numero_pallet);
        $r->assertJsonPath($p.'pallets.0.cajas', 40);
        $r->assertJsonPath($p.'pallets.0.calibre', '48');
        $r->assertJsonPath($p.'pallets.0.presentacion', 'Caja 48');
        $this->assertStringContainsString('T10:23:00', $r->json($p.'pallets.0.creado_at'));
    }

    public function test_proceso_viejo_sin_movimiento_no_sale(): void
    {
        $this->procesoDeHace30Dias();

        $this->consultar()->assertJsonPath('data.lotes', []);
    }

    public function test_proceso_viejo_con_pallet_o_cambio_reciente_sale(): void
    {
        $conPallet = $this->procesoDeHace30Dias();
        $this->pallet($conPallet, '2026-12-07 09:00:00');
        $actualizado = $this->procesoDeHace30Dias();
        $actualizado->update(['observaciones' => 'Se volvió a mover']);

        $r = $this->consultar();

        $this->assertEqualsCanonicalizing(
            [$conPallet->id, $actualizado->id],
            array_column($r->json('data.lotes.0.procesos'), 'id'),
        );
    }

    public function test_proceso_de_anoche_sin_pallets_sale(): void
    {
        $this->travelTo(Carbon::parse('2026-12-06 22:00:00'));
        $proceso = $this->crearProcesoBins();

        $r = $this->consultar('2026-12-07 08:00:00');

        $r->assertJsonPath('data.lotes.0.procesos.0.id', $proceso->id);
        $r->assertJsonPath('data.lotes.0.procesos.0.ultimo_pallet_at', null);
        $r->assertJsonPath('data.lotes.0.procesos.0.pallets_total', 0);
        $r->assertJsonPath('data.lotes.0.procesos.0.cajas_total', 0);
        $r->assertJsonPath('data.lotes.0.procesos.0.pallets', []);
    }

    public function test_proceso_procesado_o_borrado_no_sale(): void
    {
        $this->crearProcesoBins()->update(['status' => 'procesado']);
        $this->crearProcesoBins()->delete();

        $this->consultar()->assertJsonPath('data.lotes', []);
    }

    public function test_proceso_sin_lote_o_de_otra_temporada_no_sale(): void
    {
        $this->crearProcesoBins()->update(['lote_id' => null]);
        $this->crearProcesoBins()->update(['temporada_id' => $this->temporada->id]);

        $this->consultar()->assertJsonPath('data.lotes', []);
    }

    public function test_lote_en_dos_empaques(): void
    {
        $otroEmpaque = Entity::create([
            'branch_id' => $this->entity->branch_id,
            'entity_type_id' => $this->entity->entity_type_id,
            'code' => 'EMP-002',
            'name' => 'Empaque Porvenir',
            'slug' => 'empaque-porvenir',
            'is_active' => true,
        ]);
        $this->crearProcesoBins();
        $this->crearProcesoBins()->update(['entity_id' => $otroEmpaque->id]);

        $r = $this->consultar();

        $r->assertJsonCount(1, 'data.lotes');
        $r->assertJsonCount(2, 'data.lotes.0.procesos');
        $this->assertEqualsCanonicalizing(
            [$this->entity->id, $otroEmpaque->id],
            array_column(array_column($r->json('data.lotes.0.procesos'), 'empaque'), 'id'),
        );
    }

    public function test_lotes_en_orden_de_nombre_y_con_su_etapa(): void
    {
        $primero = Lote::create([
            'zona_cultivo_id' => $this->zonaCultivo->id,
            'productor_id' => $this->productorPrincipal->id,
            'numero_lote' => 'L-000',
            'nombre' => 'Lote 0',
            'is_active' => true,
        ]);
        $etapa = Etapa::create(['lote_id' => $primero->id, 'nombre' => 'Etapa A', 'superficie' => 5]);
        $this->crearProcesoBins();
        $this->crearProcesoBins()->update(['lote_id' => $primero->id, 'etapa_id' => $etapa->id]);

        $r = $this->consultar();

        $this->assertSame(['Lote 0', 'Lote 1'], array_column($r->json('data.lotes'), 'lote_nombre'));
        $r->assertJsonPath('data.lotes.0.procesos.0.etapa', ['id' => $etapa->id, 'nombre' => 'Etapa A']);
    }

    public function test_pallet_borrado_no_cuenta(): void
    {
        $proceso = $this->crearProcesoBins();
        $this->pallet($proceso, '2026-12-07 10:10:00');
        $this->pallet($proceso, '2026-12-07 10:20:00')->delete();
        // Un pallet borrado tampoco cuenta como movimiento de un proceso viejo.
        $this->pallet($this->procesoDeHace30Dias(), '2026-12-07 09:00:00')->delete();

        $r = $this->consultar();

        $r->assertJsonCount(1, 'data.lotes.0.procesos');
        $r->assertJsonPath('data.lotes.0.procesos.0.pallets_total', 1);
        $r->assertJsonPath('data.lotes.0.procesos.0.cajas_total', 40);
        $r->assertJsonCount(1, 'data.lotes.0.procesos.0.pallets');
        $this->assertStringContainsString('T10:10:00', $r->json('data.lotes.0.procesos.0.ultimo_pallet_at'));
    }

    public function test_tope_de_50_pallets(): void
    {
        $proceso = $this->crearProcesoBins();
        for ($i = 0; $i < 55; $i++) {
            $this->pallet($proceso, sprintf('2026-12-07 09:%02d:00', $i), ['total_cajas' => 10]);
        }

        $r = $this->consultar();

        $r->assertJsonCount(50, 'data.lotes.0.procesos.0.pallets');
        $r->assertJsonPath('data.lotes.0.procesos.0.pallets_total', 55);
        $r->assertJsonPath('data.lotes.0.procesos.0.cajas_total', 550);
        $r->assertJsonPath('data.lotes.0.procesos.0.pallets.0.numero_pallet', 'P-055');
        $r->assertJsonPath('data.lotes.0.procesos.0.pallets.49.numero_pallet', 'P-006');
    }

    public function test_pallet_mixto_se_reparte_por_su_desglose(): void
    {
        $a = $this->crearProcesoBins();
        $b = $this->crearProcesoBins();
        // Mixto sin proceso en la cabecera, como los que crea «mixtear colas».
        $mixto = $this->pallet($a, '2026-12-07 10:20:00', [
            'proceso_id' => null, 'total_cajas' => 45, 'calibre' => null, 'presentacion' => 'Cabecera',
        ]);
        $this->entrada($mixto, $a, 1, 19, '2026-12-07 10:20:00', ['calibre' => '36', 'presentacion' => 'Caja 36']);
        $this->entrada($mixto, $b, 2, 21, '2026-12-07 10:20:00');
        $this->entrada($mixto, $a, 3, 5, '2026-12-07 10:20:00', ['calibre' => '40', 'presentacion' => 'Caja 36']);

        $r = $this->consultar();

        $deA = $this->procesoDe($r, $a);
        $this->assertSame(1, $deA['pallets_total']);
        $this->assertSame(24, $deA['cajas_total']);
        $this->assertStringContainsString('T10:20:00', $deA['ultimo_pallet_at']);
        $this->assertCount(1, $deA['pallets']);
        $this->assertSame($mixto->numero_pallet, $deA['pallets'][0]['numero_pallet']);
        $this->assertSame(24, $deA['pallets'][0]['cajas']);
        $this->assertSame('36 / 40', $deA['pallets'][0]['calibre']);
        $this->assertSame('Caja 36', $deA['pallets'][0]['presentacion']);

        $deB = $this->procesoDe($r, $b);
        $this->assertSame(1, $deB['pallets_total']);
        $this->assertSame(21, $deB['cajas_total']);
        $this->assertSame(21, $deB['pallets'][0]['cajas']);
        // El renglón sin calibre ni presentación toma los del pallet.
        $this->assertNull($deB['pallets'][0]['calibre']);
        $this->assertSame('Cabecera', $deB['pallets'][0]['presentacion']);
    }

    public function test_entrada_agregada_a_una_cola_cuenta_a_su_hora_y_en_su_proceso(): void
    {
        $deLaCola = $this->procesoDeHace30Dias();
        $nuevo = $this->procesoDeHace30Dias();
        // Cola de hace dos días que hoy se completa con otro proceso: la entrada base (1)
        // se crea al completar, pero sus cajas son de cuando se armó el pallet.
        $cola = $this->pallet($deLaCola, '2026-12-05 09:00:00', ['total_cajas' => 40]);
        $this->entrada($cola, $deLaCola, 1, 10, '2026-12-07 10:10:00');
        $this->entrada($cola, $nuevo, 2, 30, '2026-12-07 10:10:00');

        $r = $this->consultar();

        $this->assertSame([$nuevo->id], array_column($r->json('data.lotes.0.procesos'), 'id'));
        $this->assertSame(30, $this->procesoDe($r, $nuevo)['cajas_total']);
        $this->assertStringContainsString('2026-12-07T10:10:00', $this->procesoDe($r, $nuevo)['ultimo_pallet_at']);

        $deLaCola->update(['observaciones' => 'Sigue abierto']);
        DB::table('proceso_empaque')->where('id', $deLaCola->id)->update(['updated_at' => '2026-12-07 10:00:00']);

        $r = $this->consultar();

        $this->assertSame(10, $this->procesoDe($r, $deLaCola)['cajas_total']);
        $this->assertStringContainsString('2026-12-05T09:00:00', $this->procesoDe($r, $deLaCola)['ultimo_pallet_at']);
    }

    public function test_pallet_con_desglose_borrado_o_entrada_sin_proceso_no_cuentan(): void
    {
        $proceso = $this->crearProcesoBins();
        $borrado = $this->pallet($proceso, '2026-12-07 10:20:00');
        $this->entrada($borrado, $proceso, 1, 40, '2026-12-07 10:20:00');
        $borrado->delete();
        // Con desglose manda el renglón: sin proceso no es de nadie, aunque la cabecera diga otra cosa.
        $sinProceso = $this->pallet($proceso, '2026-12-07 10:21:00');
        $this->entrada($sinProceso, null, 1, 40, '2026-12-07 10:21:00');

        $r = $this->consultar();

        $this->assertSame(0, $this->procesoDe($r, $proceso)['pallets_total']);
        $this->assertSame(0, $this->procesoDe($r, $proceso)['cajas_total']);
        $this->assertNull($this->procesoDe($r, $proceso)['ultimo_pallet_at']);
    }

    public function test_variedad_de_la_etapa_o_de_la_recepcion(): void
    {
        $morado = Variedad::create([
            'cultivo_id' => $this->cultivoElote->id,
            'nombre' => 'Elote morado',
            'user_id' => $this->actingUser->id,
        ]);
        $etapa = Etapa::create([
            'lote_id' => $this->lote->id, 'nombre' => 'Etapa A', 'superficie' => 5, 'variedad_id' => $morado->id,
        ]);
        $conEtapa = $this->crearProcesoBins();
        $conEtapa->update(['etapa_id' => $etapa->id]);
        $deRecepcion = $this->crearProcesoBins();
        $sinVariedad = $this->crearProcesoBins();
        $sinVariedad->update(['recepcion_id' => null]);

        $r = $this->consultar();

        $this->assertSame(['id' => $morado->id, 'nombre' => 'Elote morado'], $this->procesoDe($r, $conEtapa)['variedad']);
        $this->assertSame(
            ['id' => $this->variedadElote->id, 'nombre' => 'Elote blanco'],
            $this->procesoDe($r, $deRecepcion)['variedad'],
        );
        $this->assertNull($this->procesoDe($r, $sinVariedad)['variedad']);
    }

    public function test_valida_temporada(): void
    {
        $this->getJson(self::URL)->assertStatus(422)->assertJsonValidationErrors('temporada_id');
        $this->getJson(self::URL.'?temporada_id=999999')->assertStatus(422)->assertJsonValidationErrors('temporada_id');
    }
}
