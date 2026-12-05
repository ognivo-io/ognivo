<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Enums\Image\SshServerMode;
use App\Enums\Vm\AccessMethod;
use App\Enums\Vm\AccessStatus;
use App\Exceptions\GuestAccessException;
use App\Jobs\AccessProvisionJob;
use App\Models\AccessProvision;
use App\Models\Image;
use App\Models\ImageTypeProfile;
use App\Models\SshKey;
use App\Models\VirtualMachine;
use App\Services\GuestAccessService;
use App\Services\Hypervisor\GuestOs\GuestOsResolver;
use App\States\Vm\Running;
use App\Support\Cast;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Orchestrates post-creation guest access mutations (password reset, SSH key sync, and retry).
 */
final class VmAccessService
{
    private const int LOCK_WAIT_SECONDS = 5;

    public function __construct(
        private readonly GuestAccessService $guestAccess,
        private readonly GuestPasswordHasher $passwordHasher,
        private readonly AuditLogger $auditLogger,
        private readonly GuestOsResolver $guestOsResolver,
        private readonly GuestAccessLock $accessLock,
    ) {}

    /**
     * Reset the guest OS password for a running exec-capable instance.
     *
     * @return array{vm: VirtualMachine, generated_password: ?string}
     *
     * @throws ValidationException
     */
    public function resetPassword(VirtualMachine $vm, string $passwordMode, ?string $customPassword = null): array
    {
        if ($passwordMode === 'generate') {
            $generatedPassword = $this->passwordHasher->generatePlaintext();
            $hashedPassword = $this->passwordHasher->hash($generatedPassword);
        } else {
            if ($customPassword === null || $customPassword === '') {
                throw ValidationException::withMessages([
                    'password' => ['A custom password is required when password_mode is custom.'],
                ]);
            }

            $generatedPassword = null;
            $hashedPassword = $this->passwordHasher->hash($customPassword);
        }

        try {
            return $this->accessLock->run($vm->id, function () use ($vm, $passwordMode, $generatedPassword, $hashedPassword): array {
                $vm->refresh();
                $profile = $this->assertPostCreateAccessPreconditions($vm);

                try {
                    // Apply inside the guest before touching credential_revision so failures preserve the old password.
                    $this->guestAccess->setPassword($vm, $hashedPassword);

                    $osAdapter = $this->guestOsResolver->resolveKnown($vm->os_image);
                    $defaultUser = $vm->default_user !== null ? trim($vm->default_user) : '';
                    if ($defaultUser !== '' && $defaultUser !== 'root') {
                        $this->guestAccess->configureSudoPolicy($vm, $defaultUser, true, $osAdapter);
                    }

                    if ($profile?->ssh_server !== SshServerMode::Absent) {
                        $this->guestAccess->configureSshPasswordAuth($vm, true);
                        $profileUser = $profile !== null && $profile->default_user !== null ? trim($profile->default_user) : '';
                        $verifyUser = $defaultUser !== '' ? $defaultUser : ($profileUser !== '' ? $profileUser : 'root');
                        $this->guestAccess->verifySshEffectivePolicy($vm, $verifyUser, true);
                    }
                } catch (GuestAccessException $e) {
                    throw $this->validationExceptionWithCode(
                        'password',
                        $e->getMessage(),
                        strtoupper($e->errorCode),
                    );
                }

                DB::transaction(function () use ($vm, $passwordMode): void {
                    $now = Carbon::now();
                    $vm->increment('credential_revision');
                    $vm->refresh();
                    $vm->access_error = null;
                    $vm->access_applied_at = $now;
                    $vm->save();

                    AccessProvision::query()->create([
                        'vm_id' => $vm->id,
                        'credential_revision' => $vm->credential_revision,
                        'hashed_password' => null,
                        'expires_at' => $now,
                        'consumed_at' => $now,
                    ]);

                    $this->auditLogger->record(new AuditEntry(
                        action: AuditAction::InstanceAccessPasswordReset,
                        outcome: AuditOutcome::Success,
                        subject: $vm,
                        tenantUserId: $vm->user_id,
                        visibility: 'tenant',
                        context: [
                            'vm_id' => $vm->id,
                            'credential_revision' => $vm->credential_revision,
                            'password_mode' => $passwordMode,
                        ],
                    ));
                });

                return [
                    'vm' => $vm->fresh(['sshKeys']) ?? $vm,
                    'generated_password' => $generatedPassword,
                ];
            }, self::LOCK_WAIT_SECONDS);
        } catch (LockTimeoutException) {
            throw $this->accessPendingException();
        }
    }

