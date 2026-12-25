<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs;

use App\Actions\Ipam\AllocateIpAction;
use App\Enums\NetworkStatus;
use App\Events\AdminVirtualMachineStatusUpdated;
use App\Events\VirtualMachineStatusUpdated;
use App\Jobs\Concerns\InteractsWithHypervisorNetwork;
use App\Jobs\ProvisionVmJob;
use App\Jobs\ReinstallVmJob;
use App\Models\Host;
use App\Models\Image;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\User;
use App\Models\UserQuota;
use App\Models\VirtualMachine;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorManager;
use App\States\Vm\Provisioning;
use App\States\Vm\Running;
use App\Support\Network\MacAddressGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class DualStackNetworkObservationTest extends TestCase
{
    use RefreshDatabase;

    private Host $host;

    private User $user;

    private IpPool $ipv4Pool;

    private IpPool $ipv6Pool;

    private FakeHypervisorDriver $driver;

    private HypervisorManager $manager;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.allow_fake_driver' => true]);
        $this->driver = new FakeHypervisorDriver;
        HypervisorManager::fake($this->driver);
        $this->manager = app(HypervisorManager::class);

        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

        $this->host = Host::create([
            'name' => 'ds-obs-node-'.uniqid(),
            'endpoint_url' => 'https://127.0.0.1:8443',
            'driver' => 'fake',
            'status' => 'ok',
            'is_active' => true,
            'total_cpu_cores' => 32,
            'total_ram_mb' => 65536,
        ]);

        $this->user = User::factory()->create(['status' => 'active']);

        UserQuota::create([
            'user_id' => $this->user->id,
            'max_vms' => 10,
            'max_cpu_cores' => 32,
            'max_ram_mb' => 65536,
            'max_storage_gb' => 1000,
            'max_ips' => 20,
        ]);

        $this->ipv4Pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'IPv4 Pool '.uniqid(),
            'ip_version' => 4,
            'cidr' => '10.70.0.0/24',
            'first_usable' => '10.70.0.10',
            'last_usable' => '10.70.0.50',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
            'active' => true,
            'is_public' => true,
        ]);

        $this->ipv6Pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'IPv6 Pool '.uniqid(),
            'ip_version' => 6,
            'cidr' => '2001:db8::/64',
            'first_usable' => '2001:db8::10',
            'last_usable' => '2001:db8::50',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
            'active' => true,
            'is_public' => true,
        ]);

        Image::firstOrCreate(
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

    /**
     * @return array{0: VirtualMachine, 1: IpAllocation, 2: IpAllocation}
     */
    private function createDualStackVm(
        string $osImage = 'ubuntu/24.04',
        ?IpPool $v4Pool = null,
        ?IpPool $v6Pool = null,
    ): array {
        $vm = VirtualMachine::create([
            'user_id' => $this->user->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'ds-vm-'.uniqid(),
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => 'provisioning',
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => $osImage,
        ]);

        /** @var AllocateIpAction $allocateIp */
        $allocateIp = app(AllocateIpAction::class);
        $mac = app(MacAddressGenerator::class)->generate();
        $v4Alloc = $allocateIp->handle($v4Pool ?? $this->ipv4Pool, $vm, $this->user, $mac);
        $v6Alloc = $allocateIp->handle($v6Pool ?? $this->ipv6Pool, $vm, $this->user, $mac);
        $vm->refresh();

        return [$vm, $v4Alloc, $v6Alloc];
    }

    private function createObservationHarness(): object
    {
        return new class
        {
            use InteractsWithHypervisorNetwork;

            /**
             * @param  list<int>|int|null  $allocationIds
             * @param  array<string, mixed>  $state
             * @return array<string, mixed>
             */
            public function evaluate(VirtualMachine $vm, array|int|null $allocationIds, array $state): array
            {
                return $this->evaluateNetworkObservation($vm, $allocationIds, $state);
            }

            public function isTerminal(VirtualMachine $vm): bool
            {
                return $this->areAllRequestedNetworkFamiliesTerminal($vm);
            }
        };
    }

    public function test_dual_stack_vm_waits_while_ipv4_observed_and_ipv6_waiting_then_completes_when_ipv6_observed(): void
    {
        [$vm, $v4Alloc, $v6Alloc] = $this->createDualStackVm();
        $harness = $this->createObservationHarness();

        $this->driver->setInstanceStatus($vm, 'Running');
        $this->driver->setInstanceState($vm, [
            'status' => 'Running',
            'network' => [
                'eth0' => [
                    'addresses' => [
                        ['family' => 'inet', 'address' => $vm->ipv4_address, 'netmask' => '32', 'scope' => 'global'],
                        ['family' => 'inet6', 'address' => 'fe80::1', 'netmask' => '64', 'scope' => 'link'],
                    ],
                ],
            ],
        ]);

        $job = new ProvisionVmJob($vm->id, $v4Alloc->id, [$v4Alloc->id, $v6Alloc->id]);
        $job->handle($this->manager);

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Provisioning::class));
        $this->assertSame(NetworkStatus::Observed, $vm->network_status);
        $this->assertSame(NetworkStatus::Assigned, $vm->ipv6_network_status);
        $this->assertNull($vm->network_wait_started_at);
        $this->assertNotNull($vm->ipv6_network_wait_started_at);
        $this->assertFalse($harness->isTerminal($vm));

        // Now hypervisor also observes the assigned IPv6 address
        $this->driver->setInstanceState($vm, [
            'status' => 'Running',
            'network' => [
                'eth0' => [
                    'addresses' => [
                        ['family' => 'inet', 'address' => $vm->ipv4_address, 'netmask' => '32', 'scope' => 'global'],
                        ['family' => 'inet6', 'address' => $vm->ipv6_address, 'netmask' => '128', 'scope' => 'global'],
                    ],
                ],
            ],
        ]);

        $job->handle($this->manager);

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Running::class));
        $this->assertSame(NetworkStatus::Observed, $vm->network_status);
        $this->assertSame(NetworkStatus::Observed, $vm->ipv6_network_status);
        $this->assertTrue($harness->isTerminal($vm));
    }

    public function test_membership_rule_accepts_extra_slaac_and_link_local_ipv6_addresses_without_mismatch(): void
    {
        [$vm, $v4Alloc, $v6Alloc] = $this->createDualStackVm();

        $this->driver->setInstanceStatus($vm, 'Running');
        $this->driver->setInstanceState($vm, [
            'status' => 'Running',
            'network' => [
                'eth0' => [
                    'addresses' => [
                        ['family' => 'inet', 'address' => $vm->ipv4_address, 'netmask' => '32', 'scope' => 'global'],
                        ['family' => 'inet6', 'address' => 'fe80::1', 'netmask' => '64', 'scope' => 'link'],
                        ['family' => 'inet6', 'address' => '2001:db8::abcd', 'netmask' => '64', 'scope' => 'global'],
                        // Non-canonical expanded form of 2001:db8::10
                        ['family' => 'inet6', 'address' => '2001:0db8:0000:0000:0000:0000:0000:0010', 'netmask' => '128', 'scope' => 'global'],
                    ],
                ],
            ],
        ]);

        $job = new ProvisionVmJob($vm->id, $v4Alloc->id, [$v4Alloc->id, $v6Alloc->id]);
        $job->handle($this->manager);

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Running::class));
        $this->assertSame(NetworkStatus::Observed, $vm->network_status);
        $this->assertSame(NetworkStatus::Observed, $vm->ipv6_network_status);
    }

    public function test_mismatch_rule_marks_ipv6_mismatch_while_ipv4_remains_observed(): void
    {
        [$vm, $v4Alloc, $v6Alloc] = $this->createDualStackVm();

        $this->driver->setInstanceStatus($vm, 'Running');
        $this->driver->setInstanceState($vm, [
            'status' => 'Running',
            'network' => [
                'eth0' => [
                    'addresses' => [
                        ['family' => 'inet', 'address' => $vm->ipv4_address, 'netmask' => '32', 'scope' => 'global'],
                        ['family' => 'inet6', 'address' => '2001:db8::99', 'netmask' => '128', 'scope' => 'global'],
                    ],
                ],
            ],
        ]);

        $job = new ProvisionVmJob($vm->id, $v4Alloc->id, [$v4Alloc->id, $v6Alloc->id]);
        $job->handle($this->manager);

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Running::class));
        $this->assertSame(NetworkStatus::Observed, $vm->network_status);
        $this->assertSame(NetworkStatus::Mismatch, $vm->ipv6_network_status);
    }

    public function test_primary_interface_lookup_prefers_vtnet0_for_bsd_vm_and_falls_back_when_absent(): void
    {
        [$vm, $v4Alloc, $v6Alloc] = $this->createDualStackVm(osImage: 'freebsd/14.0');
        $harness = $this->createObservationHarness();

        // When vtnet0 is present, ignore eth0 even if eth0 contains mismatched addresses
        $resultPrimaryPresent = $harness->evaluate($vm, [$v4Alloc->id, $v6Alloc->id], [
            'status' => 'Running',
            'network' => [
                'vtnet0' => [
                    'addresses' => [
                        ['family' => 'inet', 'address' => $vm->ipv4_address, 'netmask' => '32', 'scope' => 'global'],
                        ['family' => 'inet6', 'address' => $vm->ipv6_address, 'netmask' => '128', 'scope' => 'global'],
                    ],
                ],
                'eth0' => [
                    'addresses' => [
                        ['family' => 'inet', 'address' => '192.0.2.99', 'netmask' => '32', 'scope' => 'global'],
                        ['family' => 'inet6', 'address' => '2001:db8::99', 'netmask' => '128', 'scope' => 'global'],
                    ],
                ],
            ],
        ]);

        $this->assertSame(NetworkStatus::Observed, $resultPrimaryPresent['ipv4']['status']);
        $this->assertSame(NetworkStatus::Observed, $resultPrimaryPresent['ipv6']['status']);

        // When vtnet0 is present with no global addresses, do NOT fall back to eth0
        $resultPrimaryEmpty = $harness->evaluate($vm->fresh(), [$v4Alloc->id, $v6Alloc->id], [
            'status' => 'Running',
            'network' => [
                'vtnet0' => [
                    'addresses' => [],
                ],
                'eth0' => [
                    'addresses' => [
                        ['family' => 'inet', 'address' => '192.0.2.99', 'netmask' => '32', 'scope' => 'global'],
                    ],
                ],
            ],
        ]);

        $this->assertSame(NetworkStatus::Waiting, $resultPrimaryEmpty['ipv4']['status']);
        $this->assertSame(NetworkStatus::Waiting, $resultPrimaryEmpty['ipv6']['status']);

        // Reset wait timestamps and test fallback when vtnet0 is absent from state['network']
        $vm->update([
            'network_wait_started_at' => null,
            'ipv6_network_wait_started_at' => null,
        ]);

        $resultFallback = $harness->evaluate($vm->fresh(), [$v4Alloc->id, $v6Alloc->id], [
            'status' => 'Running',
            'network' => [
                'lo' => [
                    'addresses' => [
                        ['family' => 'inet', 'address' => '127.0.0.1', 'netmask' => '8', 'scope' => 'host'],
                        ['family' => 'inet6', 'address' => '::1', 'netmask' => '128', 'scope' => 'host'],
                    ],
                ],
                'em0' => [
                    'addresses' => [
                        ['family' => 'inet', 'address' => $vm->ipv4_address, 'netmask' => '32', 'scope' => 'global'],
                        ['family' => 'inet6', 'address' => $vm->ipv6_address, 'netmask' => '128', 'scope' => 'global'],
                    ],
                ],
            ],
        ]);

        $this->assertSame(NetworkStatus::Observed, $resultFallback['ipv4']['status']);
        $this->assertSame(NetworkStatus::Observed, $resultFallback['ipv6']['status']);
    }

    public function test_independent_wait_windows_mark_ipv6_unverified_after_timeout_while_ipv4_observed(): void
    {
        config(['provisioning.network_wait_seconds' => 30]);

        [$vm, $v4Alloc, $v6Alloc] = $this->createDualStackVm();

        $this->driver->setInstanceStatus($vm, 'Running');
        $this->driver->setInstanceState($vm, [
            'status' => 'Running',
            'network' => [
                'eth0' => [
                    'addresses' => [
                        ['family' => 'inet', 'address' => $vm->ipv4_address, 'netmask' => '32', 'scope' => 'global'],
                    ],
                ],
            ],
        ]);

        $job = new ProvisionVmJob($vm->id, $v4Alloc->id, [$v4Alloc->id, $v6Alloc->id]);
        $job->handle($this->manager);

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Provisioning::class));
        $this->assertSame(NetworkStatus::Observed, $vm->network_status);
        $this->assertSame(NetworkStatus::Assigned, $vm->ipv6_network_status);
        $this->assertNull($vm->network_wait_started_at);
        $this->assertNotNull($vm->ipv6_network_wait_started_at);

        // Travel past the 30s wait window for IPv6
        $this->travel(35)->seconds();
        $job->handle($this->manager);

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Running::class));
        $this->assertSame(NetworkStatus::Observed, $vm->network_status);
        $this->assertSame(NetworkStatus::Unverified, $vm->ipv6_network_status);

        $this->travelBack();
    }

    public function test_manual_pools_mark_unverified_per_family(): void
    {
        $manualV4Pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'Manual V4 '.uniqid(),
            'ip_version' => 4,
            'cidr' => '198.51.100.0/24',
            'first_usable' => '198.51.100.10',
            'last_usable' => '198.51.100.50',
            'network_mode' => 'manual',
            'active' => true,
            'is_public' => false,
        ]);

        $manualV6Pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'Manual V6 '.uniqid(),
            'ip_version' => 6,
            'cidr' => '2001:db8:200::/64',
            'first_usable' => '2001:db8:200::10',
            'last_usable' => '2001:db8:200::50',
            'network_mode' => 'manual',
            'active' => true,
            'is_public' => false,
        ]);

        [$vm, $v4Alloc, $v6Alloc] = $this->createDualStackVm(v4Pool: $manualV4Pool, v6Pool: $manualV6Pool);

        $this->driver->setInstanceStatus($vm, 'Running');
        $this->driver->setInstanceState($vm, [
            'status' => 'Running',
            'network' => [],
        ]);

        $job = new ProvisionVmJob($vm->id, $v4Alloc->id, [$v4Alloc->id, $v6Alloc->id]);
        $job->handle($this->manager);

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Running::class));
        $this->assertSame(NetworkStatus::Unverified, $vm->network_status);
        $this->assertSame(NetworkStatus::Unverified, $vm->ipv6_network_status);
    }

    public function test_reinstall_resets_both_wait_windows_and_waits_for_both_families(): void
    {
        [$vm] = $this->createDualStackVm();
        $vm->update([
            'status' => Running::class,
            'network_status' => NetworkStatus::Observed,
            'ipv6_network_status' => NetworkStatus::Observed,
            'network_wait_started_at' => Carbon::now()->subMinutes(10),
            'ipv6_network_wait_started_at' => Carbon::now()->subMinutes(10),
        ]);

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
                        ['family' => 'inet', 'address' => $vm->ipv4_address, 'netmask' => '32', 'scope' => 'global'],
                    ],
                ],
            ],
        ]);

        $job = new ReinstallVmJob($vm->id);
        $job->handle($this->manager);

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Provisioning::class));
        $this->assertSame(NetworkStatus::Observed, $vm->network_status);
        $this->assertSame(NetworkStatus::Assigned, $vm->ipv6_network_status);
        $this->assertNull($vm->network_wait_started_at);
        $this->assertNotNull($vm->ipv6_network_wait_started_at);
        $this->assertGreaterThanOrEqual(now()->subSeconds(5)->getTimestamp(), $vm->ipv6_network_wait_started_at->getTimestamp());

        // Second poll observes IPv6 too
        $this->driver->setInstanceState($vm, [
            'status' => 'Running',
            'network' => [
                'eth0' => [
                    'addresses' => [
                        ['family' => 'inet', 'address' => $vm->ipv4_address, 'netmask' => '32', 'scope' => 'global'],
                        ['family' => 'inet6', 'address' => $vm->ipv6_address, 'netmask' => '128', 'scope' => 'global'],
                    ],
                ],
            ],
        ]);

        $job->handle($this->manager);

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Running::class));
        $this->assertSame(NetworkStatus::Observed, $vm->network_status);
        $this->assertSame(NetworkStatus::Observed, $vm->ipv6_network_status);
    }

    public function test_status_updated_delta_payload_includes_ipv6_keys_alongside_legacy_ipv4_keys(): void
    {
        [$vm] = $this->createDualStackVm();
        $vm->update([
            'network_status' => NetworkStatus::Observed,
            'ipv6_network_status' => NetworkStatus::Waiting,
        ]);
        $vm->refresh();

        $tenantDelta = new VirtualMachineStatusUpdated($vm, isDelta: true);
        $adminDelta = new AdminVirtualMachineStatusUpdated($vm, isDelta: true);

        foreach ([$tenantDelta->vm, $adminDelta->vm] as $payload) {
            $this->assertSame($vm->id, $payload['id']);
            $this->assertSame('observed', $payload['network_status']);
            $this->assertSame($vm->ipv4_address, $payload['ipv4']);
            $this->assertSame($vm->ipv4_address, $payload['ipv4_address']);
            $this->assertSame($vm->ipv6_address, $payload['ipv6']);
            $this->assertSame($vm->ipv6_address, $payload['ipv6_address']);
            $this->assertSame('waiting', $payload['ipv6_network_status']);
            $this->assertTrue($payload['is_delta']);
        }

        // Full payload eager-loads ipv4Allocation.pool and ipv6Allocation.pool without throwing
        $tenantFull = new VirtualMachineStatusUpdated($vm->fresh(), isDelta: false);
        $adminFull = new AdminVirtualMachineStatusUpdated($vm->fresh(), isDelta: false);

        $this->assertFalse($tenantFull->vm['is_delta']);
        $this->assertFalse($adminFull->vm['is_delta']);
    }
}
