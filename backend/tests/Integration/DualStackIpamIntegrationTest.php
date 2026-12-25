<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Actions\Vm\ProvisionInstanceAction;
use App\DTO\Network\ListIpAllocationsFilterDTO;
use App\DTO\Vm\CreateVmDTO;
use App\Enums\IpAllocationStatus;
use App\Models\Host;
use App\Models\Image;
use App\Models\ImageTypeProfile;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\User;
use App\Models\UserQuota;
use App\Models\VirtualMachine;
use App\Queries\Ipam\ListUserAllocationsQuery;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

test('dual-stack provisioning on MySQL 8.4 allocates 4-byte IPv4 and 16-byte IPv6 with shared MAC and passes family consistency check', function (): void {
    skipUnlessRealInfrastructure();

    Queue::fake();
    HypervisorManager::fake(new FakeHypervisorDriver);

    config([
        'app.allow_fake_driver' => true,
        'provisioning.host_cpu_reserve_cores' => 0,
        'provisioning.host_ram_reserve_mb' => 0,
        'provisioning.host_disk_reserve_gb' => 0,
    ]);

    $suffix = uniqid();
    $image = Image::firstOrCreate(
        ['name' => 'ubuntu/24.04'],
        [
            'source' => 'https://images.linuxcontainers.org',
            'protocol' => 'simplestreams',
            'os_type' => 'linux',
            'enabled' => true,
        ]
    );
    $imageWasCreated = $image->wasRecentlyCreated;
    ImageTypeProfile::firstOrCreate(
        ['image_id' => $image->id, 'instance_type' => 'virtual-machine'],
        ImageTypeProfile::factory()->forVirtualMachine(hasAgent: true, hasCloudInit: true)->raw(['image_id' => $image->id]),
    );

    $host = Host::create([
        'name' => 'ds-int-host-'.$suffix,
        'endpoint_url' => 'https://127.0.0.1:8443',
        'driver' => 'fake',
        'status' => 'ok',
        'is_active' => true,
        'total_cpu_cores' => 64,
        'total_ram_mb' => 131072,
        'capacity_source' => 'discovered',
        'capacity_synced_at' => now(),
    ]);
    ensureDefaultPoolId($host);
    $host->images()->syncWithoutDetaching([$image->id]);

    $v4Pool = IpPool::create([
        'host_id' => $host->id,
        'name' => 'DS Int v4 '.$suffix,
        'ip_version' => 4,
        'cidr' => '10.70.0.0/24',
        'first_usable' => '10.70.0.10',
        'last_usable' => '10.70.0.50',
        'gateway' => '10.70.0.1',
        'network_mode' => 'routed',
        'parent_interface' => 'eth0',
        'cooldown_seconds' => 60,
        'active' => true,
        'is_public' => true,
    ]);

    $v6Pool = IpPool::create([
        'host_id' => $host->id,
        'name' => 'DS Int v6 '.$suffix,
        'ip_version' => 6,
        'cidr' => '2001:db8:70::/64',
        'first_usable' => '2001:db8:70::10',
        'last_usable' => '2001:db8:70::ff',
        'gateway' => null,
        'network_mode' => 'routed',
        'parent_interface' => 'eth0',
        'cooldown_seconds' => 60,
        'active' => true,
        'is_public' => true,
    ]);

    $user = User::factory()->create(['status' => 'active']);
    $quota = UserQuota::create([
        'user_id' => $user->id,
        'max_vms' => 5,
        'max_cpu_cores' => 16,
        'max_ram_mb' => 32768,
        'max_storage_gb' => 500,
        'max_ips' => 5,
    ]);

    $vm = null;

    try {
        /** @var ProvisionInstanceAction $service */
        $service = app(ProvisionInstanceAction::class);
        $vm = $service->handle($user, CreateVmDTO::fromArray([
            'name' => 'ds-int-vm-'.$suffix,
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
            'os_image' => 'ubuntu/24.04',
            'instance_type' => 'virtual-machine',
            'host_id' => $host->id,
            'ip_families' => [4, 6],
        ]))->instance;

        $v4Alloc = IpAllocation::query()
            ->where('virtual_machine_id', $vm->id)
            ->where('ip_version', 4)
            ->where('status', IpAllocationStatus::Allocated->value)
            ->first();

        $v6Alloc = IpAllocation::query()
            ->where('virtual_machine_id', $vm->id)
            ->where('ip_version', 6)
            ->where('status', IpAllocationStatus::Allocated->value)
            ->first();

        expect($v4Alloc)->not->toBeNull();
        expect($v6Alloc)->not->toBeNull();
        expect($v4Alloc->pool_id)->toBe($v4Pool->id);
        expect($v6Alloc->pool_id)->toBe($v6Pool->id);
        expect($v4Alloc->mac_address)->not->toBeEmpty();
        expect($v4Alloc->mac_address)->toBe($v6Alloc->mac_address);

        $v4Meta = DB::table('ip_allocations')
            ->where('id', $v4Alloc->id)
            ->selectRaw('LENGTH(address) as byte_len')
            ->first();
        $v6Meta = DB::table('ip_allocations')
            ->where('id', $v6Alloc->id)
            ->selectRaw('LENGTH(address) as byte_len')
            ->first();

        expect((int) $v4Meta->byte_len)->toBe(4);
        expect((int) $v6Meta->byte_len)->toBe(16);

        test()->artisan('ipam:check-family-consistency')
            ->expectsOutputToContain('All IP allocation family values match their parent pools.')
            ->assertExitCode(0);
    } finally {
        IpAllocation::whereIn('pool_id', [$v4Pool->id, $v6Pool->id])->delete();
        if ($vm !== null) {
            $vm->delete();
        }
        $v4Pool->delete();
        $v6Pool->delete();
        $host->images()->detach();
        $host->delete();
        $quota->delete();
        $user->delete();
        if ($imageWasCreated) {
            $image->delete();
        }
        HypervisorManager::resetFake();
    }
})->group('integration');

