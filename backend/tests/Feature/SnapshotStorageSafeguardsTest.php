<?php

declare(strict_types=1);

use App\Enums\Storage\StorageDriver;
use App\Enums\Storage\StorageVolumeAttachmentStatus;
use App\Http\Resources\HostStoragePoolResource;
use App\Jobs\RestoreSnapshotJob;
use App\Models\Host;
use App\Models\HostStoragePool;
use App\Models\StorageVolume;
use App\Models\StorageVolumeAttachment;
use App\Models\User;
use App\Models\UserQuota;
use App\Models\VirtualMachine;
use App\Models\VmSnapshot;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\Storage\SnapshotStorageGuard;
use App\Services\VmSnapshotService;
use App\States\Host\Ok as HostOk;
use App\States\Snapshot\Failed;
use App\States\Snapshot\Ready;
use App\States\Snapshot\Restoring;
use App\States\Vm\Running;
use App\ValueObjects\Hypervisor\StoragePoolResources;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Queue::fake();
    Role::firstOrCreate(['name' => 'customer']);
    Role::firstOrCreate(['name' => 'admin']);
});

afterEach(function (): void {
    HypervisorManager::resetFake();
});

function makeSnapshotSafeguardFixture(
    StorageDriver $driver = StorageDriver::Zfs,
    array $driverConfig = [],
    bool $allowSnapshots = true,
    int $totalGb = 1000,
    int $usedGb = 100,
    int $cutoffPercent = 85,
    int $diskGb = 20,
): array {
    $user = User::factory()->create();
    $user->assignRole('customer');

    UserQuota::factory()->create([
        'user_id' => $user->id,
        'max_vms' => 10,
        'max_cpu_cores' => 20,
        'max_ram_mb' => 40960,
        'max_storage_gb' => 500,
        'max_ips' => 10,
        'max_snapshots' => 10,
    ]);

    $host = Host::factory()->create([
        'driver' => 'fake',
        'status' => HostOk::class,
        'is_active' => true,
    ]);

    /** @var HostStoragePool $pool */
    $pool = $host->storagePools()->where('is_default', true)->firstOrFail();
    $pool->update([
        'name' => 'pool-'.strtolower($driver->value),
        'driver' => $driver,
        'driver_config' => $driverConfig,
        'is_active' => true,
        'allow_snapshots' => $allowSnapshots,
        'total_gb' => $totalGb,
        'used_gb' => $usedGb,
        'max_physical_usage_percent' => $cutoffPercent,
    ]);

    $vm = VirtualMachine::factory()->create([
        'user_id' => $user->id,
        'host_id' => $host->id,
        'host_storage_pool_id' => $pool->id,
        'disk_gb' => $diskGb,
        'status' => Running::class,
    ]);

    return [$user, $host, $pool, $vm];
}

test('rejects snapshot creation when pool physical usage cutoff is tripped', function (): void {
    [$user, , , $vm] = makeSnapshotSafeguardFixture(
        driver: StorageDriver::Zfs,
        totalGb: 100,
        usedGb: 85,
        cutoffPercent: 85,
    );

    $this->actingAs($user)
        ->postJson("/api/v1/vms/{$vm->id}/snapshots", ['name' => 'cutoff-snap'])
        ->assertStatus(409)
        ->assertJsonPath('message', __('messages.storage.snapshot_pool_cutoff_reached'));

    expect(VmSnapshot::where('virtual_machine_id', $vm->id)->count())->toBe(0);
});

test('allows snapshot creation when pool physical usage is strictly below cutoff', function (): void {
    [$user, , , $vm] = makeSnapshotSafeguardFixture(
        driver: StorageDriver::Zfs,
        totalGb: 100,
        usedGb: 84,
        cutoffPercent: 85,
    );

    $this->actingAs($user)
        ->postJson("/api/v1/vms/{$vm->id}/snapshots", ['name' => 'ok-snap'])
        ->assertStatus(202);

    expect(VmSnapshot::where('virtual_machine_id', $vm->id)->where('name', 'ok-snap')->exists())->toBeTrue();
});

test('rejects snapshot creation when pool has allow_snapshots disabled', function (): void {
    [$user, , , $vm] = makeSnapshotSafeguardFixture(
        driver: StorageDriver::Dir,
        allowSnapshots: false,
    );

    $this->actingAs($user)
        ->postJson("/api/v1/vms/{$vm->id}/snapshots", ['name' => 'disabled-snap'])
        ->assertStatus(409)
        ->assertJsonPath('message', __('messages.storage.snapshot_disabled_on_pool'));

    expect(VmSnapshot::where('virtual_machine_id', $vm->id)->count())->toBe(0);
});

