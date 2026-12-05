<?php

declare(strict_types=1);

namespace Tests\Feature\Provisioning;

use App\Enums\Image\CapabilitiesSource;
use App\Enums\Image\SshServerMode;
use App\Enums\Vm\AccessMethod;
use App\Enums\Vm\AccessStatus;
use App\Jobs\AccessProvisionJob;
use App\Jobs\ProvisionVmJob;
use App\Models\AccessProvision;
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
use App\Services\Access\GuestPasswordHasher;
use App\Services\GuestAccessService;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorGateway;
use App\Services\Hypervisor\HypervisorManager;
use App\States\Vm\Running;
use App\ValueObjects\Hypervisor\ExecResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;
use Tests\Support\SecretLeakHarness;
use Tests\TestCase;

final class InstanceAccessProvisioningTest extends TestCase
{
    use RefreshDatabase;

    private SecretLeakHarness $harness;

    private FakeHypervisorDriver $driver;

    private User $customer;

    private Host $host;

    private VpsPlan $vmPlan;

    private Image $execImage;

    private Image $cloudInitFallbackImage;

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

        $this->driver = new FakeHypervisorDriver;
        HypervisorManager::fake($this->driver);

        app()->instance(
            GuestAccessService::class,
            new GuestAccessService(app(HypervisorGateway::class), backoffBaseSeconds: 0),
        );

        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

        $this->customer = User::factory()->create([
            'status' => 'active',
            'project_name' => 'proj-p56-access-create',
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

        $this->host = Host::create([
            'name' => 'p56-routed-host',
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
            'host_id' => $this->host->id,
            'name' => 'p56-v4-pool',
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

        $this->execImage = $this->createImageWithVmProfile(
            name: 'images:ubuntu/24.04-p56-exec',
            hasAgent: true,
            hasCloudInit: true,
            sshServer: SshServerMode::Install,
            defaultUser: 'ubuntu',
        );

        $this->cloudInitFallbackImage = $this->createImageWithVmProfile(
            name: 'images:ubuntu/24.04-p56-fallback',
            hasAgent: false,
            hasCloudInit: true,
            sshServer: SshServerMode::Present,
            defaultUser: 'ubuntu',
        );
    }

    protected function tearDown(): void
    {
        HypervisorManager::resetFake();
        $this->harness->cleanup();

        parent::tearDown();
    }

    public function test_generate_password_mode_creates_access_provision_returns_once_with_no_store_and_redacts_replay(): void
    {
        Queue::fake([ProvisionVmJob::class]);

        $sshKey = SshKey::factory()->create(['user_id' => $this->customer->id]);

        $response = $this->actingAs($this->customer)
            ->withHeader('Idempotency-Key', 'p56-generate-001')
            ->postJson('/api/v1/vms', [
                'name' => 'p56-gen-vm',
                'vps_plan_id' => $this->vmPlan->id,
                'os_image' => $this->execImage->name,
                'host_id' => $this->host->id,
                'password_mode' => 'generate',
                'ssh_key_ids' => [$sshKey->id],
            ]);

        $response->assertStatus(202)
            ->assertJsonPath('virtual_machine.access_status', AccessStatus::Pending->value)
            ->assertJsonPath('virtual_machine.access_method', AccessMethod::Exec->value)
            ->assertJsonPath('virtual_machine.default_user', 'ubuntu')
            ->assertJsonPath('virtual_machine.credential_revision', 1);

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $generatedPassword = $response->json('generated_password');
        $this->assertIsString($generatedPassword);
        $this->assertSame(20, strlen($generatedPassword));

        $vmId = (int) $response->json('virtual_machine.id');
        $vm = VirtualMachine::query()->findOrFail($vmId);
        $this->assertSame(AccessMethod::Exec, $vm->access_method);
        $this->assertSame(AccessStatus::Pending, $vm->access_status);
        $this->assertSame('ubuntu', $vm->default_user);
        $this->assertSame(1, $vm->credential_revision);

        $this->assertDatabaseHas('ssh_key_vm', [
            'virtual_machine_id' => $vm->id,
            'ssh_key_id' => $sshKey->id,
        ]);

        /** @var AccessProvision $provision */
        $provision = AccessProvision::query()->where('vm_id', $vm->id)->firstOrFail();
        $this->assertSame(1, $provision->credential_revision);
        $this->assertNotNull($provision->hashed_password);
        $this->assertStringStartsWith('$6$', (string) $provision->hashed_password);
        $this->assertTrue(app(GuestPasswordHasher::class)->verify($generatedPassword, (string) $provision->hashed_password));

        $rawDbHash = (string) DB::table('access_provisions')->where('id', $provision->id)->value('hashed_password');
        $this->assertNotSame($provision->hashed_password, $rawDbHash);
        $this->assertStringNotContainsString($generatedPassword, $rawDbHash);

        $replay = $this->actingAs($this->customer)
            ->withHeader('Idempotency-Key', 'p56-generate-001')
            ->postJson('/api/v1/vms', [
                'name' => 'p56-gen-vm',
                'vps_plan_id' => $this->vmPlan->id,
                'os_image' => $this->execImage->name,
                'host_id' => $this->host->id,
                'password_mode' => 'generate',
                'ssh_key_ids' => [$sshKey->id],
            ]);

        $replay->assertStatus(202)
            ->assertHeader('X-Idempotent-Replay', 'true');
        $this->assertNull($replay->json('generated_password'));
        $this->assertTrue((bool) $replay->json('password_already_revealed'));

        $this->harness->assertNoSecretLeaks([$generatedPassword, (string) $provision->hashed_password]);
    }

    public function test_omitted_password_mode_defaults_to_generate(): void
    {
        Queue::fake([ProvisionVmJob::class]);

        $response = $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'p56-default-mode-vm',
                'vps_plan_id' => $this->vmPlan->id,
                'os_image' => $this->execImage->name,
                'host_id' => $this->host->id,
            ]);

        $response->assertStatus(202)
            ->assertJsonPath('virtual_machine.access_status', AccessStatus::Pending->value);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $generatedPassword = $response->json('generated_password');
        $this->assertIsString($generatedPassword);
        $this->assertSame(20, strlen($generatedPassword));

        $vmId = (int) $response->json('virtual_machine.id');
        /** @var AccessProvision $provision */
        $provision = AccessProvision::query()->where('vm_id', $vmId)->firstOrFail();
        $this->assertTrue(app(GuestPasswordHasher::class)->verify($generatedPassword, (string) $provision->hashed_password));

        $this->harness->assertNoSecretLeaks([$generatedPassword, (string) $provision->hashed_password]);
    }

    public function test_custom_password_mode_validates_bounds_and_persists_hash_without_revealing(): void
    {
        Queue::fake([ProvisionVmJob::class]);

        $shortSecret = 'ShortPwd!1';
        $tooShort = $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'p56-short-pwd-vm',
                'vps_plan_id' => $this->vmPlan->id,
                'os_image' => $this->execImage->name,
                'host_id' => $this->host->id,
                'password_mode' => 'custom',
                'password' => $shortSecret,
            ]);

