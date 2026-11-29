<?php

namespace Tests\Feature\Abastecimiento;

use App\Models\Abastecimiento\EquivalenciaImportacion;
use App\Services\Abastecimiento\EquivalenciasImportacion;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesAbastecimientoFixtures;
use Tests\TestCase;

/** Equivalencias de nombres del Excel de recepción: tabla, clave normalizada y guardado por empresa. */
class EquivalenciasImportacionTest extends TestCase
{
    use RefreshDatabase;
    use CreatesAbastecimientoFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAbastecimiento();
    }

    private function guardar(int $empresaId, string $tipo, ?int $ambitoId, string $texto, int $destinoId): void
    {
        DB::transaction(fn () => app(EquivalenciasImportacion::class)
            ->guardar($empresaId, $tipo, $ambitoId, $texto, $destinoId, $this->captor->id));
    }

    private function cargar(int $empresaId): array
    {
        return app(EquivalenciasImportacion::class)->cargar($empresaId);
    }

    public function test_la_tabla_existe_con_unico_por_empresa_tipo_ambito_clave(): void
    {
        $this->assertTrue(Schema::hasTable('abs_equivalencias_importacion'));
        $this->assertTrue(Schema::hasColumns('abs_equivalencias_importacion', [
            'id', 'enterprise_id', 'tipo', 'ambito_id', 'ambito_clave', 'texto', 'clave', 'destino_id',
            'updated_by', 'created_at', 'updated_at',
        ]));
        $this->assertFalse(Schema::hasColumn('abs_equivalencias_importacion', 'deleted_at'));

        $fila = [
            'enterprise_id' => $this->sbp->id, 'tipo' => 'productor', 'ambito_id' => null,
            'texto' => 'Tavari', 'clave' => 'tavari', 'destino_id' => 1,
        ];
        DB::table('abs_equivalencias_importacion')->insert($fila);

        $this->expectException(QueryException::class);
        DB::table('abs_equivalencias_importacion')->insert($fila);
    }

    public function test_la_clave_junta_mayusculas_acentos_espacios_puntuacion_y_apostrofes(): void
    {
        $this->assertSame('grupo tavari sac', EquivalenciasImportacion::clave('  Grupo  Tavari S.A.C '));
        $this->assertSame("10's", EquivalenciasImportacion::clave('10´s'));
        $this->assertSame("10's", EquivalenciasImportacion::clave("10's"));
        $this->assertSame("48's", EquivalenciasImportacion::clave('48`s'));
        $this->assertSame("10's", EquivalenciasImportacion::clave('10’s'));
        $this->assertSame("10's", EquivalenciasImportacion::clave('10‘s'));
        $this->assertSame('12/4s', EquivalenciasImportacion::clave('12/4s'));
        $this->assertSame('mangoes|kent', EquivalenciasImportacion::clave('Mangoes').'|'.EquivalenciasImportacion::clave('Kent'));
        $this->assertSame('mangoes|kent', EquivalenciasImportacion::clave('Mangoes |Kent'));
        $this->assertSame('limon', EquivalenciasImportacion::clave('Limón'));
    }

    public function test_la_clave_se_recorta_a_150_sin_espacio_final(): void
    {
        $this->assertSame(str_repeat('a', 150), EquivalenciasImportacion::clave(str_repeat('A', 200)));
        $this->assertSame(str_repeat('a', 149), EquivalenciasImportacion::clave(str_repeat('a', 149).' bbb'));
    }

    public function test_guardar_crea_y_luego_sobrescribe_sin_duplicar(): void
    {
        $this->guardar($this->sbp->id, 'calibre', 31, '10´s', 101);
        $this->guardar($this->sbp->id, 'calibre', 31, "10's", 102);

        $this->assertSame(1, EquivalenciaImportacion::count());
        $fila = EquivalenciaImportacion::firstOrFail();
        $this->assertSame(102, $fila->destino_id);
        $this->assertSame("10's", $fila->texto);
        $this->assertSame("10's", $fila->clave);
        $this->assertSame(31, $fila->ambito_id);
        $this->assertSame($this->captor->id, $fila->updated_by);
        $this->assertSame(102, $this->cargar($this->sbp->id)['calibre'][31]["10's"]);
    }

    public function test_guardar_sin_ambito_sobrescribe_sin_duplicar(): void
    {
        $this->guardar($this->sbp->id, 'variedad', null, 'Mangoes|Kent', 7);
        $this->guardar($this->sbp->id, 'variedad', null, 'MANGOES | Kent', 8);

        $this->assertSame(1, EquivalenciaImportacion::count());
        $this->assertSame('MANGOES | Kent', EquivalenciaImportacion::firstOrFail()->texto);
        $this->assertSame(['mangoes|kent' => 8], $this->cargar($this->sbp->id)['variedad']);
    }

    public function test_el_texto_largo_se_recorta_a_150(): void
    {
        $this->guardar($this->sbp->id, 'productor', null, str_repeat('Ñ', 200), 5);

        $this->assertSame(str_repeat('Ñ', 150), EquivalenciaImportacion::firstOrFail()->texto);
    }

    public function test_es_por_empresa_y_por_ambito(): void
    {
        $this->guardar($this->sbp->id, 'calibre', 31, "10's", 101);
        $this->guardar($this->sbp->id, 'calibre', 32, "10's", 201);
        $this->guardar($this->otra->id, 'calibre', 31, "10's", 301);

        $this->assertSame(3, EquivalenciaImportacion::count());
        $this->assertSame(
            [31 => ["10's" => 101], 32 => ["10's" => 201]],
            $this->cargar($this->sbp->id)['calibre'],
        );
        $this->assertSame([31 => ["10's" => 301]], $this->cargar($this->otra->id)['calibre']);
    }

    public function test_productor_y_variedad_sin_ambito_no_chocan_entre_si(): void
    {
        $this->guardar($this->sbp->id, 'productor', null, 'X', 5);
        $this->guardar($this->sbp->id, 'variedad', null, 'X', 9);

        $this->assertSame(2, EquivalenciaImportacion::count());
        $this->assertSame(
            ['productor' => ['x' => 5], 'variedad' => ['x' => 9], 'calibre' => []],
            $this->cargar($this->sbp->id),
        );
    }

    public function test_cargar_hace_una_sola_consulta(): void
    {
        $this->guardar($this->sbp->id, 'productor', null, 'X', 5);
        $this->guardar($this->sbp->id, 'calibre', 31, "10's", 101);

        DB::enableQueryLog();
        $this->cargar($this->sbp->id);

        $this->assertCount(1, DB::getQueryLog());
    }
}
