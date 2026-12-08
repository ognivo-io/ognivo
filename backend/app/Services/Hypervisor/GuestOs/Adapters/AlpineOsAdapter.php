<?php

declare(strict_types=1);

namespace App\Services\Hypervisor\GuestOs\Adapters;

use App\Enums\Network\NetworkMode;
use App\Enums\Vm\InstanceType;
use App\Services\Hypervisor\GuestOs\Contracts\GuestOsAdapterInterface;
use App\Support\Network\NetworkConstants;
use App\ValueObjects\Hypervisor\GuestAddress;
use App\ValueObjects\Hypervisor\GuestNetworkSpec;
use App\ValueObjects\Hypervisor\SshInstallSpec;
use Override;
use Symfony\Component\Yaml\Yaml;

/**
 * Guest OS adapter for Alpine Linux using Cloud-Init Network Config version 1 (ENI).
 *
 * Alpine's ENI renderer with ifupdown-ng crashes on Netplan v2 with KeyError: gateway or unhandled onlink,
 * whereas version 1 static configuration with gateway 169.254.0.1 generates native kernel on-link routing cleanly.
 */
final class AlpineOsAdapter implements GuestOsAdapterInterface
{
    #[Override]
    public function family(): string
    {
        return 'alpine';
    }

    #[Override]
    public function defaultUsername(): string
    {
        return 'alpine';
    }

    #[Override]
    public function primaryInterfaceName(InstanceType $instanceType): string
    {
        return 'eth0';
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    public function extraInstanceConfig(InstanceType $instanceType): array
    {
        if ($instanceType->isVirtualMachine()) {
            return ['security.secureboot' => 'false'];
        }

        return [];
    }

    /**
     * @return array<string, array<string, string>>
     */
    #[Override]
    public function extraDevices(InstanceType $instanceType): array
    {
        if ($instanceType->isVirtualMachine()) {
            return [
                'agent' => [
                    'type' => 'disk',
                    'source' => 'agent:config',
                ],
            ];
        }

        return [];
    }

    /**
     * Build Cloud-Init Network Config v1 (ENI) for single-stack or dual-stack guests.
     */
    #[Override]
    public function buildNetworkConfig(GuestNetworkSpec $spec): ?string
    {
        if ($spec->addresses === []) {
            return null;
        }

        return $this->buildVersion1NetworkConfig(
            macAddress: $spec->mac,
            addresses: $spec->addresses,
            mode: $spec->mode,
            dnsServers: $spec->dnsServers,
            instanceType: $spec->instanceType,
        );
    }

    #[Override]
    public function mergeRoutedUserData(
        ?string $userData,
        InstanceType $instanceType = InstanceType::VirtualMachine,
        ?string $ipv6Address = null,
        int $ipv6Prefix = 128,
    ): string {
        return $userData ?? '';
    }

    /**
     * Build a Cloud-Init Network Config version 1 YAML document for eth0.
     *
     * @param  non-empty-list<GuestAddress>  $addresses
     * @param  array<string>|null  $dnsServers
     */
    private function buildVersion1NetworkConfig(
        string $macAddress,
        array $addresses,
        NetworkMode $mode,
        ?array $dnsServers,
        InstanceType $instanceType,
    ): string {
        $dnsList = NetworkConstants::normalizeDnsServers($dnsServers);

        $subnets = [];
        foreach ($addresses as $address) {
            $subnets[] = $this->buildSubnetEntry($address, $mode, $dnsList);
        }

        $interface = [
            'type' => 'physical',
            'name' => 'eth0',
        ];

        if ($instanceType->isVirtualMachine()) {
            $interface['mac_address'] = $macAddress;
        }

        $interface['subnets'] = $subnets;

        $config = [
            'version' => 1,
            'config' => [
                $interface,
            ],
        ];

        return Yaml::dump($config, inline: 10, indent: 2);
    }

    /**
     * Build a single cloud-init v1 subnet entry for IPv4 (static) or IPv6 (static6).
     *
     * @param  list<string>  $dnsList
     * @return array<string, mixed>
     */
    private function buildSubnetEntry(GuestAddress $address, NetworkMode $mode, array $dnsList): array
    {
        $isIpv6 = $address->family === 6;

        $subnet = [
            'type' => $isIpv6 ? 'static6' : 'static',
            'address' => sprintf('%s/%d', $address->address, $address->prefix),
        ];

        // UNVERIFIED (Spike S2): Alpine cloud-init v1 static6 gateway/on-link semantics pending live Incus verification.
        $gateway = $this->resolveSubnetGateway($address, $mode);
        if ($gateway !== null) {
            $subnet['gateway'] = $gateway;
        }

        $subnet['dns_nameservers'] = $dnsList;

        return $subnet;
    }

    /**
     * Resolve the gateway string for a v1 ENI subnet entry, applying routed link-local defaults when needed.
     */
    private function resolveSubnetGateway(GuestAddress $address, NetworkMode $mode): ?string
    {
        $trimmed = $address->gateway !== null ? trim($address->gateway) : '';
        if ($trimmed !== '') {
            return $trimmed;
        }

        if (! $mode->isRouted()) {
            return null;
        }

        return $address->family === 6
            ? NetworkConstants::ROUTED_GUEST_GATEWAY_V6
            : NetworkConstants::ROUTED_GUEST_GATEWAY;
    }

    /**
     * Build a Cloud-Init vendor-data YAML document to manage /etc/resolv.conf via cloud-init's cc_resolv_conf module.
     *
     * @param  array<string>|null  $dnsServers
     */
    #[Override]
    public function buildVendorData(?array $dnsServers = null, InstanceType $instanceType = InstanceType::VirtualMachine): string
    {
        $dnsList = NetworkConstants::normalizeDnsServers($dnsServers);

        $data = [
            'manage_resolv_conf' => true,
            'resolv_conf' => [
                'nameservers' => $dnsList,
            ],
        ];

        return "#cloud-config\n".Yaml::dump($data, inline: 10, indent: 2);
    }

    #[Override]
    public function sshInstallSpec(): SshInstallSpec
    {
        return new SshInstallSpec(
            packages: ['openssh', 'sudo'],
            installCommands: ['apk add --no-cache openssh'],
            enableStartCommands: ['rc-update add sshd default', 'rc-service sshd start'],
            verifyCommand: 'rc-service sshd status',
            cloudInitRuncmd: ['rc-update add sshd default', 'rc-service sshd start'],
        );
    }

    #[Override]
    public function sudoGroup(): string
    {
        return 'wheel';
    }

    #[Override]
    public function sudoPackage(): string
    {
        return 'sudo';
    }

    /**
     * @return list<string>
     */
    #[Override]
    public function sudoInstallCommands(): array
    {
        return ['apk update && apk add --no-cache sudo'];
    }

    /**
     * @return list<string>
     */
    #[Override]
    public function userCreateCommand(string $username, string $sudoGroup): array
    {
        $safeUser = preg_match('/^[a-zA-Z0-9_.-]+$/', $username) === 1 ? $username : escapeshellarg($username);
        $safeGroup = preg_match('/^[a-zA-Z0-9_.-]+$/', $sudoGroup) === 1 ? $sudoGroup : escapeshellarg($sudoGroup);

        return [
            sprintf('adduser -D -s /bin/sh %s', $safeUser),
            sprintf('addgroup %s %s', $safeUser, $safeGroup),
        ];
    }
}
