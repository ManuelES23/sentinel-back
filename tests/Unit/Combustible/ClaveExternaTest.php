<?php

namespace Tests\Unit\Combustible;

use App\Support\Combustible\ClaveExterna;
use PHPUnit\Framework\TestCase;

class ClaveExternaTest extends TestCase
{
    public function test_lote_se_normaliza_sin_acentos_mayusculas_ni_espacios_de_mas(): void
    {
        $this->assertSame('lote nunez 3', ClaveExterna::lote('  Lote   Ñuñez 3 '));
    }

    public function test_lote_vacio_o_nulo_es_nulo(): void
    {
        $this->assertNull(ClaveExterna::lote(''));
        $this->assertNull(ClaveExterna::lote('   '));
        $this->assertNull(ClaveExterna::lote(null));
    }

    public function test_vehiculo_usa_el_vehiculo_id(): void
    {
        $this->assertSame('15', ClaveExterna::vehiculo(['vehiculo_id' => 15]));
        $this->assertSame('15', ClaveExterna::vehiculo(['vehiculo_id' => '15', 'implemento_id' => '44']));
    }

    public function test_vehiculo_sin_id_vale_nulo(): void
    {
        $this->assertNull(ClaveExterna::vehiculo(['vehiculo_id' => '', 'implemento_id' => '0']));
        $this->assertNull(ClaveExterna::vehiculo([]));
    }

    public function test_vehiculo_cae_al_implemento_cuando_no_hay_vehiculo(): void
    {
        $this->assertSame('44', ClaveExterna::vehiculo(['vehiculo_id' => null, 'implemento_id' => '44']));
        $this->assertSame('44', ClaveExterna::vehiculo(['vehiculo_id' => 0, 'implemento_id' => 44]));
    }
}
