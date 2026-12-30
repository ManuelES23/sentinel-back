<?php

namespace App\Services\Abcsoft;

/** Existencias y movimientos de almacén de ABCSoft, sin ningún dato de dinero. Solo lectura. `$clave` es el IDEMPRESA. */
interface LectorInventario
{
    /**
     * Saldo de cada producto en cada almacén donde se ha movido, también los que ya quedaron en cero (traen su última venta).
     *
     * @param  list<string>  $fuera  claves que no son mercancía
     * @return list<array{producto_id: string, producto: string, linea: ?string, marca: ?string, unidad: ?string, almacen_id: int, almacen: string, existencia: float, ultima_venta: ?string}>
     *
     * @throws AbcsoftNoDisponible
     */
    public function existencias(int $clave, array $fuera): array;

    /**
     * Entradas y salidas de un producto, un renglón por documento y almacén, en el orden en que ocurrieron. `cantidad` va
     * siempre en positivo. Null si el producto no existe.
     *
     * @return list<array{entra: bool, tipo: string, folio: int, almacen: string, fecha: string, cantidad: float}>|null
     *
     * @throws AbcsoftNoDisponible
     */
    public function movimientos(int $clave, string $producto): ?array;
}
