<?php

namespace Tests\Feature\Empaque;

use App\Models\CalidadEmpaque;
use App\Models\CalidadEmpaqueMuestra;
use App\Models\Employee;
use App\Models\RecepcionEmpaque;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesReporteEmpaqueFixtures;
use Tests\Concerns\PideDashboardEmpaque;
use Tests\TestCase;

/** GET dashboard/calidad: cumplimiento por muestreo, separado en recepción y empacadores. */
class PestanaCalidadTest extends TestCase
{
    use CreatesReporteEmpaqueFixtures;
    use PideDashboardEmpaque;
    use RefreshDatabase;

    private const HOY = '2026-02-10';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::HOY.' 12:00'));
        $this->setUpReporteEmpaqueFixtures();
        // La migración que admite «empacadores» solo corre en MySQL; en SQLite sigue el CHECK viejo.
        if (DB::getDriverName() === 'sqlite') {
            Schema::table('calidad_empaque', fn (Blueprint $t) => $t->string('tipo_evaluacion', 20)->change());
        }
        Sanctum::actingAs($this->actingUser);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function calidad(array $filtros = []): array
    {
        return $this->pedir('calidad', $filtros + ['periodo' => 'temporada']);
    }

    /**
     * Un muestreo con sus muestras; cada una es [recepcion_id, muestra, pct, extra].
     */
    private function muestreo(array $datos = [], array ...$muestras): CalidadEmpaque
    {
        $calidad = CalidadEmpaque::create($datos + [
            'temporada_id' => $this->temporada->id,
            'entity_id' => $this->entity->id,
            'tipo_evaluacion' => 'recepcion',
            'folio_evaluacion' => 'QC-'.++$this->folio,
            'fecha_evaluacion' => '2026-02-03',
            'responsable' => 'Ana',
            'tamano_muestra_total' => array_sum(array_column($muestras, 1)),
            'porcentaje_cumple' => 90,
            'resultado' => 'aprobada',
        ]);
        foreach ($muestras as $m) {
            CalidadEmpaqueMuestra::create(($m[3] ?? []) + [
                'calidad_id' => $calidad->id,
                'recepcion_id' => $m[0],
                'muestra' => $m[1],
                'porcentaje_cumple' => $m[2],
            ]);
        }

        return $calidad;
    }

    private function recepcionDe(string $de = 'juan'): RecepcionEmpaque
    {
        return $this->dia('2026-02-01', $de === 'juan' ? [] : ['productor_id' => $this->productorSecundario->id])['recepcion'];
    }

    public function test_cifra_igual_a_calidad_de_ejecutivo(): void
    {
        $r = $this->recepcionDe();
        $this->dia(); // hoy hay movimiento: «Hoy» es hoy
        $this->muestreo(['porcentaje_cumple' => 91.25], [$r->id, 100, 91]);
        $this->muestreo(['porcentaje_cumple' => 80.5, 'fecha_evaluacion' => self::HOY], [$r->id, 50, 80]);
        $this->muestreo(['tipo_evaluacion' => 'empacadores', 'porcentaje_cumple' => 70, 'fecha_evaluacion' => self::HOY], [null, 30, 70]);
        $this->muestreo(['porcentaje_cumple' => 10], [$r->id, 5, 10])->delete();

        foreach (['hoy', '7d', 'temporada'] as $periodo) {
            $d = $this->calidad(['periodo' => $periodo]);
            $e = $this->pedir('ejecutivo', ['periodo' => $periodo]);

            $this->assertSame($e['calidad']['cumple'], $d['cifras']['cumple'], $periodo);
            $this->assertSame($e['calidad']['muestreos'], $d['cifras']['muestreos'], $periodo);
            $this->assertSame($e['periodo'], $d['periodo']);
            $this->assertNull($d['sin_origen']);
        }

        $d = $this->calidad();
        $this->assertSame(180, $d['cifras']['muestras']);
        $this->assertEquals([
            ['tipo' => 'recepcion', 'nombre' => 'Recepción', 'cumple' => 85.9, 'muestreos' => 2, 'muestras' => 150],
            ['tipo' => 'empacadores', 'nombre' => 'Empacadores', 'cumple' => 70, 'muestreos' => 1, 'muestras' => 30],
        ], $d['tipos']);
        $this->assertEquals([
            ['fecha' => '2026-02-03', 'recepcion' => 91.3, 'empacadores' => null, 'muestras' => 100],
            ['fecha' => self::HOY, 'recepcion' => 80.5, 'empacadores' => 70, 'muestras' => 80],
        ], $d['por_dia']);
        $this->assertSame([self::HOY, self::HOY, '2026-02-03'], array_column($d['lista'], 'fecha'));
        $this->assertEquals([
            'id' => $d['lista'][2]['id'], 'fecha' => '2026-02-03', 'folio' => $d['lista'][2]['folio'],
            'tipo' => 'recepcion', 'responsable' => 'Ana', 'muestra' => 100, 'cumple' => 91.3, 'resultado' => 'aprobada',
        ], $d['lista'][2]);
    }

    public function test_sin_muestreos_devuelve_null(): void
    {
        $this->dia();

        $d = $this->calidad(['productor_id' => $this->productorPrincipal->id]);

        $this->assertNull($d['cifras']);
        $this->assertNull($d['sin_origen']);
        foreach (['tipos', 'por_dia', 'productores', 'empacadores', 'lista'] as $lista) {
            $this->assertSame([], $d[$lista], $lista);
        }
    }

    public function test_dos_productores_cuenta_para_ambos_sin_duplicar_la_cifra(): void
    {
        $juan = $this->recepcionDe();
        $maria = $this->recepcionDe('maria');
        $this->muestreo(['porcentaje_cumple' => 80], [$juan->id, 40, 100], [$maria->id, 60, 60]);
        $this->muestreo(['porcentaje_cumple' => 100], [$juan->id, 10, 100]);
        // Los empacadores no entran en la comparación de productores.
        $this->muestreo(['tipo_evaluacion' => 'empacadores', 'porcentaje_cumple' => 10], [$juan->id, 5, 10]);

        $d = $this->calidad();

        $this->assertSame(3, $d['cifras']['muestreos']);
        $this->assertSame(115, $d['cifras']['muestras']);
        $this->assertEquals([
            ['id' => $this->productorSecundario->id, 'nombre' => 'María López', 'cumple' => 80, 'muestreos' => 1],
            ['id' => $this->productorPrincipal->id, 'nombre' => 'Juan Pérez', 'cumple' => 90, 'muestreos' => 2],
        ], $d['productores']);

        // Con filtro, el muestreo cuenta entero en el %, pero las muestras son las suyas.
        $f = $this->calidad(['productor_id' => $this->productorSecundario->id]);
        $this->assertEquals(['cumple' => 80, 'muestreos' => 1, 'muestras' => 60], $f['cifras']);
        $this->assertSame([$this->productorSecundario->id], array_column($f['productores'], 'id'));
        $this->assertSame(60, $f['lista'][0]['muestra']);
        $this->assertSame([], $f['empacadores']);
        $this->assertNull($f['sin_origen']);
    }

    public function test_muestreo_sin_muestras_no_truena(): void
    {
        $r = $this->recepcionDe('maria');
        // Sin muestras pero con la recepción evaluada; y uno sin nada.
        $this->muestreo(['evaluable_type' => $r->getMorphClass(), 'evaluable_id' => $r->id, 'tamano_muestra_total' => null]);
        $this->muestreo(['porcentaje_cumple' => null, 'tamano_muestra_total' => null]);

        $d = $this->calidad();
        $this->assertEquals(['cumple' => 90, 'muestreos' => 2, 'muestras' => null], $d['cifras']);
        $this->assertSame([null, null], array_column($d['lista'], 'muestra'));
        $this->assertSame([$this->productorSecundario->id], array_column($d['productores'], 'id'));

        $f = $this->calidad(['lote_id' => $this->lote->id]);
        $this->assertSame(1, $f['cifras']['muestreos']);
        $this->assertSame(['cantidad' => 1], $f['sin_origen']);

        CalidadEmpaque::query()->update(['porcentaje_cumple' => null]);
        $this->assertNull($this->calidad()['cifras']['cumple']);
    }

    public function test_empacadores_de_peor_a_mejor(): void
    {
        $empleado = Employee::create([
            'enterprise_id' => $this->enterprise->id, 'employee_number' => 'E1', 'qr_code' => 'QR-E1', 'hire_date' => '2026-01-01',
            'first_name' => 'Rosa', 'last_name' => 'Ruiz', 'status' => 'active',
        ]);
        $this->muestreo(
            ['tipo_evaluacion' => 'empacadores'],
            [null, 10, 90, ['empleado_id' => $empleado->id]],
            [null, 20, 70, ['empleado_id' => $empleado->id, 'empacador_nombre' => 'Rosita']],
            [null, 10, 60, ['empacador_nombre' => 'pedro soto']],
            [null, 30, 65, ['empacador_nombre' => 'Pedro Soto']],
            [null, 5, 99, ['empacador_nombre' => 'Luis']],
            [null, 7, null],
        );

        $d = $this->calidad();

        $this->assertEquals([
            ['nombre' => 'Pedro Soto', 'cumple' => 62.5, 'muestras' => 40],
            ['nombre' => 'Rosa Ruiz', 'cumple' => 80, 'muestras' => 30],
            ['nombre' => 'Luis', 'cumple' => 99, 'muestras' => 5],
            ['nombre' => 'Sin empacador', 'cumple' => null, 'muestras' => 7],
        ], $d['empacadores']);
        $this->assertSame($d['cifras']['muestras'], array_sum(array_column($d['empacadores'], 'muestras')));
        $this->assertSame([], $d['productores']);
    }
}
