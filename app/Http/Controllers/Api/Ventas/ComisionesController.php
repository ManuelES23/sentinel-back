<?php

namespace App\Http\Controllers\Api\Ventas;

use App\Http\Controllers\Api\Ventas\Concerns\EmpresaDeAbcsoft;
use App\Http\Controllers\Controller;
use App\Services\Abcsoft\ComisionesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Ventas › Comisiones: lo que se le paga a cada vendedor y a cobranza, calculado en vivo de ABCSoft. Con su propio permiso. */
class ComisionesController extends Controller
{
    use EmpresaDeAbcsoft;

    public function __construct(private readonly ComisionesService $comisiones) {}

    public function index(Request $request): JsonResponse
    {
        return $this->conClave($request, 'comisiones', 'las comisiones', fn (int $clave) => response()->json(['success' => true, 'data' => $this->comisiones->resumen($clave)]));
    }
}
