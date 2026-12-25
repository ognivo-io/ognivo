<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\DTO\Network\IpAllocationFilterDTO;
use App\DTO\Network\ListIpAllocationsFilterDTO;
use App\Enums\IpAllocationStatus;
use App\Enums\NetworkStatus;
use App\Exceptions\FreeListingNotSupportedForIpv6Exception;
use App\Models\Host;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Queries\Ipam\ListUserAllocationsQuery;
use App\Queries\Ipam\PaginatePoolAddressesQuery;
use App\States\Vm\Running;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class IpManagementInspectorAndSearchTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $tenant;

    private Host $host;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

        $this->admin = User::factory()->create([
            'name' => 'Inspector Admin',
            'email' => 'inspector-admin@test.local',
        ]);
        $this->admin->assignRole('admin');

        $this->tenant = User::factory()->create([
            'name' => 'Alice Tenant',
            'email' => 'alice-tenant@test.local',
        ]);
        $this->tenant->assignRole('customer');

        $this->host = Host::create([
            'name' => 'inspector-host',
            'endpoint_url' => 'https://127.0.0.1:8443',
            'driver' => 'fake',
            'is_active' => true,
            'total_cpu_cores' => 32,
            'total_ram_mb' => 65536,
        ]);
    }

    private function createVm(string $name, ?string $ipv4 = null, ?string $ipv6 = null): VirtualMachine
    {
        return VirtualMachine::create([
            'user_id' => $this->tenant->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => $name,
            'incus_project' => 'user-'.$this->tenant->id,
            'instance_type' => 'virtual-machine',
            'status' => Running::class,
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
            'os_image' => 'ubuntu/24.04',
            'ipv4_address' => $ipv4,
            'ipv6_address' => $ipv6,
            'network_status' => $ipv4 !== null ? NetworkStatus::Assigned : NetworkStatus::Unassigned,
            'ipv6_network_status' => $ipv6 !== null ? NetworkStatus::Assigned : null,
        ]);
    }

    public function test_ipv6_pool_state_free_throws_exception_and_http_returns_422_with_code(): void
    {
        $pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'IPv6 /64 Pool',
            'ip_version' => 6,
            'cidr' => '2001:db8:1::/64',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
        ]);

        try {
            $this->paginatePoolAddresses($pool, 'free');
            $this->fail('Expected FreeListingNotSupportedForIpv6Exception was not thrown.');
        } catch (FreeListingNotSupportedForIpv6Exception $e) {
            $this->assertSame(422, $e->getCode());
            $this->assertSame(__('messages.ip.free_listing_not_supported_for_ipv6'), $e->getMessage());
        }

        Sanctum::actingAs($this->admin);

        $response = $this->getJson("/api/v1/admin/ip-pools/{$pool->id}/addresses?state=free");
        $response->assertStatus(422)
            ->assertJsonPath('code', 'FREE_LISTING_NOT_SUPPORTED_FOR_IPV6')
            ->assertJsonPath('message', __('messages.ip.free_listing_not_supported_for_ipv6'));
    }

    public function test_ipv6_pool_state_all_lists_only_non_free_entries_in_packed_order_with_bounded_queries(): void
    {
        $pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'IPv6 Slash 64 Inspector Pool',
            'ip_version' => 6,
            'cidr' => '2001:db8:10::/64',
            'gateway' => '2001:db8:10::1',
            'excluded_ips' => ['2001:db8:10::1', '2001:db8:10::10'],
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
            'cooldown_seconds' => 300,
        ]);

        $vm = $this->createVm('v6-inspector-vm', null, '2001:db8:10::2');

        // Allocated
        IpAllocation::create([
            'pool_id' => $pool->id,
            'virtual_machine_id' => $vm->id,
            'user_id' => $this->tenant->id,
            'address' => inet_pton('2001:db8:10::2'),
            'ip_string' => '2001:db8:10::2',
            'ip_version' => 6,
            'mac_address' => '02:54:00:00:00:10',
            'status' => IpAllocationStatus::Allocated->value,
            'allocated_at' => now()->subHour(),
        ]);

        // Active cooling (hex 'a' sorts numerically between ::2 and ::10)
        IpAllocation::create([
            'pool_id' => $pool->id,
            'virtual_machine_id' => null,
            'user_id' => $this->tenant->id,
            'address' => inet_pton('2001:db8:10::a'),
            'ip_string' => '2001:db8:10::a',
            'ip_version' => 6,
            'mac_address' => '02:54:00:00:00:0a',
            'status' => IpAllocationStatus::Cooling->value,
            'allocated_at' => now()->subHours(2),
            'released_at' => now()->subSeconds(60),
        ]);

        // Expired cooling (effectively free, must NOT appear in state=all)
        IpAllocation::create([
            'pool_id' => $pool->id,
            'virtual_machine_id' => null,
            'user_id' => $this->tenant->id,
            'address' => inet_pton('2001:db8:10::5'),
            'ip_string' => '2001:db8:10::5',
            'ip_version' => 6,
            'mac_address' => '02:54:00:00:00:05',
            'status' => IpAllocationStatus::Cooling->value,
            'allocated_at' => now()->subHours(3),
            'released_at' => now()->subSeconds(600),
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = $this->paginatePoolAddresses($pool, 'all', null, 1, 50);
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(8, $queryCount);
        $this->assertSame(4, $result['meta']['total']);
        $this->assertSame([
            '2001:db8:10::1',
            '2001:db8:10::2',
            '2001:db8:10::a',
            '2001:db8:10::10',
        ], array_column($result['data'], 'ip'));

        $this->assertSame(['excluded', 'allocated', 'cooling', 'excluded'], array_column($result['data'], 'state'));
        $this->assertTrue($result['data'][0]['is_gateway']);
        $this->assertFalse($result['data'][3]['is_gateway']);
        $this->assertGreaterThan(0, $result['data'][2]['cooldown_remaining_seconds']);

        // Non-free state filters & non-exact search
        $allocatedOnly = $this->paginatePoolAddresses($pool, 'allocated');
        $this->assertSame(['2001:db8:10::2'], array_column($allocatedOnly['data'], 'ip'));

        $coolingOnly = $this->paginatePoolAddresses($pool, 'cooling');
        $this->assertSame(['2001:db8:10::a'], array_column($coolingOnly['data'], 'ip'));

        $excludedOnly = $this->paginatePoolAddresses($pool, 'excluded');
        $this->assertSame(['2001:db8:10::1', '2001:db8:10::10'], array_column($excludedOnly['data'], 'ip'));

        $vmSearch = $this->paginatePoolAddresses($pool, 'all', 'v6-inspector');
        $this->assertSame(['2001:db8:10::2'], array_column($vmSearch['data'], 'ip'));

        $prefixSearch = $this->paginatePoolAddresses($pool, 'all', '2001:DB8:10:');
        $this->assertSame([
            '2001:db8:10::1',
            '2001:db8:10::2',
            '2001:db8:10::a',
            '2001:db8:10::10',
        ], array_column($prefixSearch['data'], 'ip'));
    }

    public function test_ipv6_exact_lookup_reports_all_states_with_canonical_normalization(): void
    {
        $pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'IPv6 Exact Lookup Pool',
            'ip_version' => 6,
            'cidr' => '2001:db8:20::/64',
            'gateway' => '2001:db8:20::1',
            'excluded_ips' => ['2001:db8:20::1', '2001:db8:20::9'],
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
            'cooldown_seconds' => 300,
        ]);

        $vm = $this->createVm('v6-lookup-vm', null, '2001:db8:20::2');

        IpAllocation::create([
            'pool_id' => $pool->id,
            'virtual_machine_id' => $vm->id,
            'user_id' => $this->tenant->id,
            'address' => inet_pton('2001:db8:20::2'),
            'ip_string' => '2001:db8:20::2',
            'ip_version' => 6,
            'mac_address' => '02:54:00:00:00:22',
            'status' => IpAllocationStatus::Allocated->value,
            'allocated_at' => now()->subMinutes(30),
        ]);

        IpAllocation::create([
            'pool_id' => $pool->id,
            'virtual_machine_id' => null,
            'user_id' => $this->tenant->id,
            'address' => inet_pton('2001:db8:20::3'),
            'ip_string' => '2001:db8:20::3',
            'ip_version' => 6,
            'mac_address' => '02:54:00:00:00:23',
            'status' => IpAllocationStatus::Cooling->value,
            'allocated_at' => now()->subHour(),
            'released_at' => now()->subSeconds(45),
        ]);

        // Expired cooling -> free on exact lookup
        IpAllocation::create([
            'pool_id' => $pool->id,
            'virtual_machine_id' => null,
            'user_id' => $this->tenant->id,
            'address' => inet_pton('2001:db8:20::4'),
            'ip_string' => '2001:db8:20::4',
            'ip_version' => 6,
            'mac_address' => '02:54:00:00:00:24',
            'status' => IpAllocationStatus::Cooling->value,
            'allocated_at' => now()->subHours(2),
            'released_at' => now()->subSeconds(500),
        ]);

        // 1. Allocated (expanded uppercase input)
        $allocated = $this->paginatePoolAddresses($pool, 'all', '2001:0DB8:0020:0000:0000:0000:0000:0002');
        $this->assertSame(1, $allocated['meta']['total']);
        $this->assertSame('2001:db8:20::2', $allocated['data'][0]['ip']);
        $this->assertSame('allocated', $allocated['data'][0]['state']);
        $this->assertSame('v6-lookup-vm', $allocated['data'][0]['allocation']['virtual_machine']['name'] ?? null);

        // 2. Cooling
        $cooling = $this->paginatePoolAddresses($pool, 'all', '2001:0db8:20::3');
        $this->assertSame('2001:db8:20::3', $cooling['data'][0]['ip']);
        $this->assertSame('cooling', $cooling['data'][0]['state']);
        $this->assertGreaterThan(0, $cooling['data'][0]['cooldown_remaining_seconds']);

        // 3. Excluded (gateway + non-gateway)
        $gateway = $this->paginatePoolAddresses($pool, 'all', '2001:DB8:20::1');
        $this->assertSame('2001:db8:20::1', $gateway['data'][0]['ip']);
        $this->assertSame('excluded', $gateway['data'][0]['state']);
        $this->assertTrue($gateway['data'][0]['is_gateway']);

        $excluded = $this->paginatePoolAddresses($pool, 'all', '2001:db8:20::9');
        $this->assertSame('excluded', $excluded['data'][0]['state']);
        $this->assertFalse($excluded['data'][0]['is_gateway']);

        // 4. Free (plain free & expired cooling)
        $free = $this->paginatePoolAddresses($pool, 'all', '2001:0DB8:0020:0000:0000:0000:0000:0042');
        $this->assertSame('2001:db8:20::42', $free['data'][0]['ip']);
        $this->assertSame('free', $free['data'][0]['state']);
        $this->assertNull($free['data'][0]['allocation']);

        $expiredCooling = $this->paginatePoolAddresses($pool, 'all', '2001:db8:20::4');
        $this->assertSame('free', $expiredCooling['data'][0]['state']);

        // 5. Out of range (completely different prefix & reserved top-128 RFC 2526 address)
        $outsidePrefix = $this->paginatePoolAddresses($pool, 'all', '2001:0DB8:0099:0000:0000:0000:0000:0001');
        $this->assertSame('2001:db8:99::1', $outsidePrefix['data'][0]['ip']);
        $this->assertSame('out_of_range', $outsidePrefix['data'][0]['state']);

        $reservedAnycast = $this->paginatePoolAddresses($pool, 'all', '2001:db8:20::ffff:ffff:ffff:ffff');
        $this->assertSame('out_of_range', $reservedAnycast['data'][0]['state']);

        // 6. Respects state filter on exact lookup
        $filteredMismatch = $this->paginatePoolAddresses($pool, 'allocated', '2001:db8:20::42');
        $this->assertSame(0, $filteredMismatch['meta']['total']);
        $this->assertSame([], $filteredMismatch['data']);

        $filteredMatch = $this->paginatePoolAddresses($pool, 'allocated', '2001:0DB8:0020::0002');
        $this->assertSame(1, $filteredMatch['meta']['total']);
        $this->assertSame('2001:db8:20::2', $filteredMatch['data'][0]['ip']);
    }

    public function test_allocations_search_handles_ambiguous_hex_colon_inputs_canonical_ipv6_and_ip_version_filter(): void
    {
        $v4Pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'IPv4 Filter Pool',
            'ip_version' => 4,
            'cidr' => '198.51.100.0/24',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
        ]);

        $v6PoolMain = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'IPv6 Filter Pool',
            'ip_version' => 6,
            'cidr' => '2001:db8:50::/64',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
        ]);

        $v6PoolAmbiguous = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'IPv6 Ambiguous Prefix Pool',
            'ip_version' => 6,
            'cidr' => '0254::/64',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
        ]);

        // IPv4 allocation with MAC starting with 02:54:aa
        IpAllocation::create([
            'pool_id' => $v4Pool->id,
            'user_id' => $this->tenant->id,
            'address' => inet_pton('198.51.100.10'),
            'ip_string' => '198.51.100.10',
            'ip_version' => 4,
            'mac_address' => '02:54:aa:00:00:01',
            'status' => IpAllocationStatus::Allocated->value,
            'allocated_at' => now(),
        ]);

        // IPv4 allocation with MAC starting with fe:80:00 (and another with fe80: prefix)
        IpAllocation::create([
            'pool_id' => $v4Pool->id,
            'user_id' => $this->tenant->id,
            'address' => inet_pton('198.51.100.11'),
            'ip_string' => '198.51.100.11',
            'ip_version' => 4,
            'mac_address' => 'fe80:00:00:00:00:01',
            'status' => IpAllocationStatus::Allocated->value,
            'allocated_at' => now(),
        ]);

        // IPv6 allocation whose ip_string starts with 02:54 (stored via non-02:54 MAC)
        IpAllocation::create([
            'pool_id' => $v6PoolAmbiguous->id,
            'user_id' => $this->tenant->id,
            'address' => inet_pton('02:54::1'),
            'ip_string' => '2:54::1',
            'ip_version' => 6,
            'mac_address' => '00:16:3e:00:00:01',
            'status' => IpAllocationStatus::Allocated->value,
            'allocated_at' => now(),
        ]);

        // IPv6 allocation with ip_string starting with 02:54 literally for ambiguous prefix match
        IpAllocation::create([
            'pool_id' => $v6PoolAmbiguous->id,
            'user_id' => $this->tenant->id,
            'address' => inet_pton('02:54::2'),
            'ip_string' => '02:54::2',
            'ip_version' => 6,
            'mac_address' => '00:16:3e:00:00:02',
            'status' => IpAllocationStatus::Allocated->value,
            'allocated_at' => now(),
        ]);

        // IPv6 allocation with fe80: prefix
        IpAllocation::create([
            'pool_id' => $v6PoolMain->id,
            'user_id' => $this->tenant->id,
            'address' => inet_pton('fe80::1'),
            'ip_string' => 'fe80::1',
            'ip_version' => 6,
            'mac_address' => '00:16:3e:00:00:03',
            'status' => IpAllocationStatus::Allocated->value,
            'allocated_at' => now(),
        ]);

        // IPv6 allocations to verify canonical exact match (::1 vs ::10)
        IpAllocation::create([
            'pool_id' => $v6PoolMain->id,
            'user_id' => $this->tenant->id,
            'address' => inet_pton('2001:db8:50::1'),
            'ip_string' => '2001:db8:50::1',
            'ip_version' => 6,
            'mac_address' => '00:16:3e:00:00:10',
            'status' => IpAllocationStatus::Allocated->value,
            'allocated_at' => now(),
        ]);

        IpAllocation::create([
            'pool_id' => $v6PoolMain->id,
            'user_id' => $this->tenant->id,
            'address' => inet_pton('2001:db8:50::10'),
            'ip_string' => '2001:db8:50::10',
            'ip_version' => 6,
            'mac_address' => '00:16:3e:00:00:11',
            'status' => IpAllocationStatus::Allocated->value,
            'allocated_at' => now(),
        ]);

        // 1. Ambiguous '02:54' matches both MAC 02:54:aa:... and ip_string 02:54::2
        $ambiguous0254 = $this->listForUser($this->admin, ['search' => '02:54'])
            ->pluck('ip_string')
            ->all();
        $this->assertEqualsCanonicalizing(['198.51.100.10', '02:54::2'], $ambiguous0254);

        // 2. Ambiguous 'FE80:' matches both MAC fe80:00:... and ip_string fe80::1
        $ambiguousFe80 = $this->listForUser($this->admin, ['search' => 'FE80:'])
            ->pluck('ip_string')
            ->all();
        $this->assertEqualsCanonicalizing(['198.51.100.11', 'fe80::1'], $ambiguousFe80);

        // 3. Complete expanded uppercase IPv6 matches canonical ip_string exactly (not ::10)
        $exactV6 = $this->listForUser($this->admin, [
            'search' => '2001:0DB8:0050:0000:0000:0000:0000:0001',
        ])->pluck('ip_string')->all();
        $this->assertSame(['2001:db8:50::1'], $exactV6);

        // 4. Partial IPv6 prefix matches both ::1 and ::10
        $prefixV6 = $this->listForUser($this->admin, ['search' => '2001:DB8:50:'])
            ->pluck('ip_string')
            ->all();
        $this->assertEqualsCanonicalizing(['2001:db8:50::1', '2001:db8:50::10'], $prefixV6);

        // 5. ip_version filter isolates families cleanly
        $onlyV4 = $this->listForUser($this->admin, ['ip_version' => 4])->pluck('ip_string')->all();
        $this->assertEqualsCanonicalizing(['198.51.100.10', '198.51.100.11'], $onlyV4);

        $onlyV6 = $this->listForUser($this->admin, ['ip_version' => 6])->pluck('ip_string')->all();
        $this->assertEqualsCanonicalizing([
            '2:54::1',
            '02:54::2',
            'fe80::1',
            '2001:db8:50::1',
            '2001:db8:50::10',
        ], $onlyV6);
    }

    /**
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    private function paginatePoolAddresses(
        IpPool $pool,
        string $state = 'all',
        ?string $search = null,
        int $page = 1,
        int $perPage = 50,
    ): array {
        return app(PaginatePoolAddressesQuery::class)->handle($pool, new IpAllocationFilterDTO(
            state: $state,
            search: $search,
            page: $page,
            perPage: $perPage,
        ));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, IpAllocation>
     */
    private function listForUser(User $user, array $filters = []): Collection
    {
        return app(ListUserAllocationsQuery::class)->get($user, ListIpAllocationsFilterDTO::fromArray($filters));
    }
}
