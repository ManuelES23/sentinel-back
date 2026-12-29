<?php

/*
 * ABCSoft: el sistema administrativo (SQL Server) donde se factura y se cobra. SENTINEL solo lo lee.
 * La conexión usa las variables LEGACY_DB_* del .env (ver config/database.php, conexión `abcsoft`).
 */
return [
    'conexion' => 'abcsoft',

    // Slug de la empresa en SENTINEL → IDEMPRESA en ABCSoft. Una empresa que no esté aquí no puede leer nada.
    'empresas' => [
        'canagro' => 2,
        'canes-agro' => 2,
    ],

    // IDEMPRESA → clientes de ABCSoft que son empresas del grupo (Splendid Farms y Splendid by Porvenir). Cuentan en la venta,
    // pero se pueden quitar de la pantalla.
    'grupo' => [
        2 => [34, 81],
    ],

    // IDEMPRESA → claves de «productos» que no son mercancía y no salen en el inventario.
    'fuera_de_inventario' => [
        2 => ['NOTACREDITO'],
    ],

    // IDEMPRESA → qué comisión paga cada factura, en % de su utilidad. Cambiarlo aquí recalcula también los meses anteriores.
    'comisiones' => [
        2 => [
            // [hasta cuántos días después del vencimiento, %]; null = más que el anterior.
            'tramos' => [[0, 8], [15, 7], [45, 6], [null, 3]],
            // Empresas del grupo (arriba): siempre lo mismo, se paguen cuando se paguen.
            'grupo' => 4,
            // Vendedores de ABCSoft que no comisionan.
            'sin_comision' => [3],
            // Solo facturas a crédito (PPD). Excluidos: Agrícola Daniella, Agrícola Papapo y las dos de Splendid.
            'cobranza' => ['tiempo' => 1, 'vencida' => 0.5, 'excluidos' => [2, 4, 34, 81]],
        ],
    ],
];
