<?php

declare(strict_types=1);

use App\Audit\AuditAction;
use App\Enums\SuspensionSource;
use App\Enums\User\UserStatusReason;
use App\Enums\Vm\VmLockScope;
use App\Enums\Vm\VmSuspensionReason;
use App\Jobs\EnforceVmSuspensionJob;
use App\Models\AuditLog;
use App\Models\Host;
use App\Models\ServiceToken;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmLock;
use App\States\Vm\Running;
use App\States\Vm\Stopped;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

    $this->admin = User::factory()->create(['status' => 'active']);
    $this->admin->assignRole('admin');

    $this->customer = User::factory()->create(['status' => 'active', 'project_name' => 'proj-user-meta']);
    $this->customer->assignRole('customer');

    $this->host = Host::create([
        'name' => 'user-meta-node-1',
        'endpoint_url' => 'https://127.0.0.1:8443',
        'driver' => 'fake',
        'is_active' => true,
        'total_cpu_cores' => 16,
        'total_ram_mb' => 32768,
    ]);
    $this->poolId = ensureDefaultPoolId($this->host->id);

    $this->externalSecret = 'srv_test_ext_users_token_9876543210';
    ServiceToken::create([
        'name' => 'Billing Users Token',
        'token_prefix' => substr($this->externalSecret, 0, 12),
        'token_hash' => hash('sha256', substr($this->externalSecret, 4)),
        'abilities' => ['users:read', 'users:write'],
        'created_by' => $this->admin->id,
    ]);
});

test('admin user status endpoint records reason, note, source, and hides note from tenant UserResource', function (): void {
    Queue::fake([EnforceVmSuspensionJob::class]);

    $this->actingAs($this->admin)
        ->postJson("/api/v1/admin/users/{$this->customer->id}/status", [
            'status' => 'suspended',
            'reason' => 'abuse',
            'note' => 'DMCA notice #1234',
        ])
        ->assertOk()
        ->assertJsonPath('user.status', 'suspended')
        ->assertJsonPath('user.status_reason', 'abuse')
        ->assertJsonMissingPath('user.status_note')
        ->assertJsonMissingPath('user.status_changed_by_id')
        ->assertJsonMissingPath('user.status_changed_by_source');

    $this->customer->refresh();
    expect($this->customer->status_reason)->toBe(UserStatusReason::Abuse)
        ->and($this->customer->status_note)->toBe('DMCA notice #1234')
        ->and($this->customer->status_changed_by_id)->toBe($this->admin->id)
        ->and($this->customer->status_changed_by_source)->toBe(SuspensionSource::Admin)
        ->and($this->customer->status_changed_at)->not->toBeNull();

    // Admin show exposes full metadata
    $this->actingAs($this->admin)
        ->getJson("/api/v1/admin/users/{$this->customer->id}")
        ->assertOk()
        ->assertJsonPath('user.status_reason', 'abuse')
        ->assertJsonPath('user.status_note', 'DMCA notice #1234')
        ->assertJsonPath('user.status_changed_by_id', $this->admin->id)
        ->assertJsonPath('user.status_changed_by_source', 'admin');

    // Audit entry stays tenant-visible while retaining the note in storage for admins
    $audit = AuditLog::where('action', AuditAction::UserStatusChanged->value)
        ->where('subject_id', (string) $this->customer->id)
        ->latest('id')
        ->first();
    expect($audit)->not->toBeNull()
        ->and($audit->visibility)->toBe('tenant')
        ->and($audit->context['reason'])->toBe('abuse')
        ->and($audit->context['note'])->toBe('DMCA notice #1234')
        ->and($audit->context['source'])->toBe('admin');

    // Reactivate as admin and confirm tenant sees both status-change events without context.note
    $this->actingAs($this->admin)
        ->postJson("/api/v1/admin/users/{$this->customer->id}/status", [
            'status' => 'active',
        ])
        ->assertOk();

    $this->customer->refresh();
    $tenantAuditRes = $this->actingAs($this->customer)->getJson('/api/v1/audit');
    $tenantAuditRes->assertOk();
    $statusEntries = collect($tenantAuditRes->json('data'))
        ->where('action', AuditAction::UserStatusChanged->value)
        ->values();
    expect($statusEntries)->toHaveCount(2);

    $suspendEntry = $statusEntries->first(fn (array $entry): bool => ($entry['context']['reason'] ?? null) === 'abuse');
    expect($suspendEntry)->not->toBeNull()
        ->and(array_key_exists('note', $suspendEntry['context'] ?? []))->toBeFalse();
});

