<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Allow Private / Loopback Webhook Endpoints
    |--------------------------------------------------------------------------
    |
    | Defaults to false so production deployments enforce HTTPS and block SSRF
    | to loopback, link-local, metadata, and RFC 1918 / RFC 4193 private ranges.
    | Prefer configuring `allowed_private_hosts` for specific LAN/Docker billing
    | receivers instead of enabling this global override.
    |
    */
    'allow_private_endpoints' => filter_var(env('WEBHOOK_ALLOW_PRIVATE_ENDPOINTS', false), FILTER_VALIDATE_BOOLEAN),

    /*
    |--------------------------------------------------------------------------
    | Allowed Private Webhook Hosts / CIDRs
    |--------------------------------------------------------------------------
    |
    | Optional comma-separated allowlist of exact hostnames, IP literals, or
    | IPv4/IPv6 CIDR blocks permitted to target private/LAN webhook endpoints
    | while `allow_private_endpoints` remains false.
    |
    */
    'allowed_private_hosts' => array_values(array_filter(
        array_map('trim', explode(',', (string) env('WEBHOOK_ALLOWED_PRIVATE_HOSTS', ''))),
        static fn (string $entry): bool => $entry !== '',
    )),

    /*
    |--------------------------------------------------------------------------
    | Webhook HTTP Delivery Timeout
    |--------------------------------------------------------------------------
    */
    'timeout_seconds' => (int) env('WEBHOOK_TIMEOUT_SECONDS', 10),
];
