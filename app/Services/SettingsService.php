<?php

namespace App\Services;

use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Ajustes del sistema editables desde /admin/settings.
 *
 * Única fuente de claves, valores por defecto y reglas. La tabla solo guarda
 * lo que el admin cambió; todo lo demás sale de DEFINITIONS.
 */
class SettingsService
{
    public const CACHE_KEY = 'system_settings';

    /** Estado del correo (no está en DEFINITIONS: fuera de la API por construcción). */
    private const CLAVE_GRAPH_FALLA = 'estado_correo.graph_falla';

    public const DEFINITIONS = [
        'session.idle_enabled' => ['default' => true, 'rules' => ['boolean']],
        'session.idle_minutes' => ['default' => 120, 'rules' => ['integer', 'min:5', 'max:1440']],
        'password.min_length' => ['default' => 8, 'rules' => ['integer', 'min:8', 'max:64']],
        'password.require_mixed_case' => ['default' => false, 'rules' => ['boolean']],
        'password.require_numbers' => ['default' => false, 'rules' => ['boolean']],
        'password.require_symbols' => ['default' => false, 'rules' => ['boolean']],
        'mail.enabled' => ['default' => false, 'rules' => ['boolean']],
        'mail.host' => ['default' => '', 'rules' => ['nullable', 'string', 'max:255']],
        'mail.port' => ['default' => 587, 'rules' => ['integer', 'min:1', 'max:65535']],
        'mail.encryption' => ['default' => 'tls', 'rules' => ['string', 'in:tls,ssl,none']],
        'mail.username' => ['default' => '', 'rules' => ['nullable', 'string', 'max:255']],
        'mail.password' => ['default' => '', 'rules' => ['nullable', 'string', 'max:255'], 'secret' => true],
        'mail.from_address' => ['default' => '', 'rules' => ['nullable', 'email', 'max:255']],
        'mail.from_name' => ['default' => null, 'rules' => ['nullable', 'string', 'max:255']],
        'mail.transport' => ['default' => 'smtp', 'rules' => ['string', 'in:smtp,graph']],
        'mail.smtp_fallback' => ['default' => true, 'rules' => ['boolean']],
        'backups.enabled' => ['default' => true, 'rules' => ['boolean']],
        'backups.hour' => ['default' => 2, 'rules' => ['integer', 'min:0', 'max:23']],
        'backups.keep_scheduled' => ['default' => 7, 'rules' => ['integer', 'min:1', 'max:90']],
    ];

    /** Reglas extra que solo aplican al validar la petición completa. */
    private const REQUEST_EXTRA_RULES = [
        'mail.from_address' => ['required_if_accepted:mail.enabled'],
    ];

    /**
     * Claves que el endpoint general (/admin/settings, nivel admin) no lee ni
     * escribe: tienen su propio endpoint con permisos más estrictos.
     */
    public const PREFIJOS_RESERVADOS = ['backups.'];

    private static function esReservada(string $key): bool
    {
        foreach (self::PREFIJOS_RESERVADOS as $prefijo) {
            if (str_starts_with($key, $prefijo)) {
                return true;
            }
        }

        return false;
    }

    public function get(string $key): mixed
    {
        return $this->all()[$key] ?? $this->defaultFor($key);
    }

    public function all(): array
    {
        $guardados = $this->guardados();
        if ($guardados === null) {
            // Tabla inexistente (p. ej. durante migrate): solo valores por defecto, sin cachear.
            return $this->defaults();
        }

        $valores = [];
        foreach (self::DEFINITIONS as $key => $definicion) {
            $valores[$key] = array_key_exists($key, $guardados)
                ? $this->decode($key, $guardados[$key])
                : $this->defaultFor($key);
        }

        return $valores;
    }

