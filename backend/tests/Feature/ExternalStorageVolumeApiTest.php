<?php

declare(strict_types=1);

use App\Enums\Auth\TokenAbility;
use App\Enums\Storage\VolumeContentType;
use App\Models\Host;
use App\Models\HostStoragePool;
use App\Models\ServiceToken;
use App\Models\StorageVolume;
use App\Models\User;
use App\Models\UserQuota;
use App\Models\VirtualMachine;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorManager;
use App\States\StorageVolume\Available;
use App\States\Vm\Running;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
    Queue::fake();
});

test('external volume endpoints require ServiceToken and enforce volumes:read and volumes:write abilities', function (): void {
    $host = Host::factory()->create(['driver' => 'fake', 'is_active' => true]);
    $pool = HostStoragePool::query()->where('host_id', $host->id)->firstOrFail();
    $user = User::factory()->create();
    $user->assignRole('customer');
    $volume = StorageVolume::factory()->create([
        'user_id' => $user->id,
        'host_id' => $host->id,
        'host_storage_pool_id' => $pool->id,
        'status' => Available::class,
    ]);

    $this->getJson('/api/v1/external/volumes')->assertUnauthorized();

    $readToken = ServiceToken::generate('Read Volumes', [TokenAbility::VolumesRead->value]);
    $unrelatedToken = ServiceToken::generate('Plans Only', [TokenAbility::PlansRead->value]);

    $this->withToken($unrelatedToken['plain_text_token'])
        ->getJson('/api/v1/external/volumes')
        ->assertForbidden();

    $listRes = $this->withToken($readToken['plain_text_token'])
        ->getJson('/api/v1/external/volumes')
        ->assertOk();

    // Zero pool internals leaked
    $item = $listRes->json('data.0');
    expect($item)->toBeArray()
        ->and($item)->not->toHaveKey('host_storage_pool_id')
        ->and($item)->not->toHaveKey('storage_pool')
        ->and($item)->not->toHaveKey('incus_name');

    $this->withToken($readToken['plain_text_token'])
        ->getJson("/api/v1/external/volumes/{$volume->id}")
        ->assertOk()
        ->assertJsonMissingPath('data.host_storage_pool_id')
        ->assertJsonMissingPath('data.incus_name');

    // Read-only token cannot mutate
    $this->withToken($readToken['plain_text_token'])
        ->postJson('/api/v1/external/volumes', [
            'user_id' => $user->id,
            'label' => 'ext-vol-1',
            'content_type' => VolumeContentType::Block->value,
            'size_gb' => 10,
            'host_id' => $host->id,
        ])
        ->assertForbidden();

    $this->withToken($readToken['plain_text_token'])
        ->deleteJson("/api/v1/external/volumes/{$volume->id}")
        ->assertForbidden();
});

test('external volume create supports Idempotency-Key and exposes zero pool internals', function (): void {
    $host = Host::factory()->create(['driver' => 'fake', 'is_active' => true]);
    $user = User::factory()->create();
    $user->assignRole('customer');
    UserQuota::factory()->create([
        'user_id' => $user->id,
        'max_volumes' => 5,
        'max_volume_storage_gb' => 100,
    ]);

    $writeToken = ServiceToken::generate('Write Volumes', [TokenAbility::VolumesWrite->value]);
    $payload = [
        'user_id' => $user->id,
        'label' => 'billing-data',
        'content_type' => VolumeContentType::Block->value,
        'size_gb' => 20,
        'host_id' => $host->id,
    ];

    $first = $this->withToken($writeToken['plain_text_token'])
        ->withHeader('Idempotency-Key', 'ext-vol-create-key-001')
        ->postJson('/api/v1/external/volumes', $payload)
        ->assertStatus(202)
        ->assertJsonMissingPath('data.host_storage_pool_id')
        ->assertJsonMissingPath('data.incus_name');

    $second = $this->withToken($writeToken['plain_text_token'])
        ->withHeader('Idempotency-Key', 'ext-vol-create-key-001')
        ->postJson('/api/v1/external/volumes', $payload)
        ->assertStatus(202);

    expect($first->json('data.id'))->toBe($second->json('data.id'))
        ->and(StorageVolume::query()->count())->toBe(1);
});

test('external volume attach, resize, detach, and delete enforce volumes:write scope', function (): void {
    $host = Host::factory()->create(['driver' => 'fake', 'is_active' => true]);
    $pool = HostStoragePool::query()->where('host_id', $host->id)->firstOrFail();
    $user = User::factory()->create();
    $user->assignRole('customer');
    UserQuota::factory()->create([
        'user_id' => $user->id,
        'max_volumes' => 5,
        'max_volume_storage_gb' => 200,
    ]);

    $vm = VirtualMachine::factory()->create([
        'user_id' => $user->id,
        'host_id' => $host->id,
        'host_storage_pool_id' => $pool->id,
        'instance_type' => 'virtual-machine',
        'status' => Running::class,
    ]);

    $volume = StorageVolume::factory()->create([
        'user_id' => $user->id,
        'host_id' => $host->id,
        'host_storage_pool_id' => $pool->id,
        'content_type' => VolumeContentType::Filesystem,
        'size_gb' => 10,
        'status' => Available::class,
    ]);

    $driver = app(HypervisorManager::class)->driverForHost($host);
    expect($driver)->toBeInstanceOf(FakeHypervisorDriver::class);

    $writeToken = ServiceToken::generate('Write Volumes', [TokenAbility::VolumesWrite->value]);

    // Attach
    $this->withToken($writeToken['plain_text_token'])
        ->postJson("/api/v1/external/volumes/{$volume->id}/attach", [
            'virtual_machine_id' => $vm->id,
            'mount_path' => '/mnt/data',
        ])
        ->assertOk()
        ->assertJsonPath('data.attachment.virtual_machine_id', $vm->id);

    // Resize (filesystem online allowed)
    $this->withToken($writeToken['plain_text_token'])
        ->postJson("/api/v1/external/volumes/{$volume->id}/resize", [
            'size_gb' => 25,
        ])
        ->assertOk();

    // Queue is faked, so simulate async completion before detach & delete
    StorageVolume::query()->whereKey($volume->id)->update(['status' => 'available']);
    $volume->attachment()->update(['status' => 'attached']);

    // Detach
    $this->withToken($writeToken['plain_text_token'])
        ->postJson("/api/v1/external/volumes/{$volume->id}/detach")
        ->assertOk();

    // Delete (simulated detached state)
    $volume->attachment()->delete();
    StorageVolume::query()->whereKey($volume->id)->update(['status' => 'available']);

    $this->withToken($writeToken['plain_text_token'])
        ->deleteJson("/api/v1/external/volumes/{$volume->id}")
        ->assertStatus(202);
});
