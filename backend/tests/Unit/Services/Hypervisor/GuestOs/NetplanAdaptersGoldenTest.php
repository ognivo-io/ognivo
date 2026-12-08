<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Hypervisor\GuestOs;

use App\Enums\Network\NetworkMode;
use App\Enums\Vm\InstanceType;
use App\Services\Hypervisor\GuestOs\Adapters\AbstractLinuxCloudInitOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\ArchOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\DebianOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\GentooOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\SuseOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\UbuntuOsAdapter;
use App\Support\Network\NetworkConstants;
use App\ValueObjects\Hypervisor\GuestAddress;
use App\ValueObjects\Hypervisor\GuestNetworkSpec;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

final class NetplanAdaptersGoldenTest extends TestCase
{
    private const string MAC = '02:54:00:00:00:25';

    /**
     * @return array<string, class-string<AbstractLinuxCloudInitOsAdapter>>
     */
    private static function adapterMap(): array
    {
        return [
            'ubuntu' => UbuntuOsAdapter::class,
            'debian' => DebianOsAdapter::class,
            'arch' => ArchOsAdapter::class,
            'suse' => SuseOsAdapter::class,
            'gentoo' => GentooOsAdapter::class,
        ];
    }

    /**
     * @return iterable<string, array{
     *     adapterClass: class-string<AbstractLinuxCloudInitOsAdapter>,
     *     spec: GuestNetworkSpec,
     *     expectedYaml: string,
     * }>
     */
    public static function goldenMatrixProvider(): iterable
    {
        $v4Dns = ['1.1.1.1', '8.8.8.8'];
        $v6Dns = ['2606:4700:4700::1111', '2001:4860:4860::8888'];
        $dualDns = ['1.1.1.1', '8.8.8.8', '2606:4700:4700::1111', '2001:4860:4860::8888'];

        $routedV4 = new GuestAddress(
            family: 4,
            address: '198.51.100.110',
            prefix: 32,
            gateway: NetworkConstants::ROUTED_GUEST_GATEWAY,
            onLink: true,
        );
        $routedV6 = new GuestAddress(
            family: 6,
            address: '2001:db8:100::20',
            prefix: 128,
            gateway: NetworkConstants::ROUTED_GUEST_GATEWAY_V6,
            onLink: true,
        );

        $bridgedV4 = new GuestAddress(
            family: 4,
            address: '198.51.100.50',
            prefix: 24,
            gateway: '198.51.100.1',
            onLink: false,
        );
        $bridgedV6 = new GuestAddress(
            family: 6,
            address: '2001:db8:200::50',
            prefix: 64,
            gateway: 'fe80::1',
            onLink: false,
        );

        $macvlanV4 = new GuestAddress(
            family: 4,
            address: '203.0.113.40',
            prefix: 25,
            gateway: '203.0.113.1',
            onLink: false,
        );
        $macvlanV6 = new GuestAddress(
            family: 6,
            address: '2001:db8:300::40',
            prefix: 64,
            gateway: 'fe80::1',
            onLink: false,
        );

        $stacks = [
            'ipv4-only' => ['addresses' => [$routedV4], 'dns' => $v4Dns],
            'ipv6-only-config-unit' => ['addresses' => [$routedV6], 'dns' => $v6Dns],
            'dual-stack' => ['addresses' => [$routedV4, $routedV6], 'dns' => $dualDns],
        ];

        $l2Stacks = [
            'bridged' => [
                'ipv4-only' => ['addresses' => [$bridgedV4], 'dns' => $v4Dns],
                'ipv6-only-config-unit' => ['addresses' => [$bridgedV6], 'dns' => $v6Dns],
                'dual-stack' => ['addresses' => [$bridgedV4, $bridgedV6], 'dns' => $dualDns],
            ],
            'macvlan' => [
                'ipv4-only' => ['addresses' => [$macvlanV4], 'dns' => $v4Dns],
                'ipv6-only-config-unit' => ['addresses' => [$macvlanV6], 'dns' => $v6Dns],
                'dual-stack' => ['addresses' => [$macvlanV4, $macvlanV6], 'dns' => $dualDns],
            ],
        ];

        foreach (self::adapterMap() as $osKey => $adapterClass) {
            foreach (['virtual-machine', 'container'] as $instanceType) {
                foreach ($stacks as $stackKey => $stack) {
                    yield sprintf('%s / routed / %s / %s', $osKey, $stackKey, $instanceType) => [
                        'adapterClass' => $adapterClass,
                        'spec' => new GuestNetworkSpec(
                            mac: self::MAC,
                            instanceType: InstanceType::from($instanceType),
                            mode: NetworkMode::Routed,
                            addresses: $stack['addresses'],
                            dnsServers: $stack['dns'],
                        ),
                        'expectedYaml' => self::routedGoldenYaml($osKey, $stackKey, $instanceType),
                    ];
                }

                foreach ($l2Stacks as $mode => $modeStacks) {
                    foreach ($modeStacks as $stackKey => $stack) {
                        yield sprintf('%s / %s / %s / %s', $osKey, $mode, $stackKey, $instanceType) => [
                            'adapterClass' => $adapterClass,
                            'spec' => new GuestNetworkSpec(
                                mac: self::MAC,
                                instanceType: InstanceType::from($instanceType),
                                mode: NetworkMode::from($mode),
                                addresses: $stack['addresses'],
                                dnsServers: $stack['dns'],
                            ),
                            'expectedYaml' => self::l2GoldenYaml($mode, $stackKey, $instanceType),
                        ];
                    }
                }
            }
        }
    }

