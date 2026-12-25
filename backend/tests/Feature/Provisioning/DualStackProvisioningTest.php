<?php

declare(strict_types=1);

namespace Tests\Feature\Provisioning;

use App\Actions\Ipam\AllocateIpAction;
use App\Actions\Vm\ProvisionInstanceAction;
use App\DTO\Vm\CreateVmDTO;
use App\Enums\IpAllocationStatus;
use App\Enums\NetworkStatus;
use App\Exceptions\Ipv6OnlyNotSupportedException;
use App\Exceptions\Ipv6PoolUnavailableException;
use App\Jobs\ProvisionVmJob;
use App\Models\Host;
use App\Models\Image;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\User;
use App\Models\UserQuota;
use App\Models\VirtualMachine;
use App\Services\HostSelector;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class DualStackProvisioningTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private UserQuota $quota;

    private Image $image;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.allow_fake_driver' => true,
            'provisioning.host_cpu_reserve_cores' => 0,
            'provisioning.host_ram_reserve_mb' => 0,
            'provisioning.host_disk_reserve_gb' => 0,
        ]);

        HypervisorManager::fake(new FakeHypervisorDriver);

        $this->user = User::factory()->create([
            'status' => 'active',
        ]);

        $this->quota = UserQuota::create([
            'user_id' => $this->user->id,
            'max_vms' => 5,
            'max_cpu_cores' => 16,
            'max_ram_mb' => 32768,
            'max_storage_gb' => 500,
            'max_ips' => 5,
        ]);

        $this->image = Image::firstOrCreate(
            ['name' => 'ubuntu/24.04'],
            [
                'source' => 'https://images.linuxcontainers.org',
                'protocol' => 'simplestreams',
                'os_type' => 'linux',
                'enabled' => true,
            ]
        );
    }

    protected function tearDown(): void
    {
        HypervisorManager::resetFake();
        parent::tearDown();
    }

    private function createActiveHost(string $name): Host
    {
        $host = Host::create([
            'name' => $name,
            'endpoint_url' => 'https://127.0.0.1:8443',
            'driver' => 'fake',
            'status' => 'ok',
            'is_active' => true,
            'total_cpu_cores' => 64,
            'total_ram_mb' => 131072,
            'capacity_source' => 'discovered',
            'capacity_synced_at' => now(),
        ]);
        ensureDefaultPoolId($host);

        $host->images()->syncWithoutDetaching([$this->image->id]);

        return $host;
    }

    private function createIpv4Pool(
        Host $host,
        string $name = 'IPv4 Pool',
        string $cidr = '192.0.2.0/24',
        string $first = '192.0.2.10',
        string $last = '192.0.2.50',
        ?string $gateway = '192.0.2.1',
        string $mode = 'routed',
        string $parent = 'eth0',
    ): IpPool {
        return IpPool::create([
            'host_id' => $host->id,
            'name' => $name,
            'ip_version' => 4,
            'cidr' => $cidr,
            'first_usable' => $first,
            'last_usable' => $last,
            'gateway' => $gateway,
            'network_mode' => $mode,
            'parent_interface' => $parent,
            'active' => true,
        ]);
    }

    private function createIpv6Pool(
        Host $host,
        string $name = 'IPv6 Pool',
        string $cidr = '2001:db8:100::/64',
        string $first = '2001:db8:100::1',
        string $last = '2001:db8:100::ff',
        ?string $gateway = null,
        string $mode = 'routed',
        string $parent = 'eth0',
    ): IpPool {
        return IpPool::create([
            'host_id' => $host->id,
            'name' => $name,
            'ip_version' => 6,
            'cidr' => $cidr,
            'first_usable' => $first,
            'last_usable' => $last,
            'gateway' => $gateway,
            'network_mode' => $mode,
            'parent_interface' => $parent,
            'active' => true,
        ]);
    }

    public function test_dual_stack_happy_path_allocates_compatible_pair_with_shared_mac_and_dispatches_job(): void
    {
        Queue::fake();

        $host = $this->createActiveHost('dual-stack-host');

        // Incompatible IPv6 pool with lower ID (bridged vs routed) should be skipped
        $this->createIpv6Pool(
            host: $host,
            name: 'IPv6 Bridged',
            cidr: '2001:db8:10::/64',
            first: '2001:db8:10::1',
            last: '2001:db8:10::ff',
            gateway: '2001:db8:10::1',
            mode: 'bridged',
            parent: 'br0',
        );

        $v4Pool = $this->createIpv4Pool($host, 'IPv4 Routed', mode: 'routed', parent: 'eth0');
        $v6Pool = $this->createIpv6Pool($host, 'IPv6 Routed', mode: 'routed', parent: 'eth0');

        /** @var HostSelector $selector */
        $selector = app(HostSelector::class);
        $this->assertSame([4, 6], $selector->availableIpFamilies($host));
        $this->assertTrue($selector->hostHasFreeIpPool($host, false, [4, 6]));

        /** @var ProvisionInstanceAction $service */
        $service = app(ProvisionInstanceAction::class);

        $vm = $service->handle($this->user, CreateVmDTO::fromArray([
            'name' => 'dual-stack-vm',
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
            'os_image' => 'ubuntu/24.04',
            'instance_type' => 'virtual-machine',
            'ip_families' => [6, 4],
        ]))->instance;

        $vm->refresh();

        $this->assertSame('192.0.2.10', $vm->ipv4_address);
        $this->assertSame('2001:db8:100::1', $vm->ipv6_address);
        $this->assertSame(NetworkStatus::Assigned, $vm->network_status);
        $this->assertSame(NetworkStatus::Assigned, $vm->ipv6_network_status);

        $v4Allocation = IpAllocation::query()
            ->where('virtual_machine_id', $vm->id)
            ->where('ip_version', 4)
            ->where('status', IpAllocationStatus::Allocated->value)
            ->first();
        $v6Allocation = IpAllocation::query()
            ->where('virtual_machine_id', $vm->id)
            ->where('ip_version', 6)
            ->where('status', IpAllocationStatus::Allocated->value)
            ->first();

        $this->assertNotNull($v4Allocation);
        $this->assertNotNull($v6Allocation);
        $this->assertSame($v4Pool->id, $v4Allocation->pool_id);
        $this->assertSame($v6Pool->id, $v6Allocation->pool_id);

        // Invariant I5: same MAC across both allocations
        $this->assertNotNull($v4Allocation->mac_address);
        $this->assertSame($v4Allocation->mac_address, $v6Allocation->mac_address);

        // Quota consumed: +2 addresses
        $allocatedCount = IpAllocation::query()
            ->where('user_id', $this->user->id)
            ->where('status', IpAllocationStatus::Allocated->value)
            ->count();
        $this->assertSame(2, $allocatedCount);

        Queue::assertPushed(ProvisionVmJob::class, function (ProvisionVmJob $job) use ($vm, $v4Allocation, $v6Allocation): bool {
            return $job->vmId === $vm->id
                && $job->allocationId === $v4Allocation->id
                && $job->resolveAllocationIds() === [$v4Allocation->id, $v6Allocation->id];
        });
    }

    public function test_ipv6_only_request_throws_ipv6_only_not_supported_and_persists_zero_allocations(): void
    {
        Queue::fake();

        $host = $this->createActiveHost('ipv6-reject-host');
        $this->createIpv4Pool($host);
        $this->createIpv6Pool($host);

        /** @var ProvisionInstanceAction $service */
        $service = app(ProvisionInstanceAction::class);

        try {
            $service->handle($this->user, CreateVmDTO::fromArray([
                'name' => 'ipv6-only-vm',
                'cpu_cores' => 2,
                'ram_mb' => 2048,
                'disk_gb' => 20,
                'os_image' => 'ubuntu/24.04',
                'ip_families' => [6],
            ]))->instance;
            $this->fail('Expected Ipv6OnlyNotSupportedException was not thrown.');
        } catch (Ipv6OnlyNotSupportedException $e) {
            $response = $e->render(Request::create('/api/v1/vms', 'POST'));
            $this->assertSame(422, $response->getStatusCode());
            $this->assertSame('IPV6_ONLY_NOT_SUPPORTED', $response->getData(true)['code'] ?? null);
        }

        $this->assertSame(0, IpAllocation::count());
        $this->assertSame(0, VirtualMachine::count());
        Queue::assertNothingPushed();
    }

    public function test_duplicate_or_invalid_ip_families_are_rejected(): void
    {
        Queue::fake();

        $host = $this->createActiveHost('invalid-families-host');
        $this->createIpv4Pool($host);
        $this->createIpv6Pool($host);

        /** @var ProvisionInstanceAction $service */
        $service = app(ProvisionInstanceAction::class);

        foreach ([[4, 4], [4, 5], []] as $invalidFamilies) {
            try {
                $service->handle($this->user, CreateVmDTO::fromArray([
                    'name' => 'invalid-families-vm',
                    'cpu_cores' => 1,
                    'ram_mb' => 1024,
                    'disk_gb' => 10,
                    'os_image' => 'ubuntu/24.04',
                    'ip_families' => $invalidFamilies,
                ]))->instance;
                $this->fail('Expected ValidationException for invalid ip_families.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('ip_families', $e->errors());
            }
        }

        $this->assertSame(0, IpAllocation::count());
        $this->assertSame(0, VirtualMachine::count());
    }

    public function test_dual_stack_with_missing_ipv6_pool_throws_and_does_not_downgrade(): void
    {
        Queue::fake();

        $host = $this->createActiveHost('no-v6-host');
        $this->createIpv4Pool($host);

        /** @var HostSelector $selector */
        $selector = app(HostSelector::class);
        $this->assertSame([4], $selector->availableIpFamilies($host));
        $this->assertFalse($selector->hostHasFreeIpPool($host, false, [4, 6]));

        /** @var ProvisionInstanceAction $service */
        $service = app(ProvisionInstanceAction::class);

        foreach ([null, $host->id] as $explicitHostId) {
            try {
                $service->handle($this->user, CreateVmDTO::fromArray([
                    'name' => 'missing-v6-vm',
                    'cpu_cores' => 2,
                    'ram_mb' => 2048,
                    'disk_gb' => 20,
                    'os_image' => 'ubuntu/24.04',
                    'host_id' => $explicitHostId,
                    'ip_families' => [4, 6],
                ]))->instance;
                $this->fail('Expected Ipv6PoolUnavailableException was not thrown.');
            } catch (Ipv6PoolUnavailableException $e) {
                $response = $e->render(Request::create('/api/v1/vms', 'POST'));
                $this->assertSame(422, $response->getStatusCode());
                $this->assertSame('IPV6_POOL_UNAVAILABLE', $response->getData(true)['code'] ?? null);
            }
        }

        $this->assertSame(0, IpAllocation::count());
        $this->assertSame(0, VirtualMachine::count());
    }

    public function test_dual_stack_with_exhausted_ipv6_pool_throws_and_persists_zero_allocations(): void
    {
        Queue::fake();

        $host = $this->createActiveHost('exhausted-v6-host');
        $this->createIpv4Pool($host);

        $v6Pool = $this->createIpv6Pool(
            host: $host,
            name: 'Single IP IPv6 Pool',
            cidr: '2001:db8:200::10/128',
            first: '2001:db8:200::10',
            last: '2001:db8:200::10',
        );

        $otherVm = VirtualMachine::create([
            'user_id' => $this->user->id,
            'host_id' => $host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($host->id),
            'name' => 'existing-holder',
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => 'running',
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu/24.04',
        ]);
        app(AllocateIpAction::class)->handle($v6Pool, $otherVm, $this->user);

        /** @var ProvisionInstanceAction $service */
        $service = app(ProvisionInstanceAction::class);

        try {
            $service->handle($this->user, CreateVmDTO::fromArray([
                'name' => 'exhausted-v6-vm',
                'cpu_cores' => 2,
                'ram_mb' => 2048,
                'disk_gb' => 20,
                'os_image' => 'ubuntu/24.04',
                'host_id' => $host->id,
                'ip_families' => [4, 6],
            ]))->instance;
            $this->fail('Expected Ipv6PoolUnavailableException was not thrown.');
        } catch (Ipv6PoolUnavailableException) {
            // Expected
        }

        // Only the pre-existing IPv6 allocation exists; no IPv4 allocation was created for the failed request
        $this->assertSame(1, IpAllocation::count());
        $this->assertSame(1, VirtualMachine::count());
    }

    public function test_dual_stack_with_incompatible_mode_or_parent_throws_ipv6_pool_unavailable(): void
    {
        Queue::fake();

        $host = $this->createActiveHost('incompatible-pair-host');
        $this->createIpv4Pool($host, 'IPv4 Routed', mode: 'routed', parent: 'eth0');

        // Different mode (bridged vs routed)
        $this->createIpv6Pool(
            host: $host,
            name: 'IPv6 Bridged',
            cidr: '2001:db8:300::/64',
            first: '2001:db8:300::1',
            last: '2001:db8:300::ff',
            gateway: '2001:db8:300::1',
            mode: 'bridged',
            parent: 'eth0',
        );

        // Same mode (routed) but different parent_interface
        $this->createIpv6Pool(
            host: $host,
            name: 'IPv6 Routed Eth1',
            cidr: '2001:db8:301::/64',
            first: '2001:db8:301::1',
            last: '2001:db8:301::ff',
            mode: 'routed',
            parent: 'eth1',
        );

        /** @var HostSelector $selector */
        $selector = app(HostSelector::class);
        $this->assertSame([4], $selector->availableIpFamilies($host));
        $this->assertFalse($selector->hostHasFreeIpPool($host, false, [4, 6]));

        /** @var ProvisionInstanceAction $service */
        $service = app(ProvisionInstanceAction::class);

        $this->expectException(Ipv6PoolUnavailableException::class);

        try {
            $service->handle($this->user, CreateVmDTO::fromArray([
                'name' => 'incompatible-vm',
                'cpu_cores' => 2,
                'ram_mb' => 2048,
                'disk_gb' => 20,
                'os_image' => 'ubuntu/24.04',
                'ip_families' => [4, 6],
            ]))->instance;
        } finally {
            $this->assertSame(0, IpAllocation::count());
            $this->assertSame(0, VirtualMachine::count());
        }
    }

    public function test_dual_stack_quota_requires_two_ips(): void
    {
        Queue::fake();

        $host = $this->createActiveHost('quota-host');
        $this->createIpv4Pool($host);
        $this->createIpv6Pool($host);

        $this->quota->update(['max_ips' => 1]);

        /** @var ProvisionInstanceAction $service */
        $service = app(ProvisionInstanceAction::class);

        try {
            $service->handle($this->user, CreateVmDTO::fromArray([
                'name' => 'quota-rejected-vm',
                'cpu_cores' => 1,
                'ram_mb' => 1024,
                'disk_gb' => 10,
                'os_image' => 'ubuntu/24.04',
                'ip_families' => [4, 6],
            ]))->instance;
            $this->fail('Expected ValidationException for exceeded IP quota.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('ip_quota', $e->errors());
        }

        $this->assertSame(0, IpAllocation::count());

        $this->quota->update(['max_ips' => 2]);

        $vm = $service->handle($this->user, CreateVmDTO::fromArray([
            'name' => 'quota-allowed-vm',
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu/24.04',
            'ip_families' => [4, 6],
        ]))->instance;

        $this->assertNotNull($vm->ipv4_address);
        $this->assertNotNull($vm->ipv6_address);
        $this->assertSame(2, IpAllocation::where('virtual_machine_id', $vm->id)->count());
    }

    public function test_provision_vm_job_deserializes_legacy_payload_without_allocation_ids(): void
    {
        $host = $this->createActiveHost('legacy-job-host');
        $vm = VirtualMachine::create([
            'user_id' => $this->user->id,
            'host_id' => $host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($host->id),
            'name' => 'legacy-vm',
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => 'provisioning',
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu/24.04',
        ]);

        $job = new ProvisionVmJob($vm->id, 42);
        $this->assertSame([42], $job->resolveAllocationIds());

        // Simulate legacy serialized payload that has no $allocationIds property
        $serialized = serialize($job);
        $this->assertStringNotContainsString('allocationIds', $serialized);

        /** @var ProvisionVmJob $unserialized */
        $unserialized = unserialize($serialized);

        $this->assertInstanceOf(ProvisionVmJob::class, $unserialized);
        $this->assertSame(42, $unserialized->allocationId);
        $this->assertSame([], $unserialized->allocationIds);
        $this->assertSame([42], $unserialized->resolveAllocationIds());
    }
}
