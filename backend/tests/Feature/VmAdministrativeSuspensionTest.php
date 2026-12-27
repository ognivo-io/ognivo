<?php

declare(strict_types=1);

use App\Actions\Storage\AttachStorageVolumeAction;
use App\Actions\Storage\CreateStorageVolumeAction;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\DTO\Storage\AttachStorageVolumeDTO;
use App\DTO\Storage\CreateStorageVolumeDTO;
use App\Enums\Storage\VolumeContentType;
use App\Enums\SuspensionSource;
use App\Enums\Vm\AccessStatus;
use App\Enums\Vm\VmLockScope;
use App\Enums\Vm\VmSuspensionReason;
use App\Events\AdminVirtualMachineStatusUpdated;
use App\Events\VirtualMachineStatusUpdated;
use App\Jobs\AccessProvisionJob;
use App\Jobs\EnforceVmSuspensionJob;
use App\Jobs\ExecuteVmActionJob;
use App\Jobs\ProvisionVmJob;
use App\Jobs\ReinstallVmJob;
use App\Models\AuditLog;
use App\Models\DriftReport;
use App\Models\Host;
use App\Models\ServiceToken;
use App\Models\StorageVolume;
use App\Models\User;
use App\Models\UserQuota;
use App\Models\VirtualMachine;
use App\Models\VmLock;
use App\Models\VpsPlan;
use App\Models\VpsPlanVersion;
use App\Services\Access\GuestAccessLock;
use App\Services\Access\VmAccessService;
use App\Services\ConsoleTicketService;
use App\Services\GuestAccessService;
use App\Services\Hypervisor\Contracts\HypervisorDriverInterface;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\GuestOs\GuestOsResolver;
use App\Services\Hypervisor\HypervisorGateway;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\Hypervisor\IncusEventSyncService;
use App\Services\VmLifecycleService;
use App\Services\VmReconciliationService;
use App\Services\VmSnapshotService;
use App\Services\Vps\VpsPlanChangeValidator;
use App\States\Snapshot\Ready as SnapshotReady;
use App\States\StorageVolume\Available as VolumeAvailable;
use App\States\Vm\Provisioning;
use App\States\Vm\Running;
use App\States\Vm\Stopped;
use App\States\Vm\Suspended;
use App\States\VpsPlan\Published as PlanPublished;
use App\States\VpsPlanVersion\Published as VersionPublished;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

    $this->admin = User::factory()->create(['status' => 'active']);
    $this->admin->assignRole('admin');

    $this->customer = User::factory()->create(['status' => 'active', 'project_name' => 'proj-susp-test']);
    $this->customer->assignRole('customer');

    UserQuota::create([
        'user_id' => $this->customer->id,
        'max_vms' => 10,
        'max_cpu_cores' => 16,
        'max_ram_mb' => 32768,
        'max_storage_gb' => 500,
        'max_volumes' => 5,
        'max_volume_storage_gb' => 100,
        'max_ips' => 10,
        'max_snapshots' => 5,
    ]);

    $this->host = Host::create([
        'name' => 'susp-node-1',
        'endpoint_url' => 'https://127.0.0.1:8443',
        'driver' => 'fake',
        'is_active' => true,
        'total_cpu_cores' => 32,
        'total_ram_mb' => 65536,
    ]);

    $this->poolId = ensureDefaultPoolId($this->host->id);

    $this->externalSecret = 'srv_test_ext_suspend_token_1234567890';
    ServiceToken::create([
        'name' => 'Billing Integration',
        'token_prefix' => substr($this->externalSecret, 0, 12),
        'token_hash' => hash('sha256', substr($this->externalSecret, 4)),
        'abilities' => ['vms:read', 'vms:lifecycle', 'vms:access', 'vms:plan_change'],
        'created_by' => $this->admin->id,
    ]);

    $this->fakeDriver = new FakeHypervisorDriver;
    HypervisorManager::fake($this->fakeDriver);
});

