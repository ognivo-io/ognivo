<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Enums\Image\CapabilitiesSource;
use App\Enums\Image\SshServerMode;
use App\Exceptions\GuestAccessException;
use App\Models\Host;
use App\Models\Image;
use App\Models\ImageTypeProfile;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Services\GuestAccessService;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\GuestOs\Adapters\AlpineOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\DebianOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\SuseOsAdapter;
use App\Services\Hypervisor\HypervisorGateway;
use App\Services\Hypervisor\HypervisorManager;
use App\ValueObjects\Hypervisor\ExecResult;
use App\ValueObjects\Hypervisor\GuestFile;
use App\ValueObjects\Hypervisor\SshInstallSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Support\SecretLeakHarness;
use Tests\TestCase;

final class GuestAccessServiceTest extends TestCase
{
    use RefreshDatabase;

    private FakeHypervisorDriver $driver;

    private GuestAccessService $service;

    private VirtualMachine $vm;

    protected function setUp(): void
    {
        parent::setUp();

        $this->driver = new FakeHypervisorDriver;
        HypervisorManager::fake($this->driver);

        $this->service = new GuestAccessService(
            gateway: app(HypervisorGateway::class),
            backoffBaseSeconds: 0,
        );

        $user = User::factory()->create();
        $host = Host::create([
            'name' => 'fake-guest-access-node',
            'endpoint_url' => 'https://fake.local:8443',
            'driver' => 'fake',
            'is_active' => true,
        ]);
        ensureDefaultPoolId($host);

        $this->vm = VirtualMachine::create([
            'user_id' => $user->id,
            'host_id' => $host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($host->id),
            'name' => 'guest-access-vm-01',
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => 'running',
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu/24.04',
        ]);
    }

    protected function tearDown(): void
    {
        HypervisorManager::resetFake();
        parent::tearDown();
    }

    public function test_resolve_home_parses_getent_passwd_output_and_retries_transient_failures(): void
    {
        $attempts = 0;
        $this->driver->setExecHandler($this->vm, function (VirtualMachine $vm, array $command) use (&$attempts): ExecResult {
            $attempts++;
            if ($attempts === 1) {
                throw new RuntimeException("VM agent isn't currently running");
            }

            $this->assertSame(['getent', 'passwd', 'ubuntu'], $command);

            return new ExecResult(
                exitCode: 0,
                stdout: "ubuntu:x:1000:1000:Ubuntu:/home/ubuntu:/bin/bash\n",
                stderr: '',
            );
        });

        $resolved = $this->service->resolveHome($this->vm, 'ubuntu');

        $this->assertSame(2, $attempts);
        $this->assertSame([
            'uid' => 1000,
            'gid' => 1000,
            'home' => '/home/ubuntu',
        ], $resolved);
    }

    public function test_resolve_home_throws_agent_unavailable_when_user_missing_or_malformed(): void
    {
        $this->driver->setExecHandler($this->vm, static fn (): ExecResult => new ExecResult(
            exitCode: 2,
            stdout: '',
            stderr: '',
        ));

        try {
            $this->service->resolveHome($this->vm, 'nonexistent');
            $this->fail('Expected GuestAccessException for missing user.');
        } catch (GuestAccessException $e) {
            $this->assertSame(GuestAccessException::ERROR_AGENT_UNAVAILABLE, $e->errorCode);
        }
    }

    public function test_set_password_writes_mode_0600_staging_file_ignores_busybox_stderr_and_leaks_no_secrets(): void
    {
        $harness = SecretLeakHarness::capture();
        $hash = '$6$rounds=5000$saltsaltsalt1234$FakeHashPayloadThatMustNeverLeakInLogsOrExceptions123456';

        try {
            $capturedCommands = [];
            $this->driver->setExecHandler($this->vm, function (VirtualMachine $vm, array $command) use (&$capturedCommands): ExecResult {
                $capturedCommands[] = $command;

                return new ExecResult(
                    exitCode: 0,
                    stdout: '',
                    stderr: "chpasswd: password for 'ubuntu' changed\n",
                );
            });

            $this->service->setPassword($this->vm, $hash, 'ubuntu');

            $this->assertCount(1, $capturedCommands);
            $cmd = $capturedCommands[0];
            $this->assertSame('/bin/sh', $cmd[0]);
            $this->assertSame('-c', $cmd[1]);
            $this->assertSame('chpasswd -e < "$1"; rc=$?; rm -f "$1"; exit $rc', $cmd[2]);
            $this->assertSame('sh', $cmd[3]);
            $tmpPath = $cmd[4];
            $this->assertStringStartsWith('/run/ognivo-pw-', $tmpPath);

            $files = $this->driver->files['default/'.$this->vm->name] ?? [];
            $this->assertArrayHasKey($tmpPath, $files);
            $stagedFile = $files[$tmpPath];
            $this->assertSame("ubuntu:{$hash}\n", $stagedFile->content);
            $this->assertSame(0, $stagedFile->uid);
            $this->assertSame(0, $stagedFile->gid);
            $this->assertSame('0600', $stagedFile->mode);

            $harness->assertNoSecretLeaks([$hash]);
        } finally {
            $harness->cleanup();
        }
    }

