<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {

        // Add defensive response headers to API and application responses.
        $middleware->append(\App\Http\Middleware\ApplySecurityHeaders::class);

        // Restrict production Host headers to the canonical APP_URL host.
        // This prevents untrusted Host values from influencing generated URLs.
        if (env('APP_ENV', 'production') === 'production') {
            $middleware->trustHosts(subdomains: false);
        }

        // Trust forwarded headers only from explicitly configured proxy IPs/CIDRs.
        // An empty list keeps forwarded client-controlled headers untrusted.
        $rawTrustedProxies = trim((string) env('TRUSTED_PROXIES', ''));
        $trustedProxies = $rawTrustedProxies === ''
            ? []
            : array_values(array_unique(array_filter(array_map(
                'trim',
                explode(',', $rawTrustedProxies)
            ))));

        if ($trustedProxies !== []) {
            $middleware->trustProxies(
                at: $trustedProxies,
                headers: Request::HEADER_X_FORWARDED_FOR
                    | Request::HEADER_X_FORWARDED_HOST
                    | Request::HEADER_X_FORWARDED_PORT
                    | Request::HEADER_X_FORWARDED_PROTO
            );
        }

        // Aktifkan autentikasi SPA menggunakan Sanctum.
        $middleware->statefulApi();

        // Middleware alias untuk role dan permission.
        $middleware->alias([
            'role' => \App\Http\Middleware\EnsureUserHasRole::class,
            'permission' => \App\Http\Middleware\EnsureUserHasPermission::class,
        ]);

        // API tidak diarahkan ke halaman login web.
        $middleware->redirectGuestsTo(function (Request $request) {
            return null;
        });
    })
    ->withExceptions(function (Exceptions $exceptions): void {

        // Pastikan respons API menggunakan format JSON.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*')
                || $request->expectsJson(),
        );

    })
    ->create();