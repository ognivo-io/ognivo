<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\IpAllocationStatus;
use App\Enums\NetworkStatus;
use App\Models\Host;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Services\SystemOverviewService;
use App\Services\UserQuotaService;
use App\States\Vm\Running;
use App\Support\Network\NetworkConstants;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class SystemOverviewIpv6Test extends TestCase
{
    use RefreshDatabase;

    private SystemOverviewService $overviewService;

    private UserQuotaService $quotaService;

    private Host $host;

    private User $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->overviewService = app(SystemOverviewService::class);
        $this->quotaService = app(UserQuotaService::class);

        $this->host = Host::create([
            'name' => 'overview-v6-host',
            'endpoint_url' => 'https://127.0.0.1:8443',
            'driver' => 'fake',
            'is_active' => true,
            'total_cpu_cores' => 64,
            'total_ram_mb' => 131072,
        ]);

        $this->tenant = User::factory()->create([
            'name' => 'Dual Stack Tenant',
            'email' => 'dualstack@test.local',
        ]);
    }

    public function test_get_stats_reports_per_family_totals_without_overflow_on_slash64_and_preserves_legacy_keys(): void
    {
        $v4Pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'IPv4 /29 Pool',
            'ip_version' => 4,
            'cidr' => '192.0.2.0/29',
            'gateway' => '192.0.2.1',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
        ]);

        $v6Slash64A = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'IPv6 /64 Pool A',
            'ip_version' => 6,
            'cidr' => '2001:db8:100::/64',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
        ]);

        $v6Slash64B = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'IPv6 /64 Pool B',
            'ip_version' => 6,
            'cidr' => '2001:db8:200::/64',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
        ]);

        $vm = VirtualMachine::create([
            'user_id' => $this->tenant->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'dual-vm-01',
            'incus_project' => 'user-'.$this->tenant->id,
            'instance_type' => 'virtual-machine',
            'status' => Running::class,
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
            'os_image' => 'ubuntu/24.04',
            'ipv4_address' => '192.0.2.2',
            'ipv6_address' => '2001:db8:100::1',
            'network_status' => NetworkStatus::Assigned,
            'ipv6_network_status' => NetworkStatus::Assigned,
        ]);

        IpAllocation::create([
            'pool_id' => $v4Pool->id,
            'virtual_machine_id' => $vm->id,
            'user_id' => $this->tenant->id,
            'address' => inet_pton('192.0.2.2'),
            'ip_string' => '192.0.2.2',
            'ip_version' => 4,
            'mac_address' => '02:54:00:00:01:01',
            'status' => IpAllocationStatus::Allocated->value,
            'allocated_at' => now(),
        ]);

        IpAllocation::create([
            'pool_id' => $v6Slash64A->id,
            'virtual_machine_id' => $vm->id,
            'user_id' => $this->tenant->id,
            'address' => inet_pton('2001:db8:100::1'),
            'ip_string' => '2001:db8:100::1',
            'ip_version' => 6,
            'mac_address' => '02:54:00:00:01:01',
            'status' => IpAllocationStatus::Allocated->value,
            'allocated_at' => now(),
        ]);

        IpAllocation::create([
            'pool_id' => $v6Slash64B->id,
            'virtual_machine_id' => null,
            'user_id' => $this->tenant->id,
            'address' => inet_pton('2001:db8:200::1'),
            'ip_string' => '2001:db8:200::1',
            'ip_version' => 6,
            'mac_address' => '02:54:00:00:01:02',
            'status' => IpAllocationStatus::Cooling->value,
            'allocated_at' => now()->subHour(),
            'released_at' => now()->subSeconds(30),
        ]);

        $stats = $this->overviewService->getStats();

        // Legacy keys preserved
        $this->assertSame(1, $stats['total_vms']);
        $this->assertSame(1, $stats['running_vms']);
        $this->assertSame(3, $stats['total_ips']);
        $this->assertSame(2, $stats['allocated_ips']);
        $this->assertSame(3, $stats['total_pools']);

        // Per-family breakdown
        $this->assertArrayHasKey('ips_by_family', $stats);
        $this->assertSame([
            'total_pools' => 1,
            'total_ips' => 5, // 192.0.2.1..6 (6) minus gateway .1 (1) = 5 usable
            'allocated_ips' => 1,
            'cooling_ips' => 0,
            'free_ips' => 4,
            'has_free' => true,
            'capped' => false,
        ], $stats['ips_by_family'][4]);

        $this->assertSame([
            'total_pools' => 2,
            'total_ips' => NetworkConstants::JS_SAFE_MAX_INT,
            'allocated_ips' => 1,
            'cooling_ips' => 1,
            'free_ips' => NetworkConstants::JS_SAFE_MAX_INT,
            'has_free' => true,
            'capped' => true,
        ], $stats['ips_by_family'][6]);
    }

    public function test_get_stats_and_quota_metrics_search_vms_by_ipv6_address(): void
    {
        $vm1 = VirtualMachine::create([
            'user_id' => $this->tenant->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'alpha-node',
            'incus_project' => 'user-'.$this->tenant->id,
            'instance_type' => 'virtual-machine',
            'status' => Running::class,
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
            'os_image' => 'ubuntu/24.04',
            'ipv4_address' => '192.0.2.10',
            'ipv6_address' => '2001:db8:abcd::42',
            'network_status' => NetworkStatus::Assigned,
            'ipv6_network_status' => NetworkStatus::Assigned,
        ]);

        VirtualMachine::create([
            'user_id' => $this->tenant->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'beta-node',
            'incus_project' => 'user-'.$this->tenant->id,
            'instance_type' => 'virtual-machine',
            'status' => Running::class,
            'cpu_cores' => 4,
            'ram_mb' => 4096,
            'disk_gb' => 40,
            'os_image' => 'ubuntu/24.04',
            'ipv4_address' => '192.0.2.11',
            'ipv6_address' => '2001:db8:ef01::99',
            'network_status' => NetworkStatus::Assigned,
            'ipv6_network_status' => NetworkStatus::Assigned,
        ]);

        // Partial IPv6 search matches only vm1
        $overviewPartial = $this->overviewService->getStats(['search' => '2001:db8:abcd']);
        $this->assertSame(1, $overviewPartial['total_vms']);
        $this->assertSame($vm1->cpu_cores, $overviewPartial['allocated_cpu_cores']);

        // Expanded uppercase IPv6 search matches only vm1
        $overviewExpanded = $this->overviewService->getStats([
            'search' => '2001:0DB8:ABCD:0000:0000:0000:0000:0042',
        ]);
        $this->assertSame(1, $overviewExpanded['total_vms']);
        $this->assertSame($vm1->ram_mb, $overviewExpanded['allocated_ram_mb']);

        // UserQuotaService search by partial and expanded IPv6
        $quotaPartial = $this->quotaService->getMetrics($this->tenant, ['search' => '2001:db8:abcd']);
        $this->assertSame(1, $quotaPartial['usage']['vms']);
        $this->assertSame(2, $quotaPartial['usage']['cpu_cores']);

        $quotaExpanded = $this->quotaService->getMetrics($this->tenant, [
            'search' => '2001:0DB8:EF01:0000:0000:0000:0000:0099',
        ]);
        $this->assertSame(1, $quotaExpanded['usage']['vms']);
        $this->assertSame(4, $quotaExpanded['usage']['cpu_cores']);
    }
}
