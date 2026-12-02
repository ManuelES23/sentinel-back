<?php

namespace App\Http\Controllers\Api\CRM;

use App\Events\CRM\AgendaUpdated;
use App\Events\CRM\ContactoUpdated;
use App\Events\CRM\OportunidadUpdated;
use App\Http\Controllers\Controller;
use App\Models\CRM\CrmCliente;
use App\Models\CRM\CrmContacto;
use App\Models\CRM\CrmEmpresaExterna;
use App\Models\CRM\CrmOportunidad;
use App\Models\CRM\CrmProspecto;
use App\Support\CRM\IdiomaCrm;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

abstract class CrmBaseController extends Controller
{
    /**
     * Respuesta JSON de éxito con el formato estándar de Sentinel.
     */
    protected function jsonSuccess(mixed $data, ?string $message = null, int $status = 200): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message ?? IdiomaCrm::t('Operación exitosa'),
            'data'    => $data,
        ], $status);
    }

    /**
     * Respuesta JSON de éxito con paginación.
     */
    protected function jsonPaginated(mixed $paginated, ?string $message = null): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message ?? IdiomaCrm::t('Operación exitosa'),
            'data'    => $paginated->items(),
            'meta'    => [
                'total'        => $paginated->total(),
                'per_page'     => $paginated->perPage(),
                'current_page' => $paginated->currentPage(),
                'last_page'    => $paginated->lastPage(),
            ],
        ]);
    }

    /**
     * Tamaño de página pedido en `per_page`, acotado a 1..$max. Sin tope,
     * `per_page=-1` o uno enorme devolvía la tabla completa de la empresa.
     * Un valor ausente o no numérico cae al `$default`.
     */
    protected function perPage(Request $request, int $default, int $max = 200): int
    {
        $pedido = $request->query('per_page');

        if (! is_numeric($pedido)) {
            return min(max($default, 1), $max);
        }

        return min(max((int) $pedido, 1), $max);
    }

    /**
     * Respuesta JSON de error con el formato estándar de Sentinel.
     */
    protected function jsonError(string $message, int $status = 400): JsonResponse
    {
        return response()->json([
            'status'  => 'error',
            'message' => $message,
        ], $status);
    }

    /**
     * Emite un evento en tiempo real sin que una falla del servidor de
     * websockets (Reverb apagado o mal configurado en local) convierta la
     * respuesta en 500: el registro ya quedó guardado y la pantalla que hizo
     * el cambio recarga por su cuenta.
     */
    protected function difundir(object $evento): void
    {
        try {
            $pendiente = broadcast($evento);
            // PendingBroadcast emite al destruirse; forzarlo aquí mantiene
            // cualquier excepción dentro del try.
            unset($pendiente);
        } catch (\Throwable $e) {
            Log::warning('CRM: no se pudo emitir el evento en tiempo real', [
                'evento' => $evento::class,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** Emite AgendaUpdated por evento, con el vendedor cargado como los demás emisores de agenda. */
    protected function difundirEventos(string $accion, Collection $eventos): void
    {
        $eventos->load(['vendedor:id,nombre', 'etiqueta:id,nombre', 'contacto:id,nombre,cargo']);
        foreach ($eventos as $evento) {
            $this->difundir(new AgendaUpdated($accion, $evento->toArray()));
        }
    }

    /**
     * Anuncia lo que TraspasoCartera movió. Llamar DESPUÉS de que la
     * transacción de la reasignación confirme.
     */
    protected function difundirTraspaso(Collection $oportunidades, Collection $eventos): void
    {
        $oportunidades->load(CrmOportunidad::RELACIONES_API)->each->conMontoOrigen();
        foreach ($oportunidades as $oportunidad) {
            $this->difundir(new OportunidadUpdated('updated', $oportunidad->toArray()));
        }
        $this->difundirEventos('updated', $eventos);
    }

    /**
     * Difunde el contacto que ContactoActividadService::resolver() creó en
     * línea (su `$creado`), igual que ContactoController::store. Llamar
     * DESPUÉS de que la transacción de la actividad confirme.
     */
    protected function difundirContactoCreado(?CrmContacto $contacto): void
    {
        if (! $contacto) {
            return;
        }

        $contacto->entidad_tipo = [
            CrmProspecto::class => 'prospecto',
            CrmCliente::class => 'cliente',
            CrmEmpresaExterna::class => 'empresa_externa',
        ][$contacto->entidad_type] ?? null;

        $this->difundir(new ContactoUpdated('created', $contacto->toArray()));
    }
}
