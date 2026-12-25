<?php

declare(strict_types=1);

use App\Models\Host;
use App\Models\StorageVolume;
use App\Models\User;
use App\Models\UserQuota;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'admin']);
    Role::firstOrCreate(['name' => 'customer']);
});

test('tenant can create volume without pool internals leaked and Idempotency-Key deduplicates', function (): void {
    Queue::fake();
    $user = User::factory()->create();
    $user->assignRole('customer');
    UserQuota::factory()->create(['user_id' => $user->id, 'max_volumes' => 5, 'max_volume_storage_gb' => 200]);
    $host = Host::factory()->create(['driver' => 'fake', 'is_active' => true, 'status' => 'ok']);

    $payload = [
        'label' => 'app-data',
        'content_type' => 'block',
        'size_gb' => 20,
        'host_id' => $host->id,
    ];

    $first = $this->actingAs($user)
        ->withHeader('Idempotency-Key', 'vol-create-key-1')
        ->postJson('/api/v1/volumes', $payload)
        ->assertStatus(202)
        ->assertJsonMissingPath('data.storage_pool')
        ->assertJsonMissingPath('data.host_storage_pool_id')
        ->assertJsonMissingPath('data.incus_name');

    $second = $this->actingAs($user)
        ->withHeader('Idempotency-Key', 'vol-create-key-1')
        ->postJson('/api/v1/volumes', $payload)
        ->assertStatus(202);

    expect($second->json('data.id'))->toBe($first->json('data.id'));
    expect(StorageVolume::where('user_id', $user->id)->count())->toBe(1);
});

test('tenant cannot view another tenant volume', function (): void {
    $owner = User::factory()->create();
    $owner->assignRole('customer');
    $other = User::factory()->create();
    $other->assignRole('customer');

    $volume = StorageVolume::factory()->available()->create(['user_id' => $owner->id]);

    $this->actingAs($other)
        ->getJson('/api/v1/volumes/'.$volume->id)
        ->assertStatus(403);
});

test('admin volumes endpoint returns pool internals', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole('admin');
    $volume = StorageVolume::factory()->available()->create();

    $this->actingAs($admin)
        ->getJson('/api/v1/admin/volumes')
        ->assertOk()
        ->assertJsonPath('data.0.id', $volume->id)
        ->assertJsonPath('data.0.incus_name', $volume->incus_name)
        ->assertJsonPath('data.0.host_storage_pool_id', $volume->host_storage_pool_id);
});

test('TenantHostResource exposes volumes_supported and max_volume_gb without pool internals', function (): void {
    $user = User::factory()->create();
    $user->assignRole('customer');
    Host::factory()->create(['driver' => 'fake', 'is_active' => true, 'status' => 'ok']);

    $this->actingAs($user)
        ->getJson('/api/v1/hosts')
        ->assertOk()
        ->assertJsonPath('data.0.volumes_supported', true)
        ->assertJsonStructure(['data' => [['max_volume_gb' => ['block', 'filesystem']]]])
        ->assertJsonMissingPath('data.0.storage_pools');
});
