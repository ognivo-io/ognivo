<?php

declare(strict_types=1);

namespace App\Services;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\DTO\Vm\VmActionDTO;
use App\Enums\Image\SshServerMode;
use App\Enums\Vm\AccessMethod;
use App\Enums\Vm\AccessStatus;
use App\Events\Instance\InstanceRebooted;
use App\Events\Instance\InstanceStarted;
use App\Events\Instance\InstanceStopped;
use App\Events\Instance\InstanceTerminated;
use App\Jobs\ExecuteVmActionJob;
use App\Jobs\ReinstallVmJob;
use App\Models\AccessProvision;
use App\Models\DriftReport;
use App\Models\Host;
use App\Models\Image;
use App\Models\SshKey;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VpsPlanChange;
use App\Services\Access\AccessMaterialProvider;
use App\Services\Access\GuestPasswordHasher;
use App\Services\Hypervisor\CloudConfigComposer;
use App\Services\Hypervisor\GuestOs\GuestOsResolver;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\Vps\VpsPlanChangeService;
use App\States\Host\Unreachable;
use App\States\Vm\Deleted;
use App\States\Vm\Deleting;
use App\States\Vm\Provisioning;
use App\States\Vm\Running;
use App\States\Vm\Stopped;
use App\States\Vm\Suspended;
use App\Support\Cast;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Service managing individual virtual machine lifecycle transitions on hypervisor drivers.
 */
class VmLifecycleService
{
    public function __construct(
        private readonly HypervisorManager $hypervisorManager,
        private ?IpManagementService $ipManagementService = null,
        private ?AuditLogger $auditLogger = null,
    ) {
        $this->ipManagementService ??= app(IpManagementService::class);
        $this->auditLogger ??= app(AuditLogger::class);
    }

    private function logger(): AuditLogger
    {
        return $this->auditLogger ??= app(AuditLogger::class);
    }

    /**
     * Authorize and dispatch lifecycle actions (start, stop, restart, suspend, delete, reinstall).
     *
     * @param  array<string, mixed>|null  $cloudInit
     *
     * @throws ValidationException
     */
    public function handleActionRequest(
        VirtualMachine $vm,
        string $action,
        bool $force = false,
        ?User $user = null,
        ?string $osImage = null,
        ?array $cloudInit = null,
        ?VmActionDTO $dto = null,
    ): void {
        $this->handleActionRequestWithResult($vm, $action, $force, $user, $osImage, $cloudInit, $dto);
    }

