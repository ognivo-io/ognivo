<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\DTO\Storage\AttachStorageVolumeDTO;
use App\Enums\Storage\StorageVolumeAttachmentStatus;
use App\Enums\Storage\VolumeContentType;
use App\Enums\Vm\InstanceType;
use App\Events\StorageVolumeStatusUpdated;
use App\Jobs\Storage\AttachStorageVolumeJob;
use App\Models\StorageVolume;
use App\Models\StorageVolumeAttachment;
use App\Models\VirtualMachine;
use App\States\StorageVolume\Available;
use App\States\Vm\Deleted;
use App\States\Vm\Deleting;
use App\Support\Cast;
use App\Support\Storage\MountPathValidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Validates ownership, locality, and mount path and dispatches async volume attach.
 *
 * Lock order: VirtualMachine -> StorageVolume.
 */
final class AttachStorageVolumeAction
{
    public function handle(StorageVolume $volume, AttachStorageVolumeDTO $dto): StorageVolumeAttachment
    {
        /** @var StorageVolumeAttachment $attachment */
        $attachment = DB::transaction(fn (): StorageVolumeAttachment => $this->persistAttachment($volume->id, $dto));

        $volume->refresh()->loadMissing('attachment.virtualMachine');
        StorageVolumeStatusUpdated::dispatch($volume);
        AttachStorageVolumeJob::dispatch($attachment->id)->afterCommit();

        return $attachment;
    }

    private function persistAttachment(int $volumeId, AttachStorageVolumeDTO $dto): StorageVolumeAttachment
    {
        $vm = VirtualMachine::query()->where('id', $dto->virtualMachineId)->lockForUpdate()->first();
        if (! $vm instanceof VirtualMachine || $vm->status instanceof Deleted || $vm->status instanceof Deleting) {
            throw ValidationException::withMessages(['virtual_machine_id' => [__('messages.storage.volume_vm_invalid')]]);
        }

        if ($vm->isSuspended()) {
            abort(response()->json([
                'message' => Cast::string(__('messages.vm.administratively_suspended')),
                'code' => 'VM_ADMINISTRATIVELY_SUSPENDED',
            ], 409));
        }

        $volume = StorageVolume::query()->where('id', $volumeId)->lockForUpdate()->firstOrFail();
        if (! ($volume->status instanceof Available)) {
            abort(409, Cast::string(__('messages.storage.volume_not_available')));
        }

        if ($volume->attachment()->exists()) {
            abort(409, Cast::string(__('messages.storage.volume_already_attached')));
        }

        if ($volume->user_id !== $vm->user_id || $volume->host_id !== $vm->host_id) {
            abort(409, Cast::string(__('messages.storage.volume_host_mismatch')));
        }

        if ($volume->content_type === VolumeContentType::Block && $vm->instance_type === InstanceType::Container) {
            throw ValidationException::withMessages(['virtual_machine_id' => [__('messages.storage.block_volume_vm_only')]]);
        }

        $this->assertInstanceAttachmentLimit($vm->id);
        $mountPath = $this->resolveMountPath($volume, $vm->id, $dto->mountPath);

        return StorageVolumeAttachment::create([
            'storage_volume_id' => $volume->id,
            'virtual_machine_id' => $vm->id,
            'device_name' => StorageVolumeAttachment::deviceNameForVolumeId($volume->id),
            'mount_path' => $mountPath,
            'readonly' => $dto->readonly,
            'status' => StorageVolumeAttachmentStatus::Attaching,
        ]);
    }

    private function assertInstanceAttachmentLimit(int $vmId): void
    {
        $maxPerInstance = max(1, min(32, Cast::int(config('storage.max_volumes_per_instance', 8), 8)));
        $count = StorageVolumeAttachment::query()->where('virtual_machine_id', $vmId)->count();
        if ($count >= $maxPerInstance) {
            throw ValidationException::withMessages(['virtual_machine_id' => [__('messages.storage.volume_max_per_instance_reached', ['max' => $maxPerInstance])]]);
        }
    }

    private function resolveMountPath(StorageVolume $volume, int $vmId, ?string $rawPath): ?string
    {
        if ($volume->content_type !== VolumeContentType::Filesystem) {
            return null;
        }

        if ($rawPath === null || trim($rawPath) === '') {
            throw ValidationException::withMessages(['mount_path' => [__('messages.storage.mount_path_required')]]);
        }

        return MountPathValidator::validate($rawPath, $vmId, $volume->id);
    }
}
