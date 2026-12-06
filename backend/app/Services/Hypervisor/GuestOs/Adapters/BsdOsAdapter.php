<?php

declare(strict_types=1);

namespace App\Services\Hypervisor\GuestOs\Adapters;

use App\Enums\Vm\InstanceType;
use App\Services\Hypervisor\GuestOs\Contracts\GuestOsAdapterInterface;
use App\Support\Network\NetworkConstants;
use App\ValueObjects\Hypervisor\GuestNetworkSpec;
use App\ValueObjects\Hypervisor\SshInstallSpec;
use Override;
use Symfony\Component\Yaml\Yaml;

/**
 * Guest OS adapter for BSD cloud images (e.g. FreeBSD) using vtnet0 on virtual machines without interface renaming.
 */
final class BsdOsAdapter implements GuestOsAdapterInterface
{
    #[Override]
    public function family(): string
    {
        return 'bsd';
    }

    #[Override]
    public function defaultUsername(): string
    {
        return 'freebsd';
    }

    #[Override]
    public function primaryInterfaceName(InstanceType $instanceType): string
    {
        return $instanceType->isVirtualMachine() ? 'vtnet0' : 'eth0';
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
                'cloud-init' => [
                    'type' => 'disk',
                    'source' => 'cloud-init:config',
                ],
            ];
        }

        return [];
    }

    /**
     * Build Netplan v2 configuration for single-stack or dual-stack BSD guests on vtnet0 (VM) or eth0 (container).
     */
    #[Override]
    public function buildNetworkConfig(GuestNetworkSpec $spec): ?string
    {
        if ($spec->addresses === []) {
            return null;
        }

        $addresses = [];
        $routes = [];
        $gateway4 = null;
        $hasIpv6 = false;

        foreach ($spec->addresses as $address) {
            $addresses[] = sprintf('%s/%d', $address->address, $address->prefix);

            if ($address->family === 6) {
                $hasIpv6 = true;
            }

            if ($spec->mode->isRouted()) {
                if ($address->family === 4) {
                    array_push($routes, ...$this->routedIpv4Routes());
                } else {
                    // UNVERIFIED (Spike S2): FreeBSD dual-stack nuageinit + rc.conf routing pending live Incus verification.
                    $gateway = $address->gateway !== null && trim($address->gateway) !== ''
                        ? trim($address->gateway)
                        : NetworkConstants::ROUTED_GUEST_GATEWAY_V6;
                    $route = ['to' => '::/0', 'via' => $gateway];
                    if ($address->onLink) {
                        $route['on-link'] = true;
                    }
                    $routes[] = $route;
                }

                continue;
            }

            if ($address->gateway !== null && trim($address->gateway) !== '') {
                $trimmedGateway = trim($address->gateway);
                if ($address->family === 4) {
                    $gateway4 = $trimmedGateway;
                }

                $route = [
                    'to' => $address->family === 6 ? '::/0' : '0.0.0.0/0',
                    'via' => $trimmedGateway,
                ];
                if ($address->onLink) {
                    $route['on-link'] = true;
                }
                $routes[] = $route;
            }
        }

        return $this->buildNetplanConfig(
            addresses: $addresses,
            routes: $routes,
            dnsServers: $spec->dnsServers,
            instanceType: $spec->instanceType,
            gateway4: $gateway4,
            disableAcceptRa: $hasIpv6,
        );
    }

    /**
     * @param  array<string>|null  $dnsServers
     */
    #[Override]
    public function buildVendorData(
        ?array $dnsServers = null,
        InstanceType $instanceType = InstanceType::VirtualMachine,
    ): ?string {
        return null;
    }

    #[Override]
    public function sshInstallSpec(): ?SshInstallSpec
    {
        return null;
    }

    #[Override]
    public function sudoGroup(): string
    {
        return 'wheel';
    }

    #[Override]
    public function sudoPackage(): ?string
    {
        return null;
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
        $safeUser = preg_match('/^[a-zA-Z0-9_.-]+$/', $username) === 1 ? $username : escapeshellarg($username);
        $safeGroup = preg_match('/^[a-zA-Z0-9_.-]+$/', $sudoGroup) === 1 ? $sudoGroup : escapeshellarg($sudoGroup);

        return [
            sprintf('pw useradd -n %s -m -s /bin/sh -G %s', $safeUser, $safeGroup),
        ];
    }

    /**
     * Merge routed-mode /etc/rc.conf.d/routing configuration into BSD cloud-init user-data.
     *
     * FreeBSD's nuageinit requires a #cloud-config YAML mapping to process network_config and
     * ignores Netplan v2 routes entries, so /32 routed mode writes /etc/rc.conf.d/routing via write_files.
     */
    #[Override]
    public function mergeRoutedUserData(
        ?string $userData,
        InstanceType $instanceType = InstanceType::VirtualMachine,
        ?string $ipv6Address = null,
        int $ipv6Prefix = 128,
    ): string {
        $interface = $this->primaryInterfaceName($instanceType);
        $gw = NetworkConstants::ROUTED_GUEST_GATEWAY;

        $content = sprintf(
            "static_routes=\"ognivo_gw\"\nroute_ognivo_gw=\"-host %s -iface %s\"\ndefaultrouter=\"%s\"\n",
            $gw,
            $interface,
            $gw,
        );

        $trimmedIpv6 = $ipv6Address !== null ? trim($ipv6Address) : '';
        if ($trimmedIpv6 !== '') {
            // UNVERIFIED (Spike S2): FreeBSD dual-stack nuageinit + rc.conf routing pending live Incus verification.
            [$resolvedIpv6, $resolvedPrefix] = $this->splitAddressAndPrefix($trimmedIpv6, $ipv6Prefix);
            $gw6 = sprintf('%s%%%s', NetworkConstants::ROUTED_GUEST_GATEWAY_V6, $interface);
            $content .= sprintf(
                "ifconfig_%s_ipv6=\"inet6 %s prefixlen %d\"\nipv6_static_routes=\"ognivo_gw6\"\nroute_ognivo_gw6=\"-host %s -interface %s\"\nipv6_defaultrouter=\"%s\"\n",
                $interface,
                $resolvedIpv6,
                $resolvedPrefix,
                $gw6,
                $interface,
                $gw6,
            );
        }

        $routingFile = [
            'path' => '/etc/rc.conf.d/routing',
            'permissions' => '0644',
            'content' => $content,
        ];

        if ($userData !== null && trim($userData) !== '') {
            $trimmed = ltrim($userData);
            if (! str_starts_with($trimmed, '#cloud-config')) {
                return $userData;
            }

            $body = preg_replace('/^#cloud-config[^\r\n]*(?:\r?\n|$)/', '', $trimmed) ?? '';
            $parsed = trim($body) === '' ? [] : Yaml::parse($body);

            if (is_array($parsed)) {
                $existingFiles = isset($parsed['write_files']) && is_array($parsed['write_files'])
                    ? array_values($parsed['write_files'])
                    : [];
                $existingFiles[] = $routingFile;
                $parsed['write_files'] = $existingFiles;

                return "#cloud-config\n".Yaml::dump($parsed, inline: 10, indent: 2, flags: Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);
            }

            return $userData;
        }

        return "#cloud-config\n".Yaml::dump(['write_files' => [$routingFile]], inline: 10, indent: 2, flags: Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);
    }

    /**
     * Build Netplan v2 IPv4 routes for routed networking mode.
     *
     * @return list<array<string, string>>
     */
    private function routedIpv4Routes(): array
    {
        return [
            ['to' => NetworkConstants::ROUTED_GUEST_GATEWAY.'/32'],
            ['to' => '0.0.0.0/0', 'via' => NetworkConstants::ROUTED_GUEST_GATEWAY],
        ];
    }

    /**
     * Split an optional CIDR suffix from an address string, falling back to the given prefix.
     *
     * @return array{0: string, 1: int}
     */
    private function splitAddressAndPrefix(string $address, int $defaultPrefix): array
    {
        $slashPos = strpos($address, '/');
        if ($slashPos !== false) {
            $ip = substr($address, 0, $slashPos);
            $prefix = substr($address, $slashPos + 1);

            return [trim($ip), (int) $prefix];
        }

        return [$address, $defaultPrefix];
    }

    /**
     * Build and serialize a Netplan v2 YAML document targeting the BSD primary interface directly without match/set-name renaming.
     *
     * @param  list<string>  $addresses
     * @param  array<int, array<string, mixed>>  $routes
     * @param  array<string>|null  $dnsServers
     */
    private function buildNetplanConfig(
        array $addresses,
        array $routes,
        ?array $dnsServers,
        InstanceType $instanceType,
        ?string $gateway4 = null,
        bool $disableAcceptRa = false,
    ): string {
        $interface = $this->primaryInterfaceName($instanceType);
        $resolvedDns = NetworkConstants::normalizeDnsServers($dnsServers);

        $interfaceConfig = [
            'addresses' => $addresses,
        ];

        if ($gateway4 !== null) {
            $interfaceConfig['gateway4'] = $gateway4;
        }

        if ($routes !== []) {
            $interfaceConfig['routes'] = $routes;
        }

        if ($disableAcceptRa) {
            // UNVERIFIED (Spike S2): FreeBSD dual-stack nuageinit + rc.conf routing pending live Incus verification.
            $interfaceConfig['accept-ra'] = false;
        }

        $interfaceConfig['nameservers'] = [
            'addresses' => $resolvedDns,
        ];

        $config = [
            'network' => [
                'version' => 2,
                'ethernets' => [
                    $interface => $interfaceConfig,
                ],
            ],
        ];

        return Yaml::dump($config, inline: 10, indent: 2);
    }
}
