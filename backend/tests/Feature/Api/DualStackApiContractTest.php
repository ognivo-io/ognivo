<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\IpAllocationStatus;
use App\Enums\NetworkStatus;
use App\Http\Resources\VirtualMachineResource;
use App\Models\Host;
use App\Models\Image;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\User;
use App\Models\UserQuota;
use App\Models\VirtualMachine;
use App\Models\VpsPlan;
use App\Models\VpsPlanVersion;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorManager;
use App\States\Vm\Running;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class DualStackApiContractTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $tenant;

    private Image $image;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.allow_fake_driver' => true,
            'provisioning.host_cpu_reserve_cores' => 0,
            'provisioning.host_ram_reserve_mb' => 0,
            'provisioning.host_disk_reserve_gb' => 0,
        ]);

        HypervisorManager::fake(new FakeHypervisorDriver);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

        $this->admin = User::factory()->create([
            'email' => 'ds-api-admin@test.local',
            'status' => 'active',
        ]);
        $this->admin->assignRole('admin');

        $this->tenant = User::factory()->create([
            'email' => 'ds-api-tenant@test.local',
            'status' => 'active',
        ]);
        $this->tenant->assignRole('customer');

        UserQuota::create([
            'user_id' => $this->tenant->id,
            'max_vms' => 10,
            'max_cpu_cores' => 32,
            'max_ram_mb' => 65536,
            'max_storage_gb' => 1000,
            'max_ips' => 10,
        ]);

        RateLimiter::clear('vm-actions:'.$this->tenant->id);
        RateLimiter::clear('vm-actions:'.$this->admin->id);

        $this->image = Image::firstOrCreate(
            ['name' => 'ubuntu/24.04'],
            [
                'source' => 'https://images.linuxcontainers.org',
                'protocol' => 'simplestreams',
                'os_type' => 'linux',
                'enabled' => true,
            ]
        );
    }

    protected function tearDown(): void
    {
        HypervisorManager::resetFake();
        parent::tearDown();
    }

    private function createHost(string $name): Host
    {
        $host = Host::create([
            'name' => $name,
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

        $host->images()->syncWithoutDetaching([$this->image->id]);

        return $host;
    }

    private function createPublishedPlan(): VpsPlan
    {
        /** @var VpsPlan $plan */
        $plan = VpsPlan::factory()->published()->create();

        /** @var VpsPlanVersion $version */
        $version = VpsPlanVersion::factory()->published()->create([
            'vps_plan_id' => $plan->id,
            'version' => 1,
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
            'instance_type' => 'virtual-machine',
            'net_download_mbps' => null,
            'net_upload_mbps' => null,
        ]);

        $plan->forceFill(['current_version_id' => $version->id])->save();

        return $plan->fresh() ?? $plan;
    }

    private function createIpv4Pool(Host $host, string $mode = 'routed', string $parent = 'eth0'): IpPool
    {
        return IpPool::create([
            'host_id' => $host->id,
            'name' => 'IPv4 '.$mode,
            'ip_version' => 4,
            'cidr' => '192.0.2.0/24',
            'first_usable' => '192.0.2.10',
            'last_usable' => '192.0.2.50',
            'gateway' => '192.0.2.1',
            'dns_servers' => ['1.1.1.1', '8.8.8.8'],
            'network_mode' => $mode,
            'parent_interface' => $parent,
            'active' => true,
        ]);
    }

    private function createIpv6Pool(Host $host, string $mode = 'routed', string $parent = 'eth0'): IpPool
    {
        return IpPool::create([
            'host_id' => $host->id,
            'name' => 'IPv6 '.$mode,
            'ip_version' => 6,
            'cidr' => '2001:db8:100::/64',
            'first_usable' => '2001:db8:100::10',
            'last_usable' => '2001:db8:100::ff',
            'gateway' => $mode === 'routed' ? '2001:db8:100::1' : 'fe80::1',
            'dns_servers' => ['2606:4700:4700::1111', '2001:4860:4860::8888'],
            'network_mode' => $mode,
            'parent_interface' => $parent,
            'active' => true,
        ]);
    }

    public function test_provision_dual_stack_returns_expected_api_contract(): void
    {
        Queue::fake();

        $host = $this->createHost('ds-routed-host');
        $this->createIpv4Pool($host);
        $this->createIpv6Pool($host);
        $plan = $this->createPublishedPlan();

        $response = $this->actingAs($this->tenant)
            ->postJson('/api/v1/vms', [
                'name' => 'dual-stack-vm-01',
                'vps_plan_id' => $plan->id,
                'os_image' => 'ubuntu/24.04',
                'host_id' => $host->id,
                'ip_families' => [4, 6],
            ]);

        $response->assertStatus(202)
            ->assertJsonPath('virtual_machine.ipv4_address', '192.0.2.10')
            ->assertJsonPath('virtual_machine.ipv6_address', '2001:db8:100::10')
            ->assertJsonPath('virtual_machine.network_status', 'assigned')
            ->assertJsonPath('virtual_machine.ipv6_network_status', 'assigned')
            ->assertJsonPath('virtual_machine.network.primary.address', '192.0.2.10')
            ->assertJsonPath('virtual_machine.network.primary.family', 4)
            ->assertJsonPath('virtual_machine.network.primary.status', 'assigned')
            ->assertJsonPath('virtual_machine.network.settings.prefix', 24)
            ->assertJsonPath('virtual_machine.network.settings.gateway', '192.0.2.1')
            ->assertJsonPath('virtual_machine.network.settings.mode', 'routed')
            ->assertJsonPath('virtual_machine.network.summary_status', 'assigned')
            ->assertJsonPath('virtual_machine.network.addresses', [
                [
                    'family' => 4,
                    'address' => '192.0.2.10',
                    'observed_address' => null,
                    'observed_addresses' => [],
                    'status' => 'assigned',
                    'prefix' => 24,
                    'gateway' => '169.254.0.1',
                ],
                [
                    'family' => 6,
                    'address' => '2001:db8:100::10',
                    'observed_address' => null,
                    'observed_addresses' => [],
                    'status' => 'assigned',
                    'prefix' => 64,
                    'gateway' => 'fe80::1',
                ],
            ])
            ->assertJsonPath('virtual_machine.network.settings_by_family', [
                '4' => [
                    'prefix' => 24,
                    'gateway' => '169.254.0.1',
                    'dns' => ['1.1.1.1', '8.8.8.8'],
                    'mode' => 'routed',
                ],
                '6' => [
                    'prefix' => 64,
                    'gateway' => 'fe80::1',
                    'dns' => ['2606:4700:4700::1111', '2001:4860:4860::8888'],
                    'mode' => 'routed',
                ],
            ]);
    }

    public function test_provision_ipv6_only_returns_422_with_ipv6_only_not_supported_code(): void
    {
        Queue::fake();

        $host = $this->createHost('ds-v6-only-host');
        $this->createIpv4Pool($host);
        $this->createIpv6Pool($host);
        $plan = $this->createPublishedPlan();

        $response = $this->actingAs($this->tenant)
            ->postJson('/api/v1/vms', [
                'name' => 'ipv6-only-vm',
                'vps_plan_id' => $plan->id,
                'os_image' => 'ubuntu/24.04',
                'host_id' => $host->id,
                'ip_families' => [6],
            ]);

        $response->assertStatus(422)
            ->assertJsonPath('code', 'IPV6_ONLY_NOT_SUPPORTED')
            ->assertJsonStructure(['message', 'code', 'errors' => ['ip_families']]);
    }

    public function test_provision_dual_stack_without_ipv6_pool_returns_422_with_ipv6_pool_unavailable_code(): void
    {
        Queue::fake();

        $host = $this->createHost('v4-only-host');
        $this->createIpv4Pool($host);
        $plan = $this->createPublishedPlan();

        $response = $this->actingAs($this->tenant)
            ->postJson('/api/v1/vms', [
                'name' => 'no-v6-pool-vm',
                'vps_plan_id' => $plan->id,
                'os_image' => 'ubuntu/24.04',
                'host_id' => $host->id,
                'ip_families' => [4, 6],
            ]);

        $response->assertStatus(422)
            ->assertJsonPath('code', 'IPV6_POOL_UNAVAILABLE')
            ->assertJsonStructure(['message', 'code', 'errors' => ['ip_families']]);
    }

    public function test_provision_rejects_invalid_ip_families_payloads_with_422(): void
    {
        $host = $this->createHost('invalid-families-host');
        $this->createIpv4Pool($host);
        $plan = $this->createPublishedPlan();

        $duplicateResponse = $this->actingAs($this->tenant)
            ->postJson('/api/v1/vms', [
                'name' => 'dup-families-vm',
                'vps_plan_id' => $plan->id,
                'os_image' => 'ubuntu/24.04',
                'host_id' => $host->id,
                'ip_families' => [4, 4],
            ]);
        $duplicateResponse->assertStatus(422);

        $unsupportedFamilyResponse = $this->actingAs($this->tenant)
            ->postJson('/api/v1/vms', [
                'name' => 'bad-family-vm',
                'vps_plan_id' => $plan->id,
                'os_image' => 'ubuntu/24.04',
                'host_id' => $host->id,
                'ip_families' => [5],
            ]);
        $unsupportedFamilyResponse->assertStatus(422);
    }

    public function test_host_endpoints_expose_accurate_ip_families_available_without_n_plus_one(): void
    {
        $hostV4Only = $this->createHost('host-v4-only');
        $this->createIpv4Pool($hostV4Only);

        $hostDualStack = $this->createHost('host-dual-stack');
        $this->createIpv4Pool($hostDualStack);
        $this->createIpv6Pool($hostDualStack);

        $hostEmpty = $this->createHost('host-no-pools');

        DB::flushQueryLog();
        DB::enableQueryLog();

        $tenantHostsRes = $this->actingAs($this->tenant)->getJson('/api/v1/hosts');
        $tenantHostsRes->assertOk();

        /** @var list<array{id: int, ip_families_available: list<int>}> $tenantHosts */
        $tenantHosts = $tenantHostsRes->json('data');
        $tenantById = collect($tenantHosts)->keyBy('id');

        $this->assertSame([4], $tenantById[$hostV4Only->id]['ip_families_available']);
        $this->assertSame([4, 6], $tenantById[$hostDualStack->id]['ip_families_available']);
        $this->assertSame([], $tenantById[$hostEmpty->id]['ip_families_available']);

        $adminHostsRes = $this->actingAs($this->admin)->getJson('/api/v1/admin/hosts?per_page=50');
        $adminHostsRes->assertOk();

        /** @var list<array{id: int, ip_families_available: list<int>}> $adminHosts */
        $adminHosts = $adminHostsRes->json('data');
        $adminById = collect($adminHosts)->keyBy('id');

        $this->assertSame([4], $adminById[$hostV4Only->id]['ip_families_available']);
        $this->assertSame([4, 6], $adminById[$hostDualStack->id]['ip_families_available']);
        $this->assertSame([], $adminById[$hostEmpty->id]['ip_families_available']);

        /** @var list<array{query: string}> $queries */
        $queries = DB::getQueryLog();
        $poolQueries = array_filter($queries, static fn (array $q): bool => str_contains(strtolower($q['query']), 'ip_pools'));
        // 1 batch query in GET /hosts + 1 batch query in GET /admin/hosts (plus count/pools query on hosts paginate)
        $this->assertLessThanOrEqual(4, count($poolQueries));
    }

    public function test_pool_resources_expose_ip_version_and_tenant_free_from_has_free_on_slash_64(): void
    {
        $host = $this->createHost('pool-res-slash64-host');
        $v4Pool = $this->createIpv4Pool($host);
        $v6Pool = IpPool::create([
            'host_id' => $host->id,
            'name' => 'Full Slash 64 Pool',
            'ip_version' => 6,
            'cidr' => '2001:db8:200::/64',
            'first_usable' => '2001:db8:200::1',
            'last_usable' => '2001:db8:200:0:ffff:ffff:ffff:ffff',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
            'active' => true,
        ]);

        // Tenant pool view
        $tenantRes = $this->actingAs($this->tenant)->getJson('/api/v1/ip-pools?host_id='.$host->id);
        $tenantRes->assertOk();

        $tenantPools = collect($tenantRes->json('data'))->keyBy('id');
        $this->assertSame(4, $tenantPools[$v4Pool->id]['ip_version']);
        $this->assertTrue($tenantPools[$v4Pool->id]['free']);
        $this->assertSame(6, $tenantPools[$v6Pool->id]['ip_version']);
        $this->assertTrue($tenantPools[$v6Pool->id]['free']);

        // Admin pool view
        $adminRes = $this->actingAs($this->admin)->getJson('/api/v1/admin/ip-pools?host_id='.$host->id);
        $adminRes->assertOk();

        $adminPools = collect($adminRes->json('data'))->keyBy('id');
        $this->assertSame(6, $adminPools[$v6Pool->id]['ip_version']);
        $this->assertTrue($adminPools[$v6Pool->id]['utilization']['has_free']);
        $this->assertTrue($adminPools[$v6Pool->id]['utilization']['capped']);
        $this->assertArrayHasKey('total', $adminPools[$v6Pool->id]['utilization']);
        $this->assertArrayHasKey('allocated', $adminPools[$v6Pool->id]['utilization']);
        $this->assertArrayHasKey('cooling', $adminPools[$v6Pool->id]['utilization']);
        $this->assertArrayHasKey('free', $adminPools[$v6Pool->id]['utilization']);
        $this->assertArrayHasKey('percent', $adminPools[$v6Pool->id]['utilization']);
    }

    public function test_ip_allocation_resource_exposes_ip_version_and_listing_filters_by_ip_version(): void
    {
        $host = $this->createHost('alloc-filter-host');
        $v4Pool = $this->createIpv4Pool($host);
        $v6Pool = $this->createIpv6Pool($host);

        $v4Alloc = IpAllocation::create([
            'pool_id' => $v4Pool->id,
            'user_id' => $this->tenant->id,
            'address' => inet_pton('192.0.2.10'),
            'ip_string' => '192.0.2.10',
            'ip_version' => 4,
            'mac_address' => '02:54:00:00:00:10',
            'status' => IpAllocationStatus::Allocated->value,
            'allocated_at' => now(),
        ]);

        $v6Alloc = IpAllocation::create([
            'pool_id' => $v6Pool->id,
            'user_id' => $this->tenant->id,
            'address' => inet_pton('2001:db8:100::10'),
            'ip_string' => '2001:db8:100::10',
            'ip_version' => 6,
            'mac_address' => '02:54:00:00:00:10',
            'status' => IpAllocationStatus::Allocated->value,
            'allocated_at' => now(),
        ]);

        // Tenant listing with ?ip_version=4 and ?ip_version=6
        $v4Tenant = $this->actingAs($this->tenant)->getJson('/api/v1/ips?ip_version=4');
        $v4Tenant->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame($v4Alloc->id, $v4Tenant->json('data.0.id'));
        $this->assertSame(4, $v4Tenant->json('data.0.ip_version'));

        $v6Tenant = $this->actingAs($this->tenant)->getJson('/api/v1/ips?ip_version=6');
        $v6Tenant->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame($v6Alloc->id, $v6Tenant->json('data.0.id'));
        $this->assertSame(6, $v6Tenant->json('data.0.ip_version'));

        // Admin listing with ?ip_version=6
        $v6Admin = $this->actingAs($this->admin)->getJson('/api/v1/ips?ip_version=6');
        $v6Admin->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame($v6Alloc->id, $v6Admin->json('data.0.id'));
        $this->assertSame(6, $v6Admin->json('data.0.ip_version'));

        // Invalid ip_version
        $this->actingAs($this->tenant)->getJson('/api/v1/ips?ip_version=5')->assertStatus(422);
    }

    public function test_admin_ip_pool_addresses_supports_39_char_ipv6_search_and_rejects_state_free_for_ipv6(): void
    {
        $host = $this->createHost('pool-addr-v6-host');
        $v6Pool = $this->createIpv6Pool($host);

        IpAllocation::create([
            'pool_id' => $v6Pool->id,
            'user_id' => $this->tenant->id,
            'address' => inet_pton('2001:db8:100::10'),
            'ip_string' => '2001:db8:100::10',
            'ip_version' => 6,
            'mac_address' => '02:54:00:00:00:20',
            'status' => IpAllocationStatus::Allocated->value,
            'allocated_at' => now(),
        ]);

        // 39-character expanded IPv6 address (must not fail old max:32 validation)
        $full39CharIpv6 = '2001:0db8:0100:0000:0000:0000:0000:0010';
        $this->assertSame(39, strlen($full39CharIpv6));

        $searchRes = $this->actingAs($this->admin)
            ->getJson("/api/v1/admin/ip-pools/{$v6Pool->id}/addresses?search=".urlencode($full39CharIpv6));

        $searchRes->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ip', '2001:db8:100::10')
            ->assertJsonPath('data.0.state', 'allocated');

        $freeRes = $this->actingAs($this->admin)
            ->getJson("/api/v1/admin/ip-pools/{$v6Pool->id}/addresses?state=free");

        $freeRes->assertStatus(422)
            ->assertJsonPath('code', 'FREE_LISTING_NOT_SUPPORTED_FOR_IPV6');
    }

    public function test_virtual_machine_resource_summary_status_precedence_and_bridged_gateway(): void
    {
        $host = $this->createHost('summary-status-host');
        $v4Pool = $this->createIpv4Pool($host, 'bridged', 'br0');
        $v6Pool = $this->createIpv6Pool($host, 'bridged', 'br0');

        $cases = [
            // [ipv4_addr, ipv6_addr, v4_status, v6_status, expected_summary]
            [null, null, null, null, 'unassigned'],
            [null, null, NetworkStatus::Unassigned, NetworkStatus::Unassigned, 'unassigned'],
            ['192.0.2.10', '2001:db8:100::10', NetworkStatus::Observed, NetworkStatus::Observed, 'observed'],
            ['192.0.2.10', '2001:db8:100::10', NetworkStatus::Observed, NetworkStatus::Unverified, 'unverified'],
            ['192.0.2.10', '2001:db8:100::10', NetworkStatus::Unverified, NetworkStatus::Assigned, 'assigned'],
            ['192.0.2.10', '2001:db8:100::10', NetworkStatus::Assigned, NetworkStatus::Waiting, 'waiting'],
            ['192.0.2.10', '2001:db8:100::10', NetworkStatus::Waiting, NetworkStatus::Mismatch, 'mismatch'],
            ['192.0.2.10', '2001:db8:100::10', NetworkStatus::Mismatch, NetworkStatus::Observed, 'mismatch'],
            // IPv6 released/unassigned while IPv4 still observed -> summary stays 'observed'
            ['192.0.2.10', null, NetworkStatus::Observed, NetworkStatus::Unassigned, 'observed'],
        ];

        $request = Request::create('/api/v1/vms', 'GET');
        $request->setUserResolver(fn (): User => $this->tenant);

        foreach ($cases as $idx => [$v4Addr, $v6Addr, $v4Status, $v6Status, $expectedSummary]) {
            $vm = VirtualMachine::create([
                'user_id' => $this->tenant->id,
                'host_id' => $host->id,
                'host_storage_pool_id' => ensureDefaultPoolId($host->id),
                'name' => "summary-vm-{$idx}",
                'incus_project' => 'user-'.$this->tenant->id,
                'instance_type' => 'virtual-machine',
                'status' => Running::class,
                'cpu_cores' => 1,
                'ram_mb' => 1024,
                'disk_gb' => 10,
                'os_image' => 'ubuntu/24.04',
                'ipv4_address' => $v4Addr,
                'ipv6_address' => $v6Addr,
                'network_status' => $v4Status,
                'ipv6_network_status' => $v6Status,
            ]);

            if ($v4Addr !== null) {
                $v4Alloc = new IpAllocation([
                    'pool_id' => $v4Pool->id,
                    'ip_string' => $v4Addr,
                    'ip_version' => 4,
                    'mac_address' => '02:54:00:00:00:99',
                    'status' => IpAllocationStatus::Allocated,
                ]);
                $v4Alloc->setRelation('pool', $v4Pool);
                $vm->setRelation('ipv4Allocation', $v4Alloc);
            } else {
                $vm->setRelation('ipv4Allocation', null);
            }

            if ($v6Addr !== null) {
                $v6Alloc = new IpAllocation([
                    'pool_id' => $v6Pool->id,
                    'ip_string' => $v6Addr,
                    'ip_version' => 6,
                    'mac_address' => '02:54:00:00:00:99',
                    'status' => IpAllocationStatus::Allocated,
                ]);
                $v6Alloc->setRelation('pool', $v6Pool);
                $vm->setRelation('ipv6Allocation', $v6Alloc);
            } else {
                $vm->setRelation('ipv6Allocation', null);
            }

            $payload = (new VirtualMachineResource($vm))->toArray($request);
            $this->assertSame($expectedSummary, $payload['network']['summary_status'], "Case #{$idx} summary_status mismatch");

            if ($v4Addr !== null && $v6Addr !== null) {
                $this->assertSame('192.0.2.1', $payload['network']['addresses'][0]['gateway']);
                $this->assertSame('fe80::1', $payload['network']['addresses'][1]['gateway']);
                /** @var array<int|string, array{prefix: int|null, gateway: string|null, dns: list<string>, mode: string|null}> $settingsByFamily */
                $settingsByFamily = (array) $payload['network']['settings_by_family'];
                $this->assertSame('bridged', $settingsByFamily['6']['mode']);
            }
        }
    }
}
