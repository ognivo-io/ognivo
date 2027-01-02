<?php

declare(strict_types=1);

use App\Actions\Snapshot\PruneScheduledSnapshotsAction;
use App\Actions\Snapshot\RunScheduledSnapshotsAction;
use App\Contracts\BackupTargetInterface;
use App\Enums\Snapshot\AutoSnapshotFrequency;
use App\Enums\Vm\VmLockScope;
use App\Enums\Vm\VmSuspensionReason;
use App\Jobs\CreateSnapshotJob;
use App\Jobs\DeleteSnapshotJob;
use App\Models\Host;
use App\Models\HostStoragePool;
use App\Models\User;
use App\Models\UserQuota;
use App\Models\VirtualMachine;
use App\Models\VmLock;
use App\Models\VmSnapshot;
use App\Models\VpsPlan;
use App\Models\VpsPlanVersion;
use App\Services\UserQuotaService;
use App\Services\VmSnapshotService;
use App\States\Host\Ok as HostOk;
use App\States\Host\Unreachable;
use App\States\Snapshot\Creating;
use App\States\Snapshot\Deleting;
use App\States\Snapshot\Failed;
use App\States\Snapshot\Ready;
use App\States\Vm\Running;
use App\States\Vm\Stopped;
use App\States\Vm\Suspended;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Queue::fake();
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
});

function makeAutoSnapshotFixture(
    ?AutoSnapshotFrequency $frequency = AutoSnapshotFrequency::Daily,
    ?int $retention = 2,
    int $maxSnapshots = 2,
    bool $allowSnapshots = true,
    string $vmState = Running::class,
): array {
    $user = User::factory()->create();
    $user->assignRole('customer');

    UserQuota::factory()->create([
        'user_id' => $user->id,
        'max_vms' => 5,
        'max_cpu_cores' => 16,
        'max_ram_mb' => 16384,
        'max_storage_gb' => 500,
        'max_ips' => 5,
        'max_snapshots' => $maxSnapshots,
    ]);

    $host = Host::factory()->create([
        'driver' => 'fake',
        'status' => HostOk::class,
        'is_active' => true,
    ]);

    /** @var HostStoragePool $pool */
    $pool = $host->storagePools()->where('is_default', true)->firstOrFail();
    $pool->update([
        'is_active' => true,
        'allow_snapshots' => $allowSnapshots,
        'total_gb' => 1000,
        'used_gb' => 100,
        'max_physical_usage_percent' => 85,
    ]);

    $plan = VpsPlan::factory()->create();
    $version = VpsPlanVersion::factory()->published()->create([
        'vps_plan_id' => $plan->id,
        'auto_snapshot_frequency' => $frequency,
        'auto_snapshot_retention' => $retention,
    ]);

    $vm = VirtualMachine::factory()->create([
        'user_id' => $user->id,
        'host_id' => $host->id,
        'host_storage_pool_id' => $pool->id,
        'vps_plan_version_id' => $version->id,
        'status' => $vmState,
    ]);

    return [$user, $host, $pool, $plan, $version, $vm];
}

it('isolates manual snapshot quota from scheduled snapshots', function (): void {
    [$user, , , , , $vm] = makeAutoSnapshotFixture(AutoSnapshotFrequency::Daily, 3, maxSnapshots: 2);

    VmSnapshot::factory()->count(3)->create([
        'virtual_machine_id' => $vm->id,
        'user_id' => $user->id,
        'source' => VmSnapshot::SOURCE_SCHEDULED,
        'status' => Ready::class,
    ]);

    $quotaService = app(UserQuotaService::class);
    $snapshotService = app(VmSnapshotService::class);

    expect($quotaService->countActiveSnapshots($user, $vm))->toBe(0)
        ->and($quotaService->canCreateSnapshot($vm))->toBeTrue();

    $snapshotService->create($vm, 'manual-one', VmSnapshot::SOURCE_MANUAL);
    $snapshotService->create($vm, 'manual-two', VmSnapshot::SOURCE_MANUAL);

    expect($quotaService->countActiveSnapshots($user, $vm))->toBe(2)
        ->and($quotaService->canCreateSnapshot($vm))->toBeFalse();

    $metrics = $quotaService->getMetrics($user);
    expect($metrics['usage']['snapshots'])->toBe(2)
        ->and($metrics['available']['snapshots'])->toBe(0);
});

