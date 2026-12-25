<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\DTO\Storage\ResizeStorageVolumeDTO;
use App\Enums\Storage\VolumeContentType;
use App\Events\StorageVolumeStatusUpdated;
use App\Jobs\Storage\ResizeStorageVolumeJob;
use App\Models\HostStoragePool;
use App\Models\StorageVolume;
use App\Models\UserQuota;
use App\Services\Storage\PoolCapacityGuard;
use App\States\StorageVolume\Available;
use App\States\StorageVolume\Resizing;
use App\States\Vm\Stopped;
use App\Support\Cast;
use App\Support\Vps\ResourceBounds;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Validates scale-up rules (including RequiresStop for attached block volumes) and dispatches resize.
 *
 * Short reservation lock order: user_quota_lock:{userId} -> UserQuota -> HostStoragePool -> StorageVolume.
 */
final class ResizeStorageVolumeAction
{
    public function __construct(
        private readonly PoolCapacityGuard $capacityGuard = new PoolCapacityGuard,
    ) {}

    public function handle(StorageVolume $volume, ResizeStorageVolumeDTO $dto): StorageVolume
    {
        if ($dto->sizeGb < ResourceBounds::VOLUME_SIZE_GB_MIN || $dto->sizeGb > ResourceBounds::VOLUME_SIZE_GB_MAX) {
            throw ValidationException::withMessages(['size_gb' => [__('messages.storage.volume_size_out_of_bounds')]]);
        }

        $lock = Cache::lock(sprintf('user_quota_lock:%d', $volume->user_id), 10);

        /** @var array{volume: StorageVolume, previous_size_gb: int} $result */
        $result = $lock->block(5, fn (): array => DB::transaction(fn (): array => $this->reserveAndTransition($volume->id, $dto->sizeGb)));

        $updated = $result['volume'];
        StorageVolumeStatusUpdated::dispatch($updated);
        ResizeStorageVolumeJob::dispatch($updated->id, $dto->sizeGb, $result['previous_size_gb'])->afterCommit();

        return $updated;
    }

    /**
     * @return array{volume: StorageVolume, previous_size_gb: int}
     */
    private function reserveAndTransition(int $volumeId, int $targetSizeGb): array
    {
        $volume = StorageVolume::query()->where('id', $volumeId)->with('attachment.virtualMachine')->firstOrFail();
        $quota = UserQuota::query()->where('user_id', $volume->user_id)->lockForUpdate()->first();
        $pool = HostStoragePool::query()->where('id', $volume->host_storage_pool_id)->lockForUpdate()->firstOrFail();
        $locked = StorageVolume::query()->where('id', $volumeId)->lockForUpdate()->firstOrFail();

        if (! ($locked->status instanceof Available)) {
            abort(409, Cast::string(__('messages.storage.volume_not_available')));
        }

        if ($targetSizeGb <= $locked->size_gb) {
            throw ValidationException::withMessages(['size_gb' => [__('messages.storage.volume_resize_must_increase')]]);
        }

        $this->assertRequiresStopForAttachedBlock($locked);

        $previousSizeGb = $locked->size_gb;
        $delta = $targetSizeGb - $previousSizeGb;
        $this->assertQuotaAndPoolFit($quota, $pool, $locked->user_id, $targetSizeGb, $delta);

        $locked->size_gb = $targetSizeGb;
        $locked->status->transitionTo(Resizing::class);
        $locked->error = null;
        $locked->save();

        return ['volume' => $locked, 'previous_size_gb' => $previousSizeGb];
    }

    private function assertRequiresStopForAttachedBlock(StorageVolume $volume): void
    {
        if ($volume->content_type !== VolumeContentType::Block) {
            return;
        }

        $attachment = $volume->attachment()->with('virtualMachine')->first();
        if ($attachment === null) {
            return;
        }

        if (! ($attachment->virtualMachine->status instanceof Stopped)) {
            abort(409, Cast::string(__('messages.storage.volume_resize_requires_stop')));
        }
    }

    private function assertQuotaAndPoolFit(?UserQuota $quota, HostStoragePool $pool, int $userId, int $targetSizeGb, int $deltaGb): void
    {
        if ($quota !== null && $quota->max_volume_storage_gb !== -1) {
            $usedGb = Cast::int(StorageVolume::query()->where('user_id', $userId)->consumingResources()->sum('size_gb'));
            if ($usedGb + $deltaGb > $quota->max_volume_storage_gb) {
                throw ValidationException::withMessages(['quota' => [__('messages.storage.volume_storage_quota_exceeded')]]);
            }
        }

        if ($pool->max_volume_size_gb !== null && $targetSizeGb > $pool->max_volume_size_gb) {
            throw ValidationException::withMessages(['size_gb' => [__('messages.storage.volume_exceeds_pool_limit')]]);
        }

        if (! $this->capacityGuard->canFit($pool, $deltaGb, lock: true)) {
            throw ValidationException::withMessages(['size_gb' => [__('messages.storage.volume_no_eligible_pool')]]);
        }
    }
}
