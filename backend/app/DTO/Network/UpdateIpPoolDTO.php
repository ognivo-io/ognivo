<?php

declare(strict_types=1);

namespace App\DTO\Network;

use App\Enums\Network\NetworkMode;
use App\Support\Cast;
use App\Support\Unchanged;

/**
 * Immutable partial-update DTO for IP subnet pools preserving omitted vs explicit-null semantics.
 */
final readonly class UpdateIpPoolDTO
{
    /**
     * @param  list<string>|null|Unchanged  $dnsServers
     * @param  list<string>|null|Unchanged  $excludedIps
     */
    public function __construct(
        public int|string|null|Unchanged $ipVersion = Unchanged::Value,
        public string|Unchanged $name = Unchanged::Value,
        public string|Unchanged $cidr = Unchanged::Value,
        public int|Unchanged $hostId = Unchanged::Value,
        public string|Unchanged $firstUsable = Unchanged::Value,
        public string|Unchanged $lastUsable = Unchanged::Value,
        public NetworkMode|string|Unchanged $networkMode = Unchanged::Value,
        public string|null|Unchanged $parentInterface = Unchanged::Value,
        public string|null|Unchanged $gateway = Unchanged::Value,
        public array|null|Unchanged $dnsServers = Unchanged::Value,
        public array|null|Unchanged $excludedIps = Unchanged::Value,
        public int|Unchanged $cooldownSeconds = Unchanged::Value,
        public bool|Unchanged $isPublic = Unchanged::Value,
        public bool|null|Unchanged $active = Unchanged::Value,
        public string|null|Unchanged $description = Unchanged::Value,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $rawDns = $data['dns_servers'] ?? null;
        /** @var list<string>|Unchanged $dnsServers */
        $dnsServers = is_array($rawDns)
            ? array_values(array_filter($rawDns, 'is_string'))
            : Unchanged::Value;

        return new self(
            ipVersion: array_key_exists('ip_version', $data)
                ? (is_int($data['ip_version']) || is_string($data['ip_version']) ? $data['ip_version'] : null)
                : Unchanged::Value,
            name: is_string($data['name'] ?? null) ? $data['name'] : Unchanged::Value,
            cidr: self::trimmedStringOrUnchanged($data, 'cidr'),
            hostId: self::intOrUnchanged($data, 'host_id'),
            firstUsable: self::trimmedStringOrUnchanged($data, 'first_usable'),
            lastUsable: self::trimmedStringOrUnchanged($data, 'last_usable'),
            networkMode: self::resolveNetworkMode($data['network_mode'] ?? null),
            parentInterface: array_key_exists('parent_interface', $data)
                ? (is_string($data['parent_interface']) ? $data['parent_interface'] : '')
                : Unchanged::Value,
            gateway: self::nullableTrimmedStringOrUnchanged($data, 'gateway'),
            dnsServers: $dnsServers,
            excludedIps: self::normalizeExcludedIps($data),
            cooldownSeconds: self::intOrUnchanged($data, 'cooldown_seconds'),
            isPublic: isset($data['is_public']) ? Cast::bool($data['is_public']) : Unchanged::Value,
            active: array_key_exists('active', $data)
                ? ($data['active'] !== null ? Cast::bool($data['active']) : null)
                : Unchanged::Value,
            description: array_key_exists('description', $data)
                ? (is_string($data['description']) ? $data['description'] : null)
                : Unchanged::Value,
        );
    }

    private static function resolveNetworkMode(mixed $rawMode): NetworkMode|string|Unchanged
    {
        if ($rawMode instanceof NetworkMode) {
            return $rawMode;
        }

        if (is_string($rawMode) && $rawMode !== '') {
            return $rawMode;
        }

        return Unchanged::Value;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function trimmedStringOrUnchanged(array $data, string $key): string|Unchanged
    {
        if (! is_string($data[$key] ?? null)) {
            return Unchanged::Value;
        }

        $trimmed = trim($data[$key]);

        return $trimmed !== '' ? $trimmed : Unchanged::Value;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function nullableTrimmedStringOrUnchanged(array $data, string $key): string|null|Unchanged
    {
        if (! array_key_exists($key, $data)) {
            return Unchanged::Value;
        }

        if (! is_string($data[$key])) {
            return null;
        }

        $trimmed = trim($data[$key]);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function intOrUnchanged(array $data, string $key): int|Unchanged
    {
        return isset($data[$key]) && is_numeric($data[$key])
            ? (int) $data[$key]
            : Unchanged::Value;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<string>|Unchanged
     */
    private static function normalizeExcludedIps(array $data): array|Unchanged
    {
        if (! array_key_exists('excluded_ips', $data)) {
            return Unchanged::Value;
        }

        if (! is_array($data['excluded_ips'])) {
            return [];
        }

        $seen = [];
        $result = [];
        foreach ($data['excluded_ips'] as $ip) {
            if (! is_string($ip)) {
                continue;
            }

            $trimmed = trim($ip);
            if ($trimmed === '' || isset($seen[$trimmed])) {
                continue;
            }

            $seen[$trimmed] = true;
            $result[] = $trimmed;
        }

        return $result;
    }
}
