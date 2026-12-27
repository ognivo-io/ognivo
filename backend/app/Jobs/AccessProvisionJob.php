<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Enums\Image\SshServerMode;
use App\Enums\QueueName;
use App\Enums\Vm\AccessMethod;
use App\Enums\Vm\AccessStatus;
use App\Exceptions\GuestAccessException;
use App\Models\AccessProvision;
use App\Models\Image;
use App\Models\ImageTypeProfile;
use App\Models\VirtualMachine;
use App\Services\Access\GuestAccessLock;
use App\Services\GuestAccessService;
use App\Services\Hypervisor\GuestOs\GuestOsResolver;
use App\Services\Hypervisor\HypervisorGateway;
use App\States\Vm\Running;
use DateTimeInterface;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Idempotent, resumable job that provisions initial guest credentials (password, SSH keys, OpenSSH)
 * using scalar identifiers only and never persisting secrets in job payloads or logs.
 */
final class AccessProvisionJob implements ShouldQueue
{
    private const int AGENT_WAIT_TIMEOUT_SECONDS = 180;

    private const int AGENT_RELEASE_DELAY_SECONDS = 5;

    private const string ERROR_ACCESS_MATERIAL_EXPIRED = 'ACCESS_MATERIAL_EXPIRED';

    private const string ERROR_ACCESS_PROVISION_FAILED = 'access_provision_failed';

    private const string WARNING_ROOT_SSH_PASSWORD_MAY_BE_REFUSED = 'root_ssh_password_may_be_refused';

    use Queueable;

    /**
     * Unlimited attempts so non-blocking agent readiness polls can release cleanly until retryUntil().
     */
    public int $tries = 0;

    /**
     * Stop only on genuine unhandled exceptions.
     */
    public int $maxExceptions = 3;

    /**
     * Timeout for guest access provisioning operations (seconds).
     */
    public int $timeout = 600;

    public function __construct(
        public readonly int $vmId,
        public readonly ?int $accessProvisionId = null,
        public readonly ?int $credentialRevision = null,
    ) {
        $this->onQueue(QueueName::Heavy);
    }