test('uk_ip_alloc_vm_family allows cooling NULL rows and dual-stack pair while rejecting duplicate VM family on MySQL 8.4', function (): void {
    skipUnlessRealInfrastructure();

    $suffix = uniqid();
    $host = Host::create([
        'name' => 'uk-family-host-'.$suffix,
        'endpoint_url' => 'https://127.0.0.1:8443',
        'driver' => 'fake',
        'is_active' => true,
    ]);
    ensureDefaultPoolId($host);

    $v4Pool = IpPool::create([
        'host_id' => $host->id,
        'name' => 'UK Family v4 '.$suffix,
        'ip_version' => 4,
        'cidr' => '10.71.0.0/24',
        'first_usable' => '10.71.0.1',
        'last_usable' => '10.71.0.200',
        'network_mode' => 'routed',
        'parent_interface' => 'eth0',
        'cooldown_seconds' => 60,
        'active' => true,
        'is_public' => true,
    ]);

    $v6Pool = IpPool::create([
        'host_id' => $host->id,
        'name' => 'UK Family v6 '.$suffix,
        'ip_version' => 6,
        'cidr' => '2001:db8:71::/64',
        'first_usable' => '2001:db8:71::1',
        'last_usable' => '2001:db8:71::ff',
        'network_mode' => 'routed',
        'parent_interface' => 'eth0',
        'cooldown_seconds' => 60,
        'active' => true,
        'is_public' => true,
    ]);

    $user = User::factory()->create();
    $vm = VirtualMachine::create([
        'user_id' => $user->id,
        'host_id' => $host->id,
        'host_storage_pool_id' => ensureDefaultPoolId($host->id),
        'name' => 'uk-family-vm-'.$suffix,
        'incus_project' => 'default',
        'instance_type' => 'virtual-machine',
        'status' => 'running',
        'cpu_cores' => 1,
        'ram_mb' => 1024,
        'disk_gb' => 10,
        'os_image' => 'ubuntu:24.04',
    ]);

    try {
        // Multiple cooling rows (virtual_machine_id = NULL) of the same family in the same pool must be allowed
        foreach (['10.71.0.1', '10.71.0.2'] as $coolingV4) {
            IpAllocation::create([
                'pool_id' => $v4Pool->id,
                'user_id' => $user->id,
                'virtual_machine_id' => null,
                'address' => inet_pton($coolingV4),
                'ip_string' => $coolingV4,
                'ip_version' => 4,
                'status' => IpAllocationStatus::Cooling,
                'allocated_at' => now()->subMinutes(5),
                'released_at' => now()->subSeconds(15),
            ]);
        }

        foreach (['2001:db8:71::1', '2001:db8:71::2'] as $coolingV6) {
            IpAllocation::create([
                'pool_id' => $v6Pool->id,
                'user_id' => $user->id,
                'virtual_machine_id' => null,
                'address' => inet_pton($coolingV6),
                'ip_string' => $coolingV6,
                'ip_version' => 6,
                'status' => IpAllocationStatus::Cooling,
                'allocated_at' => now()->subMinutes(5),
                'released_at' => now()->subSeconds(15),
            ]);
        }

        expect(IpAllocation::where('pool_id', $v4Pool->id)->whereNull('virtual_machine_id')->count())->toBe(2);
        expect(IpAllocation::where('pool_id', $v6Pool->id)->whereNull('virtual_machine_id')->count())->toBe(2);

        // One IPv4 + one IPv6 row for the same VM must be allowed
        IpAllocation::create([
            'pool_id' => $v4Pool->id,
            'user_id' => $user->id,
            'virtual_machine_id' => $vm->id,
            'address' => inet_pton('10.71.0.10'),
            'ip_string' => '10.71.0.10',
            'ip_version' => 4,
            'status' => IpAllocationStatus::Allocated,
            'allocated_at' => now(),
        ]);

        IpAllocation::create([
            'pool_id' => $v6Pool->id,
            'user_id' => $user->id,
            'virtual_machine_id' => $vm->id,
            'address' => inet_pton('2001:db8:71::10'),
            'ip_string' => '2001:db8:71::10',
            'ip_version' => 6,
            'status' => IpAllocationStatus::Allocated,
            'allocated_at' => now(),
        ]);

        // Second IPv4 row for the same VM must be rejected by uk_ip_alloc_vm_family
        $duplicateV4Rejected = false;
        try {
            IpAllocation::create([
                'pool_id' => $v4Pool->id,
                'user_id' => $user->id,
                'virtual_machine_id' => $vm->id,
                'address' => inet_pton('10.71.0.11'),
                'ip_string' => '10.71.0.11',
                'ip_version' => 4,
                'status' => IpAllocationStatus::Allocated,
                'allocated_at' => now(),
            ]);
        } catch (QueryException) {
            $duplicateV4Rejected = true;
        }
        expect($duplicateV4Rejected)->toBeTrue();

        // Second IPv6 row for the same VM must be rejected by uk_ip_alloc_vm_family
        $duplicateV6Rejected = false;
        try {
            IpAllocation::create([
                'pool_id' => $v6Pool->id,
                'user_id' => $user->id,
                'virtual_machine_id' => $vm->id,
                'address' => inet_pton('2001:db8:71::11'),
                'ip_string' => '2001:db8:71::11',
                'ip_version' => 6,
                'status' => IpAllocationStatus::Allocated,
                'allocated_at' => now(),
            ]);
        } catch (QueryException) {
            $duplicateV6Rejected = true;
        }
        expect($duplicateV6Rejected)->toBeTrue();
    } finally {
        IpAllocation::whereIn('pool_id', [$v4Pool->id, $v6Pool->id])->delete();
        $vm->delete();
        $v4Pool->delete();
        $v6Pool->delete();
        $host->delete();
        $user->delete();
    }
})->group('integration');