afterEach(function (): void {
    HypervisorManager::resetFake();
});

function makeSuspensionVm(User $user, Host $host, int $poolId, array $overrides = []): VirtualMachine
{
    $lockAttrs = null;
    if (array_key_exists('suspended_at', $overrides) || array_key_exists('suspension_reason', $overrides)) {
        $scope = ($overrides['suspended_by_source'] ?? SuspensionSource::Admin) === SuspensionSource::External
            ? VmLockScope::External
            : (($overrides['suspension_reason'] ?? null) === VmSuspensionReason::AccountSuspended
                ? VmLockScope::Account
                : VmLockScope::Admin);

        $lockAttrs = [
            'scope' => $scope,
            'reason' => $overrides['suspension_reason'] ?? VmSuspensionReason::Manual,
            'note' => $overrides['suspension_note'] ?? null,
            'created_by_id' => $overrides['suspended_by_id'] ?? null,
            'created_by_source' => $overrides['suspended_by_source'] ?? SuspensionSource::Admin,
        ];
    }

    unset(
        $overrides['suspended_at'],
        $overrides['suspension_reason'],
        $overrides['suspension_note'],
        $overrides['suspended_by_id'],
        $overrides['suspended_by_source'],
    );

    $vm = VirtualMachine::create(array_merge([
        'user_id' => $user->id,
        'host_id' => $host->id,
        'host_storage_pool_id' => $poolId,
        'name' => 'vm-'.uniqid(),
        'incus_project' => 'proj-susp-test',
        'instance_type' => 'virtual-machine',
        'status' => Running::class,
        'cpu_cores' => 1,
        'ram_mb' => 1024,
        'disk_gb' => 10,
        'os_image' => 'ubuntu:24.04',
    ], $overrides));

    if ($lockAttrs !== null) {
        VmLock::create(array_merge(['virtual_machine_id' => $vm->id], $lockAttrs));
        $vm->load('locks');
    }

    return $vm;
}

test('admin suspend returns 202 for running VM, dispatches EnforceVmSuspensionJob, and exposes tenant audit without internal note', function (): void {
    Queue::fake([EnforceVmSuspensionJob::class]);
    $vm = makeSuspensionVm($this->customer, $this->host, $this->poolId);

    $res = $this->actingAs($this->admin)->postJson("/api/v1/admin/vms/{$vm->id}/suspend", [
        'reason' => 'abuse',
        'note' => 'Outbound spam complaint #42',
        'force' => true,
    ]);

    $res->assertStatus(202)
        ->assertJsonPath('virtual_machine.is_suspended', true)
        ->assertJsonPath('virtual_machine.suspension_reason', 'abuse')
        ->assertJsonPath('virtual_machine.suspension_note', 'Outbound spam complaint #42')
        ->assertJsonPath('virtual_machine.suspended_by_id', $this->admin->id)
        ->assertJsonPath('virtual_machine.suspended_by_source', 'admin')
        ->assertJsonPath('virtual_machine.capabilities.can_reset_password', false)
        ->assertJsonPath('virtual_machine.capabilities.can_manage_keys', false)
        ->assertJsonPath('virtual_machine.capabilities.can_retry', false)
        ->assertJsonPath('virtual_machine.capabilities.unavailable_reason', 'administratively_suspended');

    Queue::assertPushedOn('high', EnforceVmSuspensionJob::class, fn (EnforceVmSuspensionJob $job): bool => $job->vmId === $vm->id && $job->force === true);

    $audit = AuditLog::where('action', AuditAction::VmAdminSuspended->value)
        ->where('subject_id', (string) $vm->id)
        ->first();
    expect($audit)->not->toBeNull()
        ->and($audit->visibility)->toBe('tenant')
        ->and($audit->context['note'] ?? null)->toBe('Outbound spam complaint #42');

    $tenantAuditRes = $this->actingAs($this->customer)->getJson('/api/v1/audit');
    $tenantAuditRes->assertOk();
    $suspendEntry = collect($tenantAuditRes->json('data'))
        ->firstWhere('action', AuditAction::VmAdminSuspended->value);
    expect($suspendEntry)->not->toBeNull()
        ->and($suspendEntry['context']['reason'] ?? null)->toBe('abuse')
        ->and(array_key_exists('note', $suspendEntry['context'] ?? []))->toBeFalse();
});

