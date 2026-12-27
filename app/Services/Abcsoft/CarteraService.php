<?php

namespace App\Services\Abcsoft;

use Carbon\CarbonImmutable;

/**
 * Cartera de una empresa que factura en ABCSoft. Entrega los cargos con saldo una sola vez; el front los filtra,
 * agrupa y suma (son unos cientos).
 */
class CarteraService
{
    /** Remisión: mercancía entregada que falta facturar. Va aparte de lo que se debe en facturas. */
    public const REMISION = 'RM';

    private const ZONA = 'America/Mazatlan';

    public function __construct(private readonly LectorCartera $lector) {}

    /** @return array{leido_en: string, hoy: string, clientes: list<array<string, mixed>>, cargos: list<array<string, mixed>>} */
    public function resumen(int $clave): array
    {
        $ahora = CarbonImmutable::now(self::ZONA);
        $hoy = CarbonImmutable::parse($ahora->toDateString(), 'UTC');

        $clientes = [];
        $cargos = [];
        foreach ($this->lector->cargos($clave) as $c) {
            $clientes[$c['cliente_id']] ??= ['id' => $c['cliente_id'], 'nombre' => $c['cliente'], 'limite_credito' => $c['limite_credito']];
            // Sin vencimiento se toma como que vence hoy: ni se esconde ni se da por atrasado.
            $vence = $c['vence'] ?? $hoy->toDateString();
            $cargos[] = [
                'tipo' => $c['tipo'],
                'folio' => $c['folio'],
                'clase' => $c['tipo'] === self::REMISION ? 'remision' : 'factura',
                'cliente_id' => $c['cliente_id'],
                'vendedor' => $c['vendedor'],
                'moneda' => $c['moneda'],
                'fecha' => $c['fecha'],
                'vence' => $vence,
                // Días de atraso; negativo cuando falta para que venza. En UTC no hay cambios de horario.
                'dias' => (int) round(($hoy->getTimestamp() - CarbonImmutable::parse($vence, 'UTC')->getTimestamp()) / 86400),
                'total_mn' => $c['total_mn'],
                'saldo' => $c['saldo'],
                'saldo_mn' => $c['saldo_mn'],
            ];
        }

        return ['leido_en' => $ahora->toIso8601String(), 'hoy' => $hoy->toDateString(), 'clientes' => array_values($clientes), 'cargos' => $cargos];
    }

    /** @return array<string, mixed>|null */
    public function detalle(int $clave, string $tipo, int $folio): ?array
    {
        return $this->lector->detalle($clave, $tipo, $folio);
    }
}
