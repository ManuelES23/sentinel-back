<?php

namespace App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible;

use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\Concerns\PermisoCombustible;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class PermisosController extends Controller
{
    use PermisoCombustible;

    /** GET mis-permisos (sin permiso propio): qué puede hacer el usuario en Combustible, para mostrar u ocultar botones. */
    public function index(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->permisosUsuario()]);
    }
}
