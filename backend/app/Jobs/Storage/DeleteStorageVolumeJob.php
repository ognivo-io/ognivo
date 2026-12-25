<?php

declare(strict_types=1);

namespace App\Jobs\Storage;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Enums\QueueName;
use App\Events\Storage\VolumeDeleted;
use App\Events\StorageVolumeStatusUpdated;
use App\Models\StorageVolume;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\Hypervisor\VmOperationLease;
use App\States\StorageVolume\Failed;
use App\Support\Cast;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asynchronously deletes a detached custom storage volume.
 */
final class DeleteStorageVolumeJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(
        public readonly int $volumeId,
    ) {
        $this->onQueue(QueueName::Heavy);
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('volume:'.$this->volumeId))
                ->shared()
                ->releaseAfter(15)
                ->expireAfter(360),
        ];
    }

    public function handle(HypervisorManager $hypervisorManager, AuditLogger $auditLogger): void
    {
        $volume = StorageVolume::query()->with(['host', 'storagePool'])->find($this->volumeId);
        if ($volume === null) {
            return;
        }

        $lease = VmOperationLease::forVolume($volume->id);
        if (! $lease->acquire()) {
            $this->release(15);

            return;
        }

        try {
            $poolName = $volume->storagePool->name;
            $label = $volume->label;
            $userId = $volume->user_id;

            try {
                $driver = $hypervisorManager->driverForHost($volume->host);
                $deleted = $driver->deleteCustomVolume($volume, $poolName);
            } catch (Throwable) {
                $this->markUnconfirmed($volume);

                return;
            }

            if (! $deleted) {
                $this->markUnconfirmed($volume);

                return;
            }

            $auditLogger->record(new AuditEntry(
                action: AuditAction::StorageVolumeDeleted,
                outcome: AuditOutcome::Success,
                subject: ['type' => 'StorageVolume', 'id' => (string) $volume->id],
                tenantUserId: $userId,
                visibility: 'tenant',
                context: [
                    'volume_id' => $volume->id,
                    'label' => $label,
                ],
            ));

            StorageVolumeStatusUpdated::dispatch($volume, deleted: true);

            event(new VolumeDeleted(
                volumeId: $volume->id,
                name: $label,
                pool: $poolName,
            ));

            $volume->delete();
        } finally {
            $lease->release();
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('DeleteStorageVolumeJob failed', [
            'volume_id' => $this->volumeId,
            'exception_class' => $exception !== null ? $exception::class : 'unknown',
        ]);
    }

    private function markUnconfirmed(StorageVolume $volume): void
    {
        $volume->status->transitionTo(Failed::class);
        $volume->resources_held = true;
        $volume->error = Cast::string(__('messages.storage.volume_delete_unconfirmed'));
        $volume->save();
        StorageVolumeStatusUpdated::dispatch($volume->refresh());
    }
}
