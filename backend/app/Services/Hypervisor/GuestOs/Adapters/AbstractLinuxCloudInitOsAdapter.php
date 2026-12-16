<?php

declare(strict_types=1);

namespace App\Services\Hypervisor\GuestOs\Adapters;

use App\Enums\Vm\InstanceType;
use App\Services\Hypervisor\GuestOs\Contracts\GuestOsAdapterInterface;
use App\Services\Hypervisor\GuestOs\LinuxNetworkReconcileScriptBuilder;
use App\Support\Cast;
use App\Support\Network\NetworkConstants;
use App\ValueObjects\Hypervisor\GuestNetworkSpec;
use App\ValueObjects\Hypervisor\SshInstallSpec;
use Override;
use Symfony\Component\Yaml\Yaml;

/**
 * Base adapter for Linux guest operating systems configured via cloud-init and Netplan v2.
 */
abstract class AbstractLinuxCloudInitOsAdapter implements GuestOsAdapterInterface
{
    /**
     * Build the Netplan v2 routes list for routed networking mode.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function routedRoutes(): array
    {
        return [
            [
                'to' => '0.0.0.0/0',
                'via' => NetworkConstants::ROUTED_GUEST_GATEWAY,
                'on-link' => true,
            ],
        ];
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
        // Avoid setting migration.stateful, which conflicts with the agent:config disk device.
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

    #[Override]
    public function buildNetworkConfig(GuestNetworkSpec $spec): ?string
    {
        if ($spec->addresses === []) {
            return null;
        }

        $addresses = [];
        $routes = [];
        $hasIpv6 = false;

        foreach ($spec->addresses as $address) {
            $addresses[] = sprintf('%s/%d', $address->address, $address->prefix);

            if ($address->family === 6) {
                $hasIpv6 = true;
            }

            if ($spec->mode->isRouted()) {
                if ($address->family === 4) {
                    array_push($routes, ...$this->routedRoutes());
                } else {
                    // UNVERIFIED (Spike S2 / S4): IPv6 routed Netplan route and accept-ra semantics pending guest OS spike.
                    $gateway = $address->gateway !== null && trim($address->gateway) !== ''
                        ? trim($address->gateway)
                        : NetworkConstants::ROUTED_GUEST_GATEWAY_V6;
                    $routes[] = [
                        'to' => '::/0',
                        'via' => $gateway,
                        'on-link' => true,
                    ];
                }

                continue;
            }

            if ($address->gateway !== null && trim($address->gateway) !== '') {
                $route = [
                    'to' => $address->family === 6 ? '::/0' : '0.0.0.0/0',
                    'via' => trim($address->gateway),
                ];
                if ($address->onLink) {
                    $route['on-link'] = true;
                }
                $routes[] = $route;
            }
        }

        $acceptRa = null;
        if ($hasIpv6) {
            // UNVERIFIED (Spike S2 / S4): Netplan IPv6 accept-ra semantics pending guest OS spike.
            $acceptRa = $spec->mode->isRouted()
                ? false
                : $this->resolveIpv6AcceptRa();
        }

        return $this->buildNetplanConfig(
            macAddress: $spec->mac,
            addresses: $addresses,
            routes: $routes,
            dnsServers: $spec->dnsServers,
            instanceType: $spec->instanceType,
            acceptRa: $acceptRa,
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
     * Build distro-agnostic cloud-init vendor-data to reconcile on-link routes and container DNS.
     *
     * @param  array<string>|null  $dnsServers
     */
    #[Override]
    public function buildVendorData(
        ?array $dnsServers = null,
        InstanceType $instanceType = InstanceType::VirtualMachine,
        ?GuestNetworkSpec $networkSpec = null,
    ): ?string {
        if (! $this->shouldEmitNetworkReconciler($instanceType, $networkSpec)) {
            return null;
        }

        $script = $this->buildNetworkReconcileScript($dnsServers, $instanceType, $networkSpec);

        $data = [
            'write_files' => [
                [
                    'path' => '/var/lib/cloud/scripts/per-boot/10-ognivo-net-reconcile.sh',
                    'permissions' => '0755',
                    'content' => $script,
                ],
            ],
            'runcmd' => [
                '/var/lib/cloud/scripts/per-boot/10-ognivo-net-reconcile.sh',
            ],
        ];

        return "#cloud-config\n".Yaml::dump($data, inline: 10, indent: 2, flags: Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);
    }

