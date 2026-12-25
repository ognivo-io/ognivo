<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs;

use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Enums\Image\CapabilitiesSource;
use App\Enums\Image\SshServerMode;
use App\Enums\QueueName;
use App\Enums\Vm\AccessMethod;
use App\Enums\Vm\AccessStatus;
use App\Exceptions\GuestAccessException;
use App\Jobs\AccessProvisionJob;
use App\Models\AccessProvision;
use App\Models\Host;
use App\Models\Image;
use App\Models\ImageTypeProfile;
use App\Models\SshKey;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Services\Access\GuestAccessLock;
use App\Services\GuestAccessService;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\GuestOs\GuestOsResolver;
use App\Services\Hypervisor\HypervisorGateway;
use App\Services\Hypervisor\HypervisorManager;
use App\States\Vm\Running;
use App\ValueObjects\Hypervisor\ExecResult;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\Support\SecretLeakHarness;
use Tests\TestCase;

final class AccessProvisionJobTest extends TestCase
{
    use RefreshDatabase;

    private FakeHypervisorDriver $driver;

    private Host $host;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.allow_fake_driver' => true]);

        $this->driver = new FakeHypervisorDriver;
        HypervisorManager::fake($this->driver);

        app()->instance(
            GuestAccessService::class,
            new GuestAccessService(app(HypervisorGateway::class), backoffBaseSeconds: 0),
        );

        $this->host = Host::create([
            'name' => 'access-job-node-'.uniqid(),
            'endpoint_url' => 'https://fake.local:8443',
            'driver' => 'fake',
            'is_active' => true,
        ]);

