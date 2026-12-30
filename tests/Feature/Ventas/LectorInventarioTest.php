<?php

namespace Tests\Feature\Ventas;

use App\Services\Abcsoft\InventarioService;
use App\Services\Abcsoft\LectorInventarioSqlServer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Existencias de ABCSoft (diseño 2026-12-29-canagro-inventario). Solo SELECT, con datos inventados en SQLite. */
class LectorInventarioTest extends TestCase
{
    private const CONEXION = 'abcsoft_test';

    private int $folio = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-29 20:00', 'America/Mazatlan'));

        config(['database.connections.'.self::CONEXION => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge(self::CONEXION);
        $c = DB::connection(self::CONEXION);
        foreach (['INV_ENTRADASDETALLE', 'INV_SALIDASDETALLE'] as $t) {
            $c->statement("CREATE TABLE {$t} (IDEMPRESA integer, TIPOMOVIMIENTO text, FOLIO integer, IDALMACEN integer, FECHA text, IDPRODUCTO text, CANTIDAD real, ESTATUS text)");
        }
        $c->statement('CREATE TABLE INV_PRODUCTOS (IDEMPRESA integer, ID text, DESCRIPCION text, IDLINEA integer, IDMARCA integer)');
        $c->statement('CREATE TABLE INV_MARCAS (IDEMPRESA integer, ID integer, DESCRIPCION text)');
        $c->statement('CREATE TABLE INV_LINEAS (IDEMPRESA integer, ID integer, DESCRIPCION text)');
        $c->statement('CREATE TABLE INV_ALMACENES (IDEMPRESA integer, ID integer, NOMBRE text)');
        $c->statement('CREATE TABLE INV_PRESENTACIONESPRODUCTOS (IDEMPRESA integer, IDPRODUCTO text, ID integer, UNIDAD1 text, IDUNIDADMEDIDA1 text)');
        $c->table('INV_LINEAS')->insert([['IDEMPRESA' => 2, 'ID' => 5, 'DESCRIPCION' => 'HERBICIDAS'], ['IDEMPRESA' => 1, 'ID' => 5, 'DESCRIPCION' => 'Otra']]);
        $c->table('INV_MARCAS')->insert([['IDEMPRESA' => 2, 'ID' => 7, 'DESCRIPCION' => 'SYNGENTA '], ['IDEMPRESA' => 1, 'ID' => 7, 'DESCRIPCION' => 'Otra']]);
        $c->table('INV_ALMACENES')->insert([['IDEMPRESA' => 2, 'ID' => 1, 'NOMBRE' => 'Almacen General '], ['IDEMPRESA' => 2, 'ID' => 10, 'NOMBRE' => 'Almacen AARFS'], ['IDEMPRESA' => 1, 'ID' => 1, 'NOMBRE' => 'De otra empresa']]);
        foreach (['A1' => ['Herbicida ', 'Litros'], 'B 2/%' => ['Semilla', 'null]'], 'C3' => ['Cinta', 'LITRO'], 'NOTACREDITO' => ['Nota de crédito', 'Piezas']] as $id => [$nombre, $unidad]) {
            $c->table('INV_PRODUCTOS')->insert([['IDEMPRESA' => 2, 'ID' => $id, 'DESCRIPCION' => $nombre, 'IDLINEA' => 5, 'IDMARCA' => $id === 'A1' ? 7 : 99], ['IDEMPRESA' => 1, 'ID' => $id, 'DESCRIPCION' => 'De otra empresa', 'IDLINEA' => 5, 'IDMARCA' => 7]]);
            $c->table('INV_PRESENTACIONESPRODUCTOS')->insert(['IDEMPRESA' => 2, 'IDPRODUCTO' => $id, 'ID' => 1, 'UNIDAD1' => $unidad, 'IDUNIDADMEDIDA1' => $id === 'C3' ? 'LTS' : 'PZA']);
        }
    }

    /** @param array<string, mixed> $extra */
    private function entra(float $cantidad, string $fecha = '2026-11-01', array $extra = []): void
    {
        $this->mueve('INV_ENTRADASDETALLE', $cantidad, $fecha, $extra + ['TIPOMOVIMIENTO' => 'EC']);
    }

    /** @param array<string, mixed> $extra */
    private function sale(float $cantidad, string $fecha = '2026-11-15', array $extra = []): void
    {
        $this->mueve('INV_SALIDASDETALLE', $cantidad, $fecha, $extra + ['TIPOMOVIMIENTO' => 'RM']);
    }

    /** @param array<string, mixed> $extra */
    private function mueve(string $tabla, float $cantidad, string $fecha, array $extra): void
    {
        DB::connection(self::CONEXION)->table($tabla)->insert($extra + ['IDEMPRESA' => 2, 'FOLIO' => ++$this->folio, 'IDALMACEN' => 1, 'FECHA' => "{$fecha}T00:00:00", 'IDPRODUCTO' => 'A1', 'CANTIDAD' => $cantidad, 'ESTATUS' => 'Activo']);
    }

    private function servicio(): InventarioService
    {
        return new InventarioService(new LectorInventarioSqlServer(self::CONEXION));
    }

    public function test_existencia_es_lo_que_entro_menos_lo_que_salio(): void
    {
        $this->entra(100);
        $this->entra(20.5);
        $this->sale(30.25);
        $this->entra(500, extra: ['ESTATUS' => 'Cancelado']);
        $this->sale(500, extra: ['ESTATUS' => 'Cancelado']);
        $this->entra(500, extra: ['IDEMPRESA' => 1]);

        $r = $this->servicio()->resumen(2);

        $this->assertSame('2026-12-29', $r['hoy']);
        $this->assertSame([['id' => 1, 'nombre' => 'Almacen General']], $r['almacenes']);
        $this->assertSame([['id' => 'A1', 'nombre' => 'Herbicida', 'linea' => 'HERBICIDAS', 'marca' => 'SYNGENTA', 'unidad' => 'Litros', 'ultima_venta' => '2026-11-15', 'existencias' => [[1, 90.25]]]], $r['productos']);
    }

    public function test_traspaso_mueve_de_almacen_y_el_negativo_no_se_compensa(): void
    {
        $this->entra(100);
        $this->sale(40, extra: ['TIPOMOVIMIENTO' => 'ST']);
        $this->entra(40, extra: ['TIPOMOVIMIENTO' => 'ST', 'IDALMACEN' => 10]);
        $this->sale(45, extra: ['IDALMACEN' => 10]);

        $r = $this->servicio()->resumen(2);

        $this->assertSame([[1, 60.0], [10, -5.0]], $r['productos'][0]['existencias']);
        $this->assertSame(['Almacen General', 'Almacen AARFS'], array_column($r['almacenes'], 'nombre'));
    }

    public function test_agotado_excluido_y_almacen_vacio_no_salen(): void
    {
        $this->entra(10, extra: ['IDALMACEN' => 10]);
        $this->sale(10, extra: ['IDALMACEN' => 10]);
        $this->entra(3, extra: ['IDPRODUCTO' => 'NOTACREDITO']);
        $this->entra(0.0004, extra: ['IDPRODUCTO' => 'C3']);
        $this->entra(5, extra: ['IDPRODUCTO' => 'B 2/%']);

        $r = $this->servicio()->resumen(2);

        $this->assertSame([['B 2/%', 'Piezas', null, null]], array_map(fn (array $p) => [$p['id'], $p['unidad'], $p['marca'], $p['ultima_venta']], $r['productos']));
        $this->assertSame([1], array_column($r['almacenes'], 'id'));
        $this->assertNull($this->servicio()->movimientos(2, 'NOTACREDITO'));
    }

    public function test_ultima_venta_no_la_mueven_ajustes_ni_traspasos_y_es_del_producto(): void
    {
        $this->entra(100, extra: ['IDPRODUCTO' => 'C3']);
        $this->sale(1, '2026-02-01', ['IDPRODUCTO' => 'C3', 'TIPOMOVIMIENTO' => 'FE']);
        $this->entra(1, '2026-02-10', ['IDPRODUCTO' => 'C3', 'TIPOMOVIMIENTO' => 'DV']);
        $this->sale(1, '2026-05-01', ['IDPRODUCTO' => 'C3', 'TIPOMOVIMIENTO' => 'SJ']);
        $this->sale(1, '2026-06-01', ['IDPRODUCTO' => 'C3', 'TIPOMOVIMIENTO' => 'ST']);
        // De un almacén donde ya no queda.
        $this->entra(2, '2026-01-01', ['IDPRODUCTO' => 'C3', 'IDALMACEN' => 10]);
        $this->sale(2, '2026-03-01', ['IDPRODUCTO' => 'C3', 'IDALMACEN' => 10]);

        $p = $this->servicio()->resumen(2)['productos'][0];

        $this->assertSame(['2026-03-01', 'Litros', [[1, 98.0]]], [$p['ultima_venta'], $p['unidad'], $p['existencias']]);
    }

    public function test_movimientos_con_el_saldo_de_su_almacen(): void
    {
        // Capturada antes la salida que la compra del mismo día.
        $this->sale(30, '2026-11-01');
        $this->entra(100, '2026-11-01');
        $this->entra(5, '2026-11-02', ['IDALMACEN' => 10, 'TIPOMOVIMIENTO' => 'IF']);
        $this->sale(20, '2026-11-20', ['FOLIO' => 77]);
        $this->sale(1, '2026-11-20', ['FOLIO' => 77]);
        $this->sale(9, '2026-12-01', ['TIPOMOVIMIENTO' => 'SF']);
        $this->sale(1, '2025-12-31');
        $this->entra(1, '2025-12-30');

        $m = $this->servicio()->movimientos(2, 'A1');

        $this->assertSame([
            ['Ajuste por conteo', false, 'Almacen General', 9.0, 40.0], ['Remisión', false, 'Almacen General', 21.0, 49.0], ['Ajuste por conteo', true, 'Almacen AARFS', 5.0, 5.0],
            ['Remisión', false, 'Almacen General', 30.0, 70.0], ['Compra', true, 'Almacen General', 100.0, 100.0],
        ], array_map(fn (array $x) => [$x['tipo'], $x['entra'], $x['almacen'], $x['cantidad'], $x['saldo']], array_slice($m['movimientos'], 0, 5)));
        $this->assertSame('RM-77', $m['movimientos'][1]['documento']);
        $this->assertSame([7, 12, '2026-01', ['mes' => '2026-11', 'salidas' => 51.0], ['mes' => '2026-12', 'salidas' => 0.0]], [$m['total'], count($m['meses']), $m['meses'][0]['mes'], $m['meses'][10], $m['meses'][11]]);
    }

    public function test_solo_los_ultimos_50_con_el_saldo_de_toda_la_historia(): void
    {
        $this->entra(1000, '2025-01-01');
        for ($i = 0; $i < 60; $i++) {
            $this->sale(1, '2026-10-01');
        }

        $m = $this->servicio()->movimientos(2, 'A1');

        $this->assertSame([50, 61, 940.0, 989.0], [count($m['movimientos']), $m['total'], $m['movimientos'][0]['saldo'], $m['movimientos'][49]['saldo']]);
    }

    public function test_clave_con_signos_sin_movimientos_e_inexistente(): void
    {
        $this->entra(5, extra: ['IDPRODUCTO' => 'B 2/%']);

        $this->assertSame(1, $this->servicio()->movimientos(2, 'B 2/%')['total']);
        $this->assertSame([[], 0], [$this->servicio()->movimientos(2, 'C3')['movimientos'], $this->servicio()->movimientos(2, 'C3')['total']]);
        $this->assertNull($this->servicio()->movimientos(2, 'Z9'));
    }
}
