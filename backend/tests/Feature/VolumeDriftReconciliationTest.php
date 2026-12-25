<?php

declare(strict_types=1);

use App\Audit\AuditAction;
use App\Enums\DriftSeverity;
use App\Enums\Storage\VolumeContentType;
use App\Models\AuditLog;
use App\Models\DriftReport;
use App\Models\Host;
use App\Models\HostStoragePool;
use App\Models\StorageVolume;
use App\Models\StorageVolumeAttachment;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\Storage\VolumeReconciliationService;
use App\States\StorageVolume\Available;
use App\States\StorageVolume\Failed;
use App\States\Vm\Running;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
});

afterEach(function (): void {
    HypervisorManager::resetFake();
});

test('volumes:sync detects all four volume drift kinds accurately', function (): void {
    $host = Host::factory()->create(['driver' => 'fake', 'is_active' => true]);
    $pool = HostStoragePool::query()->where('host_id', $host->id)->firstOrFail();
    $user = User::factory()->create();
    $user->assignRole('customer');
    $project = 'proj-'.$user->id;

    // 1. orphan_volume (failed with resources_held=true)
    $orphan = StorageVolume::factory()->create([
        'user_id' => $user->id,
        'host_id' => $host->id,
        'host_storage_pool_id' => $pool->id,
        'incus_project' => $project,
        'incus_name' => 'vol-orphan-1',
        'status' => Failed::class,
        'resources_held' => true,
    ]);

    // 2. volume_missing_on_host (available in DB, absent on host)
    $missingOnHost = StorageVolume::factory()->create([
        'user_id' => $user->id,
        'host_id' => $host->id,
        'host_storage_pool_id' => $pool->id,
        'incus_project' => $project,
        'incus_name' => 'vol-missing-host-1',
        'status' => Available::class,
        'resources_held' => true,
    ]);

    // 3. volume_missing_in_db (exists live on host, no DB row)
    $driver = new FakeHypervisorDriver;
    HypervisorManager::fake($driver);
    $driver->projects = [$project];
    $driver->customVolumes[$pool->name.':'.$project.':vol-unmanaged-1'] = [
        'name' => 'vol-unmanaged-1',
        'content_type' => 'block',
        'config' => ['size' => '10GiB'],
        'used_by' => [],
    ];

    // 4. volume_attachment_mismatch (DB says attached, live layout has none)
    $vm = VirtualMachine::factory()->create([
        'user_id' => $user->id,
        'host_id' => $host->id,
        'host_storage_pool_id' => $pool->id,
        'incus_project' => $project,
        'status' => Running::class,
    ]);
    $attachedVol = StorageVolume::factory()->create([
        'user_id' => $user->id,
        'host_id' => $host->id,
        'host_storage_pool_id' => $pool->id,
        'incus_project' => $project,
        'incus_name' => 'vol-attached-1',
        'content_type' => VolumeContentType::Filesystem,
        'status' => Available::class,
    ]);
    StorageVolumeAttachment::query()->create([
        'storage_volume_id' => $attachedVol->id,
        'virtual_machine_id' => $vm->id,
        'device_name' => 'vol-'.$attachedVol->id,
        'mount_path' => '/mnt/data',
        'readonly' => false,
        'status' => 'attached',
    ]);
    $driver->customVolumes[$pool->name.':'.$project.':vol-attached-1'] = [
        'name' => 'vol-attached-1',
        'content_type' => 'filesystem',
        'config' => ['size' => '10GiB'],
        'used_by' => [],
    ];

    $this->artisan('volumes:sync')->assertSuccessful();

    expect(DriftReport::query()->where('kind', 'orphan_volume')->where('storage_volume_id', $orphan->id)->whereNull('resolved_at')->exists())->toBeTrue()
        ->and(DriftReport::query()->where('kind', 'volume_missing_on_host')->where('storage_volume_id', $missingOnHost->id)->whereNull('resolved_at')->exists())->toBeTrue()
        ->and(DriftReport::query()->where('kind', 'volume_missing_in_db')->where('instance_name', 'vol-unmanaged-1')->whereNull('resolved_at')->exists())->toBeTrue()
        ->and(DriftReport::query()->where('kind', 'volume_attachment_mismatch')->where('virtual_machine_id', $vm->id)->whereNull('resolved_at')->exists())->toBeTrue();

    expect(DriftSeverity::forKind('orphan_volume'))->toBe(DriftSeverity::Critical)
        ->and(DriftSeverity::forKind('volume_missing_on_host'))->toBe(DriftSeverity::Critical)
        ->and(DriftSeverity::forKind('volume_missing_in_db'))->toBe(DriftSeverity::Warning)
        ->and(DriftSeverity::forKind('volume_attachment_mismatch'))->toBe(DriftSeverity::Warning);
});

