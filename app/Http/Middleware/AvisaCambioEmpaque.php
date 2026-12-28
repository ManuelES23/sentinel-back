<?php

namespace App\Http\Middleware;

use App\Events\EmpaqueDashboardUpdated;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Avisa al dashboard de empaque después de cualquier captura que salió bien.
 * Va sobre el grupo de rutas y no sobre los modelos para cubrir también las
 * escrituras por query builder.
 */
class AvisaCambioEmpaque
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    /** Ya enviada la respuesta: la captura no espera al servidor de tiempo real. */
    public function terminate(Request $request, Response $response): void
    {
        if ($request->isMethodSafe() || ! $response->isSuccessful()) {
            return;
        }

        try {
            broadcast(new EmpaqueDashboardUpdated(
                'updated',
                [],
                'splendidfarms',
                'operacion-agricola',
                'empaque',
            ));
        } catch (\Throwable $e) {
            Log::warning('Dashboard de empaque: no se pudo avisar', ['error' => $e->getMessage()]);
        }
    }
}