test('multi-source locks keep admin and external slots independent', function (): void {
    Queue::fake([EnforceVmSuspensionJob::class]);
    $stoppedVm = makeSuspensionVm($this->customer, $this->host, $this->poolId, ['status' => Stopped::class]);

    $extHeaders = ['Authorization' => 'Bearer '.$this->externalSecret];

    // Scenario 1: Billing locks unpaid -> Admin adds abuse lock -> Admin lifts admin lock -> billing lock REMAINS
    $this->withHeaders($extHeaders)
        ->postJson("/api/v1/external/vms/{$stoppedVm->id}/suspend", [
            'reason' => 'unpaid',
            'note' => 'Invoice #99',
        ])
        ->assertOk()
        ->assertJsonPath('virtual_machine.is_suspended', true)
        ->assertJsonPath('virtual_machine.suspended_by_source', 'external')
        ->assertJsonPath('virtual_machine.suspension_note', 'Invoice #99')
        ->assertJsonCount(1, 'virtual_machine.locks');

    Queue::assertNothingPushed();

    $this->actingAs($this->admin)
        ->postJson("/api/v1/admin/vms/{$stoppedVm->id}/suspend", [
            'reason' => 'security',
            'note' => 'Compromised host',
        ])
        ->assertOk()
        ->assertJsonPath('virtual_machine.suspended_by_source', 'admin')
        ->assertJsonCount(2, 'virtual_machine.locks');

    // Default admin unsuspend removes ONLY the admin slot; external lock stays!
    $this->actingAs($this->admin)
        ->postJson("/api/v1/admin/vms/{$stoppedVm->id}/unsuspend")
        ->assertOk()
        ->assertJsonPath('virtual_machine.is_suspended', true)
        ->assertJsonPath('virtual_machine.suspended_by_source', 'external')
        ->assertJsonPath('virtual_machine.suspension_reason', 'unpaid')
        ->assertJsonCount(1, 'virtual_machine.locks');

    // Admin can explicitly override external slot with scope=external
    $this->actingAs($this->admin)
        ->postJson("/api/v1/admin/vms/{$stoppedVm->id}/unsuspend", ['scope' => 'external'])
        ->assertOk()
        ->assertJsonPath('virtual_machine.is_suspended', false)
        ->assertJsonCount(0, 'virtual_machine.locks')
        ->assertJsonPath('virtual_machine.status', 'stopped');

    // When ONLY admin lock exists, external unsuspend returns 403
    $this->actingAs($this->admin)
        ->postJson("/api/v1/admin/vms/{$stoppedVm->id}/suspend", ['reason' => 'abuse'])
        ->assertOk();

    $this->withHeaders($extHeaders)
        ->postJson("/api/v1/external/vms/{$stoppedVm->id}/unsuspend")
        ->assertStatus(403)
        ->assertJsonPath('code', 'ADMIN_LOCK_OVERRIDE_FORBIDDEN');

    expect(AuditLog::where('action', AuditAction::VmAdminUnsuspended->value)->where('subject_id', (string) $stoppedVm->id)->exists())->toBeTrue();
});

