<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        if (!app()->environment('production')) {
            return;
        }

        // Fail closed: production must never expose detailed debug responses.
        if ((bool) config('app.debug')) {
            throw new RuntimeException(
                'APP_DEBUG must be false when APP_ENV=production.'
            );
        }

        // Session cookies must remain confidential and browser-inaccessible.
        if (!(bool) config('session.secure')) {
            throw new RuntimeException(
                'SESSION_SECURE_COOKIE must be true when APP_ENV=production.'
            );
        }

        if (!(bool) config('session.http_only')) {
            throw new RuntimeException(
                'SESSION_HTTP_ONLY must be true when APP_ENV=production.'
            );
        }

        if (!(bool) config('session.encrypt')) {
            throw new RuntimeException(
                'SESSION_ENCRYPT must be true when APP_ENV=production.'
            );
        }

        if (!in_array(strtolower((string) config('session.same_site')), ['lax', 'strict'], true)) {
            throw new RuntimeException(
                'SESSION_SAME_SITE must be lax or strict for the supported same-site SPA deployment.'
            );
        }

        $applicationUrl = parse_url((string) config('app.url'));

        if (
            !is_array($applicationUrl) ||
            ($applicationUrl['scheme'] ?? null) !== 'https' ||
            empty($applicationUrl['host'])
        ) {
            throw new RuntimeException(
                'APP_URL must be an HTTPS URL when APP_ENV=production.'
            );
        }

        // Credentialed CORS must use exact HTTPS origins, never wildcard patterns.
        if ((array) config('cors.allowed_origins_patterns', []) !== []) {
            throw new RuntimeException(
                'CORS_ALLOWED_ORIGINS_PATTERNS must be empty in production; use exact origins.'
            );
        }

        foreach ((array) config('cors.allowed_origins', []) as $origin) {
            $parts = is_string($origin) ? parse_url($origin) : false;

            if (
                !is_array($parts) ||
                ($parts['scheme'] ?? null) !== 'https' ||
                empty($parts['host']) ||
                isset($parts['user']) ||
                isset($parts['pass']) ||
                isset($parts['query']) ||
                isset($parts['fragment']) ||
                (isset($parts['path']) && !in_array($parts['path'], ['', '/'], true))
            ) {
                throw new RuntimeException(
                    'Every CORS_ALLOWED_ORIGINS entry must be an exact HTTPS origin without credentials, paths, or query strings.'
                );
            }
        }

        // Sanctum must be configured for deployed SPA hosts, not local defaults.
        $statefulDomains = (array) config('sanctum.stateful', []);

        if ($statefulDomains === []) {
            throw new RuntimeException(
                'SANCTUM_STATEFUL_DOMAINS must contain the deployed SPA hostname in production.'
            );
        }

        foreach ($statefulDomains as $domain) {
            $domain = trim((string) $domain);
            $host = strtolower(trim((string) parse_url('http://' . $domain, PHP_URL_HOST), '[]'));

            if (
                $domain === '' ||
                in_array($host, ['localhost', '127.0.0.1', '::1'], true)
            ) {
                throw new RuntimeException(
                    'SANCTUM_STATEFUL_DOMAINS must not contain empty or local development hosts in production.'
                );
            }
        }
    }
}
