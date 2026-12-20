<?php

namespace App\Http\Controllers\Api\SplendidFarms\Inventory;

use App\Http\Controllers\Controller;
use App\Mail\Compras\OrdenCompraMail;
use App\Models\Entity;
use App\Models\Enterprise;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderDetail;
use App\Models\PurchaseReceipt;
use App\Models\Supplier;
use App\Services\Compras\AlcanceCompras;
use App\Services\Compras\AprobadorOrdenCompra;
use App\Services\Compras\AvisosCompras;
use App\Services\Compras\OrdenCompraPdf;
use App\Services\Compras\PermisosCompras;
use App\Services\Compras\SincronizadorRequisicion;
use App\Services\Inventory\AlmacenAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Controller de Órdenes de Compra
 * Ubicación: inventario/compras/ordenes-compra
 */
class PurchaseOrderController extends Controller
{
    private const ORDENABLES = ['created_at', 'order_date', 'order_number', 'total_amount', 'status', 'expected_date'];

    public function __construct(
        private AlmacenAccessService $almacenes,
        private AlcanceCompras $alcance,
        private AprobadorOrdenCompra $aprobador,
        private AvisosCompras $avisos,
        private PermisosCompras $permisos,
        private SincronizadorRequisicion $requisicion,
    ) {
    }

    /**
     * Empresa resuelta; 403 si la OC no es visible para el usuario.
     *
     * Visible si el usuario ve el almacén destino (alcance por almacén) o si
     * es aprobador de esta OC (el flujo de aprobación es por departamento/
     * empresa, no por almacén, así que un aprobador debe poder ver la OC
     * aunque no tenga acceso a ese almacén).
     */
    private function acceso(Request $request, PurchaseOrder $order): Enterprise
    {
        $empresa = $this->almacenes->resolverEmpresa($request);
        $puedeVer = $this->alcance->puedeVer($request->user(), $empresa, $order, 'almacen_destino_id')
            || $this->aprobador->puedeAprobar($request->user(), $order);
        abort_unless($puedeVer, 403, 'No tienes acceso a esta orden de compra');

        return $empresa;
    }

    public function contexto(Request $request): JsonResponse
    {
        $empresa = $this->almacenes->resolverEmpresa($request);
        $user = $request->user();

        return response()->json(['success' => true, 'data' => [
            'almacenes' => Entity::whereIn('id', $this->almacenes->idsVisibles($user, $empresa))->orderBy('name')->get(['id', 'code', 'name']),
            'puede_confirmar' => $this->permisos->puedeConfirmar($user, $empresa),
            'puede_cotizar' => $this->permisos->puedeCotizar($user, $empresa),
            'puede_gestionar' => $this->permisos->puedeGestionar($user, $empresa),
            'puede_ver_todos' => $this->almacenes->puedeVerTodos($user, $empresa),
            'es_compras' => $this->esCompras($request, $empresa),
        ]]);
    }

    /**
     * El encargado de almacén ve sus OC en solo lectura: crear, editar,
     * mandar a autorizar, enviar, confirmar, cancelar y duplicar es de
     * Compras (permiso `cotizar` en el flujo agrícola, o `gestionar` en
     * empresas sin ese flujo) o de quien ve todos los almacenes.
     */
    private function esCompras(Request $request, Enterprise $empresa): bool
    {
        return $this->permisos->puedeCotizar($request->user(), $empresa)
            || $this->permisos->puedeGestionar($request->user(), $empresa)
            || $this->almacenes->puedeVerTodos($request->user(), $empresa);
    }

    private function exigirCompras(Request $request, Enterprise $empresa): void
    {
        abort_unless($this->esCompras($request, $empresa), 403, 'Solo Compras modifica órdenes de compra');
    }

    public function capacidades(Request $request, PurchaseOrder $order): JsonResponse
    {
        $empresa = $this->acceso($request, $order);

        return response()->json(['success' => true, 'data' => [
            'puede_aprobar' => $order->status === PurchaseOrder::STATUS_PENDING && $this->aprobador->puedeAprobar($request->user(), $order),
            'puede_editar' => $order->is_editable && $this->esCompras($request, $empresa),
            'es_compras' => $this->esCompras($request, $empresa),
        ]]);
    }

