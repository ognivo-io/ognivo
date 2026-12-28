<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Audit\AuditContext;
use App\Enums\Image\CapabilitiesSource;
use App\Enums\Image\SshServerMode;
use App\Jobs\ProvisionVmJob;
use App\Models\Host;
use App\Models\HostStoragePool;
use App\Models\Image;
use App\Models\ImageTypeProfile;
use App\Models\IpPool;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\UserQuota;
use App\Models\VirtualMachine;
use App\Models\VpsPlan;
use App\Models\VpsPlanVersion;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class TenantCustomResourcesSettingTest extends TestCase
{
    use AuditAssertionTrait;
    use RefreshDatabase;

    private User $admin;

    private User $customer;

    private Host $host;

    private HostStoragePool $storagePool;

    private IpPool $pool;

    private VpsPlan $vmPlan;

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

        app(AuditContext::class)->setRequestId('req-tenant-custom-res-test');
        HypervisorManager::fake(new FakeHypervisorDriver);

        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $customerRole = Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

        $this->admin = User::factory()->create([
            'status' => 'active',
            'project_name' => 'proj-admin-cr',
        ]);
        $this->admin->assignRole($adminRole);

        UserQuota::create([
            'user_id' => $this->admin->id,
            'max_vms' => -1,
            'max_cpu_cores' => -1,
            'max_ram_mb' => -1,
            'max_storage_gb' => -1,
            'max_ips' => -1,
        ]);

        $this->customer = User::factory()->create([
            'status' => 'active',
            'project_name' => 'proj-customer-cr',
        ]);
        $this->customer->assignRole($customerRole);

        UserQuota::create([
            'user_id' => $this->customer->id,
            'max_vms' => 10,
            'max_cpu_cores' => 8,
            'max_ram_mb' => 8192,
            'max_storage_gb' => 100,
            'max_ips' => 10,
        ]);

        $this->host = Host::factory()->create([
            'name' => 'cr-setting-host',
            'endpoint_url' => 'https://127.0.0.1:8443',
            'driver' => 'fake',
            'status' => 'ok',
            'is_active' => true,
            'total_cpu_cores' => 32,
            'total_ram_mb' => 65536,
            'capacity_source' => 'discovered',
            'capacity_synced_at' => now(),
            'auto_attach_images' => false,
        ]);

        $this->storagePool = $this->host->storagePools()->firstOrFail();

        $this->pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'cr-setting-v4-pool',
            'ip_version' => 4,
            'cidr' => '203.0.113.0/28',
            'first_usable' => '203.0.113.2',
            'last_usable' => '203.0.113.14',
            'gateway' => '203.0.113.1',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
            'active' => true,
            'is_public' => true,
        ]);

        /** @var VpsPlan $plan */
        $plan = VpsPlan::factory()->published()->create();
        /** @var VpsPlanVersion $version */
        $version = VpsPlanVersion::factory()->published()->create([
            'vps_plan_id' => $plan->id,
            'version' => 1,
            'instance_type' => 'virtual-machine',
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
        ]);
        $plan->forceFill(['current_version_id' => $version->id])->save();
        $this->vmPlan = $plan->fresh() ?? $plan;

        $this->image = Image::create([
            'name' => 'images:ubuntu/24.04-cr-test',
            'alias' => 'Ubuntu 24.04 CR Test',
            'source' => 'https://images.linuxcontainers.org',
            'protocol' => 'simplestreams',
            'os_type' => 'linux',
            'enabled' => true,
        ]);
        $this->image->hosts()->syncWithoutDetaching([$this->host->id]);

        ImageTypeProfile::updateOrCreate(
            ['image_id' => $this->image->id, 'instance_type' => 'virtual-machine'],
            [
                'has_cloud_init' => true,
                'has_agent' => false,
                'ssh_server' => SshServerMode::Present,
                'default_user' => 'ubuntu',
                'capabilities_source' => CapabilitiesSource::Declared,
                'is_usable' => true,
            ],
        );
        ImageTypeProfile::updateOrCreate(
            ['image_id' => $this->image->id, 'instance_type' => 'container'],
            [
                'has_cloud_init' => true,
                'has_agent' => false,
                'ssh_server' => SshServerMode::Present,
                'default_user' => 'ubuntu',
                'capabilities_source' => CapabilitiesSource::Declared,
                'is_usable' => true,
            ],
        );
    }

    protected function tearDown(): void
    {
        HypervisorManager::resetFake();

        parent::tearDown();
    }

    public function test_allow_tenant_custom_resources_defaults_to_false_and_is_exposed_for_users(): void
    {
        $this->assertFalse(SystemSetting::isTenantCustomResourcesAllowed());

        $this->actingAs($this->admin)
            ->getJson('/api/v1/admin/settings')
            ->assertOk()
            ->assertJsonPath('settings.allow_tenant_custom_resources', false);

        $this->actingAs($this->customer)
            ->getJson('/api/v1/settings/public')
            ->assertOk()
            ->assertJsonPath('allow_tenant_custom_resources', false);
    }

    public function test_admin_settings_endpoint_validates_updates_exposes_and_audits_allow_tenant_custom_resources(): void
    {
        $this->actingAs($this->customer)
            ->putJson('/api/v1/admin/settings', ['allow_tenant_custom_resources' => true])
            ->assertForbidden();

        $this->actingAs($this->admin)
            ->putJson('/api/v1/admin/settings', ['allow_tenant_custom_resources' => 'not-a-bool'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['allow_tenant_custom_resources']);

        $this->actingAs($this->admin)
            ->putJson('/api/v1/admin/settings', ['allow_tenant_custom_resources' => true])
            ->assertOk()
            ->assertJsonPath('settings.allow_tenant_custom_resources', true);

        $this->assertTrue(SystemSetting::isTenantCustomResourcesAllowed());

        $this->actingAs($this->customer)
            ->getJson('/api/v1/settings/public')
            ->assertOk()
            ->assertJsonPath('allow_tenant_custom_resources', true);

        $auditEnableRow = $this->assertAuditRow(
            action: 'settings.updated',
            outcome: 'success',
            tenantUserId: null,
            visibility: 'admin',
        );
        $enableCtx = json_decode((string) $auditEnableRow->context, true);
        $this->assertIsArray($enableCtx);
        $this->assertSame(['old' => false, 'new' => true], $enableCtx['diff']['allow_tenant_custom_resources'] ?? null);
    }

    public function test_tenant_can_create_custom_vm_and_container_with_host_id_only_when_enabled(): void
    {
        Queue::fake([ProvisionVmJob::class]);

        // Disabled by default -> 422 RESOURCE_OVERRIDE_NOT_ALLOWED
        $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'tenant-custom-blocked',
                'instance_type' => 'virtual-machine',
                'cpu_cores' => 2,
                'ram_mb' => 2048,
                'disk_gb' => 20,
                'os_image' => $this->image->name,
                'host_id' => $this->host->id,
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'RESOURCE_OVERRIDE_NOT_ALLOWED');

        // Enable setting
        $this->actingAs($this->admin)
            ->putJson('/api/v1/admin/settings', ['allow_tenant_custom_resources' => true])
            ->assertOk();

        // Tenant can now create custom VM with explicit host_id
        $vmResp = $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'tenant-custom-vm',
                'instance_type' => 'virtual-machine',
                'cpu_cores' => 2,
                'ram_mb' => 2048,
                'disk_gb' => 20,
                'os_image' => $this->image->name,
                'host_id' => $this->host->id,
            ]);
        $vmResp->assertStatus(202);
        $vm = VirtualMachine::where('name', 'tenant-custom-vm')->firstOrFail();
        $this->assertNull($vm->vps_plan_version_id);
        $this->assertSame(2, $vm->cpu_cores);
        $this->assertSame(2048, $vm->ram_mb);
        $this->assertSame(20, $vm->disk_gb);

        // Tenant can also create custom container
        $ctResp = $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'tenant-custom-ct',
                'instance_type' => 'container',
                'cpu_cores' => 1,
                'ram_mb' => 1024,
                'disk_gb' => 10,
                'os_image' => $this->image->name,
                'host_id' => $this->host->id,
            ]);
        $ctResp->assertStatus(202);

        // Admin-only fields remain forbidden for tenant even when setting is enabled
        foreach ([
            ['host_storage_pool_id' => $this->storagePool->id],
            ['net_download_mbps' => 100],
            ['net_upload_mbps' => 100],
        ] as $idx => $extra) {
            $this->actingAs($this->customer)
                ->postJson('/api/v1/vms', array_merge([
                    'name' => "tenant-forbidden-{$idx}",
                    'instance_type' => 'virtual-machine',
                    'cpu_cores' => 1,
                    'ram_mb' => 1024,
                    'disk_gb' => 10,
                    'os_image' => $this->image->name,
                    'host_id' => $this->host->id,
                ], $extra))
                ->assertStatus(422)
                ->assertJsonPath('code', 'RESOURCE_OVERRIDE_NOT_ALLOWED');
        }

        // Tenant cannot override a plan's resources even when setting is enabled
        $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'tenant-plan-override',
                'vps_plan_id' => $this->vmPlan->id,
                'cpu_cores' => 4,
                'os_image' => $this->image->name,
                'host_id' => $this->host->id,
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'RESOURCE_OVERRIDE_NOT_ALLOWED');
    }

    public function test_tenant_custom_create_enforces_quotas_and_virtualization_mode_flags(): void
    {
        Queue::fake([ProvisionVmJob::class]);

        $this->actingAs($this->admin)
            ->putJson('/api/v1/admin/settings', ['allow_tenant_custom_resources' => true])
            ->assertOk();

        // Exceeds customer quota (max_cpu_cores = 8)
        $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'tenant-over-quota',
                'instance_type' => 'virtual-machine',
                'cpu_cores' => 16,
                'ram_mb' => 2048,
                'disk_gb' => 20,
                'os_image' => $this->image->name,
                'host_id' => $this->host->id,
            ])
            ->assertStatus(422);

        // Disable containers on platform -> custom container create rejected
        $this->actingAs($this->admin)
            ->putJson('/api/v1/admin/settings', ['allow_containers' => false])
            ->assertOk();

        $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'tenant-ct-disabled',
                'instance_type' => 'container',
                'cpu_cores' => 1,
                'ram_mb' => 1024,
                'disk_gb' => 10,
                'os_image' => $this->image->name,
                'host_id' => $this->host->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['instance_type']);
    }
}
