<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Audit\AuditAction;
use App\Enums\Image\CapabilitiesSource;
use App\Enums\Image\SshServerMode;
use App\Enums\Vm\AccessMethod;
use App\Enums\Vm\AccessStatus;
use App\Jobs\AccessProvisionJob;
use App\Models\AccessProvision;
use App\Models\AuditLog;
use App\Models\Host;
use App\Models\Image;
use App\Models\ImageTypeProfile;
use App\Models\SshKey;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Services\Access\GuestPasswordHasher;
use App\Services\Access\VmAccessService;
use App\Services\GuestAccessService;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorGateway;
use App\Services\Hypervisor\HypervisorManager;
use App\States\Vm\Running;
use App\States\Vm\Stopped;
use App\ValueObjects\Hypervisor\ExecResult;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Spatie\Permission\Models\Role;
use Tests\Support\SecretLeakHarness;
use Tests\TestCase;

final class VmAccessActionsTest extends TestCase
{
    use RefreshDatabase;

    private SecretLeakHarness $harness;

    private FakeHypervisorDriver $driver;

    private User $owner;

    private User $otherTenant;

    private User $admin;

    private Host $host;

    private Image $execImage;

    private Image $cloudInitOnlyImage;

    private Image $sshAbsentImage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->harness = SecretLeakHarness::capture();

        config([
            'app.allow_fake_driver' => true,
        ]);

        $this->driver = new FakeHypervisorDriver;
        HypervisorManager::fake($this->driver);

        app()->instance(
            GuestAccessService::class,
            new GuestAccessService(app(HypervisorGateway::class), backoffBaseSeconds: 0),
        );

        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $this->owner = User::factory()->create([
            'status' => 'active',
            'project_name' => 'proj-p6-owner',
        ]);
        $this->owner->assignRole('customer');

        $this->otherTenant = User::factory()->create([
            'status' => 'active',
            'project_name' => 'proj-p6-other',
        ]);
        $this->otherTenant->assignRole('customer');

        $this->admin = User::factory()->create([
            'status' => 'active',
            'project_name' => 'proj-p6-admin',
        ]);
        $this->admin->assignRole('admin');

