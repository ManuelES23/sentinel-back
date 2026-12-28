<?php

namespace Tests\Feature\Empaque;

use App\Models\EmbarqueEmpaque;
use App\Models\EmbarqueEmpaqueDetalle;
use App\Models\Entity;
use App\Models\ProduccionEmpaqueDetalle;
use App\Models\ProduccionEmpaque;
use App\Services\Empaque\PartesDePallets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesReporteEmpaqueFixtures;
use Tests\TestCase;

class PartesDePalletsTest extends TestCase
{
    use RefreshDatabase;
    use CreatesReporteEmpaqueFixtures;

    private int $folio = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReporteEmpaqueFixtures();
    }

    private function partes(): PartesDePallets
    {
        return PartesDePallets::deTemporada($this->temporada->id);
    }

    private function pallet(array $overrides = []): array
    {
        $r = $this->crearRecepcionConProduccion($this->productorPrincipal, 'P'.++$this->folio);
        $r['produccion']->update($overrides);

        return $r;
    }

    private function renglon(ProduccionEmpaque $pallet, int $numero, ?int $procesoId, int $cajas, array $extra = []): void
    {
        ProduccionEmpaqueDetalle::create(array_merge([
            'produccion_id' => $pallet->id,
            'numero_entrada' => $numero,
            'proceso_id' => $procesoId,
            'fecha_produccion' => '2026-02-02',
            'total_cajas' => $cajas,
        ], $extra));
    }

    private function embarcar(ProduccionEmpaque $pallet, int $cajas, array $embarque = [], array $detalle = []): EmbarqueEmpaque
    {
        $n = ++$this->folio;
        $e = EmbarqueEmpaque::create(array_merge([
            'temporada_id' => $this->temporada->id,
            'entity_id' => $this->entity->id,
            'folio_embarque' => "EMB-{$n}",
            'tipo_venta' => 'exportacion',
            'cliente' => 'Cliente',
            'fecha_embarque' => '2026-02-05',
            'status' => 'en_transito',
        ], $embarque));
        EmbarqueEmpaqueDetalle::create(array_merge([
            'embarque_id' => $e->id,
            'produccion_id' => $pallet->id,
            'cajas' => $cajas,
            'peso_kg' => $cajas * 10,
        ], $detalle));

        return $e;
    }

    private function otroEmpaque(): Entity
    {
        return Entity::create([
            'branch_id' => $this->entity->branch_id,
            'entity_type_id' => $this->entity->entity_type_id,
            'code' => 'EMP-002',
            'name' => 'Empaque B',
            'slug' => 'empaque-b',
            'is_active' => true,
        ]);
    }

    private function celdas(Collection $filas): array
    {
        return $filas->map(fn ($f) => [$f->presentacion, $f->calibre, $f->variedad, $f->productor, $f->cajas, $f->kg_catalogo, $f->kg])
            ->sort()->values()->all();
    }

    public function test_pallet_sin_renglones(): void
    {
        $this->pallet(['calibre' => '8 x 6', 'presentacion' => ' Caja  4 kg ', 'peso_bascula_kg' => 520]);

        $filas = $this->partes()->producidas(null, null, null);

        $this->assertCount(1, $filas);
        $f = $filas->first();
        $this->assertSame(50, $f->cajas);
        $this->assertSame('8×6', $f->calibre);
        $this->assertSame('Caja 4 kg', $f->presentacion);
        $this->assertSame('Ataulfo', $f->variedad);
        $this->assertSame($this->productorPrincipal->id, $f->productor_id);
        $this->assertSame('Juan Pérez', $f->productor);
        $this->assertSame('2026-02-02', $f->fecha);
        $this->assertSame(500.0, $f->kg_catalogo);
        $this->assertSame(520.0, $f->kg);
    }

    public function test_cola_completada_va_al_productor_de_cada_renglon(): void
    {
        $r = $this->crearRecepcionConProduccionMultiEntrada($this->productorPrincipal, 'M', $this->productorSecundario);
        $this->assertFalse((bool) $r['produccion']->fresh()->is_mixto);

        $filas = $this->partes()->producidas(null, null, null);

        $this->assertSame(
            [$this->productorPrincipal->id => 30, $this->productorSecundario->id => 20],
            $filas->groupBy('productor_id')->map->sum('cajas')->all(),
        );
        $this->assertEqualsCanonicalizing([300.0, 200.0], $filas->pluck('kg')->all());
    }

    public function test_renglones_que_suman_menos(): void
    {
        $r = $this->pallet(['calibre' => '9']);
        $this->renglon($r['produccion'], 1, $r['proceso']->id, 30, ['calibre' => '7']);

        $filas = $this->partes()->producidas(null, null, null);

        $this->assertSame(['7' => 30, '9' => 20], $filas->pluck('cajas', 'calibre')->all());
    }

    public function test_renglones_que_suman_mas(): void
    {
        $r = $this->pallet();
        $this->renglon($r['produccion'], 1, $r['proceso']->id, 40, ['calibre' => '7']);
        $this->renglon($r['produccion'], 2, $r['proceso']->id, 40, ['calibre' => '9']);

        $filas = $this->partes()->producidas(null, null, null);

        $this->assertSame([25, 25], $filas->pluck('cajas')->all());
    }

    public function test_el_peso_de_catalogo_sale_del_renglon(): void
    {
        // 50 cajas: 30 de 4 kg y 20 de 10 kg.
        $r = $this->pallet(['peso_neto_kg' => 320, 'en_cuarto_frio' => true]);
        $this->renglon($r['produccion'], 1, $r['proceso']->id, 30, ['presentacion' => 'Caja 4 kg', 'peso_neto_kg' => 120]);
        $this->renglon($r['produccion'], 2, $r['proceso']->id, 20, ['presentacion' => 'Caja 10 kg', 'peso_neto_kg' => 200]);
        $porPresentacion = fn (Collection $filas) => $filas->pluck('kg_catalogo', 'presentacion')->all();

        $p = $this->partes();
        $this->assertSame(['Caja 4 kg' => 120.0, 'Caja 10 kg' => 200.0], $porPresentacion($p->producidas(null, null, null)));
        $this->assertSame(['Caja 4 kg' => 120.0, 'Caja 10 kg' => 200.0], $porPresentacion($p->cuartoFrio(null)));

        // Media carga: cada caja conserva el peso de su renglón.
        $this->embarcar($r['produccion'], 25);
        $this->assertSame(
            ['Caja 4 kg' => 60.0, 'Caja 10 kg' => 100.0],
            $porPresentacion($this->partes()->embarcadas(null, null, null)),
        );
    }

    public function test_el_peso_del_pallet_cubre_lo_que_no_trae_renglon_con_peso(): void
    {
        $r = $this->pallet(['peso_neto_kg' => 500]);
        $this->renglon($r['produccion'], 1, $r['proceso']->id, 20, ['calibre' => '7', 'peso_neto_kg' => 80]);
        $this->renglon($r['produccion'], 2, $r['proceso']->id, 10, ['calibre' => '8']);

        $filas = $this->partes()->producidas(null, null, null);

        // El renglón sin peso y las 20 cajas sin renglón toman el promedio del pallet (10 kg).
        $this->assertSame([80.0, 100.0, 200.0], $filas->pluck('kg_catalogo')->all());
    }

    public function test_renglones_que_suman_mas_conservan_su_peso_por_caja(): void
    {
        $r = $this->pallet();
        $this->renglon($r['produccion'], 1, $r['proceso']->id, 40, ['calibre' => '7', 'peso_neto_kg' => 160]);
        $this->renglon($r['produccion'], 2, $r['proceso']->id, 40, ['calibre' => '9', 'peso_neto_kg' => 400]);

        $filas = $this->partes()->producidas(null, null, null);

        $this->assertSame([100.0, 250.0], $filas->pluck('kg_catalogo')->all());
    }

    public function test_cola_y_borrado_no_cuentan(): void
    {
        $this->pallet(['is_cola' => true, 'en_cuarto_frio' => true]);
        $this->pallet(['en_cuarto_frio' => true])['produccion']->delete();

        $this->assertCount(0, $this->partes()->producidas(null, null, null));
        $this->assertCount(0, $this->partes()->cuartoFrio(null));
    }

    public function test_periodo_y_cuarto_frio(): void
    {
        $this->pallet(['fecha_produccion' => '2026-02-02', 'en_cuarto_frio' => true]);
        $this->pallet(['fecha_produccion' => '2026-02-03', 'en_cuarto_frio' => true, 'status' => 'embarcado']);
        $this->pallet(['fecha_produccion' => '2026-02-04', 'en_cuarto_frio' => false]);

        $p = $this->partes();

        $this->assertSame(['2026-02-03'], $p->producidas(null, '2026-02-03', '2026-02-03')->pluck('fecha')->all());
        $this->assertSame(['2026-02-02'], $p->cuartoFrio(null)->pluck('fecha')->all());
    }

    public function test_mixto_reparte_igual_en_las_tres_medidas(): void
    {
        $r = $this->crearRecepcionConProduccionMultiEntrada($this->productorPrincipal, 'M', $this->productorSecundario);
        $pallet = $r['produccion'];
        $pallet->update(['is_mixto' => true, 'en_cuarto_frio' => true, 'calibre' => '8', 'presentacion' => 'Caja']);
        ProduccionEmpaqueDetalle::where('numero_entrada', 2)->update(['calibre' => '10']);

        $producidas = $this->celdas($this->partes()->producidas(null, null, null));
        $cuarto = $this->celdas($this->partes()->cuartoFrio(null));
        $this->assertSame($producidas, $cuarto);

        // El detalle del embarque trae un solo calibre: no se usa.
        $e = $this->embarcar($pallet, 50, ['tipo_venta' => 'nacional'], ['calibre' => '8']);
        $pallet->update(['status' => 'embarcado']);

        $embarcadas = $this->partes()->embarcadas(null, null, null);
        $this->assertSame($cuarto, $this->celdas($embarcadas));
        $this->assertSame(['2026-02-05', '2026-02-05'], $embarcadas->pluck('fecha')->all());
        $this->assertSame([$e->id, $e->id], $embarcadas->pluck('embarque_id')->all());
        $this->assertSame(['nacional', 'nacional'], $embarcadas->pluck('destino')->all());
        $this->assertCount(0, $this->partes()->embarcadas(null, '2026-02-06', null));
    }

    public function test_embarcado_en_otro_empaque(): void
    {
        $r = $this->pallet();
        $b = $this->otroEmpaque();
        $this->embarcar($r['produccion'], 50, [], ['entity_id' => $b->id]);

        $p = $this->partes();

        $this->assertSame(50, $p->embarcadas($b->id, null, null)->sum('cajas'));
        $this->assertSame('exportacion', $p->embarcadas($b->id, null, null)->first()->destino);
        $this->assertSame(0, $p->embarcadas($this->entity->id, null, null)->sum('cajas'));
        $this->assertSame(0, $p->producidas($b->id, null, null)->sum('cajas'));
        $this->assertSame(50, $p->producidas($this->entity->id, null, null)->sum('cajas'));
    }

    public function test_embarque_cancelado_o_borrado_no_cuenta(): void
    {
        $r = $this->pallet();
        $this->embarcar($r['produccion'], 20, ['status' => 'cancelado']);
        $this->embarcar($r['produccion'], 30)->delete();

        $this->assertCount(0, $this->partes()->embarcadas(null, null, null));
    }

    public function test_embarcado_sin_pallet_conserva_cajas(): void
    {
        $r = $this->pallet(['calibre' => '6']);
        $this->embarcar($r['produccion'], 50, [], [
            'calibre' => '8 x 6', 'presentacion' => 'Caja', 'variedad' => 'Kent', 'productor' => 'Rancho X',
            'peso_bascula_kg' => 510,
        ]);
        $r['produccion']->delete();

        $filas = $this->partes()->embarcadas(null, null, null);

        $this->assertCount(1, $filas);
        $f = $filas->first();
        $this->assertSame([50, '8×6', 'Caja', 'Kent', 'Rancho X', null, 500.0, 510.0],
            [$f->cajas, $f->calibre, $f->presentacion, $f->variedad, $f->productor, $f->productor_id, $f->kg_catalogo, $f->kg]);
    }

    public function test_proceso_borrado_es_sin_productor(): void
    {
        $r = $this->pallet(['variedad_id' => null]);
        $r['proceso']->delete();

        $f = $this->partes()->producidas(null, null, null)->first();

        $this->assertSame(50, $f->cajas);
        $this->assertNull($f->productor_id);
        $this->assertSame('Sin productor', $f->productor);
        $this->assertSame('Sin variedad', $f->variedad);
    }

    public function test_variedad_vacia_toma_la_de_la_recepcion(): void
    {
        $this->pallet(['variedad_id' => null]);

        $this->assertSame('Ataulfo', $this->partes()->producidas(null, null, null)->first()->variedad);
    }

    public function test_no_consulta_por_pallet(): void
    {
        $contar = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $p = $this->partes();
            $p->producidas(null, null, null);
            $p->cuartoFrio(null);
            $p->embarcadas(null, null, null);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->embarcar($this->pallet()['produccion'], 50);
        $una = $contar();
        $this->embarcar($this->pallet()['produccion'], 50);
        $this->embarcar($this->pallet()['produccion'], 50);

        $this->assertSame($una, $contar());
    }
}
