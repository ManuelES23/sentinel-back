<?php

namespace App\Services\Abastecimiento;

use App\Models\Abastecimiento\Convenio;
use App\Models\Abastecimiento\Recepcion;
use App\Models\Enterprise;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Guarda de una sola vez las recepciones nuevas que PreviaImportacionConvenio armó para UN
 * convenio, con sus renglones por calibre y las equivalencias aprendidas (todo o nada). Sigue el
 * patrón de ImportadorRecepciones: bloquea el convenio (lectura compartida, como el alta manual),
 * confirma que no cambió desde que se validó y crea las recepciones en el orden del archivo con
 * folios consecutivos. No difunde nada: el controlador lo hace después del commit.
 */
class ImportadorRecepcionesConvenio
{
    public function __construct(private GeneradorFolio $folios, private EquivalenciasImportacion $equivalencias) {}

    /**
     * @param  Convenio  $convenio  tal como se validó (con su `usa_calibres` y su `unidad` de entonces)
     * @param  list<array{fecha: string, ticket: ?string, cantidad: int, renglones: list<array{calibre_id: int, cantidad: int}>, tipo_carga_id: int}>  $nuevas
     *         `_nuevas` de la vista previa, solo cuando `puede_importar`
     * @param  list<array{tipo: string, ambito_id: ?int, texto: string, destino_id: int}>  $equivalencias  `_equivalencias`
     * @return array{importadas: int, folios: array{primero: ?string, ultimo: ?string}}
     */
    public function importar(Enterprise $empresa, User $usuario, Convenio $convenio, array $nuevas, array $equivalencias): array
    {
        $nuevas = array_values($nuevas);
        if ($nuevas === []) {
            return ['importadas' => 0, 'folios' => ['primero' => null, 'ultimo' => null]];
        }

        return DB::transaction(function () use ($empresa, $usuario, $convenio, $nuevas, $equivalencias) {
            $this->exigirConvenioSinCambios($empresa, $convenio);

            // Orden de bloqueo: convenio (compartido) → contador de folios → lectura de tickets.
            // Un solo bloqueo y un solo UPDATE del contador reservan los N folios; desde aquí y hasta el
            // commit otra importación o un alta manual esperan.
            $folios = $this->folios->reservar($empresa, 'RC', count($nuevas));
            $this->exigirDocumentosLibres((int) $convenio->id, $nuevas);

            foreach ($nuevas as $indice => $nueva) {
                $this->crear($empresa, $usuario, $convenio, $folios[$indice], $nueva);
            }
            foreach ($equivalencias as $e) {
                $this->equivalencias->guardar($empresa->id, $e['tipo'], $e['ambito_id'], $e['texto'], $e['destino_id'], $usuario->id);
            }

            return [
                'importadas' => count($nuevas),
                'folios' => ['primero' => $folios[0], 'ultimo' => $folios[count($folios) - 1]],
            ];
        }, 3);
    }

    /**
     * El convenio sigue activo, sin liquidar y es del mismo tipo (por calibre o no) y unidad con los que
     * se validó el archivo. Se revisa bajo el bloqueo compartido, la primera sentencia de la transacción.
     *
     * La liquidación se lee SIN bloqueo a propósito: un bloqueo compartido sobre `abs_liquidaciones` tomaría
     * bloqueos de hueco que estorban a `Liquidacion::create` de otros convenios y cierra un ciclo con liquidar
     * (que tiene recepciones de otro convenio). No hace falta: el bloqueo compartido del convenio no crea la
     * foto (snapshot) de REPEATABLE READ; esta lectura la crea, ya con el convenio bloqueado, y liquidar o
     * cancelar una liquidación suya necesita el convenio exclusivo, así que no pueden confirmar mientras dura
     * la importación: la foto ve todo lo confirmado antes del bloqueo y nada cambia después.
     */
    private function exigirConvenioSinCambios(Enterprise $empresa, Convenio $validado): void
    {
        $actual = Convenio::deEmpresa($empresa->id)->whereKey($validado->id)->sharedLock()->first();

        if ($actual === null
            || $actual->status !== 'activo'
            || (bool) $actual->usa_calibres !== (bool) $validado->usa_calibres
            || $actual->unidad !== $validado->unidad
            || ReglasRecepcion::convenioLiquidado((int) $actual->id)) {
            throw ValidationException::withMessages([
                'archivo' => "El convenio {$validado->folio} cambió mientras se importaba; vuelve a subir el archivo.",
            ]);
        }
    }

    /**
     * Revisa los documentos del archivo contra lo ya confirmado en el convenio.
     *
     * Es una lectura CON bloqueo (`sharedLock`) a propósito: MySQL corre en REPEATABLE READ y la primera
     * lectura sin bloqueo de la transacción (la de la liquidación, justo después del bloqueo compartido del
     * convenio) fija el snapshot ANTES de esperar el bloqueo del contador de folios. Una lectura normal
     * vería ese snapshot viejo y no los tickets que otra importación confirmó mientras esta esperaba; una
     * lectura con bloqueo lee lo último confirmado. No crea un orden de bloqueo nuevo: el contador ya
     * serializa a los escritores.
     */
    private function exigirDocumentosLibres(int $convenioId, array $nuevas): void
    {
        $documentos = array_filter(array_column($nuevas, 'ticket'), fn (?string $t) => $t !== null);
        if ($documentos === []) {
            return;
        }

        $existentes = [];
        Recepcion::where('convenio_id', $convenioId)->whereNotNull('ticket_proveedor')
            ->sharedLock()->orderBy('id')
            ->get(['id', 'ticket_proveedor'])
            ->each(function (Recepcion $r) use (&$existentes) {
                $existentes[ValidadorImportacionRecepciones::normalizarTicket($r->ticket_proveedor)] = true;
            });

        foreach ($documentos as $documento) {
            if (isset($existentes[ValidadorImportacionRecepciones::normalizarTicket($documento)])) {
                $texto = ValidadorImportacionRecepciones::corto($documento);
                throw ValidationException::withMessages([
                    'archivo' => "El documento «{$texto}» se registró mientras se importaba; vuelve a subir el archivo.",
                ]);
            }
        }
    }

    /** Una recepción sin kilos ni rezaga (el Excel no los trae); por calibre, la cabecera es la suma. */
    private function crear(Enterprise $empresa, User $usuario, Convenio $convenio, string $folio, array $nueva): void
    {
        $porCalibre = (bool) $convenio->usa_calibres;
        $totales = $porCalibre
            ? ReglasRenglonesRecepcion::totalesCabecera($nueva['renglones'])
            : ['cantidad' => $nueva['cantidad']];

        $recepcion = Recepcion::create($totales + [
            'enterprise_id' => $empresa->id,
            'folio' => $folio,
            'convenio_id' => $convenio->id,
            'fecha' => $nueva['fecha'],
            'tipo_carga_id' => $nueva['tipo_carga_id'],
            'ticket_proveedor' => $nueva['ticket'],
            'created_by' => $usuario->id,
        ]);

        if ($porCalibre) {
            foreach ($nueva['renglones'] as $renglon) {
                $recepcion->renglones()->create($renglon);
            }
        }
    }
}
