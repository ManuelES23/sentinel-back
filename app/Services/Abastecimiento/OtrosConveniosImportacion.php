<?php

namespace App\Services\Abastecimiento;

use App\Models\Abastecimiento\Convenio;

/**
 * Filas del Excel que pertenecen a OTRO convenio de la empresa (spec §6.5): mismo productor y variedad
 * que su grupo resuelve y una vigencia que cubre la fecha. Sirve para ir a importarlas allá con el
 * mismo archivo. Las filas de grupos marcados dentro de la vigencia de este convenio son de aquí y no
 * se buscan; las de grupos marcados fuera de ella que otro convenio cubre se apartan (no entran a
 * ninguna recepción de este), salvo que su documento conserve otra fila aquí. Una sola consulta, y
 * ninguna si no hay nada que buscar.
 */
class OtrosConveniosImportacion
{
    public const MOTIVO_NO_ACTIVO = 'No está activo.';

    public const MOTIVO_KG = 'Se paga por kilo.';

    /**
     * @param  list<array<string, mixed>>  $filas  de FilasImportacion::preparar
     * @param  array<string, array{productor_id: int, variedad_id: int}>  $resueltos  de GruposImportacion::armar
     * @param  array<string, true>  $marcados
     * @return array{otros_convenios: list<array<string, mixed>>, apartadas: array<int, true>, en_otro_convenio: int}
     *         `apartadas`: número de fila del Excel => true
     */
    public function buscar(Convenio $convenio, array $filas, array $resueltos, array $marcados): array
    {
        $inicio = $convenio->fecha_inicio->format('Y-m-d');
        $fin = $convenio->fecha_fin->format('Y-m-d');

        $candidatas = array_values(array_filter($filas, function (array $f) use ($resueltos, $marcados, $inicio, $fin) {
            if ($f['fecha'] === null || ! isset($resueltos[$f['grupo']])) {
                return false;
            }

            // Una fila marcada dentro de la vigencia es de este convenio, aunque otro también la cubra.
            return ! isset($marcados[$f['grupo']]) || $f['fecha'] < $inicio || $f['fecha'] > $fin;
        }));
        if ($candidatas === []) {
            return ['otros_convenios' => [], 'apartadas' => [], 'en_otro_convenio' => 0];
        }

        $fechas = array_column($candidatas, 'fecha');
        $pares = array_map(fn (array $f) => $resueltos[$f['grupo']], $candidatas);
        $convenios = $this->convenios(
            $convenio,
            array_values(array_unique(array_column($pares, 'productor_id'))),
            array_values(array_unique(array_column($pares, 'variedad_id'))),
            min($fechas),
            max($fechas),
        );

        // productor|variedad => convenios que los pactan.
        $porPar = [];
        foreach ($convenios as $c) {
            $porPar["{$c->productor_id}|{$c->variedad_id}"][] = $c;
        }

        // Índice de la candidata => convenios que cubren su fecha.
        $cubren = [];
        foreach ($candidatas as $i => $f) {
            $par = $resueltos[$f['grupo']];
            foreach ($porPar["{$par['productor_id']}|{$par['variedad_id']}"] ?? [] as $c) {
                if ($f['fecha'] >= $c->fecha_inicio && $f['fecha'] <= $c->fecha_fin) {
                    $cubren[$i][] = $c;
                }
            }
        }

        $apartadas = [];
        foreach ($cubren as $i => $deEsa) {
            if (isset($marcados[$candidatas[$i]['grupo']])) {
                $apartadas[$candidatas[$i]['fila']] = true;
            }
        }
        $apartadas = $this->sinDocumentosQueSeQuedan($filas, $marcados, $apartadas);

        $listadas = [];
        $porConvenio = [];
        foreach ($cubren as $i => $deEsa) {
            $f = $candidatas[$i];
            // Una fila marcada que no se aparta se queda aquí (con su error): no se lista allá.
            if (isset($marcados[$f['grupo']]) && ! isset($apartadas[$f['fila']])) {
                continue;
            }
            $listadas[$f['fila']] = true;
            foreach ($deEsa as $c) {
                $porConvenio[$c->id][] = $f;
            }
        }

        $otros = [];
        foreach ($convenios as $c) {
            if (isset($porConvenio[$c->id])) {
                $otros[] = $this->presentar($c, $porConvenio[$c->id]);
            }
        }

        return ['otros_convenios' => $otros, 'apartadas' => $apartadas, 'en_otro_convenio' => count($listadas)];
    }

