<?php

namespace App\Http\Controllers\Api\Ventas\Concerns;

use App\Models\Enterprise;
use App\Services\Abcsoft\AbcsoftNoDisponible;
use App\Support\PermisoSubmodulo;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Lo que comparten las pantallas que leen ABCSoft: la clave de la empresa, el permiso `ver` (también un admin) y el 503. */
trait EmpresaDeAbcsoft
{
    /**
     * @param  string  $pantalla  slug del módulo y de su submódulo en la aplicación «ventas»
     * @param  string  $nombre  cómo se le dice en los mensajes, con su artículo: «la cartera»
     * @param  Closure(int): JsonResponse  $responder  recibe el IDEMPRESA
     */
    private function conClave(Request $request, string $pantalla, string $nombre, Closure $responder): JsonResponse
    {
        // EmpresaDeLaRuta ya comprobó la empresa y el acceso, y fijó la cabecera con el slug de la URL.
        $empresa = Enterprise::where('slug', (string) $request->header('X-Enterprise-Slug'))->firstOrFail();
        $clave = config('abcsoft.empresas')[$empresa->slug] ?? null;
        if ($clave === null) {
            return $this->error("Esta empresa no lleva {$nombre} en ABCSoft.", 404);
        }
        if (! PermisoSubmodulo::tiene($request->user()?->id, $empresa->id, 'ventas', $pantalla, $pantalla, 'ver')) {
            return $this->error("No tienes permiso para ver {$nombre}.", 403);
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
