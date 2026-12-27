<?php

namespace Tests\Feature\Ventas;

use App\Services\Abcsoft\AbcsoftNoDisponible;
use App\Services\Abcsoft\CarteraService;
use App\Services\Abcsoft\LectorCarteraSqlServer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connectors\SqlServerConnector;
use Illuminate\Support\Facades\DB;
use PDOException;
use Tests\TestCase;

/** Cuenta por cobrar de ABCSoft (diseño 2026-12-26-canagro-cartera). Solo SELECT, con datos inventados en SQLite. */
class LectorCarteraTest extends TestCase
{
    private const CONEXION = 'abcsoft_test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-26 20:00', 'America/Mazatlan'));

        config(['database.connections.'.self::CONEXION => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge(self::CONEXION);
        $c = DB::connection(self::CONEXION);
        $c->statement('CREATE TABLE CXC_CARGOS (IDEMPRESA integer, TIPOMOVIMIENTO text, FOLIO integer, INDICE integer, IDCLIENTE integer, RAZONSOCIAL text, IDVENDEDOR integer, FECHA text, FECHAVENCIMIENTO text, IDMONEDA text, IMPORTE real, IMPORTEMN real, ESTATUS text)');
        $c->statement('CREATE TABLE CXC_ABONOS (IDEMPRESA integer, TIPOMOVIMIENTO text, FOLIO integer, INDICE integer, TIPOMOVCARGO text, FOLIOCARGO integer, INDICECARGO integer, FECHA text, IMPORTE real, IMPORTEMN real, ESTATUS text)');
        $c->statement('CREATE TABLE CXC_CLIENTES (IDEMPRESA integer, ID integer, RAZONSOCIAL text, LIMITECREDITO real)');
        $c->statement('CREATE TABLE FAC_VENDEDORES (IDEMPRESA integer, ID integer, NOMBRE text)');
        foreach (['FAC_FACTURASDETALLE', 'FAC_REMISIONESDETALLE'] as $t) {
            $c->statement("CREATE TABLE {$t} (IDEMPRESA integer, TIPOMOVIMIENTO text, FOLIO integer, INDICE integer, DESCRIPCION text, CANTIDAD real, UNIDADDEVENTA text, TOTAL real, TOTALMN real, ESTATUS text)");
        }
        $c->table('CXC_CLIENTES')->insert([
            ['IDEMPRESA' => 2, 'ID' => 7, 'RAZONSOCIAL' => 'Agrícola Uno ', 'LIMITECREDITO' => 5000],
            ['IDEMPRESA' => 1, 'ID' => 7, 'RAZONSOCIAL' => 'Cliente de otra empresa', 'LIMITECREDITO' => 1],
        ]);
        $c->table('FAC_VENDEDORES')->insert(['IDEMPRESA' => 2, 'ID' => 3, 'NOMBRE' => 'Vendedora Tres ']);
    }

    /** @param array<string, mixed> $extra */
    private function cargo(int $folio, array $extra = []): void
    {
        DB::connection(self::CONEXION)->table('CXC_CARGOS')->insert($extra + [
            'IDEMPRESA' => 2, 'TIPOMOVIMIENTO' => 'FE', 'FOLIO' => $folio, 'INDICE' => 1, 'IDCLIENTE' => 7, 'RAZONSOCIAL' => 'Razón del cargo',
            'IDVENDEDOR' => 3, 'FECHA' => '2026-11-01 00:00:00.000', 'FECHAVENCIMIENTO' => '2026-12-01 00:00:00.000', 'IDMONEDA' => 'MN',
            'IMPORTE' => 1000, 'IMPORTEMN' => 1000, 'ESTATUS' => 'Activo',
        ]);
    }

    /** @param array<string, mixed> $extra */
    private function abono(int $folioCargo, float $importe, array $extra = []): void
    {
        DB::connection(self::CONEXION)->table('CXC_ABONOS')->insert($extra + [
            'IDEMPRESA' => 2, 'TIPOMOVIMIENTO' => 'RM', 'FOLIO' => 900, 'INDICE' => 1, 'TIPOMOVCARGO' => 'FE', 'FOLIOCARGO' => $folioCargo,
            'INDICECARGO' => 1, 'FECHA' => '2026-12-05 00:00:00.000', 'IMPORTE' => $importe, 'IMPORTEMN' => $importe, 'ESTATUS' => 'Activo',
        ]);
    }

    private function lector(string $conexion = self::CONEXION): LectorCarteraSqlServer
    {
        return new LectorCarteraSqlServer($conexion);
    }

    /** @return array<int, array<string, mixed>> por folio */
    private function cargos(): array
    {
        return collect($this->lector()->cargos(2))->keyBy('folio')->all();
    }

    public function test_sin_abonos_debe_todo(): void
    {
        $this->cargo(1);

        $this->assertSame([
            'tipo' => 'FE', 'folio' => 1, 'indice' => 1, 'cliente_id' => 7, 'cliente' => 'Agrícola Uno', 'limite_credito' => 5000.0,
            'vendedor' => 'Vendedora Tres', 'moneda' => 'MN', 'fecha' => '2026-11-01', 'vence' => '2026-12-01',
            'total' => 1000.0, 'total_mn' => 1000.0, 'saldo' => 1000.0, 'saldo_mn' => 1000.0,
        ], $this->cargos()[1]);
    }

    public function test_abono_parcial_y_varios_abonos(): void
    {
        $this->cargo(1);
        $this->abono(1, 200);
        $this->abono(1, 300.55, ['TIPOMOVIMIENTO' => 'NC']);

        $this->assertSame(499.45, $this->cargos()[1]['saldo']);
        $this->assertSame(1000.0, $this->cargos()[1]['total']);
    }

    public function test_abono_cancelado_o_de_otro_cargo_no_cuenta(): void
    {
        $this->cargo(1);
        $this->abono(1, 400, ['ESTATUS' => 'Cancelado']);
        $this->abono(1, 400, ['IDEMPRESA' => 1]);
        $this->abono(1, 400, ['TIPOMOVCARGO' => 'RM']);
        $this->abono(1, 400, ['INDICECARGO' => 2]);

        $this->assertSame(1000.0, $this->cargos()[1]['saldo']);
    }

    public function test_cargo_cancelado_pagado_de_mas_o_con_centavos_no_sale(): void
    {
        $this->cargo(1, ['ESTATUS' => 'Cancelado']);
        $this->cargo(2);
        $this->abono(2, 999);
        $this->cargo(3);
        $this->abono(3, 1200);
        $this->cargo(4);
        $this->abono(4, 998.99);
        $this->cargo(5, ['IDEMPRESA' => 1]);

        $this->assertSame([4], array_keys($this->cargos()));
    }

    public function test_dolares_pasan_a_pesos_al_tipo_de_cambio_de_la_factura(): void
    {
        $this->cargo(1, ['IDMONEDA' => 'DL', 'IMPORTE' => 100, 'IMPORTEMN' => 1800]);
        $this->abono(1, 40, ['IMPORTEMN' => 700]); // cobrado a 17.50: esa diferencia ya no se debe

        $c = $this->cargos()[1];
        $this->assertSame(['DL', 60.0, 1080.0], [$c['moneda'], $c['saldo'], $c['saldo_mn']]);
    }

    public function test_sin_cliente_ni_vendedor_en_catalogo_usa_lo_del_cargo(): void
    {
        $this->cargo(1, ['IDCLIENTE' => 99, 'IDVENDEDOR' => null]);

        $c = $this->cargos()[1];
        $this->assertSame(['Razón del cargo', null, null], [$c['cliente'], $c['vendedor'], $c['limite_credito']]);
    }

    public function test_resumen_marca_remisiones_y_cuenta_los_dias(): void
    {
        $this->cargo(1);
        $this->cargo(2, ['FECHAVENCIMIENTO' => '2026-12-26 00:00:00.000']);
        $this->cargo(3, ['TIPOMOVIMIENTO' => 'RM', 'FECHAVENCIMIENTO' => '2027-01-05 00:00:00.000']);

        $r = (new CarteraService($this->lector()))->resumen(2);

        $this->assertSame('2026-12-26', $r['hoy']);
        $this->assertSame([['id' => 7, 'nombre' => 'Agrícola Uno', 'limite_credito' => 5000.0]], $r['clientes']);
        $porFolio = collect($r['cargos'])->keyBy('folio');
        $this->assertSame([25, 0, -10], [$porFolio[1]['dias'], $porFolio[2]['dias'], $porFolio[3]['dias']]);
        $this->assertSame(['factura', 'factura', 'remision'], [$porFolio[1]['clase'], $porFolio[2]['clase'], $porFolio[3]['clase']]);
        $this->assertArrayNotHasKey('cliente', $porFolio[1]);
    }

    public function test_detalle_con_productos_y_abonos(): void
    {
        $this->cargo(1);
        $this->abono(1, 200);
        $this->abono(1, 50, ['ESTATUS' => 'Cancelado']);
        DB::connection(self::CONEXION)->table('FAC_FACTURASDETALLE')->insert([
            ['IDEMPRESA' => 2, 'TIPOMOVIMIENTO' => 'FE', 'FOLIO' => 1, 'INDICE' => 1, 'DESCRIPCION' => 'Herbicida ', 'CANTIDAD' => 8, 'UNIDADDEVENTA' => 'Litros', 'TOTAL' => 1000, 'TOTALMN' => 1000, 'ESTATUS' => 'Activo'],
            ['IDEMPRESA' => 1, 'TIPOMOVIMIENTO' => 'FE', 'FOLIO' => 1, 'INDICE' => 1, 'DESCRIPCION' => 'De otra empresa', 'CANTIDAD' => 1, 'UNIDADDEVENTA' => 'Litros', 'TOTAL' => 1, 'TOTALMN' => 1, 'ESTATUS' => 'Activo'],
        ]);

        $this->assertSame([
            'moneda' => 'MN', 'total' => 1000.0, 'total_mn' => 1000.0,
            'productos' => [['descripcion' => 'Herbicida', 'cantidad' => 8.0, 'unidad' => 'Litros', 'importe' => 1000.0, 'importe_mn' => 1000.0]],
            'abonos' => [['tipo' => 'RM', 'folio' => 900, 'fecha' => '2026-12-05', 'importe' => 200.0, 'importe_mn' => 200.0]],
        ], $this->lector()->detalle(2, 'FE', 1));
    }

    public function test_detalle_de_remision_lee_sus_productos(): void
    {
        $this->cargo(1, ['TIPOMOVIMIENTO' => 'RM']);
        DB::connection(self::CONEXION)->table('FAC_REMISIONESDETALLE')->insert(['IDEMPRESA' => 2, 'TIPOMOVIMIENTO' => 'RM', 'FOLIO' => 1, 'INDICE' => 1, 'DESCRIPCION' => 'Semilla', 'CANTIDAD' => 2, 'UNIDADDEVENTA' => 'Bolsa', 'TOTAL' => 1000, 'TOTALMN' => 1000, 'ESTATUS' => 'Activo']);

        $this->assertSame('Semilla', $this->lector()->detalle(2, 'RM', 1)['productos'][0]['descripcion']);
    }

    public function test_detalle_inexistente_o_de_otra_empresa_es_null(): void
    {
        $this->cargo(5, ['IDEMPRESA' => 1]);
        $this->cargo(6, ['ESTATUS' => 'Cancelado']);

        $this->assertNull($this->lector()->detalle(2, 'FE', 5));
        $this->assertNull($this->lector()->detalle(2, 'FE', 6));
    }

    public function test_falla_de_conexion_no_revela_datos_ni_multiplica_la_espera(): void
    {
        // Con este texto Laravel da la conexión por perdida y reintenta.
        $conector = new class extends SqlServerConnector
        {
            public int $intentos = 0;

            protected function createPdoConnection($dsn, $username, #[\SensitiveParameter] $password, $options)
            {
                $this->intentos++;

                throw new PDOException('SQLSTATE[HYT00]: [Microsoft][ODBC Driver 17 for SQL Server]Login timeout expired (servidor-secreto)');
            }
        };
        $this->app->instance('db.connector.sqlsrv', $conector);
        config(['database.connections.abc_rota' => ['driver' => 'sqlsrv', 'host' => 'servidor-secreto', 'database' => 'x', 'username' => 'x', 'password' => 'x', 'prefix' => '']]);

        try {
            $this->lector('abc_rota')->cargos(2);
            $this->fail('Debió fallar');
        } catch (AbcsoftNoDisponible $e) {
            $this->assertSame('ABCSoft no responde. Inténtalo de nuevo en un momento.', $e->getMessage());
            $this->assertNull($e->getPrevious());
            $this->assertLessThanOrEqual(2, $conector->intentos);
        }
    }
}
