<?php

namespace App\Services\CRM;

use App\Models\CRM\CrmActividad;
use App\Models\CRM\CrmConfiguracionComercial;
use App\Models\CRM\CrmCotizacion;
use App\Models\CRM\CrmOportunidad;
use App\Models\CRM\CrmOportunidadVenta;
use App\Support\CRM\IdiomaCrm;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Regresar (o reabrir) una oportunidad a una etapa abierta porque alguien se
 * equivocó (spec 2026-12-13). Si estaba ganada o perdida deshace el cierre: la
 * venta vigente pasa a historial y su cotización vuelve a «enviada», para poder
 * registrarla bien. Camino propio, como CorreccionGanada: cambiar-etapa sigue
 * avanzando nada más.
 */
class RegresoEtapa
{
    public const DESTINOS = ['prospecto', 'calificado', 'propuesta', 'negociacion'];

    public const MENSAJE_MISMA_ETAPA = 'Elige una etapa distinta a la actual.';

    /** Como se guardan en las notas: siempre en español. */
    private const NOMBRES = [
        'prospecto' => 'Prospecto',
        'calificado' => 'Calificado',
        'propuesta' => 'Propuesta',
        'negociacion' => 'Negociación',
        'cerrado_ganado' => 'Ganada',
        'cerrado_perdido' => 'Perdida',
    ];

    /**
     * Los eventos en tiempo real los difunde el controlador DESPUÉS de confirmar.
     *
     * @return array{oportunidad: CrmOportunidad, cotizaciones: Collection<int, CrmCotizacion>, nota: CrmActividad}
     *
     * @throws ValidationException misma etapa, o ganada ya cobrada (revalidado con la fila bloqueada)
     */
    public function regresar(CrmOportunidad $o, string $etapa, string $motivo): array
    {
        return DB::transaction(function () use ($o, $etapa, $motivo) {
            $oportunidad = CrmOportunidad::whereKey($o->id)->lockForUpdate()->firstOrFail();
            $desde = $oportunidad->etapa;
            if ($desde === $etapa) {
                throw ValidationException::withMessages(['etapa' => IdiomaCrm::t(self::MENSAJE_MISMA_ETAPA)]);
            }
            if ($desde === 'cerrado_ganado' && $oportunidad->estado_cobro === 'cobrada') {
                throw ValidationException::withMessages(['etapa' => IdiomaCrm::t(CorreccionGanada::MENSAJE_COBRADA)]);
            }

            $cotizaciones = new Collection;
            $deshecho = '';
            if ($oportunidad->estaCerrada()) {
                // El texto de lo que había, antes de borrarlo.
                $deshecho = $desde === 'cerrado_ganado'
                    ? sprintf(
                        ' Estaba ganada por %s %s.',
                        number_format((float) $oportunidad->monto_esperado, 2),
                        CrmConfiguracionComercial::monedaDe((int) $oportunidad->empresa_id),
                    )
                    : $this->perdidaPrevia($oportunidad);
                [$cotizaciones, $referencia] = $this->deshacerCierre($oportunidad);

                $oportunidad->fill([
                    'fecha_cierre_real' => null,
                    'motivo_perdida' => null,
                    'motivo_rechazo_id' => null,
                    'estado_cobro' => null,
                    'cobro_actualizado_at' => null,
                    'cobro_actualizado_por' => null,
                    'corregida_at' => null,
                    'corregida_por' => null,
                ]);
                // El monto vuelve a ser lo cotizado (como en cualquier abierta).
                if ($referencia !== null && ! CrmConfiguracionComercial::productosEnOportunidad((int) $oportunidad->empresa_id)) {
                    $oportunidad->monto_esperado = $referencia->baseConDescuento();
                }
            }

            $oportunidad->etapa = $etapa;
            $oportunidad->save();

            $nota = CrmActividad::create([
                'empresa_id' => $oportunidad->empresa_id,
                'tipo' => 'nota',
                'entidad_type' => CrmOportunidad::class,
                'entidad_id' => $oportunidad->id,
                'vendedor_id' => $oportunidad->vendedor_id,
                'descripcion' => sprintf(
                    'Etapa cambiada de %s a %s. Motivo: %s.%s',
                    self::NOMBRES[$desde],
                    self::NOMBRES[$etapa],
                    rtrim($motivo, " .\n\r\t"),
                    $deshecho,
                ),
                'fecha_actividad' => now(),
                'fuente' => 'sistema',
            ]);

            return ['oportunidad' => $oportunidad, 'cotizaciones' => $cotizaciones, 'nota' => $nota];
        });
    }

    private function perdidaPrevia(CrmOportunidad $oportunidad): string
    {
        $texto = CorreccionGanada::textoDelMotivo($oportunidad);

        return $texto === '' ? ' Estaba perdida.' : " Estaba perdida: {$texto}.";
    }

    /**
     * La venta vigente deja de serlo (con sus ajustes queda de historial) y las
     * cotizaciones que daban el cierre vuelven a «enviada».
     *
     * @return array{0: Collection<int, CrmCotizacion>, 1: ?CrmCotizacion} las cambiadas y la que manda el monto
     */
    private function deshacerCierre(CrmOportunidad $oportunidad): array
    {
        $venta = CrmOportunidadVenta::where('oportunidad_id', $oportunidad->id)
            ->where('vigente', true)
            ->lockForUpdate()
            ->first();

        $cotizaciones = CrmCotizacion::where('oportunidad_id', $oportunidad->id)
            ->where(fn ($q) => $q
                ->where('estado', 'aprobado')
                // Sin nada vendido, la de la venta quedó «rechazada».
                ->when($venta !== null, fn ($q) => $q->orWhere(fn ($q) => $q
                    ->where('id', $venta->cotizacion_id)
                    ->where('estado', 'rechazado'))))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        foreach ($cotizaciones as $cotizacion) {
            $cotizacion->update(['estado' => 'enviado']);
        }

        $venta?->update(['vigente' => false]);

        $referencia = $venta !== null
            ? CrmCotizacion::find($venta->cotizacion_id)
            : $cotizaciones->last();

        return [$cotizaciones, $referencia];
    }
}
