<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\DTO\Storage\CreateStorageVolumeDTO;
use App\Enums\Storage\StorageVolumeAttachmentStatus;
use App\Enums\Storage\VolumeContentType;
use App\Enums\Vm\InstanceType;
use App\Events\StorageVolumeStatusUpdated;
use App\Jobs\Storage\CreateStorageVolumeJob;
use App\Models\Host;
use App\Models\StorageVolume;
use App\Models\StorageVolumeAttachment;
use App\Models\User;
use App\Models\UserQuota;
use App\Models\VirtualMachine;
use App\Services\Storage\StoragePoolPlacementSelector;
use App\States\StorageVolume\Creating;
use App\States\Vm\Deleted;
use App\States\Vm\Deleting;
use App\Support\Cast;
use App\Support\Storage\MountPathValidator;
use App\Support\Vps\ResourceBounds;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reserves quota and pool capacity and dispatches asynchronous custom volume creation.
 *
 * Short reservation lock order: user_quota_lock:{userId} -> UserQuota -> Host -> HostStoragePool -> VirtualMachine.
 */
final class CreateStorageVolumeAction
{
    public function __construct(
        private readonly StoragePoolPlacementSelector $placementSelector = new StoragePoolPlacementSelector,
    ) {}

    /**
     * @throws ValidationException
     */
    public function handle(CreateStorageVolumeDTO $dto): StorageVolume
    {
        $this->assertSizeInBounds($dto->sizeGb);

        $lock = Cache::lock(sprintf('user_quota_lock:%d', $dto->userId), 10);

        /** @var array{volume: StorageVolume, attachment: StorageVolumeAttachment|null} $created */
        $created = $lock->block(5, fn (): array => DB::transaction(fn (): array => $this->reserveAndPersist($dto)));

        StorageVolumeStatusUpdated::dispatch($created['volume']);
        CreateStorageVolumeJob::dispatch($created['volume']->id, $created['attachment']?->id)->afterCommit();

        return $created['volume'];
    }

    /**
     * @return array{volume: StorageVolume, attachment: StorageVolumeAttachment|null}
     */
    private function reserveAndPersist(CreateStorageVolumeDTO $dto): array
    {
        $quota = UserQuota::query()->where('user_id', $dto->userId)->lockForUpdate()->first();
        $this->assertQuotaAllows($quota, $dto->userId, $dto->sizeGb);

        $hostId = $this->resolveHostIdWithoutLock($dto);
        if ($hostId === null) {
            throw ValidationException::withMessages(['host_id' => [__('messages.storage.volume_host_required')]]);
        }

        $host = Host::query()->where('id', $hostId)->lockForUpdate()->first();
        if (! $host instanceof Host || ! $host->is_active) {
            throw ValidationException::withMessages(['host_id' => [__('messages.storage.volume_host_unavailable')]]);
        }

        $pool = $this->placementSelector->selectForVolume($host, $dto->contentType, $dto->sizeGb, lock: true);
        if ($pool === null) {
            throw ValidationException::withMessages(['size_gb' => [__('messages.storage.volume_no_eligible_pool')]]);
        }

        $vm = $this->resolveTargetVm($dto, $host->id);
        $mountPath = $this->resolveMountPathForFlowA($dto, $vm);
        $project = $this->resolveProjectName($dto->userId, $vm);

        /** @var StorageVolume $volume */
        $volume = StorageVolume::create([
            'user_id' => $dto->userId,
            'host_id' => $host->id,
            'host_storage_pool_id' => $pool->id,
            'label' => $dto->label,
            'incus_name' => StorageVolume::generateIncusName(),
            'incus_project' => $project,
            'content_type' => $dto->contentType,
            'size_gb' => $dto->sizeGb,
            'status' => Creating::$name,
            'resources_held' => true,
        ]);

        /** @var StorageVolumeAttachment|null $attachment */
        $attachment = $vm !== null
            ? StorageVolumeAttachment::create([
                'storage_volume_id' => $volume->id,
                'virtual_machine_id' => $vm->id,
                'device_name' => StorageVolumeAttachment::deviceNameForVolumeId($volume->id),
                'mount_path' => $mountPath,
                'readonly' => $dto->readonly,
                'status' => StorageVolumeAttachmentStatus::Attaching,
            ])
            : null;

        if ($attachment !== null) {
            $volume->setRelation('attachment', $attachment);
        }

        return ['volume' => $volume, 'attachment' => $attachment];
    }

