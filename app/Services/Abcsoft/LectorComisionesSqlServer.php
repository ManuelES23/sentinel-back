<?php

namespace App\Services\Abcsoft;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;

/**
 * Lo que paga comisión en ABCSoft: facturas (`FE`), lo que se les ha abonado (`CXC_ABONOS`) y lo que se les ha devuelto
 * (`FAC_NOTASCREDITO`). El saldo se lleva con `IMPORTE`, en la moneda de la factura; la venta y el costo, en pesos.
 */
class LectorComisionesSqlServer extends LectorAbcsoft implements LectorComisiones
{
    private const FACTURA = 'FE';

    /** Notas que quitan venta: devolución y bonificación. El anticipo aplicado (`EA`) es dinero que ya se había recibido. */
    private const NOTAS = ['DV', 'NC'];

    /** Folios por consulta: SQL Server admite 2,100 parámetros. */
    private const LOTE = 1000;

    public function facturas(int $clave, string $hasta): array
    {
        return $this->leer(function (ConnectionInterface $db) use ($clave, $hasta) {
            $abonos = $this->abonos($db, $clave, $hasta);
            $notas = $this->notas($db, $clave, $hasta);

            return $this->activos($db, 'FAC_FACTURAS', 'f', $clave)
                ->leftJoin('CXC_CLIENTES as k', fn (JoinClause $j) => $j->on('k.ID', '=', 'f.IDCLIENTE')->on('k.IDEMPRESA', '=', 'f.IDEMPRESA'))
                ->leftJoin('FAC_VENDEDORES as v', fn (JoinClause $j) => $j->on('v.ID', '=', 'f.IDVENDEDOR')->on('v.IDEMPRESA', '=', 'f.IDEMPRESA'))
                ->where('f.TIPOMOVIMIENTO', self::FACTURA)->where('f.FECHA', '<=', "{$hasta}T23:59:59")
                ->orderBy('f.FOLIO')
                ->get([
                    'f.FOLIO as folio', 'f.IDCLIENTE as cliente_id', 'k.RAZONSOCIAL as cliente', 'f.RAZONSOCIAL as cliente_doc', 'f.IDVENDEDOR as vendedor_id', 'v.NOMBRE as vendedor',
                    'f.IDMONEDA as moneda', 'f.FECHA as fecha', 'f.FECHAVENCIMIENTO as vence', 'f.IDFORMAPAGOSAT as forma', 'f.TOTAL as total',
                ])
                ->map(fn (object $f) => [
                    'folio' => (int) $f->folio,
                    'cliente_id' => (int) $f->cliente_id,
                    'cliente' => $this->texto($f->cliente) ?? $this->texto($f->cliente_doc) ?? 'Sin nombre',
                    // Sin vendedor, o con uno que ya borraron del catálogo: no hay a quién pagarle.
                    'vendedor_id' => $this->texto($f->vendedor) === null ? null : (int) $f->vendedor_id,
                    'vendedor' => $this->texto($f->vendedor),
                    'moneda' => $this->moneda($f->moneda),
                    'fecha' => (string) $this->fecha($f->fecha),
                    'vence' => $this->fecha($f->vence) ?? (string) $this->fecha($f->fecha),
                    'forma' => $this->texto($f->forma),
                    'total' => round((float) $f->total, 2),
                    'abonos' => $abonos[(int) $f->folio] ?? [],
                    'notas' => $notas[(int) $f->folio] ?? [],
                ])->all();
        });
    }

    public function renglones(int $clave, array $folios): array
    {
        return $this->leer(function (ConnectionInterface $db) use ($clave, $folios) {
            $salida = [];
            foreach (array_chunk($folios, self::LOTE) as $lote) {
                $filas = $this->activos($db, 'FAC_FACTURASDETALLE', 'r', $clave)
                    ->leftJoin('INV_PRODUCTOS as p', fn (JoinClause $j) => $j->on('p.ID', '=', 'r.IDPRODUCTO')->on('p.IDEMPRESA', '=', 'r.IDEMPRESA'))
                    ->leftJoin('INV_LINEAS as l', fn (JoinClause $j) => $j->on('l.ID', '=', 'p.IDLINEA')->on('l.IDEMPRESA', '=', 'p.IDEMPRESA'))
                    ->where('r.TIPOMOVIMIENTO', self::FACTURA)->whereIn('r.FOLIO', $lote)
                    ->orderBy('r.FOLIO')->orderBy('r.INDICE')
                    ->get([
                        'r.FOLIO as folio', 'r.INDICE as indice', 'r.IDPRODUCTO as producto_id', 'p.DESCRIPCION as producto', 'r.DESCRIPCION as descripcion', 'l.DESCRIPCION as linea',
                        'r.UNIDADDEVENTA as unidad', 'r.CLASEPRODUCTO as clase', 'r.CANTIDAD as cantidad', 'r.SUBTOTALMN as venta', 'r.COSTOINV as costo',
                    ]);
                foreach ($filas as $r) {
                    $salida[(int) $r->folio][(int) $r->indice] = [
                        'producto_id' => trim((string) $r->producto_id),
                        'producto' => $this->texto($r->producto) ?? $this->texto($r->descripcion) ?? 'Sin descripción',
                        'linea' => $this->texto($r->linea),
                        'unidad' => $this->texto($r->unidad),
                        'servicio' => $this->texto($r->clase) === 'Servicio',
                        'cantidad' => round((float) $r->cantidad, 3),
                        'venta' => round((float) $r->venta, 2),
                        'costo' => (float) $r->costo > 0 ? round((float) $r->costo, 2) : null,
                    ];
                }
            }

            return $salida;
        });
    }

