<?php

namespace Tests\Feature\Ventas;

use App\Services\Abcsoft\ComisionesService;
use App\Services\Abcsoft\LectorComisionesSqlServer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Comisiones de ABCSoft (diseño 2026-12-27-canagro-comisiones). Solo SELECT, con datos inventados en SQLite. */
class LectorComisionesTest extends TestCase
{
    private const CONEXION = 'abcsoft_test';

    private int $abono = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-26 20:00', 'America/Mazatlan'));

        config(['database.connections.'.self::CONEXION => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge(self::CONEXION);
        $c = DB::connection(self::CONEXION);
        $c->statement('CREATE TABLE FAC_FACTURAS (IDEMPRESA integer, TIPOMOVIMIENTO text, FOLIO integer, IDCLIENTE integer, RAZONSOCIAL text, IDVENDEDOR integer, FECHA text, FECHAVENCIMIENTO text, IDFORMAPAGOSAT text, IDMONEDA text, TOTAL real, ESTATUS text)');
        $c->statement('CREATE TABLE FAC_FACTURASDETALLE (IDEMPRESA integer, TIPOMOVIMIENTO text, FOLIO integer, INDICE integer, IDPRODUCTO text, DESCRIPCION text, CLASEPRODUCTO text, CANTIDAD real, UNIDADDEVENTA text, SUBTOTALMN real, COSTOINV real, ESTATUS text)');
        $c->statement('CREATE TABLE FAC_NOTASCREDITO (IDEMPRESA integer, TIPOMOVIMIENTO text, FOLIO integer, FECHA text, TIPOMOVFACT text, FOLIOFACT integer, SUBTOTALMN real, TOTALMN real, ESTATUS text)');
        $c->statement('CREATE TABLE FAC_NOTASCREDITODETALLE (IDEMPRESA integer, TIPOMOVIMIENTO text, FOLIO integer, FECHA text, TIPOMOVFACT text, FOLIOFACT integer, INDICEFACT integer, CANTIDAD real, SUBTOTALMN real, COSTOINV real, ESTATUS text)');
        $c->statement('CREATE TABLE CXC_ABONOS (IDEMPRESA integer, TIPOMOVIMIENTO text, FOLIO integer, TIPOMOVCARGO text, FOLIOCARGO integer, FECHA text, FECHACAPTURA text, CONCEPTO text, IMPORTE real, IMPORTEMN real, ESTATUS text)');
        $c->statement('CREATE TABLE INV_PRODUCTOS (IDEMPRESA integer, ID text, DESCRIPCION text, IDLINEA integer)');
        $c->statement('CREATE TABLE INV_LINEAS (IDEMPRESA integer, ID integer, DESCRIPCION text)');
        $c->statement('CREATE TABLE CXC_CLIENTES (IDEMPRESA integer, ID integer, RAZONSOCIAL text)');
        $c->statement('CREATE TABLE FAC_VENDEDORES (IDEMPRESA integer, ID integer, NOMBRE text)');
        $c->table('INV_PRODUCTOS')->insert(['IDEMPRESA' => 2, 'ID' => 'A1', 'DESCRIPCION' => 'Herbicida ', 'IDLINEA' => 5]);
        $c->table('INV_LINEAS')->insert(['IDEMPRESA' => 2, 'ID' => 5, 'DESCRIPCION' => 'HERBICIDAS']);
        $c->table('CXC_CLIENTES')->insert([['IDEMPRESA' => 2, 'ID' => 7, 'RAZONSOCIAL' => 'Agrícola Uno '], ['IDEMPRESA' => 2, 'ID' => 34, 'RAZONSOCIAL' => 'Splendid']]);
        $c->table('FAC_VENDEDORES')->insert([['IDEMPRESA' => 2, 'ID' => 5, 'NOMBRE' => 'Ana '], ['IDEMPRESA' => 2, 'ID' => 3, 'NOMBRE' => 'Sin comisión']]);
    }

    /**
     * Venta de 1,000 con costo de 800 (utilidad 200) y total de 1,160 con impuestos; vence el 1 de noviembre.
     *
     * @param  array<string, mixed>  $extra
     * @param  list<array<string, mixed>>  $renglones
     */
    private function factura(int $folio, array $extra = [], array $renglones = [[]]): void
    {
        $f = $extra + [
            'IDEMPRESA' => 2, 'TIPOMOVIMIENTO' => 'FE', 'FOLIO' => $folio, 'IDCLIENTE' => 7, 'RAZONSOCIAL' => 'Razón de la factura', 'IDVENDEDOR' => 5, 'FECHA' => '2026-10-01T00:00:00',
            'FECHAVENCIMIENTO' => '2026-11-01T00:00:00', 'IDFORMAPAGOSAT' => 'PPD', 'IDMONEDA' => 'MN', 'TOTAL' => 1160, 'ESTATUS' => 'Activo',
        ];
        DB::connection(self::CONEXION)->table('FAC_FACTURAS')->insert($f);
        foreach ($renglones as $i => $r) {
            DB::connection(self::CONEXION)->table('FAC_FACTURASDETALLE')->insert($r + [
                'IDEMPRESA' => $f['IDEMPRESA'], 'TIPOMOVIMIENTO' => $f['TIPOMOVIMIENTO'], 'FOLIO' => $folio, 'INDICE' => $i + 1, 'IDPRODUCTO' => 'A1', 'DESCRIPCION' => 'Texto del renglón',
                'CLASEPRODUCTO' => 'Producto', 'CANTIDAD' => 10, 'UNIDADDEVENTA' => 'Litros', 'SUBTOTALMN' => 1000, 'COSTOINV' => 800, 'ESTATUS' => $f['ESTATUS'],
            ]);
        }
    }

    /** @param array<string, mixed> $extra */
    private function abono(int $folio, string $fecha, float $importe = 1160, array $extra = []): void
    {
        DB::connection(self::CONEXION)->table('CXC_ABONOS')->insert($extra + [
            'IDEMPRESA' => 2, 'TIPOMOVIMIENTO' => 'RM', 'FOLIO' => ++$this->abono, 'TIPOMOVCARGO' => 'FE', 'FOLIOCARGO' => $folio, 'FECHA' => "{$fecha}T00:00:00", 'FECHACAPTURA' => "{$fecha}T00:00:00", 'CONCEPTO' => 'Abono', 'IMPORTE' => $importe, 'IMPORTEMN' => $importe, 'ESTATUS' => 'Activo',
        ]);
    }

    /**
     * Nota con su abono por el total con impuestos. `$aplicada`: folio => importe, si se repartió de otro modo.
     *
     * @param  list<array<string, mixed>>  $renglones
     * @param  array<string, mixed>  $extra
     * @param  array<int, float>|null  $aplicada
     */
    private function nota(int $folio, int $factura, string $fecha, float $subtotal, array $renglones = [[]], array $extra = [], ?array $aplicada = null): void
    {
        $n = $extra + ['IDEMPRESA' => 2, 'TIPOMOVIMIENTO' => 'DV', 'FOLIO' => $folio, 'FECHA' => "{$fecha}T00:00:00", 'TIPOMOVFACT' => 'FE', 'FOLIOFACT' => $factura, 'SUBTOTALMN' => $subtotal, 'TOTALMN' => $subtotal * 1.16, 'ESTATUS' => 'Activo'];
        DB::connection(self::CONEXION)->table('FAC_NOTASCREDITO')->insert($n);
        foreach ($renglones as $i => $r) {
            // El costo de la nota es otro a propósito: no se usa.
            DB::connection(self::CONEXION)->table('FAC_NOTASCREDITODETALLE')->insert(array_diff_key($r + ['INDICEFACT' => $i + 1, 'CANTIDAD' => 1, 'COSTOINV' => 1] + $n, ['TOTALMN' => 0]));
        }
        foreach ($aplicada ?? [$factura => $subtotal * 1.16] as $cargo => $importe) {
            $this->abono($cargo, $fecha, $importe, ['TIPOMOVIMIENTO' => $n['TIPOMOVIMIENTO'], 'FOLIO' => $folio, 'ESTATUS' => $n['ESTATUS']]);
        }
    }

    /** @return array<string, mixed> */
    private function resumen(): array
    {
        return (new ComisionesService(new LectorComisionesSqlServer(self::CONEXION)))->resumen(2);
    }

    /** @return list<list<mixed>> esas claves de cada movimiento */
    private function movimientos(string ...$claves): array
    {
        return array_map(fn (array $m) => array_map(fn (string $k) => $m[$k], $claves), $this->resumen()['movimientos']);
    }

    public function test_factura_liquidada_con_todo_lo_que_se_ve(): void
    {
        $this->factura(1);
        $this->abono(1, '2026-11-11', 1160, ['FECHACAPTURA' => '2026-12-02T00:00:00']);

        $r = $this->resumen();

        $this->assertSame(['2026-12-26', '2026-01-01'], [$r['hoy'], $r['desde']]);
        $this->assertSame([['id' => 7, 'nombre' => 'Agrícola Uno']], $r['clientes']);
        $this->assertSame([['id' => 5, 'nombre' => 'Ana', 'comisiona' => true]], $r['vendedores']);
        $this->assertSame([['id' => 'A1', 'nombre' => 'Herbicida', 'linea' => 'HERBICIDAS', 'unidad' => 'Litros']], $r['productos']);
        $this->assertSame([[
            'folio' => 1, 'nota' => null, 'cliente_id' => 7, 'vendedor_id' => 5, 'moneda' => 'MN', 'fecha' => '2026-10-01', 'vence' => '2026-11-01', 'pago' => '2026-11-11', 'cuenta' => '2026-12-02', 'dias' => 10,
            'contado' => false, 'tramo' => 1, 'pct' => 7.0, 'utilidad' => 200.0, 'comision' => 14.0, 'cobranza_pct' => 0.5, 'cobranza' => 1.0, 'sin_costo' => 0.0, 'renglones' => [['A1', 10.0, 1000.0, 800.0]],
        ]], $r['movimientos']);
        $this->assertSame([], $r['pendientes']);
    }

    public function test_con_abonos_en_tres_meses_paga_una_sola_vez(): void
    {
        $this->factura(1);
        $this->abono(1, '2026-10-15', 500);
        $this->abono(1, '2026-11-01', 659.5);
        $this->abono(1, '2026-12-20', 0.5);

        $this->assertSame([['2026-11-01', 0, 16.0]], $this->movimientos('pago', 'dias', 'comision'));
    }

    public function test_devolucion_antes_de_liquidar_baja_la_base_con_el_costo_de_la_factura(): void
    {
        $this->factura(1);
        $this->nota(90, 1, '2026-10-10', 250, [['SUBTOTALMN' => 250, 'CANTIDAD' => 2.5]]);
        $this->abono(1, '2026-10-20', 870);

        $this->assertSame([[null, 150.0, 12.0, [['A1', 7.5, 750.0, 600.0]]]], $this->movimientos('nota', 'utilidad', 'comision', 'renglones'));
    }

    public function test_devolucion_despues_de_liquidar_se_descuenta_en_su_fecha_con_el_mismo_porcentaje(): void
    {
        $this->factura(1);
        $this->abono(1, '2026-11-11');
        $this->nota(90, 1, '2026-12-05', 250, [['SUBTOTALMN' => 250, 'CANTIDAD' => 2.5]]);

        $this->assertSame([[null, '2026-11-11', 7.0, 14.0, 1.0], ['DV-90', '2026-12-05', 7.0, -3.5, -0.25]], $this->movimientos('nota', 'pago', 'pct', 'comision', 'cobranza'));
    }

    public function test_pago_capturado_el_mes_siguiente_cuenta_en_ese_mes_con_su_atraso_real(): void
    {
        // Pagada el día que vencía. La devolución llegó antes de capturar el pago: baja la base, no es un descuento.
        $this->factura(1, ['FECHAVENCIMIENTO' => '2026-08-28T00:00:00']);
        $this->abono(1, '2026-08-28', 1160, ['FECHACAPTURA' => '2026-09-02T00:00:00']);
        $this->nota(90, 1, '2026-08-31', 250, [['SUBTOTALMN' => 250]]);
        // Pagada antes de la ventana y capturada dentro de ella.
        $this->factura(2, ['FECHAVENCIMIENTO' => '2025-12-30T00:00:00']);
        $this->abono(2, '2025-12-30', 1160, ['FECHACAPTURA' => '2026-01-03T00:00:00']);

        $this->assertSame([[1, null, '2026-08-28', '2026-09-02', 0, 12.0], [2, null, '2025-12-30', '2026-01-03', 0, 16.0]], $this->movimientos('folio', 'nota', 'pago', 'cuenta', 'dias', 'comision'));
    }

    public function test_devolucion_de_algo_liquidado_antes_de_la_ventana(): void
    {
        $this->factura(1, ['FECHA' => '2025-10-01T00:00:00', 'FECHAVENCIMIENTO' => '2025-11-01T00:00:00']);
        $this->abono(1, '2025-12-31');
        $this->nota(90, 1, '2025-12-31', 100, [['SUBTOTALMN' => 100]]);
        $this->nota(91, 1, '2026-01-01', 100, [['SUBTOTALMN' => 100]]);

        // 60 días tarde: 3 % de 20.
        $this->assertSame([['DV-91', -0.6]], $this->movimientos('nota', 'comision'));
    }

    public function test_bonificacion_sin_productos_baja_la_utilidad_en_la_parte_que_tiene_costo(): void
    {
        $this->factura(1, [], [['SUBTOTALMN' => 750, 'COSTOINV' => 500], ['SUBTOTALMN' => 250, 'COSTOINV' => 0]]);
        $this->nota(80, 1, '2026-10-10', 100, [], ['TIPOMOVIMIENTO' => 'NC']);
        $this->abono(1, '2026-10-20', 1044);

        // 250 − 75. Los otros 25 le tocan a lo que aún no tiene costo.
        $this->assertSame([[175.0, 14.0, 250.0]], $this->movimientos('utilidad', 'comision', 'sin_costo'));
    }

    public function test_bonificacion_repartida_entre_facturas_baja_lo_que_se_aplico_a_cada_una(): void
    {
        $this->factura(1);
        $this->factura(2);
        $this->nota(80, 1, '2026-10-10', 150, [], ['TIPOMOVIMIENTO' => 'NC'], [1 => 58, 2 => 116]);
        $this->abono(1, '2026-10-20', 1102);
        $this->abono(2, '2026-10-20', 1044);
        // De contado no hay cargo que abonar: va completa a su factura.
        $this->factura(3, ['IDFORMAPAGOSAT' => 'PUE']);
        $this->nota(81, 3, '2026-10-02', 40, [], ['TIPOMOVIMIENTO' => 'NC'], []);

        $this->assertSame([[1, null, 150.0], [2, null, 100.0], [3, null, 200.0], [3, 'NC-81', -40.0]], $this->movimientos('folio', 'nota', 'utilidad'));
    }

    public function test_anticipo_aplicado_es_pago_y_no_baja_la_utilidad(): void
    {
        $this->factura(1);
        $this->nota(1, 1, '2026-10-10', 1000, [], ['TIPOMOVIMIENTO' => 'EA']);

        $this->assertSame([['2026-10-10', 200.0]], $this->movimientos('pago', 'utilidad'));
    }

    public function test_un_saldo_perdonado_no_es_un_pago(): void
    {
        // Perdonada completa: nadie la pagó.
        $this->factura(1);
        $this->abono(1, '2026-11-02', 1160, ['TIPOMOVIMIENTO' => 'AD', 'CONCEPTO' => 'Depuracion, autoriza X']);
        // Se pagó casi todo y se perdonó el resto.
        $this->factura(2);
        $this->abono(2, '2026-10-20', 1100);
        $this->abono(2, '2026-11-02', 60, ['TIPOMOVIMIENTO' => 'AD', 'CONCEPTO' => 'Depuracion de saldos']);
        // Estas sí son dinero.
        $this->factura(3);
        $this->abono(3, '2026-11-02', 1160, ['TIPOMOVIMIENTO' => 'AD', 'CONCEPTO' => 'Depuracion por factura cobrada el 13-10-2022']);
        $this->factura(4);
        $this->abono(4, '2026-11-02', 1160, ['TIPOMOVIMIENTO' => 'AD', 'CONCEPTO' => 'Venta contado I1-632']);

        $this->assertSame([[2, '2026-11-02'], [3, '2026-11-02'], [4, '2026-11-02']], $this->movimientos('folio', 'pago'));
        $this->assertSame([], $this->resumen()['pendientes']);
    }

    public function test_devuelta_completa_no_paga_ni_queda_pendiente(): void
    {
        $this->factura(1);
        $this->nota(90, 1, '2026-10-10', 1000, [['SUBTOTALMN' => 1000]]);
        // De contado y devuelta el mismo día.
        $this->factura(2, ['IDFORMAPAGOSAT' => 'PUE']);
        $this->nota(91, 2, '2026-10-01', 1000, [['SUBTOTALMN' => 1000]]);

        $r = $this->resumen();

        $this->assertSame([[], []], [$r['movimientos'], $r['pendientes']]);
    }

    public function test_contado_paga_el_dia_de_la_factura_como_a_tiempo_y_sin_cobranza(): void
    {
        $this->factura(1, ['IDFORMAPAGOSAT' => 'PUE ', 'FECHAVENCIMIENTO' => '2026-09-01T00:00:00']);

        $this->assertSame([['2026-10-01', true, 0, 0, 16.0, 0.0]], $this->movimientos('pago', 'contado', 'dias', 'tramo', 'comision', 'cobranza'));
    }

    public function test_sin_costo_servicio_y_bajo_costo(): void
    {
        $this->factura(1, [], [['SUBTOTALMN' => 600, 'COSTOINV' => 0], ['SUBTOTALMN' => 400, 'COSTOINV' => null, 'CLASEPRODUCTO' => 'Servicio']]);
        $this->factura(2, [], [['SUBTOTALMN' => 1000, 'COSTOINV' => 1100]]);
        $this->abono(1, '2026-10-20');
        $this->abono(2, '2026-10-20');

        $this->assertSame([[0.0, 0.0, 600.0], [-100.0, -8.0, 0.0]], $this->movimientos('utilidad', 'comision', 'sin_costo'));
    }

    public function test_dolares_se_liquidan_en_dolares_y_pagan_en_pesos(): void
    {
        $this->factura(1, ['IDMONEDA' => 'DL', 'TOTAL' => 58]);
        $this->abono(1, '2026-10-20', 57.5);

        $this->assertSame([['DL', 200.0, 16.0]], $this->movimientos('moneda', 'utilidad', 'comision'));
    }

    public function test_quien_no_comisiona_sale_en_lo_liquidado_y_no_en_lo_pendiente(): void
    {
        $this->factura(1, ['IDVENDEDOR' => 3]);
        $this->abono(1, '2026-10-20');
        $this->factura(2, ['IDVENDEDOR' => 3]);
        $this->factura(3, ['IDVENDEDOR' => null]);
        // Un vendedor que ya no está en el catálogo.
        $this->factura(4, ['IDVENDEDOR' => 99, 'IDCLIENTE' => 34]);
        $this->abono(4, '2026-10-20');

        $r = $this->resumen();

        $this->assertSame([[null, 200.0, 0.0, 2.0], [null, 200.0, 0.0, 0.0]], $this->movimientos('tramo', 'utilidad', 'comision', 'cobranza'));
        $this->assertSame([['id' => 3, 'nombre' => 'Sin comisión', 'comisiona' => false]], $r['vendedores']);
        $this->assertSame([], $r['pendientes']);
    }

    public function test_pendientes_con_lo_que_pagarian_hoy(): void
    {
        $this->factura(1);
        $this->abono(1, '2026-10-20', 1158);
        // El pago está capturado con fecha de mañana: hoy todavía no cuenta.
        $this->factura(2, ['FECHAVENCIMIENTO' => '2027-01-10T00:00:00', 'IDCLIENTE' => 34]);
        $this->abono(2, '2026-12-27');

        $r = $this->resumen();

        $this->assertSame([], $r['movimientos']);
        $this->assertSame([
            ['folio' => 1, 'cliente_id' => 7, 'vendedor_id' => 5, 'vence' => '2026-11-01', 'dias' => 55, 'tramo' => 3, 'pct' => 3.0, 'utilidad' => 200.0, 'comision' => 6.0, 'sin_costo' => 0.0],
            ['folio' => 2, 'cliente_id' => 34, 'vendedor_id' => 5, 'vence' => '2027-01-10', 'dias' => -15, 'tramo' => 4, 'pct' => 4.0, 'utilidad' => 200.0, 'comision' => 8.0, 'sin_costo' => 0.0],
        ], $r['pendientes']);
    }

    public function test_ventana_cancelados_y_otra_empresa(): void
    {
        $this->factura(1);
        $this->abono(1, '2025-12-31');
        $this->factura(2);
        $this->abono(2, '2026-01-01');
        $this->factura(3, ['ESTATUS' => 'Cancelado']);
        $this->abono(3, '2026-10-20');
        $this->factura(4);
        $this->abono(4, '2026-10-20', 1160, ['ESTATUS' => 'Cancelado']);
        $this->nota(90, 2, '2026-02-01', 100, [['SUBTOTALMN' => 100]], ['ESTATUS' => 'Cancelado']);
        // Mismo folio, otra empresa y otro tipo de documento.
        $this->factura(2, ['IDEMPRESA' => 1], [['SUBTOTALMN' => 9]]);
        $this->abono(4, '2026-10-20', 1160, ['IDEMPRESA' => 1]);
        $this->abono(4, '2026-10-20', 1160, ['TIPOMOVCARGO' => 'RM']);

        $r = $this->resumen();

        $this->assertSame([[2, null, [['A1', 10.0, 1000.0, 800.0]]]], $this->movimientos('folio', 'nota', 'renglones'));
        $this->assertSame([4], array_column($r['pendientes'], 'folio'));
    }
}
