<?php

declare(strict_types=1);

namespace App\Services;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Contracts\BackupTargetInterface;
use App\Events\SnapshotStatusUpdated;
use App\Events\Storage\SnapshotCreated;
use App\Exceptions\DuplicateSnapshotNameException;
use App\Exceptions\InvalidSnapshotNameException;
use App\Exceptions\InvalidSnapshotStateException;
use App\Exceptions\InvalidVmStateException;
use App\Exceptions\SnapshotQuotaExceededException;
use App\Jobs\CreateSnapshotJob;
use App\Jobs\DeleteSnapshotJob;
use App\Jobs\RestoreSnapshotJob;
use App\Models\VirtualMachine;
use App\Models\VmSnapshot;
use App\Services\Storage\SnapshotHypervisorSyncer;
use App\Services\Storage\SnapshotStorageGuard;
use App\States\Host\Unreachable;
use App\States\Snapshot\Creating;
use App\States\Snapshot\Deleting;
use App\States\Snapshot\Failed;
use App\States\Snapshot\Ready;
use App\States\Snapshot\Restoring;
use App\States\Vm\Running;
use App\States\Vm\Stopped;
use App\States\Vm\Suspended;
use App\Support\Cast;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Orchestrates VM snapshot creation, restoration, deletion, and hypervisor sync.
 */
class VmSnapshotService
{
    private readonly UserQuotaService $quotaService;

    private readonly SnapshotStorageGuard $storageGuard;

    public function __construct(
        private readonly BackupTargetInterface $backupTarget,
        ?UserQuotaService $quotaService = null,
        private ?AuditLogger $auditLogger = null,
        ?SnapshotStorageGuard $storageGuard = null,
    ) {
        $this->quotaService = $quotaService ?? app(UserQuotaService::class);
        $this->auditLogger ??= app(AuditLogger::class);
        $this->storageGuard = $storageGuard ?? app(SnapshotStorageGuard::class);
    }

    /**
     * Validate state, storage safeguards, and quota, then dispatch CreateSnapshotJob.
     *
     * @param  string|array{name?: string, source?: string}  $name
     *
     * @throws InvalidVmStateException|InvalidSnapshotStateException|InvalidSnapshotNameException
     * @throws DuplicateSnapshotNameException|SnapshotQuotaExceededException|ValidationException
     */
    public function create(VirtualMachine $vm, string|array $name, string $source = VmSnapshot::SOURCE_MANUAL): VmSnapshot
    {
        $snapshotName = is_array($name) ? (string) ($name['name'] ?? '') : $name;
        $source = is_array($name) && isset($name['source']) ? (string) $name['source'] : $source;

        try {
            $this->assertValidVmStateForCreate($vm);
            $this->assertValidSnapshotName($snapshotName);
            $this->assertValidSource($source);
            $this->assertHostReachable($vm);
            $this->storageGuard->assertCanCreate($vm);

            /** @var VmSnapshot $snapshot */
            $snapshot = DB::transaction(function () use ($vm, $snapshotName, $source): VmSnapshot {
                $lockedVm = VirtualMachine::query()->whereKey($vm->id)->lockForUpdate()->firstOrFail();
                $this->assertValidVmStateForCreate($lockedVm);

                if (VmSnapshot::query()->where('virtual_machine_id', $lockedVm->id)->where('name', $snapshotName)->exists()) {
                    throw new DuplicateSnapshotNameException($snapshotName);
                }

                if ($source === VmSnapshot::SOURCE_MANUAL && ! $this->quotaService->canCreateSnapshot($lockedVm)) {
                    /** @var string $message */
                    $message = __('messages.quota.snapshots_exceeded');
                    throw new SnapshotQuotaExceededException($message);
                }

                /** @var VmSnapshot $created */
                $created = VmSnapshot::create([
                    'virtual_machine_id' => $lockedVm->id,
                    'user_id' => $lockedVm->user_id,
                    'name' => $snapshotName,
                    'source' => $source,
                    'status' => Creating::class,
                    'size_bytes' => null,
                    'error' => null,
                ]);

                $this->recordAudit(AuditAction::VmSnapshotCreated, $created, $lockedVm->user_id, [
                    'name' => $created->name,
                    'virtual_machine_id' => $lockedVm->id,
                ]);
                event(new SnapshotCreated($created->id, $lockedVm->id, $created->name));

                return $created;
            });
        } catch (Throwable $e) {
            $this->recordDenied($vm, 'snapshot.create', $snapshotName, $e->getMessage());
            throw $e;
        }

        event(new SnapshotStatusUpdated($snapshot));
        CreateSnapshotJob::dispatch($snapshot);

        return $snapshot;
    }

