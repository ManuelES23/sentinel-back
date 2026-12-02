<?php

namespace App\Services\CRM;

use App\Exceptions\CRM\VendedorNoVinculadoException;
use App\Models\CRM\CrmCliente;
use App\Models\CRM\CrmConfiguracionComercial;
use App\Models\CRM\CrmContacto;
use App\Models\CRM\CrmProspecto;
use App\Support\CRM\AlcanceCartera;
use App\Support\CRM\IdiomaCrm;
use App\Traits\CRM\VerificaPermisoSubmodulo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Regla única de visibilidad de la cartera (clientes y prospectos) del CRM,
 * spec 2026-12-02 §2 y §3.
 *
 * - Solo aplica con el interruptor `clientes_por_vendedor` de la empresa;
 *   apagado, todo se ve como siempre.
 * - Quien tiene `{clientes|prospectos}.asignar_vendedor` ve todo ese submódulo.
 * - Los demás, solo lo de su CrmVendedor ACTIVO; sin ficha, nada.
 * - Lo que queda fuera responde 404, como si no existiera.
 * - Lo que cuelga de un cliente o prospecto (contactos, actividades, agenda,
 *   llamadas de Dialpad) sigue a su dueño: limitarPorEntidad/registroVisible.
 *   Las oportunidades NO: las gobierna VisibilidadOportunidades.
 *
 * `$tipo` es 'cliente' o 'prospecto'.
 */
class VisibilidadCartera
{
    use VerificaPermisoSubmodulo;

    private const CLASES = ['cliente' => CrmCliente::class, 'prospecto' => CrmProspecto::class];

    public function __construct(private readonly VendedorActualService $vendedores) {}

    /** Si la empresa reparte la cartera por vendedor. */
    public function activa(int $empresaId): bool
    {
        // Sin contexto de empresa (id 0) no hay configuración que leer ni crear.
        return $empresaId > 0 && CrmConfiguracionComercial::clientesPorVendedor($empresaId);
    }

    public function veTodos(int $empresaId, string $tipo): bool
    {
        $submodulo = match ($tipo) {
            'cliente' => 'clientes',
            'prospecto' => 'prospectos',
        };

        return ! $this->activa($empresaId)
            || $this->tienePermisoSubmodulo($empresaId, $submodulo, $submodulo, 'asignar_vendedor');
    }

    /**
     * Vendedor obligado de lo que el usuario da de alta (spec §4): quien no
     * asigna ese submódulo solo crea en su propia ficha activa, sin importar lo
     * que mande la petición. Null = sin obligación (interruptor apagado o quien
     * asigna): vale lo pedido.
     *
     * @throws VendedorNoVinculadoException si está obligado y no tiene ficha activa.
     */
    public function vendedorForzado(int $empresaId, string $tipo): ?int
    {
        if ($this->veTodos($empresaId, $tipo)) {
            return null;
        }

        $propio = $this->vendedores->vendedorDelUsuario($empresaId, (int) Auth::id());
        if (! $propio) {
            throw new VendedorNoVinculadoException;
        }

        return (int) $propio->id;
    }

    /**
     * Para la edición: 403 si quien no asigna manda un `vendedor_id` distinto
     * del que ya tiene el cliente o prospecto. Sin el campo, o igual, pasa.
     *
     * @param  CrmCliente|CrmProspecto  $entidad
     * @param  array<string, mixed>  $datos  ya validados
     */
    public function exigirMismoVendedor(Model $entidad, array $datos): void
    {
        if (! array_key_exists('vendedor_id', $datos)) {
            return;
        }

        $comoId = fn (mixed $valor): ?int => $valor === null ? null : (int) $valor;
        $tipo = $entidad instanceof CrmCliente ? 'cliente' : 'prospecto';

        abort_unless(
            $comoId($datos['vendedor_id']) === $comoId($entidad->vendedor_id)
                || $this->veTodos((int) $entidad->empresa_id, $tipo),
            403,
            IdiomaCrm::t('Solo quien asigna vendedores puede cambiar el vendedor.'),
        );
    }

    /** Sin abortar: para filtrar listados y búsquedas. */
    public function alcance(int $empresaId, string $tipo): AlcanceCartera
    {
        if ($this->veTodos($empresaId, $tipo)) {
            return new AlcanceCartera($empresaId, true, null);
        }

        $propio = $this->vendedores->vendedorDelUsuario($empresaId, (int) Auth::id());

        return new AlcanceCartera($empresaId, false, $propio ? (int) $propio->id : null);
    }

    /** Solo restringe clientes y prospectos; cualquier otro modelo es visible. */
    public function esVisible(Model $entidad): bool
    {
        $tipo = match (true) {
            $entidad instanceof CrmCliente => 'cliente',
            $entidad instanceof CrmProspecto => 'prospecto',
            default => null,
        };

        if ($tipo === null) {
            return true;
        }

        $entidad = $this->conSusDuenos($entidad);

        return $entidad !== null && $this->alcance((int) $entidad->empresa_id, $tipo)->incluye($entidad);
    }

