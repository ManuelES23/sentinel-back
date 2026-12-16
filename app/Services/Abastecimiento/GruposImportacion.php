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
 * La única salida es pedir la corrección de un grupo que es «de otro» solo por un emparejamiento
 * guardado; si el catálogo lo identifica por nombre como de otro, no se puede corregir.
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
     * @param  list<string>  $corregir  claves cuyo emparejamiento guardado pidió cambiar; entran aunque no estén marcadas
     * @return array{grupos: list<array<string, mixed>>, marcados: array<string, true>, equivalencias: list<array<string, mixed>>, antes: array<string, list<string>>, resueltos: array<string, array{productor_id: int, variedad_id: int}>}
     *         `antes`: por cada grupo corregido, los nombres con los que estaba emparejado.
     *         `resueltos`: productor y variedad de cada grupo para buscarlo en otros convenios (los del convenio si
     *         está marcado; si no, a los que resuelve, también los de otro solo por nombre). Sin los grupos con
     *         algún lado sin resolver. No se responde al cliente.
     */
    public function armar(array $filas, ?array $elegidos, array $corregir = []): array
    {
        $productores = Productor::deEmpresa($this->convenio->enterprise_id)->orderBy('id')->get(['id', 'nombre']);
        // Todas las de la empresa (una equivalencia puede apuntar a otro cultivo); por nombre se resuelve solo en
        // las del cultivo, pero para saber si el catálogo dice que es de otro se miran todas.
        $variedades = Variedad::deEmpresa($this->convenio->enterprise_id)->orderBy('id')->get(['id', 'cultivo_id', 'nombre']);
        $delCultivo = $variedades->where('cultivo_id', $this->convenio->cultivo_id);

        $productorPorNombre = $this->porNombre($productores);
        $variedadPorNombre = $this->porNombre($delCultivo);
        $variedadEnCatalogo = $this->porNombre($variedades);
        $nombresProductor = $productores->pluck('nombre', 'id')->all();
        $nombresVariedad = $variedades->pluck('nombre', 'id')->all();

        $grupos = [];
        $marcados = [];
        $recordar = [];
        $antes = [];
        $resueltos = [];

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

            $ladoProductor = $this->lado(
                $claveProductor === null ? null : ($this->equivalencias['productor'][$claveProductor] ?? null),
                $nombresProductor,
                $claveProductor === null ? [] : ($productorPorNombre[$claveProductor] ?? []),
                $claveProductor === null ? [] : ($productorPorNombre[$claveProductor] ?? []),
                $this->convenio->productor_id,
            );
            $nombre = FilasImportacion::sirveComoNombre($variedad)
                ? EquivalenciasImportacion::clave(FilasImportacion::sinSeparador($variedad))
                : null;
            $ladoVariedad = $this->lado(
                $claveVariedad === null ? null : ($this->equivalencias['variedad'][$claveVariedad] ?? null),
                $nombresVariedad,
                $nombre === null ? [] : ($variedadPorNombre[$nombre] ?? []),
                $nombre === null ? [] : ($variedadEnCatalogo[$nombre] ?? []),
                $this->convenio->variedad_id,
            );

            [$estado, $motivo, $corregible] = $this->estado($ladoProductor, $ladoVariedad);
            $pedido = $elegidos !== null && in_array($clave, $elegidos, true);
            $corregido = in_array($clave, $corregir, true);
            $nombreGrupo = ValidadorImportacionRecepciones::corto(implode(' / ', [$productor, $producto, $variedad]));

            // La casilla nunca mete un grupo de otro: la corrección se pide aparte.
            if ($pedido && $estado === 'de_otro') {
                throw ValidationException::withMessages([
                    'elecciones.grupos' => "No se puede marcar «{$nombreGrupo}». {$motivo}",
                ]);
            }
            if ($corregido && ! $corregible) {
                throw ValidationException::withMessages([
                    'elecciones.corregir' => "No se puede corregir «{$nombreGrupo}». "
                        .($motivo ?? 'No está emparejado con otro productor ni variedad.'),
                ]);
            }
            $marcado = $corregido || ($elegidos === null ? $estado === 'del_convenio' : $pedido);
            if ($corregido) {
                $antes[$clave] = array_values(array_filter(
                    [$ladoProductor['otro'], $ladoVariedad['otro']],
                    fn (?string $nombreOtro) => $nombreOtro !== null,
                ));
            }

            if ($marcado) {
                $resueltos[$clave] = ['productor_id' => (int) $this->convenio->productor_id, 'variedad_id' => (int) $this->convenio->variedad_id];
            } elseif ($ladoProductor['destino'] !== null && $ladoVariedad['destino'] !== null) {
                $resueltos[$clave] = ['productor_id' => $ladoProductor['destino'], 'variedad_id' => $ladoVariedad['destino']];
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
                'corregible' => $corregible,
                'corregir' => $corregido,
                'marcado' => $marcado,
            ];
        }

        return [
            'grupos' => $grupos, 'marcados' => $marcados, 'equivalencias' => array_values($recordar),
            'antes' => $antes, 'resueltos' => $resueltos,
        ];
    }

    /**
     * Un lado del grupo (productor o variedad): a qué resuelve, el nombre del registro si es de otro que
     * el del convenio y si, sin ser el del convenio, el catálogo solo por nombre dice que es de otro.
     * Un lado que no resuelve pero cuyo nombre está en el catálogo (una variedad de otro cultivo) también
     * es de otro.
     *
     * @param  array<int, string>  $existentes  id => nombre de los registros vivos
     * @param  list<int>  $porNombre  con los que se resuelve
     * @param  list<int>  $enCatalogo  los de ese nombre en toda la empresa (en variedades, de cualquier cultivo)
     * @return array{id: ?int, otro: ?string, otro_por_nombre: bool, destino: ?int}
     *         `destino`: el registro al que apunta (el resuelto o, si no resuelve, el de otro por nombre)
     */
    private function lado(?int $equivalencia, array $existentes, array $porNombre, array $enCatalogo, int $delConvenio): array
    {
        $id = $this->resolver($equivalencia, $existentes, $porNombre, $delConvenio);
        $segunNombre = $this->resolver(null, $existentes, $enCatalogo, $delConvenio);
        $otroPorNombre = $id !== $delConvenio && $segunNombre !== null && $segunNombre !== $delConvenio;
        $otro = $id ?? ($otroPorNombre ? $segunNombre : null);

        return [
            'id' => $id,
            'otro' => $otro === null || $otro === $delConvenio ? null : ($existentes[$otro] ?? "#{$otro}"),
            'otro_por_nombre' => $otroPorNombre,
            'destino' => $otro,
        ];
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

    /**
     * Es corregible un grupo de otro cuando ningún lado es de otro por nombre: cada lado que apunta a
     * otro registro lo hace solo por una equivalencia guardada.
     *
     * @param  array{id: ?int, otro: ?string, otro_por_nombre: bool, destino: ?int}  $productor
     * @param  array{id: ?int, otro: ?string, otro_por_nombre: bool, destino: ?int}  $variedad
     * @return array{0: string, 1: ?string, 2: bool} [estado, motivo, corregible]
     */
    private function estado(array $productor, array $variedad): array
    {
        $otros = [];
        $corregible = true;
        foreach ([[$productor, 'otro productor'], [$variedad, 'otra variedad']] as [$lado, $que]) {
            if ($lado['otro'] !== null) {
                $otros[] = "{$que} ({$lado['otro']})";
            }
            $corregible = $corregible && ! $lado['otro_por_nombre'];
        }
        if ($otros === []) {
            $ambos = $productor['id'] !== null && $variedad['id'] !== null;

            return [$ambos ? 'del_convenio' : 'sin_reconocer', null, false];
        }

        $motivo = $corregible
            ? 'Emparejado antes con '.implode(' y ', $otros).'.'
            : "Es de {$otros[0]}.";

        return ['de_otro', $motivo, $corregible];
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
