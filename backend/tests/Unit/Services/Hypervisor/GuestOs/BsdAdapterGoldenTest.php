<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Hypervisor\GuestOs;

use App\Enums\Network\NetworkMode;
use App\Enums\Vm\InstanceType;
use App\Services\Hypervisor\GuestOs\Adapters\BsdOsAdapter;
use App\ValueObjects\Hypervisor\GuestAddress;
use App\ValueObjects\Hypervisor\GuestNetworkSpec;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

final class BsdAdapterGoldenTest extends TestCase
{
    private BsdOsAdapter $adapter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adapter = new BsdOsAdapter;
    }

    public function test_returns_null_when_addresses_empty(): void
    {
        $spec = new GuestNetworkSpec(
            mac: '02:54:00:00:00:24',
            instanceType: InstanceType::VirtualMachine,
            mode: NetworkMode::Routed,
            addresses: [],
            dnsServers: ['1.1.1.1'],
        );

        $this->assertNull($this->adapter->buildNetworkConfig($spec));
    }

    public function test_routed_ipv4_only_golden_yaml_for_vm_and_container(): void
    {
        $vmSpec = new GuestNetworkSpec(
            mac: '02:54:00:00:00:24',
            instanceType: InstanceType::VirtualMachine,
            mode: NetworkMode::Routed,
            addresses: [
                new GuestAddress(
                    family: 4,
                    address: '198.51.100.114',
                    prefix: 32,
                    gateway: '169.254.0.1',
                    onLink: true,
                ),
            ],
            dnsServers: ['1.1.1.1', '9.9.9.9'],
        );

        $expectedVmYaml = <<<'YAML'
network:
  version: 2
  ethernets:
    vtnet0:
      addresses:
        - 198.51.100.114/32
      routes:
        -
          to: 169.254.0.1/32
        -
          to: 0.0.0.0/0
          via: 169.254.0.1
      nameservers:
        addresses:
          - 1.1.1.1
          - 9.9.9.9

YAML;

        $vmYaml = $this->adapter->buildNetworkConfig($vmSpec);
        $this->assertSame($expectedVmYaml, $vmYaml);

        $containerSpec = new GuestNetworkSpec(
            mac: '02:54:00:00:00:24',
            instanceType: InstanceType::Container,
            mode: NetworkMode::Routed,
            addresses: [
                new GuestAddress(
                    family: 4,
                    address: '198.51.100.114',
                    prefix: 32,
                    gateway: '169.254.0.1',
                    onLink: true,
                ),
            ],
            dnsServers: [],
        );

        $expectedContainerYaml = <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      addresses:
        - 198.51.100.114/32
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

YAML;

        $this->assertSame($expectedContainerYaml, $this->adapter->buildNetworkConfig($containerSpec));
    }

    public function test_routed_ipv6_only_config_unit_golden_yaml(): void
    {
        $spec = new GuestNetworkSpec(
            mac: '02:54:00:00:00:25',
            instanceType: InstanceType::VirtualMachine,
            mode: NetworkMode::Routed,
            addresses: [
                new GuestAddress(
                    family: 6,
                    address: '2001:db8:100::20',
                    prefix: 128,
                    gateway: 'fe80::1',
                    onLink: true,
                ),
            ],
            dnsServers: ['2606:4700:4700::1111', '2001:4860:4860::8888'],
        );

        $expectedYaml = <<<'YAML'
network:
  version: 2
  ethernets:
    vtnet0:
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

YAML;

        $this->assertSame($expectedYaml, $this->adapter->buildNetworkConfig($spec));
    }

    public function test_routed_dual_stack_golden_yaml_for_vm_and_container(): void
    {
        $vmSpec = new GuestNetworkSpec(
            mac: '02:54:00:00:00:26',
            instanceType: InstanceType::VirtualMachine,
            mode: NetworkMode::Routed,
            addresses: [
                new GuestAddress(
                    family: 4,
                    address: '198.51.100.20',
                    prefix: 32,
                    gateway: '169.254.0.1',
                    onLink: true,
                ),
                new GuestAddress(
                    family: 6,
                    address: '2001:db8:100::20',
                    prefix: 128,
                    gateway: 'fe80::1',
                    onLink: true,
                ),
            ],
            dnsServers: ['1.1.1.1', '2606:4700:4700::1111'],
        );

        $expectedVmYaml = <<<'YAML'
network:
  version: 2
  ethernets:
    vtnet0:
      addresses:
        - 198.51.100.20/32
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
          - '2606:4700:4700::1111'

YAML;

        $this->assertSame($expectedVmYaml, $this->adapter->buildNetworkConfig($vmSpec));

        $containerSpec = new GuestNetworkSpec(
            mac: '02:54:00:00:00:26',
            instanceType: InstanceType::Container,
            mode: NetworkMode::Routed,
            addresses: $vmSpec->addresses,
            dnsServers: ['1.1.1.1', '2606:4700:4700::1111'],
        );

        $expectedContainerYaml = <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      addresses:
        - 198.51.100.20/32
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
          - '2606:4700:4700::1111'

YAML;

        $this->assertSame($expectedContainerYaml, $this->adapter->buildNetworkConfig($containerSpec));
    }

    public function test_bridged_ipv4_only_ipv6_only_and_dual_stack_golden_yaml(): void
    {
        $ipv4Spec = new GuestNetworkSpec(
            mac: '02:54:00:00:00:30',
            instanceType: InstanceType::VirtualMachine,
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

        $expectedIpv4Yaml = <<<'YAML'
network:
  version: 2
  ethernets:
    vtnet0:
      addresses:
        - 198.51.100.50/24
      gateway4: 198.51.100.1
      routes:
        -
          to: 0.0.0.0/0
          via: 198.51.100.1
      nameservers:
        addresses:
          - 1.1.1.1

YAML;

        $ipv4Yaml = $this->adapter->buildNetworkConfig($ipv4Spec);
        $this->assertSame($expectedIpv4Yaml, $ipv4Yaml);

        $ipv6Spec = new GuestNetworkSpec(
            mac: '02:54:00:00:00:31',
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

        $expectedIpv6Yaml = <<<'YAML'
network:
  version: 2
  ethernets:
    vtnet0:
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

YAML;

        $this->assertSame($expectedIpv6Yaml, $this->adapter->buildNetworkConfig($ipv6Spec));

        $dualStackSpec = new GuestNetworkSpec(
            mac: '02:54:00:00:00:32',
            instanceType: InstanceType::VirtualMachine,
            mode: NetworkMode::Bridged,
            addresses: [
                new GuestAddress(
                    family: 4,
                    address: '198.51.100.50',
                    prefix: 24,
                    gateway: '198.51.100.1',
                    onLink: false,
                ),
                new GuestAddress(
                    family: 6,
                    address: '2001:db8:200::50',
                    prefix: 64,
                    gateway: '2001:db8:200::1',
                    onLink: false,
                ),
            ],
            dnsServers: ['1.1.1.1', '2606:4700:4700::1111'],
        );

        $expectedDualStackYaml = <<<'YAML'
network:
  version: 2
  ethernets:
    vtnet0:
      addresses:
        - 198.51.100.50/24
        - '2001:db8:200::50/64'
      gateway4: 198.51.100.1
      routes:
        -
          to: 0.0.0.0/0
          via: 198.51.100.1
        -
          to: '::/0'
          via: '2001:db8:200::1'
      accept-ra: false
      nameservers:
        addresses:
          - 1.1.1.1
          - '2606:4700:4700::1111'

YAML;

        $this->assertSame($expectedDualStackYaml, $this->adapter->buildNetworkConfig($dualStackSpec));
    }

    public function test_macvlan_ipv4_only_ipv6_only_and_dual_stack_golden_yaml(): void
    {
        $ipv4NoGatewaySpec = new GuestNetworkSpec(
            mac: '02:54:00:00:00:40',
            instanceType: InstanceType::VirtualMachine,
            mode: NetworkMode::Macvlan,
            addresses: [
                new GuestAddress(
                    family: 4,
                    address: '203.0.113.40',
                    prefix: 25,
                    gateway: null,
                    onLink: false,
                ),
            ],
            dnsServers: ['1.0.0.1'],
        );

        $expectedIpv4NoGatewayYaml = <<<'YAML'
network:
  version: 2
  ethernets:
    vtnet0:
      addresses:
        - 203.0.113.40/25
      nameservers:
        addresses:
          - 1.0.0.1

YAML;

        $this->assertSame($expectedIpv4NoGatewayYaml, $this->adapter->buildNetworkConfig($ipv4NoGatewaySpec));

        $ipv6OnlySpec = new GuestNetworkSpec(
            mac: '02:54:00:00:00:41',
            instanceType: InstanceType::VirtualMachine,
            mode: NetworkMode::Macvlan,
            addresses: [
                new GuestAddress(
                    family: 6,
                    address: '2001:db8:300::40',
                    prefix: 64,
                    gateway: '2001:db8:300::1',
                    onLink: false,
                ),
            ],
            dnsServers: ['2001:4860:4860::8888'],
        );

        $expectedIpv6OnlyYaml = <<<'YAML'
network:
  version: 2
  ethernets:
    vtnet0:
      addresses:
        - '2001:db8:300::40/64'
      routes:
        -
          to: '::/0'
          via: '2001:db8:300::1'
      accept-ra: false
      nameservers:
        addresses:
          - '2001:4860:4860::8888'

YAML;

        $this->assertSame($expectedIpv6OnlyYaml, $this->adapter->buildNetworkConfig($ipv6OnlySpec));

        $dualStackVmSpec = new GuestNetworkSpec(
            mac: '02:54:00:00:00:42',
            instanceType: InstanceType::VirtualMachine,
            mode: NetworkMode::Macvlan,
            addresses: [
                new GuestAddress(
                    family: 4,
                    address: '203.0.113.150',
                    prefix: 25,
                    gateway: '203.0.113.129',
                    onLink: false,
                ),
                new GuestAddress(
                    family: 6,
                    address: '2001:db8:300::150',
                    prefix: 64,
                    gateway: 'fe80::1',
                    onLink: false,
                ),
            ],
            dnsServers: ['9.9.9.9', '2606:4700:4700::1111'],
        );

        $expectedDualStackVmYaml = <<<'YAML'
network:
  version: 2
  ethernets:
    vtnet0:
      addresses:
        - 203.0.113.150/25
        - '2001:db8:300::150/64'
      gateway4: 203.0.113.129
      routes:
        -
          to: 0.0.0.0/0
          via: 203.0.113.129
        -
          to: '::/0'
          via: 'fe80::1'
      accept-ra: false
      nameservers:
        addresses:
          - 9.9.9.9
          - '2606:4700:4700::1111'

YAML;

        $this->assertSame($expectedDualStackVmYaml, $this->adapter->buildNetworkConfig($dualStackVmSpec));

        $dualStackContainerNoGwSpec = new GuestNetworkSpec(
            mac: '02:54:00:00:00:43',
            instanceType: InstanceType::Container,
            mode: NetworkMode::Macvlan,
            addresses: [
                new GuestAddress(
                    family: 4,
                    address: '203.0.113.151',
                    prefix: 25,
                    gateway: null,
                    onLink: false,
                ),
                new GuestAddress(
                    family: 6,
                    address: '2001:db8:300::151',
                    prefix: 64,
                    gateway: null,
                    onLink: false,
                ),
            ],
            dnsServers: ['1.1.1.1', '2606:4700:4700::1111'],
        );

        $expectedDualStackContainerNoGwYaml = <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      addresses:
        - 203.0.113.151/25
        - '2001:db8:300::151/64'
      accept-ra: false
      nameservers:
        addresses:
          - 1.1.1.1
          - '2606:4700:4700::1111'

YAML;

        $this->assertSame($expectedDualStackContainerNoGwYaml, $this->adapter->buildNetworkConfig($dualStackContainerNoGwSpec));
    }

    public function test_merge_routed_user_data_preserves_ipv4_only_and_supports_dual_stack(): void
    {
        $ipv4OnlyVm = $this->adapter->mergeRoutedUserData(null, InstanceType::VirtualMachine);
        $expectedIpv4OnlyVm = <<<'YAML'
#cloud-config
write_files:
  -
    path: /etc/rc.conf.d/routing
    permissions: '0644'
    content: |
      static_routes="ognivo_gw"
      route_ognivo_gw="-host 169.254.0.1 -iface vtnet0"
      defaultrouter="169.254.0.1"

YAML;

        $this->assertSame($expectedIpv4OnlyVm, $ipv4OnlyVm);

        $dualStackVm = $this->adapter->mergeRoutedUserData(null, InstanceType::VirtualMachine, '2001:db8:100::20');
        $expectedDualStackVm = <<<'YAML'
#cloud-config
write_files:
  -
    path: /etc/rc.conf.d/routing
    permissions: '0644'
    content: |
      static_routes="ognivo_gw"
      route_ognivo_gw="-host 169.254.0.1 -iface vtnet0"
      defaultrouter="169.254.0.1"
      ifconfig_vtnet0_ipv6="inet6 2001:db8:100::20 prefixlen 128"
      ipv6_static_routes="ognivo_gw6"
      route_ognivo_gw6="-host fe80::1%vtnet0 -interface vtnet0"
      ipv6_defaultrouter="fe80::1%vtnet0"

YAML;

        $this->assertSame($expectedDualStackVm, $dualStackVm);

        $dualStackContainer = $this->adapter->mergeRoutedUserData(null, InstanceType::Container, '2001:db8:100::21');
        $expectedDualStackContainer = <<<'YAML'
#cloud-config
write_files:
  -
    path: /etc/rc.conf.d/routing
    permissions: '0644'
    content: |
      static_routes="ognivo_gw"
      route_ognivo_gw="-host 169.254.0.1 -iface eth0"
      defaultrouter="169.254.0.1"
      ifconfig_eth0_ipv6="inet6 2001:db8:100::21 prefixlen 128"
      ipv6_static_routes="ognivo_gw6"
      route_ognivo_gw6="-host fe80::1%eth0 -interface eth0"
      ipv6_defaultrouter="fe80::1%eth0"

YAML;

        $this->assertSame($expectedDualStackContainer, $dualStackContainer);

        $existingUserData = "#cloud-config\npackage_update: true\nwrite_files:\n  - path: /etc/motd\n    content: Welcome\n";
        $mergedExisting = $this->adapter->mergeRoutedUserData($existingUserData, InstanceType::VirtualMachine, '2001:db8:100::20');
        $this->assertStringStartsWith("#cloud-config\n", $mergedExisting);
        $parsedExisting = Yaml::parse(substr($mergedExisting, strlen("#cloud-config\n")));
        $this->assertIsArray($parsedExisting);
        $this->assertTrue($parsedExisting['package_update'] ?? false);
        $writeFiles = $parsedExisting['write_files'] ?? null;
        $this->assertIsArray($writeFiles);
        $this->assertCount(2, $writeFiles);
        $this->assertIsArray($writeFiles[0] ?? null);
        $this->assertIsArray($writeFiles[1] ?? null);
        $this->assertSame('/etc/motd', $writeFiles[0]['path'] ?? null);
        $this->assertSame('/etc/rc.conf.d/routing', $writeFiles[1]['path'] ?? null);
        $routingContent = $writeFiles[1]['content'] ?? '';
        $this->assertIsString($routingContent);
        $this->assertStringContainsString('defaultrouter="169.254.0.1"', $routingContent);
        $this->assertStringContainsString('ifconfig_vtnet0_ipv6="inet6 2001:db8:100::20 prefixlen 128"', $routingContent);
        $this->assertStringContainsString('ipv6_defaultrouter="fe80::1%vtnet0"', $routingContent);

        $scriptUserData = "#!/bin/sh\necho hello\n";
        $this->assertSame($scriptUserData, $this->adapter->mergeRoutedUserData($scriptUserData, InstanceType::VirtualMachine, '2001:db8:100::20'));
    }
}
