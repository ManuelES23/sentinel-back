<?php

namespace App\Services\Abastecimiento;

use App\Models\Abastecimiento\EquivalenciaImportacion;
use Illuminate\Support\Str;

/**
 * Emparejamientos recordados entre los nombres del Excel de recepción y el catálogo
 * de la empresa, para que la siguiente carga los resuelva sola.
 */
class EquivalenciasImportacion
{
    public const TIPOS = ['productor', 'variedad', 'calibre'];

    private const LARGO = 150;

    /**
     * Forma comparable de un nombre: sin mayúsculas, acentos, puntos, comas ni espacios
     * de más y con un solo apóstrofo. Los segmentos separados por «|» (producto|variedad)
     * se normalizan cada uno por su lado.
     */
    public static function clave(string $texto): string
    {
        $segmentos = array_map(function (string $segmento): string {
            $segmento = str_replace(['´', '`', '’', '‘'], "'", $segmento);
            $segmento = Str::ascii(mb_strtolower($segmento));
            $segmento = str_replace(['.', ','], '', $segmento);

            return trim(preg_replace('/\s+/', ' ', $segmento));
        }, explode('|', $texto));

        return rtrim(mb_substr(implode('|', $segmentos), 0, self::LARGO));
    }

    /**
     * Todas las equivalencias de la empresa, en una consulta.
     *
     * @return array{productor: array<string,int>, variedad: array<string,int>, calibre: array<int, array<string,int>>}
     *         `calibre` va indexado por ámbito (la variedad) y luego por clave.
     */
    public function cargar(int $empresaId): array
    {
        $mapas = array_fill_keys(self::TIPOS, []);

        $filas = EquivalenciaImportacion::query()
            ->where('enterprise_id', $empresaId)
            ->get(['tipo', 'ambito_id', 'clave', 'destino_id']);

        foreach ($filas as $fila) {
            if ($fila->tipo === 'calibre') {
                $mapas['calibre'][(int) $fila->ambito_id][$fila->clave] = $fila->destino_id;
            } else {
                $mapas[$fila->tipo][$fila->clave] = $fila->destino_id;
            }
        }

        return $mapas;
    }

    /**
     * Recuerda (o cambia) a qué registro corresponde un nombre. Debe llamarse dentro
     * de una transacción.
     *
     * Busca CON bloqueo: en MySQL (REPEATABLE READ) una lectura normal no vería la fila que otra
     * importación confirmó mientras esta esperaba el contador de folios, intentaría insertarla y
     * chocaría con el índice único.
     */
    public function guardar(int $empresaId, string $tipo, ?int $ambitoId, string $texto, int $destinoId, ?int $usuarioId): void
    {
        EquivalenciaImportacion::query()->lockForUpdate()->updateOrCreate(
            [
                'enterprise_id' => $empresaId,
                'tipo' => $tipo,
                'ambito_id' => $ambitoId,
                'clave' => self::clave($texto),
            ],
            [
                'texto' => mb_substr($texto, 0, self::LARGO),
                'destino_id' => $destinoId,
                'updated_by' => $usuarioId,
            ],
        );
    }
}