    /**
     * Authorize and dispatch lifecycle actions, returning a one-time generated guest password when applicable.
     *
     * @param  array<string, mixed>|null  $cloudInit
     *
     * @throws ValidationException
     */
    public function handleActionRequestWithResult(
        VirtualMachine $vm,
        string $action,
        bool $force = false,
        ?User $user = null,
        ?string $osImage = null,
        ?array $cloudInit = null,
        ?VmActionDTO $dto = null,
    ): ?string {
        if ($dto !== null) {
            $osImage ??= $dto->osImage;
            $cloudInit ??= $dto->cloudInit;
        }

        $gateResponse = Gate::forUser($user)->inspect('executeAction', $vm);
        if ($gateResponse->denied()) {
            $this->logger()->recordIndependent(new AuditEntry(
                action: AuditAction::VmActionDenied,
                outcome: AuditOutcome::Denied,
                subject: $vm,
                tenantUserId: $vm->user_id,
                visibility: 'tenant',
                context: [
                    'action' => $action,
                    'reason' => 'policy_denial',
                ],
            ));

            abort(403, $gateResponse->message() ?? 'Forbidden');
        }

        if (! $this->canPerformAction($vm, $action)) {
            $this->denyInvalidStateTransition($vm, $action);
        }

        $isAdmin = $user !== null && $user->hasRole('admin');
        $actualForce = ($action === 'delete') ? ($isAdmin && $force) : $force;

        $activePlanChange = VpsPlanChange::query()
            ->where('virtual_machine_id', $vm->id)
            ->active()
            ->first();

        if ($activePlanChange !== null) {
            if (! ($action === 'delete' && $actualForce)) {
                $this->logger()->recordIndependent(new AuditEntry(
                    action: AuditAction::VmActionDenied,
                    outcome: AuditOutcome::Denied,
                    subject: $vm,
                    tenantUserId: $vm->user_id,
                    visibility: 'tenant',
                    context: [
                        'action' => $action,
                        'reason' => 'another_change_in_progress',
                        'vps_plan_change_id' => $activePlanChange->id,
                    ],
                ));

                abort(response()->json([
                    'message' => 'Another plan change is already in progress for this virtual machine.',
                    'code' => 'ANOTHER_CHANGE_IN_PROGRESS',
                ], 409));
            }

            app(VpsPlanChangeService::class)->markFailed(
                change: $activePlanChange,
                errorCode: 'VM_DELETED',
                errorMessage: 'Virtual machine was force deleted while a plan change was active.',
                stage: $activePlanChange->stage,
                actor: $user,
            );
        }

        if ($vm->host !== null && $vm->host->status->equals(Unreachable::class)) {
            if (! ($action === 'delete' && $actualForce)) {
                $exception = ValidationException::withMessages([
                    'host' => ['The compute node hosting this virtual machine is currently unreachable.'],
                ]);
                $exception->errorBag = 'default';
                $exception->response = response()->json([
                    'message' => 'Host Unreachable',
                    'errors' => [
                        'host' => ['The compute node hosting this virtual machine is currently unreachable.'],
                    ],
                ], 422);
                throw $exception;
            }
        }

        if ($action === 'reinstall') {
            return $this->reinstallWithAccess($vm, $osImage, $cloudInit, $dto);
        }

        if ($action === 'delete' && $actualForce) {
            $this->logger()->record(new AuditEntry(
                action: AuditAction::VmDeleteForced,
                outcome: AuditOutcome::Success,
                subject: $vm,
                tenantUserId: $vm->user_id,
                visibility: 'tenant',
                context: [
                    'action' => 'delete',
                    'forced' => true,
                ],
            ));
        }

        $this->logger()->record(new AuditEntry(
            action: AuditAction::VmActionRequested,
            outcome: AuditOutcome::Success,
            subject: $vm,
            tenantUserId: $vm->user_id,
            visibility: 'tenant',
            context: [
                'action' => $action,
                'force' => $actualForce,
            ],
        ));

        ExecuteVmActionJob::dispatch($vm, $action, $actualForce);

        return null;
    }

