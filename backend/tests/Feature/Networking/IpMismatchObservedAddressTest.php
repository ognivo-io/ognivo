<?php

declare(strict_types=1);

namespace Tests\Feature\Networking;

use App\Actions\Ipam\AllocateIpAction;
use App\Actions\Ipam\EmergencyReleaseAction;
use App\Actions\Ipam\ReleaseIpAction;
use App\Enums\NetworkStatus;
use App\Events\AdminVirtualMachineStatusUpdated;
use App\Events\VirtualMachineStatusUpdated;
use App\Http\Resources\VirtualMachineResource;
use App\Jobs\AccessProvisionJob;
use App\Jobs\ProvisionVmJob;
use App\Jobs\ReinstallVmJob;
use App\Models\Host;
use App\Models\IpPool;
use App\Models\User;
use App\Models\UserQuota;
use App\Models\VirtualMachine;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\ProvisioningCompensator;
use App\States\Vm\Running;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class IpMismatchObservedAddressTest extends TestCase
{
    use RefreshDatabase;

    private Host $host;

    private User $user;

    private IpPool $v4Pool;

    private IpPool $v6Pool;

    private FakeHypervisorDriver $driver;

    private HypervisorManager $manager;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake([AccessProvisionJob::class]);
        config(['app.allow_fake_driver' => true]);
        $this->driver = new FakeHypervisorDriver;
        HypervisorManager::fake($this->driver);
        $this->manager = app(HypervisorManager::class);

        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

        $this->host = Host::create([
            'name' => 'mismatch-node',
            'endpoint_url' => 'https://127.0.0.1:8443',
            'driver' => 'fake',
            'status' => 'ok',
            'is_active' => true,
            'total_cpu_cores' => 32,
            'total_ram_mb' => 65536,
        ]);

        $this->user = User::factory()->create(['status' => 'active']);
        $this->user->assignRole('customer');

        UserQuota::create([
            'user_id' => $this->user->id,
            'max_vms' => 10,
            'max_cpu_cores' => 32,
            'max_ram_mb' => 65536,
            'max_storage_gb' => 500,
            'max_ips' => 10,
        ]);

        $this->v4Pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'Bridged IPv4',
            'ip_version' => 4,
            'cidr' => '10.241.79.0/24',
            'first_usable' => '10.241.79.50',
            'last_usable' => '10.241.79.100',
            'gateway' => '10.241.79.1',
            'network_mode' => 'bridged',
            'parent_interface' => 'incusbr0',
            'active' => true,
        ]);

        $this->v6Pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'Bridged IPv6',
            'ip_version' => 6,
            'cidr' => '2001:db8:100::/64',
            'first_usable' => '2001:db8:100::50',
            'last_usable' => '2001:db8:100::100',
            'gateway' => '2001:db8:100::1',
            'network_mode' => 'bridged',
            'parent_interface' => 'incusbr0',
            'active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        HypervisorManager::resetFake();
        parent::tearDown();
    }

    public function test_provisioning_mismatch_persists_observed_ip_and_exposes_it_in_resource_and_events(): void
    {
        Event::fake([VirtualMachineStatusUpdated::class, AdminVirtualMachineStatusUpdated::class]);

        $vm = VirtualMachine::create([
            'user_id' => $this->user->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'vm-mismatch-obs',
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => 'provisioning',
            'network_wait_started_at' => now()->subSeconds(130),
            'ipv6_network_wait_started_at' => now()->subSeconds(130),
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu/24.04',
        ]);

        $v4Alloc = app(AllocateIpAction::class)->handle($this->v4Pool, $vm, $this->user, '02:54:aa:bb:cc:01');
        $v6Alloc = app(AllocateIpAction::class)->handle($this->v6Pool, $vm, $this->user, '02:54:aa:bb:cc:01');

        $this->driver->setInstanceStatus($vm, 'Running');
        $this->driver->setInstanceState($vm, [
            'status' => 'Running',
            'network' => [
                'enp5s0' => [
                    'addresses' => [
                        ['family' => 'inet', 'address' => '10.241.79.40', 'scope' => 'global'],
                        ['family' => 'inet6', 'address' => '2001:db8:100::40', 'scope' => 'global'],
                    ],
                ],
            ],
        ]);

        (new ProvisionVmJob($vm->id, $v4Alloc->id, [$v4Alloc->id, $v6Alloc->id]))->handle($this->manager);

        $vm->refresh();
        $this->assertSame(NetworkStatus::Mismatch, $vm->network_status);
        $this->assertSame(NetworkStatus::Mismatch, $vm->ipv6_network_status);
        $this->assertSame(['10.241.79.40'], $vm->metadata['observed_ips']['4'] ?? null);
        $this->assertSame(['2001:db8:100::40'], $vm->metadata['observed_ips']['6'] ?? null);

        $resource = (new VirtualMachineResource($vm->fresh(['ipv4Allocation.pool', 'ipv6Allocation.pool'])))->toArray(Request::create('/api/v1/vms'));
        $this->assertSame('10.241.79.40', $resource['observed_ipv4_address']);
        $this->assertSame('2001:db8:100::40', $resource['observed_ipv6_address']);
        $this->assertSame('10.241.79.40', $resource['network']['primary']['observed_address']);
        $this->assertSame('10.241.79.40', $resource['network']['addresses'][0]['observed_address']);
        $this->assertSame(['10.241.79.40'], $resource['network']['addresses'][0]['observed_addresses']);
        $this->assertSame('2001:db8:100::40', $resource['network']['addresses'][1]['observed_address']);
        $this->assertSame(['2001:db8:100::40'], $resource['network']['addresses'][1]['observed_addresses']);

        Event::assertDispatched(VirtualMachineStatusUpdated::class, function (VirtualMachineStatusUpdated $event) use ($vm): bool {
            return $event->vm['id'] === $vm->id
                && $event->isDelta === true
                && ($event->vm['observed_ipv4_address'] ?? null) === '10.241.79.40'
                && ($event->vm['observed_ipv6_address'] ?? null) === '2001:db8:100::40';
        });

        Event::assertDispatched(AdminVirtualMachineStatusUpdated::class, function (AdminVirtualMachineStatusUpdated $event) use ($vm): bool {
            return $event->vm['id'] === $vm->id
                && $event->isDelta === true
                && ($event->vm['observed_ipv4_address'] ?? null) === '10.241.79.40'
                && ($event->vm['observed_ipv6_address'] ?? null) === '2001:db8:100::40';
        });
    }

    public function test_observed_ips_are_cleared_on_reinstall_release_emergency_release_and_compensation(): void
    {
        // 1. Reinstall clears observed_ips
        $vm = VirtualMachine::create([
            'user_id' => $this->user->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'vm-clear-reinstall',
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => Running::class,
            'network_status' => NetworkStatus::Mismatch,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu/24.04',
            'metadata' => ['observed_ips' => ['4' => ['10.241.79.40']]],
        ]);
        app(AllocateIpAction::class)->handle($this->v4Pool, $vm, $this->user, '02:54:aa:bb:cc:02');
        $this->driver->setInstanceStatus($vm, 'Running');
        $this->driver->setInstanceState($vm, ['status' => 'Running', 'network' => []]);

        (new ReinstallVmJob($vm->id))->handle($this->manager);
        $vm->refresh();
        $this->assertArrayNotHasKey('observed_ips', $vm->metadata ?? []);

        // 2. ReleaseIpAction clears observed_ips
        $vm2 = VirtualMachine::create([
            'user_id' => $this->user->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'vm-clear-release',
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => Running::class,
            'network_status' => NetworkStatus::Mismatch,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu/24.04',
            'metadata' => ['observed_ips' => ['4' => ['10.241.79.40'], '6' => ['2001:db8:100::40']]],
        ]);
        app(AllocateIpAction::class)->handle($this->v4Pool, $vm2, $this->user, '02:54:aa:bb:cc:03');
        app(ReleaseIpAction::class)->handle($vm2);
        $vm2->refresh();
        $this->assertArrayNotHasKey('observed_ips', $vm2->metadata ?? []);

        // 3. EmergencyReleaseAction clears only released family
        $vm3 = VirtualMachine::create([
            'user_id' => $this->user->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'vm-clear-emergency',
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => Running::class,
            'network_status' => NetworkStatus::Mismatch,
            'ipv6_network_status' => NetworkStatus::Mismatch,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu/24.04',
            'metadata' => ['observed_ips' => ['4' => ['10.241.79.40'], '6' => ['2001:db8:100::40']]],
        ]);
        $allocV4 = app(AllocateIpAction::class)->handle($this->v4Pool, $vm3, $this->user, '02:54:aa:bb:cc:04');
        app(EmergencyReleaseAction::class)->handle($allocV4);
        $vm3->refresh();
        $this->assertArrayNotHasKey('4', $vm3->metadata['observed_ips'] ?? []);
        $this->assertSame(['2001:db8:100::40'], $vm3->metadata['observed_ips']['6'] ?? null);

        // 4. ProvisioningCompensator clears observed_ips when delete is confirmed
        $vm4 = VirtualMachine::create([
            'user_id' => $this->user->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'vm-clear-compensate',
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => 'provisioning',
            'network_status' => NetworkStatus::Mismatch,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu/24.04',
            'metadata' => ['observed_ips' => ['4' => ['10.241.79.40']]],
        ]);
        app(AllocateIpAction::class)->handle($this->v4Pool, $vm4, $this->user, '02:54:aa:bb:cc:05');
        ProvisioningCompensator::compensate($vm4, 'test failure');
        $vm4->refresh();
        $this->assertArrayNotHasKey('observed_ips', $vm4->metadata ?? []);
    }

    public function test_layer2_transient_slaac_or_dhcp_address_stays_waiting_until_wait_limit(): void
    {
        $vm = VirtualMachine::create([
            'user_id' => $this->user->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'vm-l2-grace',
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => 'provisioning',
            'network_status' => NetworkStatus::Assigned,
            'ipv6_network_status' => NetworkStatus::Assigned,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu/24.04',
        ]);

        $v4Alloc = app(AllocateIpAction::class)->handle($this->v4Pool, $vm, $this->user, '02:54:aa:bb:cc:06');
        $v6Alloc = app(AllocateIpAction::class)->handle($this->v6Pool, $vm, $this->user, '02:54:aa:bb:cc:06');

        $this->driver->setInstanceStatus($vm, 'Running');
        $this->driver->setInstanceState($vm, [
            'status' => 'Running',
            'network' => [
                'enp5s0' => [
                    'addresses' => [
                        ['family' => 'inet', 'address' => '10.241.79.29', 'scope' => 'global'],
                        ['family' => 'inet6', 'address' => 'fd42:6440:19b3:e7de:54:60ff:fefc:b9cc', 'scope' => 'global'],
                    ],
                ],
            ],
        ]);

        (new ProvisionVmJob($vm->id, $v4Alloc->id, [$v4Alloc->id, $v6Alloc->id]))->handle($this->manager);

        $vm->refresh();
        $this->assertNotSame(NetworkStatus::Mismatch, $vm->network_status);
        $this->assertNotSame(NetworkStatus::Mismatch, $vm->ipv6_network_status);
        $this->assertNotNull($vm->network_wait_started_at);
        $this->assertNotNull($vm->ipv6_network_wait_started_at);
        $this->assertFalse($vm->status->equals(Running::class));
    }
}
