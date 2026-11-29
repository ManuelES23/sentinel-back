<?php

namespace App\Services\Abastecimiento;

use Illuminate\Validation\ValidationException;

/**
 * Empareja cada calibre escrito en el Excel (filas de grupos marcados) con un calibre del
 * convenio: lo que eligió el usuario, si no la equivalencia guardada para la variedad y si no
 * el nombre igual. Sin ninguno queda pendiente. No consulta la base.
 */
class CalibresImportacion
{
    /**
     * @param  array<int, string>  $pactados  calibre_id => nombre, de los calibres del convenio
     * @param  array<string, int>  $equivalencias  clave => calibre_id, las del ámbito de la variedad
     */
    public function __construct(private int $variedadId, private array $pactados, private array $equivalencias) {}

    /**
     * @param  list<array<string, mixed>>  $filas  filas incluidas
     * @param  array<array-key, int>  $elegidos  clave del calibre del Excel => calibre_id
     * @return array{calibres: list<array<string, mixed>>, ids: array<array-key, ?int>, equivalencias: list<array<string, mixed>>}
     */
    public function armar(array $filas, array $elegidos): array
    {
        foreach ($elegidos as $id) {
            if (! isset($this->pactados[(int) $id])) {
                throw ValidationException::withMessages(['elecciones.calibres' => 'El calibre elegido no es de este convenio.']);
            }
        }

        $porNombre = [];
        foreach ($this->pactados as $id => $nombre) {
            $porNombre[EquivalenciasImportacion::clave($nombre)][] = $id;
        }

        $calibres = [];
        $ids = [];
        $recordar = [];
        // Una clave numérica («48») es llave entera en un arreglo de PHP: al salir se devuelve como texto.
        foreach (collect($filas)->where('calibre_clave', '!==', '')->groupBy('calibre_clave') as $clave => $delCalibre) {
            $texto = $delCalibre->first()['calibre'];
            [$id, $origen] = $this->resolver($clave, $elegidos, $porNombre);

            if ($origen === 'eleccion' && ($this->equivalencias[$clave] ?? null) !== $id) {
                $recordar[] = ['tipo' => 'calibre', 'ambito_id' => $this->variedadId, 'texto' => $texto, 'destino_id' => $id];
            }

            $ids[$clave] = $id;
            $calibres[] = [
                'clave' => (string) $clave,
                'texto' => $texto,
                'calibre_id' => $id,
                'calibre' => $id === null ? null : $this->pactados[$id],
                'origen' => $origen,
                'filas' => $delCalibre->count(),
                'cajas' => (int) $delCalibre->sum('piezas'),
            ];
        }

        return ['calibres' => $calibres, 'ids' => $ids, 'equivalencias' => $recordar];
    }

    /** @return array{0: ?int, 1: ?string} [calibre_id, origen] */
    private function resolver(int|string $clave, array $elegidos, array $porNombre): array
    {
        if (isset($elegidos[$clave])) {
            return [(int) $elegidos[$clave], 'eleccion'];
        }
        // Una equivalencia a un calibre que este convenio no pactó cuenta como sin resolver.
        $guardado = $this->equivalencias[$clave] ?? null;
        if ($guardado !== null && isset($this->pactados[$guardado])) {
            return [$guardado, 'equivalencia'];
        }
        // Dos calibres con el mismo nombre: que elija el usuario.
        $iguales = $porNombre[$clave] ?? [];

        return count($iguales) === 1 ? [$iguales[0], 'nombre'] : [null, null];
    }
}
