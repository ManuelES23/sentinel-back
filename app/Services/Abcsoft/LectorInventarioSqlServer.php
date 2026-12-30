<?php

namespace App\Services\Abcsoft;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;

/**
 * ABCSoft no guarda existencias: son las entradas menos las salidas activas (`INV_ENTRADASDETALLE`, `INV_SALIDASDETALLE`). Un
 * traspaso ya viene como una salida y una entrada. `CANTIDADSALIDAS` y `AGOTADA` no sirven: ABCSoft no las mantiene.
 */
class LectorInventarioSqlServer extends LectorAbcsoft implements LectorInventario
{
    public function existencias(int $clave, array $fuera): array
    {
        return $this->leer(function (ConnectionInterface $db) use ($clave, $fuera) {
            // Todas las columnas con nombre en las dos mitades: SQL Server lo exige (SQLite no se queja).
            $movimientos = $this->activos($db, 'INV_ENTRADASDETALLE', $clave)->selectRaw('IDPRODUCTO, IDALMACEN, CANTIDAD as cantidad, NULL as venta')
                ->unionAll($this->activos($db, 'INV_SALIDASDETALLE', $clave)->selectRaw(
                    'IDPRODUCTO, IDALMACEN, 0 - CANTIDAD as cantidad, CASE WHEN TIPOMOVIMIENTO IN ('.implode(', ', array_fill(0, count(InventarioService::VENTAS), '?')).') THEN FECHA END as venta',
                    InventarioService::VENTAS,
                ));
            $saldos = $db->query()->fromSub($movimientos, 'm')->groupBy('IDPRODUCTO', 'IDALMACEN')
                ->selectRaw('IDPRODUCTO, IDALMACEN, SUM(cantidad) as existencia, MAX(venta) as ultima_venta');
            // Una sola presentación por producto (revisado el 2026-12-29); agrupar evita duplicar existencias si algún día hay dos.
            $unidades = $db->table('INV_PRESENTACIONESPRODUCTOS')->where('IDEMPRESA', $clave)->groupBy('IDPRODUCTO')->selectRaw('IDPRODUCTO, MAX(UNIDAD1) as unidad, MAX(IDUNIDADMEDIDA1) as unidad_clave');

            return $db->query()->fromSub($saldos, 's')
                ->leftJoin('INV_PRODUCTOS as p', fn (JoinClause $j) => $j->on('p.ID', '=', 's.IDPRODUCTO')->where('p.IDEMPRESA', $clave))
                ->leftJoin('INV_LINEAS as l', fn (JoinClause $j) => $j->on('l.ID', '=', 'p.IDLINEA')->where('l.IDEMPRESA', $clave))
                ->leftJoin('INV_MARCAS as mc', fn (JoinClause $j) => $j->on('mc.ID', '=', 'p.IDMARCA')->where('mc.IDEMPRESA', $clave))
                ->leftJoin('INV_ALMACENES as a', fn (JoinClause $j) => $j->on('a.ID', '=', 's.IDALMACEN')->where('a.IDEMPRESA', $clave))
                ->leftJoinSub($unidades, 'u', 'u.IDPRODUCTO', '=', 's.IDPRODUCTO')
                ->whereNotIn('s.IDPRODUCTO', $fuera)
                ->orderBy('s.IDPRODUCTO')->orderBy('s.IDALMACEN')
                ->get([
                    's.IDPRODUCTO as producto_id', 'p.DESCRIPCION as producto', 'l.DESCRIPCION as linea', 'mc.DESCRIPCION as marca', 'u.unidad', 'u.unidad_clave', 's.IDALMACEN as almacen_id', 'a.NOMBRE as almacen',
                    's.existencia', 's.ultima_venta',
                ])
                ->map(fn (object $f) => [
                    'producto_id' => trim((string) $f->producto_id),
                    'producto' => $this->texto($f->producto) ?? 'Sin descripción',
                    'linea' => $this->texto($f->linea),
                    'marca' => $this->texto($f->marca),
                    'unidad' => $this->unidad($f->unidad, $f->unidad_clave),
                    'almacen_id' => (int) $f->almacen_id,
                    'almacen' => $this->texto($f->almacen) ?? "Almacén {$f->almacen_id}",
                    'existencia' => round((float) $f->existencia, 3),
                    'ultima_venta' => $this->fecha($f->ultima_venta),
                ])->all();
        });
    }

    public function movimientos(int $clave, string $producto): ?array
    {
        return $this->leer(function (ConnectionInterface $db) use ($clave, $producto) {
            if (! $db->table('INV_PRODUCTOS')->where('IDEMPRESA', $clave)->where('ID', $producto)->exists()) {
                return null;
            }
            $almacenes = $db->table('INV_ALMACENES')->where('IDEMPRESA', $clave)->pluck('NOMBRE', 'ID');
            $lado = fn (string $tabla, bool $entra) => $this->activos($db, $tabla, $clave)->where('IDPRODUCTO', $producto)
                ->groupBy('TIPOMOVIMIENTO', 'FOLIO', 'IDALMACEN', 'FECHA')
                ->selectRaw('TIPOMOVIMIENTO as tipo, FOLIO as folio, IDALMACEN as almacen_id, FECHA as fecha, SUM(CANTIDAD) as cantidad')
                ->get()->map(fn (object $m) => [
                    'entra' => $entra,
                    'tipo' => trim((string) $m->tipo),
                    'folio' => (int) $m->folio,
                    'almacen' => $this->texto($almacenes[$m->almacen_id] ?? null) ?? "Almacén {$m->almacen_id}",
                    'fecha' => (string) $this->fecha($m->fecha),
                    'cantidad' => round((float) $m->cantidad, 3),
                ])->all();

            $todos = [...$lado('INV_ENTRADASDETALLE', true), ...$lado('INV_SALIDASDETALLE', false)];
            // Las entradas del día van primero: con la hora de captura el saldo pasaría por negativos que no existieron.
            usort($todos, fn (array $a, array $b) => [$a['fecha'], ! $a['entra'], $a['tipo'], $a['folio']] <=> [$b['fecha'], ! $b['entra'], $b['tipo'], $b['folio']]);

            return $todos;
        });
    }

    private function activos(ConnectionInterface $db, string $tabla, int $clave): Builder
    {
        return $db->table($tabla)->where('IDEMPRESA', $clave)->where('ESTATUS', self::ACTIVO);
    }

    /** ABCSoft trae la unidad a mano y en singular o plural: «Litros», «LITRO», «Kilogramo» o «null]». Si falta, vale su clave. */
    private function unidad(mixed $valor, mixed $clave): ?string
    {
        $texto = $this->texto($valor);

        return match (mb_strtolower($texto ?? '')) {
            '', 'null]' => in_array($this->texto($clave), ['PZA', 'PZS'], true) ? 'Piezas' : null,
            'litro' => 'Litros',
            'kilogramo' => 'Kilogramos',
            'cubeta' => 'Cubetas',
            default => $texto,
        };
    }
}