    /**
     * Validate target image profile, compose guest access material, and initiate VM reinstallation.
     *
     * @param  array<string, mixed>|null  $cloudInit
     *
     * @throws ValidationException
     */
    private function reinstallWithAccess(
        VirtualMachine $vm,
        ?string $osImage,
        ?array $cloudInit,
        ?VmActionDTO $dto,
    ): ?string {
        if ($vm->host_id === null) {
            throw ValidationException::withMessages([
                'host_id' => [__('messages.host.not_active_or_available')],
            ]);
        }

        $host = $vm->host ?? Host::find($vm->host_id);
        if ($host === null || ! $host->is_active) {
            throw ValidationException::withMessages([
                'host_id' => [__('messages.host.not_active_or_available')],
            ]);
        }

        $targetOsImage = ($osImage !== null && $osImage !== '') ? $osImage : $vm->os_image;
        $allowedImage = Image::query()
            ->where('name', $targetOsImage)
            ->where('enabled', true)
            ->first();

        if ($allowedImage === null) {
            throw ValidationException::withMessages([
                'os_image' => ['The selected image is not in the allowlist or is disabled.'],
            ]);
        }

        if ($vm->instance_type === 'container' && $allowedImage->os_type !== 'linux') {
            throw ValidationException::withMessages([
                'os_image' => ['Containers (LXC) can only run Linux operating system images.'],
            ]);
        }

        $normalizedCloudInit = $this->normalizeCloudInitPayload($cloudInit);
        $effectiveCloudInit = $normalizedCloudInit ?? $vm->cloud_init;
        $hasTenantCloudInit = is_array($effectiveCloudInit) && array_filter(
            $effectiveCloudInit,
            static fn (mixed $value): bool => $value !== null && $value !== ''
        ) !== [];
        $tenantUserData = is_array($effectiveCloudInit)
            && isset($effectiveCloudInit['user-data'])
            && is_string($effectiveCloudInit['user-data'])
            && $effectiveCloudInit['user-data'] !== ''
            ? $effectiveCloudInit['user-data']
            : null;

        $vm->loadMissing(['ipv4Allocation.pool', 'ipv6Allocation.pool']);
        $profileValidator = app(ImageProfileValidator::class);
        $profile = $profileValidator->validateProfileForCreation(
            $allowedImage,
            $vm->instance_type,
            $vm->ipv4Allocation?->pool,
            $vm->ipv6Allocation?->pool,
            $hasTenantCloudInit,
        );

        $rawPasswordMode = $dto?->passwordMode;
        $passwordMode = ($rawPasswordMode !== null && $rawPasswordMode !== '')
            ? $rawPasswordMode
            : 'generate';

        if (! in_array($passwordMode, ['generate', 'custom', 'none'], true)) {
            throw ValidationException::withMessages([
                'password_mode' => ['The selected password_mode is invalid.'],
            ]);
        }

        $rawPassword = $dto?->password;
        if ($passwordMode === 'custom') {
            if (! is_string($rawPassword) || $rawPassword === '') {
                throw ValidationException::withMessages([
                    'password' => ['The password field is required when password_mode is custom.'],
                ]);
            }

            $passwordLength = mb_strlen($rawPassword);
            if ($passwordLength < 12 || $passwordLength > 128) {
                throw ValidationException::withMessages([
                    'password' => ['The password field must be between 12 and 128 characters.'],
                ]);
            }
        }

        $sshKeyIds = $dto !== null ? $dto->sshKeyIds : [];
        $profileValidator->validateAccessRequestOptions($profile, $sshKeyIds, $passwordMode);

        /** @var list<string> $sshPublicKeys */
        $sshPublicKeys = [];
        if ($sshKeyIds !== []) {
            $sshKeyModels = SshKey::query()
                ->where('user_id', $vm->user_id)
                ->whereIn('id', $sshKeyIds)
                ->orderBy('id')
                ->get(['id', 'public_key']);

            if ($sshKeyModels->count() !== count($sshKeyIds)) {
                throw ValidationException::withMessages([
                    'ssh_key_ids' => ['One or more selected SSH keys do not belong to the virtual machine owner.'],
                ]);
            }

            foreach ($sshKeyModels as $sshKeyModel) {
                if ($sshKeyModel->public_key !== '') {
                    $sshPublicKeys[] = $sshKeyModel->public_key;
                }
            }
        }

        $accessMethod = $profile->initialAccessMethod();
        $defaultUser = $profile->default_user;
        $guestPasswordSet = $passwordMode !== 'none';
        $sshPasswordAuth = $guestPasswordSet && $sshKeyIds === [] && $profile->ssh_server !== SshServerMode::Absent;

        $hasher = app(GuestPasswordHasher::class);
        $generatedPassword = null;
        $hashedPassword = null;

        if ($passwordMode === 'generate') {
            $generatedPassword = $hasher->generatePlaintext();
            $hashedPassword = $hasher->hash($generatedPassword);
        } elseif ($passwordMode === 'custom') {
            $hashedPassword = $hasher->hash(Cast::string($rawPassword));
        }

        /** @var list<string> $warnings */
        $warnings = [];
        if ($tenantUserData !== null || $accessMethod === 'cloud_init') {
            $osAdapter = app(GuestOsResolver::class)->resolve($allowedImage);
            $sshInstallSpec = $profile->ssh_server === SshServerMode::Install
                ? $osAdapter->sshInstallSpec()
                : null;

            $composed = app(CloudConfigComposer::class)->compose(
                tenantUserData: $tenantUserData,
                accessMethod: $accessMethod,
                defaultUser: $defaultUser,
                hashedPassword: $hashedPassword,
                sshPublicKeys: $sshPublicKeys,
                sshInstallSpec: $sshInstallSpec,
                osAdapter: $osAdapter,
                instanceType: $vm->instance_type,
                sshPasswordAuth: $sshPasswordAuth,
            );
            $warnings = $composed->warnings;
        }

        $shouldDispatch = false;

        Cache::lock("vm:{$vm->id}", 30)->block(10, function () use (
            $vm,
            $targetOsImage,
            $normalizedCloudInit,
            $accessMethod,
            $defaultUser,
            $warnings,
            $sshKeyIds,
            $hashedPassword,
            $passwordMode,
            $guestPasswordSet,
            $sshPasswordAuth,
            &$shouldDispatch,
        ): void {
            $vm->refresh();

            if (! $this->canPerformAction($vm, 'reinstall')) {
                $this->denyInvalidStateTransition($vm, 'reinstall');
            }

            DB::transaction(function () use (
                $vm,
                $targetOsImage,
                $normalizedCloudInit,
                $accessMethod,
                $defaultUser,
                $warnings,
                $sshKeyIds,
                $hashedPassword,
                $passwordMode,
                $guestPasswordSet,
                $sshPasswordAuth,
                &$shouldDispatch,
            ): void {
                if ($normalizedCloudInit !== null) {
                    $vm->cloud_init = $normalizedCloudInit;
                }

                $rawRevision = $vm->getAttribute('credential_revision');
                $currentRevision = is_numeric($rawRevision) && (int) $rawRevision > 0 ? (int) $rawRevision : 1;

                $vm->access_method = AccessMethod::from($accessMethod);
                $vm->access_status = AccessStatus::Pending;
                $vm->access_progress = null;
                $vm->access_error = null;
                $vm->access_applied_at = null;
                $vm->access_warnings = $warnings !== [] ? $warnings : null;
                $vm->guest_password_set = $guestPasswordSet;
                $vm->ssh_password_auth = $sshPasswordAuth;
                $vm->default_user = $defaultUser;
                $vm->credential_revision = $currentRevision + 1;
                $vm->status->transitionTo(Provisioning::class);
                $vm->save();

                $vm->sshKeys()->sync($sshKeyIds);

                if ($hashedPassword !== null) {
                    AccessProvision::query()->create([
                        'vm_id' => $vm->id,
                        'credential_revision' => $vm->credential_revision,
                        'hashed_password' => $hashedPassword,
                        'expires_at' => now()->addMinutes(Cast::int(config('provisioning.access_material_ttl_minutes', 30), 30)),
                    ]);
                }

                $this->logger()->record(new AuditEntry(
                    action: AuditAction::VmReinstallRequested,
                    outcome: AuditOutcome::Success,
                    subject: $vm,
                    tenantUserId: $vm->user_id,
                    visibility: 'tenant',
                    context: [
                        'os_image' => $targetOsImage,
                        'access_method' => $accessMethod,
                        'credential_revision' => $vm->credential_revision,
                        'password_mode' => $passwordMode,
                        'ssh_key_count' => count($sshKeyIds),
                    ],
                ));

                $shouldDispatch = true;
            });
        });

        // Dispatch outside the per-VM lock so synchronous queue execution does not deadlock on Cache::lock.
        if ($shouldDispatch) {
            ReinstallVmJob::dispatch($vm->id, $osImage)->afterCommit();
        }

        return $generatedPassword;
    }

