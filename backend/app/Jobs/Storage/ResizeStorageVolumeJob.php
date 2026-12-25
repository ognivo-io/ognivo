<?php

declare(strict_types=1);

namespace App\Jobs\Storage;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Events\Storage\VolumeResized;
use App\Events\StorageVolumeStatusUpdated;
use App\Models\StorageVolume;
use App\Services\Hypervisor\HypervisorManager;
use App\States\StorageVolume\Available;
use App\Support\Cast;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asynchronously scales up a custom storage volume after refreshing live pool resources.
 */
final class ResizeStorageVolumeJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(
        public readonly int $volumeId,
        public readonly int $targetSizeGb,
    ) {}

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

        $pool = $volume->storagePool;
        $driver = $hypervisorManager->driverForHost($volume->host);

        try {
            $resources = $driver->getPoolResources($volume->host, $pool->name);
            if ($resources->totalGb > 0) {
                $pool->update(['total_gb' => $resources->totalGb, 'used_gb' => $resources->usedGb, 'synced_at' => now()]);
            }
        } catch (Throwable) {
            // Continue with persisted pool metrics if live resource check is temporarily unavailable.
        }

        $oldSize = $volume->size_gb;

        try {
            $resized = $driver->resizeCustomVolume($volume, $pool->name, $this->targetSizeGb);
        } catch (Throwable) {
            $this->rollbackToAvailable($volume);

            return;
        }

        if (! $resized) {
            $this->rollbackToAvailable($volume);

            return;
        }

        $volume->size_gb = $this->targetSizeGb;
        $volume->status->transitionTo(Available::class);
        $volume->error = null;
        $volume->save();

        $auditLogger->record(new AuditEntry(
            action: AuditAction::StorageVolumeResized,
            outcome: AuditOutcome::Success,
            subject: $volume,
            tenantUserId: $volume->user_id,
            visibility: 'tenant',
            context: [
                'volume_id' => $volume->id,
                'old_size_gb' => $oldSize,
                'new_size_gb' => $this->targetSizeGb,
            ],
        ));

        event(new VolumeResized(
            volumeId: $volume->id,
            oldSizeGb: $oldSize,
            newSizeGb: $this->targetSizeGb,
        ));

        StorageVolumeStatusUpdated::dispatch($volume->refresh()->loadMissing('attachment.virtualMachine'));
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('ResizeStorageVolumeJob failed', [
            'volume_id' => $this->volumeId,
            'exception_class' => $exception !== null ? $exception::class : 'unknown',
        ]);
    }

    private function rollbackToAvailable(StorageVolume $volume): void
    {
        $volume->status->transitionTo(Available::class);
        $volume->error = Cast::string(__('messages.storage.volume_resize_failed'));
        $volume->save();
        StorageVolumeStatusUpdated::dispatch($volume->refresh()->loadMissing('attachment.virtualMachine'));
    }
}