    /**
     * @param  class-string<AbstractLinuxCloudInitOsAdapter>  $adapterClass
     */
    #[DataProvider('goldenMatrixProvider')]
    public function test_builds_exact_golden_netplan_yaml(
        string $adapterClass,
        GuestNetworkSpec $spec,
        string $expectedYaml,
    ): void {
        $adapter = new $adapterClass;
        $actual = $adapter->buildNetworkConfig($spec);

        $this->assertSame($expectedYaml, $actual);

        $parsed = Yaml::parse((string) $actual);
        $this->assertIsArray($parsed);
        $this->assertSame(2, $parsed['network']['version'] ?? null);
    }

    public function test_ipv4_only_output_omits_accept_ra(): void
    {
        foreach (self::adapterMap() as $adapterClass) {
            $adapter = new $adapterClass;

            $routedSpec = new GuestNetworkSpec(
                mac: self::MAC,
                instanceType: InstanceType::VirtualMachine,
                mode: NetworkMode::Routed,
                addresses: [
                    new GuestAddress(
                        family: 4,
                        address: '198.51.100.110',
                        prefix: 32,
                        gateway: NetworkConstants::ROUTED_GUEST_GATEWAY,
                        onLink: true,
                    ),
                ],
                dnsServers: ['1.1.1.1'],
            );

            $routedYaml = $adapter->buildNetworkConfig($routedSpec);
            $this->assertNotNull($routedYaml);
            $this->assertStringNotContainsString('accept-ra', $routedYaml);

            $bridgedSpec = new GuestNetworkSpec(
                mac: self::MAC,
                instanceType: InstanceType::Container,
                mode: NetworkMode::Bridged,
                addresses: [
                    new GuestAddress(
                        family: 4,
                        address: '198.51.100.50',
                        prefix: 24,
                        gateway: '198.51.100.1',
                        onLink: false,
                    ),
                ],
                dnsServers: ['1.1.1.1'],
            );

            $bridgedYaml = $adapter->buildNetworkConfig($bridgedSpec);
            $this->assertNotNull($bridgedYaml);
            $this->assertStringNotContainsString('accept-ra', $bridgedYaml);
        }
    }

    public function test_returns_null_when_addresses_are_empty(): void
    {
        foreach (self::adapterMap() as $adapterClass) {
            $adapter = new $adapterClass;

            $spec = new GuestNetworkSpec(
                mac: self::MAC,
                instanceType: InstanceType::VirtualMachine,
                mode: NetworkMode::Routed,
                addresses: [],
                dnsServers: ['1.1.1.1'],
            );

            $this->assertNull($adapter->buildNetworkConfig($spec));
        }
    }

