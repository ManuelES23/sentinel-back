<?php

use Illuminate\Support\Facades\Route;

// =====================================================
// RUTAS CRM — CRM Comercial
// Prefijo: /api/crm
// Middleware: auth:sanctum + idioma.crm (idioma del usuario, solo en el CRM)
// =====================================================
Route::middleware(['auth:sanctum', 'idioma.crm'])->prefix('crm')->group(function () {

    // -------------------------------------------------
    // CATÁLOGOS
    // vendedores, regiones, zonas, bodegas, productos
    // -------------------------------------------------
    // Vendedores (+ usuarios disponibles + toggle activo)
    Route::get('vendedores/usuarios-disponibles', [
        App\Http\Controllers\Api\CRM\VendedorController::class, 'usuariosDisponibles'
    ]);
    Route::patch('vendedores/{vendedor}/toggle-activo', [
        App\Http\Controllers\Api\CRM\VendedorController::class, 'toggleActivo'
    ]);
    Route::apiResource('vendedores', App\Http\Controllers\Api\CRM\VendedorController::class)
        ->parameters(['vendedores' => 'vendedor']);

    // Equipo comercial (spec 2026-11-01): roles que se suman + ficha de vendedor.
    // Las rutas de `vendedores` de arriba se quedan para el front anterior.
    Route::get('equipo', [App\Http\Controllers\Api\CRM\EquipoController::class, 'index']);
    Route::put('equipo', [App\Http\Controllers\Api\CRM\EquipoController::class, 'guardar']);
    Route::post('equipo/fichas/{vendedor}/ligar', [
        App\Http\Controllers\Api\CRM\EquipoController::class, 'ligar'
    ])->whereNumber('vendedor');

    // Regiones → Zonas → Bodegas (jerarquía geográfica)
    Route::apiResource('regiones', App\Http\Controllers\Api\CRM\RegionController::class)
        ->parameters(['regiones' => 'region']);
    Route::apiResource('zonas', App\Http\Controllers\Api\CRM\ZonaController::class)
        ->parameters(['zonas' => 'zona']);
    Route::apiResource('bodegas', App\Http\Controllers\Api\CRM\BodegaController::class)
        ->parameters(['bodegas' => 'bodega']);

    // Productos (+ typeahead + toggle activo)
    Route::get('productos/commodities', [
        App\Http\Controllers\Api\CRM\ProductoController::class, 'commodities'
    ]);
    Route::get('productos/opciones-cotizacion', [
        App\Http\Controllers\Api\CRM\ProductoController::class, 'opcionesCotizacion'
    ]);
    Route::get('productos/buscar', [
        App\Http\Controllers\Api\CRM\ProductoController::class, 'buscar'
    ]);
    Route::post('productos/importar/revisar', [
        App\Http\Controllers\Api\CRM\ImportacionCatalogoController::class, 'revisar'
    ]);
    Route::post('productos/importar', [
        App\Http\Controllers\Api\CRM\ImportacionCatalogoController::class, 'importar'
    ]);
    Route::patch('productos/{producto}/toggle-activo', [
        App\Http\Controllers\Api\CRM\ProductoController::class, 'toggleActivo'
    ]);
    Route::apiResource('productos', App\Http\Controllers\Api\CRM\ProductoController::class)
        ->parameters(['productos' => 'producto']);

    // Catálogo de marcas, líneas y sublíneas (CanAgro): lectura abierta, escrituras con catalogos.productos
    Route::prefix('catalogo-lineas')->group(function () {
        $c = App\Http\Controllers\Api\CRM\CatalogoLineasController::class;
        Route::get('/', [$c, 'index']);
        Route::post('marcas', [$c, 'storeMarca']);
        Route::put('marcas/{marca}', [$c, 'updateMarca'])->whereNumber('marca');
        Route::delete('marcas/{marca}', [$c, 'destroyMarca'])->whereNumber('marca');
        Route::post('lineas', [$c, 'storeLinea']);
        Route::put('lineas/{linea}', [$c, 'updateLinea'])->whereNumber('linea');
        Route::delete('lineas/{linea}', [$c, 'destroyLinea'])->whereNumber('linea');
        Route::post('lineas/{linea}/sublineas', [$c, 'storeSublinea'])->whereNumber('linea');
        Route::put('sublineas/{sublinea}', [$c, 'updateSublinea'])->whereNumber('sublinea');
        Route::delete('sublineas/{sublinea}', [$c, 'destroySublinea'])->whereNumber('sublinea');
    });

    // Calibres propios por producto (los agrícolas solo se leen) y presentaciones por commodity
    Route::get('productos/{producto}/calibres', [App\Http\Controllers\Api\CRM\CalibreProductoController::class, 'index']);
    Route::post('productos/{producto}/calibres', [App\Http\Controllers\Api\CRM\CalibreProductoController::class, 'store']);
    Route::put('productos/{producto}/calibres/{calibre}', [App\Http\Controllers\Api\CRM\CalibreProductoController::class, 'update']);
    Route::delete('productos/{producto}/calibres/{calibre}', [App\Http\Controllers\Api\CRM\CalibreProductoController::class, 'destroy']);
    Route::get('presentaciones', [App\Http\Controllers\Api\CRM\PresentacionController::class, 'index']);
    Route::post('presentaciones', [App\Http\Controllers\Api\CRM\PresentacionController::class, 'store']);
    Route::put('presentaciones/{presentacion}', [App\Http\Controllers\Api\CRM\PresentacionController::class, 'update']);
    Route::delete('presentaciones/{presentacion}', [App\Http\Controllers\Api\CRM\PresentacionController::class, 'destroy']);

    // Configuración comercial (descuento global + impuestos), un registro por empresa
    Route::get('configuracion-comercial', [
        App\Http\Controllers\Api\CRM\ConfiguracionComercialController::class, 'show'
    ]);
    Route::put('configuracion-comercial', [
        App\Http\Controllers\Api\CRM\ConfiguracionComercialController::class, 'update'
    ]);
    Route::post('configuracion-comercial/impuestos', [
        App\Http\Controllers\Api\CRM\ConfiguracionComercialController::class, 'storeImpuesto'
    ]);
    Route::put('configuracion-comercial/impuestos/{impuesto}', [
        App\Http\Controllers\Api\CRM\ConfiguracionComercialController::class, 'updateImpuesto'
    ]);
    Route::delete('configuracion-comercial/impuestos/{impuesto}', [
        App\Http\Controllers\Api\CRM\ConfiguracionComercialController::class, 'destroyImpuesto'
    ]);

    // Plantillas de WhatsApp por empresa (WhatsApp Fase 0). Lectura abierta
    // dentro del tenant; escribir exige catalogos.plantillas-whatsapp.
    Route::apiResource('plantillas-whatsapp', App\Http\Controllers\Api\CRM\PlantillaWhatsappController::class)
        ->parameters(['plantillas-whatsapp' => 'plantilla'])
        ->except(['show']);

    // Categorías y motivos de rechazo por empresa (spec 2026-10-23 §4.5).
    // Lectura abierta dentro del tenant; escribir exige catalogos.categorias-rechazo.
    Route::get('categorias-rechazo', [App\Http\Controllers\Api\CRM\CategoriaRechazoController::class, 'index']);
    Route::post('categorias-rechazo', [App\Http\Controllers\Api\CRM\CategoriaRechazoController::class, 'store']);
    Route::put('categorias-rechazo/{categoria}', [App\Http\Controllers\Api\CRM\CategoriaRechazoController::class, 'update']);
    Route::delete('categorias-rechazo/{categoria}', [App\Http\Controllers\Api\CRM\CategoriaRechazoController::class, 'destroy']);
    Route::post('categorias-rechazo/{categoria}/motivos', [App\Http\Controllers\Api\CRM\MotivoRechazoController::class, 'store']);
    Route::put('motivos-rechazo/{motivo}', [App\Http\Controllers\Api\CRM\MotivoRechazoController::class, 'update']);
    Route::delete('motivos-rechazo/{motivo}', [App\Http\Controllers\Api\CRM\MotivoRechazoController::class, 'destroy']);

    // Etiquetas de actividad por empresa (spec 2026-10-30 §8). Lectura abierta
    // dentro del tenant; escribir exige catalogos.etiquetas-actividad.
    Route::get('etiquetas-actividad', [App\Http\Controllers\Api\CRM\EtiquetaActividadController::class, 'index']);
    Route::post('etiquetas-actividad', [App\Http\Controllers\Api\CRM\EtiquetaActividadController::class, 'store']);
    Route::put('etiquetas-actividad/{etiqueta}', [App\Http\Controllers\Api\CRM\EtiquetaActividadController::class, 'update']);
    Route::delete('etiquetas-actividad/{etiqueta}', [App\Http\Controllers\Api\CRM\EtiquetaActividadController::class, 'destroy']);

    // -------------------------------------------------
    // PROSPECTOS
    // CRUD + convertir-cliente + asignar-vendedor
    // -------------------------------------------------
    Route::post('prospectos/{prospecto}/convertir-cliente', [
        App\Http\Controllers\Api\CRM\ProspectoController::class, 'convertirCliente'
    ]);
    Route::patch('prospectos/{prospecto}/asignar-vendedor', [
        App\Http\Controllers\Api\CRM\ProspectoController::class, 'asignarVendedor'
    ]);
    Route::post('prospectos/rapido', [
        App\Http\Controllers\Api\CRM\ProspectoController::class, 'storeRapido'
    ]);
    Route::apiResource('prospectos', App\Http\Controllers\Api\CRM\ProspectoController::class)
        ->parameters(['prospectos' => 'prospecto']);

    // -------------------------------------------------
    // CLIENTES
    // CRUD + resumen + asignar-vendedor + importar Excel (revisar → importar)
    // -------------------------------------------------
    Route::post('clientes/importar/revisar', [
        App\Http\Controllers\Api\CRM\ImportacionClientesController::class, 'revisar'
    ]);
    Route::post('clientes/importar', [
        App\Http\Controllers\Api\CRM\ImportacionClientesController::class, 'importar'
    ]);
    Route::get('clientes/{cliente}/resumen', [
        App\Http\Controllers\Api\CRM\ClienteController::class, 'resumen'
    ]);
    // Asignación en lote de los pendientes (antes del apiResource: si no,
    // «pendientes-asignar» se toma como {cliente}).
    Route::get('clientes/pendientes-asignar', [
        App\Http\Controllers\Api\CRM\ClienteController::class, 'pendientesAsignar'
    ]);
    Route::patch('clientes/asignar-vendedor', [
        App\Http\Controllers\Api\CRM\ClienteController::class, 'asignarVendedorLote'
    ]);
    Route::patch('clientes/{cliente}/asignar-vendedor', [
        App\Http\Controllers\Api\CRM\ClienteController::class, 'asignarVendedor'
    ]);
    Route::apiResource('clientes', App\Http\Controllers\Api\CRM\ClienteController::class)
        ->parameters(['clientes' => 'cliente']);

    // -------------------------------------------------
    // EMPRESAS EXTERNAS Y CONTACTOS
    // Contactos polimórficos: prospecto / cliente / empresa_externa
    // -------------------------------------------------
    Route::apiResource('empresas-externas', App\Http\Controllers\Api\CRM\EmpresaExternaController::class)
        ->parameters(['empresas-externas' => 'empresaExterna']);
    // Antes del apiResource: si no, "de-registro" se toma como {contacto}.
    Route::get('contactos/de-registro', [App\Http\Controllers\Api\CRM\ContactoController::class, 'deRegistro']);
    Route::apiResource('contactos', App\Http\Controllers\Api\CRM\ContactoController::class)
        ->parameters(['contactos' => 'contacto']);

    // -------------------------------------------------
    // ACTIVIDADES
    // CRUD polimórfico + timeline por entidad
    // (prospecto / cliente / oportunidad / empresa_externa)
    // -------------------------------------------------
    Route::apiResource('actividades', App\Http\Controllers\Api\CRM\ActividadController::class)
        ->parameters(['actividades' => 'actividad']);

    // Historial de actividades de UNA entidad puntual (paginado a 15, desc).
    // entidad_type: alias corto (prospecto|cliente|oportunidad|empresa_externa).
    Route::get('{entidad_type}/{entidad_id}/historial', [
        App\Http\Controllers\Api\CRM\ActividadController::class, 'historial'
    ])->whereNumber('entidad_id');

    // -------------------------------------------------
    // OPORTUNIDADES
    // CRUD (cambio de etapa se agrega en la Tarea 6)
    // -------------------------------------------------
    // Antes del apiResource: si no, "resumen" se toma como {oportunidad}.
    Route::get('oportunidades/resumen', [App\Http\Controllers\Api\CRM\OportunidadController::class, 'resumen']);
    // Abrir una oportunidad para un cliente o prospecto con lo mínimo (Nueva actividad).
    Route::post('oportunidades/rapida', [App\Http\Controllers\Api\CRM\OportunidadController::class, 'rapida']);
    Route::patch('oportunidades/{oportunidad}/cambiar-etapa', [
        App\Http\Controllers\Api\CRM\OportunidadController::class, 'cambiarEtapa'
    ]);
    // Corregir una etapa equivocada o reabrir (solo con la cartera por vendedor).
    Route::patch('oportunidades/{oportunidad}/regresar-etapa', [
        App\Http\Controllers\Api\CRM\OportunidadController::class, 'regresarEtapa'
    ]);
    // Deshacer una ganada por error (solo con la cartera por vendedor).
    Route::patch('oportunidades/{oportunidad}/corregir-ganada', [
        App\Http\Controllers\Api\CRM\OportunidadController::class, 'corregirGanada'
    ]);
    Route::patch('oportunidades/{oportunidad}/cobro', [
        App\Http\Controllers\Api\CRM\OportunidadController::class, 'cobro'
    ]);
    Route::get('oportunidades/{oportunidad}/compro-antes', [
        App\Http\Controllers\Api\CRM\OportunidadController::class, 'compraAntes'
    ]);
    Route::get('oportunidades/{oportunidad}/venta', [
        App\Http\Controllers\Api\CRM\VentaOportunidadController::class, 'show'
    ]);
    Route::post('oportunidades/{oportunidad}/ajustes', [
        App\Http\Controllers\Api\CRM\VentaOportunidadController::class, 'store'
    ]);
    Route::post('oportunidades/{oportunidad}/ajustes/{ajuste}/anular', [
        App\Http\Controllers\Api\CRM\VentaOportunidadController::class, 'anular'
    ]);
    Route::apiResource('oportunidades', App\Http\Controllers\Api\CRM\OportunidadController::class)
        ->parameters(['oportunidades' => 'oportunidad']);

    // -------------------------------------------------
    // COTIZACIONES
    // Anidadas a una Oportunidad — CRUD + enviar/aprobar/rechazar.
    // `GET cotizaciones` (sin oportunidad) es el listado global de la
    // empresa, usado por la vista de nivel superior del submódulo.
    // -------------------------------------------------
    Route::get('cotizaciones', [
        App\Http\Controllers\Api\CRM\CotizacionController::class, 'indexEmpresa'
    ]);
    Route::get('oportunidades/{oportunidad}/cotizaciones', [
        App\Http\Controllers\Api\CRM\CotizacionController::class, 'index'
    ]);
    Route::post('oportunidades/{oportunidad}/cotizaciones', [
        App\Http\Controllers\Api\CRM\CotizacionController::class, 'store'
    ]);
    Route::get('cotizaciones/{cotizacion}', [
        App\Http\Controllers\Api\CRM\CotizacionController::class, 'show'
    ]);
    Route::get('cotizaciones/{cotizacion}/versiones', [
        App\Http\Controllers\Api\CRM\CotizacionController::class, 'versiones'
    ]);
    Route::put('cotizaciones/{cotizacion}', [
        App\Http\Controllers\Api\CRM\CotizacionController::class, 'update'
    ]);
    Route::patch('cotizaciones/{cotizacion}/enviar', [
        App\Http\Controllers\Api\CRM\CotizacionController::class, 'enviar'
    ]);
    Route::post('cotizaciones/{cotizacion}/venta', [
        App\Http\Controllers\Api\CRM\CotizacionController::class, 'venta'
    ]);
    Route::patch('cotizaciones/{cotizacion}/aprobar', [
        App\Http\Controllers\Api\CRM\CotizacionController::class, 'aprobar'
    ]);
    Route::patch('cotizaciones/{cotizacion}/rechazar', [
        App\Http\Controllers\Api\CRM\CotizacionController::class, 'rechazar'
    ]);
    // Idioma del PDF: se cambia en cualquier estado, sin versión ni bitácora propia.
    Route::patch('cotizaciones/{cotizacion}/idioma', [
        App\Http\Controllers\Api\CRM\CotizacionController::class, 'idioma'
    ]);

    // -------------------------------------------------
    // PRESUPUESTOS
    // CRUD + resumen meta vs real + comparativo anual
    // -------------------------------------------------
    Route::get('presupuestos/resumen', [
        App\Http\Controllers\Api\CRM\PresupuestoController::class, 'resumenMensual'
    ]);
    Route::get('presupuestos/comparativo-anual', [
        App\Http\Controllers\Api\CRM\PresupuestoController::class, 'comparativoAnual'
    ]);
    Route::get('presupuestos', [
        App\Http\Controllers\Api\CRM\PresupuestoController::class, 'index'
    ]);
    Route::post('presupuestos', [
        App\Http\Controllers\Api\CRM\PresupuestoController::class, 'store'
    ]);
    Route::put('presupuestos/{presupuesto}', [
        App\Http\Controllers\Api\CRM\PresupuestoController::class, 'update'
    ]);

    // -------------------------------------------------
    // MI DÍA (fase 2)
    // Pantalla de inicio del vendedor: vencidos, hoy, tratos detenidos y
    // cotizaciones por vencer.
    // -------------------------------------------------
    Route::get('mi-dia', [
        App\Http\Controllers\Api\CRM\MiDiaController::class, 'index'
    ]);
    // Detalle de una oportunidad para el panel de Mi día (solo exige mi-dia.ver).
    Route::get('mi-dia/oportunidades/{oportunidad}', [
        App\Http\Controllers\Api\CRM\MiDiaController::class, 'oportunidad'
    ]);
    // «Nueva actividad»: prospecto + oportunidad + evento o actividad en una transacción.
    Route::post('mi-dia/actividades', [
        App\Http\Controllers\Api\CRM\MiDiaController::class, 'crearActividad'
    ]);

    Route::post('seguimientos', [
        App\Http\Controllers\Api\CRM\SeguimientoController::class, 'store'
    ]);

    // -------------------------------------------------
    // WHATSAPP (Fase 0, sin API): destinatarios y mensaje prellenado.
    // El registro de la actividad sigue siendo POST seguimientos.
    // -------------------------------------------------
    Route::get('whatsapp/destinatarios', [
        App\Http\Controllers\Api\CRM\WhatsAppController::class, 'destinatarios'
    ]);
    Route::post('whatsapp/renderizar', [
        App\Http\Controllers\Api\CRM\WhatsAppController::class, 'renderizar'
    ]);

    // -------------------------------------------------
    // AGENDA
    // CRUD + completar (genera Actividad automáticamente)
    // -------------------------------------------------
    Route::patch('agenda/{agenda}/completar', [
        App\Http\Controllers\Api\CRM\AgendaController::class, 'completar'
    ]);
    // Ligar un evento viejo (cliente, prospecto, interno u Outlook) a una oportunidad.
    Route::post('agenda/{agenda}/ligar', [
        App\Http\Controllers\Api\CRM\AgendaController::class, 'ligar'
    ]);
    Route::get('agenda', [
        App\Http\Controllers\Api\CRM\AgendaController::class, 'index'
    ]);
    Route::post('agenda', [
        App\Http\Controllers\Api\CRM\AgendaController::class, 'store'
    ]);
    Route::put('agenda/{agenda}', [
        App\Http\Controllers\Api\CRM\AgendaController::class, 'update'
    ]);
    Route::delete('agenda/{agenda}', [
        App\Http\Controllers\Api\CRM\AgendaController::class, 'destroy'
    ]);

    // -------------------------------------------------
    // DASHBOARD
    // Métricas y embudos (spec 2026-10-08 §6.2)
    // -------------------------------------------------
    Route::get('dashboard/kpis', [App\Http\Controllers\Api\CRM\DashboardController::class, 'kpis']);
    Route::get('dashboard/embudo', [App\Http\Controllers\Api\CRM\DashboardController::class, 'embudo']);
    Route::get('dashboard/embudo-conversion', [App\Http\Controllers\Api\CRM\DashboardController::class, 'embudoConversion']);
    Route::get('dashboard/tendencia', [App\Http\Controllers\Api\CRM\DashboardController::class, 'tendencia']);
    Route::get('dashboard/cumplimiento-metas', [App\Http\Controllers\Api\CRM\DashboardController::class, 'cumplimientoMetas']);
    Route::get('dashboard/cotizaciones', [App\Http\Controllers\Api\CRM\DashboardController::class, 'cotizaciones']);
    Route::get('dashboard/actividad', [App\Http\Controllers\Api\CRM\DashboardController::class, 'actividad']);
    Route::get('dashboard/ranking-vendedores', [App\Http\Controllers\Api\CRM\DashboardController::class, 'rankingVendedores']);
    Route::get('dashboard/detalle', [App\Http\Controllers\Api\CRM\DashboardController::class, 'detalle']);
    // Pérdidas por categoría de rechazo (spec 2026-10-23 §4.6)
    Route::get('dashboard/perdidas-por-categoria', [App\Http\Controllers\Api\CRM\DashboardController::class, 'perdidasPorCategoria']);
    Route::get('dashboard/perdidas-por-categoria/detalle', [App\Http\Controllers\Api\CRM\DashboardController::class, 'perdidasPorCategoriaDetalle']);
    // Ventas por línea del catálogo (CanAgro, spec 2026-11-10)
    Route::get('dashboard/ventas-por-linea', [App\Http\Controllers\Api\CRM\DashboardController::class, 'ventasPorLinea']);

    // -------------------------------------------------
    // INTEGRACIONES · DIALPAD
    // Listado/clasificación de llamadas importadas + sync manual bajo
    // demanda. Sin conexión por usuario -- una sola API key global.
    // -------------------------------------------------
    Route::get('integraciones/dialpad/llamadas', [
        App\Http\Controllers\Api\CRM\DialpadIntegracionController::class, 'index'
    ]);
    Route::patch('integraciones/dialpad/llamadas/{actividad}/clasificar', [
        App\Http\Controllers\Api\CRM\DialpadIntegracionController::class, 'clasificar'
    ]);
    Route::post('integraciones/dialpad/sincronizar', [
        App\Http\Controllers\Api\CRM\DialpadIntegracionController::class, 'sincronizar'
    ]);
    Route::get('integraciones/dialpad/estado', [
        App\Http\Controllers\Api\CRM\DialpadIntegracionController::class, 'estado'
    ]);

    // -------------------------------------------------
    // INTEGRACIONES · OUTLOOK
    // Conectar/desconectar la cuenta de Outlook propia y consultar su
    // estado. El callback público vive en routes/api.php, FUERA de
    // auth:sanctum -- ver nota en OutlookIntegracionController::callback().
    // -------------------------------------------------
    Route::get('integraciones/outlook/estado', [
        App\Http\Controllers\Api\CRM\OutlookIntegracionController::class, 'estado'
    ]);
    Route::get('integraciones/outlook/conectar', [
        App\Http\Controllers\Api\CRM\OutlookIntegracionController::class, 'conectar'
    ]);
    Route::delete('integraciones/outlook/desconectar', [
        App\Http\Controllers\Api\CRM\OutlookIntegracionController::class, 'desconectar'
    ]);

    // -------------------------------------------------
    // PERFILES DE PERMISOS
    // Vendedor / gerencia / administración aplicados de un paso a un
    // usuario. Solo administradores (se valida en el controlador).
    // -------------------------------------------------
    Route::get('perfiles', [
        App\Http\Controllers\Api\CRM\PerfilPermisosController::class, 'index'
    ]);
    Route::post('perfiles/usuarios/{user}', [
        App\Http\Controllers\Api\CRM\PerfilPermisosController::class, 'aplicar'
    ])->whereNumber('user');
    // Roles del Equipo comercial por persona y resumen para la columna CRM
    // del panel (spec 2026-11-01 §7). Solo administradores.
    Route::get('perfiles/resumen', [
        App\Http\Controllers\Api\CRM\PerfilPermisosController::class, 'resumen'
    ]);
    Route::get('perfiles/usuarios/{user}/roles', [
        App\Http\Controllers\Api\CRM\PerfilPermisosController::class, 'roles'
    ])->whereNumber('user');
    Route::put('perfiles/usuarios/{user}/roles', [
        App\Http\Controllers\Api\CRM\PerfilPermisosController::class, 'guardarRoles'
    ])->whereNumber('user');
});