    /**
     * Todas las filas guardadas (clave → JSON crudo), o null si la tabla no existe.
     * Sin memoria en la instancia: un worker de cola la dejaría obsoleta.
     */
    private function guardados(): ?array
    {
        try {
            return Cache::rememberForever(self::CACHE_KEY, fn () => SystemSetting::pluck('value', 'key')->all());
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Guarda las claves conocidas. mail.password vacía o ausente conserva la guardada.
     *
     * @return array{antes: array, despues: array}
     */
    public function update(array $values, ?User $actor = null): array
    {
        $actuales = $this->all();
        $antes = [];
        $despues = [];

        DB::transaction(function () use ($values, $actor, $actuales, &$antes, &$despues) {
            foreach (self::DEFINITIONS as $key => $definicion) {
                if (! array_key_exists($key, $values)) {
                    continue;
                }

                $nuevo = $this->cast($key, $values[$key]);
                $secreto = $definicion['secret'] ?? false;

                if ($secreto && ($nuevo === '' || $nuevo === null)) {
                    continue;
                }
                if ($nuevo === $actuales[$key]) {
                    continue;
                }

                $guardar = $secreto ? Crypt::encryptString($nuevo) : $nuevo;

                SystemSetting::updateOrCreate(
                    ['key' => $key],
                    ['value' => json_encode($guardar), 'updated_by' => $actor?->id],
                );

                $antes[$key] = $secreto ? '***' : $actuales[$key];
                $despues[$key] = $secreto ? '***' : $nuevo;
            }
        });

        $this->flush();

        return ['antes' => $antes, 'despues' => $despues];
    }

    public function forClient(): array
    {
        $datos = [];
        foreach ($this->all() as $key => $valor) {
            if (self::esReservada($key)) {
                continue;
            }
            [$grupo, $campo] = explode('.', $key, 2);
            if (self::DEFINITIONS[$key]['secret'] ?? false) {
                $datos[$grupo][$campo.'_set'] = $valor !== '';

                continue;
            }
            $datos[$grupo][$campo] = $valor;
        }

        // Derivados de solo lectura: no están en DEFINITIONS, así que update() nunca los acepta.
        $datos['mail']['graph_ready'] = $this->graphListo();
        $datos['mail']['graph_falla'] = $this->graphFalla();

        return $datos;
    }

    /** Credenciales de Microsoft Graph del servidor (.env): los tres valores no vacíos. */
    public function graphListo(): bool
    {
        foreach (['tenant_id', 'client_id', 'client_secret'] as $campo) {
            if (blank(config('services.microsoft_mail.'.$campo))) {
                return false;
            }
        }

        return true;
    }

    /** Fallo de Graph pendiente ({at, motivo}) o null. Sale de la misma caché que all(). */
    public function graphFalla(): ?array
    {
        $crudo = ($this->guardados() ?? [])[self::CLAVE_GRAPH_FALLA] ?? null;
        if ($crudo === null) {
            return null;
        }

        $valor = json_decode((string) $crudo, true);

        return is_array($valor) ? $valor : null;
    }

    /** Escribe o borra el estado del fallo de Graph. Sin validación ni ActivityLog. */
    public function guardarGraphFalla(?array $valor): void
    {
        if ($valor === null) {
            SystemSetting::where('key', self::CLAVE_GRAPH_FALLA)->delete();
        } else {
            SystemSetting::updateOrCreate(
                ['key' => self::CLAVE_GRAPH_FALLA],
                ['value' => json_encode($valor)],
            );
        }

        $this->flush();
    }

    /**
     * Errores condicionales de correo que dependen de varios campos a la vez.
     *
     * @param  array  $entrada  petición con claves con puntos
     * @param  array  $actuales  all()
     * @return array<string, string>  clave → mensaje
     */
    public function erroresCorreo(array $entrada, array $actuales): array
    {
        $errores = [];

        if (($entrada['mail.transport'] ?? null) === 'graph' && ! $this->graphListo()) {
            $errores['mail.transport'] = 'Faltan las credenciales de Microsoft Graph en el servidor (.env). Pide al administrador del servidor que las configure.';
        }

        $activo = filter_var($entrada['mail.enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $transporte = $entrada['mail.transport'] ?? $actuales['mail.transport'];
        $respaldo = filter_var($entrada['mail.smtp_fallback'] ?? $actuales['mail.smtp_fallback'], FILTER_VALIDATE_BOOLEAN);

        if ($activo && ($transporte === 'smtp' || $respaldo) && blank($entrada['mail.host'] ?? '')) {
            $errores['mail.host'] = 'Este campo es obligatorio.';
        }

        return $errores;
    }

    /** @return array{enabled: bool, hour: int, keep_scheduled: int} */
    public function backupConfig(): array
    {
        $todo = $this->all();

        return [
            'enabled' => $todo['backups.enabled'],
            'hour' => $todo['backups.hour'],
            'keep_scheduled' => $todo['backups.keep_scheduled'],
        ];
    }

    public static function rulesForRequest(): array
    {
        $reglas = [];
        foreach (self::DEFINITIONS as $key => $definicion) {
            if (self::esReservada($key)) {
                continue;
            }
            // Sin 'sometimes' en las claves con reglas condicionales: deben
            // evaluarse aunque falten (p. ej. SMTP activo sin servidor).
            $extra = self::REQUEST_EXTRA_RULES[$key] ?? [];
            $reglas[$key] = array_merge($extra === [] ? ['sometimes'] : [], $definicion['rules'], $extra);
        }

        return $reglas;
    }

    /** Mensajes genéricos por regla (no por campo): cubren los 13 ajustes con pocas entradas. */
    public static function messagesForRequest(): array
    {
        return [
            'integer' => 'Debe ser un número entero.',
            'string' => 'Debe ser texto.',
            'boolean' => 'Debe ser verdadero o falso.',
            'email' => 'Debe ser un correo válido.',
            'min' => 'El valor mínimo permitido es :min.',
            'max' => 'El valor máximo permitido es :max.',
            'in' => 'El valor seleccionado no es válido.',
            'required_if_accepted' => 'Este campo es obligatorio.',
        ];
    }

    /** Nombres en español de cada ajuste, para que el mensaje de validación los use. */
    public static function attributesForRequest(): array
    {
        return [
            'session.idle_enabled' => 'el cierre de sesión por inactividad',
            'session.idle_minutes' => 'la duración de sesión',
            'password.min_length' => 'la longitud mínima',
            'password.require_mixed_case' => 'mayúsculas y minúsculas',
            'password.require_numbers' => 'exigir números',
            'password.require_symbols' => 'exigir símbolos',
            'mail.enabled' => 'activar SMTP',
            'mail.host' => 'el servidor SMTP',
            'mail.port' => 'el puerto SMTP',
            'mail.encryption' => 'el cifrado',
            'mail.username' => 'el usuario SMTP',
            'mail.password' => 'la contraseña SMTP',
            'mail.from_address' => 'el correo del remitente',
            'mail.from_name' => 'el nombre del remitente',
            'mail.transport' => 'el canal de envío',
            'mail.smtp_fallback' => 'el respaldo SMTP',
            'backups.enabled' => 'los respaldos automáticos',
            'backups.hour' => 'la hora del respaldo',
            'backups.keep_scheduled' => 'los respaldos a conservar',
        ];
    }

    public function flush(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    private function defaults(): array
    {
        $valores = [];
        foreach (array_keys(self::DEFINITIONS) as $key) {
            $valores[$key] = $this->defaultFor($key);
        }

        return $valores;
    }

    private function defaultFor(string $key): mixed
    {
        if ($key === 'mail.from_name') {
            return (string) config('app.name');
        }

        return self::DEFINITIONS[$key]['default'] ?? null;
    }

    /** Decodifica y valida un valor guardado; si no sirve, usa el por defecto. */
    private function decode(string $key, ?string $crudo): mixed
    {
        try {
            $valor = json_decode((string) $crudo, true, 512, JSON_THROW_ON_ERROR);
            if (self::DEFINITIONS[$key]['secret'] ?? false) {
                $valor = Crypt::decryptString($valor);
            }
            $valor = $this->cast($key, $valor);

            if (Validator::make(['v' => $valor], ['v' => self::DEFINITIONS[$key]['rules']])->fails()) {
                throw new \UnexpectedValueException('fuera de rango');
            }

            return $valor;
        } catch (Throwable $e) {
            Log::warning("Ajuste del sistema inválido, se usa el valor por defecto: {$key}");

            return $this->defaultFor($key);
        }
    }

    private function cast(string $key, mixed $valor): mixed
    {
        $default = self::DEFINITIONS[$key]['default'];

        return match (true) {
            is_bool($default) => filter_var($valor, FILTER_VALIDATE_BOOLEAN),
            is_int($default) => (int) $valor,
            default => $valor === null ? '' : (string) $valor,
        };
    }
}
