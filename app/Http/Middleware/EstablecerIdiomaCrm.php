<?php

namespace App\Http\Middleware;

use App\Support\CRM\IdiomaCrm;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fija el idioma del usuario autenticado mientras dura una petición del CRM
 * (alias `idioma.crm`, solo en routes/crm.php; va después de `auth:sanctum`).
 */
class EstablecerIdiomaCrm
{
    public function handle(Request $request, Closure $next): Response
    {
        IdiomaCrm::establecer($request->user()?->idioma() ?? 'es');

        try {
            return $next($request);
        } finally {
            // Nada se filtra a la siguiente petición atendida por el mismo proceso.
            IdiomaCrm::establecer('es');
        }
    }
}
