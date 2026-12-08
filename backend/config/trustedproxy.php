<?php

$rawTrustedProxies = trim((string) env('TRUSTED_PROXIES', ''));

$trustedProxies = $rawTrustedProxies === ''
    ? []
    : array_values(array_unique(array_filter(array_map(
        'trim',
        explode(',', $rawTrustedProxies)
    ), static fn (string $value): bool => $value !== '')));

if (in_array('*', $trustedProxies, true) || in_array('**', $trustedProxies, true)) {
    throw new \RuntimeException(
        'TRUSTED_PROXIES must be an explicit IP/CIDR allowlist; wildcard trust is prohibited.'
    );
}

foreach ($trustedProxies as $trustedProxy) {
    $parts = explode('/', $trustedProxy);

    if (count($parts) > 2 || $parts[0] === '') {
        throw new \RuntimeException(
            'TRUSTED_PROXIES entries must be exact IP addresses or IP/CIDR ranges.'
        );
    }

    $ipAddress = $parts[0];
    $isIpv4 = filter_var($ipAddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
    $isIpv6 = filter_var($ipAddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;

    if (!$isIpv4 && !$isIpv6) {
        throw new \RuntimeException(
            'TRUSTED_PROXIES entries must contain valid IPv4 or IPv6 addresses.'
        );
    }

    if (isset($parts[1])) {
        $prefix = filter_var($parts[1], FILTER_VALIDATE_INT);
        $maximumPrefix = $isIpv4 ? 32 : 128;

        if (
            $prefix === false
            || $prefix < 1
            || $prefix > $maximumPrefix
        ) {
            throw new \RuntimeException(
                'TRUSTED_PROXIES CIDR prefixes must be between 1 and the address family maximum.'
            );
        }
    }
}

return [
    /*
     * Empty means no forwarded headers are trusted. When running behind a
     * reverse proxy, set exact proxy IPs or the smallest known CIDR ranges.
     * Never use "*" or trust arbitrary public client networks.
     */
    'proxies' => $trustedProxies,
];
