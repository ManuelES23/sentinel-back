<?php

namespace App\Services\Combustible;

use App\Models\Combustible\CombustibleMovimiento;
use App\Models\Combustible\CombustibleTanque;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Exception as PhpSpreadsheetException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;

/**
 * Importa las facturas de la pipa (un Excel) como rellenos del tanque. Todo o nada: si una fila es mala no se
 * escribe nada y se listan todas. Es idempotente por (empresa, tanque, folio) entre rellenos no cancelados: un
 * folio ya importado con los mismos datos se cuenta como «ya existía»; con datos distintos se lista y NO se cambia.
 *
 * Columnas (primera hoja, primera fila no vacía; sin importar mayúsculas ni acentos): Fecha, Folio, Litros,
 * Importe (obligatorias); Proveedor, Tanque (nombre o código del activo) y Hora (opcionales). El importe es
 * sin IVA y con IEPS incluido (supuesto del spec). Sin Hora, la factura entra a las 00:00:00.
 */
class ImportadorFacturas
{
    private const OBLIGATORIAS = ['fecha' => 'Fecha', 'folio' => 'Folio', 'litros' => 'Litros', 'importe' => 'Importe'];

    private const OPCIONALES = ['proveedor', 'tanque', 'hora'];

    public function __construct(private LibroTanque $libro)
    {
    }

    /**
     * @return array{
     *     nuevas: int,
     *     ya_existian: int,
     *     distintas: list<array<string, mixed>>,
     *     errores: list<array{fila: int, mensaje: string}>,
     *     tanques: list<array{tanque: string, entradas_litros: float, salidas_litros: float, existencia: float, costo_promedio: float, negativos: int}>
     * }
     *
     * @throws InvalidArgumentException sin usuario válido, sin archivo o sin las columnas obligatorias
     */
    public function importar(string $archivo, CombustibleTanque $tanquePorOmision, int $userId, bool $dryRun): array
    {
        if ($userId <= 0 || ! User::whereKey($userId)->exists()) {
            throw new InvalidArgumentException('Falta un usuario válido para firmar lo importado.');
        }
        if (! is_file($archivo)) {
            throw new InvalidArgumentException('No se encontró el archivo de facturas.');
        }

        $filas = $this->leer($archivo);
        [$validas, $errores] = $this->validar($filas, $tanquePorOmision);

        if ($errores) {
            return ['nuevas' => 0, 'ya_existian' => 0, 'distintas' => [], 'errores' => $errores, 'tanques' => []];
        }

        [$nuevas, $yaExistian, $distintas] = $this->separarExistentes($validas, $tanquePorOmision->enterprise_id);
        $tanqueIds = array_values(array_unique(array_map(fn ($f) => $f['tanque']->id, $validas)));

        if ($dryRun) {
            DB::beginTransaction();
        }
        try {
            if ($nuevas) {
                $errores = $this->escribir($nuevas, $userId);
            }
            $tanques = $errores ? [] : ReporteTanques::porTanque($tanqueIds);
        } finally {
            if ($dryRun) {
                DB::rollBack();
            }
        }

        return [
            'nuevas' => $errores ? 0 : count($nuevas),
            'ya_existian' => $yaExistian,
            'distintas' => $distintas,
            'errores' => $errores,
            'tanques' => $tanques,
        ];
    }

