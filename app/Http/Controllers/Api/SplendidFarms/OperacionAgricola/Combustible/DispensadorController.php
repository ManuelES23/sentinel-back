<?php

namespace App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible;

use App\Exceptions\Combustible\DispensadorNoDisponible;
use App\Exceptions\Combustible\SincronizacionOcupada;
use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\Concerns\PermisoCombustible;
use App\Http\Controllers\Controller;
use App\Models\Combustible\CombustibleSincronizacion;
use App\Models\Combustible\CombustibleTanque;
use App\Models\User;
use App\Services\Combustible\DispensadorTriton;
use App\Services\Combustible\NivelTanque;
use App\Services\Combustible\SincronizadorDispensador;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Estado del dispensador (Triton) y sincronización manual. Nada de lo que sale de aquí lleva el
 * token ni la URL del dispensador: el estado solo informa si está configurado y encendido.
 */
class DispensadorController extends Controller
{
    use PermisoCombustible;

    public function __construct(
        private readonly DispensadorTriton $triton,
        private readonly SincronizadorDispensador $sincronizador,
    ) {
    }

    /** GET dispensador/estado (view) */
    public function estado(): JsonResponse
    {
        $this->exigirPermiso('view');

        $tanque = CombustibleTanque::where('enterprise_id', $this->empresaSf())
            ->whereKey((int) config('combustible.dispensador.tanque_id'))
            ->first(['id', 'nombre']);

        $ultima = CombustibleSincronizacion::where('enterprise_id', $this->empresaSf())
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->first();

        return response()->json([
            'success' => true,
            'data' => [
                'habilitado' => $this->triton->habilitado(),
                'configurado' => $this->triton->configurado(),
                'tanque' => $tanque ? ['id' => $tanque->id, 'nombre' => $tanque->nombre] : null,
                'ultima' => $ultima ? $this->fila($ultima) : null,
            ],
        ]);
    }

    /** GET dispensador/nivel (view): lectura del sensor y su diferencia contra el libro. Un fallo de la API va en `aviso`. */
    public function nivel(NivelTanque $nivel): JsonResponse
    {
        $this->exigirPermiso('view');

        return response()->json(['success' => true, 'data' => $nivel->consultar()]);
    }

    /** POST dispensador/sincronizar (sincronizar): corrida manual a nombre de quien la pide. */
    public function sincronizar(): JsonResponse
    {
        $this->exigirPermiso('sincronizar');

        try {
            $corrida = $this->sincronizador->sincronizar(CombustibleSincronizacion::ORIGEN_MANUAL, (int) Auth::id());
        } catch (DispensadorNoDisponible $e) {
            // Apagado, sin configurar o con el tanque mal configurado: el mensaje ya viene limpio.
            throw ValidationException::withMessages(['dispensador' => $e->getMessage()]);
        } catch (SincronizacionOcupada) {
            return response()->json([
                'status' => 'error',
                'message' => 'Ya hay una sincronización en curso; intenta en unos minutos.',
            ], 409);
        }

        return response()->json(['success' => true, 'data' => $this->fila($corrida)]);
    }

    /** @return array<string, mixed> */
    private function fila(CombustibleSincronizacion $s): array
    {
        $usuario = $s->user_id ? User::find($s->user_id, ['id', 'name']) : null;

        return [
            'id' => $s->id,
            'origen' => $s->origen,
            'estado' => $s->estado,
            'desde' => $s->desde?->toIso8601String(),
            'hasta' => $s->hasta?->toIso8601String(),
            'nuevas' => (int) $s->nuevas,
            'duplicadas' => (int) $s->duplicadas,
            'por_revisar' => (int) $s->por_revisar,
            'errores' => (int) $s->errores,
            'mensaje' => $s->mensaje,
            'started_at' => $s->started_at?->toIso8601String(),
            'finished_at' => $s->finished_at?->toIso8601String(),
            'usuario' => $usuario ? ['id' => $usuario->id, 'name' => $usuario->name] : null,
        ];
    }
}
