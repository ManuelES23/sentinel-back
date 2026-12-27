<?php

namespace App\Services\Abcsoft;

use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;

/**
 * Base de lo que lee ABCSoft. Solo SELECT, SQL ANSI (sin TOP ni ISNULL) para poder probarlo en SQLite y siempre por
 * `leer()`, que no deja salir datos de la conexión.
 */
abstract class LectorAbcsoft
{
    protected const ACTIVO = 'Activo';

    public function __construct(private readonly ?string $conexion = null) {}

    /**
     * @template T
     *
     * @param  Closure(ConnectionInterface): T  $consulta
     * @return T
     */
    protected function leer(Closure $consulta): mixed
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

    protected function moneda(mixed $valor): string
    {
        return strtoupper(trim((string) $valor)) === 'DL' ? 'DL' : 'MN';
    }

    protected function texto(mixed $valor): ?string
    {
        $limpio = trim((string) $valor);

        return $limpio === '' ? null : $limpio;
    }

    protected function fecha(mixed $valor): ?string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $valor, $m) === 1 ? $m[0] : null;
    }
}
