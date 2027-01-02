<?php

declare(strict_types=1);

namespace App\Support\Security;

use Closure;

/**
 * Validates outbound webhook URLs against scheme, private-network SSRF, and DNS rebinding attacks.
 */
final class WebhookUrlGuard
{
    /**
     * Optional DNS resolver override for deterministic testing.
     *
     * @var (Closure(string): list<string>)|null
     */
    private static ?Closure $dnsResolver = null;

    /**
     * Override DNS resolution for testing or custom resolvers. Pass null to restore system DNS.
     *
     * @param  (Closure(string): list<string>)|null  $resolver
     */
    public static function resolveUsing(?Closure $resolver): void
    {
        self::$dnsResolver = $resolver;
    }

    /**
     * Validate a webhook URL for registration/update, returning null when allowed or an error message.
     */
    public static function validate(string $url): ?string
    {
        $result = self::inspect($url, requireResolved: false);

        return $result['ok'] ? null : $result['error'];
    }

    /**
     * Determine whether the given webhook URL is permitted for registration and delivery.
     */
    public static function isAllowed(string $url): bool
    {
        return self::validate($url) === null;
    }

    /**
     * Validate a webhook URL at delivery time and return the pinned IP addresses for connection.
     *
     * @return array{ok: bool, host: string, port: int, ips: list<string>, error: string}
     */
    public static function resolveForDelivery(string $url): array
    {
        return self::inspect($url, requireResolved: true);
    }

