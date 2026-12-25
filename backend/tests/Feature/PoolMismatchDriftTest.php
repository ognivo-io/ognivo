<?php

declare(strict_types=1);

use App\Models\DriftReport;
use App\Models\Host;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\VmReconciliationService;
use App\States\Vm\Running;
use App\ValueObjects\Hypervisor\InstanceStorageLayout;

it('detects pool_mismatch drift and auto-resolves it once live root pool matches DB', function (): void {
    $host = Host::factory()->create(['driver' => 'fake']);
    $pool = $host->storagePools()->firstOrFail();
    $user = User::factory()->create();

    $vm = VirtualMachine::factory()->create([
        'user_id' => $user->id,
        'host_id' => $host->id,
        'host_storage_pool_id' => $pool->id,
        'incus_project' => 'proj-test',
        'name' => 'drift-vm',
        'status' => Running::class,
    ]);

    $fake = HypervisorManager::fake();
    $fake->instances = [
        ['name' => 'drift-vm', 'project' => 'proj-test', 'status' => 'Running'],
    ];
    $fake->instanceStorageLayouts['proj-test/drift-vm'] = new InstanceStorageLayout(
        rootPool: 'other-nvme-pool',
        rootSizeGb: $vm->disk_gb,
    );

    $service = app(VmReconciliationService::class);
    $stats = $service->reconcile($host);
    expect($stats['drifts_detected'])->toBeGreaterThanOrEqual(1);

    $drift = DriftReport::query()
        ->where('host_id', $host->id)
        ->where('virtual_machine_id', $vm->id)
        ->where('kind', 'pool_mismatch')
        ->whereNull('resolved_at')
        ->first();

    expect($drift)->not->toBeNull();
    expect($drift->expected_state)->toBe($pool->name);
    expect($drift->actual_state)->toBe('other-nvme-pool');

    // Reconciling again with matching pool resolves the drift
    $fake->instanceStorageLayouts['proj-test/drift-vm'] = new InstanceStorageLayout(
        rootPool: $pool->name,
        rootSizeGb: $vm->disk_gb,
    );

    $resolvedStats = $service->reconcile($host);
    expect($resolvedStats['drifts_resolved'])->toBeGreaterThanOrEqual(1);
    expect($drift->fresh()->resolved_at)->not->toBeNull();
});
