<?php

namespace App\Services\Empaque;

use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * El periodo que pide el dashboard de empaque y contra cuál se compara. «Hoy» es el de la
 * zona de la aplicación; si no hay recepciones ni producción, es el último día que las hubo.
 */
final class PeriodoEmpaque
{
    /** @param  ?array{desde: string, hasta: string}  $comparado */
    private function __construct(
        public readonly string $clave,
        public readonly ?string $desde,
        public readonly ?string $hasta,
        public readonly bool $ultimoMovimiento = false,
        public readonly ?array $comparado = null,
    ) {
    }

    /**
     * Como viaja en el JSON: siempre con fechas; en `temporada`, las del primer y último
     * de los días con movimiento (`$fechas`, Y-m-d).
     */
    public function aArreglo(Collection $fechas): array
    {
        $hoy = Carbon::today()->toDateString();

        return [
            'clave' => $this->clave,
            'desde' => $this->desde ?? $fechas->min() ?? $hoy,
            'hasta' => $this->hasta ?? $fechas->max() ?? $hoy,
            'ultimo_movimiento' => $this->ultimoMovimiento,
            'comparado' => $this->comparado,
        ];
    }

    /**
     * `aArreglo` para quien no tiene ya leída la temporada: cuenta recepciones, producción y
     * cajas embarcadas, como Ejecutivo. Solo consulta si al periodo le faltan fechas; quien ya
     * leyó los pallets de la temporada los pasa en `$partes`. En `$otras`, las fechas (Y-m-d) de
     * lo propio de una pestaña.
     */
    public function aArregloDeTemporada(int $temporadaId, ?int $entityId, ?PartesDePallets $partes = null, ?Collection $otras = null): array
    {
        if ($this->desde !== null && $this->hasta !== null) {
            return $this->aArreglo(collect());
        }

        $fechas = fn (string $tabla, string $columna): Collection => DB::table($tabla)
            ->whereNull('deleted_at')
            ->where('temporada_id', $temporadaId)
            ->when($entityId, fn ($q) => $q->where('entity_id', $entityId))
            ->distinct()
            ->pluck($columna)
            ->map(fn (string $f) => substr($f, 0, 10));

        return $this->aArreglo($fechas('recepciones_empaque', 'fecha_recepcion')
            ->merge($fechas('produccion_empaque', 'fecha_produccion'))
            ->merge(($partes ?? PartesDePallets::deTemporada($temporadaId))
                ->embarcadas($entityId, $this->desde, $this->hasta)
                ->pluck('fecha'))
            ->merge($otras ?? []));
    }

    /** `$desde` y `$hasta` nulos = sin límite (`temporada`). */
    public static function resolver(string $clave, ?string $from, ?string $to, int $temporadaId, ?int $entityId): self
    {
        $tabla = fn (string $nombre): Builder => DB::table($nombre)
            ->whereNull('deleted_at')
            ->where('temporada_id', $temporadaId)
            ->when($entityId, fn ($q) => $q->where('entity_id', $entityId));
        $recepciones = fn (): Builder => $tabla('recepciones_empaque');
        $produccion = fn (): Builder => $tabla('produccion_empaque');
        $conCajas = fn (): Builder => $produccion()->where('is_cola', false)->where('total_cajas', '>', 0);
        $fecha = fn ($v): ?string => $v === null ? null : substr($v, 0, 10);
        $hoy = Carbon::today()->toDateString();

        if ($clave === 'temporada') {
            return new self($clave, null, null);
        }

        if ($clave === 'personalizado') {
            return new self($clave, $from, $to);
        }

        if ($clave === '7d') {
            $desde = Carbon::today()->subDays(6)->toDateString();
            $previo = [
                'desde' => Carbon::today()->subDays(13)->toDateString(),
                'hasta' => Carbon::today()->subDays(7)->toDateString(),
            ];
            $enPrevio = fn (Builder $q, string $col) => $q
                ->whereDate($col, '>=', $previo['desde'])
                ->whereDate($col, '<=', $previo['hasta'])
                ->exists();
            $hayDatos = $enPrevio($conCajas(), 'fecha_produccion') || $enPrevio($recepciones(), 'fecha_recepcion');

            return new self($clave, $desde, $hoy, false, $hayDatos ? $previo : null);
        }

        $ultimo = max(
            $fecha($recepciones()->whereDate('fecha_recepcion', '<=', $hoy)->max('fecha_recepcion')),
            $fecha($produccion()->whereDate('fecha_produccion', '<=', $hoy)->max('fecha_produccion')),
        );
        $dia = $ultimo ?? $hoy;
        $anterior = $fecha($conCajas()->whereDate('fecha_produccion', '<', $dia)->max('fecha_produccion'));

        return new self(
            $clave,
            $dia,
            $dia,
            $dia !== $hoy,
            $anterior === null ? null : ['desde' => $anterior, 'hasta' => $anterior],
        );
    }
}
