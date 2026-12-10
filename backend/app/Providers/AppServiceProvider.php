<?php

namespace App\Providers;

use Illuminate\Encryption\Encrypter;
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

        if (trim((string) config('app.key')) === '') {
            throw new RuntimeException(
                'APP_KEY must be configured when APP_ENV=production.'
            );
        }

        $encryptionKey = (string) config('app.key');

        if (str_starts_with($encryptionKey, 'base64:')) {
            $encryptionKey = base64_decode(substr($encryptionKey, 7), true);
        }

        if (
            !is_string($encryptionKey) ||
            !Encrypter::supported($encryptionKey, (string) config('app.cipher'))
        ) {
            throw new RuntimeException(
                'APP_KEY must be a valid key for APP_CIPHER when APP_ENV=production.'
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
            empty($applicationUrl['host']) ||
            isset($applicationUrl['user']) ||
            isset($applicationUrl['pass']) ||
            isset($applicationUrl['query']) ||
            isset($applicationUrl['fragment']) ||
            (isset($applicationUrl['path']) && !in_array($applicationUrl['path'], ['', '/'], true))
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

        $corsOriginKeys = [];

        foreach ((array) config('cors.allowed_origins', []) as $origin) {
            $parts = is_string($origin) ? parse_url($origin) : false;

            if (
                !is_array($parts) ||
                ($parts['scheme'] ?? null) !== 'https' ||
                empty($parts['host']) ||
                str_contains($origin, '*') ||
                isset($parts['user']) ||
                isset($parts['pass']) ||
                isset($parts['query']) ||
                isset($parts['fragment']) ||
                isset($parts['path'])
            ) {
                throw new RuntimeException(
                    'Every CORS_ALLOWED_ORIGINS entry must be an exact HTTPS origin without credentials, paths, or query strings.'
                );
            }

            $corsOriginKeys[] = strtolower($parts['host']) . ':' . ($parts['port'] ?? 443);
        }

        // Sanctum must be configured for deployed SPA hosts, not local defaults.
        $statefulDomains = (array) config('sanctum.stateful', []);

        if ($statefulDomains === []) {
            throw new RuntimeException(
                'SANCTUM_STATEFUL_DOMAINS must contain the deployed SPA hostname in production.'
            );
        }

        $applicationHost = strtolower((string) $applicationUrl['host']);
        $applicationOriginKey = $applicationHost . ':' . ($applicationUrl['port'] ?? 443);
        $statefulHosts = [];

        foreach ($statefulDomains as $domain) {
            $domain = trim((string) $domain);
            $domainParts = $domain !== '' ? parse_url('http://' . $domain) : false;
            $host = is_array($domainParts)
                ? strtolower(trim((string) ($domainParts['host'] ?? ''), '[]'))
                : '';

            if (
                !is_array($domainParts) ||
                $host === '' ||
                str_contains($domain, '*') ||
                isset($domainParts['user']) ||
                isset($domainParts['pass']) ||
                isset($domainParts['query']) ||
                isset($domainParts['fragment']) ||
                isset($domainParts['path']) ||
                in_array($host, ['localhost', '127.0.0.1', '::1'], true)
            ) {
                throw new RuntimeException(
                    'SANCTUM_STATEFUL_DOMAINS must not contain empty or local development hosts in production.'
                );
            }

            $statefulHosts[] = $host;
            $statefulOriginKey = $host . ':' . ($domainParts['port'] ?? 443);

            if (
                $statefulOriginKey !== $applicationOriginKey &&
                !in_array($statefulOriginKey, $corsOriginKeys, true)
            ) {
                throw new RuntimeException(
                    'Every cross-origin SANCTUM_STATEFUL_DOMAINS host must have a matching exact CORS_ALLOWED_ORIGINS entry.'
                );
            }
        }

        // A host-only cookie works for same-host deployments. When the SPA and
        // API use different subdomains, their cookies must share a parent domain.
        $sessionDomain = strtolower(ltrim(trim((string) config('session.domain')), '.'));
        $crossSubdomainStatefulHost = array_filter(
            $statefulHosts,
            fn (string $host): bool => $host !== $applicationHost
        );

        if ($crossSubdomainStatefulHost !== []) {
            $matchesSessionDomain = static fn (string $host): bool =>
                $sessionDomain !== '' &&
                ($host === $sessionDomain || str_ends_with($host, '.' . $sessionDomain));

            $invalidSessionDomain = !$matchesSessionDomain($applicationHost);

            foreach ($crossSubdomainStatefulHost as $host) {
                if (!$matchesSessionDomain($host)) {
                    $invalidSessionDomain = true;
                    break;
                }
            }

            if ($invalidSessionDomain) {
                throw new RuntimeException(
                    'SESSION_DOMAIN must be the shared parent domain for cross-subdomain SPA authentication.'
                );
            }
        } elseif ($sessionDomain !== '') {
            throw new RuntimeException(
                'SESSION_DOMAIN must be empty for same-host SPA deployments; use a host-only cookie.'
            );
        }
    }
}