    /**
     * Un documento que conserva alguna fila en este convenio no aparta ninguna: todas se quedan, para que
     * salga el error de siempre («trae varias fechas» o fecha fuera) y no se parta en dos convenios. Las
     * filas sin documento se deciden una por una.
     *
     * @param  array<int, true>  $apartadas
     * @return array<int, true>
     */
    private function sinDocumentosQueSeQuedan(array $filas, array $marcados, array $apartadas): array
    {
        if ($apartadas === []) {
            return [];
        }
        $seQuedan = [];
        foreach ($filas as $f) {
            if (isset($marcados[$f['grupo']]) && ! isset($apartadas[$f['fila']]) && $f['ticket_clave'] !== null) {
                $seQuedan[$f['ticket_clave']] = true;
            }
        }
        foreach ($filas as $f) {
            if (isset($apartadas[$f['fila']]) && $f['ticket_clave'] !== null && isset($seQuedan[$f['ticket_clave']])) {
                unset($apartadas[$f['fila']]);
            }
        }

        return $apartadas;
    }

    /**
     * Convenios vivos y no cancelados de la empresa, distintos de este, de esos productores y variedades y
     * que tocan el rango de fechas, con los nombres ya unidos. Ordenados por folio.
     *
     * @param  list<int>  $productores
     * @param  list<int>  $variedades
     * @return list<object>
     */
    private function convenios(Convenio $convenio, array $productores, array $variedades, string $desde, string $hasta): array
    {
        return Convenio::deEmpresa($convenio->enterprise_id)
            ->leftJoin('abs_productores', 'abs_productores.id', '=', 'abs_convenios.productor_id')
            ->leftJoin('abs_variedades', 'abs_variedades.id', '=', 'abs_convenios.variedad_id')
            ->where('abs_convenios.id', '!=', $convenio->id)
            ->where('abs_convenios.status', '!=', 'cancelado')
            ->whereIn('abs_convenios.productor_id', $productores)
            ->whereIn('abs_convenios.variedad_id', $variedades)
            ->whereDate('abs_convenios.fecha_inicio', '<=', $hasta)
            ->whereDate('abs_convenios.fecha_fin', '>=', $desde)
            ->orderBy('abs_convenios.folio')
            ->orderBy('abs_convenios.id')
            ->toBase()
            ->get([
                'abs_convenios.id', 'abs_convenios.folio', 'abs_convenios.productor_id', 'abs_convenios.variedad_id',
                'abs_convenios.status', 'abs_convenios.unidad', 'abs_convenios.fecha_inicio', 'abs_convenios.fecha_fin',
                'abs_productores.nombre as productor', 'abs_productores.tipo as productor_tipo',
                'abs_variedades.nombre as variedad',
            ])
            ->map(function (object $c) {
                // Las fechas se comparan como texto Y-m-d (SQLite y MySQL pueden traer la hora).
                $c->fecha_inicio = substr((string) $c->fecha_inicio, 0, 10);
                $c->fecha_fin = substr((string) $c->fecha_fin, 0, 10);

                return $c;
            })
            ->all();
    }

    /** @param  list<array<string, mixed>>  $filas  las de ese convenio */
    private function presentar(object $c, array $filas): array
    {
        $fechas = array_column($filas, 'fecha');
        $motivo = match (true) {
            $c->status !== 'activo' => self::MOTIVO_NO_ACTIVO,
            $c->unidad !== 'caja' => self::MOTIVO_KG,
            default => null,
        };

        return [
            'convenio_id' => (int) $c->id,
            'folio' => $c->folio,
            'productor' => $c->productor ?? "Productor #{$c->productor_id}",
            'productor_tipo' => $c->productor_tipo ?? 'productor',
            'variedad' => $c->variedad ?? "Variedad #{$c->variedad_id}",
            'status' => $c->status,
            'unidad' => $c->unidad,
            'filas' => count($filas),
            'cajas' => (int) array_sum(array_map(fn (array $f) => (int) ($f['piezas'] ?? 0), $filas)),
            'desde' => min($fechas),
            'hasta' => max($fechas),
            'importable' => $motivo === null,
            'motivo' => $motivo,
        ];
    }
}