    public function test_set_password_resolves_default_user_from_image_type_profile_when_omitted(): void
    {
        $image = Image::create([
            'name' => 'custom/rocky-9',
            'alias' => 'Rocky 9',
            'source' => 'https://images.linuxcontainers.org',
            'protocol' => 'simplestreams',
            'os_type' => 'linux',
            'enabled' => true,
        ]);

        ImageTypeProfile::create([
            'image_id' => $image->id,
            'instance_type' => 'virtual-machine',
            'has_cloud_init' => true,
            'has_agent' => true,
            'ssh_server' => SshServerMode::Present,
            'default_user' => 'cloud-user',
            'capabilities_source' => CapabilitiesSource::Declared,
        ]);

        $this->vm->update(['os_image' => 'custom/rocky-9']);

        $hash = '$6$rounds=5000$profilesalt12345$HashValueNeverExposedAnywhereInLogs123456789';
        $this->service->setPassword($this->vm, $hash);

        $history = $this->driver->getExecHistory($this->vm);
        $this->assertCount(1, $history);
        $tmpPath = $history[0]['command'][4];
        $staged = $this->driver->files['default/'.$this->vm->name][$tmpPath] ?? null;
        $this->assertNotNull($staged);
        $this->assertSame("cloud-user:{$hash}\n", $staged->content);
    }

    public function test_set_password_rewrites_temp_file_per_retry_and_throws_sanitized_chpasswd_unavailable_without_leaking_hash(): void
    {
        $harness = SecretLeakHarness::capture();
        $hash = '$6$rounds=5000$retryfail1234567$SuperSecretHashNeverAllowedInExceptionsOrLogs987654';

        try {
            $execCount = 0;
            $seenPaths = [];

            $this->driver->setExecHandler($this->vm, function (VirtualMachine $vm, array $command) use (&$execCount, &$seenPaths): ExecResult {
                $execCount++;
                $seenPaths[] = $command[4];

                return new ExecResult(
                    exitCode: 127,
                    stdout: '',
                    stderr: '/bin/sh: chpasswd: not found',
                );
            });

            try {
                $this->service->setPassword($this->vm, $hash, 'ubuntu');
                $this->fail('Expected GuestAccessException for exitCode 127.');
            } catch (GuestAccessException $e) {
                $this->assertSame(GuestAccessException::ERROR_CHPASSWD_UNAVAILABLE, $e->errorCode);
                $this->assertStringNotContainsString($hash, $e->getMessage());
                $this->assertNull($e->getPrevious());
            }

            $this->assertSame(3, $execCount);
            $this->assertCount(3, array_unique($seenPaths));
            $harness->assertNoSecretLeaks([$hash]);
        } finally {
            $harness->cleanup();
        }
    }

    public function test_sync_authorized_keys_preserves_manual_keys_is_idempotent_and_unlocks_shadow_per_sc7(): void
    {
        $manualBefore = "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIManualKeyBefore111111111111111111111111111 manual-before@test\n";
        $manualAfter = "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIManualKeyAfter2222222222222222222222222222 manual-after@test\n";
        $managedKey1 = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl managed-1@ognivo';
        $managedKey2 = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB managed-2@ognivo';

        $this->driver->seedFile(
            $this->vm,
            '/home/ubuntu/.ssh/authorized_keys',
            $manualBefore."# BEGIN OGNIVO MANAGED KEYS\nssh-ed25519 AAAAOldManagedKey old@ognivo\n# END OGNIVO MANAGED KEYS\n".$manualAfter,
            1000,
            1000,
            '0600',
        );

        // /etc/shadow defaults in FakeHypervisorDriver to `ubuntu:!:19900:0:99999:7:::`
        $unlockCommands = [];
        $this->driver->setExecHandler($this->vm, function (VirtualMachine $vm, array $command) use (&$unlockCommands): ExecResult {
            if (($command[0] ?? '') === 'getent') {
                return new ExecResult(0, "ubuntu:x:1000:1000:Ubuntu:/home/ubuntu:/bin/bash\n", '');
            }

            $unlockCommands[] = $command;

            return new ExecResult(0, '', '');
        });

        $this->service->syncAuthorizedKeys($this->vm, [$managedKey1, $managedKey2], 'ubuntu');

        $key = 'default/'.$this->vm->name;
        $this->assertTrue($this->driver->dirs[$key]['/home/ubuntu/.ssh'] ?? false);

        $authFile = $this->driver->files[$key]['/home/ubuntu/.ssh/authorized_keys'] ?? null;
        $this->assertNotNull($authFile);
        $this->assertSame(1000, $authFile->uid);
        $this->assertSame(1000, $authFile->gid);
        $this->assertSame('0600', $authFile->mode);

        $expected = $manualBefore
            ."# BEGIN OGNIVO MANAGED KEYS\n"
            ."{$managedKey1}\n"
            ."{$managedKey2}\n"
            ."# END OGNIVO MANAGED KEYS\n"
            .$manualAfter;
        $this->assertSame($expected, $authFile->content);

        // SC-7 unlock staged in /run/ognivo-unlock-* mode 0600
        $this->assertCount(1, $unlockCommands);
        $unlockPath = $unlockCommands[0][4];
        $this->assertStringStartsWith('/run/ognivo-unlock-', $unlockPath);
        $unlockFile = $this->driver->files[$key][$unlockPath] ?? null;
        $this->assertNotNull($unlockFile);
        $this->assertSame("ubuntu:*\n", $unlockFile->content);
        $this->assertSame('0600', $unlockFile->mode);

        // Update shadow to unlocked (`*`) and repeat sync -> idempotent & no second unlock needed
        $this->driver->seedFile($this->vm, '/etc/shadow', "root:*:19900:0:99999:7:::\nubuntu:*:19900:0:99999:7:::\n", 0, 42, '0640');
        $this->service->syncAuthorizedKeys($this->vm, [$managedKey1, $managedKey2], 'ubuntu');

        $this->assertSame($expected, $this->driver->files[$key]['/home/ubuntu/.ssh/authorized_keys']->content);
        $this->assertCount(1, $unlockCommands);

        // Empty key list removes managed block while keeping manual lines verbatim
        $this->service->syncAuthorizedKeys($this->vm, [], 'ubuntu');
        $this->assertSame($manualBefore.$manualAfter, $this->driver->files[$key]['/home/ubuntu/.ssh/authorized_keys']->content);
    }