    /**
     * Restore a ready snapshot on its virtual machine and dispatch RestoreSnapshotJob.
     *
     * @throws InvalidSnapshotStateException|InvalidVmStateException|ValidationException
     */
    public function restore(VmSnapshot|VirtualMachine $snapshotOrVm, VmSnapshot|string|int|null $snapshot = null): VmSnapshot
    {
        $resolvedSnapshot = null;

        try {
            [$vm, $resolvedSnapshot] = $this->resolveVmAndSnapshot($snapshotOrVm, $snapshot);

            /** @var VmSnapshot $targetSnapshot */
            $targetSnapshot = DB::transaction(function () use ($vm, $resolvedSnapshot): VmSnapshot {
                /** @var VmSnapshot $locked */
                $locked = VmSnapshot::query()->whereKey($resolvedSnapshot->id)->lockForUpdate()->firstOrFail();

                if (! $locked->status->equals(Ready::class)) {
                    throw new InvalidSnapshotStateException($locked->status->getValue(), 'restore', sprintf('Cannot restore snapshot "%s" while in "%s" status. Only "ready" snapshots can be restored.', $locked->name, $locked->status->getValue()));
                }
                if ($vm->isSuspended()) {
                    abort(response()->json(['message' => Cast::string(__('messages.vm.administratively_suspended')), 'code' => 'VM_ADMINISTRATIVELY_SUSPENDED'], 409));
                }

                $this->assertValidVmStateForRestore($vm, $locked);
                $this->assertHostReachable($vm);
                $this->storageGuard->assertCanRestore($vm, $locked);

                $locked->error = null;
                $locked->status->transitionTo(Restoring::class);

                $this->recordAudit(AuditAction::VmSnapshotRestored, $locked, $vm->user_id, [
                    'name' => $locked->name,
                    'virtual_machine_id' => $vm->id,
                    'previous_state' => (string) $vm->status,
                ]);

                return $locked;
            });
        } catch (Throwable $e) {
            $subjectVm = $snapshotOrVm instanceof VirtualMachine ? $snapshotOrVm : $snapshotOrVm->virtualMachine;
            $name = $resolvedSnapshot !== null ? $resolvedSnapshot->name : (is_string($snapshot) ? $snapshot : null);
            $this->recordDenied($subjectVm, 'snapshot.restore', $name, $e->getMessage());
            throw $e;
        }

        if ($snapshotOrVm instanceof VmSnapshot || $snapshot instanceof VmSnapshot) {
            $resolvedSnapshot->refresh();
        }

        RestoreSnapshotJob::dispatch($targetSnapshot);

        return $targetSnapshot;
    }

