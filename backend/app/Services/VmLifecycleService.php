<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\Ipam\ReleaseIpAction;
use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\DTO\Vm\VmActionDTO;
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
use App\Models\StorageVolumeAttachment;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VpsPlanChange;
use App\Services\Access\AccessMaterialProvider;
use App\Services\Access\InitialAccessPlanner;
use App\Services\Hypervisor\HypervisorDeletionClassifier;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\Hypervisor\VmOperationLease;
use App\Services\Vps\VpsPlanChangeService;
use App\States\Host\Unreachable;
use App\States\Vm\Deleted;
use App\States\Vm\Deleting;
use App\States\Vm\Failed;
use App\States\Vm\Provisioning;
use App\States\Vm\Running;
use App\States\Vm\Stopped;
use App\States\Vm\Suspended;
use App\Support\Cast;
use Closure;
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
        private ?ReleaseIpAction $releaseIpAction = null,
        private ?AuditLogger $auditLogger = null,
    ) {
        $this->releaseIpAction ??= app(ReleaseIpAction::class);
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
        bool $authorizedByServiceToken = false,
    ): void {
        $this->handleActionRequestWithResult($vm, $action, $force, $user, $osImage, $cloudInit, $dto, $authorizedByServiceToken);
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
        bool $authorizedByServiceToken = false,
    ): ?string {
        if ($dto !== null) {
            $osImage ??= $dto->osImage;
            $cloudInit ??= $dto->cloudInit;
        }

        if (! $authorizedByServiceToken) {
            $gateResponse = Gate::forUser($user)->inspect('executeAction', $vm);
            if ($gateResponse->denied()) {
                $isLockedTenantDenial = $user !== null
                    && ! $user->hasRole('admin')
                    && $vm->user_id === $user->id
                    && $vm->isSuspended();

                $this->logger()->recordIndependent(new AuditEntry(
                    action: AuditAction::VmActionDenied,
                    outcome: AuditOutcome::Denied,
                    subject: $vm,
                    tenantUserId: $vm->user_id,
                    visibility: 'tenant',
                    context: [
                        'action' => $action,
                        'reason' => $isLockedTenantDenial ? 'vm_administratively_suspended' : 'policy_denial',
                    ],
                ));

                abort(403, $gateResponse->message() ?? 'Forbidden');
            }
        }

        if ($vm->isSuspended() && in_array($action, ['start', 'restart', 'reinstall', 'suspend'], true)) {
            $this->logger()->recordIndependent(new AuditEntry(
                action: AuditAction::VmActionDenied,
                outcome: AuditOutcome::Denied,
                subject: $vm,
                tenantUserId: $vm->user_id,
                visibility: 'tenant',
                context: [
                    'action' => $action,
                    'reason' => 'vm_administratively_suspended',
                ],
            ));

            abort(response()->json([
                'message' => Cast::string(__('messages.vm.administratively_suspended')),
                'code' => 'VM_ADMINISTRATIVELY_SUSPENDED',
            ], 409));
        }

        if (! $this->canPerformAction($vm, $action)) {
            $this->denyInvalidStateTransition($vm, $action);
        }

        $isAdmin = $authorizedByServiceToken || ($user !== null && $user->hasRole('admin'));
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

        if ($vm->instance_type->isContainer() && ! $allowedImage->os_type->isLinux()) {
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

        $accessPlan = app(InitialAccessPlanner::class)->plan(
            image: $allowedImage,
            profile: $profile,
            instanceType: $vm->instance_type,
            ownerUserId: $vm->user_id,
            rawPasswordMode: $dto?->passwordMode,
            rawPassword: $dto?->password,
            sshKeyIds: $dto !== null ? $dto->sshKeyIds : [],
            tenantUserData: $tenantUserData,
            sshKeyOwnershipErrorMessage: 'One or more selected SSH keys do not belong to the virtual machine owner.',
        );

        $shouldDispatch = false;

        $this->withVmLease($vm, function () use (
            $vm,
            $targetOsImage,
            $normalizedCloudInit,
            $accessPlan,
            &$shouldDispatch,
        ): bool {
            $vm->refresh();

            if (! $this->canPerformAction($vm, 'reinstall')) {
                $this->denyInvalidStateTransition($vm, 'reinstall');
            }

            DB::transaction(function () use (
                $vm,
                $targetOsImage,
                $normalizedCloudInit,
                $accessPlan,
                &$shouldDispatch,
            ): void {
                if ($normalizedCloudInit !== null) {
                    $vm->cloud_init = $normalizedCloudInit;
                }

                $rawRevision = $vm->getAttribute('credential_revision');
                $currentRevision = is_numeric($rawRevision) && (int) $rawRevision > 0 ? (int) $rawRevision : 1;

                $vm->access_method = AccessMethod::from($accessPlan->accessMethod);
                $vm->access_status = AccessStatus::Pending;
                $vm->access_progress = null;
                $vm->access_error = null;
                $vm->access_applied_at = null;
                $vm->access_warnings = $accessPlan->warnings !== [] ? $accessPlan->warnings : null;
                $vm->guest_password_set = $accessPlan->guestPasswordSet;
                $vm->ssh_password_auth = $accessPlan->sshPasswordAuth;
                $vm->default_user = $accessPlan->defaultUser;
                $vm->credential_revision = $currentRevision + 1;
                $vm->status->transitionTo(Provisioning::class);
                $vm->save();

                $vm->sshKeys()->sync($accessPlan->sshKeyIds);

                if ($accessPlan->hashedPassword !== null) {
                    AccessProvision::query()->create([
                        'vm_id' => $vm->id,
                        'credential_revision' => $vm->credential_revision,
                        'hashed_password' => $accessPlan->hashedPassword,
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
                        'access_method' => $accessPlan->accessMethod,
                        'credential_revision' => $vm->credential_revision,
                        'password_mode' => $accessPlan->passwordMode,
                        'ssh_key_count' => count($accessPlan->sshKeyIds),
                    ],
                ));

                $shouldDispatch = true;
            });

            return true;
        });

        // Dispatch outside the per-VM lease so synchronous queue execution does not deadlock.
        if ($shouldDispatch) {
            ReinstallVmJob::dispatch($vm->id, $osImage)->afterCommit();
        }

        return $accessPlan->generatedPassword;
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
        $this->withVmLease($vm, function () use ($vm): void {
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
     *
     * Unconfirmed failures (exceptions other than strict Incus 404, or false returns)
     * NEVER release IP allocations, compute capacity, or transition to Deleted — even with force=true.
     */
    public function delete(VirtualMachine $vm, bool $force = false): bool
    {
        $this->withVmLease($vm, function () use ($vm, $force): void {
            $vm->refresh();

            if ($vm->status->equals(Deleted::class)) {
                return;
            }

            if (! $vm->status->equals(Deleting::class)) {
                $vm->status->transitionTo(Deleting::class);
                $vm->save();
            }

            $classifier = new HypervisorDeletionClassifier;
            $confirmedDeleted = false;
            $hypervisorError = null;

            try {
                $driver = $this->hypervisorManager->driverForVm($vm);
                $confirmedDeleted = $driver->deleteInstance($vm);
            } catch (Throwable $driverEx) {
                if ($classifier->isConfirmedNotFound($driverEx)) {
                    $confirmedDeleted = true;
                } else {
                    $hypervisorError = $driverEx;
                }
            }

            if ($confirmedDeleted) {
                $this->finalizeConfirmedDeletion($vm, 'deletion_confirmed');

                return;
            }

            $failureException = $hypervisorError ?? new RuntimeException(
                sprintf('Hypervisor failed to delete VM #%d (%s)', $vm->id, $vm->name)
            );

            $this->recordUnconfirmedDeletion($vm, $failureException, $force, $classifier);

            throw $failureException;
        });

        return true;
    }

    /**
     * Explicitly confirm deletion of a failed VM with held resources and release them.
     */
    public function confirmDeletionByAdmin(VirtualMachine $vm, User $admin, string $reason): VirtualMachine
    {
        /** @var VirtualMachine $confirmed */
        $confirmed = $this->withVmLease($vm, function () use ($vm, $admin, $reason): VirtualMachine {
            $vm->refresh();

            if (! $vm->status->equals(Failed::class) || ! $vm->resources_held) {
                abort(409, 'Only failed virtual machines with held resources can be confirmed as deleted.');
            }

            DB::transaction(function () use ($vm, $admin, $reason): void {
                $this->finalizeConfirmedDeletion(
                    $vm,
                    'admin_confirmed_deletion',
                    [
                        'resolved_by_admin_id' => $admin->id,
                        'resolution_reason' => $reason,
                    ],
                    [
                        'admin_confirmed_deletion_at' => now()->toIso8601String(),
                        'admin_confirmed_deletion_by' => $admin->id,
                        'admin_confirmed_deletion_reason' => $reason,
                    ],
                );

                $this->logger()->record(new AuditEntry(
                    action: AuditAction::VmDeletionAdminConfirmed,
                    outcome: AuditOutcome::Success,
                    subject: $vm,
                    tenantUserId: $vm->user_id,
                    visibility: 'tenant',
                    context: [
                        'reason' => $reason,
                        'confirm_instance_absent' => true,
                        'released_resources' => true,
                    ],
                ));
            });

            return $vm->fresh(['ipv4Allocation.pool', 'ipv6Allocation.pool', 'primaryAllocation.pool', 'host', 'vpsPlanVersion.vpsPlan', 'sshKeys']) ?? $vm;
        });

        return $confirmed;
    }

    /**
     * Finalize deletion after a live drift re-check receives a verified Incus/LXD JSON 404.
     */
    public function finalizeConfirmedNotFoundFromRecheck(VirtualMachine $vm, User $admin): VirtualMachine
    {
        /** @var VirtualMachine $confirmed */
        $confirmed = $this->withVmLease($vm, function () use ($vm, $admin): VirtualMachine {
            $vm->refresh();

            if ($vm->status->equals(Deleted::class)) {
                return $vm;
            }

            $this->finalizeConfirmedDeletion(
                $vm,
                'recheck_confirmed_not_found',
                [
                    'resolved_by_admin_id' => $admin->id,
                ],
                [
                    'recheck_confirmed_not_found_at' => now()->toIso8601String(),
                    'recheck_confirmed_not_found_by' => $admin->id,
                ],
            );

            return $vm->fresh(['ipv4Allocation.pool', 'ipv6Allocation.pool', 'primaryAllocation.pool', 'host', 'vpsPlanVersion.vpsPlan', 'sshKeys']) ?? $vm;
        });

        return $confirmed;
    }

    /**
     * Finalize a confirmed VM deletion: clear resource retention, transition to Deleted,
     * release IPs, clear access material, resolve open drift reports, and emit InstanceTerminated.
     *
     * @param  array<string, mixed>  $extraResolutionDetails
     * @param  array<string, mixed>  $extraMetadata
     */
    private function finalizeConfirmedDeletion(
        VirtualMachine $vm,
        string $resolutionAction,
        array $extraResolutionDetails = [],
        array $extraMetadata = [],
    ): void {
        DB::transaction(function () use ($vm, $resolutionAction, $extraResolutionDetails, $extraMetadata): void {
            /** @var array<string, mixed> $metadata */
            $metadata = is_array($vm->metadata) ? $vm->metadata : [];
            unset($metadata['deletion_unconfirmed'], $metadata['deletion_last_error'], $metadata['deletion_failed_at']);
            $vm->metadata = $extraMetadata !== [] ? array_merge($metadata, $extraMetadata) : $metadata;
            $vm->resources_held = false;

            if (! $vm->status->equals(Deleted::class)) {
                $vm->status->transitionTo(Deleted::class);
            }
            $vm->save();

            ($this->releaseIpAction ?? app(ReleaseIpAction::class))->handle($vm);

            // Detach custom storage volumes without deleting their data (volumes become available on the same node).
            StorageVolumeAttachment::query()->where('virtual_machine_id', $vm->id)->delete();

            app(AccessMaterialProvider::class)->clearForVm($vm->id);

            $openDrifts = DriftReport::query()
                ->where('virtual_machine_id', $vm->id)
                ->whereNull('resolved_at')
                ->get();

            foreach ($openDrifts as $drift) {
                /** @var array<string, mixed> $details */
                $details = is_array($drift->details) ? $drift->details : [];
                $drift->update([
                    'resolved_at' => now(),
                    'details' => array_merge($details, $extraResolutionDetails, [
                        'resolution_action' => $resolutionAction,
                    ]),
                ]);
            }

            event(new InstanceTerminated($vm->id, $vm->name));
        });
    }

    /**
     * Record an unconfirmed deletion: hold resources, transition to Failed, persist error metadata,
     * and idempotently upsert an open orphan_instance DriftReport.
     */
    private function recordUnconfirmedDeletion(
        VirtualMachine $vm,
        Throwable $error,
        bool $force,
        HypervisorDeletionClassifier $classifier,
    ): void {
        $errorMessage = $error->getMessage();

        Log::warning(sprintf(
            'Unconfirmed deletion for VM #%d (%s, forced=%s); retaining resources and recording drift: %s',
            $vm->id,
            $vm->name,
            $force ? 'true' : 'false',
            $errorMessage,
        ));

        DB::transaction(function () use ($vm, $error, $errorMessage, $force, $classifier): void {
            /** @var array<string, mixed> $metadata */
            $metadata = is_array($vm->metadata) ? $vm->metadata : [];
            $vm->metadata = array_merge($metadata, [
                'deletion_unconfirmed' => true,
                'deletion_last_error' => $errorMessage,
                'deletion_failed_at' => now()->toIso8601String(),
                'raw_failure_reason' => $errorMessage,
                'failure_reason' => ProvisioningCompensator::sanitizeFailureReason($errorMessage),
            ]);
            $vm->resources_held = true;

            if (! $vm->status->equals(Failed::class)) {
                $vm->status->transitionTo(Failed::class);
            }
            $vm->save();

            if ($vm->host_id !== null) {
                DriftReport::updateOrCreate(
                    [
                        'host_id' => $vm->host_id,
                        'virtual_machine_id' => $vm->id,
                        'kind' => 'orphan_instance',
                        'resolved_at' => null,
                    ],
                    [
                        'instance_name' => $vm->name,
                        'incus_project' => $vm->incus_project !== '' ? $vm->incus_project : 'default',
                        'expected_state' => 'deleted',
                        'actual_state' => null,
                        'details' => [
                            'error' => $errorMessage,
                            'error_class' => $error::class,
                            'http_status' => $classifier->extractHttpStatus($error),
                            'forced' => $force,
                            'detected_by' => $force ? 'force_delete' : 'delete',
                            'resources_held' => true,
                            'last_attempt_at' => now()->toIso8601String(),
                        ],
                    ],
                );
            }
        });
    }

    /**
     * Start a virtual machine via the hypervisor.
     */
    public function start(VirtualMachine $vm): bool
    {
        $this->withVmLease($vm, function () use ($vm): void {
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
        $this->withVmLease($vm, function () use ($vm, $force): void {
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
        $this->withVmLease($vm, function () use ($vm): void {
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
            'stop' => ! $vm->status->equals(Provisioning::class) && $vm->status->canTransitionTo(Stopped::class),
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
     * Acquire the renewable VM operation lease with a short bounded wait.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    private function withVmLease(VirtualMachine $vm, Closure $callback, int $waitSeconds = 10): mixed
    {
        $lease = VmOperationLease::forVm($vm->id);
        $deadline = microtime(true) + (float) max(0, $waitSeconds);

        while (! $lease->acquire()) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException(sprintf('Could not acquire VM operation lease for VM #%d.', $vm->id));
            }

            usleep(100_000);
        }

        try {
            return $callback();
        } finally {
            $lease->release();
        }
    }
}
