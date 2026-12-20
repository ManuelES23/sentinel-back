<?php

namespace App\Mail\Transport;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;
use Symfony\Component\Mailer\Exception\TransportException;
use Throwable;

/**
 * Token de aplicación de Microsoft Graph (client credentials), con caché.
 *
 * Seguridad: toda falla sale como TransportException SIN `previous` y con un
 * mensaje que nunca lleva el secreto, el token ni el cuerpo crudo de la
 * respuesta de Entra. El secreto se recibe con #[\SensitiveParameter] para que
 * Symfony/Laravel no lo escriban en la traza.
 */
class GraphTokenProvider
{
    /** Prefijo del motivo que se guarda en el estado de falla («token: invalid_client»). */
    public const MOTIVO_PREFIJO = 'token';

    private const SCOPE = 'https://graph.microsoft.com/.default';

    public function __construct(
        private readonly string $tenantId,
        private readonly string $clientId,
        #[SensitiveParameter] private readonly string $clientSecret,
    ) {}

    public function token(): string
    {
        $datos = Cache::remember(
            $this->claveCache(),
            fn (array $valor) => max(60, (int) $valor['expires_in'] - 300),
            fn () => $this->pedirToken(),
        );

        return $datos['token'];
    }

    public function olvidar(): void
    {
        Cache::forget($this->claveCache());
    }

    private function claveCache(): string
    {
        return 'mail_graph_token:'.sha1("{$this->tenantId}|{$this->clientId}|{$this->clientSecret}");
    }

    /**
     * @return array{token: string, expires_in: int}
     */
    private function pedirToken(): array
    {
        try {
            $respuesta = Http::asForm()
                ->connectTimeout(5)
                ->timeout(10)
                ->post('https://login.microsoftonline.com/'.rawurlencode($this->tenantId).'/oauth2/v2.0/token', [
                    'grant_type' => 'client_credentials',
                    'client_id' => $this->clientId,
                    'client_secret' => $this->clientSecret,
                    'scope' => self::SCOPE,
                ]);

            if (! $respuesta->successful()) {
                $codigo = $respuesta->json('error');
                // Solo un código corto de Entra (invalid_client...); cualquier otra cosa no se interpola.
                $codigo = is_string($codigo) && preg_match('/^[A-Za-z_]{1,64}$/', $codigo) === 1 ? $codigo : 'desconocido';

                throw new GraphTransportException(
                    "Microsoft Graph: no se pudo obtener el token ({$codigo}, HTTP {$respuesta->status()}).",
                    self::MOTIVO_PREFIJO.': '.$codigo,
                );
            }

            $token = $respuesta->json('access_token');

            if (! is_string($token) || $token === '') {
                throw new GraphTransportException(
                    "Microsoft Graph: no se pudo obtener el token (sin_token, HTTP {$respuesta->status()}).",
                    self::MOTIVO_PREFIJO.': sin_token',
                );
            }

            return [
                'token' => $token,
                'expires_in' => (int) ($respuesta->json('expires_in') ?? 3600),
            ];
        } catch (TransportException $e) {
            throw $e;
        } catch (Throwable) {
            // Sin `previous`: la excepción original puede traer el secreto en su traza.
            throw new GraphTransportException(
                'Microsoft Graph: no se pudo conectar para obtener el token.',
                self::MOTIVO_PREFIJO.': conexión',
            );
        }
    }
}
