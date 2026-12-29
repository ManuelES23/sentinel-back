<?php

use App\Http\Controllers\Api\Ventas\CarteraController;
use App\Http\Controllers\Api\Ventas\ComisionesController;
use App\Http\Controllers\Api\Ventas\FacturacionController;
use App\Http\Controllers\Api\Ventas\InventarioController;
use Illuminate\Support\Facades\Route;

/*
 * Ventas (empresas que facturan en ABCSoft; hoy CanAgro). Se incluye UNA vez en el grupo genérico
 * {empresa}/ventas de routes/api.php (middleware EmpresaDeLaRuta). Solo lectura.
 */
Route::get('cartera', [CarteraController::class, 'index'])->name('ventas.cartera');
Route::get('cartera/facturas/{tipo}/{folio}', [CarteraController::class, 'factura'])
    ->where(['tipo' => '[A-Z]{2}', 'folio' => '[0-9]{1,9}'])->name('ventas.cartera.factura');
Route::get('facturacion', [FacturacionController::class, 'index'])->name('ventas.facturacion');
Route::get('comisiones', [ComisionesController::class, 'index'])->name('ventas.comisiones');
Route::get('inventario', [InventarioController::class, 'index'])->name('ventas.inventario');
Route::get('inventario/movimientos', [InventarioController::class, 'movimientos'])->name('ventas.inventario.movimientos');
