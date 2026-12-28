<?php

namespace App\Services\Empaque;

/**
 * Un pallet o una entrada leídos sin modelo, con lo que `EtiquetaGrupoEmpaque::exponer` le pide
 * a uno: sus columnas como propiedades y `getAttribute` / `setAttribute`.
 */
final class FilaEtiqueta extends \stdClass
{
    public function __construct(object $fila)
    {
        foreach ((array) $fila as $columna => $valor) {
            $this->$columna = $valor;
        }
        // En el modelo lo decodifica el cast.
        $this->etiquetas_omitidas = $fila->etiquetas_omitidas === null ? null : json_decode($fila->etiquetas_omitidas, true);
    }

    public function getAttribute(string $nombre): mixed
    {
        return $this->$nombre ?? null;
    }

    public function setAttribute(string $nombre, mixed $valor): void
    {
        $this->$nombre = $valor;
    }
}
