<?php

declare(strict_types=1);

namespace App\Support\Security;

/**
 * Matches IPv4 and IPv6 addresses against CIDR blocks and special-use/private SSRF ranges.
 */
final class IpRangeMatcher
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
            if (self::matchesCidr($packed, $cidr)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether a CIDR string is syntactically valid.
     */
    private static function isValidCidr(string $cidr): bool
    {
        return self::parseCidr($cidr) !== null;
    }

    /**
     * Validate an allowlist entry (exact hostname, IP literal, or CIDR block without wildcards).
     */
    public static function isValidAllowlistEntry(string $entry): bool
    {
        $trimmed = trim($entry);
        if ($trimmed === '' || str_contains($trimmed, '*') || preg_match('/\s/', $trimmed) === 1) {
            return false;
        }

        if (str_contains($trimmed, '/')) {
            return self::isValidCidr($trimmed);
        }

        $unbracketed = trim($trimmed, '[]');
        if (filter_var($unbracketed, FILTER_VALIDATE_IP) !== false) {
            return true;
        }

        $normalized = strtolower(rtrim($unbracketed, '.'));

        return $normalized !== ''
            && filter_var($normalized, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    /**
     * Check whether a normalized host or all of its resolved IPs match an allowlist of hosts, IPs, or CIDRs.
     *
     * @param  list<string>  $entries
     * @param  list<string>  $resolvedIps
     */
    public static function matchesAllowlist(string $normalizedHost, array $resolvedIps, array $entries): bool
    {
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

            if (strtolower(rtrim($unbracketed, '.')) === $normalizedHost) {
                return true;
            }
        }

        if ($ipOrCidrEntries === []) {
            return false;
        }

        $ipsToCheck = $resolvedIps !== []
            ? $resolvedIps
            : (filter_var($normalizedHost, FILTER_VALIDATE_IP) !== false ? [$normalizedHost] : []);

        if ($ipsToCheck === []) {
            return false;
        }

        foreach ($ipsToCheck as $ip) {
            $packed = @inet_pton(trim($ip, '[]'));
            if ($packed === false || ! self::matchesAnyIpOrCidr($packed, $ipOrCidrEntries)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Check whether a packed binary IP matches any IP literal or CIDR entry in the given list.
     *
     * @param  list<string>  $rules
     */
    private static function matchesAnyIpOrCidr(string $packed, array $rules): bool
    {
        foreach ($rules as $rule) {
            if (str_contains($rule, '/')) {
                if (self::matchesCidr($packed, $rule)) {
                    return true;
                }
            } else {
                $rulePacked = @inet_pton($rule);
                if ($rulePacked !== false && $rulePacked === $packed) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Check whether a packed binary IP address falls within the given CIDR range.
     */
    private static function matchesCidr(string $packedIp, string $cidr): bool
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
}
