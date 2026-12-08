<?php

$allowedOrigins = array_values(array_filter(array_map(
    'trim',
    explode(',', env('CORS_ALLOWED_ORIGINS', 'http://localhost:3000'))
)));

if (in_array('*', $allowedOrigins, true)) {
    throw new \RuntimeException(
        'CORS_ALLOWED_ORIGINS must use explicit origins when credentials are enabled.'
    );
}

if (config('app.env') === 'production') {
    if ($allowedOrigins === []) {
        throw new \RuntimeException(
            'CORS_ALLOWED_ORIGINS must contain explicit HTTPS origins in production.'
        );
    }

    foreach ($allowedOrigins as $origin) {
        $parts = parse_url($origin);

        $host = is_array($parts)
            ? strtolower(trim((string) ($parts['host'] ?? ''), '[] .'))
            : '';
        $isIpAddress = $host !== ''
            && filter_var($host, FILTER_VALIDATE_IP) !== false;
        $isDnsHost = !$isIpAddress && (bool) preg_match(
            '/\\A(?=.{1,253}\\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))+\\z/i',
            $host
        );
        $isLocalHost = in_array(
            $host,
            ['localhost', '127.0.0.1', '::1'],
            true
        ) || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.test');

        if (
            !is_array($parts)
            || !$isDnsHost
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || !in_array($parts['path'] ?? '', ['', '/'], true)
            || (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535))
            || $isLocalHost
        ) {
            throw new \RuntimeException(
                'Production CORS origins must be exact public HTTPS origins without paths, credentials, queries, or fragments.'
            );
        }
    }
}

return [

    'paths' => [
        'api/*',
        'sanctum/csrf-cookie',
    ],

    'allowed_methods' => ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => $allowedOrigins,

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['Accept', 'Content-Type', 'X-XSRF-TOKEN'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => true,

];