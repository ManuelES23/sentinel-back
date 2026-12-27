<?php

namespace App\Services\Abcsoft;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;

/**
 * Venta de ABCSoft: facturas (`FAC_FACTURAS`) y las notas de crédito que les restan (`FAC_NOTASCREDITO`: devolución,
 * bonificación y anticipo). Importes de `SUBTOTALMN`: pesos, sin IVA ni IEPS. El costo es `COSTOINV`; `COSTOTOTAL` viene en 0.
 */
class LectorFacturacionSqlServer extends LectorAbcsoft implements LectorFacturacion
{
    private const CANCELADO = 'Cancelado';

    public function documentos(int $clave, string $desde, string $hasta): array
    {
        return $this->leer(fn (ConnectionInterface $db) => [
            'documentos' => [...$this->facturas($db, $clave, $desde, $hasta), ...$this->notas($db, $clave, $desde, $hasta)],
            'renglones' => [
                ...$this->renglones($db, 'FAC_FACTURAS', 'FAC_FACTURASDETALLE', [self::ACTIVO, self::CANCELADO], $clave, $desde, $hasta),
                ...$this->renglones($db, 'FAC_NOTASCREDITO', 'FAC_NOTASCREDITODETALLE', [self::ACTIVO], $clave, $desde, $hasta),
            ],
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function facturas(ConnectionInterface $db, int $clave, string $desde, string $hasta): array
    {
        return $this->enFechas($db->table('FAC_FACTURAS as d'), $clave, [self::ACTIVO, self::CANCELADO], $desde, $hasta)
            ->leftJoin('CXC_CLIENTES as k', fn (JoinClause $j) => $j->on('k.ID', '=', 'd.IDCLIENTE')->on('k.IDEMPRESA', '=', 'd.IDEMPRESA'))
            ->leftJoin('FAC_VENDEDORES as v', fn (JoinClause $j) => $j->on('v.ID', '=', 'd.IDVENDEDOR')->on('v.IDEMPRESA', '=', 'd.IDEMPRESA'))
            ->get([
                'd.TIPOMOVIMIENTO as tipo', 'd.FOLIO as folio', 'd.ESTATUS as estatus', 'd.IDCLIENTE as cliente_id', 'k.RAZONSOCIAL as cliente', 'd.RAZONSOCIAL as cliente_doc',
                'd.IDVENDEDOR as vendedor_id', 'v.NOMBRE as vendedor', 'd.IDMONEDA as moneda', 'd.FECHA as fecha', 'd.FECHAVENCIMIENTO as vence', 'd.DIASPLAZO as plazo',
                'd.IDFORMAPAGOSAT as forma', 'd.SUBTOTALMN as total',
            ])
            ->map(fn (object $f) => $this->documento($f, $this->texto($f->estatus) === self::ACTIVO ? 'factura' : 'cancelada', [
                'vence' => $this->fecha($f->vence),
                'plazo' => max(0, (int) $f->plazo),
                // PUE: se cobra al facturar y no genera cuenta por cobrar, aunque traiga días de plazo.
                'contado' => $this->texto($f->forma) === 'PUE',
                'de' => null,
            ]))->all();
    }

    /** @return list<array<string, mixed>> */
    private function notas(ConnectionInterface $db, int $clave, string $desde, string $hasta): array
    {
        // El vendedor es el de la factura que devuelve: la nota a veces trae el de quien la capturó.
        return $this->enFechas($db->table('FAC_NOTASCREDITO as d'), $clave, [self::ACTIVO], $desde, $hasta)
            ->leftJoin('FAC_FACTURAS as f', fn (JoinClause $j) => $j->on('f.TIPOMOVIMIENTO', '=', 'd.TIPOMOVFACT')->on('f.FOLIO', '=', 'd.FOLIOFACT')->on('f.IDEMPRESA', '=', 'd.IDEMPRESA'))
            ->leftJoin('CXC_CLIENTES as k', fn (JoinClause $j) => $j->on('k.ID', '=', 'd.IDCLIENTE')->on('k.IDEMPRESA', '=', 'd.IDEMPRESA'))
            ->leftJoin('FAC_VENDEDORES as vf', fn (JoinClause $j) => $j->on('vf.ID', '=', 'f.IDVENDEDOR')->on('vf.IDEMPRESA', '=', 'd.IDEMPRESA'))
            ->leftJoin('FAC_VENDEDORES as vn', fn (JoinClause $j) => $j->on('vn.ID', '=', 'd.IDVENDEDOR')->on('vn.IDEMPRESA', '=', 'd.IDEMPRESA'))
            ->get([
                'd.TIPOMOVIMIENTO as tipo', 'd.FOLIO as folio', 'd.IDCLIENTE as cliente_id', 'k.RAZONSOCIAL as cliente', 'd.RAZONSOCIAL as cliente_doc',
                'f.IDVENDEDOR as vendedor_factura', 'd.IDVENDEDOR as vendedor_nota', 'vf.NOMBRE as nombre_factura', 'vn.NOMBRE as nombre_nota',
                'd.IDMONEDA as moneda', 'd.FECHA as fecha', 'd.TIPOMOVFACT as de_tipo', 'd.FOLIOFACT as de_folio', 'd.SUBTOTALMN as total',
            ])
            ->map(function (object $n) {
                $n->vendedor_id = $n->vendedor_factura ?? $n->vendedor_nota;
                $n->vendedor = $n->vendedor_factura === null ? $n->nombre_nota : $n->nombre_factura;

                return $this->documento($n, 'nota', [
                    'vence' => null, 'plazo' => 0, 'contado' => false,
                    'de' => (int) $n->de_folio > 0 ? trim((string) $n->de_tipo).'-'.(int) $n->de_folio : null,
                ]);
            })->all();
    }

    /**
     * @param  list<string>  $estatus
     * @return list<array<string, mixed>>
     */
    private function renglones(ConnectionInterface $db, string $tabla, string $detalle, array $estatus, int $clave, string $desde, string $hasta): array
    {
        return $this->enFechas($db->table("{$tabla} as d"), $clave, $estatus, $desde, $hasta)
            ->join("{$detalle} as r", fn (JoinClause $j) => $j->on('r.TIPOMOVIMIENTO', '=', 'd.TIPOMOVIMIENTO')->on('r.FOLIO', '=', 'd.FOLIO')->on('r.IDEMPRESA', '=', 'd.IDEMPRESA'))
            ->leftJoin('INV_PRODUCTOS as p', fn (JoinClause $j) => $j->on('p.ID', '=', 'r.IDPRODUCTO')->on('p.IDEMPRESA', '=', 'r.IDEMPRESA'))
            ->leftJoin('INV_LINEAS as l', fn (JoinClause $j) => $j->on('l.ID', '=', 'p.IDLINEA')->on('l.IDEMPRESA', '=', 'p.IDEMPRESA'))
            ->orderBy('r.INDICE')
            ->get([
                'r.TIPOMOVIMIENTO as tipo', 'r.FOLIO as folio', 'r.IDPRODUCTO as producto_id', 'p.DESCRIPCION as producto', 'r.DESCRIPCION as descripcion', 'l.DESCRIPCION as linea',
                'r.UNIDADDEVENTA as unidad', 'r.CLASEPRODUCTO as clase', 'r.CANTIDAD as cantidad', 'r.SUBTOTALMN as venta', 'r.COSTOINV as costo',
            ])
            ->map(fn (object $r) => [
                'tipo' => trim((string) $r->tipo),
                'folio' => (int) $r->folio,
                'producto_id' => trim((string) $r->producto_id),
                'producto' => $this->texto($r->producto) ?? $this->texto($r->descripcion) ?? 'Sin descripción',
                'linea' => $this->texto($r->linea),
                'unidad' => $this->texto($r->unidad),
                'servicio' => $this->texto($r->clase) === 'Servicio',
                'cantidad' => round((float) $r->cantidad, 3),
                'venta' => round((float) $r->venta, 2),
                'costo' => (float) $r->costo > 0 ? round((float) $r->costo, 2) : null,
            ])->all();
    }

    /** @param list<string> $estatus */
    private function enFechas(Builder $consulta, int $clave, array $estatus, string $desde, string $hasta): Builder
    {
        // Con «T»: la sesión de SQL Server está en español y lee «2026-12-23» como año-día-mes.
        return $consulta->where('d.IDEMPRESA', $clave)->whereIn('d.ESTATUS', $estatus)
            ->where('d.FECHA', '>=', "{$desde}T00:00:00")->where('d.FECHA', '<=', "{$hasta}T23:59:59")
            ->orderBy('d.FECHA')->orderBy('d.TIPOMOVIMIENTO')->orderBy('d.FOLIO');
    }

    /**
     * @param  array<string, mixed>  $propio
     * @return array<string, mixed>
     */
    private function documento(object $d, string $clase, array $propio): array
    {
        return [
            'tipo' => trim((string) $d->tipo),
            'folio' => (int) $d->folio,
            'clase' => $clase,
            'cliente_id' => (int) $d->cliente_id,
            'cliente' => $this->texto($d->cliente) ?? $this->texto($d->cliente_doc) ?? 'Sin nombre',
            'vendedor_id' => $d->vendedor_id === null ? null : (int) $d->vendedor_id,
            'vendedor' => $this->texto($d->vendedor),
            'moneda' => $this->moneda($d->moneda),
            'fecha' => $this->fecha($d->fecha),
            'total' => round((float) $d->total, 2),
        ] + $propio;
    }
}
