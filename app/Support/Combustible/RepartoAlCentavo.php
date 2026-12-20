<?php

namespace App\Support\Combustible;

/**
 * Reparto de un total entero (centavos, milésimas de litro) entre pesos por mayor residuo:
 * cada llave recibe floor(total × peso / Σpesos) y lo que falta se da de una unidad a las
 * llaves con mayor residuo; a igual residuo gana la que llegó antes (las llaves ya vienen en
 * el orden de desempate). La suma del resultado es exactamente el total.
 *
 * Los pesos se toman con 4 decimales (la superficie se guarda con 4) y se opera en enteros,
 * para que un peso como 0.1 no deje un residuo falso por el redondeo de punto flotante.
 */
class RepartoAlCentavo
{
    private const ESCALA = 10000;

    /**
     * @param  array<string, float|int|string>  $pesos  en el orden de desempate
     * @return array<string, int> mismas llaves y orden
     */
    public static function repartir(int $totalUnidades, array $pesos): array
    {
        $enteros = [];
        foreach ($pesos as $llave => $peso) {
            $enteros[$llave] = max(0, (int) round((float) $peso * self::ESCALA));
        }

        $resultado = array_fill_keys(array_keys($pesos), 0);
        $suma = array_sum($enteros);
        if ($totalUnidades === 0 || $suma <= 0) {
            return $resultado;
        }

        // Un total negativo se reparte en valor absoluto y se le devuelve el signo.
        $signo = $totalUnidades < 0 ? -1 : 1;
        $total = abs($totalUnidades);

        $residuos = [];
        $orden = 0;
        foreach ($enteros as $llave => $peso) {
            $producto = $total * $peso;
            $resultado[$llave] = intdiv($producto, $suma);
            $residuos[] = ['llave' => $llave, 'residuo' => $producto % $suma, 'orden' => $orden++];
        }

        $faltan = $total - array_sum($resultado);
        usort($residuos, fn ($a, $b) => [$b['residuo'], $a['orden']] <=> [$a['residuo'], $b['orden']]);
        for ($i = 0; $i < $faltan; $i++) {
            $resultado[$residuos[$i]['llave']]++;
        }

        if ($signo < 0) {
            $resultado = array_map(fn (int $v) => -$v, $resultado);
        }

        return $resultado;
    }
}
