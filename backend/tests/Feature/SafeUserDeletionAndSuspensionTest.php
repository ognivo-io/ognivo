<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Ipam\EmergencyReleaseAction;
use App\Actions\Ipam\ReleaseIpAction;
use App\Audit\AuditAction;
use App\Enums\IpAllocationStatus;
use App\Enums\NetworkStatus;
use App\Enums\Vm\VmLockScope;
use App\Enums\Vm\VmSuspensionReason;
use App\Jobs\DeleteUserWorkloadsJob;
use App\Jobs\EnforceVmSuspensionJob;
use App\Models\AuditLog;
use App\Models\Host;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Services\Hypervisor\Contracts\HypervisorDriverInterface;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\UserService;
use App\Services\VmLifecycleService;
use App\States\User\Deleting as UserDeleting;
use App\States\User\DeletionFailed as UserDeletionFailed;
use App\States\User\Suspended as UserSuspended;
use App\States\Vm\Deleted;
use App\States\Vm\Failed;
use App\States\Vm\Running;
use App\States\Vm\Stopped;
use App\States\Vm\Suspended;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

final class SafeUserDeletionAndSuspensionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $customer;

    private Host $host;

    private FakeHypervisorDriver $fakeDriver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();

        $this->fakeDriver = new FakeHypervisorDriver;
        HypervisorManager::fake($this->fakeDriver);

        $this->admin = User::factory()->create([
            'email' => 'admin-safety@test.local',
            'status' => 'active',
        ]);
        $this->admin->assignRole('admin');

        $this->customer = User::factory()->create([
            'email' => 'customer-safety@test.local',
            'status' => 'active',
            'project_name' => 'proj-customer-safety',
        ]);
        $this->customer->assignRole('customer');

        $this->host = Host::create([
            'name' => 'node-safe-1',
            'region' => 'Sofia',
            'endpoint_url' => 'https://10.10.10.1:8443',
            'driver' => 'fake',
            'is_active' => true,
            'total_cpu_cores' => 32,
            'total_ram_mb' => 65536,
        ]);
    }

    protected function tearDown(): void
    {
        HypervisorManager::resetFake();
        parent::tearDown();
    }

    public function test_hypervisor_failure_leaves_user_in_visible_deletion_failed_state_without_losing_vm_rows(): void
    {
        // 1. Create VMs and an IP assigned to the customer
        $pool = IpPool::create([
            'name' => 'Safety Pool',
            'subnet' => '10.123.45.0/24',
            'gateway' => '10.123.45.1',
            'host_id' => $this->host->id,
        ]);

        $vm1 = VirtualMachine::create([
            'user_id' => $this->customer->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'safe-vm-1',
            'incus_project' => 'proj-customer-safety',
            'instance_type' => 'virtual-machine',
            'status' => Running::class,
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
            'os_image' => 'ubuntu:24.04',
            'ipv4_address' => '10.123.45.10',
        ]);

        $vm2 = VirtualMachine::create([
            'user_id' => $this->customer->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'safe-vm-2',
            'incus_project' => 'proj-customer-safety',
            'instance_type' => 'container',
            'status' => Stopped::class,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'alpine:3.20',
            'ipv4_address' => '10.123.45.11',
        ]);

        $ip = IpAllocation::create([
            'pool_id' => $pool->id,
            'user_id' => $this->customer->id,
            'virtual_machine_id' => $vm1->id,
            'address' => inet_pton('10.123.45.10'),
            'ip_string' => '10.123.45.10',
            'status' => 'allocated',
        ]);

        // 2. Configure fake driver to fail on deleteInstance
        $this->fakeDriver->setFailAction('deleteInstance', true);

        // 3. Admin calls DELETE /api/admin/users/{id}
        $response = $this->actingAs($this->admin)
            ->deleteJson(sprintf('/api/v1/admin/users/%d', $this->customer->id));

        // Returns 202 with status deleting
        $response->assertStatus(202);
        $response->assertJson([
            'status' => 'deleting',
        ]);

        // 4. Assert user row STILL exists and is in "deletion_failed" status
        $this->customer->refresh();
        $this->assertTrue($this->customer->status->equals(UserDeletionFailed::class));
        $this->assertDatabaseHas('users', [
            'id' => $this->customer->id,
            'status' => 'deletion_failed',
        ]);

        // 5. Assert VM rows are NOT lost
        $this->assertDatabaseHas('virtual_machines', ['id' => $vm1->id]);
        $this->assertDatabaseHas('virtual_machines', ['id' => $vm2->id]);
        $this->assertSame(2, $this->customer->virtualMachines()->count());

        // 6. Assert IP address was not freed prematurely
        $ip->refresh();
        $this->assertSame($this->customer->id, $ip->user_id);
        $this->assertSame(IpAllocationStatus::Allocated, $ip->status);

        // 7. Admin user list and show endpoints reflect the visible "deletion_failed" state
        $listRes = $this->actingAs($this->admin)->getJson('/api/v1/admin/users?status=deletion_failed');
        $listRes->assertOk();
        $listRes->assertJsonFragment([
            'id' => $this->customer->id,
            'status' => 'deletion_failed',
        ]);

        $showRes = $this->actingAs($this->admin)->getJson(sprintf('/api/v1/admin/users/%d', $this->customer->id));
        $showRes->assertOk();
        $showRes->assertJsonPath('user.status', 'deletion_failed');
    }

    public function test_hypervisor_project_deletion_failure_leaves_user_in_deletion_failed_state_without_losing_vm_rows(): void
    {
        $vm = VirtualMachine::create([
            'user_id' => $this->customer->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'safe-vm-proj-fail',
            'incus_project' => 'proj-customer-safety',
            'instance_type' => 'virtual-machine',
            'status' => Running::class,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu:24.04',
        ]);

        // Allow VM deletion to succeed, but project deletion to fail
        $this->fakeDriver->setFailAction('deleteInstance', false);
        $this->fakeDriver->setFailAction('deleteProject', true);

        $response = $this->actingAs($this->admin)
            ->deleteJson(sprintf('/api/v1/admin/users/%d', $this->customer->id));

        $response->assertStatus(202);

        $this->customer->refresh();
        $this->assertTrue($this->customer->status->equals(UserDeletionFailed::class));
        $this->assertDatabaseHas('users', ['id' => $this->customer->id, 'status' => 'deletion_failed']);
        $this->assertDatabaseHas('virtual_machines', ['id' => $vm->id]);
    }

    public function test_successful_user_deletion_deletes_instances_project_frees_ips_and_removes_db_rows(): void
    {
        $pool = IpPool::create([
            'name' => 'Clean Pool',
            'subnet' => '10.200.0.0/24',
            'gateway' => '10.200.0.1',
            'host_id' => $this->host->id,
        ]);

        $vm = VirtualMachine::create([
            'user_id' => $this->customer->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'clean-vm',
            'incus_project' => 'proj-customer-safety',
            'instance_type' => 'virtual-machine',
            'status' => Running::class,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu:24.04',
        ]);

        $ip = IpAllocation::create([
            'pool_id' => $pool->id,
            'user_id' => $this->customer->id,
            'virtual_machine_id' => $vm->id,
            'address' => inet_pton('10.200.0.50'),
            'ip_string' => '10.200.0.50',
            'status' => 'allocated',
        ]);

        $this->fakeDriver->projects[] = 'proj-customer-safety';

        $response = $this->actingAs($this->admin)
            ->deleteJson(sprintf('/api/v1/admin/users/%d', $this->customer->id));

        $response->assertStatus(202);

        // Under sync queue, everything completed
        $this->assertDatabaseMissing('users', ['id' => $this->customer->id]);
        $this->assertDatabaseMissing('virtual_machines', ['id' => $vm->id]);

        // IP address allocation is deleted with user cascade in ranged IPAM
        $this->assertDatabaseMissing('ip_allocations', ['id' => $ip->id]);

        // Incus project removed on hypervisor
        $this->assertNotContains('proj-customer-safety', $this->fakeDriver->projects);
    }

    public function test_user_deletion_marks_user_inactive_and_revokes_tokens(): void
    {
        Queue::fake([DeleteUserWorkloadsJob::class]);

        $token = $this->customer->createToken('active-token')->plainTextToken;
        $this->assertCount(1, $this->customer->tokens);

        $response = $this->actingAs($this->admin)
            ->deleteJson(sprintf('/api/v1/admin/users/%d', $this->customer->id));

        $response->assertStatus(202);
        $response->assertJson([
            'status' => 'deleting',
        ]);

        // User is marked deleting (inactive) and tokens are revoked
        $this->customer->refresh();
        $this->assertTrue($this->customer->status->equals(UserDeleting::class));
        $this->assertCount(0, $this->customer->tokens);

        Queue::assertPushed(DeleteUserWorkloadsJob::class, function ($job) {
            return $job->user->id === $this->customer->id;
        });
    }

    public function test_user_service_suspend_user_workloads_locks_vms_and_dispatches_enforce_job_for_active_only(): void
    {
        Queue::fake([EnforceVmSuspensionJob::class]);

        $runningVm = VirtualMachine::create([
            'user_id' => $this->customer->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'susp-running-vm',
            'incus_project' => 'proj-customer-safety',
            'instance_type' => 'virtual-machine',
            'status' => Running::class,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu:24.04',
        ]);

        $frozenVm = VirtualMachine::create([
            'user_id' => $this->customer->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'susp-frozen-vm',
            'incus_project' => 'proj-customer-safety',
            'instance_type' => 'container',
            'status' => Suspended::class,
            'cpu_cores' => 1,
            'ram_mb' => 512,
            'disk_gb' => 5,
            'os_image' => 'alpine:3.20',
        ]);

        $stoppedVm = VirtualMachine::create([
            'user_id' => $this->customer->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'susp-stopped-vm',
            'incus_project' => 'proj-customer-safety',
            'instance_type' => 'container',
            'status' => Stopped::class,
            'cpu_cores' => 1,
            'ram_mb' => 512,
            'disk_gb' => 5,
            'os_image' => 'alpine:3.20',
        ]);

        app(UserService::class)->updateStatus($this->admin, $this->customer, 'suspended');

        $this->customer->refresh();
        $this->assertTrue($this->customer->status->equals(UserSuspended::class));

        foreach ([$runningVm, $frozenVm, $stoppedVm] as $vm) {
            $fresh = $vm->fresh('locks');
            $this->assertTrue($fresh->isSuspended());
            $this->assertTrue($fresh->hasLock(VmLockScope::Account));
            $this->assertSame(VmSuspensionReason::AccountSuspended, $fresh->primaryLock()?->reason);
        }

        Queue::assertPushed(EnforceVmSuspensionJob::class, fn (EnforceVmSuspensionJob $job): bool => $job->vmId === $runningVm->id);
        Queue::assertPushed(EnforceVmSuspensionJob::class, fn (EnforceVmSuspensionJob $job): bool => $job->vmId === $frozenVm->id);
        Queue::assertNotPushed(EnforceVmSuspensionJob::class, fn (EnforceVmSuspensionJob $job): bool => $job->vmId === $stoppedVm->id);
    }

    public function test_admin_cannot_transition_deleting_user_back_to_active_or_other_assignable_states(): void
    {
        $this->customer->status->transitionTo(UserDeleting::class);

        foreach (['active', 'suspended', 'inactive', 'pending'] as $targetStatus) {
            $statusRes = $this->actingAs($this->admin)
                ->postJson(sprintf('/api/v1/admin/users/%d/status', $this->customer->id), [
                    'status' => $targetStatus,
                ]);
            $statusRes->assertStatus(422);

            $updateRes = $this->actingAs($this->admin)
                ->putJson(sprintf('/api/v1/admin/users/%d', $this->customer->id), [
                    'name' => $this->customer->name,
                    'email' => $this->customer->email,
                    'role' => 'customer',
                    'status' => $targetStatus,
                ]);
            $updateRes->assertStatus(422);
        }

        $this->customer->refresh();
        $this->assertTrue($this->customer->status->equals(UserDeleting::class));
    }

    public function test_deletion_failed_user_can_retry_deletion_or_move_to_inactive_suspended_but_not_active(): void
    {
        Queue::fake([DeleteUserWorkloadsJob::class]);

        $this->customer->status->transitionTo(UserDeleting::class);
        $this->customer->status->transitionTo(UserDeletionFailed::class);

        $activeRes = $this->actingAs($this->admin)
            ->postJson(sprintf('/api/v1/admin/users/%d/status', $this->customer->id), [
                'status' => 'active',
            ]);
        $activeRes->assertStatus(422);

        $pendingRes = $this->actingAs($this->admin)
            ->postJson(sprintf('/api/v1/admin/users/%d/status', $this->customer->id), [
                'status' => 'pending',
            ]);
        $pendingRes->assertStatus(422);

        // Retrying deletion transitions DeletionFailed -> Deleting and queues DeleteUserWorkloadsJob
        $retryRes = $this->actingAs($this->admin)
            ->deleteJson(sprintf('/api/v1/admin/users/%d', $this->customer->id));
        $retryRes->assertStatus(202);

        $this->customer->refresh();
        $this->assertTrue($this->customer->status->equals(UserDeleting::class));
        Queue::assertPushed(DeleteUserWorkloadsJob::class, 1);

        // Calling delete() again while Deleting is idempotent and does not dispatch a duplicate job
        $idempotentRes = $this->actingAs($this->admin)
            ->deleteJson(sprintf('/api/v1/admin/users/%d', $this->customer->id));
        $idempotentRes->assertStatus(202);
        Queue::assertPushed(DeleteUserWorkloadsJob::class, 1);
    }

    public function test_updating_user_to_suspended_via_admin_update_locks_vms_and_dispatches_enforce_job(): void
    {
        Queue::fake([EnforceVmSuspensionJob::class]);

        $vm = VirtualMachine::create([
            'user_id' => $this->customer->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'admin-update-lock-vm',
            'incus_project' => 'proj-customer-safety',
            'instance_type' => 'virtual-machine',
            'status' => Running::class,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu:24.04',
        ]);

        $res = $this->actingAs($this->admin)
            ->putJson(sprintf('/api/v1/admin/users/%d', $this->customer->id), [
                'name' => $this->customer->name,
                'email' => $this->customer->email,
                'role' => 'customer',
                'status' => 'suspended',
            ]);

        $res->assertOk();
        $this->customer->refresh();
        $this->assertTrue($this->customer->status->equals(UserSuspended::class));
        $freshVm = $vm->fresh('locks');
        $this->assertTrue($freshVm->isSuspended());
        $this->assertTrue($freshVm->hasLock(VmLockScope::Account));
        $this->assertSame(VmSuspensionReason::AccountSuspended, $freshVm->primaryLock()?->reason);

        Queue::assertPushed(EnforceVmSuspensionJob::class, fn (EnforceVmSuspensionJob $job): bool => $job->vmId === $vm->id);
    }

    public function test_delete_user_workloads_job_is_idempotent_when_already_deletion_failed(): void
    {
        $this->customer->status->transitionTo(UserDeleting::class);
        $this->customer->status->transitionTo(UserDeletionFailed::class);

        $job = new DeleteUserWorkloadsJob($this->customer);
        $job->failed(new \RuntimeException('Simulated retry exhaustion'));

        $this->customer->refresh();
        $this->assertTrue($this->customer->status->equals(UserDeletionFailed::class));
    }

    public function test_delete_user_workloads_job_delegates_ip_release_to_ip_management_service(): void
    {
        $pool = IpPool::create([
            'name' => 'Delegate Release Pool',
            'subnet' => '10.201.0.0/24',
            'gateway' => '10.201.0.1',
            'host_id' => $this->host->id,
        ]);

        // Pre-deleted VM that still has an allocated IP and Assigned network_status
        $vm = VirtualMachine::create([
            'user_id' => $this->customer->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'pre-deleted-vm-with-ip',
            'incus_project' => 'proj-customer-safety',
            'instance_type' => 'virtual-machine',
            'status' => Deleted::class,
            'network_status' => NetworkStatus::Assigned,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu:24.04',
            'ipv4_address' => '10.201.0.50',
        ]);

        $ip = IpAllocation::create([
            'pool_id' => $pool->id,
            'user_id' => $this->customer->id,
            'virtual_machine_id' => $vm->id,
            'address' => inet_pton('10.201.0.50'),
            'ip_string' => '10.201.0.50',
            'status' => IpAllocationStatus::Allocated,
        ]);

        $observedVmNetworkStatus = null;
        $observedIpv4 = 'not-cleared';
        VirtualMachine::saved(function (VirtualMachine $savedVm) use ($vm, &$observedVmNetworkStatus, &$observedIpv4): void {
            if ($savedVm->id === $vm->id) {
                $observedVmNetworkStatus = $savedVm->network_status;
                $observedIpv4 = $savedVm->ipv4_address;
            }
        });

        $job = new DeleteUserWorkloadsJob($this->customer);
        $job->handle(app(VmLifecycleService::class), app(HypervisorManager::class), app(ReleaseIpAction::class), app(EmergencyReleaseAction::class));

        $this->assertSame(NetworkStatus::Unassigned, $observedVmNetworkStatus);
        $this->assertNull($observedIpv4);
        $this->assertDatabaseHas('audit_logs', [
            'action' => AuditAction::IpReleased->value,
            'subject_id' => (string) $ip->id,
        ]);
        $this->assertSame(1, AuditLog::where('action', AuditAction::IpReleased->value)->where('subject_id', (string) $ip->id)->count());
    }

    public function test_delete_user_workloads_job_connection_exception_and_500_leave_user_deletion_failed_and_hold_resources(): void
    {
        $pool = IpPool::create([
            'name' => 'Safety Exception Pool',
            'subnet' => '10.202.0.0/24',
            'gateway' => '10.202.0.1',
            'host_id' => $this->host->id,
        ]);

        $cases = [
            'connection_exception' => new ConnectionException('cURL error 28: timed out'),
            'http_500' => new RequestException(new ClientResponse(new PsrResponse(500, ['Content-Type' => 'application/json'], '{"error":"boom"}'))),
        ];

        $octet = 10;
        foreach ($cases as $label => $exception) {
            $octet++;
            $user = User::factory()->create([
                'email' => "safety-{$label}@test.local",
                'status' => 'active',
                'project_name' => "proj-safety-{$label}",
            ]);
            $user->assignRole('customer');

            $vm = VirtualMachine::create([
                'user_id' => $user->id,
                'host_id' => $this->host->id,
                'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
                'name' => "safe-exc-{$label}",
                'incus_project' => "proj-safety-{$label}",
                'instance_type' => 'virtual-machine',
                'status' => Running::class,
                'cpu_cores' => 1,
                'ram_mb' => 1024,
                'disk_gb' => 10,
                'os_image' => 'ubuntu:24.04',
                'ipv4_address' => "10.202.0.{$octet}",
            ]);

            $ip = IpAllocation::create([
                'pool_id' => $pool->id,
                'user_id' => $user->id,
                'virtual_machine_id' => $vm->id,
                'address' => inet_pton("10.202.0.{$octet}"),
                'ip_string' => "10.202.0.{$octet}",
                'status' => IpAllocationStatus::Allocated,
            ]);

            $driver = Mockery::mock(HypervisorDriverInterface::class);
            $driver->shouldReceive('deleteInstance')->once()->andThrow($exception);
            HypervisorManager::fake($driver);

            $this->actingAs($this->admin)
                ->deleteJson(sprintf('/api/v1/admin/users/%d', $user->id))
                ->assertStatus(202);

            $this->assertTrue($user->fresh()->status->equals(UserDeletionFailed::class), "User should be deletion_failed for [{$label}].");
            $this->assertDatabaseHas('virtual_machines', ['id' => $vm->id]);
            $freshVm = $vm->fresh();
            $this->assertTrue($freshVm->status->equals(Failed::class));
            $this->assertTrue($freshVm->resources_held, "resources_held must stay true for [{$label}].");
            $this->assertSame(IpAllocationStatus::Allocated, $ip->fresh()->status, "IP must stay Allocated for [{$label}].");
        }
    }
}
