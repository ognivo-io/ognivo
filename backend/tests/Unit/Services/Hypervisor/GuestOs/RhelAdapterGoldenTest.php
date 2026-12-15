<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Hypervisor\GuestOs;

use App\Enums\Network\NetworkMode;
use App\Enums\Vm\InstanceType;
use App\Services\Hypervisor\GuestOs\Adapters\RhelOsAdapter;
use App\Support\Network\NetworkConstants;
use App\ValueObjects\Hypervisor\GuestAddress;
use App\ValueObjects\Hypervisor\GuestNetworkSpec;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

final class RhelAdapterGoldenTest extends TestCase
{
    private RhelOsAdapter $adapter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adapter = new RhelOsAdapter;
    }

    /**
     * @return array<string, array{spec: GuestNetworkSpec, expectedYaml: string}>
     */
    public static function goldenMatrixProvider(): array
    {
        $mac = '02:54:00:00:00:22';
        $v4Dns = ['1.1.1.1', '8.8.8.8'];
        $v6Dns = ['2606:4700:4700::1111', '2001:4860:4860::8888'];
        $dualDns = ['1.1.1.1', '8.8.8.8', '2606:4700:4700::1111', '2001:4860:4860::8888'];

        $routedV4 = new GuestAddress(
            family: 4,
            address: '198.51.100.112',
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

        $l2V4 = new GuestAddress(
            family: 4,
            address: '198.51.100.50',
            prefix: 24,
            gateway: '198.51.100.1',
            onLink: false,
        );
        $l2V6 = new GuestAddress(
            family: 6,
            address: '2001:db8:200::50',
            prefix: 64,
            gateway: 'fe80::1',
            onLink: false,
        );

        return [
            'routed / ipv4-only / virtual-machine' => [
                'spec' => new GuestNetworkSpec(
                    mac: $mac,
                    instanceType: InstanceType::VirtualMachine,
                    mode: NetworkMode::Routed,
                    addresses: [$routedV4],
                    dnsServers: $v4Dns,
                ),
                'expectedYaml' => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      match:
        macaddress: '02:54:00:00:00:22'
      set-name: eth0
      addresses:
        - 198.51.100.112/32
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
            ],
            'routed / ipv4-only / container' => [
                'spec' => new GuestNetworkSpec(
                    mac: $mac,
                    instanceType: InstanceType::Container,
                    mode: NetworkMode::Routed,
                    addresses: [$routedV4],
                    dnsServers: $v4Dns,
                ),
                'expectedYaml' => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      addresses:
        - 198.51.100.112/32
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
            ],
            'routed / ipv6-only-config-unit / virtual-machine' => [
                'spec' => new GuestNetworkSpec(
                    mac: $mac,
                    instanceType: InstanceType::VirtualMachine,
                    mode: NetworkMode::Routed,
                    addresses: [$routedV6],
                    dnsServers: $v6Dns,
                ),
                'expectedYaml' => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      match:
        macaddress: '02:54:00:00:00:22'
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
            ],
            'routed / ipv6-only-config-unit / container' => [
                'spec' => new GuestNetworkSpec(
                    mac: $mac,
                    instanceType: InstanceType::Container,
                    mode: NetworkMode::Routed,
                    addresses: [$routedV6],
                    dnsServers: $v6Dns,
                ),
                'expectedYaml' => <<<'YAML'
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
            ],
            'routed / dual-stack / virtual-machine' => [
                'spec' => new GuestNetworkSpec(
                    mac: $mac,
                    instanceType: InstanceType::VirtualMachine,
                    mode: NetworkMode::Routed,
                    addresses: [$routedV4, $routedV6],
                    dnsServers: $dualDns,
                ),
                'expectedYaml' => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      match:
        macaddress: '02:54:00:00:00:22'
      set-name: eth0
      addresses:
        - 198.51.100.112/32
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
            ],
            'routed / dual-stack / container' => [
                'spec' => new GuestNetworkSpec(
                    mac: $mac,
                    instanceType: InstanceType::Container,
                    mode: NetworkMode::Routed,
                    addresses: [$routedV4, $routedV6],
                    dnsServers: $dualDns,
                ),
                'expectedYaml' => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      addresses:
        - 198.51.100.112/32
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
            ],
            'bridged / ipv4-only / virtual-machine' => [
                'spec' => new GuestNetworkSpec(
                    mac: $mac,
                    instanceType: InstanceType::VirtualMachine,
                    mode: NetworkMode::Bridged,
                    addresses: [$l2V4],
                    dnsServers: $v4Dns,
                ),
                'expectedYaml' => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      match:
        macaddress: '02:54:00:00:00:22'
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
            ],
            'bridged / ipv4-only / container' => [
                'spec' => new GuestNetworkSpec(
                    mac: $mac,
                    instanceType: InstanceType::Container,
                    mode: NetworkMode::Bridged,
                    addresses: [$l2V4],
                    dnsServers: $v4Dns,
                ),
                'expectedYaml' => <<<'YAML'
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
            ],
            'bridged / ipv6-only-config-unit / virtual-machine' => [
                'spec' => new GuestNetworkSpec(
                    mac: $mac,
                    instanceType: InstanceType::VirtualMachine,
                    mode: NetworkMode::Bridged,
                    addresses: [$l2V6],
                    dnsServers: $v6Dns,
                ),
                'expectedYaml' => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      match:
        macaddress: '02:54:00:00:00:22'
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
            ],
            'bridged / ipv6-only-config-unit / container' => [
                'spec' => new GuestNetworkSpec(
                    mac: $mac,
                    instanceType: InstanceType::Container,
                    mode: NetworkMode::Bridged,
                    addresses: [$l2V6],
                    dnsServers: $v6Dns,
                ),
                'expectedYaml' => <<<'YAML'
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
            ],
            'bridged / dual-stack / virtual-machine' => [
                'spec' => new GuestNetworkSpec(
                    mac: $mac,
                    instanceType: InstanceType::VirtualMachine,
                    mode: NetworkMode::Bridged,
                    addresses: [$l2V4, $l2V6],
                    dnsServers: $dualDns,
                ),
                'expectedYaml' => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      match:
        macaddress: '02:54:00:00:00:22'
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
            ],
            'bridged / dual-stack / container' => [
                'spec' => new GuestNetworkSpec(
                    mac: $mac,
                    instanceType: InstanceType::Container,
                    mode: NetworkMode::Bridged,
                    addresses: [$l2V4, $l2V6],
                    dnsServers: $dualDns,
                ),
                'expectedYaml' => <<<'YAML'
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
            ],
            'macvlan / ipv4-only / virtual-machine' => [
                'spec' => new GuestNetworkSpec(
                    mac: $mac,
                    instanceType: InstanceType::VirtualMachine,
                    mode: NetworkMode::Macvlan,
                    addresses: [$l2V4],
                    dnsServers: $v4Dns,
                ),
                'expectedYaml' => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      match:
        macaddress: '02:54:00:00:00:22'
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
            ],
            'macvlan / ipv4-only / container' => [
                'spec' => new GuestNetworkSpec(
                    mac: $mac,
                    instanceType: InstanceType::Container,
                    mode: NetworkMode::Macvlan,
                    addresses: [$l2V4],
                    dnsServers: $v4Dns,
                ),
                'expectedYaml' => <<<'YAML'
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
            ],
            'macvlan / ipv6-only-config-unit / virtual-machine' => [
                'spec' => new GuestNetworkSpec(
                    mac: $mac,
                    instanceType: InstanceType::VirtualMachine,
                    mode: NetworkMode::Macvlan,
                    addresses: [$l2V6],
                    dnsServers: $v6Dns,
                ),
                'expectedYaml' => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      match:
        macaddress: '02:54:00:00:00:22'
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
            ],
            'macvlan / ipv6-only-config-unit / container' => [
                'spec' => new GuestNetworkSpec(
                    mac: $mac,
                    instanceType: InstanceType::Container,
                    mode: NetworkMode::Macvlan,
                    addresses: [$l2V6],
                    dnsServers: $v6Dns,
                ),
                'expectedYaml' => <<<'YAML'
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
            ],
            'macvlan / dual-stack / virtual-machine' => [
                'spec' => new GuestNetworkSpec(
                    mac: $mac,
                    instanceType: InstanceType::VirtualMachine,
                    mode: NetworkMode::Macvlan,
                    addresses: [$l2V4, $l2V6],
                    dnsServers: $dualDns,
                ),
                'expectedYaml' => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      match:
        macaddress: '02:54:00:00:00:22'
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
            ],
            'macvlan / dual-stack / container' => [
                'spec' => new GuestNetworkSpec(
                    mac: $mac,
                    instanceType: InstanceType::Container,
                    mode: NetworkMode::Macvlan,
                    addresses: [$l2V4, $l2V6],
                    dnsServers: $dualDns,
                ),
                'expectedYaml' => <<<'YAML'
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
            ],
        ];
    }

    #[DataProvider('goldenMatrixProvider')]
    public function test_builds_exact_golden_netplan_yaml(GuestNetworkSpec $spec, string $expectedYaml): void
    {
        $actual = $this->adapter->buildNetworkConfig($spec);

        $this->assertSame($expectedYaml, $actual);

        $parsed = Yaml::parse((string) $actual);
        $this->assertIsArray($parsed);
        $this->assertSame(2, $parsed['network']['version'] ?? null);
    }

    public function test_ipv4_only_output_omits_accept_ra(): void
    {
        $routedSpec = new GuestNetworkSpec(
            mac: '02:54:00:00:00:22',
            instanceType: InstanceType::VirtualMachine,
            mode: NetworkMode::Routed,
            addresses: [
                new GuestAddress(
                    family: 4,
                    address: '198.51.100.112',
                    prefix: 32,
                    gateway: NetworkConstants::ROUTED_GUEST_GATEWAY,
                    onLink: true,
                ),
            ],
            dnsServers: ['1.1.1.1'],
        );

        $routedYaml = $this->adapter->buildNetworkConfig($routedSpec);
        $this->assertNotNull($routedYaml);
        $this->assertStringNotContainsString('accept-ra', $routedYaml);

        $bridgedSpec = new GuestNetworkSpec(
            mac: '02:54:00:00:00:22',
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

        $bridgedYaml = $this->adapter->buildNetworkConfig($bridgedSpec);
        $this->assertNotNull($bridgedYaml);
        $this->assertStringNotContainsString('accept-ra', $bridgedYaml);
    }

    public function test_returns_null_when_addresses_are_empty(): void
    {
        $spec = new GuestNetworkSpec(
            mac: '02:54:00:00:00:22',
            instanceType: InstanceType::VirtualMachine,
            mode: NetworkMode::Routed,
            addresses: [],
            dnsServers: ['1.1.1.1'],
        );

        $this->assertNull($this->adapter->buildNetworkConfig($spec));
    }

    public function test_omits_routes_when_bridged_or_macvlan_has_no_gateway(): void
    {
        $spec = new GuestNetworkSpec(
            mac: '02:54:00:00:00:22',
            instanceType: InstanceType::VirtualMachine,
            mode: NetworkMode::Bridged,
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

        $yaml = $this->adapter->buildNetworkConfig($spec);
        $this->assertNotNull($yaml);

        $parsed = Yaml::parse($yaml);
        $eth0 = $parsed['network']['ethernets']['eth0'];
        $this->assertArrayNotHasKey('routes', $eth0);
        $this->assertFalse($eth0['accept-ra']);
    }

    public function test_respects_network_ipv6_accept_ra_config_for_l2_modes_and_keeps_routed_false(): void
    {
        config(['network.ipv6_accept_ra' => true]);

        $bridgedSpec = new GuestNetworkSpec(
            mac: '02:54:00:00:00:22',
            instanceType: InstanceType::VirtualMachine,
            mode: NetworkMode::Bridged,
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

        $bridgedParsed = Yaml::parse((string) $this->adapter->buildNetworkConfig($bridgedSpec));
        $this->assertTrue($bridgedParsed['network']['ethernets']['eth0']['accept-ra']);

        $routedSpec = new GuestNetworkSpec(
            mac: '02:54:00:00:00:22',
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

        $routedParsed = Yaml::parse((string) $this->adapter->buildNetworkConfig($routedSpec));
        $this->assertFalse($routedParsed['network']['ethernets']['eth0']['accept-ra']);
    }

    public function test_container_vendor_data_receives_merged_dual_stack_dns(): void
    {
        $this->assertNull($this->adapter->buildVendorData(['1.1.1.1', '2606:4700:4700::1111'], InstanceType::VirtualMachine));

        $vendorData = $this->adapter->buildVendorData(['1.1.1.1', '2606:4700:4700::1111'], InstanceType::Container);
        $this->assertNotNull($vendorData);
        $this->assertStringStartsWith("#cloud-config\n", $vendorData);

        $parsed = Yaml::parse(substr($vendorData, strlen("#cloud-config\n")));
        $this->assertSame('/var/lib/cloud/scripts/per-boot/10-ognivo-net-reconcile.sh', $parsed['write_files'][0]['path'] ?? null);
        $this->assertSame('0755', $parsed['write_files'][0]['permissions'] ?? null);
        $script = (string) ($parsed['write_files'][0]['content'] ?? '');
        $this->assertStringContainsString('DNS_SERVERS="1.1.1.1 2606:4700:4700::1111"', $script);
        $this->assertStringContainsString('05-ognivo-${IFACE}.network', $script);
        $this->assertStringContainsString('GatewayOnLink=yes', $script);
        $this->assertStringContainsString('systemd-resolved', $script);
        $this->assertSame(['/var/lib/cloud/scripts/per-boot/10-ognivo-net-reconcile.sh'], $parsed['runcmd'] ?? null);
    }
}
