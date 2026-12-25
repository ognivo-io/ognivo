<?php

declare(strict_types=1);

use App\Enums\Storage\InstanceTypeScope;
use App\Enums\Storage\StoragePoolUsage;
use App\Enums\Vm\InstanceType;
use App\Models\Host;
use App\Models\HostStoragePool;
use App\Models\Image;
use App\Models\ImageTypeProfile;
use App\Models\IpPool;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VpsPlan;
use App\Models\VpsPlanVersion;
use App\Services\HostCapacityGuard;
use App\Services\Storage\PoolCapacityGuard;
use App\Services\Storage\StoragePoolPlacementSelector;
use App\Services\Vps\VpsPlanVersionService;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

it('enforces per-pool overcommit, physical fill cutoff, and host disk aggregate', function (): void {
    $host = Host::factory()->create(['total_cpu_cores' => 32, 'total_ram_mb' => 65536]);
    $poolA = $host->storagePools()->firstOrFail();
    $poolA->update([
        'total_gb' => 1000,
        'used_gb' => 250,
        'disk_overcommit' => 1.50,
        'max_physical_usage_percent' => 85,
    ]);

    VirtualMachine::factory()->create([
        'host_id' => $host->id,
        'host_storage_pool_id' => $poolA->id,
        'disk_gb' => 500,
    ]);

    $guard = new PoolCapacityGuard;
    $metrics = $guard->getScopeMetrics($poolA);

    expect($metrics['physical_total_gb'])->toBe(1000);
    expect($metrics['physical_used_gb'])->toBe(250);
    expect($metrics['max_allocatable_gb'])->toBe(1500);
    expect($metrics['committed_gb'])->toBe(500);
    expect($metrics['free_gb'])->toBe(1000);
    expect($metrics['cutoff_tripped'])->toBeFalse();

    $aggregate = $guard->getHostDiskAggregate($host->fresh('storagePools'));
    expect($aggregate['total_gb'])->toBe(1000);
    expect($aggregate['committed_gb'])->toBe(500);
    expect($aggregate['free_gb'])->toBe(1000);

    // Physical fill cutoff trips at >= 85%
    $poolA->update(['used_gb' => 850]);
    expect($guard->isCutoffTripped($poolA->fresh()))->toBeTrue();
    expect($guard->canFit($poolA->fresh(), 10))->toBeFalse();
});

it('excludes volumes-only pools from placement, max_instance disk_gb, and plan publish guard', function (): void {
    $host = Host::factory()->create(['total_cpu_cores' => 16, 'total_ram_mb' => 32768]);
    $defaultPool = $host->storagePools()->firstOrFail();
    $defaultPool->update([
        'total_gb' => 100,
        'used_gb' => 0,
        'usage' => StoragePoolUsage::Volumes,
        'is_default' => false,
        'default_marker' => null,
    ]);

    $hostGuard = new HostCapacityGuard;
    expect($hostGuard->hasKnownCapacity($host->fresh('storagePools')))->toBeFalse();
    expect($hostGuard->getMaxAllocatableForSingleInstance($host->fresh('storagePools'))['disk'])->toBe(0);

    $selector = new StoragePoolPlacementSelector;
    expect($selector->selectForHost($host->fresh('storagePools'), InstanceType::VirtualMachine, 20))->toBeNull();

    $plan = VpsPlan::create(['name' => 'Test Plan', 'slug' => 'test-plan', 'is_active' => true]);
    $version = VpsPlanVersion::create([
        'vps_plan_id' => $plan->id,
        'version' => 1,
        'cpu_cores' => 2,
        'ram_mb' => 2048,
        'disk_gb' => 20,
        'instance_type' => InstanceType::VirtualMachine,
        'status' => 'draft',
    ]);

    expect(fn () => app(VpsPlanVersionService::class)->assertPublishableProfile($version))
        ->toThrow(ValidationException::class);
});

it('ranks is_default first, then highest relative free space, then lowest id', function (): void {
    $host = Host::factory()->create();
    $defaultPool = $host->storagePools()->firstOrFail();
    $defaultPool->update([
        'total_gb' => 100,
        'used_gb' => 0,
        'is_default' => true,
        'default_marker' => 1,
    ]);

    $moreFreePool = HostStoragePool::factory()->create([
        'host_id' => $host->id,
        'name' => 'nvme-big',
        'total_gb' => 2000,
        'used_gb' => 0,
        'usage' => StoragePoolUsage::InstancesAndVolumes,
        'allowed_instance_types' => InstanceTypeScope::Both,
    ]);

    VirtualMachine::factory()->create([
        'host_id' => $host->id,
        'host_storage_pool_id' => $defaultPool->id,
        'disk_gb' => 60,
    ]);

    $selector = new StoragePoolPlacementSelector;

    // Fits default (40 GB free) -> default wins despite lower relative free ratio
    expect($selector->selectForHost($host->fresh('storagePools'), InstanceType::VirtualMachine, 30)?->id)
        ->toBe($defaultPool->id);

    // Does not fit default (needs 50 GB) -> falls back to moreFreePool
    expect($selector->selectForHost($host->fresh('storagePools'), InstanceType::VirtualMachine, 50)?->id)
        ->toBe($moreFreePool->id);
});

it('rejects host_storage_pool_id override from non-admin users with RESOURCE_OVERRIDE_NOT_ALLOWED', function (): void {
    Role::findOrCreate('customer', 'web');
    $user = User::factory()->create();
    $user->assignRole('customer');

    $host = Host::factory()->create();
    $pool = $host->storagePools()->firstOrFail();
    $image = Image::firstOrCreate(
        ['name' => 'ubuntu/24.04'],
        [
            'alias' => 'Ubuntu 24.04',
            'source' => 'https://images.linuxcontainers.org',
            'protocol' => 'simplestreams',
            'os_type' => 'linux',
            'enabled' => true,
        ],
    );
    ImageTypeProfile::firstOrCreate(
        ['image_id' => $image->id, 'instance_type' => 'virtual-machine'],
        [
            'has_cloud_init' => true,
            'has_agent' => true,
        ],
    );
    $host->images()->syncWithoutDetaching([$image->id]);
    IpPool::factory()->create(['host_id' => $host->id, 'active' => true]);
    $plan = VpsPlan::create(['name' => 'Starter', 'slug' => 'starter', 'is_active' => true]);
    $version = VpsPlanVersion::create([
        'vps_plan_id' => $plan->id,
        'version' => 1,
        'cpu_cores' => 1,
        'ram_mb' => 1024,
        'disk_gb' => 10,
        'instance_type' => InstanceType::VirtualMachine,
        'status' => 'published',
    ]);
    $plan->update(['current_version_id' => $version->id]);

    $response = $this->actingAs($user)->postJson('/api/v1/vms', [
        'name' => 'tenant-override-test',
        'vps_plan_id' => $plan->id,
        'os_image' => $image->name,
        'host_id' => $host->id,
        'host_storage_pool_id' => $pool->id,
    ]);

    $response->assertStatus(422)->assertJsonPath('code', 'RESOURCE_OVERRIDE_NOT_ALLOWED');
});
