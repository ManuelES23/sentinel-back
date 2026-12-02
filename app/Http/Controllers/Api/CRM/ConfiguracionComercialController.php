<?php

namespace App\Http\Controllers\Api\CRM;

use App\Models\CRM\CrmConfiguracionComercial;
use App\Models\CRM\CrmConfiguracionImpuesto;
use App\Support\CRM\IdiomaCrm;
use App\Traits\CRM\FiltraPorEmpresa;
use App\Traits\CRM\VerificaPermisoSubmodulo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ConfiguracionComercialController extends CrmBaseController
{
    use FiltraPorEmpresa;
    use VerificaPermisoSubmodulo;

    /** GET /crm/configuracion-comercial */
    public function show(Request $request): JsonResponse
    {
        $empresaId = $this->getEmpresaId();
        abort_unless($empresaId, 403, IdiomaCrm::t('No se pudo determinar el contexto de empresa.'));

        $config = CrmConfiguracionComercial::paraEmpresa($empresaId);
        $impuestos = CrmConfiguracionImpuesto::where('empresa_id', $empresaId)->activos()->get();

        return $this->jsonSuccess([
            'descuento_global_habilitado' => $config->descuento_global_habilitado,
            'moneda' => $config->moneda,
            'productos_en_oportunidad' => $config->productos_en_oportunidad,
            'cotizacion_por_caja' => $config->cotizacion_por_caja,
            // Anuncio al front: lo vendido por renglón, rechazos y versiones viven detrás de la bandera de SBP.
            'venta_por_renglon' => (bool) $config->cotizacion_por_caja,
            'catalogo_por_lineas' => CrmConfiguracionComercial::catalogoPorLineas($empresaId),
            'prospecto_como_empresa' => CrmConfiguracionComercial::prospectoComoEmpresa($empresaId),
            'clientes_por_vendedor' => CrmConfiguracionComercial::clientesPorVendedor($empresaId),
            'impuestos' => $impuestos,
            'oportunidad_eje' => true,
        ]);
    }

    /** PUT /crm/configuracion-comercial */
    public function update(Request $request): JsonResponse
    {
        $empresaId = $this->getEmpresaId();
        abort_unless($empresaId, 403, 'No se pudo determinar el contexto de empresa.');
        $this->exigirPermisoSubmodulo($empresaId, 'catalogos', 'configuracion-comercial', 'editar', 'No tienes permiso para editar la configuración comercial.');

        $validated = $request->validate([
            'descuento_global_habilitado' => 'boolean|required_without_all:moneda,productos_en_oportunidad,prospecto_como_empresa',
            'moneda' => ['sometimes', 'string', Rule::in(CrmConfiguracionComercial::MONEDAS)],
            'productos_en_oportunidad' => 'sometimes|boolean',
            'prospecto_como_empresa' => 'sometimes|boolean',
        ]);

        $config = CrmConfiguracionComercial::paraEmpresa($empresaId);
        $config->update($validated);

        return $this->jsonSuccess($config, 'Configuración actualizada correctamente');
    }

    /** POST /crm/configuracion-comercial/impuestos */
    public function storeImpuesto(Request $request): JsonResponse
    {
        $empresaId = $this->getEmpresaId();
        abort_unless($empresaId, 403, 'No se pudo determinar el contexto de empresa.');
        $this->exigirPermisoSubmodulo($empresaId, 'catalogos', 'configuracion-comercial', 'editar', 'No tienes permiso para editar la configuración comercial.');

        $validated = $request->validate([
            'nombre' => 'required|string|max:50',
            'tasa' => 'required|numeric|min:0|max:100',
            'orden' => 'nullable|integer|min:1',
        ]);
        $validated['empresa_id'] = $empresaId;
        $validated['orden'] = $validated['orden'] ?? (CrmConfiguracionImpuesto::where('empresa_id', $empresaId)->max('orden') + 1);

        $impuesto = CrmConfiguracionImpuesto::create($validated);

        return $this->jsonSuccess($impuesto, 'Impuesto creado correctamente', 201);
    }

    /** PUT /crm/configuracion-comercial/impuestos/{impuesto} */
    public function updateImpuesto(Request $request, CrmConfiguracionImpuesto $impuesto): JsonResponse
    {
        $this->verificarEmpresa($impuesto);
        $this->exigirPermisoSubmodulo($this->getEmpresaId(), 'catalogos', 'configuracion-comercial', 'editar', 'No tienes permiso para editar la configuración comercial.');

        $validated = $request->validate([
            'nombre' => 'sometimes|required|string|max:50',
            'tasa' => 'sometimes|required|numeric|min:0|max:100',
            'activo' => 'sometimes|boolean',
            'orden' => 'sometimes|integer|min:1',
        ]);
        $impuesto->update($validated);

        return $this->jsonSuccess($impuesto, 'Impuesto actualizado correctamente');
    }

    /** DELETE /crm/configuracion-comercial/impuestos/{impuesto} */
    public function destroyImpuesto(Request $request, CrmConfiguracionImpuesto $impuesto): JsonResponse
    {
        $this->verificarEmpresa($impuesto);
        $this->exigirPermisoSubmodulo($this->getEmpresaId(), 'catalogos', 'configuracion-comercial', 'editar', 'No tienes permiso para editar la configuración comercial.');
        $impuesto->delete();

        return $this->jsonSuccess(null, 'Impuesto eliminado correctamente');
    }

    protected function verificarEmpresa(CrmConfiguracionImpuesto $impuesto): void
    {
        $empresaId = $this->getEmpresaId();
        abort_unless($empresaId, 403, 'No se pudo determinar el contexto de empresa.');

        if ((int) $impuesto->empresa_id !== (int) $empresaId) {
            abort(404, 'Impuesto no encontrado');
        }
    }
}
