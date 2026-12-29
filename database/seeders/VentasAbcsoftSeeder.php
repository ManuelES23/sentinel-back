<?php

namespace Database\Seeders;

use App\Models\Application;
use App\Models\Enterprise;
use App\Models\Module;
use App\Models\Submodule;
use App\Models\SubmodulePermissionType;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Aplicación «Ventas» con Cartera, Facturación, Comisiones e Inventario en las empresas que facturan en ABCSoft (config/abcsoft.php).
 * Repetible: al correrlo otra vez solo agrega lo que falte. No da acceso ni permisos a nadie: se conceden en el panel. Los tres primeros
 * son solo de dirección; Inventario no lleva dinero.
 *
 * Ejecutar: php artisan db:seed --class=VentasAbcsoftSeeder
 */
class VentasAbcsoftSeeder extends Seeder
{
    private const DESCRIPCION = 'Cartera, facturación, comisiones e inventario leídos de ABCSoft';

    /** Las de cuando había menos pantallas. */
    private const ANTERIORES = ['Cartera leída de ABCSoft', 'Cartera y facturación leídas de ABCSoft', 'Cartera, facturación y comisiones leídas de ABCSoft'];

    /** Módulo (y su único submódulo) => nombre, ícono y qué permite su permiso `ver`. */
    private const PANTALLAS = [
        'cartera' => ['Cartera', 'Wallet', 'Ver la cartera completa de la empresa'],
        'facturacion' => ['Facturación', 'ReceiptText', 'Ver la venta, los costos y la utilidad de la empresa'],
        'comisiones' => ['Comisiones', 'Percent', 'Ver las comisiones de todos los vendedores y la utilidad de cada factura'],
        'inventario' => ['Inventario', 'Boxes', 'Ver las existencias por almacén y los movimientos de cada producto, sin costos'],
    ];

    public function run(): void
    {
        $empresas = Enterprise::where('is_active', true)->whereIn('slug', array_keys(config('abcsoft.empresas')))->get();
        if ($empresas->isEmpty()) {
            $this->command?->warn('Ninguna empresa activa factura en ABCSoft (config/abcsoft.php): no se creó nada.');
        }

        foreach ($empresas as $empresa) {
            DB::transaction(function () use ($empresa) {
                $app = Application::firstOrCreate(
                    ['enterprise_id' => $empresa->id, 'slug' => 'ventas'],
                    ['name' => 'Ventas', 'description' => self::DESCRIPCION, 'icon' => 'TrendingUp', 'path' => "/{$empresa->slug}/ventas", 'is_active' => true],
                );
                // Si la cambiaron en el panel, se respeta.
                if (in_array($app->description, self::ANTERIORES, true)) {
                    $app->update(['description' => self::DESCRIPCION]);
                }
                $orden = 0;
                foreach (self::PANTALLAS as $slug => [$nombre, $icono, $permite]) {
                    $modulo = Module::firstOrCreate(
                        ['application_id' => $app->id, 'slug' => $slug],
                        ['name' => $nombre, 'icon' => $icono, 'order' => ++$orden, 'is_active' => true],
                    );
                    $submodulo = Submodule::firstOrCreate(
                        ['module_id' => $modulo->id, 'slug' => $slug],
                        ['name' => $nombre, 'icon' => $icono, 'order' => 1, 'is_active' => true],
                    );
                    SubmodulePermissionType::firstOrCreate(
                        ['submodule_id' => $submodulo->id, 'slug' => 'ver'],
                        ['name' => 'Ver', 'description' => $permite, 'order' => 1],
                    );
                }
            });
            $this->command?->info("Ventas › Cartera, Facturación, Comisiones e Inventario listas en {$empresa->name}. Falta dar los permisos en el panel.");
        }
    }
}
