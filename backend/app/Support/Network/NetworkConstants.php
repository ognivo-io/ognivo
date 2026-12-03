<?php

declare(strict_types=1);

namespace App\Support\Network;

/**
 * Shared networking constants for IPAM and guest network configuration.
 */
final class NetworkConstants
{
    public const string ROUTED_GUEST_GATEWAY = '169.254.0.1';

    public const string ROUTED_GUEST_GATEWAY_V6 = 'fe80::1';

    public const string LINK_LOCAL_CIDR = '169.254.0.0/16';

    /**
     * Default public DNS resolvers used when no pool-specific DNS servers are configured.
     *
     * @var list<string>
     */
    public const array DEFAULT_DNS_SERVERS = ['1.1.1.1', '8.8.8.8'];

    /**
     * @var list<string>
     */
    public const array DEFAULT_DNS_SERVERS_V4 = ['1.1.1.1', '8.8.8.8'];

    /**
     * @var list<string>
     */
    public const array DEFAULT_DNS_SERVERS_V6 = ['2606:4700:4700::1111', '2001:4860:4860::8888'];

    /**
     * Maximum safe integer representable in JavaScript Number (2^53 - 1).
     */
    public const int JS_SAFE_MAX_INT = 9007199254740991;

    /**
     * Return default DNS resolvers for the requested IP family.
     *
     * @return list<string>
     */
    public static function defaultDnsServersForFamily(int $ipVersion): array
    {
        return match ($ipVersion) {
            4 => self::DEFAULT_DNS_SERVERS_V4,
            6 => self::DEFAULT_DNS_SERVERS_V6,
            default => throw new \InvalidArgumentException("Unsupported IP version: {$ipVersion}"),
        };
    }

    /**
     * Normalize DNS server entries, falling back to DEFAULT_DNS_SERVERS when empty.
     *
     * @param  array<string>|null  $dnsServers
     * @return list<string>
     */
    public static function normalizeDnsServers(?array $dnsServers): array
    {
        $dnsList = $dnsServers !== null && $dnsServers !== [] ? $dnsServers : self::DEFAULT_DNS_SERVERS;

        return array_values(array_map(static fn (string $dns): string => trim($dns), $dnsList));
    }
}
