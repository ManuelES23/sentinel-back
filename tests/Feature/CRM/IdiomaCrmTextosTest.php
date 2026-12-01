<?php

namespace Tests\Feature\CRM;

use App\Models\CRM\CrmActividad;
use App\Models\CRM\CrmAgenda;
use App\Models\CRM\CrmCliente;
use App\Models\CRM\CrmConfiguracionComercial;
use App\Models\CRM\CrmContacto;
use App\Models\CRM\CrmCotizacion;
use App\Models\CRM\CrmOportunidad;
use App\Models\CRM\CrmProspecto;
use App\Models\CRM\CrmVendedor;
use App\Support\CRM\IdiomaCrm;
use App\Support\CRM\RangoDashboard;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Closure;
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
 * Los textos del back de las pantallas de trabajo salen en el idioma del
 * usuario (spec 2026-11-30): inglés para `en` y el español de siempre para `es`.
 */
class IdiomaCrmTextosTest extends TestCase
{
    use CreatesCrmFixtures;
    use RefreshDatabase;

    private CrmCliente $cliente;

    private CrmOportunidad $oportunidad;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCrmFixtures();
        Sanctum::actingAs($this->actingUser);

        $this->cliente = CrmCliente::create([
            'empresa_id' => $this->enterprise->id, 'nombre' => 'Cliente Uno', 'estatus' => 'activo',
            'vendedor_id' => $this->vendedor->id,
        ]);
        $this->oportunidad = CrmOportunidad::create([
            'empresa_id' => $this->enterprise->id, 'cliente_id' => $this->cliente->id,
            'vendedor_id' => $this->vendedor->id, 'nombre' => 'Oportunidad de prueba',
        ]);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        IdiomaCrm::establecer('es');
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
    }

    private function usuarioEn(string $idioma): void
    {
        $this->actingUser->forceFill(['idioma' => $idioma])->save();
    }

    private function api(string $metodo, string $url, array $datos = []): TestResponse
    {
        return $this->withHeaders($this->crmHeaders())->json($metodo, '/api/crm/'.$url, $datos);
    }

    /**
     * Repite la petición con el usuario en español y en inglés y compara el
     * texto que llega en `$ruta` de la respuesta.
     *
     * @param  Closure(): TestResponse  $peticion
     */
    private function assertEnAmbos(Closure $peticion, int $estado, string $es, string $en, string $ruta = 'message'): void
    {
        foreach (['es' => $es, 'en' => $en] as $idioma => $esperado) {
            $this->usuarioEn($idioma);
            $peticion()->assertStatus($estado)->assertJsonPath($ruta, $esperado);
        }
    }

    private function cotizacion(array $extra = []): CrmCotizacion
    {
        return CrmCotizacion::create(array_merge([
            'empresa_id' => $this->enterprise->id, 'oportunidad_id' => $this->oportunidad->id,
            'folio' => 'COT-00001', 'estado' => 'borrador', 'fecha_emision' => now()->toDateString(),
            'descuento_global_pct' => 0, 'subtotal' => 0, 'total' => 0,
        ], $extra));
    }

    private function vendedorPropio(): CrmVendedor
    {
        return CrmVendedor::create([
            'empresa_id' => $this->enterprise->id, 'user_id' => $this->actingUser->id,
            'nombre' => 'Vendedora Propia', 'activo' => true,
        ]);
    }

    // ── Cotizaciones ──────────────────────────────────────────────────────

    public function test_422_de_cotizacion(): void
    {
        $this->otorgarTodosLosPermisosCrm();
        $c = $this->cotizacion(['estado' => 'enviado']);

        $this->assertEnAmbos(
            fn () => $this->api('PATCH', "cotizaciones/{$c->id}/enviar"),
            422,
            'Solo una cotización en borrador se puede enviar.',
            'Only a draft quote can be sent.',
        );
    }

    public function test_403_de_cotizacion_de_otro_vendedor(): void
    {
        $this->otorgarPermisosCrm('cotizaciones', 'cotizaciones', ['ver']);
        $this->otorgarPermisosCrm('oportunidades', 'oportunidades', ['ver']);
        $this->vendedorPropio();
        $c = $this->cotizacion();

        $this->assertEnAmbos(
            fn () => $this->api('GET', "cotizaciones/{$c->id}"),
            403,
            'No puedes ver las cotizaciones de otro vendedor.',
            "You can't view another sales rep's quotes.",
        );
    }

    public function test_exito_de_cotizacion(): void
    {
        $this->otorgarTodosLosPermisosCrm();

        foreach (['es' => 'Cotización marcada como enviada', 'en' => 'Quote marked as sent'] as $idioma => $esperado) {
            $this->usuarioEn($idioma);
            $c = $this->cotizacion(['folio' => 'COT-'.$idioma]);
            $this->api('PATCH', "cotizaciones/{$c->id}/enviar")->assertOk()->assertJsonPath('message', $esperado);
        }
    }

    // ── Oportunidades ─────────────────────────────────────────────────────

    public function test_422_al_marcar_perdida_una_oportunidad_cerrada(): void
    {
        $this->otorgarTodosLosPermisosCrm();
        $this->oportunidad->update(['etapa' => 'cerrado_ganado', 'fecha_cierre_real' => now()]);

        $this->assertEnAmbos(
            fn () => $this->api('PATCH', "oportunidades/{$this->oportunidad->id}/cambiar-etapa", [
                'etapa' => 'cerrado_perdido', 'motivo_perdida' => 'Precio',
            ]),
            422,
            'Esta oportunidad ya está cerrada y su etapa no se puede volver a cambiar.',
            "This deal is already closed and its stage can't be changed again.",
        );
    }

    /** El front compara este texto («cotización aprobada» / «approved quote»). */
    public function test_422_al_ganar_sin_cotizacion_aprobada(): void
    {
        $this->otorgarTodosLosPermisosCrm();

        $this->assertEnAmbos(
            fn () => $this->api('PATCH', "oportunidades/{$this->oportunidad->id}/cambiar-etapa", ['etapa' => 'cerrado_ganado']),
            422,
            'Esta oportunidad no tiene una cotización aprobada. Aprueba una cotización o fuerza el cierre manual con "forzar".',
            "This deal doesn't have an approved quote. Approve a quote or force the close manually with \"forzar\".",
        );
    }

    public function test_403_de_oportunidades_de_otro_vendedor_y_sin_vendedor(): void
    {
        $this->otorgarPermisosCrm('oportunidades', 'oportunidades', ['ver']);

        $this->assertEnAmbos(
            fn () => $this->api('GET', 'oportunidades'),
            403,
            'Tu usuario no está vinculado a un vendedor activo.',
            "Your user isn't linked to an active sales rep.",
        );

        $this->vendedorPropio();
        $this->assertEnAmbos(
            fn () => $this->api('GET', "oportunidades?vendedor_id={$this->vendedor->id}"),
            403,
            'No puedes ver las oportunidades de otro vendedor.',
            "You can't view another sales rep's deals.",
        );
    }

    public function test_mensajes_de_validacion_propios_de_la_oportunidad_rapida(): void
    {
        $this->otorgarTodosLosPermisosCrm();

        $this->assertEnAmbos(
            fn () => $this->api('POST', 'oportunidades/rapida', []),
            422,
            'Elige un cliente o un prospecto.',
            'Choose a customer or a lead.',
            'errors.cliente_id.0',
        );
    }

    public function test_oportunidad_de_un_cliente_de_otro_vendedor(): void
    {
        $this->otorgarPermisosCrm('oportunidades', 'oportunidades', ['ver', 'crear']);
        $this->vendedorPropio();

        $this->assertEnAmbos(
            fn () => $this->api('POST', 'oportunidades/rapida', ['cliente_id' => $this->cliente->id]),
            403,
            'Este cliente es de Juan Pérez; pide que te lo reasignen.',
            'This customer belongs to Juan Pérez; ask to have it reassigned to you.',
        );

        $prospecto = CrmProspecto::create([
            'empresa_id' => $this->enterprise->id, 'nombre' => 'Prospecto Uno', 'vendedor_id' => $this->vendedor->id,
        ]);
        $this->assertEnAmbos(
            fn () => $this->api('POST', 'oportunidades/rapida', ['prospecto_id' => $prospecto->id]),
            403,
            'Este prospecto es de Juan Pérez; pide que te lo reasignen.',
            'This lead belongs to Juan Pérez; ask to have it reassigned to you.',
        );
    }

    // ── Agenda, actividades, seguimientos y Mi día ────────────────────────

    public function test_422_de_agenda(): void
    {
        $this->otorgarTodosLosPermisosCrm();

        $this->assertEnAmbos(
            fn () => $this->api('POST', 'agenda', [
                'tipo' => 'llamada', 'titulo' => 'Llamar', 'vendedor_id' => $this->vendedor->id,
                'fecha_inicio' => '2026-12-02 10:00:00', 'fecha_fin' => '2026-12-02 09:00:00',
            ]),
            422,
            'La fecha de fin debe ser posterior o igual a la fecha de inicio.',
            'The end date must be the same as or after the start date.',
            'errors.fecha_fin.0',
        );
    }

    public function test_403_de_agenda_sin_permiso_y_de_otro_vendedor(): void
    {
        $this->assertEnAmbos(
            fn () => $this->api('GET', "agenda?vendedor_id={$this->vendedor->id}"),
            403,
            'No tienes permiso para ver la agenda.',
            "You don't have permission to view the calendar.",
        );

        $this->otorgarPermisosCrm('agenda', 'agenda', ['ver']);
        $this->vendedorPropio();
        $this->assertEnAmbos(
            fn () => $this->api('GET', "agenda?vendedor_id={$this->vendedor->id}"),
            403,
            'No puedes ver o modificar la agenda de otro vendedor.',
            "You can't view or change another sales rep's calendar.",
        );
    }

    public function test_422_de_seguimiento_y_de_su_etiqueta(): void
    {
        $this->otorgarTodosLosPermisosCrm();
        $cuerpo = ['entidad_tipo' => 'oportunidad', 'entidad_id' => $this->oportunidad->id];

        $this->assertEnAmbos(
            fn () => $this->api('POST', 'seguimientos', $cuerpo),
            422,
            'Registra lo que pasó o programa un siguiente paso.',
            'Log what happened or schedule a next step.',
            'errors.actividad.0',
        );
        $this->assertEnAmbos(
            fn () => $this->api('POST', 'seguimientos', $cuerpo + [
                'actividad' => ['tipo' => 'nota', 'descripcion' => 'Algo'],
            ]),
            422,
            'Elige una etiqueta válida.',
            'Choose a valid purpose.',
        );
    }

    public function test_422_de_captura_directa_en_un_cliente(): void
    {
        $this->otorgarTodosLosPermisosCrm();

        $this->assertEnAmbos(
            fn () => $this->api('POST', 'actividades', [
                'entidad_tipo' => 'cliente', 'entidad_id' => $this->cliente->id, 'tipo' => 'nota',
                'descripcion' => 'Algo', 'fecha_actividad' => now()->toDateTimeString(),
            ]),
            422,
            'Elige una oportunidad o abre una nueva para este cliente.',
            'Choose a deal or open a new one for this customer.',
            'errors.entidad_tipo.0',
        );
    }

    public function test_historial_de_actividades_con_tipo_invalido(): void
    {
        $this->assertEnAmbos(
            fn () => $this->api('GET', 'cosa/1/historial'),
            422,
            'Tipo de entidad no válido.',
            'Invalid record type.',
        );
    }

    public function test_422_de_nueva_actividad_de_mi_dia(): void
    {
        $this->otorgarTodosLosPermisosCrm();

        $this->assertEnAmbos(
            fn () => $this->api('POST', 'mi-dia/actividades', []),
            422,
            'Elige un solo origen: prospecto nuevo, cliente, prospecto u oportunidad.',
            'Choose a single source: new lead, customer, lead or deal.',
            'errors.origen.0',
        );
    }

    public function test_usuario_sin_vendedor_en_mi_dia(): void
    {
        $this->otorgarPermisosCrm('mi-dia', 'mi-dia', ['ver']);

        $this->assertEnAmbos(
            fn () => $this->api('GET', 'mi-dia'),
            422,
            'Tu usuario no está vinculado a un vendedor. Pide a tu administrador que te dé de alta.',
            "Your user isn't linked to a sales rep. Ask your administrator to set you up.",
        );
        $this->assertEnAmbos(
            fn () => $this->api('GET', "mi-dia?vendedor_id={$this->vendedor->id}"),
            403,
            'No puedes ver ni asignar trabajo de otro vendedor.',
            "You can't view or assign another sales rep's work.",
        );
    }

    public function test_roles_de_los_destinatarios_de_whatsapp(): void
    {
        $this->otorgarTodosLosPermisosCrm();
        $this->cliente->update(['telefono' => '6681234567']);
        CrmContacto::create([
            'empresa_id' => $this->enterprise->id, 'entidad_type' => CrmCliente::class,
            'entidad_id' => $this->cliente->id, 'nombre' => 'Ana Uno', 'es_principal' => true,
        ]);
        CrmContacto::create([
            'empresa_id' => $this->enterprise->id, 'entidad_type' => CrmCliente::class,
            'entidad_id' => $this->cliente->id, 'nombre' => 'Beto Dos', 'cargo' => 'Logística', 'es_principal' => false,
        ]);
        $pedir = fn () => $this->api('GET', "whatsapp/destinatarios?entidad_tipo=cliente&entidad_id={$this->cliente->id}");

        $this->assertEnAmbos($pedir, 200, 'Cliente', 'Customer', 'data.destinatarios.0.rol');
        $this->assertEnAmbos($pedir, 200, 'Contacto · principal', 'Contact · primary', 'data.destinatarios.1.rol');
        // El puesto lo capturó la gente: no se traduce.
        $this->assertEnAmbos($pedir, 200, 'Logística', 'Logística', 'data.destinatarios.2.rol');
    }

    // ── Clientes, prospectos, contactos y empresas ────────────────────────

    private function archivo(array $filas, array $encabezados): UploadedFile
    {
        $libro = new Spreadsheet;
        $hoja = $libro->getActiveSheet();
        $hoja->fromArray($encabezados, null, 'A1');
        $hoja->fromArray($filas, null, 'A2', true);
        $ruta = tempnam(sys_get_temp_dir(), 'idi').'.xlsx';
        (new Xlsx($libro))->save($ruta);

        return new UploadedFile($ruta, 'clientes.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    private function revisar(UploadedFile $archivo): TestResponse
    {
        return $this->withHeaders($this->crmHeaders())
            ->post('/api/crm/clientes/importar/revisar', ['archivo' => $archivo], ['Accept' => 'application/json']);
    }

    public function test_422_al_importar_un_archivo_invalido(): void
    {
        Storage::fake('local');
        $this->otorgarTodosLosPermisosCrm();

        $this->assertEnAmbos(
            fn () => $this->revisar(UploadedFile::fake()->create('clientes.txt', 2, 'text/plain')),
            422,
            'El archivo debe ser Excel (.xlsx).',
            'The file must be an Excel file (.xlsx).',
            'errors.archivo.0',
        );
        $this->assertEnAmbos(
            fn () => $this->revisar($this->archivo([['x']], ['Otra cosa'])),
            422,
            'El archivo no tiene las columnas Clave y Razón Social.',
            "The file doesn't have the Customer Code (Clave) and Company Name (Razón Social) columns.",
        );
    }

    /** Los problemas de la revisión salen en el idioma de cada petición: la caché no guarda textos. */
    public function test_problemas_de_la_revision_y_revision_vencida(): void
    {
        Storage::fake('local');
        $this->otorgarTodosLosPermisosCrm();
        $filas = [['A1', 'Uno'], ['A1', 'Dos'], ['', 'Tres']];
        $pedir = fn () => $this->revisar($this->archivo($filas, ['Clave', 'Razón Social']));

        $this->assertEnAmbos($pedir, 200, 'Archivo revisado', 'File reviewed');
        $this->assertEnAmbos($pedir, 200, 'Clave repetida en el archivo (fila 2)', 'Duplicate customer code in the file (row 2)', 'data.resumen.problemas.0.motivo');
        $this->assertEnAmbos($pedir, 200, 'Falta la clave', 'Missing customer code', 'data.resumen.problemas.1.motivo');
        // El front compara este texto con el de ImportarClientesModal.
        $this->assertEnAmbos(
            fn () => $this->api('POST', 'clientes/importar', ['token' => 'no-existe', 'vendedores' => []]),
            422,
            'La revisión venció; vuelve a subir el archivo.',
            'The review expired; upload the file again.',
        );
    }

    public function test_las_notas_de_la_importacion_se_guardan_en_espanol(): void
    {
        Storage::fake('local');
        $this->otorgarTodosLosPermisosCrm();
        $this->usuarioEn('en');
        $archivo = $this->archivo([['A1', 'Uno', 'Calle 1']], ['Clave', 'Razón Social', 'Dirección']);
        $token = $this->revisar($archivo)->assertOk()->json('data.token');

        $this->api('POST', 'clientes/importar', ['token' => $token, 'vendedores' => []])
            ->assertOk()->assertJsonPath('message', 'Customers imported');

        $this->assertSame('Dirección: Calle 1', CrmCliente::where('clave', 'A1')->value('notas'));
    }

    public function test_422_al_asignar_vendedor_en_lote(): void
    {
        $this->otorgarTodosLosPermisosCrm();

        $this->assertEnAmbos(
            fn () => $this->api('PATCH', 'clientes/asignar-vendedor', [
                'cliente_ids' => range(1, 501), 'vendedor_id' => $this->vendedor->id,
            ]),
            422,
            'Asigna como máximo 500 clientes a la vez.',
            'Assign at most 500 customers at a time.',
            'errors.cliente_ids.0',
        );
    }

    public function test_asignar_vendedor_responde_en_ingles_y_guarda_la_nota_en_espanol(): void
    {
        $this->otorgarTodosLosPermisosCrm();
        $this->cliente->update(['vendedor_id' => null]);
        $this->usuarioEn('en');

        $this->api('PATCH', 'clientes/asignar-vendedor', [
            'cliente_ids' => [$this->cliente->id], 'vendedor_id' => $this->vendedor->id,
        ])->assertOk()->assertJsonPath('message', 'Sales rep assigned to 1 customer');

        $this->assertSame('Vendedor asignado: Juan Pérez', CrmActividad::latest('id')->value('descripcion'));

        $this->api('PATCH', 'clientes/asignar-vendedor', [
            'cliente_ids' => [$this->cliente->id], 'vendedor_id' => $this->vendedor->id,
        ])->assertOk()->assertJsonPath('message', 'Sales rep assigned to 0 customers');
    }

    public function test_422_y_exito_de_prospectos(): void
    {
        $this->otorgarTodosLosPermisosCrm();
        $this->vendedorPropio();
        CrmProspecto::create(['empresa_id' => $this->enterprise->id, 'nombre' => 'Repetido', 'email' => 'a@example.com']);

        $this->assertEnAmbos(
            fn () => $this->api('POST', 'prospectos/rapido', ['nombre' => 'Otro', 'email' => 'a@example.com']),
            422,
            'Ya existe un prospecto con este correo.',
            'A lead with this email already exists.',
            'errors.email.0',
        );
        $this->assertEnAmbos(
            fn () => $this->api('POST', 'prospectos', ['nombre' => 'Nuevo']),
            201,
            'Prospecto creado exitosamente',
            'Lead created successfully',
        );
    }

    public function test_mensajes_de_contactos_y_empresas_externas(): void
    {
        $this->otorgarTodosLosPermisosCrm();

        $this->assertEnAmbos(
            fn () => $this->api('POST', 'contactos', [
                'entidad_tipo' => 'cliente', 'entidad_id' => 999999, 'nombre' => 'Nadie',
            ]),
            404,
            'La entidad relacionada no existe o no pertenece a la empresa.',
            "The related record doesn't exist or doesn't belong to this company.",
        );
        $this->assertEnAmbos(
            fn () => $this->api('POST', 'empresas-externas', ['razon_social' => 'Fletes SA']),
            201,
            'Empresa externa creada correctamente',
            'Company created successfully',
        );
    }

    public function test_el_mensaje_por_omision_y_el_contexto_de_empresa(): void
    {
        $this->assertEnAmbos(fn () => $this->api('GET', 'clientes'), 200, 'Operación exitosa', 'Success');
        $this->assertEnAmbos(fn () => $this->api('GET', 'contactos'), 200, 'Operación exitosa', 'Success');
        $this->assertEnAmbos(
            fn () => $this->withHeaders(['X-Enterprise-Id' => 999999])->getJson('/api/crm/prospectos'),
            403,
            'No se pudo determinar el contexto de empresa.',
            "We couldn't determine the company context.",
        );
    }

    // ── Venta y ajustes ───────────────────────────────────────────────────

    public function test_422_de_ajustes_de_venta(): void
    {
        $this->otorgarTodosLosPermisosCrm();
        $pedir = fn () => $this->api('POST', "oportunidades/{$this->oportunidad->id}/ajustes", []);

        $this->assertEnAmbos($pedir, 422,
            'Esta empresa no registra lo vendido por renglón.',
            "This company doesn't record sales line by line.",
        );

        CrmConfiguracionComercial::paraEmpresa($this->enterprise->id)->update(['cotizacion_por_caja' => true]);
        $this->assertEnAmbos($pedir, 422,
            'Esta oportunidad no tiene una venta registrada.',
            "This deal doesn't have a recorded sale.",
        );
    }

    public function test_errores_por_campo_de_venta_y_ajuste_y_nota_guardada_en_espanol(): void
    {
        $this->otorgarTodosLosPermisosCrm();
        CrmConfiguracionComercial::paraEmpresa($this->enterprise->id)->update(['cotizacion_por_caja' => true]);
        $c = $this->cotizacion(['estado' => 'enviado']);
        $linea = $c->lineas()->create([
            'oportunidad_id' => $this->oportunidad->id,
            'producto_id' => \App\Models\CRM\CrmProducto::create([
                'empresa_id' => $this->enterprise->id, 'nombre' => 'Mango', 'precio' => 10,
            ])->id,
            'descripcion' => 'Mango', 'cantidad' => 5, 'precio_unitario' => 10,
        ]);

        $this->assertEnAmbos(
            fn () => $this->api('POST', "cotizaciones/{$c->id}/venta", ['renglones' => []]),
            422,
            'Indica el resultado de cada renglón de la cotización.',
            'Enter the result for each line of the quote.',
            'errors.renglones.0',
        );

        $this->usuarioEn('en');
        $this->api('POST', "cotizaciones/{$c->id}/venta", [
            'renglones' => [['linea_id' => $linea->id, 'vendido' => true]],
        ])->assertOk()->assertJsonPath('message', 'Sale recorded');
        $this->assertStringStartsWith('Venta registrada: COT-00001', CrmActividad::latest('id')->value('descripcion'));

        $renglon = \App\Models\CRM\CrmOportunidadVentaRenglon::firstOrFail();
        $this->assertEnAmbos(
            fn () => $this->api('POST', "oportunidades/{$this->oportunidad->id}/ajustes", [
                'venta_renglon_id' => $renglon->id, 'tipo' => 'rechazo', 'cajas' => 9,
            ]),
            422,
            'No puedes rechazar más de 5 cajas.',
            "You can't reject more than 5 boxes.",
            'errors.cajas.0',
        );
    }

    // ── Dashboard ─────────────────────────────────────────────────────────

    public function test_etiqueta_del_periodo_anterior_del_dashboard(): void
    {
        $this->otorgarTodosLosPermisosCrm();
        Carbon::setTestNow('2026-10-08 12:00:00');
        CarbonImmutable::setTestNow('2026-10-08 12:00:00');

        $this->assertEnAmbos(
            fn () => $this->api('GET', 'dashboard/kpis'),
            200,
            'vs sep al día 8',
            'vs Sep through day 8',
            'data.rango.etiquetaAnterior',
        );
        $this->assertEnAmbos(
            fn () => $this->api('GET', 'dashboard/detalle?tipo=ganadas&etapa=prospecto'),
            422,
            'Las oportunidades ganadas no se filtran por etapa.',
            "Won deals can't be filtered by stage.",
            'errors.etapa.0',
        );
    }

    public function test_etiquetas_de_todos_los_periodos(): void
    {
        CarbonImmutable::setTestNow('2026-10-08 12:00:00');
        $casos = [
            ['mes_anterior', null, null, 'vs ago', 'vs Aug'],
            ['trimestre', null, null, 'vs trimestre anterior', 'vs previous quarter'],
            ['anio', null, null, 'vs 2025 a la misma fecha', 'vs 2025 to the same date'],
            ['personalizado', '2026-10-01', '2026-10-08', 'vs 23 sep – 30 sep', 'vs Sep 23 – Sep 30'],
        ];

        foreach ($casos as [$periodo, $desde, $hasta, $es, $en]) {
            foreach (['es' => $es, 'en' => $en] as $idioma => $esperado) {
                IdiomaCrm::establecer($idioma);
                $this->assertSame($esperado, RangoDashboard::desdePeriodo($periodo, $desde, $hasta)->etiquetaAnterior);
            }
        }
    }

    public function test_los_eventos_de_agenda_guardados_no_cambian_de_idioma(): void
    {
        $this->otorgarTodosLosPermisosCrm();
        $this->usuarioEn('en');
        $evento = CrmAgenda::create([
            'empresa_id' => $this->enterprise->id, 'vendedor_id' => $this->vendedor->id, 'tipo' => 'tarea',
            'titulo' => 'Enviar muestras', 'fecha_inicio' => now(), 'fecha_fin' => now()->addHour(),
        ]);

        $this->api('PATCH', "agenda/{$evento->id}/completar")
            ->assertOk()
            ->assertJsonPath('message', 'Event marked as complete')
            ->assertJsonPath('data.titulo', 'Enviar muestras');
        $this->assertEnAmbos(
            fn () => $this->api('PATCH', "agenda/{$evento->id}/completar"),
            422,
            'Este evento ya fue marcado como completado.',
            'This event was already marked as complete.',
        );
    }
}
