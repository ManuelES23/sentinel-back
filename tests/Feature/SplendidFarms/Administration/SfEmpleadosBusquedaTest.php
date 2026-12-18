<?php

namespace Tests\Feature\SplendidFarms\Administration;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesSfPersonalFixtures;
use Tests\TestCase;

/**
 * Búsqueda de Personal SF por nombre: el texto se divide en palabras y cada
 * una debe aparecer en algún campo (nombre, apellidos, código, CURP, RFC o
 * clave de checador), igual que en RH de Grupo Espléndido.
 */
class SfEmpleadosBusquedaTest extends TestCase
{
    use RefreshDatabase, CreatesSfPersonalFixtures;

    private function buscar(int $empresaId, $termino): array
    {
        $query = http_build_query([
            'enterprise_id' => $empresaId,
            'search' => $termino,
            'per_page' => 500,
        ]);

        return $this->getJson("/api/splendidfarms/administration/personal/empleados?{$query}")
            ->assertOk()
            ->json('data.data.*.id');
    }

    public function test_encuentra_por_nombre_y_apellidos_juntos(): void
    {
        [, $empresa] = $this->createAuthenticatedUserWithEnterprise();
        $rosa = $this->createSfEmployee($empresa->id, [
            'first_name' => 'ROSA GABRIELA',
            'last_name' => 'VALDEZ',
            'second_last_name' => 'FLORES',
        ]);
        $this->createSfEmployee($empresa->id, [
            'first_name' => 'ROSA',
            'last_name' => 'MEZA',
        ]);

        $this->assertSame([$rosa->id], $this->buscar($empresa->id, 'Rosa Valdez'));
        $this->assertSame([$rosa->id], $this->buscar($empresa->id, 'ROSA GABRIELA VALDEZ FLORES'));
        $this->assertSame([$rosa->id], $this->buscar($empresa->id, '  valdez   rosa '));
        $this->assertCount(2, $this->buscar($empresa->id, 'rosa'));
    }

    public function test_combina_nombre_con_codigo(): void
    {
        [, $empresa] = $this->createAuthenticatedUserWithEnterprise();
        $empleado = $this->createSfEmployee($empresa->id, [
            'code' => 'SF-1234',
            'first_name' => 'NELISSA',
            'last_name' => 'CASTRO',
        ]);

        $this->assertSame([$empleado->id], $this->buscar($empresa->id, 'NELISSA SF-1234'));
        $this->assertSame([], $this->buscar($empresa->id, 'NELISSA SF-9999'));
    }

    public function test_porcentaje_y_guion_bajo_son_literales(): void
    {
        [, $empresa] = $this->createAuthenticatedUserWithEnterprise();
        $this->createSfEmployee($empresa->id, ['first_name' => 'JUAN', 'last_name' => 'PEREZ']);

        $this->assertSame([], $this->buscar($empresa->id, '%'));
        $this->assertSame([], $this->buscar($empresa->id, '_'));
    }

    public function test_search_que_no_es_texto_se_ignora(): void
    {
        [, $empresa] = $this->createAuthenticatedUserWithEnterprise();
        $this->createSfEmployee($empresa->id);

        $this->assertCount(1, $this->buscar($empresa->id, ['x']));
    }
}