        $this->host = Host::create([
            'name' => 'p6-access-host',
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

        $this->execImage = $this->createImageWithVmProfile(
            name: 'images:ubuntu/24.04-p6-exec',
            hasAgent: true,
            hasCloudInit: true,
            sshServer: SshServerMode::Present,
            defaultUser: 'ubuntu',
        );

        $this->cloudInitOnlyImage = $this->createImageWithVmProfile(
            name: 'images:ubuntu/24.04-p6-cloudinit',
            hasAgent: false,
            hasCloudInit: true,
            sshServer: SshServerMode::Present,
            defaultUser: 'ubuntu',
        );

        $this->sshAbsentImage = $this->createImageWithVmProfile(
            name: 'images:alpine/3.21-p6-no-ssh',
            hasAgent: true,
            hasCloudInit: false,
            sshServer: SshServerMode::Absent,
            defaultUser: 'root',
        );
    }

    protected function tearDown(): void
    {
        HypervisorManager::resetFake();
        $this->harness->cleanup();

        parent::tearDown();
    }

    public function test_other_tenant_is_forbidden_from_all_post_create_access_endpoints(): void
    {
        $vm = $this->createVm([
            'access_status' => AccessStatus::Failed,
            'access_error' => 'agent_unavailable',
        ]);
        $ownerKey = SshKey::factory()->create(['user_id' => $this->owner->id]);

        $this->actingAs($this->otherTenant)
            ->postJson("/api/v1/vms/{$vm->id}/access/password", [
                'password_mode' => 'generate',
            ])
            ->assertStatus(403);

        $this->actingAs($this->otherTenant)
            ->putJson("/api/v1/vms/{$vm->id}/access/ssh-keys", [
                'ssh_key_ids' => [$ownerKey->id],
            ])
            ->assertStatus(403);

        $this->actingAs($this->otherTenant)
            ->postJson("/api/v1/vms/{$vm->id}/access/retry")
            ->assertStatus(403);
    }

    public function test_admin_can_perform_access_actions_using_instance_owners_ssh_keys(): void
    {
        $vm = $this->createVm();
        $ownerKey = SshKey::factory()->create(['user_id' => $this->owner->id]);
        $adminKey = SshKey::factory()->create(['user_id' => $this->admin->id]);

        $this->actingAs($this->admin)
            ->putJson("/api/v1/vms/{$vm->id}/access/ssh-keys", [
                'ssh_key_ids' => [$adminKey->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['ssh_key_ids.0']);

        $this->actingAs($this->admin)
            ->putJson("/api/v1/vms/{$vm->id}/access/ssh-keys", [
                'ssh_key_ids' => [$ownerKey->id],
            ])
            ->assertStatus(200)
            ->assertJsonPath('virtual_machine.ssh_keys.0.id', $ownerKey->id);

        $resetResponse = $this->actingAs($this->admin)
            ->postJson("/api/v1/vms/{$vm->id}/access/password", [
                'password_mode' => 'generate',
            ])
            ->assertStatus(200);

        $generated = (string) $resetResponse->json('generated_password');
        $this->assertSame(20, strlen($generated));

        $stagedHash = $this->extractLatestStagedPasswordHash($vm, 'ubuntu');
        $this->assertNotNull($stagedHash);
        $this->assertTrue(app(GuestPasswordHasher::class)->verify($generated, $stagedHash));

        $this->harness->assertNoSecretLeaks([$generated, $stagedHash, $ownerKey->public_key, $adminKey->public_key]);
    }

    public function test_stopped_instance_rejects_password_reset_ssh_keys_and_retry_with_422(): void
    {
        $vm = $this->createVm([
            'status' => Stopped::class,
            'access_status' => AccessStatus::Failed,
            'access_error' => 'agent_unavailable',
        ]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/vms/{$vm->id}/access/password", [
                'password_mode' => 'generate',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'INSTANCE_NOT_RUNNING');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/vms/{$vm->id}/access/ssh-keys", [
                'ssh_key_ids' => [],
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'INSTANCE_NOT_RUNNING');

        $this->actingAs($this->owner)
            ->postJson("/api/v1/vms/{$vm->id}/access/retry")
            ->assertStatus(422)
            ->assertJsonPath('code', 'INSTANCE_NOT_RUNNING');
    }

    public function test_cloud_init_without_agent_rejects_password_reset_and_ssh_keys_with_no_agent(): void
    {
        $vm = $this->createVm([
            'os_image' => $this->cloudInitOnlyImage->name,
            'access_method' => AccessMethod::CloudInit,
            'access_status' => AccessStatus::AppliedUnverified,
        ]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/vms/{$vm->id}/access/password", [
                'password_mode' => 'generate',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'NO_AGENT');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/vms/{$vm->id}/access/ssh-keys", [
                'ssh_key_ids' => [],
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'NO_AGENT');
    }

    public function test_pending_access_status_blocks_password_reset_and_ssh_keys_with_422(): void
    {
        $vm = $this->createVm([
            'access_status' => AccessStatus::Pending,
        ]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/vms/{$vm->id}/access/password", [
                'password_mode' => 'generate',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ACCESS_PENDING');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/vms/{$vm->id}/access/ssh-keys", [
                'ssh_key_ids' => [],
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ACCESS_PENDING');
    }

    public function test_ssh_server_absent_rejects_ssh_keys_update_but_allows_password_reset(): void
    {
        $vm = $this->createVm([
            'os_image' => $this->sshAbsentImage->name,
            'default_user' => 'root',
        ]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/vms/{$vm->id}/access/ssh-keys", [
                'ssh_key_ids' => [],
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'SSH_KEYS_NOT_SUPPORTED');

        $response = $this->actingAs($this->owner)
            ->postJson("/api/v1/vms/{$vm->id}/access/password", [
                'password_mode' => 'generate',
            ])
            ->assertStatus(200);

        $generated = (string) $response->json('generated_password');
        $stagedHash = $this->extractLatestStagedPasswordHash($vm, 'root');
        $this->assertNotNull($stagedHash);
        $this->assertTrue(app(GuestPasswordHasher::class)->verify($generated, $stagedHash));

        $this->harness->assertNoSecretLeaks([$generated, $stagedHash]);
    }

    public function test_generate_password_reset_sets_no_store_increments_revision_redacts_replay_and_audits_cleanly(): void
    {
        $vm = $this->createVm([
            'credential_revision' => 1,
        ]);

        $response = $this->actingAs($this->owner)
            ->withHeader('Idempotency-Key', 'p6-pw-reset-gen-001')
            ->postJson("/api/v1/vms/{$vm->id}/access/password", [
                'password_mode' => 'generate',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('virtual_machine.credential_revision', 2)
            ->assertJsonPath('virtual_machine.access_error', null);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $generated = $response->json('generated_password');
        $this->assertIsString($generated);
        $this->assertSame(20, strlen($generated));

        $vm->refresh();
        $this->assertSame(2, $vm->credential_revision);
        $this->assertNotNull($vm->access_applied_at);
        $this->assertNull($vm->access_error);

        /** @var AccessProvision $provision */
        $provision = AccessProvision::query()
            ->where('vm_id', $vm->id)
            ->where('credential_revision', 2)
            ->firstOrFail();
        $this->assertNull($provision->hashed_password);
        $this->assertNotNull($provision->consumed_at);

        $stagedHash = $this->extractLatestStagedPasswordHash($vm, 'ubuntu');
        $this->assertNotNull($stagedHash);
        $this->assertTrue(app(GuestPasswordHasher::class)->verify($generated, $stagedHash));

        /** @var AuditLog $audit */
        $audit = AuditLog::query()
            ->where('action', AuditAction::InstanceAccessPasswordReset->value)
            ->where('subject_id', (string) $vm->id)
            ->firstOrFail();
        $this->assertSame('tenant', $audit->visibility);
        $this->assertSame(2, $audit->context['credential_revision'] ?? null);
        $this->assertSame('generate', $audit->context['password_mode'] ?? null);

        $replay = $this->actingAs($this->owner)
            ->withHeader('Idempotency-Key', 'p6-pw-reset-gen-001')
            ->postJson("/api/v1/vms/{$vm->id}/access/password", [
                'password_mode' => 'generate',
            ]);

        $replay->assertStatus(200)
            ->assertHeader('X-Idempotent-Replay', 'true');
        $this->assertNull($replay->json('generated_password'));
        $this->assertTrue((bool) $replay->json('password_already_revealed'));

        $this->harness->assertNoSecretLeaks([$generated, $stagedHash]);
    }

    public function test_reset_password_switches_key_only_vm_from_nopasswd_to_password_sudo_and_enables_ssh_password_auth(): void
    {
        $vm = $this->createVm([
            'default_user' => 'ubuntu',
            'credential_revision' => 1,
        ]);

        $this->driver->seedFile($vm, '/etc/sudoers.d/99-ognivo-access', "ubuntu ALL=(ALL) NOPASSWD:ALL\n", 0, 0, '0440');
        $this->driver->seedFile($vm, '/etc/ssh/sshd_config.d/00-ognivo-access.conf', "PasswordAuthentication no\n", 0, 0, '0644');

        $response = $this->actingAs($this->owner)
            ->postJson("/api/v1/vms/{$vm->id}/access/password", [
                'password_mode' => 'generate',
            ])
            ->assertStatus(200);

        $generated = (string) $response->json('generated_password');
        $this->assertSame(20, strlen($generated));

        $sudoersDropIn = $this->driver->readFile($vm, '/etc/sudoers.d/99-ognivo-access');
        $this->assertNotNull($sudoersDropIn);
        $this->assertSame("ubuntu ALL=(ALL:ALL) ALL\n", $sudoersDropIn->content);
        $this->assertSame('0440', $sudoersDropIn->mode);

        $sshdDropIn = $this->driver->readFile($vm, '/etc/ssh/sshd_config.d/00-ognivo-access.conf');
        $this->assertNotNull($sshdDropIn);
        $this->assertSame("PasswordAuthentication yes\n", $sshdDropIn->content);
        $this->assertSame('0644', $sshdDropIn->mode);

        $this->harness->assertNoSecretLeaks([$generated]);
    }

    public function test_custom_password_reset_validates_bounds_does_not_reveal_password_and_audits_without_secrets(): void
    {
        $vm = $this->createVm(['credential_revision' => 1]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/vms/{$vm->id}/access/password", [
                'password_mode' => 'custom',
                'password' => 'too-short',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password']);

        $customPassword = 'SuperSecureCustomPassword!2026';

        $response = $this->actingAs($this->owner)
            ->postJson("/api/v1/vms/{$vm->id}/access/password", [
                'password_mode' => 'custom',
                'password' => $customPassword,
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('virtual_machine.credential_revision', 2)
            ->assertJsonMissingPath('generated_password');

        $stagedHash = $this->extractLatestStagedPasswordHash($vm, 'ubuntu');
        $this->assertNotNull($stagedHash);
        $this->assertTrue(app(GuestPasswordHasher::class)->verify($customPassword, $stagedHash));

        /** @var AuditLog $audit */
        $audit = AuditLog::query()
            ->where('action', AuditAction::InstanceAccessPasswordReset->value)
            ->where('subject_id', (string) $vm->id)
            ->firstOrFail();
        $this->assertSame('custom', $audit->context['password_mode'] ?? null);

        $this->harness->assertNoSecretLeaks([$customPassword, $stagedHash]);
    }

    public function test_password_reset_rate_limit_enforces_five_per_hour_per_instance(): void
    {
        $vm = $this->createVm();
        $otherVm = $this->createVm(['name' => 'p6-vm-other']);
        RateLimiter::clear("vm:{$vm->id}");
        RateLimiter::clear("vm:{$otherVm->id}");

        $secrets = [];

        for ($i = 1; $i <= 5; $i++) {
            $res = $this->actingAs($this->owner)
                ->postJson("/api/v1/vms/{$vm->id}/access/password", [
                    'password_mode' => 'generate',
                ])
                ->assertStatus(200);
            $secrets[] = (string) $res->json('generated_password');
        }

        $throttled = $this->actingAs($this->owner)
            ->postJson("/api/v1/vms/{$vm->id}/access/password", [
                'password_mode' => 'generate',
            ]);

        $throttled->assertStatus(429)
            ->assertJsonStructure(['message', 'retry_after']);

        $otherRes = $this->actingAs($this->owner)
            ->postJson("/api/v1/vms/{$otherVm->id}/access/password", [
                'password_mode' => 'generate',
            ])
            ->assertStatus(200);
        $secrets[] = (string) $otherRes->json('generated_password');

        $this->harness->assertNoSecretLeaks($secrets);
    }

    public function test_failed_set_password_leaves_credential_revision_and_old_password_unchanged(): void
    {
        $hasher = app(GuestPasswordHasher::class);
        $oldPassword = 'OriginalWorkingPassword#2026';
        $oldHash = $hasher->hash($oldPassword);

        $vm = $this->createVm(['credential_revision' => 3]);
        $this->driver->seedFile(
            $vm,
            '/etc/shadow',
            "root:*:19900:0:99999:7:::\nubuntu:{$oldHash}:19900:0:99999:7:::\n",
            0,
            42,
            '0640',
        );

        $this->driver->shouldFail['execInstance'] = true;

        $attemptedCustomPassword = 'NewPasswordThatFailsToApply#2026';
        $response = $this->actingAs($this->owner)
            ->postJson("/api/v1/vms/{$vm->id}/access/password", [
                'password_mode' => 'custom',
                'password' => $attemptedCustomPassword,
            ]);

        $response->assertStatus(422)
            ->assertJsonPath('code', 'AGENT_UNAVAILABLE')
            ->assertJsonValidationErrors(['password']);

        $vm->refresh();
        $this->assertSame(3, $vm->credential_revision);
        $this->assertSame(0, AccessProvision::query()->where('vm_id', $vm->id)->count());
        $this->assertSame(0, AuditLog::query()->where('action', AuditAction::InstanceAccessPasswordReset->value)->count());

        $this->driver->shouldFail['execInstance'] = false;
        $currentShadowHash = $this->extractShadowPasswordHash($vm, 'ubuntu');
        $this->assertSame($oldHash, $currentShadowHash);
        $this->assertTrue($hasher->verify($oldPassword, (string) $currentShadowHash));

        $this->harness->assertNoSecretLeaks([$oldPassword, $oldHash, $attemptedCustomPassword]);
    }

    public function test_sync_ssh_keys_updates_guest_preserving_manual_keys_syncs_pivot_and_audits_fingerprints_only(): void
    {
        $vm = $this->createVm(['credential_revision' => 2]);
        $key1 = SshKey::factory()->create(['user_id' => $this->owner->id, 'name' => 'laptop']);
        $key2 = SshKey::factory()->create(['user_id' => $this->owner->id, 'name' => 'desktop']);

        $manualKey = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIManualKeyPreservedOutsideBlock manual@host';
        $this->driver->seedFile(
            $vm,
            '/home/ubuntu/.ssh/authorized_keys',
            $manualKey."\n",
            1000,
            1000,
            '0600',
        );

        $response = $this->actingAs($this->owner)
            ->putJson("/api/v1/vms/{$vm->id}/access/ssh-keys", [
                'ssh_key_ids' => [$key1->id, $key2->id],
            ]);

        $response->assertStatus(200)
            ->assertJsonCount(2, 'virtual_machine.ssh_keys');

        $this->assertDatabaseHas('ssh_key_vm', ['virtual_machine_id' => $vm->id, 'ssh_key_id' => $key1->id]);
        $this->assertDatabaseHas('ssh_key_vm', ['virtual_machine_id' => $vm->id, 'ssh_key_id' => $key2->id]);

        $authKeys = $this->driver->readFile($vm, '/home/ubuntu/.ssh/authorized_keys')?->content ?? '';
        $this->assertStringContainsString($manualKey, $authKeys);
        $this->assertStringContainsString($key1->public_key, $authKeys);
        $this->assertStringContainsString($key2->public_key, $authKeys);

        /** @var AuditLog $audit */
        $audit = AuditLog::query()
            ->where('action', AuditAction::InstanceAccessSshKeysChanged->value)
            ->where('subject_id', (string) $vm->id)
            ->latest('id')
            ->firstOrFail();

        $this->assertSame('tenant', $audit->visibility);
        $this->assertSame(2, $audit->context['credential_revision'] ?? null);
        $this->assertEqualsCanonicalizing(
            [$key1->fingerprint, $key2->fingerprint],
            $audit->context['ssh_key_fingerprints'] ?? [],
        );

        $this->harness->assertNoSecretLeaks([$key1->public_key, $key2->public_key]);

        // Clearing managed keys with an empty array preserves the manual entry and detaches DB rows.
        $this->actingAs($this->owner)
            ->putJson("/api/v1/vms/{$vm->id}/access/ssh-keys", [
                'ssh_key_ids' => [],
            ])
            ->assertStatus(200)
            ->assertJsonCount(0, 'virtual_machine.ssh_keys');

        $this->assertSame(0, $vm->sshKeys()->count());
        $authKeysAfterClear = $this->driver->readFile($vm, '/home/ubuntu/.ssh/authorized_keys')?->content ?? '';
        $this->assertStringContainsString($manualKey, $authKeysAfterClear);
        $this->assertStringNotContainsString($key1->public_key, $authKeysAfterClear);
    }

    public function test_failed_sync_authorized_keys_leaves_pivot_association_unchanged(): void
    {
        $vm = $this->createVm();
        $existingKey = SshKey::factory()->create(['user_id' => $this->owner->id]);
        $newKey = SshKey::factory()->create(['user_id' => $this->owner->id]);
        $vm->sshKeys()->sync([$existingKey->id]);

        $this->driver->shouldFail['writeFile'] = true;

        $response = $this->actingAs($this->owner)
            ->putJson("/api/v1/vms/{$vm->id}/access/ssh-keys", [
                'ssh_key_ids' => [$newKey->id],
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['ssh_keys']);

        $this->assertSame([$existingKey->id], $vm->sshKeys()->pluck('ssh_keys.id')->all());
        $this->assertSame(0, AuditLog::query()->where('action', AuditAction::InstanceAccessSshKeysChanged->value)->count());
    }

    public function test_retry_dispatches_job_when_material_is_valid_and_rejects_expired_or_non_failed(): void
    {
        Queue::fake([AccessProvisionJob::class]);

        $appliedVm = $this->createVm(['access_status' => AccessStatus::Applied]);
        $this->actingAs($this->owner)
            ->postJson("/api/v1/vms/{$appliedVm->id}/access/retry")
            ->assertStatus(422)
            ->assertJsonPath('code', 'ACCESS_RETRY_NOT_ALLOWED');

        $secretHash = '$6$rounds=5000$retrytest1234567$ValidRetrySecretHashValue123456789012345678901234567890';

        // Case 1: Valid unexpired material -> dispatches AccessProvisionJob and resets access_status to Pending.
        $failedVm = $this->createVm([
            'name' => 'p6-retry-valid',
            'access_status' => AccessStatus::Failed,
            'access_error' => 'agent_unavailable',
            'access_progress' => [
                'wait_started_at' => now()->subMinutes(10)->timestamp,
                'password' => false,
                'keys' => false,
            ],
            'credential_revision' => 1,
        ]);

        $validProvision = AccessProvision::query()->create([
            'vm_id' => $failedVm->id,
            'credential_revision' => 1,
            'hashed_password' => $secretHash,
            'expires_at' => now()->addMinutes(15),
        ]);

        $this->actingAs($this->owner)
            ->withHeader('Idempotency-Key', 'p6-retry-valid-001')
            ->postJson("/api/v1/vms/{$failedVm->id}/access/retry")
            ->assertStatus(202)
            ->assertJsonPath('virtual_machine.access_status', AccessStatus::Pending->value)
            ->assertJsonPath('virtual_machine.access_error', null);

        $failedVm->refresh();
        $this->assertSame(AccessStatus::Pending, $failedVm->access_status);
        $this->assertNull($failedVm->access_error);
        $this->assertArrayNotHasKey('wait_started_at', $failedVm->access_progress ?? []);

        Queue::assertPushed(AccessProvisionJob::class, static function (AccessProvisionJob $job) use ($failedVm, $validProvision): bool {
            return $job->vmId === $failedVm->id
                && $job->accessProvisionId === $validProvision->id
                && $job->credentialRevision === 1;
        });

        // Case 2: Expired material when password step has not completed -> 422 ACCESS_MATERIAL_EXPIRED.
        $expiredVm = $this->createVm([
            'name' => 'p6-retry-expired',
            'access_status' => AccessStatus::Failed,
            'access_error' => 'agent_unavailable',
            'access_progress' => ['password' => false],
            'credential_revision' => 1,
        ]);

        AccessProvision::query()->create([
            'vm_id' => $expiredVm->id,
            'credential_revision' => 1,
            'hashed_password' => $secretHash,
            'expires_at' => now()->subMinute(),
        ]);

        $this->actingAs($this->owner)
            ->withHeader('Idempotency-Key', '')
            ->postJson("/api/v1/vms/{$expiredVm->id}/access/retry")
            ->assertStatus(422)
            ->assertJsonPath('code', 'ACCESS_MATERIAL_EXPIRED');

        // Case 3: Scrubbed material when password step ALREADY completed -> retry is allowed for remaining steps.
        $keysFailedVm = $this->createVm([
            'name' => 'p6-retry-keys-only',
            'access_status' => AccessStatus::Failed,
            'access_error' => 'authorized_keys_failed',
            'access_progress' => ['password' => true, 'keys' => false],
            'credential_revision' => 1,
        ]);

        AccessProvision::query()->create([
            'vm_id' => $keysFailedVm->id,
            'credential_revision' => 1,
            'hashed_password' => null,
            'expires_at' => now()->subMinute(),
            'consumed_at' => now()->subMinutes(2),
        ]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/vms/{$keysFailedVm->id}/access/retry")
            ->assertStatus(202)
            ->assertJsonPath('virtual_machine.access_status', AccessStatus::Pending->value);

        $this->harness->assertNoSecretLeaks([$secretHash]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createVm(array $overrides = []): VirtualMachine
    {
        return VirtualMachine::create(array_merge([
            'user_id' => $this->owner->id,
            'host_id' => $this->host->id,
            'name' => 'p6-vm-'.uniqid(),
            'incus_project' => 'proj-p6-owner',
            'instance_type' => 'virtual-machine',
            'status' => Running::class,
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
            'os_image' => $this->execImage->name,
            'access_method' => AccessMethod::Exec,
            'access_status' => AccessStatus::Applied,
            'default_user' => 'ubuntu',
            'credential_revision' => 1,
        ], $overrides));
    }

    private function createImageWithVmProfile(
        string $name,
        bool $hasAgent,
        bool $hasCloudInit,
        SshServerMode $sshServer,
        string $defaultUser,
    ): Image {
        $image = Image::create([
            'name' => $name,
            'alias' => $name,
            'source' => 'https://images.linuxcontainers.org',
            'protocol' => 'simplestreams',
            'os_type' => 'linux',
            'enabled' => true,
        ]);

        ImageTypeProfile::create([
            'image_id' => $image->id,
            'instance_type' => 'virtual-machine',
            'has_cloud_init' => $hasCloudInit,
            'has_agent' => $hasAgent,
            'agent_requires_cdrom' => false,
            'ssh_server' => $sshServer,
            'default_user' => $defaultUser,
            'capabilities_source' => CapabilitiesSource::Declared,
        ]);

        return $image;
    }

    private function extractLatestStagedPasswordHash(VirtualMachine $vm, string $user): ?string
    {
        $project = $vm->incus_project !== '' ? $vm->incus_project : 'default';
        $files = $this->driver->files["{$project}/{$vm->name}"] ?? [];

        $latestHash = null;
        foreach ($files as $path => $file) {
            if (! str_starts_with($path, '/run/ognivo-pw-')) {
                continue;
            }

            $this->assertSame(0, $file->uid);
            $this->assertSame(0, $file->gid);
            $this->assertSame('0600', $file->mode);

            $prefix = "{$user}:";
            if (str_starts_with($file->content, $prefix)) {
                $latestHash = trim(substr($file->content, strlen($prefix)));
            }
        }

        return $latestHash;
    }

    private function extractShadowPasswordHash(VirtualMachine $vm, string $user): ?string
    {
        $shadow = $this->driver->readFile($vm, '/etc/shadow')?->content;
        if ($shadow === null) {
            return null;
        }

        foreach (explode("\n", $shadow) as $line) {
            if (str_starts_with($line, "{$user}:")) {
                $parts = explode(':', $line);

                return $parts[1] ?? null;
            }
        }

        return null;
    }

    public function test_reset_password_returns_422_ssh_policy_not_effective_and_preserves_revision_when_verification_fails(): void
    {
        $vm = $this->createVm([
            'default_user' => 'ubuntu',
            'credential_revision' => 2,
        ]);

        $this->driver->setExecHandler($vm, static function (VirtualMachine $targetVm, array $command): ExecResult {
            $cmd0 = $command[0] ?? '';
            $script = $command[2] ?? '';

            if ($cmd0 === 'getent') {
                return new ExecResult(0, "ubuntu:x:1000:1000::/home/ubuntu:/bin/bash\n", '');
            }

            if ($cmd0 === '/bin/sh' && str_contains($script, 'sshd -T')) {
                return new ExecResult(
                    0,
                    "port 22\npasswordauthentication no\npubkeyauthentication yes\n",
                    '',
                );
            }

            return new ExecResult(0, '', '');
        });

        $this->actingAs($this->owner)
            ->postJson("/api/v1/vms/{$vm->id}/access/password", [
                'password_mode' => 'generate',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'SSH_POLICY_NOT_EFFECTIVE');

        $vm->refresh();
        $this->assertSame(2, $vm->credential_revision);
    }

    public function test_reset_sync_and_retry_acquire_guest_access_lock_and_return_access_pending_on_lock_timeout(): void
    {
        $vm = $this->createVm([
            'default_user' => 'ubuntu',
            'credential_revision' => 1,
        ]);

        $sshKey = SshKey::create([
            'user_id' => $this->owner->id,
            'name' => 'lock-test-key',
            'public_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAILockTestKey123456789012345678901234567890 lock@test',
            'fingerprint' => 'SHA256:LockTestKeyFingerprint1234567890123456789012',
        ]);

        $lock = \Mockery::mock(Lock::class);
        $lock->shouldReceive('block')
            ->times(3)
            ->with(5, \Mockery::type('callable'))
            ->andThrow(new LockTimeoutException);

        Cache::shouldReceive('lock')
            ->times(3)
            ->with("access:{$vm->id}", 660)
            ->andReturn($lock);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/vms/{$vm->id}/access/password", [
                'password_mode' => 'generate',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ACCESS_PENDING');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/vms/{$vm->id}/access/ssh-keys", [
                'ssh_key_ids' => [$sshKey->id],
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'ACCESS_PENDING');

        $vm->update(['access_status' => AccessStatus::Failed]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/vms/{$vm->id}/access/retry")
            ->assertStatus(422)
            ->assertJsonPath('code', 'ACCESS_PENDING');
    }

    public function test_reset_password_increments_credential_revision_atomically_across_sequential_calls(): void
    {
        $vm = $this->createVm([
            'default_user' => 'ubuntu',
            'credential_revision' => 5,
        ]);

        $staleVm = VirtualMachine::query()->findOrFail($vm->id);

        /** @var VmAccessService $service */
        $service = app(VmAccessService::class);
        $service->resetPassword($vm, 'generate');
        $service->resetPassword($staleVm, 'generate');

        $fresh = VirtualMachine::query()->findOrFail($vm->id);
        $this->assertSame(7, $fresh->credential_revision);
    }
}