    public function test_sync_authorized_keys_rereads_once_on_verification_mismatch_and_throws_if_persistent(): void
    {
        $gateway = new class extends HypervisorGateway
        {
            public int $authKeyReads = 0;

            public int $failUntilRead = 2;

            public function readFile(VirtualMachine $vm, string $path): ?GuestFile
            {
                if (str_ends_with($path, '/authorized_keys')) {
                    $this->authKeyReads++;
                    // First read is pre-write check; second is verify#1 (return stale content); third is re-read (return actual).
                    if ($this->authKeyReads === 2 && $this->failUntilRead === 2) {
                        return new GuestFile('stale-content', 1000, 1000, '0600');
                    }
                    if ($this->authKeyReads >= 2 && $this->failUntilRead >= 99) {
                        return new GuestFile('always-mismatched', 1000, 1000, '0600');
                    }
                }

                return parent::readFile($vm, $path);
            }
        };

        $service = new GuestAccessService($gateway, backoffBaseSeconds: 0);

        $key = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl retry@ognivo';
        $service->syncAuthorizedKeys($this->vm, [$key], 'ubuntu');
        $this->assertSame(3, $gateway->authKeyReads);

        $gateway->authKeyReads = 0;
        $gateway->failUntilRead = 99;

        try {
            $service->syncAuthorizedKeys($this->vm, [$key], 'ubuntu');
            $this->fail('Expected GuestAccessException on persistent verification mismatch.');
        } catch (GuestAccessException $e) {
            $this->assertSame(GuestAccessException::ERROR_AUTHORIZED_KEYS_FAILED, $e->errorCode);
            $this->assertSame(3, $gateway->authKeyReads);
        }
    }

    public function test_ensure_ssh_server_skips_when_active_installs_when_missing_and_retries_three_times_with_backoff(): void
    {
        $spec = new SshInstallSpec(
            packages: ['openssh-server'],
            installCommands: ['apt-get update', 'apt-get install -y openssh-server'],
            enableStartCommands: ['systemctl enable --now ssh'],
            verifyCommand: 'systemctl is-active --quiet ssh',
            cloudInitRuncmd: ['systemctl enable --now ssh'],
        );

        // Case 1: already active -> returns false without running install commands
        $this->driver->setExecHandler($this->vm, static fn (): ExecResult => new ExecResult(0, '', ''));
        $this->assertFalse($this->service->ensureSshServer($this->vm, $spec));
        $this->assertCount(1, $this->driver->getExecHistory($this->vm));

        // Case 2: not active initially -> installs, enables, verifies -> returns true
        $isActive = false;
        $executedScripts = [];
        $this->driver->setExecHandler($this->vm, function (VirtualMachine $vm, array $command) use (&$isActive, &$executedScripts): ExecResult {
            $script = $command[2] ?? '';
            $executedScripts[] = $script;

            if ($script === 'systemctl is-active --quiet ssh') {
                return new ExecResult($isActive ? 0 : 3, '', '');
            }

            if ($script === 'systemctl enable --now ssh') {
                $isActive = true;
            }

            return new ExecResult(0, '', '');
        });

        $this->assertTrue($this->service->ensureSshServer($this->vm, $spec));
        $this->assertSame([
            'systemctl is-active --quiet ssh',
            'apt-get update',
            'apt-get install -y openssh-server',
            'systemctl enable --now ssh',
            'systemctl is-active --quiet ssh',
        ], $executedScripts);

        // Ensure sshd_config was never touched
        foreach ($executedScripts as $script) {
            $this->assertStringNotContainsString('sshd_config', $script);
        }

        // Case 3: persistent failure -> 3 attempts with exponential backoff [1, 2] then ssh_install_failed
        $sleepDelays = [];
        $backoffService = new GuestAccessService(
            gateway: app(HypervisorGateway::class),
            backoffBaseSeconds: 1,
            sleeper: static function (int $seconds) use (&$sleepDelays): void {
                $sleepDelays[] = $seconds;
            },
        );

        $installAttempts = 0;
        $this->driver->setExecHandler($this->vm, function (VirtualMachine $vm, array $command) use (&$installAttempts): ExecResult {
            $script = $command[2] ?? '';
            if ($script === 'apt-get update') {
                $installAttempts++;

                return new ExecResult(100, '', 'Temporary failure resolving');
            }

            return new ExecResult(3, '', '');
        });

        try {
            $backoffService->ensureSshServer($this->vm, $spec);
            $this->fail('Expected GuestAccessException when all 3 install attempts fail.');
        } catch (GuestAccessException $e) {
            $this->assertSame(GuestAccessException::ERROR_SSH_INSTALL_FAILED, $e->errorCode);
        }

        $this->assertSame(3, $installAttempts);
        $this->assertSame([1, 2], $sleepDelays);
    }

