<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\DriverUnavailableException;
use App\Exceptions\GuestAccessException;
use App\Models\Image;
use App\Models\VirtualMachine;
use App\Services\Hypervisor\GuestOs\Contracts\GuestOsAdapterInterface;
use App\Services\Hypervisor\GuestOs\GuestOsResolver;
use App\Services\Hypervisor\HypervisorGateway;
use App\Support\Cast;
use App\ValueObjects\Hypervisor\SshInstallSpec;
use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Provisions and verifies guest OS access (users, passwords, SSH keys, OpenSSH, and cloud-init)
 * exclusively via HypervisorGateway non-interactive exec and file operations.
 */
final class GuestAccessService
{
    private const int MAX_ATTEMPTS = 3;

    private const int DEFAULT_COMMAND_TIMEOUT_SECONDS = 30;

    private const int INSTALL_COMMAND_TIMEOUT_SECONDS = 300;

    private const string SUDO_CHECK_COMMAND = 'command -v sudo >/dev/null 2>&1 || exit 1';

    private const string MANAGED_KEYS_BEGIN = '# BEGIN OGNIVO MANAGED KEYS';

    private const string MANAGED_KEYS_END = '# END OGNIVO MANAGED KEYS';

    /** @var (Closure(int): void)|null */
    private readonly ?Closure $sleeper;

    /** @var (Closure(): int)|null */
    private readonly ?Closure $clock;

    /**
     * @param  (callable(int): void)|null  $sleeper
     * @param  (callable(): int)|null  $clock
     */
    public function __construct(
        private readonly HypervisorGateway $gateway,
        private readonly int $backoffBaseSeconds = 1,
        ?callable $sleeper = null,
        ?callable $clock = null,
    ) {
        $this->sleeper = $sleeper !== null ? $sleeper(...) : null;
        $this->clock = $clock !== null ? $clock(...) : null;
    }

    /**
     * Resolve UID, GID, and home directory for a guest OS user via `getent passwd`.
     *
     * @return array{uid: int, gid: int, home: string}
     *
     * @throws GuestAccessException
     */
    public function resolveHome(VirtualMachine $vm, string $user): array
    {
        $trimmedUser = trim($user);
        if ($trimmedUser === '' || str_contains($trimmedUser, ':') || str_contains($trimmedUser, "\n")) {
            throw GuestAccessException::agentUnavailable();
        }

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            try {
                $result = $this->gateway->execInstance(
                    $vm,
                    ['getent', 'passwd', $trimmedUser],
                    self::DEFAULT_COMMAND_TIMEOUT_SECONDS,
                );

                if (! $result->timedOut && $result->exitCode === 0) {
                    $parsed = $this->parseGetentPasswdOutput($result->stdout, $trimmedUser);
                    if ($parsed !== null) {
                        return $parsed;
                    }
                }
            } catch (Throwable) {
                // Retry transient exec/agent failures up to MAX_ATTEMPTS.
            }

            if ($attempt < self::MAX_ATTEMPTS) {
                $this->sleepForAttempt($attempt);
            }
        }

