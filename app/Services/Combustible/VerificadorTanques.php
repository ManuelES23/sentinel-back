<?php

namespace App\Services\Combustible;

use App\Models\Combustible\CombustibleMovimiento;
use App\Models\Combustible\CombustibleTanque;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Revisa cada tanque contra lo que daría reproducir su libro desde el principio.
 * Todo el cálculo lo hace LibroTanque::reproducir(); aquí solo se compara antes contra después.
 */
class VerificadorTanques
{
    /** Fecha anterior a cualquier movimiento: reproducir desde el primer renglón del tanque. */
    private const DESDE_EL_PRINCIPIO = '1000-01-01 00:00:00';

    public function __construct(private readonly LibroTanque $libro)
    {
    }

    /**
     * Lista las diferencias (existencia, valor, promedio y el cálculo de cada movimiento).
     * Con `$corregir` deja guardado el resultado de la reproducción; sin él lo deshace.
     *
     * @return list<string> una línea por diferencia, con el nombre del tanque
     */
    public function verificar(bool $corregir): array
    {
        DB::beginTransaction();
        $cerrada = false;
        try {
            // Cada empresa con tanques, en orden de empresa; dentro, los tanques en orden de id.
            $tanques = collect();
            $empresas = CombustibleTanque::query()->distinct()->orderBy('enterprise_id')->pluck('enterprise_id');
            foreach ($empresas as $empresaId) {
                $tanques = $tanques->concat(CandadoTanques::empresa((int) $empresaId));
            }
            $antes = $this->fotoLibro();

            $despachos = [];
            foreach ($tanques as $tanque) {
                array_push($despachos, ...$this->libro->reproducir($tanque, self::DESDE_EL_PRINCIPIO, true));
            }

            $diferencias = $this->compararFotos($antes, $this->fotoLibro());

            if ($corregir) {
                app(CosteoCombustible::class)->rehacer($despachos);
            }

            $cerrada = true;
            $corregir ? DB::commit() : DB::rollBack();

            return $diferencias;
        } catch (\Throwable $e) {
            if (! $cerrada) {
                DB::rollBack();
            }
            throw $e;
        }
    }

    /** @return array{tanques: \Illuminate\Support\Collection, movimientos: \Illuminate\Support\Collection} */
    private function fotoLibro(): array
    {
        return [
            'tanques' => DB::table('combustible_tanques')
                ->select('id', 'nombre', 'existencia_litros', 'valor_total', 'costo_promedio')
                ->get()->keyBy('id'),
            'movimientos' => DB::table('combustible_movimientos')
                ->where('estado', '!=', CombustibleMovimiento::ESTADO_CANCELADO)
                ->select('id', 'tanque_id', 'tipo', 'fecha_hora', 'costo_unitario', 'importe', 'existencia_despues', 'valor_despues', 'costo_promedio_despues')
                ->orderBy('id')
                ->get()->keyBy('id'),
        ];
    }

    /** @return list<string> */
    private function compararFotos(array $antes, array $despues): array
    {
        $diferencias = [];
        $nombre = fn (int $id) => $despues['tanques']->get($id)->nombre ?? "#{$id}";

        // [columna, etiqueta, decimales mostrados, tolerancia]
        $camposTanque = [
            ['existencia_litros', 'existencia', 3, 0.0005],
            ['valor_total', 'valor', 4, 0.00005],
            ['costo_promedio', 'costo promedio', 4, 0.00005],
        ];
        foreach ($despues['tanques'] as $id => $tanque) {
            $previo = $antes['tanques']->get($id);
            foreach ($camposTanque as [$campo, $etiqueta, $dec, $tol]) {
                if (abs((float) $previo->$campo - (float) $tanque->$campo) > $tol) {
                    $diferencias[] = sprintf('%s: %s guardado %s, correcto %s.', $tanque->nombre, $etiqueta,
                        number_format((float) $previo->$campo, $dec, '.', ''), number_format((float) $tanque->$campo, $dec, '.', ''));
                }
            }
        }

        $camposMov = [
            ['costo_unitario', 'costo unitario', 4, 0.00005],
            ['importe', 'importe', 2, 0.005],
            ['existencia_despues', 'existencia después', 3, 0.0005],
            ['valor_despues', 'valor después', 4, 0.00005],
            ['costo_promedio_despues', 'promedio después', 4, 0.00005],
        ];
        foreach ($despues['movimientos'] as $id => $mov) {
            $previo = $antes['movimientos']->get($id);
            if (! $previo) {
                continue;
            }
            foreach ($camposMov as [$campo, $etiqueta, $dec, $tol]) {
                if (abs((float) $previo->$campo - (float) $mov->$campo) > $tol) {
                    $diferencias[] = sprintf('%s: %s #%d del %s: %s guardado %s, correcto %s.', $nombre($mov->tanque_id), $mov->tipo, $id,
                        Carbon::parse($mov->fecha_hora)->format('d/m/Y H:i'), $etiqueta,
                        number_format((float) $previo->$campo, $dec, '.', ''), number_format((float) $mov->$campo, $dec, '.', ''));
                }
            }
        }

        return $diferencias;
    }
}