    /**
     * Classify whether an allowed URL targets a private/non-public destination and which rule permits it.
     *
     * @return 'global_flag'|'private_allowlist'|null
     */
    public static function classifyPrivateAccess(string $url): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return null;
        }

        $host = self::normalizeHost($parts['host'] ?? '');
        if ($host === '') {
            return null;
        }

        $resolvedIps = self::resolveHostIps($host);
        if (! self::targetsPrivateNetwork($host, $resolvedIps)) {
            return null;
        }

        if (self::isAllowlistedPrivateTarget($host, $resolvedIps)) {
            return 'private_allowlist';
        }

        if (self::allowPrivateEndpoints()) {
            return 'global_flag';
        }

        return null;
    }

    /**
     * Check whether a hostname or IP literal resolves to a private, loopback, link-local, or reserved address.
     */
    public static function isPrivateOrLoopback(string $host): bool
    {
        $normalized = self::normalizeHost($host);
        if ($normalized === '') {
            return true;
        }

        $resolvedIps = self::resolveHostIps($normalized);

        return self::targetsPrivateNetwork($normalized, $resolvedIps);
    }

    /**
     * Check whether a single IPv4 or IPv6 literal belongs to a disallowed special-use or private range.
     */
    public static function isDisallowedIp(string $ip): bool
    {
        return IpRangeMatcher::isDisallowedIp($ip);
    }

    /**
     * Validate an entry in WEBHOOK_ALLOWED_PRIVATE_HOSTS (exact hostname, IP literal, or CIDR block).
     */
    public static function isValidAllowlistEntry(string $entry): bool
    {
        return IpRangeMatcher::isValidAllowlistEntry($entry);
    }

    /**
     * Perform URL validation and optional strict DNS resolution.
     *
     * @return array{ok: bool, host: string, port: int, ips: list<string>, error: string}
     */
    private static function inspect(string $url, bool $requireResolved): array
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return self::failure('The webhook URL is malformed.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return self::failure('Webhook URLs must not contain embedded credentials.');
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        $host = self::normalizeHost($parts['host'] ?? '');
        if ($host === '') {
            return self::failure('The webhook URL must include a valid host.');
        }

        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        $allowPrivate = self::allowPrivateEndpoints();
        $hasAllowlist = self::allowedPrivateHosts() !== [];

        if (! $allowPrivate && ! $hasAllowlist && self::isReservedHostname($host)) {
            $allowedSchemes = app()->isProduction() ? ['https'] : ['http', 'https'];
            if (! in_array($scheme, $allowedSchemes, true)) {
                return self::failure(
                    app()->isProduction()
                        ? 'Webhook endpoints must use HTTPS in production.'
                        : 'Webhook endpoints must use HTTP or HTTPS.',
                );
            }

            return self::failure('Webhook endpoints cannot target loopback, link-local, or private network addresses.');
        }

        $resolvedIps = self::resolveHostIps($host);
        $isAllowlisted = self::isAllowlistedPrivateTarget($host, $resolvedIps);
        $permitPrivate = $allowPrivate || $isAllowlisted;

        $allowedSchemes = (app()->isProduction() && ! $permitPrivate) ? ['https'] : ['http', 'https'];
        if (! in_array($scheme, $allowedSchemes, true)) {
            return self::failure(
                app()->isProduction() && ! $permitPrivate
                    ? 'Webhook endpoints must use HTTPS in production.'
                    : 'Webhook endpoints must use HTTP or HTTPS.',
            );
        }

        if (! $permitPrivate) {
            if (self::targetsPrivateNetwork($host, $resolvedIps)) {
                return self::failure('Webhook endpoints cannot target loopback, link-local, or private network addresses.');
            }

            if ($requireResolved && $resolvedIps === []) {
                return self::failure('Webhook endpoint hostname could not be resolved to a valid public IP address.');
            }
        }

        return [
            'ok' => true,
            'host' => $host,
            'port' => $port,
            'ips' => $resolvedIps,
            'error' => '',
        ];
    }

    /**
     * Build a consistent failure result for webhook URL inspection.
     *
     * @return array{ok: bool, host: string, port: int, ips: list<string>, error: string}
     */
    private static function failure(string $error): array
    {
        return [
            'ok' => false,
            'host' => '',
            'port' => 0,
            'ips' => [],
            'error' => $error,
        ];
    }

    /**
     * Check whether the normalized host or any of its resolved IPs targets a private/reserved network.
     *
     * @param  list<string>  $resolvedIps
     */
    private static function targetsPrivateNetwork(string $normalizedHost, array $resolvedIps): bool
    {
        if (filter_var($normalizedHost, FILTER_VALIDATE_IP) !== false) {
            return self::isDisallowedIp($normalizedHost);
        }

        if (self::isReservedHostname($normalizedHost)) {
            return true;
        }

        foreach ($resolvedIps as $ip) {
            if (self::isDisallowedIp($ip)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check whether a normalized host or all of its resolved IPs are explicitly allowlisted for private access.
     *
     * @param  list<string>  $resolvedIps
     */
    private static function isAllowlistedPrivateTarget(string $normalizedHost, array $resolvedIps): bool
    {
        return IpRangeMatcher::matchesAllowlist($normalizedHost, $resolvedIps, self::allowedPrivateHosts());
    }

    /**
     * Resolve a normalized hostname or IP literal into a deduplicated list of IP strings.
     *
     * @return list<string>
     */
    private static function resolveHostIps(string $normalizedHost): array
    {
        if (filter_var($normalizedHost, FILTER_VALIDATE_IP) !== false) {
            return [$normalizedHost];
        }

        if (self::$dnsResolver !== null) {
            $custom = (self::$dnsResolver)($normalizedHost);
            $valid = [];
            foreach ($custom as $ip) {
                $trimmed = trim($ip, '[]');
                if (filter_var($trimmed, FILTER_VALIDATE_IP) !== false) {
                    $valid[] = $trimmed;
                }
            }

            return array_values(array_unique($valid));
        }

        $ips = [];

        $resolvedIpv4s = @gethostbynamel($normalizedHost);
        if (is_array($resolvedIpv4s)) {
            foreach ($resolvedIpv4s as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                    $ips[] = $ip;
                }
            }
        }

        $dnsAaaa = @dns_get_record($normalizedHost, DNS_AAAA);
        if (is_array($dnsAaaa)) {
            foreach ($dnsAaaa as $record) {
                if (
                    isset($record['ipv6'])
                    && is_string($record['ipv6'])
                    && filter_var($record['ipv6'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
                ) {
                    $ips[] = $record['ipv6'];
                }
            }
        }

        return array_values(array_unique($ips));
    }

    /**
     * Normalize a URL host component by stripping IPv6 brackets, trailing DNS dots, and lowercasing.
     */
    private static function normalizeHost(string $host): string
    {
        $trimmed = trim($host);
        $unbracketed = trim($trimmed, '[]');

        return strtolower(rtrim($unbracketed, '.'));
    }

    /**
     * Determine whether a hostname uses a reserved local/internal suffix.
     */
    private static function isReservedHostname(string $normalizedHost): bool
    {
        return $normalizedHost === 'localhost'
            || str_ends_with($normalizedHost, '.localhost')
            || str_ends_with($normalizedHost, '.local')
            || str_ends_with($normalizedHost, '.internal')
            || str_ends_with($normalizedHost, '.home.arpa');
    }

    /**
     * Determine whether the global private-endpoint override is enabled.
     */
    private static function allowPrivateEndpoints(): bool
    {
        return filter_var(config('webhooks.allow_private_endpoints', false), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Read the configured private-endpoint host/CIDR allowlist.
     *
     * @return list<string>
     */
    private static function allowedPrivateHosts(): array
    {
        $raw = config('webhooks.allowed_private_hosts', []);
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }

        if (! is_array($raw)) {
            return [];
        }

        $entries = [];
        foreach ($raw as $item) {
            if (! is_string($item)) {
                continue;
            }
            $trimmed = trim($item);
            if ($trimmed !== '') {
                $entries[] = $trimmed;
            }
        }

        return $entries;
    }
}