        $tooShort->assertStatus(422)->assertJsonValidationErrors(['password']);

        $tooLongSecret = str_repeat('A', 129);
        $tooLong = $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'p56-long-pwd-vm',
                'vps_plan_id' => $this->vmPlan->id,
                'os_image' => $this->execImage->name,
                'host_id' => $this->host->id,
                'password_mode' => 'custom',
                'password' => $tooLongSecret,
            ]);

        $tooLong->assertStatus(422)->assertJsonValidationErrors(['password']);

        $missingPwd = $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'p56-missing-pwd-vm',
                'vps_plan_id' => $this->vmPlan->id,
                'os_image' => $this->execImage->name,
                'host_id' => $this->host->id,
                'password_mode' => 'custom',
            ]);

        $missingPwd->assertStatus(422)->assertJsonValidationErrors(['password']);

        $customSecret = 'CustomP56Secret!#9xQ2mZ';
        $response = $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'p56-custom-pwd-vm',
                'vps_plan_id' => $this->vmPlan->id,
                'os_image' => $this->execImage->name,
                'host_id' => $this->host->id,
                'password_mode' => 'custom',
                'password' => $customSecret,
            ]);

        $response->assertStatus(202)
            ->assertJsonMissingPath('generated_password')
            ->assertJsonPath('virtual_machine.access_status', AccessStatus::Pending->value);

        $vmId = (int) $response->json('virtual_machine.id');
        /** @var AccessProvision $provision */
        $provision = AccessProvision::query()->where('vm_id', $vmId)->firstOrFail();
        $this->assertStringStartsWith('$6$', (string) $provision->hashed_password);
        $this->assertTrue(app(GuestPasswordHasher::class)->verify($customSecret, (string) $provision->hashed_password));

        $this->harness->assertNoSecretLeaks([$shortSecret, $tooLongSecret, $customSecret, (string) $provision->hashed_password]);
    }

    public function test_none_password_mode_requires_owned_ssh_keys_and_creates_no_access_provision_secret(): void
    {
        Queue::fake([ProvisionVmJob::class]);

        $withoutKeys = $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'p56-none-nokeys',
                'vps_plan_id' => $this->vmPlan->id,
                'os_image' => $this->execImage->name,
                'host_id' => $this->host->id,
                'password_mode' => 'none',
            ]);

        $withoutKeys->assertStatus(422)->assertJsonValidationErrors(['password_mode']);

        $otherUser = User::factory()->create(['status' => 'active']);
        $otherKey = SshKey::factory()->create(['user_id' => $otherUser->id]);

        $foreignKeyResponse = $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'p56-none-foreign-key',
                'vps_plan_id' => $this->vmPlan->id,
                'os_image' => $this->execImage->name,
                'host_id' => $this->host->id,
                'password_mode' => 'none',
                'ssh_key_ids' => [$otherKey->id],
            ]);

        $foreignKeyResponse->assertStatus(422)->assertJsonValidationErrors(['ssh_key_ids.0']);

        $ownedKey = SshKey::factory()->create(['user_id' => $this->customer->id]);

        $validResponse = $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'p56-none-with-key',
                'vps_plan_id' => $this->vmPlan->id,
                'os_image' => $this->execImage->name,
                'host_id' => $this->host->id,
                'password_mode' => 'none',
                'ssh_key_ids' => [$ownedKey->id],
            ]);

        $validResponse->assertStatus(202)
            ->assertJsonMissingPath('generated_password')
            ->assertJsonPath('virtual_machine.access_status', AccessStatus::Pending->value)
            ->assertJsonPath('virtual_machine.ssh_keys.0.id', $ownedKey->id);

        $vmId = (int) $validResponse->json('virtual_machine.id');

        $this->assertDatabaseHas('ssh_key_vm', [
            'virtual_machine_id' => $vmId,
            'ssh_key_id' => $ownedKey->id,
        ]);
        $this->assertSame(0, AccessProvision::query()->where('vm_id', $vmId)->count());
    }

    public function test_cloud_init_fallback_access_conflict_aborts_before_creating_any_records(): void
    {
        Queue::fake([ProvisionVmJob::class]);
        SystemSetting::updateOrCreate(['key' => 'allow_tenant_cloud_init'], ['value' => true]);

        $pwauthConflict = $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'p56-conflict-pwauth',
                'vps_plan_id' => $this->vmPlan->id,
                'os_image' => $this->cloudInitFallbackImage->name,
                'host_id' => $this->host->id,
                'password_mode' => 'generate',
                'cloud_init' => [
                    'user-data' => "#cloud-config\nssh_pwauth: false\n",
                ],
            ]);

        $pwauthConflict->assertStatus(422)
            ->assertJsonPath('code', 'ACCESS_CONFLICT');

        $this->assertSame(0, VirtualMachine::query()->count());
        $this->assertSame(0, IpAllocation::query()->count());
        $this->assertSame(0, AccessProvision::query()->count());
        Queue::assertNotPushed(ProvisionVmJob::class);

        $canaryCustom = 'ConflictCanary!12345';
        $duplicatePassConflict = $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'p56-conflict-user-pass',
                'vps_plan_id' => $this->vmPlan->id,
                'os_image' => $this->cloudInitFallbackImage->name,
                'host_id' => $this->host->id,
                'password_mode' => 'custom',
                'password' => $canaryCustom,
                'cloud_init' => [
                    'user-data' => "#cloud-config\nusers:\n  - name: ubuntu\n    passwd: \$6\$rounds=5000\$testsalt\$test\n",
                ],
            ]);

        $duplicatePassConflict->assertStatus(422)
            ->assertJsonPath('code', 'ACCESS_CONFLICT');

        $this->assertSame(0, VirtualMachine::query()->count());
        $this->assertSame(0, IpAllocation::query()->count());
        $this->assertSame(0, AccessProvision::query()->count());
        Queue::assertNotPushed(ProvisionVmJob::class);

        $invalidYamlResponse = $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'p56-invalid-yaml',
                'vps_plan_id' => $this->vmPlan->id,
                'os_image' => $this->cloudInitFallbackImage->name,
                'host_id' => $this->host->id,
                'cloud_init' => [
                    'user-data' => "#cloud-config\nusers: [\n",
                ],
            ]);

        $invalidYamlResponse->assertStatus(422)
            ->assertJsonValidationErrors(['cloud_init.user-data']);

        $this->harness->assertNoSecretLeaks([$canaryCustom]);
    }

    public function test_secret_leak_harness_passes_across_failed_ssh_install_replay_and_validation_errors(): void
    {
        $sshKey = SshKey::factory()->create(['user_id' => $this->customer->id]);
        $invalidSecret = 'InvalidP56Canary!9xQ#';

        // 1. Validation failure (422)
        $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'p56-bad-pwd',
                'vps_plan_id' => $this->vmPlan->id,
                'os_image' => $this->execImage->name,
                'host_id' => $this->host->id,
                'password_mode' => 'custom',
                'password' => 'short',
                'cloud_init' => [
                    'user-data' => "#cloud-config\npassword: {$invalidSecret}\n",
                ],
            ])
            ->assertStatus(422);

        // 2. Successful provisioning with generated password + idempotency key
        Queue::fake([ProvisionVmJob::class, AccessProvisionJob::class]);

        $createResponse = $this->actingAs($this->customer)
            ->withHeader('Idempotency-Key', 'p56-e2e-leak-001')
            ->postJson('/api/v1/vms', [
                'name' => 'p56-e2e-fail-sshd',
                'vps_plan_id' => $this->vmPlan->id,
                'os_image' => $this->execImage->name,
                'host_id' => $this->host->id,
                'password_mode' => 'generate',
                'ssh_key_ids' => [$sshKey->id],
            ]);

        $createResponse->assertStatus(202);
        $generatedPassword = (string) $createResponse->json('generated_password');
        $vmId = (int) $createResponse->json('virtual_machine.id');

        // 3. Idempotent replay
        $replayResponse = $this->actingAs($this->customer)
            ->withHeader('Idempotency-Key', 'p56-e2e-leak-001')
            ->postJson('/api/v1/vms', [
                'name' => 'p56-e2e-fail-sshd',
                'vps_plan_id' => $this->vmPlan->id,
                'os_image' => $this->execImage->name,
                'host_id' => $this->host->id,
                'password_mode' => 'generate',
                'ssh_key_ids' => [$sshKey->id],
            ]);

        $replayResponse->assertStatus(202)
            ->assertHeader('X-Idempotent-Replay', 'true');
        $this->assertNull($replayResponse->json('generated_password'));
        $this->assertTrue((bool) $replayResponse->json('password_already_revealed'));

        // 4. Run ProvisionVmJob then AccessProvisionJob with failing SSH installation
        $vm = VirtualMachine::query()->findOrFail($vmId);
        $provision = AccessProvision::query()->where('vm_id', $vm->id)->firstOrFail();
        $hashedPassword = (string) $provision->hashed_password;

        (new ProvisionVmJob($vm->id))->handle(app(HypervisorManager::class));
        $vm->refresh();
        $this->assertTrue($vm->status->equals(Running::class));

        $this->driver->setAgentReady($vm, true);
        $this->driver->seedFile($vm, '/etc/shadow', "root:*:19900:0:99999:7:::\nubuntu:*:19900:0:99999:7:::\n", 0, 42, '0640');
        $this->driver->setExecHandler($vm, static function (VirtualMachine $targetVm, array $command): ExecResult {
            $cmd0 = $command[0] ?? '';
            $script = $command[2] ?? '';

            if ($cmd0 === 'getent') {
                return new ExecResult(0, "ubuntu:x:1000:1000::/home/ubuntu:/bin/bash\n", '');
            }

            if (str_contains($script, 'systemctl is-active --quiet ssh')) {
                return new ExecResult(3, '', '');
            }

            if (str_contains($script, 'apt-get') && str_contains($script, 'update')) {
                return new ExecResult(100, '', 'Temporary network error installing sshd');
            }

            if (str_contains($command[2] ?? '', 'sshd -T')) {
                return new ExecResult(0, "port 22\npasswordauthentication no\npubkeyauthentication yes\n", '');
            }

            if (str_contains($command[2] ?? '', 'ss -ltnH')) {
                return new ExecResult(0, "LISTEN 0 128 0.0.0.0:22 0.0.0.0:*\n", '');
            }

            return new ExecResult(0, '', '');
        });

        app()->call([new AccessProvisionJob($vm->id, $provision->id, 1), 'handle']);

        $vm->refresh();
        $provision->refresh();

        $this->assertSame(AccessStatus::Failed, $vm->access_status);
        $this->assertSame('ssh_install_failed', $vm->access_error);
        $this->assertNull($provision->hashed_password);

        $this->harness->assertNoSecretLeaks([
            $invalidSecret,
            $generatedPassword,
            $hashedPassword,
        ]);
    }

    public function test_key_only_provisioning_applies_nopasswd_sudo_and_disables_ssh_password_auth(): void
    {
        Queue::fake([ProvisionVmJob::class, AccessProvisionJob::class]);

        $sshKey = SshKey::factory()->create(['user_id' => $this->customer->id]);

        $createResponse = $this->actingAs($this->customer)
            ->postJson('/api/v1/vms', [
                'name' => 'p56-keyonly-policy',
                'vps_plan_id' => $this->vmPlan->id,
                'os_image' => $this->execImage->name,
                'host_id' => $this->host->id,
                'password_mode' => 'none',
                'ssh_key_ids' => [$sshKey->id],
            ])
            ->assertStatus(202);

        $vm = VirtualMachine::query()->findOrFail((int) $createResponse->json('virtual_machine.id'));

        (new ProvisionVmJob($vm->id))->handle(app(HypervisorManager::class));
        $vm->refresh();

        $this->driver->setAgentReady($vm, true);
        $this->driver->seedFile($vm, '/etc/shadow', "root:*:19900:0:99999:7:::\nubuntu:!:19900:0:99999:7:::\n", 0, 42, '0640');
        $this->driver->setExecHandler($vm, static function (VirtualMachine $targetVm, array $command): ExecResult {
            if (($command[0] ?? '') === 'getent') {
                return new ExecResult(0, "ubuntu:x:1000:1000::/home/ubuntu:/bin/bash\n", '');
            }

            if (($command[0] ?? '') === 'id' && ($command[1] ?? '') === '-u') {
                return new ExecResult(0, "1000\n", '');
            }

            if (str_contains($command[2] ?? '', 'sshd -T')) {
                return new ExecResult(0, "port 22\npasswordauthentication no\npubkeyauthentication yes\n", '');
            }

            if (str_contains($command[2] ?? '', 'ss -ltnH')) {
                return new ExecResult(0, "LISTEN 0 128 0.0.0.0:22 0.0.0.0:*\n", '');
            }

            return new ExecResult(0, '', '');
        });

        app()->call([new AccessProvisionJob($vm->id, null, 1), 'handle']);

        $vm->refresh();
        $this->assertSame(AccessStatus::Applied, $vm->access_status);

        $sudoersDropIn = $this->driver->readFile($vm, '/etc/sudoers.d/99-ognivo-access');
        $this->assertNotNull($sudoersDropIn);
        $this->assertSame("ubuntu ALL=(ALL) NOPASSWD:ALL\n", $sudoersDropIn->content);

        $sshdDropIn = $this->driver->readFile($vm, '/etc/ssh/sshd_config.d/00-ognivo-access.conf');
        $this->assertNotNull($sshdDropIn);
        $this->assertSame("PasswordAuthentication no\n", $sshdDropIn->content);

        $this->harness->assertNoSecretLeaks([$sshKey->public_key]);
    }

    private function createPublishedVmPlan(): VpsPlan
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
            'instance_type' => 'virtual-machine',
            'net_download_mbps' => null,
            'net_upload_mbps' => null,
        ]);

        $plan->forceFill(['current_version_id' => $version->id])->save();

        return $plan->fresh() ?? $plan;
    }

    private function createImageWithVmProfile(
        string $name,
        bool $hasAgent,
        bool $hasCloudInit,
        SshServerMode $sshServer,
        ?string $defaultUser,
    ): Image {
        $image = Image::create([
            'name' => $name,
            'source' => 'https://images.linuxcontainers.org',
            'protocol' => 'simplestreams',
            'os_type' => 'linux',
            'enabled' => true,
        ]);

        $image->hosts()->syncWithoutDetaching([$this->host->id]);

        ImageTypeProfile::factory()->forVirtualMachine(hasAgent: $hasAgent, hasCloudInit: $hasCloudInit)->create([
            'image_id' => $image->id,
            'ssh_server' => $sshServer,
            'default_user' => $defaultUser,
            'capabilities_source' => CapabilitiesSource::Declared,
        ]);

        return $image;
    }

    public function test_ssh_password_auth_derivation_matrix_on_create(): void
    {
        $plan = $this->createPublishedVmPlan();
        $sshKey = SshKey::factory()->create(['user_id' => $this->customer->id]);
        $sshImage = $this->createImageWithVmProfile('ubuntu/matrix-ssh', hasAgent: true, hasCloudInit: true, sshServer: SshServerMode::Present, defaultUser: 'ubuntu');
        $absentImage = $this->createImageWithVmProfile('alpine/matrix-absent', hasAgent: true, hasCloudInit: true, sshServer: SshServerMode::Absent, defaultUser: 'root');

        // 1. Password + no keys + ssh_server != absent -> true
        $r1 = $this->actingAs($this->customer)->postJson('/api/v1/vms', [
            'name' => 'matrix-pw-nokeys',
            'vps_plan_id' => $plan->id,
            'os_image' => $sshImage->name,
            'host_id' => $this->host->id,
            'password_mode' => 'generate',
        ])->assertStatus(202);
        $r1->assertJsonPath('virtual_machine.ssh_password_auth', true);
        $vm1 = VirtualMachine::query()->findOrFail((int) $r1->json('virtual_machine.id'));
        $this->assertTrue($vm1->guest_password_set);
        $this->assertTrue($vm1->ssh_password_auth);

        // 2. Password + keys -> false
        $r2 = $this->actingAs($this->customer)->postJson('/api/v1/vms', [
            'name' => 'matrix-pw-keys',
            'vps_plan_id' => $plan->id,
            'os_image' => $sshImage->name,
            'host_id' => $this->host->id,
            'password_mode' => 'generate',
            'ssh_key_ids' => [$sshKey->id],
        ])->assertStatus(202);
        $r2->assertJsonPath('virtual_machine.ssh_password_auth', false);
        $vm2 = VirtualMachine::query()->findOrFail((int) $r2->json('virtual_machine.id'));
        $this->assertTrue($vm2->guest_password_set);
        $this->assertFalse($vm2->ssh_password_auth);

        // 3. No password + keys -> false
        $r3 = $this->actingAs($this->customer)->postJson('/api/v1/vms', [
            'name' => 'matrix-nopw-keys',
            'vps_plan_id' => $plan->id,
            'os_image' => $sshImage->name,
            'host_id' => $this->host->id,
            'password_mode' => 'none',
            'ssh_key_ids' => [$sshKey->id],
        ])->assertStatus(202);
        $r3->assertJsonPath('virtual_machine.ssh_password_auth', false);
        $vm3 = VirtualMachine::query()->findOrFail((int) $r3->json('virtual_machine.id'));
        $this->assertFalse($vm3->guest_password_set);
        $this->assertFalse($vm3->ssh_password_auth);

        // 4. Password + no keys + ssh_server == absent -> false
        $r4 = $this->actingAs($this->customer)->postJson('/api/v1/vms', [
            'name' => 'matrix-pw-absent',
            'vps_plan_id' => $plan->id,
            'os_image' => $absentImage->name,
            'host_id' => $this->host->id,
            'password_mode' => 'generate',
        ])->assertStatus(202);
        $r4->assertJsonPath('virtual_machine.ssh_password_auth', false);
        $vm4 = VirtualMachine::query()->findOrFail((int) $r4->json('virtual_machine.id'));
        $this->assertTrue($vm4->guest_password_set);
        $this->assertFalse($vm4->ssh_password_auth);
    }
}
