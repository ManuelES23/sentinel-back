<?php

use App\Http\Controllers\Api\Abastecimiento\ConvenioController;
use App\Http\Controllers\Api\Abastecimiento\CuentaController;
use App\Http\Controllers\Api\Abastecimiento\CultivoController;
use App\Http\Controllers\Api\Abastecimiento\LiquidacionController;
use App\Http\Controllers\Api\Abastecimiento\PermisosController;
use App\Http\Controllers\Api\Abastecimiento\ProductorController;
use App\Http\Controllers\Api\Abastecimiento\RecepcionController;
use App\Http\Controllers\Api\Abastecimiento\TableroController;
use App\Http\Controllers\Api\Abastecimiento\TemporadaController;
use App\Http\Controllers\Api\Abastecimiento\TipoCargaController;
use Illuminate\Support\Facades\Route;

/*
 * Administración → Abastecimiento (Splendid by Porvenir). Se incluye UNA vez en
 * el grupo genérico {empresa}/administration de routes/api.php (middleware
 * EmpresaDeLaRuta); la empresa la resuelve ContextoAbastecimiento desde la URL.
 * Los nombres llevan el prefijo `abastecimiento.` para no chocar con otros módulos.
 */
Route::prefix('abastecimiento')->name('abastecimiento.')->group(function () {
    Route::get('mis-permisos', [PermisosController::class, 'index'])->name('mis-permisos');

    // Tablero (submódulo tablero).
    Route::get('tablero', [TableroController::class, 'index'])->name('tablero');
    Route::get('tablero/exportar', [TableroController::class, 'exportar'])->name('tablero.exportar');

    // Cultivos y variedades (submódulo variedades).
    Route::get('cultivos', [CultivoController::class, 'index'])->name('cultivos.index');
    Route::post('cultivos', [CultivoController::class, 'store'])->name('cultivos.store');
    Route::put('cultivos/{id}', [CultivoController::class, 'update'])->whereNumber('id')->name('cultivos.update');
    Route::delete('cultivos/{id}', [CultivoController::class, 'destroy'])->whereNumber('id')->name('cultivos.destroy');
    Route::post('cultivos/{cultivoId}/variedades', [CultivoController::class, 'storeVariedad'])->whereNumber('cultivoId')->name('cultivos.variedades.store');
    Route::put('variedades/{id}', [CultivoController::class, 'updateVariedad'])->whereNumber('id')->name('variedades.update');
    Route::delete('variedades/{id}', [CultivoController::class, 'destroyVariedad'])->whereNumber('id')->name('variedades.destroy');
    Route::get('productos-crm', [CultivoController::class, 'productosCrm'])->name('variedades.productos-crm');

    // Tipos de carga (submódulo tipos-carga).
    Route::get('tipos-carga', [TipoCargaController::class, 'index'])->name('tipos-carga.index');
    Route::post('tipos-carga', [TipoCargaController::class, 'store'])->name('tipos-carga.store');
    Route::put('tipos-carga/{id}', [TipoCargaController::class, 'update'])->whereNumber('id')->name('tipos-carga.update');
    Route::delete('tipos-carga/{id}', [TipoCargaController::class, 'destroy'])->whereNumber('id')->name('tipos-carga.destroy');

    // Productores y empaques (submódulo productores).
    Route::get('productores', [ProductorController::class, 'index'])->name('productores.index');
    Route::get('productores/list', [ProductorController::class, 'list'])->name('productores.list');
    Route::get('productores/posibles-duplicados', [ProductorController::class, 'posiblesDuplicados'])->name('productores.posibles-duplicados');
    Route::post('productores', [ProductorController::class, 'store'])->name('productores.store');
    Route::put('productores/{id}', [ProductorController::class, 'update'])->whereNumber('id')->name('productores.update');
    Route::delete('productores/{id}', [ProductorController::class, 'destroy'])->whereNumber('id')->name('productores.destroy');

    // Temporadas (submódulo temporadas).
    Route::get('temporadas', [TemporadaController::class, 'index'])->name('temporadas.index');
    Route::post('temporadas', [TemporadaController::class, 'store'])->name('temporadas.store');
    Route::put('temporadas/{id}', [TemporadaController::class, 'update'])->whereNumber('id')->name('temporadas.update');
    Route::delete('temporadas/{id}', [TemporadaController::class, 'destroy'])->whereNumber('id')->name('temporadas.destroy');

    // Convenios y precios (submódulo convenios). `encimados` va antes de cualquier ruta con {id}.
    Route::get('convenios/encimados', [ConvenioController::class, 'encimados'])->name('convenios.encimados');
    Route::get('convenios', [ConvenioController::class, 'index'])->name('convenios.index');
    Route::get('convenios/{id}', [ConvenioController::class, 'show'])->whereNumber('id')->name('convenios.show');
    Route::post('convenios', [ConvenioController::class, 'store'])->name('convenios.store');
    Route::put('convenios/{id}', [ConvenioController::class, 'update'])->whereNumber('id')->name('convenios.update');
    Route::patch('convenios/{id}/estado', [ConvenioController::class, 'estado'])->whereNumber('id')->name('convenios.estado');
    // Importar a un convenio el Excel del sistema de recepción (permiso `recepciones.importar`).
    Route::post('convenios/{id}/recepciones-excel/vista-previa', [RecepcionController::class, 'vistaPreviaExcelConvenio'])->whereNumber('id')->name('convenios.recepciones-excel.vista-previa');
    Route::post('convenios/{id}/recepciones-excel', [RecepcionController::class, 'importarExcelConvenio'])->whereNumber('id')->name('convenios.recepciones-excel');

    // Recepciones (submódulo recepciones). `semana` va antes de cualquier ruta con {id}.
    Route::get('recepciones/semana', [RecepcionController::class, 'semana'])->name('recepciones.semana');
    // Importación desde Excel (permiso `recepciones.importar`). Los segmentos fijos van antes de las rutas con {id}.
    Route::get('recepciones/plantilla', [RecepcionController::class, 'plantilla'])->name('recepciones.plantilla');
    Route::post('recepciones/importar/vista-previa', [RecepcionController::class, 'vistaPreviaImportacion'])->name('recepciones.importar.vista-previa');
    Route::post('recepciones/importar', [RecepcionController::class, 'importar'])->name('recepciones.importar');
    Route::get('recepciones', [RecepcionController::class, 'index'])->name('recepciones.index');
    Route::post('recepciones', [RecepcionController::class, 'store'])->name('recepciones.store');
    Route::put('recepciones/{id}', [RecepcionController::class, 'update'])->whereNumber('id')->name('recepciones.update');
    Route::delete('recepciones/{id}', [RecepcionController::class, 'destroy'])->whereNumber('id')->name('recepciones.destroy');

    // Liquidaciones y cuentas por convenio (submódulo liquidaciones). Los segmentos fijos (`cuentas`) van antes de las rutas con {id}.
    Route::get('liquidaciones/cuentas', [CuentaController::class, 'index'])->name('liquidaciones.cuentas.index');
    Route::get('liquidaciones/cuentas/{convenio}', [CuentaController::class, 'show'])->whereNumber('convenio')->name('liquidaciones.cuentas.show');
    Route::get('liquidaciones/cuentas/{convenio}/estado-cuenta', [CuentaController::class, 'estadoCuenta'])->whereNumber('convenio')->name('liquidaciones.cuentas.estado-cuenta');
    Route::post('liquidaciones/cuentas/{convenio}/pagos', [CuentaController::class, 'registrarPago'])->whereNumber('convenio')->name('liquidaciones.cuentas.pagos.store');
    Route::post('liquidaciones/cuentas/{convenio}/saldo-inicial', [CuentaController::class, 'saldoInicial'])->whereNumber('convenio')->name('liquidaciones.cuentas.saldo-inicial');
    Route::post('liquidaciones/pagos/{id}/cancelar', [CuentaController::class, 'cancelarPago'])->whereNumber('id')->name('liquidaciones.pagos.cancelar');
    // «Liquidar total»: vista previa y liquidación del convenio completo, ficha y cancelación de la liquidación.
    Route::post('liquidaciones/cuentas/{convenio}/previa', [LiquidacionController::class, 'previa'])->whereNumber('convenio')->name('liquidaciones.cuentas.previa');
    Route::post('liquidaciones/cuentas/{convenio}/liquidar', [LiquidacionController::class, 'liquidar'])->whereNumber('convenio')->name('liquidaciones.cuentas.liquidar');
    Route::get('liquidaciones/{id}', [LiquidacionController::class, 'show'])->whereNumber('id')->name('liquidaciones.show');
    Route::post('liquidaciones/{id}/cancelar', [LiquidacionController::class, 'cancelar'])->whereNumber('id')->name('liquidaciones.cancelar');
});