test('multi-source locks isolate account suspension from external billing locks in both orders', function (): void {
    Queue::fake([EnforceVmSuspensionJob::class]);
    $extHeaders = ['Authorization' => 'Bearer '.$this->externalSecret];

    // Scenario 2: Admin suspends account -> Billing adds unpaid lock -> Admin reactivates account -> billing lock REMAINS
    $vm2 = makeSuspensionVm($this->customer, $this->host, $this->poolId, ['status' => Stopped::class]);

    $this->actingAs($this->admin)
        ->postJson("/api/v1/admin/users/{$this->customer->id}/status", ['status' => 'suspended', 'reason' => 'abuse'])
        ->assertOk();

    expect($vm2->fresh('locks')->hasLock(VmLockScope::Account))->toBeTrue();

    $this->withHeaders($extHeaders)
        ->postJson("/api/v1/external/vms/{$vm2->id}/suspend", ['reason' => 'unpaid', 'note' => 'Invoice #200'])
        ->assertOk()
        ->assertJsonCount(2, 'virtual_machine.locks');

    $this->actingAs($this->admin)
        ->postJson("/api/v1/admin/users/{$this->customer->id}/status", ['status' => 'active'])
        ->assertOk();

    $vm2Fresh = $vm2->fresh('locks');
    expect($vm2Fresh->isSuspended())->toBeTrue()
        ->and($vm2Fresh->hasLock(VmLockScope::Account))->toBeFalse()
        ->and($vm2Fresh->hasLock(VmLockScope::External))->toBeTrue();

    // Scenario 3: Billing lock exists -> Admin suspends account -> Billing lifts billing lock -> account lock REMAINS
    $this->actingAs($this->admin)
        ->postJson("/api/v1/admin/users/{$this->customer->id}/status", ['status' => 'suspended', 'reason' => 'security'])
        ->assertOk();

    expect($vm2->fresh('locks')->locks)->toHaveCount(2);

    $this->withHeaders($extHeaders)
        ->postJson("/api/v1/external/vms/{$vm2->id}/unsuspend")
        ->assertOk()
        ->assertJsonPath('virtual_machine.is_suspended', true)
        ->assertJsonPath('virtual_machine.suspension_reason', 'account_suspended')
        ->assertJsonCount(1, 'virtual_machine.locks');
});

