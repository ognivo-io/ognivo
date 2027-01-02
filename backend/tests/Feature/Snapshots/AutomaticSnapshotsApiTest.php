<?php

declare(strict_types=1);

use App\Enums\Snapshot\AutoSnapshotFrequency;
use App\Models\Host;
use App\Models\IpPool;
use App\Models\User;
use App\Models\UserQuota;
use App\Models\VirtualMachine;
use App\Models\VmSnapshot;
use App\Models\VpsPlan;
use App\Models\VpsPlanVersion;
use App\Services\Hypervisor\HypervisorManager;
use App\States\Host\Ok as HostOk;
use App\States\Snapshot\Ready;
use App\States\Vm\Running;
use App\States\VpsPlan\Published as PlanPublished;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Queue::fake();
    $customerRole = Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
    $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $perm = Permission::firstOrCreate(['name' => 'vps.plans.manage', 'guard_name' => 'web']);
    $adminRole->givePermissionTo($perm);
    Role::firstOrCreate(['name' => 'customer']);
});

afterEach(function (): void {
    HypervisorManager::resetFake();
});

function makeApiSnapshotFixture(): array
{
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $customer = User::factory()->create();
    $customer->assignRole('customer');

    UserQuota::factory()->create([
        'user_id' => $customer->id,
        'max_vms' => 5,
        'max_cpu_cores' => 16,
        'max_ram_mb' => 16384,
        'max_storage_gb' => 500,
        'max_ips' => 5,
        'max_snapshots' => 2,
    ]);

    $host = Host::factory()->create([
        'driver' => 'fake',
        'status' => HostOk::class,
        'is_active' => true,
        'capacity_source' => 'discovered',
        'total_cpu_cores' => 16,
        'total_ram_mb' => 16384,
    ]);
    $host->storagePools()->update(['total_gb' => 500, 'used_gb' => 50]);
    IpPool::factory()->create([
        'host_id' => $host->id,
        'active' => true,
        'network_mode' => 'routed',
    ]);

    $plan = VpsPlan::factory()->create(['status' => PlanPublished::class]);
    $v1 = VpsPlanVersion::factory()->superseded()->create([
        'vps_plan_id' => $plan->id,
        'version' => 1,
        'cpu_cores' => 2,
        'ram_mb' => 2048,
        'disk_gb' => 20,
        'net_download_mbps' => 1000,
        'net_upload_mbps' => 1000,
        'auto_snapshot_frequency' => AutoSnapshotFrequency::Daily,
        'auto_snapshot_retention' => 5,
    ]);
    $v2 = VpsPlanVersion::factory()->published()->create([
        'vps_plan_id' => $plan->id,
        'version' => 2,
        'cpu_cores' => 2,
        'ram_mb' => 2048,
        'disk_gb' => 20,
        'net_download_mbps' => 1000,
        'net_upload_mbps' => 1000,
        'auto_snapshot_frequency' => AutoSnapshotFrequency::Weekly,
        'auto_snapshot_retention' => 2,
    ]);
    $plan->forceFill(['current_version_id' => $v2->id])->save();

    $vm = VirtualMachine::factory()->create([
        'user_id' => $customer->id,
        'host_id' => $host->id,
        'host_storage_pool_id' => $host->storagePools()->firstOrFail()->id,
        'vps_plan_version_id' => $v1->id,
        'cpu_cores' => 2,
        'ram_mb' => 2048,
        'disk_gb' => 20,
        'net_download_mbps' => 1000,
        'net_upload_mbps' => 1000,
        'status' => Running::class,
    ]);

    return [$admin, $customer, $plan, $v1, $v2, $vm];
}