        throw GuestAccessException::agentUnavailable();
    }

    /**
     * Set an account password hash via a mode-0600 `/run` staging file and `chpasswd -e` (Decision U4).
     *
     * @throws GuestAccessException
     */
    public function setPassword(VirtualMachine $vm, string $hash, ?string $user = null): void
    {
        $resolvedUser = $this->resolveDefaultUser($vm, $user);
        if (
            $resolvedUser === null
            || $hash === ''
            || str_contains($resolvedUser, ':')
            || str_contains($resolvedUser, "\n")
            || str_contains($resolvedUser, "\r")
            || str_contains($hash, "\n")
            || str_contains($hash, "\r")
        ) {
            throw GuestAccessException::chpasswdUnavailable();
        }

        $lastFailure = 'chpasswd';

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            $tmpPath = '/run/ognivo-pw-'.bin2hex(random_bytes(8));

            try {
                $this->gateway->writeFile($vm, $tmpPath, "{$resolvedUser}:{$hash}\n", 0, 0, '0600');

                $result = $this->gateway->execInstance(
                    $vm,
                    ['/bin/sh', '-c', 'chpasswd -e < "$1"; rc=$?; rm -f "$1"; exit $rc', 'sh', $tmpPath],
                    self::DEFAULT_COMMAND_TIMEOUT_SECONDS,
                );

                // BusyBox chpasswd writes informational text to stderr on exit 0; check exitCode only.
                if (! $result->timedOut && $result->exitCode === 0) {
                    return;
                }

                $lastFailure = 'chpasswd';
            } catch (Throwable $e) {
                // Never include $hash or raw exception text in thrown errors or logs.
                $lastFailure = $this->isUnreachableError($e) ? 'agent' : 'chpasswd';
            }

            if ($attempt < self::MAX_ATTEMPTS) {
                $this->sleepForAttempt($attempt);
            }
        }

        if ($lastFailure === 'agent') {
            throw GuestAccessException::agentUnavailable();
        }

        throw GuestAccessException::chpasswdUnavailable();
    }

    /**
     * Synchronize the Ognivo-managed block inside the user's `~/.ssh/authorized_keys`,
     * preserving manual entries verbatim and unlocking `!` shadow accounts when keys are present (SC-7).
     *
     * @param  list<string>  $publicKeys
     *
     * @throws GuestAccessException
     */
    public function syncAuthorizedKeys(VirtualMachine $vm, array $publicKeys, ?string $user = null): void
    {
        $resolvedUser = $this->resolveDefaultUser($vm, $user);
        if ($resolvedUser === null) {
            throw GuestAccessException::authorizedKeysFailed();
        }

        ['uid' => $uid, 'gid' => $gid, 'home' => $home] = $this->resolveHome($vm, $resolvedUser);

        $sshDir = rtrim($home, '/').'/.ssh';
        $authKeysPath = $sshDir.'/authorized_keys';
        $normalizedKeys = $this->normalizePublicKeys($publicKeys);

        try {
            $this->gateway->ensureDirectory($vm, $sshDir, $uid, $gid, '0700');

            $existingFile = $this->gateway->readFile($vm, $authKeysPath);
            $existing = $existingFile !== null ? $existingFile->content : '';
            $updated = $this->replaceManagedKeysBlock($existing, $normalizedKeys);

            $this->gateway->writeFile($vm, $authKeysPath, $updated, $uid, $gid, '0600');

            $verify = $this->gateway->readFile($vm, $authKeysPath)?->content;
            if ($verify !== $updated) {
                $verify = $this->gateway->readFile($vm, $authKeysPath)?->content;
                if ($verify !== $updated) {
                    throw GuestAccessException::authorizedKeysFailed();
                }
            }

            if ($normalizedKeys !== []) {
                $this->unlockShadowAccountIfNeeded($vm, $resolvedUser);
            }
        } catch (GuestAccessException $e) {
            throw $e;
        } catch (DriverUnavailableException $e) {
            throw GuestAccessException::agentUnavailable($e);
        } catch (Throwable $e) {
            throw GuestAccessException::authorizedKeysFailed($e);
        }
    }

    /**
     * Ensure an OpenSSH server is installed, enabled, and active inside the guest (idempotent).
     * Returns true if installation/activation was performed, false if already active.
     *
     * @throws GuestAccessException
     */
    public function ensureSshServer(VirtualMachine $vm, SshInstallSpec $spec): bool
    {
        try {
            $initialVerify = $this->gateway->execInstance(
                $vm,
                ['/bin/sh', '-c', $spec->verifyCommand],
                self::DEFAULT_COMMAND_TIMEOUT_SECONDS,
            );

            if (! $initialVerify->timedOut && $initialVerify->exitCode === 0) {
                return false;
            }
        } catch (Throwable) {
            // Fall through to bounded install attempts.
        }

        $budgetSeconds = max(1, Cast::int(config('provisioning.ssh_install_budget_seconds', 240)));
        $deadline = $this->nowEpochSeconds() + $budgetSeconds;

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            $remaining = $deadline - $this->nowEpochSeconds();
            if ($remaining <= 0) {
                break;
            }

            try {
                $succeeded = $this->runSshInstallSequence($vm, $spec, $deadline);
                if ($succeeded) {
                    return true;
                }
            } catch (Throwable) {
                // Retry up to MAX_ATTEMPTS while budget remains.
            }

            $remaining = $deadline - $this->nowEpochSeconds();
            if ($remaining <= 0) {
                break;
            }

            if ($attempt < self::MAX_ATTEMPTS) {
                $delay = $this->backoffDelaySeconds($attempt);
                if ($delay > 0) {
                    if ($delay >= $remaining) {
                        break;
                    }
                    $this->sleepSeconds($delay);
                }
            }
        }

        throw GuestAccessException::sshInstallFailed();
    }

    /**
     * Wait for guest `cloud-init status --wait` completion, verifying `/run/cloud-init/result.json` on exit code 2.
     *
     * @throws GuestAccessException
     */
    public function waitCloudInit(VirtualMachine $vm, int $timeoutSeconds = 180): void
    {
        $this->unblockEarlyBootNetworkd($vm);

        $timeout = max(1, $timeoutSeconds);
        $result = null;

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            try {
                $result = $this->gateway->execInstance($vm, ['cloud-init', 'status', '--wait'], $timeout);
                break;
            } catch (Throwable) {
                if ($attempt < self::MAX_ATTEMPTS) {
                    $this->sleepForAttempt($attempt);

                    continue;
                }

                throw GuestAccessException::agentUnavailable();
            }
        }

        if ($result === null || $result->timedOut) {
            throw GuestAccessException::cloudInitFailed();
        }

        if ($result->exitCode === 0 || $result->exitCode === 127) {
            return;
        }

        if ($result->exitCode === 2 && str_contains($result->stdout, 'status: done')) {
            // /run/cloud-init/result.json is a symlink to /var/lib/cloud/data/result.json; the Incus files API
            // returns the link target text instead of following it, so read the real file first.
            $resultFile = $this->gateway->readFile($vm, '/var/lib/cloud/data/result.json')
                ?? $this->gateway->readFile($vm, '/run/cloud-init/result.json');
            if ($resultFile !== null) {
                $decoded = json_decode($resultFile->content, true);
                if (
                    is_array($decoded)
                    && isset($decoded['v1'])
                    && is_array($decoded['v1'])
                    && array_key_exists('errors', $decoded['v1'])
                    && is_array($decoded['v1']['errors'])
                ) {
                    if ($decoded['v1']['errors'] === []) {
                        return;
                    }

                    throw GuestAccessException::cloudInitFailed();
                }
            }
        }

        throw GuestAccessException::cloudInitFailed();
    }

    /**
     * Best-effort early-boot patch for systemd-networkd so cloud-init.service does not block
     * 120s on systemd-networkd-wait-online when a /32 or /128 route lacks GatewayOnLink=yes.
     */
    private function unblockEarlyBootNetworkd(VirtualMachine $vm): void
    {
        if ($vm->ipv4_address === null && $vm->ipv6_address === null) {
            return;
        }

        $adapter = (new GuestOsResolver)->resolve($vm->os_image);
        if ($adapter->family() === 'bsd') {
            return;
        }

        $iface = $adapter->primaryInterfaceName($vm->instance_type);
        $safeIface = preg_match('/^[a-zA-Z0-9_.-]+$/', $iface) === 1 ? $iface : 'eth0';
        $script = implode('; ', [
            sprintf('CI="/etc/systemd/network/10-cloud-init-%s.network"', $safeIface),
            sprintf('OG="/etc/systemd/network/05-ognivo-%s.network"', $safeIface),
            'if [ -f "$CI" ] && [ ! -f "$OG" ] && grep -q "^Gateway=" "$CI" 2>/dev/null && ! grep -q "^GatewayOnLink=" "$CI" 2>/dev/null; then '
            .'T=$(mktemp) && awk \'/^\\[Route\\]/{r=1;o=0;print;next} /^\\[/{r=0;print;next} r&&/^GatewayOnLink=/{o=1;print;next} r&&/^Gateway=/{print;if(!o)print "GatewayOnLink=yes";next} {print}\' "$CI" > "$T" '
            .'&& mv "$T" "$OG" && chmod 0644 "$OG" '
            .'&& (id systemd-network >/dev/null 2>&1 && chown systemd-network:systemd-network "$OG" || true) '
            .sprintf('&& (networkctl reload >/dev/null 2>&1 || true) && (networkctl reconfigure %s >/dev/null 2>&1 || true); fi', $safeIface),
        ]);

        try {
            $this->gateway->execInstance($vm, ['/bin/sh', '-c', $script], 10);
        } catch (Throwable) {
            // Non-fatal: vendor-data reconciler will still run once cloud-init completes.
        }
    }

    /**
     * Ensure a non-root guest OS user exists and belongs to the expected sudo group (idempotent).
     *
     * @throws GuestAccessException
     */
    public function ensureUserExists(VirtualMachine $vm, string $user, ?GuestOsAdapterInterface $osAdapter = null): void
    {
        $trimmedUser = trim($user);
        if ($trimmedUser === '' || $trimmedUser === 'root') {
            return;
        }

        if (str_contains($trimmedUser, ':') || str_contains($trimmedUser, "\n") || str_contains($trimmedUser, "\r")) {
            throw GuestAccessException::agentUnavailable();
        }

        $rawSudoGroup = $osAdapter?->sudoGroup() ?? 'sudo';
        $trimmedGroup = trim($rawSudoGroup);
        $sudoGroup = (
            $trimmedGroup !== ''
            && ! str_contains($trimmedGroup, ':')
            && ! str_contains($trimmedGroup, "\n")
            && ! str_contains($trimmedGroup, "\r")
        ) ? $trimmedGroup : 'sudo';

        try {
            $checkResult = $this->gateway->execInstance(
                $vm,
                ['id', '-u', $trimmedUser],
                self::DEFAULT_COMMAND_TIMEOUT_SECONDS,
            );

            if ($checkResult->timedOut) {
                throw GuestAccessException::agentUnavailable();
            }

            if ($checkResult->exitCode === 0) {
                $this->ensureSudoGroupMembership($vm, $trimmedUser, $sudoGroup);

                return;
            }

            if ($osAdapter !== null) {
                foreach ($osAdapter->userCreateCommand($trimmedUser, $sudoGroup) as $command) {
                    $this->gateway->execInstance(
                        $vm,
                        ['/bin/sh', '-c', $command],
                        self::DEFAULT_COMMAND_TIMEOUT_SECONDS,
                    );
                }
            } else {
                $this->gateway->execInstance(
                    $vm,
                    ['useradd', '-m', '-s', '/bin/bash', '-G', 'sudo', $trimmedUser],
                    self::DEFAULT_COMMAND_TIMEOUT_SECONDS,
                );
            }

            $verifyResult = $this->gateway->execInstance(
                $vm,
                ['id', '-u', $trimmedUser],
                self::DEFAULT_COMMAND_TIMEOUT_SECONDS,
            );

            if ($verifyResult->timedOut || $verifyResult->exitCode !== 0) {
                throw GuestAccessException::agentUnavailable();
            }
        } catch (GuestAccessException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw GuestAccessException::agentUnavailable($e);
        }
    }

    /**
     * Ensure sudo is installed and configure `/etc/sudoers.d/99-ognivo-access` for a non-root user.
     *
     * @throws GuestAccessException
     */
    public function configureSudoPolicy(
        VirtualMachine $vm,
        string $user,
        bool $requirePassword,
        ?GuestOsAdapterInterface $osAdapter = null,
    ): void {
        $trimmedUser = trim($user);
        if ($trimmedUser === '' || $trimmedUser === 'root') {
            return;
        }

        if (str_contains($trimmedUser, ':') || str_contains($trimmedUser, "\n") || str_contains($trimmedUser, "\r")) {
            throw GuestAccessException::sshInstallFailed();
        }

        try {
            $sudoCheck = $this->gateway->execInstance(
                $vm,
                ['/bin/sh', '-c', self::SUDO_CHECK_COMMAND],
                self::DEFAULT_COMMAND_TIMEOUT_SECONDS,
            );

            if ($sudoCheck->timedOut) {
                throw GuestAccessException::sshInstallFailed();
            }

            if ($sudoCheck->exitCode !== 0 && $osAdapter !== null && $osAdapter->sudoInstallCommands() !== []) {
                foreach ($osAdapter->sudoInstallCommands() as $command) {
                    $installResult = $this->gateway->execInstance(
                        $vm,
                        ['/bin/sh', '-c', $command],
                        self::INSTALL_COMMAND_TIMEOUT_SECONDS,
                    );

                    if ($installResult->timedOut || $installResult->exitCode !== 0) {
                        throw GuestAccessException::sshInstallFailed();
                    }
                }

                $reverify = $this->gateway->execInstance(
                    $vm,
                    ['/bin/sh', '-c', self::SUDO_CHECK_COMMAND],
                    self::DEFAULT_COMMAND_TIMEOUT_SECONDS,
                );

                if ($reverify->timedOut || $reverify->exitCode !== 0) {
                    throw GuestAccessException::sshInstallFailed();
                }
            }

            $this->gateway->ensureDirectory($vm, '/etc/sudoers.d', 0, 0, '0750');

            $sudoers = $this->gateway->readFile($vm, '/etc/sudoers');
            if ($sudoers !== null && preg_match('/^[#@]includedir\s+\/etc\/sudoers\.d\/?(?=\s|$)/m', $sudoers->content) !== 1) {
                $mode = $sudoers->mode !== '' ? $sudoers->mode : '0440';
                $this->gateway->writeFile(
                    $vm,
                    '/etc/sudoers',
                    $sudoers->content."\n#includedir /etc/sudoers.d\n",
                    $sudoers->uid,
                    $sudoers->gid,
                    $mode,
                );

                $visudoMainCheck = $this->gateway->execInstance(
                    $vm,
                    ['/bin/sh', '-c', 'command -v visudo >/dev/null 2>&1'],
                    self::DEFAULT_COMMAND_TIMEOUT_SECONDS,
                );

                if (! $visudoMainCheck->timedOut && $visudoMainCheck->exitCode === 0) {
                    $visudoMainResult = $this->gateway->execInstance(
                        $vm,
                        ['visudo', '-cf', '/etc/sudoers'],
                        self::DEFAULT_COMMAND_TIMEOUT_SECONDS,
                    );

                    if ($visudoMainResult->timedOut || $visudoMainResult->exitCode !== 0) {
                        $this->gateway->writeFile(
                            $vm,
                            '/etc/sudoers',
                            $sudoers->content,
                            $sudoers->uid,
                            $sudoers->gid,
                            $mode,
                        );

                        throw GuestAccessException::sshInstallFailed();
                    }
                }
            }

            $sudoersDropInPath = '/etc/sudoers.d/99-ognivo-access';
            $policy = $requirePassword
                ? ($osAdapter?->family() === 'suse'
                    ? "Defaults:{$trimmedUser} !targetpw, !rootpw, !runaspw\n{$trimmedUser} ALL=(ALL:ALL) ALL\n"
                    : "{$trimmedUser} ALL=(ALL:ALL) ALL\n")
                : "{$trimmedUser} ALL=(ALL) NOPASSWD:ALL\n";

            // 99-ognivo-access sorts after 90-cloud-init-users so it takes precedence cleanly.
            $this->gateway->writeFile($vm, $sudoersDropInPath, $policy, 0, 0, '0440');

            $visudoCheck = $this->gateway->execInstance(
                $vm,
                ['/bin/sh', '-c', 'command -v visudo >/dev/null 2>&1'],
                self::DEFAULT_COMMAND_TIMEOUT_SECONDS,
            );

            if (! $visudoCheck->timedOut && $visudoCheck->exitCode === 0) {
                $visudoResult = $this->gateway->execInstance(
                    $vm,
                    ['visudo', '-cf', $sudoersDropInPath],
                    self::DEFAULT_COMMAND_TIMEOUT_SECONDS,
                );

                if ($visudoResult->timedOut || $visudoResult->exitCode !== 0) {
                    $this->gateway->execInstance(
                        $vm,
                        ['rm', '-f', $sudoersDropInPath],
                        self::DEFAULT_COMMAND_TIMEOUT_SECONDS,
                    );

                    throw GuestAccessException::sshInstallFailed();
                }
            }
        } catch (GuestAccessException $e) {
            throw $e;
        } catch (DriverUnavailableException $e) {
            throw GuestAccessException::agentUnavailable($e);
        } catch (Throwable $e) {
            throw GuestAccessException::sshInstallFailed($e);
        }
    }

    /**
     * Configure OpenSSH PasswordAuthentication drop-in and validate/reload sshd cleanly.
     *
     * @throws GuestAccessException
     */
    public function configureSshPasswordAuth(VirtualMachine $vm, bool $allowPassword): void
    {
        try {
            $this->gateway->ensureDirectory($vm, '/etc/ssh/sshd_config.d', 0, 0, '0755');

            $dropInContent = 'PasswordAuthentication '.($allowPassword ? 'yes' : 'no')."\n";
            // OpenSSH evaluates directives first-match-wins and reads sshd_config.d/*.conf in lexical order,
            // so 00-ognivo-access.conf is evaluated before cloud-image drop-ins (e.g. 50-cloud-init.conf).
            $this->gateway->writeFile(
                $vm,
                '/etc/ssh/sshd_config.d/00-ognivo-access.conf',
                $dropInContent,
                0,
                0,
                '0644',
            );

            // Best-effort removal of the legacy 99-ognivo-access.conf drop-in; ignore any failure.
            try {
                $this->gateway->execInstance(
                    $vm,
                    ['rm', '-f', '/etc/ssh/sshd_config.d/99-ognivo-access.conf'],
                    self::DEFAULT_COMMAND_TIMEOUT_SECONDS,
                );
            } catch (Throwable) {
                // Ignore best-effort cleanup failures.
            }

            $sshdConfig = $this->gateway->readFile($vm, '/etc/ssh/sshd_config');
            if ($sshdConfig !== null && preg_match('/^\s*Include\s+\/etc\/ssh\/sshd_config\.d\/\*\.conf(?=\s|$)/im', $sshdConfig->content) !== 1) {
                $mode = $sshdConfig->mode !== '' ? $sshdConfig->mode : '0644';
                // OpenSSH evaluates directives first-match-wins, so prepend Include at the top before main directives.
                $this->gateway->writeFile(
                    $vm,
                    '/etc/ssh/sshd_config',
                    "Include /etc/ssh/sshd_config.d/*.conf\n".$sshdConfig->content,
                    $sshdConfig->uid,
                    $sshdConfig->gid,
                    $mode,
                );
            }

            $testResult = $this->gateway->execInstance(
                $vm,
                ['sshd', '-t'],
                self::DEFAULT_COMMAND_TIMEOUT_SECONDS,
            );

            if ($testResult->timedOut || $testResult->exitCode !== 0) {
                throw GuestAccessException::sshInstallFailed();
            }

            $this->gateway->execInstance(
                $vm,
                ['/bin/sh', '-c', 'systemctl reload ssh || systemctl reload sshd || rc-service sshd reload || pkill -HUP sshd || true'],
                self::DEFAULT_COMMAND_TIMEOUT_SECONDS,
            );
        } catch (GuestAccessException $e) {
            throw $e;
        } catch (DriverUnavailableException $e) {
            throw GuestAccessException::agentUnavailable($e);
        } catch (Throwable $e) {
            throw GuestAccessException::sshInstallFailed($e);
        }
    }

    /**
     * Verify effective sshd policy via `sshd -T` (with `-C` context and plain fallback) and best-effort listening port check.
     *
     * @throws GuestAccessException
     */
    public function verifySshEffectivePolicy(VirtualMachine $vm, string $user, bool $expectPasswordAuth): void
    {
        $trimmedUser = trim($user);
        if (
            $trimmedUser === ''
            || str_contains($trimmedUser, ':')
            || str_contains($trimmedUser, "\n")
            || str_contains($trimmedUser, "\r")
            || str_contains($trimmedUser, ',')
        ) {
            throw GuestAccessException::sshPolicyNotEffective();
        }

        try {
            $result = $this->gateway->execInstance(
                $vm,
                ['/bin/sh', '-c', 'sshd -T -C "user=$1,host=localhost,addr=127.0.0.1"', 'sh', $trimmedUser],
                self::DEFAULT_COMMAND_TIMEOUT_SECONDS,
            );

            if ($result->timedOut || $result->exitCode !== 0) {
                $result = $this->gateway->execInstance(
                    $vm,
                    ['sshd', '-T'],
                    self::DEFAULT_COMMAND_TIMEOUT_SECONDS,
                );
            }

            if ($result->timedOut || $result->exitCode !== 0) {
                throw GuestAccessException::sshPolicyNotEffective();
            }

            ['settings' => $settings, 'ports' => $ports] = $this->parseSshdTestOutput($result->stdout);

            $expectedPasswordAuth = $expectPasswordAuth ? 'yes' : 'no';
            if (($settings['passwordauthentication'] ?? null) !== $expectedPasswordAuth) {
                throw GuestAccessException::sshPolicyNotEffective();
            }

            if (($settings['pubkeyauthentication'] ?? null) !== 'yes') {
                throw GuestAccessException::sshPolicyNotEffective();
            }

            if ($trimmedUser === 'root' && isset($settings['permitrootlogin'])) {
                Log::info('Verified root sshd effective policy', [
                    'vm_id' => $vm->id,
                    'permitrootlogin' => $settings['permitrootlogin'],
                ]);
            }

            $this->verifySshListeningPorts($vm, $ports);
        } catch (GuestAccessException $e) {
            throw $e;
        } catch (DriverUnavailableException $e) {
            throw GuestAccessException::agentUnavailable($e);
        } catch (Throwable $e) {
            throw GuestAccessException::sshPolicyNotEffective($e);
        }
    }

    /**
     * Resolve the target guest username from the VM's persisted default user, an explicit override, or the image's type profile.
     */
    private function resolveDefaultUser(VirtualMachine $vm, ?string $explicitUser = null): ?string
    {
        if ($vm->default_user !== null && trim($vm->default_user) !== '') {
            return trim($vm->default_user);
        }

        if ($explicitUser !== null && trim($explicitUser) !== '') {
            return trim($explicitUser);
        }

        $image = $vm->relationLoaded('image') ? $vm->getRelation('image') : null;
        if (! $image instanceof Image) {
            $image = Image::query()->where('name', $vm->os_image)->first();
        }

        if (! $image instanceof Image) {
            return null;
        }

        $defaultUser = $image->profileForType($vm->instance_type)?->default_user;
        if ($defaultUser === null || trim($defaultUser) === '') {
            return null;
        }

        return trim($defaultUser);
    }

    /**
     * @return array{uid: int, gid: int, home: string}|null
     */
    private function parseGetentPasswdOutput(string $stdout, string $expectedUser): ?array
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($stdout));
        if (! is_array($lines)) {
            return null;
        }

        $firstLine = '';
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed !== '') {
                $firstLine = $trimmed;
                break;
            }
        }

        if ($firstLine === '') {
            return null;
        }

        $parts = explode(':', $firstLine);
        if (count($parts) !== 7) {
            return null;
        }

        [$name, , $uidRaw, $gidRaw, , $home] = $parts;
        if ($name !== $expectedUser || ! ctype_digit($uidRaw) || ! ctype_digit($gidRaw) || trim($home) === '') {
            return null;
        }

        return [
            'uid' => (int) $uidRaw,
            'gid' => (int) $gidRaw,
            'home' => $home,
        ];
    }

    /**
     * @param  list<string>  $publicKeys
     * @return list<string>
     */
    private function normalizePublicKeys(array $publicKeys): array
    {
        $normalized = [];

        foreach ($publicKeys as $key) {
            $trimmed = trim($key);
            if ($trimmed === '' || in_array($trimmed, $normalized, true)) {
                continue;
            }

            $normalized[] = $trimmed;
        }

        return $normalized;
    }

    /**
     * @param  list<string>  $keys
     */
    private function replaceManagedKeysBlock(string $existing, array $keys): string
    {
        $normalizedExisting = str_replace("\r\n", "\n", $existing);
        $lines = $normalizedExisting === '' ? [] : explode("\n", $normalizedExisting);

        if ($lines !== [] && end($lines) === '') {
            array_pop($lines);
        }

        $startIdx = null;
        $endIdx = null;

        foreach ($lines as $idx => $line) {
            $trimmedLine = trim($line);
            if ($startIdx === null && $trimmedLine === self::MANAGED_KEYS_BEGIN) {
                $startIdx = $idx;

                continue;
            }

            if ($startIdx !== null && $trimmedLine === self::MANAGED_KEYS_END) {
                $endIdx = $idx;
                break;
            }
        }

        if ($startIdx !== null && $endIdx === null) {
            throw GuestAccessException::authorizedKeysFailed();
        }

        $blockLines = $keys === []
            ? []
            : [self::MANAGED_KEYS_BEGIN, ...$keys, self::MANAGED_KEYS_END];

        if ($startIdx !== null && $endIdx >= $startIdx) {
            array_splice($lines, $startIdx, ($endIdx - $startIdx) + 1, $blockLines);
        } elseif ($blockLines !== []) {
            array_push($lines, ...$blockLines);
        }

        if ($lines === []) {
            return '';
        }

        return implode("\n", $lines)."\n";
    }

    private function unlockShadowAccountIfNeeded(VirtualMachine $vm, string $user): void
    {
        $shadow = $this->gateway->readFile($vm, '/etc/shadow');
        if ($shadow === null) {
            return;
        }

        $lines = preg_split('/\r\n|\r|\n/', $shadow->content);
        if (! is_array($lines)) {
            return;
        }

        $needsUnlock = false;
        foreach ($lines as $line) {
            if (! str_starts_with($line, "{$user}:")) {
                continue;
            }

            $parts = explode(':', $line);
            if (isset($parts[1]) && in_array($parts[1], ['!', '!!', '!*'], true)) {
                $needsUnlock = true;
            }
            break;
        }

        if (! $needsUnlock) {
            return;
        }

        $unlockPath = '/run/ognivo-unlock-'.bin2hex(random_bytes(8));
        $this->gateway->writeFile($vm, $unlockPath, "{$user}:*\n", 0, 0, '0600');

        $result = $this->gateway->execInstance(
            $vm,
            ['/bin/sh', '-c', 'chpasswd -e < "$1"; rc=$?; rm -f "$1"; exit $rc', 'sh', $unlockPath],
            self::DEFAULT_COMMAND_TIMEOUT_SECONDS,
        );

        if ($result->timedOut || $result->exitCode !== 0) {
            throw GuestAccessException::authorizedKeysFailed();
        }
    }

    private function ensureSudoGroupMembership(VirtualMachine $vm, string $user, string $sudoGroup): void
    {
        try {
            $this->gateway->execInstance(
                $vm,
                [
                    '/bin/sh',
                    '-c',
                    'id -Gn "$1" 2>/dev/null | tr " " "\n" | grep -qxF "$2" || { if command -v usermod >/dev/null 2>&1; then usermod -aG "$2" "$1"; elif command -v addgroup >/dev/null 2>&1; then addgroup "$1" "$2"; elif command -v pw >/dev/null 2>&1; then pw groupmod "$2" -m "$1"; fi; } || true',
                    'sh',
                    $user,
                    $sudoGroup,
                ],
                self::DEFAULT_COMMAND_TIMEOUT_SECONDS,
            );
        } catch (DriverUnavailableException $e) {
            throw GuestAccessException::agentUnavailable($e);
        } catch (Throwable) {
            // Best-effort sudo group membership assignment.
        }
    }

    private function runSshInstallSequence(VirtualMachine $vm, SshInstallSpec $spec, int $deadline): bool
    {
        foreach ([...$spec->installCommands, ...$spec->enableStartCommands] as $command) {
            $remaining = $deadline - $this->nowEpochSeconds();
            if ($remaining <= 0) {
                return false;
            }

            $result = $this->gateway->execInstance(
                $vm,
                ['/bin/sh', '-c', $command],
                min(self::INSTALL_COMMAND_TIMEOUT_SECONDS, $remaining),
            );

            if ($result->timedOut || $result->exitCode !== 0) {
                return false;
            }
        }

        $remaining = $deadline - $this->nowEpochSeconds();
        if ($remaining <= 0) {
            return false;
        }

        $verifyResult = $this->gateway->execInstance(
            $vm,
            ['/bin/sh', '-c', $spec->verifyCommand],
            min(self::INSTALL_COMMAND_TIMEOUT_SECONDS, $remaining),
        );

        return ! $verifyResult->timedOut && $verifyResult->exitCode === 0;
    }

    /**
     * Parse `sshd -T` output into lowercase key/value directives and configured listening ports.
     *
     * @return array{settings: array<string, string>, ports: list<int>}
     */
    private function parseSshdTestOutput(string $stdout): array
    {
        /** @var array<string, string> $settings */
        $settings = [];
        /** @var list<int> $ports */
        $ports = [];

        $lines = preg_split('/\r\n|\r|\n/', $stdout);
        if (! is_array($lines)) {
            return ['settings' => $settings, 'ports' => $ports];
        }

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            $parts = preg_split('/\s+/', $trimmed, 2);
            if (! is_array($parts) || count($parts) !== 2) {
                continue;
            }

            $key = strtolower($parts[0]);
            $value = strtolower(trim($parts[1]));
            $settings[$key] = $value;

            if ($key === 'port' && ctype_digit($value)) {
                $port = (int) $value;
                if ($port > 0 && $port <= 65535 && ! in_array($port, $ports, true)) {
                    $ports[] = $port;
                }
            }
        }

        return ['settings' => $settings, 'ports' => $ports];
    }

    /**
     * Best-effort check that sshd is listening on at least one configured port when ss or netstat is available.
     *
     * @param  list<int>  $ports
     *
     * @throws GuestAccessException
     */
    private function verifySshListeningPorts(VirtualMachine $vm, array $ports): void
    {
        if ($ports === []) {
            return;
        }

        $listenResult = $this->gateway->execInstance(
            $vm,
            ['/bin/sh', '-c', 'if command -v ss >/dev/null 2>&1; then ss -ltnH; elif command -v netstat >/dev/null 2>&1; then netstat -ltn; else exit 127; fi'],
            self::DEFAULT_COMMAND_TIMEOUT_SECONDS,
        );

        // Neither ss nor netstat is installed: skip the listening check cleanly.
        if ($listenResult->exitCode === 127) {
            return;
        }

        if ($listenResult->timedOut || $listenResult->exitCode !== 0) {
            throw GuestAccessException::sshPolicyNotEffective();
        }

        $lines = preg_split('/\r\n|\r|\n/', $listenResult->stdout);
        if (! is_array($lines)) {
            throw GuestAccessException::sshPolicyNotEffective();
        }

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            foreach ($ports as $port) {
                if (preg_match('/:'.$port.'(?=\s|$)/', $trimmed) === 1) {
                    return;
                }
            }
        }

        throw GuestAccessException::sshPolicyNotEffective();
    }

    private function isUnreachableError(Throwable $e): bool
    {
        if ($e instanceof DriverUnavailableException) {
            return true;
        }

        $message = strtolower($e->getMessage());

        return str_contains($message, 'agent')
            || str_contains($message, 'not running')
            || str_contains($message, 'unreachable');
    }

    private function sleepForAttempt(int $attempt): void
    {
        $delay = $this->backoffDelaySeconds($attempt);
        if ($delay <= 0) {
            return;
        }

        $this->sleepSeconds($delay);
    }

    private function backoffDelaySeconds(int $attempt): int
    {
        if ($this->backoffBaseSeconds <= 0) {
            return 0;
        }

        $shift = max(0, min(10, $attempt - 1));

        return max(0, $this->backoffBaseSeconds * (1 << $shift));
    }

    private function sleepSeconds(int $delay): void
    {
        if ($this->sleeper !== null) {
            ($this->sleeper)($delay);

            return;
        }

        sleep($delay);
    }

    private function nowEpochSeconds(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }
}