    /**
     * Filas con datos de la primera hoja, con su número de fila de Excel y las celdas por columna.
     *
     * @return list<array{fila: int, celdas: array<string, mixed>}>
     */
    private function leer(string $archivo): array
    {
        try {
            $lector = IOFactory::createReaderForFile($archivo);
            $lector->setReadDataOnly(true);
            $hoja = $lector->load($archivo)->getSheet(0);
            // Calcula las fórmulas (Importe = Litros × Precio) pero deja las fechas como número de serie.
            $matriz = $hoja->toArray(null, true, false, false);
        } catch (PhpSpreadsheetException) {
            // Sin el mensaje original: puede traer rutas del sistema.
            throw new InvalidArgumentException('El archivo no es una hoja de cálculo válida.');
        }

        $columnas = null;
        $filas = [];
        foreach ($matriz as $i => $celdas) {
            if ($this->filaVacia($celdas)) {
                continue;
            }
            if ($columnas === null) {
                $columnas = $this->columnas($celdas);

                continue;
            }
            $fila = [];
            foreach ($columnas as $clave => $indice) {
                $fila[$clave] = $celdas[$indice] ?? null;
            }
            $filas[] = ['fila' => $i + 1, 'celdas' => $fila];
        }
        if ($columnas === null) {
            throw new InvalidArgumentException('El archivo está vacío: falta la fila de encabezados.');
        }

        return $filas;
    }

    /** @return array<string, int> clave de columna → posición */
    private function columnas(array $encabezados): array
    {
        $posiciones = [];
        foreach ($encabezados as $i => $titulo) {
            $clave = mb_strtolower(trim(Str::ascii((string) $titulo)));
            if ($clave !== '' && ! isset($posiciones[$clave])) {
                $posiciones[$clave] = $i;
            }
        }
        $faltan = [];
        foreach (self::OBLIGATORIAS as $clave => $titulo) {
            if (! isset($posiciones[$clave])) {
                $faltan[] = $titulo;
            }
        }
        if ($faltan) {
            throw new InvalidArgumentException('Faltan columnas obligatorias en el archivo: ' . implode(', ', $faltan) . '.');
        }

        return array_intersect_key($posiciones, array_flip([...array_keys(self::OBLIGATORIAS), ...self::OPCIONALES]));
    }

