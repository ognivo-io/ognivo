<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Allow Private / Loopback Webhook Endpoints
    |--------------------------------------------------------------------------
    |
    | Defaults to true for effortless setup with self-hosted or LAN/Docker
    | billing systems (FOSSBilling, WHMCS). Set WEBHOOK_ALLOW_PRIVATE_ENDPOINTS=false
    | in hardened production environments to require HTTPS and block SSRF to
    | loopback, link-local, and RFC 1918 / RFC 4193 private addresses.
    |
    */
    'allow_private_endpoints' => (bool) env('WEBHOOK_ALLOW_PRIVATE_ENDPOINTS', true),

    /*
    |--------------------------------------------------------------------------
    | Webhook HTTP Delivery Timeout
    |--------------------------------------------------------------------------
    */
    'timeout_seconds' => (int) env('WEBHOOK_TIMEOUT_SECONDS', 10),
];
