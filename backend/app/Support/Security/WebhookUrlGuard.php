<?php

declare(strict_types=1);

namespace App\Support\Security;

/**
 * Validates outbound webhook URLs against scheme and SSRF private-network restrictions.
 */
final class WebhookUrlGuard
{
    /**
     * Validate a webhook URL, returning null when allowed or a human-readable error reason.
     */
    public static function validate(string $url): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return 'The webhook URL is malformed.';
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        if ($host === '') {
            return 'The webhook URL must include a valid host.';
        }

        $allowPrivate = (bool) config('webhooks.allow_private_endpoints', false);
        $allowedSchemes = (app()->isProduction() && ! $allowPrivate) ? ['https'] : ['http', 'https'];

        if (! in_array($scheme, $allowedSchemes, true)) {
            return app()->isProduction() && ! $allowPrivate
                ? 'Webhook endpoints must use HTTPS in production.'
                : 'Webhook endpoints must use HTTP or HTTPS.';
        }

        if (! $allowPrivate && self::isPrivateOrLoopback($host)) {
            return 'Webhook endpoints cannot target loopback, link-local, or private network addresses.';
        }

        return null;
    }

    /**
     * Determine whether the given webhook URL is permitted for registration and delivery.
     */
    public static function isAllowed(string $url): bool
    {
        return self::validate($url) === null;
    }

    /**
     * Check whether a hostname or IP literal resolves to a private, loopback, or reserved address.
     */
    public static function isPrivateOrLoopback(string $host): bool
    {
        $trimmed = trim($host, '[]');

        if (filter_var($trimmed, FILTER_VALIDATE_IP) !== false) {
            return filter_var($trimmed, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        }

        $lower = strtolower($trimmed);
        if (
            $lower === 'localhost'
            || str_ends_with($lower, '.localhost')
            || str_ends_with($lower, '.local')
            || str_ends_with($lower, '.internal')
        ) {
            return true;
        }

        $resolvedIpv4s = @gethostbynamel($trimmed);
        if (is_array($resolvedIpv4s)) {
            foreach ($resolvedIpv4s as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                    return true;
                }
            }
        }

        $dnsAaaa = @dns_get_record($trimmed, DNS_AAAA);
        if (is_array($dnsAaaa)) {
            foreach ($dnsAaaa as $record) {
                if (
                    isset($record['ipv6'])
                    && is_string($record['ipv6'])
                    && filter_var($record['ipv6'], FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
                ) {
                    return true;
                }
            }
        }

        return false;
    }
}
