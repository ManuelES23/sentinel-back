<?php

namespace App\Http\Controllers\Api\Ventas;

use App\Http\Controllers\Controller;
use App\Models\Enterprise;
use App\Services\Abcsoft\AbcsoftNoDisponible;
use App\Services\Abcsoft\CarteraService;
use App\Support\PermisoSubmodulo;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Ventas › Cartera: lo que deben los clientes, leído en vivo de ABCSoft. Todo exige el permiso `ver` (también un admin). */
class CarteraController extends Controller
{
    public function __construct(private readonly CarteraService $cartera) {}

    public function index(Request $request): JsonResponse
    {
        return $this->conClave($request, fn (int $clave) => response()->json(['success' => true, 'data' => $this->cartera->resumen($clave)]));
    }

    public function factura(Request $request, string $tipo, string $folio): JsonResponse
    {
        return $this->conClave($request, function (int $clave) use ($tipo, $folio) {
            $detalle = $this->cartera->detalle($clave, $tipo, (int) $folio);

            return $detalle === null
                ? $this->error('La factura ya no existe o se canceló en ABCSoft.', 404)
                : response()->json(['success' => true, 'data' => $detalle]);
        });
    }

    /** @param Closure(int): JsonResponse $responder */
    private function conClave(Request $request, Closure $responder): JsonResponse
    {
        // EmpresaDeLaRuta ya comprobó la empresa y el acceso, y fijó la cabecera con el slug de la URL.
        $empresa = Enterprise::where('slug', (string) $request->header('X-Enterprise-Slug'))->firstOrFail();
        $clave = config('abcsoft.empresas')[$empresa->slug] ?? null;
        if ($clave === null) {
            return $this->error('Esta empresa no lleva su cartera en ABCSoft.', 404);
        }
        if (! PermisoSubmodulo::tiene($request->user()?->id, $empresa->id, 'ventas', 'cartera', 'cartera', 'ver')) {
            return $this->error('No tienes permiso para ver la cartera.', 403);
        }

        try {
            return $responder((int) $clave);
        } catch (AbcsoftNoDisponible $e) {
            return $this->error($e->getMessage(), 503);
        }
    }

    private function error(string $mensaje, int $codigo): JsonResponse
    {
        return response()->json(['status' => 'error', 'message' => $mensaje], $codigo);
    }
}
