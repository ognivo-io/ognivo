<?php

declare(strict_types=1);

use App\DTO\Quota\UpdateQuotaGroupDTO;
use App\Enums\Storage\StorageDriver;
use App\Enums\Storage\StoragePoolStatus;
use App\Enums\Storage\StoragePoolUsage;
use App\Enums\Storage\VolumeContentType;
use App\Models\Host;
use App\Models\HostStoragePool;
use App\Models\QuotaGroup;
use App\Models\StorageVolume;
use App\Models\User;
use App\Models\UserQuota;
use App\Services\Hypervisor\IncusVolumeClient;
use App\Services\Hypervisor\TenantProjectProvisioner;
use App\Services\QuotaGroupService;
use App\Services\Storage\PoolCapacityGuard;
use App\Services\Storage\StoragePoolPlacementSelector;
use App\Services\UserQuotaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function makeQuotaTestAdmin(): User
{
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    return $admin;
}

test('volume placement selector ranks dedicated volumes-only pool ahead of instances_and_volumes', function (): void {
    $host = Host::factory()->create(['is_active' => true, 'status' => 'ok']);
    $host->storagePools()->delete();

    $mixed = HostStoragePool::factory()->create([
        'host_id' => $host->id,
        'name' => 'mixed-pool',
        'driver' => StorageDriver::Zfs,
        'status' => StoragePoolStatus::Created,
        'usage' => StoragePoolUsage::InstancesAndVolumes,
        'is_active' => true,
        'is_default' => true,
        'default_marker' => 1,
        'total_gb' => 2000,
        'used_gb' => 100,
    ]);

    $dedicated = HostStoragePool::factory()->create([
        'host_id' => $host->id,
        'name' => 'volumes-only',
        'driver' => StorageDriver::Zfs,
        'status' => StoragePoolStatus::Created,
        'usage' => StoragePoolUsage::Volumes,
        'is_active' => true,
        'is_default' => false,
        'default_marker' => null,
        'total_gb' => 500,
        'used_gb' => 100,
    ]);

    $selector = new StoragePoolPlacementSelector;
    $chosen = $selector->selectForVolume($host, VolumeContentType::Block, 50);

    expect($chosen)->not->toBeNull();
    expect($chosen?->id)->toBe($dedicated->id);
    expect($mixed->id)->not->toBe($dedicated->id);
});

test('pool capacity guard accounts for storage volumes', function (): void {
    $host = Host::factory()->create();
    $pool = $host->storagePools()->firstOrFail();
    $pool->update(['total_gb' => 100, 'used_gb' => 10, 'disk_overcommit' => 1.0]);

    StorageVolume::factory()->available()->create([
        'host_id' => $host->id,
        'host_storage_pool_id' => $pool->id,
        'size_gb' => 40,
    ]);

    $guard = new PoolCapacityGuard;
    $metrics = $guard->getScopeMetrics($pool);

    expect($metrics['committed_gb'])->toBe(40);
    expect($guard->canFit($pool, 60))->toBeTrue();
    expect($guard->canFit($pool, 61))->toBeFalse();
});

test('mapQuotaToProjectLimits sums root and volume storage and omits limits.disk when either is unlimited', function (): void {
    $provisioner = new TenantProjectProvisioner;
    $user = User::factory()->create();

    $limited = UserQuota::factory()->create([
        'user_id' => $user->id,
        'max_storage_gb' => 100,
        'max_volumes' => 4,
        'max_volume_storage_gb' => 250,
    ]);
    expect($provisioner->mapQuotaToProjectLimits($limited)['limits.disk'])->toBe('350GiB');

    $limited->max_volume_storage_gb = -1;
    expect($provisioner->mapQuotaToProjectLimits($limited))->not->toHaveKey('limits.disk');

    $limited->max_volume_storage_gb = 250;
    $limited->max_storage_gb = -1;
    expect($provisioner->mapQuotaToProjectLimits($limited))->not->toHaveKey('limits.disk');
});