    /**
     * Normalize a cloud-init payload array to string-keyed entries when provided.
     *
     * @param  array<string, mixed>|null  $cloudInit
     * @return array<string, mixed>|null
     */
    private function normalizeCloudInitPayload(?array $cloudInit): ?array
    {
        if ($cloudInit === null) {
            return null;
        }

        /** @var array<string, mixed> $normalized */
        $normalized = [];
        foreach ($cloudInit as $key => $value) {
            $normalized[(string) $key] = $value;
        }

        return $normalized;
    }

    /**
     * Issue an interactive console ticket for a virtual machine.
     */
    public function issueConsoleTicket(VirtualMachine $vm, ?User $user = null): string
    {
        return app(ConsoleTicketService::class)->issueTicket($vm, $user)->ticket;
    }

    /**
     * Suspend a virtual machine via the hypervisor.
     */
    public function suspend(VirtualMachine $vm): bool
    {
        Cache::lock("vm:{$vm->id}", 30)->block(10, function () use ($vm): void {
            $vm->refresh();

            if ($vm->status->equals(Suspended::class)) {
                return;
            }

            $driver = $this->hypervisorManager->driverForVm($vm);
            $success = $driver->suspendInstance($vm);

            if (! $success) {
                throw new RuntimeException(sprintf('Hypervisor failed to suspend VM #%d (%s)', $vm->id, $vm->name));
            }

            $vm->status->transitionTo(Suspended::class);
            $vm->save();
        });

        return true;
    }

