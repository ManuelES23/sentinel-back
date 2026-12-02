<?php

namespace Tests\Feature\CRM;

use App\Exceptions\CRM\VendedorNoVinculadoException;
use App\Models\CRM\CrmActividad;
use App\Models\CRM\CrmAgenda;
use App\Models\CRM\CrmCliente;
use App\Models\CRM\CrmConfiguracionComercial;
use App\Models\CRM\CrmEtiquetaActividad;
use App\Models\CRM\CrmOportunidad;
use App\Models\CRM\CrmProspecto;
use App\Models\CRM\CrmVendedor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Concerns\CreatesCrmFixtures;
use Tests\TestCase;

/**
 * Cartera por vendedor (spec 2026-12-02 §4): con `clientes_por_vendedor`
 * encendido solo quien tiene `asignar_vendedor` elige o cambia el vendedor de
 * un cliente o prospecto; lo que crea un vendedor queda en su ficha activa.
 */
class CarteraAsignacionTest extends TestCase
{
    use CreatesCrmFixtures;
    use RefreshDatabase;

    private const NO_CAMBIA = 'Solo quien asigna vendedores puede cambiar el vendedor.';

    private CrmVendedor $propio;

    private CrmCliente $c1;

    private CrmProspecto $p1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCrmFixtures();
        Sanctum::actingAs($this->actingUser);

        $this->propio = CrmVendedor::create([
            'empresa_id' => $this->enterprise->id, 'user_id' => $this->actingUser->id,
            'nombre' => 'Vendedora Propia', 'activo' => true,
        ]);

        $this->c1 = CrmCliente::create([
            'empresa_id' => $this->enterprise->id, 'nombre' => 'Comercial Propia', 'estatus' => 'activo',
            'vendedor_id' => $this->propio->id,
        ]);
        $this->p1 = CrmProspecto::create([
            'empresa_id' => $this->enterprise->id, 'nombre' => 'Prospecto Propio', 'estatus' => 'nuevo',
            'vendedor_id' => $this->propio->id,
        ]);

