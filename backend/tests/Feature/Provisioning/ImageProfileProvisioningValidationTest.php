<?php

declare(strict_types=1);

namespace Tests\Feature\Provisioning;

use App\Enums\Image\CapabilitiesSource;
use App\Enums\Image\SshServerMode;
use App\Jobs\ProvisionVmJob;
use App\Models\Host;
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
use Tests\Support\SecretLeakHarness;
use Tests\TestCase;

final class ImageProfileProvisioningValidationTest extends TestCase
{
    use RefreshDatabase;

    private SecretLeakHarness $harness;

    private User $customer;

    private Host $routedHost;

    private Host $manualHost;

    private VpsPlan $vmPlan;

    private VpsPlan $containerPlan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->harness = SecretLeakHarness::capture();

        config([
            'app.allow_fake_driver' => true,
            'provisioning.host_cpu_reserve_cores' => 0,
            'provisioning.host_ram_reserve_mb' => 0,
            'provisioning.host_disk_reserve_gb' => 0,
        ]);

        HypervisorManager::fake(new FakeHypervisorDriver);

        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

        $this->customer = User::factory()->create([
            'status' => 'active',
            'project_name' => 'proj-p27-profile-validation',
        ]);
        $this->customer->assignRole('customer');

        UserQuota::create([
            'user_id' => $this->customer->id,
            'max_vms' => 10,
            'max_cpu_cores' => 32,
            'max_ram_mb' => 65536,
            'max_storage_gb' => 500,
            'max_ips' => 10,
        ]);

        $this->routedHost = $this->createHostWithPool('routed-host', 'routed', '203.0.113.0/28', '203.0.113.2', '203.0.113.14', '203.0.113.1');
        $this->manualHost = $this->createHostWithPool('manual-host', 'manual', '198.51.100.0/28', '198.51.100.2', '198.51.100.14', null);

