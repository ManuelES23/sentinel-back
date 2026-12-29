<?php

namespace App\Http\Controllers\Api\Ventas;

use App\Http\Controllers\Api\Ventas\Concerns\EmpresaDeAbcsoft;
use App\Http\Controllers\Controller;
use App\Services\Abcsoft\InventarioService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Ventas › Inventario: qué hay, cuánto y en qué almacén, leído en vivo de ABCSoft. Sin dinero, así que puede verlo un vendedor. */
class InventarioController extends Controller
{
    use EmpresaDeAbcsoft;

    public function __construct(private readonly InventarioService $inventario) {}

    public function index(Request $request): JsonResponse
    {
        return $this->conClave($request, 'inventario', 'el inventario', fn (int $clave) => response()->json(['success' => true, 'data' => $this->inventario->resumen($clave)]));
    }

    /** `?producto=`: hay claves con espacios y signos que no caben en la ruta. */
    public function movimientos(Request $request): JsonResponse
    {
        return $this->conClave($request, 'inventario', 'el inventario', function (int $clave) use ($request) {
            $producto = $request->query('producto');
            if (! is_string($producto) || trim($producto) === '') {
                return $this->error('Falta la clave del producto.', 422);
            }
            $datos = $this->inventario->movimientos($clave, $producto);

            return $datos === null ? $this->error('El producto ya no existe en ABCSoft.', 404) : response()->json(['success' => true, 'data' => $datos]);
        });
    }
}