    /**
     * Mark a snapshot as deleting and dispatch DeleteSnapshotJob.
     *
     * @throws InvalidSnapshotStateException
     */
    public function delete(VmSnapshot|VirtualMachine $snapshotOrVm, VmSnapshot|string|int|null $snapshot = null): VmSnapshot
    {
        $resolvedSnapshot = null;
        $wasFailed = false;

        try {
            [, $resolvedSnapshot] = $this->resolveVmAndSnapshot($snapshotOrVm, $snapshot);

            /** @var VmSnapshot $targetSnapshot */
            $targetSnapshot = DB::transaction(function () use ($resolvedSnapshot, &$wasFailed): VmSnapshot {
                /** @var VmSnapshot $locked */
                $locked = VmSnapshot::query()->whereKey($resolvedSnapshot->id)->lockForUpdate()->firstOrFail();

                if ($locked->status->equals(Restoring::class)) {
                    throw new InvalidSnapshotStateException(
                        $locked->status->getValue(),
                        'delete',
                        sprintf('Cannot delete snapshot "%s" while it is currently restoring.', $locked->name),
                    );
                }

                if (! $locked->status->equals(Ready::class, Failed::class)) {
                    throw new InvalidSnapshotStateException(
                        $locked->status->getValue(),
                        'delete',
                        sprintf('Cannot delete snapshot "%s" while in "%s" status.', $locked->name, $locked->status->getValue()),
                    );
                }

                $wasFailed = $locked->status->equals(Failed::class);
                $locked->error = null;
                $locked->status->transitionTo(Deleting::class);

                $this->recordAudit(AuditAction::VmSnapshotDeleted, $locked, $locked->user_id, [
                    'name' => $locked->name,
                    'virtual_machine_id' => $locked->virtual_machine_id,
                ]);

                return $locked;
            });
        } catch (Throwable $e) {
            /** @var VirtualMachine|null $subjectVm */
            $subjectVm = $snapshotOrVm instanceof VirtualMachine ? $snapshotOrVm : $snapshotOrVm->virtualMachine;
            $this->recordDenied($subjectVm, 'snapshot.delete', $resolvedSnapshot?->name, $e->getMessage());
            throw $e;
        }

        if ($snapshotOrVm instanceof VmSnapshot || $snapshot instanceof VmSnapshot) {
            $resolvedSnapshot->refresh();
        }

        DeleteSnapshotJob::dispatch($targetSnapshot, wasFailed: $wasFailed);

        return $targetSnapshot;
    }

    /**
     * Reconcile database snapshot rows for the given VM with live hypervisor snapshots.
     *
     * @return Collection<int, VmSnapshot>
     */
    public function syncFromHypervisor(VirtualMachine $vm): Collection
    {
        return app(SnapshotHypervisorSyncer::class)->sync($this->backupTarget, $vm);
    }

    /**
     * @throws ValidationException
     */
    private function assertHostReachable(VirtualMachine $vm): void
    {
        $host = $vm->relationLoaded('host') ? $vm->host : $vm->host()->first();
        if ($host === null || ! $host->status->equals(Unreachable::class)) {
            return;
        }

        $exception = ValidationException::withMessages(['host' => ['The compute node hosting this virtual machine is currently unreachable.']]);
        $exception->errorBag = 'default';
        $exception->response = response()->json(['message' => 'Host Unreachable', 'errors' => ['host' => ['The compute node hosting this virtual machine is currently unreachable.']]], 422);
        throw $exception;
    }

    /**
     * @throws InvalidVmStateException
     */
    private function assertValidVmStateForCreate(VirtualMachine $vm): void
    {
        if (! $this->isVmInStableState($vm)) {
            throw new InvalidVmStateException(
                (string) $vm->status,
                'create snapshot',
                sprintf('Cannot create snapshot while virtual machine "%s" is in "%s" state. VM must be running, stopped, or suspended.', $vm->name, (string) $vm->status),
            );
        }

        $hasRestoring = VmSnapshot::query()->where('virtual_machine_id', $vm->id)->where('status', VmSnapshot::STATUS_RESTORING)->exists();
        if ($hasRestoring) {
            throw new InvalidVmStateException('restoring', 'create snapshot', sprintf('Cannot create snapshot while virtual machine "%s" is currently restoring a snapshot.', $vm->name));
        }
    }

