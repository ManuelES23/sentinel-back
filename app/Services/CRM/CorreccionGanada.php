<?php

namespace App\Services\CRM;

use App\Models\CRM\CrmActividad;
use App\Models\CRM\CrmAgenda;
use App\Models\CRM\CrmConfiguracionComercial;
use App\Models\CRM\CrmMotivoRechazo;
use App\Models\CRM\CrmOportunidad;
use App\Models\User;
use App\Support\CRM\IdiomaCrm;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Deshacer un error: la oportunidad se marcó ganada y nunca se vendió (spec
 * 2026-12-02 §6). Pasa a perdida SIN tocar ventas, renglones, ajustes ni
 * cotizaciones: dejan de contar solos porque lo que suma lo vendido mira solo
 * las ganadas (y donde se mira la cotización aprobada se excluye
 * `corregida_at`). Es un camino propio: no pasa por cambiar-etapa ni por sus
 * candados de cerrada, y nunca reabre ni convierte una perdida en ganada.
 */
class CorreccionGanada
{
    public const MENSAJE_SOLO_GANADA = 'Solo se puede corregir una oportunidad ganada.';

    public const MENSAJE_COBRADA = 'Ya está cobrada; pide a gerencia que regrese el cobro antes de corregir.';

    /** Mensaje (ya traducido) de por qué no se puede corregir, o null si se puede. */
    public static function impedimento(CrmOportunidad $oportunidad): ?string
    {
        if ($oportunidad->etapa !== 'cerrado_ganado') {
            return IdiomaCrm::t(self::MENSAJE_SOLO_GANADA);
        }

        return $oportunidad->estado_cobro === 'cobrada' ? IdiomaCrm::t(self::MENSAJE_COBRADA) : null;
    }

    /**
     * Los eventos en tiempo real los difunde el controlador DESPUÉS de confirmar.
     *
     * @param  array{motivo_perdida?: ?string, motivo_rechazo_id?: int|string|null}  $motivo  ya validado
     * @param  Collection<int, CrmAgenda>|null  $eventos  salida: pendientes que quedaron completados
     * @param  CrmActividad|null  $nota  salida: la nota de sistema creada
     *
     * @throws ValidationException ya no está ganada o ya está cobrada (revalidado con la fila bloqueada)
     */
    public function corregir(
        CrmOportunidad $o,
        array $motivo,
        User $user,
        ?Collection &$eventos = null,
        ?CrmActividad &$nota = null,
    ): CrmOportunidad {
        return DB::transaction(function () use ($o, $motivo, $user, &$eventos, &$nota) {
            // Con la fila bloqueada: dos clics, o un cobro a la vez, no se pisan.
            $oportunidad = CrmOportunidad::whereKey($o->id)->lockForUpdate()->firstOrFail();
            $impedimento = self::impedimento($oportunidad);
            if ($impedimento !== null) {
                throw ValidationException::withMessages(['etapa' => $impedimento]);
            }

            // `monto_esperado` no cambia: es lo que se dejó de vender.
            $oportunidad->etapa = 'cerrado_perdido';
            $oportunidad->motivo_perdida = $motivo['motivo_perdida'] ?? null;
            $oportunidad->motivo_rechazo_id = $motivo['motivo_rechazo_id'] ?? null;
            $oportunidad->fecha_cierre_real = now();
            $oportunidad->estado_cobro = null;
            $oportunidad->cobro_actualizado_at = null;
            $oportunidad->cobro_actualizado_por = null;
            $oportunidad->corregida_at = now();
            $oportunidad->corregida_por = $user->id;
            $oportunidad->save();

            $eventos = CrmAgenda::pendientesDeOportunidad($oportunidad)->get();
            $eventos->each->update(['completado' => true]);

            // Se guarda en la base: siempre en español.
            $nota = CrmActividad::create([
                'empresa_id' => $oportunidad->empresa_id,
                'tipo' => 'nota',
                'entidad_type' => CrmOportunidad::class,
                'entidad_id' => $oportunidad->id,
                'vendedor_id' => $oportunidad->vendedor_id,
                'descripcion' => sprintf(
                    'Corregida: no se vendió. Motivo: %s. Estaba ganada por %s %s.',
                    self::textoDelMotivo($oportunidad),
                    number_format((float) $oportunidad->monto_esperado, 2),
                    CrmConfiguracionComercial::monedaDe((int) $oportunidad->empresa_id),
                ),
                'fecha_actividad' => now(),
                'fuente' => 'sistema',
            ]);

            return $oportunidad;
        });
    }

    /** «Calidad › Madurez · comentario» con catálogo; el texto capturado sin él. */
    public static function textoDelMotivo(CrmOportunidad $oportunidad): string
    {
        $partes = [];
        if ($oportunidad->motivo_rechazo_id !== null) {
            $motivo = CrmMotivoRechazo::with('categoria:id,nombre')->find($oportunidad->motivo_rechazo_id);
            $partes[] = "{$motivo?->categoria?->nombre} › {$motivo?->nombre}";
        }

        // Sin punto final: la frase de la nota ya pone el suyo.
        $partes[] = rtrim((string) $oportunidad->motivo_perdida, " .\n\r\t");

        return implode(' · ', array_filter($partes, fn (string $parte) => $parte !== ''));
    }
}