test('locked VM enforces tenant read-only 403 and hides admin-only lock fields in API and tenant broadcasts', function (): void {
    $vm = makeSuspensionVm($this->customer, $this->host, $this->poolId, [
        'status' => Running::class,
        'suspended_at' => now(),
        'suspension_reason' => VmSuspensionReason::Abuse,
        'suspension_note' => 'Internal abuse ticket #777',
        'suspended_by_id' => $this->admin->id,
        'suspended_by_source' => SuspensionSource::Admin,
    ]);

    // Tenant GET succeeds with public lock fields only
    $showRes = $this->actingAs($this->customer)->getJson("/api/v1/vms/{$vm->id}");
    $showRes->assertOk()
        ->assertJsonPath('is_suspended', true)
        ->assertJsonPath('suspension_reason', 'abuse')
        ->assertJsonMissingPath('suspension_note')
        ->assertJsonMissingPath('suspended_by_id')
        ->assertJsonMissingPath('suspended_by_source')
        ->assertJsonCount(1, 'locks')
        ->assertJsonPath('locks.0.scope', 'admin')
        ->assertJsonPath('locks.0.reason', 'abuse')
        ->assertJsonMissingPath('locks.0.note')
        ->assertJsonMissingPath('locks.0.created_by_id')
        ->assertJsonMissingPath('locks.0.created_by_source');

    // Broadcast privacy check (delta & full)
    $tenantDelta = (new VirtualMachineStatusUpdated($vm, true))->vm;
    expect($tenantDelta)->toHaveKeys(['is_suspended', 'suspended_at', 'suspension_reason', 'locks'])
        ->and($tenantDelta)->not->toHaveKey('suspension_note')
        ->and($tenantDelta)->not->toHaveKey('suspended_by_id')
        ->and($tenantDelta)->not->toHaveKey('suspended_by_source')
        ->and($tenantDelta['locks'][0])->not->toHaveKey('note');

    $tenantFull = (new VirtualMachineStatusUpdated($vm, false))->vm;
    expect($tenantFull)->toHaveKeys(['is_suspended', 'suspended_at', 'suspension_reason', 'locks'])
        ->and($tenantFull)->not->toHaveKey('suspension_note')
        ->and($tenantFull)->not->toHaveKey('suspended_by_id')
        ->and($tenantFull)->not->toHaveKey('suspended_by_source')
        ->and($tenantFull['locks'][0])->not->toHaveKey('note');

    $adminDelta = (new AdminVirtualMachineStatusUpdated($vm, true))->vm;
    expect($adminDelta['suspension_note'])->toBe('Internal abuse ticket #777')
        ->and($adminDelta['suspended_by_id'])->toBe($this->admin->id)
        ->and($adminDelta['suspended_by_source'])->toBe('admin')
        ->and($adminDelta['locks'][0]['note'])->toBe('Internal abuse ticket #777');

    $adminFull = (new AdminVirtualMachineStatusUpdated($vm, false))->vm;
    expect($adminFull['suspension_note'])->toBe('Internal abuse ticket #777')
        ->and($adminFull['suspended_by_id'])->toBe($this->admin->id)
        ->and($adminFull['suspended_by_source'])->toBe('admin')
        ->and($adminFull['locks'][0]['note'])->toBe('Internal abuse ticket #777');

    // Tenant lifecycle, console, and boot log denied with 403
    $this->actingAs($this->customer)->postJson("/api/v1/vms/{$vm->id}/action", ['action' => 'stop'])->assertStatus(403);
    $this->actingAs($this->customer)->postJson("/api/v1/vms/{$vm->id}/action", ['action' => 'delete'])->assertStatus(403);
    $this->actingAs($this->customer)
        ->withHeaders(['Origin' => 'http://localhost'])
        ->withSession([
            'session_version' => max(1, $this->customer->session_version),
            'login_at' => now()->timestamp,
            'last_activity_at' => now()->timestamp,
        ])
        ->postJson("/api/v1/vms/{$vm->id}/console", ['type' => 'console'])
        ->assertStatus(403);
    $this->actingAs($this->customer)->getJson("/api/v1/vms/{$vm->id}/console-log")->assertStatus(403);

    expect(AuditLog::where('action', AuditAction::VmActionDenied->value)
        ->where('subject_id', (string) $vm->id)
        ->get()
        ->contains(fn (AuditLog $log): bool => ($log->context['reason'] ?? null) === 'vm_administratively_suspended'))->toBeTrue();
});

