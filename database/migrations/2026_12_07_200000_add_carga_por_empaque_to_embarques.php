<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('pre_embarques_empaque', 'entity_actual_id')) {
            Schema::table('pre_embarques_empaque', function (Blueprint $t) {
                $t->foreignId('entity_actual_id')->nullable()->after('entity_id')->constrained('entities')->nullOnDelete();
            });
        }

        foreach (['pre_embarque_empaque_detalles', 'embarque_empaque_detalles'] as $tabla) {
            if (! Schema::hasColumn($tabla, 'entity_id')) {
                Schema::table($tabla, function (Blueprint $t) {
                    $t->foreignId('entity_id')->nullable()->constrained('entities')->nullOnDelete();
                });
            }
        }

        $this->rellenar();
    }

    /**
     * Relleno de lo ya existente: cada pre-embarque carga en su empaque y cada
     * renglón en el empaque de su pallet (o, si el pallet ya no existe, en el
     * del encabezado). Subconsultas correlacionadas: corren igual en MySQL y SQLite.
     */
    public function rellenar(): void
    {
        DB::table('pre_embarques_empaque')->whereNull('entity_actual_id')
            ->update(['entity_actual_id' => DB::raw('entity_id')]);

        $delPallet = '(select pe.entity_id from produccion_empaque pe where pe.id = %s.produccion_id)';

        DB::table('pre_embarque_empaque_detalles')->whereNull('entity_id')
            ->update(['entity_id' => DB::raw(sprintf($delPallet, 'pre_embarque_empaque_detalles'))]);
        DB::table('pre_embarque_empaque_detalles')->whereNull('entity_id')
            ->update(['entity_id' => DB::raw('(select h.entity_id from pre_embarques_empaque h where h.id = pre_embarque_empaque_detalles.pre_embarque_id)')]);

        DB::table('embarque_empaque_detalles')->whereNull('entity_id')
            ->update(['entity_id' => DB::raw(sprintf($delPallet, 'embarque_empaque_detalles'))]);
        DB::table('embarque_empaque_detalles')->whereNull('entity_id')
            ->update(['entity_id' => DB::raw('(select h.entity_id from embarques_empaque h where h.id = embarque_empaque_detalles.embarque_id)')]);
    }

    public function down(): void
    {
        foreach (['pre_embarque_empaque_detalles', 'embarque_empaque_detalles'] as $tabla) {
            if (Schema::hasColumn($tabla, 'entity_id')) {
                Schema::table($tabla, function (Blueprint $t) {
                    $t->dropConstrainedForeignId('entity_id');
                });
            }
        }
        if (Schema::hasColumn('pre_embarques_empaque', 'entity_actual_id')) {
            Schema::table('pre_embarques_empaque', function (Blueprint $t) {
                $t->dropConstrainedForeignId('entity_actual_id');
            });
        }
    }
};
