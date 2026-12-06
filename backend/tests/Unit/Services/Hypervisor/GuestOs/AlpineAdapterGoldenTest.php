<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Hypervisor\GuestOs;

use App\Enums\Network\NetworkMode;
use App\Enums\Vm\InstanceType;
use App\Services\Hypervisor\GuestOs\Adapters\AlpineOsAdapter;
use App\ValueObjects\Hypervisor\GuestAddress;
use App\ValueObjects\Hypervisor\GuestNetworkSpec;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class AlpineAdapterGoldenTest extends TestCase
{
    private AlpineOsAdapter $adapter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adapter = new AlpineOsAdapter;
    }

    /**
     * @param  list<GuestAddress>  $addresses
     * @param  list<string>  $dnsServers
     */
    #[DataProvider('goldenNetworkConfigCases')]
    public function test_emits_exact_golden_v1_eni_yaml(
        string $mode,
        string $instanceType,
        array $addresses,
        array $dnsServers,
        string $expectedYaml,
    ): void {
        $spec = new GuestNetworkSpec(
            mac: '02:54:00:00:00:23',
            instanceType: InstanceType::from($instanceType),
            mode: NetworkMode::from($mode),
            addresses: $addresses,
            dnsServers: $dnsServers,
        );

        $actual = $this->adapter->buildNetworkConfig($spec);

        $this->assertSame($expectedYaml, $actual);
    }

    /**
     * @return iterable<string, array{
     *     mode: string,
     *     instanceType: string,
     *     addresses: list<GuestAddress>,
     *     dnsServers: list<string>,
     *     expectedYaml: string,
     * }>
     */
    public static function goldenNetworkConfigCases(): iterable
    {
        $routedV4 = new GuestAddress(4, '198.51.100.113', 32, '169.254.0.1', true);
        $routedV6 = new GuestAddress(6, '2001:db8:100::20', 128, 'fe80::1', true);
        $bridgedV4 = new GuestAddress(4, '192.0.2.50', 24, '192.0.2.1', false);
        $bridgedV6 = new GuestAddress(6, '2001:db8:200::50', 64, 'fe80::1', false);
        $macvlanV4 = new GuestAddress(4, '203.0.113.40', 25, '203.0.113.1', false);
        $macvlanV6 = new GuestAddress(6, '2001:db8:300::40', 64, '2001:db8:300::1', false);

        // Routed: IPv4-only
        yield 'routed / ipv4-only / vm' => [
            'mode' => 'routed',
            'instanceType' => 'virtual-machine',
            'addresses' => [$routedV4],
            'dnsServers' => ['1.1.1.1', '8.8.8.8'],
            'expectedYaml' => <<<'YAML'
version: 1
config:
  -
    type: physical
    name: eth0
    mac_address: '02:54:00:00:00:23'
    subnets:
      -
        type: static
        address: 198.51.100.113/32
        gateway: 169.254.0.1
        dns_nameservers:
          - 1.1.1.1
          - 8.8.8.8

YAML,
        ];

        yield 'routed / ipv4-only / container' => [
            'mode' => 'routed',
            'instanceType' => 'container',
            'addresses' => [$routedV4],
            'dnsServers' => ['1.1.1.1', '8.8.8.8'],
            'expectedYaml' => <<<'YAML'
version: 1
config:
  -
    type: physical
    name: eth0
    subnets:
      -
        type: static
        address: 198.51.100.113/32
        gateway: 169.254.0.1
        dns_nameservers:
          - 1.1.1.1
          - 8.8.8.8

YAML,
        ];

        // Routed: IPv6-only (config unit)
        yield 'routed / ipv6-only-config-unit / vm' => [
            'mode' => 'routed',
            'instanceType' => 'virtual-machine',
            'addresses' => [$routedV6],
            'dnsServers' => ['2606:4700:4700::1111', '2001:4860:4860::8888'],
            'expectedYaml' => <<<'YAML'
version: 1
config:
  -
    type: physical
    name: eth0
    mac_address: '02:54:00:00:00:23'
    subnets:
      -
        type: static6
        address: '2001:db8:100::20/128'
        gateway: 'fe80::1'
        dns_nameservers:
          - '2606:4700:4700::1111'
          - '2001:4860:4860::8888'

YAML,
        ];

        yield 'routed / ipv6-only-config-unit / container' => [
            'mode' => 'routed',
            'instanceType' => 'container',
            'addresses' => [$routedV6],
            'dnsServers' => ['2606:4700:4700::1111', '2001:4860:4860::8888'],
            'expectedYaml' => <<<'YAML'
version: 1
config:
  -
    type: physical
    name: eth0
    subnets:
      -
        type: static6
        address: '2001:db8:100::20/128'
        gateway: 'fe80::1'
        dns_nameservers:
          - '2606:4700:4700::1111'
          - '2001:4860:4860::8888'

YAML,
        ];

        // Routed: dual-stack
        yield 'routed / dual-stack / vm' => [
            'mode' => 'routed',
            'instanceType' => 'virtual-machine',
            'addresses' => [$routedV4, $routedV6],
            'dnsServers' => ['1.1.1.1', '9.9.9.9', '2606:4700:4700::1111'],
            'expectedYaml' => <<<'YAML'
version: 1
config:
  -
    type: physical
    name: eth0
    mac_address: '02:54:00:00:00:23'
    subnets:
      -
        type: static
        address: 198.51.100.113/32
        gateway: 169.254.0.1
        dns_nameservers:
          - 1.1.1.1
          - 9.9.9.9
          - '2606:4700:4700::1111'
      -
        type: static6
        address: '2001:db8:100::20/128'
        gateway: 'fe80::1'
        dns_nameservers:
          - 1.1.1.1
          - 9.9.9.9
          - '2606:4700:4700::1111'

YAML,
        ];

        yield 'routed / dual-stack / container' => [
            'mode' => 'routed',
            'instanceType' => 'container',
            'addresses' => [$routedV4, $routedV6],
            'dnsServers' => ['1.1.1.1', '9.9.9.9', '2606:4700:4700::1111'],
            'expectedYaml' => <<<'YAML'
version: 1
config:
  -
    type: physical
    name: eth0
    subnets:
      -
        type: static
        address: 198.51.100.113/32
        gateway: 169.254.0.1
        dns_nameservers:
          - 1.1.1.1
          - 9.9.9.9
          - '2606:4700:4700::1111'
      -
        type: static6
        address: '2001:db8:100::20/128'
        gateway: 'fe80::1'
        dns_nameservers:
          - 1.1.1.1
          - 9.9.9.9
          - '2606:4700:4700::1111'

YAML,
        ];

        // Bridged: IPv4-only
        yield 'bridged / ipv4-only / vm' => [
            'mode' => 'bridged',
            'instanceType' => 'virtual-machine',
            'addresses' => [$bridgedV4],
            'dnsServers' => ['1.1.1.1', '8.8.8.8'],
            'expectedYaml' => <<<'YAML'
version: 1
config:
  -
    type: physical
    name: eth0
    mac_address: '02:54:00:00:00:23'
    subnets:
      -
        type: static
        address: 192.0.2.50/24
        gateway: 192.0.2.1
        dns_nameservers:
          - 1.1.1.1
          - 8.8.8.8

YAML,
        ];

        yield 'bridged / ipv4-only / container' => [
            'mode' => 'bridged',
            'instanceType' => 'container',
            'addresses' => [$bridgedV4],
            'dnsServers' => ['1.1.1.1', '8.8.8.8'],
            'expectedYaml' => <<<'YAML'
version: 1
config:
  -
    type: physical
    name: eth0
    subnets:
      -
        type: static
        address: 192.0.2.50/24
        gateway: 192.0.2.1
        dns_nameservers:
          - 1.1.1.1
          - 8.8.8.8

YAML,
        ];

        // Bridged: IPv6-only (config unit)
        yield 'bridged / ipv6-only-config-unit / vm' => [
            'mode' => 'bridged',
            'instanceType' => 'virtual-machine',
            'addresses' => [$bridgedV6],
            'dnsServers' => ['2606:4700:4700::1111'],
            'expectedYaml' => <<<'YAML'
version: 1
config:
  -
    type: physical
    name: eth0
    mac_address: '02:54:00:00:00:23'
    subnets:
      -
        type: static6
        address: '2001:db8:200::50/64'
        gateway: 'fe80::1'
        dns_nameservers:
          - '2606:4700:4700::1111'

YAML,
        ];

        yield 'bridged / ipv6-only-config-unit / container' => [
            'mode' => 'bridged',
            'instanceType' => 'container',
            'addresses' => [$bridgedV6],
            'dnsServers' => ['2606:4700:4700::1111'],
            'expectedYaml' => <<<'YAML'
version: 1
config:
  -
    type: physical
    name: eth0
    subnets:
      -
        type: static6
        address: '2001:db8:200::50/64'
        gateway: 'fe80::1'
        dns_nameservers:
          - '2606:4700:4700::1111'

YAML,
        ];

        // Bridged: dual-stack
        yield 'bridged / dual-stack / vm' => [
            'mode' => 'bridged',
            'instanceType' => 'virtual-machine',
            'addresses' => [$bridgedV4, $bridgedV6],
            'dnsServers' => ['1.1.1.1', '8.8.8.8', '2606:4700:4700::1111', '2001:4860:4860::8888'],
            'expectedYaml' => <<<'YAML'
version: 1
config:
  -
    type: physical
    name: eth0
    mac_address: '02:54:00:00:00:23'
    subnets:
      -
        type: static
        address: 192.0.2.50/24
        gateway: 192.0.2.1
        dns_nameservers:
          - 1.1.1.1
          - 8.8.8.8
          - '2606:4700:4700::1111'
          - '2001:4860:4860::8888'
      -
        type: static6
        address: '2001:db8:200::50/64'
        gateway: 'fe80::1'
        dns_nameservers:
          - 1.1.1.1
          - 8.8.8.8
          - '2606:4700:4700::1111'
          - '2001:4860:4860::8888'

YAML,
        ];

        yield 'bridged / dual-stack / container' => [
            'mode' => 'bridged',
            'instanceType' => 'container',
            'addresses' => [$bridgedV4, $bridgedV6],
            'dnsServers' => ['1.1.1.1', '8.8.8.8', '2606:4700:4700::1111', '2001:4860:4860::8888'],
            'expectedYaml' => <<<'YAML'
version: 1
config:
  -
    type: physical
    name: eth0
    subnets:
      -
        type: static
        address: 192.0.2.50/24
        gateway: 192.0.2.1
        dns_nameservers:
          - 1.1.1.1
          - 8.8.8.8
          - '2606:4700:4700::1111'
          - '2001:4860:4860::8888'
      -
        type: static6
        address: '2001:db8:200::50/64'
        gateway: 'fe80::1'
        dns_nameservers:
          - 1.1.1.1
          - 8.8.8.8
          - '2606:4700:4700::1111'
          - '2001:4860:4860::8888'

YAML,
        ];

        // Macvlan: IPv4-only
        yield 'macvlan / ipv4-only / vm' => [
            'mode' => 'macvlan',
            'instanceType' => 'virtual-machine',
            'addresses' => [$macvlanV4],
            'dnsServers' => ['9.9.9.9'],
            'expectedYaml' => <<<'YAML'
version: 1
config:
  -
    type: physical
    name: eth0
    mac_address: '02:54:00:00:00:23'
    subnets:
      -
        type: static
        address: 203.0.113.40/25
        gateway: 203.0.113.1
        dns_nameservers:
          - 9.9.9.9

YAML,
        ];

        yield 'macvlan / ipv4-only / container' => [
            'mode' => 'macvlan',
            'instanceType' => 'container',
            'addresses' => [$macvlanV4],
            'dnsServers' => ['9.9.9.9'],
            'expectedYaml' => <<<'YAML'
version: 1
config:
  -
    type: physical
    name: eth0
    subnets:
      -
        type: static
        address: 203.0.113.40/25
        gateway: 203.0.113.1
        dns_nameservers:
          - 9.9.9.9

YAML,
        ];

        // Macvlan: IPv6-only (config unit)
        yield 'macvlan / ipv6-only-config-unit / vm' => [
            'mode' => 'macvlan',
            'instanceType' => 'virtual-machine',
            'addresses' => [$macvlanV6],
            'dnsServers' => ['2001:4860:4860::8888'],
            'expectedYaml' => <<<'YAML'
version: 1
config:
  -
    type: physical
    name: eth0
    mac_address: '02:54:00:00:00:23'
    subnets:
      -
        type: static6
        address: '2001:db8:300::40/64'
        gateway: '2001:db8:300::1'
        dns_nameservers:
          - '2001:4860:4860::8888'

YAML,
        ];

        yield 'macvlan / ipv6-only-config-unit / container' => [
            'mode' => 'macvlan',
            'instanceType' => 'container',
            'addresses' => [$macvlanV6],
            'dnsServers' => ['2001:4860:4860::8888'],
            'expectedYaml' => <<<'YAML'
version: 1
config:
  -
    type: physical
    name: eth0
    subnets:
      -
        type: static6
        address: '2001:db8:300::40/64'
        gateway: '2001:db8:300::1'
        dns_nameservers:
          - '2001:4860:4860::8888'

YAML,
        ];

        // Macvlan: dual-stack
        yield 'macvlan / dual-stack / vm' => [
            'mode' => 'macvlan',
            'instanceType' => 'virtual-machine',
            'addresses' => [$macvlanV4, $macvlanV6],
            'dnsServers' => ['9.9.9.9', '2001:4860:4860::8888'],
            'expectedYaml' => <<<'YAML'
version: 1
config:
  -
    type: physical
    name: eth0
    mac_address: '02:54:00:00:00:23'
    subnets:
      -
        type: static
        address: 203.0.113.40/25
        gateway: 203.0.113.1
        dns_nameservers:
          - 9.9.9.9
          - '2001:4860:4860::8888'
      -
        type: static6
        address: '2001:db8:300::40/64'
        gateway: '2001:db8:300::1'
        dns_nameservers:
          - 9.9.9.9
          - '2001:4860:4860::8888'

YAML,
        ];

        yield 'macvlan / dual-stack / container' => [
            'mode' => 'macvlan',
            'instanceType' => 'container',
            'addresses' => [$macvlanV4, $macvlanV6],
            'dnsServers' => ['9.9.9.9', '2001:4860:4860::8888'],
            'expectedYaml' => <<<'YAML'
version: 1
config:
  -
    type: physical
    name: eth0
    subnets:
      -
        type: static
        address: 203.0.113.40/25
        gateway: 203.0.113.1
        dns_nameservers:
          - 9.9.9.9
          - '2001:4860:4860::8888'
      -
        type: static6
        address: '2001:db8:300::40/64'
        gateway: '2001:db8:300::1'
        dns_nameservers:
          - 9.9.9.9
          - '2001:4860:4860::8888'

YAML,
        ];
    }

    public function test_returns_null_when_addresses_are_empty(): void
    {
        foreach (['virtual-machine', 'container'] as $instanceType) {
            $spec = new GuestNetworkSpec(
                mac: '02:54:00:00:00:23',
                instanceType: InstanceType::from($instanceType),
                mode: NetworkMode::Routed,
                addresses: [],
                dnsServers: ['1.1.1.1'],
            );

            $this->assertNull($this->adapter->buildNetworkConfig($spec));
        }
    }

    public function test_ipv4_only_build_network_config_preserves_v1_eni_output(): void
    {
        $routedVmSpec = new GuestNetworkSpec(
            mac: '02:54:00:00:00:23',
            instanceType: InstanceType::VirtualMachine,
            mode: NetworkMode::Routed,
            addresses: [new GuestAddress(4, '198.51.100.113', 32, '169.254.0.1', true)],
            dnsServers: ['1.1.1.1'],
        );

        $routedParsed = Yaml::parse((string) $this->adapter->buildNetworkConfig($routedVmSpec));
        $this->assertSame(1, $routedParsed['version'] ?? null);
        $this->assertSame('02:54:00:00:00:23', $routedParsed['config'][0]['mac_address'] ?? null);
        $this->assertSame([
            [
                'type' => 'static',
                'address' => '198.51.100.113/32',
                'gateway' => '169.254.0.1',
                'dns_nameservers' => ['1.1.1.1'],
            ],
        ], $routedParsed['config'][0]['subnets'] ?? null);

        $subnetContainerSpec = new GuestNetworkSpec(
            mac: '02:54:00:00:00:23',
            instanceType: InstanceType::Container,
            mode: NetworkMode::Bridged,
            addresses: [new GuestAddress(4, '192.0.2.50', 24, '192.0.2.1', false)],
            dnsServers: [],
        );

        $subnetParsed = Yaml::parse((string) $this->adapter->buildNetworkConfig($subnetContainerSpec));
        $this->assertSame(1, $subnetParsed['version'] ?? null);
        $this->assertArrayNotHasKey('mac_address', $subnetParsed['config'][0] ?? []);
        $this->assertSame([
            [
                'type' => 'static',
                'address' => '192.0.2.50/24',
                'gateway' => '192.0.2.1',
                'dns_nameservers' => ['1.1.1.1', '8.8.8.8'],
            ],
        ], $subnetParsed['config'][0]['subnets'] ?? null);
    }

    public function test_routed_defaults_to_link_local_gateways_and_normalizes_empty_dns(): void
    {
        $spec = new GuestNetworkSpec(
            mac: '02:54:00:00:00:23',
            instanceType: InstanceType::VirtualMachine,
            mode: NetworkMode::Routed,
            addresses: [
                new GuestAddress(4, '198.51.100.113', 32, null, true),
                new GuestAddress(6, '2001:db8:100::20', 128, '   ', true),
            ],
            dnsServers: [],
        );

        $expected = <<<'YAML'
version: 1
config:
  -
    type: physical
    name: eth0
    mac_address: '02:54:00:00:00:23'
    subnets:
      -
        type: static
        address: 198.51.100.113/32
        gateway: 169.254.0.1
        dns_nameservers:
          - 1.1.1.1
          - 8.8.8.8
      -
        type: static6
        address: '2001:db8:100::20/128'
        gateway: 'fe80::1'
        dns_nameservers:
          - 1.1.1.1
          - 8.8.8.8

YAML;

        $this->assertSame($expected, $this->adapter->buildNetworkConfig($spec));
    }

    public function test_bridged_and_macvlan_omit_gateway_when_absent(): void
    {
        foreach (['bridged', 'macvlan'] as $mode) {
            $spec = new GuestNetworkSpec(
                mac: '02:54:00:00:00:23',
                instanceType: InstanceType::Container,
                mode: NetworkMode::from($mode),
                addresses: [
                    new GuestAddress(4, '192.0.2.50', 24, null, false),
                    new GuestAddress(6, '2001:db8:200::50', 64, ' ', false),
                ],
                dnsServers: ['1.0.0.1'],
            );

            $expected = <<<'YAML'
version: 1
config:
  -
    type: physical
    name: eth0
    subnets:
      -
        type: static
        address: 192.0.2.50/24
        dns_nameservers:
          - 1.0.0.1
      -
        type: static6
        address: '2001:db8:200::50/64'
        dns_nameservers:
          - 1.0.0.1

YAML;

            $this->assertSame($expected, $this->adapter->buildNetworkConfig($spec));
        }
    }
}
