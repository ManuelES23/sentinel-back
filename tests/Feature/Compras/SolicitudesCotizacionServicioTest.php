<?php

namespace Tests\Feature\Compras;

use App\Models\RequisicionCotizacion;
use App\Models\SolicitudCotizacionProveedor;
use App\Services\Compras\CotizacionService;
use App\Services\Compras\SolicitudesCotizacion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreatesComprasFixtures;
use Tests\TestCase;

class SolicitudesCotizacionServicioTest extends TestCase
{
    use RefreshDatabase, CreatesComprasFixtures;

    private $compras;
    private $req;
    private $d1;
    private $d2;
    private SolicitudesCotizacion $servicio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpComprasFixtures();
        $this->compras = $this->crearUsuarioDeCampo();
        $this->otorgarCotizar($this->compras);
        $this->req = $this->crearRequisicion($this->crearUsuarioDeCampo([$this->almacenA]), $this->almacenA, 'enviada', 10);
        $this->req->detalles()->create(['product_id' => $this->insumo->id, 'nombre_producto' => 'Dos', 'cantidad' => 5, 'unit_id' => $this->unidad->id]);
        [$this->d1, $this->d2] = $this->req->detalles()->orderBy('id')->get()->all();
        $this->servicio = app(SolicitudesCotizacion::class);
    }

    private function crear($proveedor = null, ?string $limite = null): array
    {
        return $this->servicio->crear($this->req->fresh(), $proveedor ?? $this->proveedor, now()->parse($limite ?? now()->addDays(3)), $this->compras);
    }

    private function datos(array $precios = null): array
    {
        $precios ??= [$this->d1->id => 100, $this->d2->id => 50];
        $det = [];
        foreach ($precios as $id => $p) {
            $det[] = ['requisicion_detalle_id' => $id, 'disponible' => true, 'precio_unitario' => $p, 'tax_rate' => 16];
        }

        return ['dias_entrega' => 4, 'condiciones_pago' => 'Contado', 'notas' => 'Entrego en rancho', 'detalles' => $det];
    }

    public function test_crear_guarda_solo_el_hash_e_incluye_los_renglones_pendientes_con_articulo(): void
    {
        $sinArticulo = $this->req->detalles()->create(['nombre_producto' => 'Libre', 'cantidad' => 1]);
        [$s, $token] = $this->crear();

        $this->assertSame(hash('sha256', $token), $s->token_hash);
        $this->assertGreaterThanOrEqual(32, strlen($token));
        $this->assertEqualsCanonicalizing([$this->d1->id, $this->d2->id], $s->renglones_ids);
        $this->assertNotContains($sinArticulo->id, $s->renglones_ids);
    }

    public function test_no_se_pide_dos_veces_al_mismo_proveedor_ni_con_fecha_pasada(): void
    {
        $this->crear();
        try {
            $this->crear();
            $this->fail('debía rechazar al proveedor repetido');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('supplier_id', $e->errors());
        }
        try {
            $this->crear($this->proveedor2, now()->subDay()->toDateString());
            $this->fail('debía rechazar la fecha pasada');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('fecha_limite', $e->errors());
        }
    }

    public function test_resolver_sirve_solo_con_el_token_vigente_y_rotar_invalida_el_anterior(): void
    {
        [$s, $token] = $this->crear();
        $this->assertSame($s->id, $this->servicio->resolver($token)?->id);
        $this->assertNull($this->servicio->resolver('otro-token'));

        $nuevo = $this->servicio->rotar($s);
        $this->assertNull($this->servicio->resolver($token));
        $this->assertSame($s->id, $this->servicio->resolver($nuevo)?->id);

        $this->servicio->revocar($s);
        $this->assertNull($this->servicio->resolver($nuevo));
        $this->assertSame('revocada', $this->servicio->estado($s->fresh()));
    }

    public function test_capturar_crea_la_cotizacion_con_totales_y_la_segunda_vez_la_actualiza(): void
    {
        [$s] = $this->crear();
        $cot = $this->servicio->capturar($s, $this->datos());

        $this->assertTrue($cot->capturada_por_proveedor);
        $this->assertSame($this->proveedor->id, $cot->supplier_id);
        $this->assertSame($this->compras->id, $cot->created_by);
        // 10×100 + 5×50 = 1250 más 16 % de IVA.
        $this->assertEqualsWithDelta(1250.0, (float) $cot->subtotal, 0.001);
        $this->assertEqualsWithDelta(1450.0, (float) $cot->total, 0.001);
        $this->assertNotNull($s->fresh()->respondida_at);
        $this->assertSame($cot->id, $s->fresh()->cotizacion_id);

        $otra = $this->servicio->capturar($s->fresh(), $this->datos([$this->d1->id => 80]));
        $this->assertSame($cot->id, $otra->id);
        $this->assertSame(1, RequisicionCotizacion::count());
        $this->assertEqualsWithDelta(800.0, (float) $otra->subtotal, 0.001); // el renglón 2 queda como «no lo tiene»
        $this->assertFalse((bool) $otra->detalles()->where('requisicion_detalle_id', $this->d2->id)->value('disponible'));
    }

    public function test_capturar_rechaza_renglones_ajenos_precios_negativos_y_cotizacion_vacia(): void
    {
        [$s] = $this->crear();
        $otraReq = $this->crearRequisicion($this->crearUsuarioDeCampo([$this->almacenA]), $this->almacenA, 'enviada');
        $ajeno = $otraReq->detalles()->first();

        foreach ([$this->datos([$ajeno->id => 10]), $this->datos([$this->d1->id => -1]), ['detalles' => []]] as $malo) {
            try {
                $this->servicio->capturar($s, $malo);
                $this->fail('debía rechazar');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('detalles', $e->errors());
            }
        }
        $this->assertSame(0, RequisicionCotizacion::count());
    }

    public function test_no_captura_si_esta_vencida_revocada_o_la_requisicion_ya_no_admite(): void
    {
        [$s] = $this->crear();
        $s->update(['fecha_limite' => now()->subDay()->toDateString()]);
        $this->assertSame('vencida', $this->servicio->estado($s->fresh()));
        $this->assertSolicitudCerrada($s);

        $s->update(['fecha_limite' => now()->addDay()->toDateString(), 'revocada_at' => now()]);
        $this->assertSolicitudCerrada($s);

        $s->update(['revocada_at' => null]);
        $this->req->update(['status' => 'cancelada']);
        $this->assertSame('cerrada', $this->servicio->estado($s->fresh()));
        $this->assertSolicitudCerrada($s);
    }

    private function assertSolicitudCerrada(SolicitudCotizacionProveedor $s): void
    {
        try {
            $this->servicio->capturar($s->fresh(), $this->datos());
            $this->fail('debía rechazar');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('solicitud', $e->errors());
        }
    }

    public function test_con_ganador_elegido_en_un_renglon_que_ya_cotizo_queda_de_solo_lectura(): void
    {
        [$s] = $this->crear();
        $cot = $this->servicio->capturar($s, $this->datos());
        $this->assertSame('vigente', $this->servicio->estado($s->fresh()));

        $this->d1->update(['cotizacion_ganadora_id' => $cot->id]);
        $this->assertSame('cerrada', $this->servicio->estado($s->fresh()));
        $this->assertSolicitudCerrada($s);
    }

    public function test_el_archivo_se_guarda_y_se_reemplaza(): void
    {
        Storage::fake('public');
        [$s] = $this->crear();
        $cot = $this->servicio->capturar($s, $this->datos(), UploadedFile::fake()->create('c.pdf', 20, 'application/pdf'));
        $primero = $cot->fresh()->archivo_path;
        Storage::disk('public')->assertExists($primero);

        $cot = $this->servicio->capturar($s->fresh(), $this->datos(), UploadedFile::fake()->image('c.jpg'));
        Storage::disk('public')->assertMissing($primero);
        Storage::disk('public')->assertExists($cot->fresh()->archivo_path);
    }

    public function test_la_vista_publica_solo_trae_lo_permitido(): void
    {
        [$s] = $this->crear();
        $this->req->detalles()->update(['observaciones' => 'SECRETO-INTERNO']);
        $this->servicio->capturar($s, $this->datos());

        $vista = $this->servicio->vistaPublica($s->fresh());
        $json = json_encode($vista);

        $this->assertSame($this->req->numero_requisicion, $vista['folio']);
        $this->assertCount(2, $vista['renglones']);
        $this->assertEqualsCanonicalizing(['id', 'producto', 'cantidad', 'unidad'], array_keys($vista['renglones'][0]));
        $this->assertStringNotContainsString('SECRETO-INTERNO', $json);
        $this->assertStringNotContainsString($this->almacenA->name, $json);
        $this->assertSame(4, $vista['cotizacion']['dias_entrega']);
    }
}
