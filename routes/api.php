<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

// Ruta de autenticación para broadcasting (WebSockets). No registrar las
// cabeceras: incluyen el token Bearer del usuario.
Route::post('broadcasting/auth', function (Request $request) {
    return Broadcast::auth($request);
})->middleware('auth:sanctum');

// Rutas de autenticación
Route::prefix('auth')->group(function () {
    Route::post('login', [App\Http\Controllers\Api\AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('register', [App\Http\Controllers\Api\AuthController::class, 'register']);
    Route::middleware('auth:sanctum')->group(function () {
        Route::post('logout', [App\Http\Controllers\Api\AuthController::class, 'logout']);
        Route::get('user', [App\Http\Controllers\Api\AuthController::class, 'user']);
    });
});

// Descarga de respaldos de la BD: enlace firmado de 5 min que genera
// admin/backups/{backup}/download-url (solo superadmin). Firma relativa para
// que valga aunque el proxy cambie http/https o el host.
Route::get('backups/{backup}/download', [App\Http\Controllers\Api\Admin\DatabaseBackupController::class, 'download'])
    ->whereNumber('backup')
    ->middleware(['throttle:30,1', 'signed:relative'])
    ->name('backups.download');

// Rutas protegidas
Route::middleware('auth:sanctum')->group(function () {

    // Requisitos de contraseña vigentes (también en la pantalla de cambio obligatorio)
    Route::get('password-policy', [App\Http\Controllers\Api\PasswordPolicyController::class, 'show']);

    // Rutas de perfil del usuario autenticado
    Route::prefix('profile')->group(function () {
        Route::get('/', [App\Http\Controllers\Api\ProfileController::class, 'show']);
        Route::put('/', [App\Http\Controllers\Api\ProfileController::class, 'update']);
        Route::post('/', [App\Http\Controllers\Api\ProfileController::class, 'update']); // Para FormData
        Route::put('/password', [App\Http\Controllers\Api\ProfileController::class, 'changePassword']);
        Route::put('/idioma', [App\Http\Controllers\Api\ProfileController::class, 'actualizarIdioma']);
        Route::post('/vacation-request', [App\Http\Controllers\Api\ProfileController::class, 'requestVacation']);
        Route::delete('/vacation-request/{vacationRequest}', [App\Http\Controllers\Api\ProfileController::class, 'cancelVacationRequest']);
        Route::get('/vacation-history', [App\Http\Controllers\Api\ProfileController::class, 'vacationHistory']);

        // Outlook de quien autoriza vacaciones (el callback es el público del CRM, que reparte por `proposito`)
        Route::get('/outlook-vacaciones', [App\Http\Controllers\Api\ProfileOutlookVacacionesController::class, 'estado']);
        Route::get('/outlook-vacaciones/conectar', [App\Http\Controllers\Api\ProfileOutlookVacacionesController::class, 'conectar']);
        Route::post('/outlook-vacaciones/sincronizar', [App\Http\Controllers\Api\ProfileOutlookVacacionesController::class, 'sincronizar']);
        Route::delete('/outlook-vacaciones', [App\Http\Controllers\Api\ProfileOutlookVacacionesController::class, 'desconectar']);
    });

    // Rutas de pendientes por aprobar
    Route::prefix('pending-approvals')->group(function () {
        Route::get('/', [App\Http\Controllers\Api\PendingApprovalController::class, 'index']);
        Route::get('/summary', [App\Http\Controllers\Api\PendingApprovalController::class, 'summary']);
        Route::get('/history', [App\Http\Controllers\Api\PendingApprovalController::class, 'history']);
        Route::get('/{type}/{id}', [App\Http\Controllers\Api\PendingApprovalController::class, 'show']);
        Route::post('/{type}/{id}/approve', [App\Http\Controllers\Api\PendingApprovalController::class, 'approve']);
        Route::post('/{type}/{id}/reject', [App\Http\Controllers\Api\PendingApprovalController::class, 'reject']);
    });

    // Rutas de notificaciones del sistema
    Route::prefix('notifications')->group(function () {
        Route::get('/', [App\Http\Controllers\Api\NotificationController::class, 'index']);
        Route::get('/count', [App\Http\Controllers\Api\NotificationController::class, 'count']);
        Route::post('/read-all', [App\Http\Controllers\Api\NotificationController::class, 'markAllAsRead']);
        Route::post('/dismiss-read', [App\Http\Controllers\Api\NotificationController::class, 'dismissAllRead']);
        Route::post('/{id}/read', [App\Http\Controllers\Api\NotificationController::class, 'markAsRead']);
        Route::post('/{id}/dismiss', [App\Http\Controllers\Api\NotificationController::class, 'dismiss']);
    });

    // Rutas de administración de usuarios — solo administradores.
    // Sin este guard cualquier usuario podía hacer PUT /users/{su_id} con
    // role=admin y saltarse el resto de los guards de administración.
    Route::middleware('admin')->group(function () {
        Route::apiResource('users', App\Http\Controllers\Api\UserController::class);
        Route::post('users/{user}/reset-password', [App\Http\Controllers\Api\UserController::class, 'resetPassword']);
        Route::get('users-employees-available', [App\Http\Controllers\Api\UserController::class, 'employeesWithoutUser']);
        Route::get('users/{user}/almacenes', [App\Http\Controllers\Api\Admin\UserAlmacenController::class, 'index']);
    });
    Route::put('users/{user}/almacenes', [App\Http\Controllers\Api\Admin\UserAlmacenController::class, 'update'])
        ->middleware('admin:gestiona');

    // Rutas de empresas: lectura para cualquier usuario (el selector de empresa
    // la usa), escritura solo administradores.
    Route::apiResource('enterprises', App\Http\Controllers\Api\EnterpriseController::class)->only(['index', 'show']);
    Route::middleware('admin')->group(function () {
        Route::apiResource('enterprises', App\Http\Controllers\Api\EnterpriseController::class)->only(['store', 'update', 'destroy']);
    });
    Route::get('enterprises/{enterprise}/logo-data', [App\Http\Controllers\Api\EnterpriseController::class, 'logoData']);
    Route::get('enterprises/{enterprise}/applications', [App\Http\Controllers\Api\EnterpriseController::class, 'applications']);
    Route::get('enterprises/{enterprise}/profile', [App\Http\Controllers\Api\EnterpriseController::class, 'profile']);

    // Rutas de aplicaciones (lectura abierta; escritura solo administradores)
    Route::prefix('applications')->group(function () {
        Route::get('/', [App\Http\Controllers\Api\ApplicationController::class, 'index']);
        Route::get('/{application}', [App\Http\Controllers\Api\ApplicationController::class, 'show']);
        Route::get('/{application}/modules', [App\Http\Controllers\Api\ModuleController::class, 'byApplication']);
        Route::middleware('admin')->group(function () {
            Route::post('/', [App\Http\Controllers\Api\ApplicationController::class, 'store']);
            Route::put('/{application}', [App\Http\Controllers\Api\ApplicationController::class, 'update']);
            Route::delete('/{application}', [App\Http\Controllers\Api\ApplicationController::class, 'destroy']);
        });
    });

    // Rutas de módulos (lectura abierta; escritura solo administradores)
    Route::prefix('modules')->group(function () {
        Route::get('/', [App\Http\Controllers\Api\ModuleController::class, 'index']);
        Route::get('/{module}', [App\Http\Controllers\Api\ModuleController::class, 'show']);
        Route::get('/{module}/submodules', [App\Http\Controllers\Api\SubmoduleController::class, 'byModule']);
        Route::middleware('admin')->group(function () {
            Route::post('/', [App\Http\Controllers\Api\ModuleController::class, 'store']);
            Route::put('/{module}', [App\Http\Controllers\Api\ModuleController::class, 'update']);
            Route::delete('/{module}', [App\Http\Controllers\Api\ModuleController::class, 'destroy']);
            Route::post('/reorder', [App\Http\Controllers\Api\ModuleController::class, 'reorder']);
        });
    });

    // Rutas de submódulos (lectura abierta; escritura solo administradores)
    Route::prefix('submodules')->group(function () {
        Route::get('/', [App\Http\Controllers\Api\SubmoduleController::class, 'index']);
        Route::get('/{submodule}', [App\Http\Controllers\Api\SubmoduleController::class, 'show']);
        Route::middleware('admin')->group(function () {
            Route::post('/', [App\Http\Controllers\Api\SubmoduleController::class, 'store']);
            Route::put('/{submodule}', [App\Http\Controllers\Api\SubmoduleController::class, 'update']);
            Route::delete('/{submodule}', [App\Http\Controllers\Api\SubmoduleController::class, 'destroy']);
            Route::post('/reorder', [App\Http\Controllers\Api\SubmoduleController::class, 'reorder']);
        });
    });

    // Rutas de permisos de usuario (legacy): consultar los propios o, si es
    // administrador, los de cualquiera; asignar/revocar solo administradores
    // que puedan gestionar a ese usuario (UserPolicy).
    Route::prefix('users/{user}/permissions')->group(function () {
        Route::get('/', [App\Http\Controllers\Api\UserPermissionController::class, 'index'])->middleware('admin:self');
        Route::get('/available', [App\Http\Controllers\Api\UserPermissionController::class, 'getAvailablePermissions'])->middleware('admin');
        Route::middleware('admin:gestiona')->group(function () {
            Route::post('/bulk', [App\Http\Controllers\Api\UserPermissionController::class, 'assignBulkPermissions']);
            Route::post('/module', [App\Http\Controllers\Api\UserPermissionController::class, 'assignModulePermission']);
            Route::post('/submodule', [App\Http\Controllers\Api\UserPermissionController::class, 'assignSubmodulePermission']);
            Route::delete('/module/{module}', [App\Http\Controllers\Api\UserPermissionController::class, 'revokeModulePermission']);
            Route::delete('/submodule/{submodule}', [App\Http\Controllers\Api\UserPermissionController::class, 'revokeSubmodulePermission']);
        });
    });

    // =====================================================
    // RUTAS DE PERMISOS JERÁRQUICOS
    // Sistema de permisos: Usuario → Empresa → Aplicación → Módulo → Submódulo → Permisos
    // =====================================================

    // Obtener jerarquía completa de una empresa (la usa WorkspaceContext para
    // cualquier usuario, no solo el panel de administración)
    Route::get('/enterprises/{enterprise}/hierarchy', [App\Http\Controllers\Api\HierarchicalPermissionController::class, 'getEnterpriseHierarchy']);

    // Gestión de tipos de permisos de submódulos (escritura solo administradores)
    Route::post('/submodules/permission-types/bulk-defaults', [App\Http\Controllers\Api\HierarchicalPermissionController::class, 'createDefaultPermissionsForAll'])->middleware('admin');
    Route::prefix('submodules/{submodule}/permission-types')->group(function () {
        Route::get('/', [App\Http\Controllers\Api\HierarchicalPermissionController::class, 'getSubmodulePermissionTypes']);
        Route::middleware('admin')->group(function () {
            Route::post('/', [App\Http\Controllers\Api\HierarchicalPermissionController::class, 'addPermissionType']);
            Route::post('/defaults', [App\Http\Controllers\Api\HierarchicalPermissionController::class, 'createDefaultPermissions']);
            Route::delete('/{permissionType}', [App\Http\Controllers\Api\HierarchicalPermissionController::class, 'removePermissionType']);
        });
    });

    // Permisos jerárquicos por usuario
    Route::prefix('users/{user}/hierarchical-permissions')->group(function () {
        // Obtener todos los permisos del usuario: el propio usuario
        // (WorkspaceContext arma el sidebar con esto) o un administrador.
        Route::get('/', [App\Http\Controllers\Api\HierarchicalPermissionController::class, 'getUserPermissions'])->middleware('admin:self');

        // Asignar/revocar: solo administradores que puedan gestionar a ese
        // usuario (UserPolicy: un admin no toca a un superadmin). Sin este guard
        // cualquier usuario autenticado podía otorgarse cualquier permiso.
        Route::middleware('admin:gestiona')->group(function () {
            // Asignación masiva de permisos
            Route::post('/bulk', [App\Http\Controllers\Api\HierarchicalPermissionController::class, 'bulkAssignPermissions']);

            // Acceso a empresas
            Route::post('/enterprise', [App\Http\Controllers\Api\HierarchicalPermissionController::class, 'assignEnterpriseAccess']);

            // Acceso a aplicaciones
            Route::post('/application', [App\Http\Controllers\Api\HierarchicalPermissionController::class, 'assignApplicationAccess']);

            // Acceso a módulos
            Route::post('/module', [App\Http\Controllers\Api\HierarchicalPermissionController::class, 'assignModuleAccess']);

            // Acceso a submódulos
            Route::post('/submodule', [App\Http\Controllers\Api\HierarchicalPermissionController::class, 'assignSubmoduleAccess']);

            // Permisos específicos de submódulo
            Route::post('/submodule-permission', [App\Http\Controllers\Api\HierarchicalPermissionController::class, 'assignSubmodulePermission']);
        });
    });

    // Rutas específicas de Splendid Farms
    Route::prefix('splendidfarms')->group(function () {

        // =====================================================
        // APLICACIÓN ADMINISTRACIÓN - Rutas específicas
        // =====================================================
        Route::prefix('administration')->group(function () {
            // Activos Fijos y Organización: grupo genérico {empresa}/administration (al final).

            // Módulo Planeación (submódulos: Tablero semanal, Plan de corte, Necesidades de venta, Embarques, Resumen de temporada y Configuración)
            Route::prefix('planeacion')->group(function () {
                Route::get('programa', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\ProgramaSemanalController::class, 'show']);
                // Descarga de la semana en Excel (tablero-semanal.view); ninguna ruta GET programa/{programa} la tapa.
                Route::get('programa/exportar', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\ExportarProgramaController::class, 'exportar']);
                // Enviar el programa por correo (tablero-semanal.enviar): rutas fijas, antes de cualquier programa/{programa}.
                Route::get('programa/envio/opciones', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\EnviarProgramaController::class, 'opciones']);
                Route::post('programa/envio', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\EnviarProgramaController::class, 'enviar'])->middleware('throttle:5,1,planeacion-envio');
                // Vista previa del correo: mismas reglas que enviar, pero no envía ni deja bitácora.
                Route::post('programa/envio/vista-previa', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\EnviarProgramaController::class, 'vistaPrevia'])->middleware('throttle:20,1,planeacion-vista-previa');
                // «Ver resumen» del Tablero (tablero-semanal.view): las imágenes del correo, sin enviar nada.
                Route::get('programa/imagenes/semanas', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\EnviarProgramaController::class, 'semanasResumen']);
                Route::post('programa/imagenes', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\EnviarProgramaController::class, 'resumen'])->middleware('throttle:30,1,planeacion-imagenes');
                // Avance de empaque: programado contra real (avance-empaque.view); no crea el programa.
                Route::get('programa/avance', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\AvanceEmpaqueController::class, 'show']);
                // Avance de cosecha: plan de corte contra cierres (avance-cosecha.view); no crea el programa.
                Route::get('programa/avance-cosecha', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\AvanceCosechaController::class, 'show']);
                // Avance de embarques: cargas programadas contra embarques salidos (avance-embarques.view); no crea el programa.
                Route::get('programa/avance-embarques', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\AvanceEmbarquesController::class, 'show']);
                Route::put('programa/{programa}/inventario-inicial', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\ConfiguracionPlaneacionController::class, 'inventarioInicial']);

                // Configuración (las rutas fijas van antes que {catalogo})
                Route::get('configuracion', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\ConfiguracionPlaneacionController::class, 'show']);
                Route::put('configuracion/grupos', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\ConfiguracionPlaneacionController::class, 'grupos']);
                Route::put('configuracion/recetas-combinacion', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\ConfiguracionPlaneacionController::class, 'guardarRecetasCombinacion']);
                Route::put('configuracion/rendimientos', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\ConfiguracionPlaneacionController::class, 'guardarRendimientos']);
                Route::post('configuracion/rendimientos/copiar', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\ConfiguracionPlaneacionController::class, 'copiarRendimientos']);
                Route::put('configuracion/cajas-por-carga', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\ConfiguracionPlaneacionController::class, 'cajasPorCarga']);
                Route::put('configuracion/avance-plantas', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\ConfiguracionPlaneacionController::class, 'avancePlantas']);
                Route::put('configuracion/correos-programa', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\ConfiguracionPlaneacionController::class, 'correosPrograma']);
                Route::put('configuracion/cajas-por-presentacion', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\ConfiguracionPlaneacionController::class, 'cajasPorPresentacion']);
                // Clientes de Planeación (antes de {catalogo}, que también casaría con «clientes»)
                Route::post('configuracion/clientes', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\ConfiguracionPlaneacionController::class, 'agregarCliente']);
                Route::post('configuracion/clientes/importar-crm', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\ConfiguracionPlaneacionController::class, 'importarClientesCrm']);
                Route::put('configuracion/clientes/{cliente}', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\ConfiguracionPlaneacionController::class, 'actualizarCliente'])->whereNumber('cliente');
                Route::post('configuracion/{catalogo}', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\ConfiguracionPlaneacionController::class, 'store']);
                Route::put('configuracion/{catalogo}/{id}', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\ConfiguracionPlaneacionController::class, 'update'])->whereNumber('id');
                Route::delete('configuracion/{catalogo}/{id}', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\ConfiguracionPlaneacionController::class, 'destroy'])->whereNumber('id');

                // Clientes de la lista propia de Planeación (necesidades-venta.view)
                Route::get('clientes', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\ClientesPlaneacionController::class, 'index']);

                // Resumen de temporada (resumen-temporada.view)
                Route::get('resumen', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\ResumenTemporadaController::class, 'show']);

                // Hoja de corte (guardado en lote) y rendimiento de la semana (plan-corte.capturar)
                Route::put('programa/{programa}/cortes/hoja', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\HojaCorteController::class, 'guardar']);
                Route::put('programa/{programa}/rendimientos', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\ProgramaCorteController::class, 'rendimientos']);

                // Hoja de necesidades de ventas (guardado en lote) y copia de la semana anterior (necesidades-venta.capturar)
                Route::put('programa/{programa}/necesidades/hoja', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\HojaNecesidadesController::class, 'guardar']);
                Route::post('programa/{programa}/necesidades/copiar-anterior', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\ProgramaNecesidadController::class, 'copiarAnterior']);

                // Hoja de sobrantes del Programa de empaque (guardado en lote; programa-empaque.capturar)
                Route::put('programa/{programa}/sobrantes/hoja', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\HojaSobrantesController::class, 'guardar']);

                // Hoja de embarques por cargas (embarques.capturar) y notas de la semana (tablero-semanal.editar-notas)
                Route::put('programa/{programa}/embarques/hoja', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\HojaEmbarquesController::class, 'guardar']);
                Route::put('programa/{programa}/notas', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\NotasProgramaController::class, 'guardar']);

                // Interruptor del domingo de la semana (tablero-semanal.editar-notas)
                Route::put('programa/{programa}/domingo', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\DomingoProgramaController::class, 'guardar']);

                // Plan acordado en la junta: guardar la foto (tablero-semanal.acordar) y leerla (tablero, avance de cosecha o de embarques)
                Route::post('programa/{programa}/plan-acordado', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\PlanAcordadoController::class, 'store']);
                Route::get('programa/{programa}/plan-acordado', [App\Http\Controllers\Api\SplendidFarms\Administration\Planeacion\PlanAcordadoController::class, 'show']);
            });

            // Módulo Catálogos (catálogos generales de la empresa)
            Route::prefix('catalogos')->group(function () {
                // Proveedores
                Route::get('proveedores/list', [App\Http\Controllers\Api\SplendidFarms\Administration\SupplierController::class, 'list']);
                Route::get('proveedores/{supplier}/balance', [App\Http\Controllers\Api\SplendidFarms\Administration\SupplierController::class, 'balance']);
                Route::get('proveedores/{supplier}/contacts', [App\Http\Controllers\Api\SplendidFarms\Administration\SupplierController::class, 'contacts']);
                Route::post('proveedores/{supplier}/contacts', [App\Http\Controllers\Api\SplendidFarms\Administration\SupplierController::class, 'addContact']);
                Route::put('proveedores/{supplier}/contacts/{contact}', [App\Http\Controllers\Api\SplendidFarms\Administration\SupplierController::class, 'updateContact']);
                Route::delete('proveedores/{supplier}/contacts/{contact}', [App\Http\Controllers\Api\SplendidFarms\Administration\SupplierController::class, 'deleteContact']);
                Route::apiResource('proveedores', App\Http\Controllers\Api\SplendidFarms\Administration\SupplierController::class)
                    ->parameters(['proveedores' => 'supplier']);
            });

            // Módulo Agrícola
            Route::prefix('agricola')->group(function () {
                // Cultivos
                Route::apiResource('cultivos', App\Http\Controllers\Api\SplendidFarms\CropController::class);
                // Ciclos Agrícolas
                Route::apiResource('ciclos-agricolas', App\Http\Controllers\Api\SplendidFarms\AgricultureCycleController::class);
                // Temporadas
                // Opciones de empaque del formulario (antes del apiResource para no chocar con {temporada})
                Route::get('temporadas/empaques-opciones', [App\Http\Controllers\Api\SplendidFarms\TemporadaController::class, 'empaquesOpciones']);
                Route::apiResource('temporadas', App\Http\Controllers\Api\SplendidFarms\TemporadaController::class);
                Route::post('temporadas/{id}/cerrar', [App\Http\Controllers\Api\SplendidFarms\TemporadaController::class, 'cerrar']);
                Route::get('temporadas/{id}/resumen', [App\Http\Controllers\Api\SplendidFarms\TemporadaController::class, 'resumen']);

                // Gestión de Productores en Temporadas
                Route::get('temporadas/{id}/productores', [App\Http\Controllers\Api\SplendidFarms\TemporadaController::class, 'getProductores']);
                Route::post('temporadas/{id}/productores', [App\Http\Controllers\Api\SplendidFarms\TemporadaController::class, 'asignarProductor']);
                Route::delete('temporadas/{id}/productores/{productorId}', [App\Http\Controllers\Api\SplendidFarms\TemporadaController::class, 'desasignarProductor']);
                Route::patch('temporadas/{id}/productores/{productorId}', [App\Http\Controllers\Api\SplendidFarms\TemporadaController::class, 'toggleProductor']);

                // Gestión de Zonas de Cultivo en Temporadas
                Route::get('temporadas/{id}/zonas-cultivo', [App\Http\Controllers\Api\SplendidFarms\TemporadaController::class, 'getZonasCultivo']);
                Route::post('temporadas/{id}/zonas-cultivo', [App\Http\Controllers\Api\SplendidFarms\TemporadaController::class, 'asignarZonaCultivo']);
                Route::delete('temporadas/{id}/zonas-cultivo/{zonaId}', [App\Http\Controllers\Api\SplendidFarms\TemporadaController::class, 'desasignarZonaCultivo']);

                // Gestión de Lotes en Temporadas
                Route::get('temporadas/{id}/lotes', [App\Http\Controllers\Api\SplendidFarms\TemporadaController::class, 'getLotes']);
                Route::post('temporadas/{id}/lotes', [App\Http\Controllers\Api\SplendidFarms\TemporadaController::class, 'asignarLote']);
                Route::delete('temporadas/{id}/lotes/{loteId}', [App\Http\Controllers\Api\SplendidFarms\TemporadaController::class, 'desasignarLote']);
                // Variedades
                Route::apiResource('variedades', App\Http\Controllers\Api\SplendidFarms\VariedadController::class);
                // Tipos de Variedad
                Route::apiResource('tipos-variedad', App\Http\Controllers\Api\SplendidFarms\TipoVariedadController::class);
                // Productores
                Route::apiResource('productores', App\Http\Controllers\Api\SplendidFarms\ProductorController::class)
                    ->parameters(['productores' => 'productor']);
                Route::get('productores-activos', [App\Http\Controllers\Api\SplendidFarms\ProductorController::class, 'activos']);
                Route::get('productores/{productor}/cultivos', [App\Http\Controllers\Api\SplendidFarms\ProductorController::class, 'getCultivos']);
                Route::post('productores/{productor}/cultivos', [App\Http\Controllers\Api\SplendidFarms\ProductorController::class, 'syncCultivos']);
                Route::post('productores/{productor}/temporadas', [App\Http\Controllers\Api\SplendidFarms\ProductorController::class, 'syncTemporadas']);
                Route::get('productores/{productor}/lotes', [App\Http\Controllers\Api\SplendidFarms\LoteController::class, 'byProductor']);
                // Zonas de Cultivo
                Route::apiResource('zonas-cultivo', App\Http\Controllers\Api\SplendidFarms\ZonaCultivoController::class);
                // Lotes
                Route::apiResource('lotes', App\Http\Controllers\Api\SplendidFarms\LoteController::class);
                // Calibres
                Route::get('calibres/list', [App\Http\Controllers\Api\SplendidFarms\CalibreController::class, 'list']);
                Route::apiResource('calibres', App\Http\Controllers\Api\SplendidFarms\CalibreController::class);
            });

            // ─── Módulo: Abastecimiento ───────────────────────
            Route::prefix('abastecimiento')->group(function () {
                // Convenios de Compra
                Route::get('convenios-compra/list', [App\Http\Controllers\Api\SplendidFarms\Administration\ConvenioCompraController::class, 'list']);
                Route::get('convenios-compra/{convenio}/precio-vigente', [App\Http\Controllers\Api\SplendidFarms\Administration\ConvenioCompraController::class, 'precioVigente']);
                Route::post('convenios-compra/{convenio}/precios', [App\Http\Controllers\Api\SplendidFarms\Administration\ConvenioCompraController::class, 'agregarPrecio']);
                Route::put('convenios-compra/{convenio}/precios/{precio}', [App\Http\Controllers\Api\SplendidFarms\Administration\ConvenioCompraController::class, 'actualizarPrecio']);
                Route::delete('convenios-compra/{convenio}/precios/{precio}', [App\Http\Controllers\Api\SplendidFarms\Administration\ConvenioCompraController::class, 'eliminarPrecio']);
                Route::apiResource('convenios-compra', App\Http\Controllers\Api\SplendidFarms\Administration\ConvenioCompraController::class)
                    ->parameters(['convenios-compra' => 'convenio']);
                // Liquidaciones de Consignación
                Route::get('liquidaciones/list', [App\Http\Controllers\Api\SplendidFarms\Administration\LiquidacionConsignacionController::class, 'list']);
                Route::post('liquidaciones/{liquidacion}/recalcular', [App\Http\Controllers\Api\SplendidFarms\Administration\LiquidacionConsignacionController::class, 'recalcular']);
                Route::apiResource('liquidaciones', App\Http\Controllers\Api\SplendidFarms\Administration\LiquidacionConsignacionController::class)
                    ->parameters(['liquidaciones' => 'liquidacion']);
                // Tablero de Productores
                Route::get('tablero-productores', [App\Http\Controllers\Api\SplendidFarms\Administration\TableroProductoresController::class, 'index']);
                Route::get('tablero-productores/{productor}', [App\Http\Controllers\Api\SplendidFarms\Administration\TableroProductoresController::class, 'show']);

                // Abonos a Productores
                Route::get('abonos/estado-cuenta/{productor}', [App\Http\Controllers\Api\SplendidFarms\Administration\AbonoProductorController::class, 'estadoCuenta']);
                Route::apiResource('abonos', App\Http\Controllers\Api\SplendidFarms\Administration\AbonoProductorController::class)
                    ->parameters(['abonos' => 'abono']);
            });

            // ─── Módulo: Compras (requisiciones recibidas → cotización → OC → recepción) ───
            Route::prefix('compras')->group(function () {
                // Requisiciones: lado Compras
                Route::get('requisiciones/contexto', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\RequisicionCampoController::class, 'contexto']);
                Route::get('requisiciones/proveedores', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\RequisicionCampoController::class, 'suppliers']);
                Route::post('requisiciones/proveedores', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\RequisicionCampoController::class, 'crearProveedor']);
                Route::post('requisiciones/{requisicion}/rechazar', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\RequisicionCampoController::class, 'reject']);
                Route::post('requisiciones/{requisicion}/cancelar', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\RequisicionCampoController::class, 'cancel']);
                Route::post('requisiciones/{requisicion}/generar-orden', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\RequisicionCampoController::class, 'generarOrden']);
                Route::post('requisiciones/{requisicion}/renglones/{detalle}/no-comprado', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\RequisicionCampoController::class, 'noComprado']);
                Route::delete('requisiciones/{requisicion}/renglones/{detalle}/no-comprado', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\RequisicionCampoController::class, 'reabrirRenglon']);
                Route::get('requisiciones/{requisicion}/seguimiento', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\RequisicionCampoController::class, 'seguimiento']);
                // Solicitudes de cotización por enlace público (Entrega 3)
                Route::get('requisiciones/{requisicion}/solicitudes-cotizacion', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\SolicitudCotizacionController::class, 'index']);
                Route::post('requisiciones/{requisicion}/solicitudes-cotizacion', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\SolicitudCotizacionController::class, 'store']);
                Route::post('requisiciones/{requisicion}/solicitudes-cotizacion/{solicitud}/enlace', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\SolicitudCotizacionController::class, 'enlace']);
                Route::post('requisiciones/{requisicion}/solicitudes-cotizacion/{solicitud}/correo/vista-previa', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\SolicitudCotizacionController::class, 'vistaPrevia']);
                Route::post('requisiciones/{requisicion}/solicitudes-cotizacion/{solicitud}/correo', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\SolicitudCotizacionController::class, 'correo']);
                Route::delete('requisiciones/{requisicion}/solicitudes-cotizacion/{solicitud}', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\SolicitudCotizacionController::class, 'destroy']);
                Route::get('requisiciones/{requisicion}/cotizaciones', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\RequisicionCotizacionController::class, 'index']);
                Route::post('requisiciones/{requisicion}/cotizaciones', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\RequisicionCotizacionController::class, 'store']);
                Route::put('requisiciones/{requisicion}/cotizaciones/{cotizacion}', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\RequisicionCotizacionController::class, 'update']);
                Route::delete('requisiciones/{requisicion}/cotizaciones/{cotizacion}', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\RequisicionCotizacionController::class, 'destroy']);
                Route::post('requisiciones/{requisicion}/cotizaciones/{cotizacion}/archivo', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\RequisicionCotizacionController::class, 'archivo']);
                Route::post('requisiciones/{requisicion}/cotizaciones/{cotizacion}/ganadora', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\RequisicionCotizacionController::class, 'ganadora']);
                Route::put('requisiciones/{requisicion}/ganadores', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\RequisicionCotizacionController::class, 'ganadores']);
                Route::get('requisiciones', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\RequisicionCampoController::class, 'index']);
                Route::get('requisiciones/{requisicion}', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\RequisicionCampoController::class, 'show']);

                // Contexto y capacidades
                Route::get('contexto', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class, 'contexto']);
                Route::get('ordenes/{order}/capacidades', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class, 'capacidades']);
                // Órdenes de Compra
                Route::get('ordenes/{order}/pdf', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class, 'pdf']);
                Route::post('ordenes/{order}/submit', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class, 'submit']);
                Route::post('ordenes/{order}/approve', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class, 'approve']);
                Route::post('ordenes/{order}/reject', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class, 'reject']);
                Route::post('ordenes/{order}/send', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class, 'send']);
                Route::post('ordenes/{order}/send/vista-previa', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class, 'vistaPreviaEnvio']);
                Route::post('ordenes/{order}/confirm', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class, 'confirm']);
                Route::post('ordenes/{order}/cancel', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class, 'cancel']);
                Route::post('ordenes/{order}/duplicate', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class, 'duplicate']);
                Route::get('ordenes/{order}/pending-items', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class, 'pendingItems']);
                // Detalles de orden
                Route::post('ordenes/{order}/details', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class, 'addDetail']);
                Route::put('ordenes/{order}/details/{detail}', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class, 'updateDetail']);
                Route::delete('ordenes/{order}/details/{detail}', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class, 'deleteDetail']);
                Route::apiResource('ordenes', App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class)
                    ->parameters(['ordenes' => 'order']);

                // Recepciones de Mercancía
                Route::get('recepciones/ordenes-recibibles', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseReceiptController::class, 'ordenesRecibibles']);
                Route::post('recepciones/from-order/{order}', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseReceiptController::class, 'fromPurchaseOrder']);
                Route::post('recepciones/{receipt}/submit', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseReceiptController::class, 'submit']);
                Route::post('recepciones/{receipt}/regresar', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseReceiptController::class, 'regresar']);
                Route::post('recepciones/{receipt}/cancel', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseReceiptController::class, 'cancel']);
                Route::post('recepciones/{receipt}/confirmar', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseReceiptController::class, 'confirmar']);
                Route::post('recepciones/{receipt}/complete', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseReceiptController::class, 'confirmar']);
                Route::post('recepciones/{receipt}/deshacer', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseReceiptController::class, 'deshacer']);
                Route::apiResource('recepciones', App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseReceiptController::class)
                    ->parameters(['recepciones' => 'receipt']);
            });

            // ─── Módulo: Personal (Empleados SF + Contratos) ─────
            Route::prefix('personal')->group(function () {
                // Empleados SF
                Route::get('empleados/list', [App\Http\Controllers\Api\SplendidFarms\Administration\SfEmployeeController::class, 'list']);
                Route::apiResource('empleados', App\Http\Controllers\Api\SplendidFarms\Administration\SfEmployeeController::class)
                    ->parameters(['empleados' => 'sfEmployee']);

                // Biometría facial (enrolamiento)
                Route::post('empleados/{sfEmployee}/face-template', [App\Http\Controllers\Api\SplendidFarms\Administration\SfFaceTemplateController::class, 'store']);
                Route::delete('empleados/{sfEmployee}/face-template', [App\Http\Controllers\Api\SplendidFarms\Administration\SfFaceTemplateController::class, 'destroy']);
                Route::get('empleados/{sfEmployee}/face-template/photo', [App\Http\Controllers\Api\SplendidFarms\Administration\SfFaceTemplateController::class, 'photo']);

                // Checador de campo (Plan 2)
                Route::get('field-checks/crew-package', [App\Http\Controllers\Api\SplendidFarms\Administration\SfFieldCheckController::class, 'crewPackage']);
                Route::post('field-checks/sync', [App\Http\Controllers\Api\SplendidFarms\Administration\SfFieldCheckController::class, 'sync']);
                // Celulares emparejados (app directa): antes de cualquier {fieldCheck}
                Route::get('field-checks/dispositivos', [App\Http\Controllers\Api\SplendidFarms\Administration\SfFieldDeviceAdminController::class, 'index']);
                Route::post('field-checks/dispositivos/{devicePairing}/revocar', [App\Http\Controllers\Api\SplendidFarms\Administration\SfFieldDeviceAdminController::class, 'revocar']);
                Route::get('field-checks',[App\Http\Controllers\Api\SplendidFarms\Administration\SfFieldCheckController::class, 'index']);
                Route::post('field-checks/{fieldCheck}/review', [App\Http\Controllers\Api\SplendidFarms\Administration\SfFieldCheckController::class, 'review']);
                Route::post('field-checks/{fieldCheck}/regresar-a-revision', [App\Http\Controllers\Api\SplendidFarms\Administration\SfFieldCheckController::class, 'regresarARevision']);
                Route::get('field-checks/{fieldCheck}/evidence-photo', [App\Http\Controllers\Api\SplendidFarms\Administration\SfFieldCheckController::class, 'evidencePhoto']);

                // Catálogo de grupos salariales (A-Z)
                Route::get('grupos/list', [App\Http\Controllers\Api\SplendidFarms\Administration\SfPositionGroupController::class, 'list']);
                Route::apiResource('grupos', App\Http\Controllers\Api\SplendidFarms\Administration\SfPositionGroupController::class)
                    ->parameters(['grupos' => 'grupo']);

                // Catálogo de puestos (asignados a grupo salarial)
                Route::get('puestos/list', [App\Http\Controllers\Api\SplendidFarms\Administration\SfPositionController::class, 'list']);
                Route::apiResource('puestos', App\Http\Controllers\Api\SplendidFarms\Administration\SfPositionController::class)
                    ->parameters(['puestos' => 'puesto']);

                // Contratos (PDF/DOCX se generan en el frontend)
                Route::apiResource('contratos', App\Http\Controllers\Api\SplendidFarms\Administration\SfEmployeeContractController::class)
                    ->parameters(['contratos' => 'contract']);

                // Asistencia SF (importación por llave de checador y prenómina)
                Route::prefix('asistencia')->group(function () {
                    Route::get('/', [App\Http\Controllers\Api\SplendidFarms\Administration\SfAttendanceController::class, 'index']);
                    Route::get('reporte-checador', [App\Http\Controllers\Api\SplendidFarms\Administration\SfAttendanceController::class, 'checkerReport']);
                    Route::get('configuracion-jornada', [App\Http\Controllers\Api\Asistencia\ConfiguracionJornadaController::class, 'mostrar'])->defaults('ambito', 'sf');
                    Route::put('configuracion-jornada', [App\Http\Controllers\Api\Asistencia\ConfiguracionJornadaController::class, 'guardar'])->defaults('ambito', 'sf');
                    Route::get('fotos-miniatura', App\Http\Controllers\Api\Asistencia\MiniaturasChecadasController::class)->defaults('ambito', 'sf');
                    Route::post('importar-excel', [App\Http\Controllers\Api\SplendidFarms\Administration\SfAttendanceController::class, 'importExcel']);
                    Route::get('nomina-resumen', [App\Http\Controllers\Api\SplendidFarms\Administration\SfAttendanceController::class, 'payrollSummary']);
                    Route::get('puestos-del-dia', [App\Http\Controllers\Api\SplendidFarms\Administration\SfAttendanceController::class, 'dailyPositions']);
                    Route::post('puestos-del-dia/asignar', [App\Http\Controllers\Api\SplendidFarms\Administration\SfAttendanceController::class, 'assignDailyPositions']);
                    Route::post('puestos-del-dia/copiar-anterior', [App\Http\Controllers\Api\SplendidFarms\Administration\SfAttendanceController::class, 'copyPreviousDailyPositions']);
                });

                // Nómina SF (submódulo histórico)
                Route::prefix('nomina')->group(function () {
                    Route::get('historico', [App\Http\Controllers\Api\SplendidFarms\Administration\SfPayrollController::class, 'index']);
                    Route::get('historico/{nomina}', [App\Http\Controllers\Api\SplendidFarms\Administration\SfPayrollController::class, 'show']);
                    Route::post('procesar-archivo', [App\Http\Controllers\Api\SplendidFarms\Administration\SfPayrollController::class, 'processFile']);
                });
            });

            // Módulo Reportes (operativo — para reportes financieros ver
            // TableroProductoresController en abastecimiento)
            Route::prefix('reportes')->group(function () {
                Route::get('productores', [App\Http\Controllers\Api\SplendidFarms\Administration\ReporteProductoresController::class, 'index']);
                Route::prefix('empaque')->group(function () {
                    Route::get('recepcion',[App\Http\Controllers\Api\SplendidFarms\Administration\ReporteEmpaqueController::class, 'recepcion']);
                    Route::get('rezaga-recepciones/empaques', [App\Http\Controllers\Api\SplendidFarms\Administration\ReporteRezagaRecepcionesController::class, 'empaques']);
                    Route::get('rezaga-recepciones', [App\Http\Controllers\Api\SplendidFarms\Administration\ReporteRezagaRecepcionesController::class, 'descargar']);
                });
            });
        });

        // =====================================================
        // APLICACIÓN INVENTARIO
        // =====================================================
        Route::prefix('inventario')->group(function () {

            // Módulo Catálogos
            Route::prefix('catalogos')->group(function () {
                // Categorías de productos
                Route::get('categorias/tree', [App\Http\Controllers\Api\SplendidFarms\Inventory\ProductCategoryController::class, 'tree']);
                Route::apiResource('categorias', App\Http\Controllers\Api\SplendidFarms\Inventory\ProductCategoryController::class)
                    ->parameters(['categorias' => 'category']);

                // Unidades de medida
                Route::get('unidades/convert', [App\Http\Controllers\Api\SplendidFarms\Inventory\UnitOfMeasureController::class, 'convert']);
                Route::apiResource('unidades', App\Http\Controllers\Api\SplendidFarms\Inventory\UnitOfMeasureController::class)
                    ->parameters(['unidades' => 'unit']);

                // Artículos/Productos
                Route::get('articulos/available-import', [App\Http\Controllers\Api\SplendidFarms\Inventory\ProductController::class, 'availableForImport']);
                Route::post('articulos/import', [App\Http\Controllers\Api\SplendidFarms\Inventory\ProductController::class, 'importProducts']);
                Route::post('articulos/control-lotes', [App\Http\Controllers\Api\SplendidFarms\Inventory\ProductController::class, 'actualizarControlLotes']);
                Route::delete('articulos/{product}/unlink', [App\Http\Controllers\Api\SplendidFarms\Inventory\ProductController::class, 'unlinkProduct']);
                Route::get('articulos/{product}/stock', [App\Http\Controllers\Api\SplendidFarms\Inventory\ProductController::class, 'stock']);
                Route::get('articulos/{product}/usado-en-recetas', [App\Http\Controllers\Api\SplendidFarms\Inventory\ProductController::class, 'usadoEnRecetas']);
                Route::apiResource('articulos', App\Http\Controllers\Api\SplendidFarms\Inventory\ProductController::class)
                    ->parameters(['articulos' => 'product']);

                // Marcas
                Route::get('marcas/list', [App\Http\Controllers\Api\SplendidFarms\Inventory\BrandController::class, 'list']);
                Route::apiResource('marcas', App\Http\Controllers\Api\SplendidFarms\Inventory\BrandController::class)
                    ->parameters(['marcas' => 'brand']);

                // Tipos de carga (por cultivo)
                Route::apiResource('tipos-carga', App\Http\Controllers\Api\SplendidFarms\Inventory\TipoCargaController::class)
                    ->parameters(['tipos-carga' => 'tipoCarga']);

                // Tipos de movimiento
                Route::apiResource('tipos-movimiento', App\Http\Controllers\Api\SplendidFarms\Inventory\MovementTypeController::class)
                    ->parameters(['tipos-movimiento' => 'type']);

                // Recetas (BOM - Bill of Materials)
                Route::post('recetas/{recipe}/items', [App\Http\Controllers\Api\SplendidFarms\Inventory\RecipeController::class, 'addItem']);
                Route::put('recetas/{recipe}/items/{item}', [App\Http\Controllers\Api\SplendidFarms\Inventory\RecipeController::class, 'updateItem']);
                Route::delete('recetas/{recipe}/items/{item}', [App\Http\Controllers\Api\SplendidFarms\Inventory\RecipeController::class, 'deleteItem']);
                Route::post('recetas/{recipe}/recalculate-cost', [App\Http\Controllers\Api\SplendidFarms\Inventory\RecipeController::class, 'recalculateCost']);
                Route::get('recetas/{recipe}/uso', [App\Http\Controllers\Api\SplendidFarms\Inventory\RecipeController::class, 'uso']);
                Route::get('recetas/{recipe}/versions', [App\Http\Controllers\Api\SplendidFarms\Inventory\RecipeController::class, 'versions']);
                Route::post('recetas/{recipe}/versions/{versionNumber}/restore', [App\Http\Controllers\Api\SplendidFarms\Inventory\RecipeController::class, 'restoreVersion']);
                Route::post('recetas/{recipe}/submit-for-approval', [App\Http\Controllers\Api\SplendidFarms\Inventory\RecipeController::class, 'submitForApproval']);
                Route::post('recetas/{recipe}/approve', [App\Http\Controllers\Api\SplendidFarms\Inventory\RecipeController::class, 'approve']);
                Route::post('recetas/{recipe}/reject', [App\Http\Controllers\Api\SplendidFarms\Inventory\RecipeController::class, 'reject']);
                Route::apiResource('recetas', App\Http\Controllers\Api\SplendidFarms\Inventory\RecipeController::class)
                    ->parameters(['recetas' => 'recipe']);
            });

            // Módulo Operaciones (Movimientos)
            Route::prefix('operaciones')->group(function () {
                // Entidades accesibles para selects
                Route::get('entidades-accesibles', [App\Http\Controllers\Api\SplendidFarms\Inventory\InventoryMovementController::class, 'accessibleEntities']);
                Route::get('entidades/{entity}/stock', [App\Http\Controllers\Api\SplendidFarms\Inventory\InventoryMovementController::class, 'entityStock']);
                Route::get('stock/lotes', [App\Http\Controllers\Api\SplendidFarms\Inventory\InventoryMovementController::class, 'lotesDisponibles']);

                // Movimientos generales
                Route::get('movimientos/next-folio', [App\Http\Controllers\Api\SplendidFarms\Inventory\InventoryMovementController::class, 'nextFolio']);
                Route::apiResource('movimientos', App\Http\Controllers\Api\SplendidFarms\Inventory\InventoryMovementController::class)
                    ->parameters(['movimientos' => 'movement']);
                Route::get('movimientos/{movement}/pdf', [App\Http\Controllers\Api\SplendidFarms\Inventory\InventoryMovementController::class, 'pdf']);
                Route::post('movimientos/{movement}/approve', [App\Http\Controllers\Api\SplendidFarms\Inventory\InventoryMovementController::class, 'approve']);
                Route::post('movimientos/{movement}/cancel', [App\Http\Controllers\Api\SplendidFarms\Inventory\InventoryMovementController::class, 'cancel']);
            });

            // Módulo Reportes
            Route::prefix('reportes')->group(function () {
                Route::get('stock', [App\Http\Controllers\Api\SplendidFarms\Inventory\InventoryReportController::class, 'stock']);
                Route::get('gasto-produccion', [App\Http\Controllers\Api\SplendidFarms\Inventory\InventoryReportController::class, 'productionConsumption']);
                Route::get('movimientos', [App\Http\Controllers\Api\SplendidFarms\Inventory\InventoryReportController::class, 'movements']);
                Route::get('valorizado', [App\Http\Controllers\Api\SplendidFarms\Inventory\InventoryReportController::class, 'valued']);
                Route::get('alertas', [App\Http\Controllers\Api\SplendidFarms\Inventory\InventoryReportController::class, 'alerts']);
                Route::get('kardex/{product}', [App\Http\Controllers\Api\SplendidFarms\Inventory\InventoryReportController::class, 'productKardex']);
                Route::get('kardex-productor/{productor}', [App\Http\Controllers\Api\SplendidFarms\Inventory\InventoryReportController::class, 'kardexProductor']);
            });
        });

        // =====================================================
        // APLICACIÓN CONTABILIDAD
        // =====================================================
        Route::prefix('contabilidad')->group(function () {

            // Módulo CXP (Cuentas por Pagar)
            Route::prefix('cxp')->group(function () {

                // Submódulo Documentos
                Route::prefix('documentos')->group(function () {
                    // Reportes y consultas
                    Route::get('summary', [App\Http\Controllers\Api\SplendidFarms\Accounting\AccountPayableController::class, 'summary']);
                    Route::get('aging', [App\Http\Controllers\Api\SplendidFarms\Accounting\AccountPayableController::class, 'aging']);
                    Route::get('balance-by-supplier', [App\Http\Controllers\Api\SplendidFarms\Accounting\AccountPayableController::class, 'balanceBySupplier']);
                    Route::get('overdue', [App\Http\Controllers\Api\SplendidFarms\Accounting\AccountPayableController::class, 'overdue']);
                    Route::get('due-soon', [App\Http\Controllers\Api\SplendidFarms\Accounting\AccountPayableController::class, 'dueSoon']);

                    // Acciones sobre documentos específicos
                    Route::post('{accountPayable}/cancel', [App\Http\Controllers\Api\SplendidFarms\Accounting\AccountPayableController::class, 'cancel']);

                    // Pagos
                    Route::get('{accountPayable}/payments', [App\Http\Controllers\Api\SplendidFarms\Accounting\AccountPayableController::class, 'payments']);
                    Route::post('{accountPayable}/payments', [App\Http\Controllers\Api\SplendidFarms\Accounting\AccountPayableController::class, 'registerPayment']);
                    Route::post('{accountPayable}/payments/{payment}/cancel', [App\Http\Controllers\Api\SplendidFarms\Accounting\AccountPayableController::class, 'cancelPayment']);
                });

                // CRUD de documentos (index, store, show, update, destroy)
                Route::apiResource('documentos', App\Http\Controllers\Api\SplendidFarms\Accounting\AccountPayableController::class)
                    ->parameters(['documentos' => 'accountPayable']);
            });
        });

        // =====================================================
        // APLICACIÓN OPERACIÓN AGRÍCOLA
        // =====================================================
        Route::prefix('operacion-agricola')->group(function () {

            // Temporadas (selector de temporada al entrar a la app)
            Route::get('temporadas', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\TemporadaOAController::class, 'index']);
            Route::get('temporadas/{temporada}', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\TemporadaOAController::class, 'show']);

            // Módulo Agrícola
            Route::prefix('agricola')->group(function () {

                // Productores (alta sencilla)
                Route::apiResource('productores', App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\ProductorSimpleController::class)
                    ->parameters(['productores' => 'productor']);

                // Zonas de Cultivo (alta sencilla)
                Route::apiResource('zonas-cultivo', App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\ZonaCultivoSimpleController::class)
                    ->parameters(['zonas-cultivo' => 'zona']);

                // Lotes (alta sencilla)
                Route::apiResource('lotes', App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\LoteSimpleController::class)
                    ->parameters(['lotes' => 'lote']);

                // Etapas (subdivisiones de lote con hectareaje topado)
                Route::get('etapas/superficie-disponible', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\EtapaController::class, 'superficieDisponible']);
                Route::post('etapas/registrar-siembra', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\EtapaController::class, 'registrarSiembra']);
                Route::apiResource('etapas', App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\EtapaController::class)
                    ->parameters(['etapas' => 'etapa']);

                // Etapas fenológicas (catálogo por cultivo)
                Route::apiResource('etapas-fenologicas', App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\EtapaFenologicaController::class)
                    ->parameters(['etapas-fenologicas' => 'etapasFenologica']);

                // Plagas (catálogo)
                Route::apiResource('plagas', App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\PlagaController::class)
                    ->parameters(['plagas' => 'plaga']);

                // Visitas de campo (bitácora)
                Route::post('visitas-campo/{visita}/completar', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\VisitaCampoController::class, 'complete']);
                Route::post('visitas-campo/{visita}/detalles/{detalle}/fotos', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\VisitaCampoController::class, 'uploadFotos']);
                Route::delete('visitas-campo/{visita}/fotos/{foto}', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\VisitaCampoController::class, 'deleteFoto']);
                Route::apiResource('visitas-campo', App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\VisitaCampoController::class)
                    ->parameters(['visitas-campo' => 'visitasCampo']);

                // Diagnóstico IA (Asistente de campo)
                Route::post('diagnostico-ia/analizar', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\DiagnosticoIAController::class, 'analizar']);
                Route::get('diagnostico-ia/historial', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\DiagnosticoIAController::class, 'historial']);
                Route::get('diagnostico-ia/{diagnostico}', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\DiagnosticoIAController::class, 'show']);

                // Requisiciones de campo → Compras
                Route::get('requisiciones/contexto', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\RequisicionCampoController::class, 'contexto']);
                Route::get('requisiciones/productos', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\RequisicionCampoController::class, 'productos']);
                Route::get('requisiciones/stock', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\RequisicionCampoController::class, 'stock']);
                Route::post('requisiciones/{requisicion}/enviar', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\RequisicionCampoController::class, 'submit']);
                Route::post('requisiciones/{requisicion}/aprobar', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\RequisicionCampoController::class, 'approve']);
                Route::post('requisiciones/{requisicion}/cancelar', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\RequisicionCampoController::class, 'cancel']);
                Route::get('requisiciones/{requisicion}/seguimiento', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\RequisicionCampoController::class, 'seguimiento']);
                Route::apiResource('requisiciones', App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\RequisicionCampoController::class)
                    ->parameters(['requisiciones' => 'requisicion']);

                // Aplicaciones de agroquímicos y fertilizantes
                Route::get('aplicaciones/folio-preview', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\AplicacionController::class, 'folioPreview']);
                Route::apiResource('aplicaciones', App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\AplicacionController::class)
                    ->parameters(['aplicaciones' => 'aplicacion']);

                // Catálogo de productos de aplicación
                Route::apiResource('productos-aplicacion', App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\ProductoAplicacionController::class)
                    ->parameters(['productos-aplicacion' => 'producto'])
                    ->only(['index', 'store', 'update']);

                // Costeo agrícola (Fase 2)
                Route::get('costeo/dashboard', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\CosteoAgricolaController::class, 'dashboard']);
                Route::get('costeo/por-lote', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\CosteoAgricolaController::class, 'porLote']);
                Route::get('costeo/categorias', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\CosteoAgricolaController::class, 'categorias']);
                Route::apiResource('costeo', App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\CosteoAgricolaController::class)
                    ->parameters(['costeo' => 'costeo']);

                // Catálogos para cascada (variedades y tipos de variedad del cultivo)
                Route::prefix('catalogos')->group(function () {
                    Route::get('variedades', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\CatalogoOAController::class, 'variedades']);
                    Route::get('tipos-variedad', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\CatalogoOAController::class, 'tiposVariedad']);
                    Route::get('etapas-fenologicas', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\CatalogoOAController::class, 'etapasFenologicas']);
                    Route::get('plagas', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\CatalogoOAController::class, 'plagasCatalogo']);
                    Route::get('productos', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\CatalogoOAController::class, 'productos']);
                    Route::get('unidades', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\CatalogoOAController::class, 'unidades']);
                });
            });
            // Módulo Cosecha
            Route::prefix('cosecha')->group(function () {

                // Dashboard ejecutivo: plan, cortes, venta nacional y empaque por etapa
                Route::get('dashboard/ejecutivo', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Cosecha\DashboardCosechaController::class, 'ejecutivo']);
                Route::get('dashboard/embarcado', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Cosecha\DashboardCosechaController::class, 'embarcado']);
                Route::get('dashboard/empaque-en-vivo', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Cosecha\DashboardCosechaController::class, 'empaqueEnVivo']);
                Route::get('dashboard/rendimiento-lotes', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Cosecha\DashboardCosechaController::class, 'rendimientoLotes']);

                // Salidas de Campo
                Route::post('salidas-campo/{salida}/asignar-precio', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Cosecha\SalidaCampoCosechaController::class, 'asignarPrecio']);
                Route::apiResource('salidas-campo', App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Cosecha\SalidaCampoCosechaController::class)
                    ->parameters(['salidas-campo' => 'salida']);

                // Cierres de Cosecha
                Route::post('cierres/generar', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Cosecha\CierreCosechaController::class, 'generarCierre']);
                Route::get('cierres/resumen', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Cosecha\CierreCosechaController::class, 'resumen']);
                Route::apiResource('cierres', App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Cosecha\CierreCosechaController::class)
                    ->parameters(['cierres' => 'cierre']);

                // Ventas de Cosecha
                Route::apiResource('ventas', App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Cosecha\VentaCosechaController::class)
                    ->parameters(['ventas' => 'venta']);

                // Calidad
                Route::apiResource('calidad', App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Cosecha\CalidadCosechaController::class)
                    ->parameters(['calidad' => 'calidad']);
            });

            // =====================================================
            // Módulo Empaque
            // Recepciones, Proceso, Producción, Rezaga, Embarques,
            // Venta de Rezaga, Calidad
            // =====================================================
            Route::prefix('empaque')->middleware(\App\Http\Middleware\AvisaCambioEmpaque::class)->group(function () {

                // Dashboard ejecutivo KPIs
                Route::get('dashboard/kpis', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\DashboardEmpaqueController::class, 'kpis']);
                Route::get('dashboard/ejecutivo', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\EjecutivoEmpaqueController::class, 'ejecutivo']);
                Route::get('dashboard/ejecutivo/detalle', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\EjecutivoEmpaqueController::class, 'detalle']);
                Route::get('dashboard/entrada', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\PestanasEmpaqueController::class, 'entrada']);
                Route::get('dashboard/produccion', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\PestanasEmpaqueController::class, 'produccion']);
                Route::get('dashboard/embarques', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\PestanasEmpaqueController::class, 'embarques']);
                Route::get('dashboard/rezaga', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\PestanasEmpaqueController::class, 'rezaga']);
                Route::get('dashboard/calidad', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\PestanasEmpaqueController::class, 'calidad']);

                // Recepciones
                Route::get('recepciones/salidas-disponibles', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\RecepcionEmpaqueController::class, 'salidasDisponibles']);
                Route::post('recepciones/salidas/{salida}/confirmar-llegada', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\RecepcionEmpaqueController::class, 'confirmarLlegada']);
                Route::apiResource('recepciones', App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\RecepcionEmpaqueController::class)
                    ->parameters(['recepciones' => 'recepcion']);

                // Proceso (piso = recepciones disponibles / procesando)
                Route::get('proceso/piso', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\ProcesoEmpaqueController::class, 'piso']);
                Route::get('proceso/en-proceso', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\ProcesoEmpaqueController::class, 'enProceso']);
                Route::post('proceso/{proceso}/cerrar', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\ProcesoEmpaqueController::class, 'cerrar']);
                Route::post('proceso/{proceso}/reabrir', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\ProcesoEmpaqueController::class, 'reabrir']);
                Route::delete('proceso/{proceso}/eliminar-consumido', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\ProcesoEmpaqueController::class, 'eliminarConsumido']);
                Route::apiResource('proceso', App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\ProcesoEmpaqueController::class)
                    ->parameters(['proceso' => 'proceso']);

                // Lavado (pipeline: lavando → lavado → hidrotérmico → enfriando → listo)
                Route::get('lavado/pendientes', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\LavadoEmpaqueController::class, 'pendientes']);
                Route::get('lavado/pipeline', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\LavadoEmpaqueController::class, 'pipeline']);
                Route::get('lavado/historico', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\LavadoEmpaqueController::class, 'historico']);
                Route::post('lavado/mover-a-lavado', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\LavadoEmpaqueController::class, 'moverALavado']);
                Route::post('lavado/{proceso}/completar-lavado', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\LavadoEmpaqueController::class, 'completarLavado']);
                Route::post('lavado/{proceso}/iniciar-hidrotermico', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\LavadoEmpaqueController::class, 'iniciarHidrotermico']);
                Route::post('lavado/{proceso}/completar-hidrotermico', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\LavadoEmpaqueController::class, 'completarHidrotermico']);
                Route::post('lavado/{proceso}/completar-enfriamiento', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\LavadoEmpaqueController::class, 'completarEnfriamiento']);
                Route::post('lavado/{proceso}/rezaga', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\LavadoEmpaqueController::class, 'registrarRezaga']);
                Route::patch('lavado/{proceso}/actualizar-captura', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\LavadoEmpaqueController::class, 'actualizarCaptura']);
                Route::post('lavado/{proceso}/devolver-lavado', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\LavadoEmpaqueController::class, 'devolverALavado']);
                Route::post('lavado/{proceso}/devolver-piso', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\LavadoEmpaqueController::class, 'devolverAPiso']);
                Route::post('lavado/{proceso}/resetear-folio', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\LavadoEmpaqueController::class, 'resetearFolio']);

                // Producción (cajas / pallets)
                Route::get('recorrido-folios', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\RecorridoFoliosEmpaqueController::class, 'show']);
                Route::get('balance-masas', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\BalanceMasasEmpaqueController::class, 'index']);
                Route::get('produccion/next-pallet', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\ProduccionEmpaqueController::class, 'nextPalletNumber']);
                Route::get('produccion/next-cola', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\ProduccionEmpaqueController::class, 'nextColaNumber']);
                Route::get('produccion/cola-pallets', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\ProduccionEmpaqueController::class, 'colaPallets']);
                Route::post('produccion/buscar-qr', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\ProduccionEmpaqueController::class, 'buscarPorQr']);
                Route::post('produccion/mixtear-colas', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\ProduccionEmpaqueController::class, 'mixtearColas']);
                Route::post('produccion/{produccion}/revertir-mixteo', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\ProduccionEmpaqueController::class, 'revertirMixteo']);
                Route::post('produccion/{produccion}/revertir-mixteo-cola', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\ProduccionEmpaqueController::class, 'revertirMixteoCola']);
                Route::post('produccion/{produccion}/completar-cola', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\ProduccionEmpaqueController::class, 'completarCola']);
                Route::post('produccion/{produccion}/toggle-cuarto-frio', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\ProduccionEmpaqueController::class, 'toggleCuartoFrio']);
                Route::post('produccion/{produccion}/peso-bascula', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\ProduccionEmpaqueController::class, 'actualizarPesoBascula']);
                Route::post('produccion/toggle-cuarto-frio-masivo', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\ProduccionEmpaqueController::class, 'toggleCuartoFrioMasivo']);
                Route::post('produccion/tipo-venta-masivo', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\ProduccionEmpaqueController::class, 'tipoVentaMasivo']);
                Route::patch('produccion/{produccion}/detalle/{detalle}', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\ProduccionEmpaqueController::class, 'updateDetalle']);
                Route::delete('produccion/{produccion}/detalle/{detalle}', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\ProduccionEmpaqueController::class, 'destroyDetalle']);
                Route::apiResource('produccion', App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\ProduccionEmpaqueController::class)
                    ->parameters(['produccion' => 'produccion']);

                // Rezaga (mermas / descarte)
                Route::get('rezaga/procesos-del-dia', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\RezagaEmpaqueController::class, 'procesosDelDia']);
                Route::get('rezaga/pendientes', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\RezagaEmpaqueController::class, 'pendientesRezaga']);
                Route::apiResource('rezaga', App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\RezagaEmpaqueController::class)
                    ->parameters(['rezaga' => 'rezaga']);

                // Ajuste de peso de rezaga (pérdida por deshidratación / putrefacción)
                Route::apiResource('ajuste-peso-rezaga', App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\AjustePesoRezagaController::class)
                    ->parameters(['ajuste-peso-rezaga' => 'ajustePesoRezaga'])
                    ->except(['update']);

                // Embarques
                Route::get('embarques/pallets-disponibles', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\EmbarqueEmpaqueController::class, 'palletsDisponibles']);
                Route::patch('embarques/{embarque}/destino', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\EmbarqueEmpaqueController::class, 'cambiarDestino']);
                Route::patch('embarques/{embarque}/estado', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\EmbarqueEmpaqueController::class, 'cambiarEstado']);

                // Destinos de los embarques (catálogo; liga opcional con Planeación)
                Route::get('destinos-embarque/bodegas-planeacion', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\DestinoEmbarqueController::class, 'bodegasPlaneacion']);
                Route::apiResource('destinos-embarque', App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\DestinoEmbarqueController::class)
                    ->parameters(['destinos-embarque' => 'destino'])
                    ->only(['index', 'store', 'update']);
                Route::apiResource('embarques', App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\EmbarqueEmpaqueController::class)
                    ->parameters(['embarques' => 'embarque']);

                // Pre-Embarques (escaneo QR)
                Route::apiResource('pre-embarques', App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\PreEmbarqueEmpaqueController::class)
                    ->parameters(['pre-embarques' => 'preEmbarque'])
                    ->except(['update']);
                Route::patch('pre-embarques/{preEmbarque}/espacios', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\PreEmbarqueEmpaqueController::class, 'updateEspacios']);
                Route::post('pre-embarques/{preEmbarque}/scan', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\PreEmbarqueEmpaqueController::class, 'scanPallet']);
                Route::delete('pre-embarques/{preEmbarque}/pallets/{produccion}', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\PreEmbarqueEmpaqueController::class, 'removePallet']);
                Route::post('pre-embarques/{preEmbarque}/swap-pallets', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\PreEmbarqueEmpaqueController::class, 'swapPallets']);
                Route::get('pre-embarques/{preEmbarque}/convertir-datos', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\PreEmbarqueEmpaqueController::class, 'convertirDatos']);
                Route::post('pre-embarques/{preEmbarque}/completar', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\PreEmbarqueEmpaqueController::class, 'completar']);
                Route::post('pre-embarques/{preEmbarque}/continuar', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\PreEmbarqueEmpaqueController::class, 'continuarEn']);
                Route::post('pre-embarques/{preEmbarque}/regresar', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\PreEmbarqueEmpaqueController::class, 'regresar']);

                // Consignatarios
                Route::get('consignatarios/list', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\ConsignatarioController::class, 'list']);
                Route::apiResource('consignatarios', App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\ConsignatarioController::class)
                    ->parameters(['consignatarios' => 'consignatario']);

                // Venta de Rezaga
                Route::post('salida-rezaga/{salidaRezaga}/revisar', [App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\SalidaRezagaEmpaqueController::class, 'revisar']);
                Route::apiResource('salida-rezaga', App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\SalidaRezagaEmpaqueController::class)
                    ->parameters(['salida-rezaga' => 'salidaRezaga']);

                // Calidad
                Route::apiResource('calidad', App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Empaque\CalidadEmpaqueController::class)
                    ->parameters(['calidad' => 'calidad']);
            });

            // Módulo Maquinaria y equipo → Combustible (bitácora de tanques y despachos)
            Route::group([], base_path('routes/combustible.php'));
        });
    });

    // =====================================================
    // RUTAS DE ADMINISTRACIÓN GLOBAL
    // Accesibles solo para usuarios administradores
    // =====================================================
    Route::middleware('admin')->prefix('admin')->group(function () {
        // Resumen del panel (Dashboard)
        Route::get('dashboard', [App\Http\Controllers\Api\Admin\DashboardController::class, 'index']);

        // Ajustes del sistema
        Route::get('settings', [App\Http\Controllers\Api\Admin\SystemSettingsController::class, 'show']);
        Route::put('settings', [App\Http\Controllers\Api\Admin\SystemSettingsController::class, 'update']);
        Route::post('settings/mail/test', [App\Http\Controllers\Api\Admin\SystemSettingsController::class, 'sendTestMail']);

        // Respaldos de la base de datos (solo superadmin)
        Route::middleware('admin:superadmin')->prefix('backups')->group(function () {
            Route::get('/', [App\Http\Controllers\Api\Admin\DatabaseBackupController::class, 'index']);
            Route::get('status', [App\Http\Controllers\Api\Admin\DatabaseBackupController::class, 'status']);
            Route::post('/', [App\Http\Controllers\Api\Admin\DatabaseBackupController::class, 'store']);
            Route::put('config', [App\Http\Controllers\Api\Admin\DatabaseBackupController::class, 'updateConfig']);
            Route::post('{backup}/download-url', [App\Http\Controllers\Api\Admin\DatabaseBackupController::class, 'downloadUrl']);
            Route::delete('{backup}', [App\Http\Controllers\Api\Admin\DatabaseBackupController::class, 'destroy']);
        });

        // Logs de actividad
        Route::get('logs', [App\Http\Controllers\Api\Admin\ActivityLogController::class, 'index']);
        Route::get('logs/stats', [App\Http\Controllers\Api\Admin\ActivityLogController::class, 'stats']);
        Route::get('logs/models', [App\Http\Controllers\Api\Admin\ActivityLogController::class, 'models']);
        Route::get('logs/{id}', [App\Http\Controllers\Api\Admin\ActivityLogController::class, 'show']);

        // Horarios de trabajo globales
        Route::apiResource('schedules', App\Http\Controllers\Api\Admin\ScheduleController::class)
            ->parameters(['schedules' => 'schedule']);

        // Asignación de horarios a empresas
        Route::post('schedules/{schedule}/assign', [App\Http\Controllers\Api\Admin\ScheduleController::class, 'assignToEnterprise']);
        Route::delete('schedules/{schedule}/unassign/{enterprise}', [App\Http\Controllers\Api\Admin\ScheduleController::class, 'unassignFromEnterprise']);
        Route::get('enterprises/{enterprise}/schedules', [App\Http\Controllers\Api\Admin\ScheduleController::class, 'forEnterprise']);
        Route::get('enterprises/{enterprise}/schedules/available', [App\Http\Controllers\Api\Admin\ScheduleController::class, 'availableForEnterprise']);

        // Acceso de entidades entre empresas
        Route::prefix('enterprises/{enterprise}/entity-access')->group(function () {
            Route::get('/', [App\Http\Controllers\Api\Admin\EntityAccessController::class, 'index']);
            Route::get('available', [App\Http\Controllers\Api\Admin\EntityAccessController::class, 'available']);
            Route::post('share', [App\Http\Controllers\Api\Admin\EntityAccessController::class, 'share']);
            Route::delete('{entity}', [App\Http\Controllers\Api\Admin\EntityAccessController::class, 'revoke']);
            Route::patch('{entity}', [App\Http\Controllers\Api\Admin\EntityAccessController::class, 'updateAccess']);
        });

        // Configuración de procesos de aprobación
        Route::prefix('approval-processes')->group(function () {
            Route::get('form-data', [App\Http\Controllers\Api\Admin\ApprovalConfigController::class, 'formData']);
            Route::get('/', [App\Http\Controllers\Api\Admin\ApprovalConfigController::class, 'index']);
            Route::post('/', [App\Http\Controllers\Api\Admin\ApprovalConfigController::class, 'store']);
            Route::get('{process}', [App\Http\Controllers\Api\Admin\ApprovalConfigController::class, 'show']);
            Route::put('{process}', [App\Http\Controllers\Api\Admin\ApprovalConfigController::class, 'update']);
            Route::delete('{process}', [App\Http\Controllers\Api\Admin\ApprovalConfigController::class, 'destroy']);
            Route::post('{process}/toggle-approval', [App\Http\Controllers\Api\Admin\ApprovalConfigController::class, 'toggleApproval']);

            // Steps (reglas de aprobación)
            Route::get('{process}/steps', [App\Http\Controllers\Api\Admin\ApprovalConfigController::class, 'getSteps']);
            Route::post('{process}/steps', [App\Http\Controllers\Api\Admin\ApprovalConfigController::class, 'addStep']);
            Route::put('{process}/steps/{step}', [App\Http\Controllers\Api\Admin\ApprovalConfigController::class, 'updateStep']);
            Route::delete('{process}/steps/{step}', [App\Http\Controllers\Api\Admin\ApprovalConfigController::class, 'deleteStep']);
        });
    });

    // Rutas específicas de Splendid by Porvenir
    Route::prefix('splendidbyporvenir')->group(function () {

        // =====================================================
        // APLICACIÓN ADMINISTRACIÓN (mismos controllers que SF)
        // =====================================================
        Route::prefix('administration')->group(function () {
            // Activos Fijos y Organización: grupo genérico {empresa}/administration (al final).

            // Proveedores (catálogo global): lo que usa la pantalla de órdenes de compra
            Route::prefix('catalogos')->group(function () {
                Route::get('proveedores/list', [App\Http\Controllers\Api\SplendidFarms\Administration\SupplierController::class, 'list']);
                Route::post('proveedores', [App\Http\Controllers\Api\SplendidFarms\Administration\SupplierController::class, 'store']);
            });
        });

        // =====================================================
        // APLICACIÓN INVENTARIO (mismos controllers que SF)
        // =====================================================
        Route::prefix('inventario')->group(function () {

            // Módulo Catálogos
            Route::prefix('catalogos')->group(function () {
                Route::get('categorias/tree', [App\Http\Controllers\Api\SplendidFarms\Inventory\ProductCategoryController::class, 'tree']);
                Route::apiResource('categorias', App\Http\Controllers\Api\SplendidFarms\Inventory\ProductCategoryController::class)
                    ->parameters(['categorias' => 'category']);

                Route::get('unidades/convert', [App\Http\Controllers\Api\SplendidFarms\Inventory\UnitOfMeasureController::class, 'convert']);
                Route::apiResource('unidades', App\Http\Controllers\Api\SplendidFarms\Inventory\UnitOfMeasureController::class)
                    ->parameters(['unidades' => 'unit']);

                // Artículos con soporte de importación entre empresas
                Route::get('articulos/available-import', [App\Http\Controllers\Api\SplendidFarms\Inventory\ProductController::class, 'availableForImport']);
                Route::post('articulos/import', [App\Http\Controllers\Api\SplendidFarms\Inventory\ProductController::class, 'importProducts']);
                Route::post('articulos/control-lotes', [App\Http\Controllers\Api\SplendidFarms\Inventory\ProductController::class, 'actualizarControlLotes']);
                Route::delete('articulos/{product}/unlink', [App\Http\Controllers\Api\SplendidFarms\Inventory\ProductController::class, 'unlinkProduct']);
                Route::get('articulos/{product}/stock', [App\Http\Controllers\Api\SplendidFarms\Inventory\ProductController::class, 'stock']);
                Route::get('articulos/{product}/usado-en-recetas', [App\Http\Controllers\Api\SplendidFarms\Inventory\ProductController::class, 'usadoEnRecetas']);
                Route::apiResource('articulos', App\Http\Controllers\Api\SplendidFarms\Inventory\ProductController::class)
                    ->parameters(['articulos' => 'product']);

                Route::get('marcas/list', [App\Http\Controllers\Api\SplendidFarms\Inventory\BrandController::class, 'list']);
                Route::apiResource('marcas', App\Http\Controllers\Api\SplendidFarms\Inventory\BrandController::class)
                    ->parameters(['marcas' => 'brand']);

                Route::apiResource('tipos-carga', App\Http\Controllers\Api\SplendidFarms\Inventory\TipoCargaController::class)
                    ->parameters(['tipos-carga' => 'tipoCarga']);

                Route::apiResource('tipos-movimiento', App\Http\Controllers\Api\SplendidFarms\Inventory\MovementTypeController::class)
                    ->parameters(['tipos-movimiento' => 'type']);

                Route::post('recetas/{recipe}/items', [App\Http\Controllers\Api\SplendidFarms\Inventory\RecipeController::class, 'addItem']);
                Route::put('recetas/{recipe}/items/{item}', [App\Http\Controllers\Api\SplendidFarms\Inventory\RecipeController::class, 'updateItem']);
                Route::delete('recetas/{recipe}/items/{item}', [App\Http\Controllers\Api\SplendidFarms\Inventory\RecipeController::class, 'deleteItem']);
                Route::post('recetas/{recipe}/recalculate-cost', [App\Http\Controllers\Api\SplendidFarms\Inventory\RecipeController::class, 'recalculateCost']);
                Route::get('recetas/{recipe}/uso', [App\Http\Controllers\Api\SplendidFarms\Inventory\RecipeController::class, 'uso']);
                Route::get('recetas/{recipe}/versions', [App\Http\Controllers\Api\SplendidFarms\Inventory\RecipeController::class, 'versions']);
                Route::post('recetas/{recipe}/versions/{versionNumber}/restore', [App\Http\Controllers\Api\SplendidFarms\Inventory\RecipeController::class, 'restoreVersion']);
                Route::post('recetas/{recipe}/submit-for-approval', [App\Http\Controllers\Api\SplendidFarms\Inventory\RecipeController::class, 'submitForApproval']);
                Route::post('recetas/{recipe}/approve', [App\Http\Controllers\Api\SplendidFarms\Inventory\RecipeController::class, 'approve']);
                Route::post('recetas/{recipe}/reject', [App\Http\Controllers\Api\SplendidFarms\Inventory\RecipeController::class, 'reject']);
                Route::apiResource('recetas', App\Http\Controllers\Api\SplendidFarms\Inventory\RecipeController::class)
                    ->parameters(['recetas' => 'recipe']);
            });

            // Módulo Operaciones
            Route::prefix('operaciones')->group(function () {
                // Entidades accesibles para selects
                Route::get('entidades-accesibles', [App\Http\Controllers\Api\SplendidFarms\Inventory\InventoryMovementController::class, 'accessibleEntities']);
                Route::get('entidades/{entity}/stock', [App\Http\Controllers\Api\SplendidFarms\Inventory\InventoryMovementController::class, 'entityStock']);
                Route::get('stock/lotes', [App\Http\Controllers\Api\SplendidFarms\Inventory\InventoryMovementController::class, 'lotesDisponibles']);

                // Movimientos generales
                Route::get('movimientos/next-folio', [App\Http\Controllers\Api\SplendidFarms\Inventory\InventoryMovementController::class, 'nextFolio']);
                Route::apiResource('movimientos', App\Http\Controllers\Api\SplendidFarms\Inventory\InventoryMovementController::class)
                    ->parameters(['movimientos' => 'movement']);
                Route::get('movimientos/{movement}/pdf', [App\Http\Controllers\Api\SplendidFarms\Inventory\InventoryMovementController::class, 'pdf']);
                Route::post('movimientos/{movement}/approve', [App\Http\Controllers\Api\SplendidFarms\Inventory\InventoryMovementController::class, 'approve']);
                Route::post('movimientos/{movement}/cancel', [App\Http\Controllers\Api\SplendidFarms\Inventory\InventoryMovementController::class, 'cancel']);
            });

            // Módulo Compras
            Route::prefix('compras')->group(function () {
                Route::get('contexto', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class, 'contexto']);
                Route::get('ordenes/{order}/capacidades', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class, 'capacidades']);
                Route::get('ordenes/{order}/pdf', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class, 'pdf']);
                Route::post('ordenes/{order}/submit', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class, 'submit']);
                Route::post('ordenes/{order}/approve', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class, 'approve']);
                Route::post('ordenes/{order}/reject', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class, 'reject']);
                Route::post('ordenes/{order}/send', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class, 'send']);
                Route::post('ordenes/{order}/send/vista-previa', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class, 'vistaPreviaEnvio']);
                Route::post('ordenes/{order}/confirm', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class, 'confirm']);
                Route::post('ordenes/{order}/cancel', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class, 'cancel']);
                Route::post('ordenes/{order}/duplicate', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class, 'duplicate']);
                Route::get('ordenes/{order}/pending-items', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class, 'pendingItems']);
                Route::post('ordenes/{order}/details', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class, 'addDetail']);
                Route::put('ordenes/{order}/details/{detail}', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class, 'updateDetail']);
                Route::delete('ordenes/{order}/details/{detail}', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class, 'deleteDetail']);
                Route::apiResource('ordenes', App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseOrderController::class)
                    ->parameters(['ordenes' => 'order']);

                Route::get('recepciones/ordenes-recibibles', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseReceiptController::class, 'ordenesRecibibles']);
                Route::post('recepciones/from-order/{order}', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseReceiptController::class, 'fromPurchaseOrder']);
                Route::post('recepciones/{receipt}/submit', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseReceiptController::class, 'submit']);
                Route::post('recepciones/{receipt}/regresar', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseReceiptController::class, 'regresar']);
                Route::post('recepciones/{receipt}/cancel', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseReceiptController::class, 'cancel']);
                Route::post('recepciones/{receipt}/confirmar', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseReceiptController::class, 'confirmar']);
                Route::post('recepciones/{receipt}/complete', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseReceiptController::class, 'confirmar']);
                Route::post('recepciones/{receipt}/deshacer', [App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseReceiptController::class, 'deshacer']);
                Route::apiResource('recepciones', App\Http\Controllers\Api\SplendidFarms\Inventory\PurchaseReceiptController::class)
                    ->parameters(['recepciones' => 'receipt']);
            });

            // Módulo Reportes
            Route::prefix('reportes')->group(function () {
                Route::get('stock', [App\Http\Controllers\Api\SplendidFarms\Inventory\InventoryReportController::class, 'stock']);
                Route::get('gasto-produccion', [App\Http\Controllers\Api\SplendidFarms\Inventory\InventoryReportController::class, 'productionConsumption']);
                Route::get('movimientos', [App\Http\Controllers\Api\SplendidFarms\Inventory\InventoryReportController::class, 'movements']);
                Route::get('valorizado', [App\Http\Controllers\Api\SplendidFarms\Inventory\InventoryReportController::class, 'valued']);
                Route::get('alertas', [App\Http\Controllers\Api\SplendidFarms\Inventory\InventoryReportController::class, 'alerts']);
                Route::get('kardex/{product}', [App\Http\Controllers\Api\SplendidFarms\Inventory\InventoryReportController::class, 'productKardex']);
                Route::get('kardex-productor/{productor}', [App\Http\Controllers\Api\SplendidFarms\Inventory\InventoryReportController::class, 'kardexProductor']);
            });
        });

        // Ventas
        Route::prefix('sales')->group(function () {
            Route::prefix('gestion-producto')->group(function () {
                Route::prefix('etiquetas-sscc')->group(function () {
                    Route::get('/', [App\Http\Controllers\Api\SplendidByPorvenir\Sales\SsccLabelController::class, 'index']);
                    Route::post('preview-excel', [App\Http\Controllers\Api\SplendidByPorvenir\Sales\SsccLabelController::class, 'previewExcel']);
                    Route::post('importar-excel', [App\Http\Controllers\Api\SplendidByPorvenir\Sales\SsccLabelController::class, 'importExcel']);
                    Route::post('crear-manual', [App\Http\Controllers\Api\SplendidByPorvenir\Sales\SsccLabelController::class, 'createManual']);
                    Route::post('marcar-impresas', [App\Http\Controllers\Api\SplendidByPorvenir\Sales\SsccLabelController::class, 'markPrinted']);
                    Route::post('eliminar-manifiesto', [App\Http\Controllers\Api\SplendidByPorvenir\Sales\SsccLabelController::class, 'destroyByManifest']);
                    Route::delete('{ssccLabel}', [App\Http\Controllers\Api\SplendidByPorvenir\Sales\SsccLabelController::class, 'destroy']);
                });
            });
        });

        // Exportaciones
        Route::prefix('exports')->group(function () {
            // Rutas de exportaciones...
        });

        // Compras
        Route::prefix('purchases')->group(function () {
            // Rutas de compras...
        });
    });

    // =====================================================
    // RUTAS DE GRUPO ESPLÉNDIDO
    // Corporativo central - acceso a todas las empresas
    // =====================================================
    Route::prefix('grupoesplendido')->group(function () {

        // =====================================================
        // APLICACIÓN RECURSOS HUMANOS
        // Gestión centralizada de empleados de todas las empresas
        // =====================================================
        Route::prefix('rh')->group(function () {

            // Submódulo Departamentos
            Route::get('departamentos/tree', [App\Http\Controllers\Api\GrupoEsplendido\RH\DepartmentController::class, 'tree']);
            Route::prefix('departamentos/{department}')->group(function () {
                Route::get('areas', [App\Http\Controllers\Api\GrupoEsplendido\RH\DepartmentController::class, 'getAreas']);
                Route::get('areas/available', [App\Http\Controllers\Api\GrupoEsplendido\RH\DepartmentController::class, 'availableAreas']);
                Route::post('areas', [App\Http\Controllers\Api\GrupoEsplendido\RH\DepartmentController::class, 'assignArea']);
                Route::put('areas/{area}', [App\Http\Controllers\Api\GrupoEsplendido\RH\DepartmentController::class, 'updateArea']);
                Route::delete('areas/{area}', [App\Http\Controllers\Api\GrupoEsplendido\RH\DepartmentController::class, 'unassignArea']);
            });
            Route::apiResource('departamentos', App\Http\Controllers\Api\GrupoEsplendido\RH\DepartmentController::class)
                ->parameters(['departamentos' => 'department']);

            // Submódulo Puestos
            Route::get('puestos/hierarchy-levels', [App\Http\Controllers\Api\GrupoEsplendido\RH\PositionController::class, 'hierarchyLevels']);
            Route::apiResource('puestos', App\Http\Controllers\Api\GrupoEsplendido\RH\PositionController::class)
                ->parameters(['puestos' => 'position']);

            // Submódulo Empleados
            Route::prefix('empleados')->group(function () {
                Route::post('{employee}/regenerate-qr', [App\Http\Controllers\Api\GrupoEsplendido\RH\EmployeeController::class, 'regenerateQR']);
                Route::post('{employee}/regenerate-pin', [App\Http\Controllers\Api\GrupoEsplendido\RH\EmployeeController::class, 'regeneratePIN']);
                Route::get('{employee}/credential', [App\Http\Controllers\Api\GrupoEsplendido\RH\EmployeeController::class, 'getCredential']);
                Route::post('{employee}/terminate', [App\Http\Controllers\Api\GrupoEsplendido\RH\EmployeeController::class, 'terminate']);
                Route::post('{id}/restaurar', [App\Http\Controllers\Api\GrupoEsplendido\RH\EmployeeController::class, 'restore'])->whereNumber('id');
                Route::post('{employee}/face-template', [App\Http\Controllers\Api\GrupoEsplendido\RH\EmployeeFaceTemplateController::class, 'store']);
                Route::delete('{employee}/face-template', [App\Http\Controllers\Api\GrupoEsplendido\RH\EmployeeFaceTemplateController::class, 'destroy']);
                Route::get('{employee}/face-template/photo', [App\Http\Controllers\Api\GrupoEsplendido\RH\EmployeeFaceTemplateController::class, 'photo']);
            });
            Route::apiResource('empleados', App\Http\Controllers\Api\GrupoEsplendido\RH\EmployeeController::class)
                ->parameters(['empleados' => 'employee']);

            // Submódulo Horarios
            Route::apiResource('horarios', App\Http\Controllers\Api\GrupoEsplendido\RH\WorkScheduleController::class)
                ->parameters(['horarios' => 'workSchedule']);

            // Submódulo Asistencia
            Route::prefix('asistencia')->group(function () {
                Route::get('dashboard', [App\Http\Controllers\Api\GrupoEsplendido\RH\AttendanceController::class, 'todayDashboard']);
                Route::get('reporte', [App\Http\Controllers\Api\GrupoEsplendido\RH\AttendanceController::class, 'report']);
                Route::get('reporte-checador', [App\Http\Controllers\Api\GrupoEsplendido\RH\AttendanceController::class, 'checkerReport']);
                Route::get('configuracion-jornada', [App\Http\Controllers\Api\Asistencia\ConfiguracionJornadaController::class, 'mostrar'])->defaults('ambito', 'rh');
                Route::put('configuracion-jornada', [App\Http\Controllers\Api\Asistencia\ConfiguracionJornadaController::class, 'guardar'])->defaults('ambito', 'rh');
                Route::get('fotos-miniatura', App\Http\Controllers\Api\Asistencia\MiniaturasChecadasController::class)->defaults('ambito', 'rh');
                Route::post('importar-excel', [App\Http\Controllers\Api\GrupoEsplendido\RH\AttendanceController::class, 'importExcel']);
                Route::get('nomina-resumen', [App\Http\Controllers\Api\GrupoEsplendido\RH\AttendanceController::class, 'payrollSummary']);
            });

            // Submódulo Revisión de checador biométrico (ANTES del apiResource para evitar shadowing)
            Route::prefix('asistencia/checador')->group(function () {
                Route::get('/', [App\Http\Controllers\Api\GrupoEsplendido\RH\TimeClockCheckController::class, 'index']);
                Route::post('{timeClockCheck}/review', [App\Http\Controllers\Api\GrupoEsplendido\RH\TimeClockCheckController::class, 'review']);
                Route::get('{timeClockCheck}/evidence-photo', [App\Http\Controllers\Api\GrupoEsplendido\RH\TimeClockCheckController::class, 'evidencePhoto']);
            });

            // Submódulo Administración de dispositivos emparejados
            Route::prefix('asistencia/dispositivos')->group(function () {
                Route::get('/', [App\Http\Controllers\Api\GrupoEsplendido\RH\DevicePairingAdminController::class, 'index']);
                Route::post('{devicePairing}/revocar', [App\Http\Controllers\Api\GrupoEsplendido\RH\DevicePairingAdminController::class, 'revoke']);
            });

            // Emparejamiento del kiosco fijo
            Route::post('checador-fijo/pair', [App\Http\Controllers\Api\GrupoEsplendido\RH\DevicePairingController::class, 'pairKiosk']);

            Route::apiResource('asistencia', App\Http\Controllers\Api\GrupoEsplendido\RH\AttendanceController::class)
                ->parameters(['asistencia' => 'attendance']);

            // Submódulo Vacaciones
            Route::prefix('vacaciones')->group(function () {
                // Historial capturado por RH (lo que llevaban en Excel): cuenta como días tomados.
                Route::get('historico', [App\Http\Controllers\Api\GrupoEsplendido\RH\VacationHistoryController::class, 'index']);
                Route::post('historico', [App\Http\Controllers\Api\GrupoEsplendido\RH\VacationHistoryController::class, 'store']);
                Route::post('historico/importar/leer', [App\Http\Controllers\Api\GrupoEsplendido\RH\VacationHistoryController::class, 'leer']);
                Route::post('historico/importar/validar', [App\Http\Controllers\Api\GrupoEsplendido\RH\VacationHistoryController::class, 'validar']);
                Route::post('historico/importar', [App\Http\Controllers\Api\GrupoEsplendido\RH\VacationHistoryController::class, 'importar']);
                Route::put('historico/{historico}', [App\Http\Controllers\Api\GrupoEsplendido\RH\VacationHistoryController::class, 'update'])->whereNumber('historico');
                Route::delete('historico/{historico}', [App\Http\Controllers\Api\GrupoEsplendido\RH\VacationHistoryController::class, 'destroy'])->whereNumber('historico');

                // Rutas de cálculo según Ley Federal del Trabajo México
                Route::get('tabla-lft', [App\Http\Controllers\Api\GrupoEsplendido\RH\VacationController::class, 'getVacationTable']);
                Route::get('mis-permisos', [App\Http\Controllers\Api\GrupoEsplendido\RH\VacationController::class, 'misPermisos']);
                // Pantalla de RH: saldos de todos y festivos del calendario del equipo
                Route::get('saldos', [App\Http\Controllers\Api\GrupoEsplendido\RH\VacationController::class, 'saldos']);
                Route::get('festivos-rango', [App\Http\Controllers\Api\GrupoEsplendido\RH\VacationController::class, 'festivosRango']);
                Route::post('calcular-dias', [App\Http\Controllers\Api\GrupoEsplendido\RH\VacationController::class, 'calculateDays']);
                // Vista previa del formulario de RH (días sin domingos ni festivos, saldo y adelanto)
                Route::post('calcular', [App\Http\Controllers\Api\GrupoEsplendido\RH\VacationController::class, 'calcular']);
                Route::post('inicializar-balances', [App\Http\Controllers\Api\GrupoEsplendido\RH\VacationController::class, 'initializeBalances']);
                Route::get('empleado/{employee}/info', [App\Http\Controllers\Api\GrupoEsplendido\RH\VacationController::class, 'getEmployeeVacationInfo']);
                Route::post('empleado/{employee}/recalcular', [App\Http\Controllers\Api\GrupoEsplendido\RH\VacationController::class, 'recalculateBalance']);
                Route::post('empleado/{employee}/ajuste', [App\Http\Controllers\Api\GrupoEsplendido\RH\VacationController::class, 'applyAdjustment']);
                Route::get('empleado/{employee}/historial', [App\Http\Controllers\Api\GrupoEsplendido\RH\VacationController::class, 'getBalanceHistory']);

                // Avisos al empleado (WhatsApp manual e historial)
                Route::get('{vacation}/whatsapp-mensaje', [App\Http\Controllers\Api\GrupoEsplendido\RH\VacationAvisoController::class, 'mensaje']);
                Route::post('{vacation}/avisos/whatsapp', [App\Http\Controllers\Api\GrupoEsplendido\RH\VacationAvisoController::class, 'registrar']);
                Route::get('{vacation}/avisos', [App\Http\Controllers\Api\GrupoEsplendido\RH\VacationAvisoController::class, 'avisos']);

                // Rutas existentes
                Route::get('balance', [App\Http\Controllers\Api\GrupoEsplendido\RH\VacationController::class, 'getBalance']);
                Route::post('{vacation}/visto-bueno', [App\Http\Controllers\Api\GrupoEsplendido\RH\VacationController::class, 'vistoBueno']);
                Route::post('{vacation}/aprobar', [App\Http\Controllers\Api\GrupoEsplendido\RH\VacationController::class, 'approve']);
                Route::post('{vacation}/rechazar', [App\Http\Controllers\Api\GrupoEsplendido\RH\VacationController::class, 'reject']);
                Route::post('{vacation}/cancelar', [App\Http\Controllers\Api\GrupoEsplendido\RH\VacationController::class, 'cancel']);
            });
            Route::apiResource('vacaciones', App\Http\Controllers\Api\GrupoEsplendido\RH\VacationController::class)
                ->parameters(['vacaciones' => 'vacation']);

            // Submódulo Festivos
            Route::prefix('festivos')->group(function () {
                Route::get('mis-permisos', [App\Http\Controllers\Api\GrupoEsplendido\RH\HolidayController::class, 'misPermisos']);
                Route::post('cargar-oficiales', [App\Http\Controllers\Api\GrupoEsplendido\RH\HolidayController::class, 'cargarOficiales']);
                Route::get('empresas', [App\Http\Controllers\Api\GrupoEsplendido\RH\HolidayController::class, 'empresas']);
                Route::put('empresas/{enterprise}', [App\Http\Controllers\Api\GrupoEsplendido\RH\HolidayController::class, 'actualizarEmpresa']);
            });
            Route::apiResource('festivos', App\Http\Controllers\Api\GrupoEsplendido\RH\HolidayController::class)
                ->parameters(['festivos' => 'holiday'])
                ->except(['show']);

            // Submódulo Incidencias
            Route::prefix('incidencias')->group(function () {
                Route::get('resumen-empleado', [App\Http\Controllers\Api\GrupoEsplendido\RH\IncidentController::class, 'employeeSummary']);
                Route::post('{incident}/aprobar', [App\Http\Controllers\Api\GrupoEsplendido\RH\IncidentController::class, 'approve']);
                Route::post('{incident}/rechazar', [App\Http\Controllers\Api\GrupoEsplendido\RH\IncidentController::class, 'reject']);
            });
            Route::apiResource('incidencias', App\Http\Controllers\Api\GrupoEsplendido\RH\IncidentController::class)
                ->parameters(['incidencias' => 'incident']);

            // Catálogo de Tipos de Incidencia
            Route::prefix('tipos-incidencia')->group(function () {
                Route::get('categorias', [App\Http\Controllers\Api\GrupoEsplendido\RH\IncidentTypeController::class, 'categories']);
                Route::post('crear-defecto', [App\Http\Controllers\Api\GrupoEsplendido\RH\IncidentTypeController::class, 'createDefaults']);
            });
            Route::apiResource('tipos-incidencia', App\Http\Controllers\Api\GrupoEsplendido\RH\IncidentTypeController::class)
                ->parameters(['tipos-incidencia' => 'incidentType']);
        });
    });

    // =====================================================
    // ADMINISTRACIÓN → ACTIVOS FIJOS Y ORGANIZACIÓN (cualquier empresa)
    // Un solo grupo genérico por slug de la URL, sin lista de slugs fijos: un
    // cambio de nombre/slug o una empresa nueva no lo rompe. EmpresaDeLaRuta
    // exige que la empresa exista y que el usuario tenga acceso, fija
    // X-Enterprise-Slug al slug de la URL y olvida el parámetro {empresa}.
    // Va al final para que los prefijos fijos de arriba ganen. El menú y los
    // permisos salen de la BD (apps/módulos/submódulos de cada usuario).
    // =====================================================
    Route::prefix('{empresa}/administration')
        ->where(['empresa' => '[A-Za-z0-9_-]+'])
        ->middleware(App\Http\Middleware\EmpresaDeLaRuta::class)
        ->group(function () {
            Route::group([], base_path('routes/activos-fijos.php'));
            Route::group([], base_path('routes/abastecimiento.php'));
            Route::group([], base_path('routes/organizacion.php'));
        });

    // =====================================================
    // INVENTARIO → CATÁLOGOS (cualquier empresa)
    // Categorías, unidades, artículos, marcas y recetas con los controladores de
    // Splendid Farms (aislados por X-Enterprise-Slug, que EmpresaDeLaRuta fija al
    // slug de la URL). Antes estaba atado al slug fijo canes-agro. Va después de
    // los prefijos fijos: splendidfarms y splendidbyporvenir tienen sus propias
    // rutas de inventario y siguen ganando; esto solo aporta las de
    // inventario/catalogos para las demás empresas.
    // =====================================================
    Route::prefix('{empresa}/inventario')
        ->where(['empresa' => '[A-Za-z0-9_-]+'])
        ->middleware(App\Http\Middleware\EmpresaDeLaRuta::class)
        ->group(base_path('routes/inventario-catalogos-empresa.php'));

    // Ventas de las empresas que facturan en ABCSoft (config/abcsoft.php): solo lectura.
    Route::prefix('{empresa}/ventas')
        ->where(['empresa' => '[A-Za-z0-9_-]+'])
        ->middleware(App\Http\Middleware\EmpresaDeLaRuta::class)
        ->group(base_path('routes/ventas.php'));
});

