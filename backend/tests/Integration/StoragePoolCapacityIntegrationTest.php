<?php

declare(strict_types=1);

use App\Enums\Vm\InstanceType;
use App\Models\Host;
use App\Models\HostStoragePool;
use App\Models\VirtualMachine;
use App\Services\Storage\PoolCapacityGuard;
use App\Services\Storage\StoragePoolPlacementSelector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('prevents overselling a single pool under row locks', function (): void {
    skipUnlessRealInfrastructure();
    $host = Host::factory()->create(['total_cpu_cores' => 32, 'total_ram_mb' => 65536]);
    $pool = $host->storagePools()->firstOrFail();
    $pool->update([
        'total_gb' => 100,
        'used_gb' => 0,
        'disk_overcommit' => 1.00,
        'max_physical_usage_percent' => 85,
    ]);

    $guard = new PoolCapacityGuard;
    $selector = new StoragePoolPlacementSelector($guard);

    DB::transaction(function () use ($guard, $selector, $host, $pool): void {
        $lockedPool = HostStoragePool::query()
            ->where('id', $pool->id)
            ->lockForUpdate()
            ->firstOrFail();

        VirtualMachine::factory()->create([
            'host_id' => $host->id,
            'host_storage_pool_id' => $lockedPool->id,
            'disk_gb' => 60,
        ]);

        // Second 50 GB allocation against the same pool MUST fail (60 + 50 > 100)
        expect($guard->canFit($lockedPool, 50, lock: true))->toBeFalse();
        expect($selector->selectForHost($host->fresh('storagePools'), InstanceType::VirtualMachine, 50, lock: true))->toBeNull();

        // A 40 GB allocation fits cleanly (60 + 40 == 100)
        expect($guard->canFit($lockedPool, 40, lock: true))->toBeTrue();
    });
})->group('integration');
