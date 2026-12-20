<?php

namespace App\Services\Combustible\Legacy;

use App\Support\Combustible\ClaveExterna;

/**
 * Convierte el historial viejo de combustible en filas para `LibroTanque::registrarMasivo`.
 *
 * Es una función pura de las filas y del contexto: sin base de datos, sin reloj. Siempre se planifica
 * TODO el historial (el importador descarta después lo que ya existe por `legacy_id`), y el resultado no
 * depende del orden en que lleguen las filas: se ordenan por fecha, hora e id antes de aplicar las reglas.
 */
class PlanificadorLegacy
{
    /** Diferencia máxima de litros para emparejar duplicados y traspasos con rellenos. */
    private const TOLERANCIA_LITROS = 0.5;

    public const MOTIVO_VEHICULO = 'vehiculo_sin_ligar';

    public const MOTIVO_LOTE = 'lote_sin_ligar';

    /**
     * @param  list<array<string, mixed>>  $filas  filas de `LectorLegacy::leer()`
     * @param  array{tanques: array<string, int>, tanque_con_dispensador_id: int, maquinas: array<string, int>, lotes: array<string, array{lote_id: ?int, es_todos: bool}>}  $contexto
     * @return array{filas: list<array<string, mixed>>, reporte: array<string, mixed>}
     */
    public function planificar(array $filas, array $contexto): array
    {
        $reporte = [
            'rellenos_ignorados' => [],
            'duplicados_descartados' => [],
            'traspasos_empatados' => 0,
            'rellenos_sin_salida' => [],
            'invalidas' => [],
            'ids_externos_repetidos' => [],
            'maquinas_sin_ligar' => [],
            'lotes_sin_ligar' => [],
        ];

        $tanques = $contexto['tanques'];
        $tallerId = (int) $contexto['tanque_con_dispensador_id'];

        usort($filas, fn (array $a, array $b) => [(string) $a['fecha_hora'], (int) $a['id']] <=> [(string) $b['fecha_hora'], (int) $b['id']]);

        // Regla 1: fecha ilegible, litros no positivos, tanque desconocido e id_externo repetido (queda el primero).
        $validas = [];
        $vistos = [];
        foreach ($filas as $fila) {
            $id = (int) $fila['id'];
            if ($fila['fecha_hora'] === null || $fila['fecha_hora'] === '') {
                $reporte['invalidas'][] = ['id' => $id, 'motivo' => 'Fecha ilegible.'];

                continue;
            }
            if ((float) $fila['litros'] <= 0) {
                $reporte['invalidas'][] = ['id' => $id, 'motivo' => 'Litros menores o iguales a cero.'];

                continue;
            }
            if (! isset($tanques[$fila['tanque_codigo']])) {
                $reporte['invalidas'][] = ['id' => $id, 'motivo' => 'El tanque «'.$fila['tanque_codigo'].'» no existe en el sistema.'];

                continue;
            }
            $externo = $this->externo($fila);
            if ($externo !== null) {
                if (isset($vistos[$externo])) {
                    $reporte['ids_externos_repetidos'][] = $id;

                    continue;
                }
                $vistos[$externo] = true;
            }
            $fila['_tanque_id'] = (int) $tanques[$fila['tanque_codigo']];
            $validas[] = $fila;
        }

        // Regla 2: los rellenos del tanque con dispensador los sustituyen las facturas.
        $rellenos = [];
        $despachos = [];
        foreach ($validas as $fila) {
            if ($fila['tipo'] === 'RELLENO') {
                if ($fila['_tanque_id'] === $tallerId) {
                    $reporte['rellenos_ignorados'][] = (int) $fila['id'];
                } else {
                    $rellenos[] = $fila;
                }
            } else {
                $despachos[] = $fila;
            }
        }

        // Regla 3: despacho manual del tanque con dispensador que ya registró el dispensador.
        $despachos = $this->quitarDuplicados($despachos, $tallerId, $reporte);

        // Reglas 4 y 6: traspasos a otro tanque y despachos a máquinas.
        $salida = [];
        $traspasos = [];
        $sinLigarMaquinas = [];
        $sinLigarLotes = [];
        foreach ($despachos as $fila) {
            $codigo = $fila['maquina_codigo'];
            if ($codigo !== null && isset($tanques[$codigo])) {
                $destino = (int) $tanques[$codigo];
                if ($destino === $fila['_tanque_id']) {
                    $reporte['invalidas'][] = ['id' => (int) $fila['id'], 'motivo' => 'Traspaso de un tanque a sí mismo.'];

                    continue;
                }
                $traspasos[] = [
                    'orden' => [(string) $fila['fecha_hora'], (int) $fila['id']],
                    'destino' => $destino,
                    'fila' => [
                        'tipo' => 'traspaso',
                        'tanque_id' => $fila['_tanque_id'],
                        'tanque_destino_id' => $destino,
                        'fecha_hora' => $fila['fecha_hora'],
                        'litros' => (float) $fila['litros'],
                        'observaciones' => $fila['observaciones'],
                        'origen' => $this->origen($fila),
                        'id_externo' => $this->externo($fila),
                        'legacy_id' => (int) $fila['id'],
                        'legacy_id_entrada' => null,
                    ],
                ];

                continue;
            }

            $salida[] = [
                'orden' => [(string) $fila['fecha_hora'], (int) $fila['id']],
                'fila' => $this->despacho($fila, $contexto, $sinLigarMaquinas, $sinLigarLotes),
            ];
        }

        // Regla 5: rellenos de los demás tanques contra traspasos del mismo día y litros.
        usort($rellenos, fn (array $a, array $b) => (int) $a['id'] <=> (int) $b['id']);
        $usados = [];
        foreach ($rellenos as $relleno) {
            $mejor = $this->mejorSalida($relleno, $traspasos, $usados);
            if ($mejor !== null) {
                $usados[$mejor] = true;
                $traspasos[$mejor]['fila']['legacy_id_entrada'] = (int) $relleno['id'];
                $reporte['traspasos_empatados']++;

                continue;
            }

            $reporte['rellenos_sin_salida'][] = (int) $relleno['id'];
            $salida[] = [
                'orden' => [(string) $relleno['fecha_hora'], (int) $relleno['id']],
                'fila' => [
                    'tipo' => 'traspaso',
                    'tanque_id' => $tallerId,
                    'tanque_destino_id' => $relleno['_tanque_id'],
                    'fecha_hora' => $relleno['fecha_hora'],
                    'litros' => (float) $relleno['litros'],
                    'observaciones' => $relleno['observaciones'],
                    'origen' => $this->origen($relleno),
                    'id_externo' => null,
                    'legacy_id' => null,
                    'legacy_id_entrada' => (int) $relleno['id'],
                ],
            ];
        }

        $todas = [...$salida, ...$traspasos];
        usort($todas, fn (array $a, array $b) => $a['orden'] <=> $b['orden']);

        $reporte['maquinas_sin_ligar'] = $this->resumir($sinLigarMaquinas);
        $reporte['lotes_sin_ligar'] = $this->resumir($sinLigarLotes);

        return ['filas' => array_column($todas, 'fila'), 'reporte' => $reporte];
    }