    public function test_omits_routes_when_bridged_or_macvlan_has_no_gateway(): void
    {
        foreach (self::adapterMap() as $adapterClass) {
            $adapter = new $adapterClass;

            foreach (['bridged', 'macvlan'] as $mode) {
                $spec = new GuestNetworkSpec(
                    mac: self::MAC,
                    instanceType: InstanceType::VirtualMachine,
                    mode: NetworkMode::from($mode),
                    addresses: [
                        new GuestAddress(
                            family: 4,
                            address: '198.51.100.50',
                            prefix: 24,
                            gateway: null,
                            onLink: false,
                        ),
                        new GuestAddress(
                            family: 6,
                            address: '2001:db8:200::50',
                            prefix: 64,
                            gateway: null,
                            onLink: false,
                        ),
                    ],
                    dnsServers: ['1.1.1.1', '2606:4700:4700::1111'],
                );

                $yaml = $adapter->buildNetworkConfig($spec);
                $this->assertSame(<<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      match:
        macaddress: '02:54:00:00:00:25'
      set-name: eth0
      addresses:
        - 198.51.100.50/24
        - '2001:db8:200::50/64'
      accept-ra: false
      nameservers:
        addresses:
          - 1.1.1.1
          - '2606:4700:4700::1111'
YAML."\n", $yaml);
            }
        }
    }

    public function test_respects_network_ipv6_accept_ra_config_for_l2_modes_and_keeps_routed_false(): void
    {
        config(['network.ipv6_accept_ra' => true]);

        foreach (self::adapterMap() as $adapterClass) {
            $adapter = new $adapterClass;

            foreach (['bridged', 'macvlan'] as $mode) {
                $l2Spec = new GuestNetworkSpec(
                    mac: self::MAC,
                    instanceType: InstanceType::VirtualMachine,
                    mode: NetworkMode::from($mode),
                    addresses: [
                        new GuestAddress(
                            family: 6,
                            address: '2001:db8:200::50',
                            prefix: 64,
                            gateway: 'fe80::1',
                            onLink: false,
                        ),
                    ],
                    dnsServers: ['2606:4700:4700::1111'],
                );

                $this->assertSame(<<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      match:
        macaddress: '02:54:00:00:00:25'
      set-name: eth0
      addresses:
        - '2001:db8:200::50/64'
      routes:
        -
          to: '::/0'
          via: 'fe80::1'
      accept-ra: true
      nameservers:
        addresses:
          - '2606:4700:4700::1111'
YAML."\n", $adapter->buildNetworkConfig($l2Spec));
            }

            $routedSpec = new GuestNetworkSpec(
                mac: self::MAC,
                instanceType: InstanceType::VirtualMachine,
                mode: NetworkMode::Routed,
                addresses: [
                    new GuestAddress(
                        family: 6,
                        address: '2001:db8:100::20',
                        prefix: 128,
                        gateway: NetworkConstants::ROUTED_GUEST_GATEWAY_V6,
                        onLink: true,
                    ),
                ],
                dnsServers: ['2606:4700:4700::1111'],
            );

            $this->assertSame(<<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      match:
        macaddress: '02:54:00:00:00:25'
      set-name: eth0
      addresses:
        - '2001:db8:100::20/128'
      routes:
        -
          to: '::/0'
          via: 'fe80::1'
          on-link: true
      accept-ra: false
      nameservers:
        addresses:
          - '2606:4700:4700::1111'
YAML."\n", $adapter->buildNetworkConfig($routedSpec));
        }
    }

    public function test_bridged_and_macvlan_emit_on_link_when_guest_address_sets_on_link_true(): void
    {
        foreach (self::adapterMap() as $adapterClass) {
            $adapter = new $adapterClass;

            foreach (['bridged', 'macvlan'] as $mode) {
                $spec = new GuestNetworkSpec(
                    mac: self::MAC,
                    instanceType: InstanceType::Container,
                    mode: NetworkMode::from($mode),
                    addresses: [
                        new GuestAddress(
                            family: 4,
                            address: '198.51.100.50',
                            prefix: 24,
                            gateway: '198.51.100.1',
                            onLink: true,
                        ),
                        new GuestAddress(
                            family: 6,
                            address: '2001:db8:200::50',
                            prefix: 64,
                            gateway: 'fe80::1',
                            onLink: true,
                        ),
                    ],
                    dnsServers: ['1.1.1.1', '2606:4700:4700::1111'],
                );

                $this->assertSame(<<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      addresses:
        - 198.51.100.50/24
        - '2001:db8:200::50/64'
      routes:
        -
          to: 0.0.0.0/0
          via: 198.51.100.1
          on-link: true
        -
          to: '::/0'
          via: 'fe80::1'
          on-link: true
      accept-ra: false
      nameservers:
        addresses:
          - 1.1.1.1
          - '2606:4700:4700::1111'
YAML."\n", $adapter->buildNetworkConfig($spec));
            }
        }
    }

