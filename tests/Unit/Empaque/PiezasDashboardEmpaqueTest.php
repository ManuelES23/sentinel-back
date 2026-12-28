<?php

namespace Tests\Unit\Empaque;

use App\Support\Empaque\EtiquetasEmpaque;
use App\Support\Empaque\ModoEmpaque;
use App\Support\Empaque\RepartoEnteros;
use PHPUnit\Framework\TestCase;

/** Piezas puras del dashboard de empaque: etiquetas, reparto y unidades. */
class PiezasDashboardEmpaqueTest extends TestCase
{
    public function test_el_calibre_se_normaliza(): void
    {
        self::assertSame('8×6', EtiquetasEmpaque::calibre(' 8 x 6 '));
        self::assertSame('8×6', EtiquetasEmpaque::calibre('8x6'));
        self::assertSame('18/22', EtiquetasEmpaque::calibre('Calibre 18/22'));
        self::assertSame('18/22', EtiquetasEmpaque::calibre('Calibre18/22'));
        self::assertSame('8', EtiquetasEmpaque::calibre('Calibre: 8'));
        self::assertSame('8', EtiquetasEmpaque::calibre('CALIBRE.8'));
        self::assertSame('Calibres mixtos', EtiquetasEmpaque::calibre('Calibres mixtos'));
        self::assertSame('Sin calibre', EtiquetasEmpaque::calibre('Calibre:'));
        self::assertSame('4 docenas', EtiquetasEmpaque::calibre('4 DOCENAS'));
        self::assertSame('Mini cobs', EtiquetasEmpaque::calibre('MINI  COBS'));
        self::assertSame('Sin calibre', EtiquetasEmpaque::calibre('  '));
        self::assertSame('Sin calibre', EtiquetasEmpaque::calibre(null));
    }

    public function test_los_calibres_se_ordenan_numeros_texto_y_sin_calibre(): void
    {
        self::assertSame(['4', '7', '7/3', '10', 'Mini cobs', 'Sin calibre'],
            EtiquetasEmpaque::ordenarCalibres(['Sin calibre', '10', 'Mini cobs', '7/3', '4', '7']));
    }

    public function test_la_presentacion_conserva_su_escritura_y_se_agrupa_sin_mayusculas(): void
    {
        self::assertSame('Caja RPC', EtiquetasEmpaque::presentacion('  Caja   RPC '));
        self::assertSame('Sin presentación', EtiquetasEmpaque::presentacion(null));
        self::assertSame(EtiquetasEmpaque::clave('Caja RPC'), EtiquetasEmpaque::clave('caja rpc'));
    }

    public function test_el_reparto_es_en_enteros_proporcionales(): void
    {
        self::assertSame([3, 2], RepartoEnteros::repartir(5, 50, [30, 20]));
    }

    public function test_solo_los_kilos_se_convierten_a_toneladas(): void
    {
        self::assertSame(1.5, ModoEmpaque::unidades(ModoEmpaque::KILOS, 1500));
        self::assertSame(1500.0, ModoEmpaque::unidades(ModoEmpaque::BINS, 1500));
        self::assertSame(1500.0, ModoEmpaque::unidades(ModoEmpaque::CAJAS_CAMPO, 1500));
    }
}
