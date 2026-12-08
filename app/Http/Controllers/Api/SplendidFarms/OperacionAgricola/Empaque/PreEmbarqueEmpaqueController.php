<?php

namespace App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque;

use App\Http\Controllers\Controller;
use App\Models\Entity;
use App\Models\EntityType;
use App\Models\PreEmbarqueEmpaque;
use App\Models\ProduccionEmpaque;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PreEmbarqueEmpaqueController extends Controller
{
    /** Status de un pallet que todavía no se embarca (el único que puede volver al cuarto frío). */
    private const STATUS_SIN_EMBARCAR = ['empacado', 'en_almacen'];

    /**
     * Listar pre-embarques de la entidad/temporada.
     */
    public function index(Request $request)
    {
        $query = PreEmbarqueEmpaque::with([
            'entity:id,name',
            'entityActual:id,name',
            'creator:id,name',
            'detalles.entity:id,name',
            'detalles.produccion:id,numero_pallet,total_cajas,peso_neto_kg,tipo_venta',
        ])->withCount('detalles');

        if ($request->filled('temporada_id')) {
            $query->where('temporada_id', $request->temporada_id);
        }
        if ($request->filled('entity_id')) {
            // Los que cargan en ese empaque ahora o que ya llevan pallets cargados ahí.
            $empaqueId = (int) $request->entity_id;
            $query->where(function ($q) use ($empaqueId) {
                $q->whereRaw('COALESCE(pre_embarques_empaque.entity_actual_id, pre_embarques_empaque.entity_id) = ?', [$empaqueId])
                    ->orWhereHas('detalles', fn ($d) => $d->where('entity_id', $empaqueId));
            });
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $preEmbarques = $query->orderByDesc('created_at')
            ->paginate($request->per_page ?? 15);

        foreach ($preEmbarques->items() as $fila) {
            $this->anexarEmpaqueAnterior($fila);
        }

        return response()->json([
            'success' => true,
            'data' => $preEmbarques->items(),
            'meta' => [
                'total' => $preEmbarques->total(),
                'per_page' => $preEmbarques->perPage(),
                'current_page' => $preEmbarques->currentPage(),
                'last_page' => $preEmbarques->lastPage(),
            ],
        ]);
    }

    /**
     * Crear un nuevo pre-embarque.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'temporada_id' => 'required|exists:temporadas,id',
            'entity_id' => 'required|exists:entities,id',
            'espacios_caja' => 'nullable|integer|min:1|max:50',
            'observaciones' => 'nullable|string|max:500',
        ]);

        // Generar folio PRE-XX-XXXX
        $entityPad = str_pad($validated['entity_id'], 2, '0', STR_PAD_LEFT);
        $lastFolio = PreEmbarqueEmpaque::withTrashed()
            ->where('folio_pre_embarque', 'like', "PRE-{$entityPad}-%")
            ->orderByDesc('folio_pre_embarque')
            ->value('folio_pre_embarque');
        $nextNum = $lastFolio ? (int) substr($lastFolio, -4) + 1 : 1;
        $folio = "PRE-{$entityPad}-" . str_pad($nextNum, 4, '0', STR_PAD_LEFT);

        $validated['folio_pre_embarque'] = $folio;
        $validated['entity_actual_id'] = $validated['entity_id'];
        $validated['created_by'] = $request->user()->id;
        $validated['status'] = 'abierto';

        $preEmbarque = PreEmbarqueEmpaque::create($validated);
        $preEmbarque->load(['entity:id,name', 'creator:id,name']);

        return response()->json([
            'success' => true,
            'message' => 'Pre-embarque creado correctamente',
            'data' => $preEmbarque,
        ], 201);
    }

    /**
     * Ver detalle de un pre-embarque con sus pallets.
     */
    public function show(PreEmbarqueEmpaque $preEmbarque)
    {
        $preEmbarque->load([
            'entity:id,name',
            'entityActual:id,name',
            'creator:id,name',
            'detalles' => fn($q) => $q->orderBy('posicion_carga'),
            'detalles.entity:id,name',
            'detalles.produccion' => fn($q) => $q->with([
                'proceso.productor:id,nombre,apellido',
                'proceso.lote:id,nombre,numero_lote',
                'proceso.etapa.variedad:id,nombre',
                'proceso.recepcion.salidaCampo.variedad:id,nombre',
                'variedad:id,nombre',
                'detalles:id,produccion_id,numero_entrada,proceso_id,fecha_produccion,total_cajas,peso_neto_kg,turno',
                'detalles.proceso:id,productor_id,lote_id',
                'detalles.proceso.productor:id,nombre,apellido',
                'detalles.proceso.lote:id,nombre,numero_lote',
            ]),
        ]);
        $preEmbarque->loadCount('detalles');
        $this->anexarEmpaqueAnterior($preEmbarque);

        return response()->json(['success' => true, 'data' => $preEmbarque]);
    }

    /**
     * Escanear QR de pallet y agregarlo al pre-embarque.
     */
    public function scanPallet(Request $request, PreEmbarqueEmpaque $preEmbarque)
    {
        return DB::transaction(function () use ($request, $preEmbarque) {
            // Se relee con candado: decide sobre el empaque actual y el status vigentes, no los de la ruta.
            $pre = PreEmbarqueEmpaque::whereKey($preEmbarque->id)->lockForUpdate()->firstOrFail();

            return $this->escanear($request, $pre);
        });
    }

    private function escanear(Request $request, PreEmbarqueEmpaque $preEmbarque)
    {
        if ($preEmbarque->status !== 'abierto') {
            return response()->json([
                'status' => 'error',
                'message' => 'Este pre-embarque ya no está abierto',
            ], 422);
        }

        $validated = $request->validate([
            'qr_code' => 'required|string|max:36',
        ]);

        // Buscar pallet por pallet_qr_id
        $pallet = ProduccionEmpaque::where('pallet_qr_id', $validated['qr_code'])
            ->first();

        if (!$pallet) {
            return response()->json([
                'status' => 'error',
                'message' => 'No se encontró un pallet con ese código QR',
            ], 404);
        }

        // Validar que esté disponible
        if (!in_array($pallet->status, ['empacado', 'en_almacen'])) {
            return response()->json([
                'status' => 'error',
                'message' => "El pallet {$pallet->numero_pallet} tiene status '{$pallet->status}' y no está disponible para embarque",
            ], 422);
        }

        if (!$pallet->en_cuarto_frio) {
            return response()->json([
                'status' => 'error',
                'message' => "El pallet {$pallet->numero_pallet} no está en cuarto frío",
            ], 422);
        }

        // Solo se escanean pallets del empaque donde el tráiler está cargando
        if ((int) $pallet->entity_id !== $preEmbarque->empaqueActualId()) {
            $nombreEmpaque = Entity::whereKey($pallet->entity_id)->value('name') ?? 'otro empaque';
            return response()->json([
                'status' => 'error',
                'message' => "El pallet {$pallet->numero_pallet} es de {$nombreEmpaque}. Para cargarlo ahí, pasa el pre-embarque a ese empaque con «Continuar en otro empaque».",
            ], 422);
        }

        // Verificar que no esté ya en este pre-embarque
        $yaExiste = $preEmbarque->detalles()->where('produccion_id', $pallet->id)->exists();
        if ($yaExiste) {
            return response()->json([
                'status' => 'error',
                'message' => "El pallet {$pallet->numero_pallet} ya está en este pre-embarque",
            ], 422);
        }

        // Verificar que no esté en otro pre-embarque abierto
        $enOtro = DB::table('pre_embarque_empaque_detalles')
            ->join('pre_embarques_empaque', 'pre_embarques_empaque.id', '=', 'pre_embarque_empaque_detalles.pre_embarque_id')
            ->where('pre_embarques_empaque.status', 'abierto')
            ->where('pre_embarque_empaque_detalles.produccion_id', $pallet->id)
            ->where('pre_embarques_empaque.id', '!=', $preEmbarque->id)
            ->whereNull('pre_embarques_empaque.deleted_at')
            ->exists();
        if ($enOtro) {
            return response()->json([
                'status' => 'error',
                'message' => "El pallet {$pallet->numero_pallet} ya está asignado en otro pre-embarque abierto",
            ], 422);
        }

        // Verificar espacio disponible
        if ($preEmbarque->isFull()) {
            return response()->json([
                'status' => 'error',
                'message' => 'El pre-embarque está lleno, no hay más posiciones disponibles',
            ], 422);
        }

        // Asignar a siguiente posición
        $nextPos = $preEmbarque->nextPosition();

        $detalle = $preEmbarque->detalles()->create([
            'produccion_id' => $pallet->id,
            'posicion_carga' => $nextPos,
            'entity_id' => $pallet->entity_id,
        ]);

        // Cargar relaciones del pallet para retornar
        $pallet->load([
            'proceso.productor:id,nombre,apellido',
            'proceso.lote:id,nombre,numero_lote',
            'proceso.etapa.variedad:id,nombre',
            'proceso.recepcion.salidaCampo.variedad:id,nombre',
            'variedad:id,nombre',
        ]);

        return response()->json([
            'success' => true,
            'message' => "Pallet {$pallet->numero_pallet} asignado a posición {$nextPos}",
            'data' => [
                'detalle' => $detalle,
                'pallet' => $pallet,
                'posicion' => $nextPos,
                'total_escaneados' => $preEmbarque->detalles()->count(),
                'espacios_restantes' => $preEmbarque->espacios_caja - $preEmbarque->detalles()->count(),
            ],
        ]);
    }

    /**
     * Cambiar el número de posiciones (espacios en caja) mientras se escanea.
     * Se puede subir o bajar, pero nunca por debajo de una posición ocupada.
     */
    public function updateEspacios(Request $request, PreEmbarqueEmpaque $preEmbarque)
    {
        $validated = $request->validate([
            'espacios_caja' => 'required|integer|min:1|max:50',
        ]);

        $nuevo = (int) $validated['espacios_caja'];

        $resultado = DB::transaction(function () use ($preEmbarque, $nuevo) {
            // Bloquear el pre-embarque para que no se cruce con un escaneo simultáneo.
            $pre = PreEmbarqueEmpaque::whereKey($preEmbarque->id)->lockForUpdate()->first();

            if ($pre->status !== 'abierto') {
                return ['error' => 'Este pre-embarque ya no está abierto'];
            }

            $ultimaOcupada = (int) $pre->detalles()->max('posicion_carga');
            if ($nuevo < $ultimaOcupada) {
                return ['error' => "No se puede bajar a {$nuevo} posiciones: la posición {$ultimaOcupada} tiene un pallet. Quítalo o cámbialo de lugar primero."];
            }

            $pre->update(['espacios_caja' => $nuevo]);

            return ['pre' => $pre];
        });

        if (isset($resultado['error'])) {
            return response()->json([
                'status' => 'error',
                'message' => $resultado['error'],
            ], 422);
        }

        $pre = $resultado['pre'];
        $escaneados = $pre->detalles()->count();

        return response()->json([
            'success' => true,
            'message' => "Pre-embarque ajustado a {$pre->espacios_caja} posiciones",
            'data' => [
                'id' => $pre->id,
                'espacios_caja' => $pre->espacios_caja,
                'total_escaneados' => $escaneados,
                'espacios_restantes' => $pre->espacios_caja - $escaneados,
            ],
        ]);
    }

    /**
     * Quitar un pallet del pre-embarque sin compactar posiciones.
     */
    public function removePallet(PreEmbarqueEmpaque $preEmbarque, $produccionId)
    {
        return DB::transaction(function () use ($preEmbarque, $produccionId) {
            $pre = PreEmbarqueEmpaque::whereKey($preEmbarque->id)->lockForUpdate()->firstOrFail();

            return $this->quitar($pre, $produccionId);
        });
    }

    private function quitar(PreEmbarqueEmpaque $preEmbarque, $produccionId)
    {
        if ($preEmbarque->status !== 'abierto') {
            return response()->json([
                'status' => 'error',
                'message' => 'Este pre-embarque ya no está abierto',
            ], 422);
        }

        $detalle = $preEmbarque->detalles()->where('produccion_id', $produccionId)->first();
        if (!$detalle) {
            return response()->json([
                'status' => 'error',
                'message' => 'El pallet no está en este pre-embarque',
            ], 404);
        }

        if ($mensaje = $this->mensajeDeOtraParada($preEmbarque, $detalle)) {
            return response()->json(['status' => 'error', 'message' => $mensaje], 422);
        }

        $removedPos = $detalle->posicion_carga;
        $detalle->delete();

        return response()->json([
            'success' => true,
            'message' => 'Pallet removido del pre-embarque',
            'data' => [
                'total_escaneados' => $preEmbarque->detalles()->count(),
                'posicion_libre' => $removedPos,
            ],
        ]);
    }

    /**
     * Intercambiar posiciones de dos pallets dentro del mismo pre-embarque.
     */
    public function swapPallets(Request $request, PreEmbarqueEmpaque $preEmbarque)
    {
        return DB::transaction(function () use ($request, $preEmbarque) {
            // Se relee con candado: decide sobre el empaque actual y el status vigentes, no los de la ruta.
            $pre = PreEmbarqueEmpaque::whereKey($preEmbarque->id)->lockForUpdate()->firstOrFail();

            return $this->intercambiar($request, $pre);
        });
    }

    private function intercambiar(Request $request, PreEmbarqueEmpaque $preEmbarque)
    {
        if ($preEmbarque->status !== 'abierto') {
            return response()->json([
                'status' => 'error',
                'message' => 'Este pre-embarque ya no está abierto',
            ], 422);
        }

        $validated = $request->validate([
            'produccion_id_1' => 'required|integer|different:produccion_id_2',
            'produccion_id_2' => 'required|integer',
        ]);

        $result = DB::transaction(function () use ($preEmbarque, $validated) {
            $detalle1 = $preEmbarque->detalles()
                ->where('produccion_id', $validated['produccion_id_1'])
                ->lockForUpdate()
                ->first();

            $detalle2 = $preEmbarque->detalles()
                ->where('produccion_id', $validated['produccion_id_2'])
                ->lockForUpdate()
                ->first();

            if (!$detalle1 || !$detalle2) {
                return null;
            }

            foreach ([$detalle1, $detalle2] as $d) {
                if ($mensaje = $this->mensajeDeOtraParada($preEmbarque, $d)) {
                    return ['error' => $mensaje];
                }
            }

            $posicion1 = $detalle1->posicion_carga;
            $posicion2 = $detalle2->posicion_carga;

            // Usar posición temporal para evitar violación del constraint único
            $tempPosition = -9999;
            $detalle1->update(['posicion_carga' => $tempPosition]);
            $detalle2->update(['posicion_carga' => $posicion1]);
            $detalle1->update(['posicion_carga' => $posicion2]);

            return [
                'detalle_1' => $detalle1->fresh(),
                'detalle_2' => $detalle2->fresh(),
            ];
        });

        if (!$result) {
            return response()->json([
                'status' => 'error',
                'message' => 'Uno de los pallets no está en este pre-embarque',
            ], 404);
        }
        if (isset($result['error'])) {
            return response()->json(['status' => 'error', 'message' => $result['error']], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Posiciones de pallets intercambiadas correctamente',
            'data' => [
                'detalle_1' => $result['detalle_1'],
                'detalle_2' => $result['detalle_2'],
                'total_escaneados' => $preEmbarque->detalles()->count(),
            ],
        ]);
    }

    /**
     * Obtener datos del pre-embarque formateados para crear un embarque.
     */
    public function convertirDatos(PreEmbarqueEmpaque $preEmbarque)
    {
        if ($preEmbarque->detalles()->count() === 0) {
            return response()->json([
                'status' => 'error',
                'message' => 'El pre-embarque no tiene pallets escaneados',
            ], 422);
        }

        $preEmbarque->load([
            'detalles' => fn($q) => $q->orderBy('posicion_carga'),
            'detalles.produccion' => fn($q) => $q->with([
                'proceso.productor:id,nombre,apellido',
                'proceso.lote:id,nombre,numero_lote',
                'proceso.etapa.variedad:id,nombre',
                'proceso.recepcion.salidaCampo.variedad:id,nombre',
                'variedad:id,nombre',
            ]),
        ]);

        // Preparar pallets con posiciones para el formulario de embarque
        $pallets = $preEmbarque->detalles->map(fn($d) => [
            'id' => $d->produccion_id,
            'posicion_carga' => $d->posicion_carga,
            'pallet' => $d->produccion,
        ]);

        return response()->json([
            'success' => true,
            'data' => [
                'pre_embarque_id' => $preEmbarque->id,
                'folio_pre_embarque' => $preEmbarque->folio_pre_embarque,
                'espacios_caja' => $preEmbarque->espacios_caja,
                'observaciones' => $preEmbarque->observaciones,
                'pallets' => $pallets,
            ],
        ]);
    }

    /**
     * Marcar pre-embarque como completado (ya se convirtió en embarque).
     */
    public function completar(Request $request, PreEmbarqueEmpaque $preEmbarque)
    {
        if ($preEmbarque->status !== 'abierto') {
            return response()->json([
                'status' => 'error',
                'message' => 'Este pre-embarque ya no está abierto',
            ], 422);
        }

        $preEmbarque->update(['status' => 'completado']);

        return response()->json([
            'success' => true,
            'message' => 'Pre-embarque marcado como completado',
        ]);
    }

    /**
     * Pasar el pre-embarque a otro empaque: lo cargado hasta ahora sale de su cuarto frío
     * y el tráiler sigue cargando en el empaque destino.
     */
    public function continuarEn(Request $request, PreEmbarqueEmpaque $preEmbarque)
    {
        $validated = $request->validate([
            'entity_destino_id' => [
                'required',
                'integer',
                function ($attr, $value, $fail) {
                    $esEmpaque = Entity::whereKey($value)
                        ->where('is_active', true)
                        ->whereIn('entity_type_id', EntityType::where('code', 'EMPAQUE')->select('id'))
                        ->exists();
                    if (!$esEmpaque) {
                        $fail('Elige un empaque activo.');
                    }
                },
            ],
            'nota' => 'nullable|string|max:300',
        ]);

        $resultado = DB::transaction(function () use ($preEmbarque, $validated, $request) {
            $pre = PreEmbarqueEmpaque::whereKey($preEmbarque->id)->lockForUpdate()->first();

            if ($pre->status !== 'abierto') {
                return ['error' => 'Este pre-embarque ya no está abierto'];
            }

            $destinoId = (int) $validated['entity_destino_id'];
            if ($destinoId === $pre->empaqueActualId()) {
                return ['error' => 'Elige un empaque distinto al que está cargando.'];
            }

            $palletIds = $pre->detalles()->orderBy('produccion_id')->pluck('produccion_id');
            if ($palletIds->isEmpty()) {
                return ['error' => 'Escanea al menos un pallet antes de pasarlo a otro empaque.'];
            }

            if ($pre->detalles()->where('entity_id', $destinoId)->exists()) {
                $nombre = Entity::whereKey($destinoId)->value('name');
                return ['error' => "Este pre-embarque ya cargó en {$nombre}; si el tráiler volvió ahí, usa «Regresar»."];
            }

            ProduccionEmpaque::whereIn('id', $palletIds)->orderBy('id')->lockForUpdate()->get(['id']);

            $origen = Entity::whereKey($pre->empaqueActualId())->value('name');
            $destino = Entity::whereKey($destinoId)->value('name');

            // Lo cargado hasta ahora ya va en el tráiler: sale del cuarto frío.
            ProduccionEmpaque::whereIn('id', $palletIds)->update(['en_cuarto_frio' => false]);

            $linea = "Pasó de {$origen} a {$destino} el " . now()->format('d/m/Y H:i') . " ({$request->user()->name}).";
            if (!empty($validated['nota'])) {
                $linea .= " Nota: {$validated['nota']}";
            }

            $pre->update([
                'entity_actual_id' => $destinoId,
                'observaciones' => trim(($pre->observaciones ? $pre->observaciones . "\n" : '') . $linea),
            ]);

            return ['pre' => $pre, 'destino' => $destino];
        });

        if (isset($resultado['error'])) {
            return response()->json(['status' => 'error', 'message' => $resultado['error']], 422);
        }

        $pre = $resultado['pre'];

        return response()->json([
            'success' => true,
            'message' => "Pre-embarque {$pre->folio_pre_embarque} en camino a {$resultado['destino']}",
            'data' => $this->conEmpaques($pre),
        ]);
    }

    /**
     * Regresar el pre-embarque al empaque anterior (solo si aún no se escaneó nada en el actual).
     */
    public function regresar(PreEmbarqueEmpaque $preEmbarque)
    {
        $resultado = DB::transaction(function () use ($preEmbarque) {
            $pre = PreEmbarqueEmpaque::whereKey($preEmbarque->id)->lockForUpdate()->first();

            if ($pre->status !== 'abierto') {
                return ['error' => 'Este pre-embarque ya no está abierto'];
            }

            $anteriorId = $pre->empaqueAnteriorId();
            if ($anteriorId === null) {
                return ['error' => 'Este pre-embarque no viene de otro empaque.'];
            }

            $actualId = $pre->empaqueActualId();
            if ($pre->detalles()->where('entity_id', $actualId)->exists()) {
                $actual = Entity::whereKey($actualId)->value('name');
                return ['error' => "Ya se escanearon pallets en {$actual}; quítalos antes de regresar el pre-embarque."];
            }

            // Los pallets del empaque al que regresa vuelven a ser la parada actual
            // (un pallet ya embarcado nunca vuelve al cuarto frío).
            $palletIds = $pre->detalles()->where('entity_id', $anteriorId)->orderBy('produccion_id')->pluck('produccion_id');
            ProduccionEmpaque::whereIn('id', $palletIds)->orderBy('id')->lockForUpdate()->get(['id']);
            ProduccionEmpaque::whereIn('id', $palletIds)
                ->whereIn('status', self::STATUS_SIN_EMBARCAR)
                ->update(['en_cuarto_frio' => true]);

            $pre->update(['entity_actual_id' => $anteriorId]);

            return ['pre' => $pre, 'anterior' => Entity::whereKey($anteriorId)->value('name')];
        });

        if (isset($resultado['error'])) {
            return response()->json(['status' => 'error', 'message' => $resultado['error']], 422);
        }

        $pre = $resultado['pre'];

        return response()->json([
            'success' => true,
            'message' => "Pre-embarque {$pre->folio_pre_embarque} regresó a {$resultado['anterior']}",
            'data' => $this->conEmpaques($pre),
        ]);
    }

    /** Mensaje de error si el renglón se cargó en un empaque distinto al actual (ya va en el tráiler). */
    private function mensajeDeOtraParada(PreEmbarqueEmpaque $pre, $detalle): ?string
    {
        if ($detalle->entity_id === null || (int) $detalle->entity_id === $pre->empaqueActualId()) {
            return null;
        }

        $numero = ProduccionEmpaque::whereKey($detalle->produccion_id)->value('numero_pallet');
        $empaque = Entity::whereKey($detalle->entity_id)->value('name');

        return "El pallet {$numero} se cargó en {$empaque}; ya va en el tráiler y no se puede quitar ni mover aquí.";
    }

    /** Agrega `empaque_anterior` ({id, name} | null) usando los renglones ya cargados. */
    private function anexarEmpaqueAnterior(PreEmbarqueEmpaque $pre): void
    {
        $anteriorId = $pre->empaqueAnteriorId();
        $detalle = $anteriorId === null
            ? null
            : $pre->detalles->first(fn ($d) => (int) $d->entity_id === $anteriorId);

        $pre->setAttribute('empaque_anterior', $anteriorId === null ? null : [
            'id' => $anteriorId,
            'name' => $detalle?->entity?->name ?? Entity::whereKey($anteriorId)->value('name'),
        ]);
    }

    private function conEmpaques(PreEmbarqueEmpaque $pre): PreEmbarqueEmpaque
    {
        $pre->load(['entity:id,name', 'entityActual:id,name', 'detalles.entity:id,name']);
        $this->anexarEmpaqueAnterior($pre);

        return $pre;
    }
    /**
     * Cancelar/eliminar un pre-embarque.
     */
    public function destroy(PreEmbarqueEmpaque $preEmbarque)
    {
        $error = DB::transaction(function () use ($preEmbarque) {
            // Orden de candados: el pre-embarque primero, luego los pallets por id.
            $pre = PreEmbarqueEmpaque::whereKey($preEmbarque->id)->lockForUpdate()->first();

            if (!$pre) {
                return 'Este pre-embarque ya no existe';
            }
            if ($pre->status === 'completado') {
                return 'No se puede eliminar un pre-embarque ya completado';
            }

            // Solo vuelven al cuarto frío los pallets que «Continuar» sacó (paradas anteriores)
            // y que siguen sin embarcar. Los de la parada actual nunca salieron: no se tocan.
            $ids = $pre->detalles()
                ->where('entity_id', '<>', $pre->empaqueActualId())
                ->orderBy('produccion_id')
                ->pluck('produccion_id');

            if ($ids->isNotEmpty()) {
                ProduccionEmpaque::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
                ProduccionEmpaque::whereIn('id', $ids)
                    ->whereIn('status', self::STATUS_SIN_EMBARCAR)
                    ->update(['en_cuarto_frio' => true]);
            }

            $pre->detalles()->delete();
            $pre->delete();

            return null;
        });

        if ($error !== null) {
            return response()->json([
                'status' => 'error',
                'message' => $error,
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Pre-embarque eliminado correctamente',
        ]);
    }
}
