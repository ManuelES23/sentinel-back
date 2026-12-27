<?php

namespace App\Services\Abcsoft;

/** Facturas y notas de crédito de ABCSoft. Solo lectura. `$clave` es el IDEMPRESA de config/abcsoft.php. */
interface LectorFacturacion
{
    /**
     * Documentos del `$desde` al `$hasta` (Y-m-d, los dos incluidos) y sus renglones, en pesos y sin impuestos. Todo va en
     * positivo, también las notas. `costo` es null cuando ABCSoft no lo tiene; `de` es la factura que devuelve una nota.
     *
     * @return array{documentos: list<array{tipo: string, folio: int, clase: 'factura'|'nota'|'cancelada', cliente_id: int, cliente: string, vendedor_id: ?int, vendedor: ?string, moneda: string, fecha: ?string, vence: ?string, plazo: int, contado: bool, de: ?string, total: float}>, renglones: list<array{tipo: string, folio: int, producto_id: string, producto: string, linea: ?string, unidad: ?string, servicio: bool, cantidad: float, venta: float, costo: ?float}>}
     *
     * @throws AbcsoftNoDisponible
     */
    public function documentos(int $clave, string $desde, string $hasta): array;
}
