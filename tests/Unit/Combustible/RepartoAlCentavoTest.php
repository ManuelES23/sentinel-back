<?php

namespace Tests\Unit\Combustible;

use App\Support\Combustible\RepartoAlCentavo;
use PHPUnit\Framework\TestCase;

class RepartoAlCentavoTest extends TestCase
{
    public function test_tres_pesos_iguales_dan_el_sobrante_al_primero(): void
    {
        $this->assertSame(
            ['a' => 3334, 'b' => 3333, 'c' => 3333],
            RepartoAlCentavo::repartir(10000, ['a' => 10, 'b' => 10, 'c' => 10])
        );
    }

    public function test_reparto_exacto(): void
    {
        $this->assertSame(
            ['a' => 7500, 'b' => 2500],
            RepartoAlCentavo::repartir(10000, ['a' => 30, 'b' => 10])
        );
    }

    public function test_total_cero_da_ceros(): void
    {
        $this->assertSame(
            ['a' => 0, 'b' => 0],
            RepartoAlCentavo::repartir(0, ['a' => 1, 'b' => 2])
        );
    }

    public function test_siete_pesos_dispares_suman_el_total(): void
    {
        $r = RepartoAlCentavo::repartir(123457, [
            'a' => 3.1416, 'b' => 2.5, 'c' => 0.75, 'd' => 12.0, 'e' => 7.3333, 'f' => 1.0001, 'g' => 5.5,
        ]);

        $this->assertSame(['a', 'b', 'c', 'd', 'e', 'f', 'g'], array_keys($r));
        $this->assertSame(123457, array_sum($r));
    }
}