    public function test_wait_cloud_init_accepts_zero_and_exit_two_with_empty_errors_and_rejects_failures(): void
    {
        $key = 'default/'.$this->vm->name;

        // Case 1: exit 0
        $this->driver->setExecHandler($this->vm, static fn (): ExecResult => new ExecResult(0, "status: done\n", ''));
        $this->service->waitCloudInit($this->vm, 120);

        // Case 2: exit 2 + status: done + /run/cloud-init/result.json with empty v1.errors (e.g. schema warning)
        $this->driver->writeFile($this->vm, '/var/lib/cloud/data/result.json', json_encode([
            'v1' => [
                'datasource' => 'DataSourceLXD',
                'errors' => [],
            ],
        ], JSON_THROW_ON_ERROR), 0, 0, '0644');
        $this->driver->setExecHandler($this->vm, static fn (): ExecResult => new ExecResult(2, "status: done\nextended_status: degraded done\n", ''));
        $this->service->waitCloudInit($this->vm, 120);

        // Case 2b: exit 127 (cloud-init not installed in booted non-cloud variant) -> returns cleanly
        $this->driver->setExecHandler($this->vm, static fn (): ExecResult => new ExecResult(127, '', 'Command not found.'));
        $this->service->waitCloudInit($this->vm, 120);

        // Case 3: exit 1 -> cloud_init_failed
        $this->driver->setExecHandler($this->vm, static fn (): ExecResult => new ExecResult(1, "status: error\n", ''));

        try {
            $this->service->waitCloudInit($this->vm, 120);
            $this->fail('Expected GuestAccessException for cloud-init exit 1.');
        } catch (GuestAccessException $e) {
            $this->assertSame(GuestAccessException::ERROR_CLOUD_INIT_FAILED, $e->errorCode);
        }

        // Case 4: exit 2 with status: done and non-empty v1.errors -> cloud_init_failed
        $this->driver->writeFile($this->vm, '/var/lib/cloud/data/result.json', json_encode([
            'v1' => [
                'datasource' => 'DataSourceLXD',
                'errors' => ['cc_scripts_user failed'],
            ],
        ], JSON_THROW_ON_ERROR), 0, 0, '0644');
        $this->driver->setExecHandler($this->vm, static fn (): ExecResult => new ExecResult(2, "status: done\nextended_status: degraded done\n", ''));

        try {
            $this->service->waitCloudInit($this->vm, 120);
            $this->fail('Expected GuestAccessException for exit 2 with module errors.');
        } catch (GuestAccessException $e) {
            $this->assertSame(GuestAccessException::ERROR_CLOUD_INIT_FAILED, $e->errorCode);
        }

        // Case 5: exit 2 with status: done but missing result.json -> cloud_init_failed
        unset($this->driver->files[$key]['/var/lib/cloud/data/result.json']);

        try {
            $this->service->waitCloudInit($this->vm, 120);
            $this->fail('Expected GuestAccessException for exit 2 without result.json.');
        } catch (GuestAccessException $e) {
            $this->assertSame(GuestAccessException::ERROR_CLOUD_INIT_FAILED, $e->errorCode);
        }
    }

    public function test_wait_cloud_init_runs_best_effort_early_networkd_unblock_for_linux_and_skips_bsd_or_unassigned(): void
    {
        $this->vm->os_image = 'fedora/43';
        $this->vm->ipv4_address = '192.168.100.205';

        $commands = [];
        $this->driver->setExecHandler($this->vm, static function (VirtualMachine $vm, array $command) use (&$commands): ExecResult {
            $commands[] = $command;
            if (($command[0] ?? '') === '/bin/sh') {
                throw new RuntimeException('transient early exec error');
            }

            return new ExecResult(0, "status: done\n", '');
        });

        $this->service->waitCloudInit($this->vm, 120);
        $this->assertCount(2, $commands);
        $this->assertSame('/bin/sh', $commands[0][0]);
        $this->assertStringContainsString('05-ognivo-eth0.network', $commands[0][2]);
        $this->assertSame(['cloud-init', 'status', '--wait'], $commands[1]);

        // BSD and VMs without IP addresses skip the early networkd unblock.
        $bsdCommands = [];
        $this->vm->os_image = 'freebsd/14.1';
        $this->driver->setExecHandler($this->vm, static function (VirtualMachine $vm, array $command) use (&$bsdCommands): ExecResult {
            $bsdCommands[] = $command;

            return new ExecResult(0, "status: done\n", '');
        });
        $this->service->waitCloudInit($this->vm, 120);
        $this->assertSame([['cloud-init', 'status', '--wait']], $bsdCommands);

        $noIpCommands = [];
        $this->vm->os_image = 'opensuse/16.1';
        $this->vm->ipv4_address = null;
        $this->vm->ipv6_address = null;
        $this->driver->setExecHandler($this->vm, static function (VirtualMachine $vm, array $command) use (&$noIpCommands): ExecResult {
            $noIpCommands[] = $command;

            return new ExecResult(0, "status: done\n", '');
        });
        $this->service->waitCloudInit($this->vm, 120);
        $this->assertSame([['cloud-init', 'status', '--wait']], $noIpCommands);
    }

