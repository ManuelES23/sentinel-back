<?php

namespace App\Services\Combustible;

use App\Models\CosteoAgricola;
use Illuminate\Support\Collection;

/**
 * Deja las líneas de costeo de una fuente (un despacho o un reparto) iguales a las deseadas sin
 * recrear las que ya están bien: por cada par lote + temporada deseado, si hay exactamente una línea
 * vigente igual se queda como está; si no, se borran las de ese par y se crea la nueva. Las líneas de
 * pares que ya no se desean se borran. Borra con un update directo (sin ActivityLog, como antes) y
 * crea con el modelo (CosteoAgricola deja su ActivityLog).
 */
class LineasCosteo
{
    /** Decimales con que se guarda cada columna numérica de `costeos_agricolas`. */
    private const DECIMALES = ['cantidad' => 4, 'costo_unitario' => 4, 'costo_total' => 2];

    /**
     * @param  Collection<int, CosteoAgricola>  $existentes  líneas vigentes de la fuente
     * @param  list<array<string, mixed>>  $deseadas  atributos completos de cada línea deseada
     */
    public static function sincronizar(Collection $existentes, array $deseadas): void
    {
        $porPar = $existentes->groupBy(fn (CosteoAgricola $l) => self::par($l->lote_id, $l->temporada_id));
        $borrar = [];
        $crear = [];

        foreach ($deseadas as $deseada) {
            $actuales = $porPar->pull(self::par($deseada['lote_id'], $deseada['temporada_id'])) ?? collect();
            if ($actuales->count() === 1 && self::igual($actuales->first(), $deseada)) {
                continue;
            }
            array_push($borrar, ...$actuales->pluck('id')->all());
            $crear[] = $deseada;
        }
        foreach ($porPar as $sobrantes) {
            array_push($borrar, ...$sobrantes->pluck('id')->all());
        }

        if ($borrar !== []) {
            CosteoAgricola::whereIn('id', $borrar)->delete();
        }
        foreach ($crear as $deseada) {
            CosteoAgricola::create($deseada);
        }
    }

    private static function igual(CosteoAgricola $linea, array $deseada): bool
    {
        foreach ($deseada as $campo => $valor) {
            if (! self::mismoValor($linea->getAttribute($campo), $valor, self::DECIMALES[$campo] ?? null)) {
                return false;
            }
        }

        return true;
    }

    private static function mismoValor(mixed $actual, mixed $deseado, ?int $decimales): bool
    {
        if ($actual instanceof \DateTimeInterface) {
            $actual = $actual->format('Y-m-d');
        }
        if ($deseado instanceof \DateTimeInterface) {
            $deseado = $deseado->format('Y-m-d');
        }
        if ($actual === null || $deseado === null) {
            return $actual === $deseado;
        }
        if ($decimales !== null) {
            return number_format((float) $actual, $decimales, '.', '') === number_format((float) $deseado, $decimales, '.', '');
        }

        return (string) $actual === (string) $deseado;
    }

    private static function par($loteId, $temporadaId): string
    {
        return (int) $loteId . ':' . (int) $temporadaId;
    }
}