it('enforces SnapshotStorageGuard and host reachability for scheduled snapshots and continues batch on per-vm failure', function (): void {
    [$user, , $blockedPool, , , $blockedVm] = makeAutoSnapshotFixture(AutoSnapshotFrequency::Daily, 2, allowSnapshots: false);
    [, $unreachableHost, , , , $unreachableVm] = makeAutoSnapshotFixture(AutoSnapshotFrequency::Daily, 2, allowSnapshots: true);
    $unreachableHost->update(['status' => Unreachable::class]);
    [, , , , , $healthyVm] = makeAutoSnapshotFixture(AutoSnapshotFrequency::Daily, 2, allowSnapshots: true);

    $now = Carbon::parse('2027-01-02 14:00:00');
    $dispatched = app(RunScheduledSnapshotsAction::class)->handle($now);

    expect($dispatched)->toBe(1)
        ->and($blockedVm->snapshots()->count())->toBe(0)
        ->and($unreachableVm->snapshots()->count())->toBe(0)
        ->and($healthyVm->snapshots()->where('source', VmSnapshot::SOURCE_SCHEDULED)->count())->toBe(1)
        ->and($healthyVm->fresh()->last_auto_snapshot_at?->equalTo($now))->toBeTrue();
});

it('skips custom, suspended, locked, and non-due VMs while dispatching running and stopped due VMs', function (): void {
    $now = Carbon::parse('2027-01-02 15:00:00');

    [, , , , , $runningVm] = makeAutoSnapshotFixture(AutoSnapshotFrequency::Daily, 2, vmState: Running::class);
    [, , , , , $stoppedVm] = makeAutoSnapshotFixture(AutoSnapshotFrequency::Daily, 2, vmState: Stopped::class);
    [, , , , , $suspendedVm] = makeAutoSnapshotFixture(AutoSnapshotFrequency::Daily, 2, vmState: Suspended::class);
    [, , , , , $lockedVm] = makeAutoSnapshotFixture(AutoSnapshotFrequency::Daily, 2, vmState: Running::class);
    VmLock::create([
        'virtual_machine_id' => $lockedVm->id,
        'scope' => VmLockScope::Admin,
        'reason' => VmSuspensionReason::Manual,
        'created_by_source' => 'admin',
    ]);
    [, , , , , $notDueVm] = makeAutoSnapshotFixture(AutoSnapshotFrequency::Daily, 2, vmState: Running::class);
    $notDueVm->forceFill(['last_auto_snapshot_at' => $now->copy()->subHours(6)])->save();

    [, , , , , $customVm] = makeAutoSnapshotFixture(AutoSnapshotFrequency::Daily, 2, vmState: Running::class);
    $customVm->forceFill(['vps_plan_version_id' => null])->save();

    $this->artisan('snapshots:run-scheduled')->assertSuccessful();

    expect($runningVm->snapshots()->count())->toBe(1)
        ->and($stoppedVm->snapshots()->count())->toBe(1)
        ->and($suspendedVm->snapshots()->count())->toBe(0)
        ->and($lockedVm->snapshots()->count())->toBe(0)
        ->and($notDueVm->snapshots()->count())->toBe(0)
        ->and($customVm->snapshots()->count())->toBe(0);
});

