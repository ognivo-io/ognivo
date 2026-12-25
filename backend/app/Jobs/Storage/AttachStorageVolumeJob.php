<?php

declare(strict_types=1);

namespace App\Jobs\Storage;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Enums\QueueName;
use App\Enums\Storage\StorageVolumeAttachmentStatus;
use App\Enums\Storage\VolumeContentType;
use App\Events\Storage\VolumeAttached;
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
 * Asynchronously attaches a custom storage volume to an instance using vm-op -> volume-op lock order.
 */
final class AttachStorageVolumeJob implements ShouldQueue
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
            ->with(['volume.storagePool', 'volume.host', 'virtualMachine.host'])
            ->find($this->attachmentId);

        if ($attachment === null) {
            return;
        }

        $vm = $attachment->virtualMachine;
        $volume = $attachment->volume;

        // Canonical lock order: vm-op:{vmId} strictly before volume-op:{volumeId}.
        $vmLease = VmOperationLease::forVm($vm->id);
        if (! $vmLease->acquire()) {
            $this->failAttachment($attachment, $volume->id, Cast::string(__('messages.storage.volume_attach_busy')));

            return;
        }

        try {
            $volLease = VmOperationLease::forVolume($volume->id);
            if (! $volLease->acquire()) {
                $this->failAttachment($attachment, $volume->id, Cast::string(__('messages.storage.volume_attach_busy')));

                return;
            }

            try {
                $driver = $hypervisorManager->driverForHost($volume->host);
                $attached = $driver->attachCustomVolume(
                    $vm,
                    $volume,
                    $volume->storagePool->name,
                    $attachment->device_name,
                    $attachment->mount_path,
                    $attachment->readonly,
                );

                if (! $attached) {
                    $this->failAttachment($attachment, $volume->id, Cast::string(__('messages.storage.volume_attach_failed')));

                    return;
                }

                $attachment->status = StorageVolumeAttachmentStatus::Attached;
                $attachment->error = null;
                $attachment->save();

                $devicePath = $volume->content_type === VolumeContentType::Filesystem && $attachment->mount_path !== null
                    ? $attachment->mount_path
                    : $attachment->device_name;

                $auditLogger->record(new AuditEntry(
                    action: AuditAction::StorageVolumeAttached,
                    outcome: AuditOutcome::Success,
                    subject: $volume,
                    tenantUserId: $volume->user_id,
                    visibility: 'tenant',
                    context: [
                        'volume_id' => $volume->id,
                        'virtual_machine_id' => $vm->id,
                        'device_name' => $attachment->device_name,
                        'mount_path' => $attachment->mount_path,
                    ],
                ));

                event(new VolumeAttached(
                    volumeId: $volume->id,
                    instanceId: $vm->id,
                    devicePath: $devicePath,
                ));

                StorageVolumeStatusUpdated::dispatch($volume->refresh()->loadMissing('attachment.virtualMachine'));
            } catch (Throwable $e) {
                $message = $this->translateAttachError($volume->content_type, $e->getMessage());
                $this->failAttachment($attachment, $volume->id, $message);
            } finally {
                $volLease->release();
            }
        } finally {
            $vmLease->release();
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('AttachStorageVolumeJob failed', [
            'attachment_id' => $this->attachmentId,
            'exception_class' => $exception !== null ? $exception::class : 'unknown',
        ]);
    }

    private function translateAttachError(VolumeContentType $contentType, string $raw): string
    {
        $lower = strtolower($raw);
        if (
            $contentType === VolumeContentType::Filesystem
            && (str_contains($lower, 'virtiofs') || str_contains($lower, '9p') || str_contains($lower, 'hotplug') || str_contains($lower, 'shared memory'))
        ) {
            return Cast::string(__('messages.storage.volume_hotplug_unsupported_stop_vm'));
        }

        return Cast::string(__('messages.storage.volume_attach_failed'));
    }

    private function failAttachment(StorageVolumeAttachment $attachment, int $volumeId, string $message): void
    {
        $volume = $attachment->volume()->first();
        $attachment->delete();

        if ($volume !== null) {
            $volume->error = $message;
            $volume->save();
            StorageVolumeStatusUpdated::dispatch($volume->refresh()->loadMissing('attachment.virtualMachine'));
        }
    }
}
