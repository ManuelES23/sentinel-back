<?php

namespace App\Services\Abastecimiento;

use App\Models\Abastecimiento\Convenio;
use App\Models\Abastecimiento\Productor;
use App\Models\Abastecimiento\Variedad;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Grupos del archivo (productor + producto + variedad) y cuáles son del convenio. Es el filtro
 * que impide que una tarima de otro productor o variedad entre al convenio: solo se preselecciona
 * lo que resuelve a SU productor y SU variedad, y lo que resuelve a otro no se puede marcar.
 * Dos consultas (productores de la empresa y variedades), sin importar cuántas filas.
 */
class GruposImportacion
{
    /**
     * @param  array{productor: array<string,int>, variedad: array<string,int>}  $equivalencias  de EquivalenciasImportacion::cargar
     */
    public function __construct(private Convenio $convenio, private array $equivalencias) {}

    /**
     * @param  list<array<string, mixed>>  $filas  de FilasImportacion::preparar
     * @param  list<string>|null  $elegidos  claves marcadas por el usuario; nulo = las del convenio
     * @return array{grupos: list<array<string, mixed>>, marcados: array<string, true>, equivalencias: list<array<string, mixed>>}
     */
    public function armar(array $filas, ?array $elegidos): array
    {
        $productores = Productor::deEmpresa($this->convenio->enterprise_id)->orderBy('id')->get(['id', 'nombre']);
        // Todas las de la empresa (una equivalencia puede apuntar a otro cultivo); por nombre solo las del cultivo.
        $variedades = Variedad::deEmpresa($this->convenio->enterprise_id)->orderBy('id')->get(['id', 'cultivo_id', 'nombre']);
        $delCultivo = $variedades->where('cultivo_id', $this->convenio->cultivo_id);

        $productorPorNombre = $this->porNombre($productores);
        $variedadPorNombre = $this->porNombre($delCultivo);
        $nombresProductor = $productores->pluck('nombre', 'id')->all();
        $nombresVariedad = $variedades->pluck('nombre', 'id')->all();

        $grupos = [];
        $marcados = [];
        $recordar = [];

        foreach (collect($filas)->groupBy('grupo') as $clave => $delGrupo) {
            $clave = (string) $clave;
            $primera = $delGrupo->first();
            [$productor, $producto, $variedad] = [$primera['productor'], $primera['producto'], $primera['variedad']];

            $textoVariedad = FilasImportacion::sirveComoNombre($producto) && FilasImportacion::sirveComoNombre($variedad)
                ? FilasImportacion::sinSeparador($producto).'|'.FilasImportacion::sinSeparador($variedad)
                : null;
            $textoProductor = FilasImportacion::sirveComoNombre($productor) ? FilasImportacion::sinSeparador($productor) : null;
            $claveProductor = $textoProductor === null ? null : EquivalenciasImportacion::clave($textoProductor);
            $claveVariedad = $textoVariedad === null ? null : EquivalenciasImportacion::clave($textoVariedad);

            $idProductor = $this->resolver(
                $claveProductor === null ? null : ($this->equivalencias['productor'][$claveProductor] ?? null),
                $nombresProductor,
                $claveProductor === null ? [] : ($productorPorNombre[$claveProductor] ?? []),
                $this->convenio->productor_id,
            );
            $nombre = FilasImportacion::sirveComoNombre($variedad)
                ? EquivalenciasImportacion::clave(FilasImportacion::sinSeparador($variedad))
                : null;
            $idVariedad = $this->resolver(
                $claveVariedad === null ? null : ($this->equivalencias['variedad'][$claveVariedad] ?? null),
                $nombresVariedad,
                $nombre === null ? [] : ($variedadPorNombre[$nombre] ?? []),
                $this->convenio->variedad_id,
            );

            [$estado, $motivo] = $this->estado($idProductor, $idVariedad, $nombresProductor, $nombresVariedad);
            $marcado = $elegidos === null ? $estado === 'del_convenio' : in_array($clave, $elegidos, true);

            if ($marcado && $estado === 'de_otro') {
                $nombreGrupo = ValidadorImportacionRecepciones::corto(implode(' / ', [$productor, $producto, $variedad]));
                throw ValidationException::withMessages([
                    'elecciones.grupos' => "No se puede marcar «{$nombreGrupo}». {$motivo}",
                ]);
            }

            if ($marcado) {
                $marcados[$clave] = true;
                if ($textoProductor !== null) {
                    $this->recordar($recordar, 'productor', $textoProductor, $this->convenio->productor_id);
                }
                if ($textoVariedad !== null) {
                    $this->recordar($recordar, 'variedad', $textoVariedad, $this->convenio->variedad_id);
                }
            }

            $grupos[] = [
                'clave' => $clave,
                'productor' => (string) $productor,
                'producto' => (string) $producto,
                'variedad' => (string) $variedad,
                'filas' => $delGrupo->count(),
                'cajas' => (int) $delGrupo->sum('piezas'),
                'estado' => $estado,
                'motivo' => $motivo,
                'marcado' => $marcado,
            ];
        }

        return ['grupos' => $grupos, 'marcados' => $marcados, 'equivalencias' => array_values($recordar)];
    }

    /**
     * La equivalencia guardada gana (si su destino sigue existiendo); si no hay, el nombre igual, y
     * entre homónimos el del convenio. Nulo = no se reconoce.
     *
     * @param  array<int, string>  $existentes  id => nombre de los registros vivos
     * @param  list<int>  $porNombre
     */
    private function resolver(?int $equivalencia, array $existentes, array $porNombre, int $delConvenio): ?int
    {
        if ($equivalencia !== null && ($equivalencia === $delConvenio || isset($existentes[$equivalencia]))) {
            return $equivalencia;
        }
        if (in_array($delConvenio, $porNombre, true)) {
            return $delConvenio;
        }

        return $porNombre[0] ?? null;
    }

    /** @return array{0: string, 1: ?string} [estado, motivo] */
    private function estado(?int $productor, ?int $variedad, array $productores, array $variedades): array
    {
        if ($productor !== null && $productor !== $this->convenio->productor_id) {
            return ['de_otro', 'Es de otro productor ('.($productores[$productor] ?? "#{$productor}").').'];
        }
        if ($variedad !== null && $variedad !== $this->convenio->variedad_id) {
            return ['de_otro', 'Es de otra variedad ('.($variedades[$variedad] ?? "#{$variedad}").').'];
        }

        return [$productor !== null && $variedad !== null ? 'del_convenio' : 'sin_reconocer', null];
    }

    /** Anota la equivalencia a guardar, salvo que ya exista igual. */
    private function recordar(array &$recordar, string $tipo, string $texto, int $destino): void
    {
        $clave = EquivalenciasImportacion::clave($texto);
        if (($this->equivalencias[$tipo][$clave] ?? null) === $destino) {
            return;
        }
        $recordar["{$tipo}|{$clave}"] ??= ['tipo' => $tipo, 'ambito_id' => null, 'texto' => $texto, 'destino_id' => $destino];
    }

    /** @return array<string, list<int>> clave del nombre => ids, de menor a mayor */
    private function porNombre(Collection $registros): array
    {
        $mapa = [];
        foreach ($registros as $registro) {
            $clave = EquivalenciasImportacion::clave(FilasImportacion::sinSeparador($registro->nombre));
            if ($clave !== '') {
                $mapa[$clave][] = (int) $registro->id;
            }
        }

        return $mapa;
    }
}
