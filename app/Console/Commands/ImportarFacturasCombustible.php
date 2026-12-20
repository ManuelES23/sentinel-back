<?php

namespace App\Console\Commands;

use App\Models\Combustible\CombustibleTanque;
use App\Models\Enterprise;
use App\Models\User;
use App\Services\Combustible\ImportadorFacturas;
use App\Services\Combustible\SincronizadorDispensador;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/** Importa las facturas de la pipa (Excel) como rellenos del tanque. Todo o nada; idempotente por folio. */
class ImportarFacturasCombustible extends Command
{
    protected $signature = 'combustible:importar-facturas
        {archivo : Ruta del Excel (columnas Fecha, Folio, Litros, Importe; opcionales Proveedor, Tanque, Hora)}
        {--tanque= : Id del tanque por omisión (por omisión, el único con dispensador)}
        {--usuario= : Id del usuario que firma lo importado (por omisión, el configurado para el dispensador)}
        {--empresa=splendidfarms : Slug de la empresa}
        {--dry-run : Muestra el reporte sin escribir nada}';

    protected $description = 'Importa las facturas de combustible de la pipa desde un Excel como rellenos del tanque';

    public function handle(ImportadorFacturas $importador): int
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

        $slug = (string) $this->option('empresa');
        $empresa = Enterprise::where('slug', $slug)->first();
        if (! $empresa) {
            $this->error("No existe la empresa «{$slug}».");

            return self::FAILURE;
        }

        $tanque = $this->tanquePorOmision($empresa);
        if (! $tanque) {
            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        try {
            $r = $importador->importar((string) $this->argument('archivo'), $tanque, $usuarioId, $dryRun);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (\Throwable $e) {
            // Solo la clase: el mensaje o el trace pueden traer SQL con valores o rutas.
            Log::error('Combustible: la importación de facturas falló por un error inesperado.', ['excepcion' => $e::class]);
            $this->error('La importación falló por un error inesperado. Revisa el registro de la aplicación.');

            return self::FAILURE;
        }

        if ($dryRun) {
            $this->warn('Modo simulación (--dry-run): no se escribió nada.');
        }

        if ($r['errores']) {
            $this->error(count($r['errores']) . ' fila(s) con error; no se escribió nada:');
            foreach ($r['errores'] as $e) {
                $this->line($e['mensaje']);
            }

            return self::FAILURE;
        }

        $this->line(sprintf('Facturas — Nuevas: %d. Ya existían: %d. Distintas: %d.', $r['nuevas'], $r['ya_existian'], count($r['distintas'])));
        foreach ($r['distintas'] as $d) {
            $this->warn(sprintf(
                'Fila %d, folio %s (%s): el archivo trae %s L / $%s del %s y ya está importada con %s L / $%s del %s; no se cambió (corrígela en pantalla).',
                $d['fila'], $d['folio'], $d['tanque'],
                $this->n($d['archivo']['litros'], 3), $this->n($d['archivo']['importe'], 2), $d['archivo']['fecha'],
                $this->n($d['existente']['litros'], 3), $this->n($d['existente']['importe'], 2), $d['existente']['fecha'],
            ));
        }

        $this->table(
            ['Tanque', 'Entradas (L)', 'Salidas (L)', 'Existencia (L)', 'Costo promedio', 'Renglones negativos'],
            array_map(fn ($t) => [
                $t['tanque'], $this->n($t['entradas_litros'], 3), $this->n($t['salidas_litros'], 3),
                $this->n($t['existencia'], 3), $this->n($t['costo_promedio'], 4), $t['negativos'],
            ], $r['tanques']),
        );

        return self::SUCCESS;
    }

    private function tanquePorOmision(Enterprise $empresa): ?CombustibleTanque
    {
        $id = $this->option('tanque');
        if ($id !== null && $id !== '') {
            $tanque = CombustibleTanque::where('enterprise_id', $empresa->id)->find((int) $id);
            if (! $tanque) {
                $this->error("El tanque {$id} no existe en {$empresa->name}.");
            }

            return $tanque;
        }

        $conDispensador = CombustibleTanque::where('enterprise_id', $empresa->id)->where('tiene_dispensador', true)->get();
        if ($conDispensador->count() !== 1) {
            $this->error($conDispensador->isEmpty()
                ? 'No hay un tanque con dispensador: indica el tanque con --tanque=<id>.'
                : 'Hay varios tanques con dispensador: indica el tanque con --tanque=<id>.');

            return null;
        }

        return $conDispensador->first();
    }

    private function n(float $valor, int $decimales): string
    {
        return number_format($valor, $decimales, '.', ',');
    }
}
