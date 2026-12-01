<?php

$allowedOrigins = array_values(array_unique(array_filter(array_map(
    'trim',
    explode(',', (string) env('CORS_ALLOWED_ORIGINS', 'http://localhost:3000'))
))));

if (env('APP_ENV', 'production') === 'production') {
    if ($allowedOrigins === []) {
        throw new \RuntimeException(
            'CORS_ALLOWED_ORIGINS wajib diisi dengan exact HTTPS origins pada production.'
        );
    }

    foreach ($allowedOrigins as $origin) {
        $parts = parse_url($origin);
        $path = is_array($parts) ? ($parts['path'] ?? '') : '';

        if (
            $origin === '*'
            || str_contains($origin, '*')
            || $parts === false
            || ($parts['scheme'] ?? null) !== 'https'
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || !in_array($path, ['', '/'], true)
        ) {
            throw new \RuntimeException(
                'Setiap CORS_ALLOWED_ORIGINS production harus exact origin HTTPS tanpa wildcard, path, atau kredensial.'
            );
        }
    }
}

return [

    'paths' => [
        'api/*',
        'sanctum/csrf-cookie',
    ],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => $allowedOrigins,

    'allowed_origins_patterns' => [],

    'allowed_headers' => [
        'Accept',
        'Authorization',
        'Content-Type',
        'Origin',
        'X-Requested-With',
        'X-XSRF-TOKEN',
    ],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => true,

];