    /**
     * Time-based expiration for job execution attempts.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(15);
    }

    /**
     * Prevent concurrent access provisioning runs for the same virtual machine.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("access:{$this->vmId}"))
                ->releaseAfter(5)
                ->expireAfter(600),
        ];
    }

    /**
     * Execute the resumable guest access provisioning workflow under lock.
     */
    public function handle(
        HypervisorGateway $gateway,
        GuestAccessService $guestAccess,
        GuestOsResolver $guestOsResolver,
        AuditLogger $auditLogger,
        GuestAccessLock $accessLock,
    ): void {
        try {
            $accessLock->run($this->vmId, function () use ($gateway, $guestAccess, $guestOsResolver, $auditLogger): void {
                $vm = VirtualMachine::query()->find($this->vmId);
                if ($vm === null || $vm->isSuspended() || ! $vm->status->equals(Running::class)) {
                    return;
                }

                if ($this->credentialRevision !== null && $vm->credential_revision !== $this->credentialRevision) {
                    return;
                }

                if (
                    $vm->access_status === AccessStatus::Applied
                    || $vm->access_status === AccessStatus::AppliedUnverified
                ) {
                    return;
                }

                $image = Image::query()->where('name', $vm->os_image)->first();
                $profile = $image?->profileForType($vm->instance_type);
                $osAdapter = $guestOsResolver->resolveKnown($vm->os_image);
                $effectiveUser = $this->resolveEffectiveUser($vm, $profile);
                $provision = $this->resolveAccessProvision($vm);
                $guestPasswordSet = (bool) $vm->guest_password_set;
                $sshPasswordAuth = (bool) $vm->ssh_password_auth;

                if ($vm->access_method === AccessMethod::CloudInit) {
                    $this->completeCloudInitFallback($vm, $profile, $guestPasswordSet, $auditLogger);

                    return;
                }

                if ($vm->access_method === AccessMethod::None) {
                    $vm->access_status = AccessStatus::Applied;
                    $vm->access_applied_at = Carbon::now();
                    $vm->access_error = null;
                    $vm->save();

                    return;
                }

                $progress = $this->normalizeProgress($vm->access_progress);

                if (! $gateway->isAgentReady($vm)) {
                    $nowTimestamp = Carbon::now()->getTimestamp();
                    $waitStartedAt = isset($progress['wait_started_at']) && is_numeric($progress['wait_started_at'])
                        ? (int) $progress['wait_started_at']
                        : $nowTimestamp;
                    $progress['wait_started_at'] = $waitStartedAt;

                    if (($nowTimestamp - $waitStartedAt) < self::AGENT_WAIT_TIMEOUT_SECONDS) {
                        $vm->access_progress = $progress;
                        $vm->save();
                        $this->release(self::AGENT_RELEASE_DELAY_SECONDS);

                        return;
                    }

                    $this->markFailed($vm, GuestAccessException::ERROR_AGENT_UNAVAILABLE, $progress, $auditLogger);

                    return;
                }

                try {
                    if ($profile?->has_cloud_init === true && ! (bool) ($progress['cloud_init'] ?? false)) {
                        $progress['cloud_init'] = false;
                        $guestAccess->waitCloudInit($vm);
                        $progress['cloud_init'] = true;
                        $vm->access_progress = $progress;
                        $vm->save();
                    }

                    if (! (bool) ($progress['user'] ?? false)) {
                        $progress['user'] = false;
                        if ($effectiveUser !== null && $effectiveUser !== 'root') {
                            // Install sudo and configure sudoers first so the OS sudo/wheel group exists before user creation.
                            $guestAccess->configureSudoPolicy($vm, $effectiveUser, $guestPasswordSet, $osAdapter);
                            $guestAccess->ensureUserExists($vm, $effectiveUser, $osAdapter);
                        }
                        $progress['user'] = true;
                        $vm->access_progress = $progress;
                        $vm->save();
                    }

                    if (! (bool) ($progress['password'] ?? false)) {
                        if ($provision !== null && ($provision->hashed_password !== null || ! $provision->isConsumed())) {
                            if ($provision->hashed_password === null || $provision->isExpired()) {
                                $progress['password'] = false;
                                $this->markFailed($vm, self::ERROR_ACCESS_MATERIAL_EXPIRED, $progress, $auditLogger);

                                return;
                            }

                            $progress['password'] = false;
                            $guestAccess->setPassword($vm, $provision->hashed_password);
                            $provision->clearSecret();
                        }

                        $progress['password'] = true;
                        $vm->access_progress = $progress;
                        $vm->save();
                    }

                    if (! (bool) ($progress['keys'] ?? false)) {
                        $progress['keys'] = false;
                        $keys = $this->collectPublicKeys($vm);
                        if ($keys !== []) {
                            $guestAccess->syncAuthorizedKeys($vm, $keys);
                        }
                        $progress['keys'] = true;
                        $vm->access_progress = $progress;
                        $vm->save();
                    }

                    if (! (bool) ($progress['sshd'] ?? false)) {
                        if ($profile?->ssh_server === SshServerMode::Install) {
                            $progress['sshd'] = false;
                            $spec = $guestOsResolver->resolveKnown($vm->os_image)?->sshInstallSpec();
                            if ($spec === null) {
                                throw GuestAccessException::sshInstallFailed();
                            }

                            $installed = $guestAccess->ensureSshServer($vm, $spec);
                            if ($installed) {
                                $auditLogger->record(new AuditEntry(
                                    action: AuditAction::InstanceAccessSshdInstalled,
                                    outcome: AuditOutcome::Success,
                                    subject: $vm,
                                    tenantUserId: $vm->user_id,
                                    visibility: 'tenant',
                                    context: [
                                        'vm_id' => $vm->id,
                                        'credential_revision' => $vm->credential_revision,
                                    ],
                                ));
                            }
                        }

                        $progress['sshd'] = true;
                        $vm->access_progress = $progress;
                        $vm->save();
                    }

                    if (! (bool) ($progress['access_policy'] ?? false)) {
                        $progress['access_policy'] = false;
                        if ($profile?->ssh_server !== SshServerMode::Absent) {
                            $guestAccess->configureSshPasswordAuth($vm, $sshPasswordAuth);
                        }
                        $progress['access_policy'] = true;
                        $vm->access_progress = $progress;
                        $vm->save();
                    }

                    if (! (bool) ($progress['verified'] ?? false)) {
                        $progress['verified'] = false;
                        if ($profile?->ssh_server !== SshServerMode::Absent) {
                            $guestAccess->verifySshEffectivePolicy($vm, $effectiveUser ?? 'root', $sshPasswordAuth);
                        }
                        $progress['verified'] = true;
                        $vm->access_progress = $progress;
                        $vm->save();
                    }
                } catch (GuestAccessException $e) {
                    $this->markFailed($vm, $e->errorCode, $progress, $auditLogger);

                    return;
                }

                if ($this->shouldWarnRootPassword($vm, $profile, $guestPasswordSet)) {
                    $this->appendWarning($vm, self::WARNING_ROOT_SSH_PASSWORD_MAY_BE_REFUSED);
                }

                $vm->access_status = AccessStatus::Applied;
                $vm->access_applied_at = Carbon::now();
                $vm->access_error = null;
                $vm->save();

                $this->recordProvisionedAudit($vm, $auditLogger);
            }, 10);
        } catch (LockTimeoutException) {
            $this->release(5);
        }
    }