    public function test_ensure_user_exists_creates_missing_user_on_alpine_and_debian_and_is_idempotent(): void
    {
        // Case 1: root or blank returns early without hypervisor calls
        $this->service->ensureUserExists($this->vm, 'root', new AlpineOsAdapter);
        $this->service->ensureUserExists($this->vm, '   ', new DebianOsAdapter);
        $this->assertSame([], $this->driver->getExecHistory($this->vm));

        // Case 2: missing Alpine user -> runs Alpine adduser + addgroup and verifies id -u
        $alpineCreated = false;
        $alpineCommands = [];
        $this->driver->setExecHandler($this->vm, function (VirtualMachine $vm, array $command) use (&$alpineCreated, &$alpineCommands): ExecResult {
            $alpineCommands[] = $command;
            if ($command === ['id', '-u', 'alpine']) {
                return new ExecResult($alpineCreated ? 0 : 1, $alpineCreated ? "1000\n" : '', '');
            }

            if (($command[2] ?? '') === 'adduser -D -s /bin/sh alpine') {
                $alpineCreated = true;
            }

            return new ExecResult(0, '', '');
        });

        $this->service->ensureUserExists($this->vm, 'alpine', new AlpineOsAdapter);
        $this->assertSame([
            ['id', '-u', 'alpine'],
            ['/bin/sh', '-c', 'adduser -D -s /bin/sh alpine'],
            ['/bin/sh', '-c', 'addgroup alpine wheel'],
            ['id', '-u', 'alpine'],
        ], $alpineCommands);

        // Case 3: missing Debian user -> runs useradd -m -s /bin/bash -G sudo debian and verifies id -u
        $debianCreated = false;
        $debianCommands = [];
        $this->driver->setExecHandler($this->vm, function (VirtualMachine $vm, array $command) use (&$debianCreated, &$debianCommands): ExecResult {
            $debianCommands[] = $command;
            if ($command === ['id', '-u', 'debian']) {
                return new ExecResult($debianCreated ? 0 : 1, $debianCreated ? "1000\n" : '', '');
            }

            if (($command[2] ?? '') === 'useradd -m -s /bin/bash -G sudo debian') {
                $debianCreated = true;
            }

            return new ExecResult(0, '', '');
        });

        $this->service->ensureUserExists($this->vm, 'debian', new DebianOsAdapter);
        $this->assertSame([
            ['id', '-u', 'debian'],
            ['/bin/sh', '-c', 'useradd -m -s /bin/bash -G sudo debian'],
            ['id', '-u', 'debian'],
        ], $debianCommands);

        // Case 4: null adapter uses fallback useradd argv and already-existing user ensures sudo group idempotently
        $fallbackCreated = false;
        $fallbackCommands = [];
        $this->driver->setExecHandler($this->vm, function (VirtualMachine $vm, array $command) use (&$fallbackCreated, &$fallbackCommands): ExecResult {
            $fallbackCommands[] = $command;
            if ($command === ['id', '-u', 'custom']) {
                return new ExecResult($fallbackCreated ? 0 : 1, $fallbackCreated ? "1001\n" : '', '');
            }

            if ($command === ['useradd', '-m', '-s', '/bin/bash', '-G', 'sudo', 'custom']) {
                $fallbackCreated = true;
            }

            return new ExecResult(0, '', '');
        });

        $this->service->ensureUserExists($this->vm, 'custom', null);
        $this->assertSame([
            ['id', '-u', 'custom'],
            ['useradd', '-m', '-s', '/bin/bash', '-G', 'sudo', 'custom'],
            ['id', '-u', 'custom'],
        ], $fallbackCommands);

        // Existing user path
        $existingCommands = [];
        $this->driver->setExecHandler($this->vm, function (VirtualMachine $vm, array $command) use (&$existingCommands): ExecResult {
            $existingCommands[] = $command;

            return new ExecResult(0, "1001\n", '');
        });

        $this->service->ensureUserExists($this->vm, 'custom', new DebianOsAdapter);
        $this->assertCount(2, $existingCommands);
        $this->assertSame(['id', '-u', 'custom'], $existingCommands[0]);
        $this->assertSame('/bin/sh', $existingCommands[1][0]);
        $this->assertSame('custom', $existingCommands[1][4]);
        $this->assertSame('sudo', $existingCommands[1][5]);

        // Case 5: user creation verification fails -> throws agent_unavailable
        $this->driver->setExecHandler($this->vm, static fn (): ExecResult => new ExecResult(1, '', 'useradd failed'));
        try {
            $this->service->ensureUserExists($this->vm, 'broken', new DebianOsAdapter);
            $this->fail('Expected GuestAccessException when user verification fails.');
        } catch (GuestAccessException $e) {
            $this->assertSame(GuestAccessException::ERROR_AGENT_UNAVAILABLE, $e->errorCode);
        }
    }

