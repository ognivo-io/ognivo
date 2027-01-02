<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Snapshot\PruneScheduledSnapshotsAction;
use App\Contracts\BackupTargetInterface;
use App\Enums\QueueName;
use App\Models\VirtualMachine;
use App\Models\VmSnapshot;
use App\Services\Hypervisor\VmOperationLease;
use App\States\Snapshot\Deleting;
use App\States\Snapshot\Failed;
use App\States\Snapshot\Ready;
use App\States\Vm\Deleted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Asynchronous job to create a virtual machine snapshot on the configured BackupTargetInterface.
 */
final class CreateSnapshotJob implements ShouldQueue
{
    use Queueable;

    /**
     * Number of retry attempts.
     */
    public int $tries = 3;

    /**
     * Timeout for snapshot creation operations (seconds).
     */
    public int $timeout = 180;

    public function __construct(
        public readonly VmSnapshot $snapshot,
    ) {
        $this->onQueue(QueueName::Heavy);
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
     * Execute the snapshot creation on the backup target.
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
            if (! VmSnapshot::whereKey($this->snapshot->id)->exists()) {
                return;
            }

            $this->snapshot->refresh();

            // Idempotency: if already ready, deleting, or failed, do not re-create on the target
            if ($this->snapshot->status->equals(Ready::class, Deleting::class, Failed::class)) {
                return;
            }

            $target = $backupTarget ?? app(BackupTargetInterface::class);
            /** @var VirtualMachine|null $vm */
            $vm = $this->snapshot->virtualMachine()->first();

            if ($vm === null || $vm->status->equals(Deleted::class)) {
                throw new RuntimeException(sprintf('Virtual machine #%d does not exist or has been deleted.', $vmId));
            }

            Log::info(sprintf('Creating snapshot "%s" on VM #%d (%s)', $this->snapshot->name, $vm->id, $vm->name));

            $created = $target->create($vm, $this->snapshot->name);
            if (! $created) {
                throw new RuntimeException(sprintf(
                    'Backup target failed to create snapshot "%s" on VM #%d (%s).',
                    $this->snapshot->name,
                    $vm->id,
                    $vm->name
                ));
            }

            $this->snapshot->error = null;
            $this->snapshot->status->transitionTo(Ready::class);

            Log::info(sprintf('Snapshot "%s" created successfully on VM #%d (%s)', $this->snapshot->name, $vm->id, $vm->name));

            if ($this->snapshot->source === VmSnapshot::SOURCE_SCHEDULED) {
                $this->pruneScheduledSnapshots($vm);
            }
        } catch (Throwable $e) {
            Log::error(sprintf('Failed to create snapshot "%s" on VM #%d: %s', $this->snapshot->name, $vmId, $e->getMessage()), [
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
        $reason = $exception?->getMessage() ?? 'Snapshot creation failed.';

        Log::error(sprintf('CreateSnapshotJob failed permanently for snapshot #%d (%s): %s', $this->snapshot->id, $this->snapshot->name, $reason), [
            'exception' => $exception,
        ]);

        $this->markFailed($reason);
    }

    /**
     * Prune excess scheduled snapshots after a scheduled snapshot becomes ready.
     */
    private function pruneScheduledSnapshots(VirtualMachine $vm): void
    {
        try {
            app(PruneScheduledSnapshotsAction::class)->handle($vm);
        } catch (Throwable $e) {
            Log::warning(sprintf('Failed to prune scheduled snapshots for VM #%d (%s): %s', $vm->id, $vm->name, $e->getMessage()), [
                'exception' => $e,
            ]);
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