test('dir pool rejects snapshot creation when fresh free physical space is less than vm disk_gb', function (): void {
    [$user, $host, $pool, $vm] = makeSnapshotSafeguardFixture(
        driver: StorageDriver::Dir,
        allowSnapshots: true,
        totalGb: 500,
        usedGb: 100,
        cutoffPercent: 95,
        diskGb: 40,
    );

    $fakeDriver = new FakeHypervisorDriver;
    $fakeDriver->poolResourcesOverrides[$host->id.':'.$pool->name] = new StoragePoolResources(totalGb: 100, usedGb: 70);
    HypervisorManager::fake($fakeDriver);

    $this->actingAs($user)
        ->postJson("/api/v1/vms/{$vm->id}/snapshots", ['name' => 'dir-low-space'])
        ->assertStatus(409)
        ->assertJsonPath('message', __('messages.storage.snapshot_dir_insufficient_space', [
            'required' => 40,
            'available' => 30,
        ]));

    expect(VmSnapshot::where('virtual_machine_id', $vm->id)->count())->toBe(0);
});

test('dir pool allows snapshot creation when fresh free physical space is at least vm disk_gb', function (): void {
    [$user, $host, $pool, $vm] = makeSnapshotSafeguardFixture(
        driver: StorageDriver::Dir,
        allowSnapshots: true,
        totalGb: 100,
        usedGb: 90,
        cutoffPercent: 95,
        diskGb: 40,
    );

    $fakeDriver = new FakeHypervisorDriver;
    $fakeDriver->poolResourcesOverrides[$host->id.':'.$pool->name] = new StoragePoolResources(totalGb: 100, usedGb: 60);
    HypervisorManager::fake($fakeDriver);

    $this->actingAs($user)
        ->postJson("/api/v1/vms/{$vm->id}/snapshots", ['name' => 'dir-enough-space'])
        ->assertStatus(202);

    expect(VmSnapshot::where('virtual_machine_id', $vm->id)->where('name', 'dir-enough-space')->exists())->toBeTrue();
});

test('zfs pool with remove_snapshots disabled rejects non-latest restore and allows latest restore', function (): void {
    [$user, , , $vm] = makeSnapshotSafeguardFixture(
        driver: StorageDriver::Zfs,
        driverConfig: ['volume.zfs.remove_snapshots' => 'false'],
    );

    $older = VmSnapshot::factory()->create([
        'virtual_machine_id' => $vm->id,
        'user_id' => $user->id,
        'name' => 'snap-older',
        'status' => Ready::class,
        'created_at' => Carbon::parse('2026-12-01 10:00:00'),
    ]);

    $newer = VmSnapshot::factory()->create([
        'virtual_machine_id' => $vm->id,
        'user_id' => $user->id,
        'name' => 'snap-newer',
        'status' => Ready::class,
        'created_at' => Carbon::parse('2026-12-01 12:00:00'),
    ]);

    $this->actingAs($user)
        ->postJson("/api/v1/vms/{$vm->id}/snapshots/{$older->id}/restore")
        ->assertStatus(409)
        ->assertJsonPath('message', __('messages.storage.snapshot_zfs_newer_snapshots_exist', [
            'names' => 'snap-newer',
        ]));

    $this->actingAs($user)
        ->postJson("/api/v1/vms/{$vm->id}/snapshots/{$newer->id}/restore")
        ->assertStatus(202);
});