    /**
     * Handle a permanent job failure without logging raw exception messages or secrets.
     */
    public function failed(?Throwable $exception): void
    {
        Log::error(sprintf(
            'AccessProvisionJob failed permanently for VM #%d [code=access_provision_job_failed, exception=%s]',
            $this->vmId,
            $exception !== null ? $exception::class : 'none',
        ));

        $vm = VirtualMachine::query()->find($this->vmId);
        if (
            $vm !== null
            && $vm->access_status === AccessStatus::Pending
            && ($this->credentialRevision === null || $vm->credential_revision === $this->credentialRevision)
        ) {
            $vm->access_status = AccessStatus::Failed;
            $vm->access_error = self::ERROR_ACCESS_PROVISION_FAILED;
            $vm->save();
        }
    }

    private function completeCloudInitFallback(
        VirtualMachine $vm,
        ?ImageTypeProfile $profile,
        bool $hadPassword,
        AuditLogger $auditLogger,
    ): void {
        if ($this->shouldWarnRootPassword($vm, $profile, $hadPassword)) {
            $this->appendWarning($vm, self::WARNING_ROOT_SSH_PASSWORD_MAY_BE_REFUSED);
        }

        $vm->access_status = AccessStatus::AppliedUnverified;
        $vm->access_applied_at = Carbon::now();
        $vm->access_error = null;
        $vm->save();

        $this->recordProvisionedAudit($vm, $auditLogger);
    }