    public function test_routed_ipv6_always_emits_on_link_and_defaults_to_fe80_gateway(): void
    {
        foreach (self::adapterMap() as $adapterClass) {
            $adapter = new $adapterClass;

            $spec = new GuestNetworkSpec(
                mac: self::MAC,
                instanceType: InstanceType::Container,
                mode: NetworkMode::Routed,
                addresses: [
                    new GuestAddress(
                        family: 6,
                        address: '2001:db8:100::20',
                        prefix: 128,
                        gateway: null,
                        onLink: false,
                    ),
                ],
                dnsServers: ['2606:4700:4700::1111'],
            );

            $this->assertSame(<<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      addresses:
        - '2001:db8:100::20/128'
      routes:
        -
          to: '::/0'
          via: 'fe80::1'
          on-link: true
      accept-ra: false
      nameservers:
        addresses:
          - '2606:4700:4700::1111'
YAML."\n", $adapter->buildNetworkConfig($spec));
        }
    }

    private static function routedGoldenYaml(string $osKey, string $stackKey, string $instanceType): string
    {
        $profile = match ($osKey) {
            'ubuntu' => 'ubuntu',
            'suse' => 'suse',
            default => 'host_route',
        };

        return match ([$profile, $stackKey, $instanceType]) {
            ['ubuntu', 'ipv4-only', 'virtual-machine'] => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      match:
        macaddress: '02:54:00:00:00:25'
      set-name: eth0
      addresses:
        - 198.51.100.110/32
      routes:
        -
          to: 0.0.0.0/0
          via: 169.254.0.1
          on-link: true
      nameservers:
        addresses:
          - 1.1.1.1
          - 8.8.8.8
YAML."\n",
            ['ubuntu', 'ipv4-only', 'container'] => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      addresses:
        - 198.51.100.110/32
      routes:
        -
          to: 0.0.0.0/0
          via: 169.254.0.1
          on-link: true
      nameservers:
        addresses:
          - 1.1.1.1
          - 8.8.8.8
YAML."\n",
            ['ubuntu', 'dual-stack', 'virtual-machine'] => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      match:
        macaddress: '02:54:00:00:00:25'
      set-name: eth0
      addresses:
        - 198.51.100.110/32
        - '2001:db8:100::20/128'
      routes:
        -
          to: 0.0.0.0/0
          via: 169.254.0.1
          on-link: true
        -
          to: '::/0'
          via: 'fe80::1'
          on-link: true
      accept-ra: false
      nameservers:
        addresses:
          - 1.1.1.1
          - 8.8.8.8
          - '2606:4700:4700::1111'
          - '2001:4860:4860::8888'
YAML."\n",
            ['ubuntu', 'dual-stack', 'container'] => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      addresses:
        - 198.51.100.110/32
        - '2001:db8:100::20/128'
      routes:
        -
          to: 0.0.0.0/0
          via: 169.254.0.1
          on-link: true
        -
          to: '::/0'
          via: 'fe80::1'
          on-link: true
      accept-ra: false
      nameservers:
        addresses:
          - 1.1.1.1
          - 8.8.8.8
          - '2606:4700:4700::1111'
          - '2001:4860:4860::8888'
YAML."\n",
            ['host_route', 'ipv4-only', 'virtual-machine'] => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      match:
        macaddress: '02:54:00:00:00:25'
      set-name: eth0
      addresses:
        - 198.51.100.110/32
      routes:
        -
          to: 169.254.0.1/32
        -
          to: 0.0.0.0/0
          via: 169.254.0.1
      nameservers:
        addresses:
          - 1.1.1.1
          - 8.8.8.8
YAML."\n",
            ['host_route', 'ipv4-only', 'container'] => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      addresses:
        - 198.51.100.110/32
      routes:
        -
          to: 169.254.0.1/32
        -
          to: 0.0.0.0/0
          via: 169.254.0.1
      nameservers:
        addresses:
          - 1.1.1.1
          - 8.8.8.8
YAML."\n",
            ['host_route', 'dual-stack', 'virtual-machine'] => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      match:
        macaddress: '02:54:00:00:00:25'
      set-name: eth0
      addresses:
        - 198.51.100.110/32
        - '2001:db8:100::20/128'
      routes:
        -
          to: 169.254.0.1/32
        -
          to: 0.0.0.0/0
          via: 169.254.0.1
        -
          to: '::/0'
          via: 'fe80::1'
          on-link: true
      accept-ra: false
      nameservers:
        addresses:
          - 1.1.1.1
          - 8.8.8.8
          - '2606:4700:4700::1111'
          - '2001:4860:4860::8888'
YAML."\n",
            ['host_route', 'dual-stack', 'container'] => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      addresses:
        - 198.51.100.110/32
        - '2001:db8:100::20/128'
      routes:
        -
          to: 169.254.0.1/32
        -
          to: 0.0.0.0/0
          via: 169.254.0.1
        -
          to: '::/0'
          via: 'fe80::1'
          on-link: true
      accept-ra: false
      nameservers:
        addresses:
          - 1.1.1.1
          - 8.8.8.8
          - '2606:4700:4700::1111'
          - '2001:4860:4860::8888'
YAML."\n",
            ['suse', 'ipv4-only', 'virtual-machine'] => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      match:
        macaddress: '02:54:00:00:00:25'
      set-name: eth0
      addresses:
        - 198.51.100.110/32
      routes:
        -
          to: 0.0.0.0/0
          via: 169.254.0.1
      nameservers:
        addresses:
          - 1.1.1.1
          - 8.8.8.8
YAML."\n",
            ['suse', 'ipv4-only', 'container'] => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      addresses:
        - 198.51.100.110/32
      routes:
        -
          to: 0.0.0.0/0
          via: 169.254.0.1
      nameservers:
        addresses:
          - 1.1.1.1
          - 8.8.8.8
YAML."\n",
            ['suse', 'dual-stack', 'virtual-machine'] => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      match:
        macaddress: '02:54:00:00:00:25'
      set-name: eth0
      addresses:
        - 198.51.100.110/32
        - '2001:db8:100::20/128'
      routes:
        -
          to: 0.0.0.0/0
          via: 169.254.0.1
        -
          to: '::/0'
          via: 'fe80::1'
          on-link: true
      accept-ra: false
      nameservers:
        addresses:
          - 1.1.1.1
          - 8.8.8.8
          - '2606:4700:4700::1111'
          - '2001:4860:4860::8888'
YAML."\n",
            ['suse', 'dual-stack', 'container'] => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      addresses:
        - 198.51.100.110/32
        - '2001:db8:100::20/128'
      routes:
        -
          to: 0.0.0.0/0
          via: 169.254.0.1
        -
          to: '::/0'
          via: 'fe80::1'
          on-link: true
      accept-ra: false
      nameservers:
        addresses:
          - 1.1.1.1
          - 8.8.8.8
          - '2606:4700:4700::1111'
          - '2001:4860:4860::8888'
YAML."\n",
            [$profile, 'ipv6-only-config-unit', 'virtual-machine'] => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      match:
        macaddress: '02:54:00:00:00:25'
      set-name: eth0
      addresses:
        - '2001:db8:100::20/128'
      routes:
        -
          to: '::/0'
          via: 'fe80::1'
          on-link: true
      accept-ra: false
      nameservers:
        addresses:
          - '2606:4700:4700::1111'
          - '2001:4860:4860::8888'
YAML."\n",
            [$profile, 'ipv6-only-config-unit', 'container'] => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      addresses:
        - '2001:db8:100::20/128'
      routes:
        -
          to: '::/0'
          via: 'fe80::1'
          on-link: true
      accept-ra: false
      nameservers:
        addresses:
          - '2606:4700:4700::1111'
          - '2001:4860:4860::8888'
YAML."\n",
        };
    }

