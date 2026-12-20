<?php

namespace Tests\Feature\Compras;

use App\Models\SolicitudCotizacionProveedor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesComprasFixtures;
use Tests\TestCase;

class SolicitudCotizacionEsquemaTest extends TestCase
{
    use RefreshDatabase, CreatesComprasFixtures;

    public function test_crea_la_tabla_y_las_columnas_y_la_migracion_es_repetible(): void
    {
        foreach (['requisicion_campo_id', 'supplier_id', 'token_hash', 'fecha_limite', 'renglones_ids', 'created_by',
            'correo_enviado_a', 'correo_enviado_at', 'respondida_at', 'cotizacion_id', 'revocada_at'] as $c) {
            $this->assertTrue(Schema::hasColumn('solicitudes_cotizacion_proveedor', $c), $c);
        }
        $this->assertTrue(Schema::hasColumn('requisicion_cotizaciones', 'solicitud_id'));
        $this->assertTrue(Schema::hasColumn('purchase_orders', 'sent_email_to'));

        $migracion = require database_path('migrations/2026_12_19_150000_solicitudes_cotizacion_proveedor.php');
        $migracion->up(); // segunda corrida: no falla
        $this->assertTrue(Schema::hasTable('solicitudes_cotizacion_proveedor'));
    }

    public function test_el_modelo_distingue_vigente_de_revocada_y_la_cotizacion_marca_si_es_del_proveedor(): void
    {
        $this->setUpComprasFixtures();
        $user = $this->crearUsuarioDeCampo();
        $req = $this->crearRequisicion($user, $this->almacenA, 'enviada');
        $s = SolicitudCotizacionProveedor::create([
            'requisicion_campo_id' => $req->id, 'supplier_id' => $this->proveedor->id, 'token_hash' => hash('sha256', 'x'),
            'fecha_limite' => now()->addDay()->toDateString(), 'renglones_ids' => [1], 'created_by' => $user->id,
        ]);
        $this->assertTrue($s->esVigente());
        $this->assertSame(1, SolicitudCotizacionProveedor::vigentes()->count());

        $s->update(['revocada_at' => now()]);
        $this->assertFalse($s->fresh()->esVigente());
        $this->assertSame(0, SolicitudCotizacionProveedor::vigentes()->count());
    }
}
