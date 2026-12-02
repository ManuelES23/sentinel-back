<?php

namespace App\Services\CRM;

use App\Models\CRM\CrmCliente;
use App\Models\CRM\CrmConfiguracionComercial;
use App\Models\CRM\CrmProspecto;
use App\Support\CRM\AlcanceCartera;
use App\Support\CRM\IdiomaCrm;
use App\Traits\CRM\VerificaPermisoSubmodulo;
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
 *
 * `$tipo` es 'cliente' o 'prospecto'.
 */
class VisibilidadCartera
{
    use VerificaPermisoSubmodulo;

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

        return $tipo === null || $this->alcance((int) $entidad->empresa_id, $tipo)->incluye($entidad);
    }

    /** 404 si el cliente o prospecto no está en la cartera del usuario. */
    public function exigirVisible(Model $entidad): void
    {
        if ($this->esVisible($entidad)) {
            return;
        }

        abort(404, $entidad instanceof CrmCliente
            ? IdiomaCrm::t('Cliente no encontrado')
            : IdiomaCrm::t('Prospecto no encontrado'));
    }
}
