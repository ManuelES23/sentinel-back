<?php

namespace App\Services\Combustible;

use App\Exceptions\Combustible\DispensadorNoDisponible;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Cliente HTTP del dispensador Triton (solo lectura de cargas).
 *
 * Seguridad: la verificación SSL queda activa, el token viaja como parámetro de
 * consulta (así lo exige la API) y por eso NUNCA se deja salir texto que no haya
 * pasado por limpiar(): los mensajes de las excepciones propias no arrastran la
 * excepción original (su mensaje trae la URL con el token) y esta clase no
 * escribe en el log.
 */
class DispensadorTriton
{
    public function configurado(): bool
    {
        return $this->url() !== '' && $this->token() !== '' && $this->tanqueId() > 0;
    }

    public function habilitado(): bool
    {
        return $this->configurado() && (bool) config('combustible.dispensador.habilitado');
    }

    /**
     * Cargas del rango tal como las entrega la API (`data`).
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws DispensadorNoDisponible
     */
    public function cargas(Carbon $desde, Carbon $hasta): array
    {
        if (! $this->configurado()) {
            throw new DispensadorNoDisponible('Falta configurar el dispensador.');
        }

        $espera = max(0, (int) config('combustible.dispensador.reintento_ms', 2000));

        try {
            $respuesta = Http::timeout(30)
                ->connectTimeout(15)
                ->retry(3, $espera, throw: false)
                ->acceptJson()
                ->get($this->url() . '/cargas_rango_fechas.php', [
                    'token' => $this->token(),
                    'fechaHoraInicio' => $desde->format('Y-m-d H:i:s'),
                    'fechaHoraFin' => $hasta->format('Y-m-d H:i:s'),
                ]);
        } catch (ConnectionException $e) {
            // Sin `previous`: el mensaje original trae la URL completa con el token.
            throw new DispensadorNoDisponible('No se pudo conectar con el dispensador.');
        } catch (Throwable $e) {
            throw new DispensadorNoDisponible('No se pudo consultar el dispensador.');
        }

        if ($respuesta->status() !== 200) {
            throw new DispensadorNoDisponible(
                "El dispensador respondió con error HTTP {$respuesta->status()}."
            );
        }

        $cuerpo = $respuesta->json();
        if (! is_array($cuerpo)) {
            throw new DispensadorNoDisponible('El dispensador devolvió una respuesta no válida.');
        }

        if (! empty($cuerpo['error'])) {
            $mensaje = $cuerpo['message'] ?? null;
            $mensaje = is_string($mensaje) && trim($mensaje) !== ''
                ? $this->limpiar(trim($mensaje))
                : 'El dispensador devolvió un error.';

            throw new DispensadorNoDisponible($mensaje);
        }

        if (! isset($cuerpo['data']) || ! is_array($cuerpo['data']) || ! array_is_list($cuerpo['data'])) {
            throw new DispensadorNoDisponible('El dispensador devolvió una respuesta no válida.');
        }

        return $cuerpo['data'];
    }

    /**
     * Quita del texto el token configurado y cualquier `token=<valor>`.
     */
    public function limpiar(string $texto): string
    {
        $token = $this->token();
        if ($token !== '') {
            $texto = str_replace([$token, rawurlencode($token), urlencode($token)], '***', $texto);
        }

        return (string) preg_replace('/token=[^&\s"\'<>]*/i', 'token=***', $texto);
    }

    private function url(): string
    {
        return rtrim(trim((string) config('combustible.dispensador.url')), '/');
    }

    private function token(): string
    {
        return trim((string) config('combustible.dispensador.token'));
    }

    private function tanqueId(): int
    {
        return (int) config('combustible.dispensador.tanque_id');
    }
}