test('updating quota group without new volume fields preserves existing values', function (): void {
    $group = QuotaGroup::create([
        'name' => 'VolGroup',
        'is_default' => false,
        'max_vms' => 2,
        'max_cpu_cores' => 4,
        'max_ram_mb' => 4096,
        'max_storage_gb' => 80,
        'max_volumes' => 5,
        'max_volume_storage_gb' => 200,
        'max_ips' => 1,
        'max_snapshots' => 3,
    ]);

    $dto = UpdateQuotaGroupDTO::fromArray([
        'name' => 'VolGroup',
        'max_vms' => 3,
        'max_cpu_cores' => 4,
        'max_ram_mb' => 4096,
        'max_storage_gb' => 80,
        'max_ips' => 1,
    ]);

    $updated = (new QuotaGroupService)->update($group, $dto);
    expect($updated->max_volumes)->toBe(5);
    expect($updated->max_volume_storage_gb)->toBe(200);
});

test('user quota metrics track volumes separately from instance disk', function (): void {
    $user = User::factory()->create();
    UserQuota::factory()->create([
        'user_id' => $user->id,
        'max_storage_gb' => 100,
        'max_volumes' => 3,
        'max_volume_storage_gb' => 150,
    ]);

    StorageVolume::factory()->available()->create([
        'user_id' => $user->id,
        'size_gb' => 30,
    ]);

    $metrics = (new UserQuotaService)->getMetrics($user);
    expect($metrics['usage']['disk_gb'])->toBe(0);
    expect($metrics['usage']['volumes'])->toBe(1);
    expect($metrics['usage']['volume_storage_gb'])->toBe(30);
    expect($metrics['available']['volumes'])->toBe(2);
    expect($metrics['available']['volume_storage_gb'])->toBe(120);
});

test('IncusStorageClient detaches via PUT with If-Match and retries HTTP 412 up to 3 times', function (): void {
    $attempts = 0;
    Http::fake([
        '*/1.0/instances/my-vm*' => function ($request) use (&$attempts) {
            if ($request->method() === 'GET') {
                return Http::response([
                    'type' => 'sync',
                    'metadata' => [
                        'name' => 'my-vm',
                        'devices' => [
                            'root' => ['type' => 'disk', 'path' => '/', 'pool' => 'default'],
                            'vol-10' => ['type' => 'disk', 'pool' => 'default', 'source' => 'vol-abc'],
                        ],
                    ],
                ], 200, ['ETag' => '"etag-v'.($attempts + 1).'"']);
            }

            $attempts++;
            $body = json_decode($request->body(), true);
            expect($body['devices'])->toHaveKey('root');
            expect($body['devices'])->not->toHaveKey('vol-10');
            expect($request->header('If-Match')[0] ?? '')->toBe('"etag-v'.$attempts.'"');

            if ($attempts <= 2) {
                return Http::response(['type' => 'error', 'error' => 'ETag mismatch'], 412);
            }

            return Http::response(['type' => 'sync', 'metadata' => []], 200);
        },
    ]);

    $client = Http::baseUrl('https://incus.test:8443');
    $response = (new IncusVolumeClient)->detachVolumeDevice($client, 'proj-1', 'my-vm', 'vol-10');

    expect($response->successful())->toBeTrue();
    expect($attempts)->toBe(3);
});

test('admin create user persists custom volume quotas for positive, zero, and unlimited values', function (int $maxVolumes, int $maxVolumeStorageGb): void {
    $admin = makeQuotaTestAdmin();
    $email = "vol-user-{$maxVolumes}-{$maxVolumeStorageGb}@example.com";

    $response = $this->actingAs($admin)->postJson('/api/v1/admin/users', [
        'name' => 'Volume User',
        'email' => $email,
        'password' => 'StrongPass123!',
        'role' => 'customer',
        'status' => 'active',
        'quota' => [
            'max_vms' => 2,
            'max_cpu_cores' => 4,
            'max_ram_mb' => 4096,
            'max_storage_gb' => 80,
            'max_volumes' => $maxVolumes,
            'max_volume_storage_gb' => $maxVolumeStorageGb,
            'max_ips' => 1,
            'max_snapshots' => 3,
        ],
    ]);

    $response->assertCreated();
    $user = User::query()->where('email', $email)->firstOrFail();
    $quota = $user->quota()->firstOrFail();

    expect($quota->max_volumes)->toBe($maxVolumes);
    expect($quota->max_volume_storage_gb)->toBe($maxVolumeStorageGb);
})->with([
    'positive' => [5, 250],
    'disabled zero' => [0, 0],
    'unlimited' => [-1, -1],
]);

