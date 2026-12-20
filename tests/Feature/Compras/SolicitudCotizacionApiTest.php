<?php

namespace Tests\Feature\Compras;

use App\Mail\Compras\SolicitudCotizacionMail;
use App\Models\SolicitudCotizacionProveedor;
use App\Services\Compras\SolicitudesCotizacion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\CreatesComprasFixtures;
use Tests\TestCase;

class SolicitudCotizacionApiTest extends TestCase
{
    use RefreshDatabase, CreatesComprasFixtures;

    private $compras;
    private $req;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpComprasFixtures();
        $this->compras = $this->crearUsuarioDeCampo();
        $this->otorgarCotizar($this->compras);
        $this->otorgarVerTodos($this->compras);
        $this->proveedor->update(['email' => 'ventas@agro.test']);
        $this->req = $this->crearRequisicion($this->crearUsuarioDeCampo([$this->almacenA]), $this->almacenA, 'enviada', 10);
    }

    private function url(string $sufijo = ''): string
    {
        return "/api/splendidfarms/administration/compras/requisiciones/{$this->req->id}/solicitudes-cotizacion{$sufijo}";
    }

    private function crear(?int $supplier = null)
    {
        return $this->actingAs($this->compras)->postJson($this->url(), [
            'supplier_id' => $supplier ?? $this->proveedor->id,
            'fecha_limite' => now()->addDays(3)->toDateString(),
        ], $this->headersEmpresa());
    }

    public function test_sin_permiso_de_cotizar_responde_403(): void
    {
        $this->actingAs($this->crearUsuarioDeCampo())->postJson($this->url(), [
            'supplier_id' => $this->proveedor->id, 'fecha_limite' => now()->addDay()->toDateString(),
        ], $this->headersEmpresa())->assertForbidden();
    }

    public function test_crear_devuelve_el_enlace_una_sola_vez_y_la_lista_no_lo_expone(): void
    {
        $r = $this->crear()->assertCreated();
        $enlace = $r->json('data.enlace');
        $this->assertStringContainsString('/cotizar/', $enlace);
        $token = substr($enlace, strrpos($enlace, '/') + 1);
        $this->assertSame(SolicitudCotizacionProveedor::first()->id, app(SolicitudesCotizacion::class)->resolver($token)?->id);

        $lista = $this->actingAs($this->compras)->getJson($this->url(), $this->headersEmpresa())->assertOk();
        $this->assertSame('vigente', $lista->json('data.0.estado'));
        $this->assertSame($this->proveedor->id, $lista->json('data.0.supplier_id'));
        $this->assertStringNotContainsString($token, $lista->getContent());
        $this->assertStringNotContainsString('token_hash', $lista->getContent());
    }

    public function test_enlace_rota_el_token_y_revocar_lo_apaga(): void
    {
        $token = fn ($r) => substr($r->json('data.enlace'), strrpos($r->json('data.enlace'), '/') + 1);
        $primero = $token($this->crear());
        $id = SolicitudCotizacionProveedor::first()->id;

        $nuevo = $token($this->actingAs($this->compras)->postJson($this->url("/$id/enlace"), [], $this->headersEmpresa())->assertOk());
        $servicio = app(SolicitudesCotizacion::class);
        $this->assertNull($servicio->resolver($primero));
        $this->assertNotNull($servicio->resolver($nuevo));

        $this->actingAs($this->compras)->deleteJson($this->url("/$id"), [], $this->headersEmpresa())->assertOk();
        $this->assertNull($servicio->resolver($nuevo));
    }

    public function test_dos_solicitudes_vigentes_al_mismo_proveedor_dan_422(): void
    {
        $this->crear()->assertCreated();
        $this->crear()->assertStatus(422)->assertJsonValidationErrors('supplier_id');
    }

    public function test_una_solicitud_de_otra_requisicion_es_404(): void
    {
        $this->crear()->assertCreated();
        $id = SolicitudCotizacionProveedor::first()->id;
        $otra = $this->crearRequisicion($this->crearUsuarioDeCampo([$this->almacenA]), $this->almacenA, 'enviada');
        $this->actingAs($this->compras)->deleteJson(
            "/api/splendidfarms/administration/compras/requisiciones/{$otra->id}/solicitudes-cotizacion/$id", [], $this->headersEmpresa()
        )->assertNotFound();
    }

    public function test_requisicion_que_ya_no_admite_cotizaciones_da_422(): void
    {
        $this->req->update(['status' => 'cancelada']);
        $this->crear()->assertStatus(422)->assertJsonValidationErrors('requisicion');
    }

    public function test_vista_previa_no_manda_correo_y_prellena_el_destinatario(): void
    {
        Mail::fake();
        $this->crear();
        $id = SolicitudCotizacionProveedor::first()->id;

        $r = $this->actingAs($this->compras)->postJson($this->url("/$id/correo/vista-previa"), [], $this->headersEmpresa())->assertOk();
        $this->assertSame('ventas@agro.test', $r->json('data.to'));
        $this->assertStringContainsString($this->req->numero_requisicion, $r->json('data.asunto'));
        $this->assertStringContainsString('/cotizar/', $r->json('data.html'));
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_enviar_correo_manda_el_enlace_vigente_y_lo_registra(): void
    {
        Mail::fake();
        $primero = $this->crear()->json('data.enlace');
        $id = SolicitudCotizacionProveedor::first()->id;

        $this->actingAs($this->compras)->postJson($this->url("/$id/correo"), [
            'to' => 'otro@agro.test', 'mensaje' => 'Hola, cotízanos por favor.',
        ], $this->headersEmpresa())->assertOk();

        Mail::assertSent(SolicitudCotizacionMail::class, function (SolicitudCotizacionMail $m) use ($primero) {
            return $m->hasTo('otro@agro.test') && $m->enlace !== $primero && str_contains($m->enlace, '/cotizar/');
        });
        $s = SolicitudCotizacionProveedor::first();
        $this->assertSame('otro@agro.test', $s->correo_enviado_a);
        $this->assertNotNull($s->correo_enviado_at);
    }

    public function test_si_el_correo_falla_responde_422_y_no_queda_como_enviado(): void
    {
        $this->crear();
        $id = SolicitudCotizacionProveedor::first()->id;
        $hashAntes = SolicitudCotizacionProveedor::first()->token_hash;

        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp caído'));
        $this->actingAs($this->compras)->postJson($this->url("/$id/correo"), ['to' => 'ventas@agro.test'], $this->headersEmpresa())
            ->assertStatus(422);

        $s = SolicitudCotizacionProveedor::first();
        $this->assertNull($s->correo_enviado_at);
        $this->assertSame($hashAntes, $s->token_hash); // el enlace que ya tenía Compras sigue sirviendo
    }

    public function test_destinatario_vacio_o_invalido_da_422(): void
    {
        Mail::fake();
        $this->proveedor->update(['email' => null]);
        $this->crear();
        $id = SolicitudCotizacionProveedor::first()->id;

        foreach ([[], ['to' => 'no-es-correo']] as $cuerpo) {
            $this->actingAs($this->compras)->postJson($this->url("/$id/correo"), $cuerpo, $this->headersEmpresa())
                ->assertStatus(422)->assertJsonValidationErrors('to');
        }
        Mail::assertNothingSent();
    }

    public function test_un_proveedor_con_solicitud_vencida_puede_recibir_otra(): void
    {
        $this->crear()->assertCreated();
        SolicitudCotizacionProveedor::query()->update(['fecha_limite' => now()->subDays(2)->toDateString()]);

        $this->crear()->assertCreated();
    }

    public function test_proveedor_borrado_da_422_en_la_vista_previa_y_no_revienta_la_lista(): void
    {
        $id = $this->crear()->assertCreated()->json('data.id');
        $this->proveedor->delete();

        $this->actingAs($this->compras)->postJson($this->url("/$id/correo/vista-previa"), [], $this->headersEmpresa())->assertStatus(422);
        $this->actingAs($this->compras)->getJson($this->url(), $this->headersEmpresa())->assertOk();
    }
}
