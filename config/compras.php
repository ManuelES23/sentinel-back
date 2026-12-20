<?php

return [
    // Base del front para armar los enlaces públicos que se mandan a proveedores (/cotizar/{token}).
    'frontend_url' => env('FRONTEND_URL', env('APP_URL', 'http://localhost')),
];
