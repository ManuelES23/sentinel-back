<?php

namespace App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque;

use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\Concerns\AlternativasDeConsumo;
use App\Http\Controllers\Controller;
use App\Models\DestinoEmbarque;
use App\Models\EmbarqueEmpaque;
use App\Models\Entity;
use App\Models\PreEmbarqueEmpaque;
use App\Models\ProduccionEmpaque;
use App\Models\ProduccionEmpaqueDetalle;
use App\Models\RecipeItem;
use App\Models\Temporada;
use App\Services\Empaque\ConsumoProduccion;
use App\Services\Empaque\EtiquetaGrupoEmpaque;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EmbarqueEmpaqueController extends Controller
{
    use AlternativasDeConsumo;

    private array $eagerLoad = [
        'temporada:id,cultivo_id,nombre',
        'temporada.cultivo:id,nombre',
        'entity:id,name,code',
        'detalles.entity:id,name',
        'detalles.produccion:id,proceso_id,numero_pallet,is_cola,is_mixto,variedad_id,marca,presentacion,calibre,tipo_empaque,recipe_id,total_cajas,peso_bascula_kg,fecha_produccion,lote_producto_terminado,clasificacion,tipo_venta,observaciones,etiquetas_omitidas',
        'detalles.produccion.temporada:id,cultivo_id,nombre',
        'detalles.produccion.temporada.cultivo:id,nombre',
        'detalles.produccion.proceso:id,folio_proceso,productor_id,recepcion_id,lote_id,fecha_proceso,fecha_entrada',
        'detalles.produccion.proceso.temporada:id,cultivo_id,nombre',
        'detalles.produccion.proceso.temporada.cultivo:id,nombre',
        'detalles.produccion.proceso.productor:id,nombre,apellido',
        'detalles.produccion.proceso.lote:id,nombre,codigo,numero_lote',
        'detalles.produccion.proceso.recepcion:id,folio_recepcion,variedad_id,lote_producto_terminado',
        'detalles.produccion.proceso.recepcion.variedad:id,nombre',
        'detalles.produccion.variedad:id,nombre',
        'detalles.produccion.recipe:id,name,output_product_id',
        'detalles.produccion.recipe.outputProduct:id,name,brand_id',
        'detalles.produccion.recipe.outputProduct.brand:id,name,code',
        'detalles.produccion.detalles',
        'detalles.produccion.detalles.recipe:id,name,code,output_product_id',
        'detalles.produccion.detalles.proceso:id,folio_proceso,etapa_id,recepcion_id,productor_id,lote_id,fecha_proceso,fecha_entrada',
        'detalles.produccion.detalles.proceso.recepcion:id,folio_recepcion,variedad_id,lote_producto_terminado',
        'detalles.produccion.detalles.proceso.recepcion.variedad:id,nombre',
        'detalles.produccion.detalles.proceso.productor:id,nombre,apellido',
        'detalles.produccion.detalles.proceso.lote:id,nombre,codigo,numero_lote',
        'detalles.produccion.detalles.proceso.etapa:id,nombre,variedad_id',
        'detalles.produccion.detalles.proceso.etapa.variedad:id,nombre',
        'creador:id,name',
    ];

    public function index(Request $request): JsonResponse
    {
        $query = EmbarqueEmpaque::with($this->eagerLoad);

        if ($request->filled('temporada_id')) {
            $query->byTemporada($request->temporada_id);
        }
        if ($request->filled('entity_id')) {
            // Un embarque consolidado aparece también en el empaque donde se cargó parte de él.
            $entityId = $request->entity_id;
            $query->where(fn ($q) => $q->where('entity_id', $entityId)
                ->orWhereHas('detalles', fn ($d) => $d->where('entity_id', $entityId)));
        }
        if ($request->filled('status')) {
            $query->byStatus($request->status);
        }
        if ($request->filled('tipo_venta')) {
            $query->where('tipo_venta', $request->tipo_venta);
        }
        if ($request->filled('productor_id')) {
            $productorId = $request->productor_id;
            $query->where(function ($q) use ($productorId) {
                $q->whereHas('detalles.produccion.proceso', fn ($sub) => $sub->where('productor_id', $productorId))
                  ->orWhereHas('detalles.produccion.detalles.proceso', fn ($sub) => $sub->where('productor_id', $productorId));
            });
        }
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('folio_embarque', 'like', "%{$search}%")
                  ->orWhere('manifiesto', 'like', "%{$search}%")
                  ->orWhere('cliente', 'like', "%{$search}%")
                  ->orWhere('destino', 'like', "%{$search}%")
                  ->orWhere('numero_contenedor', 'like', "%{$search}%");
            });
        }

        $embarques = $query->orderByDesc('fecha_embarque')->orderByDesc('id')->get();
        $embarques->each(fn (EmbarqueEmpaque $embarque) => $this->hydrateEmbarqueLots($embarque));
        $this->exponerEtiquetaDeGrupo($embarques);

        return response()->json(['success' => true, 'data' => $embarques]);
    }

    /**
     * Pallets disponibles para embarque (en_almacen + en cuarto frío)
     */
    public function palletsDisponibles(Request $request): JsonResponse
    {
        $query = ProduccionEmpaque::with([
            'proceso.productor:id,nombre,apellido',
            'proceso.lote:id,nombre,codigo,numero_lote',
            'proceso.etapa.variedad:id,nombre',
            'proceso.recepcion:id,variedad_id,lote_producto_terminado',
            'proceso.recepcion.variedad:id,nombre',
            'proceso.recepcion.salidaCampo.variedad:id,nombre',
            'variedad:id,nombre',
        ])
        ->whereIn('status', ['empacado', 'en_almacen'])
        ->where('en_cuarto_frio', true);

        if ($request->filled('temporada_id')) {
            $query->where('temporada_id', $request->temporada_id);
        }
        if ($request->filled('entity_id')) {
            $query->where('entity_id', $request->entity_id);
        }

        $pallets = $query->orderBy('numero_pallet')->get();

        return response()->json(['success' => true, 'data' => $pallets]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'temporada_id' => 'required|exists:temporadas,id',
            'entity_id' => 'required|exists:entities,id',
            'manifiesto' => 'nullable|string|max:200',
            'genera_manifiesto' => 'nullable|boolean',
            'tipo_venta' => 'required|in:exportacion,nacional',
            'fecha_embarque' => 'required|date',
            // Un front viejo aún manda `status`: se acepta y se ignora (ver ESTADO_AL_REGISTRAR).
            'status' => 'nullable|in:programado,cargando,en_transito,entregado,cancelado',
            'observaciones' => 'nullable|string',

            // Datos empresa (snapshot)
            'empresa_razon_social' => 'nullable|string|max:200',
            'empresa_rfc' => 'nullable|string|max:50',
            'empresa_direccion' => 'nullable|string|max:300',
            'empresa_ciudad' => 'nullable|string|max:100',
            'empresa_pais' => 'nullable|string|max:100',
            'empresa_agente_aduana_mx' => 'nullable|string|max:200',
            'factura' => 'nullable|string|max:100',

            // Consignatario
            'consignatario_id' => 'nullable|exists:consignatarios,id',
            'consigne_nombre' => 'nullable|string|max:200',
            'consigne_rfc' => 'nullable|string|max:50',
            'consigne_direccion' => 'nullable|string|max:300',
            'consigne_ciudad' => 'nullable|string|max:100',
            'consigne_pais' => 'nullable|string|max:100',
            'consigne_agente_aduana_eua' => 'nullable|string|max:200',
            'consigne_bodega' => 'nullable|string|max:200',

            // Destino / Cliente
            'cliente' => 'nullable|string|max:200',
            'destino' => 'nullable|string|max:200',
            'destino_consignatario_id' => 'nullable|exists:consignatarios,id',
            // Destino del catálogo (obligatorio en las altas): su nombre se copia a `destino`.
            'destino_embarque_id' => 'required|integer',

            // Transporte
            'transportista' => 'nullable|string|max:150',
            'vehiculo' => 'nullable|string|max:150',
            'chofer' => 'nullable|string|max:150',
            'rfc_chofer' => 'nullable|string|max:50',
            'numero_contenedor' => 'nullable|string|max:100',
            'marca_caja' => 'nullable|string|max:100',
            'placa_caja' => 'nullable|string|max:30',
            'placa_tracto' => 'nullable|string|max:30',
            'marca_tracto' => 'nullable|string|max:100',
            'scac' => 'nullable|string|max:20',
            'sello' => 'nullable|string|max:100',
            'temperatura' => 'nullable|numeric',
            'capacidad_volumen' => 'nullable|string|max:50',

            // Carga
            'codigo_rastreo' => 'nullable|string|max:100',
            'espacios_caja' => 'nullable|integer|min:1|max:50',

            // Pre-embarque del que sale (trae pallets cargados en otro empaque)
            'pre_embarque_id' => 'nullable|integer|exists:pre_embarques_empaque,id',

            // Pallets con posición
            'pallets' => 'required|array|min:1',
            'pallets.*.id' => 'required|exists:produccion_empaque,id',
            'pallets.*.posicion_carga' => 'nullable|integer|min:1',
        ], [
            'destino_embarque_id.required' => 'Elige el destino del embarque.',
        ]);

        $validated['destino'] = $this->destinoActivo((int) $validated['destino_embarque_id'])->nombre;
        // Registrado (con o sin manifiesto) = ya salió: «En tránsito». «Entregado» se marca a mano.
        $validated['status'] = EmbarqueEmpaque::ESTADO_AL_REGISTRAR;
        $validated['created_by'] = $request->user()->id;

        $palletsInput = $validated['pallets'];
        $preEmbarqueId = $validated['pre_embarque_id'] ?? null;
        unset($validated['pallets'], $validated['pre_embarque_id']);

        $palletIds = array_column($palletsInput, 'id');
        $posiciones = collect($palletsInput)->keyBy('id');

        // Load pallets with relationships for snapshot
        /** @var \Illuminate\Database\Eloquent\Collection<int, \App\Models\ProduccionEmpaque> $pallets */
        $pallets = ProduccionEmpaque::with([
            'proceso.productor:id,nombre,apellido',
            'proceso.lote:id,nombre,codigo,numero_lote',
            'proceso.etapa.variedad:id,nombre',
            'proceso.recepcion.salidaCampo.variedad:id,nombre',
            'detalles.proceso.recepcion:id,lote_producto_terminado',
            'variedad:id,nombre',
        ])->whereIn('id', $palletIds)->get();

        $palletMetrics = $pallets->mapWithKeys(function (ProduccionEmpaque $pallet) {
            return [$pallet->id => $this->resolvePalletSnapshotTotals($pallet)];
        });

        // Calculate totals from actual pallet data
        $validated['total_pallets'] = $pallets->count();
        $validated['total_cajas'] = $pallets->sum(function (ProduccionEmpaque $pallet) use ($palletMetrics) {
            return (int) ($palletMetrics[$pallet->id]['total_cajas'] ?? 0);
        });
        $validated['peso_total_kg'] = $pallets->sum(function (ProduccionEmpaque $pallet) use ($palletMetrics) {
            return (float) ($palletMetrics[$pallet->id]['peso_neto_kg'] ?? 0);
        });
        $pesoBasculaTotal = $pallets->sum('peso_bascula_kg');
        // En bins los pallets entran a cuarto frío sin báscula: si ninguno trae peso de báscula el
        // total queda nulo (no 0) para que tableros y manifiestos caigan al peso estimado.
        $validated['peso_bascula_total_kg'] = (float) $pesoBasculaTotal <= 0 && Temporada::esDeBins((int) $validated['temporada_id'])
            ? null
            : $pesoBasculaTotal;

        $embarque = DB::transaction(function () use ($validated, $pallets, $palletMetrics, $posiciones, $preEmbarqueId) {
            // Orden de bloqueo: primero el pre-embarque, luego los pallets en id ascendente.
            $pre = $preEmbarqueId ? PreEmbarqueEmpaque::lockForUpdate()->find($preEmbarqueId) : null;

            // Punto de serialización por pallet (id ascendente): se relee su estado bajo el bloqueo
            // para no consumir el cierre de una cola que otra petición cerró entre tanto.
            $this->bloquearPallets($pallets);

            $empaquePorPallet = $this->validarPertenencia($pallets, (int) $validated['entity_id'], $pre, (int) $validated['temporada_id']);

            // Generar folio dentro de la transacción con lock para evitar duplicados por concurrencia
            $validated['folio_embarque'] = $this->generarFolio($validated);

            $embarque = EmbarqueEmpaque::create($validated);

            foreach ($pallets as $pallet) {
                /** @var \App\Models\ProduccionEmpaque $pallet */
                $proceso = $pallet->proceso;
                $productor = $proceso?->productor;
                $productorName = $productor ? trim("{$productor->nombre} {$productor->apellido}") : null;
                $variedad = $pallet->variedad?->nombre
                    ?? $proceso?->etapa?->variedad?->nombre
                    ?? $proceso?->recepcion?->salidaCampo?->variedad?->nombre;
                $loteEmpaque = $this->resolverLoteEmpaque($pallet);
                $metric = $palletMetrics[$pallet->id] ?? ['total_cajas' => 0, 'peso_neto_kg' => 0.0];

                $embarque->detalles()->create([
                    'produccion_id' => $pallet->id,
                    'numero_pallet' => $pallet->numero_pallet,
                    'folio_produccion' => $pallet->folio_produccion,
                    'productor' => $productorName,
                    'variedad' => $variedad,
                    'lote' => $loteEmpaque,
                    'marca' => $pallet->marca,
                    'lote_producto_terminado' => $pallet->lote_producto_terminado,
                    'presentacion' => $pallet->presentacion ?: $pallet->tipo_empaque,
                    'tipo_empaque' => $pallet->tipo_empaque,
                    'etiqueta' => $pallet->etiqueta,
                    'calibre' => $pallet->calibre,
                    'fecha_produccion' => $pallet->fecha_produccion,
                    'cajas' => (int) ($metric['total_cajas'] ?? 0),
                    'peso_kg' => (float) ($metric['peso_neto_kg'] ?? 0),
                    'peso_bascula_kg' => $pallet->peso_bascula_kg,
                    'is_cola' => $pallet->is_cola,
                    'posicion_carga' => $posiciones[$pallet->id]['posicion_carga'] ?? null,
                    'entity_id' => $empaquePorPallet[$pallet->id],
                ]);

                // Mark production as shipped and out of cuarto frío
                $pallet->update([
                    'status' => 'embarcado',
                    'en_cuarto_frio' => false,
                    'total_cajas' => (int) ($metric['total_cajas'] ?? 0),
                    'peso_neto_kg' => (float) ($metric['peso_neto_kg'] ?? 0),
                ]);

                $this->consumirCierreDeCola($pallet);
            }

            $pre?->update(['status' => 'completado']);

            return $embarque;
        });

        $embarque->load($this->eagerLoad);
        $this->hydrateEmbarqueLots($embarque);
        $this->exponerEtiquetaDeGrupo(collect([$embarque]));

        return response()->json([
            'success' => true,
            'message' => 'Embarque registrado exitosamente',
            'data' => $embarque,
            'faltantes' => app(ConsumoProduccion::class)->faltantes(),
        ], 201);
    }

    /**
     * Cada pallet es del empaque que cierra el embarque o viene en el pre-embarque (que pasó por
     * otro empaque). Devuelve el empaque de carga de cada renglón (el del renglón del pre-embarque,
     * si lo hay; si no, el del pallet). Lanza 422 sin tocar nada.
     *
     * @param \Illuminate\Database\Eloquent\Collection<int, ProduccionEmpaque> $pallets
     * @return array<int, int> produccion_id => entity_id
     */
    private function validarPertenencia($pallets, int $entityId, ?PreEmbarqueEmpaque $pre, int $temporadaId): array
    {
        $falla = fn (string $mensaje) => throw new \Illuminate\Http\Exceptions\HttpResponseException(
            response()->json(['status' => 'error', 'message' => $mensaje], 422)
        );

        $delPre = collect();
        if ($pre) {
            if ($pre->status !== 'abierto') {
                $falla('Este pre-embarque ya no está abierto.');
            }
            // El embarque se registra en la misma temporada que su pre-embarque.
            if ((int) $pre->temporada_id !== $temporadaId) {
                $temporada = Temporada::whereKey($pre->temporada_id)->value('nombre') ?? 'otra temporada';
                $falla("Este pre-embarque es de la temporada {$temporada}; el embarque debe registrarse en esa temporada.");
            }
            if ($pre->empaqueActualId() !== $entityId) {
                $cargaEn = Entity::find($pre->empaqueActualId())?->name ?? 'otro empaque';
                $falla("Este pre-embarque está cargando en {$cargaEn}; el embarque debe registrarse en ese empaque.");
            }
            $delPre = $pre->detalles()->pluck('entity_id', 'produccion_id');

            // Un pallet de una parada anterior ya va en el tráiler: no puede quedar fuera del embarque.
            $pedidos = $pallets->pluck('id')->all();
            $olvidado = $pre->detalles()
                ->whereNotNull('entity_id')->where('entity_id', '!=', $entityId)
                ->whereNotIn('produccion_id', $pedidos)
                ->orderBy('posicion_carga')->orderBy('id')
                ->first();
            if ($olvidado) {
                $numero = ProduccionEmpaque::where('id', $olvidado->produccion_id)->value('numero_pallet') ?? $olvidado->produccion_id;
                $donde = Entity::find($olvidado->entity_id)?->name ?? 'otro empaque';
                $falla("El pallet {$numero} se cargó en {$donde}; ya va en el tráiler y no se puede quitar ni mover aquí.");
            }
        }

        $resultado = [];
        foreach ($pallets as $pallet) {
            // Status releído bajo el bloqueo: un pallet embarcado no se embarca otra vez.
            if (! in_array($pallet->status, ['empacado', 'en_almacen'], true)) {
                $falla("El pallet {$pallet->numero_pallet} ya está embarcado.");
            }

            // Un pallet que va en el tráiler de otro pre-embarque (ya pasó a otro empaque) solo
            // se embarca con ese pre-embarque.
            $enCamino = PreEmbarqueEmpaque::enCaminoDe($pallet->id);
            if ($enCamino && (! $pre || $enCamino->id !== $pre->id)) {
                $haciaDonde = Entity::find($enCamino->empaqueActualId())?->name ?? 'otro empaque';
                $falla("El pallet {$pallet->numero_pallet} va en el tráiler del pre-embarque {$enCamino->folio_pre_embarque} (en camino a {$haciaDonde}); no se puede embarcar aquí.");
            }

            $propio = (int) $pallet->entity_id;
            $enPre = $delPre->has($pallet->id);
            if ($propio !== $entityId && ! $enPre) {
                $nombre = Entity::find($propio)?->name ?? 'otro empaque';
                $falla("El pallet {$pallet->numero_pallet} es de {$nombre} y no viene en el pre-embarque de este embarque.");
            }
            $resultado[$pallet->id] = (int) ($delPre->get($pallet->id) ?: $propio);
        }

        return $resultado;
    }

    public function show(EmbarqueEmpaque $embarque): JsonResponse
    {
        $embarque->load($this->eagerLoad);
        $this->hydrateEmbarqueLots($embarque);
        $this->exponerEtiquetaDeGrupo(collect([$embarque]));

        return response()->json(['success' => true, 'data' => $embarque]);
    }

    public function update(Request $request, EmbarqueEmpaque $embarque): JsonResponse
    {
        $validated = $request->validate([
            'manifiesto' => 'nullable|string|max:200',
            'tipo_venta' => 'sometimes|in:exportacion,nacional',
            'fecha_embarque' => 'sometimes|date',
            'observaciones' => 'nullable|string',
            'factura' => 'nullable|string|max:100',
            // Empresa snapshot
            'empresa_razon_social' => 'nullable|string|max:200',
            'empresa_rfc' => 'nullable|string|max:50',
            'empresa_direccion' => 'nullable|string|max:300',
            'empresa_ciudad' => 'nullable|string|max:100',
            'empresa_pais' => 'nullable|string|max:100',
            'empresa_agente_aduana_mx' => 'nullable|string|max:200',
            // Consignatario
            'consignatario_id' => 'nullable|exists:consignatarios,id',
            'consigne_nombre' => 'nullable|string|max:200',
            'consigne_rfc' => 'nullable|string|max:50',
            'consigne_direccion' => 'nullable|string|max:300',
            'consigne_ciudad' => 'nullable|string|max:100',
            'consigne_pais' => 'nullable|string|max:100',
            'consigne_agente_aduana_eua' => 'nullable|string|max:200',
            'consigne_bodega' => 'nullable|string|max:200',
            // Destino / Cliente
            'cliente' => 'nullable|string|max:200',
            'destino' => 'nullable|string|max:200',
            'destino_consignatario_id' => 'nullable|exists:consignatarios,id',
            // Transporte
            'transportista' => 'nullable|string|max:150',
            'vehiculo' => 'nullable|string|max:150',
            'chofer' => 'nullable|string|max:150',
            'rfc_chofer' => 'nullable|string|max:50',
            'numero_contenedor' => 'nullable|string|max:100',
            'marca_caja' => 'nullable|string|max:100',
            'placa_caja' => 'nullable|string|max:30',
            'placa_tracto' => 'nullable|string|max:30',
            'marca_tracto' => 'nullable|string|max:100',
            'scac' => 'nullable|string|max:20',
            'sello' => 'nullable|string|max:100',
            'temperatura' => 'nullable|numeric',
            'capacidad_volumen' => 'nullable|string|max:50',
            'codigo_rastreo' => 'nullable|string|max:100',
            'espacios_caja' => 'nullable|integer|min:1|max:50',
        ]);

        // El estado no se edita aquí (lo pone el sistema o la acción «Estado»): `status` ya no está
        // en la validación, así que un front viejo que lo reenvía no regresa el embarque a «Programado».
        $embarque->update($validated);
        $embarque->load($this->eagerLoad);
        $this->hydrateEmbarqueLots($embarque);
        $this->exponerEtiquetaDeGrupo(collect([$embarque]));

        return response()->json([
            'success' => true,
            'message' => 'Embarque actualizado',
            'data' => $embarque,
        ]);
    }

    /**
     * Asigna o corrige el destino de un embarque (también los capturados antes del
     * catálogo). Copia el nombre a `destino` para el PDF, la búsqueda y el Excel.
     */
    public function cambiarDestino(Request $request, EmbarqueEmpaque $embarque): JsonResponse
    {
        $validated = $request->validate([
            'destino_embarque_id' => 'required|integer',
        ], [
            'destino_embarque_id.required' => 'Elige el destino del embarque.',
        ]);

        $destino = $this->destinoActivo((int) $validated['destino_embarque_id']);
        $embarque->update(['destino_embarque_id' => $destino->id, 'destino' => $destino->nombre]);

        return $this->respuestaCorta($embarque, 'Destino actualizado');
    }

    /**
     * Marca el embarque «Entregado» o lo regresa a «En tránsito»; lo demás lo pone el sistema.
     * «Cancelado» no se elige aquí: para cancelar se elimina el embarque, que regresa sus
     * tarimas a un pre-embarque.
     */
    public function cambiarEstado(Request $request, EmbarqueEmpaque $embarque): JsonResponse
    {
        $delSistema = in_array($request->input('status'), EmbarqueEmpaque::ESTADOS_DEL_SISTEMA, true);

        $validated = $request->validate([
            'status' => 'required|in:'.implode(',', EmbarqueEmpaque::ESTADOS_EDITABLES),
        ], [
            'status.required' => 'Elige el estado del embarque.',
            'status.in' => $delSistema
                ? 'Ese estado lo pone el sistema: un embarque registrado va «En tránsito» y solo se marca «Entregado».'
                : 'Ese estado no se puede elegir. Para cancelar un embarque, elimínalo.',
        ]);

        $embarque->update(['status' => $validated['status']]);

        return $this->respuestaCorta($embarque, 'Estado actualizado');
    }

    /**
     * `etiqueta_grupo` en el pallet de cada renglón y en sus entradas (la marca de la etiqueta del
     * grupo «Etiqueta»), igual que en Producción. Una sola pasada para todos los embarques.
     */
    private function exponerEtiquetaDeGrupo(\Illuminate\Support\Collection $embarques): void
    {
        app(EtiquetaGrupoEmpaque::class)->exponer(
            $embarques->flatMap(fn (EmbarqueEmpaque $e) => $e->detalles->pluck('produccion'))->filter()->values()
        );
    }

    private function respuestaCorta(EmbarqueEmpaque $embarque, string $mensaje): JsonResponse
    {
        $embarque->refresh();

        return response()->json([
            'success' => true,
            'message' => $mensaje,
            'data' => [
                'id' => $embarque->id,
                'status' => $embarque->status,
                'destino' => $embarque->destino,
                'destino_embarque_id' => $embarque->destino_embarque_id,
            ],
        ]);
    }

    /** Destino activo del catálogo o 422 bajo `destino_embarque_id`. */
    private function destinoActivo(int $id): DestinoEmbarque
    {
        $destino = DestinoEmbarque::find($id);
        if (! $destino || ! $destino->is_active) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'destino_embarque_id' => $destino ? 'Ese destino está desactivado.' : 'Ese destino no existe.',
            ]);
        }

        return $destino;
    }

    public function destroy(Request $request, EmbarqueEmpaque $embarque): JsonResponse
    {
        $preEmbarque = DB::transaction(function () use ($embarque, $request) {
            $detalles = $embarque->detalles()->orderBy('id')->get();

            // Punto de serialización por pallet (id ascendente) antes de devolver cierres.
            ProduccionEmpaque::whereIn('id', $detalles->pluck('produccion_id')->filter()->unique()->values())
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id']);

            $espaciosCaja = (int) ($embarque->espacios_caja ?: 0);
            $totalPallets = $detalles->count();
            if ($espaciosCaja < $totalPallets) {
                $espaciosCaja = $totalPallets;
            }
            if ($espaciosCaja <= 0) {
                $espaciosCaja = 22;
            }

            $observacionBase = 'Regresado desde embarque ' . $embarque->folio_embarque;
            $observacionesPrevias = trim((string) $embarque->observaciones);

            $preEmbarque = PreEmbarqueEmpaque::create([
                'temporada_id' => $embarque->temporada_id,
                'entity_id' => $embarque->entity_id,
                'entity_actual_id' => $embarque->entity_id,
                'folio_pre_embarque' => $this->generarFolioPreEmbarque((int) $embarque->entity_id),
                'espacios_caja' => $espaciosCaja,
                'status' => 'abierto',
                'observaciones' => $observacionesPrevias !== ''
                    ? $observacionBase . '. ' . $observacionesPrevias
                    : $observacionBase,
                'created_by' => $request->user()?->id,
            ]);

            $usedPositions = [];
            $nextPos = 1;

            // Regresar pallets a inventario y reconstruir pre-embarque para editarlo/reembarcar.
            foreach ($detalles as $det) {
                $pallet = ProduccionEmpaque::find($det->produccion_id);
                // El renglón sin empaque (anterior a esta función) es del empaque del embarque.
                $empaqueCarga = (int) ($det->entity_id ?: $embarque->entity_id);
                // Solo los pallets del empaque donde cierra el embarque vuelven a su cuarto frío; los
                // de paradas anteriores ya van en el tráiler.
                ProduccionEmpaque::where('id', $det->produccion_id)
                    ->update(['status' => 'en_almacen', 'en_cuarto_frio' => $empaqueCarga === (int) $embarque->entity_id]);
                if ($pallet) {
                    $this->devolverCierreDeCola($pallet);
                }

                $pos = (int) ($det->posicion_carga ?: 0);
                if ($pos <= 0 || in_array($pos, $usedPositions, true)) {
                    while (in_array($nextPos, $usedPositions, true)) {
                        $nextPos++;
                    }
                    $pos = $nextPos;
                }

                $usedPositions[] = $pos;
                $nextPos = max($nextPos, $pos + 1);

                $preEmbarque->detalles()->create([
                    'produccion_id' => $det->produccion_id,
                    'posicion_carga' => $pos,
                    'entity_id' => $empaqueCarga,
                ]);
            }

            $embarque->detalles()->delete();
            $embarque->delete();

            return $preEmbarque;
        });

        return response()->json([
            'success' => true,
            'message' => 'Embarque eliminado y convertido de nuevo a pre-embarque',
            'data' => [
                'pre_embarque_id' => $preEmbarque->id,
                'folio_pre_embarque' => $preEmbarque->folio_pre_embarque,
            ],
            'faltantes' => app(ConsumoProduccion::class)->faltantes(),
        ]);
    }

    /**
     * Una cola que se embarca sin cerrar consume sus insumos de cierre y sigue siendo cola. Un
     * pallet cerrado ya los consumió al cerrarse; uno congelado (anterior al registro de consumos)
     * no mueve inventario.
     */
    private function consumirCierreDeCola(ProduccionEmpaque $pallet): void
    {
        if (! $pallet->is_cola || $pallet->congelado()) {
            return;
        }

        $consumo = app(ConsumoProduccion::class);
        $receta = $consumo->recetaDePallet($pallet);
        if ($receta) {
            $consumo->consumirPorPallet($pallet, $receta, RecipeItem::CONSUMO_AL_CERRAR,
                $this->alternativasParaConsumir($this->alternativasRegistradas($pallet, null, true), null, $receta));
        }
    }

    /**
     * Bloquea los pallets del embarque en id ascendente y refresca sus atributos con lo leído bajo el
     * bloqueo (las relaciones ya cargadas para el snapshot se conservan).
     *
     * @param \Illuminate\Database\Eloquent\Collection<int, ProduccionEmpaque> $pallets
     */
    private function bloquearPallets($pallets): void
    {
        $filas = ProduccionEmpaque::whereIn('id', $pallets->pluck('id')->all())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        foreach ($pallets as $pallet) {
            if ($fila = $filas->get($pallet->id)) {
                $pallet->setRawAttributes($fila->getAttributes(), true);
            }
        }
    }

    /** Al sacarla del embarque, la cola abierta devuelve su cierre; el pallet cerrado conserva el suyo. */
    private function devolverCierreDeCola(ProduccionEmpaque $pallet): void
    {
        if ($pallet->is_cola) {
            app(ConsumoProduccion::class)->devolverMomento($pallet, RecipeItem::CONSUMO_AL_CERRAR);
        }
    }

    private function generarFolio(array $data): string
    {
        $prefix = $data['tipo_venta'] === 'exportacion' ? 'EXP' : 'NAC';
        $entityId = str_pad($data['entity_id'], 2, '0', STR_PAD_LEFT);
        $pattern = "{$prefix}-{$entityId}-%";

        $lastFolio = EmbarqueEmpaque::withTrashed()
            ->where('entity_id', $data['entity_id'])
            ->where('folio_embarque', 'like', $pattern)
            ->orderByDesc('folio_embarque')
            ->lockForUpdate()
            ->value('folio_embarque');

        $nextNumber = $lastFolio ? (int) substr($lastFolio, -4) + 1 : 1;

        return "{$prefix}-{$entityId}-" . str_pad($nextNumber, 4, '0', STR_PAD_LEFT);
    }

    private function resolverLoteEmpaque(ProduccionEmpaque $pallet): ?string
    {
        $subLotes = $pallet->detalles
            ?->map(fn ($detalle) => $detalle?->proceso?->recepcion?->lote_producto_terminado)
            ?->filter(fn ($value) => $value !== null && $value !== '')
            ?->map(fn ($value) => (string) $value)
            ?->unique()
            ?->values();

        if ($subLotes && $subLotes->isNotEmpty()) {
            return $subLotes->implode(',');
        }

        $codigoLote = $pallet->proceso?->lote?->codigo;
        if ($codigoLote !== null && $codigoLote !== '') {
            return (string) $codigoLote;
        }

        $numeroLote = $pallet->proceso?->lote?->numero_lote;
        if ($numeroLote !== null && $numeroLote !== '') {
            return (string) $numeroLote;
        }

        return $pallet->proceso?->lote?->nombre;
    }

    private function resolvePalletSnapshotTotals(ProduccionEmpaque $pallet): array
    {
        $detalles = $pallet->relationLoaded('detalles')
            ? $pallet->detalles
            : $pallet->detalles()->get();

        if ($detalles->isEmpty()) {
            return [
                'total_cajas' => (int) ($pallet->total_cajas ?? 0),
                'peso_neto_kg' => round((float) ($pallet->peso_neto_kg ?? 0), 2),
            ];
        }

        return [
            'total_cajas' => (int) $detalles->sum(fn (ProduccionEmpaqueDetalle $detalle) => (int) ($detalle->total_cajas ?? 0)),
            'peso_neto_kg' => round(
                (float) $detalles->sum(fn (ProduccionEmpaqueDetalle $detalle) => (float) ($detalle->peso_neto_kg ?? 0)),
                2,
            ),
        ];
    }

    private function hydrateEmbarqueLots(EmbarqueEmpaque $embarque): void
    {
        if (! $embarque->relationLoaded('detalles') || $embarque->detalles->isEmpty()) {
            return;
        }

        $embarque->detalles->each(function ($detalle) {
            $produccion = $detalle->produccion;
            if (! $produccion instanceof ProduccionEmpaque) {
                return;
            }

            $this->hydrateMixedProduccionDetailLots($produccion);
        });
    }

    private function hydrateMixedProduccionDetailLots(ProduccionEmpaque $produccion): void
    {
        if (! $produccion->is_mixto || ! $produccion->relationLoaded('detalles') || $produccion->detalles->isEmpty()) {
            return;
        }

        $sourceColaIds = $produccion->detalles
            ->map(fn (ProduccionEmpaqueDetalle $detalle) => $this->extractMixSourceColaId($detalle->observaciones))
            ->filter()
            ->unique()
            ->values();

        if ($sourceColaIds->isEmpty()) {
            return;
        }

        $lotesByColaId = ProduccionEmpaque::withTrashed()
            ->whereIn('id', $sourceColaIds)
            ->get(['id', 'lote_producto_terminado'])
            ->mapWithKeys(fn (ProduccionEmpaque $cola) => [
                (int) $cola->id => trim((string) ($cola->lote_producto_terminado ?? '')),
            ]);

        $produccion->detalles->each(function (ProduccionEmpaqueDetalle $detalle) use ($lotesByColaId) {
            if (filled($detalle->lote_producto_terminado)) {
                return;
            }

            $sourceColaId = $this->extractMixSourceColaId($detalle->observaciones);
            if (! $sourceColaId) {
                return;
            }

            $lote = $lotesByColaId->get($sourceColaId, '');
            if (filled($lote)) {
                $detalle->setAttribute('lote_producto_terminado', $lote);
            }
        });
    }

    private function extractMixSourceColaId(?string $observaciones): ?int
    {
        if (! $observaciones) {
            return null;
        }

        if (! preg_match('/MIXSRC:(\d+)/', $observaciones, $matches)) {
            return null;
        }

        $id = (int) ($matches[1] ?? 0);

        return $id > 0 ? $id : null;
    }

    private function generarFolioPreEmbarque(int $entityId): string
    {
        $entityPad = str_pad((string) $entityId, 2, '0', STR_PAD_LEFT);
        $pattern = "PRE-{$entityPad}-%";

        $lastFolio = PreEmbarqueEmpaque::withTrashed()
            ->where('entity_id', $entityId)
            ->where('folio_pre_embarque', 'like', $pattern)
            ->orderByDesc('folio_pre_embarque')
            ->lockForUpdate()
            ->value('folio_pre_embarque');

        $nextNumber = $lastFolio ? (int) substr($lastFolio, -4) + 1 : 1;

        return "PRE-{$entityPad}-" . str_pad((string) $nextNumber, 4, '0', STR_PAD_LEFT);
    }
}
