<?php

namespace Tests\Feature\Compras;

use App\Mail\Compras\OrdenCompraMail;
use App\Models\PurchaseOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\CreatesComprasFixtures;
use Tests\TestCase;

class EnviarOrdenPorCorreoTest extends TestCase
{
    use RefreshDatabase, CreatesComprasFixtures;

    private $compras;
    private PurchaseOrder $oc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpComprasFixtures();
        $this->compras = $this->crearUsuarioDeCampo();
        $this->otorgarCotizar($this->compras);
        $this->otorgarVerTodos($this->compras);
        $this->proveedor->update(['email' => 'ventas@agro.test']);
        $this->oc = $this->crearOrden(['status' => 'approved']);
    }

    private function url(string $sufijo = 'send'): string
    {
        return "/api/splendidfarms/administration/compras/ordenes/{$this->oc->id}/{$sufijo}";
    }

    private function enviar(array $cuerpo = [])
    {
        return $this->actingAs($this->compras)->postJson($this->url(), $cuerpo, $this->headersEmpresa());
    }

    public function test_la_vista_previa_prellena_el_correo_del_proveedor_y_no_envia(): void
    {
        Mail::fake();

        $r = $this->actingAs($this->compras)->postJson($this->url('send/vista-previa'), [], $this->headersEmpresa())->assertOk();

        $this->assertSame('ventas@agro.test', $r->json('data.to'));
        $this->assertStringContainsString($this->oc->order_number, $r->json('data.asunto'));
        $this->assertSame($this->oc->order_number . '.pdf', $r->json('data.adjunto'));
        $this->assertStringContainsString($this->oc->order_number, $r->json('data.html'));
        Mail::assertNothingSent();
        $this->assertSame('approved', $this->oc->fresh()->status);
    }

    public function test_enviar_con_correo_manda_el_pdf_y_pasa_a_enviada(): void
    {
        Mail::fake();

        $this->enviar(['to' => 'compras@agro.test', 'mensaje' => 'Favor de confirmar'])->assertOk();

        Mail::assertSent(OrdenCompraMail::class, function (OrdenCompraMail $m) {
            $adjunto = $m->attachments()[0] ?? null;

            return $m->hasTo('compras@agro.test') && $adjunto && $adjunto->as === $this->oc->order_number . '.pdf';
        });
        $oc = $this->oc->fresh();
        $this->assertSame('sent', $oc->status);
        $this->assertSame('compras@agro.test', $oc->sent_email_to);
        $this->assertSame($this->compras->id, $oc->sent_by);
    }

    public function test_si_el_correo_falla_la_oc_no_cambia(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp caído'));

        $this->enviar(['to' => 'compras@agro.test'])->assertStatus(422);

        $oc = $this->oc->fresh();
        $this->assertSame('approved', $oc->status);
        $this->assertNull($oc->sent_at);
        $this->assertNull($oc->sent_email_to);
    }

    public function test_sin_cuerpo_se_marca_enviada_sin_correo_como_antes(): void
    {
        Mail::fake();

        $this->enviar()->assertOk();

        Mail::assertNothingSent();
        $oc = $this->oc->fresh();
        $this->assertSame('sent', $oc->status);
        $this->assertNull($oc->sent_email_to);
    }

    public function test_un_segundo_envio_da_422_y_no_manda_otro_correo(): void
    {
        Mail::fake();
        $this->enviar(['to' => 'compras@agro.test'])->assertOk();
        $this->enviar(['to' => 'compras@agro.test'])->assertStatus(422);

        Mail::assertSent(OrdenCompraMail::class, 1);
    }

    public function test_oc_no_aprobada_no_manda_correo(): void
    {
        Mail::fake();
        PurchaseOrder::whereKey($this->oc->id)->update(['status' => 'draft']);

        $this->enviar(['to' => 'compras@agro.test'])->assertStatus(422);
        $this->actingAs($this->compras)->postJson($this->url('send/vista-previa'), [], $this->headersEmpresa())->assertStatus(422);

        Mail::assertNothingSent();
    }

    public function test_correo_invalido_da_422_y_quien_no_es_compras_da_403(): void
    {
        Mail::fake();
        $this->enviar(['to' => 'no-es-correo'])->assertStatus(422)->assertJsonValidationErrors('to');

        $this->actingAs($this->crearUsuarioDeCampo([$this->almacenA]))->postJson($this->url(), ['to' => 'a@b.test'], $this->headersEmpresa())->assertForbidden();
        Mail::assertNothingSent();
    }

    public function test_la_vista_previa_respeta_el_destinatario_que_se_escribio(): void
    {
        $r = $this->actingAs($this->compras)
            ->postJson($this->url('send/vista-previa'), ['to' => 'otro@agro.test'], $this->headersEmpresa())->assertOk();

        $this->assertSame('otro@agro.test', $r->json('data.to'));
    }
}