    /**
     * Listar órdenes de compra
     */
    public function index(Request $request): JsonResponse
    {
        $empresa = $this->almacenes->resolverEmpresa($request);
        $query = $this->alcance->aplicar(PurchaseOrder::query(), 'almacen_destino_id', $request->user(), $empresa)
            ->with(['supplier', 'details.product', 'createdByUser', 'approvedByUser', 'rejectedByUser:id,name', 'almacenDestino:id,code,name', 'requisicion:id,numero_requisicion,status,prioridad']);

        // Filtros
        if ($request->has('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('order_number', 'like', "%{$search}%")
                    ->orWhereHas('supplier', function ($sq) use ($search) {
                        $sq->where('business_name', 'like', "%{$search}%")
                            ->orWhere('trade_name', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        if ($request->has('supplier_id')) {
            $query->where('supplier_id', $request->supplier_id);
        }

        if ($request->filled('almacen_id')) {
            $query->where('almacen_destino_id', $request->almacen_id);
        }

        if ($request->has('from_date')) {
            $query->where('order_date', '>=', $request->from_date);
        }

        if ($request->has('to_date')) {
            $query->where('order_date', '<=', $request->to_date);
        }

        // Ordenamiento (lista blanca de columnas)
        $sortBy = in_array($request->get('sort_by'), self::ORDENABLES, true) ? $request->get('sort_by') : 'created_at';
        $sortDir = $request->get('sort_dir') === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sortBy, $sortDir);

        // Paginación
        $perPage = $request->get('per_page', 15);
        $orders = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $orders,
        ]);
    }

    /**
     * Crear orden de compra
     */
    public function store(Request $request): JsonResponse
    {
        $empresa = $this->almacenes->resolverEmpresa($request);
        $this->exigirCompras($request, $empresa);

        $validated = $request->validate([
            'supplier_id' => 'required|exists:suppliers,id',
            'order_date' => 'required|date',
            'expected_date' => 'nullable|date|after_or_equal:order_date',
            'expiry_date' => 'nullable|date|after_or_equal:order_date',
            'currency_code' => 'nullable|string|max:3',
            'exchange_rate' => 'nullable|numeric|min:0',
            'payment_conditions' => 'nullable|string',
            'discount_amount' => 'nullable|numeric|min:0',
            'shipping_address' => 'nullable|string',
            'shipping_method' => 'nullable|string|max:100',
            'delivery_instructions' => 'nullable|string',
            'notes' => 'nullable|string',
            'internal_notes' => 'nullable|string',
            // Campos de autorización
            'requested_by' => 'nullable|string|max:255',
            'department_head' => 'nullable|string|max:255',
            'authorized_by_name' => 'nullable|string|max:255',
            // Almacén destino
            'almacen_destino_id' => 'nullable|integer|exists:entities,id',
            // Detalles
            'details' => 'required|array|min:1',
            'details.*.product_id' => 'required|exists:products,id',
            'details.*.quantity_ordered' => 'required|numeric|min:0.01',
            'details.*.unit_id' => 'nullable|exists:units_of_measure,id',
            'details.*.unit_price' => 'required|numeric|min:0',
            'details.*.discount_percent' => 'nullable|numeric|min:0|max:100',
            'details.*.tax_rate' => 'nullable|numeric|min:0|max:100',
            'details.*.expected_date' => 'nullable|date',
            'details.*.notes' => 'nullable|string',
        ]);

        if (! empty($validated['almacen_destino_id'])) {
            abort_unless($this->almacenes->puedeVer($request->user(), $empresa, (int) $validated['almacen_destino_id']), 403, 'No tienes acceso a ese almacén');
        }
        $validated['enterprise_id'] = $empresa->id;

        // Obtener datos del proveedor
        $supplier = Supplier::find($validated['supplier_id']);

        // Valores por defecto - días de crédito siempre del proveedor
        $validated['currency_code'] = $validated['currency_code'] ?? 'MXN';
        $validated['payment_terms'] = $supplier->has_credit ? ($supplier->payment_terms ?? 0) : 0;

        DB::beginTransaction();
        try {
            // Generar número de orden
            $validated['order_number'] = PurchaseOrder::generateOrderNumber();
            $validated['status'] = PurchaseOrder::STATUS_DRAFT;
            $validated['created_by'] = auth('sanctum')->id();

            // Crear orden
            $order = PurchaseOrder::create($validated);

            // Crear detalles
            foreach ($validated['details'] as $index => $detailData) {
                $detailData['line_number'] = $index + 1;
                $order->details()->create($detailData);
            }

            // Recalcular totales (se hace automáticamente en el modelo pero por seguridad)
            $order->recalculateTotals();
            $order->load(['supplier', 'details.product', 'details.unit', 'createdByUser']);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Orden de compra creada exitosamente',
                'data' => $order,
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Error al crear la orden de compra: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Mostrar orden de compra
     */
    public function show(Request $request, PurchaseOrder $order): JsonResponse
    {
        $this->acceso($request, $order);

        $order->load([
            'supplier',
            'details.product',
            'details.unit',
            'receipts',
            'createdByUser',
            'approvedByUser',
            'almacenDestino:id,code,name',
            'requisicion:id,numero_requisicion,solicitante_user_id,status,prioridad',
            'cotizacion:id,folio_proveedor,total,archivo_path',
            'rejectedByUser:id,name',
        ]);

        return response()->json([
            'success' => true,
            'data' => $order,
        ]);
    }

    /**
     * Actualizar orden de compra
     */
    public function update(Request $request, PurchaseOrder $order): JsonResponse
    {
        $empresa = $this->acceso($request, $order);
        $this->exigirCompras($request, $empresa);

        if (! $order->is_editable) {
            return response()->json([
                'success' => false,
                'message' => 'La orden de compra no puede ser modificada en su estado actual',
            ], 422);
        }

        $validated = $request->validate([
            'supplier_id' => 'sometimes|required|exists:suppliers,id',
            'order_date' => 'sometimes|required|date',
            'expected_date' => 'nullable|date|after_or_equal:order_date',
            'expiry_date' => 'nullable|date|after_or_equal:order_date',
            'currency_code' => 'nullable|string|max:3',
            'exchange_rate' => 'nullable|numeric|min:0',
            'payment_conditions' => 'nullable|string',
            'discount_amount' => 'nullable|numeric|min:0',
            'shipping_address' => 'nullable|string',
            'shipping_method' => 'nullable|string|max:100',
            'delivery_instructions' => 'nullable|string',
            'notes' => 'nullable|string',
            'internal_notes' => 'nullable|string',
            // Campos de autorización
            'requested_by' => 'nullable|string|max:255',
            'department_head' => 'nullable|string|max:255',
            'authorized_by_name' => 'nullable|string|max:255',
            // Almacén destino
            'almacen_destino_id' => 'nullable|integer|exists:entities,id',
        ]);

        if (array_key_exists('almacen_destino_id', $validated) && $validated['almacen_destino_id'] !== null) {
            abort_unless($this->almacenes->puedeVer($request->user(), $empresa, (int) $validated['almacen_destino_id']), 403, 'No tienes acceso a ese almacén');
        }

        // Si cambió el proveedor, actualizar payment_terms
        if (isset($validated['supplier_id']) && $validated['supplier_id'] != $order->supplier_id) {
            $supplier = Supplier::find($validated['supplier_id']);
            $validated['payment_terms'] = $supplier->has_credit ? ($supplier->payment_terms ?? 0) : 0;
        }

        if ($order->status === PurchaseOrder::STATUS_REJECTED) {
            $validated['status'] = PurchaseOrder::STATUS_DRAFT;
        }

        $order->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Orden de compra actualizada exitosamente',
            'data' => $order->fresh(['supplier', 'details.product', 'details.unit']),
        ]);
    }

    /**
     * PDF de la orden de compra (el mismo que se adjunta al correo del proveedor).
     */
    public function pdf(Request $request, PurchaseOrder $order, \App\Services\Compras\OrdenCompraPdf $pdf)
    {
        // Es lectura: basta con poder ver la orden (aprobadores, solicitante…); enviar sí es de Compras.
        $this->acceso($request, $order);

        return response($pdf->contenido($order), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $pdf->nombreArchivo($order) . '"',
        ]);
    }

    /**
     * Eliminar orden de compra
     */
    public function destroy(Request $request, PurchaseOrder $order): JsonResponse
    {
        $empresa = $this->acceso($request, $order);
        $this->exigirCompras($request, $empresa);

        if ($order->status !== PurchaseOrder::STATUS_DRAFT) {
            return response()->json([
                'success' => false,
                'message' => 'Solo se pueden eliminar órdenes en estado borrador',
            ], 422);
        }

        DB::transaction(function () use ($order) {
            // Si venía de una requisición, sus productos vuelven a quedar pendientes.
            $this->requisicion->liberar($order);
            $order->details()->delete();
            $order->delete();
        });

        return response()->json([
            'success' => true,
            'message' => 'Orden de compra eliminada exitosamente',
        ]);
    }

    // ==================== GESTIÓN DE DETALLES ====================

    /**
     * Agregar detalle a la orden
     */
    public function addDetail(Request $request, PurchaseOrder $order): JsonResponse
    {
        $empresa = $this->acceso($request, $order);
        $this->exigirCompras($request, $empresa);

        if (! $order->is_editable) {
            return response()->json([
                'success' => false,
                'message' => 'La orden de compra no puede ser modificada',
            ], 422);
        }

        $validated = $request->validate([
            'product_id' => 'required|exists:products,id',
            'quantity_ordered' => 'required|numeric|min:0.01',
            'unit_id' => 'nullable|exists:units_of_measure,id',
            'unit_price' => 'required|numeric|min:0',
            'discount_percent' => 'nullable|numeric|min:0|max:100',
            'tax_rate' => 'nullable|numeric|min:0|max:100',
            'expected_date' => 'nullable|date',
            'notes' => 'nullable|string',
        ]);

        // Asignar line_number
        $maxLineNumber = $order->details()->max('line_number') ?? 0;
        $validated['line_number'] = $maxLineNumber + 1;

        $detail = $order->details()->create($validated);

        return response()->json([
            'success' => true,
            'message' => 'Producto agregado exitosamente',
            'data' => $detail->load('product', 'unit'),
        ], 201);
    }

    /**
     * Actualizar detalle
     */
    public function updateDetail(Request $request, PurchaseOrder $order, PurchaseOrderDetail $detail): JsonResponse
    {
        $empresa = $this->acceso($request, $order);
        $this->exigirCompras($request, $empresa);

        if (! $order->is_editable) {
            return response()->json([
                'success' => false,
                'message' => 'La orden de compra no puede ser modificada',
            ], 422);
        }

        if ($detail->purchase_order_id !== $order->id) {
            return response()->json([
                'success' => false,
                'message' => 'El detalle no pertenece a esta orden',
            ], 404);
        }

        $validated = $request->validate([
            'product_id' => 'sometimes|required|exists:products,id',
            'quantity_ordered' => 'sometimes|required|numeric|min:0.01',
            'unit_id' => 'nullable|exists:units_of_measure,id',
            'unit_price' => 'sometimes|required|numeric|min:0',
            'discount_percent' => 'nullable|numeric|min:0|max:100',
            'tax_rate' => 'nullable|numeric|min:0|max:100',
            'expected_date' => 'nullable|date',
            'notes' => 'nullable|string',
        ]);

        $detail->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Detalle actualizado exitosamente',
            'data' => $detail->fresh(['product', 'unit']),
        ]);
    }

    /**
     * Eliminar detalle
     */
    public function deleteDetail(Request $request, PurchaseOrder $order, PurchaseOrderDetail $detail): JsonResponse
    {
        $empresa = $this->acceso($request, $order);
        $this->exigirCompras($request, $empresa);

        if (! $order->is_editable) {
            return response()->json([
                'success' => false,
                'message' => 'La orden de compra no puede ser modificada',
            ], 422);
        }

        if ($detail->purchase_order_id !== $order->id) {
            return response()->json([
                'success' => false,
                'message' => 'El detalle no pertenece a esta orden',
            ], 404);
        }

        $detail->delete();

        return response()->json([
            'success' => true,
            'message' => 'Detalle eliminado exitosamente',
        ]);
    }

    // ==================== ACCIONES DE WORKFLOW ====================

    /**
     * Enviar a aprobación
     */
    public function submit(Request $request, PurchaseOrder $order): JsonResponse
    {
        $empresa = $this->acceso($request, $order);
        $this->exigirCompras($request, $empresa);

        if ($order->status !== PurchaseOrder::STATUS_DRAFT) {
            return response()->json([
                'success' => false,
                'message' => 'Solo se pueden enviar órdenes en estado borrador',
            ], 422);
        }
        if ($order->details()->count() === 0) {
            return response()->json([
                'success' => false,
                'message' => 'La orden debe tener al menos un producto',
            ], 422);
        }
        $empresaId = $order->enterprise_id ?? $empresa->id;
        if (! $this->aprobador->hayAprobadores($empresaId)) {
            return response()->json([
                'success' => false,
                'message' => 'Configura el flujo de aprobación de órdenes de compra',
            ], 422);
        }

        $order->update(['status' => PurchaseOrder::STATUS_PENDING, 'enterprise_id' => $empresaId]);
        $this->avisos->ordenPorAutorizar($order);

        return response()->json(['success' => true, 'message' => 'Orden enviada a autorización', 'data' => $order]);
    }

    /**
     * Aprobar orden
     */
    public function approve(Request $request, PurchaseOrder $order): JsonResponse
    {
        $this->acceso($request, $order);
        abort_unless($this->aprobador->puedeAprobar($request->user(), $order), 403, 'No eres aprobador de esta orden de compra');

        if (! $order->approve($request->user()->id)) {
            return response()->json([
                'success' => false,
                'message' => 'La orden no puede ser aprobada en su estado actual',
            ], 422);
        }
        $this->avisos->ordenResuelta($order, true);

        return response()->json([
            'success' => true,
            'message' => 'Orden aprobada exitosamente',
            'data' => $order,
        ]);
    }

    /**
     * Rechazar orden
     */
    public function reject(Request $request, PurchaseOrder $order): JsonResponse
    {
        $this->acceso($request, $order);
        abort_unless($this->aprobador->puedeAprobar($request->user(), $order), 403, 'No eres aprobador de esta orden de compra');

        $validated = $request->validate([
            'reason' => 'required|string|max:500',
        ]);

        if (! $order->reject($request->user()->id, $validated['reason'])) {
            return response()->json([
                'success' => false,
                'message' => 'Solo se pueden rechazar órdenes pendientes de aprobación',
            ], 422);
        }
        $this->avisos->ordenResuelta($order, false);

        return response()->json([
            'success' => true,
            'message' => 'Orden rechazada',
            'data' => $order,
        ]);
    }

    /**
     * Marcar como enviada al proveedor
     */
    /**
     * Vista previa del correo con la OC (no envía nada ni cambia el estado).
     */
    public function vistaPreviaEnvio(Request $request, PurchaseOrder $order): JsonResponse
    {
        $empresa = $this->acceso($request, $order);
        $this->exigirCompras($request, $empresa);
        if ($order->status !== PurchaseOrder::STATUS_APPROVED) {
            return response()->json(['success' => false, 'message' => 'Solo se puede enviar una orden aprobada.'], 422);
        }

        $datos = $request->validate(['to' => 'nullable|email|max:190', 'asunto' => 'nullable|string|max:190', 'mensaje' => 'nullable|string|max:3000']);
        $correo = $this->armarCorreo($order, $request, $datos);

        return response()->json(['success' => true, 'data' => [
            'to' => $datos['to'] ?? $this->correoDelProveedor($order),
            'asunto' => $correo->asunto,
            'mensaje' => $correo->mensaje,
            'adjunto' => $correo->nombreArchivo,
            'html' => $correo->render(),
        ]]);
    }

    /**
     * Enviar al proveedor. Con `to` manda el correo con el PDF y pasa approved → sent;
     * sin cuerpo (o con `sin_correo`) solo la marca como enviada, como siempre (WhatsApp, etc.).
     * Si el correo falla, la OC no cambia de estado.
     */
    public function send(Request $request, PurchaseOrder $order, OrdenCompraPdf $pdf): JsonResponse
    {
        $empresa = $this->acceso($request, $order);
        $this->exigirCompras($request, $empresa);

        $datos = $request->validate([
            'to' => 'nullable|email|max:190',
            'asunto' => 'nullable|string|max:190',
            'mensaje' => 'nullable|string|max:3000',
            'sin_correo' => 'nullable|boolean',
        ], ['to.email' => 'El correo no es válido.']);
        $conCorreo = ! empty($datos['to']) && ! ($datos['sin_correo'] ?? false);
        $userId = auth('sanctum')->id();

        try {
            $enviada = DB::transaction(function () use ($order, $conCorreo, $datos, $request, $pdf, $userId) {
                $actual = PurchaseOrder::whereKey($order->id)->lockForUpdate()->first();
                if (! $actual || $actual->status !== PurchaseOrder::STATUS_APPROVED) {
                    return false;
                }

                if ($conCorreo) {
                    $correo = $this->armarCorreo($actual, $request, $datos, $pdf->contenido($actual));
                    Mail::to($datos['to'])->send($correo);
                }
                $actual->markAsSent($userId);
                $actual->update(['sent_email_to' => $conCorreo ? $datos['to'] : null]);

                return true;
            });
        } catch (Throwable $e) {
            Log::error('No se pudo enviar la orden de compra por correo.', ['orden' => $order->id, 'error' => $e::class . ': ' . $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'No se pudo enviar el correo. La orden sigue como aprobada; revisa la dirección o el servidor de correo.',
            ], 422);
        }

        if (! $enviada) {
            return response()->json(['success' => false, 'message' => 'La orden no puede ser enviada en su estado actual'], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $conCorreo ? "Orden enviada a {$datos['to']}" : 'Orden marcada como enviada al proveedor',
            'data' => $order->fresh(),
        ]);
    }

    private function armarCorreo(PurchaseOrder $order, Request $request, array $datos, ?string $pdf = null): OrdenCompraMail
    {
        $order->loadMissing(['empresa', 'supplier']);
        $empresa = $order->empresa?->razon_social ?: ($order->empresa?->name ?? '');
        $proveedor = $order->supplier?->trade_name ?: ($order->supplier?->business_name ?? '');
        $nombre = app(OrdenCompraPdf::class)->nombreArchivo($order);

        return new OrdenCompraMail(
            asunto: ($datos['asunto'] ?? null) ?: "Orden de compra {$order->order_number} · {$empresa}",
            mensaje: ($datos['mensaje'] ?? null) ?: "Hola {$proveedor},\n\nTe enviamos la orden de compra {$order->order_number}. Por favor confirma de recibido y la fecha de entrega.",
            empresa: $empresa,
            folio: $order->order_number,
            remitente: $request->user()->name,
            pdf: $pdf,
            nombreArchivo: $nombre,
        );
    }

    private function correoDelProveedor(PurchaseOrder $order): ?string
    {
        $supplier = $order->supplier;

        return $supplier?->email ?: $supplier?->contacts()->whereNotNull('email')->where('email', '!=', '')->value('email');
    }

    /**
     * Confirmar orden (proveedor confirmó)
     */
    public function confirm(Request $request, PurchaseOrder $order): JsonResponse
    {
        $empresa = $this->acceso($request, $order);
        $this->exigirCompras($request, $empresa);

        if ($order->status !== PurchaseOrder::STATUS_SENT) {
            return response()->json([
                'success' => false,
                'message' => 'Solo se pueden confirmar órdenes enviadas',
            ], 422);
        }

        $order->status = PurchaseOrder::STATUS_CONFIRMED;
        $order->save();

        return response()->json([
            'success' => true,
            'message' => 'Orden confirmada',
            'data' => $order,
        ]);
    }

    /**
     * Cancelar orden
     */
    public function cancel(Request $request, PurchaseOrder $order): JsonResponse
    {
        $empresa = $this->acceso($request, $order);
        $this->exigirCompras($request, $empresa);

        $validated = $request->validate([
            'reason' => 'required|string|max:500',
        ]);

        $resultado = DB::transaction(function () use ($order, $validated, $request) {
            $oc = PurchaseOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();

            // Una entrada en captura o por confirmar quedaría colgada de una OC cancelada.
            $abiertas = $oc->receipts()
                ->whereIn('status', [PurchaseReceipt::STATUS_DRAFT, PurchaseReceipt::STATUS_PENDING])
                ->pluck('receipt_number');
            if ($abiertas->isNotEmpty()) {
                return 'La orden tiene entradas en captura o por confirmar (' . $abiertas->implode(', ')
                    . '); cancélalas o regrésalas al almacén primero.';
            }

            if (! $oc->cancel($request->user()->id, $validated['reason'])) {
                return 'La orden no puede ser cancelada en su estado actual';
            }

            // La requisición vuelve a «cotizada» (o queda completada con lo recibido) y su costeo se ajusta.
            $this->requisicion->sincronizar($oc, $request->user());

            return $oc;
        });

        if (is_string($resultado)) {
            return response()->json(['success' => false, 'message' => $resultado], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Orden cancelada exitosamente',
            'data' => $resultado,
        ]);
    }

    // ==================== UTILIDADES ====================

    /**
     * Duplicar orden
     */
    public function duplicate(Request $request, PurchaseOrder $order): JsonResponse
    {
        $empresa = $this->acceso($request, $order);
        $this->exigirCompras($request, $empresa);

        DB::beginTransaction();
        try {
            $newOrder = $order->replicate([
                'order_number', 'status', 'approved_by', 'approved_at',
                'cancelled_by', 'cancelled_at', 'cancellation_reason',
                'sent_by', 'sent_at', 'rejected_by', 'rejected_at', 'rejection_reason',
                'requisicion_campo_id', 'cotizacion_id', 'metadata',
            ]);
            $newOrder->order_number = PurchaseOrder::generateOrderNumber();
            $newOrder->status = PurchaseOrder::STATUS_DRAFT;
            $newOrder->order_date = now();
            $newOrder->created_by = auth('sanctum')->id();
            $newOrder->save();

            foreach ($order->details as $detail) {
                // quantity_pending es columna generada (storedAs) en BD: replicate()
                // copia el valor crudo cargado y el INSERT falla porque no se puede
                // escribir explícitamente en una columna generada.
                $newDetail = $detail->replicate(['quantity_received', 'quantity_pending']);
                $newDetail->purchase_order_id = $newOrder->id;
                $newDetail->quantity_received = 0;
                $newDetail->save();
            }

            $newOrder->recalculateTotals();
            $newOrder->load(['supplier', 'details.product']);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Orden duplicada exitosamente',
                'data' => $newOrder,
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Error al duplicar la orden: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Obtener productos pendientes de recepción
     */
    public function pendingItems(Request $request, PurchaseOrder $order): JsonResponse
    {
        $this->acceso($request, $order);

        $pendingItems = $order->details()
            ->with(['product', 'unit'])
            ->whereColumn('quantity_ordered', '>', 'quantity_received')
            ->get()
            ->map(function ($detail) {
                return [
                    'id' => $detail->id,
                    'product_id' => $detail->product_id,
                    'product' => $detail->product,
                    'unit' => $detail->unit,
                    'quantity_ordered' => $detail->quantity_ordered,
                    'quantity_received' => $detail->quantity_received,
                    'quantity_pending' => $detail->quantity_pending,
                    'unit_price' => $detail->unit_price,
                ];
            });

        return response()->json([
            'success' => true,
            'data' => $pendingItems,
        ]);
    }
}
