<?php

namespace App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible;

use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\Concerns\PermisoCombustible;
use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\Concerns\ValidaCombustible;
use App\Http\Controllers\Controller;
use App\Models\Combustible\CombustibleMaquina;
use App\Models\Combustible\CombustibleMovimiento;
use App\Models\FixedAsset;
use App\Services\Combustible\CandadoTanques;
use App\Services\Combustible\CosteoCombustible;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Ajuste por máquina: si su combustible se costea a los lotes (`va_a_lotes`). */
class MaquinaController extends Controller
{
    use PermisoCombustible;
    use ValidaCombustible;

    /**
     * PUT maquinas/{fixedAssetId} (configurar). Guarda el ajuste y, si cambió, rehace el costeo
     * de los despachos de esa máquina que no están cancelados. Es el único lugar donde un
     * controlador llama a CosteoCombustible: el libro ya lo hace en cada escritura de movimientos.
     */
    public function update(Request $request, int $fixedAssetId, CosteoCombustible $costeo): JsonResponse
    {
        $this->exigirPermiso('configurar');

        $activo = FixedAsset::where('enterprise_id', $this->empresaSf())->findOrFail($fixedAssetId);
        $d = $request->validate(['va_a_lotes' => 'required|boolean'], $this->mensajesCombustible(), $this->atributosCombustible());
        $nuevo = (bool) $d['va_a_lotes'];

        DB::transaction(function () use ($activo, $nuevo, $costeo) {
            // Orden global de candados: tanques (por id) → movimientos → ajuste de máquina → repartos.
            // Los tanques van antes que el ajuste porque rehacer bloquea movimientos y, en el libro,
            // vaALotes bloquea el ajuste después de ellos.
            CandadoTanques::empresa($this->empresaSf());

            $ajuste = CombustibleMaquina::where('enterprise_id', $this->empresaSf())
                ->where('fixed_asset_id', $activo->id)
                ->lockForUpdate()
                ->first();
            // Una máquina sin ajuste propio sí va a lotes.
            $antes = $ajuste ? (bool) $ajuste->va_a_lotes : true;

            CombustibleMaquina::updateOrCreate(
                ['enterprise_id' => $this->empresaSf(), 'fixed_asset_id' => $activo->id],
                ['va_a_lotes' => $nuevo],
            );

            if ($antes !== $nuevo) {
                $costeo->rehacer(
                    CombustibleMovimiento::vigentes()
                        ->where('enterprise_id', $this->empresaSf())
                        ->where('tipo', CombustibleMovimiento::TIPO_DESPACHO)
                        ->where('fixed_asset_id', $activo->id)
                        ->pluck('id')
                        ->all()
                );
            }
        }, 3);

        return response()->json([
            'success' => true,
            'message' => 'Máquina actualizada.',
            'data' => ['fixed_asset_id' => $activo->id, 'va_a_lotes' => $nuevo],
        ]);
    }
}