    private function resolveAccessProvision(VirtualMachine $vm): ?AccessProvision
    {
        if ($this->accessProvisionId !== null) {
            $provision = AccessProvision::query()
                ->where('vm_id', $vm->id)
                ->find($this->accessProvisionId);

            if ($provision !== null && $provision->credential_revision !== $vm->credential_revision) {
                return null;
            }

            return $provision;
        }

        return $vm->accessProvisions()
            ->where('credential_revision', $vm->credential_revision)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @param  array<array-key, mixed>|null  $progress
     * @return array<string, mixed>
     */
    private function normalizeProgress(?array $progress): array
    {
        if ($progress === null) {
            return [];
        }

        /** @var array<string, mixed> $normalized */
        $normalized = [];
        foreach ($progress as $key => $value) {
            $normalized[(string) $key] = $value;
        }

        return $normalized;
    }

    /**
     * @return list<string>
     */
    private function collectPublicKeys(VirtualMachine $vm): array
    {
        /** @var list<string> $keys */
        $keys = [];

        foreach ($vm->sshKeys()->orderBy('ssh_keys.id')->get(['ssh_keys.id', 'ssh_keys.public_key']) as $sshKey) {
            /** @var mixed $publicKey */
            $publicKey = $sshKey->public_key;
            if (is_string($publicKey) && $publicKey !== '') {
                $keys[] = $publicKey;
            }
        }

        return $keys;
    }

    /**
     * @return list<string>
     */
    private function collectKeyFingerprints(VirtualMachine $vm): array
    {
        /** @var list<string> $fingerprints */
        $fingerprints = [];

        foreach ($vm->sshKeys()->orderBy('ssh_keys.id')->get(['ssh_keys.id', 'ssh_keys.fingerprint']) as $sshKey) {
            /** @var mixed $fingerprint */
            $fingerprint = $sshKey->fingerprint;
            if (is_string($fingerprint) && $fingerprint !== '') {
                $fingerprints[] = $fingerprint;
            }
        }

        return $fingerprints;
    }

    private function resolveEffectiveUser(VirtualMachine $vm, ?ImageTypeProfile $profile): ?string
    {
        $vmUser = $vm->default_user !== null ? trim($vm->default_user) : '';
        if ($vmUser !== '') {
            return $vmUser;
        }

        $profileUser = $profile !== null && $profile->default_user !== null ? trim($profile->default_user) : '';

        return $profileUser !== '' ? $profileUser : null;
    }

    private function shouldWarnRootPassword(VirtualMachine $vm, ?ImageTypeProfile $profile, bool $hadPassword): bool
    {
        if (! $hadPassword) {
            return false;
        }

        if ($profile !== null && $profile->ssh_server === SshServerMode::Absent) {
            return false;
        }

        return $this->resolveEffectiveUser($vm, $profile) === 'root';
    }

    private function appendWarning(VirtualMachine $vm, string $warning): void
    {
        /** @var list<string> $warnings */
        $warnings = [];

        if (is_array($vm->access_warnings)) {
            foreach ($vm->access_warnings as $existing) {
                if (is_string($existing) && $existing !== '') {
                    $warnings[] = $existing;
                }
            }
        }

        if (! in_array($warning, $warnings, true)) {
            $warnings[] = $warning;
        }

        $vm->access_warnings = $warnings;
    }

    /**
     * @param  array<string, mixed>  $progress
     */
    private function markFailed(
        VirtualMachine $vm,
        string $errorCode,
        array $progress,
        AuditLogger $auditLogger,
    ): void {
        $vm->access_progress = $progress;
        $vm->access_status = AccessStatus::Failed;
        $vm->access_error = $errorCode;
        $vm->save();

        $auditLogger->record(new AuditEntry(
            action: AuditAction::InstanceAccessFailed,
            outcome: AuditOutcome::Failed,
            subject: $vm,
            tenantUserId: $vm->user_id,
            visibility: 'tenant',
            context: [
                'vm_id' => $vm->id,
                'access_method' => $vm->access_method->value,
                'credential_revision' => $vm->credential_revision,
                'error_code' => $errorCode,
            ],
        ));
    }

    private function recordProvisionedAudit(VirtualMachine $vm, AuditLogger $auditLogger): void
    {
        $auditLogger->record(new AuditEntry(
            action: AuditAction::InstanceAccessProvisioned,
            outcome: AuditOutcome::Success,
            subject: $vm,
            tenantUserId: $vm->user_id,
            visibility: 'tenant',
            context: [
                'vm_id' => $vm->id,
                'access_method' => $vm->access_method->value,
                'credential_revision' => $vm->credential_revision,
                'ssh_key_fingerprints' => $this->collectKeyFingerprints($vm),
            ],
        ));
    }
}
