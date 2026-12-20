<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
        'model' => env('OPENAI_MODEL', 'gpt-4o'),
    ],

    'face_recognition' => [
        'url' => env('FACE_RECOGNITION_URL', 'http://127.0.0.1:7601'),
        'token' => env('FACE_RECOGNITION_TOKEN'),
        'timeout' => env('FACE_RECOGNITION_TIMEOUT', 15),
    ],

    'microsoft' => [
        'client_id' => env('MICROSOFT_CLIENT_ID'),
        'client_secret' => env('MICROSOFT_CLIENT_SECRET'),
        'redirect' => env('MICROSOFT_REDIRECT_URI'),
        // URL base del frontend a donde el callback redirige de vuelta tras
        // el consentimiento de Microsoft (ver OutlookIntegracionController).
        'frontend_url' => env('FRONTEND_URL', env('APP_URL')),
    ],

    // App de Entra solo para el correo del sistema (Microsoft Graph, client credentials).
    // No es la app de Outlook del CRM (`microsoft`).
    'microsoft_mail' => [
        'tenant_id' => env('MAIL_GRAPH_TENANT_ID'),
        'client_id' => env('MAIL_GRAPH_CLIENT_ID'),
        'client_secret' => env('MAIL_GRAPH_CLIENT_SECRET'),
    ],

    'dialpad' => [
        'api_key' => env('CRM_DIALPAD_API_KEY'),
        'base_url' => env('CRM_DIALPAD_BASE_URL', 'https://dialpad.com/api/v2'),
    ],

];
