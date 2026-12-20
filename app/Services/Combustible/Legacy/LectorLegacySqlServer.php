<?php

namespace App\Services\Combustible\Legacy;

use Illuminate\Support\Facades\DB;

/**
 * Lee el historial de combustible del SQL Server del sistema viejo. Solo hace SELECT y solo de los
 * movimientos `ACTIVO = 'Si'`; nunca escribe. SQL ANSI (sin TOP ni ISNULL) para poder probarlo en SQLite.
 */
class LectorLegacySqlServer implements LectorLegacy
{
    public function __construct(private readonly ?string $conexion = null) {}

    public function leer(): array
    {
        $conexion = $this->conexion ?? (string) config('combustible.legacy.conexion');

        $registros = DB::connection($conexion)
            ->table('SEN_MYE_MOV_COMBUSTIBLE as m')
            ->leftJoin('SEN_INV_ACTIVOSFIJOS as t', 't.ID', '=', 'm.ID_TANQUE')
            ->leftJoin('SEN_INV_ACTIVOSFIJOS as a', 'a.ID', '=', 'm.ID_MAQUINARIA')
            ->leftJoin('SEN_GEN_LOTES as l', 'l.ID', '=', 'm.ID_LOTE')
            ->leftJoin('SEN_MYE_OPERADORES as o', 'o.ID', '=', 'm.ID_OPERADOR')
            ->leftJoin('SEN_GEN_ACTIVIDADESAGRICOLAS as ac', 'ac.ID', '=', 'm.ID_ACTIVIDAD')
            ->where('m.ACTIVO', 'Si')
            ->whereIn('m.TIPO_MOVIMIENTO', ['RELLENO', 'DESPACHO'])
            ->select([
                'm.ID as id',
                'm.TIPO_MOVIMIENTO as tipo',
                'm.FECHA as fecha',
                'm.HORA as hora',
                't.CODIGO as tanque_codigo',
                'a.CODIGO as maquina_codigo',
                'a.NOMBRE as maquina_nombre',
                'm.ID_LOTE as lote_id',
                'l.DESCRIPCION as lote_nombre',
                'o.NOMBRE as operador_nombre',
                'o.APELLIDO as operador_apellido',
                'ac.NOMBRE as actividad',
                'm.LITROS as litros',
                'm.OBSERVACIONES as observaciones',
                'm.ORIGEN_SYNC as origen_sync',
                'm.ID_EXTERNO as id_externo',
            ])
            ->orderBy('m.FECHA')
            ->orderBy('m.HORA')
            ->orderBy('m.ID')
            ->get();

        $filas = [];
        foreach ($registros as $r) {
            $filas[] = [
                'id' => (int) $r->id,
                'tipo' => strtoupper(trim((string) $r->tipo)),
                'fecha_hora' => $this->fechaHora($r->fecha, $r->hora),
                'tanque_codigo' => trim((string) $r->tanque_codigo),
                'maquina_codigo' => $this->texto($r->maquina_codigo),
                'maquina_nombre' => $this->texto($r->maquina_nombre),
                'lote_id' => $r->lote_id === null ? null : (int) $r->lote_id,
                'lote_nombre' => $this->texto($r->lote_nombre),
                'operador' => $this->texto(trim((string) $r->operador_nombre.' '.(string) $r->operador_apellido)),
                'actividad' => $this->texto($r->actividad),
                'litros' => (float) $r->litros,
                'observaciones' => $this->texto($r->observaciones),
                'origen_sync' => strtoupper(trim((string) $r->origen_sync)) === 'DISPENSADOR' ? 'DISPENSADOR' : 'MANUAL',
                'id_externo' => $this->texto($r->id_externo),
            ];
        }

        // El orden definitivo es el de la fecha y hora ya normalizadas (la HORA llega como texto).
        usort($filas, fn (array $a, array $b) => [$a['fecha_hora'], $a['id']] <=> [$b['fecha_hora'], $b['id']]);

        return $filas;
    }

    private function texto(mixed $valor): ?string
    {
        if ($valor === null) {
            return null;
        }
        $limpio = trim((string) $valor);

        return $limpio === '' ? null : $limpio;
    }

    /**
     * Une FECHA y HORA («05:29:51.0000000» → «05:29:51»); sin hora válida queda 00:00:00. Una FECHA ilegible
     * devuelve null: el planificador la manda a inválidas («Fecha ilegible.»), nunca a una fecha inventada.
     */
    private function fechaHora(mixed $fecha, mixed $hora): ?string
    {
        if (preg_match('/(\d{4})-(\d{2})-(\d{2})/', (string) $fecha, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        $dia = $m[0];

        $horaTexto = '00:00:00';
        if ($hora !== null && preg_match('/(\d{1,2}):(\d{2})(?::(\d{2}))?/', (string) $hora, $h) === 1) {
            $horaTexto = sprintf('%02d:%02d:%02d', (int) $h[1], (int) $h[2], (int) ($h[3] ?? 0));
        }

        return $dia.' '.$horaTexto;
    }
}