it('prunes excess scheduled snapshots and stale failed scheduled snapshots after CreateSnapshotJob transitions to Ready without touching manual snapshots', function (): void {
    [$user, , , , , $vm] = makeAutoSnapshotFixture(AutoSnapshotFrequency::Daily, retention: 2);

    $manual = VmSnapshot::factory()->create([
        'virtual_machine_id' => $vm->id,
        'user_id' => $user->id,
        'name' => 'manual-keep',
        'source' => VmSnapshot::SOURCE_MANUAL,
        'status' => Ready::class,
        'created_at' => now()->subDays(5),
    ]);

    $oldestScheduled = VmSnapshot::factory()->create([
        'virtual_machine_id' => $vm->id,
        'user_id' => $user->id,
        'name' => 'auto-daily-old',
        'source' => VmSnapshot::SOURCE_SCHEDULED,
        'status' => Ready::class,
        'created_at' => now()->subDays(3),
    ]);

    $staleFailed = VmSnapshot::factory()->create([
        'virtual_machine_id' => $vm->id,
        'user_id' => $user->id,
        'name' => 'auto-daily-failed',
        'source' => VmSnapshot::SOURCE_SCHEDULED,
        'status' => Failed::class,
        'created_at' => now()->subDays(2),
    ]);

    $newerScheduled = VmSnapshot::factory()->create([
        'virtual_machine_id' => $vm->id,
        'user_id' => $user->id,
        'name' => 'auto-daily-newer',
        'source' => VmSnapshot::SOURCE_SCHEDULED,
        'status' => Ready::class,
        'created_at' => now()->subDay(),
    ]);

    $newestScheduled = VmSnapshot::factory()->create([
        'virtual_machine_id' => $vm->id,
        'user_id' => $user->id,
        'name' => 'auto-daily-newest',
        'source' => VmSnapshot::SOURCE_SCHEDULED,
        'status' => Creating::class,
        'created_at' => now(),
    ]);

    $backupTarget = Mockery::mock(BackupTargetInterface::class);
    $backupTarget->shouldReceive('create')->once()->andReturn(true);

    (new CreateSnapshotJob($newestScheduled))->handle($backupTarget);

    expect($newestScheduled->fresh()->status->equals(Ready::class))->toBeTrue()
        ->and($newerScheduled->fresh()->status->equals(Ready::class))->toBeTrue()
        ->and($manual->fresh()->status->equals(Ready::class))->toBeTrue()
        ->and($oldestScheduled->fresh()->status->equals(Deleting::class))->toBeTrue()
        ->and($staleFailed->fresh()->status->equals(Deleting::class))->toBeTrue();

    Queue::assertPushed(DeleteSnapshotJob::class, 2);
});

it('does not prune existing ready scheduled snapshots when a scheduled snapshot fails', function (): void {
    [$user, , , , , $vm] = makeAutoSnapshotFixture(AutoSnapshotFrequency::Daily, retention: 1);

    $existingReady = VmSnapshot::factory()->create([
        'virtual_machine_id' => $vm->id,
        'user_id' => $user->id,
        'name' => 'auto-daily-good',
        'source' => VmSnapshot::SOURCE_SCHEDULED,
        'status' => Ready::class,
        'created_at' => now()->subDay(),
    ]);

    $failingSnapshot = VmSnapshot::factory()->create([
        'virtual_machine_id' => $vm->id,
        'user_id' => $user->id,
        'name' => 'auto-daily-fail',
        'source' => VmSnapshot::SOURCE_SCHEDULED,
        'status' => Creating::class,
        'created_at' => now(),
    ]);

    $backupTarget = Mockery::mock(BackupTargetInterface::class);
    $backupTarget->shouldReceive('create')->once()->andReturn(false);

    expect(fn () => (new CreateSnapshotJob($failingSnapshot))->handle($backupTarget))
        ->toThrow(RuntimeException::class);

    expect($failingSnapshot->fresh()->status->equals(Failed::class))->toBeTrue()
        ->and($existingReady->fresh()->status->equals(Ready::class))->toBeTrue();
});

it('keeps pinned v1 policy after v2 is published and does not auto-delete scheduled snapshots after downgrade to disabled plan', function (): void {
    [$user, , , $plan, $v1, $vm] = makeAutoSnapshotFixture(AutoSnapshotFrequency::Daily, retention: 1);

    $v1->forceFill(['status' => 'superseded'])->saveQuietly();
    $v2 = VpsPlanVersion::factory()->published()->create([
        'vps_plan_id' => $plan->id,
        'auto_snapshot_frequency' => null,
        'auto_snapshot_retention' => null,
    ]);

    $now = Carbon::parse('2027-01-02 16:00:00');
    expect(app(RunScheduledSnapshotsAction::class)->handle($now))->toBe(1);

    $vm->forceFill(['vps_plan_version_id' => $v2->id])->save();
    $vm->refresh();

    $existingScheduled = VmSnapshot::factory()->create([
        'virtual_machine_id' => $vm->id,
        'user_id' => $user->id,
        'source' => VmSnapshot::SOURCE_SCHEDULED,
        'status' => Ready::class,
    ]);

    expect(app(PruneScheduledSnapshotsAction::class)->handle($vm))->toBe(0)
        ->and($existingScheduled->fresh()->status->equals(Ready::class))->toBeTrue();
});
