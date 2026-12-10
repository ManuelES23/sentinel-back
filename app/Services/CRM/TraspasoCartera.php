<?php

namespace App\Services\CRM;

use App\Models\CRM\CrmActividad;
use App\Models\CRM\CrmAgenda;
use App\Models\CRM\CrmCliente;
use App\Models\CRM\CrmOportunidad;
use App\Models\CRM\CrmOutlookEventoMapeado;
use App\Models\CRM\CrmProspecto;
use App\Models\CRM\CrmVendedor;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Al cambiar el vendedor de un cliente o prospecto, el trabajo abierto del
 * vendedor ANTERIOR se va con el nuevo (spec 2026-12-02 §4b, ajustado por la
 * spec 2026-12-10 §4): sus oportunidades abiertas y sus eventos de agenda
 * futuros y pendientes, tanto los de esas oportunidades como los ligados
 * directo al cliente o prospecto (el anterior ya no lo ve). Lo que otro
 * vendedor trabaja sobre ese cliente (cualquiera puede abrirle una
 * oportunidad) se queda con él; de un pendiente (sin dueño) no se mueve nada.
 * Lo cerrado, pasado o completado se queda con quien lo trabajó.
 *
 * La copia en Outlook de cada evento movido se desliga (`crm_agenda_id` nulo,
 * como si se hubiera borrado): `agenda:sincronizar-outlook` la borra del
 * calendario del anterior y crea otra en el del nuevo.
 *
 * Quien llama decide si aplica (VisibilidadCartera::activa), abre la
 * transacción y difunde después del commit.
 */
class TraspasoCartera
{
    /**
     * Vendedor que tenía el cliente o prospecto antes del `update()` que lo
     * cambió (en la misma instancia); si no cambió, el actual.
     *
     * @param  CrmCliente|CrmProspecto  $entidad
     */
    public static function vendedorAnterior(Model $entidad): ?int
    {
        $previos = $entidad->getPrevious();
        $anterior = array_key_exists('vendedor_id', $previos) ? $previos['vendedor_id'] : $entidad->getAttribute('vendedor_id');

        return $anterior === null ? null : (int) $anterior;
    }

    /**
     * @param  CrmCliente|CrmProspecto  $entidad
     * @param  int|null  $anteriorId  vendedor que tenía antes (null = era pendiente: no se mueve nada)
     * @param  int  $userId  quien reasigna (la bitácora ya lo registra desde la sesión)
     * @param  Collection<int, CrmAgenda>|null  $eventos  recibe los eventos de agenda movidos
     * @return Collection<int, CrmOportunidad> oportunidades movidas
     */
    public function moverAbiertas(Model $entidad, ?int $anteriorId, CrmVendedor $nuevo, int $userId, ?Collection $eventos = null): Collection
    {
        if ($anteriorId === null || $anteriorId === (int) $nuevo->id) {
            return new Collection;
        }

        [$llave, $quien] = $entidad instanceof CrmCliente
            ? ['cliente_id', 'el cliente']
            : ['prospecto_id', 'el prospecto'];

        $movidas = CrmOportunidad::query()
            ->activas()
            ->where('empresa_id', $entidad->empresa_id)
            ->where($llave, $entidad->getKey())
            ->where('vendedor_id', $anteriorId)
            ->with('vendedor:id,nombre')
            ->lockForUpdate()
            ->get();

        foreach ($movidas as $oportunidad) {
            $anterior = $oportunidad->vendedor?->nombre ?? 'Sin vendedor';
            $oportunidad->update(['vendedor_id' => $nuevo->id]);

            // Historial guardado: queda en español, no pasa por IdiomaCrm.
            CrmActividad::create([
                'empresa_id' => $entidad->empresa_id,
                'tipo' => 'nota',
                'entidad_type' => CrmOportunidad::class,
                'entidad_id' => $oportunidad->id,
                'vendedor_id' => $nuevo->id,
                'descripcion' => "Pasó de {$anterior} a {$nuevo->nombre} al reasignar {$quien}",
                'fecha_actividad' => now(),
                'fuente' => 'sistema',
            ]);
        }

        $agenda = CrmAgenda::query()
            ->pendientes()
            ->where('empresa_id', $entidad->empresa_id)
            ->where('fecha_inicio', '>=', now())
            ->where('vendedor_id', $anteriorId)
            ->where(fn ($q) => $q
                ->where(fn ($directo) => $directo
                    ->where('entidad_type', $entidad::class)
                    ->where('entidad_id', $entidad->getKey()))
                ->orWhere(fn ($deOportunidad) => $deOportunidad
                    ->where('entidad_type', CrmOportunidad::class)
                    ->whereIn('entidad_id', $movidas->modelKeys())))
            ->lockForUpdate()
            ->get();
        $agenda->each->update(['vendedor_id' => $nuevo->id]);
        CrmOutlookEventoMapeado::whereIn('crm_agenda_id', $agenda->modelKeys())->update(['crm_agenda_id' => null]);
        $eventos?->push(...$agenda);

        return $movidas;
    }
}