    /**
     * Sin `empresa_id` o `vendedor_id` cargados (p. ej. `:id,nombre`) no se
     * puede decidir, y suponerlos dejaría pasar lo ajeno: se releen. Null si
     * el registro no se encuentra.
     */
    private function conSusDuenos(Model $entidad): ?Model
    {
        $cargados = $entidad->getAttributes();
        if (array_key_exists('empresa_id', $cargados) && array_key_exists('vendedor_id', $cargados)) {
            return $entidad;
        }

        return $entidad->newQueryWithoutScopes()
            ->select(['id', 'empresa_id', 'vendedor_id'])
            ->find($entidad->getKey());
    }

    /**
     * Para las rutas que reciben `tipo` + `id`: 404 si es un cliente o
     * prospecto que el usuario no puede ver, exista o no. Con otro tipo, con el
     * interruptor apagado o para quien asigna no hace nada.
     */
    public function exigirEntidad(int $empresaId, ?string $tipo, mixed $id): void
    {
        $clase = self::CLASES[$tipo] ?? null;
        if ($clase === null || $this->veTodos($empresaId, $tipo)) {
            return;
        }

        $visible = $this->alcance($empresaId, $tipo)
            ->aplicar($clase::withTrashed()->where('empresa_id', $empresaId)->whereKey((int) $id))
            ->exists();

        abort_unless($visible, 404, $this->mensajeNoEncontrado($clase));
    }

    /**
     * Limita una consulta de registros con dueño polimórfico (`entidad_type` +
     * `entidad_id`: contactos, actividades, agenda): quita los de clientes y
     * prospectos fuera de la cartera y los ligados a un contacto de ellos
     * (llamadas de Dialpad). Los de otros dueños y los que no tienen, igual.
     */
    public function limitarPorEntidad(Builder $query, int $empresaId): Builder
    {
        $restringidos = $this->alcancesRestringidos($empresaId);

        return $restringidos === [] ? $query : $this->quitarFueraDeCartera($query, $empresaId, $restringidos);
    }

    /** @param  array<class-string, AlcanceCartera>  $restringidos */
    private function quitarFueraDeCartera(Builder $query, int $empresaId, array $restringidos): Builder
    {
        $tipo = $query->getModel()->qualifyColumn('entidad_type');
        $id = $query->getModel()->qualifyColumn('entidad_id');
        $quitarFuera = fn (string $clase, Builder $visibles) => $query->where(fn ($w) => $w
            ->whereNull($tipo)
            ->orWhere($tipo, '!=', $clase)
            ->orWhereIn($id, $visibles));

        foreach ($restringidos as $clase => $alcance) {
            $quitarFuera($clase, $alcance->aplicar($clase::withTrashed()->where('empresa_id', $empresaId)->select('id')));
        }

        if (! $query->getModel() instanceof CrmContacto) {
            $quitarFuera(CrmContacto::class, $this->quitarFueraDeCartera(
                CrmContacto::query()->where('empresa_id', $empresaId)->select('id'),
                $empresaId,
                $restringidos,
            ));
        }

        return $query;
    }

    /** Si ESTE contacto, actividad o evento entra en la cartera (misma regla que limitarPorEntidad). */
    public function registroVisible(Model $registro): bool
    {
        if (! in_array($registro->entidad_type, [CrmCliente::class, CrmProspecto::class, CrmContacto::class], true)) {
            return true;
        }

        return $this->limitarPorEntidad(
            $registro->newQuery()->whereKey($registro->getKey()),
            (int) $registro->empresa_id,
        )->exists();
    }

    /** 404 si el cliente o prospecto no está en la cartera del usuario. */
    public function exigirVisible(Model $entidad): void
    {
        if ($this->esVisible($entidad)) {
            return;
        }

        abort(404, $this->mensajeNoEncontrado($entidad::class));
    }

    /** @return array<class-string, AlcanceCartera> Solo los tipos que el usuario no ve completos. */
    private function alcancesRestringidos(int $empresaId): array
    {
        // Apagado (lo normal) cuesta una sola consulta.
        if (! $this->activa($empresaId)) {
            return [];
        }

        $restringidos = [];
        foreach (self::CLASES as $tipo => $clase) {
            $alcance = $this->alcance($empresaId, $tipo);
            if (! $alcance->todos) {
                $restringidos[$clase] = $alcance;
            }
        }

        return $restringidos;
    }

    private function mensajeNoEncontrado(string $clase): string
    {
        return $clase === CrmCliente::class
            ? IdiomaCrm::t('Cliente no encontrado')
            : IdiomaCrm::t('Prospecto no encontrado');
    }
}
