<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Audit\AuditContext;
use App\Enums\Image\CapabilitiesSource;
use App\Enums\Image\SshServerMode;
use App\Enums\IpAllocationStatus;
use App\Enums\NetworkStatus;
use App\Enums\Vm\AccessMethod;
use App\Enums\Vm\AccessStatus;
use App\Jobs\AccessProvisionJob;
use App\Jobs\ProvisionVmJob;
use App\Jobs\ReinstallVmJob;
use App\Models\Host;
use App\Models\Image;
use App\Models\ImageTypeProfile;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\SshKey;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\UserQuota;
use App\Models\VirtualMachine;
use App\Models\VpsPlan;
use App\Models\VpsPlanVersion;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\Hypervisor\InstanceSpecBuilder;
use App\States\Vm\Running;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class TenantCloudInitSettingTest extends TestCase
{
    use AuditAssertionTrait;
    use RefreshDatabase;

    private User $admin;

    private User $customer;

    private Host $host;

    private IpPool $pool;

    private VpsPlan $vmPlan;

    private Image $cloudInitFallbackImage;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.allow_fake_driver' => true,
            'provisioning.host_cpu_reserve_cores' => 0,
            'provisioning.host_ram_reserve_mb' => 0,
            'provisioning.host_disk_reserve_gb' => 0,
        ]);

        app(AuditContext::class)->setRequestId('req-tenant-cloud-init-test');

        HypervisorManager::fake(new FakeHypervisorDriver);

        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $customerRole = Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

        $this->admin = User::factory()->create([
            'status' => 'active',
            'project_name' => 'proj-admin-ci',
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
            'project_name' => 'proj-customer-ci',
        ]);
        $this->customer->assignRole($customerRole);

        UserQuota::create([
            'user_id' => $this->customer->id,
            'max_vms' => 10,
            'max_cpu_cores' => 32,
            'max_ram_mb' => 65536,
            'max_storage_gb' => 500,
            'max_ips' => 10,
        ]);

        $this->host = Host::factory()->create([
            'name' => 'ci-setting-host',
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

        $this->pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'ci-setting-v4-pool',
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

        $this->vmPlan = $this->createPublishedVmPlan();
        $this->cloudInitFallbackImage = $this->createCloudInitFallbackImage();
    }

    protected function tearDown(): void
    {
        HypervisorManager::resetFake();

        parent::tearDown();
    }

    public function test_allow_tenant_cloud_init_defaults_to_false_and_is_exposed_for_users(): void
    {
        $this->assertFalse(SystemSetting::isTenantCloudInitAllowed());

        $this->actingAs($this->admin)
            ->getJson('/api/v1/admin/settings')
            ->assertOk()
            ->assertJsonPath('settings.allow_tenant_cloud_init', false);

        $this->actingAs($this->customer)
            ->getJson('/api/v1/settings/public')
            ->assertOk()
            ->assertJsonPath('allow_tenant_cloud_init', false);
    }

    public function test_admin_settings_endpoint_validates_updates_exposes_and_audits_allow_tenant_cloud_init(): void
    {
        $this->actingAs($this->customer)
            ->putJson('/api/v1/admin/settings', ['allow_tenant_cloud_init' => true])
            ->assertForbidden();

        $this->actingAs($this->admin)
            ->putJson('/api/v1/admin/settings', ['allow_tenant_cloud_init' => 'not-a-bool'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['allow_tenant_cloud_init']);

        $enableResponse = $this->actingAs($this->admin)
            ->putJson('/api/v1/admin/settings', ['allow_tenant_cloud_init' => true]);

        $enableResponse->assertOk()
            ->assertJsonPath('settings.allow_tenant_cloud_init', true);

        $this->assertTrue(SystemSetting::isTenantCloudInitAllowed());

        $this->actingAs($this->customer)
            ->getJson('/api/v1/settings/public')
            ->assertOk()
            ->assertJsonPath('allow_tenant_cloud_init', true);

        $auditEnableRow = $this->assertAuditRow(
            action: 'settings.updated',
            outcome: 'success',
            tenantUserId: null,
            visibility: 'admin',
        );
        $enableCtx = json_decode((string) $auditEnableRow->context, true);
        $this->assertIsArray($enableCtx);
        $this->assertSame(['old' => false, 'new' => true], $enableCtx['diff']['allow_tenant_cloud_init'] ?? null);

        $disableResponse = $this->actingAs($this->admin)
            ->putJson('/api/v1/admin/settings', ['allow_tenant_cloud_init' => false]);

        $disableResponse->assertOk()
            ->assertJsonPath('settings.allow_tenant_cloud_init', false);

        $auditDisableRow = $this->assertAuditRow(
            action: 'settings.updated',
            outcome: 'success',
            tenantUserId: null,
            visibility: 'admin',
        );
        $disableCtx = json_decode((string) $auditDisableRow->context, true);
        $this->assertIsArray($disableCtx);
        $this->assertSame(['old' => true, 'new' => false], $disableCtx['diff']['allow_tenant_cloud_init'] ?? null);
    }

    public function test_tenant_is_blocked_on_create_and_reinstall_when_setting_is_false_and_allowed_after_admin_enables(): void
    {
        Queue::fake([ProvisionVmJob::class, ReinstallVmJob::class, AccessProvisionJob::class]);

        $vm = $this->createRunningVmFor($this->customer, '203.0.113.3');

        // 1. Create blocked with CLOUD_INIT_NOT_ALLOWED
        $createBlocked = $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'tenant-ci-blocked',
                'vps_plan_id' => $this->vmPlan->id,
                'os_image' => $this->cloudInitFallbackImage->name,
                'host_id' => $this->host->id,
                'cloud_init' => [
                    'user-data' => "#cloud-config\nhostname: tenant-ci-blocked\n",
                ],
            ]);

        $createBlocked->assertStatus(422)
            ->assertJsonPath('code', 'CLOUD_INIT_NOT_ALLOWED')
            ->assertJsonValidationErrors(['cloud_init.user-data']);
        Queue::assertNotPushed(ProvisionVmJob::class);

        // 2. Reinstall blocked with CLOUD_INIT_NOT_ALLOWED
        $reinstallBlocked = $this->actingAs($this->customer)
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'reinstall',
                'cloud_init' => [
                    'user-data' => "#cloud-config\nhostname: tenant-reinstall-blocked\n",
                ],
            ]);

        $reinstallBlocked->assertStatus(422)
            ->assertJsonPath('code', 'CLOUD_INIT_NOT_ALLOWED')
            ->assertJsonValidationErrors(['cloud_init.user-data']);
        Queue::assertNotPushed(ReinstallVmJob::class);

        // 3. Admin enables allow_tenant_cloud_init
        $this->actingAs($this->admin)
            ->putJson('/api/v1/admin/settings', ['allow_tenant_cloud_init' => true])
            ->assertOk();

        // 4. Tenant create now succeeds
        $createAllowed = $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'tenant-ci-allowed',
                'vps_plan_id' => $this->vmPlan->id,
                'os_image' => $this->cloudInitFallbackImage->name,
                'host_id' => $this->host->id,
                'cloud_init' => [
                    'user-data' => "#cloud-config\nhostname: tenant-ci-allowed\n",
                ],
            ]);

        $createAllowed->assertStatus(202);
        Queue::assertPushed(ProvisionVmJob::class);

        // 5. Tenant reinstall now succeeds
        $reinstallAllowed = $this->actingAs($this->customer)
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'reinstall',
                'cloud_init' => [
                    'user-data' => "#cloud-config\nhostname: tenant-reinstall-allowed\n",
                ],
            ]);

        $reinstallAllowed->assertOk();
        Queue::assertPushed(ReinstallVmJob::class);
    }

    public function test_admin_is_always_allowed_to_supply_cloud_init_user_data_when_setting_is_false(): void
    {
        Queue::fake([ProvisionVmJob::class, ReinstallVmJob::class]);

        $this->assertFalse(SystemSetting::isTenantCloudInitAllowed());

        $createResponse = $this->actingAs($this->admin)
            ->postJson('/api/v1/vms', [
                'name' => 'admin-ci-vm',
                'vps_plan_id' => $this->vmPlan->id,
                'os_image' => $this->cloudInitFallbackImage->name,
                'host_id' => $this->host->id,
                'cloud_init' => [
                    'user-data' => "#cloud-config\nhostname: admin-ci-vm\n",
                ],
            ]);

        $createResponse->assertStatus(202);
        Queue::assertPushed(ProvisionVmJob::class);

        $vm = $this->createRunningVmFor($this->admin, '203.0.113.4');

        $reinstallResponse = $this->actingAs($this->admin)
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'reinstall',
                'cloud_init' => [
                    'user-data' => "#cloud-config\nhostname: admin-ci-reinstalled\n",
                ],
            ]);

        $reinstallResponse->assertOk();
        Queue::assertPushed(ReinstallVmJob::class);
    }

    public function test_empty_user_data_is_allowed_for_tenant_when_setting_is_false(): void
    {
        Queue::fake([ProvisionVmJob::class, ReinstallVmJob::class]);

        $this->assertFalse(SystemSetting::isTenantCloudInitAllowed());

        $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'tenant-empty-ci-1',
                'vps_plan_id' => $this->vmPlan->id,
                'os_image' => $this->cloudInitFallbackImage->name,
                'host_id' => $this->host->id,
                'cloud_init' => ['user-data' => ''],
            ])
            ->assertStatus(202);

        $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'tenant-empty-ci-2',
                'vps_plan_id' => $this->vmPlan->id,
                'os_image' => $this->cloudInitFallbackImage->name,
                'host_id' => $this->host->id,
                'cloud_init' => ['user-data' => "   \n  "],
            ])
            ->assertStatus(202);

        $vm = $this->createRunningVmFor($this->customer, '203.0.113.5');

        $this->actingAs($this->customer)
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'reinstall',
                'cloud_init' => ['user-data' => ''],
            ])
            ->assertOk();
    }

    public function test_managed_access_cloud_init_composition_works_when_setting_is_false(): void
    {
        Queue::fake([ProvisionVmJob::class, ReinstallVmJob::class]);

        $this->assertFalse(SystemSetting::isTenantCloudInitAllowed());

        $sshKey = SshKey::factory()->create(['user_id' => $this->customer->id]);

        $createResponse = $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'tenant-managed-ci-vm',
                'vps_plan_id' => $this->vmPlan->id,
                'os_image' => $this->cloudInitFallbackImage->name,
                'host_id' => $this->host->id,
                'password_mode' => 'generate',
                'ssh_key_ids' => [$sshKey->id],
            ]);

        $createResponse->assertStatus(202);
        $generatedPassword = $createResponse->json('generated_password');
        $this->assertIsString($generatedPassword);

        /** @var VirtualMachine $vm */
        $vm = VirtualMachine::query()->where('name', 'tenant-managed-ci-vm')->firstOrFail();
        $this->assertSame(AccessMethod::CloudInit, $vm->access_method);

        $vm->load(['primaryAllocation.pool', 'ipv4Allocation.pool', 'ipv6Allocation.pool', 'sshKeys', 'latestAccessProvision']);
        $spec = app(InstanceSpecBuilder::class)->build(
            vm: $vm,
            allocation: $vm->primaryAllocation,
            storagePool: 'default',
        );

        $composedUserData = (string) ($spec['config']['cloud-init.user-data'] ?? '');
        $this->assertStringContainsString($sshKey->public_key, $composedUserData);
        $this->assertStringContainsString('ssh_pwauth: false', $composedUserData);

        $vm->update(['status' => Running::class]);

        $reinstallResponse = $this->actingAs($this->customer)
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'reinstall',
                'password_mode' => 'generate',
                'ssh_key_ids' => [$sshKey->id],
            ]);

        $reinstallResponse->assertOk();
        $this->assertIsString($reinstallResponse->json('generated_password'));
    }

    public function test_impersonated_admin_session_enforces_tenant_cloud_init_policy_consistently(): void
    {
        Queue::fake([ReinstallVmJob::class]);

        $vm = $this->createRunningVmFor($this->customer, '203.0.113.6');

        // Start stateful admin session and impersonate customer
        $cookies = [];
        $xsrfToken = null;

        $csrfResponse = $this->withHeader('Origin', 'http://localhost')
            ->get('/sanctum/csrf-cookie');
        $csrfResponse->assertNoContent();
        [$cookies, $xsrfToken] = $this->extractCookies($csrfResponse, $cookies, $xsrfToken);

        $loginResponse = $this->withCredentials()
            ->withUnencryptedCookies($cookies)
            ->withHeaders(['Origin' => 'http://localhost', 'X-XSRF-TOKEN' => (string) $xsrfToken])
            ->postJson('/api/v1/login', [
                'email' => $this->admin->email,
                'password' => 'password',
            ]);
        $loginResponse->assertOk();
        [$cookies, $xsrfToken] = $this->extractCookies($loginResponse, $cookies, $xsrfToken);

        $impResponse = $this->withCredentials()
            ->withUnencryptedCookies($cookies)
            ->withHeaders(['Origin' => 'http://localhost', 'X-XSRF-TOKEN' => (string) $xsrfToken])
            ->postJson("/api/v1/admin/users/{$this->customer->id}/impersonate");
        $impResponse->assertOk();
        [$cookies, $xsrfToken] = $this->extractCookies($impResponse, $cookies, $xsrfToken);

        $this->app['auth']->forgetGuards();

        // Impersonated session acts as the tenant and is rejected when allow_tenant_cloud_init is false
        $blockedResponse = $this->withCredentials()
            ->withUnencryptedCookies($cookies)
            ->withHeaders(['Origin' => 'http://localhost', 'X-XSRF-TOKEN' => (string) $xsrfToken])
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'reinstall',
                'cloud_init' => [
                    'user-data' => "#cloud-config\nhostname: impersonated-blocked\n",
                ],
            ]);

        $blockedResponse->assertStatus(422)
            ->assertJsonPath('code', 'CLOUD_INIT_NOT_ALLOWED')
            ->assertJsonValidationErrors(['cloud_init.user-data']);
        Queue::assertNotPushed(ReinstallVmJob::class);

        // Once admin enables allow_tenant_cloud_init, the impersonated tenant session is allowed
        SystemSetting::updateOrCreate(['key' => 'allow_tenant_cloud_init'], ['value' => true]);

        $allowedResponse = $this->withCredentials()
            ->withUnencryptedCookies($cookies)
            ->withHeaders(['Origin' => 'http://localhost', 'X-XSRF-TOKEN' => (string) $xsrfToken])
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'reinstall',
                'cloud_init' => [
                    'user-data' => "#cloud-config\nhostname: impersonated-allowed\n",
                ],
            ]);

        $allowedResponse->assertOk();
        Queue::assertPushed(ReinstallVmJob::class);
    }

    /**
     * @param  array<string, string>  $cookies
     * @return array{0: array<string, string>, 1: string|null}
     */
    private function extractCookies(TestResponse $response, array $cookies, ?string $xsrfToken): array
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getValue() !== null) {
                $cookies[$cookie->getName()] = $cookie->getValue();
            }
        }

        $xsrf = $response->getCookie('XSRF-TOKEN')?->getValue();
        if (is_string($xsrf) && $xsrf !== '') {
            $xsrfToken = $xsrf;
        }

        return [$cookies, $xsrfToken];
    }

    private function createPublishedVmPlan(): VpsPlan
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
        ]);

        $plan->forceFill(['current_version_id' => $version->id])->save();

        return $plan->fresh() ?? $plan;
    }

    private function createCloudInitFallbackImage(): Image
    {
        /** @var Image $image */
        $image = Image::create([
            'name' => 'images:ubuntu/24.04-ci-test',
            'alias' => 'Ubuntu 24.04 CI Test',
            'source' => 'https://images.linuxcontainers.org',
            'protocol' => 'simplestreams',
            'os_type' => 'linux',
            'enabled' => true,
        ]);

        $image->hosts()->syncWithoutDetaching([$this->host->id]);

        ImageTypeProfile::updateOrCreate(
            ['image_id' => $image->id, 'instance_type' => 'virtual-machine'],
            [
                'has_cloud_init' => true,
                'has_agent' => false,
                'ssh_server' => SshServerMode::Present,
                'default_user' => 'ubuntu',
                'capabilities_source' => CapabilitiesSource::Declared,
            ],
        );

        return $image;
    }

    private function createRunningVmFor(User $owner, string $ipv4): VirtualMachine
    {
        $vm = VirtualMachine::create([
            'user_id' => $owner->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'vm-'.uniqid(),
            'incus_project' => $owner->project_name,
            'instance_type' => 'virtual-machine',
            'status' => Running::class,
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
            'os_image' => $this->cloudInitFallbackImage->name,
            'ipv4_address' => $ipv4,
            'network_status' => NetworkStatus::Observed,
            'access_method' => AccessMethod::CloudInit,
            'access_status' => AccessStatus::AppliedUnverified,
            'credential_revision' => 1,
        ]);

        IpAllocation::create([
            'pool_id' => $this->pool->id,
            'user_id' => $owner->id,
            'virtual_machine_id' => $vm->id,
            'ip_version' => 4,
            'address' => inet_pton($ipv4),
            'ip_string' => $ipv4,
            'mac_address' => '02:54:00:00:00:'.str_pad((string) random_int(10, 99), 2, '0', STR_PAD_LEFT),
            'status' => IpAllocationStatus::Allocated->value,
        ]);

        return $vm;
    }
}