    /**
     * Descarta, uno a uno, los despachos manuales del tanque con dispensador que empatan con una carga del
     * dispensador: misma fecha, litros dentro de la tolerancia y misma máquina (sin máquina no hay empate).
     * Gana la carga del dispensador; entre varias, la de menor diferencia y luego la más temprana.
     *
     * @param  list<array<string, mixed>>  $despachos  ya ordenados por fecha, hora e id
     * @param  array<string, mixed>  $reporte
     * @return list<array<string, mixed>>
     */
    private function quitarDuplicados(array $despachos, int $tallerId, array &$reporte): array
    {
        $cargas = [];
        foreach ($despachos as $i => $fila) {
            if ($fila['_tanque_id'] === $tallerId && $fila['origen_sync'] === 'DISPENSADOR') {
                $cargas[$i] = $fila;
            }
        }

        $descartar = [];
        $ocupadas = [];
        foreach ($despachos as $i => $fila) {
            if ($fila['_tanque_id'] !== $tallerId || $fila['origen_sync'] === 'DISPENSADOR' || $fila['maquina_codigo'] === null) {
                continue;
            }

            $mejor = null;
            $mejorDif = null;
            foreach ($cargas as $j => $carga) {
                if (isset($ocupadas[$j]) || $carga['maquina_codigo'] !== $fila['maquina_codigo'] || ! $this->mismoDia($carga, $fila)) {
                    continue;
                }
                $dif = $this->diferencia((float) $carga['litros'], (float) $fila['litros']);
                if ($dif > self::TOLERANCIA_LITROS) {
                    continue;
                }
                // Las cargas ya vienen en orden cronológico: con igual diferencia se queda la primera.
                if ($mejorDif === null || $dif < $mejorDif) {
                    $mejor = $j;
                    $mejorDif = $dif;
                }
            }

            if ($mejor !== null) {
                $ocupadas[$mejor] = true;
                $descartar[$i] = true;
                $reporte['duplicados_descartados'][] = ['legacy_id' => (int) $fila['id'], 'gemelo_id_externo' => $this->externo($cargas[$mejor])];
            }
        }

        return array_values(array_diff_key($despachos, $descartar));
    }

