<?php

namespace App\Services\Abcsoft;

/** Facturas de ABCSoft con lo que hace falta para saber qué comisión pagan. Solo lectura. `$clave` es el IDEMPRESA. */
interface LectorComisiones
{
    /**
     * Todas las facturas activas, con sus abonos (en la moneda de la factura, del más viejo al más nuevo) y sus notas de
     * crédito (en pesos y sin impuestos) hasta `$hasta` (Y-m-d, incluido). `pago` distingue lo que alguien pagó de una nota o de
     * un saldo que se perdonó; `capturado` es el día en que se registró, casi siempre después de su fecha.
     * Los renglones de una nota van por el índice del renglón de la factura que devuelven.
     *
     * @return list<array{folio: int, cliente_id: int, cliente: string, vendedor_id: ?int, vendedor: ?string, moneda: string, fecha: string, vence: string, forma: ?string, total: float, abonos: list<array{pago: bool, fecha: string, capturado: ?string, importe: float}>, notas: list<array{nota: string, fecha: string, total: float, renglones: array<int, array{venta: float, cantidad: float}>}>}>
     *
     * @throws AbcsoftNoDisponible
     */
    public function facturas(int $clave, string $hasta): array;

    /**
     * Renglones de esas facturas, en pesos y sin impuestos, por folio y luego por índice. `costo` es null si ABCSoft no lo tiene.
     *
     * @param  list<int>  $folios
     * @return array<int, array<int, array{producto_id: string, producto: string, linea: ?string, unidad: ?string, servicio: bool, cantidad: float, venta: float, costo: ?float}>>
     *
     * @throws AbcsoftNoDisponible
     */
    public function renglones(int $clave, array $folios): array;
}
