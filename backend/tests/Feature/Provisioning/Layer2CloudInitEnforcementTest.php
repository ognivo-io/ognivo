<?php

declare(strict_types=1);

namespace Tests\Feature\Provisioning;

use App\Actions\Ipam\AllocateIpAction;
use App\Enums\Auth\TokenAbility;
use App\Enums\Image\CapabilitiesSource;
use App\Enums\Image\SshServerMode;
use App\Enums\NetworkStatus;
use App\Enums\Vm\InstanceType;
use App\Jobs\ProvisionVmJob;
use App\Jobs\ReinstallVmJob;
use App\Models\Host;
use App\Models\Image;
use App\Models\ImageTypeProfile;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\ServiceToken;
use App\Models\User;
use App\Models\UserQuota;
use App\Models\VirtualMachine;
use App\Models\VpsPlan;
use App\Models\VpsPlanVersion;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\Vps\VpsPlanChangeValidator;
use App\States\Vm\Running;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class Layer2CloudInitEnforcementTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    private User $admin;

    private string $serviceToken;

    private Host $bridgedHost;

    private Host $macvlanHost;

    private Host $routedHost;

    private Host $manualHost;

    private VpsPlan $vmPlan;

    private VpsPlan $containerPlan;

    private Image $noCloudInitImage;

    private Image $cloudInitImage;

    private FakeHypervisorDriver $driver;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.allow_fake_driver' => true,
            'provisioning.host_cpu_reserve_cores' => 0,
            'provisioning.host_ram_reserve_mb' => 0,
            'provisioning.host_disk_reserve_gb' => 0,
        ]);

        $this->driver = new FakeHypervisorDriver;
        HypervisorManager::fake($this->driver);

        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $this->customer = User::factory()->create(['status' => 'active', 'project_name' => 'proj-l2-customer']);
        $this->customer->assignRole('customer');

        $this->admin = User::factory()->create(['status' => 'active', 'project_name' => 'proj-l2-admin']);
        $this->admin->assignRole('admin');

        foreach ([$this->customer, $this->admin] as $user) {
            UserQuota::create([
                'user_id' => $user->id,
                'max_vms' => 20,
                'max_cpu_cores' => 64,
                'max_ram_mb' => 131072,
                'max_storage_gb' => 1000,
                'max_ips' => 20,
            ]);
        }

        $generatedToken = ServiceToken::generate(
            name: 'External Billing Test',
            abilities: [TokenAbility::VmsProvision->value, TokenAbility::VmsLifecycle->value],
        );
        $this->serviceToken = $generatedToken['plain_text_token'];

        $this->bridgedHost = $this->createHostWithPool('l2-bridged', 'bridged', '10.241.79.0/24', '10.241.79.10', '10.241.79.100', '10.241.79.1', 'incusbr0');
        $this->macvlanHost = $this->createHostWithPool('l2-macvlan', 'macvlan', '10.241.80.0/24', '10.241.80.10', '10.241.80.100', '10.241.80.1', 'eno1');
        $this->routedHost = $this->createHostWithPool('l3-routed', 'routed', '203.0.113.0/28', '203.0.113.2', '203.0.113.14', '203.0.113.1', 'eno1');
        $this->manualHost = $this->createHostWithPool('l2-manual', 'manual', '198.51.100.0/28', '198.51.100.2', '198.51.100.14', null, '');

        $this->vmPlan = $this->createPublishedPlan('virtual-machine');
        $this->containerPlan = $this->createPublishedPlan('container');

        $this->noCloudInitImage = $this->createImage('images:ubuntu/24.04-no-ci', hasCloudInit: false, cloudAlias: null);
        $this->cloudInitImage = $this->createImage('images:ubuntu/24.04-ci', hasCloudInit: true, cloudAlias: 'ubuntu/24.04/cloud');
    }

    protected function tearDown(): void
    {
        HypervisorManager::resetFake();
        parent::tearDown();
    }

    public function test_tenant_admin_and_external_create_reject_l2_without_cloud_init_before_allocation_or_hypervisor_call(): void
    {
        Queue::fake([ProvisionVmJob::class]);

        $hosts = [
            'bridged' => $this->bridgedHost,
            'macvlan' => $this->macvlanHost,
        ];
        $plans = [
            'virtual-machine' => $this->vmPlan,
            'container' => $this->containerPlan,
        ];

        foreach ($hosts as $mode => $host) {
            foreach ($plans as $type => $plan) {
                // Tenant create
                $this->flushHeaders()
                    ->actingAs($this->customer)
                    ->postJson('/api/v1/vms', [
                        'name' => "ten-{$mode}-".($type === 'virtual-machine' ? 'vm' : 'ct'),
                        'vps_plan_id' => $plan->id,
                        'os_image' => $this->noCloudInitImage->name,
                        'host_id' => $host->id,
                    ])
                    ->assertStatus(422)
                    ->assertJsonPath('code', 'IMAGE_CLOUD_INIT_REQUIRED')
                    ->assertJsonValidationErrors(['os_image']);

                // Admin plan-based create
                $this->actingAs($this->admin)
                    ->postJson('/api/v1/vms', [
                        'name' => "admp-{$mode}-".($type === 'virtual-machine' ? 'vm' : 'ct'),
                        'vps_plan_id' => $plan->id,
                        'os_image' => $this->noCloudInitImage->name,
                        'host_id' => $host->id,
                    ])
                    ->assertStatus(422)
                    ->assertJsonPath('code', 'IMAGE_CLOUD_INIT_REQUIRED')
                    ->assertJsonValidationErrors(['os_image']);

                // Admin custom-spec create
                $this->actingAs($this->admin)
                    ->postJson('/api/v1/vms', [
                        'name' => "admc-{$mode}-".($type === 'virtual-machine' ? 'vm' : 'ct'),
                        'instance_type' => $type,
                        'cpu_cores' => 1,
                        'ram_mb' => 1024,
                        'disk_gb' => 10,
                        'os_image' => $this->noCloudInitImage->name,
                        'host_id' => $host->id,
                    ])
                    ->assertStatus(422)
                    ->assertJsonPath('code', 'IMAGE_CLOUD_INIT_REQUIRED')
                    ->assertJsonValidationErrors(['os_image']);

                // External API create
                $this->withToken($this->serviceToken)
                    ->postJson('/api/v1/external/vms', [
                        'user_id' => $this->customer->id,
                        'name' => "ext-{$mode}-".($type === 'virtual-machine' ? 'vm' : 'ct'),
                        'vps_plan_id' => $plan->id,
                        'os_image' => $this->noCloudInitImage->name,
                        'host_id' => $host->id,
                    ])
                    ->assertStatus(422)
                    ->assertJsonPath('code', 'IMAGE_CLOUD_INIT_REQUIRED')
                    ->assertJsonValidationErrors(['os_image']);
            }
        }

        $this->assertSame(0, VirtualMachine::query()->count());
        $this->assertSame(0, IpAllocation::query()->count());
        $this->assertCount(0, $this->driver->instances);
        Queue::assertNotPushed(ProvisionVmJob::class);
    }

    public function test_reinstall_rejects_l2_without_cloud_init_on_tenant_admin_and_external_paths(): void
    {
        Queue::fake([ReinstallVmJob::class]);

        foreach (['bridged' => $this->bridgedHost, 'macvlan' => $this->macvlanHost] as $mode => $host) {
            $pool = IpPool::query()->where('host_id', $host->id)->firstOrFail();

            foreach ([InstanceType::VirtualMachine, InstanceType::Container] as $type) {
                $vm = $this->createRunningVmWithPool($host, $pool, $type, $this->cloudInitImage->name, "re-{$mode}-".($type->isVirtualMachine() ? 'vm' : 'ct'));

                // Explicit os_image without cloud-init: tenant, admin, external
                $this->flushHeaders()
                    ->actingAs($this->customer)
                    ->postJson("/api/v1/vms/{$vm->id}/action", [
                        'action' => 'reinstall',
                        'os_image' => $this->noCloudInitImage->name,
                    ])
                    ->assertStatus(422)
                    ->assertJsonPath('code', 'IMAGE_CLOUD_INIT_REQUIRED')
                    ->assertJsonValidationErrors(['os_image']);

                $this->actingAs($this->admin)
                    ->postJson("/api/v1/vms/{$vm->id}/action", [
                        'action' => 'reinstall',
                        'os_image' => $this->noCloudInitImage->name,
                    ])
                    ->assertStatus(422)
                    ->assertJsonPath('code', 'IMAGE_CLOUD_INIT_REQUIRED')
                    ->assertJsonValidationErrors(['os_image']);

                $this->withToken($this->serviceToken)
                    ->postJson("/api/v1/external/vms/{$vm->id}/action", [
                        'action' => 'reinstall',
                        'os_image' => $this->noCloudInitImage->name,
                    ])
                    ->assertStatus(422)
                    ->assertJsonPath('code', 'IMAGE_CLOUD_INIT_REQUIRED')
                    ->assertJsonValidationErrors(['os_image']);

                // Implicit current os_image whose profile was later changed to has_cloud_init = false
                $currentImage = $this->createImage("images:ubuntu/stale-{$mode}-{$type->value}", hasCloudInit: false, cloudAlias: null);
                $vm->forceFill(['os_image' => $currentImage->name])->save();

                $this->flushHeaders()
                    ->actingAs($this->customer)
                    ->postJson("/api/v1/vms/{$vm->id}/action", ['action' => 'reinstall'])
                    ->assertStatus(422)
                    ->assertJsonPath('code', 'IMAGE_CLOUD_INIT_REQUIRED')
                    ->assertJsonValidationErrors(['os_image']);

                $vm->refresh();
                $this->assertTrue($vm->status->equals(Running::class));
            }
        }

        $this->assertCount(0, $this->driver->instances);
        $this->assertCount(0, $this->driver->deletedInstances);
        Queue::assertNotPushed(ReinstallVmJob::class);
    }

    public function test_plan_change_and_ip_pool_update_cannot_bypass_l2_cloud_init_invariant(): void
    {
        $pool = IpPool::query()->where('host_id', $this->bridgedHost->id)->firstOrFail();
        $vm = $this->createRunningVmWithPool($this->bridgedHost, $pool, InstanceType::VirtualMachine, $this->cloudInitImage->name, 'guard-l2-vm');

        /** @var VpsPlanVersion $containerVersion */
        $containerVersion = $this->containerPlan->currentVersion;
        $result = app(VpsPlanChangeValidator::class)->validate($vm, $containerVersion, skipDriverAssessment: true);
        $this->assertFalse($result['can_submit']);
        $this->assertContains('INSTANCE_TYPE_MISMATCH', array_column($result['blocking_reasons'], 'code'));

        $this->actingAs($this->admin)
            ->putJson("/api/v1/admin/ip-pools/{$pool->id}", [
                'network_mode' => 'routed',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['network_mode']);
    }

    public function test_routed_container_without_cloud_init_and_manual_mode_behavior_are_unchanged(): void
    {
        Queue::fake([ProvisionVmJob::class]);

        // Routed container without cloud-init still succeeds (I3)
        $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'routed-ct-ok',
                'vps_plan_id' => $this->containerPlan->id,
                'os_image' => $this->noCloudInitImage->name,
                'host_id' => $this->routedHost->id,
            ])
            ->assertStatus(202)
            ->assertJsonPath('virtual_machine.name', 'routed-ct-ok');

        // Manual mode without cloud-init still rejects with IMAGE_CLOUD_INIT_REQUIRED (I3)
        $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'manual-ct-rejected',
                'vps_plan_id' => $this->containerPlan->id,
                'os_image' => $this->noCloudInitImage->name,
                'host_id' => $this->manualHost->id,
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'IMAGE_CLOUD_INIT_REQUIRED');

        // Manual mode with cloud-init still succeeds (I3)
        $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'manual-ct-ok',
                'vps_plan_id' => $this->containerPlan->id,
                'os_image' => $this->cloudInitImage->name,
                'host_id' => $this->manualHost->id,
            ])
            ->assertStatus(202)
            ->assertJsonPath('virtual_machine.name', 'manual-ct-ok');

        Queue::assertPushed(ProvisionVmJob::class, 2);
    }

    private function createHostWithPool(
        string $name,
        string $networkMode,
        string $cidr,
        string $firstUsable,
        string $lastUsable,
        ?string $gateway,
        string $parentInterface,
    ): Host {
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
            'auto_attach_images' => false,
        ]);
        ensureDefaultPoolId($host);

        IpPool::create([
            'host_id' => $host->id,
            'name' => "{$name}-pool",
            'ip_version' => 4,
            'cidr' => $cidr,
            'first_usable' => $firstUsable,
            'last_usable' => $lastUsable,
            'gateway' => $gateway,
            'network_mode' => $networkMode,
            'parent_interface' => $parentInterface,
            'active' => true,
            'is_public' => true,
        ]);

        return $host;
    }

    private function createPublishedPlan(string $instanceType): VpsPlan
    {
        /** @var VpsPlan $plan */
        $plan = VpsPlan::factory()->published()->create();

        /** @var VpsPlanVersion $version */
        $version = VpsPlanVersion::factory()->published()->create([
            'vps_plan_id' => $plan->id,
            'version' => 1,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'instance_type' => $instanceType,
            'net_download_mbps' => null,
            'net_upload_mbps' => null,
        ]);

        $plan->forceFill(['current_version_id' => $version->id])->save();

        return $plan->fresh(['currentVersion']) ?? $plan;
    }

    private function createImage(string $name, bool $hasCloudInit, ?string $cloudAlias): Image
    {
        $image = Image::factory()->create([
            'name' => $name,
            'os_type' => 'linux',
            'enabled' => true,
        ]);

        ImageTypeProfile::factory()->forContainer()->create([
            'image_id' => $image->id,
            'has_cloud_init' => $hasCloudInit,
            'cloud_init_alias_override' => $cloudAlias,
            'ssh_server' => SshServerMode::Install,
            'default_user' => 'root',
            'capabilities_source' => CapabilitiesSource::Declared,
        ]);

        ImageTypeProfile::factory()->forVirtualMachine(hasAgent: true, hasCloudInit: $hasCloudInit)->create([
            'image_id' => $image->id,
            'cloud_init_alias_override' => $cloudAlias,
            'ssh_server' => SshServerMode::Install,
            'default_user' => 'ubuntu',
            'capabilities_source' => CapabilitiesSource::Declared,
        ]);

        $image->hosts()->syncWithoutDetaching([
            $this->bridgedHost->id,
            $this->macvlanHost->id,
            $this->routedHost->id,
            $this->manualHost->id,
        ]);

        return $image;
    }

    private function createRunningVmWithPool(Host $host, IpPool $pool, InstanceType $type, string $osImage, string $name): VirtualMachine
    {
        $vm = VirtualMachine::create([
            'user_id' => $this->customer->id,
            'host_id' => $host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($host->id),
            'name' => $name,
            'incus_project' => $this->customer->project_name,
            'instance_type' => $type,
            'status' => Running::class,
            'network_status' => NetworkStatus::Observed,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => $osImage,
        ]);

        app(AllocateIpAction::class)->handle($pool, $vm, $this->customer);

        return $vm->fresh(['ipv4Allocation.pool']) ?? $vm;
    }
}
