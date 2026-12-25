<?php

declare(strict_types=1);

use App\Enums\Storage\StorageDriver;
use App\Enums\Storage\StoragePoolStatus;
use App\Services\Hypervisor\IncusStorageClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

it('filters driver_config strictly to the allowlist and strips secrets', function (): void {
    $filtered = IncusStorageClient::filterDriverConfig([
        'zfs.pool_name' => 'tank/incus',
        'lvm.vg_name' => 'vg0',
        'source' => 'https://user:secret@example.com/pool?token=abc#frag',
        'volume.zfs.remove_snapshots' => 'true',
        'volume.zfs.use_refquota' => 'true',
        'truenas.api_key' => 'super-secret-api-key',
        'ceph.user.name' => 'admin',
        'empty' => '   ',
    ]);

    expect($filtered)->toBe([
        'zfs.pool_name' => 'tank/incus',
        'lvm.vg_name' => 'vg0',
        'source' => 'https://example.com/pool',
        'volume.zfs.remove_snapshots' => 'true',
        'volume.zfs.use_refquota' => 'true',
    ]);
    expect($filtered)->not->toHaveKey('truenas.api_key');
    expect($filtered)->not->toHaveKey('ceph.user.name');
});

it('discovers pools with mapped statuses, allowlisted config, and physical resources', function (): void {
    $gib = 1024 * 1024 * 1024;

    Http::fake([
        'https://node.test/1.0/storage-pools?recursion=1' => Http::response([
            'metadata' => [
                [
                    'name' => 'default',
                    'driver' => 'zfs',
                    'status' => 'Created',
                    'config' => [
                        'zfs.pool_name' => 'tank/incus',
                        'truenas.api_key' => 'MUST_NOT_LEAK',
                    ],
                ],
                [
                    'name' => 'pending-pool',
                    'driver' => 'lvm',
                    'status' => 'Pending',
                    'config' => ['lvm.vg_name' => 'vg1'],
                ],
                [
                    'name' => 'broken-pool',
                    'driver' => 'mystery',
                    'status' => 'Errored',
                    'config' => [],
                ],
            ],
        ], 200),
        'https://node.test/1.0/storage-pools/default/resources' => Http::response([
            'metadata' => [
                'space' => [
                    'total' => 500 * $gib,
                    'used' => (int) (10.5 * $gib),
                ],
            ],
        ], 200),
    ]);

    $client = Http::baseUrl('https://node.test');
    $pools = (new IncusStorageClient)->discoverPools($client);

    expect($pools)->toHaveCount(3);

    expect($pools[0]->name)->toBe('default');
    expect($pools[0]->driver)->toBe(StorageDriver::Zfs);
    expect($pools[0]->status)->toBe(StoragePoolStatus::Created);
    expect($pools[0]->driverConfig)->toBe(['zfs.pool_name' => 'tank/incus']);
    expect($pools[0]->totalGb)->toBe(500);
    expect($pools[0]->usedGb)->toBe(11);

    expect($pools[1]->status)->toBe(StoragePoolStatus::Pending);
    expect($pools[1]->totalGb)->toBe(0);

    expect($pools[2]->driver)->toBe(StorageDriver::Unknown);
    expect($pools[2]->status)->toBe(StoragePoolStatus::Error);
});

it('throws when storage pool discovery fails instead of returning an empty list', function (): void {
    Http::fake([
        'https://node.test/1.0/storage-pools?recursion=1' => Http::response(['error' => 'boom'], 500),
    ]);

    $client = Http::baseUrl('https://node.test');

    expect(fn () => (new IncusStorageClient)->discoverPools($client))
        ->toThrow(RuntimeException::class);
});

it('parses instance storage layout from local and expanded devices', function (): void {
    $layout = IncusStorageClient::parseInstanceStorageLayout([
        'devices' => [
            'vol-12' => [
                'type' => 'disk',
                'pool' => 'lvm-fast',
                'source' => 'vol-abc',
                'path' => '/mnt/data',
                'readonly' => 'true',
            ],
            'eth0' => [
                'type' => 'nic',
                'network' => 'incusbr0',
            ],
        ],
        'expanded_devices' => [
            'root' => [
                'type' => 'disk',
                'pool' => 'default',
                'path' => '/',
                'size' => '40GiB',
            ],
        ],
    ]);

    expect($layout->rootPool)->toBe('default');
    expect($layout->rootSizeGb)->toBe(40);
    expect($layout->attachedVolumes)->toHaveCount(1);
    expect($layout->attachedVolumes[0]->deviceName)->toBe('vol-12');
    expect($layout->attachedVolumes[0]->pool)->toBe('lvm-fast');
    expect($layout->attachedVolumes[0]->source)->toBe('vol-abc');
    expect($layout->attachedVolumes[0]->path)->toBe('/mnt/data');
    expect($layout->attachedVolumes[0]->readonly)->toBeTrue();
});