// =====================================================
// RUTAS DEL CHECADOR DE ASISTENCIA
// 'sync' y 'server-time' son PÚBLICAS a propósito (sin Sanctum) — el
// empleado no tiene cuenta individual. Desde este plan, 'sync' ya no recibe
// número+PIN: el cliente identifica al empleado localmente por matching
// facial contra el roster-package (ver RosterPackageController) y manda el
// employee_id ya resuelto, protegido por el middleware 'device.token'
// (X-Device-Token, ver AuthenticateDeviceToken). 'status' y 'today-checks'
// NO tienen consumidor actual (ChecadorView.jsx / useTimeClock.js ya no las
// llama) y exponen PII de empleados (nombre, foto, depto) a cualquiera
// con un employee_number adivinable, así que van detrás de Sanctum.
// Throttle en las 4: 'sync' es el único endpoint público de escritura del
// feature, y 'status' / 'today-checks' son endpoints de lectura con PII
// que no deben poder scrapearse ni ya autenticado.
// =====================================================
Route::prefix('checador')->middleware('throttle:30,1')->group(function () {
    Route::post('sync', [App\Http\Controllers\Api\GrupoEsplendido\RH\TimeClockController::class, 'sync'])
        ->middleware('device.token');
    Route::get('server-time', [App\Http\Controllers\Api\GrupoEsplendido\RH\TimeClockController::class, 'serverTime']);
    // El tercer segmento ('pair') le da a este límite su propia clave en el
    // RateLimiter, aislada del throttle:30,1 del grupo (sin ese segmento,
    // ambos limiters comparten la misma clave sha1(dominio|ip) y el cupo
    // real termina siendo mucho menor y compartido con /checador/sync y
    // demás rutas del grupo — ver hallazgo Bloqueante de la revisión final).
    Route::post('pair', [App\Http\Controllers\Api\GrupoEsplendido\RH\DevicePairingController::class, 'pairSelf'])
        ->middleware('throttle:5,1,pair');
    Route::get('status', [App\Http\Controllers\Api\GrupoEsplendido\RH\TimeClockController::class, 'getStatus'])
        ->middleware('auth:sanctum');
    Route::get('today-checks', [App\Http\Controllers\Api\GrupoEsplendido\RH\TimeClockController::class, 'todayChecks'])
        ->middleware('auth:sanctum');
    Route::get('roster-package', App\Http\Controllers\Api\GrupoEsplendido\RH\RosterPackageController::class)
        ->middleware('device.token');
});

