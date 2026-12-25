<?php

declare(strict_types=1);

use App\Models\Host;
use App\Models\HostStoragePool;
use App\Models\StorageVolume;
use App\Models\StorageVolumeAttachment;
use App\Models\User;
use App\Models\UserQuota;
use App\Models\VirtualMachine;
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

test('admin volumes endpoint filters by user, host, pool, status, type, attachment state, search, and paginates', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole('admin');
    $alice = User::factory()->create(['email' => 'alice-vol@example.com', 'name' => 'Alice Vol']);
    $bob = User::factory()->create(['email' => 'bob-vol@example.com', 'name' => 'Bob Vol']);

    $hostA = Host::factory()->create();
    $poolA1 = $hostA->storagePools()->firstOrFail();
    $poolA2 = HostStoragePool::factory()->create(['host_id' => $hostA->id, 'name' => 'pool-a2']);
    $hostB = Host::factory()->create();
    $poolB1 = $hostB->storagePools()->firstOrFail();

    $vmAlice = VirtualMachine::factory()->create(['user_id' => $alice->id, 'host_id' => $hostA->id]);

    $target = StorageVolume::factory()->available()->create([
        'user_id' => $alice->id,
        'host_id' => $hostA->id,
        'host_storage_pool_id' => $poolA1->id,
        'label' => 'alpha-db',
        'incus_name' => 'vol-secret-alpha',
        'content_type' => 'block',
    ]);
    StorageVolumeAttachment::create([
        'storage_volume_id' => $target->id,
        'virtual_machine_id' => $vmAlice->id,
        'device_name' => 'vol-alpha',
        'mount_path' => null,
        'readonly' => false,
        'status' => 'attached',
    ]);

    $otherPool = StorageVolume::factory()->available()->create([
        'user_id' => $alice->id,
        'host_id' => $hostA->id,
        'host_storage_pool_id' => $poolA2->id,
        'label' => 'beta-fs',
        'incus_name' => 'vol-secret-beta',
        'content_type' => 'filesystem',
    ]);

    $otherUser = StorageVolume::factory()->create([
        'user_id' => $bob->id,
        'host_id' => $hostB->id,
        'host_storage_pool_id' => $poolB1->id,
        'label' => 'gamma-log',
        'incus_name' => 'vol-secret-gamma',
        'content_type' => 'block',
        'status' => 'failed',
    ]);

    $this->actingAs($admin)
        ->getJson('/api/v1/admin/volumes?user_id='.$alice->id)
        ->assertOk()
        ->assertJsonCount(2, 'data');

    $this->actingAs($admin)
        ->getJson('/api/v1/admin/volumes?host_id='.$hostA->id.'&host_storage_pool_id='.$poolA1->id)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $target->id);

    $this->actingAs($admin)
        ->getJson('/api/v1/admin/volumes?status=failed&content_type=block')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $otherUser->id);

    $this->actingAs($admin)
        ->getJson('/api/v1/admin/volumes?attachment_state=attached')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $target->id);

    $this->actingAs($admin)
        ->getJson('/api/v1/admin/volumes?attachment_state=unattached')
        ->assertOk()
        ->assertJsonCount(2, 'data');

    $this->actingAs($admin)
        ->getJson('/api/v1/admin/volumes?search=vol-secret-beta')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $otherPool->id);

    $this->actingAs($admin)
        ->getJson('/api/v1/admin/volumes?search=bob-vol@example.com')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $otherUser->id);

    $this->actingAs($admin)
        ->getJson('/api/v1/admin/volumes?per_page=2')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath('meta.per_page', 2)
        ->assertJsonPath('meta.last_page', 2);
});

test('tenant volumes endpoint filters by attachment_state and label without matching incus_name or admin filters', function (): void {
    $owner = User::factory()->create();
    $owner->assignRole('customer');
    $other = User::factory()->create();
    $other->assignRole('customer');

    $host = Host::factory()->create();
    $pool1 = $host->storagePools()->firstOrFail();
    $pool2 = HostStoragePool::factory()->create(['host_id' => $host->id, 'name' => 'tenant-pool-2']);
    $vm = VirtualMachine::factory()->create(['user_id' => $owner->id, 'host_id' => $host->id]);

    $attached = StorageVolume::factory()->available()->create([
        'user_id' => $owner->id,
        'host_id' => $host->id,
        'host_storage_pool_id' => $pool1->id,
        'label' => 'my-attached-disk',
        'incus_name' => 'internal-xyz-999',
    ]);
    StorageVolumeAttachment::create([
        'storage_volume_id' => $attached->id,
        'virtual_machine_id' => $vm->id,
        'device_name' => 'vol-att',
        'mount_path' => null,
        'readonly' => false,
        'status' => 'attached',
    ]);

    $unattached = StorageVolume::factory()->available()->create([
        'user_id' => $owner->id,
        'host_id' => $host->id,
        'host_storage_pool_id' => $pool2->id,
        'label' => 'my-free-disk',
        'incus_name' => 'internal-free-111',
    ]);

    StorageVolume::factory()->available()->create([
        'user_id' => $other->id,
        'host_id' => $host->id,
        'host_storage_pool_id' => $pool1->id,
        'label' => 'other-tenant-disk',
    ]);

    $this->actingAs($owner)
        ->getJson('/api/v1/volumes?attachment_state=unattached')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $unattached->id);

    $this->actingAs($owner)
        ->getJson('/api/v1/volumes?search=my-attached')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $attached->id);

    $this->actingAs($owner)
        ->getJson('/api/v1/volumes?search=internal-xyz-999')
        ->assertOk()
        ->assertJsonCount(0, 'data');

    // Tenant cannot filter by host_storage_pool_id or another user_id
    $this->actingAs($owner)
        ->getJson('/api/v1/volumes?host_storage_pool_id='.$pool1->id.'&user_id='.$other->id)
        ->assertOk()
        ->assertJsonCount(2, 'data');
});
