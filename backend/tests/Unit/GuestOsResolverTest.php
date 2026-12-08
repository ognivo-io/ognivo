<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Enums\Network\NetworkMode;
use App\Enums\Vm\InstanceType;
use App\Models\Image;
use App\Services\Hypervisor\GuestOs\Adapters\AlpineOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\ArchOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\BsdOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\DebianOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\GentooOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\RhelOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\SuseOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\UbuntuOsAdapter;
use App\Services\Hypervisor\GuestOs\Contracts\GuestOsAdapterInterface;
use App\Services\Hypervisor\GuestOs\GuestOsResolver;
use App\Support\Network\NetworkConstants;
use App\ValueObjects\Hypervisor\GuestAddress;
use App\ValueObjects\Hypervisor\GuestNetworkSpec;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

final class GuestOsResolverTest extends TestCase
{
    private GuestOsResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resolver = new GuestOsResolver;
    }

    public function test_resolves_ubuntu_adapter_from_image_and_string(): void
    {
        $image = new Image(['name' => 'ubuntu/24.04']);

        foreach ([$image, 'ubuntu/24.04', 'images:Ubuntu/24.04', 'mint/22', 'pop-os/24.04', 'unknown-distro', '', null] as $input) {
            $adapter = $this->resolver->resolve($input);

            $this->assertInstanceOf(UbuntuOsAdapter::class, $adapter);
            $this->assertInstanceOf(DebianOsAdapter::class, $adapter);
            $this->assertSame('debian', $adapter->family());
            $this->assertSame('ubuntu', $adapter->defaultUsername());
            $this->assertCommonAdapterDefaults($adapter);
        }
    }

    public function test_resolves_debian_adapter_from_image_and_string(): void
    {
        $cases = [
            new Image(['name' => 'debian/12/cloud']),
            'debian/12/cloud',
            'images:Debian/12',
            new Image(['name' => 'kali/rolling']),
            'kali/rolling',
            new Image(['name' => 'devuan/daedalus']),
            'devuan/daedalus',
        ];

        foreach ($cases as $input) {
            $adapter = $this->resolver->resolve($input);

            $this->assertInstanceOf(DebianOsAdapter::class, $adapter);
            $this->assertNotInstanceOf(UbuntuOsAdapter::class, $adapter);
            $this->assertSame('debian', $adapter->family());
            $this->assertSame('debian', $adapter->defaultUsername());
            $this->assertCommonAdapterDefaults($adapter);
        }
    }

    public function test_resolves_alpine_adapter_from_image_and_string(): void
    {
        $cases = [
            new Image(['name' => 'alpine/3.20']),
            'alpine/3.20',
            'images:Alpine/edge',
        ];

        foreach ($cases as $input) {
            $adapter = $this->resolver->resolve($input);

            $this->assertInstanceOf(AlpineOsAdapter::class, $adapter);
            $this->assertSame('alpine', $adapter->family());
            $this->assertSame('alpine', $adapter->defaultUsername());
            $this->assertCommonAdapterDefaults($adapter, expectSecureBootDisabled: true);
        }
    }

    public function test_resolves_arch_adapter_from_image_and_string(): void
    {
        $cases = [
            new Image(['name' => 'archlinux']),
            'archlinux',
            'archlinux/current',
            'images:arch/cloud',
            'images:Arch/current',
            new Image(['name' => 'cachyos/desktop']),
            'cachyos',
        ];

        foreach ($cases as $input) {
            $adapter = $this->resolver->resolve($input);

            $this->assertInstanceOf(ArchOsAdapter::class, $adapter);
            $this->assertSame('arch', $adapter->family());
            $this->assertSame('arch', $adapter->defaultUsername());
            $this->assertCommonAdapterDefaults($adapter, expectSecureBootDisabled: true);
        }
    }

    public function test_does_not_match_aarch64_as_arch_linux(): void
    {
        foreach ([new Image(['name' => 'ubuntu/24.04/aarch64']), 'ubuntu/24.04/aarch64'] as $ubuntuInput) {
            $ubuntuAdapter = $this->resolver->resolve($ubuntuInput);

            $this->assertInstanceOf(UbuntuOsAdapter::class, $ubuntuAdapter);
            $this->assertNotInstanceOf(ArchOsAdapter::class, $ubuntuAdapter);
        }

        foreach ([new Image(['name' => 'debian/12/cloud/aarch64']), 'debian/12/cloud/aarch64'] as $debianInput) {
            $debianAdapter = $this->resolver->resolve($debianInput);

            $this->assertInstanceOf(DebianOsAdapter::class, $debianAdapter);
            $this->assertNotInstanceOf(UbuntuOsAdapter::class, $debianAdapter);
            $this->assertNotInstanceOf(ArchOsAdapter::class, $debianAdapter);
        }
    }

    public function test_resolves_suse_adapter_from_image_and_string(): void
    {
        $cases = [
            new Image(['name' => 'opensuse/15.6']),
            'opensuse/15.6',
            'sles/15',
            'suse/tumbleweed',
        ];

        foreach ($cases as $input) {
            $adapter = $this->resolver->resolve($input);

            $this->assertInstanceOf(SuseOsAdapter::class, $adapter);
            $this->assertSame('suse', $adapter->family());
            $this->assertSame('opensuse', $adapter->defaultUsername());
            $this->assertCommonAdapterDefaults($adapter);
        }
    }

    public function test_resolves_gentoo_adapter_from_image_and_string(): void
    {
        $cases = [
            new Image(['name' => 'gentoo/current']),
            'gentoo/current',
            'images:Gentoo',
        ];

        foreach ($cases as $input) {
            $adapter = $this->resolver->resolve($input);

            $this->assertInstanceOf(GentooOsAdapter::class, $adapter);
            $this->assertSame('gentoo', $adapter->family());
            $this->assertSame('gentoo', $adapter->defaultUsername());
            $this->assertCommonAdapterDefaults($adapter, expectSecureBootDisabled: true);
        }
    }

    public function test_resolves_bsd_adapter_from_image_and_string(): void
    {
        $cases = [
            new Image(['name' => 'freebsd/14.1']),
            'freebsd/14.1',
            'openbsd/7.5',
            'netbsd/10.0',
        ];

        foreach ($cases as $input) {
            $adapter = $this->resolver->resolve($input);

            $this->assertInstanceOf(BsdOsAdapter::class, $adapter);
            $this->assertSame('bsd', $adapter->family());
            $this->assertSame('freebsd', $adapter->defaultUsername());
            $this->assertCommonAdapterDefaults(
                $adapter,
                expectSecureBootDisabled: true,
                vmInterfaceName: 'vtnet0',
                expectCloudInitDisk: true,
            );
        }
    }

    public function test_resolves_rhel_adapter_and_distro_usernames_from_image_and_string(): void
    {
        $cases = [
            ['almalinux/9', 'almalinux', false],
            ['rockylinux/9', 'rocky', false],
            ['centos/9-Stream', 'centos', false],
            ['fedora/40', 'fedora', false],
            ['oracle/9', 'cloud-user', false],
            ['rhel/9', 'cloud-user', false],
            ['amazonlinux/2023', 'ec2-user', false],
            ['amazon/2', 'ec2-user', false],
            ['openeuler/24.03', 'root', true],
        ];

        foreach ($cases as [$imageName, $expectedUsername, $expectSecureBootDisabled]) {
            foreach ([new Image(['name' => $imageName]), $imageName] as $input) {
                $adapter = $this->resolver->resolve($input);

                $this->assertInstanceOf(RhelOsAdapter::class, $adapter);
                $this->assertSame('rhel', $adapter->family());
                $this->assertSame($expectedUsername, $adapter->defaultUsername());
                $this->assertCommonAdapterDefaults(
                    $adapter,
                    expectSecureBootDisabled: $expectSecureBootDisabled,
                );
            }
        }
    }

    public function test_alpine_routed_network_config_for_vm_and_container(): void
    {
        $adapter = $this->resolver->resolve('alpine/3.20');

        $vmYaml = $adapter->buildNetworkConfig(new GuestNetworkSpec(
            mac: '02:54:00:00:00:23',
            instanceType: InstanceType::VirtualMachine,
            mode: NetworkMode::Routed,
            addresses: [new GuestAddress(4, '198.51.100.113', 32, NetworkConstants::ROUTED_GUEST_GATEWAY, true)],
            dnsServers: ['1.1.1.1'],
        ));

        $this->assertAlpineV1Config(
            yaml: $vmYaml,
            expectedAddress: '198.51.100.113/32',
            expectedGateway: '169.254.0.1',
            expectedDns: ['1.1.1.1'],
            expectedMacAddress: '02:54:00:00:00:23',
        );

        $containerYaml = $adapter->buildNetworkConfig(new GuestNetworkSpec(
            mac: '02:54:00:00:00:23',
            instanceType: InstanceType::Container,
            mode: NetworkMode::Routed,
            addresses: [new GuestAddress(4, '198.51.100.113', 32, NetworkConstants::ROUTED_GUEST_GATEWAY, true)],
            dnsServers: [],
        ));

        $this->assertAlpineV1Config(
            yaml: $containerYaml,
            expectedAddress: '198.51.100.113/32',
            expectedGateway: '169.254.0.1',
            expectedDns: ['1.1.1.1', '8.8.8.8'],
        );
    }

    public function test_ubuntu_routed_network_config_for_vm_and_container(): void
    {
        $adapter = $this->resolver->resolve('ubuntu/24.04');
        $expectedRoutes = [
            [
                'to' => '0.0.0.0/0',
                'via' => '169.254.0.1',
                'on-link' => true,
            ],
        ];

        $vmYaml = $adapter->buildNetworkConfig(new GuestNetworkSpec(
            mac: '02:54:00:00:00:20',
            instanceType: InstanceType::VirtualMachine,
            mode: NetworkMode::Routed,
            addresses: [new GuestAddress(4, '198.51.100.110', 32, NetworkConstants::ROUTED_GUEST_GATEWAY, true)],
            dnsServers: ['1.1.1.1'],
        ));

        $this->assertNetplanV2Config(
            yaml: $vmYaml,
            expectedAddress: '198.51.100.110/32',
            expectedRoutes: $expectedRoutes,
            expectedDns: ['1.1.1.1'],
            expectedMacAddress: '02:54:00:00:00:20',
        );

        $containerYaml = $adapter->buildNetworkConfig(new GuestNetworkSpec(
            mac: '02:54:00:00:00:20',
            instanceType: InstanceType::Container,
            mode: NetworkMode::Routed,
            addresses: [new GuestAddress(4, '198.51.100.110', 32, NetworkConstants::ROUTED_GUEST_GATEWAY, true)],
            dnsServers: [],
        ));

        $this->assertNetplanV2Config(
            yaml: $containerYaml,
            expectedAddress: '198.51.100.110/32',
            expectedRoutes: $expectedRoutes,
            expectedDns: ['1.1.1.1', '8.8.8.8'],
        );
    }

    public function test_debian_routed_network_config_for_vm_and_container(): void
    {
        $adapter = $this->resolver->resolve('debian/12/cloud');
        $expectedRoutes = [
            ['to' => '169.254.0.1/32'],
            ['to' => '0.0.0.0/0', 'via' => '169.254.0.1'],
        ];

        $vmYaml = $adapter->buildNetworkConfig(new GuestNetworkSpec(
            mac: '02:54:00:00:00:21',
            instanceType: InstanceType::VirtualMachine,
            mode: NetworkMode::Routed,
            addresses: [new GuestAddress(4, '198.51.100.111', 32, NetworkConstants::ROUTED_GUEST_GATEWAY, true)],
            dnsServers: ['1.1.1.1', '9.9.9.9'],
        ));

        $this->assertNetplanV2Config(
            yaml: $vmYaml,
            expectedAddress: '198.51.100.111/32',
            expectedRoutes: $expectedRoutes,
            expectedDns: ['1.1.1.1', '9.9.9.9'],
            expectedMacAddress: '02:54:00:00:00:21',
        );

        $containerYaml = $adapter->buildNetworkConfig(new GuestNetworkSpec(
            mac: '02:54:00:00:00:21',
            instanceType: InstanceType::Container,
            mode: NetworkMode::Routed,
            addresses: [new GuestAddress(4, '198.51.100.111', 32, NetworkConstants::ROUTED_GUEST_GATEWAY, true)],
            dnsServers: ['1.1.1.1'],
        ));

        $this->assertNetplanV2Config(
            yaml: $containerYaml,
            expectedAddress: '198.51.100.111/32',
            expectedRoutes: $expectedRoutes,
            expectedDns: ['1.1.1.1'],
        );
    }

    public function test_rhel_routed_network_config_for_vm_and_container(): void
    {
        $adapter = $this->resolver->resolve('almalinux/9');
        $expectedRoutes = [
            ['to' => '0.0.0.0/0', 'via' => '169.254.0.1'],
        ];

        $vmYaml = $adapter->buildNetworkConfig(new GuestNetworkSpec(
            mac: '02:54:00:00:00:22',
            instanceType: InstanceType::VirtualMachine,
            mode: NetworkMode::Routed,
            addresses: [new GuestAddress(4, '198.51.100.112', 32, NetworkConstants::ROUTED_GUEST_GATEWAY, true)],
            dnsServers: ['1.1.1.1'],
        ));

        $this->assertNetplanV2Config(
            yaml: $vmYaml,
            expectedAddress: '198.51.100.112/32',
            expectedRoutes: $expectedRoutes,
            expectedDns: ['1.1.1.1'],
            expectedMacAddress: '02:54:00:00:00:22',
        );

        $containerYaml = $adapter->buildNetworkConfig(new GuestNetworkSpec(
            mac: '02:54:00:00:00:22',
            instanceType: InstanceType::Container,
            mode: NetworkMode::Routed,
            addresses: [new GuestAddress(4, '198.51.100.112', 32, NetworkConstants::ROUTED_GUEST_GATEWAY, true)],
            dnsServers: [],
        ));

        $this->assertNetplanV2Config(
            yaml: $containerYaml,
            expectedAddress: '198.51.100.112/32',
            expectedRoutes: $expectedRoutes,
            expectedDns: ['1.1.1.1', '8.8.8.8'],
        );
    }

    public function test_bsd_routed_and_subnet_network_config_for_vm(): void
    {
        $adapter = $this->resolver->resolve('freebsd/15.1');
        $this->assertInstanceOf(BsdOsAdapter::class, $adapter);

        $routedYaml = $adapter->buildNetworkConfig(new GuestNetworkSpec(
            mac: '02:54:00:00:00:24',
            instanceType: InstanceType::VirtualMachine,
            mode: NetworkMode::Routed,
            addresses: [new GuestAddress(4, '198.51.100.114', 32, NetworkConstants::ROUTED_GUEST_GATEWAY, true)],
            dnsServers: ['1.1.1.1', '9.9.9.9'],
        ));
        $this->assertNotNull($routedYaml);

        $parsedRouted = Yaml::parse($routedYaml);
        $this->assertIsArray($parsedRouted);
        $this->assertSame(2, $parsedRouted['network']['version'] ?? null);
        $this->assertArrayNotHasKey('eth0', $parsedRouted['network']['ethernets'] ?? []);

        $vtnet0Routed = $parsedRouted['network']['ethernets']['vtnet0'] ?? null;
        $this->assertIsArray($vtnet0Routed);
        $this->assertArrayNotHasKey('match', $vtnet0Routed);
        $this->assertArrayNotHasKey('set-name', $vtnet0Routed);
        $this->assertSame(['198.51.100.114/32'], $vtnet0Routed['addresses'] ?? null);
        $this->assertSame([
            ['to' => '169.254.0.1/32'],
            ['to' => '0.0.0.0/0', 'via' => '169.254.0.1'],
        ], $vtnet0Routed['routes'] ?? null);
        $this->assertSame(['addresses' => ['1.1.1.1', '9.9.9.9']], $vtnet0Routed['nameservers'] ?? null);

        $subnetYaml = $adapter->buildNetworkConfig(new GuestNetworkSpec(
            mac: '02:54:00:00:00:24',
            instanceType: InstanceType::VirtualMachine,
            mode: NetworkMode::Bridged,
            addresses: [new GuestAddress(4, '198.51.100.50', 24, '198.51.100.1', false)],
            dnsServers: ['1.1.1.1'],
        ));
        $this->assertNotNull($subnetYaml);

        $parsedSubnet = Yaml::parse($subnetYaml);
        $this->assertIsArray($parsedSubnet);
        $this->assertSame(2, $parsedSubnet['network']['version'] ?? null);

        $vtnet0Subnet = $parsedSubnet['network']['ethernets']['vtnet0'] ?? null;
        $this->assertIsArray($vtnet0Subnet);
        $this->assertArrayNotHasKey('match', $vtnet0Subnet);
        $this->assertArrayNotHasKey('set-name', $vtnet0Subnet);
        $this->assertSame(['198.51.100.50/24'], $vtnet0Subnet['addresses'] ?? null);
        $this->assertSame('198.51.100.1', $vtnet0Subnet['gateway4'] ?? null);
        $this->assertSame([
            ['to' => '0.0.0.0/0', 'via' => '198.51.100.1'],
        ], $vtnet0Subnet['routes'] ?? null);
        $this->assertSame(['addresses' => ['1.1.1.1']], $vtnet0Subnet['nameservers'] ?? null);

        $mergedFromNull = $adapter->mergeRoutedUserData(null, InstanceType::VirtualMachine);
        $this->assertStringStartsWith("#cloud-config\n", $mergedFromNull);
        $parsedFromNull = Yaml::parse(substr($mergedFromNull, strlen("#cloud-config\n")));
        $this->assertIsArray($parsedFromNull);
        $this->assertCount(1, $parsedFromNull['write_files'] ?? []);
        $this->assertSame('/etc/rc.conf.d/routing', $parsedFromNull['write_files'][0]['path'] ?? null);
        $this->assertStringContainsString('route_ognivo_gw="-host 169.254.0.1 -iface vtnet0"', (string) ($parsedFromNull['write_files'][0]['content'] ?? ''));
        $this->assertStringContainsString('defaultrouter="169.254.0.1"', (string) ($parsedFromNull['write_files'][0]['content'] ?? ''));

        $existingUserData = "#cloud-config\npackage_update: true\nwrite_files:\n  - path: /etc/motd\n    content: Welcome\n";
        $mergedFromExisting = $adapter->mergeRoutedUserData($existingUserData, InstanceType::VirtualMachine);
        $this->assertStringStartsWith("#cloud-config\n", $mergedFromExisting);
        $parsedFromExisting = Yaml::parse(substr($mergedFromExisting, strlen("#cloud-config\n")));
        $this->assertIsArray($parsedFromExisting);
        $this->assertTrue($parsedFromExisting['package_update'] ?? false);
        $this->assertCount(2, $parsedFromExisting['write_files'] ?? []);
        $this->assertSame('/etc/motd', $parsedFromExisting['write_files'][0]['path'] ?? null);
        $this->assertSame('/etc/rc.conf.d/routing', $parsedFromExisting['write_files'][1]['path'] ?? null);
        $this->assertStringContainsString('route_ognivo_gw="-host 169.254.0.1 -iface vtnet0"', (string) ($parsedFromExisting['write_files'][1]['content'] ?? ''));
    }

    /**
     * Assert semantic structure of a Cloud-Init Network Config v1 (Alpine) YAML payload.
     *
     * @param  array<int, string>  $expectedDns
     */
    private function assertAlpineV1Config(
        ?string $yaml,
        string $expectedAddress,
        string $expectedGateway,
        array $expectedDns,
        ?string $expectedMacAddress = null,
    ): void {
        $this->assertNotNull($yaml);
        $this->assertStringContainsString('version: 1', $yaml);
        $this->assertStringContainsString($expectedGateway, $yaml);

        $parsed = Yaml::parse($yaml);
        $this->assertIsArray($parsed);
        $this->assertSame(1, $parsed['version'] ?? null);
        $this->assertCount(1, $parsed['config'] ?? []);

        $interface = $parsed['config'][0];
        $this->assertIsArray($interface);
        $this->assertSame('physical', $interface['type'] ?? null);
        $this->assertSame('eth0', $interface['name'] ?? null);

        if ($expectedMacAddress !== null) {
            $this->assertSame($expectedMacAddress, $interface['mac_address'] ?? null);
        } else {
            $this->assertArrayNotHasKey('mac_address', $interface);
        }

        $this->assertSame([
            [
                'type' => 'static',
                'address' => $expectedAddress,
                'gateway' => $expectedGateway,
                'dns_nameservers' => $expectedDns,
            ],
        ], $interface['subnets'] ?? null);
    }

    /**
     * Assert semantic structure of a Netplan v2 YAML payload.
     *
     * @param  array<int, array<string, mixed>>  $expectedRoutes
     * @param  array<int, string>  $expectedDns
     */
    private function assertNetplanV2Config(
        ?string $yaml,
        string $expectedAddress,
        array $expectedRoutes,
        array $expectedDns,
        ?string $expectedMacAddress = null,
    ): void {
        $this->assertNotNull($yaml);
        $this->assertStringContainsString('version: 2', $yaml);

        $parsed = Yaml::parse($yaml);
        $this->assertIsArray($parsed);
        $this->assertSame(2, $parsed['network']['version'] ?? null);

        $eth0 = $parsed['network']['ethernets']['eth0'] ?? null;
        $this->assertIsArray($eth0);

        if ($expectedMacAddress !== null) {
            $this->assertSame(['macaddress' => $expectedMacAddress], $eth0['match'] ?? null);
            $this->assertSame('eth0', $eth0['set-name'] ?? null);
        } else {
            $this->assertArrayNotHasKey('match', $eth0);
            $this->assertArrayNotHasKey('set-name', $eth0);
        }

        $this->assertSame([$expectedAddress], $eth0['addresses'] ?? null);
        $this->assertSame($expectedRoutes, $eth0['routes'] ?? null);
        $this->assertSame(['addresses' => $expectedDns], $eth0['nameservers'] ?? null);
    }

    private function assertCommonAdapterDefaults(
        GuestOsAdapterInterface $adapter,
        bool $expectSecureBootDisabled = false,
        string $vmInterfaceName = 'eth0',
        bool $expectCloudInitDisk = false,
    ): void {
        $this->assertSame($vmInterfaceName, $adapter->primaryInterfaceName(InstanceType::VirtualMachine));
        $this->assertSame('eth0', $adapter->primaryInterfaceName(InstanceType::Container));

        $expectedVmDevices = [
            'agent' => [
                'type' => 'disk',
                'source' => 'agent:config',
            ],
        ];
        if ($expectCloudInitDisk) {
            $expectedVmDevices['cloud-init'] = [
                'type' => 'disk',
                'source' => 'cloud-init:config',
            ];
        }

        $this->assertSame($expectedVmDevices, $adapter->extraDevices(InstanceType::VirtualMachine));
        $this->assertSame([], $adapter->extraDevices(InstanceType::Container));

        $expectedVmConfig = $expectSecureBootDisabled ? ['security.secureboot' => 'false'] : [];
        $this->assertSame($expectedVmConfig, $adapter->extraInstanceConfig(InstanceType::VirtualMachine));
        $this->assertSame([], $adapter->extraInstanceConfig(InstanceType::Container));
        $this->assertArrayNotHasKey('migration.stateful', $adapter->extraInstanceConfig(InstanceType::VirtualMachine));
    }

    public function test_resolve_known_returns_null_for_unknown_images_while_resolve_falls_back_to_ubuntu(): void
    {
        foreach (['unknown/os', 'unknown-distro', '', null, new Image(['name' => 'custom/os'])] as $unknown) {
            $this->assertNull($this->resolver->resolveKnown($unknown));
            $this->assertInstanceOf(UbuntuOsAdapter::class, $this->resolver->resolve($unknown));
        }

        foreach (['ubuntu/24.04', 'linuxmint/22', 'pop-os/24.04', 'pop_os/24.04'] as $ubuntuFamily) {
            $this->assertInstanceOf(UbuntuOsAdapter::class, $this->resolver->resolveKnown($ubuntuFamily));
        }

        $this->assertInstanceOf(DebianOsAdapter::class, $this->resolver->resolveKnown('debian/12/cloud'));
        $this->assertInstanceOf(AlpineOsAdapter::class, $this->resolver->resolveKnown('alpine/3.20'));
        $this->assertInstanceOf(RhelOsAdapter::class, $this->resolver->resolveKnown('almalinux/9'));
        $this->assertInstanceOf(ArchOsAdapter::class, $this->resolver->resolveKnown('archlinux'));
        $this->assertInstanceOf(SuseOsAdapter::class, $this->resolver->resolveKnown('opensuse/15.6'));
        $this->assertInstanceOf(GentooOsAdapter::class, $this->resolver->resolveKnown('gentoo/current'));
        $this->assertInstanceOf(BsdOsAdapter::class, $this->resolver->resolveKnown('freebsd/14.1'));
    }

    public function test_suggest_default_user_for_variants_sources_and_unknown_images(): void
    {
        $this->assertSame('root', $this->resolver->suggestDefaultUser('ubuntu/24.04', 'default'));
        $this->assertSame('root', $this->resolver->suggestDefaultUser('ubuntu/24.04/default'));
        $this->assertSame('root', $this->resolver->suggestDefaultUser('debian/12', 'default'));
        $this->assertSame('root', $this->resolver->suggestDefaultUser('rockylinux/9', 'default', 'https://images.linuxcontainers.org'));

        $this->assertSame('ubuntu', $this->resolver->suggestDefaultUser('ubuntu/24.04', 'cloud'));
        $this->assertSame('ubuntu', $this->resolver->suggestDefaultUser('ubuntu/24.04/cloud'));
        $this->assertSame('debian', $this->resolver->suggestDefaultUser('debian/12', 'cloud'));
        $this->assertSame('debian', $this->resolver->suggestDefaultUser('debian/12/cloud'));
        $this->assertSame('alpine', $this->resolver->suggestDefaultUser('alpine/3.20', 'cloud'));
        $this->assertSame('almalinux', $this->resolver->suggestDefaultUser('almalinux/9', 'cloud'));

        $this->assertSame(
            'cloud-user',
            $this->resolver->suggestDefaultUser('rockylinux/9', 'cloud', 'https://images.linuxcontainers.org'),
        );
        $this->assertSame('rocky', $this->resolver->suggestDefaultUser('rockylinux/9', 'cloud'));
        $this->assertSame(
            'rocky',
            $this->resolver->suggestDefaultUser('rockylinux/9', 'cloud', 'https://dl.rockylinux.org'),
        );

        $this->assertSame(
            'ubuntu',
            $this->resolver->suggestDefaultUser('ubuntu/24.04', null, 'https://cloud-images.ubuntu.com/releases'),
        );
        $this->assertNull($this->resolver->suggestDefaultUser('ubuntu/24.04'));
        $this->assertNull($this->resolver->suggestDefaultUser('debian/12'));

        $this->assertSame('opensuse', $this->resolver->suggestDefaultUser('opensuse/15.6'));
        $this->assertSame('opensuse', $this->resolver->suggestDefaultUser('opensuse/15.6', 'cloud'));
        $this->assertSame('root', $this->resolver->suggestDefaultUser('opensuse/15.6', 'default'));

        $this->assertNull($this->resolver->suggestDefaultUser('unknown/os'));
        $this->assertNull($this->resolver->suggestDefaultUser('unknown/os', 'cloud'));
        $this->assertNull($this->resolver->suggestDefaultUser('unknown/os', 'default'));
        $this->assertNull($this->resolver->suggestDefaultUser('', 'cloud'));
    }

    public function test_adapters_expose_sudo_group_package_install_commands_and_user_create_commands(): void
    {
        $debian = new DebianOsAdapter;
        $this->assertSame('sudo', $debian->sudoGroup());
        $this->assertSame('sudo', $debian->sudoPackage());
        $this->assertSame([
            'DEBIAN_FRONTEND=noninteractive apt-get -o DPkg::Lock::Timeout=120 update && DEBIAN_FRONTEND=noninteractive apt-get -o DPkg::Lock::Timeout=120 install -y sudo',
        ], $debian->sudoInstallCommands());
        $this->assertSame(['useradd -m -s /bin/bash -G sudo debian'], $debian->userCreateCommand('debian', $debian->sudoGroup()));
        $this->assertSame(['openssh-server', 'sudo'], $debian->sshInstallSpec()->packages);

        $ubuntu = new UbuntuOsAdapter;
        $this->assertSame('sudo', $ubuntu->sudoGroup());
        $this->assertSame('sudo', $ubuntu->sudoPackage());
        $this->assertSame($debian->sudoInstallCommands(), $ubuntu->sudoInstallCommands());
        $this->assertSame(['useradd -m -s /bin/bash -G sudo ubuntu'], $ubuntu->userCreateCommand('ubuntu', $ubuntu->sudoGroup()));
        $this->assertSame(['openssh-server', 'sudo'], $ubuntu->sshInstallSpec()->packages);

        $alpine = new AlpineOsAdapter;
        $this->assertSame('wheel', $alpine->sudoGroup());
        $this->assertSame('sudo', $alpine->sudoPackage());
        $this->assertSame(['apk update && apk add --no-cache sudo'], $alpine->sudoInstallCommands());
        $this->assertSame([
            'adduser -D -s /bin/sh alpine',
            'addgroup alpine wheel',
        ], $alpine->userCreateCommand('alpine', $alpine->sudoGroup()));
        $this->assertSame(['openssh', 'sudo'], $alpine->sshInstallSpec()->packages);

        $rhel = new RhelOsAdapter('rocky');
        $this->assertSame('wheel', $rhel->sudoGroup());
        $this->assertSame('sudo', $rhel->sudoPackage());
        $this->assertSame(['dnf install -y sudo'], $rhel->sudoInstallCommands());
        $this->assertSame(['useradd -m -s /bin/bash -G wheel rocky'], $rhel->userCreateCommand('rocky', $rhel->sudoGroup()));

        $arch = new ArchOsAdapter;
        $this->assertSame('wheel', $arch->sudoGroup());
        $this->assertSame('sudo', $arch->sudoPackage());
        $this->assertSame(['pacman -Sy --noconfirm sudo'], $arch->sudoInstallCommands());
        $this->assertSame(['useradd -m -s /bin/bash -G wheel arch'], $arch->userCreateCommand('arch', $arch->sudoGroup()));

        $suse = new SuseOsAdapter;
        $this->assertSame('wheel', $suse->sudoGroup());
        $this->assertSame('sudo', $suse->sudoPackage());
        $this->assertSame(['zypper --non-interactive install -y sudo'], $suse->sudoInstallCommands());
        $this->assertSame(['useradd -m -s /bin/bash -G wheel opensuse'], $suse->userCreateCommand('opensuse', $suse->sudoGroup()));

        $gentoo = new GentooOsAdapter;
        $this->assertSame('wheel', $gentoo->sudoGroup());
        $this->assertNull($gentoo->sudoPackage());
        $this->assertSame([], $gentoo->sudoInstallCommands());
        $this->assertSame(['useradd -m -s /bin/bash -G wheel gentoo'], $gentoo->userCreateCommand('gentoo', $gentoo->sudoGroup()));

        $bsd = new BsdOsAdapter;
        $this->assertSame('wheel', $bsd->sudoGroup());
        $this->assertNull($bsd->sudoPackage());
        $this->assertSame([], $bsd->sudoInstallCommands());
        $this->assertSame(['pw useradd -n freebsd -m -s /bin/sh -G wheel'], $bsd->userCreateCommand('freebsd', $bsd->sudoGroup()));
    }
}
