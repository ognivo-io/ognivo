<?php

declare(strict_types=1);

use App\Actions\Ipam\UpdatePoolAction;
use App\DTO\Network\CreateIpPoolDTO;
use App\DTO\Network\UpdateIpPoolDTO;
use App\DTO\Vm\CreateVmDTO;
use App\Enums\Image\OsType;
use App\Enums\Network\NetworkMode;
use App\Enums\Vm\InstanceType;
use App\Models\Host;
use App\Models\Image;
use App\Models\IpPool;
use App\Models\User;
use App\Models\VpsPlan;
use App\Services\Vps\VpsPlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

test('characterization: CreateIpPoolDTO::fromArray preserves defaults and Cast coercions', function (): void {
    $dto = CreateIpPoolDTO::fromArray([
        'name' => 'Pool A',
        'subnet' => '192.0.2.0/24',
    ]);

    expect($dto->name)->toBe('Pool A')
        ->and($dto->cidr)->toBe('192.0.2.0/24')
        ->and($dto->subnet)->toBe('192.0.2.0/24')
        ->and($dto->hostId)->toBe(1)
        ->and($dto->ipVersion)->toBe(4)
        ->and($dto->networkMode)->toBe(NetworkMode::Routed)
        ->and($dto->parentInterface)->toBe('')
        ->and($dto->cooldownSeconds)->toBe(300)
        ->and($dto->isPublic)->toBeTrue()
        ->and($dto->active)->toBeTrue()
        ->and($dto->gateway)->toBeNull();
});

test('characterization: CreateVmDTO::fromArray preserves defaults and Cast coercions', function (): void {
    $defaults = CreateVmDTO::fromArray(['name' => 'vm-default']);

    expect($defaults->name)->toBe('vm-default')
        ->and($defaults->hostId)->toBeNull()
        ->and($defaults->instanceType)->toBeNull()
        ->and($defaults->passwordMode)->toBe('generate')
        ->and($defaults->password)->toBeNull()
        ->and($defaults->ipFamilies)->toBeNull()
        ->and($defaults->sshKeyIds)->toBe([]);

    $coerced = CreateVmDTO::fromArray([
        'name' => 'vm-coerced',
        'cpu_cores' => '2',
        'ram_mb' => '2048',
        'disk_gb' => '20',
        'os_image' => 'ubuntu-24.04',
        'instance_type' => 'virtual-machine',
        'host_id' => '3',
        'ip_families' => ['4', 6],
        'ssh_key_ids' => ['5', 5, '9'],
        'password_mode' => 'manual',
        'password' => 'secret-pass',
    ]);

    expect($coerced->cpuCores)->toBe(2)
        ->and($coerced->ramMb)->toBe(2048)
        ->and($coerced->diskGb)->toBe(20)
        ->and($coerced->instanceType)->toBe(InstanceType::VirtualMachine)
        ->and($coerced->hostId)->toBe(3)
        ->and($coerced->ipFamilies)->toBe([4, 6])
        ->and($coerced->sshKeyIds)->toBe([5, 9])
        ->and($coerced->passwordMode)->toBe('manual')
        ->and($coerced->password)->toBe('secret-pass');
});

test('characterization: UpdatePoolAction distinguishes absent fields from explicit null', function (): void {
    $host = Host::factory()->create();
    $pool = IpPool::factory()->create([
        'host_id' => $host->id,
        'name' => 'Original Pool',
        'cidr' => '192.0.2.0/24',
        'first_usable' => '192.0.2.2',
        'last_usable' => '192.0.2.254',
        'gateway' => '192.0.2.1',
        'network_mode' => NetworkMode::Routed,
        'description' => 'Initial description',
        'excluded_ips' => ['192.0.2.10'],
    ]);

    /** @var UpdatePoolAction $updatePool */
    $updatePool = app(UpdatePoolAction::class);

    $afterAbsentUpdate = $updatePool->handle($pool, UpdateIpPoolDTO::fromArray(['name' => 'Renamed Pool']));

    expect($afterAbsentUpdate->name)->toBe('Renamed Pool')
        ->and($afterAbsentUpdate->gateway)->toBe('192.0.2.1')
        ->and($afterAbsentUpdate->description)->toBe('Initial description')
        ->and($afterAbsentUpdate->excluded_ips)->toBe(['192.0.2.10']);

    $afterNullUpdate = $updatePool->handle($afterAbsentUpdate, UpdateIpPoolDTO::fromArray([
        'gateway' => null,
        'description' => null,
        'excluded_ips' => [],
    ]));

    expect($afterNullUpdate->gateway)->toBeNull()
        ->and($afterNullUpdate->description)->toBeNull()
        ->and($afterNullUpdate->excluded_ips)->toBe([]);
});

test('characterization: VpsPlanService::updateMetadata distinguishes absent fields from explicit null', function (): void {
    $actor = User::factory()->create();
    $plan = VpsPlan::factory()->create([
        'name' => 'Starter',
        'slug' => 'starter',
        'description' => 'Initial plan description',
        'sort_order' => 10,
    ]);

    /** @var VpsPlanService $service */
    $service = app(VpsPlanService::class);

    $afterAbsent = $service->updateMetadata($plan, ['name' => 'Starter Pro'], $actor);

    expect($afterAbsent->name)->toBe('Starter Pro')
        ->and($afterAbsent->slug)->toBe('starter')
        ->and($afterAbsent->description)->toBe('Initial plan description')
        ->and($afterAbsent->sort_order)->toBe(10);

    $afterNull = $service->updateMetadata($afterAbsent, ['description' => null], $actor);

    expect($afterNull->name)->toBe('Starter Pro')
        ->and($afterNull->description)->toBeNull()
        ->and($afterNull->sort_order)->toBe(10);
});

test('characterization: admin image update preserves absent fields and applies present fields', function (): void {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $image = Image::factory()->create([
        'name' => 'ubuntu/24.04-dto-char',
        'alias' => 'Ubuntu 24.04 DTO Char',
        'source' => 'https://images.linuxcontainers.org',
        'protocol' => 'simplestreams',
        'os_type' => OsType::Linux,
        'enabled' => true,
    ]);

    $this->actingAs($admin, 'sanctum')
        ->putJson("/api/v1/admin/images/{$image->id}", [
            'alias' => 'Ubuntu Noble',
        ])
        ->assertOk()
        ->assertJsonPath('image.alias', 'Ubuntu Noble')
        ->assertJsonPath('image.enabled', true);

    $this->actingAs($admin, 'sanctum')
        ->putJson("/api/v1/admin/images/{$image->id}", [
            'enabled' => false,
        ])
        ->assertOk()
        ->assertJsonPath('image.alias', 'Ubuntu Noble')
        ->assertJsonPath('image.enabled', false);

    $this->actingAs($admin, 'sanctum')
        ->putJson("/api/v1/admin/images/{$image->id}", [
            'name' => 'ubuntu/24.04-dto-char',
            'protocol' => null,
            'os_type' => null,
            'skip_remote_validation' => true,
        ])
        ->assertOk()
        ->assertJsonPath('image.protocol', '')
        ->assertJsonPath('image.os_type', OsType::Other->value);
});
