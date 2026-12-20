<?php

namespace Tests\Feature\Compras;

use App\Models\RequisicionCotizacion;
use App\Services\Compras\SolicitudesCotizacion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesComprasFixtures;
use Tests\TestCase;

class CotizacionProveedorPublicaTest extends TestCase
{
    use RefreshDatabase, CreatesComprasFixtures;

    private $compras;
    private $req;
    private $d1;
    private $solicitud;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpComprasFixtures();
        $this->compras = $this->crearUsuarioDeCampo();
        $this->otorgarCotizar($this->compras);
        $this->req = $this->crearRequisicion($this->crearUsuarioDeCampo([$this->almacenA]), $this->almacenA, 'enviada', 10);
        $this->d1 = $this->req->detalles()->first();
        $this->d1->update(['observaciones' => 'SECRETO-INTERNO']);
        [$this->solicitud, $this->token] = app(SolicitudesCotizacion::class)->crear($this->req->fresh(), $this->proveedor, now()->addDays(2), $this->compras);
    }

    private function url(?string $token = null, string $sufijo = ''): string
    {
        return '/api/cotizacion-proveedor/' . ($token ?? $this->token) . $sufijo;
    }

    private function cuerpo(array $extra = []): array
    {
        return $extra + [
            'dias_entrega' => 3, 'condiciones_pago' => 'Contado', 'notas' => 'Ok',
            'detalles' => [['requisicion_detalle_id' => $this->d1->id, 'disponible' => true, 'precio_unitario' => 95, 'tax_rate' => 16]],
        ];
    }

    public function test_token_invalido_o_revocado_da_el_mismo_404(): void
    {
        $invalido = $this->getJson($this->url('no-existe'))->assertNotFound();
        app(SolicitudesCotizacion::class)->revocar($this->solicitud);
        $revocado = $this->getJson($this->url())->assertNotFound();

        $this->assertSame($invalido->getContent(), $revocado->getContent());
        $this->postJson($this->url(), $this->cuerpo())->assertNotFound();
    }

    public function test_la_vista_no_expone_nada_interno(): void
    {
        $r = $this->getJson($this->url())->assertOk();
        $json = $r->getContent();

        $this->assertSame($this->req->numero_requisicion, $r->json('data.folio'));
        $this->assertSame('vigente', $r->json('data.estado'));
        $this->assertSame($this->d1->id, $r->json('data.renglones.0.id'));
        foreach (['SECRETO-INTERNO', $this->almacenA->name, 'created_by', 'solicitante', 'token_hash', 'purchase_order'] as $prohibido) {
            $this->assertStringNotContainsString($prohibido, $json);
        }
    }

    public function test_enviar_crea_la_cotizacion_marcada_y_avisa_a_compras(): void
    {
        $this->postJson($this->url(), $this->cuerpo())->assertOk();

        $cot = RequisicionCotizacion::first();
        $this->assertTrue($cot->capturada_por_proveedor);
        $this->assertSame($this->proveedor->id, $cot->supplier_id);
        $this->assertEqualsWithDelta(950.0, (float) $cot->subtotal, 0.001);
        $this->assertSame('en_cotizacion', $this->req->fresh()->status);
        $this->assertDatabaseHas('system_notifications', ['user_id' => $this->compras->id, 'action_url' => '/splendidfarms/administration/compras/requisiciones']);

        // Corregir actualiza la misma.
        $this->postJson($this->url(), $this->cuerpo(['detalles' => [['requisicion_detalle_id' => $this->d1->id, 'disponible' => true, 'precio_unitario' => 90, 'tax_rate' => 0]]]))->assertOk();
        $this->assertSame(1, RequisicionCotizacion::count());
        $this->assertEqualsWithDelta(900.0, (float) RequisicionCotizacion::first()->total, 0.001);
    }

    public function test_validaciones_y_renglon_ajeno(): void
    {
        $ajeno = $this->crearRequisicion($this->crearUsuarioDeCampo([$this->almacenA]), $this->almacenA, 'enviada')->detalles()->first();

        $this->postJson($this->url(), $this->cuerpo(['detalles' => [['requisicion_detalle_id' => $ajeno->id, 'precio_unitario' => 5]]]))
            ->assertStatus(422)->assertJsonValidationErrors('detalles');
        $this->postJson($this->url(), $this->cuerpo(['detalles' => [['requisicion_detalle_id' => $this->d1->id, 'precio_unitario' => -5]]]))
            ->assertStatus(422);
        $this->postJson($this->url(), $this->cuerpo(['dias_entrega' => 9999]))->assertStatus(422)->assertJsonValidationErrors('dias_entrega');
        $this->assertSame(0, RequisicionCotizacion::count());
    }

    public function test_vencida_es_solo_lectura(): void
    {
        $this->solicitud->update(['fecha_limite' => now()->subDay()->toDateString()]);

        $this->getJson($this->url())->assertOk()->assertJsonPath('data.estado', 'vencida');
        $this->postJson($this->url(), $this->cuerpo())->assertStatus(422)->assertJsonValidationErrors('solicitud');
    }

    public function test_archivo_solo_pdf_o_imagen_y_despues_de_cotizar(): void
    {
        Storage::fake('public');
        $this->postJson($this->url(null, '/archivo'), ['archivo' => UploadedFile::fake()->create('c.pdf', 10, 'application/pdf')])
            ->assertStatus(422); // todavía no cotizó

        $this->postJson($this->url(), $this->cuerpo())->assertOk();
        $this->post($this->url(null, '/archivo'), ['archivo' => UploadedFile::fake()->create('virus.exe', 10)], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('archivo');
        $this->post($this->url(null, '/archivo'), ['archivo' => UploadedFile::fake()->image('foto.jpg')], ['Accept' => 'application/json'])->assertOk();

        Storage::disk('public')->assertExists(RequisicionCotizacion::first()->archivo_path);
        $this->getJson($this->url())->assertJsonPath('data.cotizacion.tiene_archivo', true);
    }

    public function test_el_limitador_corta_al_exceder_el_numero_de_intentos(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->getJson($this->url('adivinando-' . $i))->assertNotFound();
        }
        $this->getJson($this->url('adivinando-final'))->assertStatus(429);
    }

    public function test_proveedor_o_requisicion_borrados_dan_el_mismo_404(): void
    {
        $invalido = $this->getJson($this->url('no-existe'))->assertNotFound();

        $this->proveedor->delete();
        $conProveedorBorrado = $this->getJson($this->url())->assertNotFound();
        $this->assertSame($invalido->getContent(), $conProveedorBorrado->getContent());

        $this->proveedor->restore();
        $this->getJson($this->url())->assertOk();
        $this->req->delete();
        $this->getJson($this->url())->assertNotFound();
        $this->postJson($this->url(), $this->cuerpo())->assertNotFound();
    }
}
