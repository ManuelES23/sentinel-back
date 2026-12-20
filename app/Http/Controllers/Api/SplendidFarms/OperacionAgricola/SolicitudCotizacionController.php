<?php

namespace App\Http\Controllers\Api\SplendidFarms\OperacionAgricola;

use App\Http\Controllers\Controller;
use App\Mail\Compras\SolicitudCotizacionMail;
use App\Models\RequisicionCampo;
use App\Models\SolicitudCotizacionProveedor;
use App\Models\Supplier;
use App\Services\Compras\AlcanceCompras;
use App\Services\Compras\PermisosCompras;
use App\Services\Compras\SolicitudesCotizacion;
use App\Services\Inventory\AlmacenAccessService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Compras le pide a un proveedor que capture su cotización en un enlace público.
 * Todas las rutas exigen `cotizar` y que la requisición sea visible.
 */
class SolicitudCotizacionController extends Controller
{
    public function __construct(
        private AlmacenAccessService $almacenes,
        private AlcanceCompras $alcance,
        private PermisosCompras $permisos,
        private SolicitudesCotizacion $solicitudes,
    ) {
    }

    public function index(Request $request, RequisicionCampo $requisicion): JsonResponse
    {
        $this->autorizar($request, $requisicion);

        $lista = SolicitudCotizacionProveedor::with('supplier:id,code,business_name,trade_name,email')
            ->where('requisicion_campo_id', $requisicion->id)
            ->orderByDesc('id')->get()
            ->map(fn (SolicitudCotizacionProveedor $s) => $this->presentar($s));

        return response()->json(['success' => true, 'data' => $lista]);
    }

    public function store(Request $request, RequisicionCampo $requisicion): JsonResponse
    {
        $this->autorizar($request, $requisicion);
        $datos = $request->validate([
            'supplier_id' => ['required', 'integer', Rule::exists('suppliers', 'id')->where('is_active', true)],
            'fecha_limite' => 'required|date',
        ], ['supplier_id.exists' => 'El proveedor no existe o está inactivo.']);

        [$solicitud, $token] = $this->solicitudes->crear(
            $requisicion, Supplier::findOrFail($datos['supplier_id']), Carbon::parse($datos['fecha_limite']), $request->user()
        );

        return response()->json([
            'success' => true,
            'message' => 'Solicitud creada',
            'data' => $this->presentar($solicitud->load('supplier')) + ['enlace' => $this->solicitudes->urlPublica($token)],
        ], 201);
    }

    /** Copiar enlace: rota el token (el anterior deja de servir). */
    public function enlace(Request $request, RequisicionCampo $requisicion, SolicitudCotizacionProveedor $solicitud): JsonResponse
    {
        $this->autorizar($request, $requisicion, $solicitud);
        $this->exigirVigente($solicitud);

        return response()->json(['success' => true, 'data' => [
            'enlace' => $this->solicitudes->urlPublica($this->solicitudes->rotar($solicitud)),
        ]]);
    }

    public function vistaPrevia(Request $request, RequisicionCampo $requisicion, SolicitudCotizacionProveedor $solicitud): JsonResponse
    {
        $this->autorizar($request, $requisicion, $solicitud);
        $this->exigirVigente($solicitud);
        $datos = $request->validate(['to' => 'nullable|email|max:190', 'asunto' => 'nullable|string|max:190', 'mensaje' => 'nullable|string|max:3000']);

        $correo = $this->armar($solicitud, $request, $datos, $this->solicitudes->urlPublica('<tu-enlace-personal>'));

        return response()->json(['success' => true, 'data' => [
            'to' => $datos['to'] ?? $this->correoDelProveedor($solicitud->supplier),
            'asunto' => $correo->asunto,
            'mensaje' => $correo->mensaje,
            'html' => $correo->render(),
        ]]);
    }