    /**
     * @throws InvalidVmStateException
     */
    private function assertValidVmStateForRestore(VirtualMachine $vm, VmSnapshot $snapshot): void
    {
        if (! $this->isVmInStableState($vm)) {
            throw new InvalidVmStateException(
                (string) $vm->status,
                'restore snapshot',
                sprintf('Cannot restore snapshot while virtual machine "%s" is in "%s" state. VM must be running, stopped, or suspended.', $vm->name, (string) $vm->status),
            );
        }

        $hasBusy = VmSnapshot::query()
            ->where('virtual_machine_id', $vm->id)
            ->where('id', '!=', $snapshot->id)
            ->whereIn('status', [VmSnapshot::STATUS_CREATING, VmSnapshot::STATUS_RESTORING, VmSnapshot::STATUS_DELETING])
            ->exists();

        if ($hasBusy) {
            throw new InvalidVmStateException('busy', 'restore snapshot', sprintf('Cannot restore snapshot while virtual machine "%s" has another snapshot operation in progress.', $vm->name));
        }
    }

    private function isVmInStableState(VirtualMachine $vm): bool
    {
        return $vm->status->equals(Running::class) || $vm->status->equals(Stopped::class) || $vm->status->equals(Suspended::class);
    }

    /**
     * @throws InvalidSnapshotNameException
     */
    private function assertValidSnapshotName(string $name): void
    {
        if ($name === '' || preg_match('/^[a-z0-9](?:[a-z0-9_-]{0,61}[a-z0-9])?$/', $name) !== 1) {
            throw new InvalidSnapshotNameException($name);
        }
    }

    /**
     * @throws InvalidSnapshotNameException
     */
    private function assertValidSource(string $source): void
    {
        if (! in_array($source, [VmSnapshot::SOURCE_MANUAL, VmSnapshot::SOURCE_SCHEDULED], true)) {
            throw new InvalidSnapshotNameException($source, sprintf('Invalid snapshot source "%s".', $source));
        }
    }

    /**
     * @return array{0: VirtualMachine, 1: VmSnapshot}
     */
    private function resolveVmAndSnapshot(VmSnapshot|VirtualMachine $snapshotOrVm, VmSnapshot|string|int|null $snapshot = null): array
    {
        if ($snapshotOrVm instanceof VmSnapshot) {
            /** @var VirtualMachine $vm */
            $vm = $snapshotOrVm->virtualMachine ?? VirtualMachine::findOrFail($snapshotOrVm->virtual_machine_id);

            return [$vm, $snapshotOrVm];
        }

        if ($snapshot instanceof VmSnapshot) {
            if ($snapshot->virtual_machine_id !== $snapshotOrVm->id) {
                throw new InvalidSnapshotStateException($snapshot->status->getValue(), 'operate on', sprintf('Snapshot "%s" does not belong to virtual machine #%d.', $snapshot->name, $snapshotOrVm->id));
            }

            return [$snapshotOrVm, $snapshot];
        }

        if (is_int($snapshot)) {
            /** @var VmSnapshot $found */
            $found = $snapshotOrVm->snapshots()->whereKey($snapshot)->firstOrFail();

            return [$snapshotOrVm, $found];
        }

        if (is_string($snapshot) && $snapshot !== '') {
            /** @var VmSnapshot $found */
            $found = $snapshotOrVm->snapshots()->where('name', $snapshot)->firstOrFail();

            return [$snapshotOrVm, $found];
        }

        throw new InvalidSnapshotStateException('unknown', 'resolve', 'A valid VmSnapshot instance, ID, or name must be provided.');
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function recordAudit(AuditAction $action, VmSnapshot $snapshot, int $tenantUserId, array $context): void
    {
        ($this->auditLogger ??= app(AuditLogger::class))->record(new AuditEntry(
            action: $action,
            outcome: AuditOutcome::Success,
            subject: $snapshot,
            tenantUserId: $tenantUserId,
            visibility: 'tenant',
            context: $context,
        ));
    }

    private function recordDenied(?VirtualMachine $vm, string $action, ?string $name, string $reason): void
    {
        ($this->auditLogger ??= app(AuditLogger::class))->recordIndependent(new AuditEntry(
            action: AuditAction::VmActionDenied,
            outcome: AuditOutcome::Denied,
            subject: $vm,
            tenantUserId: $vm?->user_id,
            visibility: 'tenant',
            context: ['action' => $action, 'name' => $name, 'virtual_machine_id' => $vm?->id, 'reason' => $reason],
        ));
    }
}
