<?php

declare(strict_types=1);

namespace App\Services\Hypervisor\GuestOs\Adapters;

use App\Enums\Vm\InstanceType;
use App\Support\Cast;
use App\Support\Network\NetworkConstants;
use App\ValueObjects\Hypervisor\GuestNetworkSpec;
use App\ValueObjects\Hypervisor\SshInstallSpec;
use Override;
use Symfony\Component\Yaml\Yaml;

/**
 * Guest OS adapter for RHEL-family cloud images (AlmaLinux, Rocky, CentOS, Fedora, Oracle, RHEL, Amazon Linux, openEuler).
 */
final class RhelOsAdapter extends AbstractLinuxCloudInitOsAdapter
{
    public function __construct(
        private readonly string $distroUsername = 'almalinux',
        private readonly bool $disableSecureBoot = false,
    ) {}

    #[Override]
    public function family(): string
    {
        return 'rhel';
    }

    #[Override]
    public function defaultUsername(): string
    {
        return $this->distroUsername;
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    public function extraInstanceConfig(InstanceType $instanceType): array
    {
        if ($this->disableSecureBoot && $instanceType->isVirtualMachine()) {
            return ['security.secureboot' => 'false'];
        }

        return [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    #[Override]
    protected function routedRoutes(): array
    {
        return [
            ['to' => '0.0.0.0/0', 'via' => NetworkConstants::ROUTED_GUEST_GATEWAY],
        ];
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
                    // UNVERIFIED (Spike S2): Dual-stack RHEL cloud-init config pending live Incus verification.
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

        $eth0 = [];

        if ($spec->instanceType->isVirtualMachine()) {
            $eth0['match'] = ['macaddress' => $spec->mac];
            $eth0['set-name'] = 'eth0';
        }

        $eth0['addresses'] = $addresses;

        if ($routes !== []) {
            $eth0['routes'] = $routes;
        }

        if ($hasIpv6) {
            // UNVERIFIED (Spike S2): Dual-stack RHEL cloud-init config pending live Incus verification.
            $eth0['accept-ra'] = $spec->mode->isRouted()
                ? false
                : Cast::bool(config('network.ipv6_accept_ra', false), false);
        }

        $eth0['nameservers'] = [
            'addresses' => $this->resolveDnsAddresses($spec->dnsServers),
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
     * Build a Cloud-Init vendor-data YAML document to manage /etc/resolv.conf in containers.
     *
     * In LXC containers with routed networking, Incus configures eth0 at the kernel level before
     * NetworkManager starts. NetworkManager adopts the interface as 'connected (externally)' and
     * leaves /etc/resolv.conf empty unless cloud-init explicitly writes it.
     * RedHat/Rocky cloud images omit the resolv_conf module from cloud_init_modules in /etc/cloud/cloud.cfg,
     * so we use write_files to immediately populate /etc/resolv.conf in the init stage, and runcmd to
     * activate the cloud-init connection in NetworkManager once running.
     *
     * @param  array<string>|null  $dnsServers
     */
    #[Override]
    public function buildVendorData(?array $dnsServers = null, InstanceType $instanceType = InstanceType::VirtualMachine): ?string
    {
        if (! $instanceType->isContainer()) {
            return null;
        }

        $dnsList = NetworkConstants::normalizeDnsServers($dnsServers);
        $content = implode("\n", array_map(fn (string $dns): string => sprintf('nameserver %s', $dns), $dnsList))."\n";

        $data = [
            'write_files' => [
                [
                    'path' => '/etc/resolv.conf',
                    'permissions' => '0644',
                    'content' => $content,
                ],
            ],
            'runcmd' => [
                "nmcli connection up 'cloud-init eth0' || true",
            ],
        ];

        return "#cloud-config\n".Yaml::dump($data, inline: 10, indent: 2, flags: Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);
    }

    #[Override]
    public function sshInstallSpec(): SshInstallSpec
    {
        return new SshInstallSpec(
            packages: ['openssh-server'],
            installCommands: ['dnf install -y openssh-server'],
            enableStartCommands: ['systemctl enable --now sshd'],
            verifyCommand: 'systemctl is-active --quiet sshd',
            cloudInitRuncmd: ['systemctl enable --now sshd'],
        );
    }

    /**
     * @return list<string>
     */
    #[Override]
    public function sudoInstallCommands(): array
    {
        return ['dnf install -y sudo'];
    }
}