    private function filaVacia(array $celdas): bool
    {
        foreach ($celdas as $celda) {
            if ($celda !== null && trim((string) $celda) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<array{fila: int, celdas: array<string, mixed>}>  $filas
     * @return array{0: list<array<string, mixed>>, 1: list<array{fila: int, mensaje: string}>}
     */
    private function validar(array $filas, CombustibleTanque $porOmision): array
    {
        $tanques = $this->tanquesDeLaEmpresa($porOmision->enterprise_id);
        $validas = [];
        $errores = [];
        $vistos = [];

        foreach ($filas as ['fila' => $n, 'celdas' => $c]) {
            $problemas = [];

            $tanque = $porOmision;
            $nombreTanque = $this->texto($c['tanque'] ?? null);
            if ($nombreTanque !== null) {
                $tanque = $tanques[mb_strtolower($nombreTanque)] ?? null;
                if (! $tanque) {
                    $problemas[] = "El tanque «{$nombreTanque}» no existe.";
                }
            }

            $folio = $this->folio($c['folio']);
            if ($folio === null) {
                $problemas[] = 'El folio está vacío.';
            } elseif (mb_strlen($folio) > 255) {
                $problemas[] = 'El folio es demasiado largo.';
            } elseif ($tanque) {
                $llave = $tanque->id . '|' . mb_strtolower($folio);
                if (isset($vistos[$llave])) {
                    $problemas[] = "El folio {$folio} está repetido (fila {$vistos[$llave]}).";
                } else {
                    $vistos[$llave] = $n;
                }
            }

            $litros = $this->numero($c['litros']);
            if ($litros === null || $litros <= 0) {
                $problemas[] = 'Los litros deben ser un número mayor a cero.';
            }
            $importe = $this->numero($c['importe']);
            if ($importe === null || $importe < 0) {
                $problemas[] = 'El importe debe ser un número no negativo.';
            }

            $fecha = $this->fecha($c['fecha']);
            if ($fecha === null) {
                $problemas[] = 'La fecha no es válida (usa una fecha de Excel, d/m/Y o Y-m-d).';
            }
            $hora = array_key_exists('hora', $c) ? $this->hora($c['hora']) : '00:00:00';
            if ($hora === null) {
                $problemas[] = 'La hora no es válida (usa H:i).';
            }

            if ($problemas) {
                $errores[] = ['fila' => $n, 'mensaje' => "Fila {$n}: " . implode(' ', $problemas)];

                continue;
            }

            $validas[] = [
                'fila' => $n,
                'tanque' => $tanque,
                'folio' => $folio,
                'litros' => $litros,
                'importe' => $importe,
                'fecha' => $fecha,
                'fecha_hora' => "{$fecha} {$hora}",
                'proveedor' => $this->texto($c['proveedor'] ?? null),
            ];
        }

        return [$validas, $errores];
    }

    /** @return array<string, CombustibleTanque> por nombre y por código del activo, en minúsculas */
    private function tanquesDeLaEmpresa(int $enterpriseId): array
    {
        $mapa = [];
        foreach (CombustibleTanque::where('enterprise_id', $enterpriseId)->with('activo:id,code')->orderBy('id')->get() as $tanque) {
            $mapa[mb_strtolower(trim($tanque->nombre))] ??= $tanque;
            if ($tanque->activo?->code) {
                $mapa[mb_strtolower(trim($tanque->activo->code))] ??= $tanque;
            }
        }

        return $mapa;
    }

    /**
     * Separa las filas nuevas de las que ya existían (mismo tanque y folio en un relleno no cancelado).
     *
     * @param  list<array<string, mixed>>  $validas
     * @return array{0: list<array<string, mixed>>, 1: int, 2: list<array<string, mixed>>}
     */
    private function separarExistentes(array $validas, int $enterpriseId): array
    {
        $existentes = [];
        $porTanque = [];
        foreach ($validas as $f) {
            $porTanque[$f['tanque']->id][] = $f['folio'];
        }
        foreach ($porTanque as $tanqueId => $folios) {
            foreach (array_chunk($folios, max(1, CosteoCombustible::$tanda)) as $tanda) {
                $rellenos = CombustibleMovimiento::where('enterprise_id', $enterpriseId)
                    ->where('tanque_id', $tanqueId)
                    ->where('tipo', CombustibleMovimiento::TIPO_RELLENO)
                    ->where('estado', '!=', CombustibleMovimiento::ESTADO_CANCELADO)
                    ->whereIn('factura_folio', $tanda)
                    ->orderBy('id')
                    ->get();
                foreach ($rellenos as $m) {
                    $existentes[$tanqueId . '|' . mb_strtolower((string) $m->factura_folio)] ??= $m;
                }
            }
        }

        $nuevas = [];
        $yaExistian = 0;
        $distintas = [];
        foreach ($validas as $f) {
            $m = $existentes[$f['tanque']->id . '|' . mb_strtolower($f['folio'])] ?? null;
            if (! $m) {
                $nuevas[] = $f;

                continue;
            }
            $igual = abs((float) $m->litros - $f['litros']) < 0.0005
                && abs((float) $m->importe - $f['importe']) < 0.005
                && $m->fecha_hora->format('Y-m-d') === $f['fecha'];
            if ($igual) {
                $yaExistian++;

                continue;
            }
            $distintas[] = [
                'fila' => $f['fila'],
                'folio' => $f['folio'],
                'tanque' => $f['tanque']->nombre,
                'archivo' => ['fecha' => $f['fecha'], 'litros' => $f['litros'], 'importe' => $f['importe']],
                'existente' => [
                    'fecha' => $m->fecha_hora->format('Y-m-d'),
                    'litros' => (float) $m->litros,
                    'importe' => (float) $m->importe,
                    'movimiento_id' => $m->id,
                ],
            ];
        }

        return [$nuevas, $yaExistian, $distintas];
    }

    /**
     * @param  list<array<string, mixed>>  $nuevas
     * @return list<array{fila: int, mensaje: string}> errores del libro (vacío si se escribió todo)
     */
    private function escribir(array $nuevas, int $userId): array
    {
        $filas = array_map(fn ($f) => [
            'tipo' => CombustibleMovimiento::TIPO_RELLENO,
            'tanque_id' => $f['tanque']->id,
            'fecha_hora' => $f['fecha_hora'],
            'litros' => $f['litros'],
            'importe' => $f['importe'],
            'factura_folio' => $f['folio'],
            'proveedor' => $f['proveedor'],
            'origen' => CombustibleMovimiento::ORIGEN_IMPORTACION,
        ], $nuevas);

        try {
            $this->libro->registrarMasivo($filas, $userId);
        } catch (ValidationException $e) {
            // El libro numera sobre las filas que recibió; se traduce al número de fila del Excel.
            return collect($e->errors())->flatten()->map(function (string $mensaje) use ($nuevas) {
                $fila = 0;
                $texto = preg_replace_callback('/^Fila (\d+)/', function ($m) use ($nuevas, &$fila) {
                    $fila = $nuevas[(int) $m[1] - 1]['fila'] ?? 0;

                    return "Fila {$fila}";
                }, $mensaje);

                return ['fila' => $fila, 'mensaje' => $texto];
            })->values()->all();
        }

        return [];
    }

    private function texto(mixed $valor): ?string
    {
        if ($valor === null) {
            return null;
        }
        $texto = trim(preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', (string) $valor));

        return $texto === '' ? null : mb_substr($texto, 0, 255);
    }

    private function folio(mixed $valor): ?string
    {
        if (is_float($valor) && floor($valor) === $valor) {
            $valor = (int) $valor;
        }

        return $this->texto($valor);
    }

    private function numero(mixed $valor): ?float
    {
        if (is_int($valor) || is_float($valor)) {
            return is_finite((float) $valor) ? (float) $valor : null;
        }
        if (! is_string($valor)) {
            return null;
        }
        $limpio = preg_replace('/[\s\x{00A0}$,]/u', '', $valor);
        if ($limpio === '' || ! is_numeric($limpio)) {
            return null;
        }

        return is_finite((float) $limpio) ? (float) $limpio : null;
    }

    /** Fecha como `Y-m-d`: celda de fecha de Excel (número de serie), `d/m/Y` o `Y-m-d`. */
    private function fecha(mixed $valor): ?string
    {
        if (is_int($valor) || is_float($valor)) {
            return $valor >= 1 && $valor < 2958466
                ? Date::excelToDateTimeObject($valor)->format('Y-m-d')
                : null;
        }
        $texto = $this->texto($valor);
        if ($texto === null) {
            return null;
        }
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $texto, $m)) {
            [, $d, $mes, $a] = $m;
        } elseif (preg_match('#^(\d{4})-(\d{1,2})-(\d{1,2})$#', $texto, $m)) {
            [, $a, $mes, $d] = $m;
        } else {
            return null;
        }

        return checkdate((int) $mes, (int) $d, (int) $a) ? sprintf('%04d-%02d-%02d', $a, $mes, $d) : null;
    }

    /** Hora como `H:i:s`; vacía = medianoche; null si no se entiende. */
    private function hora(mixed $valor): ?string
    {
        if ($valor === null || (is_string($valor) && trim($valor) === '')) {
            return '00:00:00';
        }
        if (is_int($valor) || is_float($valor)) {
            if ($valor < 0 || $valor >= 1) {
                return null;
            }
            $segundos = (int) round($valor * 86400);

            return sprintf('%02d:%02d:%02d', intdiv($segundos, 3600) % 24, intdiv($segundos % 3600, 60), $segundos % 60);
        }
        if (is_string($valor) && preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', trim($valor), $m)
            && (int) $m[1] < 24 && (int) $m[2] < 60 && (int) ($m[3] ?? 0) < 60) {
            return sprintf('%02d:%02d:%02d', $m[1], $m[2], $m[3] ?? 0);
        }

        return null;
    }
}
