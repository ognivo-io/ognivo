<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Host;
use App\Models\Image;
use App\Models\IpPool;
use App\Models\User;
use App\Models\UserQuota;
use App\Models\VpsPlan;
use App\Models\VpsPlanVersion;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class BackwardCompatibilityIpv4ApiTest extends TestCase
{
    use RefreshDatabase;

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

        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

        $this->tenant = User::factory()->create([
            'email' => 'compat-tenant@test.local',
            'status' => 'active',
        ]);
        $this->tenant->assignRole('customer');

        UserQuota::create([
            'user_id' => $this->tenant->id,
            'max_vms' => 5,
            'max_cpu_cores' => 16,
            'max_ram_mb' => 32768,
            'max_storage_gb' => 500,
            'max_ips' => 5,
        ]);

        RateLimiter::clear('vm-actions:'.$this->tenant->id);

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

    public function test_omitting_ip_families_when_both_v4_and_v6_pools_exist_preserves_ipv4_only_response_shape(): void
    {
        Queue::fake();

        $host = Host::create([
            'name' => 'compat-dual-pool-host',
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

        // Create IPv6 pool FIRST so it has a lower id than the IPv4 pool
        IpPool::create([
            'host_id' => $host->id,
            'name' => 'Lower ID IPv6 Pool',
            'ip_version' => 6,
            'cidr' => '2001:db8:300::/64',
            'first_usable' => '2001:db8:300::10',
            'last_usable' => '2001:db8:300::ff',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
            'active' => true,
        ]);

        IpPool::create([
            'host_id' => $host->id,
            'name' => 'Higher ID IPv4 Pool',
            'ip_version' => 4,
            'cidr' => '198.51.100.0/24',
            'first_usable' => '198.51.100.10',
            'last_usable' => '198.51.100.50',
            'gateway' => '198.51.100.1',
            'dns_servers' => ['1.1.1.1', '8.8.8.8'],
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
            'active' => true,
        ]);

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

        $createRes = $this->actingAs($this->tenant)
            ->postJson('/api/v1/vms', [
                'name' => 'compat-ipv4-vm',
                'vps_plan_id' => $plan->id,
                'os_image' => 'ubuntu/24.04',
            ]);

        $createRes->assertStatus(202)
            ->assertJsonPath('virtual_machine.ipv4_address', '198.51.100.10')
            ->assertJsonPath('virtual_machine.ipv6_address', null)
            ->assertJsonPath('virtual_machine.network_status', 'assigned')
            ->assertJsonPath('virtual_machine.ipv6_network_status', null)
            ->assertJsonPath('virtual_machine.network.primary.address', '198.51.100.10')
            ->assertJsonPath('virtual_machine.network.primary.family', 4)
            ->assertJsonPath('virtual_machine.network.primary.status', 'assigned')
            ->assertJsonPath('virtual_machine.network.settings', [
                'prefix' => 24,
                'gateway' => '198.51.100.1',
                'dns' => ['1.1.1.1', '8.8.8.8'],
                'mode' => 'routed',
            ])
            ->assertJsonCount(1, 'virtual_machine.network.addresses')
            ->assertJsonPath('virtual_machine.network.addresses.0', [
                'family' => 4,
                'address' => '198.51.100.10',
                'observed_address' => null,
                'observed_addresses' => [],
                'status' => 'assigned',
                'prefix' => 24,
                'gateway' => '169.254.0.1',
            ])
            ->assertJsonPath('virtual_machine.network.settings_by_family', [
                '4' => [
                    'prefix' => 24,
                    'gateway' => '169.254.0.1',
                    'dns' => ['1.1.1.1', '8.8.8.8'],
                    'mode' => 'routed',
                ],
            ])
            ->assertJsonPath('virtual_machine.network.summary_status', 'assigned');

        $vmId = (int) $createRes->json('virtual_machine.id');

        $showRes = $this->actingAs($this->tenant)->getJson("/api/v1/vms/{$vmId}");
        $showRes->assertOk()
            ->assertJsonPath('ipv4_address', '198.51.100.10')
            ->assertJsonPath('ipv6_address', null)
            ->assertJsonPath('ipv6_network_status', null)
            ->assertJsonCount(1, 'network.addresses')
            ->assertJsonPath('network.primary.address', '198.51.100.10')
            ->assertJsonPath('network.primary.family', 4)
            ->assertJsonPath('network.summary_status', 'assigned');
    }
}