        $this->user = User::factory()->create(['status' => 'active']);
    }

    protected function tearDown(): void
    {
        HypervisorManager::resetFake();
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_cloud_init_fallback_marks_applied_unverified_records_warning_and_audits_without_secrets(): void
    {
        $harness = SecretLeakHarness::capture();
        $secretHash = '$6$rounds=5000$cloudinitsalt123$CloudInitSecretHashNeverLoggedAnywhere1234567890';

        try {
            $image = $this->createImageWithProfile(
                name: 'ubuntu/24.04-cloud',
                instanceType: 'virtual-machine',
                hasCloudInit: true,
                hasAgent: false,
                sshServer: SshServerMode::Present,
                defaultUser: 'ubuntu',
            );

            $vm = $this->createVm([
                'os_image' => $image->name,
                'access_method' => AccessMethod::CloudInit,
                'access_status' => AccessStatus::Pending,
                'default_user' => 'root',
                'credential_revision' => 2,
                'guest_password_set' => true,
            ]);

            $provision = AccessProvision::query()->create([
                'vm_id' => $vm->id,
                'credential_revision' => 2,
                'hashed_password' => $secretHash,
                'expires_at' => now()->addMinutes(15),
                'consumed_at' => now(),
            ]);

            $sshKey = SshKey::factory()->create(['user_id' => $this->user->id]);
            $vm->sshKeys()->attach($sshKey->id);

            $this->runJob(new AccessProvisionJob($vm->id, $provision->id, 2));

            $vm->refresh();
            $this->assertTrue($vm->status->equals(Running::class));
            $this->assertSame(AccessStatus::AppliedUnverified, $vm->access_status);
            $this->assertNotNull($vm->access_applied_at);
            $this->assertNull($vm->access_error);
            $this->assertSame(['root_ssh_password_may_be_refused'], $vm->access_warnings);

            $audit = DB::table('audit_logs')
                ->where('action', AuditAction::InstanceAccessProvisioned->value)
                ->first();
            $this->assertNotNull($audit);
            $this->assertSame(AuditOutcome::Success->value, $audit->outcome);

            /** @var array<string, mixed> $context */
            $context = json_decode((string) $audit->context, true);
            $this->assertSame('cloud_init', $context['access_method']);
            $this->assertSame(2, $context['credential_revision']);
            $this->assertSame([$sshKey->fingerprint], $context['ssh_key_fingerprints']);

            $harness->assertNoSecretLeaks([$secretHash, $sshKey->public_key]);
        } finally {
            $harness->cleanup();
        }
    }

    public function test_access_method_none_marks_applied_cleanly(): void
    {
        $vm = $this->createVm([
            'access_method' => AccessMethod::None,
            'access_status' => AccessStatus::Pending,
        ]);

        $this->runJob(new AccessProvisionJob($vm->id, null, 1));

        $vm->refresh();
        $this->assertSame(AccessStatus::Applied, $vm->access_status);
        $this->assertNotNull($vm->access_applied_at);
        $this->assertNull($vm->access_error);
    }

    public function test_exec_full_flow_provisions_cloud_init_password_keys_sshd_and_emits_clean_audits(): void
    {
        $harness = SecretLeakHarness::capture();
        $secretHash = '$6$rounds=5000$execfullsalt1234$ExecSecretHashNeverEverLeakedInLogsOrAudit123456';

        try {
            $image = $this->createImageWithProfile(
                name: 'debian/12-custom',
                instanceType: 'container',
                hasCloudInit: true,
                hasAgent: true,
                sshServer: SshServerMode::Install,
                defaultUser: 'debian',
            );

            $vm = $this->createVm([
                'instance_type' => 'container',
                'os_image' => $image->name,
                'access_method' => AccessMethod::Exec,
                'access_status' => AccessStatus::Pending,
                'default_user' => 'debian-custom',
                'credential_revision' => 3,
                'guest_password_set' => true,
                'ssh_password_auth' => true,
            ]);

            $provision = AccessProvision::query()->create([
                'vm_id' => $vm->id,
                'credential_revision' => 3,
                'hashed_password' => $secretHash,
                'expires_at' => now()->addMinutes(15),
            ]);

            $sshKey = SshKey::factory()->create(['user_id' => $this->user->id]);
            $vm->sshKeys()->attach($sshKey->id);

            $this->driver->setInstanceStatus($vm, 'Running');
            $this->driver->setAgentReady($vm, true);

            $sshdActive = false;
            $passwordStagedUser = null;

            $this->driver->setExecHandler($vm, function (VirtualMachine $targetVm, array $command) use (&$sshdActive, &$passwordStagedUser): ExecResult {
                $cmd0 = $command[0] ?? '';

                if ($cmd0 === 'cloud-init') {
                    return new ExecResult(0, "status: done\n", '');
                }

                if ($cmd0 === 'getent' && ($command[2] ?? '') === 'debian-custom') {
                    return new ExecResult(0, "debian-custom:x:1001:1001::/home/debian-custom:/bin/bash\n", '');
                }

                $script = $command[2] ?? '';
                if (str_starts_with($script, 'chpasswd -e < "$1"')) {
                    $tmpPath = $command[4] ?? '';
                    $file = $this->driver->files['default/'.$targetVm->name][$tmpPath] ?? null;
                    if ($file !== null && str_contains($file->content, ':')) {
                        $passwordStagedUser = explode(':', $file->content, 2)[0];
                    }

                    return new ExecResult(0, '', '');
                }

                if (str_contains($script, 'systemctl is-active --quiet ssh')) {
                    return new ExecResult($sshdActive ? 0 : 3, '', '');
                }

                if ($script === 'systemctl enable --now ssh') {
                    $sshdActive = true;

                    return new ExecResult(0, '', '');
                }

                if (($verify = $this->maybeSimulateSshVerify($command, 'yes')) !== null) {
                    return $verify;
                }

                return new ExecResult(0, '', '');
            });

            $this->runJob(new AccessProvisionJob($vm->id, $provision->id, 3));

            $vm->refresh();
            $provision->refresh();

            $this->assertTrue($vm->status->equals(Running::class));
            $this->assertSame(AccessStatus::Applied, $vm->access_status);
            $this->assertNotNull($vm->access_applied_at);
            $this->assertNull($vm->access_error);
            $this->assertSame([
                'cloud_init' => true,
                'user' => true,
                'password' => true,
                'keys' => true,
                'sshd' => true,
                'access_policy' => true,
                'verified' => true,
            ], $vm->access_progress);

            $sudoersPolicy = $this->driver->files['default/'.$vm->name]['/etc/sudoers.d/99-ognivo-access'] ?? null;
            $this->assertNotNull($sudoersPolicy);
            $this->assertSame("debian-custom ALL=(ALL:ALL) ALL\n", $sudoersPolicy->content);

            $sshAuthDropIn = $this->driver->files['default/'.$vm->name]['/etc/ssh/sshd_config.d/00-ognivo-access.conf'] ?? null;
            $this->assertNotNull($sshAuthDropIn);
            $this->assertSame("PasswordAuthentication yes\n", $sshAuthDropIn->content);

            // C5.3: GuestAccessService::resolveDefaultUser preferred $vm->default_user over profile default_user
            $this->assertSame('debian-custom', $passwordStagedUser);

            // Secret cleared immediately after setPassword
            $this->assertNull($provision->hashed_password);
            $this->assertNotNull($provision->consumed_at);
            $this->assertTrue($provision->isConsumed());

            // Authorized keys written inside resolved home
            $authKeys = $this->driver->files['default/'.$vm->name]['/home/debian-custom/.ssh/authorized_keys'] ?? null;
            $this->assertNotNull($authKeys);
            $this->assertStringContainsString($sshKey->public_key, $authKeys->content);

            // Audit logs recorded for sshd install and access provisioned without secrets or key bodies
            $sshdAudit = DB::table('audit_logs')
                ->where('action', AuditAction::InstanceAccessSshdInstalled->value)
                ->first();
            $this->assertNotNull($sshdAudit);
            $this->assertSame(AuditOutcome::Success->value, $sshdAudit->outcome);

            $provisionedAudit = DB::table('audit_logs')
                ->where('action', AuditAction::InstanceAccessProvisioned->value)
                ->first();
            $this->assertNotNull($provisionedAudit);
            $this->assertSame(AuditOutcome::Success->value, $provisionedAudit->outcome);

            /** @var array<string, mixed> $context */
            $context = json_decode((string) $provisionedAudit->context, true);
            $this->assertSame($vm->id, $context['vm_id']);
            $this->assertSame('exec', $context['access_method']);
            $this->assertSame(3, $context['credential_revision']);
            $this->assertSame([$sshKey->fingerprint], $context['ssh_key_fingerprints']);

            $harness->assertNoSecretLeaks([$secretHash, $sshKey->public_key]);
        } finally {
            $harness->cleanup();
        }
    }

    public function test_exec_resumes_only_remaining_steps_after_ssh_install_failure_and_keeps_vm_running(): void
    {
        $image = $this->createImageWithProfile(
            name: 'ubuntu/24.04-minimal',
            instanceType: 'virtual-machine',
            hasCloudInit: false,
            hasAgent: true,
            sshServer: SshServerMode::Install,
            defaultUser: 'ubuntu',
        );

        $vm = $this->createVm([
            'os_image' => $image->name,
            'access_method' => AccessMethod::Exec,
            'access_status' => AccessStatus::Pending,
            'default_user' => 'ubuntu',
            'guest_password_set' => true,
            'ssh_password_auth' => true,
        ]);

        $provision = AccessProvision::query()->create([
            'vm_id' => $vm->id,
            'credential_revision' => 1,
            'hashed_password' => '$6$rounds=5000$resumesalt123456$ResumePasswordHash1234567890',
            'expires_at' => now()->addMinutes(15),
        ]);

        $sshKey = SshKey::factory()->create(['user_id' => $this->user->id]);
        $vm->sshKeys()->attach($sshKey->id);

        $this->driver->setInstanceStatus($vm, 'Running');
        $this->driver->setAgentReady($vm, true);
        // Seed unlocked shadow so syncAuthorizedKeys does not issue a second chpasswd call for unlock
        $this->driver->seedFile($vm, '/etc/shadow', "root:*:19900:0:99999:7:::\nubuntu:*:19900:0:99999:7:::\n", 0, 42, '0640');

        $passwordCalls = 0;
        $getentCalls = 0;
        $userCheckCalls = 0;
        $sshInstallShouldSucceed = false;
        $sshdActive = false;

        $this->driver->setExecHandler($vm, function (VirtualMachine $targetVm, array $command) use (
            &$passwordCalls,
            &$getentCalls,
            &$userCheckCalls,
            &$sshInstallShouldSucceed,
            &$sshdActive,
        ): ExecResult {
            $cmd0 = $command[0] ?? '';
            $script = $command[2] ?? '';

            if ($cmd0 === 'id' && ($command[1] ?? '') === '-u') {
                $userCheckCalls++;

                return new ExecResult(0, "1000\n", '');
            }

            if ($cmd0 === 'getent') {
                $getentCalls++;

                return new ExecResult(0, "ubuntu:x:1000:1000::/home/ubuntu:/bin/bash\n", '');
            }

            if (str_starts_with($script, 'chpasswd -e < "$1"')) {
                $passwordCalls++;

                return new ExecResult(0, '', '');
            }

            if (str_contains($script, 'systemctl is-active --quiet ssh')) {
                return new ExecResult($sshdActive ? 0 : 3, '', '');
            }

            if (str_contains($script, 'apt-get') && str_contains($script, 'update')) {
                return $sshInstallShouldSucceed
                    ? new ExecResult(0, '', '')
                    : new ExecResult(100, '', 'Temporary network error');
            }

            if ($script === 'systemctl enable --now ssh') {
                $sshdActive = true;

                return new ExecResult(0, '', '');
            }

            if (($verify = $this->maybeSimulateSshVerify($command, 'yes')) !== null) {
                return $verify;
            }

            return new ExecResult(0, '', '');
        });

        // Attempt 1: password + keys succeed, sshd fails
        $this->runJob(new AccessProvisionJob($vm->id, $provision->id, 1));

        $vm->refresh();
        $provision->refresh();

        $this->assertTrue($vm->status->equals(Running::class));
        $this->assertFalse($this->driver->wasInstanceDeleted($vm));
        $this->assertSame(AccessStatus::Failed, $vm->access_status);
        $this->assertSame('ssh_install_failed', $vm->access_error);
        $this->assertSame([
            'user' => true,
            'password' => true,
            'keys' => true,
            'sshd' => false,
        ], $vm->access_progress);
        $this->assertNull($provision->hashed_password);
        $this->assertSame(1, $userCheckCalls);
        $this->assertSame(1, $passwordCalls);
        $this->assertSame(1, $getentCalls);

        $failedAudit = DB::table('audit_logs')
            ->where('action', AuditAction::InstanceAccessFailed->value)
            ->first();
        $this->assertNotNull($failedAudit);

        // Attempt 2: retry skips user, password & keys and executes only ensureSshServer + access_policy
        $sshInstallShouldSucceed = true;
        $this->runJob(new AccessProvisionJob($vm->id, $provision->id, 1));

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Running::class));
        $this->assertSame(AccessStatus::Applied, $vm->access_status);
        $this->assertNull($vm->access_error);
        $this->assertSame([
            'user' => true,
            'password' => true,
            'keys' => true,
            'sshd' => true,
            'access_policy' => true,
            'verified' => true,
        ], $vm->access_progress);
        $this->assertSame(1, $userCheckCalls);
        $this->assertSame(1, $passwordCalls);
        $this->assertSame(1, $getentCalls);
    }

    public function test_agent_unavailable_releases_within_window_then_fails_after_180_seconds(): void
    {
        $start = Carbon::create(2026, 12, 4, 10, 0, 0);
        Carbon::setTestNow($start);

        $vm = $this->createVm([
            'access_method' => AccessMethod::Exec,
            'access_status' => AccessStatus::Pending,
        ]);

        // Simulate transient Stopped/rebooting or unready agent
        $this->driver->setInstanceStatus($vm, 'Stopped');
        $this->driver->setAgentReady($vm, false);

        $this->runJob(new AccessProvisionJob($vm->id, null, 1));

        $vm->refresh();
        $this->assertSame(AccessStatus::Pending, $vm->access_status);
        $this->assertSame($start->timestamp, $vm->access_progress['wait_started_at'] ?? null);

        // Advance beyond 180s window while agent remains unavailable
        Carbon::setTestNow($start->copy()->addSeconds(181));
        $this->runJob(new AccessProvisionJob($vm->id, null, 1));

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Running::class));
        $this->assertSame(AccessStatus::Failed, $vm->access_status);
        $this->assertSame('agent_unavailable', $vm->access_error);

        $failedAudit = DB::table('audit_logs')
            ->where('action', AuditAction::InstanceAccessFailed->value)
            ->first();
        $this->assertNotNull($failedAudit);
    }

    public function test_chpasswd_unavailable_marks_failed_keeps_vm_running_and_leaks_no_secrets(): void
    {
        $harness = SecretLeakHarness::capture();
        $secretHash = '$6$rounds=5000$chpasswdfail1234$ChpasswdFailSecretHashNeverLeaked1234567890';

        try {
            $vm = $this->createVm([
                'access_method' => AccessMethod::Exec,
                'access_status' => AccessStatus::Pending,
                'default_user' => 'ubuntu',
            ]);

            $provision = AccessProvision::query()->create([
                'vm_id' => $vm->id,
                'credential_revision' => 1,
                'hashed_password' => $secretHash,
                'expires_at' => now()->addMinutes(15),
            ]);

            $this->driver->setInstanceStatus($vm, 'Running');
            $this->driver->setAgentReady($vm, true);
            $this->driver->setExecHandler($vm, static function (VirtualMachine $targetVm, array $command): ExecResult {
                if (($command[0] ?? '') === 'cloud-init' || ($command[0] ?? '') === 'id') {
                    return new ExecResult(0, "status: done\n", '');
                }

                if (($command[0] ?? '') === '/bin/sh' && (str_contains($command[2] ?? '', 'id -Gn') || str_contains($command[2] ?? '', 'command -v sudo') || str_contains($command[2] ?? '', 'command -v visudo'))) {
                    return new ExecResult(0, '', '');
                }

                if (($command[0] ?? '') === 'visudo') {
                    return new ExecResult(0, '', '');
                }

                return new ExecResult(127, '', 'chpasswd: not found');
            });

            $this->runJob(new AccessProvisionJob($vm->id, $provision->id, 1));

            $vm->refresh();
            $this->assertTrue($vm->status->equals(Running::class));
            $this->assertSame(AccessStatus::Failed, $vm->access_status);
            $this->assertSame('chpasswd_unavailable', $vm->access_error);

            $harness->assertNoSecretLeaks([$secretHash]);
        } finally {
            $harness->cleanup();
        }
    }

    public function test_expired_access_provision_marks_failed_with_access_material_expired(): void
    {
        $image = $this->createImageWithProfile(
            name: 'ubuntu/24.04-no-cloud-init',
            instanceType: 'virtual-machine',
            hasCloudInit: false,
            hasAgent: true,
            sshServer: SshServerMode::Present,
            defaultUser: 'ubuntu',
        );

        $vm = $this->createVm([
            'os_image' => $image->name,
            'access_method' => AccessMethod::Exec,
            'access_status' => AccessStatus::Pending,
            'default_user' => 'ubuntu',
            'guest_password_set' => true,
            'ssh_password_auth' => true,
        ]);

        $provision = AccessProvision::query()->create([
            'vm_id' => $vm->id,
            'credential_revision' => 1,
            'hashed_password' => '$6$rounds=5000$expiredsalt12345$ExpiredHashPayload123456',
            'expires_at' => now()->subMinute(),
        ]);

        $this->driver->setInstanceStatus($vm, 'Running');
        $this->driver->setAgentReady($vm, true);

        $this->runJob(new AccessProvisionJob($vm->id, $provision->id, 1));

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Running::class));
        $this->assertSame(AccessStatus::Failed, $vm->access_status);
        $this->assertSame('ACCESS_MATERIAL_EXPIRED', $vm->access_error);
        foreach ($this->driver->getExecHistory($vm) as $entry) {
            $this->assertStringNotContainsString('chpasswd', implode(' ', $entry['command']));
        }

        $failedAudit = DB::table('audit_logs')
            ->where('action', AuditAction::InstanceAccessFailed->value)
            ->first();
        $this->assertNotNull($failedAudit);
    }

    public function test_root_ssh_password_warning_appended_deduplicated_only_when_sshd_not_absent(): void
    {
        $imageWithSsh = $this->createImageWithProfile(
            name: 'alpine/3.20-with-ssh',
            instanceType: 'container',
            hasCloudInit: false,
            hasAgent: false,
            sshServer: SshServerMode::Present,
            defaultUser: 'root',
        );

        $vmWarn = $this->createVm([
            'instance_type' => 'container',
            'os_image' => $imageWithSsh->name,
            'access_method' => AccessMethod::Exec,
            'access_status' => AccessStatus::Pending,
            'default_user' => 'root',
            'access_warnings' => ['root_ssh_password_may_be_refused'],
            'guest_password_set' => true,
            'ssh_password_auth' => true,
        ]);

        $provisionWarn = AccessProvision::query()->create([
            'vm_id' => $vmWarn->id,
            'credential_revision' => 1,
            'hashed_password' => '$6$rounds=5000$rootsalt12345678$RootWarningHash123456',
            'expires_at' => now()->addMinutes(15),
        ]);

        $this->driver->setInstanceStatus($vmWarn, 'Running');
        $this->driver->setAgentReady($vmWarn, true);
        $this->driver->setExecHandler($vmWarn, fn (VirtualMachine $targetVm, array $command): ExecResult => $this->maybeSimulateSshVerify($command, 'yes') ?? new ExecResult(0, '', ''));

        $this->runJob(new AccessProvisionJob($vmWarn->id, $provisionWarn->id, 1));

        $vmWarn->refresh();
        $this->assertSame(AccessStatus::Applied, $vmWarn->access_status);
        $this->assertSame(['root_ssh_password_may_be_refused'], $vmWarn->access_warnings);

        // When ssh_server === Absent, warning must NOT be added
        $imageNoSsh = $this->createImageWithProfile(
            name: 'alpine/3.20-no-ssh',
            instanceType: 'container',
            hasCloudInit: false,
            hasAgent: false,
            sshServer: SshServerMode::Absent,
            defaultUser: 'root',
        );

        $vmNoWarn = $this->createVm([
            'instance_type' => 'container',
            'os_image' => $imageNoSsh->name,
            'access_method' => AccessMethod::Exec,
            'access_status' => AccessStatus::Pending,
            'default_user' => 'root',
        ]);

        $provisionNoWarn = AccessProvision::query()->create([
            'vm_id' => $vmNoWarn->id,
            'credential_revision' => 1,
            'hashed_password' => '$6$rounds=5000$rootsalt87654321$RootNoWarningHash123456',
            'expires_at' => now()->addMinutes(15),
        ]);

        $this->driver->setInstanceStatus($vmNoWarn, 'Running');
        $this->driver->setAgentReady($vmNoWarn, true);
        $this->driver->setExecHandler($vmNoWarn, static fn (): ExecResult => new ExecResult(0, '', ''));

        $this->runJob(new AccessProvisionJob($vmNoWarn->id, $provisionNoWarn->id, 1));

        $vmNoWarn->refresh();
        $this->assertSame(AccessStatus::Applied, $vmNoWarn->access_status);
        $this->assertNull($vmNoWarn->access_warnings);
    }

    public function test_stale_credential_revision_is_skipped_without_mutation_or_hypervisor_calls(): void
    {
        $vm = $this->createVm([
            'access_method' => AccessMethod::Exec,
            'access_status' => AccessStatus::Pending,
            'credential_revision' => 4,
            'default_user' => 'ubuntu',
        ]);

        $provision = AccessProvision::query()->create([
            'vm_id' => $vm->id,
            'credential_revision' => 3,
            'hashed_password' => '$6$rounds=5000$stalesalt1234567$StaleHash1234567890',
            'expires_at' => now()->addMinutes(15),
        ]);

        $this->driver->setInstanceStatus($vm, 'Running');
        $this->driver->setAgentReady($vm, true);

        // Job dispatched for older revision 3 is superseded by VM revision 4
        $this->runJob(new AccessProvisionJob($vm->id, $provision->id, 3));

        $vm->refresh();
        $provision->refresh();

        $this->assertSame(AccessStatus::Pending, $vm->access_status);
        $this->assertNotNull($provision->hashed_password);
        $this->assertNull($provision->consumed_at);
        $this->assertSame([], $this->driver->getExecHistory($vm));
    }

    public function test_job_serialization_carries_scalar_identifiers_only_and_queues_on_heavy(): void
    {
        $job = new AccessProvisionJob(vmId: 42, accessProvisionId: 99, credentialRevision: 7);
        $serialized = serialize($job);

        $this->assertSame(QueueName::Heavy->value, $job->queue);
        $this->assertStringContainsString('42', $serialized);
        $this->assertStringContainsString('99', $serialized);
        $this->assertStringContainsString('7', $serialized);
        $this->assertStringNotContainsString(VirtualMachine::class, $serialized);
        $this->assertStringNotContainsString(AccessProvision::class, $serialized);
    }

    public function test_failed_logs_only_fixed_code_and_exception_class_and_marks_pending_vm_failed(): void
    {
        $harness = SecretLeakHarness::capture();
        $secretPayload = 'SuperSecretPasswordOrTokenInsideExceptionMessage98765';

        try {
            $vm = $this->createVm([
                'access_method' => AccessMethod::Exec,
                'access_status' => AccessStatus::Pending,
            ]);

            $capturedMessages = [];
            $capturedContexts = [];
            Log::listen(function ($event) use (&$capturedMessages, &$capturedContexts): void {
                $capturedMessages[] = $event->message;
                $capturedContexts[] = $event->context;
            });

            $job = new AccessProvisionJob($vm->id, null, 1);
            $job->failed(new RuntimeException("Sensitive failure detail: {$secretPayload}"));

            $vm->refresh();
            $this->assertSame(AccessStatus::Failed, $vm->access_status);
            $this->assertSame('access_provision_failed', $vm->access_error);

            $this->assertNotEmpty($capturedMessages);
            $joined = implode("\n", $capturedMessages);
            $this->assertStringContainsString('code=access_provision_job_failed', $joined);
            $this->assertStringContainsString('exception=RuntimeException', $joined);
            $this->assertStringNotContainsString($secretPayload, $joined);
            $this->assertSame([[]], $capturedContexts);

            $harness->assertNoSecretLeaks([$secretPayload]);
        } finally {
            $harness->cleanup();
        }
    }

    public function test_exec_key_only_creates_missing_alpine_user_installs_sudo_sets_nopasswd_and_disables_ssh_password_auth(): void
    {
        $image = $this->createImageWithProfile(
            name: 'alpine/3.20-custom',
            instanceType: 'container',
            hasCloudInit: false,
            hasAgent: false,
            sshServer: SshServerMode::Install,
            defaultUser: 'alpine',
        );

        $vm = $this->createVm([
            'instance_type' => 'container',
            'os_image' => $image->name,
            'access_method' => AccessMethod::Exec,
            'access_status' => AccessStatus::Pending,
            'default_user' => null,
        ]);

        $sshKey = SshKey::factory()->create(['user_id' => $this->user->id]);
        $vm->sshKeys()->attach($sshKey->id);

        $this->driver->setInstanceStatus($vm, 'Running');
        $this->driver->setAgentReady($vm, true);
        $this->driver->seedFile($vm, '/etc/sudoers', "root ALL=(ALL:ALL) ALL\n", 0, 0, '0440');
        $this->driver->seedFile($vm, '/etc/ssh/sshd_config', "Port 22\nPasswordAuthentication yes\n", 0, 0, '0644');

        $userExists = false;
        $sudoInstalled = false;
        $sshdActive = false;

        $this->driver->setExecHandler($vm, function (VirtualMachine $targetVm, array $command) use (
            &$userExists,
            &$sudoInstalled,
            &$sshdActive,
        ): ExecResult {
            $cmd0 = $command[0] ?? '';
            $script = $command[2] ?? '';

            if ($command === ['id', '-u', 'alpine']) {
                return new ExecResult($userExists ? 0 : 1, $userExists ? "1000\n" : '', '');
            }

            if ($script === 'adduser -D -s /bin/sh alpine') {
                $userExists = true;

                return new ExecResult(0, '', '');
            }

            if ($cmd0 === 'getent' && ($command[2] ?? '') === 'alpine') {
                return new ExecResult(0, "alpine:x:1000:1000::/home/alpine:/bin/sh\n", '');
            }

            if ($script === 'rc-service sshd status') {
                return new ExecResult($sshdActive ? 0 : 3, '', '');
            }

            if ($script === 'rc-service sshd start') {
                $sshdActive = true;

                return new ExecResult(0, '', '');
            }

            if ($script === 'command -v sudo >/dev/null 2>&1 || exit 1') {
                return new ExecResult($sudoInstalled ? 0 : 1, '', '');
            }

            if ($script === 'apk update && apk add --no-cache sudo') {
                $sudoInstalled = true;

                return new ExecResult(0, '', '');
            }

            if (($verify = $this->maybeSimulateSshVerify($command, 'no')) !== null) {
                return $verify;
            }

            return new ExecResult(0, '', '');
        });

        $this->runJob(new AccessProvisionJob($vm->id, null, 1));

        $vm->refresh();
        $this->assertSame(AccessStatus::Applied, $vm->access_status);
        $this->assertTrue($userExists);
        $this->assertTrue($sudoInstalled);
        $this->assertSame([
            'user' => true,
            'password' => true,
            'keys' => true,
            'sshd' => true,
            'access_policy' => true,
            'verified' => true,
        ], $vm->access_progress);

        $key = 'default/'.$vm->name;
        $this->assertSame(
            "alpine ALL=(ALL) NOPASSWD:ALL\n",
            $this->driver->files[$key]['/etc/sudoers.d/99-ognivo-access']->content ?? null,
        );
        $this->assertStringContainsString(
            '#includedir /etc/sudoers.d',
            $this->driver->files[$key]['/etc/sudoers']->content ?? '',
        );
        $this->assertSame(
            "PasswordAuthentication no\n",
            $this->driver->files[$key]['/etc/ssh/sshd_config.d/00-ognivo-access.conf']->content ?? null,
        );
        $this->assertStringStartsWith(
            "Include /etc/ssh/sshd_config.d/*.conf\n",
            $this->driver->files[$key]['/etc/ssh/sshd_config']->content ?? '',
        );
    }

    public function test_exec_ssh_absent_skips_sshd_password_auth_config_but_applies_sudo_policy(): void
    {
        $image = $this->createImageWithProfile(
            name: 'debian/12-no-ssh',
            instanceType: 'container',
            hasCloudInit: false,
            hasAgent: false,
            sshServer: SshServerMode::Absent,
            defaultUser: 'debian',
        );

        $vm = $this->createVm([
            'instance_type' => 'container',
            'os_image' => $image->name,
            'access_method' => AccessMethod::Exec,
            'access_status' => AccessStatus::Pending,
            'default_user' => 'debian',
            'guest_password_set' => true,
            'ssh_password_auth' => false,
        ]);

        $provision = AccessProvision::query()->create([
            'vm_id' => $vm->id,
            'credential_revision' => 1,
            'hashed_password' => '$6$rounds=5000$nosshsalt1234567$NoSshDebianHash1234567890',
            'expires_at' => now()->addMinutes(15),
        ]);

        $this->driver->setInstanceStatus($vm, 'Running');
        $this->driver->setAgentReady($vm, true);
        $this->driver->setExecHandler($vm, static fn (): ExecResult => new ExecResult(0, '', ''));

        $this->runJob(new AccessProvisionJob($vm->id, $provision->id, 1));

        $vm->refresh();
        $this->assertSame(AccessStatus::Applied, $vm->access_status);

        $key = 'default/'.$vm->name;
        $this->assertArrayNotHasKey('/etc/ssh/sshd_config.d/00-ognivo-access.conf', $this->driver->files[$key] ?? []);
        $this->assertSame(
            "debian ALL=(ALL:ALL) ALL\n",
            $this->driver->files[$key]['/etc/sudoers.d/99-ognivo-access']->content ?? null,
        );
    }

    public function test_exec_debian_container_installs_sudo_before_creating_missing_user_and_syncs_ssh_key(): void
    {
        $image = $this->createImageWithProfile(
            name: 'debian/12',
            instanceType: 'container',
            hasCloudInit: false,
            hasAgent: false,
            sshServer: SshServerMode::Install,
            defaultUser: 'debian',
        );

        $vm = $this->createVm([
            'instance_type' => 'container',
            'os_image' => $image->name,
            'access_method' => AccessMethod::Exec,
            'access_status' => AccessStatus::Pending,
            'default_user' => 'debian',
            'guest_password_set' => false,
            'ssh_password_auth' => false,
        ]);

        $sshKey = SshKey::factory()->create([
            'user_id' => $this->user->id,
            'public_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIDebianContainerKeyTest1234567890123456789 debian@test',
        ]);
        $vm->sshKeys()->attach($sshKey->id);

        $this->driver->setInstanceStatus($vm, 'Running');
        $this->driver->setAgentReady($vm, true);
        $this->driver->seedFile($vm, '/etc/sudoers', "root ALL=(ALL:ALL) ALL\n", 0, 0, '0440');
        $this->driver->seedFile($vm, '/etc/ssh/sshd_config', "Port 22\n", 0, 0, '0644');
        $this->driver->seedFile($vm, '/etc/shadow', "root:*:19900:0:99999:7:::\n", 0, 42, '0640');

        $sudoInstalled = false;
        $userCreated = false;
        $sshdActive = false;

        $this->driver->setExecHandler($vm, function (VirtualMachine $targetVm, array $command) use (
            &$sudoInstalled,
            &$userCreated,
            &$sshdActive,
        ): ExecResult {
            $cmd0 = $command[0] ?? '';
            $script = $command[2] ?? '';

            if ($cmd0 === '/bin/sh' && str_contains($script, 'command -v sudo')) {
                return new ExecResult($sudoInstalled ? 0 : 1, '', '');
            }

            if ($cmd0 === '/bin/sh' && str_contains($script, 'install -y sudo')) {
                $sudoInstalled = true;

                return new ExecResult(0, '', '');
            }

            if ($cmd0 === '/bin/sh' && str_contains($script, 'command -v visudo')) {
                return new ExecResult($sudoInstalled ? 0 : 1, '', '');
            }

            if ($cmd0 === 'visudo') {
                return new ExecResult(0, '', '');
            }

            if ($cmd0 === 'id' && ($command[1] ?? '') === '-u' && ($command[2] ?? '') === 'debian') {
                return new ExecResult($userCreated ? 0 : 1, $userCreated ? "1000\n" : '', '');
            }

            if ($cmd0 === '/bin/sh' && str_contains($script, 'useradd -m -s /bin/bash -G sudo debian')) {
                if (! $sudoInstalled) {
                    return new ExecResult(6, '', "useradd: group 'sudo' does not exist");
                }
                $userCreated = true;

                return new ExecResult(0, '', '');
            }

            if ($cmd0 === 'getent' && ($command[1] ?? '') === 'passwd' && ($command[2] ?? '') === 'debian') {
                return new ExecResult(
                    $userCreated ? 0 : 2,
                    $userCreated ? "debian:x:1000:1000::/home/debian:/bin/bash\n" : '',
                    '',
                );
            }

            if ($cmd0 === '/bin/sh' && str_contains($script, 'systemctl is-active --quiet ssh')) {
                return new ExecResult($sshdActive ? 0 : 3, '', '');
            }

            if ($cmd0 === '/bin/sh' && str_contains($script, 'systemctl enable --now ssh')) {
                $sshdActive = true;

                return new ExecResult(0, '', '');
            }

            if (($verify = $this->maybeSimulateSshVerify($command, 'no')) !== null) {
                return $verify;
            }

            return new ExecResult(0, '', '');
        });

        $this->runJob(new AccessProvisionJob($vm->id, null, 1));

        $vm->refresh();
        $this->assertNull($vm->access_error);
        $this->assertSame(AccessStatus::Applied, $vm->access_status);
        $this->assertTrue($sudoInstalled);
        $this->assertTrue($userCreated);

        $key = 'default/'.$vm->name;
        $authKeys = $this->driver->files[$key]['/home/debian/.ssh/authorized_keys']->content ?? '';
        $this->assertStringContainsString('ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIDebianContainerKeyTest1234567890123456789 debian@test', $authKeys);
        $this->assertSame(
            "debian ALL=(ALL) NOPASSWD:ALL\n",
            $this->driver->files[$key]['/etc/sudoers.d/99-ognivo-access']->content ?? null,
        );
    }

    public function test_verification_failure_marks_failed_and_resume_skips_completed_steps(): void
    {
        $image = $this->createImageWithProfile(
            name: 'ubuntu/24.04-verify',
            instanceType: 'container',
            hasCloudInit: false,
            hasAgent: false,
            sshServer: SshServerMode::Present,
            defaultUser: 'ubuntu',
        );

        $vm = $this->createVm([
            'instance_type' => 'container',
            'os_image' => $image->name,
            'access_method' => AccessMethod::Exec,
            'access_status' => AccessStatus::Pending,
            'default_user' => 'ubuntu',
            'credential_revision' => 1,
            'guest_password_set' => true,
            'ssh_password_auth' => true,
        ]);

        $provision = AccessProvision::query()->create([
            'vm_id' => $vm->id,
            'credential_revision' => 1,
            'hashed_password' => '$6$rounds=5000$verifysalt123456$VerifyHash12345678901234567890',
            'expires_at' => now()->addMinutes(15),
        ]);

        $this->driver->setInstanceStatus($vm, 'Running');
        $this->driver->setAgentReady($vm, true);

        $policyEffective = false;
        $passwordCalls = 0;
        $this->driver->setExecHandler($vm, function (VirtualMachine $targetVm, array $command) use (&$policyEffective, &$passwordCalls): ExecResult {
            $cmd0 = $command[0] ?? '';
            $script = $command[2] ?? '';

            if ($cmd0 === 'getent') {
                return new ExecResult(0, "ubuntu:x:1000:1000::/home/ubuntu:/bin/bash\n", '');
            }

            if ($cmd0 === 'id') {
                return new ExecResult(0, "1000\n", '');
            }

            if (str_starts_with($script, 'chpasswd -e < "$1"')) {
                $passwordCalls++;

                return new ExecResult(0, '', '');
            }

            if ($cmd0 === '/bin/sh' && str_contains($script, 'sshd -T')) {
                return new ExecResult(
                    0,
                    'port 22'."\n".'passwordauthentication '.($policyEffective ? 'yes' : 'no')."\n".'pubkeyauthentication yes'."\n",
                    '',
                );
            }

            if ($cmd0 === '/bin/sh' && str_contains($script, 'ss -ltnH')) {
                return new ExecResult(0, "LISTEN 0 128 0.0.0.0:22 0.0.0.0:*\n", '');
            }

            return new ExecResult(0, '', '');
        });

        // First attempt: verification fails -> Failed with ssh_policy_not_effective, never Applied
        $this->runJob(new AccessProvisionJob($vm->id, $provision->id, 1));

        $vm->refresh();
        $this->assertSame(AccessStatus::Failed, $vm->access_status);
        $this->assertSame(GuestAccessException::ERROR_SSH_POLICY_NOT_EFFECTIVE, $vm->access_error);
        $this->assertSame(1, $passwordCalls);
        $this->assertTrue((bool) ($vm->access_progress['access_policy'] ?? false));
        $this->assertFalse((bool) ($vm->access_progress['verified'] ?? true));

        // Second attempt: resume skips completed steps and only runs verification
        $vm->access_status = AccessStatus::Pending;
        $vm->access_error = null;
        $vm->save();
        $policyEffective = true;

        $this->runJob(new AccessProvisionJob($vm->id, $provision->id, 1));

        $vm->refresh();
        $this->assertNull($vm->access_error);
        $this->assertSame(AccessStatus::Applied, $vm->access_status);
        $this->assertSame(1, $passwordCalls);
        $this->assertTrue((bool) ($vm->access_progress['verified'] ?? false));
    }

    public function test_job_timeout_and_without_overlapping_are_600_and_lock_timeout_releases_with_delay_5(): void
    {
        $vm = $this->createVm([
            'access_method' => AccessMethod::Exec,
            'access_status' => AccessStatus::Pending,
        ]);

        $job = new AccessProvisionJob($vm->id, null, 1);
        $this->assertSame(600, $job->timeout);

        $middleware = $job->middleware();
        $this->assertCount(1, $middleware);
        $this->assertSame(600, $middleware[0]->expiresAfter);

        $lock = \Mockery::mock(Lock::class);
        $lock->shouldReceive('block')
            ->once()
            ->with(10, \Mockery::type('callable'))
            ->andThrow(new LockTimeoutException);

        Cache::shouldReceive('lock')
            ->once()
            ->with("access:{$vm->id}", 660)
            ->andReturn($lock);

        $job->withFakeQueueInteractions();
        $this->runJob($job);
        $job->assertReleased(delay: 5);
    }

    private function runJob(AccessProvisionJob $job): void
    {
        $job->handle(
            app(HypervisorGateway::class),
            app(GuestAccessService::class),
            app(GuestOsResolver::class),
            app(AuditLogger::class),
            app(GuestAccessLock::class),
        );
    }

    /**
     * @param  list<string>  $command
     */
    private function maybeSimulateSshVerify(array $command, string $passwordAuth): ?ExecResult
    {
        $cmd0 = $command[0] ?? '';
        $script = $command[2] ?? '';

        if (($cmd0 === 'sshd' && ($command[1] ?? '') === '-T') || ($cmd0 === '/bin/sh' && str_contains($script, 'sshd -T'))) {
            return new ExecResult(
                0,
                "port 22\npasswordauthentication {$passwordAuth}\npubkeyauthentication yes\npermitrootlogin prohibit-password\n",
                '',
            );
        }

        if ($cmd0 === '/bin/sh' && str_contains($script, 'ss -ltnH')) {
            return new ExecResult(0, "LISTEN 0 128 0.0.0.0:22 0.0.0.0:*\n", '');
        }

        return null;
    }

    public function test_provisions_opensuse_container_when_cloud_init_exits_two_with_empty_errors_and_writes_no_targetpw_sudoers(): void
    {
        $this->createImageWithProfile(
            name: 'opensuse/16.1',
            instanceType: 'container',
            hasCloudInit: true,
            hasAgent: false,
            sshServer: SshServerMode::Present,
            defaultUser: 'opensuse',
        );

        $vm = $this->createVm([
            'name' => 'ct-suse-exit2',
            'instance_type' => 'container',
            'os_image' => 'opensuse/16.1',
            'default_user' => 'opensuse',
            'access_method' => AccessMethod::Exec,
            'guest_password_set' => true,
            'ssh_password_auth' => true,
        ]);

        $hash = '$6$rounds=5000$saltsaltsalt1234$OpenSuseTestHash12345';
        $key = SshKey::factory()->create(['user_id' => $this->user->id]);
        $vm->sshKeys()->attach($key->id);

        AccessProvision::create([
            'vm_id' => $vm->id,
            'credential_revision' => 1,
            'hashed_password' => $hash,
            'expires_at' => now()->addHour(),
        ]);

        $this->driver->setInstanceStatus($vm, 'Running');
        $this->driver->setAgentReady($vm, true);
        $this->driver->writeFile($vm, '/etc/sudoers', "Defaults targetpw\n@includedir /etc/sudoers.d\n", 0, 0, '0440');
        $this->driver->writeFile($vm, '/etc/ssh/sshd_config', "Include /etc/ssh/sshd_config.d/*.conf\n", 0, 0, '0644');
        $this->driver->writeFile($vm, '/var/lib/cloud/data/result.json', json_encode([
            'v1' => [
                'datasource' => 'DataSourceLXD',
                'errors' => [],
            ],
        ], JSON_THROW_ON_ERROR), 0, 0, '0644');

        $userCreated = false;
        $this->driver->setExecHandler($vm, function (VirtualMachine $target, array $command) use (&$userCreated): ExecResult {
            $cmd0 = $command[0] ?? '';

            if ($cmd0 === 'cloud-init') {
                return new ExecResult(2, "status: done\nextended_status: degraded done\n", '');
            }

            if ($cmd0 === 'id' && ($command[1] ?? '') === '-u' && ($command[2] ?? '') === 'opensuse') {
                return $userCreated ? new ExecResult(0, "1000\n", '') : new ExecResult(1, '', 'no such user');
            }

            if ($cmd0 === '/bin/sh' && str_contains((string) ($command[2] ?? ''), 'useradd')) {
                $userCreated = true;

                return new ExecResult(0, '', '');
            }

            if ($cmd0 === 'getent' && ($command[2] ?? '') === 'opensuse') {
                return $userCreated
                    ? new ExecResult(0, "opensuse:x:1000:100::/home/opensuse:/bin/bash\n", '')
                    : new ExecResult(2, '', '');
            }

            if (($verify = $this->maybeSimulateSshVerify($command, 'yes')) !== null) {
                return $verify;
            }

            return new ExecResult(0, '', '');
        });

        app()->call([new AccessProvisionJob($vm->id, null, 1), 'handle']);

        $vm->refresh();
        $this->assertNull($vm->access_error);
        $this->assertSame(AccessStatus::Applied, $vm->access_status);
        $this->assertTrue($userCreated);

        $sudoersDropIn = $this->driver->readFile($vm, '/etc/sudoers.d/99-ognivo-access');
        $this->assertNotNull($sudoersDropIn);
        $this->assertSame(
            "Defaults:opensuse !targetpw, !rootpw, !runaspw\nopensuse ALL=(ALL:ALL) ALL\n",
            $sudoersDropIn->content,
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createVm(array $attributes = []): VirtualMachine
    {
        return VirtualMachine::create(array_merge([
            'user_id' => $this->user->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'access-vm-'.uniqid(),
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => Running::class,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu/24.04',
            'access_method' => AccessMethod::Exec,
            'access_status' => AccessStatus::Pending,
            'credential_revision' => 1,
        ], $attributes));
    }

    private function createImageWithProfile(
        string $name,
        string $instanceType,
        bool $hasCloudInit,
        bool $hasAgent,
        SshServerMode $sshServer,
        ?string $defaultUser,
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
            'instance_type' => $instanceType,
            'has_cloud_init' => $hasCloudInit,
            'has_agent' => $hasAgent,
            'ssh_server' => $sshServer,
            'default_user' => $defaultUser,
            'capabilities_source' => CapabilitiesSource::Declared,
        ]);

        return $image;
    }
}
