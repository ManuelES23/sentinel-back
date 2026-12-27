<?php

namespace App\Http\Controllers\Api\Ventas;

use App\Http\Controllers\Api\Ventas\Concerns\EmpresaDeAbcsoft;
use App\Http\Controllers\Controller;
use App\Services\Abcsoft\CarteraService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Ventas › Cartera: lo que deben los clientes, leído en vivo de ABCSoft. Todo exige el permiso `ver` (también un admin). */
class CarteraController extends Controller
{
    use EmpresaDeAbcsoft;

    public function __construct(private readonly CarteraService $cartera) {}

    public function index(Request $request): JsonResponse
    {
        return $this->conClave($request, 'cartera', 'la cartera', fn (int $clave) => response()->json(['success' => true, 'data' => $this->cartera->resumen($clave)]));
    }

    public function factura(Request $request, string $tipo, string $folio): JsonResponse
    {
        return $this->conClave($request, 'cartera', 'la cartera', function (int $clave) use ($tipo, $folio) {
            $detalle = $this->cartera->detalle($clave, $tipo, (int) $folio);

            return $detalle === null
                ? $this->error('La factura ya no existe o se canceló en ABCSoft.', 404)
                : response()->json(['success' => true, 'data' => $detalle]);
        });
    }
}