test('external integration cannot reactivate admin-suspended or abuse/security users', function (): void {
    Queue::fake([EnforceVmSuspensionJob::class]);
    $extHeaders = ['Authorization' => 'Bearer '.$this->externalSecret];

    // 1. Admin suspends for unpaid -> external still blocked because source=admin
    $this->actingAs($this->admin)
        ->postJson("/api/v1/admin/users/{$this->customer->id}/status", [
            'status' => 'suspended',
            'reason' => 'unpaid',
        ])
        ->assertOk();

    $this->withHeaders($extHeaders)
        ->postJson("/api/v1/external/users/{$this->customer->id}/status", ['status' => 'active'])
        ->assertStatus(403)
        ->assertJsonPath('code', 'ADMIN_LOCK_OVERRIDE_FORBIDDEN');

    // Two-step bypass attempt (suspended -> inactive -> active) must also be rejected with metadata intact
    $this->withHeaders($extHeaders)
        ->postJson("/api/v1/external/users/{$this->customer->id}/status", ['status' => 'inactive'])
        ->assertStatus(403)
        ->assertJsonPath('code', 'ADMIN_LOCK_OVERRIDE_FORBIDDEN');

    $this->customer->refresh();
    expect($this->customer->status->getValue())->toBe('suspended')
        ->and($this->customer->status_reason)->toBe(UserStatusReason::Unpaid)
        ->and($this->customer->status_changed_by_source)->toBe(SuspensionSource::Admin);

    $this->withHeaders($extHeaders)
        ->postJson("/api/v1/external/users/{$this->customer->id}/status", ['status' => 'active'])
        ->assertStatus(403)
        ->assertJsonPath('code', 'ADMIN_LOCK_OVERRIDE_FORBIDDEN');

    // Admin reactivates -> external CAN still suspend an active user even though admin last changed status to active
    $this->actingAs($this->admin)
        ->postJson("/api/v1/admin/users/{$this->customer->id}/status", ['status' => 'active'])
        ->assertOk();

    $this->withHeaders($extHeaders)
        ->postJson("/api/v1/external/users/{$this->customer->id}/status", [
            'status' => 'suspended',
            'reason' => 'security',
            'note' => 'Compromised credentials',
        ])
        ->assertOk()
        ->assertJsonPath('data.status_reason', 'security')
        ->assertJsonPath('data.status_changed_by_source', 'external');

    // External cannot downgrade security/abuse suspension to inactive or reactivate it
    $this->withHeaders($extHeaders)
        ->postJson("/api/v1/external/users/{$this->customer->id}/status", ['status' => 'inactive'])
        ->assertStatus(403)
        ->assertJsonPath('code', 'ADMIN_LOCK_OVERRIDE_FORBIDDEN');

    $this->customer->refresh();
    expect($this->customer->status->getValue())->toBe('suspended')
        ->and($this->customer->status_reason)->toBe(UserStatusReason::Security)
        ->and($this->customer->status_changed_by_source)->toBe(SuspensionSource::External);

    $this->withHeaders($extHeaders)
        ->postJson("/api/v1/external/users/{$this->customer->id}/status", ['status' => 'active'])
        ->assertStatus(403)
        ->assertJsonPath('code', 'ADMIN_LOCK_OVERRIDE_FORBIDDEN');

    // Admin CAN reactivate; then test abuse reason two-step bypass as well
    $this->actingAs($this->admin)
        ->postJson("/api/v1/admin/users/{$this->customer->id}/status", ['status' => 'active'])
        ->assertOk()
        ->assertJsonPath('user.status', 'active')
        ->assertJsonPath('user.status_reason', null);

    $this->withHeaders($extHeaders)
        ->postJson("/api/v1/external/users/{$this->customer->id}/status", [
            'status' => 'suspended',
            'reason' => 'abuse',
        ])
        ->assertOk();

    $this->withHeaders($extHeaders)
        ->postJson("/api/v1/external/users/{$this->customer->id}/status", ['status' => 'inactive'])
        ->assertStatus(403)
        ->assertJsonPath('code', 'ADMIN_LOCK_OVERRIDE_FORBIDDEN');

    $this->customer->refresh();
    expect($this->customer->status->getValue())->toBe('suspended')
        ->and($this->customer->status_reason)->toBe(UserStatusReason::Abuse);
});

