<?php

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Laravel\Sanctum\Http\Middleware\AuthenticateSession;
use Laravel\Sanctum\Sanctum;

$defaultStatefulDomains = sprintf(
    '%s%s',
    'localhost,localhost:3000,127.0.0.1,127.0.0.1:8000,::1',
    Sanctum::currentApplicationUrlWithPort(),
);

$statefulDomains = array_values(array_filter(array_map(
    'trim',
    explode(',', (string) env('SANCTUM_STATEFUL_DOMAINS', $defaultStatefulDomains))
)));

if (config('app.env') === 'production') {
    if (trim((string) env('SANCTUM_STATEFUL_DOMAINS', '')) === '' || $statefulDomains === []) {
        throw new \RuntimeException(
            'SANCTUM_STATEFUL_DOMAINS must explicitly list trusted SPA hosts in production.'
        );
    }

    foreach ($statefulDomains as $domain) {
        $parts = parse_url('http://'.$domain);
        $host = strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));
        $normalizedHost = trim($host, '[]');
        $isIpAddress = $normalizedHost !== ''
            && filter_var($normalizedHost, FILTER_VALIDATE_IP) !== false;
        $isDnsHost = (bool) preg_match(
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
            || (!$isIpAddress && !$isDnsHost)
            || $host === ''
            || preg_match('/[\s\/@?#]/', $domain)
            || str_contains($domain, '://')
            || isset($parts['user'])
            || isset($parts['pass'])
            || ($parts['path'] ?? '') !== ''
            || isset($parts['query'])
            || isset($parts['fragment'])
            || (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535))
            || $isLocalHost
        ) {
            throw new \RuntimeException(
                'Production SANCTUM_STATEFUL_DOMAINS must contain exact host[:port] entries and no local development hosts.'
            );
        }
    }
}

return [

    /*
    |--------------------------------------------------------------------------
    | Stateful Domains
    |--------------------------------------------------------------------------
    |
    | Requests from the following domains / hosts will receive stateful API
    | authentication cookies. Typically, these should include your local
    | and production domains which access your API via a frontend SPA.
    |
    */

    'stateful' => $statefulDomains,

    /*
    |--------------------------------------------------------------------------
    | Sanctum Guards
    |--------------------------------------------------------------------------
    |
    | This array contains the authentication guards that will be checked when
    | Sanctum is trying to authenticate a request. If none of these guards
    | are able to authenticate the request, Sanctum will use the bearer
    | token that's present on an incoming request for authentication.
    |
    */

    'guard' => ['web'],

    /*
    |--------------------------------------------------------------------------
    | Expiration Minutes
    |--------------------------------------------------------------------------
    |
    | This value controls the number of minutes until an issued token will be
    | considered expired. This will override any values set in the token's
    | "expires_at" attribute, but first-party sessions are not affected.
    |
    */

    'expiration' => (int) env('SANCTUM_TOKEN_EXPIRATION', 480),

    /*
    |--------------------------------------------------------------------------
    | Token Prefix
    |--------------------------------------------------------------------------
    |
    | Sanctum can prefix new tokens in order to take advantage of numerous
    | security scanning initiatives maintained by open source platforms
    | that notify developers if they commit tokens into repositories.
    |
    | See: https://docs.github.com/en/code-security/secret-scanning/about-secret-scanning
    |
    */

    'token_prefix' => env('SANCTUM_TOKEN_PREFIX', ''),

    /*
    |--------------------------------------------------------------------------
    | Sanctum Middleware
    |--------------------------------------------------------------------------
    |
    | When authenticating your first-party SPA with Sanctum you may need to
    | customize some of the middleware Sanctum uses while processing the
    | request. You may change the middleware listed below as required.
    |
    */

    'middleware' => [
        'authenticate_session' => AuthenticateSession::class,
        'encrypt_cookies' => EncryptCookies::class,
        'validate_csrf_token' => ValidateCsrfToken::class,
    ],

];
