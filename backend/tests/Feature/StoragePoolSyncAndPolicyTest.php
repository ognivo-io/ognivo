<?php

declare(strict_types=1);

use App\Actions\Storage\SetDefaultStoragePoolAction;
use App\Actions\Storage\SyncHostStoragePoolsAction;
use App\Actions\Storage\UpdateStoragePoolPolicyAction;
use App\Audit\AuditAction;
use App\DTO\Storage\UpdateStoragePoolPolicyDTO;
use App\Enums\Storage\StorageDriver;
use App\Enums\Storage\StoragePoolStatus;
use App\Enums\Storage\StoragePoolUsage;
use App\Models\AuditLog;
use App\Models\Host;
use App\Models\HostStoragePool;
use App\ValueObjects\Hypervisor\DiscoveredStoragePool;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

it('activates only the default root candidate on initial onboarding and flags extra pools for review', function (): void {
    $host = Host::factory()->create();
    // Clear factory default pool to simulate first-time onboarding
    $host->storagePools()->delete();

    $discovered = [
        new DiscoveredStoragePool(name: 'lvm-fast', driver: StorageDriver::Lvm, status: StoragePoolStatus::Created, totalGb: 1000, usedGb: 50),
        new DiscoveredStoragePool(name: 'default', driver: StorageDriver::Zfs, status: StoragePoolStatus::Created, totalGb: 2000, usedGb: 100),
        new DiscoveredStoragePool(name: 'cephfs-data', driver: StorageDriver::CephFs, status: StoragePoolStatus::Created, totalGb: 5000, usedGb: 0),
    ];

    $count = app(SyncHostStoragePoolsAction::class)->handle($host, $discovered);
    expect($count)->toBe(3);

    $default = HostStoragePool::where('host_id', $host->id)->where('name', 'default')->firstOrFail();
    $lvm = HostStoragePool::where('host_id', $host->id)->where('name', 'lvm-fast')->firstOrFail();
    $cephfs = HostStoragePool::where('host_id', $host->id)->where('name', 'cephfs-data')->firstOrFail();

    expect($default->is_default)->toBeTrue();
    expect($default->default_marker)->toBe(1);
    expect($default->is_active)->toBeTrue();
    expect($default->needs_review)->toBeFalse();

    expect($lvm->is_default)->toBeFalse();
    expect($lvm->default_marker)->toBeNull();
    expect($lvm->is_active)->toBeFalse();
    expect($lvm->needs_review)->toBeTrue();

    expect($cephfs->usage)->toBe(StoragePoolUsage::Volumes);
    expect($cephfs->is_active)->toBeFalse();
    expect($cephfs->needs_review)->toBeTrue();

    expect(HostStoragePool::where('host_id', $host->id)->where('needs_review', true)->count())->toBe(2);
    expect(AuditLog::where('action', AuditAction::HostStoragePoolDiscovered->value)->count())->toBe(3);
});

it('preserves policy fields on subsequent sync and marks vanished pools missing', function (): void {
    $host = Host::factory()->create();
    $default = $host->storagePools()->firstOrFail();
    $default->update([
        'manual_total_gb' => 1500,
        'disk_overcommit' => 2.00,
    ]);

    $sync = app(SyncHostStoragePoolsAction::class);

    // Sync discovers new pool and updates default stats without touching policy
    $added = $sync->handle($host, [
        new DiscoveredStoragePool(name: 'default', driver: StorageDriver::Zfs, status: StoragePoolStatus::Created, totalGb: 4000, usedGb: 400),
        new DiscoveredStoragePool(name: 'extra', driver: StorageDriver::Dir, status: StoragePoolStatus::Created, totalGb: 500, usedGb: 10),
    ]);
    expect($added)->toBe(1);

    $default->refresh();
    expect($default->manual_total_gb)->toBe(1500);
    expect($default->disk_overcommit)->toBe(2.0);
    expect($default->used_gb)->toBe(400);

    // Subsequent sync where extra disappears -> marked missing
    $sync->handle($host, [
        new DiscoveredStoragePool(name: 'default', driver: StorageDriver::Zfs, status: StoragePoolStatus::Created, totalGb: 4000, usedGb: 410),
    ]);

    $extra = HostStoragePool::where('host_id', $host->id)->where('name', 'extra')->firstOrFail();
    expect($extra->status)->toBe(StoragePoolStatus::Missing);
});

it('enforces role, driver, and default pool invariants on policy updates and default swaps', function (): void {
    $host = Host::factory()->create();
    $default = $host->storagePools()->firstOrFail();
    $cephObj = HostStoragePool::factory()->create([
        'host_id' => $host->id,
        'name' => 'obj-pool',
        'driver' => StorageDriver::CephObject,
        'usage' => StoragePoolUsage::Volumes,
        'is_active' => false,
        'needs_review' => true,
    ]);
    $secondRoot = HostStoragePool::factory()->create([
        'host_id' => $host->id,
        'name' => 'nvme-root',
        'driver' => StorageDriver::Lvm,
        'usage' => StoragePoolUsage::InstancesAndVolumes,
        'is_active' => false,
        'needs_review' => true,
    ]);

    $update = app(UpdateStoragePoolPolicyAction::class);

    // Cannot deactivate default pool
    expect(fn () => $update->handle($host, $default, new UpdateStoragePoolPolicyDTO(isActive: false)))
        ->toThrow(ConflictHttpException::class);

    // Cannot switch default pool to volumes only
    expect(fn () => $update->handle($host, $default, new UpdateStoragePoolPolicyDTO(usage: StoragePoolUsage::Volumes)))
        ->toThrow(ConflictHttpException::class);

    // Cannot activate unsupported driver (cephobject)
    expect(fn () => $update->handle($host, $cephObj, new UpdateStoragePoolPolicyDTO(isActive: true)))
        ->toThrow(ValidationException::class);

    // Cannot set non-root driver (cephobject) to instances
    expect(fn () => $update->handle($host, $cephObj, new UpdateStoragePoolPolicyDTO(usage: StoragePoolUsage::Instances)))
        ->toThrow(ValidationException::class);

    // Dismiss (PATCH is_active: false) clears needs_review while staying inactive
    $dismissed = $update->handle($host, $cephObj, new UpdateStoragePoolPolicyDTO(isActive: false));
    expect($dismissed->needs_review)->toBeFalse();
    expect($dismissed->is_active)->toBeFalse();

    // Enable (PATCH is_active: true) clears needs_review and promote secondRoot to default
    $approved = $update->handle($host, $secondRoot, new UpdateStoragePoolPolicyDTO(isActive: true));
    expect($approved->is_active)->toBeTrue();
    expect($approved->needs_review)->toBeFalse();

    $newDefault = app(SetDefaultStoragePoolAction::class)->handle($host, $approved);
    expect($newDefault->is_default)->toBeTrue();
    expect($newDefault->default_marker)->toBe(1);
    expect($default->fresh()->is_default)->toBeFalse();
    expect($default->fresh()->default_marker)->toBeNull();
    expect(AuditLog::where('action', AuditAction::HostStoragePoolDefaultChanged->value)->exists())->toBeTrue();
});