        $this->vmPlan = $this->createPublishedPlan('virtual-machine');
        $this->containerPlan = $this->createPublishedPlan('container');
    }

    protected function tearDown(): void
    {
        HypervisorManager::resetFake();
        $this->harness->cleanup();

        parent::tearDown();
    }

    public function test_container_only_image_is_rejected_for_virtual_machine_plan(): void
    {
        Queue::fake([ProvisionVmJob::class]);

        $image = $this->createImage('images:alpine/container-only');
        ImageTypeProfile::factory()->forContainer()->create([
            'image_id' => $image->id,
            'has_cloud_init' => false,
            'ssh_server' => SshServerMode::Install,
            'default_user' => 'root',
            'capabilities_source' => CapabilitiesSource::Declared,
        ]);

        $response = $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'ct-only-on-vm',
                'vps_plan_id' => $this->vmPlan->id,
                'os_image' => $image->name,
                'host_id' => $this->routedHost->id,
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['os_image']);

        Queue::assertNotPushed(ProvisionVmJob::class);
    }

    public function test_vm_only_image_is_rejected_for_container_plan(): void
    {
        Queue::fake([ProvisionVmJob::class]);

        $image = $this->createImage('ubuntu:vm-only');
        ImageTypeProfile::factory()->forVirtualMachine(hasAgent: true, hasCloudInit: true)->create([
            'image_id' => $image->id,
            'ssh_server' => SshServerMode::Present,
            'default_user' => 'ubuntu',
            'capabilities_source' => CapabilitiesSource::Declared,
        ]);

        $response = $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'vm-only-on-ct',
                'vps_plan_id' => $this->containerPlan->id,
                'os_image' => $image->name,
                'host_id' => $this->routedHost->id,
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['os_image']);

        Queue::assertNotPushed(ProvisionVmJob::class);
    }

    public function test_image_with_unknown_capabilities_source_is_rejected(): void
    {
        Queue::fake([ProvisionVmJob::class]);

        $image = $this->createImage('custom:unknown-caps');
        ImageTypeProfile::factory()->forVirtualMachine(hasAgent: true, hasCloudInit: true)->create([
            'image_id' => $image->id,
            'capabilities_source' => CapabilitiesSource::Unknown,
        ]);

        $response = $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'unknown-caps-vm',
                'vps_plan_id' => $this->vmPlan->id,
                'os_image' => $image->name,
                'host_id' => $this->routedHost->id,
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['os_image']);

        Queue::assertNotPushed(ProvisionVmJob::class);
    }

    public function test_vm_on_routed_pool_without_cloud_init_is_rejected_with_image_cloud_init_required(): void
    {
        Queue::fake([ProvisionVmJob::class]);

        $image = $this->createImage('images:debian/agent-only-vm');
        ImageTypeProfile::factory()->forVirtualMachine(hasAgent: true, hasCloudInit: false)->create([
            'image_id' => $image->id,
            'ssh_server' => SshServerMode::Install,
            'default_user' => 'root',
            'capabilities_source' => CapabilitiesSource::Declared,
        ]);

        $response = $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'routed-vm-no-cloud-init',
                'vps_plan_id' => $this->vmPlan->id,
                'os_image' => $image->name,
                'host_id' => $this->routedHost->id,
            ]);

        $response->assertStatus(422)
            ->assertJsonPath('code', 'IMAGE_CLOUD_INIT_REQUIRED')
            ->assertJsonValidationErrors(['os_image']);

        $this->assertSame(0, VirtualMachine::query()->count());
        Queue::assertNotPushed(ProvisionVmJob::class);
    }

    public function test_container_on_routed_pool_without_cloud_init_succeeds(): void
    {
        Queue::fake([ProvisionVmJob::class]);

        $image = $this->createImage('images:alpine/routed-ct');
        ImageTypeProfile::factory()->forContainer()->create([
            'image_id' => $image->id,
            'has_cloud_init' => false,
            'ssh_server' => SshServerMode::Install,
            'default_user' => 'root',
            'capabilities_source' => CapabilitiesSource::Declared,
        ]);

        $response = $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'routed-ct-no-cloud-init',
                'vps_plan_id' => $this->containerPlan->id,
                'os_image' => $image->name,
                'host_id' => $this->routedHost->id,
            ]);

        $response->assertStatus(202)
            ->assertJsonPath('virtual_machine.name', 'routed-ct-no-cloud-init');

        Queue::assertPushed(ProvisionVmJob::class);
    }

    public function test_instance_on_manual_pool_without_cloud_init_is_rejected_with_image_cloud_init_required(): void
    {
        Queue::fake([ProvisionVmJob::class]);

        $image = $this->createImage('images:debian/manual-no-cloud-init');
        ImageTypeProfile::factory()->forContainer()->create([
            'image_id' => $image->id,
            'has_cloud_init' => false,
            'ssh_server' => SshServerMode::Install,
            'default_user' => 'root',
            'capabilities_source' => CapabilitiesSource::Declared,
        ]);
        ImageTypeProfile::factory()->forVirtualMachine(hasAgent: true, hasCloudInit: false)->create([
            'image_id' => $image->id,
            'ssh_server' => SshServerMode::Install,
            'default_user' => 'root',
            'capabilities_source' => CapabilitiesSource::Declared,
        ]);

        $ctResponse = $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'manual-ct-no-cloud-init',
                'vps_plan_id' => $this->containerPlan->id,
                'os_image' => $image->name,
                'host_id' => $this->manualHost->id,
            ]);

        $ctResponse->assertStatus(422)
            ->assertJsonPath('code', 'IMAGE_CLOUD_INIT_REQUIRED')
            ->assertJsonValidationErrors(['os_image']);

        $vmResponse = $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'manual-vm-no-cloud-init',
                'vps_plan_id' => $this->vmPlan->id,
                'os_image' => $image->name,
                'host_id' => $this->manualHost->id,
            ]);

        $vmResponse->assertStatus(422)
            ->assertJsonPath('code', 'IMAGE_CLOUD_INIT_REQUIRED')
            ->assertJsonValidationErrors(['os_image']);

        $this->assertSame(0, VirtualMachine::query()->count());
        Queue::assertNotPushed(ProvisionVmJob::class);
    }

    public function test_ssh_server_absent_rejects_ssh_key_ids_and_password_mode_none(): void
    {
        Queue::fake([ProvisionVmJob::class]);

        $image = $this->createImage('images:alpine/no-ssh');
        ImageTypeProfile::factory()->forContainer()->create([
            'image_id' => $image->id,
            'has_cloud_init' => false,
            'ssh_server' => SshServerMode::Absent,
            'default_user' => 'root',
            'capabilities_source' => CapabilitiesSource::Declared,
        ]);

        $sshKeyResponse = $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'absent-ssh-with-keys',
                'vps_plan_id' => $this->containerPlan->id,
                'os_image' => $image->name,
                'host_id' => $this->routedHost->id,
                'ssh_key_ids' => [1],
            ]);

        $sshKeyResponse->assertStatus(422)
            ->assertJsonValidationErrors(['ssh_key_ids']);

        $passwordNoneResponse = $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'absent-ssh-password-none',
                'vps_plan_id' => $this->containerPlan->id,
                'os_image' => $image->name,
                'host_id' => $this->routedHost->id,
                'password_mode' => 'none',
            ]);

        $passwordNoneResponse->assertStatus(422)
            ->assertJsonValidationErrors(['password_mode']);

        Queue::assertNotPushed(ProvisionVmJob::class);
    }

    public function test_validation_failure_does_not_leak_request_secrets(): void
    {
        Queue::fake([ProvisionVmJob::class]);
        SystemSetting::updateOrCreate(['key' => 'allow_tenant_cloud_init'], ['value' => true]);

        $canarySecret = 'CanaryP27Secret!9xQ#4mZ2';

        $image = $this->createImage('images:debian/secret-leak-check');
        ImageTypeProfile::factory()->forVirtualMachine(hasAgent: true, hasCloudInit: false)->create([
            'image_id' => $image->id,
            'ssh_server' => SshServerMode::Install,
            'default_user' => 'root',
            'capabilities_source' => CapabilitiesSource::Declared,
        ]);

        $response = $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'leak-check-vm',
                'vps_plan_id' => $this->vmPlan->id,
                'os_image' => $image->name,
                'host_id' => $this->routedHost->id,
                'password' => $canarySecret,
                'cloud_init' => [
                    'user-data' => "#cloud-config\npassword: {$canarySecret}\n",
                ],
            ]);

        $response->assertStatus(422)
            ->assertJsonPath('code', 'IMAGE_CLOUD_INIT_REQUIRED')
            ->assertJsonValidationErrors(['os_image']);

        $this->harness->assertNoSecretLeaks([$canarySecret]);
    }

    private function createHostWithPool(
        string $name,
        string $networkMode,
        string $cidr,
        string $firstUsable,
        string $lastUsable,
        ?string $gateway,
    ): Host {
        $host = Host::create([
            'name' => $name,
            'endpoint_url' => 'https://127.0.0.1:8443',
            'driver' => 'fake',
            'status' => 'ok',
            'is_active' => true,
            'total_cpu_cores' => 32,
            'total_ram_mb' => 65536,
            'total_storage_gb' => 1000,
            'capacity_source' => 'discovered',
            'capacity_synced_at' => now(),
            'auto_attach_images' => false,
        ]);

        IpPool::create([
            'host_id' => $host->id,
            'name' => $name.'-v4-pool',
            'ip_version' => 4,
            'cidr' => $cidr,
            'first_usable' => $firstUsable,
            'last_usable' => $lastUsable,
            'gateway' => $gateway,
            'network_mode' => $networkMode,
            'parent_interface' => $networkMode === 'manual' ? '' : 'eth0',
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

        return $plan->fresh() ?? $plan;
    }

    private function createImage(string $name): Image
    {
        $image = Image::create([
            'name' => $name,
            'source' => 'https://images.linuxcontainers.org',
            'protocol' => 'simplestreams',
            'os_type' => 'linux',
            'enabled' => true,
        ]);

        $image->hosts()->syncWithoutDetaching([$this->routedHost->id, $this->manualHost->id]);

        return $image;
    }
}
