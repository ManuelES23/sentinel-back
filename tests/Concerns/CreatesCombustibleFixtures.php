<?php

namespace Tests\Concerns;

use App\Models\AssetCategory;
use App\Models\Branch;
use App\Models\Combustible\CombustibleMovimiento;
use App\Models\Combustible\CombustibleTanque;
use App\Models\Cultivo;
use App\Models\Entity;
use App\Models\EntityType;
use App\Models\Enterprise;
use App\Models\FixedAsset;
use App\Models\Lote;
use App\Models\Productor;
use App\Models\Temporada;
use App\Models\User;
use App\Models\ZonaCultivo;
use App\Services\Combustible\LibroTanque;
use Illuminate\Support\Facades\DB;

/**
 * Fixtures del módulo de combustible de Splendid Farms: empresa, usuario,
 * activos (dos tanques y un tractor) con sus tanques de combustible, una
 * temporada «Elote Mochis» de todo 2026 y un lote sembrado en ella.
 * El test llama a setUpCombustibleFixtures() y usa rellenar() / despachar().
 */
trait CreatesCombustibleFixtures
{
    protected Enterprise $empresa;
    protected User $usuario;
    protected Branch $sucursalCombustible;
    protected Entity $entidadCombustible;
    protected AssetCategory $categoriaMaquinaria;
    protected AssetCategory $subcategoriaTanque;
    protected AssetCategory $subcategoriaTractor;
    protected FixedAsset $tanqueTaller;
    protected FixedAsset $tanqueMovil;
    protected FixedAsset $tractor;
    protected CombustibleTanque $taller;
    protected CombustibleTanque $movil;
    protected Cultivo $cultivoCombustible;
    protected Temporada $temporada;
    protected Lote $lote;

    protected function setUpCombustibleFixtures(): void
    {
        $this->empresa = Enterprise::create([
            'name' => 'Splendid Farms', 'slug' => 'splendidfarms', 'description' => 'Splendid Farms',
            'is_active' => true, 'asset_code_prefix' => 'SF',
        ]);
        $this->usuario = User::factory()->create(['role' => 'user']);

        $this->sucursalCombustible = Branch::create([
            'enterprise_id' => $this->empresa->id, 'code' => 'SUC-SF', 'name' => 'Matriz SF',
            'slug' => 'matriz-sf', 'is_active' => true, 'is_main' => true,
        ]);
        $tipoEntidad = EntityType::firstOrCreate(['code' => 'OFICINA'], ['name' => 'Oficina', 'slug' => 'oficina', 'is_active' => true]);
        $this->entidadCombustible = Entity::create([
            'branch_id' => $this->sucursalCombustible->id, 'entity_type_id' => $tipoEntidad->id,
            'code' => 'OFC-SF', 'name' => 'Oficinas SF', 'slug' => 'oficinas-sf', 'is_active' => true,
        ]);

        $this->categoriaMaquinaria = AssetCategory::create([
            'code' => 'TAC-901', 'name' => config('combustible.categoria_maquinaria'), 'is_active' => true,
        ]);
        $this->subcategoriaTanque = AssetCategory::create([
            'code' => 'TAC-902', 'name' => config('combustible.subcategoria_tanque'),
            'parent_id' => $this->categoriaMaquinaria->id, 'is_active' => true,
        ]);
        $this->subcategoriaTractor = AssetCategory::create([
            'code' => 'TAC-903', 'name' => 'Tractores',
            'parent_id' => $this->categoriaMaquinaria->id, 'is_active' => true,
        ]);

        $this->tanqueTaller = $this->crearActivoCombustible('SF-AF-900001', 'Tanque del taller', $this->subcategoriaTanque);
        $this->tanqueMovil = $this->crearActivoCombustible('SF-AF-900002', 'Tanque móvil', $this->subcategoriaTanque);
        $this->tractor = $this->crearActivoCombustible('SF-AF-900003', 'Tractor John Deere', $this->subcategoriaTractor);

        $this->taller = CombustibleTanque::create([
            'enterprise_id' => $this->empresa->id, 'fixed_asset_id' => $this->tanqueTaller->id,
            'nombre' => 'Tanque del taller', 'tipo_combustible' => CombustibleTanque::TIPO_DIESEL,
            'capacidad_litros' => 20000, 'locacion' => 'Los Mochis', 'tiene_dispensador' => true,
        ]);
        $this->movil = CombustibleTanque::create([
            'enterprise_id' => $this->empresa->id, 'fixed_asset_id' => $this->tanqueMovil->id,
            'nombre' => 'Tanque móvil', 'tipo_combustible' => CombustibleTanque::TIPO_DIESEL,
            'capacidad_litros' => 5000, 'locacion' => 'Los Mochis',
        ]);

        $this->cultivoCombustible = Cultivo::create(['nombre' => 'Elote']);
        $this->temporada = Temporada::create([
            'cultivo_id' => $this->cultivoCombustible->id, 'nombre' => 'Elote Mochis', 'locacion' => 'Los Mochis',
            'folio_temporada' => $this->cultivoCombustible->id . '-001', 'año_inicio' => 2026, 'año_fin' => 2026,
            'fecha_inicio' => '2026-01-01', 'fecha_fin' => '2026-12-31', 'user_id' => $this->usuario->id,
        ]);
        $productor = Productor::create(['nombre' => 'Productor Mochis', 'is_active' => true]);
        $zona = ZonaCultivo::create(['nombre' => 'Zona Mochis', 'is_active' => true]);
        $this->lote = Lote::create([
            'productor_id' => $productor->id, 'zona_cultivo_id' => $zona->id,
            'nombre' => 'Lote 1', 'is_active' => true,
        ]);
        $this->sembrarLoteEnTemporada($this->lote, $this->temporada);
    }

    protected function crearActivoCombustible(string $codigo, string $nombre, AssetCategory $subcategoria): FixedAsset
    {
        return FixedAsset::create([
            'enterprise_id' => $this->empresa->id,
            'code' => $codigo,
            'name' => $nombre,
            'category_id' => $this->categoriaMaquinaria->id,
            'subcategory_id' => $subcategoria->id,
            'branch_id' => $this->sucursalCombustible->id,
            'entity_id' => $this->entidadCombustible->id,
        ]);
    }

    /** Liga un lote a una temporada (fila activa de temporada_lote). */
    protected function sembrarLoteEnTemporada(Lote $lote, Temporada $temporada, array $extra = []): void
    {
        DB::table('temporada_lote')->insert(array_merge([
            'temporada_id' => $temporada->id,
            'lote_id' => $lote->id,
            'cultivo_id' => $temporada->cultivo_id,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ], $extra));
    }

    protected function rellenar(CombustibleTanque $tanque, string $fecha, float $litros, float $importe): CombustibleMovimiento
    {
        return app(LibroTanque::class)->registrarRelleno($tanque, [
            'fecha_hora' => $fecha, 'litros' => $litros, 'importe' => $importe,
        ], $this->usuario->id);
    }

    protected function despachar(CombustibleTanque $tanque, string $fecha, float $litros, array $extra = []): CombustibleMovimiento
    {
        return app(LibroTanque::class)->registrarDespacho($tanque, array_merge([
            'fecha_hora' => $fecha, 'litros' => $litros,
        ], $extra), $this->usuario->id);
    }
}
