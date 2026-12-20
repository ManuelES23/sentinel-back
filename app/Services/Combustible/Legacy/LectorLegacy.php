<?php

namespace App\Services\Combustible\Legacy;

/** Origen de los movimientos de combustible del sistema viejo. Solo lectura. */
interface LectorLegacy
{
    /**
     * Movimientos activos, en orden de fecha, hora e id. Todas las claves siempre presentes:
     * `id`, `tipo` (RELLENO|DESPACHO), `fecha_hora` (Y-m-d H:i:s, o null si la FECHA es ilegible),`tanque_codigo`, `maquina_codigo`,
     * `maquina_nombre`, `lote_id`, `lote_nombre`, `operador`, `actividad`, `litros`, `observaciones`,
     * `origen_sync` (MANUAL|DISPENSADOR), `id_externo`.
     *
     * @return list<array<string, mixed>>
     */
    public function leer(): array;
}