    /**
     * Índice del traspaso libre con destino en el tanque del relleno, de su mismo día y litros dentro de la
     * tolerancia: menor diferencia y, a igualdad, el más temprano. Nulo si no hay.
     *
     * @param  array<string, mixed>  $relleno
     * @param  list<array<string, mixed>>  $traspasos  ordenados cronológicamente
     * @param  array<int, bool>  $usados
     */
    private function mejorSalida(array $relleno, array $traspasos, array $usados): ?int
    {
        $mejor = null;
        $mejorDif = null;
        foreach ($traspasos as $i => $t) {
            if (isset($usados[$i]) || $t['destino'] !== $relleno['_tanque_id']) {
                continue;
            }
            if (substr($t['fila']['fecha_hora'], 0, 10) !== substr((string) $relleno['fecha_hora'], 0, 10)) {
                continue;
            }
            $dif = $this->diferencia((float) $t['fila']['litros'], (float) $relleno['litros']);
            if ($dif > self::TOLERANCIA_LITROS) {
                continue;
            }
            if ($mejorDif === null || $dif < $mejorDif) {
                $mejor = $i;
                $mejorDif = $dif;
            }
        }

        return $mejor;
    }

    /**
     * @param  array<string, mixed>  $fila
     * @param  array<string, mixed>  $contexto
     * @param  array<string, array{nombre: string, despachos: int}>  $sinLigarMaquinas
     * @param  array<string, array{nombre: string, despachos: int}>  $sinLigarLotes
     * @return array<string, mixed>
     */
    private function despacho(array $fila, array $contexto, array &$sinLigarMaquinas, array &$sinLigarLotes): array
    {
        $motivo = null;
        $vehiculoExterno = null;
        $fixedAssetId = null;

        $codigo = $fila['maquina_codigo'];
        if ($codigo !== null && isset($contexto['maquinas'][$codigo])) {
            $fixedAssetId = (int) $contexto['maquinas'][$codigo];
        } else {
            $motivo = self::MOTIVO_VEHICULO;
            $vehiculoExterno = $fila['maquina_nombre'];
            if ($vehiculoExterno === null && $fila['origen_sync'] === 'DISPENSADOR') {
                $vehiculoExterno = $this->vehiculoDeObservaciones($fila['observaciones']);
            }
            $this->contar($sinLigarMaquinas, $vehiculoExterno ?? '(sin nombre)', $vehiculoExterno ?? '(sin nombre)');
        }

        $loteId = null;
        $esTodos = false;
        $loteExterno = null;
        $clave = ClaveExterna::lote($fila['lote_nombre']);
        if ($clave !== null) {
            $destino = $contexto['lotes'][$clave] ?? null;
            if ($destino !== null && ($destino['lote_id'] !== null || $destino['es_todos'])) {
                $loteId = $destino['lote_id'] === null ? null : (int) $destino['lote_id'];
                $esTodos = (bool) $destino['es_todos'];
            } else {
                $loteExterno = $fila['lote_nombre'];
                $motivo ??= self::MOTIVO_LOTE;
                $this->contar($sinLigarLotes, $clave, $fila['lote_nombre']);
            }
        }

        return [
            'tipo' => 'despacho',
            'tanque_id' => $fila['_tanque_id'],
            'fecha_hora' => $fila['fecha_hora'],
            'litros' => (float) $fila['litros'],
            'fixed_asset_id' => $fixedAssetId,
            'lote_id' => $loteId,
            'es_todos' => $esTodos,
            // Las columnas son de 255 caracteres: se recorta lo que traiga de más la base vieja.
            'operador_nombre' => $this->recortar($fila['operador']),
            'actividad' => $this->recortar($fila['actividad']),
            'vehiculo_externo' => $this->recortar($vehiculoExterno),
            'lote_externo' => $this->recortar($loteExterno),
            'motivo_revision' => $motivo,
            'observaciones' => $fila['observaciones'],
            'origen' => $this->origen($fila),
            'id_externo' => $this->externo($fila),
            'legacy_id' => (int) $fila['id'],
        ];
    }