    public function test_configure_sudo_policy_installs_missing_sudo_writes_dropin_and_validates_visudo(): void
    {
        $key = 'default/'.$this->vm->name;
        $debian = new DebianOsAdapter;

        // Root / blank returns early
        $this->service->configureSudoPolicy($this->vm, 'root', true, $debian);
        $this->service->configureSudoPolicy($this->vm, '', false, $debian);
        $this->assertArrayNotHasKey('/etc/sudoers.d/99-ognivo-access', $this->driver->files[$key] ?? []);

        // Missing sudo + missing includedir -> installs sudo, appends @includedir, writes password-required dropin
        $this->driver->seedFile($this->vm, '/etc/sudoers', "root ALL=(ALL:ALL) ALL\n", 0, 0, '0440');
        $sudoInstalled = false;
        $executed = [];

        $this->driver->setExecHandler($this->vm, function (VirtualMachine $vm, array $command) use (&$sudoInstalled, &$executed): ExecResult {
            $executed[] = $command;
            $script = $command[2] ?? '';

            if ($script === 'command -v sudo >/dev/null 2>&1 || exit 1') {
                return new ExecResult($sudoInstalled ? 0 : 1, '', '');
            }

            if (str_contains($script, 'apt-get') && str_contains($script, 'install -y sudo')) {
                $sudoInstalled = true;

                return new ExecResult(0, '', '');
            }

            return new ExecResult(0, '', '');
        });

        $this->service->configureSudoPolicy($this->vm, 'debian', true, $debian);

        $this->assertTrue($sudoInstalled);
        $this->assertTrue($this->driver->dirs[$key]['/etc/sudoers.d'] ?? false);

        $sudoersFile = $this->driver->files[$key]['/etc/sudoers'] ?? null;
        $this->assertNotNull($sudoersFile);
        $this->assertStringContainsString("\n#includedir /etc/sudoers.d\n", $sudoersFile->content);

        $dropIn = $this->driver->files[$key]['/etc/sudoers.d/99-ognivo-access'] ?? null;
        $this->assertNotNull($dropIn);
        $this->assertSame("debian ALL=(ALL:ALL) ALL\n", $dropIn->content);
        $this->assertSame(0, $dropIn->uid);
        $this->assertSame(0, $dropIn->gid);
        $this->assertSame('0440', $dropIn->mode);
        $this->assertContains(['visudo', '-cf', '/etc/sudoers.d/99-ognivo-access'], $executed);

        // Key-only (requirePassword: false) writes NOPASSWD:ALL and does not duplicate #includedir
        $this->service->configureSudoPolicy($this->vm, 'debian', false, $debian);
        $this->assertSame("debian ALL=(ALL) NOPASSWD:ALL\n", $this->driver->files[$key]['/etc/sudoers.d/99-ognivo-access']->content);
        $this->assertSame(1, substr_count($this->driver->files[$key]['/etc/sudoers']->content, '#includedir /etc/sudoers.d'));

        // SUSE with requirePassword: true disables Defaults targetpw for the managed user
        $this->service->configureSudoPolicy($this->vm, 'opensuse', true, new SuseOsAdapter);
        $this->assertSame(
            "Defaults:opensuse !targetpw, !rootpw, !runaspw\nopensuse ALL=(ALL:ALL) ALL\n",
            $this->driver->files[$key]['/etc/sudoers.d/99-ognivo-access']->content,
        );

        // visudo failure deletes drop-in and throws ssh_install_failed
        $commandsOnFail = [];
        $this->driver->setExecHandler($this->vm, function (VirtualMachine $vm, array $command) use (&$commandsOnFail): ExecResult {
            $commandsOnFail[] = $command;
            if (($command[0] ?? '') === 'visudo') {
                return new ExecResult(1, '', 'syntax error');
            }

            return new ExecResult(0, '', '');
        });

        try {
            $this->service->configureSudoPolicy($this->vm, 'debian', true, $debian);
            $this->fail('Expected GuestAccessException when visudo -cf fails.');
        } catch (GuestAccessException $e) {
            $this->assertSame(GuestAccessException::ERROR_SSH_INSTALL_FAILED, $e->errorCode);
        }

        $this->assertContains(['rm', '-f', '/etc/sudoers.d/99-ognivo-access'], $commandsOnFail);
    }

    public function test_configure_ssh_password_auth_writes_dropin_prepends_include_and_validates_sshd(): void
    {
        $key = 'default/'.$this->vm->name;
        $this->driver->seedFile(
            $this->vm,
            '/etc/ssh/sshd_config',
            "Port 22\nPasswordAuthentication yes\n",
            0,
            0,
            '0644',
        );

        $executed = [];
        $this->driver->setExecHandler($this->vm, function (VirtualMachine $vm, array $command) use (&$executed): ExecResult {
            $executed[] = $command;

            return new ExecResult(0, '', '');
        });

        $this->service->configureSshPasswordAuth($this->vm, false);

        $this->assertTrue($this->driver->dirs[$key]['/etc/ssh/sshd_config.d'] ?? false);
        $dropIn = $this->driver->files[$key]['/etc/ssh/sshd_config.d/00-ognivo-access.conf'] ?? null;
        $this->assertNotNull($dropIn);
        $this->assertSame("PasswordAuthentication no\n", $dropIn->content);
        $this->assertSame(0, $dropIn->uid);
        $this->assertSame(0, $dropIn->gid);
        $this->assertSame('0644', $dropIn->mode);
        $this->assertContains(['rm', '-f', '/etc/ssh/sshd_config.d/99-ognivo-access.conf'], $executed);

        $sshdConfig = $this->driver->files[$key]['/etc/ssh/sshd_config'] ?? null;
        $this->assertNotNull($sshdConfig);
        $this->assertSame(
            "Include /etc/ssh/sshd_config.d/*.conf\nPort 22\nPasswordAuthentication yes\n",
            $sshdConfig->content,
        );
        $this->assertContains(['sshd', '-t'], $executed);
        $this->assertContains([
            '/bin/sh',
            '-c',
            'systemctl reload ssh || systemctl reload sshd || rc-service sshd reload || pkill -HUP sshd || true',
        ], $executed);

        // Switching to password allowed updates drop-in without duplicating Include, even if legacy rm -f fails
        $this->driver->setExecHandler($this->vm, static function (VirtualMachine $vm, array $command): ExecResult {
            if ($command === ['rm', '-f', '/etc/ssh/sshd_config.d/99-ognivo-access.conf']) {
                return new ExecResult(1, '', 'permission denied');
            }

            return new ExecResult(0, '', '');
        });
        $this->service->configureSshPasswordAuth($this->vm, true);
        $this->assertSame(
            "PasswordAuthentication yes\n",
            $this->driver->files[$key]['/etc/ssh/sshd_config.d/00-ognivo-access.conf']->content,
        );
        $this->assertSame(
            1,
            substr_count($this->driver->files[$key]['/etc/ssh/sshd_config']->content, 'Include /etc/ssh/sshd_config.d/*.conf'),
        );

        // sshd -t failure throws ssh_install_failed
        $this->driver->setExecHandler($this->vm, static function (VirtualMachine $vm, array $command): ExecResult {
            if ($command === ['sshd', '-t']) {
                return new ExecResult(255, '', 'bad configuration');
            }

            return new ExecResult(0, '', '');
        });

        try {
            $this->service->configureSshPasswordAuth($this->vm, true);
            $this->fail('Expected GuestAccessException when sshd -t fails.');
        } catch (GuestAccessException $e) {
            $this->assertSame(GuestAccessException::ERROR_SSH_INSTALL_FAILED, $e->errorCode);
        }
    }

