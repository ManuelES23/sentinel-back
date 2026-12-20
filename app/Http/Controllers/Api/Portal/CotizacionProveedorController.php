<?php

namespace App\Http\Controllers\Api\Portal;

use App\Http\Controllers\Controller;
use App\Models\SolicitudCotizacionProveedor;
use App\Services\Compras\AvisosCompras;
use App\Services\Compras\SolicitudesCotizacion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Página pública donde un proveedor captura su cotización (sin usuario del sistema).
 * Un token desconocido, revocado o mal formado responde siempre el mismo 404.
 */
class CotizacionProveedorController extends Controller
{
    public function __construct(private SolicitudesCotizacion $solicitudes, private AvisosCompras $avisos)
    {
    }

    public function show(string $token): JsonResponse
    {
        $solicitud = $this->solicitudes->resolver($token);
        if (! $solicitud) {
            return $this->noValido();
        }

        return response()->json(['success' => true, 'data' => $this->solicitudes->vistaPublica($solicitud)]);
    }

    public function store(Request $request, string $token): JsonResponse
    {
        $solicitud = $this->solicitudes->resolver($token);
        if (! $solicitud) {
            return $this->noValido();
        }

        $datos = $request->validate([
            'dias_entrega' => 'nullable|integer|min:0|max:365',
            'condiciones_pago' => 'nullable|string|max:150',
            'vigencia' => 'nullable|date|after_or_equal:today',
            'notas' => 'nullable|string|max:2000',
            'detalles' => 'required|array|min:1|max:300',
            'detalles.*.requisicion_detalle_id' => 'required|integer|distinct',
            'detalles.*.disponible' => 'nullable|boolean',
            'detalles.*.precio_unitario' => 'nullable|numeric|min:0|max:99999999',
            'detalles.*.tax_rate' => 'nullable|numeric|min:0|max:100',
        ]);

        $primera = $solicitud->respondida_at === null;
        $this->solicitudes->capturar($solicitud, $datos);
        if ($primera) {
            $this->avisos->cotizacionCapturada($solicitud->fresh());
        }

        return response()->json(['success' => true, 'message' => 'Cotización enviada. Gracias.', 'data' => $this->solicitudes->vistaPublica($solicitud->fresh())]);
    }

    public function archivo(Request $request, string $token): JsonResponse
    {
        $solicitud = $this->solicitudes->resolver($token);
        if (! $solicitud) {
            return $this->noValido();
        }

        $request->validate(['archivo' => 'required|file|mimes:pdf,jpg,jpeg,png|max:10240']);
        $this->solicitudes->adjuntar($solicitud, $request->file('archivo'));

        return response()->json(['success' => true, 'message' => 'Archivo adjuntado', 'data' => $this->solicitudes->vistaPublica($solicitud->fresh())]);
    }

    private function noValido(): JsonResponse
    {
        return response()->json(['success' => false, 'message' => 'Este enlace no es válido o ya no está disponible.'], 404);
    }
}
