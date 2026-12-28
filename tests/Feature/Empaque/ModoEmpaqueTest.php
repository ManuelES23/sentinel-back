<?php

namespace Tests\Feature\Empaque;

use App\Models\Cultivo;
use App\Models\Entity;
use App\Models\RecepcionEmpaque;
use App\Models\Temporada;
use App\Models\TipoCarga;
use App\Support\Empaque\ModoEmpaque;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesEloteBinsFixtures;
use Tests\TestCase;

/** En qué unidad se cuenta lo que recibe el empaque (bins, cajas de campo o kilos). */
class ModoEmpaqueTest extends TestCase
{
    use CreatesEloteBinsFixtures;
    use RefreshDatabase;

    private int $contadorModo = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpEloteBinsFixtures();
    }

    private function tipo(string $nombre, float $pesoKg): TipoCarga
    {
        return TipoCarga::create([
            'cultivo_id' => $this->cultivo->id,
            'nombre' => $nombre,
            'peso_estimado_kg' => $pesoKg,
            'is_active' => true,
        ]);
    }

    private function recibir(TipoCarga $tipo, ?Entity $empaque = null, ?Temporada $temporada = null): RecepcionEmpaque
    {
        $n = ++$this->contadorModo;

        return RecepcionEmpaque::create([
            'temporada_id' => ($temporada ?? $this->temporada)->id,
            'entity_id' => ($empaque ?? $this->entity)->id,
            'folio_recepcion' => "REC-MODO-{$n}",
            'fecha_recepcion' => '2026-02-01',
            'productor_id' => $this->productorPrincipal->id,
            'lote_id' => $this->lote->id,
            'variedad_id' => $this->variedad->id,
            'tipo_carga_id' => $tipo->id,
            'cantidad_recibida' => 10,
            'peso_recibido_kg' => 100,
            'status' => 'recibida',
        ]);
    }

    public function test_temporada_que_opera_en_bins(): void
    {
        $this->recibir($this->tipoCarga, null, $this->temporadaBins);

        self::assertSame(ModoEmpaque::BINS, ModoEmpaque::de($this->temporadaBins, null));
    }

    public function test_tipo_bin_sin_interruptor(): void
    {
        $this->recibir($this->tipo('Bin', 290));

        self::assertSame(ModoEmpaque::BINS, ModoEmpaque::de($this->temporada, null));
    }

    public function test_tipo_de_un_kilo_se_cuenta_en_kilos(): void
    {
        $this->recibir($this->tipo('KG', 1));

        self::assertSame(ModoEmpaque::KILOS, ModoEmpaque::de($this->temporada, null));
    }

    public function test_cualquier_otro_tipo_son_cajas_de_campo(): void
    {
        $this->recibir($this->tipoCarga);

        self::assertSame(ModoEmpaque::CAJAS_CAMPO, ModoEmpaque::de($this->temporada, null));
    }

    public function test_manda_el_tipo_con_mas_recepciones(): void
    {
        $kg = $this->tipo('KG', 1);
        $this->recibir($kg);
        $this->recibir($this->tipoCarga);
        $this->recibir($this->tipoCarga);

        self::assertSame(ModoEmpaque::CAJAS_CAMPO, ModoEmpaque::de($this->temporada, null));
    }

    public function test_las_recepciones_borradas_no_cuentan(): void
    {
        $kg = $this->tipo('KG', 1);
        $this->recibir($kg);
        $this->recibir($this->tipoCarga)->delete();
        $this->recibir($this->tipoCarga)->delete();

        self::assertSame(ModoEmpaque::KILOS, ModoEmpaque::de($this->temporada, null));
    }

    public function test_sin_recepciones_decide_el_cultivo(): void
    {
        self::assertSame(ModoEmpaque::CAJAS_CAMPO, ModoEmpaque::de($this->temporada, null));

        $elote = Temporada::create([
            'cultivo_id' => Cultivo::where('nombre', 'Elote')->value('id'),
            'nombre' => 'Elote Bajío 2026',
            'locacion' => 'Bajío',
            'folio_temporada' => 'ELO-002',
            'año_inicio' => 2026,
            'año_fin' => 2026,
            'fecha_inicio' => '2026-01-01',
            'fecha_fin' => '2026-06-30',
            'user_id' => $this->actingUser->id,
        ]);

        self::assertSame(ModoEmpaque::BINS, ModoEmpaque::de($elote, null));
    }

    public function test_con_empaque_elegido_solo_cuentan_sus_recepciones(): void
    {
        $otro = Entity::create([
            'branch_id' => $this->entity->branch_id,
            'entity_type_id' => $this->entity->entity_type_id,
            'code' => 'EMP-002',
            'name' => 'Empaque Dos',
            'slug' => 'empaque-dos',
            'is_active' => true,
        ]);
        $this->recibir($this->tipoCarga);
        $this->recibir($this->tipoCarga);
        $this->recibir($this->tipo('KG', 1), $otro);

        self::assertSame(ModoEmpaque::KILOS, ModoEmpaque::de($this->temporada, $otro->id));
        self::assertSame(ModoEmpaque::CAJAS_CAMPO, ModoEmpaque::de($this->temporada, $this->entity->id));
    }
}
