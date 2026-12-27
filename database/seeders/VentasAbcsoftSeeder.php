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
 * Aplicación «Ventas» › Cartera en las empresas que facturan en ABCSoft (config/abcsoft.php). Repetible. No da acceso
 * ni permisos a nadie: la cartera es solo de dirección y se concede en el panel.
 *
 * Ejecutar: php artisan db:seed --class=VentasAbcsoftSeeder
 */
class VentasAbcsoftSeeder extends Seeder
{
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
                    ['name' => 'Ventas', 'description' => 'Cartera leída de ABCSoft', 'icon' => 'TrendingUp', 'path' => "/{$empresa->slug}/ventas", 'is_active' => true],
                );
                $modulo = Module::firstOrCreate(
                    ['application_id' => $app->id, 'slug' => 'cartera'],
                    ['name' => 'Cartera', 'icon' => 'Wallet', 'order' => 1, 'is_active' => true],
                );
                $submodulo = Submodule::firstOrCreate(
                    ['module_id' => $modulo->id, 'slug' => 'cartera'],
                    ['name' => 'Cartera', 'icon' => 'Wallet', 'order' => 1, 'is_active' => true],
                );
                SubmodulePermissionType::firstOrCreate(
                    ['submodule_id' => $submodulo->id, 'slug' => 'ver'],
                    ['name' => 'Ver', 'description' => 'Ver la cartera completa de la empresa', 'order' => 1],
                );
            });
            $this->command?->info("Ventas › Cartera lista en {$empresa->name}. Falta dar el permiso a dirección en el panel.");
        }
    }
}