test('reactivating suspended user unlocks only account_suspended VMs and preserves individual locks', function (): void {
    Queue::fake([EnforceVmSuspensionJob::class]);

    $normalVm = VirtualMachine::create([
        'user_id' => $this->customer->id,
        'host_id' => $this->host->id,
        'host_storage_pool_id' => $this->poolId,
        'name' => 'acct-lock-vm',
        'incus_project' => 'proj-user-meta',
        'instance_type' => 'virtual-machine',
        'status' => Running::class,
        'cpu_cores' => 1,
        'ram_mb' => 1024,
        'disk_gb' => 10,
        'os_image' => 'ubuntu:24.04',
    ]);

    $individualVm = VirtualMachine::create([
        'user_id' => $this->customer->id,
        'host_id' => $this->host->id,
        'host_storage_pool_id' => $this->poolId,
        'name' => 'indiv-lock-vm',
        'incus_project' => 'proj-user-meta',
        'instance_type' => 'virtual-machine',
        'status' => Stopped::class,
        'cpu_cores' => 1,
        'ram_mb' => 1024,
        'disk_gb' => 10,
        'os_image' => 'ubuntu:24.04',
    ]);
    VmLock::create([
        'virtual_machine_id' => $individualVm->id,
        'scope' => VmLockScope::Admin,
        'reason' => VmSuspensionReason::Abuse,
        'note' => 'Spam abuse',
        'created_by_id' => $this->admin->id,
        'created_by_source' => SuspensionSource::Admin,
    ]);

    // Suspend user via external unpaid
    $extHeaders = ['Authorization' => 'Bearer '.$this->externalSecret];
    $this->withHeaders($extHeaders)
        ->postJson("/api/v1/external/users/{$this->customer->id}/status", [
            'status' => 'suspended',
            'reason' => 'unpaid',
        ])
        ->assertOk();

    // normalVm gets account lock; individualVm gets account lock alongside admin abuse lock
    expect($normalVm->fresh('locks')->hasLock(VmLockScope::Account))->toBeTrue()
        ->and($normalVm->fresh('locks')->primaryLock()?->reason)->toBe(VmSuspensionReason::AccountSuspended)
        ->and($individualVm->fresh('locks')->hasLock(VmLockScope::Admin))->toBeTrue()
        ->and($individualVm->fresh('locks')->hasLock(VmLockScope::Account))->toBeTrue()
        ->and($individualVm->fresh('locks')->primaryLock()?->reason)->toBe(VmSuspensionReason::Abuse)
        ->and($individualVm->fresh('locks')->primaryLock()?->note)->toBe('Spam abuse');

    Queue::assertPushed(EnforceVmSuspensionJob::class, 1);

    // Reactivate via external (allowed since source=external and reason=unpaid)
    $this->withHeaders($extHeaders)
        ->postJson("/api/v1/external/users/{$this->customer->id}/status", ['status' => 'active'])
        ->assertOk();

    // normalVm unlocked; individualVm drops account lock and keeps admin abuse lock!
    expect($normalVm->fresh('locks')->isSuspended())->toBeFalse()
        ->and($individualVm->fresh('locks')->isSuspended())->toBeTrue()
        ->and($individualVm->fresh('locks')->hasLock(VmLockScope::Account))->toBeFalse()
        ->and($individualVm->fresh('locks')->hasLock(VmLockScope::Admin))->toBeTrue()
        ->and($individualVm->fresh('locks')->primaryLock()?->reason)->toBe(VmSuspensionReason::Abuse);
});

test('reactivating via suspended -> inactive -> active still unlocks account_suspended VMs and preserves individual locks', function (): void {
    Queue::fake([EnforceVmSuspensionJob::class]);

    $accountVm = VirtualMachine::create([
        'user_id' => $this->customer->id,
        'host_id' => $this->host->id,
        'host_storage_pool_id' => $this->poolId,
        'name' => 'acct-indirect-vm',
        'incus_project' => 'proj-user-meta',
        'instance_type' => 'virtual-machine',
        'status' => Stopped::class,
        'cpu_cores' => 1,
        'ram_mb' => 1024,
        'disk_gb' => 10,
        'os_image' => 'ubuntu:24.04',
    ]);

    $abuseVm = VirtualMachine::create([
        'user_id' => $this->customer->id,
        'host_id' => $this->host->id,
        'host_storage_pool_id' => $this->poolId,
        'name' => 'abuse-indirect-vm',
        'incus_project' => 'proj-user-meta',
        'instance_type' => 'virtual-machine',
        'status' => Stopped::class,
        'cpu_cores' => 1,
        'ram_mb' => 1024,
        'disk_gb' => 10,
        'os_image' => 'ubuntu:24.04',
    ]);
    VmLock::create([
        'virtual_machine_id' => $abuseVm->id,
        'scope' => VmLockScope::Admin,
        'reason' => VmSuspensionReason::Abuse,
        'created_by_id' => $this->admin->id,
        'created_by_source' => SuspensionSource::Admin,
    ]);

    $this->actingAs($this->admin)
        ->postJson("/api/v1/admin/users/{$this->customer->id}/status", [
            'status' => 'suspended',
            'reason' => 'unpaid',
        ])
        ->assertOk();

    expect($accountVm->fresh('locks')->hasLock(VmLockScope::Account))->toBeTrue();

    $this->actingAs($this->admin)
        ->postJson("/api/v1/admin/users/{$this->customer->id}/status", ['status' => 'inactive'])
        ->assertOk();

    $this->actingAs($this->admin)
        ->postJson("/api/v1/admin/users/{$this->customer->id}/status", ['status' => 'active'])
        ->assertOk();

    expect($accountVm->fresh('locks')->isSuspended())->toBeFalse()
        ->and($accountVm->fresh()->status->equals(Stopped::class))->toBeTrue()
        ->and($abuseVm->fresh('locks')->isSuspended())->toBeTrue()
        ->and($abuseVm->fresh('locks')->hasLock(VmLockScope::Account))->toBeFalse()
        ->and($abuseVm->fresh('locks')->primaryLock()?->reason)->toBe(VmSuspensionReason::Abuse);
});
