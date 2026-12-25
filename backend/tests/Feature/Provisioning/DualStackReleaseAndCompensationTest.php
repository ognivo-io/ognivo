<?php

declare(strict_types=1);

namespace Tests\Feature\Provisioning;

use App\Actions\Ipam\AllocateIpAction;
use App\Actions\Ipam\EmergencyReleaseAction;
use App\Actions\Ipam\ReleaseIpAction;
use App\Enums\IpAllocationStatus;
use App\Enums\NetworkStatus;
use App\Jobs\DeleteUserWorkloadsJob;
use App\Jobs\ReinstallVmJob;
use App\Models\DriftReport;
use App\Models\Host;
use App\Models\Image;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\User;
use App\Models\UserQuota;
use App\Models\VirtualMachine;
use App\Services\Hypervisor\Contracts\HypervisorDriverInterface;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\ProvisioningCompensator;
use App\Services\VmLifecycleService;
use App\States\Vm\Failed;
use App\States\Vm\Provisioning;
use App\States\Vm\Running;
use App\Support\Network\MacAddressGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class DualStackReleaseAndCompensationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Host $host;

    private IpPool $v4Pool;

    private IpPool $v6Pool;

    private FakeHypervisorDriver $driver;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.allow_fake_driver' => true,
            'provisioning.host_cpu_reserve_cores' => 0,
            'provisioning.host_ram_reserve_mb' => 0,
            'provisioning.host_disk_reserve_gb' => 0,
        ]);

        $this->driver = new FakeHypervisorDriver;
        HypervisorManager::fake($this->driver);

        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

        $this->user = User::factory()->create([
            'status' => 'active',
            'project_name' => 'proj-dual-release',
        ]);
        $this->user->assignRole('customer');

        UserQuota::create([
            'user_id' => $this->user->id,
            'max_vms' => 5,
            'max_cpu_cores' => 16,
            'max_ram_mb' => 32768,
            'max_storage_gb' => 500,
            'max_ips' => 10,
        ]);

        $this->host = Host::create([
            'name' => 'release-test-host',
            'endpoint_url' => 'https://127.0.0.1:8443',
            'driver' => 'fake',
            'status' => 'ok',
            'is_active' => true,
            'total_cpu_cores' => 64,
            'total_ram_mb' => 131072,
            'capacity_source' => 'discovered',
            'capacity_synced_at' => now(),
        ]);

        $image = Image::firstOrCreate(
            ['name' => 'ubuntu/24.04'],
            [
                'source' => 'https://images.linuxcontainers.org',
                'protocol' => 'simplestreams',
                'os_type' => 'linux',
                'enabled' => true,
            ]
        );
        $this->host->images()->syncWithoutDetaching([$image->id]);

        $this->v4Pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'IPv4 Pool',
            'ip_version' => 4,
            'cidr' => '192.0.2.0/24',
            'first_usable' => '192.0.2.10',
            'last_usable' => '192.0.2.50',
            'gateway' => '192.0.2.1',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
            'active' => true,
        ]);

        $this->v6Pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'IPv6 Pool',
            'ip_version' => 6,
            'cidr' => '2001:db8:500::/64',
            'first_usable' => '2001:db8:500::1',
            'last_usable' => '2001:db8:500::ff',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
            'active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        HypervisorManager::resetFake();
        parent::tearDown();
    }

    /**
     * @return array{0: VirtualMachine, 1: IpAllocation, 2: IpAllocation}
     */
    private function createDualStackVm(string $status = Running::class): array
    {
        $vm = VirtualMachine::create([
            'user_id' => $this->user->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'ds-vm-'.uniqid(),
            'incus_project' => 'proj-dual-release',
            'instance_type' => 'virtual-machine',
            'status' => $status,
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
            'os_image' => 'ubuntu/24.04',
        ]);

        /** @var AllocateIpAction $allocateIp */
        $allocateIp = app(AllocateIpAction::class);
        $mac = app(MacAddressGenerator::class)->generate();
        $v4Alloc = $allocateIp->handle($this->v4Pool, $vm, $this->user, $mac);
        $v6Alloc = $allocateIp->handle($this->v6Pool, $vm, $this->user, $mac);

        $vm->refresh();

        return [$vm, $v4Alloc, $v6Alloc];
    }

    public function test_release_ip_releases_both_allocations_and_sets_both_statuses_unassigned(): void
    {
        [$vm, $v4Alloc, $v6Alloc] = $this->createDualStackVm();

        app(ReleaseIpAction::class)->handle($vm);

        $v4Alloc->refresh();
        $v6Alloc->refresh();
        $vm->refresh();

        $this->assertSame(IpAllocationStatus::Cooling, $v4Alloc->status);
        $this->assertNull($v4Alloc->virtual_machine_id);
        $this->assertSame(IpAllocationStatus::Cooling, $v6Alloc->status);
        $this->assertNull($v6Alloc->virtual_machine_id);

        $this->assertNull($vm->ipv4_address);
        $this->assertNull($vm->ipv6_address);
        $this->assertSame(NetworkStatus::Unassigned, $vm->network_status);
        $this->assertSame(NetworkStatus::Unassigned, $vm->ipv6_network_status);
    }

    public function test_emergency_release_allocation_clears_only_matching_family(): void
    {
        /** @var EmergencyReleaseAction $emergencyRelease */
        $emergencyRelease = app(EmergencyReleaseAction::class);

        // 1. Releasing IPv6 leaves IPv4 intact
        [$vm1, $v4Alloc1, $v6Alloc1] = $this->createDualStackVm();
        $emergencyRelease->handle($v6Alloc1);

        $vm1->refresh();
        $v4Alloc1->refresh();
        $v6Alloc1->refresh();

        $this->assertSame(IpAllocationStatus::Cooling, $v6Alloc1->status);
        $this->assertNull($v6Alloc1->virtual_machine_id);
        $this->assertNull($vm1->ipv6_address);
        $this->assertSame(NetworkStatus::Unassigned, $vm1->ipv6_network_status);

        $this->assertSame(IpAllocationStatus::Allocated, $v4Alloc1->status);
        $this->assertSame($vm1->id, $v4Alloc1->virtual_machine_id);
        $this->assertSame($v4Alloc1->ip_string, $vm1->ipv4_address);
        $this->assertSame(NetworkStatus::Assigned, $vm1->network_status);

        // 2. Releasing IPv4 leaves IPv6 intact
        [$vm2, $v4Alloc2, $v6Alloc2] = $this->createDualStackVm();
        $emergencyRelease->handle($v4Alloc2);

        $vm2->refresh();
        $v4Alloc2->refresh();
        $v6Alloc2->refresh();

        $this->assertSame(IpAllocationStatus::Cooling, $v4Alloc2->status);
        $this->assertNull($v4Alloc2->virtual_machine_id);
        $this->assertNull($vm2->ipv4_address);
        $this->assertSame(NetworkStatus::Unassigned, $vm2->network_status);

        $this->assertSame(IpAllocationStatus::Allocated, $v6Alloc2->status);
        $this->assertSame($vm2->id, $v6Alloc2->virtual_machine_id);
        $this->assertSame($v6Alloc2->ip_string, $vm2->ipv6_address);
        $this->assertSame(NetworkStatus::Assigned, $vm2->ipv6_network_status);
    }

    public function test_provisioning_compensator_confirmed_deletion_releases_both_families(): void
    {
        [$vm, $v4Alloc, $v6Alloc] = $this->createDualStackVm(Provisioning::class);

        ProvisioningCompensator::compensate($vm, 'Hypervisor rejected instance creation.');

        $vm->refresh();
        $v4Alloc->refresh();
        $v6Alloc->refresh();

        $this->assertTrue($vm->status->equals(Failed::class));
        $this->assertNull($vm->ipv4_address);
        $this->assertNull($vm->ipv6_address);
        $this->assertSame(NetworkStatus::Unassigned, $vm->network_status);
        $this->assertSame(NetworkStatus::Unassigned, $vm->ipv6_network_status);

        $this->assertSame(IpAllocationStatus::Cooling, $v4Alloc->status);
        $this->assertNull($v4Alloc->virtual_machine_id);
        $this->assertSame(IpAllocationStatus::Cooling, $v6Alloc->status);
        $this->assertNull($v6Alloc->virtual_machine_id);
    }

    public function test_provisioning_compensator_unconfirmed_deletion_retains_both_families_and_creates_drift_report(): void
    {
        [$vm, $v4Alloc, $v6Alloc] = $this->createDualStackVm(Provisioning::class);

        $mockDriver = Mockery::mock(HypervisorDriverInterface::class);
        $mockDriver->shouldReceive('deleteInstance')
            ->once()
            ->andThrow(new \RuntimeException('Connection refused'));
        HypervisorManager::fake($mockDriver);

        ProvisioningCompensator::compensate($vm, 'Instance startup failed.');

        $vm->refresh();
        $v4Alloc->refresh();
        $v6Alloc->refresh();

        $this->assertTrue($vm->status->equals(Failed::class));
        $this->assertSame($v4Alloc->ip_string, $vm->ipv4_address);
        $this->assertSame($v6Alloc->ip_string, $vm->ipv6_address);
        $this->assertSame(IpAllocationStatus::Allocated, $v4Alloc->status);
        $this->assertSame($vm->id, $v4Alloc->virtual_machine_id);
        $this->assertSame(IpAllocationStatus::Allocated, $v6Alloc->status);
        $this->assertSame($vm->id, $v6Alloc->virtual_machine_id);

        $drift = DriftReport::where('virtual_machine_id', $vm->id)->first();
        $this->assertNotNull($drift);
        $this->assertSame('cleanup_failed', $drift->kind);
    }

    public function test_delete_user_workloads_job_cleans_up_dual_stack_vm_and_orphaned_ipv6_allocation(): void
    {
        [$vm, $v4Alloc, $v6Alloc] = $this->createDualStackVm();

        $orphanedIpv6 = IpAllocation::create([
            'pool_id' => $this->v6Pool->id,
            'virtual_machine_id' => null,
            'user_id' => $this->user->id,
            'address' => inet_pton('2001:db8:500::aa'),
            'ip_string' => '2001:db8:500::aa',
            'ip_version' => 6,
            'mac_address' => '02:54:aa:bb:cc:dd',
            'status' => IpAllocationStatus::Allocated,
            'allocated_at' => now(),
        ]);

        $this->driver->projects[] = 'proj-dual-release';

        $job = new DeleteUserWorkloadsJob($this->user);
        $job->handle(
            app(VmLifecycleService::class),
            app(HypervisorManager::class),
            app(ReleaseIpAction::class),
            app(EmergencyReleaseAction::class),
        );

        $this->assertDatabaseMissing('users', ['id' => $this->user->id]);
        $this->assertDatabaseMissing('virtual_machines', ['id' => $vm->id]);
        $this->assertDatabaseMissing('ip_allocations', ['id' => $v4Alloc->id]);
        $this->assertDatabaseMissing('ip_allocations', ['id' => $v6Alloc->id]);
        $this->assertDatabaseMissing('ip_allocations', ['id' => $orphanedIpv6->id]);
    }

    public function test_reinstall_vm_job_preserves_both_ipv4_and_ipv6_allocations(): void
    {
        [$vm, $v4Alloc, $v6Alloc] = $this->createDualStackVm();

        $this->driver->setInstanceStatus($vm, 'Unknown');
        $this->driver->setActionCallback('createInstance', function (VirtualMachine $createdVm): bool {
            $this->driver->setInstanceStatus($createdVm, 'Stopped');

            return true;
        });
        $this->driver->setActionCallback('startInstance', function (VirtualMachine $startedVm): bool {
            $this->driver->setInstanceStatus($startedVm, 'Running');

            return true;
        });
        $this->driver->setInstanceState($vm, [
            'status' => 'Running',
            'network' => [
                'eth0' => [
                    'addresses' => [
                        [
                            'family' => 'inet',
                            'address' => $v4Alloc->ip_string,
                            'netmask' => '32',
                            'scope' => 'global',
                        ],
                        [
                            'family' => 'inet6',
                            'address' => $v6Alloc->ip_string,
                            'netmask' => '128',
                            'scope' => 'global',
                        ],
                    ],
                ],
            ],
        ]);

        $job = new ReinstallVmJob($vm->id);
        $job->handle(app(HypervisorManager::class));

        $vm->refresh();
        $v4Alloc->refresh();
        $v6Alloc->refresh();

        $this->assertTrue($vm->status->equals(Running::class));
        $this->assertSame($v4Alloc->ip_string, $vm->ipv4_address);
        $this->assertSame($v6Alloc->ip_string, $vm->ipv6_address);
        $this->assertSame(IpAllocationStatus::Allocated, $v4Alloc->status);
        $this->assertSame($vm->id, $v4Alloc->virtual_machine_id);
        $this->assertSame(IpAllocationStatus::Allocated, $v6Alloc->status);
        $this->assertSame($vm->id, $v6Alloc->virtual_machine_id);
    }
}
