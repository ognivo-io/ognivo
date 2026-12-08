<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Actions\Vm\ProvisionInstanceAction;
use App\DTO\Vm\CreateVmDTO;
use App\Enums\Hypervisor\CapacitySource;
use App\Enums\Vm\InstanceType;
use App\Jobs\ProvisionVmJob;
use App\Models\Host;
use App\Models\Image;
use App\Models\ImageTypeProfile;
use App\Models\IpPool;
use App\Models\User;
use App\Models\UserQuota;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

test('provisioning acquires user quota lock and executes FOR UPDATE locks in canonical order before afterCommit dispatch', function (): void {
    skipUnlessRealInfrastructure();

    config([
        'provisioning.host_cpu_reserve_cores' => 0,
        'provisioning.host_ram_reserve_mb' => 0,
        'provisioning.host_disk_reserve_gb' => 0,
    ]);

    $image = Image::firstOrCreate(
        ['name' => 'ubuntu:24.04'],
        [
            'source' => 'images:ubuntu/24.04',
            'enabled' => true,
        ]
    );
    ImageTypeProfile::firstOrCreate(
        ['image_id' => $image->id, 'instance_type' => InstanceType::VirtualMachine],
        ImageTypeProfile::factory()->forVirtualMachine(hasAgent: true, hasCloudInit: true)->raw(['image_id' => $image->id]),
    );

    $host = Host::create([
        'name' => 'lock-order-host-'.uniqid(),
        'endpoint_url' => 'https://10.97.'.rand(1, 200).'.1:8443',
        'driver' => 'fake',
        'status' => 'ok',
        'is_active' => true,
        'total_cpu_cores' => 16,
        'total_ram_mb' => 32768,
        'total_storage_gb' => 500,
        'capacity_source' => CapacitySource::Discovered,
        'capacity_synced_at' => now(),
    ]);

    IpPool::create([
        'host_id' => $host->id,
        'name' => 'Lock Order Pool '.uniqid(),
        'cidr' => '10.87.'.rand(1, 200).'.0/24',
        'first_usable' => '10.87.1.10',
        'last_usable' => '10.87.1.50',
        'network_mode' => 'routed',
        'parent_interface' => 'eth0',
        'active' => true,
        'is_public' => true,
    ]);

    $user = User::factory()->create();
    UserQuota::create([
        'user_id' => $user->id,
        'max_vms' => 5,
        'max_cpu_cores' => 16,
        'max_ram_mb' => 32768,
        'max_storage_gb' => 500,
        'max_ips' => 5,
    ]);

    Queue::fake();

    /** @var list<string> $forUpdateTables */
    $forUpdateTables = [];
    DB::listen(static function ($query) use (&$forUpdateTables): void {
        $sql = strtolower($query->sql);
        if (! str_contains($sql, 'for update')) {
            return;
        }

        foreach (['user_quotas', 'hosts', 'virtual_machines', 'ip_pools', 'ip_allocations'] as $table) {
            if (str_contains($sql, "`{$table}`") || str_contains($sql, " {$table} ")) {
                $forUpdateTables[] = $table;
            }
        }
    });

    $result = app(ProvisionInstanceAction::class)->handle($user, CreateVmDTO::fromArray([
        'name' => 'lock-order-vm-'.uniqid(),
        'cpu_cores' => 2,
        'ram_mb' => 2048,
        'disk_gb' => 20,
        'os_image' => 'ubuntu:24.04',
        'instance_type' => InstanceType::VirtualMachine->value,
        'host_id' => $host->id,
    ]));

    expect($result->instance->id)->not->toBeNull();
    Queue::assertPushed(ProvisionVmJob::class, 1);

    // Canonical FOR UPDATE order: user_quotas -> hosts -> virtual_machines -> ip_pools -> ip_allocations
    $deduped = [];
    foreach ($forUpdateTables as $table) {
        if ($deduped === [] || $deduped[count($deduped) - 1] !== $table) {
            $deduped[] = $table;
        }
    }

    expect($deduped)->toBe([
        'user_quotas',
        'hosts',
        'virtual_machines',
        'ip_pools',
    ]);

    // Verify Redis user_quota_lock:{id} is actually contended when already held
    $lock = Cache::lock("user_quota_lock:{$user->id}", 10);
    expect($lock->get())->toBeTrue();

    try {
        expect(fn () => app(ProvisionInstanceAction::class)->handle($user, CreateVmDTO::fromArray([
            'name' => 'lock-order-vm-2-'.uniqid(),
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu:24.04',
            'instance_type' => InstanceType::VirtualMachine->value,
            'host_id' => $host->id,
        ])))->toThrow(ValidationException::class);
    } finally {
        $lock->release();
    }
})->group('integration');
