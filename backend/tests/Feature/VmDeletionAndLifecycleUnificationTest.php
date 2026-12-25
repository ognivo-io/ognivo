<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Ipam\AllocateIpAction;
use App\Enums\IpAllocationStatus;
use App\Enums\NetworkStatus;
use App\Events\Instance\InstanceTerminated;
use App\Exceptions\DriverUnavailableException;
use App\Exceptions\FingerprintMismatchException;
use App\Exceptions\IpPoolExhaustedException;
use App\Jobs\ExecuteVmActionJob;
use App\Models\DriftReport;
use App\Models\Host;
use App\Models\Image;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Services\HostCapacityGuard;
use App\Services\Hypervisor\Contracts\HypervisorDriverInterface;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\UserQuotaService;
use App\Services\VmLifecycleService;
use App\Services\VmReconciliationService;
use App\States\Vm\Deleted;
use App\States\Vm\Deleting;
use App\States\Vm\Failed;
use App\States\Vm\Provisioning;
use App\States\Vm\Running;
use App\States\Vm\Stopped;
use App\States\Vm\Suspended;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class VmDeletionAndLifecycleUnificationTest extends TestCase
{
    use RefreshDatabase;

    private User $tenant;

    private User $admin;

    private Host $host;

    private IpPool $pool;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

        $this->tenant = User::factory()->create(['status' => 'active']);
        $this->tenant->assignRole('customer');

        $this->admin = User::factory()->create(['status' => 'active']);
        $this->admin->assignRole('admin');

        $this->host = Host::create([
            'name' => 'unification-host',
            'endpoint_url' => 'https://127.0.0.1:8443',
            'driver' => 'fake',
            'is_active' => true,
        ]);

        $this->pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'Lifecycle Pool',
            'cidr' => '10.50.0.0/24',
            'first_usable' => '10.50.0.10',
            'last_usable' => '10.50.0.10',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
            'active' => true,
            'is_public' => true,
            'cooldown_seconds' => 300,
        ]);
    }

    protected function tearDown(): void
    {
        HypervisorManager::resetFake();
        parent::tearDown();
    }

    public function test_tenant_delete_of_vm_with_allocation_releases_ip_and_drops_quota(): void
    {
        $vm = VirtualMachine::create([
            'user_id' => $this->tenant->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'lifecycle-vm',
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => Running::class,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu:24.04',
        ]);

        $allocation = app(AllocateIpAction::class)->handle($this->pool, $vm, $this->tenant);

        $this->assertSame(1, IpAllocation::where('user_id', $this->tenant->id)->where('status', 'allocated')->count());

        $response = $this->actingAs($this->tenant)
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'delete',
            ]);

        $response->assertStatus(200);

        $freshVm = $vm->fresh();
        $this->assertTrue($freshVm->status->equals(Deleted::class));
        $this->assertNull($freshVm->ipv4_address);
        $this->assertSame(NetworkStatus::Unassigned, $freshVm->network_status);

        $freshAlloc = $allocation->fresh();
        $this->assertSame(IpAllocationStatus::Cooling, $freshAlloc->status);
        $this->assertNotNull($freshAlloc->released_at);
        $this->assertSame($this->tenant->id, $freshAlloc->user_id);
        $this->assertNull($freshAlloc->virtual_machine_id);

        // IP quota usage drops by one
        $this->assertSame(0, IpAllocation::where('user_id', $this->tenant->id)->where('status', 'allocated')->count());

        // Pool cooldown prevents immediate re-allocation
        $anotherVm = VirtualMachine::create([
            'user_id' => $this->tenant->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'another-vm',
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => Running::class,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu:24.04',
        ]);

        $this->expectException(IpPoolExhaustedException::class);
        app(AllocateIpAction::class)->handle($this->pool, $anotherVm, $this->tenant);
    }

    public function test_driver_404_on_delete_is_treated_as_success(): void
    {
        $vm = VirtualMachine::create([
            'user_id' => $this->tenant->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'vm-404-delete',
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => Running::class,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu:24.04',
        ]);

        $allocation = app(AllocateIpAction::class)->handle($this->pool, $vm, $this->tenant);

        // Mock driver throwing 404 RequestException
        $psrResponse = new Response(404, [], '{"error":"instance not found"}');
        $clientResponse = new ClientResponse($psrResponse);
        $requestException = new RequestException($clientResponse);

        $driver = Mockery::mock(HypervisorDriverInterface::class);
        $driver->shouldReceive('deleteInstance')->once()->with($vm)->andThrow($requestException);

        HypervisorManager::fake($driver);

        $job = new ExecuteVmActionJob($vm, 'delete', force: false);
        $job->handle(app(VmLifecycleService::class));

        $freshVm = $vm->fresh();
        $this->assertTrue($freshVm->status->equals(Deleted::class));

        $freshAlloc = $allocation->fresh();
        $this->assertSame(IpAllocationStatus::Cooling, $freshAlloc->status);
        $this->assertNotNull($freshAlloc->released_at);
        $this->assertNull($freshAlloc->virtual_machine_id);
    }

    public function test_driver_500_without_force_fails_job_and_leaves_vm_failed_with_allocation_allocated(): void
    {
        $vm = VirtualMachine::create([
            'user_id' => $this->tenant->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'vm-500-delete',
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => Running::class,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu:24.04',
        ]);

        $allocation = app(AllocateIpAction::class)->handle($this->pool, $vm, $this->tenant);

        // Mock driver throwing 500 error
        $psrResponse = new Response(500, [], '{"error":"internal hypervisor crash"}');
        $clientResponse = new ClientResponse($psrResponse);
        $requestException = new RequestException($clientResponse);

        $driver = Mockery::mock(HypervisorDriverInterface::class);
        $driver->shouldReceive('deleteInstance')->once()->with($vm)->andThrow($requestException);

        HypervisorManager::fake($driver);

        $job = new ExecuteVmActionJob($vm, 'delete', force: false);

        try {
            $job->handle(app(VmLifecycleService::class));
            $this->fail('Expected RequestException was not thrown.');
        } catch (RequestException $e) {
            $this->assertSame(500, $e->response->status());
        }

        $freshVm = $vm->fresh();
        $this->assertTrue($freshVm->status->equals(Failed::class));
        $this->assertFalse($freshVm->status->equals(Deleted::class));

        // Allocation stays 'allocated' so nothing is leaked or lost silently
        $freshAlloc = $allocation->fresh();
        $this->assertSame(IpAllocationStatus::Allocated, $freshAlloc->status);
        $this->assertNull($freshAlloc->released_at);
        $this->assertSame($vm->id, $freshAlloc->virtual_machine_id);
        $this->assertSame(1, IpAllocation::where('user_id', $this->tenant->id)->where('status', 'allocated')->count());
    }

    public function test_driver_500_with_force_by_admin_retains_resources_and_creates_idempotent_drift_report(): void
    {
        Event::fake([InstanceTerminated::class]);

        $vm = VirtualMachine::create([
            'user_id' => $this->tenant->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'vm-force-delete',
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => Running::class,
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
            'os_image' => 'ubuntu:24.04',
        ]);

        $allocation = app(AllocateIpAction::class)->handle($this->pool, $vm, $this->tenant);

        // Mock driver throwing 500 error across two retry attempts
        $psrResponse = new Response(500, ['Content-Type' => 'application/json'], '{"error":"hypervisor storage offline"}');
        $clientResponse = new ClientResponse($psrResponse);
        $requestException = new RequestException($clientResponse);

        $driver = Mockery::mock(HypervisorDriverInterface::class);
        $driver->shouldReceive('deleteInstance')->twice()->with(Mockery::on(fn (VirtualMachine $candidate): bool => $candidate->id === $vm->id))->andThrow($requestException);

        HypervisorManager::fake($driver);

        $job = new ExecuteVmActionJob($vm, 'delete', force: true);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $job->handle(app(VmLifecycleService::class));
                $this->fail('Expected RequestException was not thrown.');
            } catch (RequestException $e) {
                $this->assertSame(500, $e->response->status());
            }
        }

        $freshVm = $vm->fresh();
        $this->assertTrue($freshVm->status->equals(Failed::class));
        $this->assertTrue($freshVm->resources_held);
        $this->assertTrue($freshVm->consumesResources());
        $this->assertTrue((bool) ($freshVm->metadata['deletion_unconfirmed'] ?? false));

        // Allocation stays Allocated
        $freshAlloc = $allocation->fresh();
        $this->assertSame(IpAllocationStatus::Allocated, $freshAlloc->status);
        $this->assertNull($freshAlloc->released_at);
        $this->assertSame($vm->id, $freshAlloc->virtual_machine_id);

        // Compute resources stay counted in host capacity and tenant quota
        $committed = app(HostCapacityGuard::class)->getCommittedUsage($this->host);
        $this->assertSame(2, $committed['cpu']);
        $this->assertSame(2048, $committed['ram']);
        $this->assertSame(20, $committed['disk']);

        $quotaMetrics = app(UserQuotaService::class)->getMetrics($this->tenant);
        $this->assertSame(1, $quotaMetrics['usage']['vms']);
        $this->assertSame(2, $quotaMetrics['usage']['cpu_cores']);
        $this->assertSame(2048, $quotaMetrics['usage']['ram_mb']);
        $this->assertSame(20, $quotaMetrics['usage']['disk_gb']);

        Event::assertNotDispatched(InstanceTerminated::class);

        // Exactly one open orphan_instance DriftReport exists (idempotent across retries)
        $drifts = DriftReport::where('virtual_machine_id', $vm->id)->where('kind', 'orphan_instance')->get();
        $this->assertCount(1, $drifts);
        $drift = $drifts->first();
        $this->assertSame($this->host->id, $drift->host_id);
        $this->assertSame($vm->name, $drift->instance_name);
        $this->assertSame('deleted', $drift->expected_state);
        $this->assertNull($drift->actual_state);
        $this->assertNull($drift->resolved_at);
        $this->assertTrue($drift->details['forced'] ?? false);
        $this->assertSame('force_delete', $drift->details['detected_by'] ?? null);
        $this->assertTrue($drift->details['resources_held'] ?? false);
        $this->assertSame(500, $drift->details['http_status'] ?? null);
    }

    public function test_unconfirmed_force_delete_failures_always_retain_resources(): void
    {
        Event::fake([InstanceTerminated::class]);

        $cases = [
            'timeout' => new ConnectionException('cURL error 28: Operation timed out'),
            'unavailable' => new DriverUnavailableException('Host unreachable'),
            'fingerprint' => new FingerprintMismatchException('aa:bb', 'cc:dd', 'Pin mismatch'),
            'returns_false' => null,
        ];

        $index = 0;
        foreach ($cases as $label => $exception) {
            $index++;
            $pool = IpPool::create([
                'host_id' => $this->host->id,
                'name' => 'Pool '.$label,
                'cidr' => sprintf('10.60.%d.0/24', $index),
                'first_usable' => sprintf('10.60.%d.10', $index),
                'last_usable' => sprintf('10.60.%d.10', $index),
                'network_mode' => 'routed',
                'parent_interface' => 'eth0',
                'active' => true,
                'is_public' => true,
                'cooldown_seconds' => 300,
            ]);

            $vm = VirtualMachine::create([
                'user_id' => $this->tenant->id,
                'host_id' => $this->host->id,
                'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
                'name' => 'vm-unconfirmed-'.$label,
                'incus_project' => 'default',
                'instance_type' => 'virtual-machine',
                'status' => Running::class,
                'cpu_cores' => 1,
                'ram_mb' => 1024,
                'disk_gb' => 10,
                'os_image' => 'ubuntu:24.04',
            ]);

            $allocation = app(AllocateIpAction::class)->handle($pool, $vm, $this->tenant);

            $driver = Mockery::mock(HypervisorDriverInterface::class);
            if ($exception !== null) {
                $driver->shouldReceive('deleteInstance')->once()->andThrow($exception);
            } else {
                $driver->shouldReceive('deleteInstance')->once()->andReturnFalse();
            }
            HypervisorManager::fake($driver);

            $threw = false;
            try {
                app(VmLifecycleService::class)->delete($vm, force: true);
            } catch (\Throwable) {
                $threw = true;
            }

            $this->assertTrue($threw, "Expected failure to be thrown for case [{$label}].");
            $freshVm = $vm->fresh();
            $this->assertTrue($freshVm->status->equals(Failed::class), "VM should be Failed for case [{$label}].");
            $this->assertTrue($freshVm->resources_held, "resources_held should be true for case [{$label}].");
            $this->assertSame(IpAllocationStatus::Allocated, $allocation->fresh()->status, "IP should remain Allocated for case [{$label}].");
        }

        Event::assertNotDispatched(InstanceTerminated::class);
    }

    public function test_html_404_retains_resources_while_json_404_releases_and_resolves_drift(): void
    {
        $vm = VirtualMachine::create([
            'user_id' => $this->tenant->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'vm-html-404',
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => Running::class,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu:24.04',
        ]);

        $allocation = app(AllocateIpAction::class)->handle($this->pool, $vm, $this->tenant);

        // HTML 404 from misrouted reverse proxy must NOT confirm deletion
        $html404 = new RequestException(new ClientResponse(new Response(404, ['Content-Type' => 'text/html'], '<html>404 Not Found</html>')));
        $htmlDriver = Mockery::mock(HypervisorDriverInterface::class);
        $htmlDriver->shouldReceive('deleteInstance')->once()->andThrow($html404);
        HypervisorManager::fake($htmlDriver);

        try {
            app(VmLifecycleService::class)->delete($vm, force: true);
            $this->fail('Expected HTML 404 RequestException to be rethrown.');
        } catch (RequestException $e) {
            $this->assertSame(404, $e->response->status());
        }

        $this->assertTrue($vm->fresh()->status->equals(Failed::class));
        $this->assertTrue($vm->fresh()->resources_held);
        $this->assertSame(IpAllocationStatus::Allocated, $allocation->fresh()->status);
        $this->assertDatabaseHas('drift_reports', [
            'virtual_machine_id' => $vm->id,
            'kind' => 'orphan_instance',
            'resolved_at' => null,
        ]);

        // Verified Incus JSON 404 confirms deletion, releases IP, and resolves open drift report
        $json404 = new RequestException(new ClientResponse(new Response(404, ['Content-Type' => 'application/json'], '{"type":"error","error":"Instance not found","error_code":404}')));
        $jsonDriver = Mockery::mock(HypervisorDriverInterface::class);
        $jsonDriver->shouldReceive('deleteInstance')->once()->andThrow($json404);
        HypervisorManager::fake($jsonDriver);

        app(VmLifecycleService::class)->delete($vm->fresh(), force: false);

        $freshVm = $vm->fresh();
        $this->assertTrue($freshVm->status->equals(Deleted::class));
        $this->assertFalse($freshVm->resources_held);
        $this->assertSame(IpAllocationStatus::Cooling, $allocation->fresh()->status);

        $drift = DriftReport::where('virtual_machine_id', $vm->id)->firstOrFail();
        $this->assertNotNull($drift->resolved_at);
        $this->assertSame('deletion_confirmed', $drift->details['resolution_action'] ?? null);
    }

    public function test_reconciliation_updates_actual_state_on_held_failed_vm_without_duplicate_drifts(): void
    {
        $vm = VirtualMachine::create([
            'user_id' => $this->tenant->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'vm-held-reconcile',
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => Failed::class,
            'resources_held' => true,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu:24.04',
        ]);

        $drift = DriftReport::create([
            'host_id' => $this->host->id,
            'virtual_machine_id' => $vm->id,
            'instance_name' => $vm->name,
            'incus_project' => 'default',
            'kind' => 'orphan_instance',
            'expected_state' => 'deleted',
            'actual_state' => null,
            'details' => ['resources_held' => true],
            'resolved_at' => null,
        ]);

        $driver = new FakeHypervisorDriver;
        HypervisorManager::fake($driver);

        app(VmReconciliationService::class)->reconcileHost($this->host);

        $this->assertSame('not_found', $drift->fresh()->actual_state);
        $this->assertSame(1, DriftReport::where('virtual_machine_id', $vm->id)->count());
        $this->assertTrue($vm->fresh()->resources_held);
    }

    public function test_deleting_vm_in_failed_state_releases_ip(): void
    {
        $vm = VirtualMachine::create([
            'user_id' => $this->tenant->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'vm-failed-state-delete',
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => Failed::class,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu:24.04',
        ]);

        $allocation = app(AllocateIpAction::class)->handle($this->pool, $vm, $this->tenant);

        // Deleting the failed VM
        $response = $this->actingAs($this->tenant)
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'delete',
            ]);

        $response->assertStatus(200);

        $freshVm = $vm->fresh();
        $this->assertTrue($freshVm->status->equals(Deleted::class));

        $freshAlloc = $allocation->fresh();
        $this->assertSame(IpAllocationStatus::Cooling, $freshAlloc->status);
        $this->assertNotNull($freshAlloc->released_at);
        $this->assertNull($freshAlloc->virtual_machine_id);
        $this->assertSame(0, IpAllocation::where('user_id', $this->tenant->id)->where('status', 'allocated')->count());
    }

    public function test_force_delete_stays_admin_only(): void
    {
        Queue::fake();

        $vm = VirtualMachine::create([
            'user_id' => $this->tenant->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'force-auth-test-vm',
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => Stopped::class,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu:24.04',
        ]);

        // Customer attempts force delete -> force is ignored (set to false)
        $this->actingAs($this->tenant)
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'delete',
                'force' => true,
            ])
            ->assertStatus(200);

        Queue::assertPushed(ExecuteVmActionJob::class, static function (ExecuteVmActionJob $job) use ($vm): bool {
            return $job->vm->id === $vm->id && $job->action === 'delete' && $job->force === false;
        });

        // Admin attempts force delete -> force remains true
        $this->actingAs($this->admin)
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'delete',
                'force' => true,
            ])
            ->assertStatus(200);

        Queue::assertPushed(ExecuteVmActionJob::class, static function (ExecuteVmActionJob $job) use ($vm): bool {
            return $job->vm->id === $vm->id && $job->action === 'delete' && $job->force === true;
        });
    }

    public function test_unified_lifecycle_service_handles_restart(): void
    {
        $vm = VirtualMachine::create([
            'user_id' => $this->tenant->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'restart-test-vm',
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => Running::class,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu:24.04',
        ]);

        $service = app(VmLifecycleService::class);
        $result = $service->restart($vm);

        $this->assertTrue($result);
        $this->assertTrue($vm->fresh()->status->equals(Running::class));
    }

    public function test_lifecycle_service_start_stop_and_suspend_are_idempotent_without_self_transitions(): void
    {
        $driver = new FakeHypervisorDriver;
        HypervisorManager::fake($driver);
        $service = app(VmLifecycleService::class);

        $runningVm = VirtualMachine::create([
            'user_id' => $this->tenant->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'idempotent-running-vm',
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => Running::class,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu:24.04',
        ]);

        $this->assertTrue($service->start($runningVm));
        $this->assertTrue($runningVm->fresh()->status->equals(Running::class));

        $stoppedVm = VirtualMachine::create([
            'user_id' => $this->tenant->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'idempotent-stopped-vm',
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => Stopped::class,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu:24.04',
        ]);

        $this->assertTrue($service->stop($stoppedVm));
        $this->assertTrue($stoppedVm->fresh()->status->equals(Stopped::class));

        $suspendedVm = VirtualMachine::create([
            'user_id' => $this->tenant->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'idempotent-suspended-vm',
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => Suspended::class,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu:24.04',
        ]);

        $this->assertTrue($service->suspend($suspendedVm));
        $this->assertTrue($suspendedVm->fresh()->status->equals(Suspended::class));
    }

    public function test_handle_action_request_reinstall_does_not_deadlock_under_sync_queue(): void
    {
        config(['queue.default' => 'sync']);

        $driver = new FakeHypervisorDriver;
        HypervisorManager::fake($driver);

        Image::firstOrCreate(
            ['name' => 'ubuntu:24.04'],
            [
                'source' => 'https://images.linuxcontainers.org',
                'protocol' => 'simplestreams',
                'os_type' => 'linux',
                'enabled' => true,
            ]
        );

        $vm = VirtualMachine::create([
            'user_id' => $this->tenant->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'sync-reinstall-vm',
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => Running::class,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu:24.04',
        ]);

        app(AllocateIpAction::class)->handle($this->pool, $vm, $this->tenant);

        $driver->setInstanceState($vm, [
            'status' => 'Running',
            'network' => [
                'eth0' => [
                    'addresses' => [
                        [
                            'family' => 'inet',
                            'address' => $vm->fresh()->ipv4_address,
                            'netmask' => '32',
                            'scope' => 'global',
                        ],
                    ],
                ],
            ],
        ]);

        $service = app(VmLifecycleService::class);
        $service->handleActionRequest($vm, 'reinstall', false, $this->tenant);

        $fresh = $vm->fresh();
        $this->assertTrue($fresh->status->equals(Running::class));
        $this->assertSame(NetworkStatus::Observed, $fresh->network_status);
    }

    public function test_lifecycle_action_eligibility_rejects_disallowed_states(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        Queue::fake();

        $cases = [
            ['start', Provisioning::class],
            ['start', Running::class],
            ['start', Failed::class],
            ['stop', Provisioning::class],
            ['stop', Stopped::class],
            ['stop', Failed::class],
            ['restart', Provisioning::class],
            ['restart', Failed::class],
            ['suspend', Provisioning::class],
            ['suspend', Suspended::class],
            ['suspend', Failed::class],
            ['delete', Provisioning::class],
            ['delete', Deleting::class],
            ['delete', Deleted::class],
            ['reinstall', Provisioning::class],
            ['reinstall', Deleting::class],
            ['reinstall', Deleted::class],
        ];

        foreach ($cases as [$action, $stateClass]) {
            $vm = VirtualMachine::create([
                'user_id' => $this->tenant->id,
                'host_id' => $this->host->id,
                'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
                'name' => 'elig-'.$action.'-'.strtolower(class_basename($stateClass)).'-'.uniqid(),
                'incus_project' => 'default',
                'instance_type' => 'virtual-machine',
                'status' => $stateClass,
                'cpu_cores' => 1,
                'ram_mb' => 1024,
                'disk_gb' => 10,
                'os_image' => 'ubuntu:24.04',
            ]);

            $this->actingAs($this->tenant)
                ->postJson("/api/v1/vms/{$vm->id}/action", ['action' => $action])
                ->assertStatus(409);
        }
    }
}
