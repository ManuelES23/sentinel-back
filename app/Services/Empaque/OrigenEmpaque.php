<?php

namespace App\Services\Empaque;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Filtros de productor, zona y lote del dashboard de empaque. El origen de la fruta es su
 * recepción: directa en recepciones, y por el proceso en lo demás. La zona es la anotada en
 * la recepción y, si no trae, la de su lote.
 *
 * «Sin origen» es la fruta sin recepción detrás: sin proceso, con el proceso borrado o con
 * un proceso sin recepción (o con la recepción borrada). Con un filtro puesto queda fuera.
 */
final class OrigenEmpaque
{
    /** @var ?array<int, int>  recepción de cada proceso que la tiene */
    private ?array $deProceso = null;

    /** @var ?array<int, int>  recepciones que pasan los filtros, como llaves */
    private ?array $pasan = null;

    private function __construct(
        private ?int $productorId,
        private ?int $zonaId,
        private ?int $loteId,
        private int $temporadaId,
    ) {
    }

    /**
     * El empaque no acota el origen: un pallet cargado o embarcado en otro empaque sigue
     * viniendo de su recepción. Solo acota las `opciones`.
     *
     * @param  array{productor_id?: mixed, zona_cultivo_id?: mixed, lote_id?: mixed}  $filtros
     */
    public static function desde(array $filtros, int $temporadaId, ?int $entityId): self
    {
        $id = fn (string $campo): ?int => isset($filtros[$campo]) ? (int) $filtros[$campo] : null;

        return new self($id('productor_id'), $id('zona_cultivo_id'), $id('lote_id'), $temporadaId);
    }

    public function activo(): bool
    {
        return $this->productorId !== null || $this->zonaId !== null || $this->loteId !== null;
    }

    public function recepcion(?int $recepcionId): bool
    {
        if (! $this->activo()) {
            return true;
        }

        $this->pasan ??= self::recepciones($this->temporadaId)
            ->when($this->productorId !== null, fn ($q) => $q->where('r.productor_id', $this->productorId))
            ->when($this->zonaId !== null, fn ($q) => $q->whereRaw('COALESCE(r.zona_cultivo_id, l.zona_cultivo_id) = ?', [$this->zonaId]))
            ->when($this->loteId !== null, fn ($q) => $q->where('r.lote_id', $this->loteId))
            ->pluck('r.id')
            ->flip()
            ->all();

        return $recepcionId !== null && isset($this->pasan[$recepcionId]);
    }

    public function proceso(?int $procesoId): bool
    {
        return ! $this->activo() || $this->recepcion($this->recepcionDe($procesoId));
    }

    public function tieneOrigen(?int $procesoId): bool
    {
        return $this->recepcionDe($procesoId) !== null;
    }

    /**
     * Productores, zonas y lotes de las recepciones no rechazadas, por nombre.
     *
     * @return array{productores: list<array{id: int, nombre: string}>, zonas: list<array{id: int, nombre: string}>, lotes: list<array{id: int, nombre: string}>}
     */
    public static function opciones(int $temporadaId, ?int $entityId): array
    {
        $filas = self::recepciones($temporadaId)
            ->leftJoin('productores as pd', 'pd.id', '=', 'r.productor_id')
            ->leftJoin('zonas_cultivo as z', 'z.id', '=', DB::raw('COALESCE(r.zona_cultivo_id, l.zona_cultivo_id)'))
            ->where('r.status', '<>', 'rechazada')
            ->when($entityId, fn ($q) => $q->where('r.entity_id', $entityId))
            ->distinct()
            ->get([
                'pd.id as productor_id', 'pd.nombre as productor', 'pd.apellido',
                'z.id as zona_id', 'z.nombre as zona',
                'l.id as lote_id', 'l.nombre as lote',
            ]);

        $lista = fn (string $llave, callable $nombre): array => $filas
            ->whereNotNull($llave)
            ->unique($llave)
            ->map(fn (object $f) => ['id' => (int) $f->$llave, 'nombre' => $nombre($f)])
            ->sort(fn (array $a, array $b) => strnatcasecmp($a['nombre'], $b['nombre']) ?: $a['id'] <=> $b['id'])
            ->values()
            ->all();

        return [
            'productores' => $lista('productor_id', fn (object $f) => trim($f->productor.' '.$f->apellido)),
            'zonas' => $lista('zona_id', fn (object $f) => (string) $f->zona),
            'lotes' => $lista('lote_id', fn (object $f) => (string) $f->lote),
        ];
    }

    private function recepcionDe(?int $procesoId): ?int
    {
        $this->deProceso ??= DB::table('proceso_empaque as pr')
            ->join('recepciones_empaque as r', 'r.id', '=', 'pr.recepcion_id')
            ->where('r.temporada_id', $this->temporadaId)
            ->whereNull('r.deleted_at')
            ->whereNull('pr.deleted_at')
            // Por `recepcion_id`: con dos columnas `id`, `pluck` se queda con una sola.
            ->pluck('pr.recepcion_id', 'pr.id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        return $procesoId === null ? null : ($this->deProceso[$procesoId] ?? null);
    }

    /** Recepciones vigentes de la temporada, con su lote aunque ya esté borrado. */
    private static function recepciones(int $temporadaId): Builder
    {
        return DB::table('recepciones_empaque as r')
            ->leftJoin('lotes as l', 'l.id', '=', 'r.lote_id')
            ->where('r.temporada_id', $temporadaId)
            ->whereNull('r.deleted_at');
    }
}