    public function test_verify_ssh_effective_policy_validates_directives_fallback_and_listening_ports(): void
    {
        // Case 1: matching policy passes via -C with positional user arg; non-root ignores permitrootlogin
        $capturedCommands = [];
        $this->driver->setExecHandler($this->vm, function (VirtualMachine $vm, array $command) use (&$capturedCommands): ExecResult {
            $capturedCommands[] = $command;
            if (($command[0] ?? '') === '/bin/sh' && str_contains($command[2] ?? '', 'sshd -T -C')) {
                return new ExecResult(
                    0,
                    "port 22\npasswordauthentication yes\npubkeyauthentication yes\npermitrootlogin no\n",
                    '',
                );
            }

            if (($command[0] ?? '') === '/bin/sh' && str_contains($command[2] ?? '', 'ss -ltnH')) {
                return new ExecResult(0, "LISTEN 0 128 0.0.0.0:22 0.0.0.0:*\n", '');
            }

            return new ExecResult(1, '', '');
        });

        $this->service->verifySshEffectivePolicy($this->vm, 'ubuntu', true);
        $this->assertSame(
            ['/bin/sh', '-c', 'sshd -T -C "user=$1,host=localhost,addr=127.0.0.1"', 'sh', 'ubuntu'],
            $capturedCommands[0],
        );

        // Root user records permitrootlogin without failing even when prohibit-password
        $this->service->verifySshEffectivePolicy($this->vm, 'root', true);

        // Case 2: -C fails -> falls back to plain sshd -T and skips listening check when neither ss nor netstat exists
        $fallbackCommands = [];
        $this->driver->setExecHandler($this->vm, function (VirtualMachine $vm, array $command) use (&$fallbackCommands): ExecResult {
            $fallbackCommands[] = $command;
            if (($command[0] ?? '') === '/bin/sh' && str_contains($command[2] ?? '', 'sshd -T -C')) {
                return new ExecResult(255, '', 'unsupported -C option');
            }

            if ($command === ['sshd', '-T']) {
                return new ExecResult(
                    0,
                    "port 2222\npasswordauthentication no\npubkeyauthentication yes\n",
                    '',
                );
            }

            if (($command[0] ?? '') === '/bin/sh' && str_contains($command[2] ?? '', 'ss -ltnH')) {
                return new ExecResult(127, '', '');
            }

            return new ExecResult(1, '', '');
        });

        $this->service->verifySshEffectivePolicy($this->vm, 'ubuntu', false);
        $this->assertContains(['sshd', '-T'], $fallbackCommands);

        // Case 3: mismatching passwordauthentication throws ssh_policy_not_effective
        $this->driver->setExecHandler($this->vm, static function (VirtualMachine $vm, array $command): ExecResult {
            if (($command[0] ?? '') === '/bin/sh' && str_contains($command[2] ?? '', 'sshd -T -C')) {
                return new ExecResult(
                    0,
                    "port 22\npasswordauthentication no\npubkeyauthentication yes\n",
                    '',
                );
            }

            return new ExecResult(0, '', '');
        });

        try {
            $this->service->verifySshEffectivePolicy($this->vm, 'ubuntu', true);
            $this->fail('Expected GuestAccessException on passwordauthentication mismatch.');
        } catch (GuestAccessException $e) {
            $this->assertSame(GuestAccessException::ERROR_SSH_POLICY_NOT_EFFECTIVE, $e->errorCode);
        }

        // Case 4: listening tool exists and configured port is closed -> throws ssh_policy_not_effective
        $this->driver->setExecHandler($this->vm, static function (VirtualMachine $vm, array $command): ExecResult {
            if (($command[0] ?? '') === '/bin/sh' && str_contains($command[2] ?? '', 'sshd -T -C')) {
                return new ExecResult(
                    0,
                    "port 2222\npasswordauthentication yes\npubkeyauthentication yes\n",
                    '',
                );
            }

            if (($command[0] ?? '') === '/bin/sh' && str_contains($command[2] ?? '', 'ss -ltnH')) {
                return new ExecResult(0, "LISTEN 0 128 0.0.0.0:22 0.0.0.0:*\n", '');
            }

            return new ExecResult(1, '', '');
        });

        try {
            $this->service->verifySshEffectivePolicy($this->vm, 'ubuntu', true);
            $this->fail('Expected GuestAccessException when configured sshd port is not listening.');
        } catch (GuestAccessException $e) {
            $this->assertSame(GuestAccessException::ERROR_SSH_POLICY_NOT_EFFECTIVE, $e->errorCode);
        }
    }

