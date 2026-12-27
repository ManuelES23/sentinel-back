<?php

namespace App\Services\Abcsoft;

use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;

/**
 * Lee la cuenta por cobrar de ABCSoft. Solo hace SELECT; SQL ANSI (sin TOP ni ISNULL) para poder probarlo en SQLite.
 *
 * El saldo sale de los abonos (`CXC_ABONOS`), no de `SALDADO` ni `IMPORTEPAGOS` de `CXC_CARGOS`: ABCSoft no los
 * mantiene. Las ventas de contado no tienen cargo, así que no aparecen.
 */
class LectorCarteraSqlServer implements LectorCartera
{
    private const ACTIVO = 'Activo';

    /** Saldos de un peso o un dólar, o menos, son redondeos. */
    private const SALDO_MINIMO = 1;

    public function __construct(private readonly ?string $conexion = null) {}

    public function cargos(int $clave): array
    {
        return $this->leer(function (ConnectionInterface $db) use ($clave) {
            $abonos = $db->table('CXC_ABONOS')
                ->where('IDEMPRESA', $clave)
                ->where('ESTATUS', self::ACTIVO)
                ->groupBy('TIPOMOVCARGO', 'FOLIOCARGO', 'INDICECARGO')
                ->select('TIPOMOVCARGO', 'FOLIOCARGO', 'INDICECARGO')
                ->selectRaw('SUM(IMPORTE) as abonado');

            $filas = $db->table('CXC_CARGOS as c')
                ->leftJoinSub($abonos, 'a', fn (JoinClause $j) => $j
                    ->on('a.TIPOMOVCARGO', '=', 'c.TIPOMOVIMIENTO')
                    ->on('a.FOLIOCARGO', '=', 'c.FOLIO')
                    ->on('a.INDICECARGO', '=', 'c.INDICE'))
                ->leftJoin('CXC_CLIENTES as k', fn (JoinClause $j) => $j->on('k.ID', '=', 'c.IDCLIENTE')->on('k.IDEMPRESA', '=', 'c.IDEMPRESA'))
                ->leftJoin('FAC_VENDEDORES as v', fn (JoinClause $j) => $j->on('v.ID', '=', 'c.IDVENDEDOR')->on('v.IDEMPRESA', '=', 'c.IDEMPRESA'))
                ->where('c.IDEMPRESA', $clave)
                ->where('c.ESTATUS', self::ACTIVO)
                ->whereRaw('c.IMPORTE - COALESCE(a.abonado, 0) > ?', [self::SALDO_MINIMO])
                ->orderBy('c.FECHAVENCIMIENTO')->orderBy('c.TIPOMOVIMIENTO')->orderBy('c.FOLIO')
                ->get([
                    'c.TIPOMOVIMIENTO as tipo', 'c.FOLIO as folio', 'c.INDICE as indice', 'c.IDCLIENTE as cliente_id',
                    'k.RAZONSOCIAL as cliente', 'c.RAZONSOCIAL as cliente_cargo', 'k.LIMITECREDITO as limite', 'v.NOMBRE as vendedor',
                    'c.IDMONEDA as moneda', 'c.FECHA as fecha', 'c.FECHAVENCIMIENTO as vence', 'c.IMPORTE as total',
                    'c.IMPORTEMN as total_mn', 'a.abonado',
                ]);

            $cargos = [];
            foreach ($filas as $f) {
                $saldo = round((float) $f->total - (float) $f->abonado, 2);
                if ($saldo <= self::SALDO_MINIMO) {
                    continue;
                }
                $cargos[] = [
                    'tipo' => trim((string) $f->tipo),
                    'folio' => (int) $f->folio,
                    'indice' => (int) $f->indice,
                    'cliente_id' => (int) $f->cliente_id,
                    'cliente' => $this->texto($f->cliente) ?? $this->texto($f->cliente_cargo) ?? 'Sin nombre',
                    'limite_credito' => (float) $f->limite > 0 ? (float) $f->limite : null,
                    'vendedor' => $this->texto($f->vendedor),
                    'moneda' => $this->moneda($f->moneda),
                    'fecha' => $this->fecha($f->fecha),
                    'vence' => $this->fecha($f->vence),
                    'total' => round((float) $f->total, 2),
                    'total_mn' => round((float) $f->total_mn, 2),
                    'saldo' => $saldo,
                    // Al tipo de cambio de la factura. Restar los abonos en pesos dejaría la diferencia cambiaria de lo ya cobrado.
                    'saldo_mn' => round($saldo * (float) $f->total_mn / (float) $f->total, 2),
                ];
            }

            return $cargos;
        });
    }

