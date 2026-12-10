<?php

namespace App\Http\Controllers\Api\CRM;

use App\Events\CRM\AgendaUpdated;
use App\Events\CRM\ContactoUpdated;
use App\Events\CRM\OportunidadUpdated;
use App\Events\CRM\ProspectoUpdated;
use App\Events\CRM\VendedorAsignado;
use App\Models\CRM\CrmActividad;
use App\Models\CRM\CrmCliente;
use App\Models\CRM\CrmContacto;
use App\Models\CRM\CrmOportunidad;
use App\Models\CRM\CrmProspecto;
use App\Models\CRM\CrmVendedor;
use App\Services\CRM\SeguimientoService;
use App\Services\CRM\TraspasoCartera;
use App\Support\CRM\ParaElegirCartera;
use App\Services\CRM\VendedorActualService;
use App\Services\CRM\VisibilidadCartera;
use App\Services\CRM\VisibilidadOportunidades;
use App\Support\CRM\IdiomaCrm;
use App\Traits\CRM\FiltraPorEmpresa;
use App\Traits\CRM\VerificaPermisoSubmodulo;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ProspectoController extends CrmBaseController
{
    use FiltraPorEmpresa;
    use VerificaPermisoSubmodulo;

    public const RELACIONES = [
        'vendedor:id,nombre,email',
        'region:id,nombre',
        'zona:id,nombre',
        'bodega:id,nombre',
    ];

    public function __construct(
        private readonly SeguimientoService $seguimientos,
        private readonly VendedorActualService $vendedores,
        private readonly VisibilidadOportunidades $visibilidad,
        private readonly VisibilidadCartera $cartera,
        private readonly TraspasoCartera $traspaso,
    ) {}

    /**
     * GET /crm/prospectos
     * Listado paginado con búsqueda y filtros.
     */
    public function index(Request $request): JsonResponse
    {
        $empresaId = $this->getEmpresaId();
        abort_unless($empresaId, 403, IdiomaCrm::t('No se pudo determinar el contexto de empresa.'));

        $query = CrmProspecto::query()
            ->where('empresa_id', $empresaId)
            ->with(self::RELACIONES);

        // Cartera por vendedor: los filtros de abajo solo acotan dentro de lo visible.
        // Con `elegir=1` (buscador de captura, spec 2026-12-10 §1) trae todos los de la
        // empresa, aunque sean de otro vendedor, con lo mínimo para elegir.
        $elegir = $request->boolean('elegir');
        if (! $elegir) {
            $this->cartera->alcance((int) $empresaId, 'prospecto')->aplicar($query);
        }

        // Búsqueda por nombre / email / rfc
        $query->when($request->filled('search'), function ($q) use ($request) {
            $search = $request->string('search');
            $q->where(function ($sub) use ($search) {
                $sub->where('nombre', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('rfc', 'like', "%{$search}%");
            });
        });

        // Filtros
        $query->when($request->filled('vendedor_id'), fn ($q) => $q->where('vendedor_id', $request->integer('vendedor_id')));
        $query->when($request->filled('region_id'),   fn ($q) => $q->where('region_id',   $request->integer('region_id')));
        $query->when($request->filled('estatus'),     fn ($q) => $q->where('estatus',     $request->string('estatus')));

        // Solo prospectos activos (excluye descartados) si se pide
        $query->when($request->boolean('activos'), fn ($q) => $q->activos());

        $query->orderByDesc('created_at');
        if ($elegir) {
            return $this->jsonPaginated(ParaElegirCartera::paginar($query, $this->perPage($request, 20)));
        }

        $paginated = $query->paginate($this->perPage($request, 20));

        return $this->jsonPaginated($paginated);
    }

    /**
     * GET /crm/prospectos/{prospecto}
     */
    public function show(CrmProspecto $prospecto): JsonResponse
    {
        $this->verificarEmpresa($prospecto);
        $this->cartera->exigirVisible($prospecto);
        // Solo las oportunidades que el usuario puede ver (sin
        // oportunidades.ver, ninguna; sin equipo, las de su vendedor).
        $alcance = $this->visibilidad->alcance((int) $prospecto->empresa_id);

        $prospecto->load(array_merge(self::RELACIONES, [
            'contactos',
            'oportunidades' => fn ($q) => $alcance->aplicar($q)->orderByDesc('created_at'),
            'oportunidades.vendedor:id,nombre',
        ]));

        return $this->jsonSuccess($prospecto);
    }

    /**
     * POST /crm/prospectos
     */
    public function store(Request $request): JsonResponse
    {
        $empresaId = $this->getEmpresaId();
        abort_unless($empresaId, 403, IdiomaCrm::t('No se pudo determinar el contexto de empresa.'));
        $this->exigirPermisoSubmodulo($empresaId, 'prospectos', 'prospectos', 'crear', 'No tienes permiso para crear prospectos.');

        $validated = $request->validate([
            'nombre'      => 'required|string|max:255',
            'rfc'         => 'nullable|string|max:20',
            'email'       => [
                'nullable', 'email', 'max:255',
                Rule::unique('crm_prospectos', 'email')
                    ->where(fn ($q) => $q->where('empresa_id', $empresaId))
                    ->whereNull('deleted_at'),
            ],
            'telefono'    => 'nullable|string|max:50',
            'estatus'     => 'nullable|in:nuevo,contactado,calificado,descartado',
            'vendedor_id' => ['nullable', 'integer', $this->existeEnEmpresa('crm_vendedores', $empresaId)],
            'region_id'   => 'nullable|exists:crm_regiones,id',
            'zona_id'     => 'nullable|exists:crm_zonas,id',
            'bodega_id'   => 'nullable|exists:crm_bodegas,id',
            'notas'       => 'nullable|string',
            'giro'        => 'nullable|string|max:150',
            'sitio_web'   => 'nullable|string|max:255',
            'ciudad'      => 'nullable|string|max:100',
            'estado'      => 'nullable|string|max:100',
        ]);

        $validated['empresa_id'] = $empresaId;
        $validated['estatus'] ??= 'nuevo';
        if ($propio = $this->cartera->vendedorForzado((int) $empresaId, 'prospecto')) {
            $validated['vendedor_id'] = $propio;
        }

        $prospecto = CrmProspecto::create($validated);
        $prospecto->load(self::RELACIONES);

        $this->difundir(new ProspectoUpdated('created', $prospecto->toArray()));

        return $this->jsonSuccess($prospecto, IdiomaCrm::t('Prospecto creado exitosamente'), 201);
    }

    /**
     * POST /crm/prospectos/rapido
     * Captura rápida (CRM fase 2): solo el nombre es obligatorio, se asigna
     * al vendedor del usuario y opcionalmente programa el primer contacto.
     */
    public function storeRapido(Request $request): JsonResponse
    {
        $empresaId = $this->getEmpresaId();
        abort_unless($empresaId, 403, IdiomaCrm::t('No se pudo determinar el contexto de empresa.'));
        $this->exigirPermisoSubmodulo($empresaId, 'prospectos', 'prospectos', 'crear', 'No tienes permiso para crear prospectos.');

        $validated = $request->validate(array_merge([
            'nombre' => 'required|string|max:255',
            'telefono' => 'nullable|string|max:50',
            'email' => [
                'nullable', 'email', 'max:255',
                Rule::unique('crm_prospectos', 'email')
                    ->where(fn ($q) => $q->where('empresa_id', $empresaId))
                    ->whereNull('deleted_at'),
            ],
            'notas' => 'nullable|string|max:2000',
            'vendedor_id' => 'nullable|integer',
            'giro' => 'nullable|string|max:150',
            'ciudad' => 'nullable|string|max:100',
            'estado' => 'nullable|string|max:100',
            'contacto' => 'nullable|array',
            'contacto.nombre' => 'required_with:contacto|string|max:255',
            'contacto.cargo' => 'nullable|string|max:255',
            'contacto.email' => 'nullable|email|max:255',
            'contacto.telefono' => 'nullable|string|max:50',
        ], $this->seguimientos->reglasSiguiente('primer_contacto', $empresaId)), array_merge(
            ['email.unique' => IdiomaCrm::t('Ya existe un prospecto con este correo.')],
            $this->seguimientos->mensajesSiguiente('primer_contacto'),
        ));

        $primerContacto = $validated['primer_contacto'] ?? null;
        if (! empty($primerContacto)) {
            $this->exigirPermisoSubmodulo($empresaId, 'agenda', 'agenda', 'crear', 'No tienes permiso para programar eventos de agenda.');
        }

        // Quien no asigna prospectos captura siempre a su nombre: lo que mande
        // el cuerpo no cuenta (resolver con null = su ficha activa o el 422).
        $solicitado = $this->cartera->veTodos((int) $empresaId, 'prospecto') && isset($validated['vendedor_id'])
            ? (int) $validated['vendedor_id']
            : null;
        $vendedor = $this->vendedores->resolver($empresaId, $request->user(), $solicitado);

        // Un `{}` llega como [] y equivale a no mandar contacto.
        $datosContacto = ($validated['contacto'] ?? null) ?: null;

        [$prospecto, $evento, $contacto] = DB::transaction(function () use ($empresaId, $validated, $vendedor, $primerContacto, $datosContacto) {
            $prospecto = CrmProspecto::create([
                'empresa_id' => $empresaId,
                'nombre' => $validated['nombre'],
                'telefono' => $validated['telefono'] ?? null,
                'email' => $validated['email'] ?? null,
                'notas' => $validated['notas'] ?? null,
                'giro' => $validated['giro'] ?? null,
                'ciudad' => $validated['ciudad'] ?? null,
                'estado' => $validated['estado'] ?? null,
                'estatus' => 'nuevo',
                'vendedor_id' => $vendedor->id,
            ]);

            // El contacto es opcional; al ser el primero de la empresa, es el principal.
            $contacto = $datosContacto === null ? null : CrmContacto::create([
                'empresa_id' => $empresaId,
                'entidad_type' => CrmProspecto::class,
                'entidad_id' => $prospecto->id,
                'nombre' => $datosContacto['nombre'],
                'cargo' => $datosContacto['cargo'] ?? null,
                'email' => $datosContacto['email'] ?? null,
                'telefono' => $datosContacto['telefono'] ?? null,
                'es_principal' => true,
            ]);

            $evento = empty($primerContacto)
                ? null
                : $this->seguimientos->programar(
                    $empresaId,
                    $vendedor->id,
                    $prospecto,
                    $primerContacto + ['contacto_id' => $contacto?->id],
                );

            return [$prospecto, $evento, $contacto];
        });

        $prospecto->load([...self::RELACIONES, 'contactos']);
        $this->difundir(new ProspectoUpdated('created', $prospecto->toArray()));
        $this->difundirContactoCreado($contacto);
        if ($evento) {
            $this->difundir(new AgendaUpdated('created', $evento->load(['vendedor:id,nombre', 'etiqueta:id,nombre', 'contacto:id,nombre,cargo'])->toArray()));
        }

        return $this->jsonSuccess(['prospecto' => $prospecto, 'evento' => $evento], IdiomaCrm::t('Prospecto creado exitosamente'), 201);
    }

    /**
     * PUT /crm/prospectos/{prospecto}
     */
    public function update(Request $request, CrmProspecto $prospecto): JsonResponse
    {
        $this->verificarEmpresa($prospecto);
        $this->cartera->exigirVisible($prospecto);
        $this->exigirPermisoSubmodulo($this->getEmpresaId(), 'prospectos', 'prospectos', 'editar', 'No tienes permiso para editar prospectos.');

        $validated = $request->validate([
            'nombre'      => 'sometimes|string|max:255',
            'rfc'         => 'nullable|string|max:20',
            'email'       => [
                'nullable', 'email', 'max:255',
                Rule::unique('crm_prospectos', 'email')
                    ->ignore($prospecto->id)
                    ->where(fn ($q) => $q->where('empresa_id', $prospecto->empresa_id))
                    ->whereNull('deleted_at'),
            ],
            'telefono'    => 'nullable|string|max:50',
            'estatus'     => 'sometimes|in:nuevo,contactado,calificado,descartado',
            'vendedor_id' => ['nullable', 'integer', $this->existeEnEmpresa('crm_vendedores', (int) $prospecto->empresa_id)],
            'region_id'   => 'nullable|exists:crm_regiones,id',
            'zona_id'     => 'nullable|exists:crm_zonas,id',
            'bodega_id'   => 'nullable|exists:crm_bodegas,id',
            'notas'       => 'nullable|string',
            'giro'        => 'nullable|string|max:150',
            'sitio_web'   => 'nullable|string|max:255',
            'ciudad'      => 'nullable|string|max:100',
            'estado'      => 'nullable|string|max:100',
        ]);

        $this->cartera->exigirMismoVendedor($prospecto, $validated);

        $movidas = new Collection;
        $eventos = new Collection;
        DB::transaction(function () use ($request, $prospecto, $validated, $eventos, &$movidas) {
            $prospecto->update($validated);
            // Solo si de verdad cambia a otro vendedor; quitarlo no mueve nada.
            if ($prospecto->wasChanged('vendedor_id') && $prospecto->vendedor_id !== null
                && $this->cartera->activa((int) $prospecto->empresa_id)) {
                $nuevo = CrmVendedor::findOrFail($prospecto->vendedor_id);
                $movidas = $this->traspaso->moverAbiertas($prospecto, TraspasoCartera::vendedorAnterior($prospecto), $nuevo, (int) $request->user()->id, $eventos);
            }
        });
        $prospecto->load(self::RELACIONES);

        $this->difundir(new ProspectoUpdated('updated', $prospecto->toArray()));
        $this->difundirTraspaso($movidas, $eventos);

        return $this->jsonSuccess($prospecto, IdiomaCrm::t('Prospecto actualizado exitosamente'));
    }

    /**
     * DELETE /crm/prospectos/{prospecto}
     */
    public function destroy(CrmProspecto $prospecto): JsonResponse
    {
        $this->verificarEmpresa($prospecto);
        $this->cartera->exigirVisible($prospecto);
        $this->exigirPermisoSubmodulo($this->getEmpresaId(), 'prospectos', 'prospectos', 'eliminar', 'No tienes permiso para eliminar prospectos.');

        // Soft-delete impide perder trazabilidad; la validación de dependencias
        // (oportunidades abiertas) puede activarse cuando se implemente en E4.
        $data = $prospecto->toArray();
        $prospecto->delete();

        $this->difundir(new ProspectoUpdated('deleted', $data));

        return $this->jsonSuccess(null, IdiomaCrm::t('Prospecto eliminado exitosamente'));
    }

    /**
     * POST /crm/prospectos/{prospecto}/convertir-cliente
     * Crea un CrmCliente heredando vendedor, región y datos base. Con la cartera
     * repartida, quien no asigna clientes lo crea a su propio nombre.
     */
    public function convertirCliente(CrmProspecto $prospecto): JsonResponse
    {
        $this->verificarEmpresa($prospecto);
        $this->cartera->exigirVisible($prospecto);
        // Convertir crea un cliente: se exige el permiso de crear clientes.
        $this->exigirPermisoSubmodulo($this->getEmpresaId(), 'clientes', 'clientes', 'crear', 'No tienes permiso para convertir prospectos en clientes.');

        $vendedorId = $this->cartera->vendedorForzado((int) $prospecto->empresa_id, 'cliente') ?? $prospecto->vendedor_id;
        $movidas = new Collection;
        $contactosMovidos = new Collection;

        $cliente = DB::transaction(function () use ($prospecto, $vendedorId, &$movidas, &$contactosMovidos) {
            $cliente = CrmCliente::create([
                'empresa_id'   => $prospecto->empresa_id,
                'prospecto_id' => $prospecto->id,
                'nombre'       => $prospecto->nombre,
                'rfc'          => $prospecto->rfc,
                'email'        => $prospecto->email,
                'telefono'     => $prospecto->telefono,
                'estatus'      => 'activo',
                'vendedor_id'  => $vendedorId,
                'region_id'    => $prospecto->region_id,
                'notas'        => $prospecto->notas,
                'giro'         => $prospecto->giro,
                'sitio_web'    => $prospecto->sitio_web,
                'ciudad'       => $prospecto->ciudad,
                'estado'       => $prospecto->estado,
            ]);

            // Los contactos de la empresa pasan al cliente. Las actividades y
            // eventos viejos conservan su contacto_id: el contacto es el mismo.
            $contactosMovidos = CrmContacto::query()
                ->where('empresa_id', $prospecto->empresa_id)
                ->where('entidad_type', CrmProspecto::class)
                ->where('entidad_id', $prospecto->id)
                ->get();
            $contactosMovidos->each->update(['entidad_type' => CrmCliente::class, 'entidad_id' => $cliente->id]);

            // Marca el prospecto como calificado (no descartar por trazabilidad)
            $prospecto->update(['estatus' => 'calificado']);

            // Actividad de auditoría
            CrmActividad::create([
                'empresa_id'      => $prospecto->empresa_id,
                'tipo'            => 'nota',
                'entidad_type'    => CrmCliente::class,
                'entidad_id'      => $cliente->id,
                'vendedor_id'     => $vendedorId,
                'descripcion'     => "Cliente creado a partir del prospecto #{$prospecto->id}: {$prospecto->nombre}",
                'fecha_actividad' => now(),
                'fuente'          => 'sistema',
            ]);

            // Las oportunidades abiertas y ganadas siguen al cliente (el modelo solo
            // admite prospecto O cliente, así que el par cambia junto). Las perdidas
            // se quedan en el prospecto como historia.
            $movidas = CrmOportunidad::query()
                ->where('empresa_id', $prospecto->empresa_id)
                ->where('prospecto_id', $prospecto->id)
                ->where('etapa', '!=', 'cerrado_perdido')
                ->get();
            $movidas->each->update(['cliente_id' => $cliente->id, 'prospecto_id' => null]);

            $cliente->load(['vendedor:id,nombre', 'region:id,nombre', 'prospecto:id,nombre']);

            return $cliente;
        });

        $this->difundir(new ProspectoUpdated('updated', $prospecto->fresh()->toArray()));

        foreach ($contactosMovidos as $contactoMovido) {
            $contactoMovido->entidad_tipo = 'cliente';
            $this->difundir(new ContactoUpdated('updated', $contactoMovido->toArray()));
        }

        $movidas->load(CrmOportunidad::RELACIONES_API)->each->conMontoOrigen();
        foreach ($movidas as $oportunidad) {
            $this->difundir(new OportunidadUpdated('updated', $oportunidad->toArray()));
        }

        return $this->jsonSuccess($cliente, IdiomaCrm::t('Prospecto convertido a cliente exitosamente'), 201);
    }

    /**
     * PATCH /crm/prospectos/{prospecto}/asignar-vendedor
     * (E2.6) Reasigna vendedor + genera actividad nota + broadcast.
     */
    public function asignarVendedor(Request $request, CrmProspecto $prospecto): JsonResponse
    {
        $this->verificarEmpresa($prospecto);
        $this->cartera->exigirVisible($prospecto);
        $this->exigirPermisoSubmodulo($this->getEmpresaId(), 'prospectos', 'prospectos', 'asignar_vendedor', 'No tienes permiso para asignar vendedor a prospectos.');

        $validated = $request->validate([
            'vendedor_id' => [
                'required',
                Rule::exists('crm_vendedores', 'id')->where(fn ($q) => $q->where('empresa_id', $prospecto->empresa_id)),
            ],
        ]);

        $movidas = new Collection;
        $eventos = new Collection;
        DB::transaction(function () use ($request, $prospecto, $validated, $eventos, &$movidas) {
            $prospecto->update(['vendedor_id' => $validated['vendedor_id']]);
            $prospecto->load(self::RELACIONES);

            CrmActividad::create([
                'empresa_id'      => $prospecto->empresa_id,
                'tipo'            => 'nota',
                'entidad_type'    => CrmProspecto::class,
                'entidad_id'      => $prospecto->id,
                'vendedor_id'     => $prospecto->vendedor_id,
                'descripcion'     => "Vendedor asignado: {$prospecto->vendedor?->nombre}",
                'fecha_actividad' => now(),
                'fuente'          => 'sistema',
            ]);

            if ($this->cartera->activa((int) $prospecto->empresa_id)) {
                $movidas = $this->traspaso->moverAbiertas($prospecto, TraspasoCartera::vendedorAnterior($prospecto), $prospecto->vendedor, (int) $request->user()->id, $eventos);
            }
        });

        $this->difundir(new ProspectoUpdated('updated', $prospecto->toArray()));
        $this->difundirTraspaso($movidas, $eventos);

        $this->difundir(new VendedorAsignado(
            (int) $prospecto->empresa_id,
            'prospecto',
            (int) $prospecto->id,
            $prospecto->vendedor?->nombre,
            $request->user()?->name,
        ));

        return $this->jsonSuccess($prospecto, IdiomaCrm::t('Vendedor asignado exitosamente'));
    }

    /**
     * Verifica que el prospecto pertenezca a la empresa del contexto.
     */
    private function verificarEmpresa(CrmProspecto $prospecto): void
    {
        $empresaId = $this->getEmpresaId();
        abort_unless($empresaId && $prospecto->empresa_id === $empresaId, 404);
    }
}
