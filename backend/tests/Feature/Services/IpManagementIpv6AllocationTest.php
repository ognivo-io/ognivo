<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Actions\Ipam\AllocateIpAction;
use App\Audit\AuditAction;
use App\Enums\IpAllocationStatus;
use App\Enums\NetworkStatus;
use App\Exceptions\IpPoolExhaustedException;
use App\Models\AuditLog;
use App\Models\Host;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\User;
use App\Models\VirtualMachine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class IpManagementIpv6AllocationTest extends TestCase
{
    use RefreshDatabase;

    private AllocateIpAction $allocateIp;

    private Host $host;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->allocateIp = app(AllocateIpAction::class);

        $this->host = Host::create([
            'name' => 'ipv6-alloc-host',
            'endpoint_url' => 'https://127.0.0.1:8443',
            'driver' => 'fake',
            'is_active' => true,
            'total_cpu_cores' => 32,
            'total_ram_mb' => 65536,
        ]);
        $this->defaultPoolId = ensureDefaultPoolId($this->host->id);

        $this->user = User::factory()->create();
    }

    private int $defaultPoolId;

    private function createVm(string $name, array $overrides = []): VirtualMachine
    {
        return VirtualMachine::create(array_merge([
            'user_id' => $this->user->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => $this->defaultPoolId,
            'name' => $name,
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => 'provisioning',
            'network_status' => NetworkStatus::Unassigned,
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
            'os_image' => 'ubuntu/24.04',
        ], $overrides));
    }

    public function test_allocates_lowest_free_for_ipv4_and_ipv6_slash64_slash127_and_slash128(): void
    {
        $v4Pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'IPv4 Pool',
            'ip_version' => 4,
            'cidr' => '192.0.2.0/29',
            'first_usable' => '192.0.2.1',
            'last_usable' => '192.0.2.6',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
        ]);

        $v6Slash64 = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'IPv6 /64 Pool',
            'ip_version' => 6,
            'cidr' => '2001:db8:100::/64',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
        ]);

        $v6Slash127 = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'IPv6 /127 Pool',
            'ip_version' => 6,
            'cidr' => '2001:db8:200::/127',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
        ]);

        $v6Slash128 = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'IPv6 /128 Pool',
            'ip_version' => 6,
            'cidr' => '2001:db8:300::5/128',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
        ]);

        $vm1 = $this->createVm('vm-v4');
        $allocV4 = $this->allocateIp->handle($v4Pool, $vm1, $this->user);
        $this->assertSame('192.0.2.1', $allocV4->ip_string);
        $this->assertSame(4, $allocV4->ip_version);

        $vm2 = $this->createVm('vm-v6-64-a');
        $vm3 = $this->createVm('vm-v6-64-b');
        $alloc64A = $this->allocateIp->handle($v6Slash64, $vm2, $this->user);
        $alloc64B = $this->allocateIp->handle($v6Slash64, $vm3, $this->user);
        $this->assertSame('2001:db8:100::1', $alloc64A->ip_string);
        $this->assertSame('2001:db8:100::2', $alloc64B->ip_string);
        $this->assertSame(6, $alloc64A->ip_version);
        $this->assertSame(16, strlen((string) $alloc64A->getRawOriginal('address')));

        $vm4 = $this->createVm('vm-v6-127-a');
        $vm5 = $this->createVm('vm-v6-127-b');
        $alloc127A = $this->allocateIp->handle($v6Slash127, $vm4, $this->user);
        $alloc127B = $this->allocateIp->handle($v6Slash127, $vm5, $this->user);
        $this->assertSame('2001:db8:200::', $alloc127A->ip_string);
        $this->assertSame('2001:db8:200::1', $alloc127B->ip_string);

        $vm6 = $this->createVm('vm-v6-128');
        $alloc128 = $this->allocateIp->handle($v6Slash128, $vm6, $this->user);
        $this->assertSame('2001:db8:300::5', $alloc128->ip_string);
    }

    public function test_skips_excluded_ips_and_global_gateway_but_does_not_exclude_link_local_gateway(): void
    {
        $routedWithGlobalGw = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'Routed Global GW',
            'ip_version' => 6,
            'cidr' => '2001:db8:10::/64',
            'first_usable' => '2001:db8:10::1',
            'last_usable' => '2001:db8:10::10',
            'gateway' => '2001:db8:10::1',
            'excluded_ips' => ['2001:db8:10::2', '2001:0db8:0010:0000:0000:0000:0000:0003'],
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
        ]);

        $vm1 = $this->createVm('vm-gw-global');
        $alloc1 = $this->allocateIp->handle($routedWithGlobalGw, $vm1, $this->user);

        $this->assertSame('2001:db8:10::4', $alloc1->ip_string);
        $this->assertNotContains('2001:db8:10::1', $routedWithGlobalGw->fresh()?->excluded_ips ?? []);

        $bridgedWithLinkLocalGw = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'Bridged LinkLocal GW',
            'ip_version' => 6,
            'cidr' => '2001:db8:11::/64',
            'first_usable' => '2001:db8:11::1',
            'last_usable' => '2001:db8:11::10',
            'gateway' => 'fe80::1',
            'network_mode' => 'bridged',
            'parent_interface' => 'br0',
        ]);

        $vm2 = $this->createVm('vm-gw-ll');
        $alloc2 = $this->allocateIp->handle($bridgedWithLinkLocalGw, $vm2, $this->user);

        $this->assertSame('2001:db8:11::1', $alloc2->ip_string);
    }

    public function test_skips_active_cooling_and_reuses_expired_cooling_row(): void
    {
        $pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'Cooling Pool',
            'ip_version' => 6,
            'cidr' => '2001:db8:20::/64',
            'first_usable' => '2001:db8:20::1',
            'last_usable' => '2001:db8:20::10',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
            'cooldown_seconds' => 300,
        ]);

        // Active cooling at ::1 (should be skipped)
        IpAllocation::create([
            'pool_id' => $pool->id,
            'user_id' => $this->user->id,
            'address' => inet_pton('2001:db8:20::1'),
            'ip_string' => '2001:db8:20::1',
            'ip_version' => 6,
            'status' => IpAllocationStatus::Cooling,
            'allocated_at' => now()->subMinutes(10),
            'released_at' => now()->subSeconds(30),
        ]);

        // Expired cooling at ::2 (should be reused)
        $expiredRow = IpAllocation::create([
            'pool_id' => $pool->id,
            'user_id' => $this->user->id,
            'address' => inet_pton('2001:db8:20::2'),
            'ip_string' => '2001:db8:20::2',
            'ip_version' => 6,
            'status' => IpAllocationStatus::Cooling,
            'allocated_at' => now()->subHour(),
            'released_at' => now()->subSeconds(400),
        ]);

        $vm = $this->createVm('vm-reuse');
        $alloc = $this->allocateIp->handle($pool, $vm, $this->user);

        $this->assertSame($expiredRow->id, $alloc->id);
        $this->assertSame('2001:db8:20::2', $alloc->ip_string);
        $this->assertSame(IpAllocationStatus::Allocated, $alloc->status);
        $this->assertNull($alloc->released_at);
        $this->assertSame($vm->id, $alloc->virtual_machine_id);
    }

    public function test_slash64_allocation_uses_bounded_queries_without_range_enumeration(): void
    {
        $pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'Large /64 Pool',
            'ip_version' => 6,
            'cidr' => '2001:db8:30::/64',
            'gateway' => '2001:db8:30::1',
            'excluded_ips' => ['2001:db8:30::2', '2001:db8:30::3'],
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
        ]);

        $smallPool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'Small /120 Pool',
            'ip_version' => 6,
            'cidr' => '2001:db8:31::/120',
            'gateway' => '2001:db8:31::1',
            'excluded_ips' => ['2001:db8:31::2', '2001:db8:31::3'],
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
        ]);

        $vmSmall = $this->createVm('vm-small');
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->allocateIp->handle($smallPool, $vmSmall, $this->user);
        $smallQueries = DB::getQueryLog();

        $vmLarge = $this->createVm('vm-large');
        DB::flushQueryLog();
        $alloc = $this->allocateIp->handle($pool, $vmLarge, $this->user);
        $largeQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame('2001:db8:30::4', $alloc->ip_string);
        $this->assertSameSize($smallQueries, $largeQueries);
        $this->assertLessThanOrEqual(12, count($largeQueries));
        $this->assertSame(1, IpAllocation::where('pool_id', $pool->id)->count());
    }

    public function test_preserves_passed_mac_and_updates_only_ipv6_vm_columns(): void
    {
        $pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'MAC & Isolation Pool',
            'ip_version' => 6,
            'cidr' => '2001:db8:40::/64',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
        ]);

        $vm = $this->createVm('vm-dual-columns', [
            'ipv4_address' => '192.0.2.50',
            'network_status' => NetworkStatus::Observed,
        ]);

        $expectedMac = '02:54:aa:bb:cc:dd';
        $alloc = $this->allocateIp->handle($pool, $vm, $this->user, $expectedMac);

        $this->assertSame($expectedMac, $alloc->mac_address);
        $this->assertSame(6, $alloc->ip_version);

        $vm->refresh();
        $this->assertSame('192.0.2.50', $vm->ipv4_address);
        $this->assertSame(NetworkStatus::Observed, $vm->network_status);
        $this->assertSame('2001:db8:40::1', $vm->ipv6_address);
        $this->assertSame(NetworkStatus::Assigned, $vm->ipv6_network_status);

        $audit = AuditLog::where('action', AuditAction::IpAllocated->value)
            ->where('subject_id', $alloc->id)
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame(6, $audit->context['family'] ?? null);
    }

    public function test_exhausted_slash128_and_slash127_throw_ip_pool_exhausted_exception(): void
    {
        $pool128 = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'Exhausted /128',
            'ip_version' => 6,
            'cidr' => '2001:db8:50::1/128',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
        ]);

        $vm1 = $this->createVm('vm-128-1');
        $this->allocateIp->handle($pool128, $vm1, $this->user);

        $vm2 = $this->createVm('vm-128-2');
        try {
            $this->allocateIp->handle($pool128, $vm2, $this->user);
            $this->fail('Expected IpPoolExhaustedException for exhausted /128 pool.');
        } catch (IpPoolExhaustedException) {
            $this->addToAssertionCount(1);
        }

        $pool127 = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'Exhausted /127',
            'ip_version' => 6,
            'cidr' => '2001:db8:51::/127',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
        ]);

        $this->allocateIp->handle($pool127, $this->createVm('vm-127-1'), $this->user);
        $this->allocateIp->handle($pool127, $this->createVm('vm-127-2'), $this->user);

        $this->expectException(IpPoolExhaustedException::class);
        $this->allocateIp->handle($pool127, $this->createVm('vm-127-3'), $this->user);
    }
}
