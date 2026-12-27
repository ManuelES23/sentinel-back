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
];
