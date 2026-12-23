<?php

namespace App\Services\Combustible;

use App\Exceptions\Combustible\DispensadorNoDisponible;
use App\Models\Combustible\CombustibleMovimiento;
use App\Models\Combustible\CombustibleTanque;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Nivel real del tanque del dispensador (sensor de Triton) y su diferencia contra el libro. Solo informa: no
 * escribe existencias, costos ni movimientos. No depende del interruptor de la sincronización, así que se puede
 * ver antes del día de corte.
 *
 * La API puede devolver una lectura de días atrás aunque las cargas estén al día: por eso la comparación es
 * contra la existencia del libro A LA HORA DE LA LECTURA, y una lectura de más de 24 horas sale `atrasada`.
 */
class NivelTanque
{
    /** Minutos que se reutiliza una respuesta buena antes de volver a preguntar. */
    private const FRESCA_MINUTOS = 5;

    /** Segundos sin volver a llamar después de un fallo (la pantalla no debe esperar cada vez). */
    private const PAUSA_FALLO_SEGUNDOS = 60;

    /** Días que se conserva la última lectura buena para mostrarla si la API falla. */
    private const RESPALDO_DIAS = 30;

    /** Días hacia atrás que se piden; la API devuelve la última lectura que tenga. */
    private const DIAS = 2;

    private const HORAS_ATRASADA = 24;

    public function __construct(private readonly DispensadorTriton $triton)
    {
    }

    /**
     * Nunca lanza por culpa del dispensador: el fallo va en `aviso` (ya sin token).
     *
     * @return array{configurado: bool, tanque_id: ?int, lectura: ?array<string, mixed>, comparacion: ?array<string, float>, aviso: ?string}
     */
    public function consultar(): array
    {
        $nada = ['configurado' => $this->triton->configurado(), 'tanque_id' => null, 'lectura' => null, 'comparacion' => null, 'aviso' => null];

        if (! $nada['configurado']) {
            return $nada;
        }

        try {
            $tanque = $this->triton->tanque();
        } catch (DispensadorNoDisponible $e) {
            return ['aviso' => $e->getMessage()] + $nada;
        }

        [$lectura, $aviso] = $this->lectura($tanque);

        return [
            'configurado' => true,
            'tanque_id' => $tanque->id,
            'lectura' => $lectura ? $this->presentar($lectura, $tanque) : null,
            'comparacion' => $lectura ? $this->comparar($lectura, $tanque) : null,
            'aviso' => $aviso,
        ];
    }

    /** @return array{0: ?array<string, mixed>, 1: ?string} la lectura (de la API o la última guardada) y el aviso */
    private function lectura(CombustibleTanque $tanque): array
    {
        // Con la dirección en la llave, apuntar a otro dispensador no muestra la lectura del anterior.
        $llave = "combustible:nivel:{$tanque->id}:" . substr(sha1((string) config('combustible.dispensador.url')), 0, 8);
        $guardada = Cache::get("{$llave}:lectura");

        if ($estado = Cache::get("{$llave}:estado")) {
            return [$guardada, $estado['aviso']];
        }

        try {
            $reciente = $this->masReciente($this->triton->inventario(now()->subDays(self::DIAS), now()->endOfDay()));
            $aviso = $reciente ? null : 'El dispensador no tiene lecturas del nivel del tanque.';
            $vigencia = now()->addMinutes(self::FRESCA_MINUTOS);
        } catch (DispensadorNoDisponible $e) {
            $reciente = null;
            $aviso = $e->getMessage();
            $vigencia = now()->addSeconds(self::PAUSA_FALLO_SEGUNDOS);
        }

        if ($reciente) {
            Cache::put("{$llave}:lectura", $reciente, now()->addDays(self::RESPALDO_DIAS));
        }
        Cache::put("{$llave}:estado", ['aviso' => $aviso], $vigencia);

        return [$reciente ?? $guardada, $aviso];
    }

    /**
     * La lectura válida más nueva. La API manda `fecha_sincronizacion`; `fecha_hora` se prefiere si algún día llega.
     *
     * @param  array<int, mixed>  $filas
     * @return array<string, mixed>|null
     */
    private function masReciente(array $filas): ?array
    {
        $mejor = null;

        foreach ($filas as $fila) {
            if (! is_array($fila) || ! is_numeric($fila['volumen'] ?? null) || (float) $fila['volumen'] < 0) {
                continue;
            }
            $fecha = $this->fecha($fila['fecha_hora'] ?? null) ?? $this->fecha($fila['fecha_sincronizacion'] ?? null);
            if ($fecha === null || ($mejor !== null && $fecha <= $mejor['fecha'])) {
                continue;
            }

            $numero = fn (string $campo) => is_numeric($fila[$campo] ?? null) ? (float) $fila[$campo] : null;
            $mejor = [
                'fecha' => $fecha,
                'volumen' => (float) $fila['volumen'],
                'capacidad' => $numero('capacidad'),
                'temperatura' => $numero('temperatura'),
                'nivel_agua' => $numero('nivel_agua'),
            ];
        }

        return $mejor;
    }

    /**
     * `Y-m-d H:i:s` en la zona de la aplicación (la misma con la que se leen las cargas), o null si no es
     * una fecha creíble: «0000-00-00» sí se interpreta, y una futura nunca saldría atrasada.
     */
    private function fecha(mixed $valor): ?string
    {
        if (! is_string($valor) || trim($valor) === '') {
            return null;
        }

        try {
            $zona = (string) config('app.timezone');

            $fecha = Carbon::parse($valor, $zona)->timezone($zona);

            return $fecha->year >= 2000 && $fecha->lte(now()->addDay()) ? $fecha->format('Y-m-d H:i:s') : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed> */
    private function presentar(array $lectura, CombustibleTanque $tanque): array
    {
        $capacidad = ($lectura['capacidad'] ?? 0) > 0 ? $lectura['capacidad'] : (float) $tanque->capacidad_litros;
        $fecha = Carbon::parse($lectura['fecha']);

        return [
            'volumen_litros' => $lectura['volumen'],
            'capacidad_litros' => $capacidad > 0 ? $capacidad : null,
            'porcentaje' => $capacidad > 0 ? round($lectura['volumen'] / $capacidad * 100, 1) : null,
            'temperatura' => $lectura['temperatura'],
            'nivel_agua' => $lectura['nivel_agua'],
            'leido_at' => $fecha->toIso8601String(),
            'atrasada' => $fecha->lt(now()->subHours(self::HORAS_ATRASADA)),
        ];
    }

    /** @return array<string, float>|null null si el libro no tiene movimientos hasta la hora de la lectura */
    private function comparar(array $lectura, CombustibleTanque $tanque): ?array
    {
        $existencia = CombustibleMovimiento::vigentes()
            ->where('tanque_id', $tanque->id)
            ->where('fecha_hora', '<=', $lectura['fecha'])
            ->orderByDesc('fecha_hora')
            ->orderByDesc('id')
            ->value('existencia_despues');

        return $existencia === null ? null : [
            'existencia_litros' => (float) $existencia,
            'diferencia_litros' => round($lectura['volumen'] - (float) $existencia, 3),
        ];
    }
}
