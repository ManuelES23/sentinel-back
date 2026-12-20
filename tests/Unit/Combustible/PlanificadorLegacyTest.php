<?php

namespace Tests\Unit\Combustible;

use App\Services\Combustible\Legacy\PlanificadorLegacy;
use PHPUnit\Framework\TestCase;

/** Reglas del historial viejo de combustible (plan 4, tarea 4): función pura, sin base ni reloj. */
class PlanificadorLegacyTest extends TestCase
{
    private const TALLER = 1;

    private const MOVIL = 2;

    /** @return array<string, mixed> */
    private function contexto(): array
    {
        return [
            'tanques' => ['TALLER' => self::TALLER, '0200996' => self::MOVIL],
            'tanque_con_dispensador_id' => self::TALLER,
            'maquinas' => ['TR-77' => 50, 'TR-80' => 51],
            'lotes' => [
                'lote norte 3' => ['lote_id' => 8, 'es_todos' => false],
                'todos' => ['lote_id' => null, 'es_todos' => true],
                'lote huerfano' => ['lote_id' => null, 'es_todos' => false],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function fila(int $id, array $extra = []): array
    {
        return $extra + [
            'id' => $id,
            'tipo' => 'DESPACHO',
            'fecha_hora' => '2026-03-10 08:00:00',
            'tanque_codigo' => 'TALLER',
            'maquina_codigo' => 'TR-77',
            'maquina_nombre' => 'Tractor 77',
            'lote_id' => null,
            'lote_nombre' => null,
            'operador' => null,
            'actividad' => null,
            'litros' => 100.0,
            'observaciones' => null,
            'origen_sync' => 'MANUAL',
            'id_externo' => null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $filas
     * @return array{filas: list<array<string, mixed>>, reporte: array<string, mixed>}
     */
    private function planificar(array $filas): array
    {
        return (new PlanificadorLegacy)->planificar($filas, $this->contexto());
    }

    public function test_el_relleno_del_tanque_con_dispensador_se_ignora(): void
    {
        $plan = $this->planificar([$this->fila(1, ['tipo' => 'RELLENO', 'maquina_codigo' => null, 'litros' => 5000.0])]);

        $this->assertSame([], $plan['filas']);
        $this->assertSame([1], $plan['reporte']['rellenos_ignorados']);
    }

    public function test_un_despacho_normal_sale_con_la_maquina_ligada_y_origen_importacion(): void
    {
        $plan = $this->planificar([$this->fila(1, ['operador' => 'Juan Pérez', 'actividad' => 'Barbecho', 'observaciones' => 'nota'])]);

        $this->assertSame([[
            'tipo' => 'despacho',
            'tanque_id' => self::TALLER,
            'fecha_hora' => '2026-03-10 08:00:00',
            'litros' => 100.0,
            'fixed_asset_id' => 50,
            'lote_id' => null,
            'es_todos' => false,
            'operador_nombre' => 'Juan Pérez',
            'actividad' => 'Barbecho',
            'vehiculo_externo' => null,
            'lote_externo' => null,
            'motivo_revision' => null,
            'observaciones' => 'nota',
            'origen' => 'importacion',
            'id_externo' => null,
            'legacy_id' => 1,
        ]], $plan['filas']);
    }

    public function test_un_duplicado_manual_del_dispensador_se_descarta_y_gana_el_dispensador(): void
    {
        $plan = $this->planificar([
            $this->fila(1, ['fecha_hora' => '2026-03-10 07:00:00', 'litros' => 80.0]),
            $this->fila(2, ['fecha_hora' => '2026-03-10 07:05:00', 'litros' => 80.4, 'origen_sync' => 'DISPENSADOR', 'id_externo' => 'D-1']),
        ]);

        $this->assertCount(1, $plan['filas']);
        $this->assertSame(2, $plan['filas'][0]['legacy_id']);
        $this->assertSame('dispensador', $plan['filas'][0]['origen']);
        $this->assertSame('D-1', $plan['filas'][0]['id_externo']);
        $this->assertSame([['legacy_id' => 1, 'gemelo_id_externo' => 'D-1']], $plan['reporte']['duplicados_descartados']);
    }

    public function test_no_es_duplicado_si_la_maquina_difiere_o_los_litros_se_pasan_de_medio_litro(): void
    {
        $plan = $this->planificar([
            $this->fila(1, ['litros' => 80.0, 'maquina_codigo' => 'TR-80']),
            $this->fila(2, ['litros' => 80.0, 'origen_sync' => 'DISPENSADOR', 'id_externo' => 'D-1']),
            $this->fila(3, ['litros' => 80.6, 'fecha_hora' => '2026-03-10 09:00:00']),
        ]);

        $this->assertCount(3, $plan['filas']);
        $this->assertSame([], $plan['reporte']['duplicados_descartados']);
    }

    public function test_la_tolerancia_de_medio_litro_es_inclusiva_en_el_duplicado_manual_del_dispensador(): void
    {
        $justo = $this->planificar([
            $this->fila(1, ['litros' => 80.0]),
            $this->fila(2, ['litros' => 80.5, 'origen_sync' => 'DISPENSADOR', 'id_externo' => 'D-1']),
        ]);
        $this->assertSame([2], array_column($justo['filas'], 'legacy_id'));
        $this->assertSame([1], array_column($justo['reporte']['duplicados_descartados'], 'legacy_id'));

        $pasado = $this->planificar([
            $this->fila(1, ['litros' => 80.0]),
            $this->fila(2, ['litros' => 80.6, 'origen_sync' => 'DISPENSADOR', 'id_externo' => 'D-1']),
        ]);
        $this->assertSame([1, 2], array_column($pasado['filas'], 'legacy_id'));
        $this->assertSame([], $pasado['reporte']['duplicados_descartados']);
    }

    public function test_cada_carga_del_dispensador_absorbe_un_solo_duplicado(): void
    {
        $plan = $this->planificar([
            $this->fila(1, ['litros' => 80.0]),
            $this->fila(2, ['litros' => 80.0]),
            $this->fila(3, ['litros' => 80.0, 'origen_sync' => 'DISPENSADOR', 'id_externo' => 'D-1']),
        ]);

        $this->assertSame([2, 3], array_column($plan['filas'], 'legacy_id'));
        $this->assertSame([1], array_column($plan['reporte']['duplicados_descartados'], 'legacy_id'));
    }

    public function test_un_despacho_a_otro_tanque_es_un_traspaso(): void
    {
        $plan = $this->planificar([$this->fila(1, ['maquina_codigo' => '0200996', 'maquina_nombre' => 'Móvil', 'litros' => 300.0, 'observaciones' => 'llenado'])]);

        $this->assertSame([[
            'tipo' => 'traspaso',
            'tanque_id' => self::TALLER,
            'tanque_destino_id' => self::MOVIL,
            'fecha_hora' => '2026-03-10 08:00:00',
            'litros' => 300.0,
            'observaciones' => 'llenado',
            'origen' => 'importacion',
            'id_externo' => null,
            'legacy_id' => 1,
            'legacy_id_entrada' => null,
        ]], $plan['filas']);
    }

    public function test_un_traspaso_del_dispensador_conserva_id_externo_y_origen(): void
    {
        $plan = $this->planificar([$this->fila(1, ['maquina_codigo' => '0200996', 'litros' => 300.0, 'origen_sync' => 'DISPENSADOR', 'id_externo' => 'D-9'])]);

        $this->assertSame('traspaso', $plan['filas'][0]['tipo']);
        $this->assertSame('dispensador', $plan['filas'][0]['origen']);
        $this->assertSame('D-9', $plan['filas'][0]['id_externo']);
    }

    public function test_el_relleno_del_movil_se_empata_con_la_salida_del_mismo_dia(): void
    {
        $plan = $this->planificar([
            $this->fila(1, ['maquina_codigo' => '0200996', 'litros' => 300.0, 'fecha_hora' => '2026-03-10 08:00:00']),
            $this->fila(2, ['tipo' => 'RELLENO', 'tanque_codigo' => '0200996', 'maquina_codigo' => null, 'litros' => 300.3, 'fecha_hora' => '2026-03-10 15:00:00']),
        ]);

        $this->assertCount(1, $plan['filas']);
        $this->assertSame('traspaso', $plan['filas'][0]['tipo']);
        $this->assertSame(1, $plan['filas'][0]['legacy_id']);
        $this->assertSame(2, $plan['filas'][0]['legacy_id_entrada']);
        $this->assertSame(300.0, $plan['filas'][0]['litros']);
        $this->assertSame(1, $plan['reporte']['traspasos_empatados']);
        $this->assertSame([], $plan['reporte']['rellenos_sin_salida']);
    }

    public function test_el_relleno_del_movil_sin_salida_crea_un_traspaso_desde_el_taller(): void
    {
        $plan = $this->planificar([
            $this->fila(1, ['maquina_codigo' => '0200996', 'litros' => 300.0, 'fecha_hora' => '2026-03-10 08:00:00']),
            $this->fila(2, ['tipo' => 'RELLENO', 'tanque_codigo' => '0200996', 'maquina_codigo' => null, 'litros' => 300.0, 'fecha_hora' => '2026-03-11 09:00:00', 'observaciones' => 'pipa']),
        ]);

        $this->assertCount(2, $plan['filas']);
        $nuevo = $plan['filas'][1];
        $this->assertSame('traspaso', $nuevo['tipo']);
        $this->assertSame(self::TALLER, $nuevo['tanque_id']);
        $this->assertSame(self::MOVIL, $nuevo['tanque_destino_id']);
        $this->assertSame('2026-03-11 09:00:00', $nuevo['fecha_hora']);
        $this->assertSame(300.0, $nuevo['litros']);
        $this->assertSame('pipa', $nuevo['observaciones']);
        $this->assertNull($nuevo['legacy_id']);
        $this->assertSame(2, $nuevo['legacy_id_entrada']);
        $this->assertSame([2], $plan['reporte']['rellenos_sin_salida']);
        $this->assertSame(0, $plan['reporte']['traspasos_empatados']);
    }

    public function test_cada_salida_se_empata_con_un_solo_relleno_y_los_rellenos_se_atienden_por_id(): void
    {
        $plan = $this->planificar([
            $this->fila(1, ['maquina_codigo' => '0200996', 'litros' => 300.0]),
            $this->fila(2, ['tipo' => 'RELLENO', 'tanque_codigo' => '0200996', 'maquina_codigo' => null, 'litros' => 300.4]),
            $this->fila(3, ['tipo' => 'RELLENO', 'tanque_codigo' => '0200996', 'maquina_codigo' => null, 'litros' => 300.0]),
        ]);

        // Los rellenos se atienden por id: el 2 toma la única salida; el 3 queda sin salida.
        $this->assertSame(1, $plan['reporte']['traspasos_empatados']);
        $this->assertSame([3], $plan['reporte']['rellenos_sin_salida']);
        $this->assertSame(2, $plan['filas'][0]['legacy_id_entrada']);
    }

    public function test_la_tolerancia_de_medio_litro_es_inclusiva_al_empatar_relleno_con_traspaso(): void
    {
        $justo = $this->planificar([
            $this->fila(1, ['maquina_codigo' => '0200996', 'litros' => 300.0]),
            $this->fila(2, ['tipo' => 'RELLENO', 'tanque_codigo' => '0200996', 'maquina_codigo' => null, 'litros' => 300.5]),
        ]);
        $this->assertSame(1, $justo['reporte']['traspasos_empatados']);
        $this->assertSame([], $justo['reporte']['rellenos_sin_salida']);

        $pasado = $this->planificar([
            $this->fila(1, ['maquina_codigo' => '0200996', 'litros' => 300.0]),
            $this->fila(2, ['tipo' => 'RELLENO', 'tanque_codigo' => '0200996', 'maquina_codigo' => null, 'litros' => 300.6]),
        ]);
        $this->assertSame(0, $pasado['reporte']['traspasos_empatados']);
        $this->assertSame([2], $pasado['reporte']['rellenos_sin_salida']);
    }

    public function test_entre_varias_salidas_se_elige_la_de_menor_diferencia_y_luego_la_mas_temprana(): void
    {
        $plan = $this->planificar([
            $this->fila(1, ['maquina_codigo' => '0200996', 'litros' => 300.4, 'fecha_hora' => '2026-03-10 06:00:00']),
            $this->fila(2, ['maquina_codigo' => '0200996', 'litros' => 300.1, 'fecha_hora' => '2026-03-10 07:00:00']),
            $this->fila(3, ['maquina_codigo' => '0200996', 'litros' => 300.1, 'fecha_hora' => '2026-03-10 09:00:00']),
            $this->fila(4, ['tipo' => 'RELLENO', 'tanque_codigo' => '0200996', 'maquina_codigo' => null, 'litros' => 300.0, 'fecha_hora' => '2026-03-10 12:00:00']),
        ]);

        $porLegacy = array_column($plan['filas'], 'legacy_id_entrada', 'legacy_id');
        $this->assertSame(4, $porLegacy[2]);
        $this->assertNull($porLegacy[1]);
        $this->assertNull($porLegacy[3]);
    }

    public function test_un_relleno_de_otro_dia_no_se_empata(): void
    {
        $plan = $this->planificar([
            $this->fila(1, ['maquina_codigo' => '0200996', 'litros' => 300.0, 'fecha_hora' => '2026-03-10 23:59:00']),
            $this->fila(2, ['tipo' => 'RELLENO', 'tanque_codigo' => '0200996', 'maquina_codigo' => null, 'litros' => 300.0, 'fecha_hora' => '2026-03-11 00:01:00']),
        ]);

        $this->assertSame(0, $plan['reporte']['traspasos_empatados']);
        $this->assertSame([2], $plan['reporte']['rellenos_sin_salida']);
    }

    public function test_lote_ligado_todos_y_sin_ligar(): void
    {
        $plan = $this->planificar([
            $this->fila(1, ['lote_id' => 5, 'lote_nombre' => 'Lote  Norte 3']),
            $this->fila(2, ['lote_id' => 6, 'lote_nombre' => 'TODOS']),
            $this->fila(3, ['lote_id' => 7, 'lote_nombre' => 'Lote Perdido']),
            $this->fila(4, ['lote_id' => 8, 'lote_nombre' => 'Lote Huérfano']),
            $this->fila(5, ['lote_id' => 7, 'lote_nombre' => 'Lote Perdido']),
        ]);

        $f = array_column($plan['filas'], null, 'legacy_id');
        $this->assertSame(8, $f[1]['lote_id']);
        $this->assertFalse($f[1]['es_todos']);
        $this->assertNull($f[1]['motivo_revision']);

        $this->assertNull($f[2]['lote_id']);
        $this->assertTrue($f[2]['es_todos']);
        $this->assertNull($f[2]['motivo_revision']);

        $this->assertNull($f[3]['lote_id']);
        $this->assertSame('lote_sin_ligar', $f[3]['motivo_revision']);
        $this->assertSame('Lote Perdido', $f[3]['lote_externo']);

        $this->assertSame('lote_sin_ligar', $f[4]['motivo_revision']);
        $this->assertSame('Lote Huérfano', $f[4]['lote_externo']);

        $this->assertEquals(
            [['nombre' => 'Lote Huérfano', 'despachos' => 1], ['nombre' => 'Lote Perdido', 'despachos' => 2]],
            $plan['reporte']['lotes_sin_ligar'],
        );
    }

    public function test_despacho_sin_lote_queda_sin_lote_para_el_reparto(): void
    {
        $plan = $this->planificar([$this->fila(1, ['lote_nombre' => null])]);

        $this->assertNull($plan['filas'][0]['lote_id']);
        $this->assertFalse($plan['filas'][0]['es_todos']);
        $this->assertNull($plan['filas'][0]['motivo_revision']);
        $this->assertNull($plan['filas'][0]['lote_externo']);
    }

    public function test_maquina_sin_codigo_o_desconocida_queda_por_revisar(): void
    {
        $plan = $this->planificar([
            $this->fila(1, ['maquina_codigo' => null, 'maquina_nombre' => 'Camioneta vieja']),
            $this->fila(2, ['maquina_codigo' => 'XX-99', 'maquina_nombre' => 'Bomba rara']),
            $this->fila(3, ['maquina_codigo' => 'XX-99', 'maquina_nombre' => 'Bomba rara']),
        ]);

        $f = array_column($plan['filas'], null, 'legacy_id');
        $this->assertNull($f[1]['fixed_asset_id']);
        $this->assertSame('vehiculo_sin_ligar', $f[1]['motivo_revision']);
        $this->assertSame('Camioneta vieja', $f[1]['vehiculo_externo']);
        $this->assertSame('vehiculo_sin_ligar', $f[2]['motivo_revision']);
        $this->assertSame('Bomba rara', $f[2]['vehiculo_externo']);
        $this->assertEquals(
            [['nombre' => 'Bomba rara', 'despachos' => 2], ['nombre' => 'Camioneta vieja', 'despachos' => 1]],
            $plan['reporte']['maquinas_sin_ligar'],
        );
    }

    public function test_dispensador_sin_maquina_toma_el_vehiculo_de_las_observaciones(): void
    {
        $plan = $this->planificar([$this->fila(1, [
            'maquina_codigo' => null,
            'maquina_nombre' => null,
            'origen_sync' => 'DISPENSADOR',
            'id_externo' => 'D-2',
            'observaciones' => 'Vehículo: Camión 1 | Operador: Luis',
        ])]);

        $this->assertSame('vehiculo_sin_ligar', $plan['filas'][0]['motivo_revision']);
        $this->assertSame('Camión 1', $plan['filas'][0]['vehiculo_externo']);
        $this->assertSame([['nombre' => 'Camión 1', 'despachos' => 1]], $plan['reporte']['maquinas_sin_ligar']);
    }

    public function test_si_hay_motivo_de_vehiculo_gana_sobre_el_de_lote(): void
    {
        $plan = $this->planificar([$this->fila(1, ['maquina_codigo' => null, 'maquina_nombre' => 'Sin ligar', 'lote_nombre' => 'Lote Perdido'])]);

        $this->assertSame('vehiculo_sin_ligar', $plan['filas'][0]['motivo_revision']);
        $this->assertSame('Lote Perdido', $plan['filas'][0]['lote_externo']);
    }

    public function test_id_externo_repetido_se_descarta_y_queda_el_primero(): void
    {
        $plan = $this->planificar([
            $this->fila(1, ['origen_sync' => 'DISPENSADOR', 'id_externo' => 'D-1', 'fecha_hora' => '2026-03-10 08:00:00']),
            $this->fila(2, ['origen_sync' => 'DISPENSADOR', 'id_externo' => 'D-1', 'fecha_hora' => '2026-03-10 09:00:00', 'litros' => 40.0]),
        ]);

        $this->assertSame([1], array_column($plan['filas'], 'legacy_id'));
        $this->assertSame([2], $plan['reporte']['ids_externos_repetidos']);
    }

    public function test_litros_cero_o_negativos_son_invalidos(): void
    {
        $plan = $this->planificar([
            $this->fila(1, ['litros' => 0.0]),
            $this->fila(2, ['litros' => -5.0]),
            $this->fila(3),
        ]);

        $this->assertSame([3], array_column($plan['filas'], 'legacy_id'));
        $this->assertSame([1, 2], array_column($plan['reporte']['invalidas'], 'id'));
        $this->assertNotSame('', $plan['reporte']['invalidas'][0]['motivo']);
    }

    public function test_un_tanque_desconocido_es_invalido_y_no_aborta(): void
    {
        $plan = $this->planificar([$this->fila(1, ['tanque_codigo' => 'NO-EXISTE']), $this->fila(2)]);

        $this->assertSame([2], array_column($plan['filas'], 'legacy_id'));
        $this->assertSame([1], array_column($plan['reporte']['invalidas'], 'id'));
    }

    public function test_el_reporte_trae_todas_las_claves_aun_sin_filas(): void
    {
        $plan = $this->planificar([]);

        $this->assertSame([], $plan['filas']);
        $this->assertSame([
            'rellenos_ignorados' => [],
            'duplicados_descartados' => [],
            'traspasos_empatados' => 0,
            'rellenos_sin_salida' => [],
            'invalidas' => [],
            'ids_externos_repetidos' => [],
            'maquinas_sin_ligar' => [],
            'lotes_sin_ligar' => [],
        ], $plan['reporte']);
    }

    /** @return list<array<string, mixed>> */
    private function historial(): array
    {
        return [
            $this->fila(10, ['tipo' => 'RELLENO', 'maquina_codigo' => null, 'litros' => 9000.0]),
            $this->fila(11, ['fecha_hora' => '2026-03-10 09:00:00', 'lote_nombre' => 'Lote Norte 3']),
            $this->fila(12, ['fecha_hora' => '2026-03-10 09:03:00', 'litros' => 100.2, 'origen_sync' => 'DISPENSADOR', 'id_externo' => 'D-1']),
            $this->fila(13, ['fecha_hora' => '2026-03-10 10:00:00', 'maquina_codigo' => '0200996', 'litros' => 400.0]),
            $this->fila(14, ['tipo' => 'RELLENO', 'tanque_codigo' => '0200996', 'maquina_codigo' => null, 'fecha_hora' => '2026-03-10 14:00:00', 'litros' => 400.0]),
            $this->fila(15, ['tipo' => 'RELLENO', 'tanque_codigo' => '0200996', 'maquina_codigo' => null, 'fecha_hora' => '2026-03-12 14:00:00', 'litros' => 250.0]),
            $this->fila(16, ['tanque_codigo' => '0200996', 'fecha_hora' => '2026-03-12 15:00:00', 'litros' => 50.0, 'maquina_codigo' => 'ZZ', 'maquina_nombre' => 'Rara']),
            $this->fila(17, ['litros' => 0.0]),
        ];
    }

    public function test_el_plan_es_el_mismo_si_se_corre_dos_veces(): void
    {
        $planificador = new PlanificadorLegacy;

        $uno = $planificador->planificar($this->historial(), $this->contexto());
        $dos = $planificador->planificar($this->historial(), $this->contexto());
        $tres = (new PlanificadorLegacy)->planificar(array_reverse($this->historial()), $this->contexto());

        $this->assertSame($uno, $dos);
        $this->assertEquals($uno['filas'], $tres['filas']);
    }

    public function test_las_filas_salen_en_orden_cronologico(): void
    {
        $plan = $this->planificar($this->historial());

        $fechas = array_column($plan['filas'], 'fecha_hora');
        $ordenadas = $fechas;
        sort($ordenadas);
        $this->assertSame($ordenadas, $fechas);
        $this->assertCount(4, $plan['filas']);
    }

    public function test_una_fecha_ilegible_va_a_invalidas_con_su_motivo(): void
    {
        $plan = $this->planificar([
            $this->fila(1, ['fecha_hora' => null]),
            $this->fila(2, ['tipo' => 'RELLENO', 'tanque_codigo' => '0200996', 'maquina_codigo' => null, 'fecha_hora' => null]),
            $this->fila(3),
        ]);

        $this->assertSame([
            ['id' => 1, 'motivo' => 'Fecha ilegible.'],
            ['id' => 2, 'motivo' => 'Fecha ilegible.'],
        ], $plan['reporte']['invalidas']);
        $this->assertSame([3], array_column($plan['filas'], 'legacy_id'));
        $this->assertSame([], $plan['reporte']['rellenos_sin_salida']);
    }

    public function test_los_textos_largos_del_despacho_se_recortan_a_255_caracteres(): void
    {
        $largo = str_repeat('ñ', 300);
        $plan = $this->planificar([$this->fila(1, [
            'maquina_codigo' => null, 'maquina_nombre' => $largo, 'operador' => $largo,
            'actividad' => $largo, 'lote_nombre' => 'Lote '.$largo,
        ])]);

        $fila = $plan['filas'][0];
        foreach (['vehiculo_externo', 'operador_nombre', 'actividad', 'lote_externo'] as $campo) {
            $this->assertSame(255, mb_strlen($fila[$campo]), $campo);
        }
        $this->assertSame(str_repeat('ñ', 255), $fila['vehiculo_externo']);
        $this->assertSame('Lote '.str_repeat('ñ', 250), $fila['lote_externo']);
    }
}