test('zfs pool with remove_snapshots enabled exposes newer snapshots without leaking pool details and syncs after restore', function (): void {
    [$user, $host, $pool, $vm] = makeSnapshotSafeguardFixture(
        driver: StorageDriver::Zfs,
        driverConfig: ['volume.zfs.remove_snapshots' => 'true'],
    );

    $older = VmSnapshot::factory()->create([
        'virtual_machine_id' => $vm->id,
        'user_id' => $user->id,
        'name' => 'snap-base',
        'status' => Ready::class,
        'created_at' => Carbon::parse('2026-12-01 10:00:00'),
    ]);

    $middle = VmSnapshot::factory()->create([
        'virtual_machine_id' => $vm->id,
        'user_id' => $user->id,
        'name' => 'snap-mid',
        'status' => Ready::class,
        'created_at' => Carbon::parse('2026-12-01 11:00:00'),
    ]);

    $latest = VmSnapshot::factory()->create([
        'virtual_machine_id' => $vm->id,
        'user_id' => $user->id,
        'name' => 'snap-latest',
        'status' => Ready::class,
        'created_at' => Carbon::parse('2026-12-01 12:00:00'),
    ]);

    // List endpoint exposes discard metadata without leaking pool name or driver.
    $response = $this->actingAs($user)
        ->getJson("/api/v1/vms/{$vm->id}/snapshots")
        ->assertOk();

    /** @var list<array<string, mixed>> $data */
    $data = $response->json('data');
    $byName = collect($data)->keyBy('name');

    expect($byName['snap-latest']['will_discard_newer_snapshots'])->toBeFalse()
        ->and($byName['snap-latest']['newer_snapshots_to_discard'])->toBe([])
        ->and($byName['snap-mid']['will_discard_newer_snapshots'])->toBeTrue()
        ->and($byName['snap-mid']['newer_snapshots_to_discard'])->toBe(['snap-latest'])
        ->and($byName['snap-base']['will_discard_newer_snapshots'])->toBeTrue()
        ->and($byName['snap-base']['newer_snapshots_to_discard'])->toBe(['snap-latest', 'snap-mid']);

    $rawJson = (string) $response->getContent();
    expect($rawJson)->not->toContain($pool->name)
        ->and($rawJson)->not->toContain('volume.zfs.remove_snapshots');

    // Global snapshots endpoint also annotates discard metadata accurately.
    $globalResponse = $this->actingAs($user)
        ->getJson('/api/v1/snapshots')
        ->assertOk();
    $globalByName = collect($globalResponse->json('data'))->keyBy('name');
    expect($globalByName['snap-base']['will_discard_newer_snapshots'])->toBeTrue()
        ->and($globalByName['snap-base']['newer_snapshots_to_discard'])->toBe(['snap-latest', 'snap-mid']);

    // Restore on the older snapshot is allowed and transitions to restoring.
    $this->actingAs($user)
        ->postJson("/api/v1/vms/{$vm->id}/snapshots/{$older->id}/restore")
        ->assertStatus(202);

    // Simulate Incus deleting newer snapshots on restore: only snap-base remains on hypervisor.
    /** @var FakeHypervisorDriver $fakeDriver */
    $fakeDriver = app(HypervisorManager::class)->driverForHost($host);
    $fakeDriver->createSnapshot($vm, 'snap-base');

    $older->refresh();
    (new RestoreSnapshotJob($older))->handle();

    expect(VmSnapshot::where('virtual_machine_id', $vm->id)->pluck('name')->all())->toBe(['snap-base'])
        ->and(VmSnapshot::find($middle->id))->toBeNull()
        ->and(VmSnapshot::find($latest->id))->toBeNull()
        ->and($older->fresh()->status->equals(Ready::class))->toBeTrue();
});

test('host storage pool resource accurately exposes zfs_refquota_advisory', function (): void {
    [, , $zfsWithoutRefquota] = makeSnapshotSafeguardFixture(
        driver: StorageDriver::Zfs,
        driverConfig: [],
    );

    [, , $zfsWithRefquota] = makeSnapshotSafeguardFixture(
        driver: StorageDriver::Zfs,
        driverConfig: ['volume.zfs.use_refquota' => 'true'],
    );

    [, , $dirPool] = makeSnapshotSafeguardFixture(
        driver: StorageDriver::Dir,
        driverConfig: [],
    );

    $request = Request::create('/');

    expect((new HostStoragePoolResource($zfsWithoutRefquota))->toArray($request)['zfs_refquota_advisory'])->toBeTrue()
        ->and((new HostStoragePoolResource($zfsWithRefquota))->toArray($request)['zfs_refquota_advisory'])->toBeFalse()
        ->and((new HostStoragePoolResource($dirPool))->toArray($request)['zfs_refquota_advisory'])->toBeFalse();
});

test('annotateDiscardMetadata handles empty collections safely', function (): void {
    $guard = app(SnapshotStorageGuard::class);
    $guard->annotateDiscardMetadata([]);
    expect(true)->toBeTrue();
});

test('post-restore syncFromHypervisor failure leaves restored snapshot in Ready state', function (): void {
    [$user, $host, , $vm] = makeSnapshotSafeguardFixture(
        driver: StorageDriver::Zfs,
        driverConfig: ['volume.zfs.remove_snapshots' => 'true'],
    );

    $snapshot = VmSnapshot::factory()->create([
        'virtual_machine_id' => $vm->id,
        'user_id' => $user->id,
        'name' => 'snap-restore-ok',
        'status' => Restoring::class,
    ]);

    /** @var FakeHypervisorDriver $fakeDriver */
    $fakeDriver = app(HypervisorManager::class)->driverForHost($host);
    $fakeDriver->createSnapshot($vm, 'snap-restore-ok');

    $mockSync = Mockery::mock(VmSnapshotService::class);
    $mockSync->shouldReceive('syncFromHypervisor')
        ->once()
        ->with(Mockery::on(static fn (VirtualMachine $candidate): bool => $candidate->id === $vm->id))
        ->andThrow(new RuntimeException('Transient hypervisor sync error'));
    app()->instance(VmSnapshotService::class, $mockSync);

    (new RestoreSnapshotJob($snapshot))->handle();

    $snapshot->refresh();
    expect($snapshot->status->equals(Ready::class))->toBeTrue()
        ->and($snapshot->error)->toBeNull();
});

