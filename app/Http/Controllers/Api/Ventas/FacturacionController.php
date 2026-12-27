<?php

namespace App\Http\Controllers\Api\Ventas;

use App\Http\Controllers\Api\Ventas\Concerns\EmpresaDeAbcsoft;
use App\Http\Controllers\Controller;
use App\Services\Abcsoft\FacturacionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Ventas › Facturación: lo que se vendió y lo que se ganó, leído en vivo de ABCSoft. Su permiso es aparte del de Cartera. */
class FacturacionController extends Controller
{
    use EmpresaDeAbcsoft;

    public function __construct(private readonly FacturacionService $facturacion) {}

    public function index(Request $request): JsonResponse
    {
        return $this->conClave($request, 'facturacion', 'la facturación', fn (int $clave) => response()->json(['success' => true, 'data' => $this->facturacion->resumen($clave)]));
    }
}
