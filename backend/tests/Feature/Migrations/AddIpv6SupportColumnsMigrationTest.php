<?php

declare(strict_types=1);

use App\Models\Host;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function createMigrationFixtures(): array
{
    $userId = User::factory()->create()->id;
    $hostId = Host::factory()->create()->id;

    $ipv4PoolId = DB::table('ip_pools')->insertGetId([
        'host_id' => $hostId,
        'name' => 'IPv4 Pool',
        'cidr' => '198.51.100.0/24',
        'first_usable' => '198.51.100.2',
        'last_usable' => '198.51.100.254',
        'network_mode' => 'routed',
        'parent_interface' => 'eth0',
        'ip_version' => 4,
        'cooldown_seconds' => 300,
        'is_public' => true,
        'active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $ipv6PoolId = DB::table('ip_pools')->insertGetId([
        'host_id' => $hostId,
        'name' => 'IPv6 Pool',
        'cidr' => '2001:db8:100::/64',
        'first_usable' => '2001:db8:100::2',
        'last_usable' => '2001:db8:100::ff',
        'network_mode' => 'routed',
        'parent_interface' => 'eth0',
        'ip_version' => 6,
        'cooldown_seconds' => 300,
        'is_public' => true,
        'active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $vmId = DB::table('virtual_machines')->insertGetId([
        'user_id' => $userId,
        'host_id' => $hostId,
        'host_storage_pool_id' => ensureDefaultPoolId($hostId),
        'name' => 'mig-vm-'.uniqid('', true),
        'incus_project' => 'default',
        'instance_type' => 'virtual-machine',
        'status' => 'running',
        'cpu_cores' => 2,
        'ram_mb' => 2048,
        'disk_gb' => 20,
        'os_image' => 'ubuntu:24.04',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return [
        'userId' => $userId,
        'hostId' => $hostId,
        'ipv4PoolId' => $ipv4PoolId,
        'ipv6PoolId' => $ipv6PoolId,
        'vmId' => $vmId,
    ];
}

it('backfills ip_allocations.ip_version from ip_pools.ip_version on migration up', function (): void {
    $migration = require database_path('migrations/2026_12_04_000001_add_ipv6_support_columns.php');
    $migration->down();

    expect(Schema::hasColumn('ip_allocations', 'ip_version'))->toBeFalse();

    $fixtures = createMigrationFixtures();

    $v4AllocId = DB::table('ip_allocations')->insertGetId([
        'pool_id' => $fixtures['ipv4PoolId'],
        'address' => inet_pton('198.51.100.10'),
        'ip_string' => '198.51.100.10',
        'virtual_machine_id' => $fixtures['vmId'],
        'user_id' => $fixtures['userId'],
        'mac_address' => '02:54:00:00:00:10',
        'status' => 'allocated',
        'allocated_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $v6AllocId = DB::table('ip_allocations')->insertGetId([
        'pool_id' => $fixtures['ipv6PoolId'],
        'address' => inet_pton('2001:db8:100::10'),
        'ip_string' => '2001:db8:100::10',
        'virtual_machine_id' => $fixtures['vmId'],
        'user_id' => $fixtures['userId'],
        'mac_address' => '02:54:00:00:00:10',
        'status' => 'allocated',
        'allocated_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $migration->up();

    expect(Schema::hasColumn('ip_allocations', 'ip_version'))->toBeTrue()
        ->and(Schema::hasColumn('virtual_machines', 'ipv6_network_status'))->toBeTrue()
        ->and(Schema::hasColumn('virtual_machines', 'ipv6_network_wait_started_at'))->toBeTrue()
        ->and((int) DB::table('ip_allocations')->where('id', $v4AllocId)->value('ip_version'))->toBe(4)
        ->and((int) DB::table('ip_allocations')->where('id', $v6AllocId)->value('ip_version'))->toBe(6);

    $vmRow = DB::table('virtual_machines')->where('id', $fixtures['vmId'])->first();
    expect($vmRow)->not->toBeNull()
        ->and($vmRow->ipv6_network_status)->toBeNull()
        ->and($vmRow->ipv6_network_wait_started_at)->toBeNull();
});

it('throws RuntimeException listing offending virtual_machine_id when duplicate same-family rows exist', function (): void {
    $migration = require database_path('migrations/2026_12_04_000001_add_ipv6_support_columns.php');
    $migration->down();

    $fixtures = createMigrationFixtures();

    DB::table('ip_allocations')->insert([
        [
            'pool_id' => $fixtures['ipv6PoolId'],
            'address' => inet_pton('2001:db8:100::11'),
            'ip_string' => '2001:db8:100::11',
            'virtual_machine_id' => $fixtures['vmId'],
            'user_id' => $fixtures['userId'],
            'mac_address' => '02:54:00:00:00:11',
            'status' => 'allocated',
            'allocated_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'pool_id' => $fixtures['ipv6PoolId'],
            'address' => inet_pton('2001:db8:100::12'),
            'ip_string' => '2001:db8:100::12',
            'virtual_machine_id' => $fixtures['vmId'],
            'user_id' => $fixtures['userId'],
            'mac_address' => '02:54:00:00:00:11',
            'status' => 'allocated',
            'allocated_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);

    expect(fn () => $migration->up())
        ->toThrow(RuntimeException::class, (string) $fixtures['vmId']);
});

it('enforces uk_ip_alloc_vm_family while allowing dual-stack and multiple cooling rows', function (): void {
    $fixtures = createMigrationFixtures();

    // Dual-stack: one IPv4 + one IPv6 for the same VM succeeds
    DB::table('ip_allocations')->insert([
        [
            'pool_id' => $fixtures['ipv4PoolId'],
            'address' => inet_pton('198.51.100.20'),
            'ip_string' => '198.51.100.20',
            'ip_version' => 4,
            'virtual_machine_id' => $fixtures['vmId'],
            'user_id' => $fixtures['userId'],
            'mac_address' => '02:54:00:00:00:20',
            'status' => 'allocated',
            'allocated_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'pool_id' => $fixtures['ipv6PoolId'],
            'address' => inet_pton('2001:db8:100::20'),
            'ip_string' => '2001:db8:100::20',
            'ip_version' => 6,
            'virtual_machine_id' => $fixtures['vmId'],
            'user_id' => $fixtures['userId'],
            'mac_address' => '02:54:00:00:00:20',
            'status' => 'allocated',
            'allocated_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);

    // Multiple cooling rows (virtual_machine_id = null) of the same family succeed
    DB::table('ip_allocations')->insert([
        [
            'pool_id' => $fixtures['ipv4PoolId'],
            'address' => inet_pton('198.51.100.21'),
            'ip_string' => '198.51.100.21',
            'ip_version' => 4,
            'virtual_machine_id' => null,
            'user_id' => $fixtures['userId'],
            'mac_address' => null,
            'status' => 'cooling',
            'allocated_at' => now()->subMinutes(5),
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'pool_id' => $fixtures['ipv4PoolId'],
            'address' => inet_pton('198.51.100.22'),
            'ip_string' => '198.51.100.22',
            'ip_version' => 4,
            'virtual_machine_id' => null,
            'user_id' => $fixtures['userId'],
            'mac_address' => null,
            'status' => 'cooling',
            'allocated_at' => now()->subMinutes(5),
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'pool_id' => $fixtures['ipv6PoolId'],
            'address' => inet_pton('2001:db8:100::21'),
            'ip_string' => '2001:db8:100::21',
            'ip_version' => 6,
            'virtual_machine_id' => null,
            'user_id' => $fixtures['userId'],
            'mac_address' => null,
            'status' => 'cooling',
            'allocated_at' => now()->subMinutes(5),
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'pool_id' => $fixtures['ipv6PoolId'],
            'address' => inet_pton('2001:db8:100::22'),
            'ip_string' => '2001:db8:100::22',
            'ip_version' => 6,
            'virtual_machine_id' => null,
            'user_id' => $fixtures['userId'],
            'mac_address' => null,
            'status' => 'cooling',
            'allocated_at' => now()->subMinutes(5),
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);

    // Second row of same family for same VM is rejected
    expect(fn () => DB::table('ip_allocations')->insert([
        'pool_id' => $fixtures['ipv4PoolId'],
        'address' => inet_pton('198.51.100.23'),
        'ip_string' => '198.51.100.23',
        'ip_version' => 4,
        'virtual_machine_id' => $fixtures['vmId'],
        'user_id' => $fixtures['userId'],
        'mac_address' => '02:54:00:00:00:20',
        'status' => 'allocated',
        'allocated_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);

    expect(fn () => DB::table('ip_allocations')->insert([
        'pool_id' => $fixtures['ipv6PoolId'],
        'address' => inet_pton('2001:db8:100::23'),
        'ip_string' => '2001:db8:100::23',
        'ip_version' => 6,
        'virtual_machine_id' => $fixtures['vmId'],
        'user_id' => $fixtures['userId'],
        'mac_address' => '02:54:00:00:00:20',
        'status' => 'allocated',
        'allocated_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('rolls back cleanly with down() and can re-run up()', function (): void {
    $migration = require database_path('migrations/2026_12_04_000001_add_ipv6_support_columns.php');

    expect(Schema::hasColumn('ip_allocations', 'ip_version'))->toBeTrue()
        ->and(Schema::hasIndex('ip_allocations', 'idx_ip_alloc_vm_family'))->toBeTrue()
        ->and(Schema::hasIndex('ip_allocations', 'uk_ip_alloc_vm_family'))->toBeTrue()
        ->and(Schema::hasColumn('virtual_machines', 'ipv6_network_status'))->toBeTrue()
        ->and(Schema::hasColumn('virtual_machines', 'ipv6_network_wait_started_at'))->toBeTrue();

    $migration->down();

    expect(Schema::hasColumn('ip_allocations', 'ip_version'))->toBeFalse()
        ->and(Schema::hasIndex('ip_allocations', 'idx_ip_alloc_vm_family'))->toBeFalse()
        ->and(Schema::hasIndex('ip_allocations', 'uk_ip_alloc_vm_family'))->toBeFalse()
        ->and(Schema::hasColumn('virtual_machines', 'ipv6_network_status'))->toBeFalse()
        ->and(Schema::hasColumn('virtual_machines', 'ipv6_network_wait_started_at'))->toBeFalse();

    $migration->up();

    expect(Schema::hasColumn('ip_allocations', 'ip_version'))->toBeTrue()
        ->and(Schema::hasIndex('ip_allocations', 'idx_ip_alloc_vm_family'))->toBeTrue()
        ->and(Schema::hasIndex('ip_allocations', 'uk_ip_alloc_vm_family'))->toBeTrue()
        ->and(Schema::hasColumn('virtual_machines', 'ipv6_network_status'))->toBeTrue()
        ->and(Schema::hasColumn('virtual_machines', 'ipv6_network_wait_started_at'))->toBeTrue();
});
