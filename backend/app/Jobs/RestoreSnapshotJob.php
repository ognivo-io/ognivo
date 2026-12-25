<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Storage\ReconcileInstanceStorageDevicesAction;
use App\Contracts\BackupTargetInterface;
use App\Enums\QueueName;
use App\Models\StorageVolume;
use App\Models\VirtualMachine;
use App\Models\VmSnapshot;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\Hypervisor\VmOperationLease;
use App\Services\Storage\SnapshotStorageGuard;
use App\Services\VmSnapshotService;
use App\States\Snapshot\Creating;
use App\States\Snapshot\Deleting;
use App\States\Snapshot\Failed;
use App\States\Snapshot\Ready;
use App\States\Snapshot\Restoring;
use App\States\Vm\Deleted;
use App\Support\Cast;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Asynchronous job to restore a virtual machine to a snapshot via the configured BackupTargetInterface.
 */
final class RestoreSnapshotJob implements ShouldQueue
{
    use Queueable;

    /**
     * Number of retry attempts.
     */
    public int $tries = 3;

    /**
     * Timeout for snapshot restoration operations (seconds).
     */
    public int $timeout = 180;

    private bool $initiatedAsRestoring;

    private bool $completed = false;

    public function __construct(
        public readonly VmSnapshot $snapshot,
    ) {
        $this->onQueue(QueueName::Heavy);
        $this->initiatedAsRestoring = $snapshot->status->equals(Restoring::class);
    }

    /**
     * Get the middleware the job should pass through.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("vm:{$this->snapshot->virtual_machine_id}"))
                ->shared()
                ->releaseAfter(15)
                ->expireAfter(360),
        ];
    }

    /**
     * Execute the snapshot restore on the backup target.
     */
    public function handle(?BackupTargetInterface $backupTarget = null): void
    {
        $vmId = $this->snapshot->virtual_machine_id;
        $lease = VmOperationLease::forVm($vmId);

        if (! $lease->acquire()) {
            $this->release(15);

            return;
        }

        try {
            if ($this->completed) {
                return;
            }

            if (! VmSnapshot::whereKey($this->snapshot->id)->exists()) {
                return;
            }

            $this->snapshot->refresh();

            // Idempotency: if job was dispatched for a restoring snapshot that has already returned to ready, skip
            if ($this->initiatedAsRestoring && $this->snapshot->status->equals(Ready::class)) {
                return;
            }

            if ($this->snapshot->status->equals(Creating::class, Deleting::class, Failed::class)) {
                return;
            }

            $target = $backupTarget ?? app(BackupTargetInterface::class);
            /** @var VirtualMachine|null $vm */
            $vm = $this->snapshot->virtualMachine()->first();

            if ($vm === null || $vm->status->equals(Deleted::class)) {
                throw new RuntimeException(sprintf('Virtual machine #%d does not exist or has been deleted.', $vmId));
            }

            Log::info(sprintf('Restoring snapshot "%s" on VM #%d (%s)', $this->snapshot->name, $vm->id, $vm->name));

            $this->assertNoVolumeConflictsBeforeRestore($vm);

            $restored = $target->restore($vm, $this->snapshot->name);
            if (! $restored) {
                throw new RuntimeException(sprintf(
                    'Backup target failed to restore snapshot "%s" on VM #%d (%s).',
                    $this->snapshot->name,
                    $vm->id,
                    $vm->name
                ));
            }

            $this->completed = true;
            $this->snapshot->error = null;
            $this->snapshot->status->transitionTo(Ready::class);

            app(ReconcileInstanceStorageDevicesAction::class)->handle($vm, $vm->disk_gb);

            if (app(SnapshotStorageGuard::class)->shouldSyncAfterRestore($vm)) {
                try {
                    app(VmSnapshotService::class)->syncFromHypervisor($vm);
                } catch (Throwable $syncEx) {
                    Log::warning(sprintf(
                        'Post-restore snapshot sync failed for VM #%d (%s): %s. Hourly snapshots:sync will reconcile.',
                        $vm->id,
                        $vm->name,
                        $syncEx->getMessage(),
                    ), [
                        'exception' => $syncEx,
                    ]);
                }
            }

            Log::info(sprintf('Snapshot "%s" restored successfully on VM #%d (%s)', $this->snapshot->name, $vm->id, $vm->name));
        } catch (Throwable $e) {
            Log::error(sprintf('Failed to restore snapshot "%s" on VM #%d: %s', $this->snapshot->name, $vmId, $e->getMessage()), [
                'exception' => $e,
            ]);

            $this->markFailed($e->getMessage());

            throw $e;
        } finally {
            $lease->release();
        }
    }

    /**
     * Handle a permanent job failure.
     */
    public function failed(?Throwable $exception): void
    {
        $reason = $exception?->getMessage() ?? 'Snapshot restore failed.';

        Log::error(sprintf('RestoreSnapshotJob failed permanently for snapshot #%d (%s): %s', $this->snapshot->id, $this->snapshot->name, $reason), [
            'exception' => $exception,
        ]);

        $this->markFailed($reason);
    }

    /**
     * Guard against restoring a snapshot when live attached custom volumes have been deleted
     * or reassigned to another virtual machine.
     */
    private function assertNoVolumeConflictsBeforeRestore(VirtualMachine $vm): void
    {
        $host = $vm->host;
        if ($host === null) {
            return;
        }

        try {
            $layout = app(HypervisorManager::class)->driverForHost($host)->getInstanceStorageLayout($vm);
        } catch (Throwable) {
            return;
        }

        foreach ($layout->attachedVolumes as $device) {
            $volume = StorageVolume::query()
                ->with('attachment')
                ->where('host_id', $vm->host_id)
                ->where('incus_project', $vm->incus_project)
                ->where('incus_name', $device->source)
                ->first();

            if ($volume === null) {
                throw new RuntimeException(Cast::string(__('messages.storage.snapshot_restore_volume_conflict', ['volume' => $device->source])));
            }

            if ($volume->attachment !== null && $volume->attachment->virtual_machine_id !== $vm->id) {
                throw new RuntimeException(Cast::string(__('messages.storage.snapshot_restore_volume_conflict', ['volume' => $device->source])));
            }
        }
    }

    /**
     * Persist failure status and error message on the snapshot record.
     */
    private function markFailed(string $reason): void
    {
        if (! VmSnapshot::whereKey($this->snapshot->id)->exists()) {
            return;
        }

        $this->snapshot->refresh();
        $this->snapshot->error = $reason;
        $this->snapshot->status->transitionTo(Failed::class);
    }
}
