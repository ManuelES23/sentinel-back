<?php

namespace App\Services\Combustible;

use App\Exceptions\Combustible\DispensadorNoDisponible;
use App\Models\Combustible\CombustibleTanque;
use App\Models\Enterprise;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Cliente HTTP del dispensador Triton (solo lectura: cargas y nivel del tanque).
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
     * El tanque de Splendid Farms que alimenta el dispensador (`DISPENSADOR_TANQUE_ID`).
     *
     * @throws DispensadorNoDisponible
     */
    public function tanque(): CombustibleTanque
    {
        $tanque = CombustibleTanque::find($this->tanqueId());
        $empresaId = Enterprise::where('slug', 'splendidfarms')->value('id');

        if (! $tanque || $empresaId === null || (int) $tanque->enterprise_id !== (int) $empresaId) {
            throw new DispensadorNoDisponible('El tanque configurado para el dispensador no existe o no es de Splendid Farms.');
        }
        if (! $tanque->tiene_dispensador) {
            throw new DispensadorNoDisponible('El tanque configurado para el dispensador no está marcado con dispensador.');
        }

        return $tanque;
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
        return $this->pedir('cargas_rango_fechas.php', $desde, $hasta, espera: 30, conexion: 15, intentos: 3);
    }

    /**
     * Lecturas del sensor de nivel tal como las entrega la API (`data`). Las pide la pantalla, así que espera poco.
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws DispensadorNoDisponible
     */
    public function inventario(Carbon $desde, Carbon $hasta): array
    {
        return $this->pedir('inventario.php', $desde, $hasta, espera: 8, conexion: 5, intentos: 2);
    }

    /** @return array<int, array<string, mixed>> */
    private function pedir(string $archivo, Carbon $desde, Carbon $hasta, int $espera, int $conexion, int $intentos): array
    {
        if (! $this->configurado()) {
            throw new DispensadorNoDisponible('Falta configurar el dispensador.');
        }

        $pausa = max(0, (int) config('combustible.dispensador.reintento_ms', 2000));

        try {
            $respuesta = Http::timeout($espera)
                ->connectTimeout($conexion)
                ->retry($intentos, $pausa, throw: false)
                ->acceptJson()
                ->get($this->url() . '/' . $archivo, [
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
