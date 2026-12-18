<?php

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
    'allowed_origins' => array_values(array_unique(array_merge(array_filter(array_map(
        'trim',
        explode(',', (string) env('CORS_ALLOWED_ORIGINS', 'http://localhost:5173'))
    )), ['https://localhost', 'http://tauri.localhost', 'https://tauri.localhost']))),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Accept', 'Authorization', 'Content-Type', 'If-None-Match', 'Origin', 'X-Requested-With', 'X-Hub-Signature-256'],
    'exposed_headers' => ['Authorization', 'ETag'],
    'max_age' => 86400,
    'supports_credentials' => false,
];