test('failed snapshot never reports will_discard_newer_snapshots on zfs remove_snapshots pool', function (): void {
    [$user, , , $vm] = makeSnapshotSafeguardFixture(
        driver: StorageDriver::Zfs,
        driverConfig: ['volume.zfs.remove_snapshots' => 'true'],
    );

    $failed = VmSnapshot::factory()->create([
        'virtual_machine_id' => $vm->id,
        'user_id' => $user->id,
        'name' => 'snap-failed',
        'status' => Failed::class,
        'created_at' => Carbon::parse('2026-12-01 09:00:00'),
    ]);

    VmSnapshot::factory()->create([
        'virtual_machine_id' => $vm->id,
        'user_id' => $user->id,
        'name' => 'snap-ready-1',
        'status' => Ready::class,
        'created_at' => Carbon::parse('2026-12-01 10:00:00'),
    ]);

    VmSnapshot::factory()->create([
        'virtual_machine_id' => $vm->id,
        'user_id' => $user->id,
        'name' => 'snap-ready-2',
        'status' => Ready::class,
        'created_at' => Carbon::parse('2026-12-01 11:00:00'),
    ]);

    $response = $this->actingAs($user)
        ->getJson("/api/v1/vms/{$vm->id}/snapshots")
        ->assertOk();

    $byName = collect($response->json('data'))->keyBy('name');

    expect($byName[$failed->name]['will_discard_newer_snapshots'])->toBeFalse()
        ->and($byName[$failed->name]['newer_snapshots_to_discard'])->toBe([])
        ->and($byName['snap-ready-1']['will_discard_newer_snapshots'])->toBeTrue()
        ->and($byName['snap-ready-1']['newer_snapshots_to_discard'])->toBe(['snap-ready-2']);
});

test('exposes has_attached_volumes conditionally with a single batched query', function (): void {
    [$user, $host, $pool, $vmWithoutVol] = makeSnapshotSafeguardFixture(
        driver: StorageDriver::Dir,
    );

    $vmWithVol = VirtualMachine::factory()->create([
        'user_id' => $user->id,
        'host_id' => $host->id,
        'host_storage_pool_id' => $pool->id,
        'status' => Running::class,
    ]);

    $volume = StorageVolume::factory()->create([
        'user_id' => $user->id,
        'host_id' => $host->id,
        'host_storage_pool_id' => $pool->id,
        'incus_project' => $vmWithVol->incus_project,
    ]);

    StorageVolumeAttachment::query()->create([
        'storage_volume_id' => $volume->id,
        'virtual_machine_id' => $vmWithVol->id,
        'device_name' => StorageVolumeAttachment::deviceNameForVolumeId($volume->id),
        'status' => StorageVolumeAttachmentStatus::Attached,
    ]);

    $snapWithout = VmSnapshot::factory()->create([
        'virtual_machine_id' => $vmWithoutVol->id,
        'user_id' => $user->id,
        'name' => 'snap-no-vol',
        'status' => Ready::class,
    ]);

    $snapWith1 = VmSnapshot::factory()->create([
        'virtual_machine_id' => $vmWithVol->id,
        'user_id' => $user->id,
        'name' => 'snap-with-vol-1',
        'status' => Ready::class,
    ]);

    $snapWith2 = VmSnapshot::factory()->create([
        'virtual_machine_id' => $vmWithVol->id,
        'user_id' => $user->id,
        'name' => 'snap-with-vol-2',
        'status' => Ready::class,
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    app(SnapshotStorageGuard::class)->annotateDiscardMetadata([$snapWithout, $snapWith1, $snapWith2]);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $attachmentQueries = array_filter(
        $queries,
        static fn (array $q): bool => str_contains($q['query'], 'storage_volume_attachments'),
    );

    expect($attachmentQueries)->toHaveCount(1)
        ->and($snapWithout->getAttribute('has_attached_volumes'))->toBeFalse()
        ->and($snapWith1->getAttribute('has_attached_volumes'))->toBeTrue()
        ->and($snapWith2->getAttribute('has_attached_volumes'))->toBeTrue();

    $response = $this->actingAs($user)
        ->getJson('/api/v1/snapshots')
        ->assertOk();

    $byName = collect($response->json('data'))->keyBy('name');
    expect($byName['snap-no-vol']['has_attached_volumes'])->toBeFalse()
        ->and($byName['snap-with-vol-1']['has_attached_volumes'])->toBeTrue();
});
