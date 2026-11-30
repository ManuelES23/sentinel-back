<?php

namespace Tests\Unit;

use App\Http\Controllers\Api\CRM\CotizacionController;
use App\Http\Controllers\Api\CRM\DashboardController;
use App\Services\CRM\VisibilidadOportunidades;
use App\Traits\CRM\VerificaPermisoSubmodulo;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;

/**
 * El diccionario `lang/crm/en.php` cubre todo texto que pasa por IdiomaCrm::t.
 *
 * Revisa dos orígenes dentro de app/:
 * - el primer argumento de cada `IdiomaCrm::t(...)` con literal (o constante
 *   de clase); una variable solo vale dentro de una envoltura registrada y si
 *   es su parámetro del mensaje;
 * - el mensaje de cada llamada del CRM a una envoltura (ENVOLTURAS), que llega
 *   a IdiomaCrm::t por una variable. Aquí un mensaje que no se pueda resolver
 *   hace fallar la prueba.
 */
class TraduccionesCrmTest extends TestCase
{
    /**
     * Métodos que reciben el mensaje en español y lo traducen por dentro (o lo
     * pasan a otro de esta lista). Si se crea otra envoltura así, agrégala
     * aquí: sin eso, `IdiomaCrm::t($variable)` hace fallar la prueba.
     */
    private const ENVOLTURAS = [
        'exigirPermisoSubmodulo' => ['clase' => VerificaPermisoSubmodulo::class, 'posicion' => 4, 'nombre' => 'mensaje'],
        'vendedorVisible' => ['clase' => VisibilidadOportunidades::class, 'posicion' => 2, 'nombre' => 'mensajeAjeno'],
        'exigirVisible' => ['clase' => VisibilidadOportunidades::class, 'posicion' => 2, 'nombre' => 'mensajeAjena'],
        'exigirOportunidadVisible' => ['clase' => CotizacionController::class, 'posicion' => 1, 'nombre' => 'mensaje'],
        'empresaConPermiso' => ['clase' => DashboardController::class, 'posicion' => 1, 'nombre' => 'mensaje'],
    ];

    public function test_cada_literal_de_idioma_crm_t_tiene_traduccion(): void
    {
        ['t' => $usos, 'sin_resolver' => $sinResolver] = $this->usos();

        $this->assertSame([], $sinResolver, 'Mensajes que la prueba no puede revisar (usa un literal o una constante).');
        $this->assertNotEmpty($usos, 'No se encontró ningún IdiomaCrm::t con literal en app/.');
        $this->assertTraducidos($usos);
    }

    public function test_cada_mensaje_que_pasa_por_una_envoltura_tiene_traduccion(): void
    {
        ['envolturas' => $usos, 'sin_resolver' => $sinResolver] = $this->usos();

        $this->assertSame([], $sinResolver, 'Mensajes que la prueba no puede revisar (usa un literal o una constante).');
        // Red de seguridad: si el escáner deja de encontrar las llamadas, que se note.
        $mensajes = array_column($usos, 'texto');
        $this->assertGreaterThan(90, count($mensajes));
        $this->assertContains('No tienes permiso para crear clientes.', $mensajes);
        $this->assertContains('No tienes permiso para ver cotizaciones.', $mensajes, 'constante de clase');
        $this->assertContains('No tienes permiso para editar el catálogo de líneas.', $mensajes, 'rama de un ternario');
        $this->assertContains('No puedes ver las cotizaciones de otro vendedor.', $mensajes, 'envoltura de cotizaciones');
        $this->assertContains('No tienes permiso para ver el dashboard.', $mensajes, 'envoltura del dashboard');

        $this->assertTraducidos($usos);
    }