    /** @return array<int, list<array{pago: bool, fecha: string, capturado: ?string, importe: float}>> por folio */
    private function abonos(ConnectionInterface $db, int $clave, string $hasta): array
    {
        $salida = [];
        $filas = $this->activos($db, 'CXC_ABONOS', 'a', $clave)
            ->where('a.TIPOMOVCARGO', self::FACTURA)->where('a.FECHA', '<=', "{$hasta}T23:59:59")
            ->orderBy('a.FECHA')->orderBy('a.TIPOMOVIMIENTO')->orderBy('a.FOLIO')
            ->get(['a.FOLIOCARGO as folio', 'a.TIPOMOVIMIENTO as tipo', 'a.FECHA as fecha', 'a.FECHACAPTURA as capturado', 'a.CONCEPTO as concepto', 'a.IMPORTE as importe']);
        foreach ($filas as $a) {
            $salida[(int) $a->folio][] = [
                'pago' => ! in_array(trim((string) $a->tipo), self::NOTAS, true) && ! $this->perdonado((string) $a->concepto),
                'fecha' => (string) $this->fecha($a->fecha),
                'capturado' => $this->fecha($a->capturado),
                'importe' => (float) $a->importe,
            ];
        }

        return $salida;
    }

    /** Un ajuste «Depuracion…» borra un saldo que nadie pagó, salvo que diga que la factura ya se había cobrado. */
    private function perdonado(string $concepto): bool
    {
        return stripos($concepto, 'depurac') !== false && stripos($concepto, 'cobrada') === false;
    }

    /** @return array<int, list<array{nota: string, fecha: string, total: float, renglones: array<int, array{venta: float, cantidad: float}>}>> por folio */
    private function notas(ConnectionInterface $db, int $clave, string $hasta): array
    {
        $deFacturas = fn (string $tabla, string $alias) => $this->activos($db, $tabla, $alias, $clave)
            ->whereIn("{$alias}.TIPOMOVIMIENTO", self::NOTAS)->where("{$alias}.TIPOMOVFACT", self::FACTURA)->where("{$alias}.FECHA", '<=', "{$hasta}T23:59:59");

        $renglones = [];
        foreach ($deFacturas('FAC_NOTASCREDITODETALLE', 'r')->get(['r.TIPOMOVIMIENTO as tipo', 'r.FOLIO as folio', 'r.INDICEFACT as indice', 'r.SUBTOTALMN as venta', 'r.CANTIDAD as cantidad']) as $r) {
            $suyo = &$renglones[trim((string) $r->tipo).'-'.(int) $r->folio][(int) $r->indice];
            $suyo = ['venta' => round(($suyo['venta'] ?? 0) + (float) $r->venta, 2), 'cantidad' => round(($suyo['cantidad'] ?? 0) + (float) $r->cantidad, 3)];
            unset($suyo);
        }

        // Una bonificación se puede repartir entre varias facturas: a cada una le toca lo que se le abonó.
        $aplicado = [];
        $abonos = $this->activos($db, 'CXC_ABONOS', 'a', $clave)
            ->where('a.TIPOMOVCARGO', self::FACTURA)->whereIn('a.TIPOMOVIMIENTO', self::NOTAS)->where('a.FECHA', '<=', "{$hasta}T23:59:59")
            ->get(['a.TIPOMOVIMIENTO as tipo', 'a.FOLIO as folio', 'a.FOLIOCARGO as factura', 'a.IMPORTEMN as importe']);
        foreach ($abonos as $a) {
            $nota = trim((string) $a->tipo).'-'.(int) $a->folio;
            $aplicado[$nota][(int) $a->factura] = ($aplicado[$nota][(int) $a->factura] ?? 0) + (float) $a->importe;
        }

        $salida = [];
        $notas = $deFacturas('FAC_NOTASCREDITO', 'n')->orderBy('n.FECHA')->orderBy('n.TIPOMOVIMIENTO')->orderBy('n.FOLIO')
            ->get(['n.TIPOMOVIMIENTO as tipo', 'n.FOLIO as folio', 'n.FOLIOFACT as factura', 'n.FECHA as fecha', 'n.SUBTOTALMN as subtotal', 'n.TOTALMN as total']);
        foreach ($notas as $n) {
            $nota = trim((string) $n->tipo).'-'.(int) $n->folio;
            $suyos = $renglones[$nota] ?? [];
            // La que trae productos es de su factura; también la que no se abonó (las de contado no tienen cargo).
            $partes = $suyos === [] && isset($aplicado[$nota]) && (float) $n->total > 0
                ? array_map(fn (float $importe) => $importe * (float) $n->subtotal / (float) $n->total, $aplicado[$nota])
                : [(int) $n->factura => (float) $n->subtotal];
            foreach ($partes as $factura => $subtotal) {
                $salida[$factura][] = ['nota' => $nota, 'fecha' => (string) $this->fecha($n->fecha), 'total' => round($subtotal, 2), 'renglones' => $suyos];
            }
        }

        return $salida;
    }

    private function activos(ConnectionInterface $db, string $tabla, string $alias, int $clave): Builder
    {
        return $db->table("{$tabla} as {$alias}")->where("{$alias}.IDEMPRESA", $clave)->where("{$alias}.ESTATUS", self::ACTIVO);
    }
}
