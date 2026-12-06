<?php

declare(strict_types=1);

namespace Tests\Feature\Provisioning;

use App\Actions\Vm\ProvisionInstanceAction;
use App\DTO\Vm\CreateVmDTO;
use App\Enums\IpAllocationStatus;
use App\Models\Host;
use App\Models\Image;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\User;
use App\Models\UserQuota;
use App\Services\HostSelector;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class Ipv4OnlyWithLowerIdIpv6PoolRegressionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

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

        $this->user = User::factory()->create([
            'status' => 'active',
        ]);

        UserQuota::create([
            'user_id' => $this->user->id,
            'max_vms' => 5,
            'max_cpu_cores' => 16,
            'max_ram_mb' => 32768,
            'max_storage_gb' => 500,
            'max_ips' => 5,
        ]);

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

    private function createActiveHost(string $name): Host
    {
        $host = Host::create([
            'name' => $name,
            'endpoint_url' => 'https://127.0.0.1:8443',
            'driver' => 'fake',
            'status' => 'ok',
            'is_active' => true,
            'total_cpu_cores' => 64,
            'total_ram_mb' => 131072,
            'total_storage_gb' => 4000,
            'capacity_source' => 'discovered',
            'capacity_synced_at' => now(),
        ]);

        $host->images()->syncWithoutDetaching([$this->image->id]);

        return $host;
    }

    public function test_ipv4_only_provisioning_ignores_lower_id_ipv6_pool_and_allocates_from_ipv4_pool(): void
    {
        Queue::fake();

        $host = $this->createActiveHost('dual-pool-host');

        // Pool A: IPv6 pool created FIRST so it has a lower id
        $poolA = IpPool::create([
            'host_id' => $host->id,
            'name' => 'IPv6 Pool A',
            'ip_version' => 6,
            'cidr' => '2001:db8:100::/64',
            'first_usable' => '2001:db8:100::1',
            'last_usable' => '2001:db8:100::ff',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
            'active' => true,
        ]);

        // Pool B: IPv4 pool created SECOND so it has a higher id
        $poolB = IpPool::create([
            'host_id' => $host->id,
            'name' => 'IPv4 Pool B',
            'ip_version' => 4,
            'cidr' => '192.0.2.0/24',
            'first_usable' => '192.0.2.10',
            'last_usable' => '192.0.2.50',
            'gateway' => '192.0.2.1',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
            'active' => true,
        ]);

        $this->assertLessThan($poolB->id, $poolA->id);

        /** @var ProvisionInstanceAction $service */
        $service = app(ProvisionInstanceAction::class);

        $vm = $service->handle($this->user, CreateVmDTO::fromArray([
            'name' => 'ipv4-only-vm',
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
            'os_image' => 'ubuntu/24.04',
            'instance_type' => 'virtual-machine',
        ]))->instance;

        $vm->refresh();

        $this->assertNotNull($vm->ipv4_address);
        $this->assertNull($vm->ipv6_address);
        $this->assertNull($vm->ipv6_network_status);
        $this->assertSame(0, $poolA->allocations()->count());
        $this->assertSame(1, $poolB->allocations()->count());

        $allocation = IpAllocation::query()
            ->where('virtual_machine_id', $vm->id)
            ->where('status', IpAllocationStatus::Allocated->value)
            ->first();

        $this->assertNotNull($allocation);
        $this->assertSame($poolB->id, $allocation->pool_id);
        $this->assertSame(4, $allocation->ip_version);
    }

    public function test_host_with_only_ipv6_pool_is_not_selected_for_ipv4_only_provisioning(): void
    {
        Queue::fake();

        $host = $this->createActiveHost('ipv6-only-host');

        IpPool::create([
            'host_id' => $host->id,
            'name' => 'IPv6 Only Pool',
            'ip_version' => 6,
            'cidr' => '2001:db8:200::/64',
            'first_usable' => '2001:db8:200::1',
            'last_usable' => '2001:db8:200::ff',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
            'active' => true,
        ]);

        /** @var HostSelector $selector */
        $selector = app(HostSelector::class);

        $this->assertFalse($selector->hostHasFreeIpPool($host));

        $selected = $selector->select([
            'os_image' => 'ubuntu/24.04',
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
        ]);

        $this->assertNull($selected);

        /** @var ProvisionInstanceAction $service */
        $service = app(ProvisionInstanceAction::class);

        $this->expectException(ValidationException::class);

        $service->handle($this->user, CreateVmDTO::fromArray([
            'name' => 'ipv4-only-should-fail',
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
            'os_image' => 'ubuntu/24.04',
            'instance_type' => 'virtual-machine',
        ]))->instance;
    }
}