    /**
     * Delete a virtual machine via the hypervisor.
     */
    public function delete(VirtualMachine $vm, bool $force = false): bool
    {
        Cache::lock("vm:{$vm->id}", 30)->block(10, function () use ($vm, $force): void {
            $vm->refresh();

            if ($vm->status->equals(Deleted::class)) {
                return;
            }

            if (! $vm->status->equals(Deleting::class)) {
                $vm->status->transitionTo(Deleting::class);
                $vm->save();
            }

            $driver = $this->hypervisorManager->driverForVm($vm);
            $driverSucceeded = false;
            $hypervisorError = null;

            try {
                $driverSucceeded = $driver->deleteInstance($vm);
            } catch (Throwable $driverEx) {
                if ($this->isNotFound($driverEx)) {
                    $driverSucceeded = true;
                } elseif ($force) {
                    Log::warning(sprintf('Force deleting VM #%d despite hypervisor error: %s', $vm->id, $driverEx->getMessage()));
                    $driverSucceeded = true;
                    $hypervisorError = $driverEx;
                } else {
                    throw $driverEx;
                }
            }

            if (! $driverSucceeded) {
                throw new RuntimeException(sprintf('Hypervisor failed to delete VM #%d (%s)', $vm->id, $vm->name));
            }

            DB::transaction(function () use ($vm, $hypervisorError): void {
                if (! $vm->status->equals(Deleted::class)) {
                    $vm->status->transitionTo(Deleted::class);
                    $vm->save();
                }

                $this->ipManagementService->releaseIp($vm);

                app(AccessMaterialProvider::class)->clearForVm($vm->id);

                if ($hypervisorError !== null && $vm->host_id !== null) {
                    DriftReport::create([
                        'host_id' => $vm->host_id,
                        'virtual_machine_id' => $vm->id,
                        'instance_name' => $vm->name,
                        'incus_project' => $vm->incus_project ?? 'default',
                        'kind' => 'orphan_instance',
                        'expected_state' => 'deleted',
                        'actual_state' => null,
                        'details' => [
                            'error' => $hypervisorError->getMessage(),
                            'forced' => true,
                            'detected_by' => 'force_delete',
                        ],
                        'resolved_at' => null,
                    ]);
                }

                event(new InstanceTerminated($vm->id, $vm->name));
            });
        });

        return true;
    }

    /**
     * Start a virtual machine via the hypervisor.
     */
    public function start(VirtualMachine $vm): bool
    {
        Cache::lock("vm:{$vm->id}", 30)->block(10, function () use ($vm): void {
            $vm->refresh();

            $driver = $this->hypervisorManager->driverForVm($vm);
            $success = $driver->startInstance($vm);

            if (! $success) {
                throw new RuntimeException(sprintf('Hypervisor failed to start VM #%d (%s)', $vm->id, $vm->name));
            }

            DB::transaction(function () use ($vm): void {
                if (! $vm->status->equals(Running::class)) {
                    $vm->status->transitionTo(Running::class);
                    $vm->save();
                }

                event(new InstanceStarted($vm->id, $vm->name));
            });
        });

        return true;
    }