    /**
     * Synchronize the Ognivo-managed SSH authorized_keys block and pivot association for an instance.
     *
     * @param  list<int>  $sshKeyIds
     *
     * @throws ValidationException
     */
    public function syncSshKeys(VirtualMachine $vm, array $sshKeyIds): VirtualMachine
    {
        try {
            return $this->accessLock->run($vm->id, function () use ($vm, $sshKeyIds): VirtualMachine {
                $vm->refresh();
                $profile = $this->assertPostCreateAccessPreconditions($vm);

                if ($profile?->ssh_server === SshServerMode::Absent) {
                    throw $this->validationExceptionWithCode(
                        'ssh_key_ids',
                        Cast::string(__('messages.vm.access_ssh_keys_absent')),
                        'SSH_KEYS_NOT_SUPPORTED',
                    );
                }

                /** @var list<int> $normalizedIds */
                $normalizedIds = array_values(array_unique(array_map(
                    static fn (mixed $id): int => Cast::int($id),
                    $sshKeyIds,
                )));

                /** @var list<string> $publicKeys */
                $publicKeys = [];
                /** @var list<string> $fingerprints */
                $fingerprints = [];

                if ($normalizedIds !== []) {
                    $keys = SshKey::query()
                        ->where('user_id', $vm->user_id)
                        ->whereIn('id', $normalizedIds)
                        ->orderBy('id')
                        ->get(['id', 'public_key', 'fingerprint']);

                    foreach ($keys as $sshKey) {
                        $publicKeys[] = $sshKey->public_key;
                        $fingerprints[] = $sshKey->fingerprint;
                    }
                }

                try {
                    // Sync guest authorized_keys before updating ssh_key_vm so failures leave DB state unchanged.
                    $this->guestAccess->syncAuthorizedKeys($vm, $publicKeys);
                } catch (GuestAccessException $e) {
                    throw $this->validationExceptionWithCode(
                        'ssh_keys',
                        $e->getMessage(),
                        strtoupper($e->errorCode),
                    );
                }

                DB::transaction(function () use ($vm, $normalizedIds, $fingerprints): void {
                    $vm->sshKeys()->sync($normalizedIds);

                    $this->auditLogger->record(new AuditEntry(
                        action: AuditAction::InstanceAccessSshKeysChanged,
                        outcome: AuditOutcome::Success,
                        subject: $vm,
                        tenantUserId: $vm->user_id,
                        visibility: 'tenant',
                        context: [
                            'vm_id' => $vm->id,
                            'ssh_key_fingerprints' => $fingerprints,
                            'credential_revision' => $vm->credential_revision,
                        ],
                    ));
                });

                return $vm->fresh(['sshKeys']) ?? $vm;
            }, self::LOCK_WAIT_SECONDS);
        } catch (LockTimeoutException) {
            throw $this->accessPendingException();
        }
    }

    /**
     * Re-dispatch failed initial access provisioning if required password material has not expired.
     *
     * @throws ValidationException
     */
    public function retryProvisioning(VirtualMachine $vm): VirtualMachine
    {
        try {
            return $this->accessLock->run($vm->id, function () use ($vm): VirtualMachine {
                $vm->refresh();

                if (! $vm->status->equals(Running::class)) {
                    throw $this->validationExceptionWithCode(
                        'virtual_machine',
                        Cast::string(__('messages.vm.access_requires_running')),
                        'INSTANCE_NOT_RUNNING',
                    );
                }

                if ($vm->access_status !== AccessStatus::Failed) {
                    throw $this->validationExceptionWithCode(
                        'virtual_machine',
                        Cast::string(__('messages.vm.access_retry_requires_failed')),
                        'ACCESS_RETRY_NOT_ALLOWED',
                    );
                }

                /** @var array<string, mixed> $progress */
                $progress = is_array($vm->access_progress) ? $vm->access_progress : [];

                $provision = $vm->accessProvisions()
                    ->where('credential_revision', $vm->credential_revision)
                    ->orderByDesc('id')
                    ->first();

                if (! (bool) ($progress['password'] ?? false)) {
                    if ($provision !== null && ($provision->hashed_password === null || $provision->isExpired())) {
                        throw $this->validationExceptionWithCode(
                            'virtual_machine',
                            Cast::string(__('messages.vm.access_material_expired')),
                            'ACCESS_MATERIAL_EXPIRED',
                        );
                    }
                }

                DB::transaction(function () use ($vm, $provision, $progress): void {
                    if (array_key_exists('wait_started_at', $progress)) {
                        unset($progress['wait_started_at']);
                        $vm->access_progress = $progress;
                    }

                    $vm->access_status = AccessStatus::Pending;
                    $vm->access_error = null;
                    $vm->save();

                    AccessProvisionJob::dispatch($vm->id, $provision?->id, $vm->credential_revision)->afterCommit();
                });

                return $vm->fresh(['sshKeys']) ?? $vm;
            }, self::LOCK_WAIT_SECONDS);
        } catch (LockTimeoutException) {
            throw $this->accessPendingException();
        }
    }

    /**
     * Validate Running state, post-create exec capability, and non-Pending access status.
     *
     * @throws ValidationException
     */
    private function assertPostCreateAccessPreconditions(VirtualMachine $vm): ?ImageTypeProfile
    {
        if (! $vm->status->equals(Running::class)) {
            throw $this->validationExceptionWithCode(
                'virtual_machine',
                Cast::string(__('messages.vm.access_requires_running')),
                'INSTANCE_NOT_RUNNING',
            );
        }

        $profile = Image::query()->where('name', $vm->os_image)->first()?->profileForType($vm->instance_type);
        $supportsExec = $profile !== null
            ? $profile->supportsPostCreateAccess()
            : ($vm->access_method === AccessMethod::Exec);

        if (! $supportsExec) {
            throw $this->validationExceptionWithCode(
                'virtual_machine',
                Cast::string(__('messages.vm.access_no_agent')),
                'NO_AGENT',
            );
        }

        if ($vm->access_status === AccessStatus::Pending) {
            throw $this->accessPendingException();
        }

        return $profile;
    }

    private function accessPendingException(): ValidationException
    {
        return $this->validationExceptionWithCode(
            'virtual_machine',
            Cast::string(__('messages.vm.access_pending')),
            'ACCESS_PENDING',
        );
    }

    /**
     * Build a ValidationException carrying a machine-readable JSON error code.
     */
    private function validationExceptionWithCode(string $field, string $message, string $code): ValidationException
    {
        $exception = ValidationException::withMessages([
            $field => [$message],
        ]);
        $exception->response = response()->json([
            'message' => $message,
            'code' => $code,
            'errors' => $exception->errors(),
        ], 422);

        return $exception;
    }
}