test('admin and external get 409 on blocked mutations and remain allowed on stop, delete, and snapshot create/delete', function (): void {
    Queue::fake();

    $vm = makeSuspensionVm($this->customer, $this->host, $this->poolId, [
        'status' => Stopped::class,
        'suspended_at' => now(),
        'suspension_reason' => VmSuspensionReason::Manual,
        'suspended_by_id' => $this->admin->id,
        'suspended_by_source' => SuspensionSource::Admin,
    ]);

    foreach (['start', 'restart', 'suspend'] as $blockedAction) {
        $this->actingAs($this->admin)
            ->postJson("/api/v1/vms/{$vm->id}/action", ['action' => $blockedAction])
            ->assertStatus(409)
            ->assertJsonPath('code', 'VM_ADMINISTRATIVELY_SUSPENDED');
    }

    // Stop and delete remain permitted for admin (stop requires Running/Suspended state)
    $vm->status->transitionTo(Running::class);
    $vm->save();

    $this->actingAs($this->admin)
        ->postJson("/api/v1/vms/{$vm->id}/action", ['action' => 'stop'])
        ->assertOk();

    $this->actingAs($this->admin)
        ->postJson("/api/v1/vms/{$vm->id}/action", ['action' => 'delete'])
        ->assertOk();

    // VmAccessService blocks password reset and retry with 409

    $accessCode = null;
    try {
        app(VmAccessService::class)->resetPassword($vm, 'generate');
    } catch (HttpResponseException $e) {
        $accessCode = $e->getResponse()->getStatusCode();
    }
    expect($accessCode)->toBe(409);

    $extHeaders = ['Authorization' => 'Bearer '.$this->externalSecret];
    $this->withHeaders($extHeaders)
        ->postJson("/api/v1/external/vms/{$vm->id}/access/password", ['password_mode' => 'generate'])
        ->assertStatus(409)
        ->assertJsonPath('code', 'VM_ADMINISTRATIVELY_SUSPENDED');

    // Snapshot create and delete allowed; restore blocked with 409
    $snap = app(VmSnapshotService::class)->create($vm, 'before-lock');
    expect($snap->name)->toBe('before-lock');
    $snap->status->transitionTo(SnapshotReady::class);
    $snap->save();

    $restoreStatus = null;
    try {
        app(VmSnapshotService::class)->restore($vm, $snap);
    } catch (HttpResponseException $e) {
        $restoreStatus = $e->getResponse()->getStatusCode();
    }
    expect($restoreStatus)->toBe(409);

    $deletedSnap = app(VmSnapshotService::class)->delete($vm, $snap);
    expect($deletedSnap->status->getValue())->toBe('deleting');

    // VpsPlanChangeValidator reports VM_ADMINISTRATIVELY_SUSPENDED
    $plan = VpsPlan::create([
        'name' => 'Plan A',
        'slug' => 'plan-a-susp',
        'status' => PlanPublished::class,
    ]);
    $version = VpsPlanVersion::create([
        'vps_plan_id' => $plan->id,
        'version' => 1,
        'instance_type' => 'virtual-machine',
        'cpu_cores' => 2,
        'ram_mb' => 2048,
        'disk_gb' => 20,
        'status' => VersionPublished::class,
    ]);
    $plan->update(['current_version_id' => $version->id]);

    $validation = app(VpsPlanChangeValidator::class)->validate($vm, $version, isAdmin: true, skipDriverAssessment: true);
    expect($validation['can_submit'])->toBeFalse()
        ->and(array_column($validation['blocking_reasons'], 'code'))->toContain('VM_ADMINISTRATIVELY_SUSPENDED');

    // Storage volume attach and Flow A create return 409
    $volume = StorageVolume::create([
        'user_id' => $this->customer->id,
        'host_id' => $this->host->id,
        'host_storage_pool_id' => $this->poolId,
        'label' => 'vol-susp',
        'incus_name' => StorageVolume::generateIncusName(),
        'incus_project' => 'proj-susp-test',
        'content_type' => VolumeContentType::Filesystem,
        'size_gb' => 10,
        'status' => VolumeAvailable::class,
        'resources_held' => true,
    ]);

    $attachStatus = null;
    try {
        app(AttachStorageVolumeAction::class)->handle($volume, new AttachStorageVolumeDTO(
            virtualMachineId: $vm->id,
            mountPath: '/mnt/data',
        ));
    } catch (HttpResponseException $e) {
        $attachStatus = $e->getResponse()->getStatusCode();
    }
    expect($attachStatus)->toBe(409);

    $flowAStatus = null;
    try {
        app(CreateStorageVolumeAction::class)->handle(new CreateStorageVolumeDTO(
            userId: $this->customer->id,
            hostId: $this->host->id,
            label: 'flow-a-vol',
            contentType: VolumeContentType::Filesystem,
            sizeGb: 10,
            virtualMachineId: $vm->id,
            mountPath: '/mnt/extra',
        ));
    } catch (HttpResponseException $e) {
        $flowAStatus = $e->getResponse()->getStatusCode();
    }
    expect($flowAStatus)->toBe(409);
});

