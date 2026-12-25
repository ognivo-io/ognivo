<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Actions\Ipam\AllocateIpAction;
use App\Enums\IpAllocationStatus;
use App\Enums\NetworkStatus;
use App\Models\Host;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Queries\Ipam\GetPoolUtilizationQuery;
use App\Support\Network\NetworkConstants;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class IpManagementUtilizationTest extends TestCase
{
    use RefreshDatabase;

    private GetPoolUtilizationQuery $utilizationQuery;

    private Host $host;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->utilizationQuery = app(GetPoolUtilizationQuery::class);

        $this->host = Host::create([
            'name' => 'ipv6-util-host',
            'endpoint_url' => 'https://127.0.0.1:8443',
            'driver' => 'fake',
            'is_active' => true,
            'total_cpu_cores' => 32,
            'total_ram_mb' => 65536,
        ]);

        $this->user = User::factory()->create();
    }

    public function test_utilization_for_slash48_slash64_slash127_slash128_and_ipv4_slash24(): void
    {
        $pool48 = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'Pool /48',
            'ip_version' => 6,
            'cidr' => '2001:db8:1::/48',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
        ]);

        $pool64 = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'Pool /64',
            'ip_version' => 6,
            'cidr' => '2001:db8:2::/64',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
        ]);

        $pool127 = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'Pool /127',
            'ip_version' => 6,
            'cidr' => '2001:db8:3::/127',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
        ]);

        $pool128 = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'Pool /128',
            'ip_version' => 6,
            'cidr' => '2001:db8:4::1/128',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
        ]);

        $pool24 = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'Pool IPv4 /24',
            'ip_version' => 4,
            'cidr' => '192.0.2.0/24',
            'gateway' => '192.0.2.1',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
        ]);

        $util48 = $this->utilizationQuery->forPool($pool48);
        $this->assertSame(NetworkConstants::JS_SAFE_MAX_INT, $util48['total']);
        $this->assertSame(NetworkConstants::JS_SAFE_MAX_INT, $util48['free']);
        $this->assertTrue($util48['capped']);
        $this->assertTrue($util48['has_free']);
        $this->assertSame(0.0, $util48['percent']);

        $util64 = $this->utilizationQuery->forPool($pool64);
        $this->assertSame(NetworkConstants::JS_SAFE_MAX_INT, $util64['total']);
        $this->assertSame(NetworkConstants::JS_SAFE_MAX_INT, $util64['free']);
        $this->assertTrue($util64['capped']);
        $this->assertTrue($util64['has_free']);

        $util127Before = $this->utilizationQuery->forPool($pool127);
        $this->assertSame([
            'total' => 2,
            'allocated' => 0,
            'cooling' => 0,
            'free' => 2,
            'percent' => 0.0,
            'has_free' => true,
            'capped' => false,
        ], $util127Before);

        $util128Before = $this->utilizationQuery->forPool($pool128);
        $this->assertSame([
            'total' => 1,
            'allocated' => 0,
            'cooling' => 0,
            'free' => 1,
            'percent' => 0.0,
            'has_free' => true,
            'capped' => false,
        ], $util128Before);

        $vm128 = VirtualMachine::create([
            'user_id' => $this->user->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'vm-128-util',
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => 'provisioning',
            'network_status' => NetworkStatus::Unassigned,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu/24.04',
        ]);
        app(AllocateIpAction::class)->handle($pool128, $vm128, $this->user);

        $util128After = $this->utilizationQuery->forPool($pool128);
        $this->assertSame([
            'total' => 1,
            'allocated' => 1,
            'cooling' => 0,
            'free' => 0,
            'percent' => 100.0,
            'has_free' => false,
            'capped' => false,
        ], $util128After);

        // IPv4 /24: default usable 1..254 = 254, gateway .1 excluded => 253
        $util24 = $this->utilizationQuery->forPool($pool24);
        $this->assertSame([
            'total' => 253,
            'allocated' => 0,
            'cooling' => 0,
            'free' => 253,
            'percent' => 0.0,
            'has_free' => true,
            'capped' => false,
        ], $util24);
    }

    public function test_attach_utilization_to_pools_works_for_mixed_ipv4_and_ipv6_pools_in_constant_queries(): void
    {
        $v4Pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'Mixed V4',
            'ip_version' => 4,
            'cidr' => '198.51.100.0/29',
            'first_usable' => '198.51.100.1',
            'last_usable' => '198.51.100.6',
            'gateway' => '198.51.100.1',
            'excluded_ips' => ['198.51.100.2'],
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
            'cooldown_seconds' => 300,
        ]);

        // Allocated overlap with excluded .2 + active cooling at .3
        IpAllocation::create([
            'pool_id' => $v4Pool->id,
            'user_id' => $this->user->id,
            'address' => inet_pton('198.51.100.2'),
            'ip_string' => '198.51.100.2',
            'ip_version' => 4,
            'status' => IpAllocationStatus::Allocated,
            'allocated_at' => now(),
        ]);
        IpAllocation::create([
            'pool_id' => $v4Pool->id,
            'user_id' => $this->user->id,
            'address' => inet_pton('198.51.100.3'),
            'ip_string' => '198.51.100.3',
            'ip_version' => 4,
            'status' => IpAllocationStatus::Cooling,
            'allocated_at' => now()->subMinutes(5),
            'released_at' => now()->subSeconds(30),
        ]);

        $v6SmallPool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'Mixed V6 /125',
            'ip_version' => 6,
            'cidr' => '2001:db8:70::/125',
            'first_usable' => '2001:db8:70::1',
            'last_usable' => '2001:db8:70::7', // 7 usable
            'gateway' => '2001:db8:70::1',      // excluded
            'excluded_ips' => ['2001:0db8:0070::0002'], // non-canonical in model, normalized by effectiveExcludedAddresses
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
            'cooldown_seconds' => 300,
        ]);

        // Cooling row at excluded ::2 (stored canonically) + allocated row at ::3
        IpAllocation::create([
            'pool_id' => $v6SmallPool->id,
            'user_id' => $this->user->id,
            'address' => inet_pton('2001:db8:70::2'),
            'ip_string' => '2001:db8:70::2',
            'ip_version' => 6,
            'status' => IpAllocationStatus::Cooling,
            'allocated_at' => now()->subMinutes(5),
            'released_at' => now()->subSeconds(20),
        ]);
        IpAllocation::create([
            'pool_id' => $v6SmallPool->id,
            'user_id' => $this->user->id,
            'address' => inet_pton('2001:db8:70::3'),
            'ip_string' => '2001:db8:70::3',
            'ip_version' => 6,
            'status' => IpAllocationStatus::Allocated,
            'allocated_at' => now(),
        ]);

        $v6LargePool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'Mixed V6 /64',
            'ip_version' => 6,
            'cidr' => '2001:db8:71::/64',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
        ]);

        IpAllocation::create([
            'pool_id' => $v6LargePool->id,
            'user_id' => $this->user->id,
            'address' => inet_pton('2001:db8:71::1'),
            'ip_string' => '2001:db8:71::1',
            'ip_version' => 6,
            'status' => IpAllocationStatus::Allocated,
            'allocated_at' => now(),
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->utilizationQuery->attachToPools([$v4Pool, $v6SmallPool, $v6LargePool]);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(2, $queries);

        $this->assertSame($this->utilizationQuery->forPool($v4Pool), $v4Pool->utilization);
        $this->assertSame($this->utilizationQuery->forPool($v6SmallPool), $v6SmallPool->utilization);
        $this->assertSame($this->utilizationQuery->forPool($v6LargePool), $v6LargePool->utilization);

        $this->assertSame([
            'total' => 5,
            'allocated' => 1,
            'cooling' => 1,
            'free' => 4,
            'percent' => 20.0,
            'has_free' => true,
            'capped' => false,
        ], $v6SmallPool->utilization);

        $this->assertSame(NetworkConstants::JS_SAFE_MAX_INT, $v6LargePool->utilization['total']);
        $this->assertSame(1, $v6LargePool->utilization['allocated']);
        $this->assertSame(NetworkConstants::JS_SAFE_MAX_INT, $v6LargePool->utilization['free']);
        $this->assertTrue($v6LargePool->utilization['capped']);
        $this->assertTrue($v6LargePool->utilization['has_free']);
    }
}
