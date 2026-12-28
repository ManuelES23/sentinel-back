<?php

namespace App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque;

use App\Http\Controllers\Controller;
use App\Models\SalidaRezagaEmpaque;
use App\Models\Temporada;
use App\Services\Empaque\OrigenEmpaque;
use App\Services\Empaque\PeriodoEmpaque;
use App\Services\Empaque\Pestanas\CalidadEmpaquePestana;
use App\Services\Empaque\Pestanas\EmbarquesEmpaque;
use App\Services\Empaque\Pestanas\EntradaEmpaque;
use App\Services\Empaque\Pestanas\ProduccionEmpaque;
use App\Services\Empaque\Pestanas\RezagaEmpaquePestana;
use App\Support\Empaque\ModoEmpaque;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Las pestañas del dashboard de empaque: comparten temporada, empaque, periodo y origen. */
class PestanasEmpaqueController extends Controller
{
    public function entrada(Request $request, EntradaEmpaque $entrada): JsonResponse
    {
        [$temporada, $entityId, $periodo, $origen] = $this->filtros($request);

        // Toda recepción tiene sus propios datos: aquí nada queda «sin origen».
        return $this->pestana($temporada, $entityId, $periodo, null, $entrada->de($temporada, $entityId, $periodo, $origen));
    }

    public function produccion(Request $request, ProduccionEmpaque $produccion): JsonResponse
    {
        [$temporada, $entityId, $periodo, $origen] = $this->filtros($request);
        ['periodo' => $fechas, 'sin_origen' => $sinOrigen, 'datos' => $datos] = $produccion->de($temporada, $entityId, $periodo, $origen);

        return $this->pestana($temporada, $entityId, $periodo, $sinOrigen, $datos, $fechas);
    }

    public function embarques(Request $request, EmbarquesEmpaque $embarques): JsonResponse
    {
        [$temporada, $entityId, $periodo, $origen] = $this->filtros($request);
        ['periodo' => $fechas, 'sin_origen' => $sinOrigen, 'datos' => $datos] = $embarques->de($temporada, $entityId, $periodo, $origen);

        return $this->pestana($temporada, $entityId, $periodo, $sinOrigen, $datos, $fechas);
    }

    public function rezaga(Request $request, RezagaEmpaquePestana $rezaga): JsonResponse
    {
        [$temporada, $entityId, $periodo, $origen] = $this->filtros($request);
        ['periodo' => $fechas, 'sin_origen' => $sinOrigen, 'datos' => $datos] = $rezaga->de(
            $temporada,
            $entityId,
            $periodo,
            $origen,
            // La lista dice a quién se vendió y en cuánto: pide lo mismo que Salidas de rezaga.
            SalidaRezagaEmpaque::usuarioPuede($request->user()?->id, SalidaRezagaEmpaque::submoduloId(), 'view'),
        );

        return $this->pestana($temporada, $entityId, $periodo, $sinOrigen, $datos, $fechas);
    }

    public function calidad(Request $request, CalidadEmpaquePestana $calidad): JsonResponse
    {
        [$temporada, $entityId, $periodo, $origen] = $this->filtros($request);
        ['sin_origen' => $sinOrigen, 'datos' => $datos] = $calidad->de($temporada, $entityId, $periodo, $origen);

        return $this->pestana($temporada, $entityId, $periodo, $sinOrigen, $datos);
    }

    /** Lo que llevan todas las pestañas, más lo propio de cada una. */
    private function pestana(
        Temporada $t,
        ?int $entityId,
        PeriodoEmpaque $p,
        mixed $sinOrigen,
        array $datos,
        ?array $periodo = null,
    ): JsonResponse {
        return response()->json([
            'success' => true,
            'data' => [
                'modo' => ModoEmpaque::de($t, $entityId),
                // Quien ya leyó la temporada manda sus fechas y se ahorra leerla otra vez.
                'periodo' => $periodo ?? $p->aArregloDeTemporada($t->id, $entityId),
                'opciones' => OrigenEmpaque::opciones($t->id, $entityId),
                'sin_origen' => $sinOrigen,
            ] + $datos,
        ]);
    }

    /** @return array{0: Temporada, 1: ?int, 2: PeriodoEmpaque, 3: OrigenEmpaque} */
    protected function filtros(Request $request): array
    {
        $datos = $request->validate([
            'temporada_id' => 'required|integer|exists:temporadas,id',
            'entity_id' => 'nullable|integer|exists:entities,id',
            'periodo' => 'nullable|in:hoy,7d,temporada,personalizado',
            'from' => 'nullable|required_if:periodo,personalizado|date_format:Y-m-d',
            'to' => 'nullable|required_if:periodo,personalizado|date_format:Y-m-d|after_or_equal:from',
            'productor_id' => 'nullable|integer',
            'zona_cultivo_id' => 'nullable|integer',
            'lote_id' => 'nullable|integer',
        ]);

        $temporada = Temporada::findOrFail($datos['temporada_id']);
        $entityId = isset($datos['entity_id']) ? (int) $datos['entity_id'] : null;
        $periodo = PeriodoEmpaque::resolver(
            $datos['periodo'] ?? 'hoy',
            $datos['from'] ?? null,
            $datos['to'] ?? null,
            $temporada->id,
            $entityId,
        );

        return [$temporada, $entityId, $periodo, OrigenEmpaque::desde($datos, $temporada->id, $entityId)];
    }
}
