<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Enums\Storage\StorageVolumeAttachmentStatus;
use App\Models\StorageVolumeAttachment;
use App\Models\VirtualMachine;
use App\Services\Hypervisor\HypervisorManager;

/**
 * Reconciles live instance custom disk devices and optional root.size after snapshot restore.
 */
final class ReconcileInstanceStorageDevicesAction
{
    public function __construct(
        private readonly ?HypervisorManager $hypervisorManager = null,
    ) {}

    public function handle(VirtualMachine $vm, ?int $rootSizeGb = null): bool
    {
        $vm->loadMissing('host');
        if ($vm->host === null) {
            return false;
        }

        $attachments = StorageVolumeAttachment::query()
            ->with(['volume.storagePool'])
            ->where('virtual_machine_id', $vm->id)
            ->where('status', StorageVolumeAttachmentStatus::Attached->value)
            ->orderBy('storage_volume_id')
            ->get();

        $desiredDevices = [];
        foreach ($attachments as $attachment) {
            $spec = [
                'type' => 'disk',
                'pool' => $attachment->volume->storagePool->name,
                'source' => $attachment->volume->incus_name,
            ];
            if ($attachment->mount_path !== null && trim($attachment->mount_path) !== '') {
                $spec['path'] = trim($attachment->mount_path);
            }
            if ($attachment->readonly) {
                $spec['readonly'] = 'true';
            }
            $desiredDevices[$attachment->device_name] = $spec;
        }

        $manager = $this->hypervisorManager ?? app(HypervisorManager::class);
        $driver = $manager->driverForHost($vm->host);

        return $driver->reconcileInstanceStorageDevices($vm, $desiredDevices, $rootSizeGb);
    }
}
