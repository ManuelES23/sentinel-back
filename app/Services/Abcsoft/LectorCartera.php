<?php

namespace App\Services\Abcsoft;

/** Cuenta por cobrar de ABCSoft. Solo lectura. `$clave` es el IDEMPRESA de config/abcsoft.php. */
interface LectorCartera
{
    /**
     * Cargos activos con saldo mayor a 1 en su moneda. Las fechas van como Y-m-d; `moneda` es MN o DL.
     *
     * @return list<array{tipo: string, folio: int, indice: int, cliente_id: int, cliente: string, limite_credito: ?float, vendedor: ?string, moneda: string, fecha: ?string, vence: ?string, total: float, total_mn: float, saldo: float, saldo_mn: float}>
     *
     * @throws AbcsoftNoDisponible
     */
    public function cargos(int $clave): array;

    /**
     * Productos y abonos de un cargo activo, o null si no existe.
     *
     * @return array{moneda: string, total: float, total_mn: float, productos: list<array<string, mixed>>, abonos: list<array<string, mixed>>}|null
     *
     * @throws AbcsoftNoDisponible
     */
    public function detalle(int $clave, string $tipo, int $folio): ?array;
}