test('volumes:sync produces zero false positives when hypervisor fails to list custom volumes', function (): void {
    $host = Host::factory()->create(['driver' => 'fake', 'is_active' => true]);
    $pool = HostStoragePool::query()->where('host_id', $host->id)->firstOrFail();
    $user = User::factory()->create();
    $project = 'proj-'.$user->id;

    StorageVolume::factory()->create([
        'user_id' => $user->id,
        'host_id' => $host->id,
        'host_storage_pool_id' => $pool->id,
        'incus_project' => $project,
        'status' => Available::class,
        'resources_held' => true,
    ]);

    $driver = new FakeHypervisorDriver;
    HypervisorManager::fake($driver);
    $driver->projects = [$project];
    $driver->shouldFail['listCustomVolumes'] = true;

    app(VolumeReconciliationService::class)->reconcile($host);

    expect(DriftReport::query()->where('kind', 'volume_missing_on_host')->count())->toBe(0);
});

test('admin confirm-deletion validates reason, audits, releases resources, and resolves open volume drift', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole('admin');
    $customer = User::factory()->create();
    $customer->assignRole('customer');
    $host = Host::factory()->create(['driver' => 'fake', 'is_active' => true]);
    $pool = HostStoragePool::query()->where('host_id', $host->id)->firstOrFail();

    $volume = StorageVolume::factory()->create([
        'user_id' => $customer->id,
        'host_id' => $host->id,
        'host_storage_pool_id' => $pool->id,
        'status' => Failed::class,
        'resources_held' => true,
    ]);

    $drift = DriftReport::query()->create([
        'host_id' => $host->id,
        'storage_volume_id' => $volume->id,
        'instance_name' => $volume->incus_name,
        'incus_project' => $volume->incus_project,
        'kind' => 'orphan_volume',
        'expected_state' => 'absent',
        'actual_state' => 'failed',
    ]);

    // Manual dismiss blocked while resources_held=true
    $this->actingAs($admin)
        ->postJson("/api/v1/admin/drift/{$drift->id}/resolve", ['reason' => 'Trying to dismiss prematurely'])
        ->assertStatus(409);

    // Confirm deletion requires reason >= 5 chars and checkbox
    $this->actingAs($admin)
        ->postJson("/api/v1/admin/volumes/{$volume->id}/confirm-deletion", [
            'confirm_volume_absent' => true,
            'reason' => 'no',
        ])
        ->assertStatus(422);

    $this->actingAs($admin)
        ->postJson("/api/v1/admin/volumes/{$volume->id}/confirm-deletion", [
            'confirm_volume_absent' => true,
            'reason' => 'Verified absent via incus storage volume list on node.',
        ])
        ->assertOk();

    expect(StorageVolume::query()->find($volume->id))->toBeNull()
        ->and($drift->fresh()?->resolved_at)->not->toBeNull()
        ->and(AuditLog::query()->where('action', AuditAction::StorageVolumeDeletionConfirmed->value)->exists())->toBeTrue();
});

test('admin confirm-deletion for volumes is forbidden during active tenant impersonation', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole('admin');
    $customer = User::factory()->create();
    $customer->assignRole('customer');
    $host = Host::factory()->create(['driver' => 'fake', 'is_active' => true]);
    $pool = HostStoragePool::query()->where('host_id', $host->id)->firstOrFail();

    $volume = StorageVolume::factory()->create([
        'user_id' => $customer->id,
        'host_id' => $host->id,
        'host_storage_pool_id' => $pool->id,
        'status' => Failed::class,
        'resources_held' => true,
    ]);

    $this->actingAs($customer)
        ->withSession([
            'impersonator_id' => $admin->id,
            'impersonation_started_at' => now()->timestamp,
        ])
        ->postJson("/api/v1/admin/volumes/{$volume->id}/confirm-deletion", [
            'confirm_volume_absent' => true,
            'reason' => 'Should be blocked while impersonating.',
        ])
        ->assertForbidden();

    expect(StorageVolume::query()->find($volume->id))->not->toBeNull();
});