// =====================================================
// CHECADOR DE CAMPO SF — APP DIRECTA (público, fuera de auth:sanctum)
// El celular se empareja UNA vez con usuario y contraseña de Sentinel
// ('emparejar') y de ahí en adelante usa el token de dispositivo
// (X-Device-Token, middleware 'sf.field.device', solo emparejamientos
// sf_field). No crea token Sanctum y no abre ninguna otra ruta de la API.
// Como en /checador/pair, el tercer segmento ('emparejar-campo') le da a
// 'emparejar' su propia clave en el RateLimiter, aislada del throttle:30,1
// del grupo (si no, comparten clave y el cupo real sería mucho menor).
// =====================================================
Route::prefix('checador-campo')->middleware('throttle:30,1')->group(function () {
    $controller = App\Http\Controllers\Api\SplendidFarms\ChecadorCampo\ChecadorCampoDispositivoController::class;

    Route::post('emparejar', [$controller, 'emparejar'])
        ->middleware('throttle:5,1,emparejar-campo');

    Route::middleware('sf.field.device')->group(function () use ($controller) {
        Route::get('paquete', [$controller, 'paquete']);
        Route::post('sync', [$controller, 'sync']);
        Route::post('rescatar', [$controller, 'rescatar']);
        Route::post('desemparejar', [$controller, 'desemparejar']);
    });
});

