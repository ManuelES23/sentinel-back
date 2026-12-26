<?php

namespace App\Console\Commands;

use App\Exceptions\Combustible\LegacyNoDisponible;
use App\Models\Enterprise;
use App\Models\User;
use App\Services\Combustible\Legacy\ImportadorLegacy;
use App\Services\Combustible\SincronizadorDispensador;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Importa el historial de combustible de la versión vieja (SQL Server, solo lectura). Idempotente:
 * re-ejecutarlo solo agrega lo nuevo y reintenta los despachos sin temporada. No manda correo ni
 * toca el dispensador.
 */
class ImportarLegacyCombustible extends Command
{
    protected $signature = 'combustible:importar-legacy
        {--empresa= : Slug de la empresa (por omisión COMBUSTIBLE_LEGACY_EMPRESA, o splendidfarms)}
        {--usuario= : Id del usuario que firma lo importado (por omisión, el configurado para el dispensador)}
        {--dry-run : Muestra el reporte sin escribir nada}';

    protected $description = 'Importa el historial de combustible de la versión vieja (rellenos del móvil, despachos y traspasos)';

    public function handle(): int
    {
        // Sin usuario no se lee nada.
        $opcionUsuario = $this->option('usuario');
        $usuarioId = ($opcionUsuario !== null && $opcionUsuario !== '')
            ? (int) $opcionUsuario
            : SincronizadorDispensador::usuarioConfigurado();
        if (! $usuarioId || ! User::whereKey($usuarioId)->exists()) {
            $this->error('Falta un usuario válido: pásalo con --usuario=<id> o configura DISPENSADOR_USUARIO_ID.');

            return self::FAILURE;
        }

        $slug = (string) ($this->option('empresa') ?: config('combustible.legacy.empresa'));
        $empresa = Enterprise::where('slug', $slug)->first();
        if (! $empresa) {
            $this->error("No existe la empresa «{$slug}».");

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        try {
            // Se resuelve aquí, no en la firma: así las pruebas pueden reemplazar el lector.
            $r = app(ImportadorLegacy::class)->importar($empresa->id, $usuarioId, $dryRun);
        } catch (InvalidArgumentException|LegacyNoDisponible $e) {
            // Los mensajes de estas excepciones los arma el importador (sin datos de conexión).
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (ValidationException $e) {
            $this->error('El libro rechazó las filas; no se escribió nada:');
            foreach (collect($e->errors())->flatten() as $mensaje) {
                $this->line((string) $mensaje);
            }

            return self::FAILURE;
        } catch (\Throwable $e) {
            // Solo la clase: el mensaje o el trace pueden traer SQL con valores o datos de conexión.
            Log::error('Combustible: la importación del historial viejo falló por un error inesperado.', ['excepcion' => $e::class]);
            $this->error('La importación falló por un error inesperado. Revisa el registro de la aplicación.');

            return self::FAILURE;
        }

        $this->imprimir($r, $dryRun);

        return self::SUCCESS;
    }

    /** @param  array<string, mixed>  $r */
    private function imprimir(array $r, bool $dryRun): void
    {
        if ($dryRun) {
            $this->warn('Modo simulación (--dry-run): no se escribió nada.');
        }

        $this->line(sprintf(
            'Historial — Nuevos: %d. Ya importados: %d. Ya sincronizados por el dispensador: %d.',
            $r['nuevos'], $r['ya_importados'], $r['ya_sincronizados'],
        ));
        $this->line(sprintf(
            'Traspasos empatados con su relleno: %d. Rellenos del móvil sin salida: %d. Rellenos del tanque con dispensador ignorados: %d.',
            $r['traspasos_empatados'], count($r['rellenos_sin_salida']), count($r['rellenos_ignorados']),
        ));
        $this->line(sprintf(
            'Duplicados manual/dispensador descartados: %d. Filas inválidas: %d. Ids externos repetidos: %d.',
            count($r['duplicados_descartados']), count($r['invalidas']), count($r['ids_externos_repetidos']),
        ));
        if (($r['traspasos_con_un_lado_importado'] ?? 0) > 0) {
            $this->warn(sprintf(
                '%d relleno(s) tardío(s) del móvil no se importaron: empatan con una salida del tanque con dispensador ya importada (si el litraje no cuadra, corrige el traspaso en pantalla).',
                $r['traspasos_con_un_lado_importado'],
            ));
        }
        if (($r['salidas_tardias_importadas'] ?? 0) > 0) {
            $this->warn(sprintf(
                '%d salida(s) del tanque con dispensador capturada(s) tarde se importaron como traspaso al otro tanque, sin relleno propio: el relleno con el que empatan ya estaba importado con otra salida.',
                $r['salidas_tardias_importadas'],
            ));
            $this->warn('  Revísalas: si es un duplicado de otra salida, cancélala en pantalla.');
        }
        if (($r['salidas_tardias_de_relleno_sin_salida'] ?? 0) > 0) {
            $this->warn(sprintf(
                '%d salida(s) real(es) del tanque con dispensador no se importaron para no contar los litros dos veces.',
                $r['salidas_tardias_de_relleno_sin_salida'],
            ));
            $this->warn('  El relleno del móvil con el que empatan ya se había importado con una salida automática del taller.');
            $this->warn('  Revísalas a mano: si quieres el par exacto, cancela el traspaso automático y registra el real.');
        }
        if (($r['cargas_dobles_ya_importadas'] ?? []) !== []) {
            $this->warn(sprintf(
                '%d relleno(s) del móvil ya importados con una salida automática también tienen importada su salida real: esos litros están dos veces.',
                count($r['cargas_dobles_ya_importadas']),
            ));
            $this->warn('  Cancela en pantalla el traspaso automático de las filas viejas #' . implode(', #', $r['cargas_dobles_ya_importadas']) . '.');
        }
        $this->lista('Cargas al móvil reconocidas con fecha, partes o litros distintos (valen los litros de la salida)', array_map(fn ($e) => sprintf(
            'Salida #%d (%s L) = relleno(s) #%s (%s L)',
            $e['legacy_id'], $this->n($e['litros_salida'], 2), implode(' + #', $e['rellenos']), $this->n($e['litros_rellenos'], 2),
        ), $r['empates_aproximados'] ?? []));
        $this->lista('Despachos manuales descartados por repetir una carga del dispensador con fecha o litros distintos', array_map(fn ($e) => sprintf(
            'Manual #%d (%s L) = dispensador #%d (%s L)',
            $e['legacy_id'], $this->n($e['litros'], 2), $e['legacy_id_dispensador'], $this->n($e['litros_dispensador'], 2),
        ), $r['duplicados_aproximados'] ?? []));
        foreach ($r['invalidas'] as $i) {
            $this->warn("Fila vieja #{$i['id']}: {$i['motivo']}");
        }

        $this->table(
            ['Tanque', 'Entradas (L)', 'Salidas (L)', 'Existencia (L)', 'Costo promedio', 'Renglones negativos'],
            array_map(fn ($t) => [
                $t['tanque'], $this->n($t['entradas_litros'], 3), $this->n($t['salidas_litros'], 3),
                $this->n($t['existencia'], 3), $this->n($t['costo_promedio'], 4), $t['negativos'],
            ], $r['por_tanque']),
        );

        foreach ($r['existencias_negativas'] as $n) {
            $this->warn(sprintf('%s queda en negativo desde %s (mínimo %s L): falta una factura anterior.', $n['tanque'], $n['primera_fecha'], $this->n($n['minimo'], 3)));
        }
        foreach ($r['despachos_sin_costo'] as $d) {
            $this->warn(sprintf('%s: %d despacho(s) sin costo (%s L).', $d['tanque'], $d['despachos'], $this->n($d['litros'], 3)));
        }

        $this->lista('Por revisar', array_map(fn ($motivo, $n) => "{$motivo}: {$n}", array_keys($r['por_revisar']), $r['por_revisar']));
        $this->lista('Máquinas sin ligar', array_map(fn ($m) => "{$m['nombre']}: {$m['despachos']} despacho(s)", $r['maquinas_sin_ligar']));
        $this->lista('Lotes sin ligar', array_map(fn ($l) => "{$l['nombre']}: {$l['despachos']} despacho(s)", $r['lotes_sin_ligar']));
        $this->lista('Temporadas que faltan (mes, lote)', array_map(fn ($s) => "{$s['mes']} — {$s['lote']}: {$s['despachos']} despacho(s)", $r['sin_temporada']));
        $this->lista('Meses por repartir', array_map(fn ($m) => "{$m['tanque']} {$m['mes']}: {$m['despachos']} despacho(s), {$this->n($m['litros'], 3)} L", $r['meses_por_repartir']));

        $t = $r['temporadas_reintentadas'];
        $this->line("Temporadas reintentadas: {$t['resueltos']} de {$t['revisados']} resueltos.");
    }

    /** @param  list<string>  $renglones */
    private function lista(string $titulo, array $renglones): void
    {
        $this->line($titulo . ': ' . ($renglones === [] ? 'ninguno.' : ''));
        foreach ($renglones as $renglon) {
            $this->line('  · ' . $renglon);
        }
    }

    private function n(float $valor, int $decimales): string
    {
        return number_format($valor, $decimales, '.', ',');
    }
}
