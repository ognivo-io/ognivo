<?php

declare(strict_types=1);

use App\Models\Host;
use App\Models\HostStoragePool;
use App\Models\User;
use App\Models\VirtualMachine;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('migrates existing hosts and VMs to a default pool, drops host disk columns, and reverses cleanly', function (): void {
    $migrationPath = database_path('migrations/2026_12_26_000001_create_host_storage_pools_and_migrate_host_disk.php');
    $migration = require $migrationPath;

    // 1. Reverse to pre-Phase-1 schema
    $migration->down();

    expect(Schema::hasTable('host_storage_pools'))->toBeFalse();
    expect(Schema::hasColumn('hosts', 'total_storage_gb'))->toBeTrue();
    expect(Schema::hasColumn('hosts', 'disk_overcommit'))->toBeTrue();
    expect(Schema::hasColumn('hosts', 'server_version'))->toBeFalse();
    expect(Schema::hasColumn('virtual_machines', 'host_storage_pool_id'))->toBeFalse();

    // 2. Seed legacy host (manual cap) and fake host with a VM
    $user = User::factory()->create();

    $fakeHostId = DB::table('hosts')->insertGetId([
        'name' => 'legacy-fake',
        'endpoint_url' => 'https://192.0.2.10:8443',
        'driver' => 'fake',
        'status' => 'ok',
        'is_active' => true,
        'total_cpu_cores' => 16,
        'total_ram_mb' => 32768,
        'total_storage_gb' => 1500,
        'cpu_overcommit' => 1.0,
        'ram_overcommit' => 1.0,
        'disk_overcommit' => 1.50,
        'capacity_source' => 'discovered',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $manualHostId = DB::table('hosts')->insertGetId([
        'name' => 'legacy-manual',
        'endpoint_url' => 'https://192.0.2.11:8443',
        'driver' => 'incus',
        'status' => 'ok',
        'is_active' => true,
        'total_cpu_cores' => 8,
        'total_ram_mb' => 16384,
        'total_storage_gb' => 500,
        'cpu_overcommit' => 1.0,
        'ram_overcommit' => 1.0,
        'disk_overcommit' => 2.00,
        'capacity_source' => 'manual',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $vmId = DB::table('virtual_machines')->insertGetId([
        'user_id' => $user->id,
        'host_id' => $fakeHostId,
        'name' => 'legacy-vm',
        'incus_project' => 'default',
        'instance_type' => 'virtual-machine',
        'status' => 'running',
        'cpu_cores' => 2,
        'ram_mb' => 2048,
        'disk_gb' => 20,
        'os_image' => 'ubuntu:24.04',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // 3. Re-apply migration up()
    $migration->up();

    expect(Schema::hasTable('host_storage_pools'))->toBeTrue();
    expect(Schema::hasColumn('hosts', 'server_version'))->toBeTrue();
    expect(Schema::hasColumn('hosts', 'total_storage_gb'))->toBeFalse();
    expect(Schema::hasColumn('hosts', 'disk_overcommit'))->toBeFalse();
    expect(Schema::hasColumn('virtual_machines', 'host_storage_pool_id'))->toBeTrue();
    expect(Schema::hasColumn('host_storage_pools', 'supports_root'))->toBeFalse();

    $fakePool = DB::table('host_storage_pools')->where('host_id', $fakeHostId)->first();
    expect($fakePool)->not->toBeNull();
    expect($fakePool->name)->toBe('default');
    expect($fakePool->driver)->toBe('zfs');
    expect((bool) $fakePool->is_default)->toBeTrue();
    expect((int) $fakePool->default_marker)->toBe(1);
    expect((int) $fakePool->total_gb)->toBe(1500);
    expect((float) $fakePool->disk_overcommit)->toBe(1.5);
    expect($fakePool->manual_total_gb)->toBeNull();

    $manualPool = DB::table('host_storage_pools')->where('host_id', $manualHostId)->first();
    expect($manualPool)->not->toBeNull();
    expect($manualPool->driver)->toBe('unknown');
    expect((int) $manualPool->total_gb)->toBe(500);
    expect((int) $manualPool->manual_total_gb)->toBe(500);
    expect((float) $manualPool->disk_overcommit)->toBe(2.0);

    $migratedVm = DB::table('virtual_machines')->where('id', $vmId)->first();
    expect((int) $migratedVm->host_storage_pool_id)->toBe((int) $fakePool->id);

    // 4. Enforce UNIQUE(host_id, default_marker)
    expect(fn () => HostStoragePool::factory()->defaultPool('second-default')->create(['host_id' => $fakeHostId]))
        ->toThrow(QueryException::class);

    // 5. Enforce nullOnDelete on host_storage_pools so historical deleted VMs do not block host removal
    DB::table('host_storage_pools')->where('id', $fakePool->id)->delete();
    expect(DB::table('virtual_machines')->where('id', $vmId)->value('host_storage_pool_id'))->toBeNull();

    // 6. Enforce down() restores host disk columns accurately
    $migration->down();
    $restoredManual = DB::table('hosts')->where('id', $manualHostId)->first();
    expect((int) $restoredManual->total_storage_gb)->toBe(500);
    expect((float) $restoredManual->disk_overcommit)->toBe(2.0);

    // Re-apply up() so RefreshDatabase transaction ends cleanly on current schema
    $migration->up();
});

it('creates default pool via HostFactory and links it via VirtualMachineFactory', function (): void {
    $host = Host::factory()->create();
    expect($host->storagePools)->toHaveCount(1);
    expect($host->storagePools->first()?->is_default)->toBeTrue();

    $vm = VirtualMachine::factory()->create(['host_id' => $host->id]);
    expect($vm->host_storage_pool_id)->toBe($host->storagePools->first()?->id);
    expect($vm->storagePool->name)->toBe('default');
});