test('admin update user persists custom volume quotas and preserves them when omitted', function (): void {
    $admin = makeQuotaTestAdmin();
    $user = User::factory()->create();
    UserQuota::factory()->create([
        'user_id' => $user->id,
        'quota_group_id' => null,
        'max_vms' => 2,
        'max_cpu_cores' => 4,
        'max_ram_mb' => 4096,
        'max_storage_gb' => 80,
        'max_volumes' => 0,
        'max_volume_storage_gb' => 0,
        'max_ips' => 1,
        'max_snapshots' => 3,
    ]);

    $this->actingAs($admin)->putJson("/api/v1/admin/users/{$user->id}", [
        'name' => $user->name,
        'email' => $user->email,
        'role' => 'customer',
        'quota_group_id' => null,
        'quota' => [
            'max_vms' => 3,
            'max_volumes' => 6,
            'max_volume_storage_gb' => 300,
        ],
    ])->assertOk();

    $quota = $user->quota()->firstOrFail();
    expect($quota->max_volumes)->toBe(6);
    expect($quota->max_volume_storage_gb)->toBe(300);

    $this->actingAs($admin)->putJson("/api/v1/admin/users/{$user->id}", [
        'name' => $user->name,
        'email' => $user->email,
        'role' => 'customer',
        'quota_group_id' => null,
        'quota' => [
            'max_vms' => 4,
        ],
    ])->assertOk();

    $quota->refresh();
    expect($quota->max_vms)->toBe(4);
    expect($quota->max_volumes)->toBe(6);
    expect($quota->max_volume_storage_gb)->toBe(300);
});

test('admin create user with quota_group_id copies volume quotas from group', function (): void {
    $admin = makeQuotaTestAdmin();
    $group = QuotaGroup::create([
        'name' => 'Storage Tier',
        'is_default' => false,
        'max_vms' => 4,
        'max_cpu_cores' => 8,
        'max_ram_mb' => 8192,
        'max_storage_gb' => 100,
        'max_volumes' => 7,
        'max_volume_storage_gb' => 500,
        'max_ips' => 2,
        'max_snapshots' => 5,
    ]);

    $this->actingAs($admin)->postJson('/api/v1/admin/users', [
        'name' => 'Group Volume User',
        'email' => 'group-vol-user@example.com',
        'password' => 'StrongPass123!',
        'role' => 'customer',
        'status' => 'active',
        'quota_group_id' => $group->id,
    ])->assertCreated();

    $user = User::query()->where('email', 'group-vol-user@example.com')->firstOrFail();
    $quota = $user->quota()->firstOrFail();

    expect($quota->max_volumes)->toBe(7);
    expect($quota->max_volume_storage_gb)->toBe(500);
});

test('admin assign quota group copies volume quotas from group', function (): void {
    $admin = makeQuotaTestAdmin();
    $user = User::factory()->create();
    UserQuota::factory()->create([
        'user_id' => $user->id,
        'max_volumes' => 0,
        'max_volume_storage_gb' => 0,
    ]);

    $group = QuotaGroup::create([
        'name' => 'Assigned Storage Tier',
        'is_default' => false,
        'max_vms' => 4,
        'max_cpu_cores' => 8,
        'max_ram_mb' => 8192,
        'max_storage_gb' => 100,
        'max_volumes' => 9,
        'max_volume_storage_gb' => 750,
        'max_ips' => 2,
        'max_snapshots' => 5,
    ]);

    $this->actingAs($admin)
        ->postJson("/api/v1/admin/users/{$user->id}/assign-quota-group", [
            'quota_group_id' => $group->id,
        ])
        ->assertOk();

    $quota = $user->quota()->firstOrFail();
    expect($quota->max_volumes)->toBe(9);
    expect($quota->max_volume_storage_gb)->toBe(750);
});

test('admin:create command grants unlimited volume quotas', function (): void {
    $this->artisan('admin:create', [
        'email' => 'cli-admin-vol@example.com',
        '--name' => 'CLI Admin',
        '--password' => 'StrongPass123!',
    ])->assertExitCode(0);

    $admin = User::query()->where('email', 'cli-admin-vol@example.com')->firstOrFail();
    $quota = $admin->quota()->firstOrFail();

    expect($quota->max_volumes)->toBe(-1);
    expect($quota->max_volume_storage_gb)->toBe(-1);
});
