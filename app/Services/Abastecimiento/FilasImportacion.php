<?php

namespace App\Services\Abastecimiento;

/**
 * Prepara las filas de LectorExcelRecepcion para la importación por convenio: claves de grupo y
 * de calibre, documento comparable, cajas y los errores propios de cada renglón. No consulta la
 * base ni decide qué filas entran: los errores solo se reportan si su grupo se marca.
 */
class FilasImportacion
{
    /** Valores de error que Excel deja como texto de la celda. */
    private const ERROR_EXCEL = '/^#(N\/A|REF!|VALUE!|DIV\/0!|NAME\?|NUM!|NULL!|GETTING_DATA|SPILL!|CALC!|FIELD!|BLOCKED!|CONNECT!|BUSY!|UNKNOWN!|SYNTAX!)$/i';

    private const CAMPOS = ['productor', 'producto', 'variedad', 'calibre', 'documento', 'cantidad'];

    /**
     * A cada fila le agrega: `grupo` (clave productor|producto|variedad), `calibre_clave` (vacía si
     * no hay calibre utilizable), `ticket` y `ticket_clave` (nulos sin documento), `documento_roto`
     * (error de Excel: la fila no entra a ninguna recepción), `piezas` (nulo si la cantidad no sirve)
     * y `errores`.
     *
     * @param  list<array<string, mixed>>  $filas
     * @return list<array<string, mixed>>
     */
    public static function preparar(array $filas, bool $usaCalibres): array
    {
        // Los nombres se repiten en miles de filas: cada texto se normaliza una sola vez.
        $claves = [];
        $clave = function (?string $texto) use (&$claves): string {
            return $texto === null ? '' : ($claves[$texto] ??= EquivalenciasImportacion::clave($texto));
        };

        return array_map(function (array $fila) use ($clave, $usaCalibres) {
            $errores = [];
            foreach (self::CAMPOS as $campo) {
                // Sin calibres, «Size Name» no se usa: lo que traiga no estorba.
                if (($usaCalibres || $campo !== 'calibre') && self::esErrorExcel($fila[$campo])) {
                    $errores[] = "La celda de {$campo} trae un error de Excel ({$fila[$campo]}).";
                }
            }

            if ($fila['fecha'] === null) {
                $errores[] = $fila['fecha_original'] === null
                    ? 'Falta la fecha.'
                    : 'La fecha «'.ValidadorImportacionRecepciones::corto($fila['fecha_original']).'» no se entiende; usa m/d/aaaa.';
            }

            $piezas = null;
            if (! self::esErrorExcel($fila['cantidad'])) {
                [$piezas, $error] = self::piezas($fila['cantidad']);
                if ($error !== null) {
                    $errores[] = $error;
                }
            }

            $calibre = self::esErrorExcel($fila['calibre']) ? '' : $clave($fila['calibre']);
            if ($usaCalibres && $calibre === '' && ! self::esErrorExcel($fila['calibre'])) {
                $errores[] = 'Falta el calibre.';
            }

            $roto = self::esErrorExcel($fila['documento']);
            $ticket = $roto ? '' : trim(str_replace("\u{00A0}", ' ', (string) $fila['documento']));
            $ticketClave = $ticket === '' ? '' : ValidadorImportacionRecepciones::normalizarTicket($ticket);

            return array_merge($fila, [
                'grupo' => implode('|', array_map(
                    fn (string $campo) => $clave(self::sinSeparador($fila[$campo])),
                    ['productor', 'producto', 'variedad'],
                )),
                'calibre_clave' => $calibre,
                'ticket' => $ticketClave === '' ? null : $ticket,
                'ticket_clave' => $ticketClave === '' ? null : $ticketClave,
                'documento_roto' => $roto,
                'piezas' => $piezas,
                'errores' => $errores,
            ]);
        }, array_values($filas));
    }

    public static function esErrorExcel(?string $texto): bool
    {
        return $texto !== null && preg_match(self::ERROR_EXCEL, trim($texto)) === 1;
    }

    /** «|» separa los segmentos de las claves: un nombre no puede traerlo. */
    public static function sinSeparador(?string $texto): string
    {
        return str_replace('|', '/', (string) $texto);
    }

    /** Un nombre que se puede reconocer y recordar: no vacío al normalizar ni un error de Excel. */
    public static function sirveComoNombre(?string $texto): bool
    {
        return $texto !== null && ! self::esErrorExcel($texto)
            && EquivalenciasImportacion::clave(self::sinSeparador($texto)) !== '';
    }

    /** @return array{0: ?int, 1: ?string} [cajas, mensaje de error] */
    private static function piezas(?string $texto): array
    {
        [$numero, $error] = ValidadorImportacionRecepciones::numero($texto, ['La cantidad', 'es', 'válida'], 0);
        if ($error !== null) {
            return [null, $error];
        }
        if ($numero === null) {
            return [null, 'Falta la cantidad.'];
        }

        return (int) $numero > 0 ? [(int) $numero, null] : [null, 'La cantidad debe ser mayor a cero.'];
    }
}
