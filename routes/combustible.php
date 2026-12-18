<?php

use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\CatalogoController;
use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\MaquinaController;
use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\MovimientoController;
use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\PermisosController;
use App\Http\Controllers\Api\SplendidFarms\OperacionAgricola\Combustible\TanqueController;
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

    // Ajuste por máquina (configurar).
    Route::put('maquinas/{fixedAssetId}', [MaquinaController::class, 'update'])->whereNumber('fixedAssetId')->name('maquinas.update');
});
