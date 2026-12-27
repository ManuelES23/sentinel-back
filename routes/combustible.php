<?php

use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\CatalogoController;
use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\DispensadorController;
use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\MaquinaController;
use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\MovimientoController;
use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\PermisosController;
use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\PorRevisarController;
use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\RepartoController;
use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\ReporteController;
use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\TanqueController;
use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\VinculoController;
use Illuminate\Support\Facades\Route;

/*
 * Operación agrícola → Maquinaria y equipo → Combustible (solo Splendid Farms). Se incluye UNA vez
 * en routes/api.php, dentro de `splendidfarms/operacion-agricola` (auth:sanctum), así que las URL son
 * /api/splendidfarms/operacion-agricola/maquinaria/combustible/... Cada controlador exige su permiso
 * del submódulo `combustible` de la empresa splendidfarms (ver PermisoCombustible).
 */
Route::prefix('maquinaria/combustible')->name('combustible.')->group(function () {
    Route::get('mis-permisos', [PermisosController::class, 'index'])->name('mis-permisos');

    // Tanques (view; alta y edición: configurar).
    Route::get('tanques', [TanqueController::class, 'index'])->name('tanques.index');
    Route::post('tanques', [TanqueController::class, 'store'])->name('tanques.store');
    Route::put('tanques/{id}', [TanqueController::class, 'update'])->whereNumber('id')->name('tanques.update');

    // Movimientos (view; captura: create; editar: edit; cancelar: delete).
    Route::get('movimientos', [MovimientoController::class, 'index'])->name('movimientos.index');
    Route::post('movimientos/rellenos', [MovimientoController::class, 'storeRelleno'])->name('movimientos.rellenos.store');
    Route::post('movimientos/traspasos', [MovimientoController::class, 'storeTraspaso'])->name('movimientos.traspasos.store');
    Route::post('movimientos/despachos', [MovimientoController::class, 'storeDespacho'])->name('movimientos.despachos.store');
    Route::put('movimientos/{id}', [MovimientoController::class, 'update'])->whereNumber('id')->name('movimientos.update');
    Route::post('movimientos/{id}/cancelar', [MovimientoController::class, 'cancelar'])->whereNumber('id')->name('movimientos.cancelar');

    // Catálogos de las capturas (view).
    Route::get('catalogos/maquinas', [CatalogoController::class, 'maquinas'])->name('catalogos.maquinas');
    Route::get('catalogos/activos-tanque', [CatalogoController::class, 'activosTanque'])->name('catalogos.activos-tanque');
    Route::get('catalogos/lotes', [CatalogoController::class, 'lotes'])->name('catalogos.lotes');
    Route::get('catalogos/operadores', [CatalogoController::class, 'operadores'])->name('catalogos.operadores');

    // Dispensador (estado y nivel real del tanque: view; sincronización manual: sincronizar).
    Route::get('dispensador/estado', [DispensadorController::class, 'estado'])->name('dispensador.estado');
    Route::get('dispensador/nivel', [DispensadorController::class, 'nivel'])->name('dispensador.nivel');
    Route::post('dispensador/sincronizar', [DispensadorController::class, 'sincronizar'])->name('dispensador.sincronizar');

    // Vínculos del dispensador con máquinas, tanques y lotes (view; alta, edición y baja: configurar).
    Route::get('vinculos', [VinculoController::class, 'index'])->name('vinculos.index');
    Route::post('vinculos', [VinculoController::class, 'store'])->name('vinculos.store');
    Route::put('vinculos/{id}', [VinculoController::class, 'update'])->whereNumber('id')->name('vinculos.update');
    Route::delete('vinculos/{id}', [VinculoController::class, 'destroy'])->whereNumber('id')->name('vinculos.destroy');

    // Bandeja de despachos por revisar (view; resolver y reintentar: edit).
    Route::get('por-revisar', [PorRevisarController::class, 'index'])->name('por-revisar.index');
    Route::post('por-revisar/reintentar', [PorRevisarController::class, 'reintentar'])->name('por-revisar.reintentar');
    Route::post('por-revisar/{id}/resolver', [PorRevisarController::class, 'resolver'])->whereNumber('id')->name('por-revisar.resolver');

    // Reparto mensual del combustible sin lote (consulta y pendientes: view; repartir: repartir).
    Route::get('reparto', [RepartoController::class, 'index'])->name('reparto.index');
    Route::get('reparto/pendientes', [RepartoController::class, 'pendientes'])->name('reparto.pendientes');
    Route::post('reparto', [RepartoController::class, 'store'])->name('reparto.store');

    // Reporte por lote, temporada y mes (view).
    Route::get('reporte-lotes', [ReporteController::class, 'lotes'])->name('reporte-lotes');

    // Consumo por máquina y litros por día (view).
    Route::get('maquinas', [ReporteController::class, 'maquinas'])->name('maquinas.index');
    Route::get('resumen-diario', [ReporteController::class, 'diario'])->name('resumen-diario');

    // Ajuste por máquina (configurar).
    Route::put('maquinas/{fixedAssetId}', [MaquinaController::class, 'update'])->whereNumber('fixedAssetId')->name('maquinas.update');
});