// =====================================================
// PORTAL DE VACACIONES (público, sin usuario del sistema)
// El empleado entra con número + PIN y recibe un token propio (X-Portal-Token,
// ver AuthenticatePortalSession). No usa Sanctum ni el emparejamiento del
// checador: un token del portal no abre rutas internas ni al revés.
// 'portal-vacaciones' limita por sesión (AppServiceProvider); el tercer
// segmento de 'throttle:10,1,portal-login' le da al login su propia clave por IP.
// =====================================================
// =====================================================
// COTIZACIÓN POR PROVEEDOR (público, sin usuario): el enlace trae un token de un solo
// uso por proveedor y requisición (solo se guarda su sha256); ver SolicitudesCotizacion.
// =====================================================
Route::prefix('cotizacion-proveedor/{token}')->middleware('throttle:cotizacion-proveedor')->where(['token' => '[A-Za-z0-9_-]{1,100}'])->group(function () {
    Route::get('/', [App\Http\Controllers\Api\Portal\CotizacionProveedorController::class, 'show']);
    Route::post('/', [App\Http\Controllers\Api\Portal\CotizacionProveedorController::class, 'store']);
    Route::post('archivo', [App\Http\Controllers\Api\Portal\CotizacionProveedorController::class, 'archivo']);
});

