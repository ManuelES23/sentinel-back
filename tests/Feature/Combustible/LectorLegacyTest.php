<?php

namespace Tests\Feature\Combustible;

use App\Services\Combustible\Legacy\LectorLegacy;
use App\Services\Combustible\Legacy\LectorLegacySqlServer;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Lector del historial viejo de combustible (plan 4, tarea 4). Solo SELECT, con datos inventados en SQLite. */
class LectorLegacyTest extends TestCase
{
    private const CONEXION = 'legacy_test';

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.'.self::CONEXION => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]]);
        DB::purge(self::CONEXION);

        $c = DB::connection(self::CONEXION);
        $c->statement('CREATE TABLE SEN_MYE_MOV_COMBUSTIBLE (ID integer primary key, TIPO_MOVIMIENTO text, FECHA text, HORA text, ID_TANQUE integer, ID_MAQUINARIA integer, ID_OPERADOR integer, ID_LOTE integer, ID_ACTIVIDAD integer, LITROS real, OBSERVACIONES text, ACTIVO text, ORIGEN_SYNC text, ID_EXTERNO text)');
        $c->statement('CREATE TABLE SEN_INV_ACTIVOSFIJOS (ID integer primary key, CODIGO text, NOMBRE text)');
        $c->statement('CREATE TABLE SEN_GEN_LOTES (ID integer primary key, DESCRIPCION text)');
        $c->statement('CREATE TABLE SEN_MYE_OPERADORES (ID integer primary key, NOMBRE text, APELLIDO text)');
        $c->statement('CREATE TABLE SEN_GEN_ACTIVIDADESAGRICOLAS (ID integer primary key, NOMBRE text)');

