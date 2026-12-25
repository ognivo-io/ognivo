<?php

declare(strict_types=1);

namespace App\Jobs\Storage;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Enums\QueueName;
use App\Enums\Storage\StorageVolumeAttachmentStatus;
use App\Events\Storage\VolumeDetached;
use App\Events\StorageVolumeStatusUpdated;
use App\Models\StorageVolumeAttachment;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\Hypervisor\VmOperationLease;
use App\Support\Cast;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asynchronously detaches a custom storage volume using vm-op -> volume-op lock order.
 */
final class DetachStorageVolumeJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(
        public readonly int $attachmentId,
    ) {
        $this->onQueue(QueueName::Heavy);
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        $attachment = StorageVolumeAttachment::query()->find($this->attachmentId);
        if ($attachment === null) {
            return [];
        }

        return [
            (new WithoutOverlapping('vm:'.$attachment->virtual_machine_id))
                ->shared()
                ->releaseAfter(15)
                ->expireAfter(360),
        ];
    }

    public function handle(HypervisorManager $hypervisorManager, AuditLogger $auditLogger): void
    {
        $attachment = StorageVolumeAttachment::query()
            ->with(['volume.host', 'virtualMachine.host'])
            ->find($this->attachmentId);

        if ($attachment === null) {
            return;
        }

        $vm = $attachment->virtualMachine;
        $volume = $attachment->volume;

        $vmLease = VmOperationLease::forVm($vm->id);
        if (! $vmLease->acquire()) {
            $attachment->status = StorageVolumeAttachmentStatus::Failed;
            $attachment->error = Cast::string(__('messages.storage.volume_detach_busy'));
            $attachment->save();

            return;
        }

        try {
            $volLease = VmOperationLease::forVolume($volume->id);
            if (! $volLease->acquire()) {
                $attachment->status = StorageVolumeAttachmentStatus::Failed;
                $attachment->error = Cast::string(__('messages.storage.volume_detach_busy'));
                $attachment->save();

                return;
            }

            try {
                $driver = $hypervisorManager->driverForHost($volume->host);
                $detached = $driver->detachCustomVolume($vm, $attachment->device_name);

                if (! $detached) {
                    $attachment->status = StorageVolumeAttachmentStatus::Failed;
                    $attachment->error = Cast::string(__('messages.storage.volume_detach_failed'));
                    $attachment->save();
                    StorageVolumeStatusUpdated::dispatch($volume->refresh()->loadMissing('attachment.virtualMachine'));

                    return;
                }

                $attachment->delete();

                $auditLogger->record(new AuditEntry(
                    action: AuditAction::StorageVolumeDetached,
                    outcome: AuditOutcome::Success,
                    subject: $volume,
                    tenantUserId: $volume->user_id,
                    visibility: 'tenant',
                    context: [
                        'volume_id' => $volume->id,
                        'virtual_machine_id' => $vm->id,
                    ],
                ));

                event(new VolumeDetached(
                    volumeId: $volume->id,
                    instanceId: $vm->id,
                ));

                StorageVolumeStatusUpdated::dispatch($volume->refresh());
            } catch (Throwable) {
                $attachment->status = StorageVolumeAttachmentStatus::Failed;
                $attachment->error = Cast::string(__('messages.storage.volume_detach_failed'));
                $attachment->save();
                StorageVolumeStatusUpdated::dispatch($volume->refresh()->loadMissing('attachment.virtualMachine'));
            } finally {
                $volLease->release();
            }
        } finally {
            $vmLease->release();
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('DetachStorageVolumeJob failed', [
            'attachment_id' => $this->attachmentId,
            'exception_class' => $exception !== null ? $exception::class : 'unknown',
        ]);
    }
}
