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
        $ipVersion = Unchanged::Value;
        if (array_key_exists('ip_version', $data)) {
            $rawVersion = $data['ip_version'];
            $ipVersion = is_int($rawVersion) || is_string($rawVersion) ? $rawVersion : null;
        }

        $name = isset($data['name']) && is_string($data['name']) ? $data['name'] : Unchanged::Value;

        $cidr = isset($data['cidr']) && is_string($data['cidr']) && trim($data['cidr']) !== ''
            ? trim($data['cidr'])
            : Unchanged::Value;

        $hostId = isset($data['host_id']) && is_numeric($data['host_id'])
            ? (int) $data['host_id']
            : Unchanged::Value;

        $firstUsable = isset($data['first_usable']) && is_string($data['first_usable']) && trim($data['first_usable']) !== ''
            ? trim($data['first_usable'])
            : Unchanged::Value;

        $lastUsable = isset($data['last_usable']) && is_string($data['last_usable']) && trim($data['last_usable']) !== ''
            ? trim($data['last_usable'])
            : Unchanged::Value;

        $networkMode = Unchanged::Value;
        if (isset($data['network_mode'])) {
            if ($data['network_mode'] instanceof NetworkMode) {
                $networkMode = $data['network_mode'];
            }
            if (is_string($data['network_mode']) && $data['network_mode'] !== '') {
                $networkMode = $data['network_mode'];
            }
        }

        $parentInterface = array_key_exists('parent_interface', $data)
            ? (is_string($data['parent_interface']) ? $data['parent_interface'] : '')
            : Unchanged::Value;

        $gateway = array_key_exists('gateway', $data)
            ? (is_string($data['gateway']) && trim($data['gateway']) !== '' ? trim($data['gateway']) : null)
            : Unchanged::Value;

        $dnsServers = Unchanged::Value;
        if (isset($data['dns_servers']) && is_array($data['dns_servers'])) {
            /** @var list<string> $filteredDns */
            $filteredDns = array_values(array_filter($data['dns_servers'], 'is_string'));
            $dnsServers = $filteredDns;
        }

        $excludedIps = Unchanged::Value;
        if (array_key_exists('excluded_ips', $data)) {
            $excludedIps = is_array($data['excluded_ips'])
                ? array_values(array_unique(array_filter(array_map(
                    static fn (mixed $ip): ?string => is_string($ip) ? trim($ip) : null,
                    $data['excluded_ips'],
                ), static fn (?string $ip): bool => $ip !== null && $ip !== '')))
                : [];
        }

        $cooldownSeconds = isset($data['cooldown_seconds']) && is_numeric($data['cooldown_seconds'])
            ? (int) $data['cooldown_seconds']
            : Unchanged::Value;

        $isPublic = isset($data['is_public']) ? Cast::bool($data['is_public']) : Unchanged::Value;

        $active = array_key_exists('active', $data)
            ? ($data['active'] !== null ? Cast::bool($data['active']) : null)
            : Unchanged::Value;

        $description = array_key_exists('description', $data)
            ? (is_string($data['description']) ? $data['description'] : null)
            : Unchanged::Value;

        return new self(
            ipVersion: $ipVersion,
            name: $name,
            cidr: $cidr,
            hostId: $hostId,
            firstUsable: $firstUsable,
            lastUsable: $lastUsable,
            networkMode: $networkMode,
            parentInterface: $parentInterface,
            gateway: $gateway,
            dnsServers: $dnsServers,
            excludedIps: $excludedIps,
            cooldownSeconds: $cooldownSeconds,
            isPublic: $isPublic,
            active: $active,
            description: $description,
        );
    }
}
