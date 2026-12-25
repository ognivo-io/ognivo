<?php

declare(strict_types=1);

namespace App\Jobs\Storage;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Enums\QueueName;
use App\Events\Storage\VolumeCreated;
use App\Events\StorageVolumeStatusUpdated;
use App\Exceptions\DriverUnavailableException;
use App\Models\StorageVolume;
use App\Models\StorageVolumeAttachment;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\Hypervisor\VmOperationLease;
use App\Services\Storage\PoolCapacityGuard;
use App\States\StorageVolume\Available;
use App\States\StorageVolume\Failed;
use App\Support\Cast;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asynchronously creates a custom storage volume (and optionally attaches it for Flow A).
 */
final class CreateStorageVolumeJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(
        public readonly int $volumeId,
        public readonly ?int $attachmentId = null,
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

    public function handle(
        HypervisorManager $hypervisorManager,
        AuditLogger $auditLogger,
        ?PoolCapacityGuard $capacityGuard = null,
    ): void {
        $capacityGuard ??= app(PoolCapacityGuard::class);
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
            $pool = $volume->storagePool;
            $driver = $hypervisorManager->driverForHost($volume->host);

            try {
                $resources = $driver->getPoolResources($volume->host, $pool->name);
                if ($resources->totalGb > 0) {
                    $pool->update(['total_gb' => $resources->totalGb, 'used_gb' => $resources->usedGb, 'synced_at' => now()]);
                    $pool->refresh();
                }
            } catch (Throwable) {
                // Proceed with persisted pool state if live resources endpoint is temporarily unavailable.
            }

            if ($capacityGuard->isCutoffTripped($pool)) {
                $this->markConfirmedFailure($volume, Cast::string(__('messages.storage.volume_no_eligible_pool')));

                return;
            }

            $created = false;
            try {
                $created = $driver->createCustomVolume($volume, $pool->name);
            } catch (DriverUnavailableException|ConnectionException) {
                $this->markUnknownFailure($volume);

                return;
            } catch (Throwable $e) {
                $this->markConfirmedFailure($volume, substr($e->getMessage(), 0, 200));

                return;
            }

            if (! $created) {
                $this->markConfirmedFailure($volume, Cast::string(__('messages.storage.volume_create_failed')));

                return;
            }

            $volume->status->transitionTo(Available::class);
            $volume->error = null;
            $volume->save();

            $auditLogger->record(new AuditEntry(
                action: AuditAction::StorageVolumeCreated,
                outcome: AuditOutcome::Success,
                subject: $volume,
                tenantUserId: $volume->user_id,
                visibility: 'tenant',
                context: [
                    'volume_id' => $volume->id,
                    'label' => $volume->label,
                    'size_gb' => $volume->size_gb,
                    'content_type' => $volume->content_type->value,
                ],
            ));

            event(new VolumeCreated(
                volumeId: $volume->id,
                name: $volume->label,
                sizeGb: $volume->size_gb,
                pool: $pool->name,
            ));

            StorageVolumeStatusUpdated::dispatch($volume->refresh()->loadMissing('attachment.virtualMachine'));

            if ($this->attachmentId !== null) {
                $attachment = StorageVolumeAttachment::query()->find($this->attachmentId);
                if ($attachment !== null) {
                    AttachStorageVolumeJob::dispatch($attachment->id)->afterCommit();
                }
            }
        } finally {
            $lease->release();
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('CreateStorageVolumeJob failed', [
            'volume_id' => $this->volumeId,
            'exception_class' => $exception !== null ? $exception::class : 'unknown',
        ]);
    }

    private function markConfirmedFailure(StorageVolume $volume, string $error): void
    {
        if ($this->attachmentId !== null) {
            StorageVolumeAttachment::query()->where('id', $this->attachmentId)->delete();
        }
        $volume->status->transitionTo(Failed::class);
        $volume->resources_held = false;
        $volume->error = $error;
        $volume->save();
        StorageVolumeStatusUpdated::dispatch($volume->refresh());
    }

    private function markUnknownFailure(StorageVolume $volume): void
    {
        $volume->status->transitionTo(Failed::class);
        $volume->resources_held = true;
        $volume->error = Cast::string(__('messages.storage.volume_create_unconfirmed'));
        $volume->save();
        StorageVolumeStatusUpdated::dispatch($volume->refresh());
    }
}
