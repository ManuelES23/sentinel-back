<?php

namespace Tests\Feature\Ventas;

use App\Services\Abcsoft\FacturacionService;
use App\Services\Abcsoft\LectorFacturacionSqlServer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Venta de ABCSoft (diseño 2026-12-26-canagro-facturacion). Solo SELECT, con datos inventados en SQLite. */
class LectorFacturacionTest extends TestCase
{
    private const CONEXION = 'abcsoft_test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-26 20:00', 'America/Mazatlan'));

        config(['database.connections.'.self::CONEXION => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge(self::CONEXION);
        $c = DB::connection(self::CONEXION);
        $c->statement('CREATE TABLE FAC_FACTURAS (IDEMPRESA integer, TIPOMOVIMIENTO text, FOLIO integer, IDCLIENTE integer, RAZONSOCIAL text, IDVENDEDOR integer, FECHA text, FECHAVENCIMIENTO text, DIASPLAZO integer, IDFORMAPAGOSAT text, IDMONEDA text, SUBTOTALMN real, ESTATUS text)');
        $c->statement('CREATE TABLE FAC_NOTASCREDITO (IDEMPRESA integer, TIPOMOVIMIENTO text, FOLIO integer, IDCLIENTE integer, RAZONSOCIAL text, IDVENDEDOR integer, FECHA text, TIPOMOVFACT text, FOLIOFACT integer, IDMONEDA text, SUBTOTALMN real, ESTATUS text)');
        foreach (['FAC_FACTURASDETALLE', 'FAC_NOTASCREDITODETALLE'] as $t) {
            $c->statement("CREATE TABLE {$t} (IDEMPRESA integer, TIPOMOVIMIENTO text, FOLIO integer, INDICE integer, IDPRODUCTO text, DESCRIPCION text, CLASEPRODUCTO text, CANTIDAD real, UNIDADDEVENTA text, SUBTOTALMN real, COSTOINV real)");
        }
        $c->statement('CREATE TABLE INV_PRODUCTOS (IDEMPRESA integer, ID text, DESCRIPCION text, IDLINEA integer)');
        $c->statement('CREATE TABLE INV_LINEAS (IDEMPRESA integer, ID integer, DESCRIPCION text)');
        $c->statement('CREATE TABLE CXC_CLIENTES (IDEMPRESA integer, ID integer, RAZONSOCIAL text)');
        $c->statement('CREATE TABLE FAC_VENDEDORES (IDEMPRESA integer, ID integer, NOMBRE text)');
        $c->table('INV_PRODUCTOS')->insert([['IDEMPRESA' => 2, 'ID' => 'A1', 'DESCRIPCION' => 'Herbicida ', 'IDLINEA' => 5], ['IDEMPRESA' => 1, 'ID' => 'A1', 'DESCRIPCION' => 'De otra empresa', 'IDLINEA' => 5]]);
        $c->table('INV_LINEAS')->insert(['IDEMPRESA' => 2, 'ID' => 5, 'DESCRIPCION' => 'HERBICIDAS']);
        $c->table('CXC_CLIENTES')->insert([['IDEMPRESA' => 2, 'ID' => 7, 'RAZONSOCIAL' => 'Agrícola Uno '], ['IDEMPRESA' => 2, 'ID' => 34, 'RAZONSOCIAL' => 'Splendid']]);
        $c->table('FAC_VENDEDORES')->insert([['IDEMPRESA' => 2, 'ID' => 3, 'NOMBRE' => 'Vendedora Tres '], ['IDEMPRESA' => 2, 'ID' => 4, 'NOMBRE' => 'Vendedor Cuatro']]);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @param  list<array<string, mixed>>|null  $renglones  null = uno que suma lo de la factura
     */
    private function factura(int $folio, array $extra = [], ?array $renglones = null): void
    {
        $f = $extra + [
            'IDEMPRESA' => 2, 'TIPOMOVIMIENTO' => 'FE', 'FOLIO' => $folio, 'IDCLIENTE' => 7, 'RAZONSOCIAL' => 'Razón de la factura', 'IDVENDEDOR' => 3,
            'FECHA' => '2026-12-01T00:00:00', 'FECHAVENCIMIENTO' => '2027-01-30T00:00:00', 'DIASPLAZO' => 60, 'IDFORMAPAGOSAT' => 'PPD', 'IDMONEDA' => 'MN', 'SUBTOTALMN' => 1000, 'ESTATUS' => 'Activo',
        ];
        DB::connection(self::CONEXION)->table('FAC_FACTURAS')->insert($f);
        $this->renglones('FAC_FACTURASDETALLE', $f, $renglones ?? [[]]);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @param  list<array<string, mixed>>  $renglones
     */
    private function nota(int $folio, int $factura, array $extra = [], array $renglones = [[]]): void
    {
        $n = $extra + [
            'IDEMPRESA' => 2, 'TIPOMOVIMIENTO' => 'DV', 'FOLIO' => $folio, 'IDCLIENTE' => 7, 'RAZONSOCIAL' => 'Razón de la nota', 'IDVENDEDOR' => 4, 'FECHA' => '2026-12-10T00:00:00',
            'TIPOMOVFACT' => 'FE', 'FOLIOFACT' => $factura, 'IDMONEDA' => 'MN', 'SUBTOTALMN' => 400, 'ESTATUS' => 'Activo',
        ];
        DB::connection(self::CONEXION)->table('FAC_NOTASCREDITO')->insert($n);
        $this->renglones('FAC_NOTASCREDITODETALLE', $n, $renglones);
    }

    /**
     * @param  array<string, mixed>  $doc
     * @param  list<array<string, mixed>>  $renglones
     */
    private function renglones(string $tabla, array $doc, array $renglones): void
    {
        foreach ($renglones as $i => $r) {
            DB::connection(self::CONEXION)->table($tabla)->insert($r + [
                'IDEMPRESA' => $doc['IDEMPRESA'], 'TIPOMOVIMIENTO' => $doc['TIPOMOVIMIENTO'], 'FOLIO' => $doc['FOLIO'], 'INDICE' => $i + 1, 'IDPRODUCTO' => 'A1', 'DESCRIPCION' => 'Texto del renglón',
                'CLASEPRODUCTO' => 'Producto', 'CANTIDAD' => 8, 'UNIDADDEVENTA' => 'Litros', 'SUBTOTALMN' => $doc['SUBTOTALMN'], 'COSTOINV' => $doc['SUBTOTALMN'] * 0.8,
            ]);
        }
    }

    /** @return array<string, mixed> */
    private function resumen(): array
    {
        return (new FacturacionService(new LectorFacturacionSqlServer(self::CONEXION)))->resumen(2);
    }

    /** @return array<string, array<string, mixed>> por «FE-1» */
    private function documentos(): array
    {
        return collect($this->resumen()['documentos'])->keyBy(fn ($d) => "{$d['tipo']}-{$d['folio']}")->all();
    }

    public function test_factura_con_sus_renglones_y_catalogos(): void
    {
        $this->factura(1);

        $r = $this->resumen();

        $this->assertSame(['2026-12-26', '2025-01-01'], [$r['hoy'], $r['desde']]);
        $this->assertSame([['id' => 7, 'nombre' => 'Agrícola Uno', 'grupo' => false]], $r['clientes']);
        $this->assertSame([['id' => 3, 'nombre' => 'Vendedora Tres']], $r['vendedores']);
        $this->assertSame([['id' => 'A1', 'nombre' => 'Herbicida', 'linea' => 'HERBICIDAS', 'unidad' => 'Litros']], $r['productos']);
        $this->assertSame([[
            'tipo' => 'FE', 'folio' => 1, 'clase' => 'factura', 'cliente_id' => 7, 'vendedor_id' => 3, 'moneda' => 'MN', 'fecha' => '2026-12-01', 'vence' => '2027-01-30',
            'plazo' => 60, 'contado' => false, 'de' => null, 'renglones' => [['A1', 1000.0, 800.0, 8.0, 0]],
        ]], $r['documentos']);
    }

    public function test_nota_resta_y_va_al_vendedor_de_su_factura(): void
    {
        $this->factura(1);
        $this->nota(90, 1);

        $n = $this->documentos()['DV-90'];

        $this->assertSame(['nota', 3, 'FE-1', '2026-12-10'], [$n['clase'], $n['vendedor_id'], $n['de'], $n['fecha']]);
        $this->assertSame([['A1', -400.0, -320.0, -8.0, 0]], $n['renglones']);
    }

    public function test_nota_sin_productos_o_de_una_factura_que_no_esta(): void
    {
        $this->nota(91, 555, ['TIPOMOVIMIENTO' => 'NC'], []);
        $this->factura(2, ['FECHA' => '2024-06-01T00:00:00']);
        $this->nota(92, 2);

        $d = $this->documentos();

        $this->assertSame([4, 'FE-555', [[null, -400.0, null, 0.0, 0]]], [$d['NC-91']['vendedor_id'], $d['NC-91']['de'], $d['NC-91']['renglones']]);
        $this->assertSame([3, 'FE-2'], [$d['DV-92']['vendedor_id'], $d['DV-92']['de']]);
        $this->assertArrayNotHasKey('FE-2', $d);
    }

    public function test_si_los_renglones_no_suman_el_documento_se_completa(): void
    {
        $this->factura(1, [], [['SUBTOTALMN' => 700, 'COSTOINV' => 500]]);
        $this->factura(2, [], [['SUBTOTALMN' => 999.5, 'COSTOINV' => 500]]);

        $d = $this->documentos();

        $this->assertSame([['A1', 700.0, 500.0, 8.0, 0], [null, 300.0, null, 0.0, 0]], $d['FE-1']['renglones']);
        $this->assertCount(1, $d['FE-2']['renglones']);
    }

    public function test_cancelada_va_aparte_y_la_nota_cancelada_no_sale(): void
    {
        $this->factura(1, ['ESTATUS' => 'Cancelado']);
        $this->factura(2, ['ESTATUS' => 'Otro']);
        $this->nota(90, 1, ['ESTATUS' => 'Cancelado']);

        $d = $this->documentos();

        $this->assertSame(['FE-1'], array_keys($d));
        $this->assertSame('cancelada', $d['FE-1']['clase']);
    }

    public function test_producto_sin_costo_y_servicio(): void
    {
        $this->factura(1, [], [['SUBTOTALMN' => 600, 'COSTOINV' => 0], ['SUBTOTALMN' => 400, 'COSTOINV' => null, 'CLASEPRODUCTO' => 'Servicio', 'IDPRODUCTO' => 'S9']]);

        $r = $this->resumen();

        $this->assertSame([['A1', 600.0, null, 8.0, 0], ['S9', 400.0, null, 8.0, 1]], $r['documentos'][0]['renglones']);
        $this->assertSame(['id' => 'S9', 'nombre' => 'Texto del renglón', 'linea' => null, 'unidad' => 'Litros'], $r['productos'][1]);
    }

    public function test_solo_la_ventana_de_24_meses(): void
    {
        $this->factura(1, ['FECHA' => '2024-12-31T00:00:00']);
        $this->factura(2, ['FECHA' => '2025-01-01T00:00:00']);
        $this->factura(3, ['FECHA' => '2026-12-26T00:00:00']);
        $this->factura(4, ['FECHA' => '2026-12-27T00:00:00']);
        $this->nota(90, 1, ['FECHA' => '2024-12-31T00:00:00']);

        $this->assertSame(['FE-2', 'FE-3'], array_keys($this->documentos()));
    }

    public function test_otra_empresa_no_se_mezcla(): void
    {
        $this->factura(1);
        $this->factura(1, ['IDEMPRESA' => 1, 'SUBTOTALMN' => 5]);
        $this->nota(90, 1, ['IDEMPRESA' => 1]);

        $this->assertSame([['A1', 1000.0, 800.0, 8.0, 0]], $this->documentos()['FE-1']['renglones']);
        $this->assertCount(1, $this->documentos());
    }

    public function test_grupo_contado_dolares_y_sin_catalogo(): void
    {
        $this->factura(1, ['IDCLIENTE' => 34, 'IDFORMAPAGOSAT' => 'PUE ', 'DIASPLAZO' => 90, 'IDMONEDA' => 'DL']);
        $this->factura(2, ['IDCLIENTE' => 99, 'IDVENDEDOR' => null, 'DIASPLAZO' => null]);

        $r = $this->resumen();

        $this->assertSame([['id' => 34, 'nombre' => 'Splendid', 'grupo' => true], ['id' => 99, 'nombre' => 'Razón de la factura', 'grupo' => false]], $r['clientes']);
        $this->assertSame([true, 'DL', false, null, 0], [$r['documentos'][0]['contado'], $r['documentos'][0]['moneda'], $r['documentos'][1]['contado'], $r['documentos'][1]['vendedor_id'], $r['documentos'][1]['plazo']]);
    }

    public function test_en_enero_la_ventana_llega_al_mes_pasado_de_hace_dos_anios(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-03 09:00', 'America/Mazatlan'));

        $this->assertSame('2025-02-01', $this->resumen()['desde']);
    }
}