    private static function l2GoldenYaml(string $mode, string $stackKey, string $instanceType): string
    {
        return match ([$mode, $stackKey, $instanceType]) {
            ['bridged', 'ipv4-only', 'virtual-machine'] => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      match:
        macaddress: '02:54:00:00:00:25'
      set-name: eth0
      addresses:
        - 198.51.100.50/24
      routes:
        -
          to: 0.0.0.0/0
          via: 198.51.100.1
      nameservers:
        addresses:
          - 1.1.1.1
          - 8.8.8.8
YAML."\n",
            ['bridged', 'ipv4-only', 'container'] => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      addresses:
        - 198.51.100.50/24
      routes:
        -
          to: 0.0.0.0/0
          via: 198.51.100.1
      nameservers:
        addresses:
          - 1.1.1.1
          - 8.8.8.8
YAML."\n",
            ['bridged', 'ipv6-only-config-unit', 'virtual-machine'] => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      match:
        macaddress: '02:54:00:00:00:25'
      set-name: eth0
      addresses:
        - '2001:db8:200::50/64'
      routes:
        -
          to: '::/0'
          via: 'fe80::1'
      accept-ra: false
      nameservers:
        addresses:
          - '2606:4700:4700::1111'
          - '2001:4860:4860::8888'
YAML."\n",
            ['bridged', 'ipv6-only-config-unit', 'container'] => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      addresses:
        - '2001:db8:200::50/64'
      routes:
        -
          to: '::/0'
          via: 'fe80::1'
      accept-ra: false
      nameservers:
        addresses:
          - '2606:4700:4700::1111'
          - '2001:4860:4860::8888'
YAML."\n",
            ['bridged', 'dual-stack', 'virtual-machine'] => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      match:
        macaddress: '02:54:00:00:00:25'
      set-name: eth0
      addresses:
        - 198.51.100.50/24
        - '2001:db8:200::50/64'
      routes:
        -
          to: 0.0.0.0/0
          via: 198.51.100.1
        -
          to: '::/0'
          via: 'fe80::1'
      accept-ra: false
      nameservers:
        addresses:
          - 1.1.1.1
          - 8.8.8.8
          - '2606:4700:4700::1111'
          - '2001:4860:4860::8888'
YAML."\n",
            ['bridged', 'dual-stack', 'container'] => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      addresses:
        - 198.51.100.50/24
        - '2001:db8:200::50/64'
      routes:
        -
          to: 0.0.0.0/0
          via: 198.51.100.1
        -
          to: '::/0'
          via: 'fe80::1'
      accept-ra: false
      nameservers:
        addresses:
          - 1.1.1.1
          - 8.8.8.8
          - '2606:4700:4700::1111'
          - '2001:4860:4860::8888'
YAML."\n",
            ['macvlan', 'ipv4-only', 'virtual-machine'] => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      match:
        macaddress: '02:54:00:00:00:25'
      set-name: eth0
      addresses:
        - 203.0.113.40/25
      routes:
        -
          to: 0.0.0.0/0
          via: 203.0.113.1
      nameservers:
        addresses:
          - 1.1.1.1
          - 8.8.8.8
YAML."\n",
            ['macvlan', 'ipv4-only', 'container'] => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      addresses:
        - 203.0.113.40/25
      routes:
        -
          to: 0.0.0.0/0
          via: 203.0.113.1
      nameservers:
        addresses:
          - 1.1.1.1
          - 8.8.8.8
YAML."\n",
            ['macvlan', 'ipv6-only-config-unit', 'virtual-machine'] => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      match:
        macaddress: '02:54:00:00:00:25'
      set-name: eth0
      addresses:
        - '2001:db8:300::40/64'
      routes:
        -
          to: '::/0'
          via: 'fe80::1'
      accept-ra: false
      nameservers:
        addresses:
          - '2606:4700:4700::1111'
          - '2001:4860:4860::8888'
YAML."\n",
            ['macvlan', 'ipv6-only-config-unit', 'container'] => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      addresses:
        - '2001:db8:300::40/64'
      routes:
        -
          to: '::/0'
          via: 'fe80::1'
      accept-ra: false
      nameservers:
        addresses:
          - '2606:4700:4700::1111'
          - '2001:4860:4860::8888'
YAML."\n",
            ['macvlan', 'dual-stack', 'virtual-machine'] => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      match:
        macaddress: '02:54:00:00:00:25'
      set-name: eth0
      addresses:
        - 203.0.113.40/25
        - '2001:db8:300::40/64'
      routes:
        -
          to: 0.0.0.0/0
          via: 203.0.113.1
        -
          to: '::/0'
          via: 'fe80::1'
      accept-ra: false
      nameservers:
        addresses:
          - 1.1.1.1
          - 8.8.8.8
          - '2606:4700:4700::1111'
          - '2001:4860:4860::8888'
YAML."\n",
            ['macvlan', 'dual-stack', 'container'] => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      addresses:
        - 203.0.113.40/25
        - '2001:db8:300::40/64'
      routes:
        -
          to: 0.0.0.0/0
          via: 203.0.113.1
        -
          to: '::/0'
          via: 'fe80::1'
      accept-ra: false
      nameservers:
        addresses:
          - 1.1.1.1
          - 8.8.8.8
          - '2606:4700:4700::1111'
          - '2001:4860:4860::8888'
YAML."\n",
        };
    }
}
