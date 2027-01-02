<?php

declare(strict_types=1);

use App\Enums\Snapshot\AutoSnapshotFrequency;
use App\Models\User;
use App\Models\VpsPlan;
use App\Models\VpsPlanVersion;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

function makeAutoSnapshotPlanAdmin(): User
{
    $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $perm = Permission::firstOrCreate(['name' => 'vps.plans.manage', 'guard_name' => 'web']);
    $role->givePermissionTo($perm);

    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

it('computes due state and next run timestamps for AutoSnapshotFrequency', function (): void {
    $now = Carbon::parse('2027-01-02 12:00:00');

    expect(AutoSnapshotFrequency::values())->toBe(['daily', 'weekly']);

    expect(AutoSnapshotFrequency::Daily->isDue(null, $now))->toBeTrue()
        ->and(AutoSnapshotFrequency::Daily->isDue($now->copy()->subHours(24), $now))->toBeTrue()
        ->and(AutoSnapshotFrequency::Daily->isDue($now->copy()->subHours(23), $now))->toBeFalse()
        ->and(AutoSnapshotFrequency::Weekly->isDue(null, $now))->toBeTrue()
        ->and(AutoSnapshotFrequency::Weekly->isDue($now->copy()->subDays(7), $now))->toBeTrue()
        ->and(AutoSnapshotFrequency::Weekly->isDue($now->copy()->subDays(6), $now))->toBeFalse();

    expect(AutoSnapshotFrequency::Daily->nextRunAt(null, $now)->equalTo($now))->toBeTrue()
        ->and(AutoSnapshotFrequency::Daily->nextRunAt($now->copy()->subHours(10), $now)->equalTo($now->copy()->addHours(14)))->toBeTrue()
        ->and(AutoSnapshotFrequency::Daily->nextRunAt($now->copy()->subHours(30), $now)->equalTo($now))->toBeTrue()
        ->and(AutoSnapshotFrequency::Weekly->nextRunAt($now->copy()->subDays(2), $now)->equalTo($now->copy()->addDays(5)))->toBeTrue();
});

it('creates a plan and updates draft version with valid automatic snapshot policy or null pair', function (): void {
    $admin = makeAutoSnapshotPlanAdmin();

    $createResponse = $this->actingAs($admin)->postJson('/api/v1/admin/vps/plans', [
        'name' => 'Auto Snapshot Plan',
        'cpu_cores' => 2,
        'ram_mb' => 2048,
        'disk_gb' => 20,
        'instance_type' => 'virtual-machine',
        'auto_snapshot_frequency' => 'daily',
        'auto_snapshot_retention' => 3,
    ]);

    $createResponse->assertStatus(201);

    $planId = (int) $createResponse->json('data.id');
    $draft = VpsPlanVersion::query()->where('vps_plan_id', $planId)->firstOrFail();

    expect($draft->auto_snapshot_frequency)->toBe(AutoSnapshotFrequency::Daily)
        ->and($draft->auto_snapshot_retention)->toBe(3);

    $this->actingAs($admin)->putJson("/api/v1/admin/vps/plans/{$planId}/versions/draft", [
        'cpu_cores' => 2,
        'ram_mb' => 2048,
        'disk_gb' => 20,
        'instance_type' => 'virtual-machine',
        'auto_snapshot_frequency' => 'weekly',
        'auto_snapshot_retention' => 14,
    ])->assertStatus(200);

    $draft->refresh();
    expect($draft->auto_snapshot_frequency)->toBe(AutoSnapshotFrequency::Weekly)
        ->and($draft->auto_snapshot_retention)->toBe(14);

    $this->actingAs($admin)->putJson("/api/v1/admin/vps/plans/{$planId}/versions/draft", [
        'cpu_cores' => 2,
        'ram_mb' => 2048,
        'disk_gb' => 20,
        'instance_type' => 'virtual-machine',
        'auto_snapshot_frequency' => null,
        'auto_snapshot_retention' => null,
    ])->assertStatus(200);

    $draft->refresh();
    expect($draft->auto_snapshot_frequency)->toBeNull()
        ->and($draft->auto_snapshot_retention)->toBeNull();
});

it('rejects partial or out-of-range automatic snapshot policies with 422', function (): void {
    $admin = makeAutoSnapshotPlanAdmin();
    $plan = VpsPlan::factory()->create();

    $base = [
        'cpu_cores' => 2,
        'ram_mb' => 2048,
        'disk_gb' => 20,
        'instance_type' => 'virtual-machine',
    ];

    $this->actingAs($admin)->putJson("/api/v1/admin/vps/plans/{$plan->id}/versions/draft", array_merge($base, [
        'auto_snapshot_frequency' => 'daily',
        'auto_snapshot_retention' => null,
    ]))->assertStatus(422)->assertJsonValidationErrors(['auto_snapshot_retention']);

    $this->actingAs($admin)->putJson("/api/v1/admin/vps/plans/{$plan->id}/versions/draft", array_merge($base, [
        'auto_snapshot_frequency' => null,
        'auto_snapshot_retention' => 3,
    ]))->assertStatus(422)->assertJsonValidationErrors(['auto_snapshot_frequency']);

    $this->actingAs($admin)->putJson("/api/v1/admin/vps/plans/{$plan->id}/versions/draft", array_merge($base, [
        'auto_snapshot_frequency' => 'hourly',
        'auto_snapshot_retention' => 3,
    ]))->assertStatus(422)->assertJsonValidationErrors(['auto_snapshot_frequency']);

    $this->actingAs($admin)->putJson("/api/v1/admin/vps/plans/{$plan->id}/versions/draft", array_merge($base, [
        'auto_snapshot_frequency' => 'daily',
        'auto_snapshot_retention' => 0,
    ]))->assertStatus(422)->assertJsonValidationErrors(['auto_snapshot_retention']);

    $this->actingAs($admin)->putJson("/api/v1/admin/vps/plans/{$plan->id}/versions/draft", array_merge($base, [
        'auto_snapshot_frequency' => 'daily',
        'auto_snapshot_retention' => 15,
    ]))->assertStatus(422)->assertJsonValidationErrors(['auto_snapshot_retention']);
});

it('keeps published plan versions immutable for auto snapshot fields', function (): void {
    $published = VpsPlanVersion::factory()->published()->create([
        'auto_snapshot_frequency' => AutoSnapshotFrequency::Daily,
        'auto_snapshot_retention' => 3,
    ]);

    expect(fn (): bool => $published->update(['auto_snapshot_retention' => 7]))
        ->toThrow(LogicException::class);
});