test('VARBINARY(16) packed-byte ordering and lookup work with mixed 4-byte IPv4 and 16-byte IPv6 rows on MySQL 8.4', function (): void {
    skipUnlessRealInfrastructure();

    $suffix = uniqid();
    $host = Host::create([
        'name' => 'varbinary-order-host-'.$suffix,
        'endpoint_url' => 'https://127.0.0.1:8443',
        'driver' => 'fake',
        'is_active' => true,
    ]);
    ensureDefaultPoolId($host);

    $v4Pool = IpPool::create([
        'host_id' => $host->id,
        'name' => 'Varbinary Order v4 '.$suffix,
        'ip_version' => 4,
        'cidr' => '10.72.0.0/24',
        'first_usable' => '10.72.0.2',
        'last_usable' => '10.72.0.200',
        'network_mode' => 'routed',
        'parent_interface' => 'eth0',
        'cooldown_seconds' => 60,
        'active' => true,
        'is_public' => true,
    ]);

    $v6Pool = IpPool::create([
        'host_id' => $host->id,
        'name' => 'Varbinary Order v6 '.$suffix,
        'ip_version' => 6,
        'cidr' => '2001:db8::/64',
        'first_usable' => '2001:db8::1',
        'last_usable' => '2001:db8::ffff',
        'network_mode' => 'routed',
        'parent_interface' => 'eth0',
        'cooldown_seconds' => 60,
        'active' => true,
        'is_public' => true,
    ]);

    $user = User::factory()->create();

    try {
        foreach ([
            [$v4Pool->id, 4, '10.72.0.100'],
            [$v6Pool->id, 6, '2001:db8::100'],
            [$v4Pool->id, 4, '10.72.0.9'],
            [$v6Pool->id, 6, '2001:db8::a'],
            [$v4Pool->id, 4, '10.72.0.10'],
            [$v6Pool->id, 6, '2001:db8::10'],
            [$v4Pool->id, 4, '10.72.0.2'],
            [$v6Pool->id, 6, '2001:db8::9'],
        ] as [$poolId, $version, $ip]) {
            $packed = inet_pton($ip);
            expect($packed)->not->toBeFalse();

            IpAllocation::create([
                'pool_id' => $poolId,
                'user_id' => $user->id,
                'address' => $packed,
                'ip_string' => $ip,
                'ip_version' => $version,
                'status' => IpAllocationStatus::Allocated,
                'allocated_at' => now(),
            ]);
        }

        // Verify raw byte lengths on MySQL 8.4 (4 bytes for IPv4, 16 bytes for IPv6)
        $byteLengths = DB::table('ip_allocations')
            ->whereIn('pool_id', [$v4Pool->id, $v6Pool->id])
            ->selectRaw('ip_version, MIN(LENGTH(address)) as min_len, MAX(LENGTH(address)) as max_len')
            ->groupBy('ip_version')
            ->orderBy('ip_version')
            ->get()
            ->keyBy('ip_version');

        expect((int) $byteLengths[4]->min_len)->toBe(4);
        expect((int) $byteLengths[4]->max_len)->toBe(4);
        expect((int) $byteLengths[6]->min_len)->toBe(16);
        expect((int) $byteLengths[6]->max_len)->toBe(16);

        // Verify packed-byte ordering directly on MySQL across mixed rows and within IPv6 pool
        $orderedMixed = DB::table('ip_allocations')
            ->whereIn('pool_id', [$v4Pool->id, $v6Pool->id])
            ->orderBy('address')
            ->pluck('ip_string')
            ->all();

        expect($orderedMixed)->toBe([
            '10.72.0.2',
            '10.72.0.9',
            '10.72.0.10',
            '10.72.0.100',
            '2001:db8::9',
            '2001:db8::a',
            '2001:db8::10',
            '2001:db8::100',
        ]);

        // Verify binary lookup on VARBINARY(16) for both 4-byte and 16-byte rows
        expect(
            DB::table('ip_allocations')
                ->whereIn('pool_id', [$v4Pool->id, $v6Pool->id])
                ->where('address', inet_pton('10.72.0.10'))
                ->value('ip_string')
        )->toBe('10.72.0.10');

        expect(
            DB::table('ip_allocations')
                ->whereIn('pool_id', [$v4Pool->id, $v6Pool->id])
                ->where('address', inet_pton('2001:db8::a'))
                ->value('ip_string')
        )->toBe('2001:db8::a');

        /** @var ListUserAllocationsQuery $listAllocations */
        $listAllocations = app(ListUserAllocationsQuery::class);

        expect($listAllocations->get($user, new ListIpAllocationsFilterDTO)->pluck('ip_string')->all())->toBe([
            '10.72.0.2',
            '10.72.0.9',
            '10.72.0.10',
            '10.72.0.100',
            '2001:db8::9',
            '2001:db8::a',
            '2001:db8::10',
            '2001:db8::100',
        ]);

        expect($listAllocations->get($user, new ListIpAllocationsFilterDTO(ipVersion: 6))->pluck('ip_string')->all())->toBe([
            '2001:db8::9',
            '2001:db8::a',
            '2001:db8::10',
            '2001:db8::100',
        ]);
    } finally {
        IpAllocation::whereIn('pool_id', [$v4Pool->id, $v6Pool->id])->delete();
        $v4Pool->delete();
        $v6Pool->delete();
        $host->delete();
        $user->delete();
    }
})->group('integration');