    /**
     * Stop a virtual machine via the hypervisor.
     */
    public function stop(VirtualMachine $vm, bool $force = false): bool
    {
        Cache::lock("vm:{$vm->id}", 30)->block(10, function () use ($vm, $force): void {
            $vm->refresh();

            $driver = $this->hypervisorManager->driverForVm($vm);
            $success = $driver->stopInstance($vm, $force);

            if (! $success) {
                throw new RuntimeException(sprintf('Hypervisor failed to stop VM #%d (%s)', $vm->id, $vm->name));
            }

            DB::transaction(function () use ($vm): void {
                if (! $vm->status->equals(Stopped::class)) {
                    $vm->status->transitionTo(Stopped::class);
                    $vm->save();
                }

                event(new InstanceStopped($vm->id, $vm->name));
            });
        });

        return true;
    }

    /**
     * Restart a virtual machine via the hypervisor (stop followed by start).
     */
    public function restart(VirtualMachine $vm): bool
    {
        Cache::lock("vm:{$vm->id}", 30)->block(10, function () use ($vm): void {
            $vm->refresh();

            $driver = $this->hypervisorManager->driverForVm($vm);
            $stopSuccess = $driver->stopInstance($vm, true);
            if (! $stopSuccess) {
                throw new RuntimeException(sprintf('Hypervisor failed to stop VM #%d (%s) during restart', $vm->id, $vm->name));
            }
            $startSuccess = $driver->startInstance($vm);
            if (! $startSuccess) {
                throw new RuntimeException(sprintf('Hypervisor failed to start VM #%d (%s) during restart', $vm->id, $vm->name));
            }

            DB::transaction(function () use ($vm): void {
                if (! $vm->status->equals(Running::class)) {
                    $vm->status->transitionTo(Running::class);
                    $vm->save();
                }

                event(new InstanceRebooted($vm->id, $vm->name));
            });
        });

        return true;
    }

    /**
     * Determine whether the given lifecycle action is permitted from the VM's current state.
     */
    private function canPerformAction(VirtualMachine $vm, string $action): bool
    {
        return match ($action) {
            'start' => ! $vm->status->equals(Provisioning::class) && $vm->status->canTransitionTo(Running::class),
            'stop' => $vm->status->canTransitionTo(Stopped::class),
            'restart' => ! $vm->status->equals(Provisioning::class) && ($vm->status->equals(Running::class) || $vm->status->canTransitionTo(Running::class)),
            'suspend' => $vm->status->canTransitionTo(Suspended::class),
            'delete' => ! $vm->status->equals(Provisioning::class) && $vm->status->canTransitionTo(Deleting::class),
            'reinstall' => $vm->status->canTransitionTo(Provisioning::class),
            default => false,
        };
    }

    /**
     * Audit and abort with 409 Conflict when an action is invalid for the VM's current state.
     */
    private function denyInvalidStateTransition(VirtualMachine $vm, string $action): never
    {
        $this->logger()->recordIndependent(new AuditEntry(
            action: AuditAction::VmActionDenied,
            outcome: AuditOutcome::Denied,
            subject: $vm,
            tenantUserId: $vm->user_id,
            visibility: 'tenant',
            context: [
                'action' => $action,
                'reason' => 'invalid_state_transition',
                'current_state' => (string) $vm->status,
            ],
        ));

        $msg = __('messages.vm.invalid_state_transition', [
            'action' => $action,
            'state' => (string) $vm->status,
        ]);
        abort(409, is_string($msg) ? $msg : 'Invalid state transition.');
    }

    /**
     * Determine if an exception represents a 404 Not Found response from hypervisor.
     */
    private function isNotFound(Throwable $e): bool
    {
        if ($e->getCode() === 404) {
            return true;
        }

        if ($e instanceof RequestException && $e->response?->status() === 404) {
            return true;
        }

        if (method_exists($e, 'getStatusCode') && $e->getStatusCode() === 404) {
            return true;
        }

        if (method_exists($e, 'getResponse') && $e->getResponse() !== null && method_exists($e->getResponse(), 'getStatusCode') && $e->getResponse()->getStatusCode() === 404) {
            return true;
        }

        return false;
    }
}