        $c->table('SEN_INV_ACTIVOSFIJOS')->insert([
            ['ID' => 1, 'CODIGO' => 'TQ-01', 'NOMBRE' => 'Tanque del taller'],
            ['ID' => 2, 'CODIGO' => 'TR-77', 'NOMBRE' => 'Tractor 77'],
        ]);
        $c->table('SEN_GEN_LOTES')->insert(['ID' => 5, 'DESCRIPCION' => 'Lote Norte 3']);
        $c->table('SEN_MYE_OPERADORES')->insert([
            ['ID' => 9, 'NOMBRE' => 'Juan', 'APELLIDO' => 'Pérez'],
            ['ID' => 10, 'NOMBRE' => 'Ana', 'APELLIDO' => null],
        ]);
        $c->table('SEN_GEN_ACTIVIDADESAGRICOLAS')->insert(['ID' => 3, 'NOMBRE' => 'Barbecho']);
    }

    /** @param  array<string, mixed>  $extra */
    private function mov(int $id, array $extra = []): void
    {
        DB::connection(self::CONEXION)->table('SEN_MYE_MOV_COMBUSTIBLE')->insert($extra + [
            'ID' => $id,
            'TIPO_MOVIMIENTO' => 'DESPACHO',
            'FECHA' => '2026-03-10',
            'HORA' => '05:29:51.0000000',
            'ID_TANQUE' => 1,
            'ID_MAQUINARIA' => null,
            'ID_OPERADOR' => null,
            'ID_LOTE' => null,
            'ID_ACTIVIDAD' => null,
            'LITROS' => 100,
            'OBSERVACIONES' => null,
            'ACTIVO' => 'Si',
            'ORIGEN_SYNC' => null,
            'ID_EXTERNO' => null,
        ]);
    }

    private function lector(): LectorLegacy
    {
        return new LectorLegacySqlServer(self::CONEXION);
    }

    public function test_lee_solo_los_activos(): void
    {
        $this->mov(1);
        $this->mov(2, ['ACTIVO' => 'No']);

        $filas = $this->lector()->leer();

        $this->assertCount(1, $filas);
        $this->assertSame(1, $filas[0]['id']);
    }

    public function test_resuelve_todas_las_referencias_y_une_fecha_y_hora(): void
    {
        $this->mov(7, [
            'ID_MAQUINARIA' => 2, 'ID_LOTE' => 5, 'ID_OPERADOR' => 9, 'ID_ACTIVIDAD' => 3,
            'LITROS' => 85.5, 'OBSERVACIONES' => 'nota', 'ORIGEN_SYNC' => 'DISPENSADOR', 'ID_EXTERNO' => 'X-1',
        ]);

        $fila = $this->lector()->leer()[0];

        $this->assertSame([
            'id' => 7,
            'tipo' => 'DESPACHO',
            'fecha_hora' => '2026-03-10 05:29:51',
            'tanque_codigo' => 'TQ-01',
            'maquina_codigo' => 'TR-77',
            'maquina_nombre' => 'Tractor 77',
            'lote_id' => 5,
            'lote_nombre' => 'Lote Norte 3',
            'operador' => 'Juan Pérez',
            'actividad' => 'Barbecho',
            'litros' => 85.5,
            'observaciones' => 'nota',
            'origen_sync' => 'DISPENSADOR',
            'id_externo' => 'X-1',
        ], $fila);
    }

    public function test_sin_maquina_lote_operador_ni_actividad_vienen_nulos_y_origen_nulo_es_manual(): void
    {
        $this->mov(1, ['TIPO_MOVIMIENTO' => 'RELLENO']);

        $fila = $this->lector()->leer()[0];

        $this->assertSame('RELLENO', $fila['tipo']);
        $this->assertNull($fila['maquina_codigo']);
        $this->assertNull($fila['maquina_nombre']);
        $this->assertNull($fila['lote_id']);
        $this->assertNull($fila['lote_nombre']);
        $this->assertNull($fila['operador']);
        $this->assertNull($fila['actividad']);
        $this->assertNull($fila['observaciones']);
        $this->assertNull($fila['id_externo']);
        $this->assertSame('MANUAL', $fila['origen_sync']);
        $this->assertIsFloat($fila['litros']);
    }

    public function test_operador_sin_apellido_sale_recortado(): void
    {
        $this->mov(1, ['ID_OPERADOR' => 10]);

        $this->assertSame('Ana', $this->lector()->leer()[0]['operador']);
    }

    public function test_hora_con_otros_formatos_y_sin_hora(): void
    {
        $this->mov(1, ['HORA' => '07:05']);
        $this->mov(2, ['HORA' => null]);
        $this->mov(3, ['HORA' => '1900-01-01 18:30:00.000', 'FECHA' => '2026-03-10 00:00:00.000']);

        $horas = array_column($this->lector()->leer(), 'fecha_hora', 'id');

        $this->assertSame('2026-03-10 07:05:00', $horas[1]);
        $this->assertSame('2026-03-10 00:00:00', $horas[2]);
        $this->assertSame('2026-03-10 18:30:00', $horas[3]);
    }

    public function test_ordena_por_fecha_hora_e_id(): void
    {
        $this->mov(3, ['FECHA' => '2026-03-11', 'HORA' => '01:00:00.0000000']);
        $this->mov(1, ['FECHA' => '2026-03-10', 'HORA' => '09:00:00.0000000']);
        $this->mov(2, ['FECHA' => '2026-03-10', 'HORA' => '08:00:00.0000000']);
        $this->mov(4, ['FECHA' => '2026-03-10', 'HORA' => '08:00:00.0000000']);

        $this->assertSame([2, 4, 1, 3], array_column($this->lector()->leer(), 'id'));
    }

    public function test_el_lector_solo_ejecuta_selects(): void
    {
        $this->mov(1);
        $this->mov(2, ['ACTIVO' => 'No']);

        $consultas = [];
        DB::connection(self::CONEXION)->listen(function ($q) use (&$consultas) {
            $consultas[] = $q->sql;
        });

        $this->lector()->leer();

        $this->assertNotEmpty($consultas);
        foreach ($consultas as $sql) {
            $this->assertMatchesRegularExpression('/^\s*select\b/i', $sql);
            $this->assertDoesNotMatchRegularExpression('/\b(insert|update|delete|drop|alter|create|truncate)\b/i', $sql);
        }
        $this->assertSame(2, DB::connection(self::CONEXION)->table('SEN_MYE_MOV_COMBUSTIBLE')->count());
    }

    public function test_sin_argumento_toma_la_conexion_de_la_configuracion(): void
    {
        $this->mov(1);
        config(['combustible.legacy.conexion' => self::CONEXION]);

        $this->assertCount(1, (new LectorLegacySqlServer)->leer());
    }

    public function test_la_configuracion_declara_la_conexion_sin_valores_reales(): void
    {
        $this->assertSame('legacy_sqlsrv', config('combustible.legacy.conexion'));
        $this->assertSame('splendidfarms', config('combustible.legacy.empresa'));
        $this->assertSame('sqlsrv', config('database.connections.legacy_sqlsrv.driver'));
    }
}
