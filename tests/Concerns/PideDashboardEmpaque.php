<?php

namespace Tests\Concerns;

use App\Models\Lote;
use App\Models\ZonaCultivo;

/**
 * Lo común de las pruebas de las pestañas del dashboard de empaque, sobre
 * CreatesReporteEmpaqueFixtures: días con recepción y pallet, un segundo lote y la petición.
 * La prueba define `HOY`.
 */
trait PideDashboardEmpaque
{
    private int $folio = 0;

    /** Recepción y pallet de 50 cajas (500 kg), ambos en la fecha dada (hoy por omisión). */
    private function dia(string $fecha = self::HOY, array $recepcion = [], array $pallet = []): array
    {
        $r = $this->crearRecepcionConProduccion(
            $this->productorPrincipal,
            'P'.++$this->folio,
            ['fecha_recepcion' => $fecha] + $recepcion,
        );
        $r['produccion']->update(['fecha_produccion' => $fecha] + $pallet);

        return $r;
    }

    private function otroLote(): Lote
    {
        return Lote::create([
            'zona_cultivo_id' => ZonaCultivo::create(['nombre' => 'Zona Sur', 'is_active' => true])->id,
            'productor_id' => $this->productorSecundario->id,
            'nombre' => 'Lote 2',
            'is_active' => true,
        ]);
    }

    private function pedir(string $url, array $filtros = []): array
    {
        $query = http_build_query($filtros + ['temporada_id' => $this->temporada->id]);
        $base = '/api/splendidfarms/operacion-agricola/empaque/dashboard/';

        return $this->getJson($base.$url.(str_contains($url, '?') ? '&' : '?').$query)
            ->assertOk()->assertJson(['success' => true])->json('data');
    }
}