    public function test_el_mensaje_por_omision_de_las_envolturas_tiene_traduccion(): void
    {
        $omisiones = [];
        foreach (self::ENVOLTURAS as $metodo => ['clase' => $clase, 'posicion' => $posicion, 'nombre' => $nombre]) {
            $parametro = (new ReflectionMethod($clase, $metodo))->getParameters()[$posicion];
            $this->assertSame($nombre, $parametro->getName(), "{$metodo}: la posición del mensaje cambió.");
            if ($parametro->isDefaultValueAvailable()) {
                $omisiones[] = ['texto' => $parametro->getDefaultValue(), 'donde' => "{$metodo} (mensaje por omisión)"];
            }
        }

        $this->assertNotEmpty($omisiones);
        $this->assertTraducidos($omisiones);
    }

    public function test_detecta_una_envoltura_sin_registrar_y_un_mensaje_traducido_dos_veces(): void
    {
        $codigo = <<<'PHP'
        <?php
        namespace App\Services\CRM;
        class Sonda
        {
            private function avisar(string $mensaje): string { return IdiomaCrm::t($mensaje); }
            private function otro(array $d): string { return IdiomaCrm::t(self::MAPA[$d['x']]); }
            private function empresaConPermiso(string $permiso, string $mensaje): string { return IdiomaCrm::t($mensaje); }
            private function usa(): void { $this->empresaConPermiso('ver', IdiomaCrm::t('Hola')); }
        }
        PHP;

        $usos = ['t' => [], 'envolturas' => [], 'sin_resolver' => []];
        $this->analizar('app/Services/CRM/Sonda.php', $codigo, $usos);

        $this->assertSame([
            'app/Services/CRM/Sonda.php:5 (IdiomaCrm::t)',
            'app/Services/CRM/Sonda.php:6 (IdiomaCrm::t)',
            'app/Services/CRM/Sonda.php:8 (empresaConPermiso)',
        ], $usos['sin_resolver']);
    }

    public function test_ninguna_traduccion_esta_vacia_y_los_marcadores_coinciden(): void
    {
        $diccionario = $this->diccionario();

        $this->assertNotEmpty($diccionario);
        foreach ($diccionario as $es => $en) {
            $this->assertIsString($es);
            $this->assertIsString($en, "La traducción de «{$es}» no es texto.");
            $this->assertNotSame('', trim($en), "La traducción de «{$es}» está vacía.");
            $this->assertSame(
                $this->marcadores($es),
                $this->marcadores($en),
                "Los marcadores no coinciden en «{$es}» => «{$en}».",
            );
        }
    }

    /** @param  list<array{texto: string, donde: string}>  $usos */
    private function assertTraducidos(array $usos): void
    {
        $diccionario = $this->diccionario();
        $faltan = [];
        foreach ($usos as ['texto' => $texto, 'donde' => $donde]) {
            if (! array_key_exists($texto, $diccionario)) {
                $faltan[] = "{$donde}: {$texto}";
            }
        }

        $this->assertSame([], $faltan, 'Textos sin llave en lang/crm/en.php.');
    }

    /** @return array<string, string> */
    private function diccionario(): array
    {
        $ruta = $this->raiz().'/lang/crm/en.php';
        $this->assertFileExists($ruta);

        return require $ruta;
    }

    /** @return list<string> */
    private function marcadores(string $texto): array
    {
        // `:clave` de t() y `{clave}` de los que se sustituyen a mano.
        preg_match_all('/:[a-zA-Z_][a-zA-Z0-9_]*|\{[a-zA-Z_]+\}/', $texto, $m);
        $marcadores = array_values(array_unique($m[0]));
        sort($marcadores);

        return $marcadores;
    }

    private function raiz(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * @return array{
     *     t: list<array{texto: string, donde: string}>,
     *     envolturas: list<array{texto: string, donde: string}>,
     *     sin_resolver: list<string>
     * }
     */
    private function usos(): array
    {
        $usos = ['t' => [], 'envolturas' => [], 'sin_resolver' => []];
        $archivos = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->raiz().'/app', FilesystemIterator::SKIP_DOTS)
        );

        foreach ($archivos as $archivo) {
            if ($archivo->getExtension() !== 'php') {
                continue;
            }
            $ruta = str_replace('\\', '/', substr($archivo->getPathname(), strlen($this->raiz()) + 1));
            $this->analizar($ruta, file_get_contents($archivo->getPathname()), $usos);
        }

