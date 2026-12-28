<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Hypervisor;

use App\Enums\Image\CapabilitiesSource;
use App\Enums\Image\SshServerMode;
use App\Enums\NetworkStatus;
use App\Models\Host;
use App\Models\Image;
use App\Models\ImageTypeProfile;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Services\Hypervisor\InstanceSpecBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

final class InstanceSpecBuilderDualStackTest extends TestCase
{
    use RefreshDatabase;

    private InstanceSpecBuilder $builder;

    private Host $host;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->builder = new InstanceSpecBuilder;

        $this->host = Host::create([
            'name' => 'dualstack-node-1',
            'endpoint_url' => 'https://127.0.0.1:8443',
            'driver' => 'fake',
            'is_active' => true,
            'total_cpu_cores' => 32,
            'total_ram_mb' => 65536,
        ]);

        $this->user = User::factory()->create();

        $image = Image::firstOrCreate(
            ['name' => 'ubuntu/24.04'],
            [
                'source' => 'https://images.linuxcontainers.org',
                'protocol' => 'simplestreams',
                'os_type' => 'linux',
                'enabled' => true,
            ]
        );
        $image->hosts()->syncWithoutDetaching([$this->host->id]);
        ImageTypeProfile::updateOrCreate(
            ['image_id' => $image->id, 'instance_type' => 'container'],
            [
                'has_cloud_init' => true,
                'cloud_init_alias_override' => 'ubuntu/24.04/cloud',
                'has_agent' => false,
                'agent_requires_cdrom' => false,
                'ssh_server' => SshServerMode::Install,
                'default_user' => 'root',
                'capabilities_source' => CapabilitiesSource::Declared,
            ]
        );
    }

    /**
     * @param  list<string>|null  $v4Dns
     * @param  list<string>|null  $v6Dns
     * @return array{vm: VirtualMachine, v4: IpAllocation, v6: IpAllocation}
     */
    private function createDualStackWorkload(
        string $mode,
        string $parent,
        string $instanceType = 'virtual-machine',
        string $mac = '02:54:aa:bb:cc:10',
        ?array $v4Dns = null,
        ?array $v6Dns = null,
        ?string $v4Gateway = '198.51.100.1',
        ?string $v6Gateway = '2001:db8:100::1',
        string $osImage = 'ubuntu/24.04',
    ): array {
        $v4Pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'V4-'.uniqid(),
            'ip_version' => 4,
            'cidr' => '198.51.100.0/24',
            'first_usable' => '198.51.100.10',
            'last_usable' => '198.51.100.100',
            'gateway' => $v4Gateway,
            'network_mode' => $mode,
            'parent_interface' => $parent,
            'dns_servers' => $v4Dns,
        ]);

        $v6Pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'V6-'.uniqid(),
            'ip_version' => 6,
            'cidr' => '2001:db8:100::/64',
            'first_usable' => '2001:db8:100::10',
            'last_usable' => '2001:db8:100::ffff',
            'gateway' => $v6Gateway,
            'network_mode' => $mode,
            'parent_interface' => $parent,
            'dns_servers' => $v6Dns,
        ]);

        $vm = VirtualMachine::create([
            'user_id' => $this->user->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'vm-ds-'.uniqid(),
            'incus_project' => 'default',
            'instance_type' => $instanceType,
            'status' => 'provisioning',
            'network_status' => NetworkStatus::Assigned,
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
            'os_image' => $osImage,
            'ipv4_address' => '198.51.100.20',
            'ipv6_address' => '2001:db8:100::20',
        ]);

        $v4Alloc = IpAllocation::create([
            'pool_id' => $v4Pool->id,
            'address' => inet_pton('198.51.100.20'),
            'ip_string' => '198.51.100.20',
            'ip_version' => 4,
            'virtual_machine_id' => $vm->id,
            'user_id' => $this->user->id,
            'mac_address' => $mac,
            'status' => 'allocated',
            'allocated_at' => now(),
        ]);

        $v6Alloc = IpAllocation::create([
            'pool_id' => $v6Pool->id,
            'address' => inet_pton('2001:db8:100::20'),
            'ip_string' => '2001:db8:100::20',
            'ip_version' => 6,
            'virtual_machine_id' => $vm->id,
            'user_id' => $this->user->id,
            'mac_address' => $mac,
            'status' => 'allocated',
            'allocated_at' => now(),
        ]);

        return ['vm' => $vm, 'v4' => $v4Alloc, 'v6' => $v6Alloc];
    }

    public function test_routed_dual_stack_vm_builds_single_nic_with_both_families_and_merged_deduplicated_dns(): void
    {
        ['vm' => $vm, 'v4' => $v4, 'v6' => $v6] = $this->createDualStackWorkload(
            mode: 'routed',
            parent: 'bond0',
            instanceType: 'virtual-machine',
            mac: '02:54:aa:bb:cc:11',
            v4Dns: ['1.1.1.1', '9.9.9.9'],
            v6Dns: ['9.9.9.9', '2606:4700:4700::1111'],
        );

        $spec = $this->builder->build($vm, [4 => $v4, 6 => $v6], 'default');

        $this->assertArrayHasKey('eth0', $spec['devices']);
        $this->assertCount(3, $spec['devices']); // root, agent, eth0 (only ONE NIC)

        $this->assertSame([
            'type' => 'nic',
            'nictype' => 'routed',
            'parent' => 'bond0',
            'ipv4.address' => '198.51.100.20',
            'ipv6.address' => '2001:db8:100::20',
            'hwaddr' => '02:54:aa:bb:cc:11',
        ], $spec['devices']['eth0']);

        $parsed = Yaml::parse((string) $spec['config']['cloud-init.network-config']);
        $eth0 = $parsed['network']['ethernets']['eth0'];

        $this->assertSame(['macaddress' => '02:54:aa:bb:cc:11'], $eth0['match']);
        $this->assertSame('eth0', $eth0['set-name']);
        $this->assertSame(['198.51.100.20/32', '2001:db8:100::20/128'], $eth0['addresses']);
        $this->assertFalse($eth0['accept-ra']);
        $this->assertSame([
            ['to' => '0.0.0.0/0', 'via' => '169.254.0.1', 'on-link' => true],
            ['to' => '::/0', 'via' => 'fe80::1', 'on-link' => true],
        ], $eth0['routes']);
        $this->assertSame([
            'addresses' => ['1.1.1.1', '9.9.9.9', '2606:4700:4700::1111'],
        ], $eth0['nameservers']);
    }

    public function test_bridged_dual_stack_builds_single_nic_without_address_keys_and_uses_default_per_family_dns(): void
    {
        ['vm' => $vm, 'v4' => $v4, 'v6' => $v6] = $this->createDualStackWorkload(
            mode: 'bridged',
            parent: 'incusbr0',
            instanceType: 'container',
            mac: '02:54:aa:bb:cc:22',
            v4Dns: null,
            v6Dns: [],
            v4Gateway: '198.51.100.1',
            v6Gateway: 'fe80::1',
        );

        // Also verifies omitting $allocation resolves both ipv4Allocation and ipv6Allocation from $vm
        $spec = $this->builder->build($vm, null, 'default', ['incusbr0']);

        $this->assertSame([
            'type' => 'nic',
            'nictype' => 'bridged',
            'parent' => 'incusbr0',
            'hwaddr' => '02:54:aa:bb:cc:22',
        ], $spec['devices']['eth0']);
        $this->assertArrayNotHasKey('ipv4.address', $spec['devices']['eth0']);
        $this->assertArrayNotHasKey('ipv6.address', $spec['devices']['eth0']);

        $parsed = Yaml::parse((string) $spec['config']['cloud-init.network-config']);
        $eth0 = $parsed['network']['ethernets']['eth0'];

        $this->assertArrayNotHasKey('match', $eth0);
        $this->assertArrayNotHasKey('set-name', $eth0);
        $this->assertSame(['198.51.100.20/24', '2001:db8:100::20/64'], $eth0['addresses']);
        $this->assertFalse($eth0['accept-ra']);
        $this->assertSame([
            ['to' => '0.0.0.0/0', 'via' => '198.51.100.1'],
            ['to' => '::/0', 'via' => 'fe80::1'],
        ], $eth0['routes']);
        $this->assertSame([
            'addresses' => ['1.1.1.1', '8.8.8.8', '2606:4700:4700::1111', '2001:4860:4860::8888'],
        ], $eth0['nameservers']);
    }

    public function test_vendor_data_receives_merged_dns_on_dual_stack_alpine(): void
    {
        $alpine = Image::firstOrCreate(
            ['name' => 'alpine/3.21'],
            [
                'source' => 'https://images.linuxcontainers.org',
                'protocol' => 'simplestreams',
                'os_type' => 'linux',
                'enabled' => true,
            ]
        );
        $alpine->hosts()->syncWithoutDetaching([$this->host->id]);

        ['vm' => $vm, 'v4' => $v4, 'v6' => $v6] = $this->createDualStackWorkload(
            mode: 'routed',
            parent: 'bond0',
            instanceType: 'virtual-machine',
            mac: '02:54:aa:bb:cc:33',
            v4Dns: ['1.1.1.1'],
            v6Dns: ['2606:4700:4700::1111'],
            osImage: 'alpine/3.21',
        );

        $spec = $this->builder->build($vm, [4 => $v4, 6 => $v6], 'default');

        $this->assertArrayHasKey('cloud-init.vendor-data', $spec['config']);
        $vendorData = (string) $spec['config']['cloud-init.vendor-data'];
        $this->assertStringStartsWith("#cloud-config\n", $vendorData);
        $parsedVendorData = Yaml::parse(substr($vendorData, strlen("#cloud-config\n")));
        $this->assertSame(['1.1.1.1', '2606:4700:4700::1111'], $parsedVendorData['resolv_conf']['nameservers'] ?? null);
    }

    public function test_throws_on_mismatched_network_mode(): void
    {
        ['vm' => $vm, 'v4' => $v4, 'v6' => $v6] = $this->createDualStackWorkload(
            mode: 'routed',
            parent: 'bond0',
        );

        $v6->pool->update(['network_mode' => 'bridged', 'gateway' => '2001:db8:100::1']);
        $v6->unsetRelation('pool');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('network_mode');

        $this->builder->build($vm, [4 => $v4, 6 => $v6], 'default');
    }

    public function test_throws_on_mismatched_parent_interface(): void
    {
        ['vm' => $vm, 'v4' => $v4, 'v6' => $v6] = $this->createDualStackWorkload(
            mode: 'routed',
            parent: 'bond0',
        );

        $v6->pool->update(['parent_interface' => 'eth1']);
        $v6->unsetRelation('pool');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('parent_interface');

        $this->builder->build($vm, [4 => $v4, 6 => $v6], 'default');
    }

    public function test_throws_on_missing_or_mismatched_mac_address_without_fallback(): void
    {
        ['vm' => $vm, 'v4' => $v4, 'v6' => $v6] = $this->createDualStackWorkload(
            mode: 'routed',
            parent: 'bond0',
            mac: '02:54:aa:bb:cc:44',
        );

        $v6->update(['mac_address' => null]);

        try {
            $this->builder->build($vm, [4 => $v4, 6 => $v6], 'default');
            $this->fail('Expected InvalidArgumentException when mac_address is missing.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('mac_address', $e->getMessage());
            $this->assertStringNotContainsString('02:54:00:00:00:01', $e->getMessage());
        }

        $v6->update(['mac_address' => '02:54:aa:bb:cc:99']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('mac_address');

        $this->builder->build($vm, [4 => $v4, 6 => $v6], 'default');
    }

    public function test_manual_mode_dual_stack_emits_no_nic_and_no_network_config(): void
    {
        ['vm' => $vm, 'v4' => $v4, 'v6' => $v6] = $this->createDualStackWorkload(
            mode: 'manual',
            parent: '',
        );

        $spec = $this->builder->build($vm, [4 => $v4, 6 => $v6], 'default');

        $this->assertArrayNotHasKey('eth0', $spec['devices']);
        $this->assertArrayNotHasKey('cloud-init.network-config', $spec['config']);
        $this->assertArrayNotHasKey('cloud-init.vendor-data', $spec['config']);
    }

    public function test_bsd_routed_dual_stack_vm_injects_ipv6_routing_into_rc_conf(): void
    {
        $bsdImage = Image::firstOrCreate(
            ['name' => 'freebsd/15.1'],
            [
                'source' => 'https://images.linuxcontainers.org',
                'protocol' => 'simplestreams',
                'os_type' => 'bsd',
                'enabled' => true,
            ]
        );
        $bsdImage->hosts()->syncWithoutDetaching([$this->host->id]);

        ['vm' => $vm, 'v4' => $v4, 'v6' => $v6] = $this->createDualStackWorkload(
            mode: 'routed',
            parent: 'bond0',
            instanceType: 'virtual-machine',
            mac: '02:54:aa:bb:cc:55',
            v4Dns: ['1.1.1.1'],
            v6Dns: ['2606:4700:4700::1111'],
            osImage: 'freebsd/15.1',
        );

        $spec = $this->builder->build($vm, [4 => $v4, 6 => $v6], 'default');

        $this->assertSame('2001:db8:100::20', $spec['devices']['eth0']['ipv6.address']);
        $this->assertArrayHasKey('cloud-init.user-data', $spec['config']);

        $userData = (string) $spec['config']['cloud-init.user-data'];
        $this->assertStringStartsWith("#cloud-config\n", $userData);
        $parsedUserData = Yaml::parse(substr($userData, strlen("#cloud-config\n")));
        $routingContent = (string) ($parsedUserData['write_files'][0]['content'] ?? '');

        $this->assertSame('/etc/rc.conf.d/routing', $parsedUserData['write_files'][0]['path'] ?? null);
        $this->assertStringContainsString('route_ognivo_gw="-host 169.254.0.1 -iface vtnet0"', $routingContent);
        $this->assertStringNotContainsString('ifconfig_vtnet0_ipv6=', $routingContent);
        $this->assertStringContainsString('ipv6_defaultrouter="fe80::1%vtnet0"', $routingContent);
        $this->assertSame(['service routing restart'], $parsedUserData['runcmd'] ?? null);
    }
}
