<?php

$environment = env('APP_ENV', 'production');
$debug = (bool) env('APP_DEBUG', false);
$appUrl = trim((string) env('APP_URL', 'http://localhost'));

if ($environment === 'production' && $debug) {
    throw new \RuntimeException('APP_DEBUG must be false in production.');
}

if ($environment === 'production') {
    $parts = parse_url($appUrl);
    $host = is_array($parts)
        ? strtolower(rtrim((string) ($parts['host'] ?? ''), '.'))
        : '';
    $normalizedHost = trim($host, '[]');
    $isIpAddress = $normalizedHost !== ''
        && filter_var($normalizedHost, FILTER_VALIDATE_IP) !== false;
    $isPublicIpAddress = $isIpAddress
        && filter_var(
            $normalizedHost,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    $isDnsHost = !$isIpAddress && (bool) preg_match(
        '/\\A(?=.{1,253}\\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))+\\z/i',
        $normalizedHost
    );
    $isLocalHost = in_array(
        $normalizedHost,
        ['localhost', '127.0.0.1', '::1'],
        true
    ) || str_ends_with($normalizedHost, '.localhost')
        || str_ends_with($normalizedHost, '.local')
        || str_ends_with($normalizedHost, '.test');

    if (
        !is_array($parts)
        || (!$isDnsHost && !$isPublicIpAddress)
        || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
        || $host === ''
        || isset($parts['user'])
        || isset($parts['pass'])
        || !in_array($parts['path'] ?? '', ['', '/'], true)
        || isset($parts['query'])
        || isset($parts['fragment'])
        || (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535))
        || $isLocalHost
    ) {
        throw new \RuntimeException(
            'APP_URL must be a canonical public HTTPS application URL in production.'
        );
    }
}

return [

    /*
    |--------------------------------------------------------------------------
    | Application Name
    |--------------------------------------------------------------------------
    |
    | This value is the name of your application, which will be used when the
    | framework needs to place the application's name in a notification or
    | other UI elements where an application name needs to be displayed.
    |
    */

    'name' => env('APP_NAME', 'Laravel'),

    /*
    |--------------------------------------------------------------------------
    | Application Environment
    |--------------------------------------------------------------------------
    |
    | This value determines the "environment" your application is currently
    | running in. This may determine how you prefer to configure various
    | services the application utilizes. Set this in your ".env" file.
    |
    */

    'env' => env('APP_ENV', 'production'),

    /*
    |--------------------------------------------------------------------------
    | Application Debug Mode
    |--------------------------------------------------------------------------
    |
    | When your application is in debug mode, detailed error messages with
    | stack traces will be shown on every error that occurs within your
    | application. If disabled, a simple generic error page is shown.
    |
    */

    'debug' => (bool) env('APP_DEBUG', false),

    /*
    |--------------------------------------------------------------------------
    | Application URL
    |--------------------------------------------------------------------------
    |
    | This URL is used by the console to properly generate URLs when using
    | the Artisan command line tool. You should set this to the root of
    | the application so that it's available within Artisan commands.
    |
    */

    'url' => $appUrl,

    /*
    |--------------------------------------------------------------------------
    | Application Timezone
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default timezone for your application, which
    | will be used by the PHP date and date-time functions. The timezone
    | is set to "UTC" by default as it is suitable for most use cases.
    |
    */

    'timezone' => 'Asia/Jakarta',

    /*
    |--------------------------------------------------------------------------
    | Application Locale Configuration
    |--------------------------------------------------------------------------
    |
    | The application locale determines the default locale that will be used
    | by Laravel's translation / localization methods. This option can be
    | set to any locale for which you plan to have translation strings.
    |
    */

    'locale' => env('APP_LOCALE', 'id'),

    'fallback_locale' => env('APP_FALLBACK_LOCALE', 'en'),

    'faker_locale' => env('APP_FAKER_LOCALE', 'en_US'),

    /*
    |--------------------------------------------------------------------------
    | Encryption Key
    |--------------------------------------------------------------------------
    |
    | This key is utilized by Laravel's encryption services and should be set
    | to a random, 32 character string to ensure that all encrypted values
    | are secure. You should do this prior to deploying the application.
    |
    */

    'cipher' => 'AES-256-CBC',

    'key' => env('APP_KEY'),

    'previous_keys' => [
        ...array_filter(
            explode(',', (string) env('APP_PREVIOUS_KEYS', ''))
        ),
    ],

    /*
    |--------------------------------------------------------------------------
    | Maintenance Mode Driver
    |--------------------------------------------------------------------------
    |
    | These configuration options determine the driver used to determine and
    | manage Laravel's "maintenance mode" status. The "cache" driver will
    | allow maintenance mode to be controlled across multiple machines.
    |
    | Supported drivers: "file", "cache", "array"
    |
    */

    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => env('APP_MAINTENANCE_STORE', 'database'),
    ],

];
