<?php

namespace Tests\Feature\Empaque;

use App\Events\EmpaqueDashboardUpdated;
use App\Http\Middleware\AvisaCambioEmpaque;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class AvisoTiempoRealTest extends TestCase
{
    private function terminar(string $metodo, int $status): void
    {
        (new AvisaCambioEmpaque())->terminate(Request::create('/x', $metodo), new Response('', $status));
    }

    public function test_avisa_despues_de_capturar(): void
    {
        Event::fake([EmpaqueDashboardUpdated::class]);

        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $metodo) {
            $this->terminar($metodo, 200);
        }

        Event::assertDispatchedTimes(EmpaqueDashboardUpdated::class, 4);
    }

    public function test_no_avisa_al_consultar_ni_si_la_captura_fallo(): void
    {
        Event::fake([EmpaqueDashboardUpdated::class]);

        $this->terminar('GET', 200);
        $this->terminar('POST', 422);
        $this->terminar('DELETE', 500);

        Event::assertNotDispatched(EmpaqueDashboardUpdated::class);
    }

    public function test_las_rutas_de_empaque_avisan(): void
    {
        $sin = [];
        $total = 0;
        foreach (Route::getRoutes() as $ruta) {
            if (! str_contains($ruta->uri(), 'operacion-agricola/empaque/')) {
                continue;
            }
            $total++;
            if (! in_array(AvisaCambioEmpaque::class, $ruta->gatherMiddleware(), true)) {
                $sin[] = $ruta->uri();
            }
        }

        $this->assertGreaterThan(20, $total);
        $this->assertSame([], $sin);
    }
}
