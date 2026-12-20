<?php

return [
    // Categoría de activos fijos que agrupa la maquinaria que recibe combustible.
    'categoria_maquinaria' => env('COMBUSTIBLE_CATEGORIA_MAQUINARIA', 'Maquinaria y equipos'),

    // Subcategoría de activos fijos que identifica a los tanques de combustible.
    'subcategoria_tanque' => env('COMBUSTIBLE_SUBCATEGORIA_TANQUE', 'Tanque de combustible'),

    // Sincronización con el dispensador (Triton). Apagada por omisión; el token nunca se registra.
    'dispensador' => [
        'url' => env('DISPENSADOR_API_URL'),
        'token' => env('DISPENSADOR_API_TOKEN'),
        // id de `combustible_tanques` del tanque que alimenta el dispensador.
        'tanque_id' => env('DISPENSADOR_TANQUE_ID'),
        'habilitado' => filter_var(env('DISPENSADOR_SYNC_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        // Días que se retrocede desde la última carga sincronizada para no perder cargas tardías.
        'margen_dias' => (int) env('DISPENSADOR_MARGEN_DIAS', 2),
        // Días que se piden la primera vez (sin cargas sincronizadas).
        'dias_iniciales' => (int) env('DISPENSADOR_DIAS_INICIALES', 7),
        // Usuario (id de users) al que se atribuyen las cargas de las corridas programadas: el costeo agrícola
        // exige un usuario. Sin uno válido la corrida termina en error sin leer el dispensador.
        'usuario_id' => env('DISPENSADOR_USUARIO_ID'),
        // Tamaño máximo de cada consulta al dispensador, en días.
        'ventana_dias' => (int) env('DISPENSADOR_VENTANA_DIAS', 7),
        // Espera entre reintentos de la consulta, en milisegundos.
        'reintento_ms' => (int) env('DISPENSADOR_REINTENTO_MS', 2000),
    ],

    // Importación del historial del sistema viejo (SQL Server, solo lectura).
    'legacy' => [
        'conexion' => 'legacy_sqlsrv',
        'empresa' => env('COMBUSTIBLE_LEGACY_EMPRESA', 'splendidfarms'),
    ],
];
