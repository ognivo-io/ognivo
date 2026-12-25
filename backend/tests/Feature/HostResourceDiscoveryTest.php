<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTO\Host\HostResourcesDTO;
use App\DTO\Host\UpdateHostDTO;
use App\Enums\Hypervisor\CapacitySource;
use App\Models\Host;
use App\Models\User;
use App\Services\HostNodeService;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\IncusTrustService;
use App\Services\PanelCertificateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class HostResourceDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
    }

    protected function tearDown(): void
    {
        HypervisorManager::resetFake();
        parent::tearDown();
    }

    public function test_driver_parses_realistic_incus_resources_responses(): void
    {
        app(PanelCertificateService::class)->generate(365);

        $host = Host::create([
            'name' => 'incus-discovery-node',
            'endpoint_url' => 'https://192.168.10.50:8443',
            'driver' => 'incus',
            'server_fingerprint' => 'test-fp',
            'server_public_key_pin' => 'pin-sha256:test',
            'capacity_source' => 'unknown',
            'is_active' => true,
        ]);

        $mockResourcesJson = [
            'type' => 'sync',
            'status' => 'Success',
            'status_code' => 200,
            'metadata' => [
                'cpu' => [
                    'total' => 16,
                    'sockets' => [
                        [
                            'name' => 'CPU 0',
                            'threads' => 16,
                        ],
                    ],
                ],
                'memory' => [
                    'total' => 34359738368, // 32 GB = 32768 MB
                    'used' => 8589934592,
                ],
            ],
        ];

        $mockStoragePoolsJson = [
            'type' => 'sync',
            'status' => 'Success',
            'status_code' => 200,
            'metadata' => [
                [
                    'name' => 'default',
                    'driver' => 'zfs',
                    'status' => 'Created',
                    'config' => [],
                ],
            ],
        ];

        $mockStorageResourcesJson = [
            'type' => 'sync',
            'status' => 'Success',
            'status_code' => 200,
            'metadata' => [
                'space' => [
                    'total' => 1073741824000, // 1000 GB
                    'used' => 214748364800,
                ],
            ],
        ];

        Http::fake([
            'https://192.168.10.50:8443/1.0/resources' => Http::response($mockResourcesJson, 200),
            'https://192.168.10.50:8443/1.0/storage-pools?recursion=1' => Http::response($mockStoragePoolsJson, 200),
            'https://192.168.10.50:8443/1.0/storage-pools/default/resources' => Http::response($mockStorageResourcesJson, 200),
        ]);

        /** @var HostNodeService $service */
        $service = app(HostNodeService::class);
        $updatedHost = $service->syncHostResources($host);

        $this->assertSame(16, $updatedHost->total_cpu_cores);
        $this->assertSame(32768, $updatedHost->total_ram_mb);
        $this->assertSame(1000, $updatedHost->storagePools()->where('name', 'default')->firstOrFail()->total_gb);
        $this->assertSame(CapacitySource::Discovered, $updatedHost->capacity_source);
        $this->assertNotNull($updatedHost->capacity_synced_at);
    }

    public function test_onboarding_discovery_failure_leaves_totals_at_zero_and_unknown(): void
    {
        $fakeDriver = new FakeHypervisorDriver;
        $fakeDriver->shouldFail['getHostResources'] = true;
        HypervisorManager::fake($fakeDriver);

        $host = Host::create([
            'name' => 'failing-host',
            'endpoint_url' => 'https://10.99.99.1:8443',
            'driver' => 'fake',
            'total_cpu_cores' => 0,
            'total_ram_mb' => 0,
            'capacity_source' => 'unknown',
        ]);

        /** @var IncusTrustService $trustService */
        $trustService = app(IncusTrustService::class);
        $trustService->discoverAndSetHostCapacity($host);

        $host->refresh();
        $this->assertSame(0, $host->total_cpu_cores);
        $this->assertSame(0, $host->total_ram_mb);
        $this->assertSame(CapacitySource::Unknown, $host->capacity_source);
        $this->assertNull($host->capacity_synced_at);
    }

    public function test_sync_never_overwrites_manual_capacity(): void
    {
        $fakeDriver = new FakeHypervisorDriver;
        HypervisorManager::fake($fakeDriver);

        $host = Host::create([
            'name' => 'manual-capacity-host',
            'endpoint_url' => 'https://10.99.99.2:8443',
            'driver' => 'fake',
            'total_cpu_cores' => 128,
            'total_ram_mb' => 524288,
            'capacity_source' => 'manual',
        ]);

        $this->artisan('hosts:sync-resources', ['host' => (string) $host->id])
            ->expectsOutputToContain('manual')
            ->assertSuccessful();

        $host->refresh();
        $this->assertSame(128, $host->total_cpu_cores);
        $this->assertSame(524288, $host->total_ram_mb);
        $this->assertSame(CapacitySource::Manual, $host->capacity_source);
        $this->assertSame(2, $host->storagePools()->count());
    }

    public function test_manual_edit_flips_capacity_source_to_manual(): void
    {
        $host = Host::create([
            'name' => 'discovered-host',
            'endpoint_url' => 'https://10.99.99.3:8443',
            'driver' => 'fake',
            'total_cpu_cores' => 16,
            'total_ram_mb' => 32768,
            'capacity_source' => 'discovered',
        ]);

        /** @var HostNodeService $service */
        $service = app(HostNodeService::class);
        $service->update($host, new UpdateHostDTO(
            name: 'discovered-host-renamed',
            endpointUrl: $host->endpoint_url,
            totalCpuCores: 12,
        ));

        $host->refresh();
        $this->assertSame(12, $host->total_cpu_cores);
        $this->assertSame(CapacitySource::Manual, $host->capacity_source);
    }

    public function test_manual_capacity_exceeding_physical_hardware_is_rejected_with_validation_error(): void
    {
        $fakeDriver = new FakeHypervisorDriver;
        $fakeDriver->hostResources = new HostResourcesDTO(16, 32768, '6.0.3');
        HypervisorManager::fake($fakeDriver);

        $host = Host::create([
            'name' => 'physical-cap-host',
            'endpoint_url' => 'https://10.99.99.5:8443',
            'driver' => 'fake',
            'total_cpu_cores' => 16,
            'total_ram_mb' => 32768,
            'capacity_source' => 'discovered',
        ]);

        $response = $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/v1/admin/hosts/{$host->id}", [
                'name' => 'physical-cap-host',
                'endpoint_url' => $host->endpoint_url,
                'total_cpu_cores' => 24,
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['total_cpu_cores']);

        $host->refresh();
        $this->assertSame(16, $host->total_cpu_cores);
        $this->assertSame(CapacitySource::Discovered, $host->capacity_source);
    }

    public function test_admin_api_endpoint_sync_resources(): void
    {
        $fakeDriver = new FakeHypervisorDriver;
        HypervisorManager::fake($fakeDriver);

        $host = Host::create([
            'name' => 'api-sync-host',
            'endpoint_url' => 'https://10.99.99.4:8443',
            'driver' => 'fake',
            'total_cpu_cores' => 0,
            'total_ram_mb' => 0,
            'capacity_source' => 'unknown',
            'is_active' => true,
        ]);

        $response = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/hosts/{$host->id}/sync-resources");

        $response->assertOk()
            ->assertJsonPath('host.capacity.source', 'discovered')
            ->assertJsonPath('host.total_cpu_cores', 32)
            ->assertJsonPath('host.total_ram_mb', 65536)
            ->assertJsonPath('host.capacity.disk.total', 6000)
            ->assertJsonPath('newly_discovered_pools_count', 2);

        $host->refresh();
        $this->assertSame(CapacitySource::Discovered, $host->capacity_source);
    }

    public function test_api_sync_resources_preserves_manual_compute_capacity_while_syncing_storage_pools(): void
    {
        $fakeDriver = new FakeHypervisorDriver;
        HypervisorManager::fake($fakeDriver);

        $host = Host::create([
            'name' => 'api-manual-sync-host',
            'endpoint_url' => 'https://10.99.99.6:8443',
            'driver' => 'fake',
            'total_cpu_cores' => 12,
            'total_ram_mb' => 16384,
            'capacity_source' => 'manual',
            'is_active' => true,
        ]);

        $response = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/hosts/{$host->id}/sync-resources");

        $response->assertOk()
            ->assertJsonPath('host.capacity.source', 'manual')
            ->assertJsonPath('host.total_cpu_cores', 12)
            ->assertJsonPath('host.total_ram_mb', 16384)
            ->assertJsonPath('newly_discovered_pools_count', 2);

        $host->refresh();
        $this->assertSame(CapacitySource::Manual, $host->capacity_source);
        $this->assertSame(12, $host->total_cpu_cores);
        $this->assertSame(16384, $host->total_ram_mb);
        $this->assertSame(2, $host->storagePools()->count());
    }

    public function test_host_node_resource_exposes_reserved_and_usable_cpu_and_ram(): void
    {
        config([
            'provisioning.host_cpu_reserve_cores' => 2,
            'provisioning.host_ram_reserve_mb' => 4096,
        ]);

        $host = Host::create([
            'name' => 'reserved-host',
            'endpoint_url' => 'https://10.99.99.7:8443',
            'driver' => 'fake',
            'total_cpu_cores' => 8,
            'total_ram_mb' => 16384,
            'capacity_source' => 'discovered',
            'is_active' => true,
        ]);

        $response = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/admin/hosts?search=reserved-host');

        $response->assertOk()
            ->assertJsonPath('data.0.capacity.cpu.total', 8)
            ->assertJsonPath('data.0.capacity.cpu.reserved', 2)
            ->assertJsonPath('data.0.capacity.cpu.usable', 6)
            ->assertJsonPath('data.0.capacity.ram.total', 16384)
            ->assertJsonPath('data.0.capacity.ram.reserved', 4096)
            ->assertJsonPath('data.0.capacity.ram.usable', 12288);
    }
}