test('IncusEventSyncService and VmReconciliationService force convergence with 60s cooldown and no state_mismatch drift', function (): void {
    Queue::fake([EnforceVmSuspensionJob::class]);
    Cache::flush();

    $vm = makeSuspensionVm($this->customer, $this->host, $this->poolId, [
        'name' => 'conv-vm-1',
        'status' => Stopped::class,
        'suspended_at' => now(),
        'suspension_reason' => VmSuspensionReason::Security,
        'suspended_by_source' => SuspensionSource::Admin,
    ]);

    // IncusEventSyncService instance-started dispatches EnforceVmSuspensionJob once per 60s
    $syncService = app(IncusEventSyncService::class);
    $event = [
        'type' => 'lifecycle',
        'metadata' => [
            'action' => 'instance-started',
            'source' => '/1.0/instances/conv-vm-1',
            'project' => 'proj-susp-test',
        ],
    ];

    $syncService->handleLifecycleEvent($this->host, $event);
    $syncService->handleLifecycleEvent($this->host, $event);

    expect($vm->fresh()->status->equals(Running::class))->toBeTrue();
    Queue::assertPushed(EnforceVmSuspensionJob::class, 1);

    // Clear throttle and run reconciliation while hypervisor reports running
    Cache::forget("vm:enforce-suspension:{$vm->id}");
    $vm->refresh();
    $vm->status->transitionTo(Stopped::class);
    $vm->save();

    $driver = Mockery::mock(HypervisorDriverInterface::class);
    $driver->shouldReceive('listProjects')->andReturn(['proj-susp-test']);
    $driver->shouldReceive('listInstances')->with('proj-susp-test')->andReturn([
        ['name' => 'conv-vm-1', 'project' => 'proj-susp-test', 'status' => 'Running'],
    ]);
    $driver->shouldReceive('getInstanceResourceSpec')->andThrow(new RuntimeException('skip resource check'));
    $driver->shouldReceive('getInstanceStorageLayout')->andThrow(new RuntimeException('skip pool check'));
    HypervisorManager::fake($driver);

    app(VmReconciliationService::class)->reconcileHost($this->host);

    expect($vm->fresh()->status->equals(Running::class))->toBeTrue()
        ->and(DriftReport::where('virtual_machine_id', $vm->id)->where('kind', 'state_mismatch')->count())->toBe(0);
    Queue::assertPushed(EnforceVmSuspensionJob::class, 2);

    // sweepStalePendingAccess skips locked VMs
    $vm->access_status = AccessStatus::Pending;
    $vm->updated_at = now()->subMinutes(10);
    $vm->saveQuietly();
    $dispatched = app(VmReconciliationService::class)->sweepStalePendingAccess($this->host->id);
    expect($dispatched)->toBe(0);
});

test('in-flight jobs skip start and access provisioning on locked VMs', function (): void {
    $vm = makeSuspensionVm($this->customer, $this->host, $this->poolId, [
        'status' => Provisioning::class,
        'suspended_at' => now(),
        'suspension_reason' => VmSuspensionReason::Manual,
        'suspended_by_source' => SuspensionSource::Admin,
    ]);

    $driver = Mockery::mock(HypervisorDriverInterface::class);
    $driver->shouldReceive('getInstanceStatus')->andReturn('Stopped');
    $driver->shouldNotReceive('startInstance');
    HypervisorManager::fake($driver);

    (new ProvisionVmJob($vm->id))->handle(app(HypervisorManager::class));
    expect($vm->fresh()->status->equals(Stopped::class))->toBeTrue();

    $vm->refresh();
    $vm->status->transitionTo(Provisioning::class);
    $vm->metadata = ['reinstall_in_progress' => true];
    $vm->save();
    (new ReinstallVmJob($vm->id))->handle(app(HypervisorManager::class));
    expect($vm->fresh()->status->equals(Stopped::class))->toBeTrue()
        ->and($vm->fresh()->metadata['reinstall_in_progress'] ?? null)->toBeNull();

    $vm->status->transitionTo(Running::class);
    $vm->access_status = AccessStatus::Pending;
    $vm->save();

    $gateway = Mockery::mock(HypervisorGateway::class);
    $gateway->shouldNotReceive('isAgentReady');
    (new AccessProvisionJob($vm->id))->handle(
        $gateway,
        app(GuestAccessService::class),
        app(GuestOsResolver::class),
        app(AuditLogger::class),
        app(GuestAccessLock::class),
    );

    $lifecycle = Mockery::mock(VmLifecycleService::class);
    $lifecycle->shouldNotReceive('start');
    $lifecycle->shouldNotReceive('restart');
    (new ExecuteVmActionJob($vm, 'start'))->handle($lifecycle);
    (new ExecuteVmActionJob($vm, 'restart'))->handle($lifecycle);
});

