<?php

namespace Tests\Feature\Combustible;

use App\Models\Combustible\CombustibleMovimiento;
use App\Models\Combustible\CombustibleSincronizacion;
use App\Models\Combustible\CombustibleVinculoDispensador;
use App\Models\CosteoAgricola;
use App\Models\Enterprise;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesCombustibleFixtures;
use Tests\TestCase;

class EsquemaDispensadorTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCombustibleFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCombustibleFixtures();
    }

    private function vinculo(int $empresaId, string $tipo, string $clave): CombustibleVinculoDispensador
    {
        return CombustibleVinculoDispensador::create([
            'enterprise_id' => $empresaId, 'tipo' => $tipo, 'clave_externa' => $clave,
            'nombre_externo' => 'Externo ' . $clave, 'created_by' => $this->usuario->id,
        ]);
    }

    public function test_crea_las_tablas_y_columnas_del_dispensador(): void
    {
        $this->assertTrue(Schema::hasColumns('combustible_vinculos_dispensador', [
            'enterprise_id', 'tipo', 'clave_externa', 'nombre_externo', 'fixed_asset_id',
            'combustible_tanque_id', 'lote_id', 'es_todos', 'created_by',
        ]));
        $this->assertTrue(Schema::hasColumns('combustible_sincronizaciones', [
            'enterprise_id', 'origen', 'user_id', 'desde', 'hasta', 'estado', 'nuevas', 'duplicadas',
            'por_revisar', 'errores', 'mensaje', 'detalle', 'started_at', 'finished_at',
        ]));
        $this->assertTrue(Schema::hasColumns('combustible_movimientos', ['vehiculo_clave', 'lote_externo']));
    }

    public function test_la_migracion_se_revierte_y_se_vuelve_a_aplicar(): void
    {
        $migracion = require __DIR__ . '/../../../database/migrations/2026_12_19_100000_create_combustible_dispensador_tables.php';

        $migracion->down();
        $this->assertFalse(Schema::hasTable('combustible_vinculos_dispensador'));
        $this->assertFalse(Schema::hasTable('combustible_sincronizaciones'));
        $this->assertFalse(Schema::hasColumn('combustible_movimientos', 'vehiculo_clave'));
        $this->assertFalse(Schema::hasColumn('combustible_movimientos', 'lote_externo'));

        $migracion->up();
        $migracion->up(); // idempotente
        $this->assertTrue(Schema::hasTable('combustible_vinculos_dispensador'));
        $this->assertTrue(Schema::hasColumns('combustible_movimientos', ['vehiculo_clave', 'lote_externo']));
    }

    public function test_vinculo_unico_por_empresa_tipo_y_clave(): void
    {
        $this->vinculo($this->empresa->id, CombustibleVinculoDispensador::TIPO_VEHICULO, '15');

        // Mismo tipo y clave en otra empresa sí entra; mismo tipo con otra clave o distinto tipo también.
        $otra = Enterprise::create(['name' => 'Otra', 'slug' => 'otra', 'description' => 'x', 'is_active' => true]);
        $this->vinculo($otra->id, CombustibleVinculoDispensador::TIPO_VEHICULO, '15');
        $this->vinculo($this->empresa->id, CombustibleVinculoDispensador::TIPO_LOTE, '15');
        $this->assertSame(3, CombustibleVinculoDispensador::count());

        $this->expectException(QueryException::class);
        $this->vinculo($this->empresa->id, CombustibleVinculoDispensador::TIPO_VEHICULO, '15');
    }

    public function test_vinculo_liga_maquina_tanque_y_lote(): void
    {
        $v = CombustibleVinculoDispensador::create([
            'enterprise_id' => $this->empresa->id, 'tipo' => 'vehiculo', 'clave_externa' => '20',
            'fixed_asset_id' => $this->tractor->id, 'combustible_tanque_id' => $this->movil->id,
            'lote_id' => $this->lote->id, 'es_todos' => true,
        ]);

        $v = $v->fresh();
        $this->assertSame($this->tractor->id, $v->maquina->id);
        $this->assertSame($this->movil->id, $v->tanque->id);
        $this->assertSame($this->lote->id, $v->lote->id);
        $this->assertTrue($v->es_todos);
    }

    public function test_sincronizacion_guarda_contadores_y_detalle(): void
    {
        $s = CombustibleSincronizacion::create([
            'enterprise_id' => $this->empresa->id, 'origen' => 'manual', 'user_id' => $this->usuario->id,
            'desde' => '2026-02-01 00:00:00', 'hasta' => '2026-02-08 00:00:00', 'estado' => 'ok',
            'detalle' => [['id_externo' => 'T-1', 'mensaje' => 'x']], 'started_at' => '2026-02-08 10:00:00',
        ])->fresh();

        $this->assertSame([0, 0, 0, 0], [$s->nuevas, $s->duplicadas, $s->por_revisar, $s->errores]);
        $this->assertSame('T-1', $s->detalle[0]['id_externo']);
        $this->assertNull($s->finished_at);
    }

    public function test_despacho_con_motivo_nace_por_revisar_y_no_se_costea(): void
    {
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 20000);

        $mov = $this->despachar($this->taller, '2026-02-02 08:00', 40, [
            'lote_id' => $this->lote->id,
            'motivo_revision' => CombustibleMovimiento::MOTIVO_VEHICULO_SIN_LIGAR,
            'vehiculo_clave' => '15',
            'lote_externo' => 'lote 1',
            'origen' => CombustibleMovimiento::ORIGEN_DISPENSADOR,
            'id_externo' => 'T-100',
        ]);

        $this->assertSame(CombustibleMovimiento::ESTADO_POR_REVISAR, $mov->estado);
        $this->assertSame('vehiculo_sin_ligar', $mov->motivo_revision);
        $this->assertSame('15', $mov->vehiculo_clave);
        $this->assertSame('lote 1', $mov->lote_externo);
        $this->assertSame(0, CosteoAgricola::where('fuente_id', $mov->id)->count());
        $this->assertSame(0, CosteoAgricola::where('tipo_fuente', 'combustible')->count());
        $this->assertEqualsWithDelta(960.0, (float) $this->taller->fresh()->existencia_litros, 0.0005);
    }

    public function test_despacho_sin_motivo_sigue_costeandose(): void
    {
        $this->rellenar($this->taller, '2026-02-01 08:00', 1000, 20000);
        $mov = $this->despachar($this->taller, '2026-02-02 08:00', 40, ['lote_id' => $this->lote->id]);

        $this->assertSame(CombustibleMovimiento::ESTADO_VIGENTE, $mov->estado);
        $this->assertNull($mov->motivo_revision);
        $this->assertSame(1, CosteoAgricola::where('fuente_id', $mov->id)->count());
    }

    public function test_configuracion_del_dispensador_tiene_valores_por_omision_seguros(): void
    {
        $c = config('combustible.dispensador');
        foreach (['url', 'token', 'tanque_id', 'habilitado', 'margen_dias', 'dias_iniciales', 'ventana_dias', 'reintento_ms'] as $k) {
            $this->assertArrayHasKey($k, $c);
        }
        $this->assertFalse($c['habilitado']);
        $this->assertSame([2, 7, 7, 2000], [$c['margen_dias'], $c['dias_iniciales'], $c['ventana_dias'], $c['reintento_ms']]);
    }
}