    /** Tipo y folio bastan: en ABCSoft cada documento de Canes tiene un solo cargo (INDICE 1), revisado el 2026-12-26. */
    public function detalle(int $clave, string $tipo, int $folio): ?array
    {
        return $this->leer(function (ConnectionInterface $db) use ($clave, $tipo, $folio) {
            $llave = ['IDEMPRESA' => $clave, 'ESTATUS' => self::ACTIVO];
            $cargo = $db->table('CXC_CARGOS')->where($llave)->where('TIPOMOVIMIENTO', $tipo)->where('FOLIO', $folio)
                ->first(['IDMONEDA as moneda', 'IMPORTE as total', 'IMPORTEMN as total_mn']);
            if (! $cargo) {
                return null;
            }

            $productos = $db->table($tipo === CarteraService::REMISION ? 'FAC_REMISIONESDETALLE' : 'FAC_FACTURASDETALLE')
                ->where($llave)->where('TIPOMOVIMIENTO', $tipo)->where('FOLIO', $folio)->orderBy('INDICE')
                ->get(['DESCRIPCION as descripcion', 'CANTIDAD as cantidad', 'UNIDADDEVENTA as unidad', 'TOTAL as importe', 'TOTALMN as importe_mn']);
            $abonos = $db->table('CXC_ABONOS')->where($llave)->where('TIPOMOVCARGO', $tipo)->where('FOLIOCARGO', $folio)
                ->orderBy('FECHA')->orderBy('FOLIO')
                ->get(['TIPOMOVIMIENTO as tipo', 'FOLIO as folio', 'FECHA as fecha', 'IMPORTE as importe', 'IMPORTEMN as importe_mn']);

            return [
                'moneda' => $this->moneda($cargo->moneda),
                'total' => round((float) $cargo->total, 2),
                'total_mn' => round((float) $cargo->total_mn, 2),
                'productos' => $productos->map(fn ($p) => [
                    'descripcion' => $this->texto($p->descripcion) ?? 'Sin descripción',
                    'cantidad' => (float) $p->cantidad,
                    'unidad' => $this->texto($p->unidad),
                    'importe' => round((float) $p->importe, 2),
                    'importe_mn' => round((float) $p->importe_mn, 2),
                ])->all(),
                'abonos' => $abonos->map(fn ($a) => [
                    'tipo' => trim((string) $a->tipo),
                    'folio' => (int) $a->folio,
                    'fecha' => $this->fecha($a->fecha),
                    'importe' => round((float) $a->importe, 2),
                    'importe_mn' => round((float) $a->importe_mn, 2),
                ])->all(),
            ];
        });
    }

    /**
     * @template T
     *
     * @param  Closure(ConnectionInterface): T  $consulta
     * @return T
     */
    private function leer(Closure $consulta): mixed
    {
        try {
            $db = DB::connection($this->conexion ?? (string) config('abcsoft.conexion'));
            // Conectar aparte: si falla dentro de la consulta, Laravel lo reintenta todo otra vez y la espera se duplica.
            $db->getPdo();

            return $consulta($db);
        } catch (PDOException $e) {
            // QueryException extiende PDOException. Solo el código: el mensaje trae servidor, usuario y SQL.
            Log::warning('ABCSoft no respondió', ['codigo' => (string) $e->getCode()]);

            throw new AbcsoftNoDisponible;
        }
    }

    private function moneda(mixed $valor): string
    {
        return strtoupper(trim((string) $valor)) === 'DL' ? 'DL' : 'MN';
    }

    private function texto(mixed $valor): ?string
    {
        $limpio = trim((string) $valor);

        return $limpio === '' ? null : $limpio;
    }

    private function fecha(mixed $valor): ?string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $valor, $m) === 1 ? $m[0] : null;
    }
}
