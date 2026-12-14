<?php

namespace App\Http\Controllers\Api\CRM;

use App\Events\CRM\ActividadUpdated;
use App\Events\CRM\CotizacionUpdated;
use App\Events\CRM\OportunidadUpdated;
use App\Models\CRM\CrmActividad;
use App\Models\CRM\CrmAgenda;
use App\Models\CRM\CrmCategoriaRechazo;
use App\Models\CRM\CrmCliente;
use App\Models\CRM\CrmConfiguracionComercial;
use App\Models\CRM\CrmOportunidad;
use App\Models\CRM\CrmProducto;
use App\Models\CRM\CrmProspecto;
use App\Services\CRM\AperturaOportunidadService;
use App\Services\CRM\CompraAntesService;
use App\Services\CRM\CorreccionGanada;
use App\Services\CRM\DashboardResumenService;
use App\Services\CRM\EmbudoService;
use App\Services\CRM\OportunidadProductosService;
use App\Services\CRM\RegresoEtapa;
use App\Services\CRM\VisibilidadCartera;
use App\Services\CRM\VisibilidadOportunidades;
use App\Support\CRM\IdiomaCrm;
use App\Support\CRM\RangoDashboard;
use App\Traits\CRM\FiltraPorEmpresa;
use App\Traits\CRM\VerificaPermisoSubmodulo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OportunidadController extends CrmBaseController
{
    use FiltraPorEmpresa;
    use VerificaPermisoSubmodulo;

    private const RELACIONES = CrmOportunidad::RELACIONES_API;
    private const PREFIJO_COBRO_RECHAZADO = 'Cobro rechazado: ';

    public function __construct(
        private readonly VisibilidadOportunidades $visibilidad,
        private readonly OportunidadProductosService $productos,
        private readonly AperturaOportunidadService $apertura,
        private readonly VisibilidadCartera $cartera,
    ) {}

    /** GET /crm/oportunidades */
    public function index(Request $request): JsonResponse
    {
        $empresaId = $this->getEmpresaId();
        abort_unless($empresaId, 403, IdiomaCrm::t('No se pudo determinar el contexto de empresa.'));
        $this->visibilidad->exigirVer($empresaId);

        $vendedorId = $this->visibilidad->vendedorVisible($empresaId, $request->integer('vendedor_id') ?: null);

        $query = CrmOportunidad::query()
            ->where('empresa_id', $empresaId)
            ->with(self::RELACIONES)
            ->when($request->etapa, fn ($q, $etapa) => $q->where('etapa', $etapa))
            ->when($vendedorId, fn ($q, $id) => $q->where('vendedor_id', $id))
            // Usados por la pestaña "Oportunidades" de la ficha de cliente y
            // de prospecto, para listar solo las de ese registro.
            ->when($request->cliente_id, fn ($q, $id) => $q->where('cliente_id', $id))
            ->when($request->prospecto_id, fn ($q, $id) => $q->where('prospecto_id', $id))
            // Buscador de Mi día: solo abiertas y por nombre (oportunidad, cliente o prospecto).
            ->when($request->boolean('abiertas'), fn ($q) => $q->activas())
            ->when($this->terminoDeBusqueda($request), function ($q, string $termino) {
                $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $termino).'%';
                // Agrupado: el OR no debe romper los demás filtros ni la visibilidad.
                $q->where(function ($sub) use ($like) {
                    $sub->whereRaw("crm_oportunidades.nombre LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("crm_oportunidades.folio LIKE ? ESCAPE '!'", [$like])
                        ->orWhereHas('cliente', fn ($c) => $c->whereRaw("nombre LIKE ? ESCAPE '!'", [$like]))
                        ->orWhereHas('prospecto', fn ($p) => $p->whereRaw("nombre LIKE ? ESCAPE '!'", [$like]));
                });
            })
            ->orderByDesc('created_at');

        $perPage = $this->perPage($request, 100);
        $paginated = $query->paginate($perPage);
        // Las cotizaciones ya vienen cargadas (RELACIONES): sin consulta por fila.
        $paginated->getCollection()->each->conMontoOrigen();

        return $this->jsonPaginated($paginated);
    }

    /** `search` del listado: solo texto (un arreglo se ignora), recortado a 100; en blanco no filtra. */
    private function terminoDeBusqueda(Request $request): ?string
    {
        $search = $request->query('search');
        if (! is_string($search)) {
            return null;
        }

        $termino = mb_substr(trim($search), 0, 100);

        return $termino === '' ? null : $termino;
    }

    /** GET /crm/oportunidades/resumen -- cifras de la cabecera del tablero (spec 2026-10-08 §6.4). */
    public function resumen(Request $request, EmbudoService $embudos, DashboardResumenService $metricas): JsonResponse
    {
        $empresaId = $this->getEmpresaId();
        abort_unless($empresaId, 403, IdiomaCrm::t('No se pudo determinar el contexto de empresa.'));
        $this->visibilidad->exigirVer($empresaId);

        $validated = $request->validate([
            'vendedor_id' => ['nullable', 'integer', $this->existeEnEmpresa('crm_vendedores', $empresaId)],
        ]);
        $vendedorId = $this->visibilidad->vendedorVisible($empresaId, isset($validated['vendedor_id']) ? (int) $validated['vendedor_id'] : null);

        $porEtapa = $embudos->pipeline($empresaId, $vendedorId);
        $mes = RangoDashboard::desdePeriodo('mes_actual');

        return $this->jsonSuccess([
            'abiertas' => array_sum(array_column($porEtapa, 'cantidad')),
            'monto' => round(array_sum(array_column($porEtapa, 'monto')), 2),
            'ponderado' => round(array_sum(array_column($porEtapa, 'ponderado')), 2),
            'porEtapa' => $porEtapa,
            'cerradasMes' => $metricas->cierres($empresaId, $vendedorId, $mes->inicio, $mes->fin)['total'],
            'tasaCierreMes' => [
                'actual' => $metricas->tasaCierre($empresaId, $vendedorId, $mes->inicio, $mes->fin),
                'anterior' => $metricas->tasaCierre($empresaId, $vendedorId, $mes->inicioAnterior, $mes->finAnterior),
            ],
        ]);
    }

    /** GET /crm/oportunidades/{oportunidad} */
    public function show(Request $request, CrmOportunidad $oportunidad): JsonResponse
    {
        $this->verificarEmpresa($oportunidad);
        $this->visibilidad->exigirVisible((int) $oportunidad->empresa_id, $oportunidad);
        $oportunidad->load(self::RELACIONES)->conMontoOrigen();

        return $this->jsonSuccess($oportunidad);
    }

    /** GET /crm/oportunidades/{oportunidad}/compro-antes — productos que el cliente compró antes. */
    public function compraAntes(Request $request, CrmOportunidad $oportunidad, CompraAntesService $servicio): JsonResponse
    {
        $this->verificarEmpresa($oportunidad);
        $this->visibilidad->exigirVisible((int) $oportunidad->empresa_id, $oportunidad);

        // Es historial de compras del cliente: fuera de la cartera no se enseña.
        $cliente = $oportunidad->cliente;
        if ($cliente && ! $this->cartera->esVisible($cliente)) {
            return $this->jsonSuccess([]);
        }

        return $this->jsonSuccess($servicio->para($oportunidad)->values());
    }

    /** POST /crm/oportunidades */
    public function store(Request $request): JsonResponse
    {
        $empresaId = $this->getEmpresaId();
        abort_unless($empresaId, 403, IdiomaCrm::t('No se pudo determinar el contexto de empresa.'));
        $this->exigirPermisoSubmodulo($empresaId, 'oportunidades', 'oportunidades', 'crear', 'No tienes permiso para crear oportunidades.');

        $conProductos = CrmConfiguracionComercial::productosEnOportunidad($empresaId);

        $validated = $request->validate([
            'prospecto_id' => ['nullable', 'integer', $this->existeEnEmpresa('crm_prospectos', $empresaId)],
            'cliente_id' => ['nullable', 'integer', $this->existeEnEmpresa('crm_clientes', $empresaId)],
            'vendedor_id' => ['required', 'integer', $this->existeEnEmpresa('crm_vendedores', $empresaId)],
            'nombre' => 'required|string|max:255',
            'monto_esperado' => ['nullable', 'numeric', 'min:0', 'max:'.CrmOportunidad::MONTO_MAXIMO],
            'probabilidad' => 'nullable|integer|min:0|max:100',
            'fecha_cierre_esperada' => 'nullable|date',
            'notas' => 'nullable|string',
            'tipo_producto' => $this->apertura->reglasTipoProducto($empresaId, $conProductos),
        ] + $this->reglasProductos($empresaId, $conProductos, 'required'), $this->mensajesMontoMaximo());

        // Asignarla a otro vendedor es decisión de gerencia (misma regla que
        // update): sin equipo solo al CrmVendedor activo propio.
        if (! $this->visibilidad->veAlEquipo($empresaId)) {
            $propio = $this->visibilidad->vendedorPropioId($empresaId);
            abort_unless($propio !== null, 403, IdiomaCrm::t(VisibilidadOportunidades::MENSAJE_SIN_VENDEDOR));
            abort_unless((int) $validated['vendedor_id'] === $propio, 403, IdiomaCrm::t('No puedes asignar la oportunidad a otro vendedor.'));
        }

        $error = $this->validarProspectoOCliente($validated);
        if ($error) {
            return $this->jsonError($error, 422);
        }

        if ($conProductos) {
            $this->exigirTotalDentroDeLimite($validated['productos']);
            $inactivo = $this->productoInactivoNuevo($empresaId, $validated['productos'], []);
            if ($inactivo) {
                return $this->jsonError(IdiomaCrm::t('El producto «:nombre» está inactivo.', ['nombre' => $inactivo]), 422);
            }
        }

        $lineas = $conProductos ? $validated['productos'] : null;
        unset($validated['productos']);
        if ($conProductos) {
            // El monto lo calcula el back a partir de las líneas.
            unset($validated['monto_esperado']);
        }
        $validated['empresa_id'] = $empresaId;

        $oportunidad = DB::transaction(function () use ($validated, $lineas) {
            $oportunidad = CrmOportunidad::create($validated);
            if ($lineas !== null) {
                $this->productos->reemplazar($oportunidad, $lineas);
            }

            return $oportunidad;
        });
        $oportunidad->load(self::RELACIONES)->conMontoOrigen();

        $this->difundir(new OportunidadUpdated('created', $oportunidad->toArray()));

        return $this->jsonSuccess($oportunidad, IdiomaCrm::t('Oportunidad creada correctamente'), 201);
    }

    /**
     * POST /crm/oportunidades/rapida -- abre una oportunidad para un cliente o
     * un prospecto con lo mínimo (spec 2026-10-30 §5.3). La regla de dueño y
     * de prospecto convertido vive en AperturaOportunidadService.
     */
    public function rapida(Request $request): JsonResponse
    {
        $empresaId = $this->getEmpresaId();
        abort_unless($empresaId, 403, IdiomaCrm::t('No se pudo determinar el contexto de empresa.'));
        $this->exigirPermisoSubmodulo($empresaId, 'oportunidades', 'oportunidades', 'crear', 'No tienes permiso para crear oportunidades.');

        $conProductos = CrmConfiguracionComercial::productosEnOportunidad($empresaId);

        $validated = $request->validate([
            'cliente_id' => ['nullable', 'integer', 'required_without:prospecto_id', 'prohibits:prospecto_id', $this->existeEnEmpresa('crm_clientes', $empresaId)->whereNull('deleted_at')],
            'prospecto_id' => ['nullable', 'integer', $this->existeEnEmpresa('crm_prospectos', $empresaId)->whereNull('deleted_at')],
            'vendedor_id' => ['nullable', 'integer'],
            'monto_esperado' => 'nullable|numeric|min:0|max:'.CrmOportunidad::MONTO_MAXIMO,
            'tipo_producto' => $this->apertura->reglasTipoProducto($empresaId, $conProductos),
        ], [
            'cliente_id.required_without' => IdiomaCrm::t('Elige un cliente o un prospecto.'),
            'cliente_id.prohibits' => IdiomaCrm::t('Elige un cliente o un prospecto, no los dos.'),
            'cliente_id.exists' => IdiomaCrm::t('El cliente no existe o fue eliminado.'),
            'prospecto_id.exists' => IdiomaCrm::t('El prospecto no existe o fue eliminado.'),
        ]);

        $entidad = isset($validated['cliente_id'])
            ? CrmCliente::where('empresa_id', $empresaId)->find($validated['cliente_id'])
            : CrmProspecto::where('empresa_id', $empresaId)->find($validated['prospecto_id']);
        // Red de seguridad: la validación ya excluye lo eliminado, pero una carrera no debe terminar en 500.
        abort_unless($entidad, 404, IdiomaCrm::t('El cliente o prospecto no existe o fue eliminado.'));

        $oportunidad = DB::transaction(fn () => $this->apertura->abrir(
            $empresaId,
            $entidad,
            $validated,
            isset($validated['vendedor_id']) ? (int) $validated['vendedor_id'] : null,
        ));
        $oportunidad->load(self::RELACIONES)->conMontoOrigen();

        $this->difundir(new OportunidadUpdated('created', $oportunidad->toArray()));

        return $this->jsonSuccess($oportunidad, IdiomaCrm::t('Oportunidad creada correctamente'), 201);
    }

    /** PUT /crm/oportunidades/{oportunidad} */
    public function update(Request $request, CrmOportunidad $oportunidad): JsonResponse
    {
        $this->verificarEmpresa($oportunidad);
        $this->exigirPermisoSubmodulo($this->getEmpresaId(), 'oportunidades', 'oportunidades', 'editar', 'No tienes permiso para editar oportunidades.');
        $empresaId = (int) $oportunidad->empresa_id;
        $this->visibilidad->exigirVisible($empresaId, $oportunidad, VisibilidadOportunidades::MENSAJE_MODIFICAR_AJENA);

        $conProductos = CrmConfiguracionComercial::productosEnOportunidad($empresaId);

        $validated = $request->validate([
            'prospecto_id' => ['sometimes', 'nullable', 'integer', $this->existeEnEmpresa('crm_prospectos', $empresaId)],
            'cliente_id' => ['sometimes', 'nullable', 'integer', $this->existeEnEmpresa('crm_clientes', $empresaId)],
            'vendedor_id' => ['sometimes', 'required', 'integer', $this->existeEnEmpresa('crm_vendedores', $empresaId)],
            'nombre' => 'sometimes|required|string|max:255',
            'monto_esperado' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:'.CrmOportunidad::MONTO_MAXIMO],
            'probabilidad' => 'sometimes|nullable|integer|min:0|max:100',
            'fecha_cierre_esperada' => 'sometimes|nullable|date',
            'notas' => 'sometimes|nullable|string',
            'tipo_producto' => $this->apertura->reglasTipoProducto($empresaId, $conProductos, $oportunidad),
        ] + $this->reglasProductos($empresaId, $conProductos, 'sometimes'), $this->mensajesMontoMaximo());
        $this->exigirTipoProductoNoVacio($empresaId, $conProductos, $oportunidad, $validated);

        $lineas = null;
        if ($conProductos) {
            // El monto lo calcula el back (o queda congelado/guardado): el que
            // mande el cliente se ignora siempre, traiga o no productos.
            unset($validated['monto_esperado']);
            if ($oportunidad->estaCerrada()) {
                if (array_key_exists('productos', $validated)) {
                    return $this->jsonError(IdiomaCrm::t('Esta oportunidad está cerrada; sus productos no se pueden cambiar.'), 422);
                }
            } elseif (array_key_exists('productos', $validated)) {
                $this->exigirTotalDentroDeLimite($validated['productos']);
                $actuales = $oportunidad->productos()->pluck('producto_id')->all();
                $inactivo = $this->productoInactivoNuevo($empresaId, $validated['productos'], $actuales);
                if ($inactivo) {
                    return $this->jsonError(IdiomaCrm::t('El producto «:nombre» está inactivo.', ['nombre' => $inactivo]), 422);
                }
                $lineas = $validated['productos'];
            }
        }
        unset($validated['productos']);

        if (! $conProductos && array_key_exists('monto_esperado', $validated)) {
            if (round((float) $validated['monto_esperado'], 2) === round((float) $oportunidad->monto_esperado, 2)) {
                // Mismo valor al centavo: no es un cambio, no se escribe.
                unset($validated['monto_esperado']);
            } else {
                $this->exigirMontoEditable($oportunidad);
            }
        }

        // Reasignar a otro vendedor es decisión de gerencia: sin equipo solo
        // se acepta el vendedor propio (el actual, porque solo edita las suyas).
        abort_if(
            array_key_exists('vendedor_id', $validated)
                && (int) $validated['vendedor_id'] !== (int) $oportunidad->vendedor_id
                && ! $this->visibilidad->veAlEquipo($empresaId),
            403,
            IdiomaCrm::t('No puedes asignar la oportunidad a otro vendedor.'),
        );

        if (array_key_exists('prospecto_id', $validated) || array_key_exists('cliente_id', $validated)) {
            $mezclado = [
                'prospecto_id' => $validated['prospecto_id'] ?? $oportunidad->prospecto_id,
                'cliente_id' => $validated['cliente_id'] ?? $oportunidad->cliente_id,
            ];
            $error = $this->validarProspectoOCliente($mezclado);
            if ($error) {
                return $this->jsonError($error, 422);
            }
        }

        $cambiaVendedor = array_key_exists('vendedor_id', $validated)
            && (int) $validated['vendedor_id'] !== (int) $oportunidad->vendedor_id;
        $eventosMovidos = new Collection;

        DB::transaction(function () use ($oportunidad, $validated, $lineas, $cambiaVendedor, &$eventosMovidos) {
            $oportunidad->update($validated);
            if ($lineas !== null) {
                $this->productos->reemplazar($oportunidad, $lineas);
            }
            if ($cambiaVendedor) {
                // Los eventos pendientes siguen a la oportunidad; los ya
                // completados se quedan con quien los hizo.
                $eventosMovidos = $this->eventosPendientesDe($oportunidad)->get();
                $eventosMovidos->each->update(['vendedor_id' => (int) $validated['vendedor_id']]);
            }
        });
        $oportunidad->load(self::RELACIONES)->conMontoOrigen();

        $this->difundir(new OportunidadUpdated('updated', $oportunidad->toArray()));
        $this->difundirEventos('updated', $eventosMovidos);

        return $this->jsonSuccess($oportunidad, IdiomaCrm::t('Oportunidad actualizada correctamente'));
    }

    /** DELETE /crm/oportunidades/{oportunidad} */
    public function destroy(Request $request, CrmOportunidad $oportunidad): JsonResponse
    {
        $this->verificarEmpresa($oportunidad);
        $this->exigirPermisoSubmodulo($this->getEmpresaId(), 'oportunidades', 'oportunidades', 'eliminar', 'No tienes permiso para eliminar oportunidades.');
        $this->visibilidad->exigirVisible((int) $oportunidad->empresa_id, $oportunidad, VisibilidadOportunidades::MENSAJE_MODIFICAR_AJENA);

        $data = $oportunidad->toArray();
        $oportunidad->delete();

        $this->difundir(new OportunidadUpdated('deleted', $data));

        return $this->jsonSuccess(null, IdiomaCrm::t('Oportunidad eliminada correctamente'));
    }

    /** Mensaje del 422 cuando monto_esperado no cabe en decimal(12,2). */
    private function mensajesMontoMaximo(): array
    {
        return ['monto_esperado.max' => IdiomaCrm::t('El monto es demasiado grande.')];
    }

    /**
     * Reglas de las líneas de producto. Con el interruptor de la empresa
     * encendido son obligatorias en store ('required') y opcionales en update
     * ('sometimes'); apagado se prohíben, para que nada cambie en las demás empresas.
     *
     * @return array<string, mixed>
     */
    private function reglasProductos(int $empresaId, bool $conProductos, string $presencia): array
    {
        if (! $conProductos) {
            return ['productos' => 'prohibited'];
        }

        return [
            'productos' => [$presencia, 'array', 'min:1'],
            'productos.*.producto_id' => ['required', 'integer', 'distinct', $this->existeEnEmpresa('crm_productos', $empresaId)],
            'productos.*.cantidad' => 'required|numeric|gt:0|max:99999999',
            'productos.*.precio_unitario' => 'required|numeric|min:0|max:9999999999.99',
        ];
    }

    /**
     * El total calculado debe caber en monto_esperado (decimal(12,2)); si no,
     * MySQL estricto daría 500 en lugar de un 422 claro.
     *
     * @param  array<int, array<string, mixed>>  $lineas
     */
    private function exigirTotalDentroDeLimite(array $lineas): void
    {
        if ($this->productos->monto($lineas) > CrmOportunidad::MONTO_MAXIMO) {
            throw ValidationException::withMessages([
                'productos' => IdiomaCrm::t('El total de la oportunidad excede el máximo permitido.'),
            ]);
        }
    }

    /**
     * El monto se edita a mano solo en oportunidades abiertas cuyo monto no
     * viene de una cotización (spec 2026-10-30 §7); si no, 422 en `monto_esperado`.
     */
    private function exigirMontoEditable(CrmOportunidad $oportunidad): void
    {
        if ($oportunidad->estaCerrada()) {
            throw ValidationException::withMessages([
                'monto_esperado' => IdiomaCrm::t('La oportunidad está cerrada; su monto ya no se puede cambiar.'),
            ]);
        }

        $cotizacion = $oportunidad->cotizacionDelMonto();
        if ($cotizacion !== null) {
            throw ValidationException::withMessages([
                'monto_esperado' => IdiomaCrm::t(
                    'El monto viene de la cotización :folio; para cambiarlo edita o crea una cotización.',
                    ['folio' => $cotizacion->folio],
                ),
            ]);
        }
    }

    /**
     * Nombre del primer producto inactivo que no estaba ya en las líneas
     * actuales de la oportunidad (un producto desactivado después de
     * agregarlo se conserva, pero no se agrega uno inactivo nuevo).
     *
     * @param  array<int, array<string, mixed>>  $lineas
     * @param  array<int, int|string>  $idsActuales
     */
    private function productoInactivoNuevo(int $empresaId, array $lineas, array $idsActuales): ?string
    {
        $ids = array_diff(
            array_map('intval', array_column($lineas, 'producto_id')),
            array_map('intval', $idsActuales),
        );
        if ($ids === []) {
            return null;
        }

        return CrmProducto::query()
            ->where('empresa_id', $empresaId)
            ->whereIn('id', $ids)
            ->where('activo', false)
            ->orderBy('id')
            ->value('nombre');
    }

    /** Exactamente uno de prospecto_id/cliente_id debe estar presente. */
    private function validarProspectoOCliente(array $datos): ?string
    {
        $tieneProspecto = ! empty($datos['prospecto_id'] ?? null);
        $tieneCliente = ! empty($datos['cliente_id'] ?? null);

        if ($tieneProspecto === $tieneCliente) {
            return IdiomaCrm::t('Debe indicar exactamente un prospecto o un cliente, no ambos ni ninguno.');
        }

        return null;
    }

    protected function verificarEmpresa(CrmOportunidad $oportunidad): void
    {
        $empresaId = $this->getEmpresaId();
        abort_unless($empresaId, 403, IdiomaCrm::t('No se pudo determinar el contexto de empresa.'));

        if ((int) $oportunidad->empresa_id !== (int) $empresaId) {
            abort(404, IdiomaCrm::t('Oportunidad no encontrada'));
        }
    }

    /** PATCH /crm/oportunidades/{oportunidad}/cambiar-etapa */
    public function cambiarEtapa(Request $request, CrmOportunidad $oportunidad): JsonResponse
    {
        $this->verificarEmpresa($oportunidad);

        // Con catálogo de rechazo (categorías activas con motivos activos) al
        // perder se elige un motivo del catálogo y el texto pasa a ser un
        // comentario opcional; sin catálogo el texto libre sigue siendo el motivo.
        $conCatalogo = $request->input('etapa') === 'cerrado_perdido'
            && CrmCategoriaRechazo::empresaTieneCatalogo((int) $oportunidad->empresa_id);

        $reglas = [
            'etapa' => 'required|in:prospecto,calificado,propuesta,negociacion,cerrado_ganado,cerrado_perdido',
            'motivo_perdida' => 'required_if:etapa,cerrado_perdido|nullable|string',
            'forzar' => 'sometimes|boolean',
        ];
        if ($conCatalogo) {
            $reglas = array_merge($reglas, $this->reglasMotivoDeCatalogo((int) $oportunidad->empresa_id));
        }

        $validated = $request->validate($reglas);

        $nuevaEtapa = $validated['etapa'];

        // Mover entre etapas y perder es editar (el vendedor puede perder un
        // trato); ganarlo a mano exige `cerrar`: lo tiene gerencia y, con la
        // cartera por vendedor encendida, también quien vende.
        if ($nuevaEtapa === 'cerrado_ganado') {
            $this->exigirPermisoSubmodulo($this->getEmpresaId(), 'oportunidades', 'oportunidades', 'cerrar', 'No tienes permiso para cerrar oportunidades.');
        } else {
            $this->exigirPermisoSubmodulo($this->getEmpresaId(), 'oportunidades', 'oportunidades', 'editar', 'No tienes permiso para editar oportunidades.');
        }

        $this->visibilidad->exigirVisible((int) $oportunidad->empresa_id, $oportunidad, VisibilidadOportunidades::MENSAJE_MODIFICAR_AJENA);

        // Terminal es terminal: una oportunidad ya cerrada (ganada o perdida)
        // no se reabre ni se mueve a la otra etapa terminal. "forzar" solo
        // sirve para saltarse el requisito de cotización aprobada al cerrar
        // como ganada desde una etapa activa — nunca para reabrir un cierre.
        if ($oportunidad->estaCerrada()) {
            return $this->jsonError(
                IdiomaCrm::t('Esta oportunidad ya está cerrada y su etapa no se puede volver a cambiar.'),
                422
            );
        }

        if (! $oportunidad->puedeAvanzarA($nuevaEtapa)) {
            return $this->jsonError(IdiomaCrm::t('No se puede regresar una oportunidad a una etapa anterior.'), 422);
        }

        if ($nuevaEtapa === 'cerrado_ganado' && ! ($validated['forzar'] ?? false)) {
            $tieneCotizacionAprobada = $oportunidad->cotizaciones()->where('estado', 'aprobado')->exists();
            if (! $tieneCotizacionAprobada) {
                return $this->jsonError(
                    IdiomaCrm::t('Esta oportunidad no tiene una cotización aprobada. Aprueba una cotización o fuerza el cierre manual con "forzar".'),
                    422
                );
            }
        }

        $oportunidad->etapa = $nuevaEtapa;
        if ($nuevaEtapa === 'cerrado_perdido') {
            $oportunidad->motivo_perdida = $validated['motivo_perdida'] ?? null;
            if ($conCatalogo) {
                $oportunidad->motivo_rechazo_id = $validated['motivo_rechazo_id'];
            }
            $oportunidad->fecha_cierre_real = now();
        } elseif ($nuevaEtapa === 'cerrado_ganado') {
            $oportunidad->fecha_cierre_real = now();
        }
        $eventosCerrados = new Collection;
        DB::transaction(function () use ($oportunidad, $nuevaEtapa, &$eventosCerrados) {
            $oportunidad->save();

            if ($nuevaEtapa === 'cerrado_perdido') {
                // Una perdida ya no tiene nada que hacer: sus eventos pendientes
                // se cierran solos, sin actividad ni siguiente paso.
                $eventosCerrados = $this->eventosPendientesDe($oportunidad)->get();
                $eventosCerrados->each->update(['completado' => true]);
            }
        });
        $oportunidad->load(self::RELACIONES)->conMontoOrigen();

        $this->difundir(new OportunidadUpdated('updated', $oportunidad->toArray()));
        $this->difundirEventos('completed', $eventosCerrados);

        return $this->jsonSuccess($oportunidad, IdiomaCrm::t('Etapa actualizada correctamente'));
    }

    /**
     * PATCH /crm/oportunidades/{oportunidad}/corregir-ganada -- la ganada que
     * nunca se vendió pasa a perdida (spec 2026-12-02 §6, solo con la cartera
     * por vendedor encendida). El cuerpo es el mismo que al perder.
     */
    public function corregirGanada(Request $request, CrmOportunidad $oportunidad, CorreccionGanada $correccion): JsonResponse
    {
        $this->verificarEmpresa($oportunidad);
        $empresaId = (int) $oportunidad->empresa_id;
        abort_unless(CrmConfiguracionComercial::clientesPorVendedor($empresaId), 404, IdiomaCrm::t('Oportunidad no encontrada'));
        $this->exigirPermisoSubmodulo($this->getEmpresaId(), 'oportunidades', 'oportunidades', 'cerrar', 'No tienes permiso para cerrar oportunidades.');
        $this->visibilidad->exigirVisible($empresaId, $oportunidad, VisibilidadOportunidades::MENSAJE_MODIFICAR_AJENA);

        $impedimento = CorreccionGanada::impedimento($oportunidad);
        if ($impedimento !== null) {
            return $this->jsonError($impedimento, 422);
        }

        $motivo = $request->validate(CrmCategoriaRechazo::empresaTieneCatalogo($empresaId)
            ? $this->reglasMotivoDeCatalogo($empresaId)
            : ['motivo_perdida' => 'required|string']);

        $eventos = $nota = null;
        $oportunidad = $correccion->corregir($oportunidad, $motivo, $request->user(), $eventos, $nota);
        $oportunidad->load(self::RELACIONES)->conMontoOrigen();

        $this->difundir(new OportunidadUpdated('updated', $oportunidad->toArray()));
        $this->difundirEventos('completed', $eventos);
        $nota->load(ActividadController::RELACIONES);
        $nota->entidad_tipo = 'oportunidad';
        $this->difundir(new ActividadUpdated('created', $nota->toArray()));

        return $this->jsonSuccess($oportunidad, IdiomaCrm::t('Etapa actualizada correctamente'));
    }

    /**
     * PATCH /crm/oportunidades/{oportunidad}/regresar-etapa -- corregir una
     * etapa equivocada, también reabrir una ganada o perdida (spec 2026-12-13,
     * solo con la cartera por vendedor encendida).
     */
    public function regresarEtapa(Request $request, CrmOportunidad $oportunidad, RegresoEtapa $regreso): JsonResponse
    {
        $this->verificarEmpresa($oportunidad);
        $empresaId = (int) $oportunidad->empresa_id;
        abort_unless(CrmConfiguracionComercial::clientesPorVendedor($empresaId), 404, IdiomaCrm::t('Oportunidad no encontrada'));
        // Deshacer una ganada pide lo mismo que ganarla.
        if ($oportunidad->etapa === 'cerrado_ganado') {
            $this->exigirPermisoSubmodulo($this->getEmpresaId(), 'oportunidades', 'oportunidades', 'cerrar', 'No tienes permiso para cerrar oportunidades.');
        } else {
            $this->exigirPermisoSubmodulo($this->getEmpresaId(), 'oportunidades', 'oportunidades', 'editar', 'No tienes permiso para editar oportunidades.');
        }
        $this->visibilidad->exigirVisible($empresaId, $oportunidad, VisibilidadOportunidades::MENSAJE_MODIFICAR_AJENA);

        $datos = $request->validate(
            [
                'etapa' => ['required', Rule::in(RegresoEtapa::DESTINOS)],
                'motivo' => 'required|string|max:1000',
            ],
            ['motivo.required' => IdiomaCrm::t('Escribe el motivo del cambio.')],
        );

        ['oportunidad' => $oportunidad, 'cotizaciones' => $cotizaciones, 'nota' => $nota]
            = $regreso->regresar($oportunidad, $datos['etapa'], $datos['motivo']);
        $oportunidad->load(self::RELACIONES)->conMontoOrigen();

        $this->difundir(new OportunidadUpdated('updated', $oportunidad->toArray()));
        foreach ($cotizaciones as $cotizacion) {
            $this->difundir(new CotizacionUpdated('updated', $cotizacion->toArray()));
        }
        $nota->load(ActividadController::RELACIONES);
        $nota->entidad_tipo = 'oportunidad';
        $this->difundir(new ActividadUpdated('created', $nota->toArray()));

        return $this->jsonSuccess($oportunidad, IdiomaCrm::t('Etapa actualizada correctamente'));
    }

    /**
     * Motivo de pérdida cuando la empresa tiene catálogo de rechazo: se elige
     * uno activo y el texto pasa a ser un comentario opcional.
     *
     * @return array<string, mixed>
     */
    private function reglasMotivoDeCatalogo(int $empresaId): array
    {
        return [
            'motivo_perdida' => 'nullable|string|max:1000',
            'motivo_rechazo_id' => [
                'required',
                'integer',
                Rule::exists('crm_motivos_rechazo', 'id')->where(fn ($q) => $q
                    ->where('activo', true)
                    ->whereIn('categoria_id', CrmCategoriaRechazo::query()
                        ->where('empresa_id', $empresaId)
                        ->where('activo', true)
                        ->select('id'))),
            ],
        ];
    }

    /**
     * PATCH /crm/oportunidades/{oportunidad}/cobro
     * Estado de cobro de una oportunidad ganada (spec 2026-10-30 §7). No toca
     * etapa, fecha de cierre ni monto; deja una actividad de sistema.
     */
    public function cobro(Request $request, CrmOportunidad $oportunidad): JsonResponse
    {
        $this->verificarEmpresa($oportunidad);
        $this->exigirPermisoSubmodulo($this->getEmpresaId(), 'oportunidades', 'oportunidades', 'cobro', 'No tienes permiso para cambiar el estado de cobro.');
        $this->visibilidad->exigirVisible((int) $oportunidad->empresa_id, $oportunidad, VisibilidadOportunidades::MENSAJE_MODIFICAR_AJENA);

        $validated = $request->validate([
            'estado' => ['required', Rule::in(CrmOportunidad::ESTADOS_COBRO)],
            'motivo' => ['required_if:estado,rechazada', 'nullable', 'string', 'max:1000'],
        ]);

        $estado = $validated['estado'];
        $motivo = trim((string) ($validated['motivo'] ?? ''));

        // Se relee la fila con bloqueo: dos clics o dos gerentes a la vez no duplican
        // la nota ni pisan quién y cuándo cambió el cobro (de ahí salen las comisiones).
        [$oportunidad, $actividad] = DB::transaction(function () use ($oportunidad, $estado, $motivo) {
            $fila = CrmOportunidad::whereKey($oportunidad->id)->lockForUpdate()->firstOrFail();

            if ($fila->etapa !== 'cerrado_ganado') {
                throw ValidationException::withMessages([
                    'estado' => IdiomaCrm::t('Solo las oportunidades ganadas tienen estado de cobro.'),
                ]);
            }

            if ($fila->estado_cobro === $estado && ($estado !== 'rechazada' || $this->ultimoMotivoDeRechazo($fila) === $motivo)) {
                // Sin cambio real: no se escribe ni se avisa a nadie.
                return [$fila, null];
            }

            $fila->update([
                'estado_cobro' => $estado,
                'cobro_actualizado_at' => now(),
                'cobro_actualizado_por' => Auth::id(),
            ]);

            return [$fila, CrmActividad::create([
                'empresa_id' => $fila->empresa_id,
                'tipo' => 'nota',
                'entidad_type' => CrmOportunidad::class,
                'entidad_id' => $fila->id,
                'vendedor_id' => $fila->vendedor_id,
                'descripcion' => match ($estado) {
                    'por_cobrar' => 'Cobro: Por cobrar',
                    'cobrada' => 'Cobro: Cobrada',
                    'rechazada' => self::PREFIJO_COBRO_RECHAZADO.$motivo,
                },
                'fecha_actividad' => now(),
                'fuente' => 'sistema',
            ])];
        });
        $oportunidad->load(self::RELACIONES)->conMontoOrigen();

        if ($actividad !== null) {
            $actividad->load(ActividadController::RELACIONES);
            $actividad->entidad_tipo = 'oportunidad';

            $this->difundir(new OportunidadUpdated('updated', $oportunidad->toArray()));
            $this->difundir(new ActividadUpdated('created', $actividad->toArray()));
        }

        return $this->jsonSuccess($oportunidad, IdiomaCrm::t('Estado de cobro actualizado correctamente'));
    }

    /** Motivo de la última nota «Cobro rechazado: …» de la oportunidad (el motivo solo vive en la nota). */
    private function ultimoMotivoDeRechazo(CrmOportunidad $oportunidad): ?string
    {
        $descripcion = CrmActividad::where('entidad_type', CrmOportunidad::class)
            ->where('entidad_id', $oportunidad->id)
            ->where('fuente', 'sistema')
            ->where('descripcion', 'like', self::PREFIJO_COBRO_RECHAZADO.'%')
            ->orderByDesc('id')
            ->value('descripcion');

        return $descripcion === null ? null : substr($descripcion, strlen(self::PREFIJO_COBRO_RECHAZADO));
    }

    /** Eventos de agenda aún pendientes ligados a la oportunidad (de cualquier vendedor). */
    private function eventosPendientesDe(CrmOportunidad $oportunidad): Builder
    {
        return CrmAgenda::pendientesDeOportunidad($oportunidad);
    }

    /**
     * Con tipo obligatorio, una edición no puede borrar el que ya tiene la
     * oportunidad (una vieja sin tipo sí se guarda sin él).
     *
     * @param  array<string, mixed>  $validated
     */
    private function exigirTipoProductoNoVacio(int $empresaId, bool $conProductos, CrmOportunidad $oportunidad, array $validated): void
    {
        if ($conProductos
            || ! array_key_exists('tipo_producto', $validated)
            || $validated['tipo_producto'] !== null
            || blank($oportunidad->tipo_producto)
            || CrmProducto::commoditiesDe($empresaId)->isEmpty()) {
            return;
        }

        throw ValidationException::withMessages([
            'tipo_producto' => IdiomaCrm::t('El tipo de producto es obligatorio.'),
        ]);
    }
}
