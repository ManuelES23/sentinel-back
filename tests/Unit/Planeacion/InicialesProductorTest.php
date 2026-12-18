<?php

namespace Tests\Unit\Planeacion;

use App\Services\Planeacion\InicialesProductor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class InicialesProductorTest extends TestCase
{
    public static function nombres(): array
    {
        return [
            'nombre y apellido' => ['Juan Pérez', 'JP'],
            'tres palabras' => ['Juan Pablo Niño', 'JPN'],
            'empresa de dos palabras' => ['Splendid Granjas', 'SG'],
            'Splendid Farms es SFA' => ['Splendid Farms', 'SFA'],
            'Splendid Farms en mayúsculas y con razón social' => ['SPLENDID FARMS S.P.R. de R.L.', 'SFA'],
            'Splendid Farms junto' => ['SplendidFarms', 'SFA'],
            'otro nombre con Splendid Farms no' => ['Splendid Farms Mochis', 'SFM'],
            'acentos en mayúscula' => ['Ángel Ávila', 'ÁÁ'],
            'una sola palabra: tres letras' => ['Jualve', 'JUA'],
            'una palabra corta' => ['GM', 'GM'],
            'sin conectores ni razón social' => ['Agricola 4 hermanos spr de rl', 'A4H'],
            'razón social con puntos' => ['Candelaria Agricola S.P.R. de R.L.', 'CA'],
            'apóstrofo' => ["Roberto's Mangos", 'RM'],
            'espacios de más' => ['  Carlos   Enrique  Cota ', 'CEC'],
            'máximo cuatro letras' => ['Uno Dos Tres Cuatro Cinco', 'UDTC'],
            'solo conectores: se usan' => ['De La', 'DL'],
        ];
    }

    #[DataProvider('nombres')]
    public function test_iniciales(string $nombre, string $esperadas): void
    {
        $this->assertSame($esperadas, InicialesProductor::de($nombre));
    }

    public function test_sin_nombre_no_hay_iniciales(): void
    {
        $this->assertNull(InicialesProductor::de(null));
        $this->assertNull(InicialesProductor::de('   '));
        $this->assertNull(InicialesProductor::de('...'));
    }
}