    private function assertSizeInBounds(int $sizeGb): void
    {
        if ($sizeGb < ResourceBounds::VOLUME_SIZE_GB_MIN || $sizeGb > ResourceBounds::VOLUME_SIZE_GB_MAX) {
            throw ValidationException::withMessages(['size_gb' => [__('messages.storage.volume_size_out_of_bounds')]]);
        }
    }

    private function assertQuotaAllows(?UserQuota $quota, int $userId, int $requestedGb): void
    {
        if ($quota === null || $quota->max_volumes === 0 || $quota->max_volume_storage_gb === 0) {
            throw ValidationException::withMessages(['quota' => [__('messages.storage.volume_quota_disabled')]]);
        }

        $usedCount = StorageVolume::query()->where('user_id', $userId)->consumingResources()->count();
        if ($quota->max_volumes !== -1 && $usedCount + 1 > $quota->max_volumes) {
            throw ValidationException::withMessages(['quota' => [__('messages.storage.volume_count_quota_exceeded')]]);
        }

        $usedGb = Cast::int(StorageVolume::query()->where('user_id', $userId)->consumingResources()->sum('size_gb'));
        if ($quota->max_volume_storage_gb !== -1 && $usedGb + $requestedGb > $quota->max_volume_storage_gb) {
            throw ValidationException::withMessages(['quota' => [__('messages.storage.volume_storage_quota_exceeded')]]);
        }
    }

    private function resolveHostIdWithoutLock(CreateStorageVolumeDTO $dto): ?int
    {
        if ($dto->virtualMachineId === null) {
            return $dto->hostId;
        }

        $vm = VirtualMachine::query()->where('id', $dto->virtualMachineId)->first();
        if (! $vm instanceof VirtualMachine || $vm->user_id !== $dto->userId) {
            throw ValidationException::withMessages(['virtual_machine_id' => [__('messages.storage.volume_vm_invalid')]]);
        }

        return $vm->host_id;
    }

    private function resolveTargetVm(CreateStorageVolumeDTO $dto, int $lockedHostId): ?VirtualMachine
    {
        if ($dto->virtualMachineId === null) {
            return null;
        }

        $vm = VirtualMachine::query()->where('id', $dto->virtualMachineId)->lockForUpdate()->first();
        if (! $vm instanceof VirtualMachine || $vm->user_id !== $dto->userId || $vm->host_id !== $lockedHostId) {
            throw ValidationException::withMessages(['virtual_machine_id' => [__('messages.storage.volume_vm_invalid')]]);
        }

        if ($vm->status instanceof Deleted || $vm->status instanceof Deleting) {
            throw ValidationException::withMessages(['virtual_machine_id' => [__('messages.storage.volume_vm_invalid')]]);
        }

        if ($vm->isSuspended()) {
            abort(response()->json([
                'message' => Cast::string(__('messages.vm.administratively_suspended')),
                'code' => 'VM_ADMINISTRATIVELY_SUSPENDED',
            ], 409));
        }

        if ($dto->contentType === VolumeContentType::Block && $vm->instance_type === InstanceType::Container) {
            throw ValidationException::withMessages(['content_type' => [__('messages.storage.block_volume_vm_only')]]);
        }

        $maxPerInstance = max(1, min(32, Cast::int(config('storage.max_volumes_per_instance', 8), 8)));
        $attachedCount = StorageVolumeAttachment::query()->where('virtual_machine_id', $vm->id)->count();
        if ($attachedCount >= $maxPerInstance) {
            throw ValidationException::withMessages(['virtual_machine_id' => [__('messages.storage.volume_max_per_instance_reached', ['max' => $maxPerInstance])]]);
        }

        return $vm;
    }

    private function resolveMountPathForFlowA(CreateStorageVolumeDTO $dto, ?VirtualMachine $vm): ?string
    {
        if ($vm === null || $dto->contentType !== VolumeContentType::Filesystem) {
            return null;
        }

        if ($dto->mountPath === null || trim($dto->mountPath) === '') {
            throw ValidationException::withMessages(['mount_path' => [__('messages.storage.mount_path_required')]]);
        }

        return MountPathValidator::validate($dto->mountPath, $vm->id);
    }

    private function resolveProjectName(int $userId, ?VirtualMachine $vm): string
    {
        if ($vm !== null && $vm->incus_project !== '') {
            return $vm->incus_project;
        }

        $user = User::query()->findOrFail($userId);

        return $user->ensureProjectName();
    }
}