    public function correo(Request $request, RequisicionCampo $requisicion, SolicitudCotizacionProveedor $solicitud): JsonResponse
    {
        $this->autorizar($request, $requisicion, $solicitud);
        $this->exigirVigente($solicitud);
        $datos = $request->validate([
            'to' => 'required|email|max:190',
            'asunto' => 'nullable|string|max:190',
            'mensaje' => 'nullable|string|max:3000',
        ], ['to.required' => 'Escribe el correo del proveedor.', 'to.email' => 'El correo no es válido.']);

        try {
            DB::transaction(function () use ($solicitud, $request, $datos) {
                $enlace = $this->solicitudes->urlPublica($this->solicitudes->rotar($solicitud));
                Mail::to($datos['to'])->send($this->armar($solicitud, $request, $datos, $enlace));
                $solicitud->update(['correo_enviado_a' => $datos['to'], 'correo_enviado_at' => now()]);
            });
        } catch (Throwable $e) {
            // Si algo falla, la transacción deshace la rotación: el enlace que Compras ya tenía sigue sirviendo.
            Log::error('No se pudo enviar la solicitud de cotización por correo.', ['solicitud' => $solicitud->id, 'error' => $e::class . ': ' . $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'No se pudo enviar el correo. Revisa la dirección o la configuración del servidor de correo.',
            ], 422);
        }

        return response()->json(['success' => true, 'message' => 'Correo enviado', 'data' => $this->presentar($solicitud->fresh('supplier'))]);
    }

    public function destroy(Request $request, RequisicionCampo $requisicion, SolicitudCotizacionProveedor $solicitud): JsonResponse
    {
        $this->autorizar($request, $requisicion, $solicitud);
        $this->solicitudes->revocar($solicitud);

        return response()->json(['success' => true, 'message' => 'Solicitud revocada']);
    }

    private function autorizar(Request $request, RequisicionCampo $requisicion, ?SolicitudCotizacionProveedor $solicitud = null): void
    {
        $empresa = $this->almacenes->resolverEmpresa($request);
        $user = $request->user();
        abort_unless($this->permisos->puedeCotizar($user, $empresa), 403, 'No tienes permiso para cotizar');
        abort_unless($this->alcance->puedeVer($user, $empresa, $requisicion, 'almacen_id'), 403, 'No tienes acceso a esta requisición');
        abort_if($solicitud && (int) $solicitud->requisicion_campo_id !== (int) $requisicion->id, 404);
    }

    private function exigirVigente(SolicitudCotizacionProveedor $solicitud): void
    {
        abort_if($solicitud->revocada_at, 422, 'La solicitud está revocada.');
        abort_unless($solicitud->supplier && $solicitud->requisicion, 422, 'El proveedor o la requisición de esta solicitud ya no existe.');
    }

    private function armar(SolicitudCotizacionProveedor $s, Request $request, array $datos, string $enlace): SolicitudCotizacionMail
    {
        $s->loadMissing(['requisicion.empresa', 'supplier']);
        $empresa = $s->requisicion->empresa?->razon_social ?: ($s->requisicion->empresa?->name ?? '');
        $folio = $s->requisicion->numero_requisicion;
        $proveedor = $s->supplier->trade_name ?: $s->supplier->business_name;

        return new SolicitudCotizacionMail(
            asunto: ($datos['asunto'] ?? null) ?: "Solicitud de cotización {$folio} · {$empresa}",
            mensaje: ($datos['mensaje'] ?? null) ?: "Hola {$proveedor},\n\nTe pedimos tu cotización de los productos de la requisición {$folio}. Entra al enlace, captura tus precios y envíala; también puedes adjuntar tu cotización en PDF o foto.",
            enlace: $enlace,
            empresa: $empresa,
            folio: $folio,
            fechaLimite: $s->fecha_limite->format('d/m/Y'),
            remitente: $request->user()->name,
        );
    }

    private function correoDelProveedor(Supplier $supplier): ?string
    {
        return $supplier->email ?: $supplier->contacts()->whereNotNull('email')->where('email', '!=', '')->value('email');
    }

    private function presentar(SolicitudCotizacionProveedor $s): array
    {
        return [
            'id' => $s->id,
            'supplier_id' => $s->supplier_id,
            'proveedor' => $s->supplier?->trade_name ?: $s->supplier?->business_name,
            'correo_proveedor' => $s->supplier ? $this->correoDelProveedor($s->supplier) : null,
            'fecha_limite' => $s->fecha_limite->toDateString(),
            'estado' => $this->solicitudes->estado($s),
            'renglones' => count($s->renglones_ids ?? []),
            'correo_enviado_a' => $s->correo_enviado_a,
            'correo_enviado_at' => $s->correo_enviado_at?->toIso8601String(),
            'respondida_at' => $s->respondida_at?->toIso8601String(),
            'cotizacion_id' => $s->cotizacion_id,
        ];
    }
}