test('ConsoleTicketService closeAllSessionsForVm cleans Redis hashes, cancels operation, and records audit', function (): void {
    $vm = makeSuspensionVm($this->customer, $this->host, $this->poolId);
    $sessionId = 'sess-bulk-close-1';

    Redis::shouldReceive('hgetall')
        ->once()
        ->with("console:vm_sessions:{$vm->id}")
        ->andReturn([
            $sessionId => json_encode([
                'session_id' => $sessionId,
                'user_id' => $this->customer->id,
                'driver' => 'exec',
                'operation_id' => 'op-123',
                'opened_at' => microtime(true) - 10,
            ], JSON_THROW_ON_ERROR),
        ]);
    Redis::shouldReceive('hdel')->once()->with("console:vm_sessions:{$vm->id}", $sessionId)->andReturn(1);
    Redis::shouldReceive('hdel')->once()->with('console:session_index', $sessionId)->andReturn(1);

    $driver = Mockery::mock(HypervisorDriverInterface::class);
    $driver->shouldReceive('cancelOperation')->once()->withArgs(
        fn (VirtualMachine $target, string $opId): bool => $target->id === $vm->id && $opId === 'op-123'
    );
    HypervisorManager::fake($driver);

    $closed = app(ConsoleTicketService::class)->closeAllSessionsForVm($vm, 'vm_suspended');
    expect($closed)->toBe(1);

    $audit = AuditLog::where('action', AuditAction::TerminalSessionClosed->value)
        ->where('subject_id', (string) $vm->id)
        ->first();
    expect($audit)->not->toBeNull()
        ->and($audit->context['reason'])->toBe('vm_suspended');
});

test('ForbidImpersonationActions blocks admin suspend, unsuspend, and user status endpoints', function (): void {
    $vm = makeSuspensionVm($this->customer, $this->host, $this->poolId);

    $sessionData = [
        'impersonator_id' => $this->admin->id,
        'impersonation_started_at' => now()->timestamp,
        'impersonation_expires_at' => now()->addMinutes(20)->timestamp,
        'session_version' => max(1, $this->admin->session_version),
        'login_at' => now()->timestamp,
        'last_activity_at' => now()->timestamp,
    ];

    $this->actingAs($this->admin)
        ->withHeaders(['Origin' => 'http://localhost'])
        ->withSession($sessionData)
        ->postJson("/api/v1/admin/vms/{$vm->id}/suspend", ['reason' => 'manual'])
        ->assertStatus(403);

    $this->actingAs($this->admin)
        ->withHeaders(['Origin' => 'http://localhost'])
        ->withSession($sessionData)
        ->postJson("/api/v1/admin/vms/{$vm->id}/unsuspend")
        ->assertStatus(403);

    $this->actingAs($this->admin)
        ->withHeaders(['Origin' => 'http://localhost'])
        ->withSession($sessionData)
        ->postJson("/api/v1/admin/users/{$this->customer->id}/status", ['status' => 'suspended'])
        ->assertStatus(403);
});