        $this->otorgarPermisosCrm('clientes', 'clientes', ['ver', 'crear', 'editar', 'eliminar']);
        $this->otorgarPermisosCrm('prospectos', 'prospectos', ['ver', 'crear', 'editar', 'eliminar']);
        $this->interruptor(true);
    }

    private function interruptor(bool $encendido): void
    {
        CrmConfiguracionComercial::paraEmpresa($this->enterprise->id)->update(['clientes_por_vendedor' => $encendido]);
    }

    private function gerencia(): void
    {
        $this->otorgarPermisosCrm('clientes', 'clientes', ['asignar_vendedor']);
        $this->otorgarPermisosCrm('prospectos', 'prospectos', ['asignar_vendedor']);
    }

    private function api(string $metodo, string $url, array $datos = []): TestResponse
    {
        return $this->withHeaders($this->crmHeaders())->json($metodo, '/api/crm/'.$url, $datos);
    }

    private function assertSinVendedorVinculado(TestResponse $respuesta): void
    {
        $respuesta->assertStatus(422)->assertExactJson([
            'status' => 'error', 'message' => VendedorNoVinculadoException::MENSAJE,
        ]);
    }

    private function vendedorDe(TestResponse $respuesta, string $ruta = 'data'): ?int
    {
        $modelo = str_starts_with($respuesta->json("{$ruta}.nombre"), 'Cliente') ? CrmCliente::class : CrmProspecto::class;

        return $modelo::findOrFail($respuesta->json("{$ruta}.id"))->vendedor_id;
    }

    /** @return array<string, array{string, string}> url => [nombre de lo creado] */
    private function altas(): array
    {
        return ['clientes' => 'Cliente nuevo', 'prospectos' => 'Prospecto nuevo'];
    }

    // ── Alta ──────────────────────────────────────────────────────────────

    public function test_vendedor_crea_cliente_queda_suyo(): void
    {
        foreach ($this->altas() as $url => $nombre) {
            foreach ([['vendedor_id' => $this->vendedor->id], ['vendedor_id' => null], []] as $envio) {
                $respuesta = $this->api('POST', $url, ['nombre' => $nombre] + $envio)->assertCreated();

                $this->assertSame($this->propio->id, $this->vendedorDe($respuesta), "POST {$url}");
            }
        }
    }

    public function test_vendedor_sin_ficha_no_crea(): void
    {
        $this->propio->update(['activo' => false]);

        foreach ($this->altas() as $url => $nombre) {
            $this->assertSinVendedorVinculado($this->api('POST', $url, ['nombre' => $nombre]));
            $this->assertSinVendedorVinculado($this->api('POST', $url, ['nombre' => $nombre, 'vendedor_id' => $this->vendedor->id]));
        }

        $this->assertSame(1, CrmCliente::count());
        $this->assertSame(1, CrmProspecto::count());
    }

    public function test_gerencia_elige_vendedor_al_crear(): void
    {
        $this->gerencia();

        foreach ($this->altas() as $url => $nombre) {
            $elegido = $this->api('POST', $url, ['nombre' => $nombre, 'vendedor_id' => $this->vendedor->id])->assertCreated();
            $this->assertSame($this->vendedor->id, $this->vendedorDe($elegido));

            $pendiente = $this->api('POST', $url, ['nombre' => $nombre])->assertCreated();
            $this->assertNull($this->vendedorDe($pendiente));
        }
    }

    public function test_cada_alta_mira_el_permiso_de_su_submodulo(): void
    {
        $this->otorgarPermisosCrm('clientes', 'clientes', ['asignar_vendedor']);

        $cliente = $this->api('POST', 'clientes', ['nombre' => 'Cliente nuevo', 'vendedor_id' => $this->vendedor->id])->assertCreated();
        $prospecto = $this->api('POST', 'prospectos', ['nombre' => 'Prospecto nuevo', 'vendedor_id' => $this->vendedor->id])->assertCreated();

        $this->assertSame($this->vendedor->id, $this->vendedorDe($cliente));
        $this->assertSame($this->propio->id, $this->vendedorDe($prospecto));
    }

    public function test_apagado_alta_como_hoy(): void
    {
        $this->interruptor(false);

        foreach ($this->altas() as $url => $nombre) {
            $elegido = $this->api('POST', $url, ['nombre' => $nombre, 'vendedor_id' => $this->vendedor->id])->assertCreated();
            $this->assertSame($this->vendedor->id, $this->vendedorDe($elegido));

            $pendiente = $this->api('POST', $url, ['nombre' => $nombre])->assertCreated();
            $this->assertNull($this->vendedorDe($pendiente));
        }
    }

    // ── Edición ───────────────────────────────────────────────────────────

    /** @return array<string, \Illuminate\Database\Eloquent\Model> */
    private function propios(): array
    {
        return ["clientes/{$this->c1->id}" => $this->c1, "prospectos/{$this->p1->id}" => $this->p1];
    }

    public function test_vendedor_no_cambia_vendedor_al_editar(): void
    {
        foreach ($this->propios() as $url => $registro) {
            foreach ([$this->vendedor->id, null, ''] as $otro) {
                $this->api('PUT', $url, ['vendedor_id' => $otro, 'notas' => 'intento'])
                    ->assertForbidden()
                    ->assertJsonPath('message', self::NO_CAMBIA);
            }
            $this->assertSame($this->propio->id, $registro->fresh()->vendedor_id);
            $this->assertNull($registro->fresh()->notas);

            $this->api('PUT', $url, ['vendedor_id' => $this->propio->id, 'notas' => 'mismo'])->assertOk();
            $this->api('PUT', $url, ['vendedor_id' => (string) $this->propio->id])->assertOk();
            $this->api('PUT', $url, ['notas' => 'sin campo'])->assertOk();
            $this->assertSame($this->propio->id, $registro->fresh()->vendedor_id);
            $this->assertSame('sin campo', $registro->fresh()->notas);
        }
    }

    public function test_el_403_de_cambiar_vendedor_sale_en_ingles(): void
    {
        $this->actingUser->forceFill(['idioma' => 'en'])->save();

        $this->api('PUT', "clientes/{$this->c1->id}", ['vendedor_id' => $this->vendedor->id])
            ->assertForbidden()
            ->assertJsonPath('message', 'Only someone who assigns sales reps can change the sales rep.');
    }

    public function test_gerencia_cambia_vendedor_al_editar(): void
    {
        $this->gerencia();

        foreach ($this->propios() as $url => $registro) {
            $this->api('PUT', $url, ['vendedor_id' => $this->vendedor->id])->assertOk();
            $this->assertSame($this->vendedor->id, $registro->fresh()->vendedor_id);

            $this->api('PUT', $url, ['vendedor_id' => null])->assertOk();
            $this->assertNull($registro->fresh()->vendedor_id);
        }
    }

    public function test_apagado_editar_como_hoy(): void
    {
        $this->interruptor(false);

        foreach ($this->propios() as $url => $registro) {
            $this->api('PUT', $url, ['vendedor_id' => $this->vendedor->id])->assertOk();
            $this->assertSame($this->vendedor->id, $registro->fresh()->vendedor_id);
        }
    }

    public function test_vendedor_id_de_otra_empresa_422(): void
    {
        $ajeno = CrmVendedor::create([
            'empresa_id' => $this->crearOtraEmpresa()->id, 'nombre' => 'De otra empresa', 'activo' => true,
        ]);

        $enviar = function () use ($ajeno) {
            foreach ($this->altas() as $url => $nombre) {
                $this->api('POST', $url, ['nombre' => $nombre, 'vendedor_id' => $ajeno->id])
                    ->assertStatus(422)->assertJsonValidationErrors(['vendedor_id']);
            }
            foreach ($this->propios() as $url => $registro) {
                $this->api('PUT', $url, ['vendedor_id' => $ajeno->id])
                    ->assertStatus(422)->assertJsonValidationErrors(['vendedor_id']);
                $this->assertSame($this->propio->id, $registro->fresh()->vendedor_id);
            }
        };

        $this->interruptor(false);
        $enviar();

        $this->interruptor(true);
        $this->gerencia();
        $enviar();

        $this->assertSame(1, CrmCliente::count());
        $this->assertSame(1, CrmProspecto::count());
    }

    // ── Alta rápida ───────────────────────────────────────────────────────

    private function rapido(array $datos = []): TestResponse
    {
        return $this->api('POST', 'prospectos/rapido', ['nombre' => 'Prospecto rápido'] + $datos);
    }

    private function etiqueta(): CrmEtiquetaActividad
    {
        return CrmEtiquetaActividad::firstOrCreate(
            ['empresa_id' => $this->enterprise->id, 'nombre' => 'Seguimiento de cartera'],
            ['activo' => true],
        );
    }

    public function test_alta_rapida_del_vendedor_queda_suya(): void
    {
        $this->otorgarPermisosCrm('agenda', 'agenda', ['crear']);
        $envio = [
            'vendedor_id' => $this->vendedor->id,
            'primer_contacto' => [
                'tipo' => 'llamada', 'titulo' => 'Primer contacto',
                'fecha_inicio' => now()->addDay()->toDateTimeString(), 'etiqueta_id' => $this->etiqueta()->id,
            ],
        ];

        // Sin `mi-dia.equipo` y con él: lo que manda el cuerpo no cuenta.
        foreach (['sin equipo', 'con equipo'] as $caso) {
            if ($caso === 'con equipo') {
                $this->otorgarPermisosCrm('mi-dia', 'mi-dia', ['equipo']);
            }

            $respuesta = $this->rapido($envio)->assertCreated();

            $this->assertSame($this->propio->id, $this->vendedorDe($respuesta, 'data.prospecto'), $caso);
            $this->assertSame($this->propio->id, CrmAgenda::findOrFail($respuesta->json('data.evento.id'))->vendedor_id, $caso);
        }
    }

    public function test_alta_rapida_sin_ficha_no_crea(): void
    {
        $this->otorgarPermisosCrm('mi-dia', 'mi-dia', ['equipo']);
        $this->propio->update(['activo' => false]);

        $this->assertSinVendedorVinculado($this->rapido(['vendedor_id' => $this->vendedor->id]));
        $this->assertSinVendedorVinculado($this->rapido());
        $this->assertSame(1, CrmProspecto::count());
    }

    public function test_alta_rapida_de_gerencia_y_apagado_como_hoy(): void
    {
        $this->gerencia();
        // Elegir a otro sigue pidiendo `mi-dia.equipo`.
        $this->rapido(['vendedor_id' => $this->vendedor->id])->assertForbidden();
        $this->otorgarPermisosCrm('mi-dia', 'mi-dia', ['equipo']);
        $respuesta = $this->rapido(['vendedor_id' => $this->vendedor->id])->assertCreated();
        $this->assertSame($this->vendedor->id, $this->vendedorDe($respuesta, 'data.prospecto'));
    }

    public function test_alta_rapida_apagado_como_hoy(): void
    {
        $this->interruptor(false);

        $this->rapido(['vendedor_id' => $this->vendedor->id])->assertForbidden();
        $this->otorgarPermisosCrm('mi-dia', 'mi-dia', ['equipo']);
        $respuesta = $this->rapido(['vendedor_id' => $this->vendedor->id])->assertCreated();
        $this->assertSame($this->vendedor->id, $this->vendedorDe($respuesta, 'data.prospecto'));
    }

    // ── Mi día: prospecto nuevo ───────────────────────────────────────────

    private function permisosMiDia(): void
    {
        $this->otorgarPermisosCrm('mi-dia', 'mi-dia', ['ver']);
        $this->otorgarPermisosCrm('actividades', 'actividades', ['crear']);
        $this->otorgarPermisosCrm('oportunidades', 'oportunidades', ['crear']);
    }

    private function nuevaDeMiDia(array $datos = []): TestResponse
    {
        return $this->api('POST', 'mi-dia/actividades', $datos + [
            'prospecto_nuevo' => ['nombre' => 'Prospecto de Mi día'],
            'actividad' => ['tipo' => 'nota', 'descripcion' => 'x', 'etiqueta_id' => $this->etiqueta()->id],
        ]);
    }

    private function assertTodoDe(CrmVendedor $vendedor, TestResponse $respuesta): void
    {
        $this->assertSame($vendedor->id, CrmProspecto::findOrFail($respuesta->json('data.prospecto.id'))->vendedor_id);
        $this->assertSame($vendedor->id, CrmOportunidad::findOrFail($respuesta->json('data.oportunidad.id'))->vendedor_id);
        $this->assertSame($vendedor->id, CrmActividad::findOrFail($respuesta->json('data.actividad.id'))->vendedor_id);
    }

    public function test_mi_dia_prospecto_nuevo_del_vendedor_queda_suyo(): void
    {
        $this->permisosMiDia();

        $this->assertTodoDe($this->propio, $this->nuevaDeMiDia(['vendedor_id' => $this->vendedor->id])->assertCreated());

        $this->otorgarPermisosCrm('mi-dia', 'mi-dia', ['equipo']);
        $this->otorgarPermisosCrm('oportunidades', 'oportunidades', ['equipo']);
        $this->assertTodoDe($this->propio, $this->nuevaDeMiDia(['vendedor_id' => $this->vendedor->id])->assertCreated());
        $this->assertTodoDe($this->propio, $this->nuevaDeMiDia()->assertCreated());
    }

    public function test_mi_dia_prospecto_nuevo_sin_ficha_no_crea(): void
    {
        $this->permisosMiDia();
        $this->otorgarPermisosCrm('mi-dia', 'mi-dia', ['equipo']);
        $this->otorgarPermisosCrm('oportunidades', 'oportunidades', ['equipo']);
        $this->propio->update(['activo' => false]);

        $this->assertSinVendedorVinculado($this->nuevaDeMiDia(['vendedor_id' => $this->vendedor->id]));
        $this->assertSinVendedorVinculado($this->nuevaDeMiDia());
        $this->assertSame(1, CrmProspecto::count());
        $this->assertSame(0, CrmOportunidad::count());
    }

    public function test_mi_dia_prospecto_nuevo_de_gerencia_y_apagado_como_hoy(): void
    {
        $this->permisosMiDia();
        $this->otorgarPermisosCrm('mi-dia', 'mi-dia', ['equipo']);
        $this->otorgarPermisosCrm('oportunidades', 'oportunidades', ['equipo']);

        $this->interruptor(false);
        $this->assertTodoDe($this->vendedor, $this->nuevaDeMiDia(['vendedor_id' => $this->vendedor->id])->assertCreated());

        $this->interruptor(true);
        $this->gerencia();
        $this->assertTodoDe($this->vendedor, $this->nuevaDeMiDia(['vendedor_id' => $this->vendedor->id])->assertCreated());
    }

    // ── Convertir prospecto en cliente ────────────────────────────────────

    private function convertir(CrmProspecto $prospecto): TestResponse
    {
        return $this->api('POST', "prospectos/{$prospecto->id}/convertir-cliente");
    }

    private function assertClienteDe(CrmVendedor $vendedor, TestResponse $respuesta): void
    {
        $id = $respuesta->assertCreated()->json('data.id');

        $this->assertSame($vendedor->id, CrmCliente::findOrFail($id)->vendedor_id);
        $this->assertSame($vendedor->id, CrmActividad::where('entidad_type', CrmCliente::class)->where('entidad_id', $id)->value('vendedor_id'));
    }

    private function prospectoDelOtro(): CrmProspecto
    {
        return CrmProspecto::create([
            'empresa_id' => $this->enterprise->id, 'nombre' => 'Prospecto Ajeno', 'estatus' => 'nuevo',
            'vendedor_id' => $this->vendedor->id,
        ]);
    }

    public function test_vendedor_convierte_y_el_cliente_queda_suyo(): void
    {
        $this->assertClienteDe($this->propio, $this->convertir($this->p1));
    }

    public function test_sin_permiso_de_clientes_el_convertido_queda_en_la_ficha_propia(): void
    {
        // Ve todos los prospectos, pero no asigna clientes: no puede crearle un cliente a otro.
        $this->otorgarPermisosCrm('prospectos', 'prospectos', ['asignar_vendedor']);

        $this->assertClienteDe($this->propio, $this->convertir($this->prospectoDelOtro()));
    }

    public function test_convertir_sin_ficha_y_sin_permiso_de_clientes_no_crea(): void
    {
        $this->otorgarPermisosCrm('prospectos', 'prospectos', ['asignar_vendedor']);
        $this->propio->update(['activo' => false]);
        $ajeno = $this->prospectoDelOtro();

        $this->assertSinVendedorVinculado($this->convertir($ajeno));
        $this->assertSame(1, CrmCliente::count());
        $this->assertSame('nuevo', $ajeno->fresh()->estatus);
    }

    public function test_convertir_de_gerencia_y_apagado_hereda_el_vendedor(): void
    {
        $this->interruptor(false);
        $this->assertClienteDe($this->vendedor, $this->convertir($this->prospectoDelOtro()));

        $this->interruptor(true);
        $this->gerencia();
        $this->assertClienteDe($this->vendedor, $this->convertir($this->prospectoDelOtro()));
    }

    // ── Pendientes por asignar e importación ──────────────────────────────

    public function test_pendientes_requiere_asignar(): void
    {
        $this->api('GET', 'clientes/pendientes-asignar')
            ->assertForbidden()
            ->assertJsonPath('message', 'No tienes permiso para asignar vendedor a clientes.');

        $this->interruptor(false);
        $this->api('GET', 'clientes/pendientes-asignar')->assertOk();

        $this->interruptor(true);
        $this->otorgarPermisosCrm('clientes', 'clientes', ['asignar_vendedor']);
        $this->api('GET', 'clientes/pendientes-asignar')->assertOk();
    }

    private function revisar(): TestResponse
    {
        $libro = new Spreadsheet;
        $libro->getActiveSheet()->fromArray([['Clave', 'Razón Social'], [1, 'Comercial Propia']], null, 'A1');
        $ruta = tempnam(sys_get_temp_dir(), 'cli').'.xlsx';
        (new Xlsx($libro))->save($ruta);

        return $this->withHeaders($this->crmHeaders())->post(
            '/api/crm/clientes/importar/revisar',
            ['archivo' => new UploadedFile($ruta, 'clientes.xlsx', null, null, true)],
            ['Accept' => 'application/json'],
        );
    }

    public function test_importar_requiere_asignar(): void
    {
        Storage::fake('local');
        $importar = fn (string $token) => $this->api('POST', 'clientes/importar', ['token' => $token, 'vendedores' => []]);

        foreach ([$this->revisar(), $importar('cualquiera')] as $respuesta) {
            $respuesta->assertForbidden()->assertJsonPath('message', 'No tienes permiso para asignar vendedor a clientes.');
        }
        $this->assertSame([], Storage::disk('local')->allFiles());

        $this->interruptor(false);
        $importar($this->revisar()->assertOk()->json('data.token'))->assertOk();

        $this->interruptor(true);
        $this->otorgarPermisosCrm('clientes', 'clientes', ['asignar_vendedor']);
        $importar($this->revisar()->assertOk()->json('data.token'))->assertOk();
    }

    public function test_vendedor_id_que_no_es_un_id_da_422(): void
    {
        $this->gerencia();

        foreach ([true, false] as $encendido) {
            $this->interruptor($encendido);

            foreach (['clientes' => $this->c1, 'prospectos' => $this->p1] as $url => $entidad) {
                $envio = ['nombre' => 'Con arreglo', 'vendedor_id' => [$this->propio->id]];

                $this->api('POST', $url, $envio)->assertStatus(422)->assertJsonValidationErrors('vendedor_id');
                $this->api('PUT', "{$url}/{$entidad->id}", $envio)->assertStatus(422)->assertJsonValidationErrors('vendedor_id');
                $this->assertSame($this->propio->id, $entidad->fresh()->vendedor_id);
            }
        }
    }
}
