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

    /** Misma carga capturada con otros litros el mismo día: diferencia máxima respecto a lo que salió del tanque. */
    private const TOLERANCIA_RELATIVA = 0.10;

    /** Quien captura al día siguiente suele quitar los decimales (114.90 → 114). */
    private const TOLERANCIA_REDONDEO = 1.0;

    /** Dos cargas distintas al mismo tanque no caben en este tiempo: es la misma, con los litros que sea. */
    private const SEGUNDOS_MISMA_CARGA = 900;

    private const SEGUNDOS_DIA = 86400;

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
            'duplicados_aproximados' => [],
            'traspasos_empatados' => 0,
            'empates_aproximados' => [],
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
                        'legacy_ids_entrada_extra' => [],
                    ],
                ];

                continue;
            }

            $salida[] = [
                'orden' => [(string) $fila['fecha_hora'], (int) $fila['id']],
                'fila' => $this->despacho($fila, $contexto, $sinLigarMaquinas, $sinLigarLotes),
            ];
        }

        // Regla 5: rellenos de los demás tanques contra traspasos: la misma carga se capturó de los dos lados.
        usort($rellenos, fn (array $a, array $b) => (int) $a['id'] <=> (int) $b['id']);
        foreach ($this->empatarRellenos($rellenos, $traspasos, $reporte) as $relleno) {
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
                    'legacy_ids_entrada_extra' => [],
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
     * dispensador de la misma máquina (sin máquina no hay empate). En tres vueltas, de lo más seguro a lo menos:
     * mismo día y ±0.5 L; mismo día y ±10 %; capturado al día siguiente y ±1 L. Gana la carga del dispensador;
     * entre varias, la de menor diferencia y luego la más temprana.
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

        $vueltas = [
            fn (array $carga, array $fila, float $dif) => $this->diasEntre($carga, $fila) === 0 && $dif <= self::TOLERANCIA_LITROS,
            fn (array $carga, array $fila, float $dif) => $this->diasEntre($carga, $fila) === 0 && $dif <= self::TOLERANCIA_RELATIVA * (float) $carga['litros'],
            fn (array $carga, array $fila, float $dif) => $this->diasEntre($carga, $fila) === 1 && $dif <= self::TOLERANCIA_REDONDEO,
        ];

        $descartar = [];
        $ocupadas = [];
        foreach ($vueltas as $vuelta => $coincide) {
            foreach ($despachos as $i => $fila) {
                if (isset($descartar[$i]) || $fila['_tanque_id'] !== $tallerId || $fila['origen_sync'] === 'DISPENSADOR' || $fila['maquina_codigo'] === null) {
                    continue;
                }

                $mejor = null;
                $mejorDif = null;
                foreach ($cargas as $j => $carga) {
                    if (isset($ocupadas[$j]) || $carga['maquina_codigo'] !== $fila['maquina_codigo']) {
                        continue;
                    }
                    $dif = $this->diferencia((float) $carga['litros'], (float) $fila['litros']);
                    // Las cargas ya vienen en orden cronológico: con igual diferencia se queda la primera.
                    if ($coincide($carga, $fila, $dif) && ($mejorDif === null || $dif < $mejorDif)) {
                        $mejor = $j;
                        $mejorDif = $dif;
                    }
                }

                if ($mejor !== null) {
                    $ocupadas[$mejor] = true;
                    $descartar[$i] = true;
                    $reporte['duplicados_descartados'][] = ['legacy_id' => (int) $fila['id'], 'gemelo_id_externo' => $this->externo($cargas[$mejor])];
                    if ($vuelta > 0) {
                        $reporte['duplicados_aproximados'][] = [
                            'legacy_id' => (int) $fila['id'],
                            'legacy_id_dispensador' => (int) $cargas[$mejor]['id'],
                            'litros' => (float) $fila['litros'],
                            'litros_dispensador' => (float) $cargas[$mejor]['litros'],
                        ];
                    }
                }
            }
        }

        return array_values(array_diff_key($despachos, $descartar));
    }

    /**
     * Empata cada relleno con la salida que lo surtió y devuelve los que quedan sin salida. En cinco vueltas, de lo
     * más seguro a lo menos; cada una solo ve lo que dejó libre la anterior:
     *  1. mismo día y ±0.5 L;
     *  2. misma hora y minuto (±1), ese día o con la fecha corrida un día, y ±0.5 L: un relleno, o la suma de todos los
     *     de ese minuto (una carga capturada en partes);
     *  3. un día antes o después, a cualquier hora, con los mismos litros al centavo y con decimales (300 se repite; 310.19 no);
     *  4. mismo día y ±10 % de lo que salió (litros redondeados o mal escritos);
     *  5. a 15 minutos o menos, con los litros que sea.
     * Siempre valen la fecha y los litros de la salida. Lo empatado en las vueltas 2 a 5 va a `empates_aproximados`.
     *
     * @param  list<array<string, mixed>>  $rellenos  ordenados por id
     * @param  list<array<string, mixed>>  $traspasos  ordenados cronológicamente
     * @param  array<string, mixed>  $reporte
     * @return list<array<string, mixed>>
     */
    private function empatarRellenos(array $rellenos, array &$traspasos, array &$reporte): array
    {
        $usados = [];
        $empatar = function (int $i, array $indices, bool $aproximado) use (&$rellenos, &$traspasos, &$usados, &$reporte): void {
            $ids = array_map(fn (int $r) => (int) $rellenos[$r]['id'], $indices);
            $litros = array_sum(array_map(fn (int $r) => (float) $rellenos[$r]['litros'], $indices));
            $usados[$i] = true;
            $traspasos[$i]['fila']['legacy_id_entrada'] = $ids[0];
            $traspasos[$i]['fila']['legacy_ids_entrada_extra'] = array_slice($ids, 1);
            $reporte['traspasos_empatados']++;
            if ($aproximado) {
                $reporte['empates_aproximados'][] = [
                    'legacy_id' => $traspasos[$i]['fila']['legacy_id'],
                    'rellenos' => $ids,
                    'litros_salida' => $traspasos[$i]['fila']['litros'],
                    'litros_rellenos' => round($litros, 3),
                ];
            }
            foreach ($indices as $r) {
                unset($rellenos[$r]);
            }
        };

        // Uno a uno: cada relleno toma la salida libre de menor puntaje (null = no coincide) y, a igualdad, la más temprana.
        $unoAUno = function (callable $puntaje, bool $aproximado) use (&$rellenos, &$traspasos, &$usados, $empatar): void {
            foreach ($rellenos as $r => $relleno) {
                $mejor = null;
                $menor = null;
                foreach ($traspasos as $i => $t) {
                    if (isset($usados[$i]) || $t['destino'] !== $relleno['_tanque_id']) {
                        continue;
                    }
                    $p = $puntaje($t['fila'], $relleno);
                    if ($p !== null && ($menor === null || $p < $menor)) {
                        $mejor = $i;
                        $menor = $p;
                    }
                }
                if ($mejor !== null) {
                    $empatar($mejor, [$r], $aproximado);
                }
            }
        };

        $unoAUno(function (array $salida, array $relleno): ?float {
            $dif = $this->diferencia((float) $salida['litros'], (float) $relleno['litros']);

            return $this->diasEntre($salida, $relleno) === 0 && $dif <= self::TOLERANCIA_LITROS ? $dif : null;
        }, false);

        foreach ($traspasos as $i => $t) {
            foreach ([0, 1, -1] as $dias) {
                if (isset($usados[$i])) {
                    break;
                }
                $delMinuto = array_keys(array_filter($rellenos, fn (array $r) => $r['_tanque_id'] === $t['destino']
                    && abs($this->minuto($r) - $this->minuto($t['fila']) - $dias * self::SEGUNDOS_DIA) <= 60));
                $solo = null;
                foreach ($delMinuto as $r) {
                    if ($this->diferencia($t['fila']['litros'], (float) $rellenos[$r]['litros']) <= self::TOLERANCIA_LITROS) {
                        $solo = $r;
                        break;
                    }
                }
                $suma = array_sum(array_map(fn (int $r) => (float) $rellenos[$r]['litros'], $delMinuto));
                if ($solo !== null) {
                    $empatar($i, [$solo], true);
                } elseif (count($delMinuto) > 1 && $this->diferencia($t['fila']['litros'], $suma) <= self::TOLERANCIA_LITROS) {
                    $empatar($i, $delMinuto, true);
                }
            }
        }

        $unoAUno(function (array $salida, array $relleno): ?float {
            $litros = (float) $salida['litros'];
            $iguales = $this->diferencia($litros, (float) $relleno['litros']) < 0.005 && $this->diferencia($litros, round($litros)) >= 0.005;

            return $iguales && abs($this->diasEntre($salida, $relleno)) === 1 ? 0.0 : null;
        }, true);

        $unoAUno(function (array $salida, array $relleno): ?float {
            $dif = $this->diferencia((float) $salida['litros'], (float) $relleno['litros']);

            return $this->diasEntre($salida, $relleno) === 0 && $dif <= self::TOLERANCIA_RELATIVA * $salida['litros'] ? $dif : null;
        }, true);

        $unoAUno(function (array $salida, array $relleno): ?float {
            $segundos = abs(strtotime((string) $salida['fecha_hora'].' UTC') - strtotime((string) $relleno['fecha_hora'].' UTC'));

            return $segundos <= self::SEGUNDOS_MISMA_CARGA ? (float) $segundos : null;
        }, true);

        return array_values($rellenos);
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

    /** Días de calendario de $a a $b (positivo si $b es posterior). @param  array<string, mixed>  $a @param  array<string, mixed>  $b */
    private function diasEntre(array $a, array $b): int
    {
        $dia = fn (array $f) => strtotime(substr((string) $f['fecha_hora'], 0, 10).' UTC');

        return intdiv($dia($b) - $dia($a), self::SEGUNDOS_DIA);
    }

    /** Fecha y hora sin segundos (la captura a mano no los trae), en segundos. @param  array<string, mixed>  $fila */
    private function minuto(array $fila): int
    {
        return (int) strtotime(substr((string) $fila['fecha_hora'], 0, 16).' UTC');
    }

    private function diferencia(float $a, float $b): float
    {
        return round(abs($a - $b), 6);
    }
}
