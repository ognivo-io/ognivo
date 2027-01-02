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
     * IPv4 special-use, loopback, link-local, metadata, CGNAT, multicast, and private CIDR ranges.
     *
     * @var list<string>
     */
    private const array DISALLOWED_IPV4_CIDRS = [
        '0.0.0.0/8',        // RFC 1122 "this network"
        '10.0.0.0/8',       // RFC 1918 private
        '100.64.0.0/10',    // RFC 6598 CGNAT / shared address space
        '127.0.0.0/8',      // RFC 1122 loopback
        '169.254.0.0/16',   // RFC 3927 link-local & cloud metadata (169.254.169.254)
        '172.16.0.0/12',    // RFC 1918 private
        '192.0.0.0/24',     // RFC 6890 IETF protocol assignments
        '192.0.2.0/24',     // RFC 5737 TEST-NET-1
        '192.168.0.0/16',   // RFC 1918 private
        '198.18.0.0/15',    // RFC 2544 benchmarking
        '198.51.100.0/24',  // RFC 5737 TEST-NET-2
        '203.0.113.0/24',   // RFC 5737 TEST-NET-3
        '224.0.0.0/4',      // RFC 5771 multicast
        '240.0.0.0/4',      // RFC 1112 reserved & broadcast (255.255.255.255)
    ];

    /**
     * IPv6 special-use, loopback, ULA, link-local, multicast, NAT64, 6to4, and IPv4-mapped CIDR ranges.
     *
     * @var list<string>
     */
    private const array DISALLOWED_IPV6_CIDRS = [
        '::/128',           // Unspecified
        '::1/128',          // Loopback
        '::ffff:0:0/96',    // IPv4-mapped IPv6 (e.g. ::ffff:127.0.0.1, ::ffff:169.254.169.254)
        '::/96',            // Deprecated IPv4-compatible IPv6
        '64:ff9b::/96',     // RFC 6052 NAT64 well-known prefix
        '64:ff9b:1::/48',   // RFC 8215 NAT64 local-use
        '100::/64',         // RFC 6666 discard-only
        '2001::/23',        // RFC 2928 IETF protocol assignments (Teredo, benchmarking, ORCHID)
        '2001:db8::/32',    // RFC 3849 documentation
        '2002::/16',        // RFC 3056 6to4 (can embed arbitrary IPv4 addresses)
        'fc00::/7',         // RFC 4193 Unique Local Addresses (ULA)
        'fe80::/10',        // RFC 4291 link-local
        'fec0::/10',        // Deprecated site-local
        'ff00::/8',         // RFC 4291 multicast
    ];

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
     * @return array{ok: true, host: string, port: int, ips: list<string>}|array{ok: false, error: string}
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
        $trimmed = trim($ip, '[]');
        $packed = @inet_pton($trimmed);
        if ($packed === false) {
            return true;
        }

        $cidrs = strlen($packed) === 4
            ? self::DISALLOWED_IPV4_CIDRS
            : self::DISALLOWED_IPV6_CIDRS;

        foreach ($cidrs as $cidr) {
            if (self::ipMatchesCidr($packed, $cidr)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Validate an entry in WEBHOOK_ALLOWED_PRIVATE_HOSTS (exact hostname, IP literal, or CIDR block).
     */
    public static function isValidAllowlistEntry(string $entry): bool
    {
        $trimmed = trim($entry);
        if ($trimmed === '' || str_contains($trimmed, '*') || preg_match('/\s/', $trimmed) === 1) {
            return false;
        }

        if (str_contains($trimmed, '/')) {
            return self::parseCidr($trimmed) !== null;
        }

        $unbracketed = trim($trimmed, '[]');
        if (filter_var($unbracketed, FILTER_VALIDATE_IP) !== false) {
            return true;
        }

        $normalized = self::normalizeHost($trimmed);

        return $normalized !== ''
            && filter_var($normalized, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    /**
     * Perform URL validation and optional strict DNS resolution.
     *
     * @return array{ok: true, host: string, port: int, ips: list<string>}|array{ok: false, error: string}
     */
    private static function inspect(string $url, bool $requireResolved): array
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return ['ok' => false, 'error' => 'The webhook URL is malformed.'];
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return ['ok' => false, 'error' => 'Webhook URLs must not contain embedded credentials.'];
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        $host = self::normalizeHost($parts['host'] ?? '');
        if ($host === '') {
            return ['ok' => false, 'error' => 'The webhook URL must include a valid host.'];
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        $allowPrivate = self::allowPrivateEndpoints();
        $hasAllowlist = self::allowedPrivateHosts() !== [];

        if (! $allowPrivate && ! $hasAllowlist && self::isReservedHostname($host)) {
            $allowedSchemes = app()->isProduction() ? ['https'] : ['http', 'https'];
            if (! in_array($scheme, $allowedSchemes, true)) {
                return [
                    'ok' => false,
                    'error' => app()->isProduction()
                        ? 'Webhook endpoints must use HTTPS in production.'
                        : 'Webhook endpoints must use HTTP or HTTPS.',
                ];
            }

            return [
                'ok' => false,
                'error' => 'Webhook endpoints cannot target loopback, link-local, or private network addresses.',
            ];
        }

        $resolvedIps = self::resolveHostIps($host);
        $isAllowlisted = self::isAllowlistedPrivateTarget($host, $resolvedIps);
        $permitPrivate = $allowPrivate || $isAllowlisted;

        $allowedSchemes = (app()->isProduction() && ! $permitPrivate) ? ['https'] : ['http', 'https'];
        if (! in_array($scheme, $allowedSchemes, true)) {
            return [
                'ok' => false,
                'error' => app()->isProduction() && ! $permitPrivate
                    ? 'Webhook endpoints must use HTTPS in production.'
                    : 'Webhook endpoints must use HTTP or HTTPS.',
            ];
        }

        if (! $permitPrivate) {
            if (self::targetsPrivateNetwork($host, $resolvedIps)) {
                return [
                    'ok' => false,
                    'error' => 'Webhook endpoints cannot target loopback, link-local, or private network addresses.',
                ];
            }

            if ($requireResolved && $resolvedIps === []) {
                return [
                    'ok' => false,
                    'error' => 'Webhook endpoint hostname could not be resolved to a valid public IP address.',
                ];
            }
        }

        return [
            'ok' => true,
            'host' => $host,
            'port' => $port,
            'ips' => $resolvedIps,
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
        $entries = self::allowedPrivateHosts();
        if ($entries === []) {
            return false;
        }

        $ipOrCidrEntries = [];

        foreach ($entries as $entry) {
            if (! self::isValidAllowlistEntry($entry)) {
                continue;
            }

            if (str_contains($entry, '/')) {
                $ipOrCidrEntries[] = $entry;

                continue;
            }

            $unbracketed = trim($entry, '[]');
            if (filter_var($unbracketed, FILTER_VALIDATE_IP) !== false) {
                $ipOrCidrEntries[] = $unbracketed;

                continue;
            }

            if (self::normalizeHost($entry) === $normalizedHost) {
                return true;
            }
        }

        if ($ipOrCidrEntries === []) {
            return false;
        }

        $ipsToCheck = $resolvedIps;
        if ($ipsToCheck === [] && filter_var($normalizedHost, FILTER_VALIDATE_IP) !== false) {
            $ipsToCheck = [$normalizedHost];
        }

        if ($ipsToCheck === []) {
            return false;
        }

        foreach ($ipsToCheck as $ip) {
            $packed = @inet_pton(trim($ip, '[]'));
            if ($packed === false) {
                return false;
            }

            $matched = false;
            foreach ($ipOrCidrEntries as $rule) {
                if (str_contains($rule, '/')) {
                    if (self::ipMatchesCidr($packed, $rule)) {
                        $matched = true;

                        break;
                    }
                } else {
                    $rulePacked = @inet_pton($rule);
                    if ($rulePacked !== false && $rulePacked === $packed) {
                        $matched = true;

                        break;
                    }
                }
            }

            if (! $matched) {
                return false;
            }
        }

        return true;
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

    /**
     * Parse a CIDR notation string into its packed network address and prefix length.
     *
     * @return array{network: string, prefix: int}|null
     */
    private static function parseCidr(string $cidr): ?array
    {
        $parts = explode('/', $cidr);
        if (count($parts) !== 2) {
            return null;
        }

        [$subnet, $prefixStr] = $parts;
        if ($prefixStr === '' || ! ctype_digit($prefixStr)) {
            return null;
        }

        $network = @inet_pton(trim($subnet, '[]'));
        if ($network === false) {
            return null;
        }

        $maxBits = strlen($network) * 8;
        $prefix = (int) $prefixStr;
        if ($prefix < 0 || $prefix > $maxBits) {
            return null;
        }

        return [
            'network' => $network,
            'prefix' => $prefix,
        ];
    }

    /**
     * Check whether a packed binary IP address falls within the given CIDR range.
     */
    private static function ipMatchesCidr(string $packedIp, string $cidr): bool
    {
        $parsed = self::parseCidr($cidr);
        if ($parsed === null) {
            return false;
        }

        $network = $parsed['network'];
        if (strlen($packedIp) !== strlen($network)) {
            return false;
        }

        $prefix = $parsed['prefix'];
        $fullBytes = intdiv($prefix, 8);
        $remainingBits = $prefix % 8;

        if ($fullBytes > 0 && substr($packedIp, 0, $fullBytes) !== substr($network, 0, $fullBytes)) {
            return false;
        }

        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;

        return (ord($packedIp[$fullBytes]) & $mask) === (ord($network[$fullBytes]) & $mask);
    }
}
