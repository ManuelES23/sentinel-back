<?php

use App\Models\CRM\CrmConfiguracionComercial;
use App\Support\CRM\EmpresasCrm;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cartera por vendedor (CRM): bandera por empresa, apagada por defecto y
 * encendida aquí solo en Splendid by Porvenir. Repetible y desplegable por --path.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('crm_configuraciones_comerciales', 'clientes_por_vendedor')) {
            Schema::table('crm_configuraciones_comerciales', function (Blueprint $table) {
                $table->boolean('clientes_por_vendedor')->default(false);
            });
        }

        $sbpId = EmpresasCrm::idPorSlug(EmpresasCrm::SLUG_SBP);

        if ($sbpId !== null) {
            CrmConfiguracionComercial::paraEmpresa($sbpId)->update(['clientes_por_vendedor' => true]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('crm_configuraciones_comerciales', 'clientes_por_vendedor')) {
            Schema::table('crm_configuraciones_comerciales', function (Blueprint $table) {
                $table->dropColumn('clientes_por_vendedor');
            });
        }
    }
};
