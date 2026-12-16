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
    public function test_emits_exact_golden_v2_netplan_yaml(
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

        yield 'routed / ipv4-only / vm' => [
            'mode' => 'routed',
            'instanceType' => 'virtual-machine',
            'addresses' => [$routedV4],
            'dnsServers' => ['1.1.1.1', '8.8.8.8'],
            'expectedYaml' => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      match:
        macaddress: '02:54:00:00:00:23'
      set-name: eth0
      addresses:
        - 198.51.100.113/32
      routes:
        -
          to: 0.0.0.0/0
          via: 169.254.0.1
          on-link: true
      nameservers:
        addresses:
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
network:
  version: 2
  ethernets:
    eth0:
      addresses:
        - 198.51.100.113/32
      routes:
        -
          to: 0.0.0.0/0
          via: 169.254.0.1
          on-link: true
      nameservers:
        addresses:
          - 1.1.1.1
          - 8.8.8.8

YAML,
        ];

        yield 'routed / dual-stack / vm' => [
            'mode' => 'routed',
            'instanceType' => 'virtual-machine',
            'addresses' => [$routedV4, $routedV6],
            'dnsServers' => ['1.1.1.1', '2606:4700:4700::1111'],
            'expectedYaml' => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      match:
        macaddress: '02:54:00:00:00:23'
      set-name: eth0
      addresses:
        - 198.51.100.113/32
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
          - '2606:4700:4700::1111'

YAML,
        ];

        yield 'bridged / dual-stack / container' => [
            'mode' => 'bridged',
            'instanceType' => 'container',
            'addresses' => [$bridgedV4, $bridgedV6],
            'dnsServers' => ['1.1.1.1', '2606:4700:4700::1111'],
            'expectedYaml' => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      addresses:
        - 192.0.2.50/24
        - '2001:db8:200::50/64'
      routes:
        -
          to: 0.0.0.0/0
          via: 192.0.2.1
        -
          to: '::/0'
          via: 'fe80::1'
      accept-ra: false
      nameservers:
        addresses:
          - 1.1.1.1
          - '2606:4700:4700::1111'

YAML,
        ];

        yield 'macvlan / dual-stack / vm' => [
            'mode' => 'macvlan',
            'instanceType' => 'virtual-machine',
            'addresses' => [$macvlanV4, $macvlanV6],
            'dnsServers' => ['9.9.9.9', '2001:4860:4860::8888'],
            'expectedYaml' => <<<'YAML'
network:
  version: 2
  ethernets:
    eth0:
      match:
        macaddress: '02:54:00:00:00:23'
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
          via: '2001:db8:300::1'
      accept-ra: false
      nameservers:
        addresses:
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

            $parsed = Yaml::parse((string) $this->adapter->buildNetworkConfig($spec));
            $this->assertSame(2, $parsed['version'] ?? ($parsed['network']['version'] ?? null));
            $this->assertArrayNotHasKey('routes', $parsed['network']['ethernets']['eth0'] ?? []);
        }
    }

    public function test_vendor_data_combines_resolv_conf_and_network_reconciler_for_routed_or_container(): void
    {
        $routedSpec = new GuestNetworkSpec(
            mac: '02:54:00:00:00:23',
            instanceType: InstanceType::VirtualMachine,
            mode: NetworkMode::Routed,
            addresses: [new GuestAddress(4, '198.51.100.113', 32, '169.254.0.1', true)],
            dnsServers: ['1.1.1.1'],
        );

        $vendorData = $this->adapter->buildVendorData(['1.1.1.1'], InstanceType::VirtualMachine, $routedSpec);
        $this->assertStringStartsWith("#cloud-config\n", $vendorData);
        $parsed = Yaml::parse(substr($vendorData, strlen("#cloud-config\n")));
        $this->assertTrue($parsed['manage_resolv_conf'] ?? false);
        $this->assertSame(['nameservers' => ['1.1.1.1']], $parsed['resolv_conf'] ?? null);
        $this->assertSame('/var/lib/cloud/scripts/per-boot/10-ognivo-net-reconcile.sh', $parsed['write_files'][0]['path'] ?? null);
        $this->assertSame(['/var/lib/cloud/scripts/per-boot/10-ognivo-net-reconcile.sh'], $parsed['runcmd'] ?? null);

        $plainVmVendorData = $this->adapter->buildVendorData(['1.1.1.1'], InstanceType::VirtualMachine);
        $plainParsed = Yaml::parse(substr($plainVmVendorData, strlen("#cloud-config\n")));
        $this->assertTrue($plainParsed['manage_resolv_conf'] ?? false);
        $this->assertArrayNotHasKey('runcmd', $plainParsed);
    }
}