    /**
     * Determine whether the distro-agnostic network reconciler should be injected into vendor-data.
     */
    protected function shouldEmitNetworkReconciler(InstanceType $instanceType, ?GuestNetworkSpec $networkSpec): bool
    {
        if ($instanceType->isContainer()) {
            return true;
        }

        if ($networkSpec === null) {
            return false;
        }

        if ($networkSpec->mode->isRouted()) {
            return true;
        }

        foreach ($networkSpec->addresses as $address) {
            if ($address->onLink) {
                return true;
            }
        }

        return false;
    }

    /**
     * Build the POSIX shell script that reconciles on-link routes across networkd, Netplan, NM, wicked, ifupdown, and OpenRC.
     *
     * @param  array<string>|null  $dnsServers
     */
    private function buildNetworkReconcileScript(
        ?array $dnsServers,
        InstanceType $instanceType,
        ?GuestNetworkSpec $networkSpec,
    ): string {
        return (new LinuxNetworkReconcileScriptBuilder)->build(
            primaryInterface: $this->primaryInterfaceName($instanceType),
            dnsServers: $dnsServers,
            instanceType: $instanceType,
            networkSpec: $networkSpec,
        );
    }

    #[Override]
    public function sshInstallSpec(): ?SshInstallSpec
    {
        return null;
    }

    #[Override]
    public function defaultShell(): string
    {
        return '/bin/bash';
    }

    #[Override]
    public function sudoGroup(): string
    {
        return 'wheel';
    }

    /**
     * @return list<string>
     */
    #[Override]
    public function sudoInstallCommands(): array
    {
        return [];
    }

    /**
     * @return list<string>
     */
    #[Override]
    public function userCreateCommand(string $username, string $sudoGroup): array
    {
        $shell = $this->defaultShell();
        $safeShell = preg_match('/^[a-zA-Z0-9_\/.-]+$/', $shell) === 1 ? $shell : escapeshellarg($shell);

        return [
            sprintf(
                'useradd -m -s %s -G %s %s',
                $safeShell,
                $this->sanitizeShellToken($sudoGroup),
                $this->sanitizeShellToken($username),
            ),
        ];
    }

    /**
     * Escape a shell token only when it contains characters outside safe POSIX identifier characters.
     */
    protected function sanitizeShellToken(string $token): string
    {
        return preg_match('/^[a-zA-Z0-9_.-]+$/', $token) === 1
            ? $token
            : escapeshellarg($token);
    }

    /**
     * Build and serialize a Netplan v2 YAML configuration for eth0.
     *
     * @param  list<string>  $addresses
     * @param  array<int, array<string, mixed>>  $routes
     * @param  array<string>|null  $dnsServers
     */
    private function buildNetplanConfig(
        string $macAddress,
        array $addresses,
        array $routes,
        ?array $dnsServers,
        InstanceType $instanceType,
        ?bool $acceptRa = null,
    ): string {
        $eth0 = [];

        if ($instanceType->isVirtualMachine()) {
            $eth0['match'] = ['macaddress' => $macAddress];
            $eth0['set-name'] = 'eth0';
        }

        $eth0['addresses'] = $addresses;

        if ($routes !== []) {
            $eth0['routes'] = $routes;
        }

        if ($acceptRa !== null) {
            // UNVERIFIED (Spike S2 / S4): Static IPAM accept-ra behavior on IPv6 Netplan interfaces.
            $eth0['accept-ra'] = $acceptRa;
        }

        $eth0['nameservers'] = [
            'addresses' => $this->resolveDnsAddresses($dnsServers),
        ];

        $config = [
            'network' => [
                'version' => 2,
                'ethernets' => [
                    'eth0' => $eth0,
                ],
            ],
        ];

        return Yaml::dump($config, inline: 10, indent: 2);
    }

    /**
     * Resolve whether IPv6 Router Advertisements should be accepted on bridged/macvlan interfaces.
     */
    private function resolveIpv6AcceptRa(): bool
    {
        if (function_exists('app') && app()->bound('config')) {
            return Cast::bool(config('network.ipv6_accept_ra', false), false);
        }

        return false;
    }

    /**
     * Resolve DNS nameserver entries, defaulting to NetworkConstants::DEFAULT_DNS_SERVERS when empty.
     *
     * @param  array<string>|null  $dnsServers
     * @return array<int, string>
     */
    protected function resolveDnsAddresses(?array $dnsServers): array
    {
        return NetworkConstants::normalizeDnsServers($dnsServers);
    }
}
