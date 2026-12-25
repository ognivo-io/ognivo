<?php

declare(strict_types=1);

namespace App\Jobs\Storage;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Enums\QueueName;
use App\Enums\Storage\VolumeContentType;
use App\Events\Storage\VolumeResized;
use App\Events\StorageVolumeStatusUpdated;
use App\Models\StorageVolume;
use App\Models\StorageVolumeAttachment;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\Hypervisor\VmOperationLease;
use App\Services\Storage\PoolCapacityGuard;
use App\States\StorageVolume\Available;
use App\States\Vm\Stopped;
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
        public readonly ?int $previousSizeGb = null,
    ) {
        $this->onQueue(QueueName::Heavy);
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        $middlewares = [];
        $vmId = StorageVolumeAttachment::query()
            ->where('storage_volume_id', $this->volumeId)
            ->value('virtual_machine_id');

        if (is_int($vmId) && $vmId > 0) {
            $middlewares[] = (new WithoutOverlapping('vm:'.$vmId))
                ->shared()
                ->releaseAfter(15)
                ->expireAfter(360);
        }

        $middlewares[] = (new WithoutOverlapping('volume:'.$this->volumeId))
            ->shared()
            ->releaseAfter(15)
            ->expireAfter(360);

        return $middlewares;
    }

    public function handle(
        HypervisorManager $hypervisorManager,
        AuditLogger $auditLogger,
        ?PoolCapacityGuard $capacityGuard = null,
    ): void {
        $capacityGuard ??= app(PoolCapacityGuard::class);
        $volume = StorageVolume::query()->with(['host', 'storagePool', 'attachment.virtualMachine'])->find($this->volumeId);
        if ($volume === null) {
            return;
        }

        $attachment = $volume->attachment;
        $vmLease = $attachment !== null ? VmOperationLease::forVm($attachment->virtual_machine_id) : null;

        if ($vmLease !== null && ! $vmLease->acquire()) {
            $this->release(15);

            return;
        }

        try {
            $volLease = VmOperationLease::forVolume($volume->id);
            if (! $volLease->acquire()) {
                $this->release(15);

                return;
            }

            try {
                $this->executeResize($volume, $hypervisorManager, $auditLogger, $capacityGuard);
            } finally {
                $volLease->release();
            }
        } finally {
            $vmLease?->release();
        }
    }

    private function executeResize(
        StorageVolume $volume,
        HypervisorManager $hypervisorManager,
        AuditLogger $auditLogger,
        PoolCapacityGuard $capacityGuard,
    ): void {
        $pool = $volume->storagePool;
        $driver = $hypervisorManager->driverForHost($volume->host);
        $oldSize = $this->previousSizeGb ?? $volume->size_gb;

        try {
            $resources = $driver->getPoolResources($volume->host, $pool->name);
            if ($resources->totalGb > 0) {
                $pool->update(['total_gb' => $resources->totalGb, 'used_gb' => $resources->usedGb, 'synced_at' => now()]);
                $pool->refresh();
            }
        } catch (Throwable) {
            // Continue with persisted pool metrics if live resource check is temporarily unavailable.
        }

        if ($capacityGuard->isCutoffTripped($pool)) {
            $this->rollbackToAvailable($volume, $oldSize, Cast::string(__('messages.storage.volume_no_eligible_pool')));

            return;
        }

        $freshAttachment = $volume->attachment()->with('virtualMachine')->first();
        if (
            $volume->content_type === VolumeContentType::Block
            && $freshAttachment !== null
            && ! ($freshAttachment->virtualMachine->status instanceof Stopped)
        ) {
            $this->rollbackToAvailable($volume, $oldSize, Cast::string(__('messages.storage.volume_resize_requires_stop')));

            return;
        }

        try {
            $resized = $driver->resizeCustomVolume($volume, $pool->name, $this->targetSizeGb);
        } catch (Throwable) {
            $this->rollbackToAvailable($volume, $oldSize);

            return;
        }

        if (! $resized) {
            $this->rollbackToAvailable($volume, $oldSize);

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

    private function rollbackToAvailable(StorageVolume $volume, int $previousSizeGb, ?string $error = null): void
    {
        $volume->size_gb = $previousSizeGb;
        $volume->status->transitionTo(Available::class);
        $volume->error = $error ?? Cast::string(__('messages.storage.volume_resize_failed'));
        $volume->save();
        StorageVolumeStatusUpdated::dispatch($volume->refresh()->loadMissing('attachment.virtualMachine'));
    }
}