Route::prefix('portal-vacaciones')->middleware('throttle:portal-vacaciones')->group(function () {
    Route::post('login', [App\Http\Controllers\Api\Portal\VacationPortalController::class, 'login'])
        ->middleware('throttle:10,1,portal-login');

    Route::middleware('portal.vacaciones')->group(function () {
        Route::post('logout', [App\Http\Controllers\Api\Portal\VacationPortalController::class, 'logout']);
        Route::get('yo', [App\Http\Controllers\Api\Portal\VacationPortalController::class, 'yo']);
        Route::post('calcular', [App\Http\Controllers\Api\Portal\VacationPortalController::class, 'calcular']);
        Route::get('solicitudes', [App\Http\Controllers\Api\Portal\VacationPortalController::class, 'solicitudes']);
        Route::get('historial', [App\Http\Controllers\Api\Portal\VacationPortalController::class, 'historial']);
        Route::post('solicitudes', [App\Http\Controllers\Api\Portal\VacationPortalController::class, 'crear']);
        Route::get('solicitudes/{id}', [App\Http\Controllers\Api\Portal\VacationPortalController::class, 'detalle'])->where('id', '[0-9]{1,18}');
        Route::post('solicitudes/{id}/cancelar', [App\Http\Controllers\Api\Portal\VacationPortalController::class, 'cancelar'])->where('id', '[0-9]{1,18}');
        Route::get('solicitudes/{id}/formato', [App\Http\Controllers\Api\Portal\VacationPortalController::class, 'formato'])->where('id', '[0-9]{1,18}');

        // Jefes de departamento: revisan y deciden las solicitudes de su gente (con o sin usuario de Sentinel).
        Route::get('por-revisar', [App\Http\Controllers\Api\Portal\VacationPortalRevisionController::class, 'index']);
        Route::get('por-revisar/{id}', [App\Http\Controllers\Api\Portal\VacationPortalRevisionController::class, 'show'])->where('id', '[0-9]{1,18}');
        Route::post('por-revisar/{id}/aprobar', [App\Http\Controllers\Api\Portal\VacationPortalRevisionController::class, 'aprobar'])->where('id', '[0-9]{1,18}');
        Route::post('por-revisar/{id}/rechazar', [App\Http\Controllers\Api\Portal\VacationPortalRevisionController::class, 'rechazar'])->where('id', '[0-9]{1,18}');
    });
});

// =====================================================
// MÓDULO CRM COMERCIAL
// =====================================================

// Callback público de OAuth Outlook -- Microsoft redirige aquí sin ningún
// Bearer token, así que esta ruta vive fuera de auth:sanctum. La identidad
// se resuelve por el nonce propio del parámetro `state`, no por Auth::user()
// -- ver OutlookIntegracionController::callback().
Route::get('crm/integraciones/outlook/callback', [
    App\Http\Controllers\Api\CRM\OutlookIntegracionController::class, 'callback'
]);

require __DIR__.'/crm.php';
