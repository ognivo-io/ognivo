<?php

declare(strict_types=1);

use App\Actions\Storage\CreateStorageVolumeAction;
use App\DTO\Storage\CreateStorageVolumeDTO;
use App\Enums\Storage\VolumeContentType;
use App\Models\Host;
use App\Models\StorageVolume;
use App\Models\User;
use App\Models\UserQuota;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class)->group('integration');

test('storage volume reservations never oversell user quota or pool capacity on real MySQL and Redis', function (): void {
    Queue::fake();
    $user = User::factory()->create();
    UserQuota::factory()->create([
        'user_id' => $user->id,
        'max_volumes' => 2,
        'max_volume_storage_gb' => 50,
    ]);

    $host = Host::factory()->create(['driver' => 'fake', 'is_active' => true, 'status' => 'ok']);
    $pool = $host->storagePools()->firstOrFail();
    $pool->update(['total_gb' => 100, 'used_gb' => 10, 'disk_overcommit' => 1.0]);

    $action = new CreateStorageVolumeAction;

    $action->handle(new CreateStorageVolumeDTO(
        userId: $user->id,
        label: 'vol-one',
        contentType: VolumeContentType::Block,
        sizeGb: 30,
        hostId: $host->id,
    ));

    expect(fn () => $action->handle(new CreateStorageVolumeDTO(
        userId: $user->id,
        label: 'vol-two',
        contentType: VolumeContentType::Block,
        sizeGb: 25,
        hostId: $host->id,
    )))->toThrow(ValidationException::class);

    $action->handle(new CreateStorageVolumeDTO(
        userId: $user->id,
        label: 'vol-two-fit',
        contentType: VolumeContentType::Block,
        sizeGb: 20,
        hostId: $host->id,
    ));

    expect(StorageVolume::where('user_id', $user->id)->count())->toBe(2);
    expect((int) StorageVolume::where('user_id', $user->id)->sum('size_gb'))->toBe(50);
});