it('returns manual quota and pinned plan-version auto_snapshots meta on GET /api/v1/vms/{vm}/snapshots', function (): void {
    [, $customer, , $v1, , $vm] = makeApiSnapshotFixture();

    VmSnapshot::factory()->create([
        'virtual_machine_id' => $vm->id,
        'user_id' => $customer->id,
        'source' => VmSnapshot::SOURCE_MANUAL,
        'status' => Ready::class,
    ]);
    VmSnapshot::factory()->count(2)->create([
        'virtual_machine_id' => $vm->id,
        'user_id' => $customer->id,
        'source' => VmSnapshot::SOURCE_SCHEDULED,
        'status' => Ready::class,
    ]);

    $response = $this->actingAs($customer)->getJson("/api/v1/vms/{$vm->id}/snapshots");

    $response->assertStatus(200)
        ->assertJsonPath('meta.used', 1)
        ->assertJsonPath('meta.max_snapshots', 2)
        ->assertJsonPath('meta.remaining', 1)
        ->assertJsonPath('meta.auto_snapshots.enabled', true)
        ->assertJsonPath('meta.auto_snapshots.frequency', 'daily')
        ->assertJsonPath('meta.auto_snapshots.retention', 5)
        ->assertJsonPath('meta.auto_snapshots.scheduled_count', 2);

    expect($response->json('meta.auto_snapshots.next_run_at'))->not->toBeNull()
        ->and($v1->auto_snapshot_retention)->toBe(5);
});

it('exposes auto_snapshot_frequency and auto_snapshot_retention on catalog and admin plan endpoints', function (): void {
    [$admin, $customer, $plan] = makeApiSnapshotFixture();

    $this->actingAs($customer)->getJson('/api/v1/vps/plans')
        ->assertStatus(200)
        ->assertJsonPath('data.0.current_version.auto_snapshot_frequency', 'weekly')
        ->assertJsonPath('data.0.current_version.auto_snapshot_retention', 2);

    $this->actingAs($admin)->getJson("/api/v1/admin/vps/plans/{$plan->id}")
        ->assertStatus(200)
        ->assertJsonPath('data.current_version.auto_snapshot_frequency', 'weekly')
        ->assertJsonPath('data.current_version.auto_snapshot_retention', 2);
});

it('includes auto_snapshots diff and downgrade warnings in plan-change preview and allows auto-snapshot-only v1->v2 change', function (): void {
    [, $customer, $plan, , $v2, $vm] = makeApiSnapshotFixture();

    // v1 (daily, 5) -> v2 (weekly, 2): only auto-snapshot fields differ
    $previewReduced = $this->actingAs($customer)->postJson("/api/v1/vms/{$vm->id}/plan-change/preview", [
        'vps_plan_id' => $plan->id,
    ]);

    $previewReduced->assertStatus(200)
        ->assertJsonPath('data.can_submit', true)
        ->assertJsonPath('data.from.auto_snapshot_frequency', 'daily')
        ->assertJsonPath('data.from.auto_snapshot_retention', 5)
        ->assertJsonPath('data.to.auto_snapshot_frequency', 'weekly')
        ->assertJsonPath('data.to.auto_snapshot_retention', 2)
        ->assertJsonPath('data.changes.auto_snapshots', 'changed');

    expect($previewReduced->json('data.warnings'))->toContain('AUTO_SNAPSHOTS_RETENTION_REDUCED');

    // Target plan with auto snapshots disabled
    $disabledPlan = VpsPlan::factory()->create(['status' => PlanPublished::class]);
    $disabledVersion = VpsPlanVersion::factory()->published()->create([
        'vps_plan_id' => $disabledPlan->id,
        'cpu_cores' => 2,
        'ram_mb' => 2048,
        'disk_gb' => 20,
        'net_download_mbps' => 1000,
        'net_upload_mbps' => 1000,
        'auto_snapshot_frequency' => null,
        'auto_snapshot_retention' => null,
    ]);
    $disabledPlan->forceFill(['current_version_id' => $disabledVersion->id])->save();

    $previewDisabled = $this->actingAs($customer)->postJson("/api/v1/vms/{$vm->id}/plan-change/preview", [
        'vps_plan_id' => $disabledPlan->id,
    ]);

    $previewDisabled->assertStatus(200)
        ->assertJsonPath('data.can_submit', true)
        ->assertJsonPath('data.changes.auto_snapshots', 'removed');

    expect($previewDisabled->json('data.warnings'))->toContain('AUTO_SNAPSHOTS_DISABLED')
        ->and($v2->id)->not->toBeNull();
});

it('keeps en and bg translation keys synchronized', function (): void {
    $en = require base_path('lang/en/messages.php');
    $bg = require base_path('lang/bg/messages.php');

    expect(array_keys($en['snapshot']))->toBe(array_keys($bg['snapshot']));
});