    public function test_ensure_ssh_server_caps_timeouts_to_remaining_budget_and_gives_up_when_exhausted(): void
    {
        config(['provisioning.ssh_install_budget_seconds' => 10]);

        $spec = new SshInstallSpec(
            packages: ['openssh-server'],
            installCommands: ['apt-get update'],
            enableStartCommands: ['systemctl enable --now ssh'],
            verifyCommand: 'systemctl is-active --quiet ssh',
            cloudInitRuncmd: ['systemctl enable --now ssh'],
        );

        $now = 1_000;
        $recordedTimeouts = [];
        $installAttempts = 0;

        $service = new GuestAccessService(
            gateway: app(HypervisorGateway::class),
            backoffBaseSeconds: 1,
            sleeper: static function (int $seconds) use (&$now): void {
                $now += $seconds;
            },
            clock: static function () use (&$now): int {
                return $now;
            },
        );

        $this->driver->setExecHandler($this->vm, function (VirtualMachine $vm, array $command, int $timeoutSeconds) use (&$now, &$recordedTimeouts, &$installAttempts): ExecResult {
            $script = $command[2] ?? '';
            if ($script === 'apt-get update') {
                $installAttempts++;
                $recordedTimeouts[] = $timeoutSeconds;
                $now += 6;

                return new ExecResult(100, '', 'slow failure');
            }

            return new ExecResult(3, '', '');
        });

        try {
            $service->ensureSshServer($this->vm, $spec);
            $this->fail('Expected GuestAccessException when ssh install budget is exhausted.');
        } catch (GuestAccessException $e) {
            $this->assertSame(GuestAccessException::ERROR_SSH_INSTALL_FAILED, $e->errorCode);
        }

        // Attempt 1 starts with 10s remaining, consumes 6s, sleeps 1s (now=1007).
        // Attempt 2 starts with 3s remaining, consumes 6s (now=1013 >= 1010) and stops without attempt 3.
        $this->assertSame(2, $installAttempts);
        $this->assertSame([10, 3], $recordedTimeouts);
    }

    public function test_unlock_shadow_only_unlocks_bare_lock_markers_and_preserves_locked_hashes(): void
    {
        $key = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIShadowTestKey1234567890123456789012345678 shadow@test';

        // 1. Locked-with-hash (!$6$...) must NOT trigger chpasswd -e unlock
        $this->driver->seedFile($this->vm, '/etc/shadow', "ubuntu:!\$6\$rounds=5000\$salt\$hash:19000:0:99999:7:::\n", 0, 0, '0640');
        $chpasswdCalls = 0;
        $this->driver->setExecHandler($this->vm, static function (VirtualMachine $vm, array $command) use (&$chpasswdCalls): ExecResult {
            if (($command[0] ?? '') === 'getent') {
                return new ExecResult(0, "ubuntu:x:1000:1000::/home/ubuntu:/bin/bash\n", '');
            }
            if (($command[0] ?? '') === '/bin/sh' && str_contains($command[2] ?? '', 'chpasswd')) {
                $chpasswdCalls++;
            }

            return new ExecResult(0, '', '');
        });

        $this->service->syncAuthorizedKeys($this->vm, [$key], 'ubuntu');
        $this->assertSame(0, $chpasswdCalls);

        // 2. Bare '!', '!!', '!*' markers DO trigger unlock
        foreach (['!', '!!', '!*'] as $marker) {
            $this->driver->seedFile($this->vm, '/etc/shadow', "ubuntu:{$marker}:19000:0:99999:7:::\n", 0, 0, '0640');
            $chpasswdCalls = 0;
            $this->service->syncAuthorizedKeys($this->vm, [$key], 'ubuntu');
            $this->assertSame(1, $chpasswdCalls, "Expected unlock for marker {$marker}");
        }
    }

    public function test_configure_sudo_policy_uses_hash_includedir_and_restores_sudoers_on_visudo_failure(): void
    {
        $debian = new DebianOsAdapter;
        $originalSudoers = "root ALL=(ALL:ALL) ALL\n";
        $this->driver->seedFile($this->vm, '/etc/sudoers', $originalSudoers, 0, 0, '0440');

        $this->driver->setExecHandler($this->vm, static function (VirtualMachine $vm, array $command): ExecResult {
            if (($command[0] ?? '') === 'visudo' && ($command[2] ?? '') === '/etc/sudoers') {
                return new ExecResult(1, '', 'syntax error');
            }

            return new ExecResult(0, '', '');
        });

        try {
            $this->service->configureSudoPolicy($this->vm, 'debian', true, $debian);
            $this->fail('Expected GuestAccessException when visudo -cf /etc/sudoers fails.');
        } catch (GuestAccessException $e) {
            $this->assertSame(GuestAccessException::ERROR_SSH_INSTALL_FAILED, $e->errorCode);
        }

        $restored = $this->driver->readFile($this->vm, '/etc/sudoers');
        $this->assertNotNull($restored);
        $this->assertSame($originalSudoers, $restored->content);
    }

    public function test_sync_authorized_keys_throws_and_leaves_file_untouched_when_begin_marker_lacks_end(): void
    {
        $key = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIMalformedBlockKey12345678901234567890 malformed@test';
        $corruptedContent = "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIManualKey123456789012345678901234567890 manual@test\n# BEGIN OGNIVO MANAGED KEYS\nssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOldKey12345678901234567890123456789012 old@test\n";

        $this->driver->setExecHandler($this->vm, static function (VirtualMachine $vm, array $command): ExecResult {
            if (($command[0] ?? '') === 'getent') {
                return new ExecResult(0, "ubuntu:x:1000:1000::/home/ubuntu:/bin/bash\n", '');
            }

            return new ExecResult(0, '', '');
        });
        $this->driver->seedFile($this->vm, '/home/ubuntu/.ssh/authorized_keys', $corruptedContent, 1000, 1000, '0600');

        try {
            $this->service->syncAuthorizedKeys($this->vm, [$key], 'ubuntu');
            $this->fail('Expected GuestAccessException for unclosed managed keys block.');
        } catch (GuestAccessException $e) {
            $this->assertSame(GuestAccessException::ERROR_AUTHORIZED_KEYS_FAILED, $e->errorCode);
        }

        $after = $this->driver->readFile($this->vm, '/home/ubuntu/.ssh/authorized_keys');
        $this->assertNotNull($after);
        $this->assertSame($corruptedContent, $after->content);
    }
}
