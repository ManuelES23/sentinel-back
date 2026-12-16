<?php

namespace App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque;

use App\Http\Controllers\Controller;
use App\Models\SalidaRezagaEmpaque;
use App\Models\RezagaEmpaque;
use App\Models\Submodule;
use App\Models\Temporada;
use App\Models\TipoCarga;
use App\Models\UserSubmodulePermission;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SalidaRezagaEmpaqueController extends Controller
{
    /** Nombres en pantalla de las clases de rezaga (`fresco` se rotula «Producto»). */
    private const NOMBRES_CLASE = ['hoja' => 'Hoja', 'fresco' => 'Producto', 'cuarto_frio' => 'Cuarto frío'];

    private ?int $submoduleId = null;

    private array $eagerLoad = [
        'entity:id,name,code',
        'detalles.rezaga:id,folio_rezaga,tipo_rezaga,subtipo_rezaga,tipo_carga_id,cantidad_kg,cantidad_bins,proceso_id',
        // La clase de una rezaga vieja puede salir solo de su bin: la pantalla debe verla.
        'detalles.rezaga.tipoCarga:id,clase_rezaga',
        'detalles.rezaga.proceso:id,folio_proceso,etapa_id,recepcion_id',
        'detalles.rezaga.proceso.productor:id,nombre,apellido',
        'detalles.rezaga.proceso.lote:id,nombre,numero_lote',
        'detalles.rezaga.proceso.etapa:id,nombre,variedad_id',
        'detalles.rezaga.proceso.etapa.variedad:id,nombre',
        'detalles.rezaga.proceso.recepcion:id,salida_campo_id,folio_recepcion,cantidad_recibida,lote_producto_terminado,variedad_id',
        'detalles.rezaga.proceso.recepcion.variedad:id,nombre',
        'detalles.rezaga.proceso.recepcion.salidaCampo:id,variedad_id,folio_salida,cantidad,productor_id,lote_id,zona_cultivo_id',
        'detalles.rezaga.proceso.recepcion.salidaCampo.variedad:id,nombre',
        'detalles.rezaga.proceso.recepcion.salidaCampo.productor:id,nombre,apellido',
        'detalles.rezaga.proceso.recepcion.salidaCampo.lote:id,nombre,numero_lote',
        'detalles.rezaga.proceso.recepcion.salidaCampo.zonaCultivo:id,nombre',
        'creador:id,name',
        'revisadoPor:id,name',
    ];

    public function index(Request $request): JsonResponse
    {
        if ($error = $this->ensurePermission($request, 'view', 'ver salidas de rezaga')) {
            return $error;
        }

        $query = SalidaRezagaEmpaque::with($this->eagerLoad);

        if ($request->filled('temporada_id')) {
            $query->byTemporada($request->temporada_id);
        }
        if ($request->filled('entity_id')) {
            $query->where('entity_id', $request->entity_id);
        }
        if ($request->filled('status')) {
            $query->byStatus($request->status);
        }

        $fechaInicio = $request->input('fecha_inicio', $request->input('from_date'));
        $fechaFin = $request->input('fecha_fin', $request->input('to_date'));

        if (!empty($fechaInicio)) {
            $query->whereDate('fecha_venta', '>=', $fechaInicio);
        }

        if (!empty($fechaFin)) {
            $query->whereDate('fecha_venta', '<=', $fechaFin);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('folio_venta', 'like', "%{$search}%")
                  ->orWhere('comprador', 'like', "%{$search}%")
                  ->orWhere('autorizado_por', 'like', "%{$search}%")
                  ->orWhere('solicitado_por', 'like', "%{$search}%")
                  ->orWhere('chofer', 'like', "%{$search}%")
                  ->orWhere('placa', 'like', "%{$search}%");
            });
        }

        if ($request->filled('tipo_salida')) {
            $query->where('tipo_salida', $request->tipo_salida);
        }

        $salidas = $query->orderByDesc('fecha_venta')->orderByDesc('id')->get();
        $this->maskSensitiveReviewFields($salidas, $request);

        return response()->json(['success' => true, 'data' => $salidas]);
    }

    public function store(Request $request): JsonResponse
    {
        if ($error = $this->ensurePermission($request, 'create', 'crear salidas de rezaga')) {
            return $error;
        }

        // Una sola consulta por petición: la temporada decide el camino.
        if (Temporada::esDeBins($request->filled('temporada_id') ? (int) $request->input('temporada_id') : null)) {
            return $this->storeEnBins($request);
        }

        $validated = $request->validate([
            'temporada_id' => 'required|exists:temporadas,id',
            'entity_id' => 'required|exists:entities,id',
            'tipo_salida' => 'required|in:venta,regalia,desecho',
            'fecha_venta' => 'required|date',
            'total_peso_kg' => 'required|numeric|min:0.01',
            'comprador' => 'required_if:tipo_salida,venta|nullable|string|max:200',
            'precio_kg' => 'required_if:tipo_salida,venta|nullable|numeric|min:0',
            'autorizado_por' => 'required|string|max:150',
            'solicitado_por' => 'required|string|max:150',
            'chofer' => 'required|string|max:150',
            'placa' => 'required|string|max:50',
            'status' => 'nullable|in:pendiente,pagada,cancelada',
            'observaciones' => 'nullable|string',
            'detalles' => 'nullable|array|min:1',
            'detalles.*.rezaga_id' => 'required_with:detalles|exists:rezaga_empaque,id',
            'detalles.*.peso_kg' => 'required_with:detalles|numeric|min:0.01',
        ]);

        $validated['status'] = $validated['status'] ?? 'pendiente';
        $validated['created_by'] = $request->user()->id;

        $precioKg = (float) ($validated['precio_kg'] ?? 0);
        if (($validated['tipo_salida'] ?? null) !== 'venta') {
            $precioKg = 0;
            $validated['comprador'] = $validated['comprador'] ?? '';
        }

        $detallesSolicitados = $validated['detalles'] ?? [];
        unset($validated['detalles']);

        $cantidadSolicitada = (float) $validated['total_peso_kg'];
        if (!empty($detallesSolicitados)) {
            $cantidadSolicitada = (float) collect($detallesSolicitados)->sum(fn($d) => (float) $d['peso_kg']);
            $cantidadInformada = (float) ($validated['total_peso_kg'] ?? 0);
            if ($cantidadInformada > 0 && abs($cantidadInformada - $cantidadSolicitada) > 0.01) {
                throw ValidationException::withMessages([
                    'total_peso_kg' => 'La cantidad total no coincide con el detalle seleccionado de rezaga.',
                ]);
            }
        }

        $validated['total_peso_kg'] = $cantidadSolicitada;
        $validated['precio_kg'] = $precioKg;
        $validated['monto_total'] = $cantidadSolicitada * $precioKg;

        $salida = null;
        $maxAttempts = 5;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $salida = DB::transaction(function () use ($validated, $cantidadSolicitada, $precioKg, $detallesSolicitados) {
                    $rezagaPendiente = RezagaEmpaque::query()
                        ->where('temporada_id', $validated['temporada_id'])
                        ->where('entity_id', $validated['entity_id'])
                        ->where('status', 'pendiente')
                        ->where('cantidad_kg', '>', 0)
                        ->orderBy('fecha')
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();

                    $acumuladoDisponible = (float) $rezagaPendiente->sum('cantidad_kg');
                    if ($acumuladoDisponible < $cantidadSolicitada) {
                        throw ValidationException::withMessages([
                            'total_peso_kg' => 'La cantidad solicitada excede la rezaga acumulada disponible.',
                        ]);
                    }

                    $payload = $validated;
                    $payload['folio_venta'] = $this->generarFolio($validated);

                    $salida = SalidaRezagaEmpaque::create($payload);

                    if (!empty($detallesSolicitados)) {
                        $rezagaPendienteMap = $rezagaPendiente->keyBy('id');

                        $ids = collect($detallesSolicitados)->pluck('rezaga_id');
                        if ($ids->count() !== $ids->unique()->count()) {
                            throw ValidationException::withMessages([
                                'detalles' => 'No se puede repetir el mismo folio de rezaga en el detalle.',
                            ]);
                        }

                        foreach ($detallesSolicitados as $det) {
                            $rezaga = $rezagaPendienteMap->get((int) $det['rezaga_id']);
                            if (!$rezaga) {
                                throw ValidationException::withMessages([
                                    'detalles' => 'Uno o más folios de rezaga no están disponibles para esta salida.',
                                ]);
                            }

                            $consumo = (float) $det['peso_kg'];
                            $disponible = (float) $rezaga->cantidad_kg;
                            if ($consumo > $disponible + 0.0001) {
                                throw ValidationException::withMessages([
                                    'detalles' => "La cantidad para el folio {$rezaga->folio_rezaga} excede lo disponible.",
                                ]);
                            }

                            $salida->detalles()->create([
                                'venta_rezaga_id' => $salida->id,
                                'rezaga_id' => $rezaga->id,
                                'peso_kg' => $consumo,
                                'precio_kg' => $precioKg,
                                'monto' => $consumo * $precioKg,
                            ]);

                            $restante = $disponible - $consumo;
                            if ($restante <= 0.0001) {
                                $nuevoStatus = $validated['tipo_salida'] === 'desecho' ? 'destruida' : 'vendida';
                                RezagaEmpaque::where('id', $rezaga->id)->update([
                                    'status' => $nuevoStatus,
                                    'cantidad_kg' => 0,
                                ]);
                            } else {
                                RezagaEmpaque::where('id', $rezaga->id)->update([
                                    'cantidad_kg' => $restante,
                                ]);
                            }
                        }
                    } else {
                        $pendiente = $cantidadSolicitada;
                        foreach ($rezagaPendiente as $rezaga) {
                            if ($pendiente <= 0) {
                                break;
                            }

                            $disponible = (float) $rezaga->cantidad_kg;
                            if ($disponible <= 0) {
                                continue;
                            }

                            $consumo = min($pendiente, $disponible);
                            $pendiente -= $consumo;

                            $salida->detalles()->create([
                                'venta_rezaga_id' => $salida->id,
                                'rezaga_id' => $rezaga->id,
                                'peso_kg' => $consumo,
                                'precio_kg' => $precioKg,
                                'monto' => $consumo * $precioKg,
                            ]);

                            $restante = $disponible - $consumo;
                            if ($restante <= 0.0001) {
                                $nuevoStatus = $validated['tipo_salida'] === 'desecho' ? 'destruida' : 'vendida';
                                RezagaEmpaque::where('id', $rezaga->id)->update([
                                    'status' => $nuevoStatus,
                                    'cantidad_kg' => 0,
                                ]);
                            } else {
                                RezagaEmpaque::where('id', $rezaga->id)->update([
                                    'cantidad_kg' => $restante,
                                ]);
                            }
                        }
                    }

                    return $salida;
                });

                break;
            } catch (QueryException $e) {
                if ($this->isFolioDuplicateError($e) && $attempt < $maxAttempts) {
                    continue;
                }
                throw $e;
            }
        }

        $salida->load($this->eagerLoad);
        $this->maskSensitiveReviewFields($salida, $request);

        return response()->json([
            'success' => true,
            'message' => 'Salida de rezaga registrada exitosamente',
            'data' => $salida,
        ], 201);
    }

    public function show(Request $request, SalidaRezagaEmpaque $salidaRezaga): JsonResponse
    {
        if ($error = $this->ensurePermission($request, 'view', 'ver salidas de rezaga')) {
            return $error;
        }

        $salidaRezaga->load($this->eagerLoad);
        $this->maskSensitiveReviewFields($salidaRezaga, $request);

        return response()->json(['success' => true, 'data' => $salidaRezaga]);
    }

    public function update(Request $request, SalidaRezagaEmpaque $salidaRezaga): JsonResponse
    {
        if ($error = $this->ensurePermission($request, 'edit', 'editar salidas de rezaga')) {
            return $error;
        }

        // Las ventas capturadas en bins se editan por su propio camino.
        if ($salidaRezaga->total_bins !== null) {
            return $this->updateEnBins($request, $salidaRezaga);
        }

        $validated = $request->validate([
            'tipo_salida' => 'sometimes|in:venta,regalia,desecho',
            'comprador' => 'nullable|string|max:200',
            'fecha_venta' => 'sometimes|date',
            'precio_kg' => 'sometimes|numeric|min:0',
            'autorizado_por' => 'sometimes|string|max:150',
            'solicitado_por' => 'sometimes|string|max:150',
            'chofer' => 'sometimes|string|max:150',
            'placa' => 'sometimes|string|max:50',
            'status' => 'nullable|in:pendiente,pagada,cancelada',
            'observaciones' => 'nullable|string',
        ]);

        if (($validated['tipo_salida'] ?? $salidaRezaga->tipo_salida) !== 'venta') {
            $validated['comprador'] = $validated['comprador'] ?? '';
            $validated['precio_kg'] = 0;
            $validated['monto_total'] = 0;
        }

        $salidaRezaga->update($validated);
        $salidaRezaga->load($this->eagerLoad);
        $this->maskSensitiveReviewFields($salidaRezaga, $request);

        return response()->json([
            'success' => true,
            'message' => 'Salida de rezaga actualizada',
            'data' => $salidaRezaga,
        ]);
    }

    public function revisar(Request $request, SalidaRezagaEmpaque $salidaRezaga): JsonResponse
    {
        if ($error = $this->ensurePermission($request, 'validar_salida_rezaga', 'validar salidas de rezaga')) {
            return $error;
        }

        $validated = $request->validate([
            'revision_kilos_ok' => 'required|boolean',
            'revision_importe_ok' => 'required|boolean',
            'revision_observaciones' => 'nullable|string',
            'ticket_transferencia' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
        ]);

        $revisionKilosOk = $request->boolean('revision_kilos_ok');
        $revisionImporteOk = $request->boolean('revision_importe_ok');
        $revisionObservaciones = trim((string) ($validated['revision_observaciones'] ?? ''));

        if (!$request->hasFile('ticket_transferencia') && empty($salidaRezaga->ticket_transferencia_path)) {
            throw ValidationException::withMessages([
                'ticket_transferencia' => 'Debes adjuntar una foto del ticket de transferencia para completar la revisión.',
            ]);
        }

        if ((!$revisionKilosOk || !$revisionImporteOk) && $revisionObservaciones === '') {
            throw ValidationException::withMessages([
                'revision_observaciones' => 'Agrega observaciones cuando existan diferencias de kilos o importe.',
            ]);
        }

        DB::transaction(function () use ($request, $salidaRezaga, $revisionKilosOk, $revisionImporteOk, $revisionObservaciones) {
            $ticketPath = $salidaRezaga->ticket_transferencia_path;

            if ($request->hasFile('ticket_transferencia')) {
                if ($ticketPath) {
                    Storage::disk('public')->delete($ticketPath);
                }

                $ticketPath = $request->file('ticket_transferencia')
                    ->store('salida-rezaga/tickets-transferencia', 'public');
            }

            $salidaRezaga->update([
                'ticket_transferencia_path' => $ticketPath,
                'revision_kilos_ok' => $revisionKilosOk,
                'revision_importe_ok' => $revisionImporteOk,
                'revision_observaciones' => $revisionObservaciones !== '' ? $revisionObservaciones : null,
                'revision_revisado_por' => $request->user()?->id,
                'revision_revisado_en' => now(),
            ]);
        });

        $salidaRezaga->refresh()->load($this->eagerLoad);
        $this->maskSensitiveReviewFields($salidaRezaga, $request);

        return response()->json([
            'success' => true,
            'message' => 'Salida de rezaga revisada exitosamente',
            'data' => $salidaRezaga,
        ]);
    }

    public function destroy(Request $request, SalidaRezagaEmpaque $salidaRezaga): JsonResponse
    {
        if ($error = $this->ensurePermission($request, 'delete', 'eliminar salidas de rezaga')) {
            return $error;
        }

        DB::transaction(function () use ($salidaRezaga) {
            foreach ($salidaRezaga->detalles as $det) {
                $rezaga = RezagaEmpaque::query()->lockForUpdate()->find($det->rezaga_id);
                if (!$rezaga) {
                    continue;
                }

                $restauracion = [
                    'status' => 'pendiente',
                    'cantidad_kg' => ((float) $rezaga->cantidad_kg) + ((float) $det->peso_kg),
                ];

                // Solo los renglones vendidos en bins devuelven bins; los de kg siguen igual.
                if ($det->bins !== null) {
                    $restauracion['cantidad_bins'] = ((int) $rezaga->cantidad_bins) + (int) $det->bins;
                }

                $rezaga->update($restauracion);
            }
            $salidaRezaga->detalles()->delete();
            $salidaRezaga->delete();
        });

        return response()->json(['success' => true, 'message' => 'Salida de rezaga eliminada']);
    }

    /**
     * Venta de rezaga de una temporada que opera en bins. El kg de cada renglón
     * sale de la propia rezaga (cantidad_kg / cantidad_bins), nunca del catálogo,
     * y todo se valida antes de escribir.
     */
    private function storeEnBins(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'temporada_id' => 'required|exists:temporadas,id',
            'entity_id' => 'required|exists:entities,id',
            'tipo_salida' => 'required|in:venta,regalia,desecho',
            'fecha_venta' => 'required|date',
            'comprador' => 'required_if:tipo_salida,venta|nullable|string|max:200',
            // Un solo precio para todo (front anterior) o uno por clase en `precios_bin`.
            'precio_bin' => [
                Rule::requiredIf(fn () => $request->input('tipo_salida') === 'venta' && !$request->filled('precios_bin')),
                'nullable', 'numeric', 'min:0', 'max:9999999.99',
            ],
            ...$this->reglasPreciosPorClase(),
            'autorizado_por' => 'required|string|max:150',
            'solicitado_por' => 'required|string|max:150',
            'chofer' => 'required|string|max:150',
            'placa' => 'required|string|max:50',
            'status' => 'nullable|in:pendiente,pagada,cancelada',
            'observaciones' => 'nullable|string',
            'detalles' => 'required|array|min:1',
            'detalles.*.rezaga_id' => 'required|exists:rezaga_empaque,id',
            'detalles.*.bins' => 'required|integer|min:1|max:1000000',
        ]);

        $validated['status'] = $validated['status'] ?? 'pendiente';
        $validated['created_by'] = $request->user()->id;

        $precios = $validated['precios_bin'] ?? [];
        $precioUnico = $validated['precio_bin'] ?? null;
        if ($validated['tipo_salida'] !== 'venta') {
            $precios = [];
            $precioUnico = 0;
            $validated['comprador'] = $validated['comprador'] ?? '';
        }

        $detallesSolicitados = $validated['detalles'];
        unset($validated['detalles'], $validated['precios_bin'], $validated['precio_bin']);

        $ids = collect($detallesSolicitados)->pluck('rezaga_id');
        if ($ids->count() !== $ids->unique()->count()) {
            throw ValidationException::withMessages([
                'detalles' => 'No se puede repetir el mismo folio de rezaga en el detalle.',
            ]);
        }

        $salida = null;
        $maxAttempts = 5;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $salida = DB::transaction(function () use ($validated, $precios, $precioUnico, $detallesSolicitados) {
                    $rezagaPendiente = RezagaEmpaque::query()
                        ->with('tipoCarga:id,clase_rezaga')
                        ->where('temporada_id', $validated['temporada_id'])
                        ->where('entity_id', $validated['entity_id'])
                        ->where('status', 'pendiente')
                        ->where('cantidad_bins', '>', 0)
                        ->orderBy('fecha')
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('id');

                    // Se calcula y valida todo antes de escribir algo.
                    $renglones = [];
                    $sinPrecio = [];
                    foreach ($detallesSolicitados as $det) {
                        $rezaga = $rezagaPendiente->get((int) $det['rezaga_id']);
                        if (!$rezaga) {
                            throw ValidationException::withMessages([
                                'detalles' => 'Uno o más folios de rezaga no están disponibles para esta salida.',
                            ]);
                        }

                        // La clase sale del tipo/subtipo ya guardados (el bin puede no tener clase propia);
                        // una rezaga sin bin ligado sigue sin poder venderse en bins.
                        $clase = $rezaga->tipoCarga === null ? null : $rezaga->claseRezagaEfectiva();
                        if (!in_array($clase, TipoCarga::CLASES_REZAGA, true)) {
                            throw ValidationException::withMessages([
                                'detalles' => "La rezaga {$rezaga->folio_rezaga} no tiene un tipo de rezaga válido para venderse en bins.",
                            ]);
                        }
                        $precio = $this->precioDeClase($precios, $precioUnico, $clase);
                        if ($precio === null) {
                            $sinPrecio["precios_bin.{$clase}"] = 'Captura el precio por bin de ' . self::NOMBRES_CLASE[$clase] . '.';
                        }

                        $bins = (int) $det['bins'];
                        $binsDisponibles = (int) $rezaga->cantidad_bins;
                        if ($bins > $binsDisponibles) {
                            throw ValidationException::withMessages([
                                'detalles' => "Los bins para el folio {$rezaga->folio_rezaga} exceden lo disponible.",
                            ]);
                        }

                        // El kg por bin sale de la propia rezaga, no del catálogo.
                        $kgDisponibles = (float) $rezaga->cantidad_kg;
                        $pesoKg = round($bins * ($kgDisponibles / $binsDisponibles), 2);
                        $restanteBins = $binsDisponibles - $bins;

                        $renglones[] = [
                            'rezaga' => $rezaga,
                            'bins' => $bins,
                            'precio' => $precio,
                            'monto' => round($bins * (float) $precio, 2),
                            'peso_kg' => $pesoKg,
                            'restante_bins' => $restanteBins,
                            // Se resta (no se re-multiplica) para que vendido + restante = original al centavo.
                            'restante_kg' => $restanteBins > 0 ? round($kgDisponibles - $pesoKg, 2) : 0,
                        ];
                    }

                    if ($sinPrecio) {
                        throw ValidationException::withMessages($sinPrecio);
                    }

                    $totalBins = (int) collect($renglones)->sum('bins');
                    $payload = $validated;
                    $payload['folio_venta'] = $this->generarFolio($validated);
                    $payload['total_bins'] = $totalBins;
                    $payload['precio_bin'] = $this->precioComun(array_column($renglones, 'precio'));
                    $payload['total_peso_kg'] = round((float) collect($renglones)->sum('peso_kg'), 2);
                    $payload['precio_kg'] = 0;
                    $payload['monto_total'] = round(array_sum(array_column($renglones, 'monto')), 2);

                    $salida = SalidaRezagaEmpaque::create($payload);

                    foreach ($renglones as $r) {
                        $salida->detalles()->create([
                            'venta_rezaga_id' => $salida->id,
                            'rezaga_id' => $r['rezaga']->id,
                            'bins' => $r['bins'],
                            'precio_bin' => $r['precio'],
                            'peso_kg' => $r['peso_kg'],
                            'precio_kg' => 0,
                            'monto' => $r['monto'],
                        ]);

                        if ($r['restante_bins'] > 0) {
                            RezagaEmpaque::where('id', $r['rezaga']->id)->update([
                                'cantidad_bins' => $r['restante_bins'],
                                'cantidad_kg' => $r['restante_kg'],
                            ]);
                        } else {
                            RezagaEmpaque::where('id', $r['rezaga']->id)->update([
                                'status' => $validated['tipo_salida'] === 'desecho' ? 'destruida' : 'vendida',
                                'cantidad_bins' => 0,
                                'cantidad_kg' => 0,
                            ]);
                        }
                    }

                    return $salida;
                });

                break;
            } catch (QueryException $e) {
                if ($this->isFolioDuplicateError($e) && $attempt < $maxAttempts) {
                    continue;
                }
                throw $e;
            }
        }

        $salida->load($this->eagerLoad);
        $this->maskSensitiveReviewFields($salida, $request);

        return response()->json([
            'success' => true,
            'message' => 'Salida de rezaga registrada exitosamente',
            'data' => $salida,
        ], 201);
    }

    /**
     * Edición de una venta capturada en bins: los precios por bin (uno por clase
     * de rezaga) recalculan los montos de la cabecera y de cada renglón; los bins
     * y kg vendidos no cambian.
     */
    private function updateEnBins(Request $request, SalidaRezagaEmpaque $salidaRezaga): JsonResponse
    {
        $validated = $request->validate([
            'tipo_salida' => 'sometimes|in:venta,regalia,desecho',
            'comprador' => 'nullable|string|max:200',
            'fecha_venta' => 'sometimes|date',
            'precio_bin' => 'sometimes|numeric|min:0|max:9999999.99',
            ...$this->reglasPreciosPorClase(),
            'autorizado_por' => 'sometimes|string|max:150',
            'solicitado_por' => 'sometimes|string|max:150',
            'chofer' => 'sometimes|string|max:150',
            'placa' => 'sometimes|string|max:50',
            'status' => 'nullable|in:pendiente,pagada,cancelada',
            'observaciones' => 'nullable|string',
        ]);

        $precios = $validated['precios_bin'] ?? [];
        $precioUnico = $validated['precio_bin'] ?? null;
        unset($validated['precios_bin'], $validated['precio_bin']);

        // Una venta en bins nunca cobra por kg.
        $validated['precio_kg'] = 0;

        $esVenta = ($validated['tipo_salida'] ?? $salidaRezaga->tipo_salida) === 'venta';
        $eraVenta = $salidaRezaga->tipo_salida === 'venta';
        $recalcular = !$esVenta || !$eraVenta || $precios || $precioUnico !== null;

        DB::transaction(function () use ($salidaRezaga, $validated, $precios, $precioUnico, $esVenta, $eraVenta, $recalcular) {
            if (!$recalcular) {
                $salidaRezaga->update($validated);

                return;
            }

            $detalles = $salidaRezaga->detalles()->with('rezaga.tipoCarga')->get();

            if (!$esVenta) {
                $validated['comprador'] = $validated['comprador'] ?? '';
                $precios = [];
                $precioUnico = 0;
            } elseif (!$precios && $precioUnico !== null && $eraVenta
                && $this->precioComun($detalles->map(fn ($d) => (float) $d->precio_bin)->all()) === null) {
                // Una pantalla anterior manda un solo precio: no debe igualar los de cada tipo.
                throw ValidationException::withMessages([
                    'precio_bin' => 'Esta venta tiene precios distintos por tipo; recarga la página para editarla.',
                ]);
            }

            // Se calculan y validan todos los precios antes de escribir.
            $nuevos = [];
            $sinPrecio = [];
            foreach ($detalles as $det) {
                $clase = $det->rezaga?->claseRezagaEfectiva();
                $precio = $this->precioDeClase($precios, $precioUnico, $clase)
                    ?? ($eraVenta ? (float) $det->precio_bin : null);
                if ($precio === null) {
                    $campo = isset(self::NOMBRES_CLASE[$clase]) ? "precios_bin.{$clase}" : 'precio_bin';
                    $sinPrecio[$campo] = 'Captura el precio por bin'
                        . (isset(self::NOMBRES_CLASE[$clase]) ? ' de ' . self::NOMBRES_CLASE[$clase] : '') . '.';
                }
                $nuevos[] = [$det, $precio];
            }
            if ($sinPrecio) {
                throw ValidationException::withMessages($sinPrecio);
            }

            $montoTotal = 0.0;
            foreach ($nuevos as [$det, $precio]) {
                $monto = round(((int) $det->bins) * $precio, 2);
                $montoTotal += $monto;
                $det->update(['precio_bin' => $precio, 'precio_kg' => 0, 'monto' => $monto]);
            }

            $salidaRezaga->update($validated + [
                'precio_bin' => $this->precioComun(array_column($nuevos, 1)),
                'monto_total' => round($montoTotal, 2),
            ]);
        });

        $salidaRezaga->load($this->eagerLoad);
        $this->maskSensitiveReviewFields($salidaRezaga, $request);

        return response()->json([
            'success' => true,
            'message' => 'Salida de rezaga actualizada',
            'data' => $salidaRezaga,
        ]);
    }

    private function reglasPreciosPorClase(): array
    {
        $reglas = ['precios_bin' => 'nullable|array'];
        foreach (TipoCarga::CLASES_REZAGA as $clase) {
            $reglas["precios_bin.{$clase}"] = 'nullable|numeric|min:0|max:9999999.99';
        }

        return $reglas;
    }

    /** El precio de la clase o, si no llegó, el precio único; null si no hay ninguno. */
    private function precioDeClase(array $precios, mixed $precioUnico, ?string $clase): ?float
    {
        $precio = ($precios[$clase ?? ''] ?? null) ?? $precioUnico;

        return $precio === null ? null : round((float) $precio, 2);
    }

    /** El precio por bin que comparten todos los renglones, o null si difieren. */
    private function precioComun(array $precios): ?float
    {
        $distintos = array_unique(array_map(fn ($p) => number_format((float) $p, 2, '.', ''), $precios));

        return count($distintos) === 1 ? (float) reset($distintos) : null;
    }

    private function generarFolio(array $data): string
    {
        $entityId = str_pad($data['entity_id'], 2, '0', STR_PAD_LEFT);
        $prefix = "SREZ-{$entityId}-";

        $lastFolio = SalidaRezagaEmpaque::withTrashed()
            ->where('entity_id', $data['entity_id'])
            ->where('folio_venta', 'like', "{$prefix}%")
            ->orderByDesc('folio_venta')
            ->value('folio_venta');

        $nextNum = 1;
        if ($lastFolio) {
            $nextNum = (int) str_replace($prefix, '', $lastFolio) + 1;
        }

        return $prefix . str_pad($nextNum, 4, '0', STR_PAD_LEFT);
    }

    private function isFolioDuplicateError(QueryException $e): bool
    {
        $message = $e->getMessage();

        return $e->getCode() === '23000'
            && str_contains($message, 'venta_rezaga_empaque_folio_venta_unique');
    }

    private function ensurePermission(Request $request, string $permissionSlug, string $actionLabel): ?JsonResponse
    {
        $submoduleId = $this->getSubmoduleId();

        if (!$submoduleId) {
            return response()->json([
                'status' => 'error',
                'message' => 'Submódulo salida de rezaga no encontrado',
            ], 500);
        }

        $hasPermission = $this->userHasPermission($request, $permissionSlug);

        if ($hasPermission) {
            return null;
        }

        return response()->json([
            'status' => 'error',
            'message' => "No tienes permiso para {$actionLabel}",
        ], 403);
    }

    private function userHasPermission(Request $request, string $permissionSlug): bool
    {
        $submoduleId = $this->getSubmoduleId();
        $userId = $request->user()?->id;

        if (!$submoduleId || !$userId) {
            return false;
        }

        return UserSubmodulePermission::query()
            ->where('user_id', $userId)
            ->where('submodule_id', $submoduleId)
            ->whereHas('permissionType', fn($q) => $q->where('slug', $permissionSlug))
            ->where('is_granted', true)
            ->exists();
    }

    private function maskSensitiveReviewFields($salidas, Request $request): void
    {
        $canViewTicket = $this->userHasPermission($request, 'ver_ticket_salida_rezaga');
        $canViewObservaciones = $this->userHasPermission($request, 'ver_observaciones_salida_rezaga');

        $applyMask = function (SalidaRezagaEmpaque $salida) use ($canViewTicket, $canViewObservaciones) {
            if (!$canViewTicket) {
                $salida->ticket_transferencia_path = null;
            }

            if (!$canViewObservaciones) {
                $salida->revision_observaciones = null;
            }
        };

        if ($salidas instanceof SalidaRezagaEmpaque) {
            $applyMask($salidas);

            return;
        }

        foreach ($salidas as $salida) {
            if ($salida instanceof SalidaRezagaEmpaque) {
                $applyMask($salida);
            }
        }
    }

    private function getSubmoduleId(): ?int
    {
        if (!is_null($this->submoduleId)) {
            return $this->submoduleId;
        }

        $this->submoduleId = Submodule::query()
            ->where('slug', 'salida-rezaga')
            ->value('id');

        return $this->submoduleId;
    }
}