        return $usos;
    }

    /** Agrega a `$usos` lo que encuentra en un archivo. */
    private function analizar(string $ruta, string $codigo, array &$usos): void
    {
        $tokens = array_values(array_filter(
            token_get_all($codigo),
            fn ($t) => ! is_array($t) || ! in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
        ));
        // Las envolturas de otros módulos (RH) no pasan por el idioma del CRM.
        $esCrm = str_contains($ruta, '/CRM/');
        // Método en el que va el recorrido (las funciones anónimas no cambian).
        $metodo = null;

        foreach ($tokens as $i => $token) {
            if (! is_array($token) || $token[0] !== T_STRING || ($tokens[$i + 1] ?? null) !== '(') {
                continue;
            }
            $donde = "{$ruta}:{$token[2]}";
            $anterior = $tokens[$i - 1] ?? null;
            if (is_array($anterior) && $anterior[0] === T_FUNCTION) {
                $metodo = $token[1];

                continue;
            }

            if ($token[1] === 't' && $this->esIdiomaCrm($tokens, $i)) {
                $argumento = $this->argumentos($tokens, $i + 1)[0] ?? [];
                $textos = $this->textos($argumento, $ruta, $codigo);
                foreach ($textos ?? [] as $texto) {
                    $usos['t'][] = ['texto' => $texto, 'donde' => $donde];
                }
                // Lo que no se puede leer aquí solo vale como paso del mensaje de
                // una envoltura registrada (sus llamadas se revisan abajo).
                if ($textos === null && ! $this->esPasoDeEnvoltura($argumento, $metodo)) {
                    $usos['sin_resolver'][] = "{$donde} (IdiomaCrm::t)";
                }
            }

            $envoltura = self::ENVOLTURAS[$token[1]] ?? null;
            if ($envoltura !== null && $esCrm) {
                $argumento = $this->argumentoDeEnvoltura($this->argumentos($tokens, $i + 1), $envoltura);
                if ($argumento === null) {
                    continue; // usa el mensaje por omisión, revisado aparte
                }
                $textos = $this->textos($argumento, $ruta, $codigo);
                if ($textos === null) {
                    if (! $this->esPasoDeEnvoltura($argumento, $metodo)) {
                        $usos['sin_resolver'][] = "{$donde} ({$token[1]})";
                    }

                    continue;
                }
                foreach ($textos as $texto) {
                    $usos['envolturas'][] = ['texto' => $texto, 'donde' => $donde];
                }
            }
        }
    }

    /** El argumento es, tal cual, el parámetro del mensaje de la envoltura en la que está. */
    private function esPasoDeEnvoltura(array $expresion, ?string $metodo): bool
    {
        $nombre = self::ENVOLTURAS[$metodo]['nombre'] ?? null;

        return $nombre !== null
            && count($expresion) === 1
            && is_array($expresion[0])
            && $expresion[0][0] === T_VARIABLE
            && $expresion[0][1] === '$'.$nombre;
    }

    private function esIdiomaCrm(array $tokens, int $i): bool
    {
        $clase = $tokens[$i - 2] ?? null;

        return is_array($tokens[$i - 1] ?? null)
            && $tokens[$i - 1][0] === T_DOUBLE_COLON
            && is_array($clase)
            && preg_match('/(^|\\\\)IdiomaCrm$/', $clase[1]) === 1;
    }

    /**
     * Argumentos (cada uno, su lista de tokens) de la llamada cuyo «(» está en $abre.
     *
     * @return list<list<mixed>>
     */
    private function argumentos(array $tokens, int $abre): array
    {
        $argumentos = [];
        $actual = [];
        $nivel = 0;

        for ($i = $abre, $n = count($tokens); $i < $n; $i++) {
            $texto = is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i];
            if (in_array($texto, ['(', '[', '{', '${'], true)) {
                if ($nivel++ === 0) {
                    continue;
                }
            } elseif (in_array($texto, [')', ']', '}'], true)) {
                if (--$nivel === 0) {
                    break;
                }
            } elseif ($texto === ',' && $nivel === 1) {
                $argumentos[] = $actual;
                $actual = [];

                continue;
            }
            $actual[] = $tokens[$i];
        }
        if ($actual !== []) {
            $argumentos[] = $actual;
        }

        return $argumentos;
    }

    /** El argumento del mensaje, por posición o por nombre; null si no se pasa. */
    private function argumentoDeEnvoltura(array $argumentos, array $envoltura): ?array
    {
        foreach ($argumentos as $posicion => $argumento) {
            $conNombre = count($argumento) > 2 && $argumento[1] === ':' && is_array($argumento[0]);
            if ($conNombre && $argumento[0][1] === $envoltura['nombre']) {
                return array_slice($argumento, 2);
            }
            if (! $conNombre && $posicion === $envoltura['posicion']) {
                return $argumento;
            }
        }

        return null;
    }

    /**
     * Textos que puede valer una expresión: literal (también concatenado),
     * constante de clase o las dos ramas de un ternario. null si no se sabe.
     *
     * @return list<string>|null
     */
    private function textos(array $expresion, string $ruta, string $codigo): ?array
    {
        $nivel = 0;
        $pregunta = null;
        $anidados = 0;
        foreach ($expresion as $i => $token) {
            if (in_array($token, ['(', '['], true)) {
                $nivel++;
            } elseif (in_array($token, [')', ']'], true)) {
                $nivel--;
            } elseif ($nivel === 0 && $token === '?') {
                if ($pregunta === null) {
                    $pregunta = $i;
                } else {
                    $anidados++;
                }
            } elseif ($nivel === 0 && $token === ':' && $pregunta !== null && $anidados-- === 0) {
                $si = $this->textos(array_slice($expresion, $pregunta + 1, $i - $pregunta - 1), $ruta, $codigo);
                $no = $this->textos(array_slice($expresion, $i + 1), $ruta, $codigo);

                return $si === null || $no === null ? null : [...$si, ...$no];
            }
        }

        if (count($expresion) === 3 && is_array($expresion[1]) && $expresion[1][0] === T_DOUBLE_COLON) {
            $valor = $this->constante($expresion[0][1], $expresion[2][1], $ruta, $codigo);

            return $valor === null ? null : [$valor];
        }

        $texto = '';
        foreach ($expresion as $i => $token) {
            $esLiteral = $i % 2 === 0 && is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING;
            if (! $esLiteral && ! ($i % 2 === 1 && $token === '.')) {
                return null;
            }
            if ($esLiteral) {
                $texto .= $this->valorLiteral($token[1]);
            }
        }

        return count($expresion) % 2 === 1 ? [$texto] : null;
    }

    private function valorLiteral(string $literal): string
    {
        $contenido = substr($literal, 1, -1);

        return $literal[0] === "'"
            ? str_replace(['\\\\', "\\'"], ['\\', "'"], $contenido)
            : stripcslashes($contenido);
    }

    private function constante(string $clase, string $nombre, string $ruta, string $codigo): ?string
    {
        $propia = 'App\\'.str_replace('/', '\\', substr($ruta, strlen('app/'), -strlen('.php')));

        if (in_array($clase, ['self', 'static'], true)) {
            $clase = $propia;
        } elseif (preg_match('/^use\s+([\w\\\\]+\\\\'.preg_quote($clase, '/').');/m', $codigo, $m)) {
            $clase = $m[1];
        } elseif (! str_contains($clase, '\\')) {
            $clase = substr($propia, 0, strrpos($propia, '\\') + 1).$clase;
        }
        $clase = ltrim($clase, '\\');

        if (! class_exists($clase) && ! trait_exists($clase)) {
            return null;
        }
        $valor = (new ReflectionClass($clase))->getConstant($nombre);

        return is_string($valor) ? $valor : null;
    }
}