    private function recortar(?string $texto): ?string
    {
        return $texto === null ? null : mb_substr($texto, 0, 255);
    }

    /** Cuenta un despacho para el nombre sin ligar; el nombre mostrado es el primero que se vio. */
    private function contar(array &$grupo, string $clave, string $nombre): void
    {
        $grupo[$clave] ??= ['nombre' => $nombre, 'despachos' => 0];
        $grupo[$clave]['despachos']++;
    }

    /**
     * @param  array<string, array{nombre: string, despachos: int}>  $grupo
     * @return list<array{nombre: string, despachos: int}>
     */
    private function resumir(array $grupo): array
    {
        $lista = array_values($grupo);
        usort($lista, fn (array $a, array $b) => strcmp($a['nombre'], $b['nombre']));

        return $lista;
    }

    private function vehiculoDeObservaciones(?string $observaciones): ?string
    {
        if ($observaciones !== null && preg_match('/Veh[ií]culo:\s*([^|;\r\n]+)/iu', $observaciones, $m) === 1) {
            $nombre = trim($m[1]);

            return $nombre === '' ? null : $nombre;
        }

        return null;
    }

    /** @param  array<string, mixed>  $fila */
    private function origen(array $fila): string
    {
        return $fila['origen_sync'] === 'DISPENSADOR' ? 'dispensador' : 'importacion';
    }

    /** `id_externo` solo cuenta si viene lleno. @param  array<string, mixed>  $fila */
    private function externo(array $fila): ?string
    {
        $externo = $fila['id_externo'] ?? null;
        if ($externo === null || trim((string) $externo) === '') {
            return null;
        }

        return trim((string) $externo);
    }

    /** @param  array<string, mixed>  $a @param  array<string, mixed>  $b */
    private function mismoDia(array $a, array $b): bool
    {
        return substr((string) $a['fecha_hora'], 0, 10) === substr((string) $b['fecha_hora'], 0, 10);
    }

    private function diferencia(float $a, float $b): float
    {
        return round(abs($a - $b), 6);
    }
}
